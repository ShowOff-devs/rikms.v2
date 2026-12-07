import { useCallback, useEffect, useMemo, useState } from 'react';
import { AdminLayout } from '@/components/admin/layout/AdminLayout';
import { ActiveAdminSessions } from '@/components/admin/security-center/ActiveAdminSessions';
import { ExportSecurityReportModal } from '@/components/admin/security-center/ExportSecurityReportModal';
import { LoginActivityTable } from '@/components/admin/security-center/LoginActivityTable';
import { QueueHealthPanel } from '@/components/admin/security-center/QueueHealthPanel';
import { RevokeSessionModal } from '@/components/admin/security-center/RevokeSessionModal';
import { SecurityAlertDetailsModal } from '@/components/admin/security-center/SecurityAlertDetailsModal';
import { SecurityAlertsPanel } from '@/components/admin/security-center/SecurityAlertsPanel';
import { SecurityCenterHeader } from '@/components/admin/security-center/SecurityCenterHeader';
import { SecurityEventsTimeline } from '@/components/admin/security-center/SecurityEventsTimeline';
import { SecuritySummaryCards } from '@/components/admin/security-center/SecuritySummaryCards';
import {
    acknowledgeSecurityAlert,
    exportSecurityReport,
    getActiveAdminSessions,
    getLoginActivity,
    getQueueHealth,
    getSecurityAlerts,
    getSecurityEvents,
    getSecuritySummary,
    reopenSecurityAlert,
    resolveSecurityAlert,
    revokeAdminSession,
} from '@/lib/admin/security-center-service';
import type {
    SecurityPage,
    SecurityPageQuery,
} from '@/lib/admin/security-center-service';
import { apiMessage } from '@/lib/api-client';
import type {
    AdminSession,
    QueueHealth,
    SecurityAlert,
    SecurityReportExportOptions,
    SecuritySummary,
} from '@/types/security-center';

const securityCenterRowsPerPage = 8;
const securityAlertsRowsPerPage = 6;

function matchesSearch(values: Array<string | undefined>, query: string) {
    if (!query) {
        return true;
    }

    return values.filter(Boolean).join(' ').toLowerCase().includes(query);
}

function useSecurityPage<T>(
    load: (query: SecurityPageQuery) => Promise<SecurityPage<T>>,
    search: string,
    perPage: number,
    revision = 0,
) {
    const [position, setPosition] = useState({ page: 1, search, load });
    const page =
        position.search === search && position.load === load
            ? position.page
            : 1;
    const request = useMemo(
        () => ({ load, page, perPage, revision, search }),
        [load, page, perPage, revision, search],
    );
    const [settled, setSettled] = useState<{
        request: typeof request;
        result: SecurityPage<T> | null;
    }>();
    const result = settled?.request === request ? settled.result : undefined;

    useEffect(() => {
        const { load, page, perPage, search } = request;
        const controller = new AbortController();
        load({ page, perPage, search, signal: controller.signal })
            .then((data) => {
                if (controller.signal.aborted) {
                    return;
                }

                if (page > data.lastPage) {
                    setPosition({ page: data.lastPage, search, load });

                    return;
                }

                setSettled({ request, result: data });
            })
            .catch(() => {
                if (controller.signal.aborted) {
                    return;
                }

                setSettled({ request, result: null });
            });

        return () => controller.abort();
    }, [request]);

    return {
        rows: result?.rows ?? [],
        total: result?.total ?? 0,
        lastPage: result?.lastPage ?? 1,
        loading: result === undefined,
        failed: result === null,
        page,
        setPage: (next: number) =>
            setPosition({
                page: Math.max(1, Math.min(next, result?.lastPage ?? 1)),
                search,
                load,
            }),
    };
}

export function SecurityCenterPage() {
    const [topbarSearch, setTopbarSearch] = useState('');
    const [summary, setSummary] = useState<SecuritySummary | null>(null);
    const [queueHealth, setQueueHealth] = useState<QueueHealth | null>(null);
    const [activeSessions, setActiveSessions] = useState<AdminSession[]>([]);
    const [searchQuery, setSearchQuery] = useState('');
    const [alertStatus, setAlertStatus] = useState<
        'unresolved' | 'resolved' | 'all'
    >('unresolved');
    const [alertRevision, setAlertRevision] = useState(0);
    const loadAlerts = useCallback(
        (query: SecurityPageQuery) => getSecurityAlerts(query, alertStatus),
        [alertStatus],
    );
    const alerts = useSecurityPage(
        loadAlerts,
        searchQuery,
        securityAlertsRowsPerPage,
        alertRevision,
    );
    const logins = useSecurityPage(
        getLoginActivity,
        searchQuery,
        securityCenterRowsPerPage,
    );
    const events = useSecurityPage(
        getSecurityEvents,
        searchQuery,
        securityCenterRowsPerPage,
    );
    const [isLoading, setIsLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [feedback, setFeedback] = useState<string | null>(null);
    const [selectedAlert, setSelectedAlert] = useState<SecurityAlert | null>(
        null,
    );
    const [isAlertDetailsOpen, setIsAlertDetailsOpen] = useState(false);
    const [selectedSession, setSelectedSession] = useState<AdminSession | null>(
        null,
    );
    const [isRevokeModalOpen, setIsRevokeModalOpen] = useState(false);
    const [isRevoking, setIsRevoking] = useState(false);
    const [isExportModalOpen, setIsExportModalOpen] = useState(false);
    const [isExporting, setIsExporting] = useState(false);
    const [exportError, setExportError] = useState<string | null>(null);

    useEffect(() => {
        const timer = window.setTimeout(
            () =>
                setSearchQuery(topbarSearch.trim().toLowerCase().slice(0, 200)),
            250,
        );

        return () => window.clearTimeout(timer);
    }, [topbarSearch]);

    useEffect(() => {
        let current = true;
        Promise.allSettled([
            getSecuritySummary(),
            getQueueHealth(),
            getActiveAdminSessions(),
        ]).then(([summaryResult, queueResult, sessionsResult]) => {
            if (!current) {
                return;
            }

            if (summaryResult.status === 'fulfilled') {
                setSummary(summaryResult.value);
            }

            if (queueResult.status === 'fulfilled') {
                setQueueHealth(queueResult.value);
            }

            if (sessionsResult.status === 'fulfilled') {
                setActiveSessions(sessionsResult.value);
            }

            if (
                [summaryResult, queueResult, sessionsResult].some(
                    (result) => result.status === 'rejected',
                )
            ) {
                setError('Some security center data could not be loaded.');
            }

            setIsLoading(false);
        });

        return () => {
            current = false;
        };
    }, []);

    useEffect(() => {
        if (!feedback) {
            return;
        }

        const timerId = window.setTimeout(() => {
            setFeedback(null);
        }, 3200);

        return () => window.clearTimeout(timerId);
    }, [feedback]);

    const filteredSessions = activeSessions.filter((session) =>
        matchesSearch(
            [
                session.user,
                session.role,
                session.device,
                session.ipAddress,
                session.lastActivity,
                session.status,
            ],
            searchQuery,
        ),
    );

    const handleViewAlertDetails = (alert: SecurityAlert) => {
        setSelectedAlert(alert);
        setIsAlertDetailsOpen(true);
    };

    const refreshSummary = () => {
        void getSecuritySummary()
            .then(setSummary)
            .catch(() => {
                setError('Unable to refresh the security summary.');
            });
    };

    const updateAlert = async (
        id: string,
        action: (id: string) => Promise<SecurityAlert>,
        success: string,
    ) => {
        try {
            const updated = await action(id);
            setSelectedAlert((current) =>
                current?.id === id ? updated : current,
            );
            setAlertRevision((revision) => revision + 1);
            setError(null);
            setFeedback(success);
            refreshSummary();
        } catch (caughtError) {
            setError(
                apiMessage(caughtError, 'Unable to update the security alert.'),
            );
        }
    };

    const handleAcknowledgeAlert = (id: string) =>
        updateAlert(
            id,
            acknowledgeSecurityAlert,
            'Security alert acknowledged.',
        );
    const handleResolveAlert = (id: string) =>
        updateAlert(
            id,
            resolveSecurityAlert,
            'Security alert marked resolved.',
        );
    const handleReopenAlert = (id: string) =>
        updateAlert(id, reopenSecurityAlert, 'Security alert reopened.');

    const handleOpenRevokeSession = (session: AdminSession) => {
        setSelectedSession(session);
        setIsRevokeModalOpen(true);
    };

    const handleConfirmRevokeSession = async () => {
        if (!selectedSession) {
            return;
        }

        setIsRevoking(true);

        try {
            await revokeAdminSession(selectedSession.id);
            setActiveSessions((currentSessions) =>
                currentSessions.filter(
                    (session) => session.id !== selectedSession.id,
                ),
            );
            setFeedback(`${selectedSession.user}'s session was revoked.`);
            setIsRevokeModalOpen(false);
            setSelectedSession(null);
            setError(null);
            refreshSummary();
        } catch (caughtError) {
            setError(
                apiMessage(
                    caughtError,
                    'Unable to revoke the selected session.',
                ),
            );
        } finally {
            setIsRevoking(false);
        }
    };

    const handleExport = async (options: SecurityReportExportOptions) => {
        setIsExporting(true);
        setExportError(null);

        try {
            const exportResult = await exportSecurityReport(options);
            setFeedback(`${exportResult.fileName} is ready for download.`);
            setIsExportModalOpen(false);
            setError(null);
        } catch (caughtError) {
            setExportError(
                apiMessage(
                    caughtError,
                    'Unable to export the security report.',
                ),
            );
        } finally {
            setIsExporting(false);
        }
    };

    return (
        <AdminLayout search={topbarSearch} onSearchChange={setTopbarSearch}>
            <main className="px-4 py-8 lg:px-8">
                <SecurityCenterHeader
                    onExport={() => {
                        setExportError(null);
                        setIsExportModalOpen(true);
                    }}
                />

                {(error || alerts.failed || logins.failed || events.failed) && (
                    <div className="mt-6 rounded-[10px] border border-[#fecaca] bg-[#fef2f2] px-4 py-3 text-sm text-[#b91c1c]">
                        {error ??
                            'Some security event data could not be loaded.'}
                    </div>
                )}

                {feedback && (
                    <div className="mt-6 rounded-[10px] border border-[#bbf7d0] bg-[#f0fdf4] px-4 py-3 text-sm text-[#166534]">
                        {feedback}
                    </div>
                )}

                <SecuritySummaryCards summary={summary} isLoading={isLoading} />

                <QueueHealthPanel health={queueHealth} isLoading={isLoading} />

                <SecurityAlertsPanel
                    alerts={alerts.rows}
                    isLoading={alerts.loading}
                    activeCount={summary?.securityAlerts}
                    status={alertStatus}
                    onStatusChange={setAlertStatus}
                    currentPage={alerts.page}
                    totalPages={alerts.lastPage}
                    totalResults={alerts.total}
                    rowsPerPage={securityAlertsRowsPerPage}
                    onPageChange={alerts.setPage}
                    onViewDetails={handleViewAlertDetails}
                    onAcknowledge={handleAcknowledgeAlert}
                    onResolve={handleResolveAlert}
                    onReopen={handleReopenAlert}
                />

                <LoginActivityTable
                    activity={logins.rows}
                    isLoading={logins.loading}
                    currentPage={logins.page}
                    totalPages={logins.lastPage}
                    totalResults={logins.total}
                    rowsPerPage={securityCenterRowsPerPage}
                    onPageChange={logins.setPage}
                />

                <ActiveAdminSessions
                    sessions={filteredSessions}
                    isLoading={isLoading}
                    onRevoke={handleOpenRevokeSession}
                />

                <SecurityEventsTimeline
                    events={events.rows}
                    isLoading={events.loading}
                    currentPage={events.page}
                    totalPages={events.lastPage}
                    totalResults={events.total}
                    rowsPerPage={securityCenterRowsPerPage}
                    onPageChange={events.setPage}
                />
            </main>

            <ExportSecurityReportModal
                open={isExportModalOpen}
                isExporting={isExporting}
                exportError={exportError}
                onOpenChange={setIsExportModalOpen}
                onExport={handleExport}
            />

            <SecurityAlertDetailsModal
                alert={selectedAlert}
                open={isAlertDetailsOpen}
                onOpenChange={setIsAlertDetailsOpen}
                onAcknowledge={handleAcknowledgeAlert}
                onResolve={handleResolveAlert}
                onReopen={handleReopenAlert}
            />

            <RevokeSessionModal
                session={selectedSession}
                open={isRevokeModalOpen}
                isRevoking={isRevoking}
                onOpenChange={setIsRevokeModalOpen}
                onConfirm={handleConfirmRevokeSession}
            />
        </AdminLayout>
    );
}
