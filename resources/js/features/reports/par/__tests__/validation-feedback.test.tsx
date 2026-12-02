import { renderToStaticMarkup } from 'react-dom/server';
import { expect, it, vi } from 'vitest';
import ReportPerformanceTable from '@/components/upload/reports/ReportPerformanceTable';
import { projectAccomplishmentUploadConfig } from '@/config/upload/projectAccomplishmentUploadConfig';
import {
    findPARValidationTarget,
    normalizePARClientErrors,
    normalizePARServerErrors,
    reconcilePARServerErrors,
} from '@/features/reports/par/validation-feedback';
import {
    PARValidationField,
    PARValidationSummary,
} from '@/features/reports/par/ValidationFeedback';
import {
    createPerformanceProject,
    createReportPerformanceData,
} from '@/lib/upload/report-workflow';

it('preserves two indexed rows, distinct columns, and all messages on one field', () => {
    const data = {
        ...createReportPerformanceData(),
        performanceProjects: [
            {
                ...createPerformanceProject(),
                id: 'a',
                projectName: 'First project',
            },
            {
                ...createPerformanceProject(),
                id: 'b',
                projectName: 'Second project',
            },
        ],
    };
    const issues = normalizePARServerErrors(
        {
            'performance_items.0.target_numeric_value': [
                'Target is required.',
                'Target must be positive.',
            ],
            'sections.performance.performanceProjects.0.actualNumericValue':
                'Actual is missing on row one.',
            'performance_items.1.actual_numeric_value':
                'Actual is missing on row two.',
        },
        { performance: data },
    );
    const html = renderToStaticMarkup(
        <ReportPerformanceTable
            data={data}
            onChange={vi.fn()}
            parIssues={issues}
        />,
    );
    const [first, second] = html.split(
        'data-validation-field="performanceProjects.1"',
    );
    expect(first).toContain('Target is required.');
    expect(first).toContain('Target must be positive.');
    expect(first).toContain('Actual is missing on row one.');
    expect(first).not.toContain('Actual is missing on row two.');
    expect(second).toContain('Actual is missing on row two.');
    expect(second).toContain('aria-invalid="true"');
    const description = /aria-describedby="([^"]+)"/u.exec(second)?.[1];
    expect(description).toBeTruthy();
    expect(second).toContain(`id="${description}"`);
});

it('recognizes configured steps and keeps unknown errors as escaped summary text', () => {
    const issues = normalizePARServerErrors(
        {
            'par_corrective_actions.1.owner': 'Enter an owner.',
            'report_details.released_amount': 'Invalid release.',
            'report_details.pap_description': 'Invalid PAP.',
            'report_highlights.0.description': 'Invalid description.',
            'sdg_tags.0': 'Invalid SDG.',
            publication_year: 'Invalid year.',
            'public_metadata_fields.0': 'Invalid public field.',
            unknown: '<script>unexpected</script>',
        },
        {},
    );
    expect(issues.map((issue) => issue.step)).toEqual([
        'highlights',
        'financials',
        'pap-classification',
        'highlights',
        'sdg-tagging',
        'details',
        'ai-metadata',
        null,
    ]);
    expect(issues[0]).toMatchObject({
        originalPath: 'par_corrective_actions.1.owner',
        path: 'correctiveActions.1.owner',
    });
    const html = renderToStaticMarkup(
        <PARValidationSummary
            issues={issues}
            steps={projectAccomplishmentUploadConfig.steps}
            onIssue={vi.fn()}
        />,
    );
    expect(html).toContain('Corrective action 2');
    expect(html).toContain('Responsible person');
    expect(html).toContain('General report errors');
    expect(html).toContain('&lt;script&gt;unexpected&lt;/script&gt;');
    expect(html).toContain('<button');
});

it('uses submitted indices when blank performance rows were omitted', () => {
    const blank = createPerformanceProject();
    const rows = [blank, { ...blank, id: 'second', projectName: 'Second' }];
    const [issue] = normalizePARServerErrors(
        {
            'performance_items.0.actual_numeric_value': 'Invalid actual.',
        },
        { performance: { performanceProjects: rows } },
    );
    expect(issue.path).toBe('performanceProjects.1.actualNumericValue');
});

it('keeps errors with their stable row across removal and reordering, then clears only the corrected field', () => {
    const a = { id: 'a', owner: '', description: '' };
    const b = { id: 'b', owner: '', description: '' };
    const c = { id: 'c', owner: '', description: '' };
    const before = { highlights: { correctiveActions: [a, b, c] } };
    const issues = normalizePARServerErrors(
        {
            'par_corrective_actions.0.owner': 'Removed row.',
            'par_corrective_actions.1.owner': 'Corrected owner.',
            'par_corrective_actions.1.description':
                'Description still missing.',
            'par_corrective_actions.2.owner': 'Owner still missing.',
            'report_details.released_amount': 'Unrelated finance issue.',
        },
        before,
    );
    const next = reconcilePARServerErrors(issues, before, {
        highlights: { correctiveActions: [c, { ...b, owner: 'Entered' }] },
    });
    expect(next.map((issue) => issue.path)).toEqual([
        'correctiveActions.1.description',
        'correctiveActions.0.owner',
        'releasedAmount',
    ]);
    expect(next[1].originalPath).toBe('par_corrective_actions.2.owner');
});

it('maps focus to the exact field, then the row, then the summary', () => {
    const summary = { id: 'summary' };
    const row = { dataset: { validationField: 'correctiveActions.1' } };
    const owner = { dataset: { validationField: 'correctiveActions.1.owner' } };
    const root = {
        querySelectorAll: () => [row, owner],
        querySelector: () => summary,
    } as unknown as ParentNode;
    expect(findPARValidationTarget(root, 'correctiveActions.1.owner')).toBe(
        owner,
    );
    expect(findPARValidationTarget(root, 'correctiveActions.1.status')).toBe(
        row,
    );
    expect(findPARValidationTarget(root, 'missing')).toBe(summary);
});

it('keeps client form-level errors separate from nested fields', () => {
    const issues = normalizePARClientErrors('performance', [
        { path: [], message: 'Check the form.' },
        {
            path: ['performanceProjects', 0, 'varianceExplanation'],
            message: 'First message.',
        },
        {
            path: ['performanceProjects', 0, 'varianceExplanation'],
            message: 'Second message.',
        },
    ]);
    expect(issues[0].path).toBe('');
    const html = renderToStaticMarkup(
        <PARValidationField
            issues={issues}
            path="performanceProjects.0.varianceExplanation"
        >
            <textarea />
        </PARValidationField>,
    );
    expect(html).toContain('First message.');
    expect(html).toContain('Second message.');
    expect(html).not.toContain('Check the form.');
});
