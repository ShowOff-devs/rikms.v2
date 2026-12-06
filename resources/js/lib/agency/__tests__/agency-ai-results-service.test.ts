import { beforeEach, describe, expect, it, vi } from 'vitest';
import {
    applyAgencyAiResult,
    processAgencyAiResults,
    reviewAgencyAiResult,
    waitForAgencyAiProcessing,
} from '@/lib/agency/agency-ai-results-service';
import { fetchApi } from '@/lib/api-client';

vi.mock('@/lib/api-client', () => ({
    fetchApi: vi.fn(),
}));

const mockedFetchApi = vi.mocked(fetchApi);

describe('agency AI result mutations', () => {
    beforeEach(() => mockedFetchApi.mockReset());

    it('sends explicit acceptance to the research-scoped review endpoint', async () => {
        mockedFetchApi.mockResolvedValue({ data: {}, message: '', meta: {} });

        await reviewAgencyAiResult('12', 'result-1', 'accepted', 'Reviewed');

        expect(mockedFetchApi).toHaveBeenCalledWith(
            '/api/agency/research/12/ai-results/result-1/review',
            {
                method: 'POST',
                body: JSON.stringify({
                    review_status: 'accepted',
                    notes: 'Reviewed',
                }),
            },
        );
    });

    it('sends selected fields with the optimistic draft token', async () => {
        mockedFetchApi.mockResolvedValue({ data: {}, message: '', meta: {} });

        await applyAgencyAiResult('12', 'result-1', {
            fields: ['title', 'abstract'],
            expected_draft_version: 7,
        });

        expect(mockedFetchApi).toHaveBeenCalledWith(
            '/api/agency/research/12/ai-results/result-1/apply',
            {
                method: 'POST',
                body: JSON.stringify({
                    fields: ['title', 'abstract'],
                    expected_draft_version: 7,
                }),
            },
        );
    });

    it('accepts the queued run contract and polls until completion', async () => {
        const queuedRun = {
            processing_id: 'run-1',
            status: 'queued' as const,
            queue: 'ai-processing',
            reused: false,
            research_id: 12,
            file_id: 30,
            stages: {},
        };
        const processingRun = { ...queuedRun, status: 'processing' as const };
        const completedRun = { ...queuedRun, status: 'completed' as const };

        mockedFetchApi
            .mockResolvedValueOnce({ data: queuedRun, message: '', meta: {} })
            .mockResolvedValueOnce({
                data: processingRun,
                message: '',
                meta: {},
            })
            .mockResolvedValueOnce({
                data: completedRun,
                message: '',
                meta: {},
            });

        const run = await processAgencyAiResults('12');
        const terminal = await waitForAgencyAiProcessing('12', run, {
            initialDelayMs: 0,
            maximumDelayMs: 0,
            timeoutMs: 1_000,
        });

        expect(terminal.status).toBe('completed');
        expect(mockedFetchApi).toHaveBeenNthCalledWith(
            1,
            '/api/agency/research/12/ai-results/process',
            { method: 'POST', signal: undefined },
        );
        expect(mockedFetchApi).toHaveBeenNthCalledWith(
            2,
            '/api/agency/research/12/ai-processing/run-1',
            { signal: undefined },
        );
    });

    it.each(['failed', 'stale'] as const)(
        'stops polling on the %s terminal state',
        async (status) => {
            const run = {
                processing_id: 'run-terminal',
                status,
                queue: 'ai-processing',
                reused: false,
                research_id: 12,
                file_id: 30,
                stages: {},
            };

            await expect(
                waitForAgencyAiProcessing('12', run),
            ).rejects.toThrow(status === 'stale' ? 'source PDF changed' : 'failed');
            expect(mockedFetchApi).not.toHaveBeenCalled();
        },
    );
});
