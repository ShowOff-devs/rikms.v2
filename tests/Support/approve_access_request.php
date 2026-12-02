<?php

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$request = Request::create(
    '/api/agency/access-requests/'.(int) $argv[2].'/approve',
    'POST',
    server: ['HTTP_ACCEPT' => 'application/json'],
);
$app->instance('request', $request);
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

if (! $app->environment('testing')
    || config('database.default') !== 'mysql'
    || ! preg_match('/(?:^|_)test(?:_|$)/i', (string) config('database.connections.mysql.database'))
    || ! filter_var(env('RIKMS_ALLOW_MYSQL_TESTS', false), FILTER_VALIDATE_BOOL)) {
    exit(1);
}

Notification::fake();
Auth::guard('web')->setUser(User::findOrFail($argv[1]));
DB::connection()->beforeExecuting(function (string $query): void {
    if (str_contains(strtolower($query), 'research') && str_contains(strtolower($query), 'for update')) {
        echo "research-lock-attempt\n";
        flush();
    }
});

$response = $kernel->handle($request);
echo 'status='.$response->getStatusCode().PHP_EOL;
