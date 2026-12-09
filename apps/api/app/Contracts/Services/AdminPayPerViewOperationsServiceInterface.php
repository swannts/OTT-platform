<?php

namespace App\Contracts\Services;

interface AdminPayPerViewOperationsServiceInterface
{
    public function listOffers(array $filters): array;
}
