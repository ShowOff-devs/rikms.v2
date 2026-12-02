import { RotateCcw, Trash2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import type {
    ReportRecoveryConflict,
    ReportRecoveryConflictChoice,
} from '@/lib/upload/draft-recovery';

type ReportRecoveryPromptProps = {
    documentLabel: string;
    conflicts: ReportRecoveryConflict[];
    requiresReview: boolean;
    onRestore: (
        resolutions: Record<string, ReportRecoveryConflictChoice>,
    ) => void;
    onDiscard: () => void;
};

export function recoveryConflictsResolved(
    conflicts: ReportRecoveryConflict[],
    resolutions: Record<string, ReportRecoveryConflictChoice>,
): boolean {
    return conflicts.every((conflict) => Boolean(resolutions[conflict.path]));
}

function displayValue(value: unknown): string {
    if (
        value &&
        typeof value === 'object' &&
        'missing' in value &&
        value.missing === true
    ) {
        return 'Not present';
    }

    if (value === null) {
        return 'Null';
    }

    if (value === '') {
        return 'Empty text';
    }

    if (typeof value === 'boolean') {
        return value ? 'Yes' : 'No';
    }

    if (typeof value === 'string' || typeof value === 'number') {
        return String(value);
    }

    const serialized = JSON.stringify(value);

    return serialized.length > 240
        ? `${serialized.slice(0, 237)}…`
        : serialized;
}

export default function ReportRecoveryPrompt({
    documentLabel,
    conflicts,
    requiresReview,
    onRestore,
    onDiscard,
}: ReportRecoveryPromptProps) {
    const promptRef = useRef<HTMLElement>(null);
    const [resolutions, setResolutions] = useState<
        Record<string, ReportRecoveryConflictChoice>
    >({});
    const allResolved = recoveryConflictsResolved(conflicts, resolutions);

    useEffect(() => {
        promptRef.current?.focus();
    }, []);

    return (
        <section
            ref={promptRef}
            tabIndex={-1}
            role="alertdialog"
            aria-labelledby="report-recovery-title"
            aria-describedby="report-recovery-description"
            className="rounded-[14px] border border-[#fcd34d] bg-[#fffbeb] p-6 text-[#78350f] shadow-sm"
        >
            <h2 id="report-recovery-title" className="text-base font-bold">
                Review unsaved {documentLabel} changes
            </h2>
            {documentLabel === 'Project Accomplishment Report' && (
                <p className="mt-2 text-sm">
                    Browser recovery excludes unsaved metadata text. The draft
                    keeps the metadata last confirmed by the server.
                </p>
            )}
            <p
                id="report-recovery-description"
                className="mt-2 text-sm leading-6"
            >
                {conflicts.length > 0
                    ? 'The saved server draft and this browser copy changed the same information. Choose which value to keep for every conflict. Nothing will be saved until you use Save Draft.'
                    : requiresReview
                      ? 'This older browser recovery has no comparison baseline. Review the recovered information before saving, or discard it and keep the server version.'
                      : 'Unsaved changes were safely compared with the latest server draft. Restore them for review or discard them and continue with the server version.'}
            </p>

            {conflicts.length > 0 ? (
                <div className="mt-5 space-y-4" aria-live="polite">
                    {conflicts.map((conflict) => (
                        <fieldset
                            key={conflict.path}
                            className="rounded-lg border border-[#f6d48b] bg-white p-4"
                        >
                            <legend className="px-1 text-sm font-semibold">
                                {conflict.label}
                            </legend>
                            {conflict.kind === 'unsafe-array' ? (
                                <p className="mb-3 text-xs">
                                    These entries do not have stable identities,
                                    so the collection must be reviewed as a
                                    whole.
                                </p>
                            ) : null}
                            <div className="grid gap-3 sm:grid-cols-2">
                                {(
                                    [
                                        ['remote', 'Saved server version'],
                                        ['local', 'Unsaved browser version'],
                                    ] as const
                                ).map(([choice, label]) => (
                                    <label
                                        key={choice}
                                        className="flex cursor-pointer gap-3 rounded-md border border-[#e5e7eb] p-3 text-sm focus-within:ring-2 focus-within:ring-[#1e3a8a]"
                                    >
                                        <input
                                            type="radio"
                                            name={`recovery-${conflict.path}`}
                                            value={choice}
                                            checked={
                                                resolutions[conflict.path] ===
                                                choice
                                            }
                                            onChange={() =>
                                                setResolutions((current) => ({
                                                    ...current,
                                                    [conflict.path]: choice,
                                                }))
                                            }
                                            className="mt-1"
                                        />
                                        <span>
                                            <span className="block font-medium">
                                                {label}
                                            </span>
                                            <span className="mt-1 block break-words text-[#4b5563]">
                                                {displayValue(
                                                    choice === 'remote'
                                                        ? conflict.remoteValue
                                                        : conflict.localValue,
                                                )}
                                            </span>
                                        </span>
                                    </label>
                                ))}
                            </div>
                        </fieldset>
                    ))}
                </div>
            ) : null}

            <div className="mt-5 flex flex-wrap gap-3">
                <Button
                    type="button"
                    disabled={!allResolved}
                    onClick={() => onRestore(resolutions)}
                >
                    <RotateCcw className="size-4" />
                    Restore for review
                </Button>
                <Button type="button" variant="outline" onClick={onDiscard}>
                    <Trash2 className="size-4" />
                    Discard browser copy
                </Button>
            </div>
        </section>
    );
}
