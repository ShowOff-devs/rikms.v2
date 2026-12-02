import { describe, expect, it } from 'vitest';
import {
    calculatePARPhysicalVariance,
    calculatePARUtilization,
} from '@/features/reports/par/calculations';
import { parWorkflow } from '@/features/reports/par/workflow';
import { assertReportDocumentType } from '@/features/reports/shared/hydration';
import { terminalReportWorkflow } from '@/features/reports/terminal/workflow';
import type { AgencyResearchRecord } from '@/lib/agency/agency-research-service';
import {
    parseReportRecovery,
    reportRecoveryKey,
    serializeReportRecovery,
} from '@/lib/upload/draft-recovery';
import type { ReportHighlightsData } from '@/types/upload/reportWorkflow';

function record(
    overrides: Partial<AgencyResearchRecord> = {},
): AgencyResearchRecord {
    return {
        id: 41,
        title: 'Report',
        authors: [],
        status: 'draft',
        ...overrides,
    };
}

describe('independent report workflow boundaries', () => {
    it('keeps document types and reporting periods independent', () => {
        expect(parWorkflow.documentType).toBe('project-accomplishment');
        expect(parWorkflow.reportingPeriods).toEqual([
            'Q1',
            'Q2',
            'Q3',
            'Q4',
            'Annual',
        ]);
        expect(parWorkflow.reportingPeriods).not.toContain('Final');

        expect(terminalReportWorkflow.documentType).toBe('terminal-report');
        expect(terminalReportWorkflow.reportingPeriods).toEqual(['Final']);
    });

    it('enforces document-specific reporting-period schemas', () => {
        const parDetails = parWorkflow.createInitialData().details;
        const terminalDetails =
            terminalReportWorkflow.createInitialData().details;

        expect(
            parWorkflow.stepSchemas.details.safeParse({
                ...parDetails,
                reportingPeriod: 'Final',
            }).success,
        ).toBe(false);
        expect(
            terminalReportWorkflow.stepSchemas.details.safeParse({
                ...terminalDetails,
                reportingPeriod: 'Q1',
            }).success,
        ).toBe(false);
    });

    it('does not share mutable initial workflow state', () => {
        const first = parWorkflow.createInitialData();
        const second = parWorkflow.createInitialData();

        first.details.reportTitle = 'Changed';

        expect(second.details.reportTitle).toBe('');
        expect(terminalReportWorkflow.createInitialData().documentType).toBe(
            'terminal-report',
        );
    });

    it('maps independent payloads without accepting a document override', () => {
        const par = parWorkflow.createInitialData();
        par.details.serverUpdatedAt = '2026-11-17T10:00:00Z';
        par.details.serverDraftVersion = 8;
        const terminal = terminalReportWorkflow.createInitialData();

        expect(parWorkflow.mapPayload(par)).toMatchObject({
            category: 'Project Accomplishment Report',
            expected_updated_at: '2026-11-17T10:00:00Z',
            expected_draft_version: 8,
        });
        expect(terminalReportWorkflow.mapPayload(terminal).category).toBe(
            'Terminal Report',
        );
        expect(() => parWorkflow.mapPayload(terminal)).toThrow(
            'Expected a Project Accomplishment Report workflow.',
        );
    });

    it('rejects explicit and legacy drafts belonging to the other workflow', () => {
        expect(() =>
            assertReportDocumentType(
                record({ document_type: 'terminal-report' }),
                'project-accomplishment',
            ),
        ).toThrow('different report workflow');

        expect(() =>
            assertReportDocumentType(
                record({
                    document_type: null,
                    category: 'Terminal Report',
                }),
                'project-accomplishment',
            ),
        ).toThrow('different report workflow');
    });

    it('hydrates the matching draft with server concurrency fields intact', () => {
        const hydrated = parWorkflow.hydrate(
            record({
                document_type: 'project-accomplishment',
                updated_at: '2026-11-17T10:00:00Z',
                report_detail: {
                    draft_version: 5,
                    reporting_period: 'Q2',
                },
            }),
            'DOST',
        );

        expect(hydrated).toMatchObject({
            documentType: 'project-accomplishment',
            selectedWorkflow: 'project-accomplishment',
            details: {
                researchId: '41',
                agency: 'DOST',
                reportingPeriod: 'Q2',
                serverUpdatedAt: '2026-11-17T10:00:00Z',
                serverDraftVersion: 5,
            },
        });
        expect(() =>
            terminalReportWorkflow.hydrate(
                record({
                    document_type: 'project-accomplishment',
                }),
            ),
        ).toThrow('different report workflow');
    });

    it('accepts an unambiguous legacy report and rejects ambiguous evidence', () => {
        expect(() =>
            assertReportDocumentType(
                record({
                    document_type: null,
                    category: 'Project Accomplishment Report',
                }),
                'project-accomplishment',
            ),
        ).not.toThrow();

        expect(() =>
            assertReportDocumentType(
                record({ document_type: null, category: 'Report' }),
                'project-accomplishment',
            ),
        ).toThrow('ambiguous report type');

        expect(() =>
            assertReportDocumentType(
                record({
                    document_type: null,
                    category: 'Terminal Report',
                    files: [
                        {
                            id: 9,
                            research_id: 41,
                            original_name: 'par.pdf',
                            mime_type: 'application/pdf',
                            file_type: 'project-accomplishment',
                            status: 'active',
                            size_bytes: 10,
                        },
                    ],
                }),
                'project-accomplishment',
            ),
        ).toThrow('ambiguous report type');
    });

    it('keeps browser recovery namespaces separated by document type', () => {
        const common = { agencyId: '7', userId: '19', draftId: '41' };
        const parKey = reportRecoveryKey({
            ...common,
            documentType: parWorkflow.recovery.documentType,
        });
        const terminalKey = reportRecoveryKey({
            ...common,
            documentType: terminalReportWorkflow.recovery.documentType,
        });

        expect(parKey).not.toBe(terminalKey);
        expect(parKey).toContain('project-accomplishment');
        expect(terminalKey).toContain('terminal-report');
    });

    it('maps and hydrates PAR-only monitoring fields without changing Terminal payloads', () => {
        const par = parWorkflow.createInitialData();
        par.details.periodStartDate = '2026-04-01';
        par.financials.periodReleasedAmount = 400;
        par.financials.periodUsedBudget = 300;
        par.highlights.issues = [
            {
                description: 'Delay',
                impact: 'One week',
                status: 'monitoring',
            },
        ];
        const payload = parWorkflow.mapPayload(par);

        expect(payload.report_details).toMatchObject({
            period_start_date: '2026-04-01',
            period_released_amount: 400,
            period_utilized_amount: 300,
        });
        expect(payload.par_issues?.[0]).toMatchObject({
            description: 'Delay',
            status: 'monitoring',
        });
        expect(
            terminalReportWorkflow.mapPayload(
                terminalReportWorkflow.createInitialData(),
            ),
        ).not.toHaveProperty('par_issues');
    });

    it('handles PAR calculations without treating missing or zero denominators as data', () => {
        expect(calculatePARPhysicalVariance(10, 12)).toBe(2);
        expect(calculatePARPhysicalVariance(null, 12)).toBeNull();
        expect(calculatePARUtilization(400, 300)).toBe(75);
        expect(calculatePARUtilization(0, 0)).toBeNull();
        expect(calculatePARUtilization(null, 0)).toBeNull();
    });

    it('recovers safe PAR monitoring fields while omitting concurrency identifiers', () => {
        const data = parWorkflow.createInitialData();
        data.details.serverDraftVersion = 9;
        data.details.serverUpdatedAt = '2026-11-17T10:00:00Z';
        data.highlights.nextPeriodActivities = [
            {
                activity: 'Deploy',
                targetValue: 5,
                targetUnit: 'sites',
                dueDate: '2026-09-30',
            },
        ];
        const scope = {
            agencyId: '7',
            userId: '19',
            documentType: 'project-accomplishment' as const,
            draftId: '41',
        };
        const serialized = serializeReportRecovery(
            scope,
            {
                activeStepId: 'highlights',
                stepData: {
                    highlights: data.highlights,
                    details: data.details,
                },
            },
            { draftVersion: 9, updatedAt: '2026-11-17T10:00:00Z' },
        );
        const recovered = parseReportRecovery(serialized, scope);

        expect(
            (recovered.stepData.highlights as ReportHighlightsData)
                .nextPeriodActivities,
        ).toEqual(data.highlights.nextPeriodActivities);
        expect(recovered.stepData.details).not.toHaveProperty(
            'serverDraftVersion',
        );
        expect(recovered.stepData.details).not.toHaveProperty(
            'serverUpdatedAt',
        );
    });
});
