import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { AccessRequestStatusChart } from '@/components/admin/analytics/AccessRequestStatusChart';
import { AdminProjectReportAnalyticsSection } from '@/components/admin/analytics/AdminProjectReportAnalyticsSection';
import { AnalyticsEmptyState } from '@/components/admin/analytics/AnalyticsEmptyState';
import { AnalyticsFilters } from '@/components/admin/analytics/AnalyticsFilters';
import { AnalyticsMetricCards } from '@/components/admin/analytics/AnalyticsMetricCards';
import { ExportAnalyticsReportModal } from '@/components/admin/analytics/ExportAnalyticsReportModal';
import { MostAccessedResearchTable } from '@/components/admin/analytics/MostAccessedResearchTable';
import { PlatformUsageActivityChart } from '@/components/admin/analytics/PlatformUsageActivityChart';
import { ResearchByAgencyChart } from '@/components/admin/analytics/ResearchByAgencyChart';
import { ResearchByCategoryChart } from '@/components/admin/analytics/ResearchByCategoryChart';
import { ResearchUploadTrendsChart } from '@/components/admin/analytics/ResearchUploadTrendsChart';
import { SDGContributionChart } from '@/components/admin/analytics/SDGContributionChart';
import { SystemAnalyticsHeader } from '@/components/admin/analytics/SystemAnalyticsHeader';
import { AdminLayout } from '@/components/admin/layout/AdminLayout';
import { useResetOnInputsChange } from '@/hooks/use-reset-page-on-filter-change';
import {
    exportSystemAnalyticsReport,
    getSystemAnalytics,
} from '@/lib/admin/system-analytics-service';
import type {
    AccessRequestStatusSummary,
    AnalyticsExportDateRange,
    AnalyticsExportOptions,
    MostAccessedResearch,
    PlatformUsageActivity,
    ResearchByAgency,
    ResearchByCategory,
    ResearchUploadTrend,
    SDGContribution,
    SystemAnalyticsFilterOptions,
    SystemAnalyticsFilters,
    SystemAnalyticsMetric,
} from '@/types/system-analytics';

type SystemAnalyticsState = {
    metrics: SystemAnalyticsMetric[];
    uploadTrends: ResearchUploadTrend[];
    researchByAgency: ResearchByAgency[];
    researchByCategory: ResearchByCategory[];
    sdgContribution: SDGContribution[];
    mostAccessedResearch: MostAccessedResearch[];
    accessRequestStatus: AccessRequestStatusSummary;
    platformUsageActivity: PlatformUsageActivity[];
    filterOptions: SystemAnalyticsFilterOptions;
};

type AnalyticsView = 'system' | 'project-reports';

const initialFilters: SystemAnalyticsFilters = {};

const emptyFilterOptions: SystemAnalyticsFilterOptions = {
    agencies: [],
    publicationYears: [],
    researchCategories: [],
    sdgs: [],
    documentTypes: [],
    accessTypes: [],
    statuses: [],
};

const emptyAnalyticsState: SystemAnalyticsState = {
    metrics: [],
    uploadTrends: [],
    researchByAgency: [],
    researchByCategory: [],
    sdgContribution: [],
    mostAccessedResearch: [],
    accessRequestStatus: {
        approved: 0,
        pending: 0,
        denied: 0,
    },
    platformUsageActivity: [],
    filterOptions: emptyFilterOptions,
};

function hasData(analytics: SystemAnalyticsState) {
    return analytics.metrics.some((metric) => metric.value > 0);
}

export function SystemAnalyticsPage() {
    const permissions = usePage().props.auth.adminPermissions ?? [];
    const canExport =
        permissions.includes('*') || permissions.includes('analytics.export');
    const [search, setSearch] = useState('');
    const [filters, setFilters] =
        useState<SystemAnalyticsFilters>(initialFilters);
    const [analytics, setAnalytics] =
        useState<SystemAnalyticsState>(emptyAnalyticsState);
    const [isLoading, setIsLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [feedback, setFeedback] = useState<string | null>(null);
    const [headerRange, setHeaderRange] =
        useState<AnalyticsExportDateRange>('this-year');
    const [isExportOpen, setIsExportOpen] = useState(false);
    const [isExporting, setIsExporting] = useState(false);
    const [activeView, setActiveView] = useState<AnalyticsView>(() =>
        typeof window !== 'undefined' &&
        new URLSearchParams(window.location.search).get('view') ===
            'project-reports'
            ? 'project-reports'
            : 'system',
    );

    useEffect(() => {
        const url = new URL(window.location.href);

        if (activeView === 'project-reports') {
            url.searchParams.set('view', 'project-reports');
        } else {
            url.searchParams.delete('view');
        }

        window.history.replaceState(
            window.history.state,
            '',
            `${url.pathname}${url.search}`,
        );
    }, [activeView]);

    useResetOnInputsChange([activeView, filters, headerRange], () => {
        if (activeView === 'system') {
            setIsLoading(true);
        }
    });

    useEffect(() => {
        if (activeView !== 'system') {
            return undefined;
        }

        let isCurrent = true;

        getSystemAnalytics(filters, headerRange)
            .then((payload) => {
                if (!isCurrent) {
                    return;
                }

                setAnalytics(payload);
                setError(null);
            })
            .catch(() => {
                if (!isCurrent) {
                    return;
                }

                setError('Unable to load system analytics data.');
            })
            .finally(() => {
                if (isCurrent) {
                    setIsLoading(false);
                }
            });

        return () => {
            isCurrent = false;
        };
    }, [activeView, filters, headerRange]);

    useEffect(() => {
        if (!feedback) {
            return undefined;
        }

        const timeout = window.setTimeout(() => setFeedback(null), 4500);

        return () => window.clearTimeout(timeout);
    }, [feedback]);

    const updateFilters = (nextFilters: SystemAnalyticsFilters) => {
        setFeedback(null);
        setFilters(nextFilters);
    };

    const clearFilters = () => {
        updateFilters(initialFilters);
    };

    const handleExport = async (options: AnalyticsExportOptions) => {
        setIsExporting(true);

        try {
            const result = await exportSystemAnalyticsReport(options, filters);

            setFeedback(`${result.fileName} was downloaded.`);
            setIsExportOpen(false);
        } catch {
            setError(
                'Unable to export the analytics report. Please try again.',
            );
        } finally {
            setIsExporting(false);
        }
    };

    const renderHeader = (exporting: boolean, onExport: () => void) => (
        <>
            <SystemAnalyticsHeader
                title={
                    activeView === 'system'
                        ? 'System Analytics'
                        : 'Project Report Analytics'
                }
                description={
                    activeView === 'system'
                        ? 'Analyze research activity, system usage, and agency contributions across the RIKMS platform.'
                        : 'Review regional Terminal Report and Project Accomplishment Report metrics across agencies.'
                }
                selectedRange={headerRange}
                isExporting={exporting}
                onRangeChange={
                    activeView === 'system'
                        ? (range) =>
                              setHeaderRange(range as AnalyticsExportDateRange)
                        : undefined
                }
                onExport={canExport ? onExport : undefined}
            />

            <AnalyticsViewSwitch
                activeView={activeView}
                onViewChange={setActiveView}
            />
        </>
    );

    return (
        <AdminLayout search={search} onSearchChange={setSearch}>
            <main className="px-4 py-8 lg:px-8">
                <div className="mx-auto flex max-w-[1230px] flex-col gap-6">
                    {activeView === 'project-reports' ? (
                        <AdminProjectReportAnalyticsSection
                            canExport={canExport}
                            renderHeader={renderHeader}
                        />
                    ) : (
                        <>
                            {renderHeader(isExporting, () =>
                                setIsExportOpen(true),
                            )}
                            <AnalyticsFilters
                                filters={filters}
                                options={analytics.filterOptions}
                                onFiltersChange={updateFilters}
                                onClearFilters={clearFilters}
                            />

                            {error && (
                                <div className="rounded-[10px] border border-[#fecaca] bg-[#fef2f2] px-4 py-3 text-sm text-[#b91c1c]">
                                    {error}
                                </div>
                            )}

                            {feedback && (
                                <div
                                    role="status"
                                    className="rounded-[10px] border border-[#b9f8cf] bg-[#f0fdf4] px-4 py-3 text-sm font-medium text-[#008236]"
                                >
                                    {feedback}
                                </div>
                            )}

                            <AnalyticsMetricCards
                                metrics={analytics.metrics}
                                isLoading={isLoading}
                            />

                            {!isLoading && !hasData(analytics) ? (
                                <AnalyticsEmptyState
                                    onClearFilters={clearFilters}
                                />
                            ) : (
                                <>
                                    <section className="grid gap-6 xl:grid-cols-2">
                                        <ResearchUploadTrendsChart
                                            data={analytics.uploadTrends}
                                            isLoading={isLoading}
                                        />
                                        <ResearchByAgencyChart
                                            data={analytics.researchByAgency}
                                            isLoading={isLoading}
                                        />
                                    </section>

                                    <section className="grid gap-6 xl:grid-cols-2">
                                        <ResearchByCategoryChart
                                            data={analytics.researchByCategory}
                                            isLoading={isLoading}
                                        />
                                        <SDGContributionChart
                                            data={analytics.sdgContribution}
                                            isLoading={isLoading}
                                        />
                                    </section>

                                    <MostAccessedResearchTable
                                        records={analytics.mostAccessedResearch}
                                        isLoading={isLoading}
                                    />

                                    <section className="grid gap-6 xl:grid-cols-2">
                                        <AccessRequestStatusChart
                                            data={analytics.accessRequestStatus}
                                            isLoading={isLoading}
                                        />
                                        <PlatformUsageActivityChart
                                            recentOnly={
                                                headerRange === 'all-time'
                                            }
                                            data={
                                                analytics.platformUsageActivity
                                            }
                                            isLoading={isLoading}
                                        />
                                    </section>
                                </>
                            )}
                        </>
                    )}
                </div>
            </main>

            {canExport && isExportOpen && (
                <ExportAnalyticsReportModal
                    open
                    isExporting={isExporting}
                    onOpenChange={setIsExportOpen}
                    onExport={handleExport}
                    defaultDateRange={headerRange}
                />
            )}
        </AdminLayout>
    );
}

function AnalyticsViewSwitch({
    activeView,
    onViewChange,
}: {
    activeView: AnalyticsView;
    onViewChange: (view: AnalyticsView) => void;
}) {
    const views: { id: AnalyticsView; label: string }[] = [
        { id: 'system', label: 'System Analytics' },
        { id: 'project-reports', label: 'Project Report Analytics' },
    ];

    return (
        <div
            className="inline-flex w-fit rounded-[12px] border border-[#e5e7eb] bg-white p-1 shadow-[0px_1px_2px_rgba(0,0,0,0.04)]"
            role="tablist"
            aria-label="Analytics views"
        >
            {views.map((view) => (
                <button
                    key={view.id}
                    type="button"
                    role="tab"
                    aria-selected={activeView === view.id}
                    onClick={() => onViewChange(view.id)}
                    className={`rounded-[10px] px-4 py-2 text-sm font-medium transition ${
                        activeView === view.id
                            ? 'bg-[#1e3a8a] text-white'
                            : 'text-[#4a5565] hover:bg-[#f9fafb]'
                    }`}
                >
                    {view.label}
                </button>
            ))}
        </div>
    );
}
