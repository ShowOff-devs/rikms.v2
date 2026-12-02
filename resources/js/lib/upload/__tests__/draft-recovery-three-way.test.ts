import { describe, expect, it } from 'vitest';
import { parWorkflow } from '@/features/reports/par/workflow';
import { terminalReportWorkflow } from '@/features/reports/terminal/workflow';
import {
    mergeReportRecoveryStepData,
    parseReportRecovery,
    serializeReportRecovery,
} from '@/lib/upload/draft-recovery';

const scope = {
    agencyId: 'agency-1',
    userId: 'user-1',
    documentType: 'project-accomplishment' as const,
    draftId: '42',
};
const policy = parWorkflow.recovery.fields;

function merge(
    base: Record<string, unknown> | null,
    local: Record<string, unknown>,
    remote: Record<string, unknown>,
    resolutions: Record<string, 'local' | 'remote'> = {},
) {
    return mergeReportRecoveryStepData(
        base ? { details: base } : null,
        { details: local },
        { details: remote },
        policy,
        resolutions,
    );
}

describe('three-way report recovery', () => {
    it('restores only local changes and retains unrelated server changes', () => {
        const result = merge(
            { reportTitle: 'Base', reportDescription: 'Base description' },
            { reportTitle: 'Local', reportDescription: 'Base description' },
            { reportTitle: 'Base', reportDescription: 'Server description' },
        );

        expect(result.conflicts).toHaveLength(0);
        expect(result.stepData.details).toMatchObject({
            reportTitle: 'Local',
            reportDescription: 'Server description',
        });
    });

    it('keeps a server-only change and an identical local/server change', () => {
        expect(
            merge(
                { reportTitle: 'Base' },
                { reportTitle: 'Base' },
                { reportTitle: 'Server' },
            ).stepData.details,
        ).toMatchObject({ reportTitle: 'Server' });
        expect(
            merge(
                { reportTitle: 'Base' },
                { reportTitle: 'Shared' },
                { reportTitle: 'Shared' },
            ).conflicts,
        ).toHaveLength(0);
    });

    it('flags divergent edits and applies only an explicit resolution', () => {
        const unresolved = merge(
            { reportTitle: 'Base' },
            { reportTitle: 'Local' },
            { reportTitle: 'Server' },
        );

        expect(unresolved.conflicts.map((item) => item.path)).toEqual([
            'details.reportTitle',
        ]);
        expect(unresolved.stepData.details).toMatchObject({
            reportTitle: 'Server',
        });
        expect(
            merge(
                { reportTitle: 'Base' },
                { reportTitle: 'Local' },
                { reportTitle: 'Server' },
                { 'details.reportTitle': 'local' },
            ).stepData.details,
        ).toMatchObject({ reportTitle: 'Local' });
        expect(
            merge(
                { reportTitle: 'Base' },
                { reportTitle: 'Local' },
                { reportTitle: 'Server' },
                { 'details.reportTitle': 'remote' },
            ).stepData.details,
        ).toMatchObject({ reportTitle: 'Server' });
    });

    it('distinguishes null, zero, empty text, and missing values', () => {
        const zero = merge(
            { reportingYear: null },
            { reportingYear: 0 },
            { reportingYear: null },
        );
        expect(zero.stepData.details).toMatchObject({ reportingYear: 0 });

        const missingBase = merge(
            null,
            { reportTitle: '' },
            { reportTitle: 0 },
        );
        expect(missingBase.requiresReview).toBe(true);
        expect(missingBase.conflicts).toHaveLength(1);
    });

    it('merges nested performance records by stable id rather than position', () => {
        const base = {
            performanceProjects: [
                { id: 'a', projectName: 'A', actualNumericValue: 1 },
                { id: 'b', projectName: 'B', actualNumericValue: 2 },
            ],
        };
        const local = {
            performanceProjects: [
                { id: 'b', projectName: 'B', actualNumericValue: 2 },
                { id: 'a', projectName: 'Local A', actualNumericValue: 1 },
            ],
        };
        const remote = {
            performanceProjects: [
                { id: 'a', projectName: 'A', actualNumericValue: 4 },
                { id: 'b', projectName: 'B', actualNumericValue: 2 },
            ],
        };
        const result = mergeReportRecoveryStepData(
            { performance: base },
            { performance: local },
            { performance: remote },
            policy,
        );

        expect(result.conflicts).toHaveLength(0);
        expect(result.stepData.performance).toMatchObject({
            performanceProjects: [
                { id: 'a', projectName: 'Local A', actualNumericValue: 4 },
                { id: 'b' },
            ],
        });
    });

    it('merges independent period financial edits without losing either side', () => {
        const result = mergeReportRecoveryStepData(
            {
                financials: {
                    periodReleasedAmount: 100,
                    periodUsedBudget: 40,
                },
            },
            {
                financials: {
                    periodReleasedAmount: 120,
                    periodUsedBudget: 40,
                },
            },
            {
                financials: {
                    periodReleasedAmount: 100,
                    periodUsedBudget: 60,
                },
            },
            policy,
        );

        expect(result.conflicts).toHaveLength(0);
        expect(result.stepData.financials).toMatchObject({
            periodReleasedAmount: 120,
            periodUsedBudget: 60,
        });
    });

    it('handles created and deleted PAR children with stable identities', () => {
        const base = { issues: [{ id: '10', description: 'Base issue' }] };
        const local = {
            issues: [
                { id: '10', description: 'Locally changed issue' },
                { id: 'local-1', description: 'New local issue' },
            ],
        };
        const remote = { issues: [] };
        const result = mergeReportRecoveryStepData(
            { highlights: base },
            { highlights: local },
            { highlights: remote },
            policy,
        );

        expect(result.conflicts.map((item) => item.path)).toContain(
            'highlights.issues[10]',
        );
        expect(result.stepData.highlights).toMatchObject({
            issues: [{ id: 'local-1', description: 'New local issue' }],
        });
    });

    it('requires whole-collection review when object identities are unavailable', () => {
        const result = mergeReportRecoveryStepData(
            { highlights: { correctiveActions: [{ owner: 'Base' }] } },
            { highlights: { correctiveActions: [{ owner: 'Local' }] } },
            { highlights: { correctiveActions: [{ owner: 'Server' }] } },
            policy,
        );
        expect(result.conflicts[0]?.kind).toBe('unsafe-array');
    });

    it('reads version 2 snapshots as review-required data', () => {
        const snapshot = parseReportRecovery(
            JSON.stringify({
                version: 2,
                scope,
                savedAt: '2026-11-17T01:00:00Z',
                baseServerDraftVersion: 1,
                baseServerUpdatedAt: '2026-11-17T01:00:00Z',
                activeStepId: 'details',
                stepData: { details: { reportTitle: 'Legacy local' } },
            }),
            scope,
        );
        expect(snapshot.sourceVersion).toBe(2);
        expect(snapshot.baseStepData).toBeNull();
    });

    it('rejects obsolete data and a snapshot from a different user', () => {
        const obsolete = JSON.stringify({
            version: 1,
            scope,
            savedAt: '2026-11-17T01:00:00Z',
            activeStepId: 'details',
            stepData: {},
        });
        expect(() => parseReportRecovery(obsolete, scope)).toThrow(
            'snapshot is invalid',
        );

        const valid = serializeReportRecovery(
            scope,
            { activeStepId: 'details', stepData: {} },
            { draftVersion: 1, updatedAt: null },
            { baseStepData: {}, fieldPolicy: policy },
        );
        expect(() =>
            parseReportRecovery(valid, { ...scope, userId: 'other-user' }),
        ).toThrow('snapshot is invalid');
    });

    it('keeps PAR-only fields out of Terminal Report snapshots', () => {
        const serialized = serializeReportRecovery(
            { ...scope, documentType: 'terminal-report' },
            {
                activeStepId: 'highlights',
                stepData: {
                    highlights: {
                        highlightTitle: 'Allowed',
                        issues: [{ id: 'par-only', description: 'Excluded' }],
                    },
                },
            },
            { draftVersion: 1, updatedAt: null },
            {
                baseStepData: {},
                fieldPolicy: terminalReportWorkflow.recovery.fields,
                omittedKeys: terminalReportWorkflow.recovery.omittedKeys,
            },
        );
        expect(serialized).toContain('Allowed');
        expect(serialized).not.toContain('par-only');
    });
});
