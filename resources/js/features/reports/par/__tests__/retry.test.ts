import { describe, expect, it, vi } from 'vitest';
import {
    attemptPARPdf,
    attemptPARSubmission,
    createPARWriteLock,
    newPARCreationKey,
    parRetryStorageKey,
} from '@/features/reports/par/retry';
import type { AgencyResearchRecord } from '@/lib/agency/agency-research-service';
import { ApiError } from '@/lib/api-client';

const draft = (version: number): AgencyResearchRecord => ({
    id: 42,
    title: 'Test report',
    authors: [],
    status: 'draft',
    document_type: 'project-accomplishment',
    updated_at: '2026-11-25T00:00:00Z',
    report_detail: { draft_version: version },
});

describe('PAR retries', () => {
    it('keeps the precise PDF rejection and skips reconciliation for a known validation error', async () => {
        const error = new ApiError('Scanner rejected the PDF.', 422, {
            file: ['Scanner rejected the PDF.'],
        });
        const refresh = vi.fn();
        const rejected = vi.fn();
        await expect(
            attemptPARPdf(
                () => Promise.reject(error),
                refresh,
                vi.fn(),
                vi.fn(),
                rejected,
            ),
        ).rejects.toBe(error);
        expect(rejected).toHaveBeenCalledOnce();
        expect(refresh).not.toHaveBeenCalled();
    });

    it('reads server state after the PDF response is lost and does not repeat the upload', async () => {
        const upload = vi
            .fn()
            .mockRejectedValue(new TypeError('Network request interrupted'));
        const refresh = vi.fn().mockResolvedValue(true);
        const confirmed = vi.fn();
        await expect(
            attemptPARPdf(upload, refresh, confirmed, vi.fn(), vi.fn()),
        ).resolves.toBe('reconciled');
        expect(upload).toHaveBeenCalledOnce();
        expect(refresh).toHaveBeenCalledOnce();
        expect(confirmed).not.toHaveBeenCalled();
    });

    it('does not lose confirmation if the PDF succeeded and only the refresh failed', async () => {
        const confirmed = vi.fn();
        const refresh = vi
            .fn()
            .mockRejectedValue(new TypeError('Refresh interrupted'));
        await expect(
            attemptPARPdf(
                async () => ({ id: '3' }),
                refresh,
                confirmed,
                vi.fn(),
                vi.fn(),
            ),
        ).rejects.toThrow('Refresh interrupted');
        expect(confirmed).toHaveBeenCalledWith({ id: '3' });
        expect(refresh).toHaveBeenCalledOnce();
    });

    it('passes the newly saved version into each submit including a corrected retry', async () => {
        const validation = new ApiError('Required period.', 422);
        const save = vi
            .fn()
            .mockResolvedValueOnce(draft(2))
            .mockResolvedValueOnce(draft(3));
        const submit = vi
            .fn()
            .mockRejectedValueOnce(validation)
            .mockResolvedValueOnce({
                ...draft(3),
                status: 'submitted',
                submitted_at: '2026-11-25',
            });
        const read = vi.fn();
        await expect(
            attemptPARSubmission(null, save, read, submit, vi.fn()),
        ).rejects.toBe(validation);
        await expect(
            attemptPARSubmission(null, save, read, submit, vi.fn()),
        ).resolves.toMatchObject({ status: 'submitted' });
        expect(submit).toHaveBeenNthCalledWith(1, draft(2));
        expect(submit).toHaveBeenNthCalledWith(2, draft(3));
        expect(read).not.toHaveBeenCalled();
    });

    it('confirms a lost submission response using a read without duplicate writes', async () => {
        const saved = draft(2);
        const submitted = {
            ...saved,
            status: 'submitted',
            submitted_at: '2026-11-25',
        };
        const read = vi.fn().mockResolvedValue(submitted);
        const submit = vi
            .fn()
            .mockRejectedValue(new TypeError('Connection interrupted'));
        const save = vi.fn().mockResolvedValue(saved);
        const pending = vi.fn();
        await expect(
            attemptPARSubmission(null, save, read, submit, pending),
        ).resolves.toEqual(submitted);
        await expect(
            attemptPARSubmission(saved, save, read, submit, pending),
        ).resolves.toEqual(submitted);
        expect(save).toHaveBeenCalledOnce();
        expect(submit).toHaveBeenCalledOnce();
        expect(read).toHaveBeenCalledWith(42);
        expect(pending).toHaveBeenLastCalledWith(null);
    });

    it('rejects a later server version before retrying an unresolved submission', async () => {
        const save = vi.fn();
        const submit = vi.fn();
        await expect(
            attemptPARSubmission(
                draft(2),
                save,
                async () => draft(3),
                submit,
                vi.fn(),
            ),
        ).rejects.toMatchObject({ status: 409 });
        expect(save).not.toHaveBeenCalled();
        expect(submit).not.toHaveBeenCalled();
    });

    it('rejects overlapping writes synchronously and releases the lock after failure', async () => {
        const lock = createPARWriteLock();
        let finish: (value: number) => void = () => undefined;
        const active = lock.run(
            () =>
                new Promise<number>((resolve) => {
                    finish = resolve;
                }),
        );
        const duplicate = vi.fn();
        await expect(lock.run(duplicate)).rejects.toThrow(
            'already in progress',
        );
        expect(duplicate).not.toHaveBeenCalled();
        finish(1);
        await expect(active).resolves.toBe(1);
        await expect(
            lock.run(async () => {
                throw new Error('Rejected');
            }),
        ).rejects.toThrow('Rejected');
        await expect(lock.run(async () => 2)).resolves.toBe(2);
    });

    it('generates an opaque UUID and scopes PAR creation keys by recovery identity', () => {
        expect(newPARCreationKey()).toMatch(
            /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/,
        );
        expect(parRetryStorageKey('agency-a:user-1')).not.toBe(
            parRetryStorageKey('agency-b:user-1'),
        );
    });
});
