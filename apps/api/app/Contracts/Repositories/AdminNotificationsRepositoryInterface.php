<?php

namespace App\Contracts\Repositories;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Notifications\DatabaseNotification;

interface AdminNotificationsRepositoryInterface
{
    public function countsForUser(User $user): array;

    public function paginateForUser(User $user, string $status, int $perPage): LengthAwarePaginator;

    public function findOwnNotificationOrFail(User $user, string $id): DatabaseNotification;

    public function saveNotification(DatabaseNotification $notification): DatabaseNotification;

    public function markAllUnreadRead(User $user): void;
}
