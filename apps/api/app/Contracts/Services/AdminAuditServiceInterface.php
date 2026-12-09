<?php

namespace App\Contracts\Services;

use Symfony\Component\HttpFoundation\StreamedResponse;

interface AdminAuditServiceInterface
{
    public function index(array $filters): array;

    public function export(array $filters): StreamedResponse;
}
