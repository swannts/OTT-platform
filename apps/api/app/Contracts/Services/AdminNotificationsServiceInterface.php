<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;

interface AdminNotificationsServiceInterface
{
    public function counts(User $user): array;

    public function index(User $user, string $status, int $perPage): array;

    public function markRead(User $user, string $notificationId): DatabaseNotification;

    public function markAllRead(User $user): void;

    public function archive(User $user, string $notificationId): DatabaseNotification;

    public function restore(User $user, string $notificationId): DatabaseNotification;
}
