<?php

namespace App\Contracts\Services;

interface AdminPermissionServiceInterface
{
    public function index(?string $search, ?string $module): array;
}
