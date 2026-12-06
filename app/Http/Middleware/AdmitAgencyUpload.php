<?php

namespace App\Http\Middleware;

use App\Services\AgencyUploadPermit;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class AdmitAgencyUpload
{
    public function handle(Request $request, Closure $next): Response
    {
        // SQLite unit and feature tests cannot exercise MySQL session locks.
        if (app()->environment('testing') && DB::connection()->getDriverName() === 'sqlite') {
            return $next($request);
        }

        $agencyId = $request->user()?->agency_id;
        if ($agencyId === null) {
            return ApiResponse::error('An active agency is required.', [], 403);
        }

        $permit = null;

        try {
            try {
                $permit = AgencyUploadPermit::onPrimary();
                $available = $permit->acquireSlot('agency:'.$agencyId, (int) config('rikms.uploads.in_flight_per_agency'))
                    && $permit->acquireSlot('global', (int) config('rikms.uploads.in_flight_global'));
            } catch (Throwable) {
                Log::warning('Agency upload admission is unavailable.');

                return ApiResponse::error('Upload capacity is temporarily unavailable. Please try again.', [], 503);
            }

            if (! $available) {
                return ApiResponse::error('Upload capacity is busy.', [], 429)
                    ->header('Retry-After', (string) max(1, (int) config('rikms.uploads.in_flight_retry_after')));
            }

            $permit->attach($request);

            return $next($request);
        } finally {
            $permit?->release();
        }
    }
}
