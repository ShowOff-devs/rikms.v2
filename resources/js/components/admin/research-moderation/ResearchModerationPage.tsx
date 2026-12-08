import { useEffect, useState } from 'react';
import { AdminLayout } from '@/components/admin/layout/AdminLayout';
import {
    useResetOnInputsChange,
    useResetPageOnFilterChange,
} from '@/hooks/use-reset-page-on-filter-change';
import { getAllowedResearchModerationActions } from '@/lib/admin/research-moderation-actions';
import type { ResearchModerationAction } from '@/lib/admin/research-moderation-actions';
import {
    archiveFlaggedResearch,
    approveAndPublishResearchRecord,
    dismissDuplicateResearchMatch,
    exportModerationReport,
    flagDuplicateResearchMatch,
    flagResearchForReview,
    getDuplicateResearchMatches,
    getFlaggedResearchRecords,
    getModerationActivityLog,
    markResearchIssueResolved,
    publishResearchRecord,
    returnResearchToDraft,
} from '@/lib/admin/research-moderation-service';
import { apiMessage, ApiError } from '@/lib/api-client';
import { toast } from '@/lib/toast';
import type {
    DuplicateResearchMatch,
    FlaggedResearchRecord,
    ModerationActivity,
    ModerationActionPayload,
    ModerationFilters,
    ModerationIssueType,
    ModerationReportExportOptions,
    ModerationSummary,
} from '@/types/research-moderation';
import { DuplicateComparisonModal } from './DuplicateComparisonModal';
import { DuplicateDetectionPanel } from './DuplicateDetectionPanel';
import { DuplicateInvestigationPanel } from './DuplicateInvestigationPanel';
import { ExportModerationReportModal } from './ExportModerationReportModal';
import { FlaggedResearchTable } from './FlaggedResearchTable';
import { ModerationActivityLog } from './ModerationActivityLog';
import type { ModerationConfirmationAction } from './ModerationConfirmationModal';
import { ModerationConfirmationModal } from './ModerationConfirmationModal';
import type { SaveModerationDecision } from './ModerationDecisionPanel';
import { ModerationFilters as ModerationFilterControls } from './ModerationFilters';
import { ModerationHeader } from './ModerationHeader';
import { ModerationSummaryCards } from './ModerationSummaryCards';
import { ResearchModerationDetailsModal } from './ResearchModerationDetailsModal';
import { ReviewResearchRecordModal } from './ReviewResearchRecordModal';

const rowsPerPage = 8;

type ModerationFeedback =
    | { type: 'success'; message: string }
    | { type: 'error'; message: string }
    | null;

const initialFilters: ModerationFilters = {
    search: '',
    agency: 'all',
    issueType: 'all',
    year: 'all',
    status: 'all',
};

function makeDuplicateModerationRecord(
    match: DuplicateResearchMatch,
): FlaggedResearchRecord {
    return {
        id: match.matchingResearchId,
        title: match.matchingTitle,
        agency: match.matchingAgency,
        uploadedBy: 'Duplicate Detection Service',
        uploaderRole: 'System-generated moderation flag',
        issueType: 'possible_duplicate',
        year: match.matchingYear ?? new Date(match.detectedAt).getFullYear(),
        status: 'pending-review',
        officialStatus: match.matchingStatus,
        authors: match.matchingAuthors,
        abstract: match.matchingAbstract,
        issueDescription: `Potential duplicate of "${match.originalTitle}" from ${match.originalAgency}. Similarity score: ${match.similarityScore}%.`,
        recommendedAction:
            'Compare both records and confirm whether this is a duplicate submission or a valid updated version.',
    };
}

export function ResearchModerationPage() {
    const [topbarSearch, setTopbarSearch] = useState('');
    const [filters, setFilters] = useState<ModerationFilters>(initialFilters);
    const [records, setRecords] = useState<FlaggedResearchRecord[]>([]);
    const [duplicates, setDuplicates] = useState<DuplicateResearchMatch[]>([]);
    const [activities, setActivities] = useState<ModerationActivity[]>([]);
    const [duplicatePage, setDuplicatePage] = useState(1);
    const [duplicatePagination, setDuplicatePagination] = useState({
        current_page: 1,
        last_page: 1,
        total: 0,
    });
    const [duplicateRetry, setDuplicateRetry] = useState(0);
    const [activityRetry, setActivityRetry] = useState(0);
    const [duplicatesLoading, setDuplicatesLoading] = useState(true);
    const [activityLoading, setActivityLoading] = useState(true);
    const [duplicatesError, setDuplicatesError] = useState<string | null>(null);
    const [activityError, setActivityError] = useState<string | null>(null);
    const [isLoading, setIsLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const setFeedback = (feedback: ModerationFeedback) => {
        if (!feedback) {
            return;
        }

        toast.show({
            type: feedback.type,
            title:
                feedback.type === 'success'
                    ? 'Moderation action completed'
                    : 'Moderation action failed',
            description: feedback.message,
        });
    };
    const [currentPage, setCurrentPage] = useState(1);
    const [selectedDetailsRecord, setSelectedDetailsRecord] =
        useState<FlaggedResearchRecord | null>(null);
    const [selectedReviewRecord, setSelectedReviewRecord] =
        useState<FlaggedResearchRecord | null>(null);
    const [confirmationAction, setConfirmationAction] =
        useState<ModerationConfirmationAction | null>(null);
    const [confirmationRecord, setConfirmationRecord] =
        useState<FlaggedResearchRecord | null>(null);
    const [confirmationDuplicate, setConfirmationDuplicate] =
        useState<DuplicateResearchMatch | null>(null);
    const [comparisonMatch, setComparisonMatch] =
        useState<DuplicateResearchMatch | null>(null);
    const [isActionLoading, setIsActionLoading] = useState(false);
    const [isExportOpen, setIsExportOpen] = useState(false);
    const [isExporting, setIsExporting] = useState(false);
    const [summaryCounts, setSummaryCounts] = useState({
        flaggedResearchRecords: 0,
        pendingReview: 0,
        resolvedIssues: 0,
    });
    const [agencies, setAgencies] = useState<string[]>([]);
    const [years, setYears] = useState<string[]>([]);
    const [totalPages, setTotalPages] = useState(1);
    const [totalResults, setTotalResults] = useState(0);
    const [reloadVersion, setReloadVersion] = useState(0);
    const [queueRetry, setQueueRetry] = useState(0);

    useEffect(() => {
        let isCurrent = true;
        const search = [filters.search, topbarSearch]
            .filter(Boolean)
            .join(' ')
            .trim();
        const timeout = window.setTimeout(() => {
            setIsLoading(true);

            getFlaggedResearchRecords(
                { ...filters, search },
                currentPage,
                rowsPerPage,
            )
                .then((result) => {
                    if (!isCurrent) {
                        return;
                    }

                    setRecords(result.records);
                    setSummaryCounts(result.summary);
                    setAgencies(result.filterOptions.agencies);
                    setYears(result.filterOptions.years);
                    const lastPage = Math.max(1, result.pagination.last_page);
                    setTotalPages(lastPage);

                    if (currentPage > lastPage) {
                        setCurrentPage(lastPage);
                    }

                    setTotalResults(result.pagination.total);
                    setError(null);
                })
                .catch((caughtError: unknown) => {
                    if (isCurrent) {
                        setError(
                            apiMessage(
                                caughtError,
                                'Unable to load research moderation data.',
                            ),
                        );
                    }
                })
                .finally(() => {
                    if (isCurrent) {
                        setIsLoading(false);
                    }
                });
        }, 250);

        return () => {
            isCurrent = false;
            window.clearTimeout(timeout);
        };
    }, [currentPage, filters, queueRetry, reloadVersion, topbarSearch]);

    useResetOnInputsChange(
        [duplicatePage, duplicateRetry, reloadVersion],
        () => {
            setDuplicatesLoading(true);
            setDuplicatesError(null);
        },
    );

    useEffect(() => {
        let isCurrent = true;
        getDuplicateResearchMatches(duplicatePage)
            .then(({ matches, pagination }) => {
                if (isCurrent) {
                    setDuplicates(matches);
                    setDuplicatePagination(pagination);
                }
            })
            .catch((caught: unknown) => {
                if (isCurrent) {
                    setDuplicatesError(
                        apiMessage(caught, 'Unable to load duplicate alerts.'),
                    );
                }
            })
            .finally(() => {
                if (isCurrent) {
                    setDuplicatesLoading(false);
                }
            });

        return () => {
            isCurrent = false;
        };
    }, [duplicatePage, duplicateRetry, reloadVersion]);

    useResetOnInputsChange([activityRetry, reloadVersion], () => {
        setActivityLoading(true);
        setActivityError(null);
    });

    useEffect(() => {
        let isCurrent = true;
        getModerationActivityLog()
            .then((result) => {
                if (isCurrent) {
                    setActivities(result);
                }
            })
            .catch((caught: unknown) => {
                if (isCurrent) {
                    setActivityError(
                        apiMessage(
                            caught,
                            'Unable to load moderation activity.',
                        ),
                    );
                }
            })
            .finally(() => {
                if (isCurrent) {
                    setActivityLoading(false);
                }
            });

        return () => {
            isCurrent = false;
        };
    }, [activityRetry, reloadVersion]);

    useResetPageOnFilterChange(setCurrentPage, [filters, topbarSearch]);

    const summary: ModerationSummary = {
        ...summaryCounts,
        duplicateResearchAlerts:
            duplicatesLoading || duplicatesError
                ? null
                : duplicatePagination.total,
    };
    const effectiveCurrentPage = Math.min(currentPage, totalPages);

    const closeConfirmation = (force = false) => {
        if (isActionLoading && !force) {
            return;
        }

        setConfirmationAction(null);
        setConfirmationRecord(null);
        setConfirmationDuplicate(null);
    };

    const refreshAfterModerationConflict = async (caught: unknown) => {
        if (!(caught instanceof ApiError) || caught.status !== 409) {
            return;
        }

        setSelectedDetailsRecord(null);
        setSelectedReviewRecord(null);
        setComparisonMatch(null);
        closeConfirmation(true);
        setReloadVersion((version) => version + 1);
    };

    const openConfirmation = (
        record: FlaggedResearchRecord,
        action: ModerationConfirmationAction,
        duplicate?: DuplicateResearchMatch,
    ) => {
        const actionMap: Record<
            ModerationConfirmationAction,
            ResearchModerationAction
        > = {
            flag: 'flag_for_review',
            return_to_draft: 'return_to_draft',
            archive: 'archive',
        };

        if (
            !getAllowedResearchModerationActions(record).has(actionMap[action])
        ) {
            setFeedback({
                type: 'error',
                message:
                    'This action is not allowed for the current research status.',
            });

            return;
        }

        setConfirmationRecord(record);
        setConfirmationAction(action);
        setConfirmationDuplicate(duplicate ?? null);
    };

    const reportDecisionFailure = async (
        record: FlaggedResearchRecord,
        caught: unknown,
        fallback: string,
    ) => {
        const message = apiMessage(caught, fallback);
        await refreshAfterModerationConflict(caught);

        if (
            selectedReviewRecord?.id !== record.id ||
            (caught instanceof ApiError && caught.status === 409)
        ) {
            setFeedback({ type: 'error', message });
        }

        return message;
    };

    const approveRecord = async (
        record: FlaggedResearchRecord,
        note?: string,
        reviewedPdf?: ModerationActionPayload['reviewedPdf'],
    ) => {
        setIsActionLoading(true);

        try {
            const updatedRecord = await markResearchIssueResolved(record.id, {
                note,
                reviewedPdf,
            });
            setRecords((current) =>
                current.map((item) =>
                    item.id === record.id
                        ? { ...item, ...updatedRecord, status: 'resolved' }
                        : item,
                ),
            );
            setFeedback({
                type: 'success',
                message: `${record.title} was approved.`,
            });
            setSelectedReviewRecord(null);
            closeConfirmation(true);
            setReloadVersion((version) => version + 1);
        } catch (caught) {
            return await reportDecisionFailure(
                record,
                caught,
                'Unable to complete moderation action.',
            );
        } finally {
            setIsActionLoading(false);
        }
    };

    const approveAndPublishRecord = async (
        record: FlaggedResearchRecord,
        note?: string,
        reviewedPdf?: ModerationActionPayload['reviewedPdf'],
    ) => {
        setIsActionLoading(true);

        try {
            await approveAndPublishResearchRecord(record.id, {
                note,
                reviewedPdf,
            });
            setRecords((current) =>
                current.filter((item) => item.id !== record.id),
            );
            setFeedback({
                type: 'success',
                message: `${record.title} was approved and published.`,
            });
            setSelectedReviewRecord(null);
            closeConfirmation(true);
            setReloadVersion((version) => version + 1);
        } catch (caught) {
            return await reportDecisionFailure(
                record,
                caught,
                'Unable to approve and publish research.',
            );
        } finally {
            setIsActionLoading(false);
        }
    };

    const publishRecord = async (
        record: FlaggedResearchRecord,
        note?: string,
        reviewedPdf?: ModerationActionPayload['reviewedPdf'],
    ) => {
        setIsActionLoading(true);

        try {
            await publishResearchRecord(record.id, { note, reviewedPdf });
            setRecords((current) =>
                current.filter((item) => item.id !== record.id),
            );
            setFeedback({
                type: 'success',
                message: `${record.title} was published.`,
            });
            setSelectedReviewRecord(null);
            closeConfirmation(true);
            setReloadVersion((version) => version + 1);
        } catch (caught) {
            return await reportDecisionFailure(
                record,
                caught,
                'Unable to publish research.',
            );
        } finally {
            setIsActionLoading(false);
        }
    };

    const flagRecord = async (
        record: FlaggedResearchRecord,
        duplicate?: DuplicateResearchMatch | null,
        note?: string,
        issueType: ModerationIssueType = 'other_manual_review',
    ) => {
        setIsActionLoading(true);

        try {
            const updatedRecord = await flagResearchForReview(record.id, {
                note,
                issueType,
            });
            setRecords((current) => {
                const exists = current.some((item) => item.id === record.id);

                if (!exists) {
                    return [{ ...record, ...updatedRecord }, ...current];
                }

                return current.map((item) =>
                    item.id === record.id
                        ? { ...item, ...updatedRecord }
                        : item,
                );
            });

            if (duplicate) {
                setDuplicates((current) =>
                    current.filter((item) => item.id !== duplicate.id),
                );
                setComparisonMatch(null);
            }

            setFeedback({
                type: 'success',
                message: `${record.title} was returned to the agency for revision.`,
            });
            setSelectedReviewRecord(null);
            closeConfirmation(true);
            setReloadVersion((version) => version + 1);
        } catch (caught) {
            return await reportDecisionFailure(
                record,
                caught,
                'Unable to complete moderation action.',
            );
        } finally {
            setIsActionLoading(false);
        }
    };

    const flagDuplicateRecord = async (
        record: FlaggedResearchRecord,
        duplicate: DuplicateResearchMatch,
        note: string,
    ) => {
        setIsActionLoading(true);

        try {
            await flagDuplicateResearchMatch(duplicate, note);
            setDuplicates((current) =>
                current.filter((item) => item.id !== duplicate.id),
            );
            setComparisonMatch(null);
            setFeedback({
                type: 'success',
                message: `${record.title} was flagged for duplicate review.`,
            });
            closeConfirmation(true);
            setReloadVersion((version) => version + 1);
        } catch (caught) {
            await refreshAfterModerationConflict(caught);
            setFeedback({
                type: 'error',
                message:
                    caught instanceof Error
                        ? caught.message
                        : 'Unable to flag duplicate match for review.',
            });
        } finally {
            setIsActionLoading(false);
        }
    };

    const archiveRecord = async (
        record: FlaggedResearchRecord,
        note?: string,
    ) => {
        setIsActionLoading(true);

        try {
            await archiveFlaggedResearch(record.id, { note });
            setRecords((current) =>
                current.filter((item) => item.id !== record.id),
            );
            setFeedback({
                type: 'success',
                message: `${record.title} was archived.`,
            });
            setSelectedReviewRecord(null);
            closeConfirmation(true);
            setReloadVersion((version) => version + 1);
        } catch (caught) {
            return await reportDecisionFailure(
                record,
                caught,
                'Unable to archive research.',
            );
        } finally {
            setIsActionLoading(false);
        }
    };

    const returnRecordToDraft = async (
        record: FlaggedResearchRecord,
        note?: string,
    ) => {
        setIsActionLoading(true);

        try {
            await returnResearchToDraft(record.id, { note });
            setRecords((current) =>
                current.filter((item) => item.id !== record.id),
            );
            setFeedback({
                type: 'success',
                message: `${record.title} was returned to draft.`,
            });
            setSelectedReviewRecord(null);
            closeConfirmation(true);
            setReloadVersion((version) => version + 1);
        } catch (caught) {
            return await reportDecisionFailure(
                record,
                caught,
                'Unable to return research to draft.',
            );
        } finally {
            setIsActionLoading(false);
        }
    };

    const handleReviewSave: SaveModerationDecision = async (
        action,
        note,
        issueType,
        reviewedPdf,
    ) => {
        if (!selectedReviewRecord) {
            return;
        }

        switch (action) {
            case 'approved':
                return approveRecord(selectedReviewRecord, note, reviewedPdf);
            case 'approved-published':
                return approveAndPublishRecord(
                    selectedReviewRecord,
                    note,
                    reviewedPdf,
                );
            case 'published':
                return publishRecord(selectedReviewRecord, note, reviewedPdf);
            case 'flagged':
                return flagRecord(selectedReviewRecord, null, note, issueType);
            case 'returned':
                return returnRecordToDraft(selectedReviewRecord, note);
            case 'archived':
                return archiveRecord(selectedReviewRecord, note);
        }
    };

    const handleConfirmAction = async (
        note?: string,
        issueType?: ModerationIssueType,
    ) => {
        if (!confirmationRecord || !confirmationAction) {
            return;
        }

        if (confirmationAction === 'flag') {
            if (confirmationDuplicate) {
                await flagDuplicateRecord(
                    confirmationRecord,
                    confirmationDuplicate,
                    note ?? '',
                );
            } else {
                await flagRecord(
                    confirmationRecord,
                    null,
                    note,
                    issueType ?? 'other_manual_review',
                );
            }
        }

        if (confirmationAction === 'return_to_draft') {
            await returnRecordToDraft(confirmationRecord, note);
        }

        if (confirmationAction === 'archive') {
            await archiveRecord(confirmationRecord, note);
        }
    };

    const handleDuplicateFlag = (match: DuplicateResearchMatch) => {
        setComparisonMatch(null);
        setConfirmationRecord(makeDuplicateModerationRecord(match));
        setConfirmationAction('flag');
        setConfirmationDuplicate(match);
    };

    const handleMarkNotDuplicate = async (match: DuplicateResearchMatch) => {
        setIsActionLoading(true);

        try {
            await dismissDuplicateResearchMatch(match);
            setDuplicates((current) =>
                current.filter((item) => item.id !== match.id),
            );

            setComparisonMatch(null);
            setReloadVersion((version) => version + 1);
            setFeedback({
                type: 'success',
                message: `${match.matchingTitle} was removed from duplicate alerts.`,
            });
        } catch (caught) {
            await refreshAfterModerationConflict(caught);
            setFeedback({
                type: 'error',
                message:
                    caught instanceof Error
                        ? caught.message
                        : 'Unable to dismiss duplicate match.',
            });
        } finally {
            setIsActionLoading(false);
        }
    };

    const handleExport = async (options: ModerationReportExportOptions) => {
        setIsExporting(true);

        try {
            const result = await exportModerationReport(options, {
                ...filters,
                search: [filters.search, topbarSearch]
                    .filter(Boolean)
                    .join(' ')
                    .trim(),
            });
            setFeedback({
                type: 'success',
                message: `${result.fileName} was downloaded.`,
            });
            setIsExportOpen(false);
        } catch (caught) {
            setFeedback({
                type: 'error',
                message:
                    caught instanceof Error
                        ? caught.message
                        : 'Unable to export moderation report.',
            });
        } finally {
            setIsExporting(false);
        }
    };

    return (
        <AdminLayout search={topbarSearch} onSearchChange={setTopbarSearch}>
            <main className="px-4 py-8 lg:px-8">
                <div className="mx-auto flex max-w-[1230px] flex-col gap-6">
                    <ModerationHeader onExport={() => setIsExportOpen(true)} />

                    {error ? (
                        <div className="rounded-[10px] border border-[#fecaca] bg-[#fef2f2] px-4 py-3 text-sm text-[#b91c1c]">
                            <p role="alert">{error}</p>
                            <button
                                type="button"
                                className="mt-2 font-semibold underline"
                                onClick={() =>
                                    setQueueRetry((version) => version + 1)
                                }
                            >
                                Retry queue
                            </button>
                        </div>
                    ) : null}

                    <ModerationSummaryCards
                        summary={summary}
                        isLoading={isLoading}
                    />

                    <section className="overflow-hidden rounded-[14px] border border-[#e5e7eb] bg-white shadow-[0_1px_3px_rgba(0,0,0,0.1),0_1px_2px_-1px_rgba(0,0,0,0.1)]">
                        <ModerationFilterControls
                            filters={filters}
                            agencies={agencies}
                            years={years}
                            onFiltersChange={setFilters}
                        />
                        <FlaggedResearchTable
                            records={records}
                            isLoading={isLoading}
                            currentPage={effectiveCurrentPage}
                            totalPages={totalPages}
                            totalResults={totalResults}
                            rowsPerPage={rowsPerPage}
                            onPageChange={(page) =>
                                setCurrentPage(
                                    Math.min(Math.max(page, 1), totalPages),
                                )
                            }
                            onView={(record) =>
                                setSelectedDetailsRecord(record)
                            }
                            onReview={(record) => {
                                setSelectedDetailsRecord(null);
                                setSelectedReviewRecord(record);
                            }}
                            onFlag={(record) =>
                                openConfirmation(record, 'flag')
                            }
                            onReturnToDraft={(record) =>
                                openConfirmation(record, 'return_to_draft')
                            }
                            onArchive={(record) =>
                                openConfirmation(record, 'archive')
                            }
                        />
                    </section>

                    <DuplicateDetectionPanel
                        matches={duplicates}
                        pagination={duplicatePagination}
                        onPageChange={setDuplicatePage}
                        isLoading={duplicatesLoading}
                        error={duplicatesError}
                        onRetry={() =>
                            setDuplicateRetry((version) => version + 1)
                        }
                        onViewComparison={setComparisonMatch}
                        onFlagForReview={handleDuplicateFlag}
                    />

                    <DuplicateInvestigationPanel
                        revision={reloadVersion}
                        onResolved={() =>
                            setReloadVersion((version) => version + 1)
                        }
                    />
                    <ModerationActivityLog
                        activities={activityError ? [] : activities}
                        isLoading={activityLoading}
                        error={activityError}
                        onRetry={() =>
                            setActivityRetry((version) => version + 1)
                        }
                    />
                </div>
            </main>

            <ResearchModerationDetailsModal
                record={selectedDetailsRecord}
                open={Boolean(selectedDetailsRecord)}
                onOpenChange={(open) => {
                    if (!open) {
                        setSelectedDetailsRecord(null);
                    }
                }}
                onReview={(record) => {
                    setSelectedDetailsRecord(null);
                    setSelectedReviewRecord(record);
                }}
            />

            <ReviewResearchRecordModal
                key={selectedReviewRecord?.id ?? 'closed-review'}
                record={selectedReviewRecord}
                open={Boolean(selectedReviewRecord)}
                isSaving={isActionLoading}
                onOpenChange={(open) => {
                    if (!open && !isActionLoading) {
                        setSelectedReviewRecord(null);
                    }
                }}
                onSave={handleReviewSave}
            />

            <ModerationConfirmationModal
                key={`${confirmationRecord?.id ?? 'closed'}-${confirmationAction ?? 'none'}`}
                record={confirmationRecord}
                action={confirmationAction}
                open={Boolean(confirmationRecord && confirmationAction)}
                isSaving={isActionLoading}
                duplicateReview={Boolean(confirmationDuplicate)}
                onOpenChange={(open) => {
                    if (!open) {
                        closeConfirmation();
                    }
                }}
                onConfirm={handleConfirmAction}
            />

            <DuplicateComparisonModal
                match={comparisonMatch}
                open={Boolean(comparisonMatch)}
                onOpenChange={(open) => {
                    if (!open) {
                        setComparisonMatch(null);
                    }
                }}
                onFlagForReview={handleDuplicateFlag}
                isSaving={isActionLoading}
                onMarkNotDuplicate={handleMarkNotDuplicate}
            />

            <ExportModerationReportModal
                open={isExportOpen}
                isExporting={isExporting}
                onOpenChange={setIsExportOpen}
                onExport={handleExport}
            />
        </AdminLayout>
    );
}
