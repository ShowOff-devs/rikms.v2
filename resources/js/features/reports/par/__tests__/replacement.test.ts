import { expect, it, vi } from 'vitest';
import { confirmPARReplacement } from '@/features/reports/par/replacement';
import { parWorkflow } from '@/features/reports/par/workflow';
import type { PARMainPdfState } from '@/lib/agency/agency-research-service';
import { ApiError } from '@/lib/api-client';

const expected = { fileId: 1, version: 4 };
const state = (
    operation: string | null,
    file = 2,
    version = 5,
): PARMainPdfState => ({
    draft_version: version,
    can_replace: true,
    updated_at: null,
    file: {
        id: file,
        name: 'replacement.pdf',
        size: 1024,
        type: 'application/pdf',
        operation_id: operation,
    },
});

it('accepts the replacement only when its operation identity and new version match', async () => {
    const read = vi.fn();
    await expect(
        confirmPARReplacement(
            expected,
            'selected',
            read,
            async () => state('selected'),
            vi.fn(),
        ),
    ).resolves.toMatchObject({ draft_version: 5, file: { id: 2 } });
    expect(read).not.toHaveBeenCalled();
});

it('reconciles a lost response without issuing another write', async () => {
    const replace = vi.fn().mockRejectedValue(new TypeError('Response lost'));
    const read = vi.fn().mockResolvedValue(state('selected'));
    const checking = vi.fn();
    await expect(
        confirmPARReplacement(expected, 'selected', read, replace, checking),
    ).resolves.toEqual(state('selected'));
    expect(replace).toHaveBeenCalledOnce();
    expect(read).toHaveBeenCalledOnce();
    expect(checking).toHaveBeenCalledOnce();
});

it('keeps the old file on rejection and never adopts another operation as this one', async () => {
    const rejection = new ApiError('Unsafe PDF.', 422);
    const read = vi.fn().mockResolvedValue(state('another-operation'));
    await expect(
        confirmPARReplacement(
            expected,
            'selected',
            read,
            async () => {
                throw rejection;
            },
            vi.fn(),
        ),
    ).rejects.toBe(rejection);
    expect(read).not.toHaveBeenCalled();
    await expect(
        confirmPARReplacement(
            expected,
            'selected',
            read,
            async () => {
                throw new TypeError('Response lost');
            },
            vi.fn(),
        ),
    ).rejects.toMatchObject({ status: 409 });
});

it('preserves saved metadata text while clearing stale AI applicability after refresh', () => {
    const record = parWorkflow.hydrate({
        id: 5,
        title: 'Saved title',
        abstract: 'Saved abstract',
        authors: [],
        document_type: 'project-accomplishment',
        status: 'draft',
        capabilities: { can_update: true },
        public_metadata_fields: ['title'],
        files: [
            {
                id: 2,
                research_id: 5,
                original_name: 'replacement.pdf',
                mime_type: 'application/pdf',
                size_bytes: 1024,
                status: 'active',
                file_type: 'project-accomplishment',
                metadata: { par_replacement: { previous_file_id: 1 } },
            },
        ],
    });
    expect(record.details).toMatchObject({
        uploadedFileId: '2',
        parMainPdfCanReplace: true,
        parPdfWasReplaced: true,
    });
    expect(record.aiMetadata).toMatchObject({
        extractedMetadata: { title: 'Saved title' },
        aiAnalysisCompleted: false,
        metadataValidated: false,
        aiGeneratedFields: [],
    });
});
