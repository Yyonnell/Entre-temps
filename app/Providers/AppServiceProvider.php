<?php

namespace App\Providers;

use App\Import\ImportSafety;
use App\Listeners\RecordAuthEvents;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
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
