<?php

namespace App\Providers;

use App\Models\User;
use App\Policies\AtlasAccessPolicy;
use App\Services\Assistant\ModelClient;
use App\Services\Assistant\OpenAiResponsesModelClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ModelClient::class, OpenAiResponsesModelClient::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Validator::replacer('date_format', static function (string $message, string $attribute, string $rule, array $parameters): string {
            $formats = array_map(static fn (string $format): string => match ($format) {
                'Y-m-d', 'd/m/Y' => 'DD/MM/YYYY',
                'Y-m-d H:i', 'd/m/Y H:i' => 'DD/MM/YYYY HH:mm',
                default => $format,
            }, $parameters);

            return str_replace(':format', implode(' or ', $formats), $message);
        });

        $caBundle = config('assistant.tls_ca_bundle');
        if (is_string($caBundle) && is_file($caBundle)) {
            Http::globalOptions(['verify' => $caBundle]);
        }

        if ($this->app->runningInConsole()) {
            DevCommands::artisan(sprintf(
                'queue:work %s --queue=%s --tries=2 --timeout=55 --sleep=2',
                config('assistant.queue_connection'),
                config('assistant.queue'),
            ), 'queue');
        }

        foreach (['view-financial-ledger', 'manage-financial-ledger', 'override-commission', 'manage-visa-pipeline', 'use-assistant'] as $ability) {
            Gate::define($ability, static fn (User $user): bool => app(AtlasAccessPolicy::class)->allows($user, $ability));
        }
        RateLimiter::for('assistant-conversations', fn (Request $request): Limit => Limit::perMinute(5)->by($this->assistantLimitKey($request)));
        RateLimiter::for('assistant-messages', fn (Request $request): Limit => Limit::perMinute(15)->by($this->assistantLimitKey($request)));
        RateLimiter::for('assistant-uploads', fn (Request $request): Limit => Limit::perMinute(6)->by($this->assistantLimitKey($request)));
        RateLimiter::for('assistant-approvals', fn (Request $request): Limit => Limit::perMinute(10)->by($this->assistantLimitKey($request)));
    }

    private function assistantLimitKey(Request $request): string
    {
        return ($request->user()?->id ?? $request->ip()).'|'.($request->attributes->get('atlas.company')->id ?? 'none');
    }
}
