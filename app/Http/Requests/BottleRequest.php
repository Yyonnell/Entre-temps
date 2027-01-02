<?php

namespace App\Http\Requests;

use App\Ai\Label\BottleReading;
use App\Ai\Label\BottleResearch;
use App\Models\Axis;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Saisie manuelle d'une référence (création et modification), sans IA. */
class BottleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $byAi = implode(',', [...BottleReading::FIELDS, 'category', 'story_text', ...BottleResearch::CLASSIFICATION, BottleResearch::DETAILS]);
        $axisKeys = Axis::query()->pluck('key')->all();

        return [
            'category' => ['required', 'string', Rule::exists('categories', 'slug')],
            'subcategory' => ['nullable', 'string', Rule::exists('categories', 'slug')->whereNotNull('parent_id')],
            'name' => ['required', 'string', 'max:200'],
            'brand' => ['nullable', 'string', 'max:120'],
            'expression' => ['nullable', 'string', 'max:160'],
            'producer' => ['nullable', 'string', 'max:160'],
            'distillery' => ['nullable', 'string', 'max:160'],
            'bottler' => ['nullable', 'string', 'max:160'],
            'bottler_type' => ['nullable', Rule::in(['official', 'independent', 'unknown'])],
            'country' => ['nullable', 'string', 'max:80'],
            'country_code' => ['nullable', 'string', 'regex:/^[A-Z]{2}$/'],
            'region' => ['nullable', 'string', 'max:120'],
            'abv' => ['nullable', 'numeric', 'min:0', 'max:99.9'],
            'age_years' => ['nullable', 'integer', 'min:0', 'max:100'],
            'age_statement' => ['nullable', 'string', 'max:60'],
            'vintage' => ['nullable', 'integer', 'min:1800', 'max:2100'],
            'bottled_year' => ['nullable', 'integer', 'min:1800', 'max:2100'],
            'edition' => ['nullable', 'string', 'max:160'],
            'batch' => ['nullable', 'string', 'max:80'],
            'cask' => ['nullable', 'string', 'max:200'],
            'volume_ml' => ['nullable', 'integer', 'min:20', 'max:6000'],
            'character' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'nose' => ['nullable', 'string', 'max:1000'],
            'palate' => ['nullable', 'string', 'max:1000'],
            'finish' => ['nullable', 'string', 'max:1000'],
            'story_title' => ['nullable', 'string', 'max:160'],
            'story_text' => ['nullable', 'string', 'max:2000'],
            'story_validated' => ['boolean'],
            'story_revalidated' => ['boolean'],
            'published' => ['boolean'],
            'type_details' => ['nullable', 'array'],
            'families' => ['array'],
            'families.*' => ['string', Rule::exists('aroma_families', 'key')],
            'tags' => ['array', 'max:20'],
            'tags.*' => ['string', 'min:1', 'max:60'],
            'axes' => ['array'],
            'axes.*' => ['array'],
            'axes.*.value' => ['nullable', 'integer', 'min:0', 'max:5'],
            'axes.*.certainty' => ['nullable', Rule::in(['unknown', 'estimated', 'sourced', 'verified_by_owner'])],
            'sources' => ['array', 'max:20'],
            'sources.*.id' => ['nullable', 'integer'],
            'sources.*.type' => ['required', Rule::in(['official', 'specialist', 'merchant', 'database', 'label', 'owner', 'other'])],
            'sources.*.title' => ['required', 'string', 'max:200'],
            'sources.*.url' => ['nullable', 'url:http,https', 'max:2048'],
            'sources.*.publisher' => ['nullable', 'string', 'max:160'],
            'sources.*.retrieved_at' => ['nullable', 'date'],
            'sources.*.notes' => ['nullable', 'string', 'max:2000'],
            // Champs préremplis par la lecture des photos et laissés tels quels (décision 0078) : leur origine est gardée.
            'ai_origins' => ['sometimes', 'array:'.$byAi],
            // L'anecdote vient toujours d'une page citée ou de l'étiquette, jamais d'une déduction.
            'ai_origins.story_text' => [Rule::in([BottleReading::PAGE, BottleReading::LABEL])],
            'ai_certain' => ['sometimes', 'array', 'list', 'max:60'],
            'ai_certain.*' => ['string', Rule::in(BottleReading::FIELDS)],
            'ai_origins.*' => [Rule::in(BottleReading::ORIGINS)],
            'ai_page' => ['nullable', 'url:https', 'max:500'],
            'ai_sources' => ['sometimes', 'array:'.$byAi],
            'ai_sources.*' => ['url:https', 'max:500'],
            // Passage qui prouve la valeur ou la synthèse (décision 0084) : gardé dans la provenance, jamais montré aux invités.
            'ai_proofs' => ['sometimes', 'array:'.$byAi],
            'ai_proofs.*' => ['string', 'max:1000'],
            // Classement : une preuve par valeur, avec son propre site.
            'ai_choices' => ['sometimes', 'array:'.implode(',', [...BottleResearch::CLASSIFICATION, BottleResearch::DETAILS, BottleResearch::AXES])],
            'ai_choices.*' => ['array', 'list', 'max:40'],
            'ai_choices.*.*' => ['array:key,url,passage'],
            'ai_choices.*.*.key' => ['required', 'string', 'max:60'],
            'ai_choices.*.*.url' => ['required', 'url:https', 'max:500'],
            'ai_choices.*.*.passage' => ['required', 'string', 'max:1000'],
            // Création malgré une référence identique déjà présente (choix explicite de Lionel).
            'confirm_duplicate' => ['boolean'],
        ] + collect($axisKeys)->mapWithKeys(fn ($k) => ["axes.{$k}" => ['array']])->all();
    }

    public function attributes(): array
    {
        return ['name' => 'nom', 'category' => 'catégorie', 'abv' => 'degré', 'volume_ml' => 'contenance'];
    }
}
