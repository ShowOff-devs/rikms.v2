<?php

namespace App\Http\Controllers;

use App\Models\AccessRequest;
use App\Models\Research;
use App\Models\ResearchFile;
use App\Services\PdfWatermarkService;
use App\Services\RestrictedAccessEligibility;
use App\Support\AuditLogger;
use App\Support\ResearchAnalyticsTracker;
use App\Support\Statuses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class ApprovedAccessController extends Controller
{
    public function __construct(private readonly RestrictedAccessEligibility $eligibility) {}

    public function show(Request $request, string $token): Response
    {
        [$accessRequest, $state, $file] = $this->resolve($token);

        if (! $accessRequest || $state !== 'valid' || ! $file) {
            $this->auditFailure($request, $accessRequest, $token, $state);

            return Inertia::render('approved-access', [
                'state' => $state,
            ])->toResponse($request)->setStatusCode(403)->withHeaders($this->privateHeaders());
        }

        AuditLogger::record($request, 'access_request.approved_access_viewed', $accessRequest, metadata: [
            'access_request_id' => $accessRequest->id,
            'research_id' => $accessRequest->research_id,
            'agency_id' => $accessRequest->agency_id,
            'token_fingerprint' => hash('sha256', $token),
        ]);

        return Inertia::render('approved-access', [
            'state' => 'valid',
            'researchTitle' => $accessRequest->research->title,
            'agencyName' => $accessRequest->research->agency?->short_name
                ?: $accessRequest->research->agency?->name
                ?: 'Responsible agency',
            'expiresAt' => $accessRequest->access_expires_at?->toISOString(),
            'downloadUrl' => route('approved-access.download', ['token' => $token]),
        ])->toResponse($request)->withHeaders($this->privateHeaders());
    }

    public function download(Request $request, string $token, PdfWatermarkService $watermarks): Response
    {
        [$accessRequest, $state, $file] = $this->resolve($token);

        if (! $accessRequest || $state !== 'valid' || ! $file) {
            $this->auditFailure($request, $accessRequest, $token, $state);

            abort(403, 'This access link is invalid or no longer available.', $this->privateHeaders());
        }

        $identity = $this->eligibility->grantIdentity($accessRequest, $accessRequest->research, $file);
        $response = $watermarks->download($file, [
            ...str_split((string) $accessRequest->recipientEmail(), 64),
            'Access request #'.$accessRequest->id.' | Research #'.$accessRequest->research_id,
            now('UTC')->format('Y-m-d H:i:s').' UTC',
        ], $this->privateHeaders());

        // Revalidate under lock in case access changed while the PDF was being prepared.
        [$accessRequest, $state, $file] = DB::transaction(function () use ($token, $identity): array {
            $resolved = $this->resolve($token, lock: true);
            [$grant, $state, $file] = $resolved;

            if ($state !== 'valid') {
                return $resolved;
            }

            if (! hash_equals($identity, $this->eligibility->grantIdentity($grant, $grant->research, $file))) {
                return [$grant, 'invalid', null];
            }

            $grant->forceFill(['access_token_last_used_at' => now()])->save();
            $grant->research->increment('downloads');

            return $resolved;
        }, 3);

        if (! $accessRequest || $state !== 'valid' || ! $file) {
            $this->auditFailure($request, $accessRequest, $token, $state);

            abort(403, 'This access link is invalid or no longer available.', $this->privateHeaders());
        }

        ResearchAnalyticsTracker::recordDownload($request, $accessRequest->research, $file, 'approved_access');

        AuditLogger::record($request, 'access_request.approved_file_downloaded', $accessRequest, metadata: [
            'access_request_id' => $accessRequest->id,
            'research_id' => $accessRequest->research_id,
            'file_id' => $file->id,
            'agency_id' => $accessRequest->agency_id,
            'requester_email' => $this->maskedEmail((string) $accessRequest->requester_email),
            'token_fingerprint' => hash('sha256', $token),
            'result' => 'success',
        ]);

        return $response;
    }

    /**
     * @return array{0: AccessRequest|null, 1: string, 2: ResearchFile|null}
     */
    private function resolve(string $token, bool $lock = false): array
    {
        if (! preg_match('/^[A-Za-z0-9]{64}$/', $token)) {
            return [null, 'invalid', null];
        }

        $tokenHash = hash('sha256', $token);
        $accessRequest = AccessRequest::query()->where('access_token_hash', $tokenHash)->first();
        $research = $accessRequest
            ? Research::query()->when($lock, fn ($query) => $query->lockForUpdate())->find($accessRequest->research_id)
            : null;

        if ($lock && $accessRequest) {
            $accessRequest = AccessRequest::query()->lockForUpdate()->find($accessRequest->id);
        }

        if (! $accessRequest
            || ! hash_equals((string) $accessRequest->access_token_hash, $tokenHash)
            || $accessRequest->recipientEmail() === null) {
            return [$accessRequest, 'invalid', null];
        }

        if ($accessRequest->access_revoked_at || $accessRequest->archived_at) {
            return [$accessRequest, 'revoked', null];
        }

        if ($accessRequest->status !== Statuses::ACCESS_REQUEST_APPROVED) {
            return [$accessRequest, 'invalid', null];
        }

        if ($accessRequest->access_expires_at?->isPast()) {
            return [$accessRequest, 'expired', null];
        }

        [$reason, $file] = $this->eligibility->inspect($accessRequest, $research, lockFile: $lock);
        if ($reason !== null) {
            return [$accessRequest, 'invalid', null];
        }

        $grant = $accessRequest->auditLogs()
            ->where('event', 'access_request.approved')
            ->first()?->metadata ?? [];

        if ((int) ($grant['file_id'] ?? 0) !== (int) $file->id
            || ! hash_equals((string) ($grant['grant_identity'] ?? ''), $this->eligibility->grantIdentity($accessRequest, $research, $file))
            || ! $this->eligibility->objectAvailable($file)) {
            return [$accessRequest, 'invalid', null];
        }

        $accessRequest->setRelation('research', $research);

        return [$accessRequest, 'valid', $file];
    }

    /** @return array<string, string> */
    private function privateHeaders(): array
    {
        return ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];
    }

    private function auditFailure(Request $request, ?AccessRequest $accessRequest, string $token, string $state): void
    {
        AuditLogger::record($request, 'access_request.approved_access_denied', $accessRequest, metadata: [
            'access_request_id' => $accessRequest?->id,
            'research_id' => $accessRequest?->research_id,
            'agency_id' => $accessRequest?->agency_id,
            'token_fingerprint' => hash('sha256', $token),
            'result' => $state,
        ]);
    }

    private function maskedEmail(string $email): ?string
    {
        if (! str_contains($email, '@')) {
            return null;
        }

        [$local, $domain] = explode('@', $email, 2);

        return mb_substr($local, 0, 1).'***@'.$domain;
    }
}
