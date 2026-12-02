<?php

namespace App\Providers;

use App\Contracts\MalwareScanner;
use App\Models\User;
use App\Services\MalwareScanner\ClamAvMalwareScanner;
use App\Services\MalwareScanner\FakeMalwareScanner;
use App\Services\MalwareScanner\NullMalwareScanner;
use App\Services\PrivilegedCredentialSessions;
use App\Support\ApiResponse;
use App\Support\SecurityEventLogger;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(MalwareScanner::class, function () {
            return match ((string) config('rikms.uploads.malware_scanner', 'none')) {
                'none' => new NullMalwareScanner,
                'clamav' => new ClamAvMalwareScanner,
                'fake' => app()->environment('testing')
                    ? new FakeMalwareScanner
                    : throw new RuntimeException('The fake malware scanner is restricted to testing.'),
                default => throw new RuntimeException('Unsupported MALWARE_SCANNER configuration.'),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->enforceProductionSecurityConfiguration();
        $this->configureAuthenticationEventLogging();
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        $this->configureRateLimiters();

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    protected function enforceProductionSecurityConfiguration(): void
    {
        if (! app()->environment(['local', 'testing', 'pilot', 'staging', 'production'])
            && config('rikms.public_access_requests.captcha.enabled') !== true) {
            throw new RuntimeException('Unsafe environment configuration: CAPTCHA may be disabled only in local or testing.');
        }

        if (! app()->environment(['pilot', 'staging', 'production'])) {
            return;
        }

        $violations = [];

        if (config('app.debug')) {
            $violations[] = 'APP_DEBUG must be false';
        }

        if (! config('session.encrypt')) {
            $violations[] = 'SESSION_ENCRYPT must be true';
        }

        if (config('session.secure') !== true) {
            $violations[] = 'SESSION_SECURE_COOKIE must be true';
        }

        if (! str_starts_with((string) config('app.url'), 'https://')) {
            $violations[] = 'APP_URL must use HTTPS';
        }

        if (! in_array((string) config('rikms.security.log_level'), ['warning', 'error', 'critical'], true)) {
            $violations[] = 'LOG_LEVEL must be warning, error, or critical';
        }

        $cspMode = (string) config('security_headers.csp.mode');

        if (app()->environment(['pilot', 'staging']) && $cspMode !== 'report-only') {
            $violations[] = 'CSP_MODE must be report-only in pilot and staging';
        }

        if (app()->environment('production') && $cspMode !== 'enforce') {
            $violations[] = 'CSP_MODE must be enforce in production';
        }

        if (app()->environment('production') && config('security_headers.csp.production_validated') !== true) {
            $violations[] = 'CSP_PRODUCTION_VALIDATED must be true before production enforcement';
        }

        $cspReportUri = trim((string) config('security_headers.csp.report_uri'));

        if ($cspReportUri === '') {
            $violations[] = 'CSP_REPORT_URI must be configured';
        }

        if (str_starts_with($cspReportUri, '/api/security/csp-reports')
            && config('security_headers.csp.collector.enabled') !== true) {
            $violations[] = 'CSP_REPORT_COLLECTOR_ENABLED must be true for the internal report URI';
        }

        if (! config('rikms.security.force_super_admin_mfa')) {
            $violations[] = 'RIKMS_FORCE_SUPER_ADMIN_MFA must be true';
        }

        if (config('rikms.dev_seed_accounts.enabled') || config('rikms.security.dev_seed_accounts_requested')) {
            $violations[] = 'RIKMS_ALLOW_DEV_SEED_ACCOUNTS must be false';
        }

        if (config('trustedproxy.hosts', []) === []) {
            $violations[] = 'TRUSTED_HOSTS must be configured';
        }

        if (config('queue.default') === 'sync') {
            $violations[] = 'QUEUE_CONNECTION must not be sync';
        }

        if (app()->environment('pilot') && config('queue.default') !== 'database') {
            $violations[] = 'QUEUE_CONNECTION must be database for the pilot runtime';
        }

        if (app()->environment(['staging', 'production'])
            && ! in_array((string) config('queue.default'), ['database', 'redis'], true)) {
            $violations[] = 'QUEUE_CONNECTION must be database or redis in staging and production';
        }

        if (! str_starts_with((string) config('queue.failed.driver'), 'database')) {
            $violations[] = 'QUEUE_FAILED_DRIVER must use database-backed failed-job storage';
        }

        if (! in_array((string) config('database.default'), ['mysql', 'mariadb'], true)) {
            $violations[] = 'DB_CONNECTION must be mysql or mariadb outside local/testing environments';
        }

        $limiterStore = config('cache.limiter') ?? config('cache.default');
        if (! in_array(config("cache.stores.{$limiterStore}.driver"), ['database', 'redis'], true)) {
            $violations[] = 'Agency API rate limits require a shared database or Redis cache outside local/testing environments';
        }

        if (config('rikms.uploads.malware_scanner') !== 'clamav') {
            $violations[] = 'MALWARE_SCANNER must be clamav';
        }

        if (trim((string) config('rikms.uploads.clamav_host')) === '') {
            $violations[] = 'CLAMAV_HOST must be configured';
        }

        $clamavPort = (int) config('rikms.uploads.clamav_port');

        if ($clamavPort < 1 || $clamavPort > 65535) {
            $violations[] = 'CLAMAV_PORT must be between 1 and 65535';
        }

        if ((float) config('rikms.uploads.clamav_timeout_seconds') <= 0) {
            $violations[] = 'CLAMAV_TIMEOUT_SECONDS must be greater than zero';
        }

        if ((int) config('rikms.uploads.clamav_stream_max_length_mb') <= 0) {
            $violations[] = 'CLAMAV_STREAM_MAX_LENGTH_MB must be greater than zero';
        }

        $quarantineDisk = (string) config('rikms.uploads.quarantine_disk');
        $storageDisk = (string) config('rikms.uploads.storage_disk');

        if ($quarantineDisk === $storageDisk) {
            $violations[] = 'UPLOAD_QUARANTINE_DISK and UPLOAD_STORAGE_DISK must be separate';
        }

        foreach ([$quarantineDisk, $storageDisk] as $uploadDisk) {
            $diskConfig = config("filesystems.disks.{$uploadDisk}");

            if (! is_array($diskConfig)) {
                $violations[] = "Upload disk [{$uploadDisk}] must be configured";

                continue;
            }

            if ($uploadDisk === 'public' || ($diskConfig['visibility'] ?? null) === 'public') {
                $violations[] = "Upload disk [{$uploadDisk}] must not be public";
            }

            if (($diskConfig['driver'] ?? null) === 'local' && ($diskConfig['serve'] ?? false) === true) {
                $violations[] = "Local upload disk [{$uploadDisk}] must disable file serving";
            }

            if (($diskConfig['driver'] ?? null) === 'local') {
                $root = str_replace('\\', '/', rtrim((string) ($diskConfig['root'] ?? ''), '\\/'));
                $publicRoot = str_replace('\\', '/', rtrim(public_path(), '\\/'));

                if ($root === '' || $root === $publicRoot || str_starts_with($root, $publicRoot.'/')) {
                    $violations[] = "Local upload disk [{$uploadDisk}] must be outside the public directory";
                }
            }

            if (($diskConfig['driver'] ?? null) === 's3'
                && trim((string) ($diskConfig['bucket'] ?? '')) === '') {
                $violations[] = "S3 upload disk [{$uploadDisk}] must configure a bucket";
            }
        }

        $quarantineConfig = config("filesystems.disks.{$quarantineDisk}");
        $storageConfig = config("filesystems.disks.{$storageDisk}");

        if (is_array($quarantineConfig)
            && is_array($storageConfig)
            && ($quarantineConfig['driver'] ?? null) === 'local'
            && ($storageConfig['driver'] ?? null) === 'local'
            && $this->normalizedStorageRoot($quarantineConfig) === $this->normalizedStorageRoot($storageConfig)) {
            $violations[] = 'Upload quarantine and permanent storage must use different local roots';
        }

        if (is_array($quarantineConfig)
            && is_array($storageConfig)
            && ($quarantineConfig['driver'] ?? null) === 's3'
            && ($storageConfig['driver'] ?? null) === 's3'
            && $this->s3Namespace($quarantineConfig) === $this->s3Namespace($storageConfig)) {
            $violations[] = 'Upload quarantine and permanent storage must use different S3 buckets or roots';
        }

        if (config('infrastructure.require_remote_storage')) {
            foreach ([$quarantineDisk, $storageDisk] as $uploadDisk) {
                if (config("filesystems.disks.{$uploadDisk}.driver") === 'local') {
                    $violations[] = "Upload disk [{$uploadDisk}] must use remote storage";
                }
            }
        }

        if (config('infrastructure.require_mongodb')
            && ! filled(config('database.connections.mongodb.dsn'))) {
            $violations[] = 'MONGODB_URI must be configured when INFRA_REQUIRE_MONGODB is true';
        }

        if (! config('infrastructure.require_backup_ready')) {
            $violations[] = 'INFRA_REQUIRE_BACKUP_READY must be true in deployed environments';
        }

        $captchaEnabled = config('rikms.public_access_requests.captcha.enabled') === true;
        $frontendCaptchaEnabled = config('rikms.public_access_requests.captcha.frontend_enabled') === true;

        if (! $captchaEnabled) {
            $violations[] = 'TURNSTILE_ENABLED must be true';
        }

        if ($frontendCaptchaEnabled !== $captchaEnabled) {
            $violations[] = 'Turnstile frontend and backend configuration must match';
        }

        if (config('rikms.public_access_requests.captcha.provider') !== 'turnstile') {
            $violations[] = 'CAPTCHA_PROVIDER must be turnstile';
        }

        if (trim((string) config('rikms.public_access_requests.captcha.site_key')) === '') {
            $violations[] = 'TURNSTILE_SITE_KEY must be configured';
        }

        if (trim((string) config('rikms.public_access_requests.captcha.secret_key')) === '') {
            $violations[] = 'TURNSTILE_SECRET_KEY must be configured';
        }

        if ((float) config('rikms.public_access_requests.captcha.timeout_seconds') <= 0) {
            $violations[] = 'TURNSTILE_TIMEOUT_SECONDS must be greater than zero';
        }

        $captchaHostnames = config('rikms.public_access_requests.captcha.allowed_hostnames', []);

        if (! is_array($captchaHostnames) || $captchaHostnames === []) {
            $violations[] = 'TURNSTILE_EXPECTED_HOSTNAMES must contain at least one hostname';
        } else {
            foreach ($captchaHostnames as $captchaHostname) {
                if (! is_string($captchaHostname)
                    || filter_var($captchaHostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                    $violations[] = 'TURNSTILE_EXPECTED_HOSTNAMES must contain only valid hostnames';
                    break;
                }
            }
        }

        if (config('monitoring.alerts_enabled')) {
            $alertEmails = config('monitoring.alert_emails', []);
            $validAlertEmails = is_array($alertEmails)
                && $alertEmails !== []
                && collect($alertEmails)->every(fn (mixed $email): bool => is_string($email)
                    && filter_var($email, FILTER_VALIDATE_EMAIL) !== false);
            $alertWebhook = trim((string) config('monitoring.alert_webhook_url'));
            $validAlertWebhook = $alertWebhook !== ''
                && filter_var($alertWebhook, FILTER_VALIDATE_URL) !== false
                && str_starts_with($alertWebhook, 'https://');

            if (! $validAlertEmails && ! $validAlertWebhook) {
                $violations[] = 'Monitoring alerts require a valid email recipient or HTTPS webhook';
            }

            if ((float) config('monitoring.alert_timeout_seconds') <= 0) {
                $violations[] = 'MONITORING_ALERT_TIMEOUT_SECONDS must be greater than zero';
            }

            if ((int) config('monitoring.alert_cooldown_minutes') <= 0) {
                $violations[] = 'MONITORING_ALERT_COOLDOWN_MINUTES must be greater than zero';
            }
        }

        if (config('rikms.dev_seed_accounts.allow_outside_safe_environments')) {
            $violations[] = 'RIKMS_ALLOW_DEV_SEED_ACCOUNTS must be false';
        }

        if ($violations !== []) {
            throw new RuntimeException('Unsafe production configuration: '.implode('; ', $violations).'.');
        }
    }

    /** @param array<string, mixed> $configuration */
    private function normalizedStorageRoot(array $configuration): string
    {
        $root = str_replace('\\', '/', rtrim((string) ($configuration['root'] ?? ''), '\\/'));

        return PHP_OS_FAMILY === 'Windows' ? mb_strtolower($root) : $root;
    }

    /** @param array<string, mixed> $configuration */
    private function s3Namespace(array $configuration): string
    {
        return implode('|', [
            mb_strtolower(rtrim((string) ($configuration['endpoint'] ?? ''), '/')),
            mb_strtolower((string) ($configuration['bucket'] ?? '')),
            trim((string) ($configuration['root'] ?? ''), '/'),
        ]);
    }

    protected function configureRateLimiters(): void
    {
        foreach (['agency-credential-change' => [5, 30], 'agency-admin-reset' => [6, 30]] as $name => [$perUser, $perIp]) {
            RateLimiter::for($name, function (Request $request) use ($name, $perUser, $perIp): array|Unlimited {
                $actor = $request->user();
                if ($name === 'agency-credential-change' && ! $actor?->isAgencyAdmin() && ! $actor?->isSuperAdmin()) {
                    return Limit::none();
                }

                $ip = hash('sha256', (string) $request->ip());
                $userKey = $actor?->getAuthIdentifier() ?? $ip;
                $blocked = function (Request $request, array $headers) use ($actor, $name, $userKey): JsonResponse {
                    RateLimiter::attempt("security-event:{$name}:{$userKey}", 1, function () use ($request, $actor, $name): void {
                        SecurityEventLogger::record($request, 'credential_operation.rate_limited', $actor, 'medium', [
                            'operation' => $request->route()?->getName(),
                            'limiter' => $name,
                        ]);
                    }, 300);

                    return ApiResponse::error('Too many credential requests. Wait before trying again.', [], 429)
                        ->withHeaders($headers);
                };

                return [
                    Limit::perMinute($perUser)->by("user:{$userKey}")->response($blocked),
                    Limit::perMinute($perIp)->by("ip:{$ip}")->response($blocked),
                ];
            });
        }

        foreach (['document-upload', 'image-upload', 'analytics', 'export', 'access-decision'] as $operation) {
            RateLimiter::for('agency-'.$operation, function (Request $request) use ($operation): array {
                $actor = $request->user();
                $agency = (int) $actor?->agency_id;
                $user = (int) $actor?->getAuthIdentifier();
                $policy = config('rikms.agency_rate_limits.'.$operation);
                $response = fn (Request $request, array $headers): JsonResponse => response()
                    ->json(['message' => 'Too many requests for this action.', 'errors' => []], 429)
                    ->withHeaders($headers);

                $limits = [
                    Limit::perMinute(max(1, $policy['user']))->by("agency:{$agency}:user:{$user}")->response($response),
                    Limit::perMinute(max(1, $policy['agency']))->by("agency:{$agency}")->response($response),
                ];
                $resource = $request->route('research') ?? $request->route('accessRequest');
                $id = $resource instanceof Model ? $resource->getKey() : $resource;

                if (isset($policy['resource']) && $id !== null) {
                    $normalized = ctype_digit((string) $id) ? ltrim((string) $id, '0') : hash('sha256', (string) $id);
                    $limits[] = Limit::perMinute(max(1, $policy['resource']))
                        ->by("agency:{$agency}:resource:{$normalized}")->response($response);
                }

                return $limits;
            });
        }

        RateLimiter::for('ai-processing', function (Request $request): array {
            $actor = $request->user();
            $research = $request->route('research');
            $researchId = is_object($research) ? $research->getKey() : $research;
            $response = fn (Request $request, array $headers): JsonResponse => response()
                ->json([
                    'message' => 'Too many AI processing requests. Wait before trying again.',
                    'errors' => ['code' => ['AI_PROCESSING_RATE_LIMITED']],
                ], 429)
                ->withHeaders($headers);

            return [
                Limit::perMinute(max(1, (int) config('rikms.ai_processing.trigger_per_user_minute', 3)))
                    ->by('ai-processing:user:'.($actor?->getAuthIdentifier() ?? hash('sha256', (string) $request->ip())))
                    ->response($response),
                Limit::perMinute(max(1, (int) config('rikms.ai_processing.trigger_per_agency_minute', 10)))
                    ->by('ai-processing:agency:'.($actor?->agency_id ?? 'none'))
                    ->response($response),
                Limit::perHour(max(1, (int) config('rikms.ai_processing.trigger_per_research_hour', 6)))
                    ->by('ai-processing:research:'.($actor?->agency_id ?? 'none').':'.$researchId)
                    ->response($response),
            ];
        });

        RateLimiter::for('public-api', fn (Request $request): Limit => Limit::perMinute(
            max(1, (int) config('rikms.security.public_api_per_minute', 60)),
        )->by('public-api:'.hash('sha256', (string) $request->ip())));

        RateLimiter::for('public-downloads', fn (Request $request): Limit => Limit::perMinute(
            max(1, (int) config('rikms.security.public_downloads_per_minute', 20)),
        )->by('public-downloads:'.hash('sha256', (string) $request->ip())));

        RateLimiter::for('approved-access', function (Request $request): array {
            $limit = max(1, (int) config('rikms.security.approved_access_per_minute', 10));
            $ip = hash('sha256', (string) $request->ip());
            $token = hash('sha256', (string) $request->route('token'));

            return [
                Limit::perMinute($limit)->by('approved-access:ip:'.$ip),
                Limit::perMinute($limit)->by('approved-access:token:'.$ip.':'.$token),
            ];
        });

        RateLimiter::for('csp-reports', fn (Request $request): Limit => Limit::perMinute(
            max(1, (int) config('security_headers.csp.collector.rate_limit_per_minute', 120)),
        )->by('csp-report:'.hash('sha256', (string) $request->ip())));

        RateLimiter::for('public-access-requests', function (Request $request): array {
            $ipKey = hash('sha256', (string) $request->ip());
            $limits = config('rikms.public_access_requests.limits');
            $response = fn (Request $request, array $headers): JsonResponse => response()
                ->json([
                    'message' => 'Too many access requests have been submitted. Please wait before trying again.',
                    'errors' => [],
                ], 429)
                ->withHeaders($headers);

            $configuredLimits = [
                Limit::perMinute((int) ($limits['per_minute'] ?? 5))
                    ->by('public-access-request:ip-minute:'.$ipKey)
                    ->response($response),
                Limit::perHour((int) ($limits['per_hour'] ?? 20))
                    ->by('public-access-request:ip-hour:'.$ipKey)
                    ->response($response),
            ];

            $email = mb_strtolower(trim((string) $request->input('requester_email')));

            if ($email !== '') {
                $configuredLimits[] = Limit::perHour((int) ($limits['email_per_hour'] ?? 3))
                    ->by('public-access-request:email-hour:'.hash('sha256', $email))
                    ->response($response);
            }

            return $configuredLimits;
        });

        RateLimiter::for('public-contact', function (Request $request): Limit {
            $limit = max(1, (int) config(
                'rikms.public_contact.limits.submissions_per_ten_minutes',
                5,
            ));

            return Limit::perMinutes(10, $limit)
                ->by('public-contact:'.hash('sha256', (string) $request->ip()))
                ->response(fn (Request $request, array $headers): JsonResponse => response()
                    ->json([
                        'message' => 'Too many inquiries have been submitted. Please wait before trying again.',
                        'errors' => [],
                    ], 429)
                    ->withHeaders($headers));
        });
    }

    protected function configureAuthenticationEventLogging(): void
    {
        Event::listen(Login::class, function (Login $event): void {
            $user = $event->user instanceof User ? $event->user : null;

            if ($event->guard === 'web' && $user && request()->hasSession()) {
                request()->session()->put(PrivilegedCredentialSessions::SESSION_KEY, $user->credential_session_version);
            }

            SecurityEventLogger::record(request(), 'login.success', $user, 'low', [
                'remember' => $event->remember,
                'guard' => $event->guard,
            ]);
        });

        Event::listen(Failed::class, function (Failed $event): void {
            $email = mb_strtolower(trim((string) ($event->credentials['email'] ?? '')));
            $user = $event->user instanceof User ? $event->user : null;

            SecurityEventLogger::record(request(), 'login.failed', $user, 'medium', [
                'email' => $email,
                'guard' => $event->guard,
            ]);
        });

        Event::listen(Logout::class, function (Logout $event): void {
            $user = $event->user instanceof User ? $event->user : null;

            SecurityEventLogger::record(request(), 'logout', $user, 'low', [
                'guard' => $event->guard,
            ]);
        });
    }
}
