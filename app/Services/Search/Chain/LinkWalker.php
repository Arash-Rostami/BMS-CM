<?php

namespace App\Services\Search\Chain;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class LinkWalker
{
    public const WALK_ROUNDS = 3;

    public const STAGE_CAP = 50;

    public const LINKS = [
        ['registered_order_purchase_request', 'registeredOrder', 'registered_order_id', 'purchaseRequest', 'purchase_request_id'],
        ['proforma_invoice_registered_order', 'registeredOrder', 'registered_order_id', 'proformaInvoice', 'proforma_invoice_id'],
        ['registered_order_purchase_order', 'registeredOrder', 'registered_order_id', 'purchaseOrder', 'purchase_order_id'],
        ['proforma_invoice_purchase_request', 'proformaInvoice', 'proforma_invoice_id', 'purchaseRequest', 'purchase_request_id'],
        ['proforma_invoice_purchase_order', 'proformaInvoice', 'proforma_invoice_id', 'purchaseOrder', 'purchase_order_id'],
        ['purchase_order_purchase_request', 'purchaseOrder', 'purchase_order_id', 'purchaseRequest', 'purchase_request_id'],
    ];

    private const STAGE_TABLES = [
        'purchaseRequest' => 'purchase_requests',
        'proformaInvoice' => 'proforma_invoices',
        'purchaseOrder' => 'purchase_orders',
        'registeredOrder' => 'registered_orders',
    ];

    private array $expanded = [];

    private string $reserved = '';

    public function reserve(string $key): void
    {
        $this->reserved = $key;
    }

    public function walkLinks(array $seed, bool $crossOrders, array &$truncated = [], array &$edges = [], ?int $order = null): array
    {
        $found = array_map(fn ($ids) => array_fill_keys($ids, ['depth' => 0, 'via' => null]), $seed);
        $frontier = $seed;

        for ($depth = 1; $depth <= self::WALK_ROUNDS && $frontier; $depth++) {
            $next = [];
            $round = $this->roundEdges($frontier, $crossOrders || $depth === 1);

            foreach ($order && $depth >= 2 ? $this->withoutForeign($round, $found, $order) : $round as $edge) {
                $edges[] = $edge;
                $this->discover($found, $next, $edge, $depth, $truncated);
            }

            $frontier = array_diff_key($next, ['registeredOrder' => true]);
        }

        return $found;
    }

    private function roundEdges(array $frontier, bool $withOrders): array
    {
        [$edges, $fresh] = $this->cachedEdges($frontier);
        $queried = $this->waveEdges($fresh, $withOrders);

        if ($withOrders) {
            $this->remember($fresh, $queried);
        }

        $edges = array_merge($edges, $queried);
        $edges = $withOrders ? $edges : array_filter($edges, fn ($edge) => $edge[0] !== 'registeredOrder' && $edge[2] !== 'registeredOrder');
        usort($edges, fn ($a, $b) => [$a[2], $b[3], $a[0], $a[1]] <=> [$b[2], $a[3], $b[0], $b[1]]);

        return $edges;
    }

    private function cachedEdges(array $frontier): array
    {
        $edges = [];
        $fresh = [];

        foreach ($frontier as $stage => $ids) {
            foreach ($ids as $id) {
                if (isset($this->expanded["{$stage}:{$id}"])) {
                    array_push($edges, ...$this->expanded["{$stage}:{$id}"]);
                } else {
                    $fresh[$stage][] = $id;
                }
            }
        }

        return [$edges, $fresh];
    }

    private function remember(array $fresh, array $edges): void
    {
        foreach ($fresh as $stage => $ids) {
            foreach ($ids as $id) {
                $this->expanded["{$stage}:{$id}"] = [];
            }
        }

        foreach ($edges as $edge) {
            $this->expanded["{$edge[0]}:{$edge[1]}"][] = $edge;
        }
    }

    private function discover(array &$found, array &$next, array $edge, int $depth, array &$truncated): void
    {
        [$from, $parent, $to, $child] = $edge;

        if (isset($found[$to][$child])) {
            return;
        }

        if (count($found[$to] ?? []) >= self::STAGE_CAP && "{$to}:{$child}" !== $this->reserved) {
            $truncated[$to] = true;

            return;
        }

        $found[$to][$child] = ['depth' => $depth, 'via' => [$from, $parent]];
        $next[$to][] = $child;
    }

    private function withoutForeign(array $edges, array $found, int $order): array
    {
        $candidates = [];

        foreach ($edges as [, , $to, $child]) {
            if (! isset($found[$to][$child])) {
                $candidates[$to][] = $child;
            }
        }

        $foreign = $this->foreignNodes($candidates, $order);

        return array_values(array_filter($edges, fn ($edge) => ! isset($foreign["{$edge[2]}:{$edge[3]}"])));
    }

    private function foreignNodes(array $candidates, int $order): array
    {
        $union = null;

        foreach (self::LINKS as [$table, $from, $roColumn, $stage, $column]) {
            $ids = $from === 'registeredOrder' ? array_unique($candidates[$stage] ?? []) : [];
            if (! $ids) {
                continue;
            }

            $part = DB::table($table)
                ->join('registered_orders', 'registered_orders.id', '=', "{$table}.{$roColumn}")
                ->whereNull('registered_orders.deleted_at')
                ->whereIn("{$table}.{$column}", $ids)
                ->where("{$table}.{$roColumn}", '!=', $order)
                ->selectRaw("'{$stage}' as stage, {$table}.{$column} as node_id");
            $union = $union ? $union->unionAll($part) : $part;
        }

        return $union ? $union->get()->mapWithKeys(fn ($row) => ["{$row->stage}:{$row->node_id}" => true])->all() : [];
    }

    private function activeLinks(array $frontier, bool $withOrders): array
    {
        return array_filter(self::LINKS, fn ($link) => ($withOrders || $link[1] !== 'registeredOrder')
            && (! empty($frontier[$link[1]]) || ! empty($frontier[$link[3]])));
    }

    private function waveEdges(array $frontier, bool $withOrders): array
    {
        $union = null;

        foreach ($this->activeLinks($frontier, $withOrders) as $link) {
            $part = $this->linkQuery($link, $frontier);
            $union = $union ? $union->unionAll($part) : $part;
        }

        $edges = [];
        $rows = $union ? $union->get() : [];
        foreach ($rows as $row) {
            [$x, $y] = [(int) $row->left_id, (int) $row->right_id];
            if (in_array($x, $frontier[$row->left_stage] ?? [], true)) {
                $edges[] = [$row->left_stage, $x, $row->right_stage, $y];
            }
            if (in_array($y, $frontier[$row->right_stage] ?? [], true)) {
                $edges[] = [$row->right_stage, $y, $row->left_stage, $x];
            }
        }

        return $edges;
    }

    private function linkQuery(array $link, array $frontier): Builder
    {
        [$table, $a, $colA, $b, $colB] = $link;
        [$tableA, $tableB] = [self::STAGE_TABLES[$a], self::STAGE_TABLES[$b]];

        return DB::table($table)
            ->join($tableA, "{$tableA}.id", '=', "{$table}.{$colA}")
            ->join($tableB, "{$tableB}.id", '=', "{$table}.{$colB}")
            ->whereNull("{$tableA}.deleted_at")
            ->whereNull("{$tableB}.deleted_at")
            ->where(function ($q) use ($frontier, $table, $a, $colA, $b, $colB) {
                $q->when(! empty($frontier[$a]), fn ($q) => $q->whereIn("{$table}.{$colA}", $frontier[$a]))
                    ->when(! empty($frontier[$b]), fn ($q) => $q->orWhereIn("{$table}.{$colB}", $frontier[$b]));
            })
            ->selectRaw("'{$a}' as left_stage, {$table}.{$colA} as left_id, '{$b}' as right_stage, {$table}.{$colB} as right_id");
    }
}
