<?php

namespace App\Services\Search\Chain;

use App\Models\Custom;
use App\Models\PurchaseOrder;
use App\Models\RegisteredOrder;
use App\Services\Search\Support\SearchRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class ChainContext
{
    public function __construct(private SearchRegistry $registry, private LinkWalker $walker) {}

    public function build(string $type, Model $anchor, array $registry, array $meta, array &$truncated): array
    {
        $this->walker->reserve("{$type}:{$anchor->id}");
        [$ref, $others] = $this->resolveReference($type, $anchor, $meta);
        $order = $ref[0] === 'registeredOrder' ? $ref[1] : null;
        $found = $this->walker->walkLinks([$ref[0] => [$ref[1]]], false, $truncated, order: $order);
        $ctx = $this->contextOf([$type, $anchor->id], $ref, $others, $found, $registry, $meta);

        $this->fetchStages($found, $ctx, $truncated);
        if (! $ctx['stages'][$type]->has($anchor->id)) {
            $ctx['stages'][$type] = $ctx['stages'][$type]->take(LinkWalker::STAGE_CAP - 1)->put($anchor->id, $anchor);
        }

        return $this->withBaseline($ctx, $meta[$ref[0]]['compare']);
    }

    private function contextOf(array $anchor, array $ref, array $others, array $found, array $registry, array $meta): array
    {
        return [
            'ids' => array_map('array_keys', $found),
            'roIds' => $ref[0] === 'registeredOrder' ? [$ref[1]] : [],
            'poIds' => [],
            'shipmentIds' => [],
            'ref' => $ref,
            'others' => $others,
            'anchor' => $anchor,
            'registry' => $registry,
            'meta' => $meta,
            'audit' => auth()->user()?->can('activity.view') ?? false,
        ];
    }

    private function withBaseline(array $ctx, array $compare): array
    {
        $ctx['refRecord'] = $ctx['stages'][$ctx['ref'][0]]->get($ctx['ref'][1]);
        $ctx['baseline'] = $ctx['refRecord'] ? array_map(fn ($col) => $ctx['refRecord']->{$col}, $compare) : null;

        return $ctx;
    }

    private function resolveReference(string $type, Model $anchor, array $meta): array
    {
        if (! $this->registry->can(RegisteredOrder::class)) {
            return [$this->ownReference($type, $anchor), []];
        }

        $ros = $this->resolveRoIds($anchor, $meta[$type]['ros']);
        sort($ros);

        if (! $ros) {
            $reach = $this->walker->walkLinks($this->walkSeed($type, $anchor), true)['registeredOrder'] ?? [];
            uksort($reach, fn ($a, $b) => [$reach[$a]['depth'], $a] <=> [$reach[$b]['depth'], $b]);
            $ros = array_keys($reach);
        }

        return $ros ? [['registeredOrder', $ros[0]], array_slice($ros, 1)] : [$this->ownReference($type, $anchor), []];
    }

    private function ownReference(string $type, Model $anchor): array
    {
        $live = $type === 'payment' && $anchor->targetable_type === PurchaseOrder::class && $this->registry->can(PurchaseOrder::class)
            && PurchaseOrder::whereKey($anchor->targetable_id)->exists();

        return $live ? ['purchaseOrder', (int) $anchor->targetable_id] : [$type, $anchor->id];
    }

    private function walkSeed(string $type, Model $anchor): array
    {
        if ($type !== 'payment') {
            return [$type => [$anchor->id]];
        }

        return $anchor->targetable_type === PurchaseOrder::class ? ['purchaseOrder' => [(int) $anchor->targetable_id]] : [];
    }

    private function fetchStages(array $found, array &$ctx, array &$truncated): void
    {
        $stages = [];

        foreach (SearchRegistry::PIPELINE as $key) {
            $records = $this->needsFetch($key, $ctx) ? $ctx['meta'][$key]['fetch']($ctx)->orderByDesc('id')->limit(LinkWalker::STAGE_CAP + 1)->get() : collect();
            $stages[$key] = $this->capped($records->keyBy('id'), $key, $ctx['anchor'], $truncated);

            if ($key === 'registeredOrder') {
                $stages = $this->keepLinked($found, $stages, $ctx);
            }
            if ($key === 'shipment') {
                $ctx['shipmentIds'] = $stages[$key]->keys()->all();
            }
        }

        $ctx['stages'] = $stages;
    }

    private function capped(Collection $records, string $key, array $anchor, array &$truncated): Collection
    {
        $truncated[$key] = ($truncated[$key] ?? false) || $records->count() > LinkWalker::STAGE_CAP;
        $kept = $records->take(LinkWalker::STAGE_CAP);

        if ($anchor[0] === $key && ! $kept->has($anchor[1]) && $records->has($anchor[1])) {
            return $kept->take(LinkWalker::STAGE_CAP - 1)->put($anchor[1], $records[$anchor[1]]);
        }

        return $kept;
    }

    private function needsFetch(string $key, array $ctx): bool
    {
        $parents = match ($key) {
            'bankProfile', 'shipment' => $ctx['roIds'],
            'payment' => array_merge($ctx['roIds'], $ctx['poIds']),
            'custom' => array_merge($ctx['roIds'], $ctx['shipmentIds']),
            default => $ctx['ids'][$key] ?? [],
        };

        $visible = $this->registry->can($ctx['registry'][$key]['model'])
            || in_array($key, SearchRegistry::LINK_STAGES, true)
            || ($key === 'shipment' && $this->registry->can(Custom::class));

        return $parents && $visible;
    }

    private function keepLinked(array $found, array $stages, array &$ctx): array
    {
        $ctx['kept'] = $this->prune($found, $stages);

        foreach (SearchRegistry::LINK_STAGES as $stage) {
            $stages[$stage] = $stages[$stage]->only(array_keys($ctx['kept'][$stage] ?? []))->keyBy('id');
        }
        $ctx['poIds'] = array_keys($ctx['kept']['purchaseOrder'] ?? []);

        return $stages;
    }

    private function prune(array $found, array $stages): array
    {
        $nodes = [];
        foreach ($found as $stage => $ids) {
            foreach ($ids as $id => $node) {
                $nodes[] = [$stage, $id, $node];
            }
        }
        usort($nodes, fn ($x, $y) => $x[2]['depth'] <=> $y[2]['depth']);

        $kept = [];
        foreach ($nodes as [$stage, $id, $node]) {
            $via = $node['via'];
            if (isset($stages[$stage]) && $stages[$stage]->has($id) && (! $via || isset($kept[$via[0]][$via[1]]))) {
                $kept[$stage][$id] = $node;
            }
        }

        return $kept;
    }

    private function resolveRoIds(Model $anchor, array $ros): array
    {
        if (! empty($ros['self'])) {
            return [$anchor->id];
        }

        if (! empty($ros['payment'])) {
            return match ($anchor->targetable_type) {
                RegisteredOrder::class => RegisteredOrder::whereKey($anchor->targetable_id)->pluck('id')->all(),
                PurchaseOrder::class => RegisteredOrder::query()
                    ->join('registered_order_purchase_order as pivot', 'pivot.registered_order_id', '=', 'registered_orders.id')
                    ->join('purchase_orders', 'purchase_orders.id', '=', 'pivot.purchase_order_id')
                    ->whereNull('purchase_orders.deleted_at')
                    ->where('pivot.purchase_order_id', $anchor->targetable_id)
                    ->pluck('registered_orders.id')->all(),
                default => [],
            };
        }

        $relation = $ros['relation'] ?? null;
        if (! $relation) {
            return [];
        }

        $anchor->loadMissing($relation);
        $related = $anchor->{$relation};

        if ($related instanceof Collection) {
            return $related->modelKeys();
        }

        return $related ? [$related->id] : [];
    }
}
