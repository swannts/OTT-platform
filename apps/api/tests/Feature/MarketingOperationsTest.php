<?php

namespace Tests\Feature;

use App\Jobs\DispatchMarketingCampaign;
use App\Jobs\SendMarketingCampaignDelivery;
use App\Mail\MarketingCampaignMail;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignDelivery;
use App\Models\MarketingConsent;
use App\Models\User;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Modules\Banner\Models\Banner;
use Modules\Banner\Transformers\SliderResourceV3;
use Tests\TestCase;

class MarketingOperationsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacFoundationSeeder::class);
    }

    public function test_banner_resource_uses_bilingual_custom_display_titles(): void
    {
        $banner = new Banner([
            'title' => 'Internal campaign name',
            'banner_for' => 'promotional',
            'type_name' => 'Customer-facing title',
            'type_name_bn' => 'দর্শকের জন্য শিরোনাম',
        ]);

        $data = (new SliderResourceV3($banner))->toArray(request());

        $this->assertSame('Customer-facing title', $data['name_en']);
        $this->assertSame('দর্শকের জন্য শিরোনাম', $data['name_bn']);
        $this->assertSame('Customer-facing title', $data['name']);
    }

    public function test_banner_content_type_options_are_served_by_the_admin_api(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('marketing_manager');
        DB::table('entertainments')->insert([
            'id' => (string) Str::uuid(),
            'name' => 'Published movie',
            'type' => 'movie',
            'status' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($manager, 'sanctum')->getJson('/api/admin/marketing/banners/content-types')
            ->assertOk()
            ->assertJsonPath('data.content_types.0.value', '')
            ->assertJsonPath('data.content_types.0.label', 'Promotional / custom')
            ->assertJsonFragment(['value' => 'movie', 'label' => 'Movies'])
            ->assertJsonMissing(['value' => 'tvshow']);
    }

    public function test_public_homepage_config_uses_persisted_section_order_visibility_and_localized_headings(): void
    {
        DB::table('web_homepage_configs')->updateOrInsert(['id' => 1], [
            'config' => json_encode([
                'sections' => [
                    ['key' => 'popular-movies', 'enabled' => false, 'title' => 'Curated Films', 'title_bn' => 'নির্বাচিত চলচ্চিত্র'],
                    ['key' => 'latest-movies', 'enabled' => true, 'title' => 'Fresh Picks', 'title_bn' => 'নতুন পছন্দ'],
                ],
                'premium_card' => ['enabled' => true, 'title' => 'Premium', 'description' => 'Premium access', 'image_url' => '', 'cta' => 'Upgrade', 'url' => '/pricing'],
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);

        $this->getJson('/api/v3/homepage-config')
            ->assertOk()
            ->assertJsonStructure(['data' => ['sections' => [['items', 'more_href', 'ranked']]]])
            ->assertJsonPath('data.sections.0.key', 'popular-movies')
            ->assertJsonPath('data.sections.0.enabled', false)
            ->assertJsonPath('data.sections.0.title', 'Curated Films')
            ->assertJsonPath('data.sections.0.title_bn', 'নির্বাচিত চলচ্চিত্র')
            ->assertJsonPath('data.sections.1.key', 'latest-movies')
            ->assertJsonPath('data.sections.1.title', 'Fresh Picks');

        $manager = User::factory()->create();
        $manager->assignRole('marketing_manager');
        $this->actingAs($manager, 'sanctum')->getJson('/api/admin/marketing/homepage')
            ->assertOk()
            ->assertJsonPath('data.sections.0.key', 'popular-movies')
            ->assertJsonPath('data.sections.0.title', 'Curated Films')
            ->assertJsonPath('data.sections.1.title_bn', 'নতুন পছন্দ');
    }

    public function test_public_homepage_config_targets_sections_by_visitor_language_and_legacy_rows_remain_global(): void
    {
        DB::table('web_homepage_configs')->updateOrInsert(['id' => 1], [
            'config' => json_encode([
                'sections' => [
                    ['key' => 'latest-movies', 'enabled' => true, 'title' => 'English picks', 'title_bn' => 'বাংলা পছন্দ', 'target_languages' => ['en'], 'content_ids' => []],
                    ['key' => 'popular-movies', 'enabled' => true, 'title' => 'Shared row', 'title_bn' => '', 'target_languages' => []],
                    ['key' => 'top-10', 'enabled' => true, 'title' => 'Bangla picks', 'title_bn' => 'বাংলা দশ', 'target_languages' => ['bn']],
                ],
                'premium_card' => ['enabled' => false, 'title' => 'Premium', 'description' => 'Premium access', 'image_url' => '', 'cta' => 'Upgrade', 'url' => '/pricing'],
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);

        $this->withHeaders(['app-locale' => 'en'])->getJson('/api/v3/homepage-config')
            ->assertOk()
            ->assertJsonCount(2, 'data.sections')
            ->assertJsonPath('data.sections.0.key', 'latest-movies')
            ->assertJsonPath('data.sections.1.key', 'popular-movies');

        $this->withHeaders(['app-locale' => 'bn'])->getJson('/api/v3/homepage-config')
            ->assertOk()
            ->assertJsonCount(2, 'data.sections')
            ->assertJsonPath('data.sections.0.key', 'popular-movies')
            ->assertJsonPath('data.sections.1.key', 'top-10')
            ->assertJsonPath('data.latest_movies', []);
    }

    public function test_curated_homepage_rows_render_the_selected_catalog_items_in_admin_order(): void
    {
        $first = (string) Str::uuid7();
        $second = (string) Str::uuid7();
        foreach ([[$first, 'First movie'], [$second, 'Second movie']] as [$id, $name]) {
            DB::table('entertainments')->insert([
                'id' => $id,
                'name' => $name,
                'type' => 'movie',
                'status' => true,
                'release_date' => today()->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $seriesId = (string) Str::uuid7();
        DB::table('entertainments')->insert([
            'id' => $seriesId,
            'name' => 'Published series',
            'type' => 'tvshow',
            'status' => true,
            'release_date' => today()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('web_homepage_configs')->updateOrInsert(['id' => 1], [
            'config' => json_encode([
                'sections' => [['key' => 'popular-movies', 'enabled' => true, 'title' => 'Selected movies', 'title_bn' => '', 'content_ids' => [$second, $first]]],
                'premium_card' => ['enabled' => false, 'title' => 'Premium', 'description' => 'Premium access', 'image_url' => '', 'cta' => 'Upgrade', 'url' => '/pricing'],
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);

        $this->getJson('/api/v3/homepage-config')
            ->assertOk()
            ->assertJsonPath('data.sections.0.key', 'popular-movies')
            ->assertJsonPath('data.sections.0.content_ids.0', $second)
            ->assertJsonPath('data.sections.0.items.0.id', $second)
            ->assertJsonPath('data.sections.0.items.1.id', $first);

        $manager = User::factory()->create();
        $manager->assignRole('marketing_manager');
        $this->actingAs($manager, 'sanctum')->getJson('/api/admin/marketing/homepage/catalog?content_type=tvshow')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $seriesId)
            ->assertJsonPath('data.data.0.name', 'Published series');
        $this->getJson('/api/admin/marketing/homepage')
            ->assertOk()
            ->assertJsonPath('data.selected_items.popular-movies.0.id', $second)
            ->assertJsonPath('data.selected_items.popular-movies.1.id', $first);
    }

    public function test_live_now_can_be_curated_with_active_channels_and_keeps_uuid_ids(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('marketing_manager');
        $channelId = (string) Str::uuid7();
        DB::table('live_tv_channel')->insert([
            'id' => $channelId, 'name' => 'Makkah Live', 'name_bn' => 'মক্কা লাইভ', 'status' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/admin/marketing/homepage/catalog?content_type=live_tv&search=Makkah')
            ->assertOk()->assertJsonPath('data.data.0.id', $channelId)->assertJsonPath('data.data.0.name_bn', 'মক্কা লাইভ');

        $sections = array_map(static fn (string $key): array => [
            'key' => $key, 'enabled' => true, 'title' => 'Homepage '.$key, 'title_bn' => '',
            'content_ids' => $key === 'live-now' ? [$channelId] : null,
        ], ['latest-movies', 'live-now', 'top-10', 'popular-tvshows', 'popular-movies', 'pay-per-view']);
        $this->putJson('/api/admin/marketing/homepage', [
            'sections' => $sections,
            'premium_card' => ['enabled' => false, 'title' => 'Premium', 'description' => 'Premium access', 'image_url' => '', 'cta' => 'Upgrade', 'url' => '/pricing'],
        ])->assertOk()->assertJsonPath('data.sections.1.content_ids.0', $channelId);

        $this->getJson('/api/v3/homepage-config')->assertOk()
            ->assertJsonPath('data.sections.1.key', 'live-now')
            ->assertJsonPath('data.sections.1.items.0.id', $channelId)
            ->assertJsonPath('data.sections.1.items.0.details.name_en', 'Makkah Live');
    }

    public function test_pay_per_view_homepage_row_can_curate_mixed_active_content_in_order(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('marketing_manager');
        $videoId = (string) Str::uuid7();
        $movieId = (string) Str::uuid7();
        $freeMovieId = (string) Str::uuid7();
        DB::table('videos')->insert([
            'id' => $videoId, 'name' => 'Feature Video', 'name_bn' => 'বিশেষ ভিডিও',
            'access' => 'pay-per-view', 'status' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('entertainments')->insert([
            'id' => $movieId, 'name' => 'Feature Movie', 'name_bn' => 'বিশেষ চলচ্চিত্র', 'type' => 'movie',
            'movie_access' => 'pay-per-view', 'status' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('entertainments')->insert([
            'id' => $freeMovieId, 'name' => 'Free Movie', 'type' => 'movie',
            'movie_access' => 'free', 'status' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/admin/marketing/homepage/catalog?content_type=pay_per_view&search=Feature')
            ->assertOk()->assertJsonCount(2, 'data.data')
            ->assertJsonFragment(['id' => $videoId, 'type' => 'video'])
            ->assertJsonFragment(['id' => $movieId, 'type' => 'movie']);

        $sections = array_map(static fn (string $key): array => [
            'key' => $key, 'enabled' => true, 'title' => 'Homepage '.$key, 'title_bn' => '',
            'content_ids' => $key === 'pay-per-view' ? [$videoId, $movieId] : null,
        ], ['latest-movies', 'live-now', 'top-10', 'popular-tvshows', 'popular-movies', 'pay-per-view']);
        $invalidSections = $sections;
        $invalidSections[5]['content_ids'] = [$freeMovieId];
        $this->putJson('/api/admin/marketing/homepage', [
            'sections' => $invalidSections,
            'premium_card' => ['enabled' => false, 'title' => 'Premium', 'description' => 'Premium access', 'image_url' => '', 'cta' => 'Upgrade', 'url' => '/pricing'],
        ])->assertUnprocessable();
        $this->putJson('/api/admin/marketing/homepage', [
            'sections' => $sections,
            'premium_card' => ['enabled' => false, 'title' => 'Premium', 'description' => 'Premium access', 'image_url' => '', 'cta' => 'Upgrade', 'url' => '/pricing'],
        ])->assertOk()->assertJsonPath('data.sections.5.content_ids.0', $videoId);

        $this->getJson('/api/v3/homepage-config')->assertOk()
            ->assertJsonPath('data.sections.5.items.0.id', $videoId)
            ->assertJsonPath('data.sections.5.items.1.id', $movieId);

        DB::table('videos')->where('id', $videoId)->update(['access' => 'free']);
        $this->getJson('/api/v3/homepage-config')->assertOk()
            ->assertJsonCount(1, 'data.sections.5.items')
            ->assertJsonPath('data.sections.5.items.0.id', $movieId);
    }

    public function test_homepage_preview_hydrates_the_unsaved_layout_payload(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('marketing_manager');
        $movieId = (string) Str::uuid7();
        DB::table('entertainments')->insert([
            'id' => $movieId,
            'name' => 'Preview movie',
            'type' => 'movie',
            'status' => true,
            'release_date' => today()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $sections = array_map(static fn (string $key): array => [
            'key' => $key,
            'enabled' => true,
            'title' => 'Preview '.$key,
            'title_bn' => '',
            'content_ids' => $key === 'popular-movies' ? [$movieId] : null,
        ], ['latest-movies', 'live-now', 'top-10', 'popular-tvshows', 'popular-movies', 'pay-per-view']);
        $payload = [
            'sections' => $sections,
            'premium_card' => ['enabled' => false, 'title' => 'Premium', 'description' => 'Premium access', 'image_url' => '', 'cta' => 'Upgrade', 'url' => '/pricing'],
        ];

        $this->actingAs($manager, 'sanctum')->postJson('/api/admin/marketing/homepage/preview', $payload)
            ->assertOk()
            ->assertJsonPath('data.preview', true)
            ->assertJsonPath('data.sections.4.title', 'Preview popular-movies')
            ->assertJsonPath('data.sections.4.items.0.id', $movieId);
    }

    public function test_homepage_revision_rollback_uses_public_uuidv7_ids(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('marketing_manager');
        $revisionId = (string) Str::uuid7();
        $config = [
            'sections' => [['key' => 'latest-movies', 'enabled' => true, 'title' => 'Restored layout', 'title_bn' => 'ফেরত আনা বিন্যাস']],
            'premium_card' => ['enabled' => false, 'title' => 'Premium', 'description' => 'Premium access', 'image_url' => '', 'cta' => 'Upgrade', 'url' => '/pricing'],
        ];
        DB::table('web_homepage_config_revisions')->insert([
            'public_id' => $revisionId,
            'config' => json_encode($config, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'created_by' => $manager->id,
            'change_type' => 'published',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($manager, 'sanctum')->getJson('/api/admin/marketing/homepage/revisions')
            ->assertOk()
            ->assertJsonPath('data.0.id', $revisionId)
            ->assertJsonMissingPath('data.0.public_id');

        $this->postJson('/api/admin/marketing/homepage/revisions/'.$revisionId.'/rollback')
            ->assertOk()
            ->assertJsonPath('data.sections.0.title', 'Restored layout');

        $this->postJson('/api/admin/marketing/homepage/revisions/1/rollback')->assertNotFound();
    }

    public function test_campaign_requires_an_independent_approval_before_scheduling_and_publishing(): void
    {
        Carbon::setTestNow(now());
        Queue::fake();
        $maker = User::factory()->create();
        $maker->assignRole('marketing_manager');
        $approver = User::factory()->create();
        $approver->assignRole('marketing_manager');

        $campaign = $this->actingAs($maker, 'sanctum')->postJson('/api/admin/marketing/campaigns', [
            'name' => 'Consent launch', 'kind' => 'notification', 'channel' => 'email',
            'audience_segment' => 'email_consented', 'subject' => 'New titles', 'body' => 'A new collection is available.',
        ])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data');

        $this->postJson('/api/admin/marketing/campaigns/'.$campaign['id'].'/submit')->assertOk()->assertJsonPath('data.status', 'pending_approval');
        $this->postJson('/api/admin/marketing/campaigns/'.$campaign['id'].'/approve')->assertForbidden();
        $this->actingAs($approver, 'sanctum')->postJson('/api/admin/marketing/campaigns/'.$campaign['id'].'/approve')
            ->assertOk()->assertJsonPath('data.status', 'approved');

        $this->postJson('/api/admin/marketing/campaigns/'.$campaign['id'].'/schedule', [
            'scheduled_at' => now()->addMinute()->toIso8601String(),
        ])->assertOk()->assertJsonPath('data.status', 'scheduled');

        Carbon::setTestNow(now()->addMinutes(2));
        Artisan::call('marketing:publish-scheduled');
        $this->assertDatabaseHas('marketing_campaigns', ['id' => $campaign['id'], 'status' => 'published']);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'marketing.campaign.published', 'resource_id' => (string) $campaign['id']]);
        Queue::assertPushed(DispatchMarketingCampaign::class, fn ($job) => $job->campaignId === $campaign['id']);
        Carbon::setTestNow();
    }

    public function test_campaign_audience_counts_and_dispatch_require_current_channel_consent(): void
    {
        Queue::fake();
        $manager = User::factory()->create();
        $manager->assignRole('marketing_manager');
        $subscribed = User::factory()->create(['is_subscribe' => 1]);
        $unconsented = User::factory()->create(['is_subscribe' => 1]);
        MarketingConsent::query()->create(['user_id' => $subscribed->id, 'channel' => 'email', 'consented' => true, 'consented_at' => now(), 'source' => 'account']);
        MarketingConsent::query()->create(['user_id' => $unconsented->id, 'channel' => 'email', 'consented' => false, 'source' => 'account']);

        $campaign = MarketingCampaign::query()->create([
            'name' => 'Subscriber email', 'slug' => 'subscriber-email-'.Str::lower(Str::random(8)),
            'kind' => 'notification', 'channel' => 'email', 'audience_segment' => 'subscribers',
            'subject' => 'Hello', 'body' => 'Message', 'status' => 'published', 'created_by' => $manager->id,
            'published_at' => now(),
        ]);
        (new DispatchMarketingCampaign($campaign->id))->handle();

        $this->assertDatabaseHas('marketing_campaign_deliveries', ['campaign_id' => $campaign->id, 'user_id' => $subscribed->id, 'status' => 'queued']);
        $this->assertDatabaseMissing('marketing_campaign_deliveries', ['campaign_id' => $campaign->id, 'user_id' => $unconsented->id]);
    }

    public function test_public_unsubscribe_revokes_consent_and_public_campaign_response_has_no_audience_data(): void
    {
        $user = User::factory()->create();
        $manager = User::factory()->create();
        $manager->assignRole('marketing_manager');
        $rawToken = bin2hex(random_bytes(32));
        MarketingConsent::query()->create(['user_id' => $user->id, 'channel' => 'email', 'consented' => true, 'consented_at' => now(), 'source' => 'account']);
        $campaign = MarketingCampaign::query()->create([
            'name' => 'Landing', 'slug' => 'landing-'.Str::lower(Str::random(8)), 'kind' => 'landing_page',
            'body' => 'Public page', 'status' => 'published', 'created_by' => $manager->id, 'published_at' => now(),
        ]);
        $delivery = MarketingCampaignDelivery::query()->create([
            'campaign_id' => $campaign->id, 'user_id' => $user->id, 'channel' => 'email',
            'status' => 'sent', 'sent_at' => now(), 'unsubscribe_token_hash' => hash('sha256', $rawToken),
        ]);

        $this->get('/api/marketing/unsubscribe/'.$rawToken)->assertOk()->assertSee('Confirm');
        $this->assertDatabaseHas('marketing_consents', ['user_id' => $user->id, 'channel' => 'email', 'consented' => 1]);
        $this->post('/api/marketing/unsubscribe/'.$rawToken)->assertOk()->assertSee('unsubscribed');
        $this->assertDatabaseHas('marketing_consents', ['user_id' => $user->id, 'channel' => 'email', 'consented' => 0]);
        $this->assertDatabaseHas('marketing_consent_events', ['user_id' => $user->id, 'channel' => 'email', 'consented' => 0, 'source' => 'unsubscribe_link']);
        $response = $this->getJson('/api/v3/marketing/campaigns/'.$campaign->slug)->assertOk();
        $response->assertJsonMissingPath('data.email')->assertJsonMissingPath('data.user_id')->assertJsonPath('data.name', 'Landing');
        $this->assertDatabaseHas('marketing_campaign_deliveries', ['id' => $delivery->id, 'unsubscribe_token_hash' => null]);
    }

    public function test_delivery_job_rechecks_consent_before_sending(): void
    {
        $manager = User::factory()->create();
        $customer = User::factory()->create();
        MarketingConsent::query()->create(['user_id' => $customer->id, 'channel' => 'email', 'consented' => false, 'source' => 'account']);
        $campaign = MarketingCampaign::query()->create([
            'name' => 'Consent revoked', 'slug' => 'consent-revoked-'.Str::lower(Str::random(8)),
            'kind' => 'notification', 'channel' => 'email', 'audience_segment' => 'email_consented',
            'subject' => 'Hello', 'body' => 'Body', 'status' => 'published', 'created_by' => $manager->id,
            'published_at' => now(),
        ]);
        $delivery = MarketingCampaignDelivery::query()->create([
            'campaign_id' => $campaign->id, 'user_id' => $customer->id, 'channel' => 'email', 'status' => 'queued',
        ]);

        (new SendMarketingCampaignDelivery($delivery->id))->handle();
        $this->assertDatabaseHas('marketing_campaign_deliveries', ['id' => $delivery->id, 'status' => 'cancelled']);
    }

    public function test_consented_campaign_email_is_sent_with_unsubscribe_and_tracking_links(): void
    {
        Mail::fake();
        $manager = User::factory()->create();
        $customer = User::factory()->create();
        MarketingConsent::query()->create(['user_id' => $customer->id, 'channel' => 'email', 'consented' => true, 'consented_at' => now(), 'source' => 'account']);
        $campaign = MarketingCampaign::query()->create([
            'name' => 'Opt-in message', 'slug' => 'opt-in-'.Str::lower(Str::random(8)), 'kind' => 'notification',
            'channel' => 'email', 'audience_segment' => 'email_consented', 'subject' => 'New release',
            'body' => 'See the newest release.', 'call_to_action' => 'Watch now', 'destination_url' => 'https://noor.example/watch',
            'status' => 'published', 'created_by' => $manager->id, 'published_at' => now(),
        ]);
        $delivery = MarketingCampaignDelivery::query()->create([
            'campaign_id' => $campaign->id, 'user_id' => $customer->id, 'channel' => 'email', 'status' => 'queued',
        ]);

        (new SendMarketingCampaignDelivery($delivery->id))->handle();

        $this->assertDatabaseHas('marketing_campaign_deliveries', ['id' => $delivery->id, 'status' => 'sent']);
        Mail::assertSent(MarketingCampaignMail::class, fn (MarketingCampaignMail $mail): bool => $mail->hasTo($customer->email));
        $this->assertNotNull($delivery->fresh()->tracking_token_hash);
        $this->assertNotNull($delivery->fresh()->unsubscribe_token_hash);
    }

    public function test_marketing_manager_can_schedule_banners_but_public_feed_hides_inactive_and_future_banners(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('marketing_manager');
        $created = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/marketing/banners', [
            'title' => 'Future banner', 'banner_for' => 'home', 'status' => true,
            'starts_at' => now()->addDay()->toIso8601String(), 'poster_url' => 'https://cdn.example.test/future.jpg',
            'type_name' => 'Future banner title', 'type_name_bn' => 'ভবিষ্যৎ ব্যানারের শিরোনাম',
            'description' => 'English description', 'description_bn' => 'বাংলা বিবরণ',
        ])->assertCreated()->assertJsonPath('data.status', true)->json('data');
        $this->assertSame('Future banner title', $created['type_name']);
        $this->assertSame('ভবিষ্যৎ ব্যানারের শিরোনাম', $created['type_name_bn']);
        $this->assertSame('English description', $created['description']);
        $this->assertSame('বাংলা বিবরণ', $created['description_bn']);
        $this->assertDatabaseHas('banners', ['id' => $created['id'], 'type_name_bn' => 'ভবিষ্যৎ ব্যানারের শিরোনাম', 'description_bn' => 'বাংলা বিবরণ']);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'marketing.banner.created']);
        $this->putJson('/api/admin/marketing/banners/'.$created['id'], [
            'title' => 'Future banner updated', 'banner_for' => 'home', 'status' => true,
            'starts_at' => now()->addDay()->toIso8601String(), 'poster_url' => 'https://cdn.example.test/future.jpg',
        ])->assertOk()->assertJsonPath('data.title', 'Future banner updated');
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'marketing.banner.updated']);
        Banner::query()->create(['title' => 'Inactive', 'banner_for' => 'home', 'status' => false]);
        Banner::query()->create(['title' => 'Visible', 'banner_for' => 'home', 'status' => true, 'file_url' => 'https://cdn.example.test/hero.jpg', 'description' => 'Visible description', 'description_bn' => 'বাংলা দৃশ্যমান বর্ণনা']);

        $response = $this->getJson('/api/banners?type=movie&per_page=1')->assertOk();
        $bannerData = $response->json('data');
        $this->assertIsArray($bannerData);
        $this->assertTrue(array_is_list($bannerData));
        $this->assertArrayNotHasKey('meta', $response->json());
        $titles = collect($bannerData)->pluck('title');
        $visible = collect($bannerData)->firstWhere('title', 'Visible');
        $this->assertSame('বাংলা দৃশ্যমান বর্ণনা', $visible['description_bn']);
        $this->assertSame('https://cdn.example.test/hero.jpg', $visible['file_url']);
        $this->assertTrue($titles->contains('Visible'));
        $this->assertFalse($titles->contains('Inactive'));
        $this->assertFalse($titles->contains('Future banner'));
    }

    public function test_marketing_manager_can_upload_banner_artwork_to_public_storage(): void
    {
        Storage::fake('public');
        $manager = User::factory()->create();
        $manager->assignRole('marketing_manager');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/AAAAAElFTkSuQmCC');
        $image = UploadedFile::fake()->createWithContent('banner.png', $png);

        $response = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/marketing/banners/artwork', ['image' => $image]);

        $response->assertCreated();
        $this->assertStringContainsString('/storage/marketing/banners/', $response->json('data.url'));
        $this->assertCount(1, Storage::disk('public')->allFiles('marketing/banners'));
    }

    public function test_marketing_manager_can_soft_delete_a_banner(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('marketing_manager');
        $banner = Banner::query()->create(['title' => 'Retired banner', 'banner_for' => 'home', 'status' => true]);

        $this->actingAs($manager, 'sanctum')->deleteJson('/api/admin/marketing/banners/'.$banner->id)
            ->assertOk()->assertJsonPath('data.deleted', true)->assertJsonPath('data.id', $banner->id);

        $this->assertSoftDeleted('banners', ['id' => $banner->id]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'marketing.banner.deleted', 'resource_id' => $banner->id]);
        $this->actingAs($manager, 'sanctum')->getJson('/api/admin/marketing/banners')->assertJsonMissing(['id' => $banner->id]);
    }

    public function test_marketing_tracking_records_opens_and_redirects_only_to_the_campaign_destination(): void
    {
        $manager = User::factory()->create();
        $user = User::factory()->create();
        $campaign = MarketingCampaign::query()->create([
            'name' => 'Trackable', 'slug' => 'trackable-'.Str::lower(Str::random(8)), 'kind' => 'notification',
            'channel' => 'email', 'audience_segment' => 'email_consented', 'body' => 'Tracked body',
            'destination_url' => 'https://noor.example.test/watch', 'status' => 'published',
            'created_by' => $manager->id, 'published_at' => now(),
        ]);
        $openToken = bin2hex(random_bytes(32));
        $clickToken = bin2hex(random_bytes(32));
        $delivery = MarketingCampaignDelivery::query()->create([
            'campaign_id' => $campaign->id, 'user_id' => $user->id, 'channel' => 'email', 'status' => 'sent',
            'sent_at' => now(), 'tracking_token_hash' => hash('sha256', $openToken),
        ]);
        $this->get('/api/marketing/open/'.$openToken)->assertOk()->assertHeader('Content-Type', 'image/gif');
        $delivery->forceFill(['tracking_token_hash' => hash('sha256', $clickToken)])->save();
        $this->get('/api/marketing/click/'.$clickToken)->assertRedirect('https://noor.example.test/watch');
        $this->assertNotNull($delivery->fresh()->opened_at);
        $this->assertNotNull($delivery->fresh()->clicked_at);
    }
}
