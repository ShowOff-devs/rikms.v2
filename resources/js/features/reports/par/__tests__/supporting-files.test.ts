import { expect, it } from 'vitest';
import { projectAccomplishmentUploadConfig } from '@/config/upload/projectAccomplishmentUploadConfig';
import { applyPARSupportingFileWrite } from '@/features/reports/par/supporting-files';
import { createUploadWizardStore } from '@/stores/uploadWizardStore';
import type {
    ReportDetailsData,
    ReportHighlightsData,
} from '@/types/upload/reportWorkflow';

const existingFile = {
    id: '1',
    name: 'original.pdf',
    size: 10,
    type: 'application/pdf',
};
const newFile = { id: '2', name: 'new.pdf', size: 20, type: 'application/pdf' };
const expected = { researchId: '9', draftVersion: 4 };

function setup() {
    const store = createUploadWizardStore(projectAccomplishmentUploadConfig);
    const details = () =>
        store.getState().stepData.details as ReportDetailsData;
    const highlights = () =>
        store.getState().stepData.highlights as ReportHighlightsData;
    store.getState().setStepData('details', {
        ...details(),
        researchId: expected.researchId,
        serverDraftVersion: expected.draftVersion,
    });
    store.getState().setStepData('highlights', {
        ...highlights(),
        highlightId: '12',
        supportingFiles: [existingFile],
    });

    return { store, details, highlights };
}

it.each([
    {
        action: 'upload',
        change: { added: newFile },
        files: [existingFile, newFile],
    },
    { action: 'removal', change: { removedId: existingFile.id }, files: [] },
])(
    'preserves edits typed before a delayed attachment $action response',
    async ({ change, files }) => {
        const { store, details, highlights } = setup();
        const response = Promise.withResolvers<
            {
                draftVersion: number;
                updatedAt: string;
            } & typeof change
        >();
        const writing = applyPARSupportingFileWrite(
            store,
            expected,
            () => response.promise,
            () => {},
        );

        store.getState().setStepData('highlights', {
            ...highlights(),
            highlightTitle: 'Typed during the file request',
            highlightDescription: 'Edited description',
            featuredHighlight: true,
            issues: [{ description: 'New issue', impact: '', status: 'open' }],
        });
        store.getState().setStepData('details', {
            ...details(),
            reportTitle: 'Edited report title',
        });
        store.getState().setDraftStatus('unsaved');
        response.resolve({
            ...change,
            draftVersion: 5,
            updatedAt: '2026-11-26T08:00:00Z',
        });
        await writing;

        expect(highlights()).toMatchObject({
            highlightTitle: 'Typed during the file request',
            highlightDescription: 'Edited description',
            featuredHighlight: true,
            issues: [{ description: 'New issue' }],
            supportingFiles: files,
        });
        expect(details()).toMatchObject({
            reportTitle: 'Edited report title',
            serverDraftVersion: 5,
        });
        expect(store.getState().draftStatus).toBe('unsaved');
    },
);

it('rejects an attachment response if the loaded draft version changed during the request', async () => {
    const { store, details, highlights } = setup();
    const response = Promise.withResolvers<{
        added: typeof newFile;
        draftVersion: number;
        updatedAt: null;
    }>();
    const writing = applyPARSupportingFileWrite(
        store,
        expected,
        () => response.promise,
        () => {},
    );
    store
        .getState()
        .setStepData('details', { ...details(), serverDraftVersion: 6 });

    response.resolve({ added: newFile, draftVersion: 5, updatedAt: null });

    await expect(writing).rejects.toMatchObject({ status: 409 });
    expect(details().serverDraftVersion).toBe(6);
    expect(highlights().supportingFiles).toEqual([existingFile]);
});
