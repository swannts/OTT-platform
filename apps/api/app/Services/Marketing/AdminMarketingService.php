<?php

namespace App\Services\Marketing;

use App\Contracts\Repositories\MarketingRepositoryInterface;
use App\Contracts\Services\AdminMarketingServiceInterface;
use App\Models\MarketingCampaign;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Banner\Models\Banner;

class AdminMarketingService implements AdminMarketingServiceInterface
{
    public const HOMEPAGE_SECTIONS = ['latest-movies', 'live-now', 'top-10', 'popular-tvshows', 'popular-movies', 'pay-per-view'];

    public const CURATED_SECTION_TYPES = [
        'latest-movies' => 'movie',
        'top-10' => 'movie',
        'popular-tvshows' => 'tvshow',
        'popular-movies' => 'movie',
        'live-now' => 'live_tv',
        'pay-per-view' => 'pay_per_view',
    ];

    private const HOMEPAGE_SECTION_TITLES = [
        'latest-movies' => ['Trending Now', 'এখন ট্রেন্ডিং'],
        'live-now' => ['Live Now', 'সরাসরি সম্প্রচার'],
        'top-10' => ['Top 10 Today', 'আজকের শীর্ষ ১০'],
        'popular-tvshows' => ['Popular TV Shows & Series', 'জনপ্রিয় টিভি শো ও সিরিজ'],
        'popular-movies' => ['Popular Movies', 'জনপ্রিয় সিনেমা'],
        'pay-per-view' => ['Pay-Per-View Exclusives', 'পে-পার-ভিউ এক্সক্লুসিভ'],
    ];

    public function __construct(
        private readonly MarketingRepositoryInterface $repository,
        private readonly HomepagePayPerViewCatalogService $payPerViewCatalog,
        private readonly HomepageSectionContentService $sectionContentService,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function homepageConfig(): array
    {
        $config = $this->readHomepageConfig();
        $stored = $this->repository->findHomepageConfigRow(['draft_config']);
        $draft = is_string($stored?->draft_config) && $stored->draft_config !== ''
            ? $this->normalizeHomepageConfig(json_decode($stored->draft_config, true))
            : null;

        return $config + [
            'latest_movies' => $this->resolveHomepageMovies($config),
            'selected_items' => $this->resolveHomepageSelections($config),
            'draft_config' => $draft,
            'draft_latest_movies' => $draft ? $this->resolveHomepageMovies($draft) : [],
            'draft_selected_items' => $draft ? $this->resolveHomepageSelections($draft) : [],
        ];
    }

    public function homepageCatalog(array $filters): LengthAwarePaginator
    {
        $contentType = $filters['content_type'] ?? 'movie';
        $search = $filters['search'] ?? null;
        $pageNumber = (int) ($filters['page'] ?? 1);

        if ($contentType === 'pay_per_view') {
            $page = $this->payPerViewCatalog->query($search)
                ->paginate(20, ['id', 'name', 'name_bn', 'poster_image', 'type'], 'page', $pageNumber);
            $page->getCollection()->transform(fn ($item) => (array) [
                'id' => (string) $item->id,
                'name' => $item->name,
                'name_bn' => $item->name_bn,
                'poster_image' => $item->poster_image,
                'type' => $item->type,
            ]);

            return $page;
        }

        $page = $contentType === 'live_tv'
            ? $this->repository->paginateHomepageLiveTvCatalog($search, $pageNumber, 20)
            : $this->repository->paginateHomepageEntertainmentCatalog($contentType, $search, $pageNumber, 20);

        $page->getCollection()->transform(fn ($movie) => [
            'id' => (string) $movie->id,
            'name' => $movie->name,
            'name_bn' => $movie->name_bn,
            'poster_image' => $movie->poster_url ?: $movie->thumbnail_url ?: $movie->poster_tv_url,
            'release_date' => $movie->release_date ?? null,
        ]);

        return $page;
    }

    public function updateHomepageConfig(User $actor, array $data): array
    {
        $this->assertHomepageSelectionsValid($data);

        $before = DB::transaction(function () use ($data, $actor): array {
            $this->repository->lockHomepageConfigRow();
            $before = $this->readHomepageConfig();
            $this->repository->insertHomepageRevision([
                'public_id' => (string) Str::uuid7(),
                'config' => json_encode($before, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'created_by' => $actor->id,
                'change_type' => 'published',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->repository->updateOrInsertHomepageConfig([
                'config' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'draft_config' => null,
                'preview_token' => null,
                'updated_by' => $actor->id,
                'updated_at' => now(),
            ]);

            return $before;
        }, 3);

        $this->audit->record($actor, 'marketing.homepage.updated', 'homepage', 1, $before, $data);

        return $data;
    }

    public function saveHomepageDraft(User $actor, array $data): array
    {
        $this->assertHomepageSelectionsValid($data);

        $previewToken = DB::transaction(function () use ($data, $actor): string {
            $row = $this->repository->lockHomepageConfigRow();
            $token = is_string($row?->preview_token) && $row->preview_token !== ''
                ? $row->preview_token
                : Str::random(40);

            $this->repository->updateOrInsertHomepageConfig([
                'draft_config' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'preview_token' => $token,
                'updated_by' => $actor->id,
                'updated_at' => now(),
            ]);

            return $token;
        });

        $this->audit->record($actor, 'marketing.homepage.draft_saved', 'homepage', 1, null, $data);

        return [
            'draft_config' => $data,
            'preview_token' => $previewToken,
        ];
    }

    public function previewHomepage(?User $actor, string $previewToken, ?array $validatedPayload): array
    {
        $row = $this->repository->findHomepageConfigRow(['draft_config', 'preview_token', 'config']);
        abort_if(! $row, 404);

        $isAuthorizedAdmin = $actor !== null && ExplicitPermission::allows($actor, Permissions::MARKETING_BANNERS_MANAGE);
        $tokenValid = $previewToken !== '' && is_string($row->preview_token) && hash_equals($row->preview_token, $previewToken);
        abort_unless($isAuthorizedAdmin || $tokenValid, 403, 'Invalid homepage preview token.');

        if ($isAuthorizedAdmin) {
            $config = $validatedPayload ?? [];
            $this->assertHomepageSelectionsValid($config);
        } else {
            $config = $this->normalizeHomepageConfig(
                is_string($row->draft_config) && $row->draft_config !== ''
                    ? json_decode($row->draft_config, true)
                    : json_decode((string) $row->config, true)
            );
        }

        $latestMovies = $this->resolveHomepageMovies($config);
        $config['sections'] = $this->sectionContentService->hydrate($config['sections'], $latestMovies);

        return $config + ['latest_movies' => $latestMovies, 'preview' => true];
    }

    public function scheduleHomepage(User $actor, string $scheduledAtInput, array $configData): array
    {
        $this->assertHomepageSelectionsValid($configData);
        $scheduledAt = Carbon::parse($scheduledAtInput)->utc();

        DB::transaction(function () use ($configData, $scheduledAt, $actor): void {
            $this->repository->lockHomepageConfigRow();
            $this->repository->updateOrInsertHomepageConfig([
                'scheduled_config' => json_encode($configData, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'scheduled_at' => $scheduledAt,
                'updated_by' => $actor->id,
                'updated_at' => now(),
            ]);
        });

        $this->audit->record($actor, 'marketing.homepage.scheduled', 'homepage', 1, null, [
            'scheduled_at' => $scheduledAt->toIso8601String(),
            'config' => $configData,
        ]);

        return [
            'scheduled_config' => $configData,
            'scheduled_at' => $scheduledAt->toIso8601String(),
        ];
    }

    public function homepageRevisions(): LengthAwarePaginator
    {
        $revisions = $this->repository->paginateHomepageRevisions(20);
        $revisions->getCollection()->transform(function (object $revision): array {
            return [
                'id' => $revision->public_id,
                'change_type' => $revision->change_type,
                'created_at' => $revision->created_at,
                'first_name' => $revision->first_name,
                'last_name' => $revision->last_name,
            ];
        });

        return $revisions;
    }

    public function rollbackHomepageRevision(User $actor, string $revision): array
    {
        $target = $this->repository->findHomepageRevisionByPublicId($revision);
        abort_if(! $target, 404);
        $config = json_decode((string) $target->config, true);
        abort_unless(
            is_array($config) && is_array($config['sections'] ?? null) && is_array($config['premium_card'] ?? null),
            409,
            'This saved layout revision is invalid.'
        );

        $current = DB::transaction(function () use ($config, $actor, $revision): array {
            $this->repository->lockHomepageConfigRow();
            $current = $this->readHomepageConfig();
            $this->repository->insertHomepageRevision([
                'public_id' => (string) Str::uuid7(),
                'config' => json_encode($current, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'created_by' => $actor->id,
                'change_type' => 'before_rollback',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->repository->updateOrInsertHomepageConfig([
                'config' => json_encode($config, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'draft_config' => null,
                'preview_token' => null,
                'updated_by' => $actor->id,
                'updated_at' => now(),
            ]);
            $this->audit->record(
                $actor,
                'marketing.homepage.rolled_back',
                'homepage',
                1,
                ['revision_id' => $revision, 'config' => $current],
                ['revision_id' => $revision, 'config' => $config]
            );

            return $current;
        });

        return ['data' => $config, 'previous' => $current];
    }

    public function publicHomepageConfig(): array
    {
        $config = $this->readHomepageConfig();
        $locale = in_array(app()->getLocale(), ['en', 'bn'], true) ? app()->getLocale() : 'en';
        $config['sections'] = array_values(array_filter($config['sections'], static function (array $section) use ($locale): bool {
            $targets = $section['target_languages'] ?? [];

            return $targets === [] || in_array($locale, $targets, true);
        }));
        $latestSectionVisible = collect($config['sections'])->contains(fn (array $section): bool => $section['key'] === 'latest-movies' && $section['enabled']);
        $latestMovies = $latestSectionVisible ? $this->resolveHomepageMovies($config) : [];
        $config['sections'] = $this->sectionContentService->hydrate($config['sections'], $latestMovies);

        return $config + ['latest_movies' => $latestMovies];
    }

    public function overview(): array
    {
        return [
            'campaigns' => $this->repository->countCampaigns(),
            'scheduled' => $this->repository->countCampaigns('scheduled'),
            'active' => $this->repository->countCampaigns('published'),
            'expired' => $this->repository->countCampaigns('expired'),
            'banners' => $this->repository->countBanners(),
            'email_consents' => $this->repository->countConsentsByChannel('email'),
            'push_consents' => $this->repository->countConsentsByChannel('push'),
        ];
    }

    public function campaigns(?string $status, int $perPage): LengthAwarePaginator
    {
        return $this->repository->paginateCampaigns($status, min(max($perPage, 1), 100));
    }

    public function createCampaign(User $actor, array $data): MarketingCampaign
    {
        $this->assertCampaignPayloadRules($actor, $data);

        return DB::transaction(function () use ($actor, $data): MarketingCampaign {
            $data['slug'] = $data['slug'] ?? (Str::slug($data['name']).'-'.Str::lower(Str::random(6)));
            $campaign = $this->repository->createCampaign($data + ['created_by' => $actor->id, 'status' => 'draft']);
            $this->audit->record($actor, 'marketing.campaign.created', MarketingCampaign::class, $campaign->id, null, [
                'kind' => $campaign->kind,
                'channel' => $campaign->channel,
            ]);

            return $campaign;
        });
    }

    public function updateCampaign(User $actor, MarketingCampaign $campaign, array $data): MarketingCampaign
    {
        abort_unless(in_array($campaign->status, ['draft', 'rejected'], true), 409, 'Only draft or rejected campaigns can be edited.');
        $this->assertCampaignPayloadRules($actor, $data);
        $before = $campaign->only(['name', 'kind', 'channel', 'status']);
        $updated = $this->repository->updateCampaign($campaign, $data);
        $this->audit->record($actor, 'marketing.campaign.updated', MarketingCampaign::class, $campaign->id, $before, $updated->only(['name', 'kind', 'channel', 'status']));

        return $updated;
    }

    public function submitForApproval(User $actor, MarketingCampaign $campaign): MarketingCampaign
    {
        abort_unless(in_array($campaign->status, ['draft', 'rejected'], true), 409);
        $campaign->forceFill(['status' => 'pending_approval']);
        $this->repository->saveCampaign($campaign);
        $this->audit->record($actor, 'marketing.campaign.submitted', MarketingCampaign::class, $campaign->id, null, ['status' => 'pending_approval']);

        return $campaign;
    }

    public function approveCampaign(User $actor, MarketingCampaign $campaign): MarketingCampaign
    {
        abort_unless($campaign->status === 'pending_approval', 409);
        abort_if((int) $campaign->created_by === (int) $actor->id, 403, 'Campaigns require an independent approver.');
        $this->assertCampaignEligible($campaign);
        $campaign->forceFill(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()]);
        $this->repository->saveCampaign($campaign);
        $this->audit->record($actor, 'marketing.campaign.approved', MarketingCampaign::class, $campaign->id, ['status' => 'pending_approval'], ['status' => 'approved']);

        return $campaign;
    }

    public function rejectCampaign(User $actor, MarketingCampaign $campaign, string $reviewNote): MarketingCampaign
    {
        abort_unless($campaign->status === 'pending_approval', 409);
        abort_if((int) $campaign->created_by === (int) $actor->id, 403, 'Campaigns require an independent reviewer.');
        $campaign->forceFill(['status' => 'rejected']);
        $this->repository->saveCampaign($campaign);
        $this->audit->record($actor, 'marketing.campaign.rejected', MarketingCampaign::class, $campaign->id, ['status' => 'pending_approval'], ['status' => 'rejected', 'review_note' => $reviewNote]);

        return $campaign;
    }

    public function scheduleCampaign(User $actor, MarketingCampaign $campaign, array $data): MarketingCampaign
    {
        abort_unless($campaign->status === 'approved', 409, 'Campaign approval is required before scheduling.');
        $this->assertCampaignEligible($campaign);
        $campaign->forceFill([
            'status' => 'scheduled',
            'scheduled_at' => $data['scheduled_at'],
            'expires_at' => $data['expires_at'] ?? null,
        ]);
        $this->repository->saveCampaign($campaign);
        $this->audit->record($actor, 'marketing.campaign.scheduled', MarketingCampaign::class, $campaign->id, null, [
            'scheduled_at' => $campaign->scheduled_at,
            'expires_at' => $campaign->expires_at,
        ]);

        return $campaign;
    }

    public function pauseCampaign(User $actor, MarketingCampaign $campaign): MarketingCampaign
    {
        abort_unless(in_array($campaign->status, ['scheduled', 'published'], true), 409);
        $previous = $campaign->status;
        $campaign->forceFill(['status' => 'paused', 'deactivated_at' => now()]);
        $this->repository->saveCampaign($campaign);
        $this->audit->record($actor, 'marketing.campaign.deactivated', MarketingCampaign::class, $campaign->id, ['status' => $previous], ['status' => 'paused']);

        return $campaign;
    }

    public function analytics(MarketingCampaign $campaign): array
    {
        return [
            'campaign' => $campaign->only(['id', 'name', 'status', 'published_at', 'expires_at']),
            'performance' => $this->repository->getCampaignAnalytics($campaign),
        ];
    }

    public function publicLanding(string $slug): array
    {
        $campaign = $this->repository->findPublishedLandingCampaignOrFail($slug);
        $coupon = null;
        if ($campaign->coupon_id) {
            $candidate = $this->repository->findEligibleCoupon((int) $campaign->coupon_id);
            if ($candidate) {
                $coupon = [
                    'code' => $candidate->code,
                    'discount_type' => $candidate->discount_type,
                    'discount' => $candidate->discount,
                ];
            }
            abort_unless($coupon, 404, 'This promotion is no longer eligible.');
        }

        return [
            'name' => $campaign->name,
            'headline' => $campaign->landing_page['headline'] ?? $campaign->name,
            'description' => $campaign->landing_page['description'] ?? $campaign->body,
            'hero_image' => $campaign->landing_page['hero_image'] ?? null,
            'call_to_action' => $campaign->call_to_action,
            'destination_url' => $campaign->destination_url,
            'featured_content' => $campaign->featured_content ?? [],
            'coupon' => $coupon,
            'expires_at' => $campaign->expires_at,
        ];
    }

    public function publicFeaturedCollections(): Collection
    {
        return $this->repository->getPublishedFeaturedCollections(20);
    }

    public function segments(): array
    {
        $segments = [];
        foreach (['all_consented' => ['email', 'push'], 'email_consented' => ['email'], 'push_consented' => ['push']] as $name => $channels) {
            foreach ($channels as $channel) {
                $segments[$name][$channel] = $this->repository->countConsentsByChannel($channel);
            }
        }
        $segments['subscribers'] = $this->repository->countConsentedSegmentUsers('all_consented', 'email', 1);
        $segments['registered'] = $this->repository->countConsentedSegmentUsers('all_consented', 'email', 0);

        return $segments;
    }

    public function banners(int $perPage): LengthAwarePaginator
    {
        return $this->repository->paginateBanners(min(max($perPage, 1), 100));
    }

    public function bannerContentTypes(): array
    {
        $contentTypes = [['value' => '', 'label' => 'Promotional / custom']];
        foreach ([
            'movie' => ['table' => 'entertainments', 'label' => 'Movies', 'where' => ['type' => 'movie']],
            'tvshow' => ['table' => 'entertainments', 'label' => 'TV shows', 'where' => ['type' => 'tvshow']],
            'livetv' => ['table' => 'live_tv_channel', 'label' => 'Live TV', 'where' => []],
            'video' => ['table' => 'videos', 'label' => 'Videos', 'where' => []],
        ] as $value => $definition) {
            if ($this->repository->hasActiveContent($definition['table'], $definition['where'])) {
                $contentTypes[] = ['value' => $value, 'label' => $definition['label']];
            }
        }

        return ['content_types' => $contentTypes];
    }

    public function uploadBannerArtwork(UploadedFile $image): array
    {
        $path = $image->storePublicly('marketing/banners', 'public');
        abort_if(! $path, 500, 'The banner artwork could not be stored.');

        return ['url' => Storage::disk('public')->url($path)];
    }

    public function saveBanner(User $actor, ?Banner $banner, array $data): array
    {
        $banner ??= new Banner();
        $isNew = ! $banner->exists;
        $before = $banner->only(['title', 'banner_for', 'type', 'type_id', 'type_name', 'type_name_bn', 'status', 'starts_at', 'ends_at']);
        $banner->fill($data + ['created_by' => $actor->id]);
        $this->repository->saveBanner($banner);
        clearRelatedCache(['banner_list'], 'banner');
        $this->audit->record(
            $actor,
            $isNew ? 'marketing.banner.created' : 'marketing.banner.updated',
            Banner::class,
            $banner->id,
            $isNew ? null : $before,
            $banner->only(['title', 'banner_for', 'type', 'type_id', 'type_name', 'type_name_bn', 'status', 'starts_at', 'ends_at'])
        );

        return ['banner' => $banner, 'created' => $banner->wasRecentlyCreated];
    }

    public function deleteBanner(User $actor, Banner $banner): array
    {
        $before = $banner->only(['title', 'banner_for', 'type', 'type_id', 'type_name', 'type_name_bn', 'status', 'starts_at', 'ends_at']);
        $this->repository->deleteBanner($banner);
        clearRelatedCache(['banner_list'], 'banner');
        $this->audit->record($actor, 'marketing.banner.deleted', Banner::class, $banner->id, $before, ['deleted' => true]);

        return ['deleted' => true, 'id' => $banner->id];
    }

    private function assertHomepageSelectionsValid(array $data): void
    {
        abort_unless(
            count(array_unique(array_column($data['sections'] ?? [], 'key'))) === count(self::HOMEPAGE_SECTIONS),
            422,
            'Homepage sections must contain every supported section exactly once.'
        );

        foreach ($data['sections'] as $index => $section) {
            $ids = $section['content_ids'] ?? null;
            if (! is_array($ids)) {
                continue;
            }

            $contentType = self::CURATED_SECTION_TYPES[$section['key']] ?? null;
            if ($ids !== [] && $contentType === null) {
                throw ValidationException::withMessages([
                    "sections.{$index}.content_ids" => ['This homepage row does not support manually selected catalog titles.'],
                ]);
            }
            if ($ids === []) {
                continue;
            }

            if ($section['key'] === 'pay-per-view') {
                $foundIds = array_column($this->payPerViewCatalog->findActiveItems($ids), 'id');
                $requestedIds = array_map('strval', $ids);
                sort($foundIds, SORT_STRING);
                sort($requestedIds, SORT_STRING);
                if ($foundIds !== $requestedIds) {
                    throw ValidationException::withMessages([
                        "sections.{$index}.content_ids" => ['Choose only active Pay-Per-View content.'],
                    ]);
                }

                continue;
            }

            $count = $contentType === 'live_tv'
                ? $this->repository->countActiveLiveTvChannelsByIds($ids)
                : $this->repository->countReleasedEntertainmentsByIds($contentType, $ids);

            if ($count !== count($ids)) {
                throw ValidationException::withMessages([
                    "sections.{$index}.content_ids" => ['Choose only released, active catalog titles of the correct type.'],
                ]);
            }
        }
    }

    private function readHomepageConfig(): array
    {
        $row = $this->repository->findHomepageConfigRow(['config']);
        $value = $row?->config ?? null;
        $config = is_string($value) ? json_decode($value, true) : null;

        return $this->normalizeHomepageConfig($config);
    }

    private function normalizeHomepageConfig(mixed $config): array
    {
        $defaults = [
            'sections' => array_map(fn (string $key): array => [
                'key' => $key,
                'enabled' => true,
                'title' => self::HOMEPAGE_SECTION_TITLES[$key][0],
                'title_bn' => self::HOMEPAGE_SECTION_TITLES[$key][1],
                'target_languages' => [],
                'content_ids' => null,
            ], self::HOMEPAGE_SECTIONS),
            'premium_card' => [
                'enabled' => true,
                'title' => 'Go Premium',
                'description' => 'Unlock exclusive content, ad-free experience and more.',
                'image_url' => '',
                'cta' => 'Upgrade Now',
                'url' => '/pricing',
            ],
        ];
        if (! is_array($config) || ! is_array($config['sections'] ?? null) || ! is_array($config['premium_card'] ?? null)) {
            return $defaults;
        }
        $byKey = collect($config['sections'])->keyBy('key');
        $orderedKeys = collect($config['sections'])->pluck('key')->filter(fn ($key) => in_array($key, self::HOMEPAGE_SECTIONS, true))->unique()->values();
        $orderedKeys = $orderedKeys->concat(collect(self::HOMEPAGE_SECTIONS)->diff($orderedKeys))->values();
        $defaults['sections'] = $orderedKeys->map(function (string $key) use ($byKey): array {
            $section = $byKey->get($key, []);
            $targets = is_array($section['target_languages'] ?? null)
                ? array_values(array_intersect(['en', 'bn'], array_unique($section['target_languages'])))
                : [];

            return [
                'key' => $key,
                'enabled' => (bool) ($section['enabled'] ?? true),
                'title' => (string) ($section['title'] ?? ''),
                'title_bn' => (string) ($section['title_bn'] ?? ''),
                'target_languages' => $targets,
                'content_ids' => isset(self::CURATED_SECTION_TYPES[$key]) && is_array($section['content_ids'] ?? null)
                    ? array_values($section['content_ids'])
                    : null,
            ];
        })->all();
        $defaults['premium_card'] = array_replace($defaults['premium_card'], array_intersect_key($config['premium_card'], $defaults['premium_card']));

        return $defaults;
    }

    private function resolveHomepageMovies(array $config): array
    {
        $section = collect($config['sections'])->firstWhere('key', 'latest-movies');
        $ids = $section['content_ids'] ?? null;
        if (! is_array($ids)) {
            $legacy = $this->repository->findLegacyMobileSetting('latest-movies');
            $ids = $legacy && empty($legacy->type) ? json_decode((string) $legacy->value, true) : [];
        }
        if (! is_array($ids) || $ids === []) {
            return [];
        }
        $movies = $this->repository->getMoviesByIds($ids);

        return collect($ids)->map(function ($id) use ($movies): ?array {
            $movie = $movies->get((string) $id);
            if (! $movie) {
                return null;
            }

            return [
                'id' => (string) $movie->id,
                'name' => $movie->name,
                'name_bn' => $movie->name_bn,
                'title' => $movie->name,
                'type' => 'movie',
                'slug' => $movie->slug,
                'poster_image' => $movie->poster_url ?: $movie->thumbnail_url ?: $movie->poster_tv_url,
                'poster_url' => $movie->poster_url,
                'thumbnail_url' => $movie->thumbnail_url,
                'release_date' => $movie->release_date,
                'imdb_rating' => $movie->imdb_rating,
                'access' => $movie->movie_access,
            ];
        })->filter()->values()->all();
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function resolveHomepageSelections(array $config): array
    {
        $resolved = [];
        foreach ($config['sections'] as $section) {
            $key = $section['key'];
            if (! isset(self::CURATED_SECTION_TYPES[$key])) {
                continue;
            }

            $ids = $section['content_ids'] ?? null;
            if (! is_array($ids)) {
                if ($key === 'live-now') {
                    $resolved[$key] = [];

                    continue;
                }
                $legacy = $this->repository->findLegacyMobileSetting($key);
                $ids = $legacy && empty($legacy->type) ? json_decode((string) $legacy->value, true) : [];
            }
            if (! is_array($ids) || $ids === []) {
                $resolved[$key] = [];

                continue;
            }

            if ($key === 'pay-per-view') {
                $items = collect($this->payPerViewCatalog->findActiveItems($ids))->keyBy('id');
                $resolved[$key] = collect($ids)->map(fn ($id) => $items->get((string) $id))->filter()->values()->all();

                continue;
            }

            if ($key === 'live-now') {
                $items = $this->repository->getLiveTvChannelsByIds($ids);
                $resolved[$key] = collect($ids)->map(function ($id) use ($items): ?array {
                    $item = $items->get((string) $id);

                    return $item ? [
                        'id' => (string) $item->id,
                        'name' => $item->name,
                        'name_bn' => $item->name_bn,
                        'poster_image' => $item->poster_url ?: $item->thumb_url,
                    ] : null;
                })->filter()->values()->all();

                continue;
            }

            $items = $this->repository->getEntertainmentsByIds(self::CURATED_SECTION_TYPES[$key], $ids);
            $resolved[$key] = collect($ids)->map(function ($id) use ($items): ?array {
                $item = $items->get((string) $id);

                return $item ? [
                    'id' => (string) $item->id,
                    'name' => $item->name,
                    'name_bn' => $item->name_bn,
                    'poster_image' => $item->poster_url ?: $item->thumbnail_url ?: $item->poster_tv_url,
                ] : null;
            })->filter()->values()->all();
        }

        return $resolved;
    }

    private function assertCampaignPayloadRules(User $actor, array $data): void
    {
        if (($data['kind'] ?? null) === 'notification') {
            abort_unless(ExplicitPermission::allows($actor, Permissions::MARKETING_NOTIFICATIONS_MANAGE), 403);
            abort_unless(in_array($data['channel'] ?? null, ['email', 'push'], true), 422, 'Notification campaigns require an email or push channel.');
            if (($data['channel'] ?? null) === 'push') {
                abort_unless(in_array($data['audience_segment'], ['all_consented', 'subscribers', 'registered', 'push_consented'], true), 422);
            }
            if (($data['channel'] ?? null) === 'email') {
                abort_unless(in_array($data['audience_segment'], ['all_consented', 'subscribers', 'registered', 'email_consented'], true), 422);
            }
        }
        if (($data['kind'] ?? null) === 'promotion') {
            abort_unless(ExplicitPermission::allows($actor, Permissions::MARKETING_PROMOTIONS_MANAGE), 403);
            abort_unless(! empty($data['coupon_id']), 422, 'Promotional campaigns must be linked to a coupon.');
        }
        if (($data['kind'] ?? null) === 'featured_collection') {
            abort_unless(! empty($data['featured_content']), 422, 'Featured collections require at least one content item.');
        }
        if (($data['variant_b_percent'] ?? 0) > 0) {
            abort_unless(! empty($data['variant_b']['body']), 422, 'A B variant requires its own message body.');
        }
    }

    private function assertCampaignEligible(MarketingCampaign $campaign): void
    {
        if ($campaign->kind === 'promotion') {
            $coupon = $this->repository->hasEligibleCoupon((int) $campaign->coupon_id);
            abort_unless($coupon, 422, 'The linked coupon is not currently eligible for publication.');
        }
        if ($campaign->kind === 'featured_collection') {
            abort_unless(count($campaign->featured_content ?? []) > 0, 422);
        }
        if ($campaign->kind === 'notification') {
            abort_unless(in_array($campaign->channel, ['email', 'push'], true), 422);
            abort_unless($campaign->body !== '', 422);
        }
    }
}
