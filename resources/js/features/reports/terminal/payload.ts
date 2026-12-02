import type { AgencyResearchPayload } from '@/lib/agency/agency-research-service';
import { mapReportWorkflowToResearchPayload } from '@/lib/upload/services/report-upload-service';
import type {
    ReportWorkflowData,
    TerminalReportWorkflowData,
} from '@/types/upload/reportWorkflow';

export function asTerminalReportWorkflow(
    data: ReportWorkflowData,
): TerminalReportWorkflowData {
    if (data.documentType !== 'terminal-report') {
        throw new Error('Expected a Terminal Report workflow.');
    }

    return data as TerminalReportWorkflowData;
}

export function mapTerminalReportPayload(
    data: TerminalReportWorkflowData,
): AgencyResearchPayload {
    return mapReportWorkflowToResearchPayload(data);
}
