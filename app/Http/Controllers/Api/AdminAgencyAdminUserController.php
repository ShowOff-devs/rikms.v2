<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsWithApiPagination;
use App\Http\Controllers\Controller;
use App\Http\Resources\AgencyAdminUserResource;
use App\Models\Agency;
use App\Models\Role;
use App\Models\User;
use App\Services\PrivilegedCredentialSessions;
use App\Services\RequiredAuditWriter;
use App\Support\ApiResponse;
use App\Support\Statuses;
use App\Support\UserName;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;
use Throwable;

class AdminAgencyAdminUserController extends Controller
{
    use RespondsWithApiPagination;

    public function index(Request $request): JsonResponse
    {
        $summaryQuery = $this->manageableUsers();
        $summary = [
            'total_users' => (clone $summaryQuery)->count(),
            'active_users' => (clone $summaryQuery)->where('status', 'active')->count(),
            'inactive_users' => (clone $summaryQuery)->where('status', 'inactive')->count(),
            'pending_activation_users' => (clone $summaryQuery)->where('status', Statuses::USER_PENDING_ACTIVATION)->count(),
            'recently_created' => (clone $summaryQuery)->where('created_at', '>=', now()->subDays(30))->count(),
        ];
        $query = $this->manageableUsers()
            ->with(['agency' => fn ($agency) => $agency->withCount('usableAgencyAdmins'), 'roles'])
            ->withMax([
                'securityEvents as last_login_at' => fn (Builder $query) => $query->where('event_type', 'login.success'),
            ], 'created_at')
            ->when($request->filled('agency_id'), fn (Builder $query) => $query->where('agency_id', $request->integer('agency_id')))
            ->when($request->filled('status'), fn (Builder $query) => $query->where('status', $request->string('status')))
            ->when($request->filled('keyword'), function (Builder $query) use ($request): void {
                $keywords = preg_split('/\s+/', $request->string('keyword')->trim()->toString()) ?: [];

                foreach ($keywords as $value) {
                    $keyword = '%'.$value.'%';

                    $query->where(function (Builder $query) use ($keyword): void {
                        $query->where('name', 'like', $keyword)
                            ->orWhere('first_name', 'like', $keyword)
                            ->orWhere('last_name', 'like', $keyword)
                            ->orWhere('email', 'like', $keyword)
                            ->orWhereHas('agency', fn (Builder $query) => $query->where('name', 'like', $keyword)->orWhere('short_name', 'like', $keyword));
                    });
                }
            })
            ->orderBy('created_at', $this->sortDirection($request));

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::success(
            'Agency admin users retrieved.',
            AgencyAdminUserResource::collection($paginator->getCollection())->resolve($request),
            [
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                    'from' => $paginator->firstItem(),
                    'to' => $paginator->lastItem(),
                ],
                'summary' => $summary,
            ],
        );
    }

    public function show(Request $request, User $user): JsonResponse
    {
        $this->abortUnlessAgencyAdmin($user);
        $user->setAttribute(
            'last_login_at',
            $user->securityEvents()->where('event_type', 'login.success')->max('created_at'),
        );

        return ApiResponse::success(
            'Agency admin user retrieved.',
            (new AgencyAdminUserResource($user->load(['agency', 'roles'])))->resolve($request),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'agency_id' => ['required', 'integer', $this->activeAgencyRule()],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'temporary_password' => [
                Rule::requiredIf(! $request->boolean('send_invite')),
                'nullable',
                'string',
                'min:8',
                'max:255',
            ],
            'send_invite' => ['sometimes', 'boolean'],
        ]);

        if ($validated['status'] === Statuses::USER_INACTIVE && $request->boolean('send_invite')) {
            throw ValidationException::withMessages([
                'send_invite' => ['Create the account as active to send an invitation, or send a setup link after activating it.'],
            ]);
        }

        $user = DB::transaction(function () use ($request, $validated): User {
            Agency::query()->whereKey($validated['agency_id'])->whereNull('archived_at')->where('status', 'active')->lockForUpdate()->firstOrFail();
            $role = $this->agencyAdminRole();
            $user = User::query()->create([
                'agency_id' => $validated['agency_id'],
                ...UserName::attributes($validated['full_name']),
                'email' => str($validated['email'])->lower()->toString(),
                'password' => Hash::make($validated['temporary_password'] ?? Str::random(24)),
                'role' => 'agency_admin',
                'status' => $validated['status'] === Statuses::USER_ACTIVE
                    && $request->boolean('send_invite') && empty($validated['temporary_password'])
                        ? Statuses::USER_PENDING_ACTIVATION
                        : $validated['status'],
            ]);

            $user->roles()->syncWithoutDetaching([
                $role->id => [
                    'assigned_by' => $request->user()?->id,
                    'assigned_at' => now(),
                ],
            ]);

            app(RequiredAuditWriter::class)->record($request, 'agency_admin_user.created', $user, null, $user->only([
                'id', 'agency_id', 'name', 'email', 'role', 'status',
            ]));

            return $user;
        });

        $inviteSent = false;
        $inviteMessage = null;

        if ($request->boolean('send_invite')) {
            try {
                $this->sendAuditedLink($request, $user, $user->agencyAdminEditVersion(), 'agency_admin_user.invitation_sent');
                $inviteSent = true;
            } catch (ValidationException $exception) {
                $inviteMessage = $exception->errors()['email'][0];
            } catch (Throwable $exception) {
                report($exception);
                $inviteMessage = 'Invitation email could not be delivered.';
            }
        }

        return ApiResponse::success(
            $inviteMessage
                ? 'Agency admin user created, but the invitation email could not be sent.'
                : 'Agency admin user created.',
            (new AgencyAdminUserResource($user->load(['agency', 'roles'])))->resolve($request),
            [
                'invite_sent' => $inviteSent,
                'invite_message' => $inviteMessage,
            ],
            201,
        );
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $this->abortUnlessAgencyAdmin($user);

        $validated = $request->validate([
            'edit_version' => ['required', 'string', 'size:64'],
            'full_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'agency_id' => ['required', 'integer', $this->activeAgencyRule()],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);

        $user = DB::transaction(function () use ($request, $validated, $user): User {
            Agency::query()->whereKey($validated['agency_id'])->whereNull('archived_at')->where('status', 'active')->lockForUpdate()->firstOrFail();
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->abortUnlessAgencyAdmin($user);
            $this->ensureCurrentVersion($user, $validated['edit_version']);
            $oldValues = $user->only(['agency_id', 'name', 'first_name', 'last_name', 'email', 'email_verified_at', 'status']);
            $email = str($validated['email'])->lower()->toString();
            $emailChanged = $user->email !== $email;

            $user->forceFill([
                'agency_id' => $validated['agency_id'],
                ...UserName::attributes($validated['full_name']),
                'email' => $email,
                'email_verified_at' => $emailChanged ? null : $user->email_verified_at,
                'role' => 'agency_admin',
                'status' => $validated['status'] === Statuses::USER_ACTIVE && $user->status === Statuses::USER_PENDING_ACTIVATION
                    ? Statuses::USER_PENDING_ACTIVATION
                    : $validated['status'],
            ]);

            if ($emailChanged) {
                // Reset tokens are keyed by email. Discard tokens for both addresses.
                DB::table(config('auth.passwords.users.table'))->whereIn('email', [$oldValues['email'], $email])->delete();
            }

            if ($user->isDirty(['agency_id', 'email', 'status'])) {
                app(PrivilegedCredentialSessions::class)->revoke($user);
            } else {
                $user->save();
            }

            $user->roles()->syncWithoutDetaching([
                $this->agencyAdminRole()->id => [
                    'assigned_by' => $request->user()?->id,
                    'assigned_at' => now(),
                ],
            ]);

            app(RequiredAuditWriter::class)->record($request, 'agency_admin_user.updated', $user, $oldValues, $user->only(array_keys($oldValues)));

            return $user;
        });

        return ApiResponse::success(
            'Agency admin user updated.',
            (new AgencyAdminUserResource($user->load(['agency', 'roles'])))->resolve($request),
        );
    }

    public function activate(Request $request, User $user): JsonResponse
    {
        return $this->updateStatus($request, $user, 'active');
    }

    public function deactivate(Request $request, User $user): JsonResponse
    {
        return $this->updateStatus($request, $user, 'inactive');
    }

    public function sendPasswordReset(Request $request, User $user): JsonResponse
    {
        $this->abortUnlessAgencyAdmin($user);
        $version = $this->validatedVersion($request);

        try {
            $user = $this->sendAuditedLink($request, $user, $version, 'agency_admin_user.password_reset_sent', activeOnly: true);
        } catch (ValidationException $exception) {
            return ApiResponse::error('Unable to send password reset instructions.', $exception->errors(), 422);
        }

        return ApiResponse::success('Password reset instructions sent.', [
            'id' => $user->id,
            'sent_to' => $user->email,
            'sent_at' => now()->toISOString(),
        ]);
    }

    private function sendAuditedLink(Request $request, User $user, string $version, string $event, bool $activeOnly = false): User
    {
        return DB::transaction(function () use ($request, $user, $version, $event, $activeOnly): User {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->abortUnlessAgencyAdmin($locked);
            $this->ensureCurrentVersion($locked, $version);
            abort_if($activeOnly && ! $locked->isActive() && $locked->status !== Statuses::USER_PENDING_ACTIVATION, 404);

            // Require the audit insert before delivering a credential link.
            app(RequiredAuditWriter::class)->record($request, $event, $locked);

            try {
                $status = Password::broker('users')->sendResetLink(['email' => $locked->email]);
            } catch (Throwable $exception) {
                report($exception);
                throw ValidationException::withMessages([
                    'email' => [$activeOnly ? 'Password reset email could not be delivered.' : 'Invitation email could not be delivered.'],
                ]);
            }

            if ($status !== Password::RESET_LINK_SENT) {
                throw ValidationException::withMessages(['email' => [__($status)]]);
            }

            return $locked;
        });
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        $this->abortUnlessAgencyAdmin($user);
        $version = $this->validatedVersion($request);

        $user = DB::transaction(function () use ($request, $user, $version): User {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->abortUnlessAgencyAdmin($user);
            $this->ensureCurrentVersion($user, $version);
            $oldValues = $user->only(['agency_id', 'name', 'email', 'role', 'status']);
            $role = Role::query()->where('slug', 'agency_admin')->first();

            if ($role) {
                $user->roles()->detach($role->id);
            }

            $user->forceFill([
                'agency_id' => null,
                'role' => 'archived_agency_admin',
                'status' => 'inactive',
                'archived_at' => now(),
                'archived_by' => $request->user()?->id,
                'archive_reason' => 'Removed from Agency Admin Users by super admin.',
            ]);
            app(PrivilegedCredentialSessions::class)->revoke($user);

            app(RequiredAuditWriter::class)->record(
                $request,
                'agency_admin_user.removed',
                $user,
                $oldValues,
                $user->only(['agency_id', 'name', 'email', 'role', 'status', 'archived_at']),
            );

            return $user;
        });

        return ApiResponse::success('Agency admin user removed.', [
            'id' => $user->id,
            'removed_at' => $user->archived_at?->toISOString(),
        ]);
    }

    private function updateStatus(Request $request, User $user, string $status): JsonResponse
    {
        $this->abortUnlessAgencyAdmin($user);
        $version = $this->validatedVersion($request);

        $user = DB::transaction(function () use ($request, $status, $user, $version): User {
            $activating = $status === Statuses::USER_ACTIVE;
            $agency = $activating && $user->agency_id
                ? $user->agency()->whereNull('archived_at')->where('status', 'active')->lockForUpdate()->first()
                : null;
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->abortUnlessAgencyAdmin($user);
            $this->ensureCurrentVersion($user, $version);
            if ($activating && (! $agency || (int) $agency->id !== (int) $user->agency_id)) {
                throw ValidationException::withMessages([
                    'agency_id' => ['Assign this account to an active agency before activating it.'],
                ]);
            }
            $oldValues = $user->only(['status', 'deactivation_requested_at']);
            $user->forceFill([
                'status' => $status === Statuses::USER_ACTIVE && $user->status === Statuses::USER_PENDING_ACTIVATION
                    ? Statuses::USER_PENDING_ACTIVATION
                    : $status,
                'deactivation_requested_at' => null,
            ]);
            if ($user->isDirty('status')) {
                app(PrivilegedCredentialSessions::class)->revoke($user);
            } else {
                $user->save();
            }

            app(RequiredAuditWriter::class)->record(
                $request,
                'agency_admin_user.status_updated',
                $user,
                $oldValues,
                $user->only(['status', 'deactivation_requested_at']),
            );

            return $user;
        });

        return ApiResponse::success(
            'Agency admin user status updated.',
            (new AgencyAdminUserResource($user->load(['agency', 'roles'])))->resolve($request),
        );
    }

    private function validatedVersion(Request $request): string
    {
        return $request->validate(['edit_version' => ['required', 'string', 'size:64']])['edit_version'];
    }

    private function ensureCurrentVersion(User $user, string $version): void
    {
        abort_unless(
            hash_equals($user->agencyAdminEditVersion(), $version),
            409,
            'This account changed. Close and reopen the dialog to review the latest information.',
        );
    }

    private function agencyAdminRole(): Role
    {
        return Role::query()->firstOrCreate(
            ['slug' => 'agency_admin'],
            [
                'name' => 'Agency Admin',
                'display_name' => 'Agency Admin',
                'description' => 'Agency-level administrator for research uploads and access requests.',
                'is_system' => true,
                'is_active' => true,
            ],
        );
    }

    private function activeAgencyRule(): Exists
    {
        return Rule::exists('agencies', 'id')
            ->whereNull('deleted_at')
            ->whereNull('archived_at')
            ->where('status', 'active');
    }

    private function abortUnlessAgencyAdmin(User $user): void
    {
        abort_unless($this->manageableUsers()->whereKey($user->id)->exists(), 404);
    }

    private function manageableUsers(): Builder
    {
        return User::query()
            ->whereNull('archived_at')
            ->whereHas('roles', fn (Builder $roles) => $roles->where('is_active', true)->where('slug', 'agency_admin'))
            ->whereDoesntHave('roles', fn (Builder $roles) => $roles->where('is_active', true)->where('slug', '!=', 'agency_admin'));
    }
}
