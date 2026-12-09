<?php

namespace App\Services\Search;

use App\Models\Company;
use App\Models\Currency;
use App\Models\RegisteredOrder;
use App\Services\Search\Chain\LinkWalker;
use App\Services\Search\Support\SearchLabels;
use App\Services\Search\Support\SearchRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

final class SearchAuditor
{
    public const CHECKS = ['indirect', 'orphan', 'mismatch'];

    public const ROW_CAP = 30;

    public const SEGMENT = 100;

    public const MAX_SEGMENTS = 10;

    public const DETAIL_CAP = self::ROW_CAP;

    private const NAME_WITH = [
        'purchaseRequest' => ['status', 'costCenter', 'department', 'requester'],
        'proformaInvoice' => ['sellerCompany', 'buyerCompany'],
        'purchaseOrder' => ['creator', 'status'],
        'registeredOrder' => ['sellerCompany', 'buyerCompany'],
    ];

    private const NAME_COLUMNS = [
        'purchaseRequest' => ['status_id', 'cost_center_id', 'department_id', 'requester_id'],
        'proformaInvoice' => ['seller_id', 'buyer_id'],
        'purchaseOrder' => ['user_id', 'status_id'],
        'registeredOrder' => ['seller_id', 'buyer_id', 'status_id'],
    ];

    private ?array $meta = null;

    private ?array $directs = null;

    private int $segment = self::SEGMENT;

    private int $detailCap = self::DETAIL_CAP;

    public function __construct(private SearchRegistry $registry) {}

    public function withDetailCap(int $size): static
    {
        $clone = clone $this;
        $clone->detailCap = max(1, $size);

        return $clone;
    }

    public function withSegment(int $size): static
    {
        $clone = clone $this;
        $clone->segment = max(1, $size);

        return $clone;
    }

    /**
     * @return array{check: string, rows: array<int, array<string, mixed>>, capped: bool, window_ended: bool, truncated: bool, unavailable: bool}
     */
    public function run(string $check): array
    {
        $empty = ['check' => $check, 'limit' => self::ROW_CAP, 'checked' => [], 'rows' => [], 'capped' => false, 'window_ended' => false, 'truncated' => false, 'unavailable' => false];

        if ($this->unavailable($check)) {
            return ['unavailable' => true] + $empty;
        }

        [$rows, $capped, $windowEnded] = match ($check) {
            'indirect' => $this->indirect(),
            'orphan' => $this->orphan(),
            'mismatch' => $this->mismatch(),
            default => [[], false, false],
        };

        return [
            'checked' => $this->checked($check),
            'rows' => array_slice($rows, 0, self::ROW_CAP),
            'capped' => $capped,
            'window_ended' => $windowEnded,
            'truncated' => $capped || $windowEnded,
        ] + $empty;
    }

    private function unavailable(string $check): bool
    {
        $orders = $this->registry->can(RegisteredOrder::class);

        return match ($check) {
            'orphan' => $this->viewableTypes() === [],
            'indirect' => ! $orders || $this->viewableTypes() === [],
            'mismatch' => ! $orders || $this->comparableTypes() === [],
            default => false,
        };
    }

    private function checked(string $check): array
    {
        $types = match ($check) {
            'orphan', 'indirect' => array_keys($this->viewableTypes()),
            'mismatch' => $this->comparableTypes(),
            default => [],
        };

        return array_map(
            fn (string $type) => $this->registry->all()[$type]['label'],
            $check === 'orphan' || ! $types ? $types : [...$types, 'registeredOrder']
        );
    }

    private function viewableTypes(): array
    {
        return array_filter(
            array_map(fn (array $cfg) => $cfg['model'], SearchLinkService::TYPES),
            fn (string $model) => $this->registry->can($model)
        );
    }

    private function walk(array $sources, callable $step): array
    {
        $cursors = [];
        $rows = [];
        $open = $sources;
        $fetches = 0;

        while ($open && $fetches < self::MAX_SEGMENTS && count($rows) <= self::ROW_CAP) {
            foreach ($open as $key => $model) {
                if ($fetches++ >= self::MAX_SEGMENTS) {
                    break;
                }

                [$ids, $more] = $this->segmentIds($model, $cursors[$key]);

                if (! $more) {
                    unset($open[$key]);
                }

                if ($ids) {
                    array_push($rows, ...$this->withStatus($step($key, $ids)));
                }
            }
        }

        return [$rows, count($rows) > self::ROW_CAP, $open !== [] && $fetches >= self::MAX_SEGMENTS];
    }

    private function segmentIds(string $model, ?int &$cursor): array
    {
        $ids = $model::query()
            ->when($cursor, fn ($q) => $q->where('id', '<', $cursor))
            ->orderByDesc('id')->limit($this->segment + 1)->pluck('id')->all();

        $more = count($ids) > $this->segment;
        $ids = array_slice($ids, 0, $this->segment);
        $cursor = $ids ? end($ids) : $cursor;

        return [$ids, $more];
    }

    private function indirect(): array
    {
        return $this->walk(['registeredOrder' => RegisteredOrder::class], fn ($key, array $ids) => $this->indirectRows($ids));
    }

    private function indirectRows(array $ids): array
    {
        $pairs = $this->indirectPairs($ids);

        if (! $pairs) {
            return [];
        }

        krsort($pairs);
        $orders = $this->orders(array_keys($pairs));
        $records = $this->records($pairs);
        $rows = [];

        foreach ($pairs as $roId => $byType) {
            $children = $this->indirectChildren($byType, $records);

            if ($children && isset($orders[$roId])) {
                $rows[] = $this->row('registeredOrder', $orders[$roId], $children);
            }
        }

        return $rows;
    }

    private function indirectChildren(array $byType, array $records): array
    {
        $children = [];

        foreach ($byType as $type => $ids) {
            krsort($ids);

            foreach (array_keys($ids) as $id) {
                if ($record = $records[$type][$id] ?? null) {
                    $children[] = $this->child($type, $record);
                }
            }
        }

        return $children;
    }

    private function indirectPairs(array $roIds): array
    {
        $union = null;

        foreach (LinkWalker::LINKS as [$pivot, $a, $colA, $b, $colB]) {
            if ($a === 'registeredOrder') {
                continue;
            }

            foreach ([[$a, $colA, $b, $colB], [$b, $colB, $a, $colA]] as $side) {
                $part = $this->indirectQuery($roIds, $pivot, ...$side);
                $union = $union ? $union->unionAll($part) : $part;
            }
        }

        $pairs = [];

        foreach ($union->get() as $row) {
            $pairs[(int) $row->ro_id][$row->stage][(int) $row->x_id] = true;
        }

        return $pairs;
    }

    private function indirectQuery(array $roIds, string $pivot, string $y, string $yCol, string $x, string $xCol): Builder
    {
        [$yDirect, $yRoCol, $yDirectCol] = $this->direct($y);
        [$yTable, $xTable] = [$this->table($y), $this->table($x)];

        return DB::table($pivot)
            ->join($yTable, "{$yTable}.id", '=', "{$pivot}.{$yCol}")
            ->join($xTable, "{$xTable}.id", '=', "{$pivot}.{$xCol}")
            ->join($yDirect, "{$yDirect}.{$yDirectCol}", '=', "{$pivot}.{$yCol}")
            ->join('registered_orders', 'registered_orders.id', '=', "{$yDirect}.{$yRoCol}")
            ->whereIn('registered_orders.id', $roIds)
            ->whereNull(["{$yTable}.deleted_at", "{$xTable}.deleted_at", 'registered_orders.deleted_at'])
            ->whereNotExists(fn (Builder $q) => $this->linkedToOrder($q, $x, "{$xTable}.id"))
            ->selectRaw("registered_orders.id as ro_id, '{$x}' as stage, {$pivot}.{$xCol} as x_id");
    }

    private function orphan(): array
    {
        $sources = $this->viewableTypes();

        [$rows, $capped, $windowEnded] = $this->walk($sources, fn (string $type, array $ids) => $this->orphans($type, $ids));
        $rows = collect($rows)->sortBy([['at', 'desc'], ['id', 'desc']])->map(fn (array $row) => Arr::except($row, 'at'))->values();

        return [$rows->all(), $capped, $windowEnded];
    }

    private function orphans(string $type, array $ids): array
    {
        $table = $this->table($type);
        $query = SearchLinkService::TYPES[$type]['model']::query()
            ->select($this->columns($type))
            ->with(self::NAME_WITH[$type])
            ->whereIn('id', $ids);

        $query->getQuery()->whereNot(fn (Builder $q) => $this->reachesOrder($q, $type, "{$table}.id", LinkWalker::WALK_ROUNDS - 1));

        return $query->orderByDesc('id')->get()
            ->map(fn (Model $r) => $this->row($type, $r, []) + [
                'register_url' => $this->registry->registerUrl($type, $r->id),
                'at' => (int) $r->created_at?->getTimestamp(),
            ])
            ->all();
    }

    private function mismatch(): array
    {
        return $this->walk(['registeredOrder' => RegisteredOrder::class], fn ($key, array $ids) => $this->mismatchRows($ids));
    }

    private function mismatchRows(array $ids): array
    {
        $types = $this->comparableTypes();
        $baseline = $this->meta()['registeredOrder']['compare'];
        $orders = RegisteredOrder::query()
            ->select(array_unique([...$this->columns('registeredOrder'), ...array_values($baseline)]))
            ->with([...self::NAME_WITH['registeredOrder'], ...$this->relations($types)])
            ->whereIn('id', $ids)->orderByDesc('id')->get();
        $groups = [];

        foreach ($orders as $order) {
            $children = $this->mismatchChildren($order, $types, array_map(fn ($col) => $order->{$col}, $baseline));

            if ($children) {
                $groups[] = [$order, $children];
            }
        }

        $names = $this->diffNames(array_merge(...array_column($groups, 1)));

        return array_map(
            fn (array $g) => $this->row('registeredOrder', $g[0], array_map(fn (array $c) => $this->named($c, $names), $g[1])),
            $groups
        );
    }

    private function mismatchChildren(Model $order, array $types, array $baseline): array
    {
        $children = [];

        foreach ($types as $type) {
            foreach ($order->{SearchLinkService::TYPES[$type]['relation']} as $record) {
                $found = SearchLabels::mismatches($this->meta()[$type]['compare'], $record, $baseline);

                if ($found) {
                    $children[] = $this->child(
                        $type,
                        $record,
                        array_map(fn ($kind) => __("dashboard/strings.search_audit_kind_{$kind}"), array_keys($found)),
                        collect($found)->map(fn ($own, $kind) => [$own, $baseline[$kind]])->all()
                    );
                }
            }
        }

        return $children;
    }

    private function comparableTypes(): array
    {
        return array_values(array_filter(
            array_keys(SearchLinkService::TYPES),
            fn (string $type) => $this->meta()[$type]['compare'] !== [] && $this->registry->can(SearchLinkService::TYPES[$type]['model'])
        ));
    }

    private function relations(array $types): array
    {
        $relations = [];

        foreach ($types as $type) {
            $table = $this->table($type);
            $relation = SearchLinkService::TYPES[$type]['relation'];
            $columns = array_unique(array_map(fn ($col) => "{$table}.{$col}", [
                ...$this->columns($type), ...array_values($this->meta()[$type]['compare']),
            ]));
            $relations[$relation] = fn ($q) => $q->select($columns);

            foreach (self::NAME_WITH[$type] as $nested) {
                $relations[] = "{$relation}.{$nested}";
            }
        }

        return $relations;
    }

    private function reachesOrder(Builder $q, string $stage, string $idColumn, int $hops): void
    {
        $q->orWhereExists(fn (Builder $s) => $this->linkedToOrder($s, $stage, $idColumn));

        if ($hops < 1) {
            return;
        }

        foreach ($this->pairsOf($stage) as [$pivot, $ownCol, $other, $otherCol]) {
            $otherTable = $this->table($other);
            $q->orWhereExists(fn (Builder $s) => $s->selectRaw('1')->from($pivot)
                ->join($otherTable, "{$otherTable}.id", '=', "{$pivot}.{$otherCol}")
                ->whereNull("{$otherTable}.deleted_at")
                ->whereColumn("{$pivot}.{$ownCol}", $idColumn)
                ->where(fn (Builder $n) => $this->reachesOrder($n, $other, "{$otherTable}.id", $hops - 1)));
        }
    }

    private function linkedToOrder(Builder $q, string $stage, string $idColumn): Builder
    {
        [$table, $roCol, $col] = $this->direct($stage);

        return $q->selectRaw('1')->from($table)
            ->join('registered_orders', 'registered_orders.id', '=', "{$table}.{$roCol}")
            ->whereNull('registered_orders.deleted_at')
            ->whereColumn("{$table}.{$col}", $idColumn);
    }

    private function pairsOf(string $stage): array
    {
        $pairs = [];

        foreach (LinkWalker::LINKS as [$pivot, $a, $colA, $b, $colB]) {
            if ($a === 'registeredOrder') {
                continue;
            }

            if ($a === $stage) {
                $pairs[] = [$pivot, $colA, $b, $colB];
            } elseif ($b === $stage) {
                $pairs[] = [$pivot, $colB, $a, $colA];
            }
        }

        return $pairs;
    }

    private function direct(string $stage): array
    {
        return ($this->directs ??= collect(LinkWalker::LINKS)
            ->where(1, 'registeredOrder')
            ->mapWithKeys(fn (array $link) => [$link[3] => [$link[0], $link[2], $link[4]]])
            ->all())[$stage];
    }

    private function orders(array $ids)
    {
        return RegisteredOrder::query()
            ->select($this->columns('registeredOrder'))
            ->with(self::NAME_WITH['registeredOrder'])
            ->whereKey($ids)->get()->keyBy('id');
    }

    private function records(array $pairs): array
    {
        $ids = [];

        foreach ($pairs as $byType) {
            foreach ($byType as $type => $set) {
                $ids[$type] = [...($ids[$type] ?? []), ...array_keys($set)];
            }
        }

        $records = [];

        foreach ($ids as $type => $list) {
            $model = SearchLinkService::TYPES[$type]['model'];

            if ($this->registry->can($model)) {
                $records[$type] = $model::query()->select($this->columns($type))->with(self::NAME_WITH[$type])->whereKey(array_unique($list))->get()->keyBy('id');
            }
        }

        return $records;
    }

    private function withStatus(array $rows): array
    {
        $statuses = SearchLabels::statusMap(array_column($rows, '_status'));

        return array_map(function (array $row) use ($statuses) {
            $status = $statuses[$row['_status']] ?? null;
            unset($row['_status']);

            return $row + ['status' => $status['label'] ?? '', 'status_en' => $status['en'] ?? ''];
        }, $rows);
    }

    private function entry(string $type, Model $record): array
    {
        $cfg = $this->registry->all()[$type];

        return [
            'type' => $type,
            'id' => $record->id,
            'icon' => $cfg['icon'],
            'color' => $cfg['color'],
            'identifier' => SearchLabels::primaryIdentifier($record, $this->meta()[$type]['identifier']),
            'name' => $record->formatted_name_without_date,
            'contract' => SearchLabels::contractOf($record),
        ];
    }

    private function row(string $type, Model $record, array $children = []): array
    {
        $cfg = $this->registry->all()[$type];

        return $this->entry($type, $record) + [
            'label' => $cfg['label'],
            'theme' => SearchRegistry::THEME[$cfg['color']],
            'url' => ($cfg['url'])($record),
            'created' => SearchLabels::d($record->created_at),
            '_status' => $record->getAttributes()['status_id'] ?? null,
            'records' => array_slice($children, 0, $this->detailCap),
            'more' => max(0, count($children) - $this->detailCap),
        ];
    }

    private function child(string $type, Model $record, array $kinds = [], array $diffs = []): array
    {
        return $this->entry($type, $record) + ['kinds' => $kinds, 'diffs' => $diffs];
    }

    private function diffNames(array $children): array
    {
        $ids = ['company' => [], 'currency' => []];

        foreach ($children as $child) {
            foreach (array_intersect_key($child['diffs'], array_flip(['seller', 'buyer', 'currency'])) as $kind => $pair) {
                array_push($ids[$kind === 'currency' ? 'currency' : 'company'], ...$pair);
            }
        }

        $name = fn ($m) => $m->localized_name;

        $companies = SearchLabels::labelMap(Company::class, $ids['company'], $name);

        return [
            'seller' => $companies,
            'buyer' => $companies,
            'currency' => SearchLabels::labelMap(Currency::class, $ids['currency'], $name),
        ];
    }

    private function named(array $child, array $names): array
    {
        $shown = fn (string $kind, mixed $value) => isset($names[$kind]) ? $names[$kind][$value] : (string) ($kind === 'incoterms' ? SearchLabels::enumLabel('resources/registeredOrder/strings.general.delivery_terms', $value) : $value);

        $child['diffs'] = array_values(array_map(
            fn (string $kind, array $pair) => __('dashboard/strings.search_audit_difference', [
                'field' => __("dashboard/strings.search_audit_kind_{$kind}"),
                'record' => $shown($kind, $pair[0]),
                'order' => $shown($kind, $pair[1]),
            ]),
            array_keys($child['diffs']),
            $child['diffs']
        ));

        return $child;
    }

    private function columns(string $type): array
    {
        return array_values(array_unique([
            'id', 'created_at', ...$this->meta()[$type]['identifier'], ...self::NAME_COLUMNS[$type],
            ...array_filter([$this->meta()[$type]['compare']['contract'] ?? null]),
        ]));
    }

    private function table(string $stage): string
    {
        return (new ($this->registry->all()[$stage]['model']))->getTable();
    }

    private function meta(): array
    {
        return $this->meta ??= $this->registry->meta();
    }
}
