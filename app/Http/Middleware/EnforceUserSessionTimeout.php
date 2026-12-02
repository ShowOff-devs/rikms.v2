<?php

namespace App\Http\Middleware;

use App\Services\PrivilegedCredentialSessions;
use App\Services\SessionTimeoutResolver;
use App\Support\ApiResponse;
use App\Support\SecurityEventLogger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnforceUserSessionTimeout
{
    private const LAST_ACTIVITY_KEY = 'rikms_last_activity_at';

    public function __construct(private readonly SessionTimeoutResolver $timeoutResolver) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $request->hasSession()) {
            return $next($request);
        }

        if ($user->credential_session_version !== null
            && $request->session()->get(PrivilegedCredentialSessions::SESSION_KEY) !== $user->credential_session_version) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->is('api/*') || $request->expectsJson()) {
                return ApiResponse::error('Your credentials changed. Sign in again to continue.', [], 401);
            }

            return redirect()->route($user->canAccessAdminPortal() ? 'admin.login' : 'agency.login');
        }

        $timeoutMinutes = $this->timeoutResolver->resolve($user->security_preferences ?? []);
        $lastActivityAt = $request->session()->get(self::LAST_ACTIVITY_KEY);

        if ($timeoutMinutes && is_numeric($lastActivityAt) && now()->timestamp - (int) $lastActivityAt > $timeoutMinutes * 60) {
            SecurityEventLogger::record($request, 'session.timeout', $user, 'medium', [
                'timeout_minutes' => $timeoutMinutes,
            ]);

            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->is('api/*') || $request->expectsJson()) {
                return ApiResponse::error('Your session expired. Sign in again to continue.', [], 401);
            }

            if ($request->is('admin') || $request->is('admin/*')) {
                return redirect()->guest(route('admin.login'))
                    ->withErrors(['email' => 'Your session expired. Sign in again to continue.']);
            }

            return redirect()->guest(route('agency.login'))
                ->withErrors(['email' => 'Your session expired. Sign in again to continue.']);
        }

        $request->session()->put(self::LAST_ACTIVITY_KEY, now()->timestamp);

        return $next($request);
    }
}
