import { afterEach, expect, it, vi } from 'vitest';
import { updateRole } from '@/lib/admin/rbac-service';

afterEach(() => vi.unstubAllGlobals());

it.each([
    { permissionIds: undefined, path: '/api/admin/rbac/roles/42' },
    { permissionIds: ['7'], path: '/api/admin/rbac/roles/42/permissions' },
])('sends role edits to $path', async ({ permissionIds, path }) => {
    const fetchMock = vi.fn<(url: string, init: RequestInit) => Promise<Response>>(
        async () => Response.json({ data: { id: '42' } }),
    );
    vi.stubGlobal('fetch', fetchMock);

    await updateRole('42', {
        name: 'Reviewer',
        description: 'Reviews records',
        accessScope: 'system',
        isActive: true,
        permissionIds,
    });

    const [url, request] = fetchMock.mock.calls[0];
    expect(url).toBe(path);
    expect(request.method).toBe('PATCH');
    expect(JSON.parse(String(request.body))).toEqual({
        name: 'Reviewer',
        description: 'Reviews records',
        access_scope: 'system',
        is_active: true,
        ...(permissionIds && { permission_ids: [7] }),
    });
});
