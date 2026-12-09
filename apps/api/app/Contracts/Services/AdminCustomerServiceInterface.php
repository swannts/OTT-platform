<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface AdminCustomerServiceInterface
{
    public function index(array $filters): LengthAwarePaginator;

    public function show(User $actor, int $customer): array;

    public function update(User $actor, int $customer, array $data): array;

    public function setStatus(User $actor, int $customer, string $status, string $reason): array;

    public function sendPasswordReset(User $actor, int $customer, string $reason): void;

    public function notes(int $customer): LengthAwarePaginator;

    public function addNote(User $actor, int $customer, string $note): ?object;
}
