<?php

namespace App\Providers;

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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::subscribe(RecordAuthEvents::class);
    }
}
