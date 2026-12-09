<?php

namespace App\Repositories\Content;

use App\Contracts\Repositories\ContentLicensingRepositoryInterface;
use App\Models\ContentLicenseWindow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Video\Models\Video;

final class ContentLicensingRepository implements ContentLicensingRepositoryInterface
{
    /** @var array<string, class-string<Model>> */
    private const CONTENT_MODELS = [
        'entertainment' => Entertainment::class,
        'episode' => Episode::class,
        'video' => Video::class,
    ];

    public function findContentOrFail(string $contentType, string $contentId, bool $lock = false): Model
    {
        abort_if($contentId === '' || strlen($contentId) > 64, 404);
        $model = self::CONTENT_MODELS[$contentType] ?? null;
        abort_unless($model !== null, 404, 'This content type cannot have a licensing window.');

        $query = $model::query();
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($contentId);
    }

    public function findWindow(string $contentType, string $contentId, bool $lock = false): ?ContentLicenseWindow
    {
        $query = ContentLicenseWindow::query()
            ->where('content_type', $contentType)
            ->where('content_id', $contentId);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function getAllowedCountryCodes(string $contentType, string $contentId): array
    {
        return DB::table('content_license_territories')
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->orderBy('country_code')
            ->pluck('country_code')
            ->all();
    }

    public function replaceAllowedCountryCodes(string $contentType, string $contentId, array $countryCodes, int|string $actorId): void
    {
        DB::table('content_license_territories')
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->delete();

        if ($countryCodes !== []) {
            $now = now();
            DB::table('content_license_territories')->insert(array_map(
                static fn (string $countryCode): array => [
                    'content_type' => $contentType,
                    'content_id' => $contentId,
                    'country_code' => $countryCode,
                    'created_by' => $actorId,
                    'updated_by' => $actorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                $countryCodes
            ));
        }
    }
}
