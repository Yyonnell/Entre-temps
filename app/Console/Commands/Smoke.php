<?php

namespace App\Console\Commands;

use App\Models\Acquisition;
use App\Models\AromaFamily;
use App\Models\AuditLog;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\BottleAxisValue;
use App\Models\CardAccessLink;
use App\Models\CardSession;
use App\Models\Category;
use App\Models\Media;
use App\Models\OwnerRating;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Vérification rapide qu'une version du code fonctionne avec le schéma en place,
 * sans rien modifier : lecture de chaque table métier et requêtes HTTP internes.
 * Sert après un déploiement et dans le test de compatibilité « code N-1 / schéma N ».
 */
class Smoke extends Command
{
    protected $signature = 'app:smoke';

    protected $description = 'Contrôle de fonctionnement en lecture seule (base et routes principales)';

    /** Tables lues par le code ; une colonne supprimée ou renommée ferait échouer la lecture des modèles. */
    private const MODELS = [
        User::class, CardAccessLink::class, CardSession::class,
        Category::class, Bottle::class, Axis::class,
        BottleAxisValue::class, AromaFamily::class, Tag::class,
        Media::class, Acquisition::class, OwnerRating::class,
        Setting::class, AuditLog::class,
    ];

    public function handle(): int
    {
        $failures = [];

        foreach (self::MODELS as $class) {
            if (! class_exists($class)) {
                continue;
            }
            try {
                $model = new $class;
                $class::query()->first();
                // Colonnes connues du code (fillable/casts) toujours présentes dans le schéma.
                $columns = array_unique(array_merge(array_keys($model->getCasts()), $model->getFillable()));
                foreach ($columns as $column) {
                    if ($column !== $model->getKeyName() && ! Schema::hasColumn($model->getTable(), $column)) {
                        $failures[] = "{$model->getTable()}.{$column} absente";
                    }
                }
            } catch (Throwable $e) {
                $failures[] = class_basename($class).' : '.$e->getMessage();
            }
        }

        $kernel = app(Kernel::class);
        $checks = [
            ['GET', '/up', 200],
            ['GET', '/', 200],
            ['GET', '/gestion/login', 200],
            ['GET', '/api/card/bottles', 401],
        ];
        foreach ($checks as [$method, $uri, $status]) {
            try {
                $request = Request::create($uri, $method, server: ['HTTP_ACCEPT' => str_starts_with($uri, '/api') ? 'application/json' : 'text/html']);
                $response = $kernel->handle($request);
                $kernel->terminate($request, $response);
                if ($response->getStatusCode() !== $status) {
                    $failures[] = "{$method} {$uri} : {$response->getStatusCode()} au lieu de {$status}";
                }
            } catch (Throwable $e) {
                $failures[] = "{$method} {$uri} : ".$e->getMessage();
            }
        }

        DB::disconnect();

        if ($failures !== []) {
            foreach ($failures as $failure) {
                $this->error('✖ '.$failure);
            }

            return self::FAILURE;
        }

        $this->info('✔ Contrôle de fonctionnement réussi.');

        return self::SUCCESS;
    }
}
