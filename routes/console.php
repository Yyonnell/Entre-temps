<?php

use App\Merchant\MerchantImage;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Maintenance quotidienne. Sur l'hébergement web, déclenchée aussi par le WebCron
// (CronProbeController), au plus une fois par 24 h.
Schedule::command('audit:prune')->daily();
Schedule::command('carnet:purge')->daily();
Schedule::call(fn () => MerchantImage::prune())->name('offre-images')->hourly();
