import { Loader2 } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    moderationIssueTypeLabels,
    moderatorSelectableIssueTypes,
} from '@/data/research-moderation-options';
import { getAllowedResearchModerationActions } from '@/lib/admin/research-moderation-actions';
import type { ResearchModerationAction } from '@/lib/admin/research-moderation-actions';
import type {
    DuplicatePublicationBlock,
    FlaggedResearchRecord,
    ModerationIssueType,
    ModerationActionPayload,
} from '@/types/research-moderation';

const decisions = {
    approved: {
        permission: 'approve',
        label: 'Approve research',
        effect: 'Approve this version for publication in a separate step.',
    },
    'approved-published': {
        permission: 'approve_and_publish',
        label: 'Approve and publish',
        effect: 'Approve this version and publish it to the repository now.',
        requiresPdf: true,
    },
    published: {
        permission: 'publish',
        label: 'Publish research',
        effect: 'Publish this approved version to the repository now.',
        requiresPdf: true,
    },
    flagged: {
        permission: 'flag_for_review',
        label: 'Request revision',
        effect: 'Send revision instructions to the agency and mark this version as requiring changes.',
    },
    returned: {
        permission: 'return_to_draft',
        label: 'Return to draft',
        effect: 'Move this version back to the agency’s editable drafts.',
    },
    archived: {
        permission: 'archive',
        label: 'Archive research',
        effect: 'Move this version to the archive. If published, it will be removed from the active repository.',
    },
} satisfies Record<
    string,
    {
        permission: ResearchModerationAction;
        label: string;
        effect: string;
        requiresPdf?: boolean;
    }
>;

export type ReviewAction = keyof typeof decisions;
export type SaveModerationDecision = (
    action: ReviewAction,
    note: string,
    issueType?: ModerationIssueType,
    reviewedPdf?: ModerationActionPayload['reviewedPdf'],
) => Promise<string | void>;

const actions = Object.keys(decisions) as ReviewAction[];
const maxNoteLength = 2000;

export function ModerationDecisionPanel({
    record,
    canModerate,
    isSaving,
    documentOpened,
    publicationBlock,
    showEvidence,
    onSave,
}: {
    record: FlaggedResearchRecord;
    canModerate: boolean;
    isSaving: boolean;
    documentOpened: ModerationActionPayload['reviewedPdf'];
    publicationBlock: DuplicatePublicationBlock;
    showEvidence: () => void;
    onSave: SaveModerationDecision;
}) {
    const [selectedAction, setSelectedAction] = useState<ReviewAction | ''>('');
    const [notes, setNotes] = useState<Partial<Record<ReviewAction, string>>>(
        {},
    );
    const [issueType, setIssueType] = useState<ModerationIssueType>(
        moderatorSelectableIssueTypes.includes(record.issueType)
            ? record.issueType
            : 'other_manual_review',
    );
    const [documentReviewed, setDocumentReviewed] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const allowed = getAllowedResearchModerationActions(record);
    const available = canModerate
        ? actions.filter((action) => allowed.has(decisions[action].permission))
        : [];
    const action =
        selectedAction && available.includes(selectedAction)
            ? selectedAction
            : '';
    const decision = action ? decisions[action] : null;
    const note = action ? (notes[action] ?? '') : '';
    const requiresPdf =
        action === 'approved' ||
        (decision !== null &&
            'requiresPdf' in decision &&
            decision.requiresPdf);
    const isRevision = action === 'flagged';
    const cannotPublish =
        publicationBlock !== null &&
        (action === 'published' || action === 'approved-published');
    const noteRequired = isRevision || action === 'archived';
    const detailedInstructions =
        isRevision &&
        ['policy_noncompliance', 'incomplete_metadata'].includes(issueType);
    const minimumLength = detailedInstructions ? 20 : 10;
    const noteLabel = isRevision
        ? 'Revision instructions'
        : action === 'archived'
          ? 'Archive rationale'
          : 'Decision note';

    async function save() {
        if (
            !action ||
            isSaving ||
            cannotPublish ||
            (requiresPdf && (!documentOpened || !documentReviewed))
        ) {
            return;
        }

        const trimmed = note.trim();

        if (noteRequired && Array.from(trimmed).length < minimumLength) {
            setError(
                `${noteLabel} must be at least ${minimumLength} characters.`,
            );

            return;
        }

        setError(null);
        const failure = await onSave(
            action,
            trimmed,
            isRevision ? issueType : undefined,
            requiresPdf ? documentOpened : undefined,
        );

        if (failure) {
            setError(failure);
        }
    }

    return (
        <aside
            aria-label="Moderation decision"
            className="flex min-h-0 w-full flex-col bg-slate-50"
        >
            <div className="border-b border-slate-200 px-5 py-4">
                <h3 className="text-sm font-semibold text-slate-900">
                    Moderation decision
                </h3>
                <p className="mt-1 text-xs text-slate-600">
                    {record.agency} ·{' '}
                    <span className="capitalize">
                        {record.officialStatus?.replaceAll('_', ' ') ??
                            'Status unavailable'}
                    </span>
                </p>
            </div>

            {available.length === 0 ? (
                <p className="px-5 py-4 text-sm text-slate-600">
                    {canModerate
                        ? 'No decisions are available for this status.'
                        : 'You have view-only access to this record.'}
                </p>
            ) : (
                <form
                    className="flex min-h-0 flex-1 flex-col"
                    onSubmit={(event) => {
                        event.preventDefault();
                        void save();
                    }}
                >
                    <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4">
                        <div>
                            <label
                                htmlFor="moderation-decision"
                                className="text-xs font-semibold text-slate-800"
                            >
                                Action
                            </label>
                            <select
                                id="moderation-decision"
                                value={action}
                                disabled={isSaving}
                                onChange={(event) => {
                                    setSelectedAction(
                                        event.target.value as ReviewAction | '',
                                    );
                                    setError(null);
                                }}
                                className="mt-1 w-full rounded-md border border-slate-300 bg-white px-2.5 py-2 text-sm"
                            >
                                <option value="" disabled>
                                    Choose a decision
                                </option>
                                {available.map((value) => (
                                    <option key={value} value={value}>
                                        {decisions[value].label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        {decision && (
                            <>
                                {cannotPublish && (
                                    <p
                                        role="status"
                                        className="rounded-md bg-amber-50 p-3 text-xs text-amber-900"
                                    >
                                        {publicationBlock ===
                                        'confirmed_duplicate'
                                            ? 'This version was confirmed as a duplicate and cannot be published.'
                                            : 'Resolve the open case under Duplicate investigations before publishing this version.'}
                                    </p>
                                )}
                                <p className="rounded-md border border-slate-200 bg-white px-3 py-2 text-xs leading-5 text-slate-700">
                                    {decision.effect}
                                </p>
                                {requiresPdf && (
                                    <div className="space-y-2 rounded-md bg-blue-50 p-3 text-xs text-slate-800">
                                        <label className="flex items-start gap-2">
                                            <input
                                                type="checkbox"
                                                className="mt-0.5"
                                                checked={documentReviewed}
                                                disabled={
                                                    !documentOpened || isSaving
                                                }
                                                onChange={(event) =>
                                                    setDocumentReviewed(
                                                        event.target.checked,
                                                    )
                                                }
                                            />
                                            I reviewed the main PDF for this
                                            version.
                                        </label>
                                        {!documentOpened && (
                                            <button
                                                type="button"
                                                className="font-semibold text-blue-800 underline underline-offset-2"
                                                onClick={showEvidence}
                                            >
                                                Go to document evidence
                                            </button>
                                        )}
                                    </div>
                                )}
                                {isRevision && (
                                    <div>
                                        <label
                                            htmlFor="review-issue-type"
                                            className="text-xs font-semibold text-slate-800"
                                        >
                                            Concern type
                                        </label>
                                        <select
                                            id="review-issue-type"
                                            value={issueType}
                                            disabled={isSaving}
                                            onChange={(event) => {
                                                setIssueType(
                                                    event.target
                                                        .value as ModerationIssueType,
                                                );
                                                setError(null);
                                            }}
                                            className="mt-1 w-full rounded-md border border-slate-300 bg-white px-2.5 py-2 text-sm"
                                        >
                                            {moderatorSelectableIssueTypes.map(
                                                (value) => (
                                                    <option
                                                        key={value}
                                                        value={value}
                                                    >
                                                        {
                                                            moderationIssueTypeLabels[
                                                                value
                                                            ]
                                                        }
                                                    </option>
                                                ),
                                            )}
                                        </select>
                                    </div>
                                )}
                                <div>
                                    <label
                                        htmlFor="moderation-decision-note"
                                        className="text-xs font-semibold text-slate-800"
                                    >
                                        {noteLabel}
                                        {!noteRequired && ' (optional)'}
                                    </label>
                                    <textarea
                                        id="moderation-decision-note"
                                        value={note}
                                        disabled={isSaving}
                                        aria-required={noteRequired}
                                        aria-describedby="moderation-decision-note-hint"
                                        maxLength={maxNoteLength}
                                        rows={4}
                                        onChange={(event) => {
                                            setNotes((current) => ({
                                                ...current,
                                                [action]: event.target.value,
                                            }));
                                            setError(null);
                                        }}
                                        className="mt-1 w-full resize-y rounded-md border border-slate-300 bg-white p-2.5 text-sm"
                                    />
                                    <p
                                        id="moderation-decision-note-hint"
                                        className="mt-1 text-xs leading-5 text-slate-600"
                                    >
                                        {isRevision &&
                                            (issueType ===
                                            'policy_noncompliance'
                                                ? 'Identify the policy provision or explain the specific breach. '
                                                : issueType ===
                                                    'incomplete_metadata'
                                                  ? 'List the missing or invalid fields. '
                                                  : 'Tell the agency what to change. ')}
                                        {noteRequired &&
                                            `Minimum ${minimumLength} characters. `}
                                        <span className="whitespace-nowrap">
                                            {note.length}/{maxNoteLength}
                                        </span>
                                    </p>
                                </div>
                            </>
                        )}
                    </div>
                    <div className="space-y-2 border-t border-slate-200 bg-slate-50 px-5 py-3">
                        {error && (
                            <p role="alert" className="text-xs text-red-700">
                                {error}
                            </p>
                        )}
                        <Button
                            type="submit"
                            variant={
                                action === 'archived'
                                    ? 'destructive'
                                    : 'default'
                            }
                            className="w-full"
                            disabled={
                                !decision ||
                                isSaving ||
                                cannotPublish ||
                                (requiresPdf &&
                                    (!documentOpened || !documentReviewed))
                            }
                        >
                            {isSaving && (
                                <Loader2
                                    className="animate-spin"
                                    aria-hidden="true"
                                />
                            )}
                            {isSaving
                                ? 'Saving decision…'
                                : (decision?.label ?? 'Apply decision')}
                        </Button>
                    </div>
                </form>
            )}
        </aside>
    );
}
