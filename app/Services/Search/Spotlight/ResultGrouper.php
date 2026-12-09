<?php

namespace App\Services\Search\Spotlight;

use App\Models\PurchaseOrder;
use App\Models\RegisteredOrder;
use App\Models\User;
use App\Services\Search\Chain\LinkWalker;
use App\Services\Search\Support\SearchLabels;
use App\Services\Search\Support\SearchRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class ResultGrouper
{
    private const GROUPS = ['best', 'deal', 'unregistered', 'other'];

    private ?array $meta = null;

    public function __construct(private SearchRegistry $registry, private LinkWalker $walker) {}

    public function groupHits(array $hits): array
    {
        if (! $hits) {
            return [];
        }

        $hits = $this->attachOrders($hits);
        $roIds = array_values(array_unique(array_merge(...array_column($hits, 'ros'))));
        $ros = $roIds && $this->registry->can(RegisteredOrder::class) ? RegisteredOrder::whereKey($roIds)->get()->keyBy('id') : collect();
        $hits = array_map(fn ($hit) => ['ros' => array_values(array_filter($hit['ros'], fn ($ro) => $ros->has($ro)))] + $hit, $hits);
        $cards = $this->assembleCards($hits, $ros, $this->registry->all());

        usort($cards, fn ($a, $b) => array_search($a['group'], self::GROUPS, true) <=> array_search($b['group'], self::GROUPS, true));

        return $cards;
    }

    public function withLookups(array $cards): array
    {
        $chips = array_merge(...array_map(fn ($card) => $card['matched'], $cards) ?: [[]]);
        $statuses = SearchLabels::statusMap(array_merge(array_column($cards, '_status'), array_column($chips, '_status')));
        $by = array_column($cards, 'by');
        $users = SearchLabels::labelMap(User::class, array_merge(array_column($by, 'creator'), array_column($by, 'editor')), fn ($u) => $u->name);

        return array_map(function ($card) use ($statuses, $users) {
            $status = $statuses[$card['_status']] ?? null;
            unset($card['_status']);
            $card['matched'] = array_map(fn ($chip) => array_diff_key($chip, ['_status' => 1]) + ['status_en' => $statuses[$chip['_status'] ?? null]['en'] ?? ''], $card['matched']);
            $card['by'] = ['creator' => $users[$card['by']['creator']] ?? null, 'editor' => $users[$card['by']['editor']] ?? null, 'at' => $card['by']['at']];

            return $card + ['status' => $status['label'] ?? '', 'status_en' => $status['en'] ?? ''];
        }, $cards);
    }

    public function truncatedGroups(array $cards, array $cut): array
    {
        $groups = [];

        foreach ($cards as $card) {
            $types = array_merge([$card['type']], array_column($card['matched'], 'type'));

            if (array_intersect($types, $cut)) {
                $groups[$card['group']] = true;
            }
        }

        return array_keys($groups);
    }

    public function buildBreadcrumb(array $found): array
    {
        $stages = SearchRegistry::PIPELINE;
        $lastFoundIndex = max(array_keys(array_intersect($stages, $found)) ?: [-1]);
        $registry = $this->registry->all();
        $breadcrumb = [];

        foreach ($stages as $i => $stage) {
            $breadcrumb[$stage] = [
                'state' => in_array($stage, $found) ? 'completed' : ($i < $lastFoundIndex ? 'missing' : 'upcoming'),
                'label' => $registry[$stage]['label'] ?? $stage,
            ];
        }

        return $breadcrumb;
    }

    private function attachOrders(array $hits): array
    {
        if (! $this->registry->can(RegisteredOrder::class)) {
            return array_map(fn ($hit) => $hit + ['ros' => []], $hits);
        }

        $seed = $this->orderSeed($hits);
        $adjacency = $seed ? $this->adjacencyOf($seed) : [];

        foreach ($hits as &$hit) {
            $hit['ros'] = $this->ordersOf($hit, $adjacency);
        }
        unset($hit);

        return $hits;
    }

    private function orderSeed(array $hits): array
    {
        $seed = [];

        foreach ($hits as $hit) {
            $record = $hit['record'];

            if ($hit['key'] === 'payment' && $record->targetable_type === PurchaseOrder::class) {
                $seed['purchaseOrder'][] = (int) $record->targetable_id;
            } elseif (in_array($hit['key'], ['purchaseRequest', 'proformaInvoice', 'purchaseOrder'], true)) {
                $seed[$hit['key']][] = $record->id;
            }
        }

        return array_map(fn ($ids) => array_values(array_unique($ids)), $seed);
    }

    private function adjacencyOf(array $seed): array
    {
        $edges = [];
        $discard = [];
        $this->walker->walkLinks($seed, true, $discard, $edges);

        $adjacency = [];
        foreach ($edges as [$from, $parent, $to, $child]) {
            $adjacency["{$from}:{$parent}"][] = [$to, $child];
        }

        return $adjacency;
    }

    private function ordersOf(array $hit, array $adjacency): array
    {
        $record = $hit['record'];

        return match ($hit['key']) {
            'registeredOrder' => [$record->id],
            'bankProfile', 'shipment', 'custom' => array_values(array_filter([$record->registered_order_id])),
            'payment' => match ($record->targetable_type) {
                RegisteredOrder::class => [(int) $record->targetable_id],
                PurchaseOrder::class => $this->nearestOrders("purchaseOrder:{$record->targetable_id}", $adjacency),
                default => [],
            },
            'purchaseRequest', 'proformaInvoice', 'purchaseOrder' => $this->nearestOrders("{$hit['key']}:{$record->id}", $adjacency),
            default => [],
        };
    }

    private function nearestOrders(string $start, array $adjacency): array
    {
        $seen = [$start => true];
        $level = [$start];

        for ($depth = 1; $depth <= LinkWalker::WALK_ROUNDS && $level; $depth++) {
            [$level, $ros] = $this->descend($level, $adjacency, $seen);

            if ($ros) {
                sort($ros);

                return $ros;
            }
        }

        return [];
    }

    private function descend(array $level, array $adjacency, array &$seen): array
    {
        $next = [];
        $ros = [];

        foreach ($level as $node) {
            foreach ($adjacency[$node] ?? [] as [$stage, $id]) {
                if (isset($seen["{$stage}:{$id}"])) {
                    continue;
                }
                $seen["{$stage}:{$id}"] = true;
                $next[] = "{$stage}:{$id}";

                if ($stage === 'registeredOrder') {
                    $ros[] = $id;
                }
            }
        }

        return [$next, $ros];
    }

    private function assembleCards(array $hits, Collection $ros, array $registry): array
    {
        $cards = [];

        foreach ($hits as $hit) {
            if ($hit['exact']) {
                $cards[$this->cardKey($hit)] = $this->hitCard($hit, $registry, 'best');
            }
        }

        foreach ($hits as $hit) {
            if (! $hit['ros'] && ! $hit['exact']) {
                $cards[$this->cardKey($hit)] = $this->hitCard($hit, $registry, $this->ownGroup($hit));
            }

            $this->foldIntoDeals($cards, $hit, $hit['ros'], $ros, $registry);
        }

        return array_values($cards);
    }

    private function foldIntoDeals(array &$cards, array $hit, array $deals, Collection $ros, array $registry): void
    {
        foreach ($deals as $ro) {
            $cards["registeredOrder:{$ro}"] ??= $this->buildResult('registeredOrder', $registry['registeredOrder'], $ros[$ro], 'deal', false, false);

            if ($hit['key'] !== 'registeredOrder') {
                $cards["registeredOrder:{$ro}"]['matched'][] = $this->chip($hit, $registry[$hit['key']]) + ['mismatch' => $this->mismatchKinds($hit, $ros[$ro])];
            }
        }
    }

    private function mismatchKinds(array $hit, Model $order): array
    {
        $meta = $this->meta ??= $this->registry->meta();
        $baseline = array_map(fn (string $column) => $order->{$column}, $meta['registeredOrder']['compare']);

        return array_keys(SearchLabels::mismatches($meta[$hit['key']]['compare'] ?? [], $hit['record'], $baseline));
    }

    private function cardKey(array $hit): string
    {
        return "{$hit['key']}:{$hit['record']->id}";
    }

    private function ownGroup(array $hit): string
    {
        return match (true) {
            ! $this->isRegistrable($hit) => 'other',
            ! $hit['ros'] => 'unregistered',
            default => 'deal',
        };
    }

    private function chip(array $hit, array $cfg): array
    {
        return ['type' => $hit['key'], 'id' => $hit['record']->id, 'title' => (string) ($cfg['title'])($hit['record']), 'icon' => $cfg['icon'], '_status' => $hit['record']->getAttribute('status_id')];
    }

    private function hitCard(array $hit, array $registry, string $group): array
    {
        return $this->buildResult($hit['key'], $registry[$hit['key']], $hit['record'], $group, $hit['exact'], $this->isRegistrable($hit) && ! $hit['ros']);
    }

    private function isRegistrable(array $hit): bool
    {
        return in_array($hit['key'], SearchRegistry::PIPELINE, true) && $this->registry->can(RegisteredOrder::class);
    }

    private function buildResult(string $key, array $cfg, Model $record, string $group, bool $exact, bool $noRo): array
    {
        $progFields = $cfg['progress'] ?? [];
        $total = count($progFields);
        $filled = array_reduce($progFields, fn ($c, $f) => $c + (! is_null($record->{$f}) && $record->{$f} !== '' ? 1 : 0), 0);

        return [
            'type' => $key,
            'id' => $record->getKey(),
            'title' => (string) ($cfg['title'])($record),
            'subtitle' => $cfg['label'],
            'icon' => $cfg['icon'],
            'color' => $cfg['color'],
            'theme' => SearchRegistry::THEME[$cfg['color']],
            'progress' => $total > 0 ? (int) round(($filled / $total) * 100) : 0,
            'url' => ($cfg['url'])($record),
            'contract' => in_array('contract_no', $cfg['search'], true) ? $record->contract_no : null,
            '_status' => $record->getAttribute('status_id'),
            'group' => $group,
            'exact' => $exact,
            'no_ro' => $noRo,
            'register_url' => $noRo ? $this->registry->registerUrl($key, $record->id) : null,
            'by' => SearchLabels::byLine($record),
            'matched' => [],
        ];
    }
}
