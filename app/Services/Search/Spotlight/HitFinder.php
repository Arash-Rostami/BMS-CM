<?php

namespace App\Services\Search\Spotlight;

use App\Models\EntityAttribute;
use App\Models\RegisteredOrder;
use App\Services\Search\SearchLinkService;
use App\Services\Search\Support\SearchLabels;
use App\Services\Search\Support\SearchRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class HitFinder
{
    private const HIT_LIMIT = 6;

    private const SECONDARY_LIMIT = 3;

    private const EAV_LIMIT = 20;

    private const EAV_THRESHOLD = 3;

    public function __construct(private SearchRegistry $registry) {}

    public function findHits(string $needle, array &$cut, ?string $only = null): array
    {
        if ($needle === '') {
            return [];
        }

        $meta = $this->registry->meta();
        $hits = [];

        foreach ($this->registry->all() as $key => $cfg) {
            if (($only === null || $only === $key) && $this->registry->can($cfg['model'])) {
                array_push($hits, ...$this->keyHits($key, $cfg, $meta[$key] ?? null, $needle, $cut, $only));
            }
        }

        return ! $only && count($hits) < self::EAV_THRESHOLD && mb_strlen($needle) >= self::EAV_THRESHOLD
            ? array_merge($hits, $this->eavHits($needle, $hits))
            : $hits;
    }

    public function userHits(int $userId): array
    {
        $hits = [];

        foreach ($this->registry->all() as $key => $cfg) {
            if (! $cfg['by_user'] || ! $this->registry->can($cfg['model'])) {
                continue;
            }

            foreach ($cfg['model']::where('user_id', $userId)->latest()->limit(self::SECONDARY_LIMIT)->get() as $record) {
                $hits[] = ['key' => $key, 'record' => $record, 'exact' => false];
            }
        }

        return $hits;
    }

    private function keyHits(string $key, array $cfg, ?array $meta, string $needle, array &$cut, ?string $only = null): array
    {
        $limit = $meta ? self::HIT_LIMIT : self::SECONDARY_LIMIT;
        $records = $this->matchRecords($cfg, $meta, $needle, $limit + 1, $only ? RegisteredOrder::LINKABLE_STATUSES[SearchLinkService::TYPES[$only]['relation']] ?? [] : []);

        if ($records->count() > $limit) {
            $cut[] = $key;
        }

        return $records->take($limit)
            ->map(fn ($record) => ['key' => $key, 'record' => $record, 'exact' => $this->isExact($record, $meta, $needle)])
            ->all();
    }

    private function matchRecords(array $cfg, ?array $meta, string $needle, int $limit, array $statuses = []): Collection
    {
        $like = $this->like($needle);
        $query = (new $cfg['model'])->newQuery()->where(function ($q) use ($cfg, $like) {
            foreach ($cfg['search'] as $col) {
                $q->orWhereRaw($this->stripped($col).' like ?', [$like]);
            }
        })->when($statuses, fn ($q) => $q->whereHas('status', fn ($s) => $s->whereIn('english_name', $statuses)));

        if ($meta) {
            [$sql, $bindings] = $this->rankClause($this->ownNumbers($meta), $needle);
            $query->orderByRaw($sql, $bindings);
        }

        return $query->orderByDesc('id')->limit($limit)->get();
    }

    private function ownNumbers(?array $meta): array
    {
        return array_values(array_diff($meta['identifier'] ?? [], ['contract_no']));
    }

    private function rankClause(array $columns, string $needle): array
    {
        $prefix = addcslashes($needle, '%_\\').'%';
        $when = fn (string $operator) => implode(' or ', array_map(fn ($col) => $this->stripped($col)." {$operator} ?", $columns));

        return [
            "case when {$when('=')} then 0 when {$when('like')} then 1 else 2 end",
            [...array_fill(0, count($columns), $needle), ...array_fill(0, count($columns), $prefix)],
        ];
    }

    private function isExact(Model $record, ?array $meta, string $needle): bool
    {
        return collect($this->ownNumbers($meta))
            ->contains(fn ($col) => SearchLabels::normalizeTerm((string) $record->{$col}) === $needle);
    }

    private function eavHits(string $needle, array $present): array
    {
        $registry = $this->registry->all();
        $types = collect(SearchRegistry::PIPELINE)
            ->filter(fn ($key) => method_exists($registry[$key]['model'], 'extraAttributes') && $this->registry->can($registry[$key]['model']))
            ->mapWithKeys(fn ($key) => [(new $registry[$key]['model'])->getMorphClass() => $key]);

        if ($types->isEmpty()) {
            return [];
        }

        $rows = $this->eavRows($needle, $types->keys()->all());
        $known = array_map(fn ($hit) => $hit['key'].':'.$hit['record']->id, $present);
        $hits = [];

        foreach ($rows->groupBy('entity_type') as $type => $group) {
            $key = $types[$type];
            foreach ($registry[$key]['model']::whereKey($group->pluck('entity_id')->unique()->all())->get() as $record) {
                if (! in_array("{$key}:{$record->id}", $known, true)) {
                    $hits[] = ['key' => $key, 'record' => $record, 'exact' => false];
                }
            }
        }

        return $hits;
    }

    private function eavRows(string $needle, array $types): Collection
    {
        $like = $this->like($needle);
        $scalar = "json_type(`value`) in ('STRING', 'INTEGER', 'DOUBLE', 'UNSIGNED INTEGER')";

        return EntityAttribute::query()
            ->whereIn('entity_type', $types)
            ->where(fn ($q) => $q
                ->whereRaw('lower('.$this->stripped('key').') like ?', [$like])
                ->orWhereRaw("({$scalar} and lower(".$this->strip('json_unquote(`value`)').') like ?)', [$like]))
            ->limit(self::EAV_LIMIT)
            ->get(['entity_type', 'entity_id', 'key']);
    }

    private function like(string $needle): string
    {
        return '%'.addcslashes($needle, '%_\\').'%';
    }

    private function stripped(string $column): string
    {
        return $this->strip("`{$column}`");
    }

    private function strip(string $sql): string
    {
        $literals = array_merge(["'-'", "' '", "'_'", "'/'"], array_map(fn ($code) => "char({$code} using utf8mb4)", range(9, 13)));

        return collect($literals)->reduce(fn ($sql, $literal) => "replace({$sql}, {$literal}, '')", $sql);
    }
}
