import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import { ClearNotificationsModal } from '@/components/admin/system-activity/ClearNotificationsModal';
import { SystemNotificationsPanel } from '@/components/admin/system-activity/SystemNotificationsPanel';

vi.mock('@/components/ui/dialog', () => {
    const Wrapper = ({ children }: { children: React.ReactNode }) => children;

    return {
        Dialog: Wrapper,
        DialogContent: Wrapper,
        DialogDescription: Wrapper,
        DialogFooter: Wrapper,
        DialogHeader: Wrapper,
        DialogTitle: Wrapper,
    };
});

describe('system notifications', () => {
    it('disables category clearing on the All Notifications tab', () => {
        const render = (selectedCategory: 'all' | 'research-updates') =>
            renderToStaticMarkup(
                <ClearNotificationsModal
                    open
                    isClearing={false}
                    selectedCategory={selectedCategory}
                    visibleCount={3}
                    readCount={1}
                    onOpenChange={vi.fn()}
                    onConfirm={vi.fn()}
                />,
            );

        expect(render('all')).toMatch(
            /<input(?=[^>]*value="current-category")(?=[^>]*disabled="")[^>]*>/,
        );
        expect(render('research-updates')).not.toMatch(
            /<input(?=[^>]*value="current-category")(?=[^>]*disabled="")[^>]*>/,
        );
    });

    it('shows inbox-wide unread counts and server-side page totals', () => {
        const html = renderToStaticMarkup(
            <SystemNotificationsPanel
                notifications={[]}
                unreadCount={18}
                currentPage={2}
                totalPages={3}
                totalResults={33}
                rowsPerPage={15}
                selectedCategory="all"
                isLoading={false}
                isUpdating={false}
                onCategoryChange={vi.fn()}
                onPageChange={vi.fn()}
                onMarkAsRead={vi.fn()}
                onMarkAllAsRead={vi.fn()}
            />,
        );
        expect(html).toContain('18 new');
        expect(html).toContain('Showing 16-30 of 33 notifications');
    });
});
