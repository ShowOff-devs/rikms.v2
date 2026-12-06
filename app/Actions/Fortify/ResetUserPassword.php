<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use App\Services\PrivilegedCredentialSessions;
use App\Services\RequiredAuditWriter;
use App\Support\AuditLogger;
use App\Support\Statuses;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        if ($user->isSuperAdmin()) {
            DB::transaction(function () use ($user, $input): void {
                $locked = User::query()->lockForUpdate()->findOrFail($user->id);
                if ($locked->email !== $user->email || $locked->password !== $user->password) {
                    throw ValidationException::withMessages(['email' => [__('passwords.token')]]);
                }

                $locked->forceFill([
                    'password' => $input['password'],
                    'pending_admin_email_change' => null,
                ]);
                app(PrivilegedCredentialSessions::class)->revoke($locked);
                app(RequiredAuditWriter::class)->record(request(), 'super_admin.password_reset', $locked);
                $user->setRawAttributes($locked->getAttributes(), true);
            });

            return;
        }

        $wasPendingActivation = $user->status === Statuses::USER_PENDING_ACTIVATION;
        $oldValues = $wasPendingActivation ? $user->only(['status', 'email_verified_at']) : null;

        $user->forceFill([
            'password' => $input['password'],
            'status' => $wasPendingActivation ? Statuses::USER_ACTIVE : $user->status,
            'email_verified_at' => $wasPendingActivation ? now() : $user->email_verified_at,
        ])->save();

        if ($wasPendingActivation) {
            AuditLogger::record(
                request(),
                'admin_user.invitation_accepted',
                $user,
                $oldValues,
                $user->only(['status', 'email_verified_at']),
            );
        }
    }
}
