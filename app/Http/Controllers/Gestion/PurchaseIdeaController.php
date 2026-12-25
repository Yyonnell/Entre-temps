<?php

namespace App\Http\Controllers\Gestion;

use App\Advice\PurchaseAnalysis;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Axis;
use App\Models\PurchaseIdea;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Liste d'envies et analyses conservées (lot 4b, décision 0024). Administrateur seulement, sans recherche
 * externe ni IA : l'analyse est refaite par le serveur à partir des critères saisis (jamais reçue du client),
 * conservée datée, et peut être refaite plus tard avec le profil du moment.
 */
class PurchaseIdeaController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'ideas' => PurchaseIdea::query()->orderByRaw("status = 'envie' desc")->orderByDesc('updated_at')->orderByDesc('id')->get()
                ->map(fn (PurchaseIdea $i) => $this->present($i))->all(),
            'statuses' => PurchaseIdea::STATUSES,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $criteria = $this->criteria($request);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:2000']]);
        $idea = PurchaseIdea::query()->create([
            'uuid' => (string) Str::uuid7(),
            'name' => $criteria['name'],
            'criteria' => $criteria,
            'analysis' => PurchaseAnalysis::analyse($criteria),
            'analysed_at' => now(),
            'note' => $data['note'] ?? null,
            'status' => 'envie',
        ]);
        AuditLog::record('purchase_idea.created', $idea);

        return response()->json(['idea' => $this->present($idea)], 201);
    }

    public function update(Request $request, string $idea): JsonResponse
    {
        $model = $this->find($idea);
        $data = $request->validate([
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'status' => ['sometimes', Rule::in(array_keys(PurchaseIdea::STATUSES))],
        ]);
        $model->update($data);

        return response()->json(['idea' => $this->present($model)]);
    }

    /** Refait l'analyse avec les mêmes critères et le profil actuel ; l'ancienne date est remplacée. */
    public function reanalyse(string $idea): JsonResponse
    {
        $model = $this->find($idea);
        $model->update(['analysis' => PurchaseAnalysis::analyse($model->criteria), 'analysed_at' => now()]);

        return response()->json(['idea' => $this->present($model)]);
    }

    public function destroy(string $idea): JsonResponse
    {
        $model = $this->find($idea);
        AuditLog::record('purchase_idea.deleted', $model);
        $model->delete();

        return response()->json(['ok' => true]);
    }

    private function find(string $uuid): PurchaseIdea
    {
        return PurchaseIdea::query()->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, mixed> mêmes règles que l'analyse (AdviceController). */
    private function criteria(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'category' => ['nullable', 'string', Rule::exists('categories', 'slug')],
            'axes' => ['nullable', 'array'],
            'axes.*' => ['nullable', 'integer', 'between:0,5'],
            'families' => ['nullable', 'array', 'max:12'],
            'families.*' => ['string', Rule::exists('aroma_families', 'key')],
            'price_chf' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ]);
        if ($unknown = array_diff(array_keys($data['axes'] ?? []), Axis::query()->pluck('key')->all())) {
            throw ValidationException::withMessages(['axes' => 'Axe inconnu : '.implode(', ', $unknown)]);
        }

        return [
            'name' => $data['name'],
            'category' => $data['category'] ?? null,
            'axes' => array_filter($data['axes'] ?? [], fn ($v) => $v !== null),
            'families' => array_values($data['families'] ?? []),
            'price_chf' => $data['price_chf'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function present(PurchaseIdea $i): array
    {
        return [
            'id' => $i->uuid,
            'name' => $i->name,
            'criteria' => $i->criteria,
            'analysis' => $i->analysis,
            'analysedAt' => $i->analysed_at->toIso8601String(),
            'note' => $i->note,
            'status' => $i->status,
            'updatedAt' => $i->updated_at?->toIso8601String(),
        ];
    }
}
