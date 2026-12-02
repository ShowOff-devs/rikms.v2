import type { AgencyResearchRecord } from '@/lib/agency/agency-research-service';
import { ApiError, apiMessage } from '@/lib/api-client';

export const parConflictMessage =
    'Your report was changed in another session. Review the latest version before continuing.';

export function parDraftConflict() {
    return new ApiError(parConflictMessage, 409);
}

export function parWriteMessage(error: unknown, fallback: string) {
    if (error instanceof ApiError) {
        return error.status === 409 ? parConflictMessage : error.message;
    }

    return apiMessage(error, fallback);
}

export function uncertainWrite(error: unknown) {
    return !(error instanceof ApiError) || error.status >= 500;
}

export function sameDraftCheckpoint(
    saved: AgencyResearchRecord,
    current: AgencyResearchRecord,
) {
    const version = saved.report_detail?.draft_version ?? null;
    const currentVersion = current.report_detail?.draft_version ?? null;

    return (
        saved.id === current.id &&
        version === currentVersion &&
        (version !== null || saved.updated_at === current.updated_at) &&
        current.status === 'draft'
    );
}

export function requirePARRecord(record: AgencyResearchRecord, id?: number) {
    if (
        !Number.isSafeInteger(record?.id) ||
        record.id <= 0 ||
        (id !== undefined && record.id !== id) ||
        record.document_type !== 'project-accomplishment'
    ) {
        throw new Error('Unable to verify the saved PAR record.');
    }

    return record;
}

export function createPARWriteLock() {
    let pending = false;

    return {
        isPending: () => pending,
        run: async <T>(operation: () => Promise<T>): Promise<T> => {
            if (pending) {
                throw new Error('A report request is already in progress.');
            }

            pending = true;

            try {
                return await operation();
            } finally {
                pending = false;
            }
        },
    };
}

export async function attemptPARPdf<T>(
    upload: () => Promise<T>,
    refresh: () => Promise<boolean>,
    confirmed: (file: T) => void,
    uncertain: () => void,
    rejected: () => void,
) {
    let result: T;

    try {
        result = await upload();
    } catch (error) {
        if (
            !uncertainWrite(error) &&
            !(error instanceof ApiError && error.status === 409)
        ) {
            rejected();

            throw error;
        }

        uncertain();

        if (await refresh()) {
            return 'reconciled';
        }

        throw error;
    }

    confirmed(result);
    await refresh();

    return 'uploaded';
}

export async function attemptPARSubmission(
    pending: AgencyResearchRecord | null,
    save: () => Promise<AgencyResearchRecord>,
    read: (id: number) => Promise<AgencyResearchRecord>,
    submit: (draft: AgencyResearchRecord) => Promise<AgencyResearchRecord>,
    setPending: (draft: AgencyResearchRecord | null) => void,
) {
    const reconcile = async (draft: AgencyResearchRecord) => {
        const remote = requirePARRecord(await read(draft.id), draft.id);

        if (remote.submitted_at) {
            setPending(null);

            return remote;
        }

        if (!sameDraftCheckpoint(draft, remote)) {
            throw parDraftConflict();
        }

        return null;
    };

    if (pending) {
        const submitted = await reconcile(pending);

        if (submitted) {
            return submitted;
        }

        setPending(null);
    }

    const draft = await save();

    try {
        const submitted = requirePARRecord(await submit(draft), draft.id);

        if (!submitted.submitted_at) {
            throw new Error('The response did not confirm submission.');
        }

        return submitted;
    } catch (error) {
        if (uncertainWrite(error)) {
            setPending(draft);
            const submitted = await reconcile(draft);

            if (submitted) {
                return submitted;
            }
        }

        throw error;
    }
}

export function parRetryStorageKey(scope: string) {
    return `rikms:par-create:${scope}`;
}

export function newPARCreationKey() {
    // getRandomValues is also available on local HTTP development origins.
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (byte) =>
        byte.toString(16).padStart(2, '0'),
    ).join('');

    return [
        hex.slice(0, 8),
        hex.slice(8, 12),
        hex.slice(12, 16),
        hex.slice(16, 20),
        hex.slice(20),
    ].join('-');
}
