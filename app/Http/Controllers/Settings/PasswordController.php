<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Models\User;
use App\Services\PrivilegedCredentialSessions;
use App\Services\RequiredAuditWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PasswordController extends Controller
{
    /**
     * Show the user's password settings page.
     */
    public function edit(): Response
    {
        return Inertia::render('settings/password');
    }

    /**
     * Update the user's password.
     */
    public function update(PasswordUpdateRequest $request, PrivilegedCredentialSessions $sessions, RequiredAuditWriter $audit): RedirectResponse
    {
        if ($request->user()->isSuperAdmin()) {
            $user = DB::transaction(function () use ($request, $sessions, $audit): User {
                $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
                abort_unless($user->isActive() && $user->isSuperAdmin(), 403);

                if (! Hash::check($request->validated('current_password'), $user->password)) {
                    throw ValidationException::withMessages(['current_password' => [__('validation.current_password')]]);
                }

                $user->forceFill([
                    'password' => $request->validated('password'),
                    'pending_admin_email_change' => null,
                ]);
                Password::broker()->deleteToken($user);
                $sessions->revoke($user, $request->session()->getId());
                $audit->record($request, 'super_admin.password_changed', $user);

                return $user;
            });

            $sessions->keepCurrent($request, $user);

            return back();
        }

        $request->user()->update([
            'password' => $request->password,
        ]);

        return back();
    }
}
