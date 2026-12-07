import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';
import { ActivityTimestamp } from '@/components/admin/system-activity/ActivityTimestamp';

describe('activity timestamps', () => {
    it('shows a readable local clock time and preserves the original instant', () => {
        const html = renderToStaticMarkup(
            <ActivityTimestamp value="2026-12-07T06:35:08.000Z" />,
        );

        expect(html).toContain('dateTime="2026-12-07T06:35:08.000Z"');
        expect(html).toMatch(
            />Dec \d{1,2}, 2026, \d{1,2}:\d{2}:08\s[AP]M\sGMT(?:[+-]\d{1,2}(?::\d{2})?)?<\/time>/,
        );
    });

    it.each([null, 'invalid'])(
        'labels unavailable timestamps (%s)',
        (value) => {
            const html = renderToStaticMarkup(
                <ActivityTimestamp value={value} />,
            );
            expect(html).toBe('<span>Time unavailable</span>');
        },
    );
});
