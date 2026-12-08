export type ProjectReportType = 'terminal-report' | 'project-accomplishment';

export type ReportingPeriod = 'Q1' | 'Q2' | 'Q3' | 'Q4' | 'Annual' | 'Final';

export type ReportCompletenessClassification =
    'not_started' | 'incomplete' | 'complete';

export type BudgetClassification =
    | 'not_reported'
    | 'not_utilized'
    | 'low'
    | 'moderate'
    | 'high'
    | 'fully_utilized'
    | 'overutilized';

export type AccomplishmentClassification =
    | 'not_reported'
    | 'not_started'
    | 'in_progress'
    | 'substantially_complete'
    | 'complete';

export type ProjectReportWorkflowStatus =
    | 'draft'
    | 'submitted'
    | 'under_review'
    | 'approved'
    | 'rejected'
    | 'published'
    | 'archived'
    | 'superseded';

export type ProjectReportAnalyticsFilters = {
    agency_id?: string;
    report_type?: ProjectReportType | 'all';
    publication_year?: string;
    reporting_period?: ReportingPeriod | 'all';
    workflow_status?: ProjectReportWorkflowStatus | 'all';
    completeness?: ReportCompletenessClassification | 'all';
    budget_classification?: BudgetClassification | 'all';
    accomplishment_classification?: AccomplishmentClassification | 'all';
    funding_source?: string;
    date_from?: string;
    date_to?: string;
    period_date_from?: string;
    period_date_to?: string;
    project_id?: string;
    count_mode?: 'versions' | 'logical';
};

export type ProjectReportSummary = {
    total_reports: number;
    terminal_reports: number;
    project_accomplishment_reports: number;
    complete_reports: number;
    incomplete_reports: number;
    not_started_reports: number;
    submitted_reports: number;
    approved_reports: number;
    published_reports: number;
    reports_with_financial_data: number;
    reports_without_financial_data: number;
    reports_with_comparable_budget: number;
    total_allotted_budget: string | null;
    total_released_amount: string | null;
    total_obligated_amount: string | null;
    total_utilized_amount: string | null;
    total_remaining_balance: string | null;
    overall_utilization_percentage: number | null;
    count_mode?: 'versions' | 'logical';
    counted_reports?: number;
    counting?: ProjectReportCounting;
};

export type ProjectReportCounting = {
    research_version_count: number;
    logical_report_count: number;
    logical_report_series_count: number;
    logical_project_count: number;
    legacy_unassociated_report_count: number;
};

export type PARFinancialAnalytics = {
    reports_with_data: number;
    reports_without_data: number;
    allotted_amount: string;
    released_amount: string;
    obligated_amount: string;
    utilized_amount: string;
    utilization_percentage: number | null;
    project_count?: number;
    excluded_unassociated_reports?: number;
};

export type PARMonitoringAnalytics = {
    counting: ProjectReportCounting;
    par: {
        logical_report_count: number;
        by_reporting_year_period: Array<{
            reporting_year: number | null;
            reporting_period: string;
            count: number;
        }>;
        period_financial: PARFinancialAnalytics;
        cumulative_financial_latest_by_project: PARFinancialAnalytics;
        cumulative_selection: {
            policy: string;
            workflow_precedence: string;
            selected_workflow_statuses: Array<{
                status: string;
                count: number;
            }>;
            missing_financial_as_of_date: number;
            financial_as_of_outside_period: number;
            same_project_period_candidate_groups: number;
        };
        physical_by_unit: Array<{
            unit: string;
            indicator_count: number;
            target: string;
            actual: string;
            variance: string;
            accomplishment_percentage: number | null;
        }>;
        issues: {
            total: number;
            unresolved: number;
            by_status: Array<{ status: string; count: number }>;
        };
        corrective_actions: {
            total: number;
            overdue: number;
            due_today: number;
            by_status: Array<{ status: string; count: number }>;
            by_owner: Array<{ owner: string; count: number; overdue: number }>;
        };
        next_period_activities: {
            total: number;
            targets_by_unit: Array<{ unit: string; target: string }>;
        };
        project_reporting_history: Array<{
            project_id: number;
            project_code: string | null;
            project_title: string;
            logical_report_count: number;
            periods: Array<{
                report_type: ProjectReportType;
                reporting_year: number | null;
                reporting_period: string | null;
                workflow_status: string;
            }>;
        }>;
        project_reporting_history_meta: {
            total: number;
            returned: number;
            limit: number;
            truncated: boolean;
        };
    };
};

export type ProjectReportDistributionItem = {
    key: string;
    count: number;
    percentage: number | null;
};

export type ProjectReportStatusAnalytics = {
    report_type: ProjectReportDistributionItem[];
    workflow_status: ProjectReportDistributionItem[];
    completeness: ProjectReportDistributionItem[];
    accomplishment: ProjectReportDistributionItem[];
};

export type ProjectReportBudgetTotals = {
    key?: string;
    report_count: number;
    reports_with_financial_data: number;
    reports_without_financial_data: number;
    reports_with_comparable_budget: number;
    allotted_budget: string | null;
    released_amount: string | null;
    obligated_amount: string | null;
    utilized_amount: string | null;
    remaining_balance: string | null;
    utilization_percentage: number | null;
};

export type ProjectReportBudgetAnalytics = {
    totals: ProjectReportBudgetTotals;
    classification_distribution: ProjectReportDistributionItem[];
    by_report_type: ProjectReportBudgetTotals[];
    by_reporting_period: ProjectReportBudgetTotals[];
    by_agency?: ProjectReportAgencyComparison[];
};

export type ProjectReportAnalyticsOverview = {
    summary: ProjectReportSummary;
    status: ProjectReportStatusAnalytics;
    budget: ProjectReportBudgetAnalytics;
    agencies: ProjectReportAgencyComparison[];
    monitoring: PARMonitoringAnalytics;
};

export type AdminProjectReportAnalyticsOverview =
    ProjectReportAnalyticsOverview & {
        agency_options: {
            id: number;
            name: string;
            short_name: string | null;
        }[];
    };

export type ProjectReportAgencyComparison = {
    agency_id: number | null;
    agency_name: string | null;
    agency_short_name: string | null;
    report_count: number;
    complete_count: number;
    incomplete_count: number;
    allotted_budget: string | null;
    utilized_amount: string | null;
    remaining_balance: string | null;
    utilization_percentage: number | null;
    reports_without_financial_data: number;
};

export type ReportCompletenessResult = {
    data_status: 'reported' | 'not_applicable';
    percentage: number | null;
    completed_sections: number;
    total_sections: number;
    is_complete: boolean;
    classification: ReportCompletenessClassification | 'not_applicable';
    sections: Record<
        string,
        {
            complete: boolean;
            missing_fields: string[];
        }
    >;
};

export type ReportBudgetResult = {
    data_status: 'reported' | 'not_reported' | 'not_applicable';
    allotted_budget?: string | null;
    released_amount?: string | null;
    obligated_amount?: string | null;
    utilized_amount?: string | null;
    remaining_balance?: string | null;
    utilization_percentage?: number | null;
    classification?: BudgetClassification;
    warnings?: string[];
};

export type ReportAccomplishmentResult = {
    data_status: 'reported' | 'not_reported' | 'not_applicable';
    physical_accomplishment_percentage?: number | null;
    classification?: AccomplishmentClassification;
    performance_items_total?: number;
    performance_items_with_percentage?: number;
    calculated_item_average?: number | null;
    official_value_source?: string | null;
};

export type ProjectReportAnalyticsRecord = {
    detail_available?: boolean;
    research_id: number;
    title: string;
    agency?: {
        id: number | null;
        name: string | null;
        short_name: string | null;
    };
    report_type: ProjectReportType;
    reporting_period: string | null;
    publication_year: number | null;
    workflow_status: string;
    submitted_at: string | null;
    approved_at: string | null;
    completeness: ReportCompletenessResult;
    budget: ReportBudgetResult;
    accomplishment: ReportAccomplishmentResult;
};

export type ProjectReportContext = {
    association_status: 'associated' | 'legacy_unassociated';
    series_id: number | null;
    project_id: number | null;
    project_code: string | null;
    project_title: string | null;
    reporting_year: number | null;
    reporting_period: string | null;
    revision_number: number;
};

export type ProjectReportPerformanceItem = {
    id: number;
    project_name: string | null;
    target_value: string | null;
    actual_value: string | null;
    target_numeric_value: string | null;
    actual_numeric_value: string | null;
    unit: string | null;
    cumulative_target_value: string | null;
    cumulative_actual_value: string | null;
    physical_variance: string | null;
    variance_explanation: string | null;
    accomplishment_percentage: string | number | null;
    project_status: string | null;
    remarks: string | null;
    sort_order: number;
};

export type ProjectReportAnalyticsDetail = ProjectReportAnalyticsRecord & {
    project_start_date: string | null;
    project_end_date: string | null;
    financial_as_of_date: string | null;
    performance_items: ProjectReportPerformanceItem[];
    can_edit: boolean;
    project_context: ProjectReportContext;
    period_start_date: string | null;
    period_end_date: string | null;
    par_monitoring: null | {
        period_financial: PARDetailFinancial;
        cumulative_financial: PARDetailFinancial;
        issues: Array<{
            id: number;
            description: string;
            impact: string | null;
            status: string;
        }>;
        corrective_actions: Array<{
            id: number;
            issue_id: number | null;
            description: string;
            owner: string | null;
            due_date: string | null;
            status: string;
            is_overdue: boolean;
        }>;
        next_period_activities: Array<{
            id: number;
            activity: string;
            target_value: string | null;
            target_unit: string | null;
            due_date: string | null;
        }>;
    };
};

export type PARDetailFinancial = {
    allotted_amount: string | null;
    released_amount: string | null;
    obligated_amount: string | null;
    utilized_amount: string | null;
    utilization_percentage: number | null;
};

export type ApiPagination = {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
    from: number | null;
    to: number | null;
};

export type ProjectReportRecordsResponse = {
    data: ProjectReportAnalyticsRecord[];
    pagination: ApiPagination;
};
