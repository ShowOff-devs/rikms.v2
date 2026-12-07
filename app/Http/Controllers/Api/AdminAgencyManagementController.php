<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AgencyResource;
use App\Models\Agency;
use App\Models\Role;
use App\Models\User;
use App\Services\PrivilegedCredentialSessions;
use App\Services\RequiredAuditWriter;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;

class AdminAgencyManagementController extends Controller
{
    private const TYPES = [
        'government-agency' => 'Government Agency',
        'higher-education-institution' => 'Higher Education Institution',
        'research-consortium' => 'Research Consortium',
        'industry-partner' => 'Industry Partner',
        'other' => 'Other',
    ];

    public function adminOptions(): JsonResponse
    {
        $options = User::query()
            ->whereNull('agency_id')
            ->whereNull('archived_at')
            ->where('status', 'active')
            ->whereHas('roles', fn (Builder $roles) => $roles->where('slug', 'agency_admin')->where('is_active', true))
            ->orderBy('name')
            ->orderBy('id')
            ->toBase()
            ->get(['id', 'name', 'email']);

        return ApiResponse::success('Available agency administrators retrieved.', $options);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', $this->uniqueAgencyRule('name')],
            'short_name' => ['required', 'string', 'max:255', $this->uniqueAgencyRule('short_name')],
            'type' => ['required', 'string', Rule::in(array_keys(self::TYPES))],
            'description' => ['nullable', 'string'],
            'website' => ['nullable', 'url', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'agency_admin_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
        ]);

        $admin = ! empty($validated['agency_admin_id'])
            ? $this->eligibleAgencyAdmin((int) $validated['agency_admin_id'], 'agency_admin_id')
            : null;

        $agency = DB::transaction(function () use ($request, $validated, $admin): Agency {
            $agency = new Agency([
                'slug' => $this->uniqueSlug($validated['short_name'] ?: $validated['name']),
                'name' => trim($validated['name']),
                'short_name' => trim($validated['short_name']),
                'full_name' => trim($validated['name']),
                'type' => self::TYPES[$validated['type']],
                'description' => $validated['description'] ?? null,
                'website' => $validated['website'] ?? null,
                'email' => $validated['email'] ?? null,
                'address' => $validated['address'] ?? null,
                'status' => $validated['status'],
            ]);
            $this->saveAgency($agency);

            if ($admin) {
                $this->assignAdminToAgency($request, $agency, $admin, 'agency_admin_id');
            }

            app(RequiredAuditWriter::class)->record($request, 'agency.created', $agency, null, $agency->only([
                'id', 'name', 'short_name', 'type', 'status',
            ]), agencyId: (int) $agency->id);

            return $agency;
        });

        return ApiResponse::success(
            'Agency created.',
            $this->agencyResource($request, $agency),
            [],
            201,
        );
    }

    public function update(Request $request, Agency $agency): JsonResponse
    {
        abort_if($agency->archived_at !== null, 404);

        $validated = $request->validate([
            'edit_version' => ['sometimes', 'required', 'string', 'size:64'],
            'name' => ['required', 'string', 'max:255', $this->uniqueAgencyRule('name')->ignore($agency->id)],
            'short_name' => ['required', 'string', 'max:255', $this->uniqueAgencyRule('short_name')->ignore($agency->id)],
            'type' => ['required', 'string', Rule::in(array_keys(self::TYPES))],
            'description' => ['nullable', 'string'],
            'website' => ['nullable', 'url', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'agency_admin_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
        ]);

        $admin = ! empty($validated['agency_admin_id'])
            ? $this->eligibleAgencyAdmin((int) $validated['agency_admin_id'], 'agency_admin_id')
            : null;

        $agency = DB::transaction(function () use ($request, $validated, $agency, $admin): Agency {
            $agency = Agency::query()->lockForUpdate()->findOrFail($agency->id);
            abort_if($agency->archived_at !== null, 404);
            abort_if(
                isset($validated['edit_version']) && ! hash_equals($agency->editVersion(), $validated['edit_version']),
                409,
                'This agency changed while you were editing. Close and reopen the form to review the latest information.',
            );
            $oldValues = $agency->only(['name', 'short_name', 'type', 'description', 'website', 'email', 'address', 'status']);

            $agency->forceFill([
                'name' => trim($validated['name']),
                'short_name' => trim($validated['short_name']),
                'full_name' => trim($validated['name']),
                'type' => self::TYPES[$validated['type']],
                'description' => $validated['description'] ?? null,
                'website' => $validated['website'] ?? null,
                'email' => $validated['email'] ?? null,
                'address' => $validated['address'] ?? null,
                'status' => $validated['status'],
            ]);
            $this->saveAgency($agency);

            if ($admin) {
                $this->assignAdminToAgency($request, $agency, $admin, 'agency_admin_id');
            }

            app(RequiredAuditWriter::class)->record($request, 'agency.updated', $agency, $oldValues, $agency->only([
                'name', 'short_name', 'type', 'description', 'website', 'email', 'address', 'status',
            ]), agencyId: (int) $agency->id);

            return $agency;
        });

        return ApiResponse::success('Agency updated.', $this->agencyResource($request, $agency));
    }

    public function activate(Request $request, Agency $agency): JsonResponse
    {
        return $this->updateStatus($request, $agency, 'active');
    }

    public function deactivate(Request $request, Agency $agency): JsonResponse
    {
        return $this->updateStatus($request, $agency, 'inactive');
    }

    public function archive(Request $request, Agency $agency): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        $agency = DB::transaction(function () use ($request, $agency, $validated): Agency {
            $locked = Agency::query()->lockForUpdate()->findOrFail($agency->id);
            abort_if($locked->archived_at !== null, 404);
            $fields = ['status', 'archived_at', 'archived_by', 'archive_reason'];
            $oldValues = $locked->only($fields);
            $adminIds = $locked->agencyAdmins()->lockForUpdate()->pluck('users.id')->all();

            $locked->forceFill([
                'status' => 'inactive',
                'archived_at' => now(),
                'archived_by' => $request->user()?->id,
                'archive_reason' => $validated['reason'] ?? 'Archived by super admin.',
            ])->save();
            User::query()->whereKey($adminIds)->update(['agency_id' => null]);

            app(RequiredAuditWriter::class)->record(
                $request, 'agency.archived', $locked, $oldValues, $locked->only($fields),
                ['unassigned_admin_ids' => $adminIds], agencyId: (int) $locked->id,
            );

            return $locked;
        }, 3);

        return ApiResponse::success('Agency archived.', [
            'id' => $agency->id,
            'archived_at' => $agency->archived_at?->toISOString(),
        ]);
    }

    public function assignAdmin(Request $request, Agency $agency): JsonResponse
    {
        $validated = $request->validate([
            'admin_user_id' => ['required', 'integer', Rule::exists('users', 'id')],
        ]);

        abort_if($agency->archived_at !== null, 404);

        $admin = $this->eligibleAgencyAdmin((int) $validated['admin_user_id'], 'admin_user_id');

        DB::transaction(function () use ($request, $agency, $admin): void {
            $lockedAgency = Agency::query()->lockForUpdate()->findOrFail($agency->id);
            abort_if($lockedAgency->archived_at !== null, 404);
            $this->assignAdminToAgency($request, $lockedAgency, $admin, 'admin_user_id');
        });

        return ApiResponse::success(
            'Agency admin assigned.',
            $this->agencyResource($request, $agency),
        );
    }

    private function assignAdminToAgency(Request $request, Agency $agency, User $admin, string $field): void
    {
        $admin = User::query()->with('roles')->lockForUpdate()->findOrFail($admin->id);

        if (! $admin->isAgencyAdmin() || $admin->status !== 'active' || $admin->archived_at !== null) {
            throw ValidationException::withMessages([
                $field => ['Selected user is not an active agency admin.'],
            ]);
        }

        if ($admin->agency_id !== null && (int) $admin->agency_id !== (int) $agency->id) {
            throw ValidationException::withMessages([
                $field => ['This administrator already belongs to another agency. Reassign the account in Agency Admin Users.'],
            ]);
        }
        $previousAgencyId = $admin->agency_id;

        $admin->forceFill([
            'agency_id' => $agency->id,
            'role' => 'agency_admin',
        ])->save();

        if ($admin->wasChanged('agency_id')) {
            app(PrivilegedCredentialSessions::class)->revoke($admin);
        }

        $role = Role::query()->where('slug', 'agency_admin')->first();

        if ($role) {
            $admin->roles()->syncWithoutDetaching([
                $role->id => [
                    'assigned_by' => $request->user()?->id,
                    'assigned_at' => now(),
                ],
            ]);
        }

        app(RequiredAuditWriter::class)->record(
            $request,
            'agency.admin_assigned',
            $agency,
            [
                'agency_id' => $previousAgencyId,
            ],
            [
                'agency_admin_id' => $admin->id,
            ],
            agencyId: (int) $agency->id,
        );
    }

    private function eligibleAgencyAdmin(int $adminUserId, string $field): User
    {
        $admin = User::query()
            ->with('roles')
            ->whereKey($adminUserId)
            ->whereNull('archived_at')
            ->where('status', 'active')
            ->first();

        if (! $admin || ! $admin->isAgencyAdmin()) {
            throw ValidationException::withMessages([
                $field => ['Selected user is not an active agency admin.'],
            ]);
        }

        return $admin;
    }

    private function updateStatus(Request $request, Agency $agency, string $status): JsonResponse
    {
        $agency = DB::transaction(function () use ($request, $agency, $status): Agency {
            $locked = Agency::query()->lockForUpdate()->findOrFail($agency->id);
            abort_if($locked->archived_at !== null, 404);
            $oldValues = $locked->only(['status']);
            $locked->forceFill(['status' => $status])->save();
            app(RequiredAuditWriter::class)->record(
                $request, 'agency.status_updated', $locked, $oldValues, ['status' => $status],
                agencyId: (int) $locked->id,
            );

            return $locked;
        }, 3);

        return ApiResponse::success('Agency status updated.', $this->agencyResource($request, $agency));
    }

    private function agencyResource(Request $request, Agency $agency): array
    {
        return (new AgencyResource($agency->fresh()->load('agencyAdmins.roles')->loadCount(['research', 'usableAgencyAdmins'])))->resolve($request);
    }

    private function uniqueSlug(string $value): string
    {
        $baseSlug = Str::slug($value) ?: 'agency';
        $slug = substr($baseSlug, 0, 255);
        $suffix = 2;

        while (Agency::query()->withTrashed()->where('slug', $slug)->exists()) {
            $ending = "-{$suffix}";
            $slug = substr($baseSlug, 0, 255 - strlen($ending)).$ending;
            $suffix++;
        }

        return $slug;
    }

    private function uniqueAgencyRule(string $column): Unique
    {
        return Rule::unique('agencies', 'current_'.$column);
    }

    private function saveAgency(Agency $agency): void
    {
        try {
            $agency->save();
        } catch (UniqueConstraintViolationException) {
            abort(409, 'An agency with this name, short name, or URL was just saved. Refresh the list and try again.');
        }
    }
}
