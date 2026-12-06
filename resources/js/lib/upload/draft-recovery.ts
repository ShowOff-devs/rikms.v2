import type { ReportDocumentType } from '@/types/upload/reportWorkflow';
import type {
    UploadDraftStatus,
    UploadStepId,
    UploadWizardState,
    UploadWizardStepData,
} from '@/types/uploadWizard';

const RECOVERY_VERSION = 3;
const LEGACY_RECOVERY_VERSION = 2;
const NEW_DRAFT_ID = 'new';
const MAX_RECOVERY_BYTES = 1_000_000;
const MISSING = Symbol('missing');
const OMITTED_RECOVERY_KEYS = new Set([
    'agency',
    'analysisMessage',
    'extractedMetadata',
    'highlightId',
    'researchId',
    'serverDraftVersion',
    'serverUpdatedAt',
    'supportingFiles',
    'uploadedFile',
    'uploadedFileId',
    'uploadedFileName',
    'uploadedFileSize',
    'uploadedFileType',
    '__proto__',
    'constructor',
    'prototype',
]);

export type ReportRecoveryScope = {
    agencyId: string;
    userId: string;
    documentType: ReportDocumentType;
    draftId?: string | null;
};

export type ReportRecoveryFieldPolicy = Partial<
    Record<UploadStepId, readonly string[]>
>;

export type ReportRecoverySnapshot = {
    version: typeof RECOVERY_VERSION;
    sourceVersion: typeof RECOVERY_VERSION | typeof LEGACY_RECOVERY_VERSION;
    scope: Required<ReportRecoveryScope>;
    savedAt: string;
    activeStepId: UploadStepId;
    baseStepData: UploadWizardState['stepData'] | null;
    stepData: UploadWizardState['stepData'];
};

export type ReportRecoveryConflictChoice = 'local' | 'remote';
export type ReportRecoveryConflict = {
    path: string;
    label: string;
    baseValue: unknown;
    localValue: unknown;
    remoteValue: unknown;
    kind: 'field' | 'created' | 'deleted' | 'unsafe-array';
};
export type ReportRecoveryMergeResult = {
    stepData: UploadWizardState['stepData'];
    conflicts: ReportRecoveryConflict[];
    requiresReview: boolean;
};

type RecoverySerializationOptions = {
    baseStepData: UploadWizardState['stepData'];
    fieldPolicy: ReportRecoveryFieldPolicy;
    omittedKeys?: readonly string[];
};
type LegacyRecoverySnapshot = Omit<
    ReportRecoverySnapshot,
    'version' | 'sourceVersion' | 'baseStepData'
> & {
    version: typeof LEGACY_RECOVERY_VERSION;
    baseServerDraftVersion?: number | null;
    baseServerUpdatedAt?: string | null;
};
type ValueOrMissing = unknown | typeof MISSING;

function normalizedScope(
    scope: ReportRecoveryScope,
): Required<ReportRecoveryScope> {
    const draftId = scope.draftId?.trim();

    return {
        agencyId: scope.agencyId.trim(),
        userId: scope.userId.trim(),
        documentType: scope.documentType,
        draftId:
            draftId && /^[1-9]\d*$/u.test(draftId) ? draftId : NEW_DRAFT_ID,
    };
}

function sameScope(
    first: Required<ReportRecoveryScope>,
    second: Required<ReportRecoveryScope>,
) {
    return (
        first.agencyId === second.agencyId &&
        first.userId === second.userId &&
        first.documentType === second.documentType &&
        first.draftId === second.draftId
    );
}

function sanitizeStepData(
    stepData: UploadWizardState['stepData'],
    fieldPolicy?: ReportRecoveryFieldPolicy,
    additionalOmittedKeys: readonly string[] = [],
) {
    const omittedKeys = new Set([
        ...OMITTED_RECOVERY_KEYS,
        ...additionalOmittedKeys,
    ]);
    const selected: UploadWizardState['stepData'] = {};

    for (const [stepId, data] of Object.entries(stepData)) {
        if (!data) {
            continue;
        }

        const allowedFields = fieldPolicy?.[stepId as UploadStepId];

        if (fieldPolicy && !allowedFields) {
            continue;
        }

        const source = data as Record<string, unknown>;
        selected[stepId as UploadStepId] = allowedFields
            ? Object.fromEntries(
                  allowedFields
                      .filter((field) => Object.hasOwn(source, field))
                      .map((field) => [field, source[field]]),
              )
            : source;
    }

    const serialized = JSON.stringify(selected, (key, value) => {
        if (omittedKeys.has(key)) {
            return undefined;
        }

        if (
            (typeof File !== 'undefined' && value instanceof File) ||
            (typeof Blob !== 'undefined' && value instanceof Blob)
        ) {
            return undefined;
        }

        return value;
    });

    return JSON.parse(serialized) as UploadWizardState['stepData'];
}

function isScopeAndPayload(value: unknown): value is LegacyRecoverySnapshot {
    if (!value || typeof value !== 'object') {
        return false;
    }

    const candidate = value as {
        version?: number;
        savedAt?: unknown;
        scope?: Partial<Required<ReportRecoveryScope>>;
        activeStepId?: unknown;
        stepData?: unknown;
    };

    return (
        (candidate.version === RECOVERY_VERSION ||
            candidate.version === LEGACY_RECOVERY_VERSION) &&
        typeof candidate.savedAt === 'string' &&
        typeof candidate.scope?.agencyId === 'string' &&
        typeof candidate.scope.userId === 'string' &&
        (candidate.scope.documentType === 'terminal-report' ||
            candidate.scope.documentType === 'project-accomplishment') &&
        typeof candidate.scope.draftId === 'string' &&
        typeof candidate.activeStepId === 'string' &&
        Boolean(candidate.stepData) &&
        typeof candidate.stepData === 'object'
    );
}

function isPlainObject(
    value: ValueOrMissing,
): value is Record<string, unknown> {
    return (
        value !== MISSING &&
        value !== null &&
        typeof value === 'object' &&
        !Array.isArray(value)
    );
}

function valuesEqual(first: ValueOrMissing, second: ValueOrMissing): boolean {
    if (first === MISSING || second === MISSING) {
        return first === second;
    }

    if (Object.is(first, second)) {
        return true;
    }

    if (Array.isArray(first) && Array.isArray(second)) {
        return (
            first.length === second.length &&
            first.every((value, index) => valuesEqual(value, second[index]))
        );
    }

    if (isPlainObject(first) && isPlainObject(second)) {
        const keys = new Set([...Object.keys(first), ...Object.keys(second)]);

        return [...keys].every((key) =>
            valuesEqual(
                Object.hasOwn(first, key) ? first[key] : MISSING,
                Object.hasOwn(second, key) ? second[key] : MISSING,
            ),
        );
    }

    return false;
}

function conflictValue(value: ValueOrMissing): unknown {
    return value === MISSING ? { missing: true } : value;
}

function conflictLabel(path: string): string {
    return path
        .replace(/\.([A-Za-z0-9_-]+)/gu, ' > $1')
        .replace(/\[([^\]]+)\]/gu, ' ($1)')
        .replace(/([a-z])([A-Z])/gu, '$1 $2')
        .replace(/^./u, (character) => character.toUpperCase());
}

function stableIdentity(value: unknown): string | null {
    if (!isPlainObject(value)) {
        return null;
    }

    const id = value.id;

    return typeof id === 'string' && id.trim() !== ''
        ? id
        : typeof id === 'number' && Number.isFinite(id)
          ? String(id)
          : null;
}

function arrayIdentityMap(value: unknown[]): Map<string, unknown> | null {
    const entries = new Map<string, unknown>();

    for (const item of value) {
        const identity = stableIdentity(item);

        if (!identity || entries.has(identity)) {
            return null;
        }

        entries.set(identity, item);
    }

    return entries;
}

function resolvedConflict(
    path: string,
    base: ValueOrMissing,
    local: ValueOrMissing,
    remote: ValueOrMissing,
    conflicts: ReportRecoveryConflict[],
    resolutions: Record<string, ReportRecoveryConflictChoice>,
    kind: ReportRecoveryConflict['kind'] = 'field',
): ValueOrMissing {
    conflicts.push({
        path,
        label: conflictLabel(path),
        baseValue: conflictValue(base),
        localValue: conflictValue(local),
        remoteValue: conflictValue(remote),
        kind,
    });

    return resolutions[path] === 'local' ? local : remote;
}

function mergeArray(
    path: string,
    base: unknown[],
    local: unknown[],
    remote: unknown[],
    conflicts: ReportRecoveryConflict[],
    resolutions: Record<string, ReportRecoveryConflictChoice>,
): ValueOrMissing {
    const containsObjects = [...base, ...local, ...remote].some(isPlainObject);

    if (!containsObjects) {
        return resolvedConflict(
            path,
            base,
            local,
            remote,
            conflicts,
            resolutions,
        );
    }

    const baseMap = arrayIdentityMap(base);
    const localMap = arrayIdentityMap(local);
    const remoteMap = arrayIdentityMap(remote);

    if (!baseMap || !localMap || !remoteMap) {
        return resolvedConflict(
            path,
            base,
            local,
            remote,
            conflicts,
            resolutions,
            'unsafe-array',
        );
    }

    const identities = [
        ...remoteMap.keys(),
        ...localMap.keys(),
        ...baseMap.keys(),
    ].filter((identity, index, values) => values.indexOf(identity) === index);
    const merged: unknown[] = [];

    for (const identity of identities) {
        const item = mergeValue(
            `${path}[${identity}]`,
            baseMap.has(identity) ? baseMap.get(identity) : MISSING,
            localMap.has(identity) ? localMap.get(identity) : MISSING,
            remoteMap.has(identity) ? remoteMap.get(identity) : MISSING,
            conflicts,
            resolutions,
        );

        if (item !== MISSING) {
            merged.push(item);
        }
    }

    return merged;
}

function mergeValue(
    path: string,
    base: ValueOrMissing,
    local: ValueOrMissing,
    remote: ValueOrMissing,
    conflicts: ReportRecoveryConflict[],
    resolutions: Record<string, ReportRecoveryConflictChoice>,
): ValueOrMissing {
    if (valuesEqual(local, base)) {
        return remote;
    }

    if (valuesEqual(remote, base)) {
        return local;
    }

    if (valuesEqual(local, remote)) {
        return local;
    }

    if (Array.isArray(base) && Array.isArray(local) && Array.isArray(remote)) {
        return mergeArray(path, base, local, remote, conflicts, resolutions);
    }

    if (isPlainObject(local) && isPlainObject(remote)) {
        const baseObject = isPlainObject(base) ? base : {};
        const merged: Record<string, unknown> = {};
        const keys = new Set([
            ...Object.keys(baseObject),
            ...Object.keys(local),
            ...Object.keys(remote),
        ]);

        for (const key of keys) {
            const value = mergeValue(
                `${path}.${key}`,
                Object.hasOwn(baseObject, key) ? baseObject[key] : MISSING,
                Object.hasOwn(local, key) ? local[key] : MISSING,
                Object.hasOwn(remote, key) ? remote[key] : MISSING,
                conflicts,
                resolutions,
            );

            if (value !== MISSING) {
                merged[key] = value;
            }
        }

        return merged;
    }

    const kind =
        local === MISSING
            ? 'deleted'
            : remote === MISSING
              ? 'created'
              : 'field';

    return resolvedConflict(
        path,
        base,
        local,
        remote,
        conflicts,
        resolutions,
        kind,
    );
}

export function browserRecoveryUserId(email: string) {
    let hash = 2166136261;

    for (const character of email.trim().toLocaleLowerCase()) {
        hash ^= character.codePointAt(0) ?? 0;
        hash = Math.imul(hash, 16777619);
    }

    return `legacy-${(hash >>> 0).toString(36)}`;
}

export function reportRecoveryKey(scope: ReportRecoveryScope) {
    const normalized = normalizedScope(scope);

    return [
        'rikms.report-recovery.v3',
        normalized.documentType,
        encodeURIComponent(normalized.agencyId),
        encodeURIComponent(normalized.userId),
        normalized.draftId,
    ].join('.');
}

export function legacyReportRecoveryKey(scope: ReportRecoveryScope) {
    return reportRecoveryKey(scope).replace(
        'rikms.report-recovery.v3',
        'rikms.report-recovery.v2',
    );
}

export function reportDocumentLabel(documentType: ReportDocumentType) {
    return documentType === 'project-accomplishment'
        ? 'Project Accomplishment Report'
        : 'Terminal Report';
}

export function serializeReportRecovery(
    scope: ReportRecoveryScope,
    state: Pick<UploadWizardState, 'stepData' | 'activeStepId'>,
    _legacyServerVersion?: unknown,
    options?: RecoverySerializationOptions,
) {
    const snapshot: ReportRecoverySnapshot = {
        version: RECOVERY_VERSION,
        sourceVersion: RECOVERY_VERSION,
        scope: normalizedScope(scope),
        savedAt: new Date().toISOString(),
        activeStepId: state.activeStepId,
        baseStepData: options
            ? sanitizeStepData(
                  options.baseStepData,
                  options.fieldPolicy,
                  options.omittedKeys,
              )
            : null,
        stepData: sanitizeStepData(
            state.stepData,
            options?.fieldPolicy,
            options?.omittedKeys,
        ),
    };

    return JSON.stringify(snapshot);
}

export function migrateLegacyTerminalReportRecovery(
    value: string,
    scope: ReportRecoveryScope,
) {
    if (scope.documentType !== 'terminal-report') {
        throw new Error(
            'Legacy recovery is only available for Terminal Reports.',
        );
    }

    const parsed = JSON.parse(value) as Partial<
        Pick<UploadWizardState, 'stepData' | 'activeStepId'>
    >;

    if (
        !parsed.stepData ||
        typeof parsed.stepData !== 'object' ||
        typeof parsed.activeStepId !== 'string'
    ) {
        throw new Error('The legacy browser recovery snapshot is invalid.');
    }

    return serializeReportRecovery(
        scope,
        { stepData: parsed.stepData, activeStepId: parsed.activeStepId },
        { draftVersion: null, updatedAt: null },
    );
}

export function parseReportRecovery(
    value: string,
    expectedScope: ReportRecoveryScope,
) {
    if (value.length > MAX_RECOVERY_BYTES) {
        throw new Error('The browser recovery snapshot is invalid.');
    }

    const parsed = JSON.parse(value) as unknown;

    if (
        !isScopeAndPayload(parsed) ||
        !sameScope(parsed.scope, normalizedScope(expectedScope))
    ) {
        throw new Error('The browser recovery snapshot is invalid.');
    }

    if (parsed.version === LEGACY_RECOVERY_VERSION) {
        return {
            version: RECOVERY_VERSION,
            sourceVersion: LEGACY_RECOVERY_VERSION,
            scope: parsed.scope,
            savedAt: parsed.savedAt,
            activeStepId: parsed.activeStepId,
            baseStepData: null,
            stepData: parsed.stepData,
        } satisfies ReportRecoverySnapshot;
    }

    const current = parsed as unknown as Partial<ReportRecoverySnapshot>;

    if (
        current.sourceVersion !== RECOVERY_VERSION ||
        (current.baseStepData !== null &&
            typeof current.baseStepData !== 'object')
    ) {
        throw new Error('The browser recovery snapshot is invalid.');
    }

    return current as ReportRecoverySnapshot;
}

export function mergeReportRecoveryStepData(
    baseStepData: UploadWizardState['stepData'] | null,
    recoveredStepData: UploadWizardState['stepData'],
    serverStepData: UploadWizardState['stepData'],
    fieldPolicy: ReportRecoveryFieldPolicy,
    resolutions: Record<string, ReportRecoveryConflictChoice> = {},
    omittedKeys: readonly string[] = [],
): ReportRecoveryMergeResult {
    const base = sanitizeStepData(baseStepData ?? {}, fieldPolicy, omittedKeys);
    const local = sanitizeStepData(recoveredStepData, fieldPolicy, omittedKeys);
    const remote = sanitizeStepData(serverStepData, fieldPolicy, omittedKeys);
    const merged: UploadWizardState['stepData'] = { ...serverStepData };
    const conflicts: ReportRecoveryConflict[] = [];

    for (const [stepId, fields] of Object.entries(fieldPolicy)) {
        const baseStep = (base[stepId as UploadStepId] ?? {}) as Record<
            string,
            unknown
        >;
        const localStep = (local[stepId as UploadStepId] ?? {}) as Record<
            string,
            unknown
        >;
        const remoteStep = (remote[stepId as UploadStepId] ?? {}) as Record<
            string,
            unknown
        >;
        const mergedStep = {
            ...(serverStepData[stepId as UploadStepId] ?? {}),
        } as Record<string, unknown>;

        for (const field of fields ?? []) {
            const value = mergeValue(
                `${stepId}.${field}`,
                Object.hasOwn(baseStep, field) ? baseStep[field] : MISSING,
                Object.hasOwn(localStep, field) ? localStep[field] : MISSING,
                Object.hasOwn(remoteStep, field) ? remoteStep[field] : MISSING,
                conflicts,
                resolutions,
            );

            if (value === MISSING) {
                delete mergedStep[field];
            } else {
                mergedStep[field] = value;
            }
        }

        merged[stepId as UploadStepId] = mergedStep as UploadWizardStepData;
    }

    return {
        stepData: merged,
        conflicts,
        requiresReview: baseStepData === null,
    };
}

export function shouldPersistReportRecovery(status: UploadDraftStatus) {
    return status === 'unsaved' || status === 'error';
}
