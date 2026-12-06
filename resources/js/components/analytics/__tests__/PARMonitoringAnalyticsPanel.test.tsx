import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import { PARMonitoringAnalyticsPanel } from '@/components/analytics/PARMonitoringAnalyticsPanel';
import type { PARMonitoringAnalytics } from '@/types/project-report-analytics';

const monitoring: PARMonitoringAnalytics = {
    counting: {
        research_version_count: 3,
        logical_report_count: 2,
        logical_report_series_count: 1,
        logical_project_count: 1,
        legacy_unassociated_report_count: 1,
    },
    par: {
        logical_report_count: 2,
        by_reporting_year_period: [
            { reporting_year: 2026, reporting_period: 'Q1', count: 2 },
        ],
        period_financial: {
            reports_with_data: 2,
            reports_without_data: 0,
            allotted_amount: '100.00',
            released_amount: '80.00',
            obligated_amount: '70.00',
            utilized_amount: '40.00',
            utilization_percentage: 50,
        },
        cumulative_financial_latest_by_project: {
            reports_with_data: 1,
            reports_without_data: 0,
            allotted_amount: '500.00',
            released_amount: '400.00',
            obligated_amount: '300.00',
            utilized_amount: '200.00',
            utilization_percentage: 50,
            project_count: 1,
            excluded_unassociated_reports: 1,
        },
        cumulative_selection: {
            policy: 'reporting-year, reporting-period, financial-as-of-date',
            workflow_precedence: 'none; use workflow_status filter',
            selected_workflow_statuses: [{ status: 'submitted', count: 1 }],
            missing_financial_as_of_date: 0,
            financial_as_of_outside_period: 0,
            same_project_period_candidate_groups: 0,
        },
        physical_by_unit: [
            {
                unit: 'people',
                indicator_count: 1,
                target: '10.0000',
                actual: '12.0000',
                variance: '2.0000',
                accomplishment_percentage: 120,
            },
        ],
        issues: {
            total: 1,
            unresolved: 1,
            by_status: [{ status: 'open', count: 1 }],
        },
        corrective_actions: {
            total: 1,
            overdue: 1,
            due_today: 0,
            by_status: [{ status: 'in-progress', count: 1 }],
            by_owner: [{ owner: 'Project Lead', count: 1, overdue: 1 }],
        },
        next_period_activities: {
            total: 1,
            targets_by_unit: [{ unit: 'people', target: '8.0000' }],
        },
        project_reporting_history: [
            {
                project_id: 4,
                project_code: 'P-004',
                project_title: 'Project Four',
                logical_report_count: 1,
                periods: [
                    {
                        report_type: 'project-accomplishment',
                        reporting_year: 2026,
                        reporting_period: 'Q1',
                        workflow_status: 'submitted',
                    },
                ],
            },
        ],
        project_reporting_history_meta: {
            total: 101,
            returned: 100,
            limit: 100,
            truncated: true,
        },
    },
};

describe('PARMonitoringAnalyticsPanel', () => {
    it('keeps units, over-100 percentages, legacy counts, and financial scopes visible', () => {
        const markup = renderToStaticMarkup(
            <PARMonitoringAnalyticsPanel monitoring={monitoring} />,
        );

        expect(markup).toContain('Period financials');
        expect(markup).toContain('Latest cumulative financials by project');
        expect(markup).toContain('people');
        expect(markup).toContain('120%');
        expect(markup).toContain('Legacy unassociated');
        expect(markup).toContain('Project Four');
        expect(markup).toContain('Project Lead');
        expect(markup).toContain('Showing 100 of 101 associated projects');
    });
});
