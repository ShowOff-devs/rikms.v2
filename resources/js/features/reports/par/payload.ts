import type { AgencyResearchPayload } from '@/lib/agency/agency-research-service';
import {
    hasMeaningfulPerformanceProject,
    mapReportWorkflowToResearchPayload,
} from '@/lib/upload/services/report-upload-service';
import type {
    ProjectAccomplishmentReportWorkflowData,
    ReportWorkflowData,
} from '@/types/upload/reportWorkflow';

function persistedId(value?: string): number | undefined {
    return value && /^[1-9]\d*$/.test(value) ? Number(value) : undefined;
}

export function asPARWorkflow(
    data: ReportWorkflowData,
): ProjectAccomplishmentReportWorkflowData {
    if (data.documentType !== 'project-accomplishment') {
        throw new Error('Expected a Project Accomplishment Report workflow.');
    }

    return data as ProjectAccomplishmentReportWorkflowData;
}

export function mapPARPayload(
    data: ProjectAccomplishmentReportWorkflowData,
): AgencyResearchPayload {
    const payload = mapReportWorkflowToResearchPayload(data);
    const performanceRows = data.performance.performanceProjects.filter(
        hasMeaningfulPerformanceProject,
    );

    return {
        ...payload,
        report_details: {
            ...payload.report_details,
            period_start_date: data.details.periodStartDate || null,
            period_end_date: data.details.periodEndDate || null,
            period_allotted_budget:
                data.financials.periodAllocatedBudget ?? null,
            period_released_amount:
                data.financials.periodReleasedAmount ?? null,
            period_obligated_amount:
                data.financials.periodObligatedAmount ?? null,
            period_utilized_amount: data.financials.periodUsedBudget ?? null,
        },
        performance_items: (payload.performance_items ?? []).map(
            (item, index) => ({
                ...item,
                cumulative_target_value:
                    performanceRows[index]?.cumulativeTargetValue ?? null,
                cumulative_actual_value:
                    performanceRows[index]?.cumulativeActualValue ?? null,
                variance_explanation:
                    performanceRows[index]?.varianceExplanation || null,
            }),
        ),
        par_issues: (data.highlights.issues ?? []).map((issue, index) => ({
            id: persistedId(issue.id),
            description: issue.description,
            impact: issue.impact,
            status: issue.status,
            sort_order: index,
        })),
        par_corrective_actions: (data.highlights.correctiveActions ?? []).map(
            (action, index) => ({
                id: persistedId(action.id),
                par_issue_id: persistedId(action.issueId) ?? null,
                description: action.description,
                owner: action.owner,
                due_date: action.dueDate || null,
                status: action.status,
                sort_order: index,
            }),
        ),
        par_next_period_activities: (
            data.highlights.nextPeriodActivities ?? []
        ).map((activity, index) => ({
            id: persistedId(activity.id),
            activity: activity.activity,
            target_value: activity.targetValue,
            target_unit: activity.targetUnit,
            due_date: activity.dueDate || null,
            sort_order: index,
        })),
    };
}
