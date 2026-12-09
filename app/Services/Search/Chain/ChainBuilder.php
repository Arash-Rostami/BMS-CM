<?php

namespace App\Services\Search\Chain;

use App\Models\Bank;
use App\Models\Company;
use App\Models\Currency;
use App\Models\PurchaseOrder;
use App\Models\RegisteredOrder;
use App\Models\User;
use App\Services\Search\Support\SearchLabels;
use App\Services\Search\Support\SearchRegistry;
use Illuminate\Database\Eloquent\Model;

class ChainBuilder
{
    public function __construct(private SearchRegistry $registry, private ChainContext $context) {}

    public function pipeline(string $type, Model $anchor, array $registry, array $meta): array
    {
        $truncated = [];
        $ctx = $this->context->build($type, $anchor, $registry, $meta, $truncated);
        $refs = $this->baselineRefs($ctx['baseline'] ?? []);

        $chain = [];
        foreach (SearchRegistry::PIPELINE as $key) {
            $chain[] = $this->stageEntry($key, $ctx, $refs, $truncated);
        }

        $maps = $this->resolveMaps($refs);
        $chain = array_map(fn ($entry) => ['records' => array_map(fn ($rec) => $this->labelled($rec, $maps), $entry['records'])] + $entry, $chain);

        return [
            'reference' => $this->referenceEntry($ctx, $maps),
            'chain' => $chain,
            'breadcrumb' => $this->chainBreadcrumb($chain),
        ];
    }

    public function details(array $cfg, Model $record): array
    {
        $record->loadMissing($cfg['with']);
        $details = [];

        foreach ($cfg['details'] as [$label, $value]) {
            $value = $value($record);

            if (! is_null($value) && $value !== '') {
                $details[] = ['label' => $label, 'value' => (string) $value];
            }
        }

        return $details;
    }

    private function baselineRefs(array $baseline): array
    {
        return ['status' => [], 'company' => [$baseline['seller'] ?? null, $baseline['buyer'] ?? null], 'bank' => [], 'currency' => [$baseline['currency'] ?? null], 'user' => []];
    }

    private function chainBreadcrumb(array $chain): array
    {
        $breadcrumb = [];
        foreach ($chain as $entry) {
            $breadcrumb[$entry['key']] = [
                'state' => $entry['attached'] ? 'completed' : 'missing',
                'label' => $entry['label'],
            ];
        }

        return $breadcrumb;
    }

    private function stageEntry(string $key, array $ctx, array &$refs, array $truncated): array
    {
        $cfg = $ctx['registry'][$key];
        $visible = $this->registry->can($cfg['model']);
        $records = $visible ? $ctx['stages'][$key] : collect();
        $entry = [
            'key' => $key,
            'label' => $cfg['label'],
            'icon' => $cfg['icon'],
            'color' => $cfg['color'],
            'attached' => $records->isNotEmpty(),
            'count' => $records->count(),
            'truncated' => $visible && ($truncated[$key] ?? false),
            'records' => [],
        ];

        foreach ($records as $r) {
            $entry['records'][] = $this->chainRecord($key, $cfg, $ctx['meta'][$key], $r, $ctx, $refs);
        }

        return $entry;
    }

    private function chainRecord(string $key, array $cfg, array $meta, Model $r, array $ctx, array &$refs): array
    {
        [$tag, $via] = $this->linkTag($key, $r, $ctx);
        $mismatch = SearchLabels::mismatches($meta['compare'], $r, $ctx['baseline']);
        $by = SearchLabels::byLine($r);

        $refs['currency'][] = $mismatch['currency'] ?? null;
        array_push($refs['company'], $mismatch['seller'] ?? null, $mismatch['buyer'] ?? null);
        array_push($refs['user'], $by['creator'], $by['editor']);

        return $this->buildChainRecord($key, $cfg, $meta, $r, $refs) + [
            'tag' => $tag,
            'via' => $via ? $this->viaName($via, $ctx) : null,
            'opened' => [$key, $r->id] === $ctx['anchor'],
            'mismatch' => $mismatch,
            'by' => $by,
            'history' => method_exists($r, 'statusHistories') || (method_exists($r, 'activities') && $ctx['audit']),
        ];
    }

    private function linkTag(string $key, Model $r, array $ctx): array
    {
        if ([$key, $r->id] === $ctx['ref']) {
            return [null, null];
        }

        if ($node = $ctx['kept'][$key][$r->id] ?? null) {
            return $node['via'] === $ctx['ref'] ? ['direct', null] : ['indirect', $node['via']];
        }

        if (in_array($key, SearchRegistry::LINK_STAGES, true)) {
            return ['indirect', null];
        }

        if ($key === 'custom' && ! in_array($r->registered_order_id, $ctx['roIds'])) {
            return ['indirect', ['shipment', $r->shipment_id]];
        }

        $target = ['purchaseOrder', (int) $r->targetable_id];
        if ($key === 'payment' && $r->targetable_type === PurchaseOrder::class && $target !== $ctx['ref']) {
            return ['indirect', $target];
        }

        return ['direct', null];
    }

    private function viaName(array $via, array $ctx): string
    {
        [$stage, $id] = $via;
        $bridge = $ctx['stages'][$stage]->get($id);

        return $bridge && $this->registry->can($ctx['registry'][$stage]['model'])
            ? SearchLabels::primaryIdentifier($bridge, $ctx['meta'][$stage]['identifier'])
            : $ctx['registry'][$stage]['label'];
    }

    private function resolveMaps(array $refs): array
    {
        $name = fn ($m) => $m->localized_name;

        return [
            'status' => SearchLabels::statusMap($refs['status']),
            'company' => SearchLabels::labelMap(Company::class, $refs['company'], $name),
            'bank' => SearchLabels::labelMap(Bank::class, $refs['bank'], $name),
            'currency' => SearchLabels::labelMap(Currency::class, $refs['currency'], $name),
            'user' => SearchLabels::labelMap(User::class, $refs['user'], fn ($u) => $u->name),
        ];
    }

    private function labelled(array $rec, array $maps): array
    {
        $rec['statuses'] = array_map(fn ($s) => [
            'label' => $s['label'],
            'value' => $maps['status'][$s['id']]['label'] ?? null,
            'en' => $maps['status'][$s['id']]['en'] ?? null,
            'live' => $maps['status'][$s['id']]['live'] ?? false,
        ], $rec['statuses']);

        $rec['extras'] = array_map(function ($ex) use ($maps) {
            $ex['value'] = $this->resolveExtra($ex, $maps);
            unset($ex['type'], $ex['currency_id'], $ex['ref']);

            return $ex;
        }, $rec['extras']);

        $rec['mismatch'] = (object) $this->labelMismatch($rec['mismatch'], $maps);
        $rec['by']['creator'] = $maps['user'][$rec['by']['creator']] ?? null;
        $rec['by']['editor'] = $maps['user'][$rec['by']['editor']] ?? null;

        return $rec;
    }

    private function labelMismatch(array $mismatch, array $maps): array
    {
        return collect($mismatch)->map(fn ($raw, $kind) => match ($kind) {
            'currency' => $maps['currency'][$raw] ?? null,
            'seller', 'buyer' => $maps['company'][$raw] ?? null,
            'incoterms' => SearchLabels::enumLabel('resources/registeredOrder/strings.general.delivery_terms', $raw),
            default => $raw,
        })->all();
    }

    private function referenceEntry(array $ctx, array $maps): ?array
    {
        if (! $ctx['refRecord']) {
            return null;
        }

        [$stage, $id] = $ctx['ref'];
        $cfg = $ctx['registry'][$stage];
        $canView = $this->registry->can($cfg['model']);
        $base = $canView ? ($ctx['baseline'] ?? []) : [];

        return [
            'type' => $stage,
            'id' => $id,
            'identifier' => $canView ? SearchLabels::primaryIdentifier($ctx['refRecord'], $ctx['meta'][$stage]['identifier']) : $cfg['label'],
            'contract' => $base['contract'] ?? null,
            'currency' => $maps['currency'][$base['currency'] ?? null] ?? null,
            'seller' => $maps['company'][$base['seller'] ?? null] ?? null,
            'buyer' => $maps['company'][$base['buyer'] ?? null] ?? null,
            'incoterms' => SearchLabels::enumLabel('resources/registeredOrder/strings.general.delivery_terms', $base['incoterms'] ?? null),
            'others' => $canView ? $this->otherChips($ctx['others']) : [],
        ];
    }

    private function otherChips(array $ids): array
    {
        if (! $ids) {
            return [];
        }

        $url = $this->registry->all()['registeredOrder']['url'];

        return RegisteredOrder::whereKey($ids)->get(['id', 'ro_number', 'official_registration_no'])
            ->map(fn ($ro) => ['type' => 'registeredOrder', 'id' => $ro->id, 'identifier' => SearchLabels::primaryIdentifier($ro, ['ro_number', 'official_registration_no']), 'url' => $url($ro)])
            ->all();
    }

    private function buildChainRecord(string $key, array $cfg, array $meta, Model $r, array &$refs): array
    {
        return [
            'id' => $r->id,
            'identifier' => SearchLabels::primaryIdentifier($r, $meta['identifier']),
            'identifiers' => collect($meta['identifier'])->map(fn ($c) => $r->{$c})->filter()->values()->all(),
            'progress' => $this->progress($cfg['progress'] ?? [], $r),
            'url' => ($cfg['url'])($r),
            'statuses' => $this->statusesOf($key, $meta['status_columns'], $r, $refs),
            'extras' => $this->extrasOf($key, $meta['extra'] ?? [], $r, $refs),
        ];
    }

    private function progress(array $fields, Model $r): int
    {
        if (! $fields) {
            return 0;
        }

        $filled = collect($fields)->filter(fn ($f) => ! is_null($r->{$f}) && $r->{$f} !== '')->count();

        return (int) round(($filled / count($fields)) * 100);
    }

    private function statusesOf(string $key, array $columns, Model $r, array &$refs): array
    {
        $statuses = [];
        foreach ($columns as $col) {
            $val = $r->{$col};
            if ($val) {
                $refs['status'][] = $val;
            }
            $statuses[] = ['label' => SearchLabels::fieldLabel($key, $col), 'id' => $val];
        }

        return $statuses;
    }

    private function extrasOf(string $key, array $extra, Model $r, array &$refs): array
    {
        $extras = [];
        foreach ($extra as $e) {
            $raw = $r->{$e['col']} ?? null;
            $ex = ['label' => $e['label'] ?? SearchLabels::fieldLabel($key, $e['col']), 'type' => $e['type'], 'value' => $raw];

            if (($e['type'] === 'company' || $e['type'] === 'bank' || $e['type'] === 'currency') && $raw) {
                $refs[$e['type']][] = $raw;
                $ex['ref'] = $raw;
            } elseif ($e['type'] === 'money') {
                $cur = ! empty($e['currency']) ? ($r->{$e['currency']} ?? null) : null;
                $ex['currency_id'] = $cur;
                if ($cur) {
                    $refs['currency'][] = $cur;
                }
            } elseif ($e['type'] === 'date') {
                $ex['value'] = SearchLabels::formatDate($raw);
            }

            $extras[] = $ex;
        }

        return $extras;
    }

    private function resolveExtra(array $ex, array $maps): mixed
    {
        return match ($ex['type']) {
            'company' => $maps['company'][$ex['ref'] ?? null] ?? null,
            'bank' => $maps['bank'][$ex['ref'] ?? null] ?? null,
            'currency' => $maps['currency'][$ex['ref'] ?? null] ?? null,
            'money' => SearchLabels::formatMoney($ex['value'] ?? null, $maps['currency'][$ex['currency_id'] ?? null] ?? null),
            default => str_starts_with($ex['type'], 'enum:') ? SearchLabels::enumLabel(substr($ex['type'], 5), $ex['value'] ?? null) : ($ex['value'] ?? null),
        };
    }
}
