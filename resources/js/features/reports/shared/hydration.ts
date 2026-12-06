import type { AgencyResearchRecord } from '@/lib/agency/agency-research-service';
import type { ReportDocumentType } from '@/types/upload/reportWorkflow';

export function assertReportDocumentType(
    record: AgencyResearchRecord,
    expected: ReportDocumentType,
): void {
    if (record.document_type && record.document_type !== expected) {
        throw new Error('This draft belongs to a different report workflow.');
    }

    const activeTypes = new Set(
        (record.files ?? [])
            .filter(
                (file) =>
                    file.status === 'active' &&
                    !file.archived_at &&
                    !file.report_highlight_id &&
                    (file.file_type === 'project-accomplishment' ||
                        file.file_type === 'terminal-report'),
            )
            .map((file) => file.file_type),
    );

    if (!record.document_type) {
        if (activeTypes.size > 1) {
            throw new Error('This legacy draft has an ambiguous report type.');
        }

        const fileType = [...activeTypes][0] ?? null;
        const category = record.category?.toLowerCase() ?? '';
        const categoryType = category.includes('project accomplishment')
            ? 'project-accomplishment'
            : category.includes('terminal report')
              ? 'terminal-report'
              : null;

        if (fileType && categoryType && fileType !== categoryType) {
            throw new Error('This legacy draft has an ambiguous report type.');
        }

        const inferred = fileType ?? categoryType;

        if (!inferred) {
            throw new Error('This legacy draft has an ambiguous report type.');
        }

        if (inferred !== expected) {
            throw new Error(
                'This draft belongs to a different report workflow.',
            );
        }
    }
}
