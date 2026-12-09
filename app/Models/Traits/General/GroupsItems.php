<?php

namespace App\Models\Traits\General;

use App\Models\RegisteredOrderItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

trait GroupsItems
{
    private array $groupedRowsCache = [];

    abstract protected function itemLineAmount($line): float;

    public function summaryItems(): Collection
    {
        $this->loadMissing('items.product');

        return $this->items;
    }

    public function groupedItemRows(): array
    {
        return $this->groupedRowsCache[app()->getLocale()] ??= $this->summaryItems()
            ->groupBy(fn (Model $item): string => $this->groupKey($item))
            ->map(fn (Collection $lines): array => $this->summarize($lines))
            ->sortByDesc('total')
            ->map(fn (array $row): array => Arr::only($row, ['name', 'qty', 'amount']))
            ->values()
            ->all();
    }

    public function groupedItemLines(): array
    {
        return array_map(fn (array $row): string => "{$row['name']} · {$row['qty']} · {$row['amount']}", $this->groupedItemRows());
    }

    protected function sourceLineAmount($line): float
    {
        return $line instanceof RegisteredOrderItem
            ? (float) $line->line_total
            : (float) $line->quantity * (float) $line->unit_price;
    }

    private function summarize(Collection $lines): array
    {
        $item = $lines->first();
        $total = $lines->sum(fn (Model $line): float => $this->itemLineAmount($line));

        return [
            'name' => $this->itemName($item),
            'qty' => preciseNumber($lines->sum(fn (Model $line): float => (float) $line->quantity)).(filled($item->unit) ? " {$item->unit}" : ''),
            'amount' => number_format($total, 2),
            'total' => $total,
        ];
    }

    private function groupKey(Model $item): string
    {
        $name = $this->itemName($item);
        $identity = $name === '—' ? '#'.($item->product_id ?? 'i'.$item->getKey()) : mb_strtolower($name);

        return $identity."\0".($item->unit ?? '');
    }

    private function itemName(Model $item): string
    {
        $source = filled($item->name) || filled($item->english_name) ? $item : ($item->product ?? $item);
        [$primary, $other] = app()->getLocale() === 'fa'
            ? [$source->name, $source->english_name]
            : [$source->english_name, $source->name];

        return trim((string) $primary) ?: (trim((string) $other) ?: '—');
    }
}
