<?php

namespace App\Providers;

use App\Domain\AI\Contracts\MultimodalAI;
use App\Domain\AI\OpenAiCompatibleAI;
use App\Services\Messaging\PlatformRegistry;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The active platform is request-scoped so it never leaks between
        // concurrent webhook requests (Decision 5; spec: messaging-platforms).
        $this->app->scoped(PlatformRegistry::class);

        // The AI provider is bound to the interface so business logic depends
        // only on MultimodalAI; swapping providers is a binding change
        // (Decision 1; spec: ai-intent-extraction).
        $this->app->singleton(MultimodalAI::class, OpenAiCompatibleAI::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
