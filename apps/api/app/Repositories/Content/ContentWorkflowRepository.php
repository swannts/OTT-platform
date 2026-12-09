<?php

namespace App\Repositories\Content;

use App\Contracts\Repositories\ContentWorkflowRepositoryInterface;
use App\Models\AdminContentReviewSubmission;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Modules\Entertainment\Models\Entertainment;
use Modules\Episode\Models\Episode;
use Modules\Video\Models\Video;

final class ContentWorkflowRepository implements ContentWorkflowRepositoryInterface
{
    public function searchPublished(string $contentType, string $search, int $limit = 20): EloquentCollection
    {
        $model = $this->contentModel($contentType);
        $columns = ['id', 'name', 'name_bn', 'release_date', 'poster_url'];
        if ($contentType !== 'episode') {
            $columns[] = 'type';
        }

        return $model::query()
            ->where('status', true)
            ->when($contentType === 'video', fn ($query) => $query->where('type', 'video'))
            ->where(function ($query) use ($search): void {
                $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('name_bn', 'like', '%'.$search.'%')
                    ->orWhere('id', $search);
            })
            ->orderBy('name')
            ->limit($limit)
            ->get($columns);
    }

    public function paginateSubmissions(string $contentType, string $status, int $perPage): LengthAwarePaginator
    {
        return AdminContentReviewSubmission::query()
            ->where('content_type', $contentType)
            ->where('status', $status)
            ->with(['submitter:id,first_name,last_name,email'])
            ->latest('submitted_at')
            ->paginate($perPage);
    }

    public function findContentMapByIds(string $contentType, array $ids): Collection
    {
        $model = $this->contentModel($contentType);

        return $model::query()->whereIn('id', $ids)->get()->keyBy(fn ($item) => (string) $item->getKey());
    }

    public function findContentOrFail(string $contentType, string $contentId, bool $lock = false): Model
    {
        $model = $this->contentModel($contentType);
        $query = $model::query();
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($contentId);
    }

    public function findLatestSubmissionForUpdate(string $contentType, string $contentId): ?AdminContentReviewSubmission
    {
        return AdminContentReviewSubmission::query()
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->lockForUpdate()
            ->latest('revision')
            ->first();
    }

    public function createSubmission(array $attributes): AdminContentReviewSubmission
    {
        return AdminContentReviewSubmission::query()->create($attributes);
    }

    public function findSubmissionOrFail(int $submissionId, bool $lock = false): AdminContentReviewSubmission
    {
        $query = AdminContentReviewSubmission::query();
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($submissionId);
    }

    /** @return class-string<Model> */
    private function contentModel(string $contentType): string
    {
        return match ($contentType) {
            'video' => Video::class,
            'episode' => Episode::class,
            'entertainment' => Entertainment::class,
            default => abort(404),
        };
    }
}
