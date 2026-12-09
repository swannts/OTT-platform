<?php

namespace App\Services\Notifications;

use App\Contracts\Repositories\AdminNotificationsRepositoryInterface;
use App\Contracts\Services\AdminNotificationsServiceInterface;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;

class AdminNotificationsService implements AdminNotificationsServiceInterface
{
    public function __construct(
        private readonly AdminNotificationsRepositoryInterface $repository,
    ) {
    }

    public function counts(User $user): array
    {
        return $this->repository->countsForUser($user);
    }

    public function index(User $user, string $status, int $perPage): array
    {
        $page = $this->repository->paginateForUser($user, $status, $perPage);

        return [
            'page' => $page,
            'counts' => $this->repository->countsForUser($user),
        ];
    }

    public function markRead(User $user, string $notificationId): DatabaseNotification
    {
        $record = $this->repository->findOwnNotificationOrFail($user, $notificationId);
        $record->forceFill(['read_at' => $record->read_at ?? now()]);

        return $this->repository->saveNotification($record);
    }

    public function markAllRead(User $user): void
    {
        $this->repository->markAllUnreadRead($user);
    }

    public function archive(User $user, string $notificationId): DatabaseNotification
    {
        $record = $this->repository->findOwnNotificationOrFail($user, $notificationId);
        $record->forceFill([
            'read_at' => $record->read_at ?? now(),
            'archived_at' => $record->archived_at ?? now(),
        ]);

        return $this->repository->saveNotification($record);
    }

    public function restore(User $user, string $notificationId): DatabaseNotification
    {
        $record = $this->repository->findOwnNotificationOrFail($user, $notificationId);
        $record->forceFill(['archived_at' => null]);

        return $this->repository->saveNotification($record);
    }
}
