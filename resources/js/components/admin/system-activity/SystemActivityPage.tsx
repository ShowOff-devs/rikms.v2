import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { AdminLayout } from '@/components/admin/layout/AdminLayout';
import { ActivityLogTable } from '@/components/admin/system-activity/ActivityLogTable';
import { ActivityTimeline } from '@/components/admin/system-activity/ActivityTimeline';
import { ClearNotificationsModal } from '@/components/admin/system-activity/ClearNotificationsModal';
import { ExportActivityLogModal } from '@/components/admin/system-activity/ExportActivityLogModal';
import { SystemActivityHeader } from '@/components/admin/system-activity/SystemActivityHeader';
import { SystemNotificationsPanel } from '@/components/admin/system-activity/SystemNotificationsPanel';
import {
    useResetOnInputsChange,
    useResetPageOnFilterChange,
} from '@/hooks/use-reset-page-on-filter-change';
import {
    clearSystemNotifications,
    exportActivityLogs,
    getActivityLogs,
    getActivityTimeline,
    getSystemNotifications,
    markNotificationAsRead,
    markAllSystemNotificationsAsRead,
} from '@/lib/admin/system-activity-service';
import type {
    ActivityExportOptions,
    ActivityLog,
    ActivityLogRole,
    ActivityLogStatus,
    ActivityTimelineItem,
    ClearNotificationsScope,
    NotificationTabValue,
} from '@/types/system-activity';

const defaultRowsPerPage = 8;
const timelineRowsPerPage = 5;
const notificationRowsPerPage = 15;

export function SystemActivityPage() {
    const { auth } = usePage().props;
    const permissions = auth.adminPermissions ?? [];
    const canViewNotifications =
        permissions.includes('*') || permissions.includes('notifications.view');
    const canViewSecurity =
        permissions.includes('*') || permissions.includes('security.view');
    const [topbarSearch, setTopbarSearch] = useState('');
    const [notificationResult, setNotificationResult] =
        useState<Awaited<ReturnType<typeof getSystemNotifications>>>();
    const [notificationPage, setNotificationPage] = useState(1);
    const [notificationRevision, setNotificationRevision] = useState(0);
    const [isNotificationsLoading, setIsNotificationsLoading] = useState(true);
    const [isMarkingRead, setIsMarkingRead] = useState(false);
    const [notificationError, setNotificationError] = useState<string | null>(
        null,
    );
    const [timelineError, setTimelineError] = useState<string | null>(null);
    const [activityError, setActivityError] = useState<string | null>(null);
    const [activityLogs, setActivityLogs] = useState<ActivityLog[]>([]);
    const [timelineItems, setTimelineItems] = useState<ActivityTimelineItem[]>(
        [],
    );
    const [timelinePage, setTimelinePage] = useState(1);
    const [isTimelineLoading, setIsTimelineLoading] = useState(true);
    const [isActivityLoading, setIsActivityLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [feedback, setFeedback] = useState<string | null>(null);
    const [selectedCategory, setSelectedCategory] =
        useState<NotificationTabValue>('all');
    const [activitySearch, setActivitySearch] = useState('');
    const [selectedStatus, setSelectedStatus] = useState<
        ActivityLogStatus | 'all'
    >('all');
    const [selectedRole, setSelectedRole] = useState<ActivityLogRole | 'all'>(
        'all',
    );
    const [selectedAgency, setSelectedAgency] = useState('all');
    const [selectedAction, setSelectedAction] = useState('all');
    const [currentPage, setCurrentPage] = useState(1);
    const [rowsPerPage] = useState(defaultRowsPerPage);
    const [totalPages, setTotalPages] = useState(1);
    const [totalResults, setTotalResults] = useState(0);
    const [agencies, setAgencies] = useState<string[]>([]);
    const [actions, setActions] = useState<string[]>([]);
    const [isExportModalOpen, setIsExportModalOpen] = useState(false);
    const [isClearModalOpen, setIsClearModalOpen] = useState(false);
    const [isExporting, setIsExporting] = useState(false);
    const [exportError, setExportError] = useState<string | null>(null);
    const [isClearing, setIsClearing] = useState(false);

    useResetOnInputsChange(
        [
            canViewNotifications,
            selectedCategory,
            notificationPage,
            notificationRowsPerPage,
            notificationRevision,
        ],
        () => {
            if (canViewNotifications) {
                setIsNotificationsLoading(true);
                setNotificationError(null);
            }
        },
    );

    useEffect(() => {
        if (!canViewNotifications) {
            return;
        }

        let isCurrent = true;
        getSystemNotifications(
            selectedCategory,
            notificationPage,
            notificationRowsPerPage,
        )
            .then((result) => {
                if (!isCurrent) {
                    return;
                }

                if (notificationPage > result.totalPages) {
                    setNotificationPage(result.totalPages);

                    return;
                }

                setNotificationResult(result);
                setIsNotificationsLoading(false);
            })
            .catch(() => {
                if (isCurrent) {
                    setNotificationResult(undefined);
                    setNotificationError(
                        'Unable to load system notifications.',
                    );
                    setIsNotificationsLoading(false);
                }
            });

        return () => {
            isCurrent = false;
        };
    }, [
        canViewNotifications,
        notificationPage,
        notificationRevision,
        selectedCategory,
    ]);

    useEffect(() => {
        let isCurrent = true;
        getActivityTimeline()
            .then((loadedTimeline) => {
                if (!isCurrent) {
                    return;
                }

                setTimelineItems(loadedTimeline);
            })
            .catch(() => {
                if (isCurrent) {
                    setTimelineError('Unable to load the activity timeline.');
                }
            })
            .finally(() => {
                if (isCurrent) {
                    setIsTimelineLoading(false);
                }
            });

        return () => {
            isCurrent = false;
        };
    }, []);

    useEffect(() => {
        let isCurrent = true;
        const timer = window.setTimeout(() => {
            setIsActivityLoading(true);
            getActivityLogs(
                {
                    query: [topbarSearch, activitySearch]
                        .filter(Boolean)
                        .join(' '),
                    status: selectedStatus,
                    role: selectedRole,
                    agency: selectedAgency,
                    action: selectedAction,
                },
                currentPage,
                rowsPerPage,
            )
                .then((result) => {
                    if (!isCurrent) {
                        return;
                    }

                    const lastPage = Math.max(1, result.pagination.totalPages);

                    if (currentPage > lastPage) {
                        setCurrentPage(lastPage);

                        return;
                    }

                    setActivityLogs(result.logs);
                    setCurrentPage(result.pagination.currentPage);
                    setTotalPages(lastPage);
                    setTotalResults(result.pagination.total);
                    setAgencies(result.filterOptions.agencies);
                    setActions(result.filterOptions.actions);
                    setActivityError(null);
                })
                .catch(
                    () =>
                        isCurrent &&
                        setActivityError('Unable to load activity logs.'),
                )
                .finally(() => {
                    if (isCurrent) {
                        setIsActivityLoading(false);
                    }
                });
        }, 250);

        return () => {
            isCurrent = false;
            window.clearTimeout(timer);
        };
    }, [
        activitySearch,
        currentPage,
        rowsPerPage,
        selectedAction,
        selectedAgency,
        selectedRole,
        selectedStatus,
        topbarSearch,
    ]);

    useResetPageOnFilterChange(setCurrentPage, [
        activitySearch,
        selectedStatus,
        selectedRole,
        selectedAgency,
        selectedAction,
        topbarSearch,
        rowsPerPage,
    ]);

    useEffect(() => {
        if (!feedback) {
            return;
        }

        const timerId = window.setTimeout(() => {
            setFeedback(null);
        }, 3200);

        return () => window.clearTimeout(timerId);
    }, [feedback]);

    const refreshNotifications = () => {
        setIsNotificationsLoading(true);
        setNotificationRevision((revision) => revision + 1);
    };

    const timelineTotalPages = Math.max(
        1,
        Math.ceil(timelineItems.length / timelineRowsPerPage),
    );
    const effectiveTimelinePage = Math.min(timelinePage, timelineTotalPages);
    const paginatedTimelineItems = timelineItems.slice(
        (effectiveTimelinePage - 1) * timelineRowsPerPage,
        effectiveTimelinePage * timelineRowsPerPage,
    );

    const handleMarkAsRead = async (id: string) => {
        setIsMarkingRead(true);

        try {
            await markNotificationAsRead(id);
            refreshNotifications();
            setError(null);
        } catch {
            setError('Unable to mark the notification as read.');
        } finally {
            setIsMarkingRead(false);
        }
    };

    const handleMarkAllAsRead = async () => {
        setIsMarkingRead(true);

        try {
            await markAllSystemNotificationsAsRead();
            refreshNotifications();
            setError(null);
            setFeedback(
                'All visible system notifications have been marked read.',
            );
        } catch {
            setError('Unable to mark all notifications as read.');
        } finally {
            setIsMarkingRead(false);
        }
    };

    const handleResetActivityFilters = () => {
        setActivitySearch('');
        setSelectedStatus('all');
        setSelectedRole('all');
        setSelectedAgency('all');
        setSelectedAction('all');
    };

    const handleExport = async (options: ActivityExportOptions) => {
        setIsExporting(true);
        setExportError(null);

        try {
            const exportResult = await exportActivityLogs(options);
            setFeedback(`${exportResult.fileName} is ready for download.`);
            setIsExportModalOpen(false);
        } catch {
            setExportError('Unable to export activity data. Please try again.');
        } finally {
            setIsExporting(false);
        }
    };

    const handleClearNotifications = async (scope: ClearNotificationsScope) => {
        if (scope === 'current-category' && selectedCategory === 'all') {
            return;
        }

        setIsClearing(true);
        setError(null);

        try {
            await clearSystemNotifications(
                scope,
                selectedCategory === 'all' ? undefined : selectedCategory,
            );

            setNotificationPage(1);
            refreshNotifications();

            setFeedback(
                'System notifications were cleared. Activity logs remain available.',
            );
            setIsClearModalOpen(false);
        } catch {
            setError('Unable to clear notifications. Please try again.');
        } finally {
            setIsClearing(false);
        }
    };

    return (
        <AdminLayout
            search={topbarSearch}
            onSearchChange={setTopbarSearch}
            unreadNotificationsCount={
                canViewNotifications
                    ? (notificationResult?.counts.unread ?? 0)
                    : 0
            }
        >
            <main className="px-4 py-8 lg:px-8">
                <SystemActivityHeader
                    onExport={() => {
                        setExportError(null);
                        setIsExportModalOpen(true);
                    }}
                    onClearNotifications={() => setIsClearModalOpen(true)}
                    canClearNotifications={canViewNotifications}
                    isClearDisabled={
                        isNotificationsLoading ||
                        isMarkingRead ||
                        !notificationResult ||
                        notificationResult.counts.read +
                            notificationResult.counts.unread ===
                            0
                    }
                />

                {(error ||
                    notificationError ||
                    activityError ||
                    timelineError) && (
                    <div
                        role="alert"
                        className="mt-6 rounded-[10px] border border-[#fecaca] bg-[#fef2f2] px-4 py-3 text-sm text-[#b91c1c]"
                    >
                        {[
                            error,
                            notificationError,
                            activityError,
                            timelineError,
                        ]
                            .filter(Boolean)
                            .join(' ')}
                    </div>
                )}

                {feedback && (
                    <div className="mt-6 rounded-[10px] border border-[#bbf7d0] bg-[#f0fdf4] px-4 py-3 text-sm text-[#166534]">
                        {feedback}
                    </div>
                )}

                {canViewNotifications && (
                    <SystemNotificationsPanel
                        notifications={notificationResult?.notifications ?? []}
                        unreadCount={notificationResult?.counts.unread ?? 0}
                        currentPage={notificationPage}
                        totalPages={notificationResult?.totalPages ?? 1}
                        totalResults={notificationResult?.total ?? 0}
                        rowsPerPage={notificationRowsPerPage}
                        onPageChange={(page) => {
                            if (page !== notificationPage) {
                                setIsNotificationsLoading(true);
                                setNotificationPage(page);
                            }
                        }}
                        selectedCategory={selectedCategory}
                        isLoading={isNotificationsLoading}
                        isUpdating={isMarkingRead || isClearing}
                        onCategoryChange={(category) => {
                            if (category !== selectedCategory) {
                                setIsNotificationsLoading(true);
                                setSelectedCategory(category);
                                setNotificationPage(1);
                            }
                        }}
                        onMarkAsRead={handleMarkAsRead}
                        onMarkAllAsRead={handleMarkAllAsRead}
                    />
                )}

                <ActivityLogTable
                    logs={activityLogs}
                    isLoading={isActivityLoading}
                    searchQuery={activitySearch}
                    selectedStatus={selectedStatus}
                    selectedRole={selectedRole}
                    selectedAgency={selectedAgency}
                    selectedAction={selectedAction}
                    agencies={agencies}
                    actions={actions}
                    currentPage={currentPage}
                    totalPages={totalPages}
                    totalResults={totalResults}
                    rowsPerPage={rowsPerPage}
                    onSearchChange={setActivitySearch}
                    onStatusChange={setSelectedStatus}
                    onRoleChange={setSelectedRole}
                    onAgencyChange={setSelectedAgency}
                    onActionChange={setSelectedAction}
                    onResetFilters={handleResetActivityFilters}
                    onPageChange={(page) =>
                        setCurrentPage(Math.min(Math.max(page, 1), totalPages))
                    }
                />

                <ActivityTimeline
                    items={paginatedTimelineItems}
                    isLoading={isTimelineLoading}
                    currentPage={effectiveTimelinePage}
                    totalPages={timelineTotalPages}
                    totalResults={timelineItems.length}
                    rowsPerPage={timelineRowsPerPage}
                    onPageChange={(page) =>
                        setTimelinePage(
                            Math.min(Math.max(page, 1), timelineTotalPages),
                        )
                    }
                />
            </main>

            <ExportActivityLogModal
                open={isExportModalOpen}
                isExporting={isExporting}
                exportError={exportError}
                canIncludeNotifications={canViewNotifications}
                canIncludeSecurityEvents={canViewSecurity}
                onOpenChange={setIsExportModalOpen}
                onExport={handleExport}
            />

            <ClearNotificationsModal
                open={isClearModalOpen}
                isClearing={isClearing}
                selectedCategory={selectedCategory}
                visibleCount={notificationResult?.total ?? 0}
                readCount={notificationResult?.counts.read ?? 0}
                onOpenChange={setIsClearModalOpen}
                onConfirm={handleClearNotifications}
            />
        </AdminLayout>
    );
}
