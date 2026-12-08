<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsWithApiPagination;
use App\Http\Controllers\Controller;
use App\Http\Resources\SecurityEventResource;
use App\Models\AuditLog;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Services\QueueHealthService;
use App\Services\RequiredAuditWriter;
use App\Services\RuntimeHeartbeat;
use App\Support\ApiResponse;
use App\Support\AuditLogger;
use App\Support\CsvExport;
use App\Support\SecurityEventLogger;
use Dompdf\Dompdf;
use Dompdf\Options;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class AdminSecurityController extends Controller
{
    use RespondsWithApiPagination;

    public function __construct(private readonly RequiredAuditWriter $audit) {}

    public function summary(Request $request): JsonResponse
    {
        $adminUsers = $this->adminUsersQuery();

        return ApiResponse::success('Security summary retrieved.', [
            'mfa_enabled_admin_accounts' => (clone $adminUsers)
                ->whereNotNull('two_factor_confirmed_at')
                ->count(),
            'mfa_eligible_admin_accounts' => (clone $adminUsers)->count(),
            'failed_login_attempts' => SecurityEvent::query()
                ->where('event_type', 'like', '%login%')
                ->where('event_type', 'like', '%failed%')
                ->where('created_at', '>=', now()->subDay())
                ->count(),
            'locked_accounts' => SecurityEvent::query()
                ->where('event_type', 'like', '%locked%')
                ->whereNull('resolved_at')
                ->count(),
            'active_admin_sessions' => $this->adminSessionRows()
                ->where('last_activity', '>=', now()->subMinutes(15)->timestamp)
                ->count(),
            'security_alerts' => SecurityEvent::query()
                ->whereNull('resolved_at')
                ->whereIn('severity', ['medium', 'high', 'critical'])
                ->count(),
            'high_priority_alerts' => SecurityEvent::query()
                ->whereNull('resolved_at')
                ->whereIn('severity', ['high', 'critical'])
                ->count(),
        ]);
    }

    public function queueHealth(
        Request $request,
        RuntimeHeartbeat $heartbeat,
        QueueHealthService $queueHealth,
    ): JsonResponse {
        try {
            $queue = $queueHealth->snapshot();
            $queueAvailable = true;
        } catch (\Throwable) {
            $queue = [
                'connection' => (string) config('queue.default'),
                'pending_jobs' => 0,
                'failed_jobs' => 0,
                'oldest_pending_job_age_minutes' => null,
            ];
            $queueAvailable = false;
        }

        $runtime = $heartbeat->status();
        $status = match (true) {
            ! $queueAvailable => 'critical',
            ! $runtime['scheduler']['healthy'] || ! $runtime['worker']['healthy'] => 'critical',
            $queue['failed_jobs'] > 0 || ($queue['oldest_pending_job_age_minutes'] !== null && $queue['oldest_pending_job_age_minutes'] >= 60) => 'critical',
            $queue['oldest_pending_job_age_minutes'] !== null && $queue['oldest_pending_job_age_minutes'] >= 5 => 'warning',
            default => 'healthy',
        };

        return ApiResponse::success('Queue health retrieved.', [
            'queue_connection' => $queue['connection'],
            'pending_jobs' => $queue['pending_jobs'],
            'failed_jobs' => $queue['failed_jobs'],
            'oldest_pending_job_age_minutes' => $queue['oldest_pending_job_age_minutes'],
            'scheduler_heartbeat' => $runtime['scheduler'],
            'worker_heartbeat' => $runtime['worker'],
            'status' => $status,
        ]);
    }

    public function events(Request $request): JsonResponse
    {
        $search = $request->validate(['search' => ['nullable', 'string', 'max:200']])['search'] ?? '';
        $query = SecurityEvent::query()
            ->with(['user', 'agency'])
            ->when($request->filled('event_type'), fn (Builder $query) => $query->where('event_type', $request->string('event_type')))
            ->when($request->filled('severity'), fn (Builder $query) => $query->where('severity', $request->string('severity')))
            ->when($request->query('category') === 'login', fn (Builder $query) => $query->whereIn('event_type', [
                'login.success', 'login.failed', 'login_success', 'login_failed', 'login-success', 'login-failed',
            ]))
            ->when($request->boolean('alerts'), fn (Builder $query) => $query->whereIn('severity', ['medium', 'high', 'critical']))
            ->when($request->has('resolved'), fn (Builder $query) => $request->boolean('resolved') ? $query->whereNotNull('resolved_at') : $query->whereNull('resolved_at'))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = '%'.$search.'%';
                $eventType = '%'.preg_replace('/[\s._-]+/u', '%', $search).'%';
                $query->where(function (Builder $query) use ($term, $eventType): void {
                    $query->whereLike('event_type', $eventType)
                        ->orWhereLike('severity', $term)
                        ->orWhereLike('ip_address', $term)
                        ->orWhereLike('user_agent', $term)
                        ->orWhereLike('location', $term)
                        ->orWhereLike('metadata', $term)
                        ->orWhereHas('user', fn (Builder $user) => $user->whereLike('name', $term)->orWhereLike('email', $term));
                });
            })
            ->when($request->boolean('prioritize_severity'), fn (Builder $query) => $query->orderByRaw("case severity when 'critical' then 1 when 'high' then 2 when 'medium' then 3 else 4 end"))
            ->orderBy('created_at', $this->sortDirection($request))
            ->orderBy('id', $this->sortDirection($request));

        return $this->paginatedResponse(
            'Security events retrieved.',
            $query->paginate($this->perPage($request)),
            SecurityEventResource::class,
            $request,
        );
    }

    public function export(Request $request): Response
    {
        $validated = $request->validate([
            'format' => ['nullable', 'in:csv,pdf'],
            'date_range' => ['required', 'in:last-7-days,last-30-days,this-month,custom'],
            'start_date' => ['required_if:date_range,custom', 'nullable', 'date'],
            'end_date' => ['required_if:date_range,custom', 'nullable', 'date', 'after_or_equal:start_date'],
            'include_summary' => ['nullable', 'boolean'],
            'include_alerts' => ['nullable', 'boolean'],
            'include_login_activity' => ['nullable', 'boolean'],
            'include_active_sessions' => ['nullable', 'boolean'],
            'include_security_events' => ['nullable', 'boolean'],
            'include_failed_logins' => ['nullable', 'boolean'],
            'include_permission_changes' => ['nullable', 'boolean'],
        ]);
        $sections = collect([
            'summary', 'alerts', 'login_activity', 'active_sessions',
            'security_events', 'failed_logins', 'permission_changes',
        ])->filter(fn (string $section): bool => $request->boolean('include_'.$section));
        if ($sections->isEmpty()) {
            throw ValidationException::withMessages(['sections' => ['Select at least one report section.']]);
        }

        $format = $validated['format'] ?? 'csv';
        $filename = 'rikms-security-report-'.now()->toDateString().'.'.$format;
        $report = $this->reportSections($request, $sections->all());
        $audit = fn () => AuditLogger::record($request, 'security_report.exported', metadata: [
            'date_range' => $validated['date_range'],
            'sections' => $sections->values()->all(),
            'format' => $format,
        ]);

        if ($format === 'pdf') {
            $response = $this->renderPdf($report, $validated, $filename);
            $audit();

            return $response;
        }

        $audit();

        return response()->streamDownload(function () use ($report): void {
            $handle = fopen('php://output', 'w');

            foreach ($report as $index => [$title, $headings, $rows]) {
                if ($index > 0 || $title !== 'SECURITY SUMMARY') {
                    fputcsv($handle, [], escape: '');
                }
                fputcsv($handle, [$title], escape: '');
                fputcsv($handle, $headings, escape: '');
                foreach ($rows as $row) {
                    fputcsv($handle, CsvExport::row($row), escape: '');
                }
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    private function renderPdf(Generator $report, array $filters, string $filename): Response
    {
        $sections = [];
        $rowCount = 0;
        foreach ($report as [$title, $headings, $rows]) {
            $records = [];
            foreach ($rows as $row) {
                if (++$rowCount > 500) {
                    throw ValidationException::withMessages([
                        'format' => ['PDF reports support up to 500 rows. Select a shorter date range, fewer sections, or CSV.'],
                    ]);
                }
                $records[] = $row;
            }
            $sections[] = ['title' => $title, 'headings' => $headings, 'rows' => $records];
        }

        $range = match ($filters['date_range']) {
            'last-7-days' => 'Last 7 days',
            'last-30-days' => 'Last 30 days',
            'this-month' => 'This month',
            'custom' => $filters['start_date'].' to '.$filters['end_date'],
        };

        $options = new Options(['defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false]);
        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('reports.admin.security', [
            'sections' => $sections,
            'range' => $range,
            'generatedAt' => now(),
        ])->render());
        $pdf->setPaper('a4', 'landscape');
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $canvas->page_text(745, 565, '{PAGE_NUM} / {PAGE_COUNT}', $pdf->getFontMetrics()->getFont('DejaVu Sans'), 8, [0.27, 0.33, 0.4]);

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function reportSections(Request $request, array $sections): Generator
    {
        foreach ($sections as $section) {
            if ($section === 'summary') {
                yield ['SECURITY SUMMARY', ['metric', 'value'], collect($this->securitySummaryData())->map(fn ($value, $metric) => [$metric, $value])];

                continue;
            }
            if ($section === 'active_sessions') {
                yield ['ACTIVE ADMIN SESSIONS', ['user', 'role', 'ip_address', 'device', 'last_activity'], $this->sessionReportRows()];

                continue;
            }
            if ($section === 'permission_changes') {
                $logs = $this->auditLogDateQuery($request)->where('event', 'like', 'rbac.%')
                    ->with('user')->latest('created_at')->latest('id')->lazy(200);
                yield ['RBAC AND PERMISSION CHANGES', ['id', 'event', 'actor', 'created_at'],
                    $logs->map(fn (AuditLog $log) => [$log->id, $log->event, $log->user?->name, $log->created_at?->toISOString()])];

                continue;
            }

            $query = $this->securityEventDateQuery($request);
            $title = match ($section) {
                'alerts' => 'SECURITY ALERTS',
                'login_activity' => 'LOGIN ACTIVITY',
                'failed_logins' => 'FAILED LOGIN ATTEMPTS',
                'security_events' => 'SECURITY EVENTS',
            };
            if ($section === 'alerts') {
                $query->whereNull('resolved_at')->whereIn('severity', ['medium', 'high', 'critical']);
            }
            if (in_array($section, ['login_activity', 'failed_logins'], true)) {
                $query->where('event_type', 'like', '%login%');
            }
            if ($section === 'failed_logins') {
                $query->where('event_type', 'like', '%failed%');
            }

            $events = $query->latest('created_at')->latest('id')->lazy(200);
            yield [$title, ['id', 'event_type', 'severity', 'ip_address', 'acknowledged_at', 'resolved_at', 'created_at'],
                $events->map(fn (SecurityEvent $event) => [
                    $event->id, $event->event_type, $event->severity, $event->ip_address,
                    $event->acknowledged_at?->toISOString(), $event->resolved_at?->toISOString(), $event->created_at?->toISOString(),
                ])];
        }
    }

    private function sessionReportRows(): Generator
    {
        $sessions = $this->adminSessionRows();
        $users = User::query()->with('roles')->whereIn('id', $sessions->pluck('user_id'))->get()->keyBy('id');
        foreach ($sessions as $session) {
            $user = $users->get($session->user_id);
            $role = $user?->isSuperAdmin() ? 'Super Admin' : ($user?->isAgencyAdmin() ? 'Agency Admin' : 'Custom Admin');

            yield [$user?->name, $role, $session->ip_address, $session->user_agent, now()->setTimestamp((int) $session->last_activity)->toISOString()];
        }
    }

    public function show(Request $request, SecurityEvent $securityEvent): JsonResponse
    {
        return ApiResponse::success(
            'Security event retrieved.',
            (new SecurityEventResource($securityEvent->load(['user', 'agency'])))->resolve($request),
        );
    }

    public function sessions(Request $request): JsonResponse
    {
        $sessionRows = $this->adminSessionRows();

        $users = User::query()
            ->with('roles')
            ->whereIn('id', $sessionRows->pluck('user_id')->filter()->unique())
            ->get()
            ->keyBy('id');

        $data = $sessionRows
            ->filter(function ($session) use ($users): bool {
                $user = $users->get($session->user_id);

                return (bool) ($user?->isSuperAdmin() || $user?->isAgencyAdmin() || $user?->canAccessAdminPortal());
            })
            ->map(function ($session) use ($users): array {
                $user = $users->get($session->user_id);
                $lastActivity = now()->setTimestamp((int) $session->last_activity);

                return [
                    'id' => $session->id,
                    'user' => $user?->name ?? $user?->email ?? 'Unknown user',
                    'role' => $user?->isSuperAdmin() ? 'Super Admin' : ($user?->isAgencyAdmin() ? 'Agency Admin' : 'Custom Admin'),
                    'device' => $session->user_agent ?? 'Unknown device',
                    'ip_address' => $session->ip_address ?? '',
                    'last_activity' => $lastActivity->toISOString(),
                    'status' => $lastActivity->diffInMinutes(now()) > 15 ? 'idle' : 'active',
                ];
            })
            ->values();

        return ApiResponse::success('Admin sessions retrieved.', $data);
    }

    private function adminUsersQuery(): Builder
    {
        return User::query()
            ->where('status', 'active')
            ->whereNull('archived_at')
            ->whereHas('roles', fn (Builder $query) => $query
                ->where('roles.is_active', true)
                ->where(function (Builder $query): void {
                    $query->whereIn('roles.slug', ['super_admin', 'agency_admin'])
                        ->orWhere(function (Builder $query): void {
                            $query->where('roles.slug', '!=', 'agency_admin')
                                ->whereHas('permissions');
                        });
                }));
    }

    private function securitySummaryData(): array
    {
        $adminUsers = $this->adminUsersQuery();

        return [
            'mfa_enabled_admin_accounts' => (clone $adminUsers)->whereNotNull('two_factor_confirmed_at')->count(),
            'mfa_eligible_admin_accounts' => (clone $adminUsers)->count(),
            'failed_login_attempts_last_24_hours' => SecurityEvent::query()->where('event_type', 'like', '%login%')->where('event_type', 'like', '%failed%')->where('created_at', '>=', now()->subDay())->count(),
            'locked_accounts_requiring_review' => SecurityEvent::query()->where('event_type', 'like', '%locked%')->whereNull('resolved_at')->count(),
            'active_admin_sessions' => $this->adminSessionRows()->where('last_activity', '>=', now()->subMinutes(15)->timestamp)->count(),
            'unresolved_security_alerts' => SecurityEvent::query()->whereNull('resolved_at')->whereIn('severity', ['medium', 'high', 'critical'])->count(),
        ];
    }

    private function securityEventDateQuery(Request $request): Builder
    {
        return $this->applyDateRange(SecurityEvent::query(), $request);
    }

    private function auditLogDateQuery(Request $request): Builder
    {
        return $this->applyDateRange(AuditLog::query(), $request);
    }

    private function applyDateRange(Builder $query, Request $request): Builder
    {
        return match ($request->query('date_range')) {
            'last-7-days' => $query->whereBetween('created_at', [now()->subDays(6)->startOfDay(), now()->endOfDay()]),
            'last-30-days' => $query->whereBetween('created_at', [now()->subDays(29)->startOfDay(), now()->endOfDay()]),
            'this-month' => $query->whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()]),
            'custom' => $query
                ->when($request->date('start_date'), fn (Builder $query, $date) => $query->where('created_at', '>=', $date->startOfDay()))
                ->when($request->date('end_date'), fn (Builder $query, $date) => $query->where('created_at', '<=', $date->endOfDay())),
            default => $query,
        };
    }

    private function adminSessionRows()
    {
        if (config('session.driver') !== 'database' || ! Schema::hasTable(config('session.table', 'sessions'))) {
            return collect();
        }

        $adminUserIds = $this->adminUsersQuery()->pluck('id');
        $sessionRows = DB::table(config('session.table', 'sessions'))
            ->whereIn('user_id', $adminUserIds)
            ->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime', 120))->timestamp)
            ->orderByDesc('last_activity')
            ->get();

        return $sessionRows->values();
    }

    public function revokeSession(Request $request, string $sessionId): JsonResponse
    {
        if (config('session.driver') !== 'database') {
            return ApiResponse::error('Session revocation requires the database session driver.', [], 409);
        }

        if (! Schema::hasTable(config('session.table', 'sessions'))) {
            return ApiResponse::error('Session storage is not available.', [], 409);
        }

        if ($request->hasSession() && $sessionId === $request->session()->getId()) {
            return ApiResponse::error('The current session cannot be revoked from this panel.', [
                'session' => ['Sign out to end your current session.'],
            ], 422);
        }

        $session = DB::table(config('session.table', 'sessions'))
            ->where('id', $sessionId)
            ->first();

        if (! $session || ! $session->user_id) {
            return ApiResponse::error('Admin session was not found.', [], 404);
        }

        $targetUser = User::query()
            ->with('roles')
            ->whereKey($session->user_id)
            ->first();

        if (! $targetUser || (! $targetUser->isSuperAdmin() && ! $targetUser->isAgencyAdmin() && ! $targetUser->canAccessAdminPortal())) {
            return ApiResponse::error('Admin session was not found.', [], 404);
        }

        if ($targetUser->isSuperAdmin() && ! $request->user()->isSuperAdmin()) {
            return ApiResponse::error('Only a super admin can revoke a super admin session.', [], 403);
        }

        $deleted = DB::transaction(function () use ($request, $sessionId, $targetUser): int {
            $deleted = DB::table(config('session.table', 'sessions'))
                ->where('id', $sessionId)
                ->where('user_id', $targetUser->id)
                ->delete();

            if ($deleted) {
                $this->audit->record($request, 'admin_session.revoked', $targetUser, null, [
                    'session_id_hash' => hash('sha256', $sessionId),
                ], agencyId: $targetUser->agency_id);
            }

            return $deleted;
        });

        if (! $deleted) {
            return ApiResponse::error('Admin session was not found.', [], 404);
        }

        SecurityEventLogger::record($request, 'session.revoked', $targetUser, 'medium', [
            'session_id_hash' => hash('sha256', $sessionId),
            'revoked_by' => $request->user()?->id,
            'revocation_scope' => 'admin_security_center',
        ]);

        return ApiResponse::success('Admin session revoked.', [
            'id' => $sessionId,
            'revoked_at' => now()->toISOString(),
        ]);
    }

    public function acknowledge(Request $request, SecurityEvent $securityEvent): JsonResponse
    {
        $securityEvent = DB::transaction(function () use ($request, $securityEvent): SecurityEvent {
            $event = SecurityEvent::query()->lockForUpdate()->findOrFail($securityEvent->id);
            if ($event->resolved_at || $event->acknowledged_at) {
                throw ValidationException::withMessages(['event' => ['Only an open event can be acknowledged.']]);
            }
            $oldValues = $event->only(['acknowledged_at', 'acknowledged_by']);
            $event->forceFill(['acknowledged_at' => now(), 'acknowledged_by' => $request->user()->id])->save();
            $this->audit->record($request, 'security_event.acknowledged', $event, $oldValues, $event->only(['acknowledged_at', 'acknowledged_by']), agencyId: $event->agency_id);

            return $event;
        });

        return ApiResponse::success(
            'Security event acknowledged.',
            (new SecurityEventResource($securityEvent->load(['user', 'agency'])))->resolve($request),
        );
    }

    public function resolve(Request $request, SecurityEvent $securityEvent): JsonResponse
    {
        $securityEvent = DB::transaction(function () use ($request, $securityEvent): SecurityEvent {
            $event = SecurityEvent::query()->lockForUpdate()->findOrFail($securityEvent->id);
            if ($event->resolved_at) {
                throw ValidationException::withMessages(['event' => ['This security event is already resolved.']]);
            }
            $oldValues = $event->only(['resolved_at', 'resolved_by', 'acknowledged_at', 'acknowledged_by']);
            $event->forceFill([
                'resolved_at' => now(), 'resolved_by' => $request->user()->id,
                'acknowledged_at' => $event->acknowledged_at ?? now(),
                'acknowledged_by' => $event->acknowledged_by ?? $request->user()->id,
            ])->save();
            $this->audit->record($request, 'security_event.resolved', $event, $oldValues, $event->only(['resolved_at', 'resolved_by', 'acknowledged_at', 'acknowledged_by']), agencyId: $event->agency_id);

            return $event;
        });

        return ApiResponse::success(
            'Security event resolved.',
            (new SecurityEventResource($securityEvent->load(['user', 'agency'])))->resolve($request),
        );
    }

    public function reopen(Request $request, SecurityEvent $securityEvent): JsonResponse
    {
        $securityEvent = DB::transaction(function () use ($request, $securityEvent): SecurityEvent {
            $event = SecurityEvent::query()->lockForUpdate()->findOrFail($securityEvent->id);
            if (! $event->resolved_at) {
                throw ValidationException::withMessages(['event' => ['Only a resolved security event can be reopened.']]);
            }
            $oldValues = $event->only(['resolved_at', 'resolved_by', 'acknowledged_at', 'acknowledged_by']);
            $event->forceFill(['resolved_at' => null, 'resolved_by' => null, 'acknowledged_at' => null, 'acknowledged_by' => null])->save();
            $this->audit->record($request, 'security_event.reopened', $event, $oldValues, $event->only(['resolved_at', 'resolved_by', 'acknowledged_at', 'acknowledged_by']), agencyId: $event->agency_id);

            return $event;
        });

        return ApiResponse::success(
            'Security event reopened.',
            (new SecurityEventResource($securityEvent->load(['user', 'agency'])))->resolve($request),
        );
    }
}
