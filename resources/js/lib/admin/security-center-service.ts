import { fetchApi } from '@/lib/api-client';
import { downloadResponseFile } from '@/lib/download-file';
import type {
    AdminSession,
    GeneratedSecurityReport,
    LoginActivity,
    QueueHealth,
    SecurityAlert,
    SecurityEvent,
    SecurityReportExportOptions,
    SecuritySummary,
} from '@/types/security-center';

type ApiSecurityEvent = {
    id: number;
    event_type: string;
    severity: 'low' | 'medium' | 'high' | 'critical';
    ip_address?: string | null;
    user_agent?: string | null;
    location?: string;
    metadata?: Record<string, unknown>;
    resolved_at?: string | null;
    acknowledged_at?: string | null;
    user?: { name?: string; email?: string; role?: string };
    created_at?: string;
};

type ApiAdminSession = {
    id: string;
    user: string;
    role: AdminSession['role'];
    device: string;
    ip_address: string;
    last_activity: string;
    status: AdminSession['status'];
};

type ApiSecuritySummary = {
    mfa_enabled_admin_accounts: number;
    mfa_eligible_admin_accounts: number;
    failed_login_attempts: number;
    locked_accounts: number;
    active_admin_sessions: number;
    security_alerts: number;
    high_priority_alerts: number;
};

type ApiQueueHealth = {
    queue_connection: string;
    pending_jobs: number;
    failed_jobs: number;
    oldest_pending_job_age_minutes: number | null;
    status: QueueHealth['status'];
};

function title(value: string) {
    return value
        .replace(/[._-]+/g, ' ')
        .replace(/\b\w/g, (match) => match.toUpperCase());
}

function eventType(value: string): SecurityEvent['type'] {
    const type = value.replace(/[._]/g, '-');

    if (type === 'login-failed') {
        return 'login-failed';
    }

    if (type === 'account-locked') {
        return 'account-locked';
    }

    if (type === 'password-reset') {
        return 'password-reset';
    }

    if (type.startsWith('rbac-')) {
        return 'rbac-updated';
    }

    if (type === 'policy-updated') {
        return 'policy-updated';
    }

    if (type === 'session-timeout-updated') {
        return 'session-timeout-updated';
    }

    if (type === 'admin-created') {
        return 'admin-created';
    }

    return type === 'login-success' ? 'login-success' : 'other';
}

function toAlert(event: ApiSecurityEvent): SecurityAlert {
    return {
        id: String(event.id),
        title: title(event.event_type),
        description: String(
            event.metadata?.description ??
                event.metadata?.message ??
                title(event.event_type),
        ),
        severity: event.severity,
        status: event.resolved_at
            ? 'resolved'
            : event.acknowledged_at
              ? 'acknowledged'
              : 'open',
        timestamp: event.created_at ?? '',
        source: String(event.metadata?.source ?? 'Security Center'),
        affectedUser: event.user?.name ?? event.user?.email,
        affectedResource: String(event.metadata?.resource ?? ''),
        sourceIp: event.ip_address ?? String(event.metadata?.ip_address ?? ''),
        device: event.user_agent ?? String(event.metadata?.user_agent ?? ''),
        recommendedAction: String(
            event.metadata?.recommended_action ??
                'Review the event and resolve it when verified.',
        ),
    };
}

function toTimelineEvent(event: ApiSecurityEvent): SecurityEvent {
    return {
        id: String(event.id),
        title: title(event.event_type),
        description: String(
            event.metadata?.description ??
                event.metadata?.message ??
                title(event.event_type),
        ),
        timestamp: event.created_at ?? '',
        severity: event.severity,
        actor: event.user?.name ?? 'System',
        type: eventType(event.event_type),
    };
}

export type SecurityPage<T> = { rows: T[]; total: number; lastPage: number };
export type SecurityPageQuery = {
    page: number;
    perPage: number;
    search: string;
    signal?: AbortSignal;
};

async function loadEvents<T>(
    { page, perPage, search, signal }: SecurityPageQuery,
    filters: Record<string, string>,
    map: (event: ApiSecurityEvent) => T,
): Promise<SecurityPage<T>> {
    const params = new URLSearchParams({
        page: String(page),
        per_page: String(perPage),
        search,
        ...filters,
    });
    const { data, meta } = await fetchApi<
        ApiSecurityEvent[],
        { pagination: { last_page: number; total: number } }
    >(`/api/admin/security/events?${params}`, { signal });

    return {
        rows: data.map(map),
        total: meta.pagination.total,
        lastPage: meta.pagination.last_page,
    };
}

export async function getSecuritySummary(): Promise<SecuritySummary> {
    const response = await fetchApi<ApiSecuritySummary>(
        '/api/admin/security/summary',
    );
    const summary = response.data;

    return {
        mfaEnabledAdminAccounts: summary.mfa_enabled_admin_accounts,
        mfaEligibleAdminAccounts: summary.mfa_eligible_admin_accounts,
        failedLoginAttempts: summary.failed_login_attempts,
        lockedAccounts: summary.locked_accounts,
        activeAdminSessions: summary.active_admin_sessions,
        securityAlerts: summary.security_alerts,
        highPriorityAlerts: summary.high_priority_alerts,
    };
}

export async function getQueueHealth(): Promise<QueueHealth> {
    const response = await fetchApi<ApiQueueHealth>(
        '/api/admin/security/queue-health',
    );

    return {
        queueConnection: response.data.queue_connection,
        pendingJobs: response.data.pending_jobs,
        failedJobs: response.data.failed_jobs,
        oldestPendingJobAgeMinutes:
            response.data.oldest_pending_job_age_minutes,
        status: response.data.status,
    };
}

export function getSecurityAlerts(
    query: SecurityPageQuery,
    status: 'unresolved' | 'resolved' | 'all',
) {
    const filters: Record<string, string> = {
        alerts: 'true',
        prioritize_severity: 'true',
    };

    if (status !== 'all') {
        filters.resolved = String(status === 'resolved');
    }

    return loadEvents(query, filters, toAlert);
}

export async function acknowledgeSecurityAlert(id: string) {
    const response = await fetchApi<ApiSecurityEvent>(
        `/api/admin/security/events/${id}/acknowledge`,
        { method: 'POST' },
    );

    return toAlert(response.data);
}

export async function resolveSecurityAlert(id: string) {
    const response = await fetchApi<ApiSecurityEvent>(
        `/api/admin/security/events/${id}/resolve`,
        { method: 'POST' },
    );

    return toAlert(response.data);
}

export async function reopenSecurityAlert(id: string) {
    const response = await fetchApi<ApiSecurityEvent>(
        `/api/admin/security/events/${id}/reopen`,
        { method: 'POST' },
    );

    return toAlert(response.data);
}

export function getLoginActivity(query: SecurityPageQuery) {
    return loadEvents<LoginActivity>(query, { category: 'login' }, (event) => ({
        id: String(event.id),
        user: event.user?.name ?? 'Unknown',
        role:
            event.user?.role === 'super_admin'
                ? 'Super Admin'
                : event.user?.role === 'agency_admin'
                  ? 'Agency Admin'
                  : 'Unknown',
        ipAddress: event.ip_address ?? String(event.metadata?.ip_address ?? ''),
        location: event.location ?? 'Unknown',
        device: event.user_agent ?? String(event.metadata?.user_agent ?? ''),
        loginTime: event.created_at ?? '',
        status: event.event_type.includes('failed') ? 'failed' : 'success',
    }));
}

export async function getActiveAdminSessions(): Promise<AdminSession[]> {
    const response = await fetchApi<ApiAdminSession[]>(
        '/api/admin/security/sessions',
    );

    return response.data.map((session) => ({
        id: session.id,
        user: session.user,
        role: session.role,
        device: session.device,
        ipAddress: session.ip_address,
        lastActivity: session.last_activity,
        status: session.status,
    }));
}

export async function revokeAdminSession(id: string) {
    const response = await fetchApi<{ id: string; revoked_at: string }>(
        `/api/admin/security/sessions/${id}`,
        { method: 'DELETE' },
    );

    return {
        id: response.data.id,
        revokedAt: response.data.revoked_at,
    };
}

export function getSecurityEvents(query: SecurityPageQuery) {
    return loadEvents(query, {}, toTimelineEvent);
}

export async function exportSecurityReport(
    options: SecurityReportExportOptions,
): Promise<GeneratedSecurityReport> {
    const params = new URLSearchParams();
    const expectedType =
        options.format === 'pdf' ? 'application/pdf' : 'text/csv';

    params.set('format', options.format);
    params.set('date_range', options.dateRange);

    if (options.startDate) {
        params.set('start_date', options.startDate);
    }

    if (options.endDate) {
        params.set('end_date', options.endDate);
    }

    const sections = {
        summary: options.includeSummary,
        alerts: options.includeAlerts,
        login_activity: options.includeLoginActivity,
        active_sessions: options.includeActiveSessions,
        security_events: options.includeSecurityEvents,
        failed_logins: options.includeFailedLogins,
        permission_changes: options.includePermissionChanges,
    };

    for (const [section, included] of Object.entries(sections)) {
        if (included) {
            params.set(`include_${section}`, '1');
        }
    }

    const response = await fetch(
        `/api/admin/security/export?${params.toString()}`,
        {
            credentials: 'same-origin',
            headers: {
                Accept: `application/json, ${expectedType}`,
                'X-Requested-With': 'XMLHttpRequest',
            },
        },
    );

    if (response.status === 401 || response.status === 419) {
        throw new Error(
            'Your sign-in session has expired. Sign in again and retry the export.',
        );
    }

    if (response.redirected) {
        throw new Error(
            'The export was redirected. Refresh the Security Center and check your sign-in before retrying.',
        );
    }

    const contentType = response.headers
        .get('Content-Type')
        ?.split(';', 1)[0]
        .trim()
        .toLowerCase();

    if (response.status === 422 && contentType === 'application/json') {
        const payload = await response.json().catch(() => null);

        throw new Error(
            payload?.errors?.format?.[0] ??
                'Check the report date range and selected sections.',
        );
    }

    if (!response.ok) {
        throw new Error('Unable to export security report.');
    }

    if (contentType !== expectedType) {
        throw new Error(
            `The server returned an unexpected response instead of a ${options.format.toUpperCase()} report.`,
        );
    }

    const { fileName } = await downloadResponseFile(
        response,
        `rikms-security-report-${new Date().toISOString().slice(0, 10)}.${options.format}`,
    );

    return {
        id: `security-report-${Date.now()}`,
        fileName,
        format: options.format,
        generatedAt: new Date().toISOString(),
        status: 'ready',
    };
}
