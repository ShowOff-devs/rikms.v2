import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import ReportRecoveryPrompt, {
    recoveryConflictsResolved,
} from '@/components/upload/wizard/ReportRecoveryPrompt';

describe('ReportRecoveryPrompt', () => {
    it('renders PAR-specific Restore and Discard choices for a server conflict', () => {
        const markup = renderToStaticMarkup(
            <ReportRecoveryPrompt
                documentLabel="Project Accomplishment Report"
                conflicts={[
                    {
                        path: 'details.reportTitle',
                        label: 'Details > report Title',
                        baseValue: 'Original',
                        localValue: 'Local title',
                        remoteValue: 'Server title',
                        kind: 'field',
                    },
                ]}
                requiresReview={false}
                onRestore={vi.fn()}
                onDiscard={vi.fn()}
            />,
        );

        expect(markup).toContain('Review unsaved Project Accomplishment');
        expect(markup).toContain(
            'Browser recovery excludes unsaved metadata text',
        );
        expect(markup).toContain('Saved server version');
        expect(markup).toContain('Unsaved browser version');
        expect(markup).toContain('disabled');
    });

    it('renders Terminal Report-specific non-conflict recovery copy', () => {
        const markup = renderToStaticMarkup(
            <ReportRecoveryPrompt
                documentLabel="Terminal Report"
                conflicts={[]}
                requiresReview={false}
                onRestore={vi.fn()}
                onDiscard={vi.fn()}
            />,
        );

        expect(markup).toContain('Review unsaved Terminal Report changes');
        expect(markup).toContain('safely compared');
    });

    it('keeps restore disabled until every conflict has an explicit choice', () => {
        const conflicts = [
            {
                path: 'details.reportTitle',
                label: 'Title',
                baseValue: 'Base',
                localValue: 'Local',
                remoteValue: 'Remote',
                kind: 'field' as const,
            },
            {
                path: 'details.reportingYear',
                label: 'Reporting year',
                baseValue: 2025,
                localValue: 2026,
                remoteValue: 2027,
                kind: 'field' as const,
            },
        ];

        expect(recoveryConflictsResolved(conflicts, {})).toBe(false);
        expect(
            recoveryConflictsResolved(conflicts, {
                'details.reportTitle': 'remote',
            }),
        ).toBe(false);
        expect(
            recoveryConflictsResolved(conflicts, {
                'details.reportTitle': 'remote',
                'details.reportingYear': 'local',
            }),
        ).toBe(true);
    });
});
