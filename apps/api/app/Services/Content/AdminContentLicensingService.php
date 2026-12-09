<?php

namespace App\Services\Content;

use App\Contracts\Repositories\ContentLicensingRepositoryInterface;
use App\Contracts\Services\AdminContentLicensingServiceInterface;
use App\Models\ContentLicenseWindow;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AdminContentLicensingService implements AdminContentLicensingServiceInterface
{
    public function __construct(
        private readonly ContentLicensingRepositoryInterface $repository,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function getWindow(string $contentType, string $contentId): array
    {
        $this->repository->findContentOrFail($contentType, $contentId);

        return [
            'window' => $this->repository->findWindow($contentType, $contentId),
            'country_codes' => $this->repository->getAllowedCountryCodes($contentType, $contentId),
        ];
    }

    public function updateWindow(User $actor, string $contentType, string $contentId, array $data): array
    {
        $content = $this->repository->findContentOrFail($contentType, $contentId);
        $existing = $this->repository->findWindow($contentType, $contentId);

        $startInput = array_key_exists('starts_at', $data) ? $data['starts_at'] : $existing?->starts_at;
        $endInput = array_key_exists('ends_at', $data) ? $data['ends_at'] : $existing?->ends_at;
        $startsAt = $startInput ? Carbon::parse($startInput)->utc() : null;
        $endsAt = $endInput ? Carbon::parse($endInput)->utc() : null;
        $allowedCountryCodes = array_key_exists('allowed_country_codes', $data)
            ? array_values(array_unique($data['allowed_country_codes']))
            : null;

        if ($startsAt && $endsAt && $endsAt->lessThanOrEqualTo($startsAt)) {
            throw ValidationException::withMessages([
                'ends_at' => ['The licensing window end must be later than its start.'],
            ]);
        }

        $window = DB::transaction(function () use ($allowedCountryCodes, $actor, $content, $contentId, $contentType, $endsAt, $startsAt): ContentLicenseWindow {
            $this->repository->findContentOrFail($contentType, $contentId, true);
            $window = $this->repository->findWindow($contentType, $contentId, true);
            $before = $this->payload($window, $contentType, $contentId);

            if (! $startsAt && ! $endsAt) {
                if ($window) {
                    $window->delete();
                }
                $window = new ContentLicenseWindow([
                    'content_type' => $contentType,
                    'content_id' => $contentId,
                ]);
            } else {
                $window ??= new ContentLicenseWindow(['content_type' => $contentType, 'content_id' => $contentId]);
                $window->forceFill([
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'created_by' => $window->exists ? $window->created_by : $actor->getKey(),
                    'updated_by' => $actor->getKey(),
                ])->save();
            }

            if ($allowedCountryCodes !== null) {
                $this->repository->replaceAllowedCountryCodes($contentType, $contentId, $allowedCountryCodes, $actor->getKey());
            }

            $this->audit->record(
                $actor,
                'content.license_window.updated',
                get_class($content),
                $contentId,
                $before,
                $this->payload($window, $contentType, $contentId)
            );

            return $window;
        }, 3);

        return [
            'window' => $window,
            'country_codes' => $this->repository->getAllowedCountryCodes($contentType, $contentId),
        ];
    }

    private function payload(?ContentLicenseWindow $window, string $contentType, string $contentId): array
    {
        return [
            'starts_at' => $window?->starts_at?->utc()->toIso8601String(),
            'ends_at' => $window?->ends_at?->utc()->toIso8601String(),
            'allowed_country_codes' => $this->repository->getAllowedCountryCodes($contentType, $contentId),
        ];
    }
}
