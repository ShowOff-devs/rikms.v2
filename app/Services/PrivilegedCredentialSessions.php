<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PrivilegedCredentialSessions
{
    public const SESSION_KEY = 'rikms_credential_session_version';

    public function revoke(User $user, ?string $keepSessionId = null): int
    {
        $user->setRememberToken(Str::random(60));
        $user->forceFill(['credential_session_version' => Str::random(40)])->save();

        if (config('session.driver') === 'database' && config('session.connection') === null) {
            return DB::table(config('session.table'))
                ->where('user_id', $user->id)
                ->when($keepSessionId !== null, fn ($query) => $query->where('id', '!=', $keepSessionId))
                ->delete();
        }

        return 0;
    }

    public function keepCurrent(Request $request, User $user, bool $regenerateCsrfToken = true): void
    {
        $guard = Auth::guard('web');
        $guard->setUser($user);
        $request->session()->put(self::SESSION_KEY, $user->credential_session_version);
        $request->session()->put('password_hash_web', $guard->hashPasswordForCookie($user->getAuthPassword()));
        if ($regenerateCsrfToken) {
            $request->session()->regenerate(true);
        } else {
            // The agency API client keeps using the CSRF token from the loaded page.
            $request->session()->migrate(true);
        }
    }
}
