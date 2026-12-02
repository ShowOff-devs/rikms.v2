import { hasMeaningfulPerformanceProject } from '@/lib/upload/services/report-upload-service';
import type { ReportPerformanceProject } from '@/types/upload/reportWorkflow';
import type { UploadStepId, UploadWizardState } from '@/types/uploadWizard';

export type PARValidationIssue = {
    originalPath: string;
    path: string;
    step: UploadStepId | null;
    messages: string[];
    source: 'client' | 'server';
    stage?: 'draft' | 'submit' | 'file';
};

type StepData = UploadWizardState['stepData'];
type Target = { step: UploadStepId; path: string };
type Destination = readonly [UploadStepId, string];

const draftFields: Record<string, Destination> = {
    document_type: ['doc-type', 'documentType'],
    title: ['ai-metadata', 'extractedMetadata.title'],
    abstract: ['ai-metadata', 'extractedMetadata.abstract'],
    authors: ['ai-metadata', 'extractedMetadata.authors'],
    keywords: ['ai-metadata', 'extractedMetadata.keywords'],
    public_metadata_fields: ['ai-metadata', 'selectedPublicMetadata'],
    public_metadata: ['ai-metadata', 'selectedPublicMetadata'],
    publication_year: ['details', 'reportingYear'],
    category: ['doc-type', 'documentType'],
    agency_id: ['details', 'agency'],
    file: ['details', 'uploadedFile'],
    file_type: ['details', 'uploadedFile'],
    expected_main_file_id: ['details', 'uploadedFile'],
    operation_id: ['details', 'uploadedFile'],
    access_level: ['review', 'accessLevel'],
    embargo_until: ['review', 'embargoUntil'],
    external_url: ['review', 'externalUrl'],
    notes: ['review', 'notes'],
    sdg_tags: ['sdg-tagging', 'selectedSDGs'],
    sdgs: ['sdg-tagging', 'selectedSDGs'],
    'report_details.reporting_period': ['details', 'reportingPeriod'],
    'report_details.project_start_date': ['details', 'projectStartDate'],
    'report_details.project_end_date': ['details', 'projectEndDate'],
    'report_details.period_start_date': ['details', 'periodStartDate'],
    'report_details.period_end_date': ['details', 'periodEndDate'],
    'report_details.physical_accomplishment_percent': [
        'performance',
        'physicalAccomplishmentPercent',
    ],
    'report_details.performance_remarks': ['performance', 'performanceRemarks'],
    'report_details.pap_categories': ['pap-classification', 'papCategories'],
    'report_details.pap_description': ['pap-classification', 'papDescription'],
    'report_details.beneficiary_sectors': [
        'pap-classification',
        'beneficiarySectors',
    ],
    'report_details.allotted_budget': ['financials', 'allocatedBudget'],
    'report_details.released_amount': ['financials', 'releasedAmount'],
    'report_details.obligated_amount': ['financials', 'obligatedAmount'],
    'report_details.utilized_amount': ['financials', 'usedBudget'],
    'report_details.financial_as_of_date': ['financials', 'financialAsOfDate'],
    'report_details.period_allotted_budget': [
        'financials',
        'periodAllocatedBudget',
    ],
    'report_details.period_released_amount': [
        'financials',
        'periodReleasedAmount',
    ],
    'report_details.period_obligated_amount': [
        'financials',
        'periodObligatedAmount',
    ],
    'report_details.period_utilized_amount': ['financials', 'periodUsedBudget'],
};

const collections: Record<
    string,
    { step: UploadStepId; path: string; fields: Record<string, string> }
> = {
    performance_items: {
        step: 'performance',
        path: 'performanceProjects',
        fields: {
            project_name: 'projectName',
            target_value: 'targetNumericValue',
            actual_value: 'actualNumericValue',
            target_numeric_value: 'targetNumericValue',
            actual_numeric_value: 'actualNumericValue',
            unit: 'unit',
            cumulative_target_value: 'cumulativeTargetValue',
            cumulative_actual_value: 'cumulativeActualValue',
            variance_explanation: 'varianceExplanation',
            physical_variance: 'physicalVariance',
            project_status: 'projectStatus',
            accomplishment_percentage: 'accomplishmentPercentage',
            remarks: 'remarks',
            id: 'id',
            sort_order: 'sortOrder',
        },
    },
    par_corrective_actions: {
        step: 'highlights',
        path: 'correctiveActions',
        fields: {
            description: 'description',
            owner: 'owner',
            due_date: 'dueDate',
            status: 'status',
            par_issue_id: 'issueId',
            id: 'id',
            sort_order: 'sortOrder',
        },
    },
    par_issues: {
        step: 'highlights',
        path: 'issues',
        fields: {
            description: 'description',
            impact: 'impact',
            status: 'status',
            id: 'id',
            sort_order: 'sortOrder',
        },
    },
    par_next_period_activities: {
        step: 'highlights',
        path: 'nextPeriodActivities',
        fields: {
            activity: 'activity',
            target_value: 'targetValue',
            target_unit: 'targetUnit',
            due_date: 'dueDate',
            id: 'id',
            sort_order: 'sortOrder',
        },
    },
    report_highlights: {
        step: 'highlights',
        path: 'reportHighlights',
        fields: {
            title: 'title',
            description: 'description',
            is_featured: 'featured',
            sort_order: 'sortOrder',
            id: 'id',
        },
    },
};

const steps = new Set<string>([
    'doc-type',
    'details',
    'ai-metadata',
    'performance',
    'pap-classification',
    'financials',
    'highlights',
    'sdg-tagging',
    'review',
]);
const rowCollections = new Set([
    'performanceProjects',
    'correctiveActions',
    'issues',
    'nextPeriodActivities',
]);
const highlightFields: Record<string, string> = {
    title: 'highlightTitle',
    description: 'highlightDescription',
    featured: 'featuredHighlight',
};
const listAliases = new Set([
    'authors',
    'keywords',
    'public_metadata',
    'public_metadata_fields',
    'sdgs',
    'sdg_tags',
    'report_details.pap_categories',
    'report_details.beneficiary_sectors',
]);

function own<T>(map: Record<string, T>, key: string): T | undefined {
    return Object.hasOwn(map, key) ? map[key] : undefined;
}

function valueAt(value: unknown, path: string): unknown {
    return path
        .split('.')
        .reduce<unknown>(
            (current, part) =>
                current &&
                typeof current === 'object' &&
                Object.hasOwn(current, part)
                    ? (current as Record<string, unknown>)[part]
                    : undefined,
            value,
        );
}

function normalizeHighlight(path: string) {
    const field = path.match(/^reportHighlights\.0\.(\w+)$/u)?.[1];

    return (field && own(highlightFields, field)) || path;
}

function mapPath(key: string, snapshot: StepData): Target | null {
    const metadataValue = key.match(/^public_metadata\.(\d+)\.value$/u);

    if (metadataValue) {
        const field = valueAt(
            snapshot['ai-metadata'],
            `selectedPublicMetadata.${metadataValue[1]}`,
        );

        if (typeof field === 'string' && /^[a-zA-Z]+$/u.test(field)) {
            return { step: 'ai-metadata', path: `extractedMetadata.${field}` };
        }
    }

    if (
        key === 'title' &&
        !String(
            valueAt(snapshot['ai-metadata'], 'extractedMetadata.title') ?? '',
        ).trim() &&
        String(valueAt(snapshot.details, 'reportTitle') ?? '').trim()
    ) {
        return { step: 'details', path: 'reportTitle' };
    }

    if (
        key === 'abstract' &&
        !String(
            valueAt(snapshot['ai-metadata'], 'extractedMetadata.abstract') ??
                '',
        ).trim() &&
        valueAt(snapshot.details, 'reportDescription')
    ) {
        return { step: 'details', path: 'reportDescription' };
    }

    const section = key.match(/^sections\.([^.]+)\.(.+)$/u);

    if (section && steps.has(section[1])) {
        const step = section[1] as UploadStepId;

        return {
            step,
            path:
                step === 'highlights'
                    ? normalizeHighlight(section[2])
                    : section[2],
        };
    }

    const listRoot = key.replace(/\.\d+(?:\..*)?$/u, '');
    // Keep the original indexed key. Multi-select widgets share one focus target.
    const alias =
        own(draftFields, key) ??
        (listAliases.has(listRoot) ? own(draftFields, listRoot) : undefined);

    if (alias) {
        return { step: alias[0], path: alias[1] };
    }

    const [root, index, column, ...tail] = key.split('.');
    const collection = own(collections, root);

    if (!collection) {
        return null;
    }

    if (index === undefined) {
        return { step: collection.step, path: collection.path };
    }

    if (
        !/^\d+$/u.test(index) ||
        tail.length ||
        (column && !own(collection.fields, column))
    ) {
        return null;
    }

    let row = Number(index);

    if (root === 'performance_items') {
        const rows = valueAt(snapshot.performance, 'performanceProjects');

        if (Array.isArray(rows)) {
            const sentIndices = (rows as ReportPerformanceProject[]).flatMap(
                (item, i) => (hasMeaningfulPerformanceProject(item) ? [i] : []),
            );
            row = sentIndices[row] ?? -1;

            if (row < 0) {
                return null;
            }
        }
    }

    const path = [
        collection.path,
        row,
        column && own(collection.fields, column),
    ]
        .filter((part) => part !== undefined)
        .join('.');

    return { step: collection.step, path: normalizeHighlight(path) };
}

export function normalizePARServerErrors(
    errors: Record<string, string[] | string>,
    snapshot: StepData,
): PARValidationIssue[] {
    return Object.entries(errors).map(([originalPath, messages]) => {
        const target = mapPath(originalPath, snapshot);

        return {
            originalPath,
            path: target?.path ?? '',
            step: target?.step ?? null,
            messages: Array.isArray(messages)
                ? [...new Set(messages)]
                : [messages],
            source: 'server',
        };
    });
}

export function normalizePARClientErrors(
    step: UploadStepId,
    issues: readonly { path: readonly PropertyKey[]; message: string }[],
): PARValidationIssue[] {
    const byPath = new Map<string, PARValidationIssue>();

    for (const issue of issues) {
        const path = issue.path.map(String).join('.');
        const current = byPath.get(path) ?? {
            originalPath: path,
            path,
            step,
            messages: [],
            source: 'client',
        };

        if (!current.messages.includes(issue.message)) {
            current.messages.push(issue.message);
        }

        byPath.set(path, current);
    }

    return [...byPath.values()];
}

export function reconcilePARServerErrors(
    issues: readonly PARValidationIssue[],
    before: StepData,
    after: StepData,
): PARValidationIssue[] {
    return issues.flatMap((issue) => {
        if (!issue.step || !issue.path) {
            return [issue];
        }

        const prev = before[issue.step];
        const next = after[issue.step];

        if (prev === next) {
            return [issue];
        }

        const [root, index, ...tail] = issue.path.split('.');
        let path = issue.path;

        if (rowCollections.has(root) && /^\d+$/u.test(index ?? '')) {
            const oldRows = valueAt(prev, root);
            const newRows = valueAt(next, root);

            if (!Array.isArray(oldRows) || !Array.isArray(newRows)) {
                return [];
            }

            const old = oldRows[Number(index)];
            const id = valueAt(old, 'id');
            // For legacy rows without IDs, keep errors only while the exact row object survives.
            const matching = newRows.flatMap((row, i) =>
                (id == null ? row === old : valueAt(row, 'id') === id)
                    ? [i]
                    : [],
            );

            if (!old || matching.length !== 1) {
                return [];
            }

            path = [root, matching[0], ...tail].join('.');
        }

        return JSON.stringify(valueAt(prev, issue.path)) ===
            JSON.stringify(valueAt(next, path))
            ? [{ ...issue, path }]
            : [];
    });
}

export function parMessages(
    issues: readonly PARValidationIssue[],
    path: string,
) {
    return [
        ...new Set(
            issues
                .filter((issue) => issue.path === path)
                .flatMap((issue) => issue.messages),
        ),
    ];
}

export function findPARValidationTarget(
    root: ParentNode | null,
    path?: string,
) {
    const targets = Array.from(
        root?.querySelectorAll<HTMLElement>('[data-validation-field]') ?? [],
    );
    const parts = path?.split('.') ?? [];

    while (parts.length) {
        const field = targets.find(
            (target) => target.dataset.validationField === parts.join('.'),
        );

        if (field) {
            return field;
        }

        parts.pop();
    }

    return (
        root?.querySelector<HTMLElement>('[data-par-validation-summary]') ??
        null
    );
}

const labels: Record<string, string> = {
    projectName: 'Activity, output, or indicator',
    owner: 'Responsible person',
    targetNumericValue: 'Numeric target',
    actualNumericValue: 'Numeric accomplishment',
    uploadedFile: 'Report PDF',
    selectedSDGs: 'Sustainable Development Goals',
    correctiveActions: 'Corrective action',
    nextPeriodActivities: 'Next-period activity',
    performanceProjects: 'Performance row',
    issues: 'Implementation issue',
};

export function parIssueLabel(issue: PARValidationIssue) {
    if (!issue.path) {
        return issue.originalPath || 'Report';
    }

    const [root, index, ...fields] = issue.path.split('.');
    const humanize = (field: string) =>
        own(labels, field) ??
        field
            .replace(/([a-z])([A-Z])/gu, '$1 $2')
            .replace(/^./u, (letter) => letter.toUpperCase());

    if (/^\d+$/u.test(index ?? '')) {
        return [
            `${humanize(root)} ${Number(index) + 1}`,
            ...fields.map(humanize),
        ].join(' · ');
    }

    return issue.path.split('.').map(humanize).join(' · ');
}
