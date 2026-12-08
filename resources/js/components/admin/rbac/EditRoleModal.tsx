import { Loader2, ShieldCheck } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import {
    agencyScopedPermissionKeys,
    formatRbacDate,
} from '@/components/admin/rbac/rbac-display';
import { RolePermissionEditor } from '@/components/admin/rbac/RolePermissionEditor';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import type { Permission, Role, UpdateRolePayload } from '@/types/rbac';

type EditRoleModalProps = {
    role: Role | null;
    permissions: Permission[];
    canManagePermissions: boolean;
    isSaving: boolean;
    isRoleNameTaken: (name: string, currentRoleId?: string) => boolean;
    onOpenChange: (open: boolean) => void;
    onSubmit: (role: Role, payload: UpdateRolePayload) => void;
};

export function EditRoleModal({
    role,
    permissions,
    canManagePermissions,
    isSaving,
    isRoleNameTaken,
    onOpenChange,
    onSubmit,
}: EditRoleModalProps) {
    return (
        <Dialog open={Boolean(role)} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto rounded-[12px] border-[#e5e7eb] bg-white sm:max-w-[820px]">
                <DialogHeader>
                    <DialogTitle className="text-xl text-[#111827]">
                        Edit Role
                    </DialogTitle>
                    <DialogDescription className="text-[#6a7282]">
                        {canManagePermissions
                            ? 'Update role details and assigned permissions.'
                            : 'Update role details.'}
                    </DialogDescription>
                </DialogHeader>

                {role && (
                    <EditRoleForm
                        key={role.id}
                        role={role}
                        permissions={permissions}
                        canManagePermissions={canManagePermissions}
                        isSaving={isSaving}
                        isRoleNameTaken={isRoleNameTaken}
                        onCancel={() => onOpenChange(false)}
                        onSubmit={onSubmit}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

type EditRoleFormProps = {
    role: Role;
    permissions: Permission[];
    canManagePermissions: boolean;
    isSaving: boolean;
    isRoleNameTaken: (name: string, currentRoleId?: string) => boolean;
    onCancel: () => void;
    onSubmit: (role: Role, payload: UpdateRolePayload) => void;
};

function EditRoleForm({
    role,
    permissions,
    canManagePermissions,
    isSaving,
    isRoleNameTaken,
    onCancel,
    onSubmit,
}: EditRoleFormProps) {
    const [name, setName] = useState(role.name);
    const [description, setDescription] = useState(role.description);
    const [accessScope, setAccessScope] = useState(role.accessScope);
    const [isActive, setIsActive] = useState(role.isActive);
    const [permissionIds, setPermissionIds] = useState<string[]>([
        ...role.permissionIds,
    ]);
    const [error, setError] = useState<string | null>(null);
    const availablePermissions =
        accessScope === 'agency'
            ? permissions.filter((permission) =>
                  agencyScopedPermissionKeys.has(permission.key),
              )
            : permissions;

    const handleSubmit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (!role.isSystemRole && !name.trim()) {
            setError('Role Name is required.');

            return;
        }

        if (!role.isSystemRole && isRoleNameTaken(name, role.id)) {
            setError('Role Name must be unique.');

            return;
        }

        if (!description.trim()) {
            setError('Description is required.');

            return;
        }

        const permissionsChanged =
            canManagePermissions &&
            (permissionIds.length !== role.permissionIds.length ||
                permissionIds.some((id) => !role.permissionIds.includes(id)));

        if (permissionsChanged && permissionIds.length === 0) {
            setError('Select at least one permission.');

            return;
        }

        onSubmit(role, {
            name,
            description,
            accessScope,
            isActive,
            permissionIds: permissionsChanged ? permissionIds : undefined,
        });
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-5">
            {error && (
                <div className="rounded-[8px] border border-[#fecaca] bg-[#fef2f2] px-3 py-2 text-sm text-[#b91c1c]">
                    {error}
                </div>
            )}

            {role.isSystemRole && (
                <div className="flex gap-2 rounded-[10px] border border-[#fee685] bg-[#fffbeb] px-3 py-2 text-sm text-[#bb4d00]">
                    <ShieldCheck
                        className="mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    <span>
                        System roles may have restricted editing to protect
                        platform security.
                    </span>
                </div>
            )}

            <div className="grid gap-4 sm:grid-cols-2">
                <label className="space-y-1.5 text-sm font-medium text-[#1e2939]">
                    <span>Role Name</span>
                    <input
                        value={name}
                        disabled={role.isSystemRole}
                        onChange={(event) => setName(event.target.value)}
                        className="h-10 w-full rounded-[8px] border border-[#e5e7eb] px-3 text-sm transition outline-none focus:border-[#1e3a8a]/40 focus:ring-2 focus:ring-[#1e3a8a]/10 disabled:bg-[#f9fafb] disabled:text-[#6a7282]"
                        placeholder="Role name"
                    />
                </label>

                <div className="grid grid-cols-2 gap-3">
                    <div className="rounded-[10px] border border-[#e5e7eb] px-3 py-2">
                        <p className="text-xs text-[#6a7282]">Created</p>
                        <p className="mt-1 text-sm font-semibold text-[#1e2939]">
                            {formatRbacDate(role.createdAt)}
                        </p>
                    </div>
                    <div className="rounded-[10px] border border-[#e5e7eb] px-3 py-2">
                        <p className="text-xs text-[#6a7282]">System Role</p>
                        <p className="mt-1 text-sm font-semibold text-[#1e2939]">
                            {role.isSystemRole ? 'Yes' : 'No'}
                        </p>
                    </div>
                </div>
            </div>

            <label className="space-y-1.5 text-sm font-medium text-[#1e2939]">
                <span>Description</span>
                <textarea
                    value={description}
                    onChange={(event) => setDescription(event.target.value)}
                    className="min-h-[84px] w-full resize-none rounded-[8px] border border-[#e5e7eb] px-3 py-2 text-sm transition outline-none focus:border-[#1e3a8a]/40 focus:ring-2 focus:ring-[#1e3a8a]/10"
                    placeholder="Role responsibility"
                />
            </label>

            <div className="grid gap-4 sm:grid-cols-2">
                <label className="space-y-1.5 text-sm font-medium text-[#1e2939]">
                    <span>Access Scope</span>
                    <select
                        value={accessScope}
                        disabled={role.isSystemRole}
                        onChange={(event) => {
                            const nextScope = event.target.value as
                                'system' | 'agency';

                            setAccessScope(nextScope);

                            if (
                                canManagePermissions &&
                                nextScope === 'agency'
                            ) {
                                setPermissionIds((current) =>
                                    current.filter((id) =>
                                        permissions.some(
                                            (permission) =>
                                                permission.id === id &&
                                                agencyScopedPermissionKeys.has(
                                                    permission.key,
                                                ),
                                        ),
                                    ),
                                );
                            }
                        }}
                        className="h-10 w-full rounded-[8px] border border-[#e5e7eb] bg-white px-3 disabled:bg-[#f9fafb]"
                    >
                        <option value="system">System-wide</option>
                        <option value="agency">Assigned agency only</option>
                    </select>
                </label>
                <label className="flex items-center gap-2 self-end rounded-[8px] border border-[#e5e7eb] px-3 py-2.5 text-sm font-medium text-[#1e2939]">
                    <input
                        type="checkbox"
                        checked={isActive}
                        disabled={role.isSystemRole}
                        onChange={(event) => setIsActive(event.target.checked)}
                        className="size-4 accent-[#1e3a8a]"
                    />
                    Role is active
                </label>
            </div>

            {canManagePermissions && (
                <RolePermissionEditor
                    permissions={availablePermissions}
                    selectedPermissionIds={permissionIds}
                    onChange={setPermissionIds}
                />
            )}

            <DialogFooter>
                <button
                    type="button"
                    onClick={onCancel}
                    className="h-10 rounded-[8px] border border-[#e5e7eb] px-4 text-sm font-medium text-[#4a5565] transition hover:bg-[#f9fafb]"
                >
                    Cancel
                </button>
                <button
                    type="submit"
                    disabled={isSaving}
                    className="inline-flex h-10 items-center justify-center gap-2 rounded-[8px] bg-[#1e3a8a] px-4 text-sm font-semibold text-white transition hover:bg-[#1d3478] disabled:cursor-wait disabled:opacity-70"
                >
                    {isSaving && (
                        <Loader2
                            className="size-4 animate-spin"
                            aria-hidden="true"
                        />
                    )}
                    Save Changes
                </button>
            </DialogFooter>
        </form>
    );
}
