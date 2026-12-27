<?php

namespace App\Providers;

use App\Ai\Api\MessagesClient;
use App\Ai\Api\SdkMessagesClient;
use App\Ai\Gemini\GeminiClient;
use App\Ai\Gemini\HttpGeminiClient;
use App\Hosts\CurrentHost;
use App\Import\ImportSafety;
use App\Listeners\RecordAuthEvents;
use App\Support\AdminRegistrationOptions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(GenerateRegistrationOptions::class, AdminRegistrationOptions::class);
        // Verrou et sauvegarde des imports : une instance par processus (dernière sauvegarde consultable).
        $this->app->singleton(ImportSafety::class);
        // Lot 8b : hôte du compte authentifié, résolu une fois par requête.
        $this->app->scoped(CurrentHost::class);
        // API Anthropic (décision 0030) : construit seulement au moment d'un envoi, moteur déverrouillé.
        $this->app->bind(MessagesClient::class, fn () => new SdkMessagesClient((string) config('entretemps.ai.api_key')));
        $this->app->bind(GeminiClient::class, fn () => new HttpGeminiClient((string) config('entretemps.ai.gemini_api_key')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::subscribe(RecordAuthEvents::class);
    }
}
