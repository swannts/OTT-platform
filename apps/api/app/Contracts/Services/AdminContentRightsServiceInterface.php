<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

interface AdminContentRightsServiceInterface
{
    /**
     * @param array<string, mixed> $filters
     */
    public function listContracts(array $filters): LengthAwarePaginator;

    /**
     * @param array<string, mixed> $data
     */
    public function createContract(User $actor, array $data): object;

    /**
     * @param array<string, mixed> $data
     */
    public function updateContract(User $actor, int $contractId, array $data): object;

    /**
     * @param array<string, mixed> $data
     */
    public function deactivateContract(User $actor, int $contractId, array $data): object;

    /**
     * @param array<string, mixed> $data
     */
    public function replaceContract(User $actor, int $contractId, array $data): object;

    public function uploadDocument(User $actor, int $contractId, UploadedFile $document): void;

    public function downloadDocument(User $actor, int $contractId): StreamedResponse;
}
