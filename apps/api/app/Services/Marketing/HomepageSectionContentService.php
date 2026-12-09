<?php

namespace App\Services\Marketing;

use App\Models\MobileSetting;
use App\Services\Dashboard\DashboardSectionService;
use Illuminate\Http\Request;
use Modules\Entertainment\Models\Entertainment;
use Modules\Entertainment\Transformers\MoviesResourceV3;
use Modules\Entertainment\Transformers\TvshowResourceV3;
use Modules\LiveTV\Models\LiveTvChannel;
use Modules\LiveTV\Transformers\LiveTvChannelResourceV3;

class HomepageSectionContentService
{
    public function __construct(private readonly DashboardSectionService $dashboardSections) {}

    /**
     * @param  array<int, array<string, mixed>>  $sections
     * @param  array<int, array<string, mixed>>  $latestMovies
     * @return array<int, array<string, mixed>>
     */
    public function hydrate(array $sections, array $latestMovies): array
    {
        return array_map(function (array $section) use ($latestMovies): array {
            $key = $section['key'];
            $section['items'] = ! ($section['enabled'] ?? true) ? [] : match ($key) {
                'latest-movies' => $latestMovies,
                'live-now' => $this->liveChannels($section['content_ids'] ?? null),
                'top-10' => $this->movies('top-10', 'top_10', $section['content_ids'] ?? null),
                'popular-tvshows' => $this->tvShows($section['content_ids'] ?? null),
                'popular-movies' => $this->movies('popular-movies', 'popular-movies', $section['content_ids'] ?? null),
                'pay-per-view' => $this->payPerView($section['content_ids'] ?? null),
                default => [],
            };
            $section['more_href'] = match ($key) {
                'popular-tvshows' => '/tv-shows',
                'live-now' => '/live-tv',
                default => '/movies',
            };
            $section['ranked'] = $key === 'top-10';

            return $section;
        }, $sections);
    }

    /** @return array<int, array<string, mixed>> */
    private function movies(string $settingSlug, string $contentType, ?array $configuredIds = null): array
    {
        $ids = $configuredIds ?? $this->selectedIds($settingSlug);
        if ($ids === []) {
            return [];
        }

        $items = $contentType === 'top_10'
            ? Entertainment::get_top_movie_v3($ids)
            : Entertainment::get_popular_movieV3($ids);
        $itemsById = $items->keyBy(fn ($item) => (string) $item->id);
        $orderedItems = collect($ids)->map(fn ($id) => $itemsById->get((string) $id))->filter()->values();

        return MoviesResourceV3::collection($orderedItems)->toArray(request());
    }

    /** @return array<int, array<string, mixed>> */
    private function tvShows(?array $configuredIds = null): array
    {
        if ($configuredIds === []) {
            return [];
        }

        $ids = $configuredIds ?? $this->selectedIds('popular-tvshows');
        $shows = $ids !== []
            ? Entertainment::get_popular_tvshowV3($ids)
            : Entertainment::query()
                ->with(['genresdata:id,name,name_bn', 'plan:id,level'])
                ->where('type', 'tvshow')
                ->where('status', 1)
                ->whereNull('deleted_at')
                ->when(request()->has('is_restricted'), fn ($query) => $query->where('is_restricted', request()->boolean('is_restricted')))
                ->when(! empty(getCurrentProfileSession('is_child_profile')), fn ($query) => $query->where('is_restricted', 0))
                ->orderByDesc('release_date')
                ->limit(20)
                ->get();
        if (is_array($configuredIds)) {
            $showsById = $shows->keyBy(fn ($show) => (string) $show->id);
            $shows = collect($configuredIds)->map(fn ($id) => $showsById->get((string) $id))->filter()->values();
        }

        return TvshowResourceV3::collection($shows)->toArray(request());
    }

    /** @return array<int, array<string, mixed>> */
    private function liveChannels(?array $configuredIds = null): array
    {
        if ($configuredIds === []) return [];

        $channels = LiveTvChannel::query()
            ->with(['TvCategory', 'plan', 'TvChannelStreamContentMappings'])
            ->where('status', 1)
            ->orderByDesc('updated_at')
            ->when($configuredIds !== null, fn ($query) => $query->whereIn('id', $configuredIds))
            ->when($configuredIds === null, fn ($query) => $query->limit(6))
            ->get();

        if ($configuredIds !== null) {
            $byId = $channels->keyBy(fn ($channel) => (string) $channel->getKey());
            $channels = collect($configuredIds)->map(fn ($id) => $byId->get((string) $id))->filter()->values();
        }

        return LiveTvChannelResourceV3::collection($channels)->toArray(request());
    }

    /** @return array<int, array<string, mixed>> */
    private function payPerView(?array $configuredIds = null): array
    {
        if ($configuredIds === []) return [];

        return $this->dashboardSections->getPayPerViewUnlockedContent(
            request(),
            $configuredIds === null ? 8 : null,
            $configuredIds
        );
    }

    /** @return array<int, string> */
    private function selectedIds(string $slug): array
    {
        $setting = MobileSetting::query()->where('slug', $slug)->first(['value', 'type']);
        if (! $setting || filled($setting->type)) {
            return [];
        }

        $ids = json_decode((string) $setting->value, true);
        if (! is_array($ids)) {
            return [];
        }

        return array_values(array_slice(array_filter($ids, fn ($id) => is_string($id) || is_int($id)), 0, 100));
    }
}
