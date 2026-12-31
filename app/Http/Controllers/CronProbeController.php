<?php

namespace App\Http\Controllers;

use App\Merchant\MerchantImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Prototype WebCron (mission 1a) : mesure la fréquence et les limites réelles
 * des tâches planifiées d'Infomaniak. Protégé par HTTP Basic ; répond 404 si
 * non configuré ou si l'authentification échoue, pour ne rien révéler.
 */
class CronProbeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = (string) config('entretemps.cron_probe.user');
        $password = (string) config('entretemps.cron_probe.password');

        $ok = $user !== '' && strlen($password) >= 24
            && hash_equals($user, (string) $request->getUser())
            && hash_equals($password, (string) $request->getPassword());

        abort_unless($ok, 404);

        $start = hrtime(true);
        // Tâche factice : aucune IA, aucun traitement métier.
        DB::select('select 1');
        $durationMs = (int) ((hrtime(true) - $start) / 1_000_000);

        DB::table('cron_probe_runs')->insert([
            'started_at' => now(),
            'duration_ms' => $durationMs,
            'max_execution_time' => (string) ini_get('max_execution_time'),
            'memory_limit' => (string) ini_get('memory_limit'),
            'php_version' => PHP_VERSION,
            'result' => 'ok',
        ]);

        // Maintenance quotidienne (journal de sécurité, liens et sessions Mon carnet expirés), au plus une fois par 24 h.
        if (Cache::add('maintenance:daily', now()->toIso8601String(), now()->addDay())) {
            Artisan::call('audit:prune');
            Artisan::call('carnet:purge');
        }
        if (Cache::add('maintenance:offre-images', true, now()->addMinutes(55))) {
            MerchantImage::prune();
        }

        return response()->json(['ok' => true]);
    }
}
