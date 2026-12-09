<?php

namespace App\Contracts\Services;

interface AdminOperationsSummaryServiceInterface
{
    public function media(): array;

    public function subscriptions(): array;

    public function finance(): array;

    public function marketing(): array;

    public function analytics(): array;

    public function operations(): array;
}
