<?php

namespace App\Providers;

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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::subscribe(RecordAuthEvents::class);
    }
}
