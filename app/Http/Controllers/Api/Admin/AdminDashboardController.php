<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccessRequest;
use App\Models\Agency;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\Research;
use App\Models\ResearchApproval;
use App\Models\ResearchFile;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\AuditLogger;
use App\Support\Statuses;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

class AdminDashboardController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        return ApiResponse::success(
            'Admin dashboard loaded successfully.',
            $this->dashboardData($request),
        );
    }

    public function export(Request $request): Response
    {
        $data = $this->dashboardData($request);

        AuditLogger::record(
            $request,
            'report.exported',
            metadata: ['report' => 'system-dashboard', 'format' => 'pdf'],
        );

        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);

        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('reports.admin.system-dashboard', [
            'data' => $data,
            'generatedAt' => now(),
        ])->render());
        $pdf->setPaper('a4', 'landscape');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="rikms-system-report-'.now()->format('Y-m-d').'.pdf"',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function dashboardData(Request $request): array
    {
        $agencies = $this->query(Agency::class)?->current();
        $users = $this->query(User::class);
        $research = $this->query(Research::class);
        $researchApprovals = $this->query(ResearchApproval::class);
        $accessRequests = $this->query(AccessRequest::class);
        $researchFiles = $this->query(ResearchFile::class);
        $notifications = $this->query(Notification::class);
        $securityEvents = $this->query(SecurityEvent::class);
        $user = $request->user();
        $canViewSecurity = $user->hasPermission('security.view');
        $canViewModeration = $user->hasPermission('research_moderation.view');

        $submittedResearch = $this->countWhere($research, 'status', Statuses::RESEARCH_SUBMITTED);
        $underReviewResearch = $this->countWhere($research, 'status', Statuses::RESEARCH_UNDER_REVIEW);
        $fileCount = $this->count($researchFiles);
        $securityStatus = $canViewSecurity ? [
            ...$this->adminMfaCounts(),
            'recent_failed_logins' => $this->recentFailedLoginCount($securityEvents),
            'locked_accounts' => $this->lockedAccountCount($securityEvents),
            'security_alerts' => $this->countWhereNull($securityEvents, 'resolved_at'),
        ] : null;

        return [
            'metrics' => [
                'total_agencies' => $this->count($agencies),
                'active_agencies' => $this->countWhere($agencies, 'status', 'active'),
                'inactive_agencies' => $this->countWhere($agencies, 'status', 'inactive'),
                'total_users' => $this->count($users),
                'active_users' => $this->countWhere($users, 'status', 'active'),
                'agency_admin_users' => $this->userRoleCount('agency_admin'),
                'super_admin_users' => $this->userRoleCount('super_admin'),
                'total_research' => $this->count($research),
                'draft_research' => $this->countWhere($research, 'status', Statuses::RESEARCH_DRAFT),
                'submitted_research' => $submittedResearch,
                'under_review_research' => $underReviewResearch,
                'approved_research' => $this->countWhere($research, 'status', 'approved'),
                'published_research' => $this->countWhere($research, 'status', Statuses::RESEARCH_PUBLISHED),
                'archived_research' => $this->countWhere($research, 'status', Statuses::RESEARCH_ARCHIVED),
                'total_access_requests' => $this->count($accessRequests),
                'approved_access_requests' => $this->countWhere($accessRequests, 'status', 'approved'),
                'denied_access_requests' => $this->countWhere($accessRequests, 'status', 'denied'),
                'pending_access_requests' => $this->countWhere($accessRequests, 'status', Statuses::ACCESS_REQUEST_PENDING),
                ...($canViewModeration ? [
                    'pending_research_approvals' => $this->countWhere($researchApprovals, 'status', 'pending'),
                    'pending_moderation_count' => $submittedResearch + $underReviewResearch,
                ] : []),
                'total_uploads' => $fileCount,
                'total_files' => $fileCount,
                'unread_notifications_count' => $this->unreadNotificationsCount($notifications, $request),
                ...($securityStatus === null ? [] : [
                    'total_security_events' => $this->count($securityEvents),
                    'unresolved_security_events' => $securityStatus['security_alerts'],
                    'recent_failed_logins' => $securityStatus['recent_failed_logins'],
                    'locked_accounts' => $securityStatus['locked_accounts'],
                    'mfa_enabled_users' => $securityStatus['mfa_enabled_accounts'],
                    'mfa_eligible_users' => $securityStatus['mfa_eligible_accounts'],
                ]),
            ],
            'recent_audit_logs' => $user->hasPermission('audit_logs.view') ? $this->recentAuditLogs() : [],
            'pending_moderation_items' => $canViewModeration ? $this->pendingModerationItems() : [],
            'research_by_agency' => $this->researchByAgency(),
            'research_uploads_by_year' => $this->researchUploadsByYear($researchFiles),
            'security_status' => $securityStatus,
        ];
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function query(string $model): ?Builder
    {
        $instance = new $model;

        if (! Schema::hasTable($instance->getTable())) {
            return null;
        }

        return $model::query();
    }

    private function count(?Builder $query): int
    {
        return $query ? (clone $query)->count() : 0;
    }

    private function countWhere(?Builder $query, string $column, mixed $value): int
    {
        if (! $this->hasColumn($query, $column)) {
            return 0;
        }

        return (clone $query)->where($column, $value)->count();
    }

    private function countWhereNull(?Builder $query, string $column): int
    {
        if (! $this->hasColumn($query, $column)) {
            return 0;
        }

        return (clone $query)->whereNull($column)->count();
    }

    private function hasColumn(?Builder $query, string $column): bool
    {
        if (! $query) {
            return false;
        }

        return Schema::hasColumn($query->getModel()->getTable(), $column);
    }

    private function userRoleCount(string $role): int
    {
        $users = $this->query(User::class);

        if (! $users || ! Schema::hasColumn('users', 'role')) {
            return 0;
        }

        return $users
            ->where(function (Builder $query) use ($role): void {
                $query->where('role', $role);

                if (Schema::hasTable('roles') && Schema::hasTable('role_user')) {
                    $query->orWhereHas('roles', fn (Builder $query) => $query->where('slug', $role));
                }
            })
            ->count();
    }

    private function unreadNotificationsCount(?Builder $notifications, Request $request): int
    {
        if (! $notifications) {
            return 0;
        }

        $query = (clone $notifications)->where(function (Builder $query) use ($request): void {
            $query->where('user_id', $request->user()->id)
                ->orWhere(function (Builder $query): void {
                    $query->whereNull('user_id')->whereNull('agency_id');
                });
        });

        return $query
            ->visibleTo($request->user()->id)
            ->unreadBy($request->user()->id)
            ->count();
    }

    /** @return array{mfa_enabled_accounts: int, mfa_eligible_accounts: int} */
    private function adminMfaCounts(): array
    {
        $query = $this->query(User::class);
        $enabled = 0;
        $eligible = 0;

        if ($query) {
            $candidates = $query->where('status', Statuses::USER_ACTIVE)
                ->whereNull('archived_at')
                ->where(fn (Builder $query) => $query->has('roles')->orHas('directPermissions'))
                ->with('roles.permissions')
                ->lazyById();

            foreach ($candidates as $user) {
                if (! $user->isAgencyAdmin() && ! $user->canAccessAdminPortal()) {
                    continue;
                }

                $eligible++;
                if ($user->hasEnabledTwoFactorAuthentication()) {
                    $enabled++;
                }
            }
        }

        return ['mfa_enabled_accounts' => $enabled, 'mfa_eligible_accounts' => $eligible];
    }

    private function recentFailedLoginCount(?Builder $securityEvents): int
    {
        if (! $securityEvents || ! $this->hasColumn($securityEvents, 'created_at')) {
            return 0;
        }

        return (clone $securityEvents)
            ->where('event_type', 'like', '%failed%')
            ->where('created_at', '>=', now()->subDay())
            ->count();
    }

    private function lockedAccountCount(?Builder $securityEvents): int
    {
        if (! $securityEvents) {
            return 0;
        }

        return (clone $securityEvents)
            ->where('event_type', 'like', '%locked%')
            ->whereNull('resolved_at')
            ->whereNotNull('user_id')
            ->distinct('user_id')
            ->count('user_id');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recentAuditLogs(): array
    {
        $query = $this->query(AuditLog::class);

        if (! $query) {
            return [];
        }

        return $query
            ->with(['user:id,name', 'agency:id,name,short_name'])
            ->latest('created_at')
            ->limit(5)
            ->get()
            ->map(fn (AuditLog $log): array => [
                'id' => $log->id,
                'event' => $log->event,
                'user_id' => $log->user_id,
                'agency_id' => $log->agency_id,
                'auditable_type' => $log->auditable_type,
                'auditable_id' => $log->auditable_id,
                'target' => $log->metadata['target'] ?? class_basename((string) $log->auditable_type ?: 'System record'),
                'user' => $log->user ? [
                    'id' => $log->user->id,
                    'name' => $log->user->name,
                ] : null,
                'agency' => $log->agency ? [
                    'id' => $log->agency->id,
                    'name' => $log->agency->name,
                    'short_name' => $log->agency->short_name,
                ] : null,
                'created_at' => $log->created_at?->toISOString(),
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function pendingModerationItems(): array
    {
        $query = $this->query(Research::class);

        if (! $query) {
            return [];
        }

        return $query
            ->with('agency:id,name,short_name')
            ->whereIn('status', [Statuses::RESEARCH_SUBMITTED, Statuses::RESEARCH_UNDER_REVIEW])
            ->latest()
            ->limit(5)
            ->get()
            ->map(fn (Research $research): array => [
                'id' => 'research-'.$research->id,
                'title' => $research->title,
                'agency' => $research->agency?->short_name ?: $research->agency?->name ?: 'Unassigned agency',
                'issue_type' => 'research-review',
                'severity' => $research->status === Statuses::RESEARCH_UNDER_REVIEW ? 'high' : 'medium',
                'status_label' => str($research->status)->replace('_', ' ')->title()->toString(),
            ])
            ->all();
    }

    /**
     * @return array<int, array{agency: string, count: int}>
     */
    private function researchByAgency(): array
    {
        $query = $this->query(Agency::class);

        if (! $query || ! Schema::hasTable('research')) {
            return [];
        }

        return $query
            ->current()
            ->withCount('research')
            ->orderByDesc('research_count')
            ->limit(8)
            ->get()
            ->map(fn (Agency $agency): array => [
                'agency' => $agency->short_name ?: $agency->name,
                'count' => (int) $agency->research_count,
            ])
            ->all();
    }

    /**
     * @return array<int, array{year: int, count: int}>
     */
    private function researchUploadsByYear(?Builder $query): array
    {
        if (! $query || ! $this->hasColumn($query, 'uploaded_at')) {
            return [];
        }

        $uploadYear = $query->getModel()->getConnection()->getDriverName() === 'sqlite'
            ? "strftime('%Y', uploaded_at)"
            : 'extract(year from uploaded_at)';

        return $query
            ->whereNotNull('uploaded_at')
            ->selectRaw("$uploadYear as upload_year, count(*) as aggregate")
            ->groupByRaw($uploadYear)
            ->orderBy('upload_year')
            ->get()
            ->map(fn (ResearchFile $record): array => [
                'year' => (int) $record->upload_year,
                'count' => (int) $record->aggregate,
            ])
            ->all();
    }
}
