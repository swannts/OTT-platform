<?php

namespace App\Repositories\Notifications;

use App\Contracts\Repositories\AdminNotificationsRepositoryInterface;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Notifications\DatabaseNotification;

class AdminNotificationsRepository implements AdminNotificationsRepositoryInterface
{
    public function countsForUser(User $user): array
    {
        $notifications = $user->notifications();

        return [
            'all' => (clone $notifications)->whereNull('archived_at')->count(),
            'unread' => (clone $notifications)->whereNull('archived_at')->whereNull('read_at')->count(),
            'archived' => (clone $notifications)->whereNotNull('archived_at')->count(),
        ];
    }

    public function paginateForUser(User $user, string $status, int $perPage): LengthAwarePaginator
    {
        $query = $user->notifications()->latest('created_at');
        if ($status === 'archived') {
            $query->whereNotNull('archived_at');
        } else {
            $query->whereNull('archived_at');
            if ($status === 'unread') {
                $query->whereNull('read_at');
            }
        }

        return $query->paginate($perPage);
    }

    public function findOwnNotificationOrFail(User $user, string $id): DatabaseNotification
    {
        return $user->notifications()->whereKey($id)->firstOrFail();
    }

    public function saveNotification(DatabaseNotification $notification): DatabaseNotification
    {
        $notification->save();

        return $notification->refresh();
    }

    public function markAllUnreadRead(User $user): void
    {
        $user->unreadNotifications()->whereNull('archived_at')->update(['read_at' => now()]);
    }
}
