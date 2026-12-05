import { describe, expect, it } from 'vitest';
import { repositoryAnalyticsLoadError } from '@/lib/analytics/analytics-service';
import { ApiError, SESSION_EXPIRED_MESSAGE } from '@/lib/api-client';

describe('repository analytics load errors', () => {
    it.each([401, 419])('asks the user to sign in after HTTP %s', (status) => {
        expect(
            repositoryAnalyticsLoadError(new ApiError('Error', status)),
        ).toBe(SESSION_EXPIRED_MESSAGE);
    });

    it('preserves filter validation and rate-limit guidance', () => {
        const validation = new ApiError('Validation failed', 422, {
            year: ['Select an available year.'],
        });
        const throttled = new ApiError('Try again in 20 seconds.', 429);

        expect(repositoryAnalyticsLoadError(validation)).toBe(
            'Select an available year.',
        );
        expect(repositoryAnalyticsLoadError(throttled)).toBe(throttled.message);
    });

    it('distinguishes network failures and provides safe server-error guidance', () => {
        expect(
            repositoryAnalyticsLoadError(new TypeError('Failed to fetch')),
        ).toContain('Check your connection');
        expect(
            repositoryAnalyticsLoadError(new ApiError('SQLSTATE details', 500)),
        ).toBe('Unable to load repository analytics. Please try again.');
    });
});
