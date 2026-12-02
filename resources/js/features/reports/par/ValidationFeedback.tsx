import { cloneElement, useId } from 'react';
import type { ReactElement } from 'react';
import type { UploadStepId, UploadWizardStep } from '@/types/uploadWizard';
import { parIssueLabel, parMessages } from './validation-feedback';
import type { PARValidationIssue } from './validation-feedback';

type FieldAttributes = {
    'data-validation-field'?: string;
    'aria-invalid'?: boolean | 'true' | 'false' | 'grammar' | 'spelling';
    'aria-describedby'?: string;
    'aria-label'?: string;
    placeholder?: string;
};

export function PARValidationField({
    issues,
    path,
    children,
}: {
    issues?: readonly PARValidationIssue[];
    path: string;
    children: ReactElement<FieldAttributes>;
}) {
    const id = useId();

    if (!issues) {
        return children;
    }

    const messages = parMessages(issues, path);
    const field = cloneElement(children, {
        'data-validation-field': path,
        'aria-invalid': messages.length ? true : children.props['aria-invalid'],
        'aria-label':
            children.props['aria-label'] ?? children.props.placeholder,
        'aria-describedby':
            [children.props['aria-describedby'], messages.length ? id : null]
                .filter(Boolean)
                .join(' ') || undefined,
    });

    return (
        <>
            {field}
            {messages.length > 0 && (
                <ul
                    id={id}
                    className="mt-1 list-disc space-y-1 pl-4 text-xs break-words text-[#b91c1c]"
                >
                    {messages.map((message) => (
                        <li key={message}>{message}</li>
                    ))}
                </ul>
            )}
        </>
    );
}

export function PARValidationSummary({
    issues,
    steps,
    onIssue,
    lockedSteps = [],
}: {
    issues: readonly PARValidationIssue[];
    steps: readonly UploadWizardStep[];
    onIssue: (issue: PARValidationIssue) => void;
    lockedSteps?: readonly UploadStepId[];
}) {
    const id = useId();
    const groups = [
        ...steps.map((step) => ({
            id: step.id as UploadStepId | null,
            title: step.title,
        })),
        { id: null, title: 'General report errors' },
    ];

    if (!issues.length) {
        return null;
    }

    return (
        <section
            aria-labelledby={id}
            data-par-validation-summary
            tabIndex={-1}
            className="mb-4 rounded-[12px] border border-[#fecaca] bg-[#fef2f2] p-4 text-sm text-[#991b1b]"
        >
            <h2 id={id} className="font-semibold">
                Review validation issues
            </h2>
            {groups.map((group) => {
                const byField = new Map<string, PARValidationIssue>();

                for (const issue of issues.filter(
                    (item) => item.step === group.id,
                )) {
                    const key = issue.path || issue.originalPath;
                    const previous = byField.get(key);
                    byField.set(key, {
                        ...issue,
                        messages: [
                            ...new Set([
                                ...(previous?.messages ?? []),
                                ...issue.messages,
                            ]),
                        ],
                    });
                }

                const entries = [...byField.values()];

                if (!entries.length) {
                    return null;
                }

                return (
                    <div key={group.id ?? 'general'} className="mt-3">
                        <h3 className="font-medium">
                            {group.title} ({entries.length})
                        </h3>
                        <ul className="mt-1 space-y-2 pl-2">
                            {entries.map((issue) => (
                                <li
                                    key={`${issue.source}:${issue.stage ?? ''}:${issue.originalPath}`}
                                >
                                    {issue.step &&
                                    issue.path &&
                                    !lockedSteps.includes(issue.step) ? (
                                        <button
                                            type="button"
                                            className="text-left font-medium underline"
                                            onClick={() => onIssue(issue)}
                                        >
                                            {parIssueLabel(issue)}
                                        </button>
                                    ) : (
                                        <span className="font-medium">
                                            {parIssueLabel(issue)}
                                        </span>
                                    )}
                                    <ul className="list-disc pl-5">
                                        {issue.messages.map((message) => (
                                            <li key={message}>{message}</li>
                                        ))}
                                    </ul>
                                </li>
                            ))}
                        </ul>
                    </div>
                );
            })}
        </section>
    );
}
