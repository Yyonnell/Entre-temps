<?php

namespace App\Http\Controllers\Ia;

use App\Ai\AiPayload;
use App\Ai\ClaudeTaskProvider;
use App\Ai\ProposalWriter;
use App\Http\Controllers\Controller;
use App\Models\AiJob;
use App\Models\Media;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * API de la tâche IA : lire les demandes envoyées (fiche réduite à AiPayload, photo) et y
 * déposer des propositions. Aucune lecture ni écriture hors des demandes ouvertes.
 */
class TaskApiController extends Controller
{
    public function __construct(private ProposalWriter $writer) {}

    public function index(): JsonResponse
    {
        $jobs = AiJob::query()->where('provider', ClaudeTaskProvider::NAME)->whereIn('status', [AiJob::SENT, AiJob::RUNNING])->with('bottle.category')->orderBy('id')->limit(20)->get();

        return response()->json(['jobs' => $jobs->map(fn (AiJob $j) => $this->present($j))->all()]);
    }

    public function show(string $job): JsonResponse
    {
        return response()->json(['job' => $this->present($this->open($job))]);
    }

    public function photo(string $job): Response
    {
        $model = $this->open($job);
        // Original privé de préférence (meilleure lecture de l'étiquette), sinon le visuel publiable.
        $media = Media::query()->where('bottle_id', $model->bottle_id)->whereIn('kind', ['original', 'harmonized'])
            ->orderByRaw("kind = 'original' DESC, FIELD(variant, 'master', 'detail', 'thumb')")->latest('id')->first();
        if (! $media || ! Storage::disk('local')->exists($media->path)) {
            return response()->json(['message' => 'Aucune photo pour cette demande.'], 404);
        }

        return response()->file(Storage::disk('local')->path($media->path), [
            'Content-Type' => $media->mime ?? 'application/octet-stream',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function proposals(Request $request, string $job): JsonResponse
    {
        $request->validate(['proposals' => ['required', 'array', 'min:1', 'max:30']]);
        $count = $this->writer->store($this->open($job), $request->input('proposals'), ClaudeTaskProvider::NAME);

        return response()->json(['stored' => $count]);
    }

    public function finish(Request $request, string $job): JsonResponse
    {
        $data = $request->validate(['error' => ['nullable', 'string', 'max:500']]);
        $this->writer->finish($this->open($job), $data['error'] ?? null, null, ClaudeTaskProvider::NAME);

        return response()->json(['ok' => true]);
    }

    /** Demande ouverte (envoyée ou en cours) du moteur externe, sinon 404 : un identifiant seul ne donne rien. */
    private function open(string $uuid): AiJob
    {
        return AiJob::query()->where('uuid', $uuid)->where('provider', ClaudeTaskProvider::NAME)->whereIn('status', [AiJob::SENT, AiJob::RUNNING])->with('bottle.category')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function present(AiJob $job): array
    {
        return [
            'id' => $job->uuid,
            'kind' => $job->kind,
            'status' => $job->status,
            'bottle' => AiPayload::bottle($job->bottle),
            'proposable' => array_keys(AiPayload::PROPOSABLE),
        ];
    }
}
