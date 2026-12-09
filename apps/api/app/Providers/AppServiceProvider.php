<?php

namespace App\Providers;

use App\Services\ChatGTPService;
use App\Services\Media\BunnyStreamProvider;
use App\Services\Media\MediaProviderManager;
use App\Services\Media\S3MediaProvider;
use App\Services\ShortDrama\ShortDramaPluginInstaller;
use App\Support\OpenApi\OpenApiExamplesTransformer;
use Dedoc\Scramble\Scramble;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->app->useLangPath($this->app->basePath('lang'));

        $this->app->singleton(ShortDramaPluginInstaller::class);
        $this->app->singleton(MediaProviderManager::class, function ($app): MediaProviderManager {
            return new MediaProviderManager([
                'bunny' => $app->make(BunnyStreamProvider::class),
                's3' => $app->make(S3MediaProvider::class)->withDriverKey('s3'),
                'r2' => $app->make(S3MediaProvider::class)->withDriverKey('r2'),
            ]);
        });

        ini_set('memory_limit', '512M');
        if ($this->app->environment('local')) {
            if (class_exists(\Laravel\Telescope\TelescopeServiceProvider::class)) {
                $this->app->register(\Laravel\Telescope\TelescopeServiceProvider::class);
                $this->app->register(TelescopeServiceProvider::class);
            }

            $this->app->singleton(ChatGTPService::class, function ($app) {
                return new ChatGTPService();
            });

        }
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        Schema::defaultStringLength(191);

        Scramble::configure()
            ->withDocumentTransformers(OpenApiExamplesTransformer::class);

        // Password policy (A07): min length, letters, numbers
        Password::defaults(function () {
            return Password::min(8)->letters()->numbers();
        });

        \App\Models\VerifiedPayment::created(function (\App\Models\VerifiedPayment $payment): void {
            try {
                app(\App\Services\Analytics\AnalyticsIngestionService::class)->recordServerEvent([
                    'event_category' => 'financial',
                    'event_type' => 'payment_verified',
                    'user_id' => $payment->user_id,
                    'content_type' => $payment->purchase_type === 'ppv' ? 'movie' : null,
                    'content_id' => $payment->purchase_type === 'ppv' ? $payment->purchase_id : null,
                    'metadata' => [
                        'payment_id' => $payment->id,
                        'amount_minor' => $payment->amount_minor,
                        'currency' => $payment->currency,
                        'purchase_type' => $payment->purchase_type,
                    ],
                ]);
            } catch (\Throwable) {
                // Non-blocking telemetry
            }
        });

        \App\Models\RefundRequest::updated(function (\App\Models\RefundRequest $refund): void {
            if ($refund->wasChanged('status') && $refund->status === 'executed') {
                try {
                    app(\App\Services\Analytics\AnalyticsIngestionService::class)->recordServerEvent([
                        'event_category' => 'financial',
                        'event_type' => 'refund_completed',
                        'user_id' => $refund->requested_by,
                        'metadata' => [
                            'refund_id' => $refund->id,
                            'amount_minor' => $refund->amount_minor,
                            'currency' => $refund->currency,
                        ],
                    ]);
                } catch (\Throwable) {
                    // Non-blocking telemetry
                }
            }
        });

        \Modules\Subscriptions\Models\Subscription::created(function (\Modules\Subscriptions\Models\Subscription $sub): void {
            try {
                $isGoverned = str_starts_with((string) ($sub->payment_id ?? ''), 'governed:') || (bool) ($sub->is_manual ?? false);
                app(\App\Services\Analytics\AnalyticsIngestionService::class)->recordServerEvent([
                    'event_category' => 'financial',
                    'event_type' => 'subscription_activated',
                    'user_id' => $sub->user_id,
                    'metadata' => [
                        'subscription_id' => $sub->id,
                        'plan_id' => $sub->plan_id,
                        'is_governed' => $isGoverned,
                        'is_trial' => (bool) ($sub->is_trial ?? false),
                    ],
                ]);
            } catch (\Throwable) {
                // Non-blocking telemetry
            }
        });


        if(env('APP_ENV') === 'production') {
            Event::listen(CommandStarting::class, function (CommandStarting $event) {
                if ((dbConnectionStatus() && Schema::hasTable('users') && file_exists(storage_path('installed')))) {
                    if (in_array($event->command, ['migrate:fresh', 'db:wipe', 'db:seed'])) {
                        throw new \Exception("❌ Command '{$event->command}' is blocked in production.");
                    }
                }
            });
        }

        Paginator::useBootstrap();

        Blade::directive('hasPermission', function ($permissions) {
            return "<?php if(Auth::user()->can({$permissions})): ?>";
        });

        Blade::directive('endhasPermission', function () {
            return '<?php endif; ?>';
        });

        $this->app->singleton('translation.loader', function ($app) {
            return new CustomTranslationLoader($app['files'], $app->langPath());
        });

        $this->app->singleton('translator', function ($app) {
            $loader = $app['translation.loader'];

            $locale = $app['config']['app.locale'];

            $trans = new Translator($loader, $locale);

            $trans->setFallback($app['config']['app.fallback_locale']);

            return $trans;
        });
    }
}
