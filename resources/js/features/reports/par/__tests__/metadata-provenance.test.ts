import { describe, expect, it } from 'vitest';
import { parWorkflow } from '@/features/reports/par/workflow';
import type { AgencyAiResults } from '@/lib/agency/agency-ai-results-service';
import type { AgencyResearchRecord } from '@/lib/agency/agency-research-service';
import { serializeReportRecovery } from '@/lib/upload/draft-recovery';
import { verifiedPARAnalysisFromResults } from '@/lib/upload/services/report-upload-service';

const checksum = 'a'.repeat(64);
const initial = parWorkflow.createInitialData();
const details = {
    ...initial.details,
    researchId: '17',
    uploadedFileId: '3',
    serverDraftVersion: 4,
    reportTitle: 'Manual title',
};
const results: AgencyAiResults = {
    research_id: 17,
    agency_id: 9,
    status: 'completed',
    authoritative_file: { id: 3, checksum },
    metadata_evidence: {
        research_id: 17,
        file_id: 3,
        checksum,
        applied_fields: ['abstract'],
    },
    can_apply: true,
    draft_version: 4,
    ai_metadata: {
        result_type: 'ai_metadata',
        status: 'completed',
        processing_status: 'completed',
        extracted_abstract: 'Extracted abstract',
    },
    pdf_parsing_result: { result_type: 'pdf_parsing', status: 'completed' },
    sdg_classification: {
        result_type: 'sdg_classification',
        status: 'completed',
    },
};

describe('PAR metadata provenance', () => {
    it('leaves access settings untouched on an existing draft and uses the edited Details values', () => {
        const draft = parWorkflow.hydrate({
            id: 17,
            document_type: 'project-accomplishment',
            title: 'Old title',
            abstract: 'Old description',
            access_level: 'private',
            embargo_until: '2027-01-01',
            external_url: 'https://example.test/report',
            public_metadata_fields: ['title', 'abstract'],
        } as AgencyResearchRecord);
        draft.details.reportTitle = 'Corrected report title';
        draft.details.reportDescription = 'Corrected report description';
        const payload = parWorkflow.mapPayload(draft);
        expect(payload).not.toHaveProperty('access_level');
        expect(payload).not.toHaveProperty('embargo_until');
        expect(payload).not.toHaveProperty('external_url');
        expect(payload).toMatchObject({
            title: 'Corrected report title',
            abstract: 'Corrected report description',
            public_metadata: [
                { key: 'title', value: 'Corrected report title' },
                { key: 'abstract', value: 'Corrected report description' },
            ],
        });
        expect(parWorkflow.mapPayload(initial)).toHaveProperty(
            'access_level',
            'request_required',
        );
    });

    it('round-trips supplementary text independently of public selection and keeps it out of browser recovery', () => {
        const draft = parWorkflow.hydrate({
            id: 17,
            document_type: 'project-accomplishment',
            title: 'Project',
            abstract: 'Confidential abstract fixture',
            public_metadata_fields: ['title'],
            public_metadata: [
                {
                    key: 'methodology',
                    label: 'Methodology',
                    value: 'Legacy text',
                },
            ],
        } as AgencyResearchRecord);
        expect(draft.aiMetadata.extractedMetadata.methodology).toBe(
            'Legacy text',
        );
        draft.aiMetadata.extractedMetadata.methodology =
            'Agency-only methodology';
        const payload = parWorkflow.mapPayload(draft);
        expect(payload.par_supplementary_metadata?.methodology).toBe(
            'Agency-only methodology',
        );
        expect(payload.public_metadata?.map((entry) => entry.key)).toEqual([
            'title',
        ]);
        const snapshot = serializeReportRecovery(
            {
                agencyId: '9',
                userId: 'test-user',
                documentType: 'project-accomplishment',
                draftId: '17',
            },
            {
                activeStepId: 'ai-metadata',
                stepData: {
                    details: draft.details,
                    'ai-metadata': draft.aiMetadata,
                },
            },
            undefined,
            { baseStepData: {}, fieldPolicy: parWorkflow.recovery.fields },
        );
        expect(snapshot).not.toContain('Agency-only methodology');
        expect(snapshot).not.toContain('Confidential abstract fixture');
        const reloaded = parWorkflow.hydrate({
            id: 17,
            document_type: 'project-accomplishment',
            par_supplementary_metadata: payload.par_supplementary_metadata,
            public_metadata: payload.public_metadata,
            public_metadata_fields: payload.public_metadata_fields,
        } as AgencyResearchRecord);
        expect(reloaded.aiMetadata.extractedMetadata.methodology).toBe(
            'Agency-only methodology',
        );
    });

    it('hydrates saved values and visibility without fabricating AI completion', () => {
        const draft = parWorkflow.hydrate({
            id: 17,
            document_type: 'project-accomplishment',
            title: 'Saved title',
            abstract: 'Saved abstract',
            public_metadata_fields: ['title'],
        } as AgencyResearchRecord);

        expect(draft.aiMetadata).toMatchObject({
            aiAnalysisCompleted: false,
            extractionStatus: 'idle',
            extractedMetadata: {
                title: 'Saved title',
                abstract: 'Saved abstract',
            },
            selectedPublicMetadata: ['title'],
            aiGeneratedFields: [],
        });
    });

    it('exposes only verified, nonempty suggestions and leaves official fields and visibility alone', () => {
        const analysis = verifiedPARAnalysisFromResults(details, results);

        expect(analysis).toMatchObject({
            aiAnalysisCompleted: true,
            suggestions: { title: '', abstract: 'Extracted abstract' },
            suggestedFields: ['abstract'],
            aiAcceptedFields: ['abstract'],
        });
        expect(analysis).not.toHaveProperty('extractedMetadata');
        expect(analysis).not.toHaveProperty('selectedPublicMetadata');
        expect(
            verifiedPARAnalysisFromResults(details, {
                ...results,
                draft_version: 5,
            })?.aiAcceptedFields,
        ).toEqual([]);
    });

    it('requires verified evidence and an explicit public choice to advance', () => {
        const verified = verifiedPARAnalysisFromResults(details, results);
        const metadata = {
            ...initial.aiMetadata,
            extractedMetadata: {
                ...initial.aiMetadata.extractedMetadata,
                title: 'Manual title',
                abstract: 'Saved abstract',
            },
            ...verified,
        };

        expect(
            parWorkflow.stepSchemas.aiMetadata.safeParse(metadata).success,
        ).toBe(false);
        const reviewed = { ...metadata, selectedPublicMetadata: ['title'] };
        expect(
            parWorkflow.stepSchemas.aiMetadata.safeParse(reviewed).success,
        ).toBe(true);
        expect(
            parWorkflow.stepSchemas.aiMetadata.safeParse({
                ...reviewed,
                analysisSourceChecksum: undefined,
            }).success,
        ).toBe(false);
    });

    it.each([{ fields: ['funding_source'] }, { fields: [] }])(
        'preserves existing public selections outside the wizard fields ($fields)',
        ({ fields }) => {
            const entry = {
                key: 'funding_source',
                label: 'Funding Source',
                value: 'Agency fund',
            };
            const draft = parWorkflow.hydrate({
                id: 17,
                document_type: 'project-accomplishment',
                title: 'Saved title',
                public_metadata_fields: fields,
                public_metadata: [entry],
            } as AgencyResearchRecord);

            expect(parWorkflow.mapPayload(draft)).toMatchObject({
                public_metadata_fields: ['funding_source'],
                public_metadata: [entry],
            });
        },
    );

    it.each(['queued', 'processing', 'failed', 'unavailable'])(
        'requires confirmation before advancing manually when AI is %s',
        (status) => {
            const analysis = verifiedPARAnalysisFromResults(details, {
                ...results,
                status,
                metadata_evidence: null,
            });
            expect(analysis).toBeNull();
            const editableMetadata = {
                ...initial.aiMetadata,
                extractedMetadata: {
                    ...initial.aiMetadata.extractedMetadata,
                    title: 'Manual title',
                    abstract: 'Manual abstract',
                },
                selectedPublicMetadata: ['title'],
            };
            expect(
                parWorkflow.stepSchemas.aiMetadata.safeParse(editableMetadata)
                    .success,
            ).toBe(false);
        },
    );

    it('accepts confirmed manual metadata without an abstract or public selection', () => {
        const metadata = {
            ...initial.aiMetadata,
            manualMetadataFileId: '42',
            extractedMetadata: {
                ...initial.aiMetadata.extractedMetadata,
                title: 'Title verified against the PDF',
            },
        };

        expect(
            parWorkflow.stepSchemas.aiMetadata.safeParse(metadata).success,
        ).toBe(true);
    });

    it('rejects missing suggestions and evidence for a different research record or PDF', () => {
        expect(
            verifiedPARAnalysisFromResults(
                { ...details, researchId: '24' },
                results,
            ),
        ).toBeNull();
        expect(
            verifiedPARAnalysisFromResults(
                { ...details, uploadedFileId: '4' },
                results,
            ),
        ).toBeNull();
        expect(
            verifiedPARAnalysisFromResults(details, {
                ...results,
                authoritative_file: { id: 3, checksum: 'b'.repeat(64) },
            }),
        ).toBeNull();
        expect(
            verifiedPARAnalysisFromResults(details, {
                ...results,
                ai_metadata: {
                    ...results.ai_metadata,
                    extracted_abstract: ' ',
                },
            }),
        ).toBeNull();
    });
});
