<?php

namespace App\Services\Content;

use App\Contracts\Repositories\ContentRightsRepositoryInterface;
use App\Contracts\Services\AdminContentRightsServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AdminContentRightsService implements AdminContentRightsServiceInterface
{
    public function __construct(
        private readonly ContentRightsRepositoryInterface $contracts,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function listContracts(array $filters): LengthAwarePaginator
    {
        return $this->contracts->paginateContracts($filters);
    }

    public function createContract(User $actor, array $data): object
    {
        $normalized = $this->normalizeContractData($data);
        $id = DB::transaction(function () use ($normalized, $actor): int {
            $this->contracts->ensureContentExists($normalized['content_type'], $normalized['content_id'], true);
            $this->assertNoTerritoryConflict($normalized);

            return $this->contracts->insertGetId($normalized + [
                'status' => 'active',
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }, 3);

        $contract = $this->contracts->findById($id);
        $this->audit->record($actor, 'content.rights_contract.created', 'content_rights_contract', $id, null, $this->contractPayload($contract));

        return $contract;
    }

    public function updateContract(User $actor, int $contractId, array $data): object
    {
        $before = $this->contracts->findById($contractId);
        abort_if(! $before, 404);
        $normalized = $this->normalizeContractData($data);

        DB::transaction(function () use ($before, $contractId, $normalized, $actor): void {
            $this->contracts->ensureContentExists($normalized['content_type'], $normalized['content_id'], true);
            $this->assertNoTerritoryConflict(array_merge((array) $before, $normalized), $contractId);
            $this->contracts->updateById($contractId, $normalized + [
                'updated_by' => $actor->getKey(),
                'updated_at' => now(),
            ]);
        }, 3);

        $after = $this->contracts->findById($contractId);
        $this->audit->record($actor, 'content.rights_contract.updated', 'content_rights_contract', $contractId, $this->contractPayload($before), $this->contractPayload($after));

        return $after;
    }

    public function deactivateContract(User $actor, int $contractId, array $data): object
    {
        $targetStatus = $data['status'] ?? 'inactive';

        [$before, $after] = DB::transaction(function () use ($contractId, $targetStatus, $actor): array {
            $before = $this->contracts->findByIdForUpdate($contractId);
            abort_if(! $before, 404);
            abort_unless($before->status === 'active', 409, 'Only active contracts can be deactivated.');
            $this->contracts->updateById($contractId, [
                'status' => $targetStatus,
                'updated_by' => $actor->getKey(),
                'updated_at' => now(),
            ]);

            return [$before, $this->contracts->findById($contractId)];
        }, 3);

        $this->audit->record(
            $actor,
            'content.rights_contract.deactivated',
            'content_rights_contract',
            $contractId,
            $this->contractPayload($before),
            $this->contractPayload($after) + ['reason' => $data['reason'] ?? null]
        );

        return $after;
    }

    public function replaceContract(User $actor, int $contractId, array $data): object
    {
        $normalized = $this->normalizeContractData($data);

        [$before, $newId] = DB::transaction(function () use ($contractId, $normalized, $actor): array {
            $before = $this->contracts->findByIdForUpdate($contractId);
            abort_if(! $before, 404);
            $this->contracts->ensureContentExists($normalized['content_type'], $normalized['content_id'], true);
            $this->assertNoTerritoryConflict($normalized, $contractId);

            if ($before->status === 'active') {
                $this->contracts->updateById($contractId, [
                    'status' => 'inactive',
                    'updated_by' => $actor->getKey(),
                    'updated_at' => now(),
                ]);
            }

            $newId = $this->contracts->insertGetId($normalized + [
                'status' => 'active',
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [$before, $newId];
        }, 3);

        $after = $this->contracts->findById($newId);
        $this->audit->record(
            $actor,
            'content.rights_contract.replaced',
            'content_rights_contract',
            $newId,
            $this->contractPayload($before),
            $this->contractPayload($after) + ['replaced_contract_id' => $contractId]
        );

        return $after;
    }

    public function uploadDocument(User $actor, int $contractId, UploadedFile $document): void
    {
        $record = $this->contracts->findById($contractId);
        abort_if(! $record, 404);

        $path = $document->store('content-rights-contracts', 'private');
        $oldPath = $record->document_path;
        $this->contracts->updateById($contractId, [
            'document_path' => $path,
            'updated_by' => $actor->getKey(),
            'updated_at' => now(),
        ]);

        if ($oldPath) {
            Storage::disk('private')->delete($oldPath);
        }

        $this->audit->record($actor, 'content.rights_contract.document_uploaded', 'content_rights_contract', $contractId, ['document_attached' => (bool) $oldPath], ['document_attached' => true]);
    }

    public function downloadDocument(User $actor, int $contractId): StreamedResponse
    {
        $record = $this->contracts->findById($contractId);
        abort_if(! $record || ! $record->document_path || ! Storage::disk('private')->exists($record->document_path), 404);

        $this->audit->record($actor, 'content.rights_contract.document_viewed', 'content_rights_contract', $contractId, null, ['document_downloaded' => true]);

        return Storage::disk('private')->download(
            $record->document_path,
            'rights-contract-'.$contractId.'.'.pathinfo($record->document_path, PATHINFO_EXTENSION)
        );
    }

    private function normalizeContractData(array $data): array
    {
        $data['territory_codes'] = json_encode(array_values($data['territory_codes']), JSON_THROW_ON_ERROR);
        $data['rights_start_date'] ??= null;
        $data['rights_end_date'] ??= null;
        $data['notes'] ??= null;

        return $data;
    }

    private function assertNoTerritoryConflict(array $data, ?int $except = null): void
    {
        $candidateTerritories = json_decode($data['territory_codes'], true) ?: [];
        $candidates = $this->contracts->findOverlappingActiveCandidates(
            $data['content_type'],
            $data['content_id'],
            $data['rights_start_date'] ?? null,
            $data['rights_end_date'] ?? null,
            $except
        );

        foreach ($candidates as $candidate) {
            $existing = json_decode((string) $candidate->territory_codes, true) ?: [];
            $overlap = array_values(array_intersect($candidateTerritories, $existing));
            if ($overlap !== []) {
                throw ValidationException::withMessages([
                    'territory_codes' => ['Rights overlap with active contract '.$candidate->contract_reference.' in '.implode(', ', $overlap).'. Resolve the conflicting dates or territories first.'],
                ]);
            }
        }
    }

    private function contractPayload(object $contract): array
    {
        $territories = json_decode((string) $contract->territory_codes, true);

        return [
            'id' => (int) $contract->id,
            'content_type' => $contract->content_type,
            'content_id' => $contract->content_id,
            'licensor' => $contract->licensor,
            'contract_reference' => $contract->contract_reference,
            'rights_start_date' => $contract->rights_start_date,
            'rights_end_date' => $contract->rights_end_date,
            'territory_codes' => is_array($territories) ? $territories : [],
            'document_attached' => (bool) $contract->document_path,
            'status' => $contract->status,
            'notes' => $contract->notes,
            'created_at' => $contract->created_at,
        ];
    }
}
