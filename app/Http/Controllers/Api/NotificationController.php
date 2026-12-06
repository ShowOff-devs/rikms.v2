<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use App\Models\Notification;
use App\Models\NotificationUserState;
use App\Support\ApiResponse;
use App\Support\Statuses;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationController extends Controller
{
    public function agencyRead(Request $request, Notification $notification): JsonResponse
    {
        if (! $this->canManageAgencyNotification($request, $notification)) {
            return ApiResponse::error('This notification is outside your agency scope.', [], 403);
        }

        return $this->markNotificationRead($request, $notification);
    }

    public function agencyUnread(Request $request, Notification $notification): JsonResponse
    {
        if (! $this->canManageAgencyNotification($request, $notification)) {
            return ApiResponse::error('This notification is outside your agency scope.', [], 403);
        }

        return $this->markNotificationUnread($request, $notification);
    }

    public function agencyReadAll(Request $request): JsonResponse
    {
        $updated = $this->markQueryRead($this->agencyNotificationQuery($request), $request);

        return ApiResponse::success('Agency notifications marked as read.', [
            'updated_count' => $updated,
            'unread_count' => $this->agencyNotificationQuery($request)
                ->unreadBy($request->user()->id)
                ->count(),
        ]);
    }

    public function adminRead(Request $request, Notification $notification): JsonResponse
    {
        if (! $this->canManageAdminNotification($request, $notification)) {
            return ApiResponse::error('This notification is outside your admin scope.', [], 403);
        }

        return $this->markNotificationRead($request, $notification);
    }

    public function adminReadAll(Request $request): JsonResponse
    {
        $updated = $this->markQueryRead($this->adminNotificationQuery($request), $request);

        return ApiResponse::success('Admin notifications marked as read.', [
            'updated_count' => $updated,
            'unread_count' => $this->adminNotificationQuery($request)
                ->unreadBy($request->user()->id)
                ->count(),
        ]);
    }

    private function markNotificationRead(Request $request, Notification $notification): JsonResponse
    {
        $readAt = now();
        NotificationUserState::query()->updateOrCreate(
            ['notification_id' => $notification->id, 'user_id' => $request->user()->id],
            ['read_at' => $readAt, 'hidden_at' => null],
        );
        if ((int) $notification->user_id === (int) $request->user()->id) {
            $notification->update(['read_at' => $readAt, 'status' => Statuses::NOTIFICATION_READ]);
        }

        return ApiResponse::success(
            'Notification marked as read.',
            [
                'notification' => (new NotificationResource($notification->refresh()->load(['userStates' => fn ($query) => $query->where('user_id', $request->user()->id)])))->resolve($request),
                'unread_count' => $this->unreadCountForRequest($request),
            ],
        );
    }

    private function markNotificationUnread(Request $request, Notification $notification): JsonResponse
    {
        NotificationUserState::query()->updateOrCreate(
            ['notification_id' => $notification->id, 'user_id' => $request->user()->id],
            ['read_at' => null, 'hidden_at' => null],
        );
        if ((int) $notification->user_id === (int) $request->user()->id) {
            $notification->update(['read_at' => null, 'status' => Statuses::NOTIFICATION_UNREAD]);
        }

        return ApiResponse::success(
            'Notification marked as unread.',
            [
                'notification' => (new NotificationResource($notification->refresh()->load(['userStates' => fn ($query) => $query->where('user_id', $request->user()->id)])))->resolve($request),
                'unread_count' => $this->unreadCountForRequest($request),
            ],
        );
    }

    private function canManageAgencyNotification(Request $request, Notification $notification): bool
    {
        return $this->agencyNotificationQuery($request)->whereKey($notification->id)->exists();
    }

    private function canManageAdminNotification(Request $request, Notification $notification): bool
    {
        return (int) $notification->user_id === (int) $request->user()->id
            || ($notification->user_id === null && $notification->agency_id === null);
    }

    private function agencyNotificationQuery(Request $request): Builder
    {
        return Notification::query()->forAgencyInbox($request->user());
    }

    private function adminNotificationQuery(Request $request): Builder
    {
        return Notification::query()
            ->where(function (Builder $query) use ($request): void {
                $query->where('user_id', $request->user()->id)
                    ->orWhere(function (Builder $query): void {
                        $query->whereNull('user_id')->whereNull('agency_id');
                    });
            })->visibleTo($request->user()->id);
    }

    private function unreadCountForRequest(Request $request): int
    {
        $query = $request->routeIs('api.agency.*')
            ? $this->agencyNotificationQuery($request)
            : $this->adminNotificationQuery($request);

        return $query
            ->unreadBy($request->user()->id)
            ->count();
    }

    private function markQueryRead(Builder $query, Request $request): int
    {
        $userId = $request->user()->id;
        $now = now();
        $updated = 0;

        $query->unreadBy($userId)->select('id')->chunkById(150, function ($notifications) use ($userId, $now, &$updated): void {
            $ids = $notifications->modelKeys();
            DB::transaction(function () use ($ids, $userId, $now): void {
                NotificationUserState::query()->upsert(
                    array_map(fn ($id) => ['notification_id' => $id, 'user_id' => $userId, 'read_at' => $now], $ids),
                    ['notification_id', 'user_id'],
                    ['read_at'],
                );
                Notification::query()->whereKey($ids)->where('user_id', $userId)->update([
                    'read_at' => $now,
                    'status' => Statuses::NOTIFICATION_READ,
                    'updated_at' => $now,
                ]);
            });
            $updated += count($ids);
        });

        return $updated;
    }
}
