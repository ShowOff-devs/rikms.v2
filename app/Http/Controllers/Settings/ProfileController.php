<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\User;
use App\Notifications\SuperAdminEmailChange;
use App\Services\PrivilegedCredentialSessions;
use App\Services\RequiredAuditWriter;
use App\Support\AuditLogger;
use App\Support\Statuses;
use App\Support\UserName;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'requiresDeactivationReview' => $request->user()->isAgencyAdmin(),
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request, RequiredAuditWriter $audit): RedirectResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        if ($user->isSuperAdmin()) {
            return $this->updateSuperAdmin($request, $audit);
        }

        if ($user->isAgencyAdmin()) {
            if (strcasecmp($user->email, $validated['email']) !== 0) {
                throw ValidationException::withMessages([
                    'email' => ['Change your email from Agency Settings so you can confirm your current password.'],
                ]);
            }
            $validated = UserName::attributes($validated['name']);
        }

        $user->fill($validated);
        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        return to_route('profile.edit');
    }

    private function updateSuperAdmin(ProfileUpdateRequest $request, RequiredAuditWriter $audit): RedirectResponse
    {
        $pending = DB::transaction(function () use ($request, $audit): ?array {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($user->isActive() && $user->isSuperAdmin(), 403);

            $email = Str::lower($request->validated('email'));
            $pending = null;
            if (strcasecmp($user->email, $email) !== 0) {
                $password = $request->validate(['current_password' => ['required', 'string']])['current_password'];
                if (! Hash::check($password, $user->password)) {
                    throw ValidationException::withMessages(['current_password' => [__('validation.current_password')]]);
                }

                $nonce = Str::random(64);
                $user->pending_admin_email_change = ['email' => $email, 'nonce_hash' => hash('sha256', $nonce)];
                $pending = [
                    'old_email' => $user->email,
                    'new_email' => $email,
                    'url' => URL::temporarySignedRoute('profile.email.confirm', now()->addMinutes(30), ['nonce' => $nonce]),
                ];
                $audit->record($request, 'super_admin.email_change_requested', $user, ['email' => $user->email], ['pending_email' => $email]);
            }

            $oldName = $user->name;
            $user->name = $request->validated('name');
            if ($user->isDirty('name')) {
                $audit->record($request, 'super_admin.profile_updated', $user, ['name' => $oldName], ['name' => $user->name]);
            }
            $user->save();

            return $pending;
        });

        if ($pending === null) {
            return to_route('profile.edit');
        }

        try {
            Notification::route('mail', $pending['old_email'])->notify(new SuperAdminEmailChange);
        } catch (Throwable $exception) {
            report($exception);
        }

        try {
            Notification::route('mail', $pending['new_email'])->notify(new SuperAdminEmailChange($pending['url']));
        } catch (Throwable $exception) {
            report($exception);

            return to_route('profile.edit')->with('status', 'admin-email-confirmation-failed');
        }

        return to_route('profile.edit')->with('status', 'admin-email-confirmation-sent');
    }

    public function confirmEmail(Request $request, string $nonce, RequiredAuditWriter $audit, PrivilegedCredentialSessions $sessions): RedirectResponse
    {
        $user = DB::transaction(function () use ($request, $nonce, $audit, $sessions): User {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($user->isActive() && $user->isSuperAdmin(), 403);

            $pending = $user->pending_admin_email_change;
            abort_unless($pending && hash_equals($pending['nonce_hash'], hash('sha256', $nonce)), 403);

            $request->merge(['email' => $pending['email']]);
            $request->validate(['email' => [Rule::unique(User::class)->ignore($user->id)]]);

            $oldValues = $user->only(['email', 'email_verified_at']);
            Password::broker()->deleteToken($user);
            $user->forceFill([
                'email' => $pending['email'],
                'email_verified_at' => now(),
                'pending_admin_email_change' => null,
            ]);
            Password::broker()->deleteToken($user);
            $sessions->revoke($user, $request->session()->getId());
            $audit->record($request, 'super_admin.email_changed', $user, $oldValues, $user->only(['email', 'email_verified_at']));

            return $user;
        });

        $sessions->keepCurrent($request, $user);

        return to_route('profile.edit')->with('status', 'admin-email-confirmed');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request): RedirectResponse
    {
        $userId = $request->user()->id;

        DB::transaction(function () use ($request, $userId): void {
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            abort_if($user->isSuperAdmin(), 403, 'Super Admin accounts cannot be deleted through profile settings.');
            abort_if($user->isAgencyAdmin(), 403, 'Request account deactivation through Agency Settings.');

            $oldValues = $user->only(['agency_id', 'role', 'status', 'archived_at', 'archived_by', 'archive_reason', 'deleted_at']);
            $user->forceFill([
                'status' => Statuses::USER_ARCHIVED,
                'archived_at' => now(),
                'archived_by' => $user->id,
                'archive_reason' => 'Self-service account deletion.',
                'restored_at' => null,
                'restored_by' => null,
            ])->save();

            if (method_exists($user, 'tokens')) {
                $user->tokens()->delete();
            }

            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }

            $user->delete();

            $deletedUser = User::withTrashed()->find($user->id);

            AuditLogger::record(
                $request,
                'user.account_deleted',
                $user,
                $oldValues,
                $deletedUser?->only(['agency_id', 'role', 'status', 'archived_at', 'archived_by', 'archive_reason', 'deleted_at']),
                [
                    'user_id' => $user->id,
                    'agency_id' => $user->agency_id,
                    'performed_by' => $user->id,
                    'reason' => 'self_service',
                    'timestamp' => now()->toISOString(),
                ],
            );
        });

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
