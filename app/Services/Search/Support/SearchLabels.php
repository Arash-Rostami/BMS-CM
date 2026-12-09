<?php

namespace App\Services\Search\Support;

use App\Models\Status;
use App\Services\Imports\LocalizedMatcher;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

final class SearchLabels
{
    public const SEPARATORS = '[-\s_\/]+';

    public static function normalizeTerm(string $term): string
    {
        return preg_replace('/'.self::SEPARATORS.'/u', '', mb_strtolower(trim(LocalizedMatcher::foldDigits($term)))) ?? '';
    }

    public static function mismatches(array $compare, Model $r, ?array $baseline): array
    {
        $diff = [];

        foreach ($compare as $kind => $col) {
            $own = $r->{$col};
            $base = $baseline[$kind] ?? null;

            if (filled($own) && filled($base) && self::normalizeTerm((string) $own) !== self::normalizeTerm((string) $base)) {
                $diff[$kind] = $own;
            }
        }

        return $diff;
    }

    public static function contractOf(Model $record): ?string
    {
        $contract = $record->getAttributes()['contract_no'] ?? null;

        return filled($contract) ? (string) $contract : null;
    }

    public static function d(mixed $value, bool $withTime = false): ?string
    {
        if (is_null($value)) {
            return null;
        }
        try {
            return adaptiveDate($value instanceof DateTimeInterface ? $value : Carbon::parse($value), $withTime);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function formatMoney(mixed $amount, ?string $currency = null): ?string
    {
        if ($amount === null || $amount === '') {
            return null;
        }

        return delimiter($amount, $currency);
    }

    public static function formatDate(mixed $val): ?string
    {
        return $val ? self::d($val) : null;
    }

    public static function enumLabel(string $lang, mixed $value): mixed
    {
        $key = $lang.'.'.mb_strtolower((string) $value);
        $label = __($key);

        return $value === null || $value === '' || $label === $key ? $value : $label;
    }

    public static function fieldLabel(string $key, string $col): string
    {
        $field = preg_replace('/_id$/', '', $col);
        $resolved = __("resources/{$key}/strings.form.{$field}");

        return str_starts_with($resolved, "resources/{$key}/") ? ucfirst(str_replace('_', ' ', $field)) : $resolved;
    }

    public static function primaryIdentifier(Model $r, array $cols): string
    {
        foreach ($cols as $c) {
            if (! is_null($r->{$c}) && $r->{$c} !== '') {
                return (string) $r->{$c};
            }
        }

        return '#'.$r->id;
    }

    public static function byLine(Model $record): array
    {
        return [
            'creator' => $record->user_id,
            'editor' => $record->updated_by_id !== $record->user_id ? $record->updated_by_id : null,
            'at' => self::d($record->updated_at),
        ];
    }

    public static function statusMap(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids ? Status::withTrashed()->whereIn('id', $ids)->get()
            ->mapWithKeys(fn ($s) => [$s->id => ['label' => $s->localized_name, 'en' => $s->english_name, 'live' => ! $s->trashed()]])->all() : [];
    }

    public static function labelMap(string $model, array $ids, callable $label): array
    {
        $map = self::resolveMap($model, $ids, $label);

        foreach (array_filter($ids) as $id) {
            $map[$id] ??= "#{$id}";
        }

        return $map;
    }

    private static function resolveMap(string $model, array $ids, callable $label): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if (! $ids) {
            return [];
        }

        return $model::whereIn('id', $ids)->get()->mapWithKeys(fn ($m) => [$m->id => $label($m)])->all();
    }
}
