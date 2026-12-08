import { Head, Link, router } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import AgencyAdminLayout from '@/components/agency/AgencyAdminLayout';
import { ArchiveActivityList } from '@/components/archive/ArchiveActivityList';
import { ArchivedResearchTable } from '@/components/archive/ArchivedResearchTable';
import { ArchiveFilters } from '@/components/archive/ArchiveFilters';
import { ArchivePagination } from '@/components/archive/ArchivePagination';
import { ArchiveStats } from '@/components/archive/ArchiveStats';
import { DeleteArchivedResearchModal } from '@/components/archive/DeleteArchivedResearchModal';
import { RestoreResearchModal } from '@/components/archive/RestoreResearchModal';
import { useResetOnInputsChange } from '@/hooks/use-reset-page-on-filter-change';
import {
    deleteArchivedResearch,
    getArchiveActivity,
    getArchivedResearch,
    restoreArchivedResearch,
} from '@/lib/archive/archive-service';
import type { ArchiveResearchMeta } from '@/lib/archive/archive-service';
import { useAgencySession } from '@/lib/auth/agency-auth';
import { toast } from '@/lib/toast';
import type {
    ArchiveActivity,
    ArchiveFilters as ArchiveFiltersValue,
    ArchivedResearch,
} from '@/types/archive';

const initialFilters: ArchiveFiltersValue = {
    search: '',
    documentType: 'all',
    date: 'all',
};

const initialRowsPerPage = 25;

export function ArchivePage() {
    const session = useAgencySession();
    const [records, setRecords] = useState<ArchivedResearch[]>([]);
    const [activities, setActivities] = useState<ArchiveActivity[]>([]);
    const [filters, setFilters] = useState<ArchiveFiltersValue>(initialFilters);
    const [currentPage, setCurrentPage] = useState(1);
    const [rowsPerPage, setRowsPerPage] = useState(initialRowsPerPage);
    const [selectedRestore, setSelectedRestore] =
        useState<ArchivedResearch | null>(null);
    const [selectedDelete, setSelectedDelete] =
        useState<ArchivedResearch | null>(null);
    const [isLoading, setIsLoading] = useState(true);
    const [isRestoring, setIsRestoring] = useState(false);
    const [isDeleting, setIsDeleting] = useState(false);
    const [archiveMeta, setArchiveMeta] = useState<ArchiveResearchMeta | null>(
        null,
    );
    const [archiveError, setArchiveError] = useState(false);
    const [activityError, setActivityError] = useState(false);
    const [activityLoading, setActivityLoading] = useState(true);
    const [activityPage, setActivityPage] = useState(1);
    const [activityLastPage, setActivityLastPage] = useState(1);
    const [refresh, setRefresh] = useState(0);
    const mutationPending = useRef(false);
    const agencyId = session?.agencyId;

    useEffect(() => {
        if (!session) {
            router.visit('/agency/login');
        }
    }, [session]);

    useEffect(() => {
        if (!agencyId) {
            return;
        }

        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            setIsLoading(true);
            setArchiveError(false);
            getArchivedResearch(
                filters,
                currentPage,
                rowsPerPage,
                controller.signal,
            )
                .then(({ records: nextRecords, meta }) => {
                    if (controller.signal.aborted) {
                        return;
                    }

                    setArchiveMeta(meta);

                    if (currentPage > meta.pagination.last_page) {
                        setCurrentPage(meta.pagination.last_page);

                        return;
                    }

                    setRecords(nextRecords);
                    setIsLoading(false);
                })
                .catch(() => {
                    if (!controller.signal.aborted) {
                        setArchiveError(true);
                        setIsLoading(false);
                    }
                });
        }, 200);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [agencyId, currentPage, filters, refresh, rowsPerPage]);

    useResetOnInputsChange([activityPage, agencyId, refresh], () => {
        if (agencyId) {
            setActivityLoading(true);
            setActivityError(false);
        }
    });

    useEffect(() => {
        if (!agencyId) {
            return;
        }

        const controller = new AbortController();
        getArchiveActivity(activityPage, controller.signal)
            .then(({ activities: nextActivities, pagination }) => {
                if (!controller.signal.aborted) {
                    setActivities(nextActivities);
                    setActivityLastPage(pagination.last_page);
                    setActivityLoading(false);
                }
            })
            .catch(() => {
                if (!controller.signal.aborted) {
                    setActivityError(true);
                    setActivityLoading(false);
                }
            });

        return () => controller.abort();
    }, [activityPage, agencyId, refresh]);

    const hasActiveFilters = Boolean(
        filters.search.trim() ||
        filters.documentType !== 'all' ||
        filters.date !== 'all',
    );
    const pagination = archiveMeta?.pagination;

    if (!session) {
        return (
            <div className="flex min-h-screen items-center justify-center bg-[#f3f4f6] text-[#6a7282]">
                Preparing your agency workspace...
            </div>
        );
    }

    const updateFilters = (nextFilters: ArchiveFiltersValue) => {
        setFilters(nextFilters);
        setCurrentPage(1);
    };

    const clearFilters = () => {
        updateFilters(initialFilters);
    };

    const handleMutation = async (action: 'restore' | 'delete') => {
        const record = action === 'restore' ? selectedRestore : selectedDelete;
        const allowed =
            action === 'restore' ? record?.canRestore : record?.canDelete;

        if (!record || !allowed || mutationPending.current) {
            return;
        }

        const setPending =
            action === 'restore' ? setIsRestoring : setIsDeleting;
        const setSelection =
            action === 'restore' ? setSelectedRestore : setSelectedDelete;
        const mutate =
            action === 'restore'
                ? restoreArchivedResearch
                : deleteArchivedResearch;
        mutationPending.current = true;
        setPending(true);

        try {
            await mutate(record.id);
            toast.success(
                'Archive updated',
                action === 'restore'
                    ? `${record.title} was restored.`
                    : `${record.title} was removed from the agency archive.`,
            );
            setActivityPage(1);
            setRefresh((version) => version + 1);
        } catch (error) {
            toast.error(
                'Archive action failed',
                error instanceof Error ? error.message : 'Please try again.',
            );
        } finally {
            setSelection(null);
            setPending(false);
            mutationPending.current = false;
        }
    };

    return (
        <>
            <Head title="Archived Research" />

            <AgencyAdminLayout
                session={session}
                search={filters.search}
                onSearchChange={(search) =>
                    updateFilters({ ...filters, search })
                }
            >
                <main className="px-4 py-8 lg:px-[56px]">
                    <div className="mx-auto flex max-w-[1200px] flex-col gap-6">
                        <section>
                            <nav className="flex h-5 items-center gap-1.5 text-sm leading-5">
                                <Link
                                    href="/agency/dashboard"
                                    className="text-[#6a7282] hover:text-[#1e3a8a]"
                                >
                                    Agency
                                </Link>
                                <ChevronRight className="size-3.5 text-[#6a7282]" />
                                <span className="font-medium text-[#1e3a8a]">
                                    Archive
                                </span>
                            </nav>
                            <h1 className="mt-5 text-2xl leading-9 font-bold text-[#1e3a8a]">
                                Archived Research
                            </h1>
                            <p className="text-sm leading-5 text-[#6b7280]">
                                Manage research records that have been archived
                                from the active repository.
                            </p>
                        </section>

                        {archiveMeta && (
                            <ArchiveStats
                                totalArchived={
                                    archiveMeta.summary.total_archived
                                }
                                recentlyArchived={
                                    archiveMeta.summary.recently_archived
                                }
                                restoredResearch={archiveMeta.summary.restored}
                            />
                        )}

                        <section className="overflow-hidden rounded-[10px] border border-[#e5e7eb] bg-white shadow-[0px_1px_3px_0px_rgba(0,0,0,0.1),0px_1px_2px_-1px_rgba(0,0,0,0.1)]">
                            <ArchiveFilters
                                filters={filters}
                                years={archiveMeta?.years ?? []}
                                hasActiveFilters={hasActiveFilters}
                                onFiltersChange={updateFilters}
                                onClearFilters={clearFilters}
                            />
                            {isLoading ? (
                                <ArchiveLoadingState />
                            ) : archiveError ? (
                                <p role="alert" className="p-4">
                                    Unable to load archived research.{' '}
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setRefresh((version) => version + 1)
                                        }
                                    >
                                        Retry
                                    </button>
                                </p>
                            ) : (
                                <>
                                    <ArchivedResearchTable
                                        records={records}
                                        isLoading={false}
                                        onRestore={setSelectedRestore}
                                        onDelete={setSelectedDelete}
                                        onClearFilters={clearFilters}
                                    />
                                    {pagination && (
                                        <ArchivePagination
                                            currentPage={
                                                pagination.current_page
                                            }
                                            totalPages={pagination.last_page}
                                            rowsPerPage={rowsPerPage}
                                            totalItems={pagination.total}
                                            startItem={pagination.from ?? 0}
                                            endItem={pagination.to ?? 0}
                                            onPageChange={setCurrentPage}
                                            onRowsPerPageChange={(nextRows) => {
                                                setRowsPerPage(nextRows);
                                                setCurrentPage(1);
                                            }}
                                        />
                                    )}
                                </>
                            )}
                        </section>

                        {activityLoading ? (
                            <p role="status">Loading archive activity…</p>
                        ) : activityError ? (
                            <p role="alert">
                                Unable to load archive activity.{' '}
                                <button
                                    type="button"
                                    onClick={() =>
                                        setRefresh((version) => version + 1)
                                    }
                                >
                                    Retry
                                </button>
                            </p>
                        ) : (
                            <>
                                <ArchiveActivityList activities={activities} />
                                {activityLastPage > 1 && (
                                    <nav
                                        aria-label="Archive activity pagination"
                                        className="flex flex-wrap gap-4 text-sm"
                                    >
                                        <button
                                            type="button"
                                            disabled={activityPage <= 1}
                                            onClick={() =>
                                                setActivityPage(
                                                    activityPage - 1,
                                                )
                                            }
                                        >
                                            Previous activity page
                                        </button>
                                        <span>
                                            Page {activityPage} of{' '}
                                            {activityLastPage}
                                        </span>
                                        <button
                                            type="button"
                                            disabled={
                                                activityPage >= activityLastPage
                                            }
                                            onClick={() =>
                                                setActivityPage(
                                                    activityPage + 1,
                                                )
                                            }
                                        >
                                            Next activity page
                                        </button>
                                    </nav>
                                )}
                            </>
                        )}
                    </div>
                </main>
            </AgencyAdminLayout>

            <RestoreResearchModal
                record={selectedRestore}
                open={Boolean(selectedRestore)}
                isLoading={isRestoring}
                onOpenChange={(open) => {
                    if (!open && !isRestoring) {
                        setSelectedRestore(null);
                    }
                }}
                onConfirm={() => void handleMutation('restore')}
            />

            <DeleteArchivedResearchModal
                record={selectedDelete}
                open={Boolean(selectedDelete)}
                isLoading={isDeleting}
                onOpenChange={(open) => {
                    if (!open && !isDeleting) {
                        setSelectedDelete(null);
                    }
                }}
                onConfirm={() => void handleMutation('delete')}
            />
        </>
    );
}

function ArchiveLoadingState() {
    return (
        <>
            <section className="grid gap-4 lg:grid-cols-3">
                {Array.from({ length: 3 }, (_, index) => (
                    <div
                        key={index}
                        className="h-[90px] animate-pulse rounded-[10px] bg-white"
                    />
                ))}
            </section>
            <div className="h-[472px] animate-pulse rounded-[10px] bg-white" />
            <div className="h-[256px] animate-pulse rounded-[10px] bg-white" />
        </>
    );
}
