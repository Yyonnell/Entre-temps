<?php

namespace App\Services;

use App\Models\AromaFamily;
use App\Models\GuestTasting;
use App\Support\Perceptions;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Règles et valeurs d'une dégustation d'invité, communes au carnet, au rattachement et aux avis anonymes. */
final class TastingInput
{
    /** @return array<string, mixed> */
    public static function rules(string $prefix = '', bool $strict = false): array
    {
        $today = Carbon::now('Europe/Zurich')->format('Y-m-d');

        return [
            $prefix.'tasted_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.$today],
            $prefix.'rating' => ['nullable', 'integer', Rule::in(array_keys(GuestTasting::RATINGS))],
            $prefix.'comment' => ['nullable', 'string', 'max:2000'],
            $prefix.'flavors' => ['nullable', 'array', 'max:12'],
        ] + Perceptions::rules($prefix, $strict);
    }

    /** @return array<string, mixed> */
    public static function strictRules(): array
    {
        return self::rules(strict: true) + ['flavors.*' => ['string', 'distinct', Rule::in(AromaFamily::query()->pluck('key')->all())]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function values(array $data): array
    {
        $comment = isset($data['comment']) ? trim((string) $data['comment']) : '';

        return [
            'tasted_on' => $data['tasted_on'],
            'rating' => $data['rating'] ?? null,
            'comment' => $comment === '' ? null : $comment,
            'flavors' => array_values($data['flavors'] ?? []) ?: null,
        ] + (array_key_exists('perceptions', $data) ? ['perceptions' => Perceptions::clean($data['perceptions'])] : []);
    }
}
