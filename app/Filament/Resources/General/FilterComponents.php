<?php

namespace App\Filament\Resources\General;

use App\Models\Product;
use App\Models\RegisteredOrder;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;

class FilterComponents
{
    private const OPTION_LIMIT = 50;

    public static function itemProductFilter(string $relation = 'items', ?Closure $apply = null): SelectFilter
    {
        return SelectFilter::make('item_product')
            ->label(__('resources/general/strings.filters.product'))
            ->multiple()
            ->searchable()
            ->placeholder(__('resources/general/strings.filters.product_prompt'))
            ->getSearchResultsUsing(fn (?string $search): array => static::productOptions((string) $search))
            ->getOptionLabelsUsing(fn (array $values): array => static::productLabels($values))
            ->query(function (Builder $query, array $data) use ($relation, $apply): void {
                $ids = static::selected($data);
                if ($ids === []) {
                    return;
                }

                $apply
                    ? $apply($query, $ids)
                    : $query->whereHas($relation, static::productLines($ids));
            });
    }

    public static function selected(array $data): array
    {
        return array_values(array_filter($data['values'] ?? [], 'filled'));
    }

    public static function productLines(array $ids): Closure
    {
        return fn (Builder $line): Builder => $line->whereIn('product_id', $ids);
    }

    public static function roContractFilter(?string $relation = null, ?Closure $apply = null, bool $withTrashed = false): SelectFilter
    {
        return SelectFilter::make('ro_contract')
            ->label(__('resources/general/strings.filters.contract'))
            ->multiple()
            ->searchable()
            ->placeholder(__('resources/general/strings.filters.contract_prompt'))
            ->getSearchResultsUsing(fn (?string $search): array => static::contractOptions((string) $search, $withTrashed))
            ->getOptionLabelsUsing(fn (array $values): array => array_combine($values, $values))
            ->query(function (Builder $query, array $data) use ($relation, $apply): void {
                $contracts = static::selected($data);
                if ($contracts === []) {
                    return;
                }

                match (true) {
                    $apply !== null => $apply($query, $contracts),
                    $relation !== null => $query->whereHas($relation, fn (Builder $ro): Builder => $ro->whereIn('contract_no', $contracts)),
                    default => $query->whereIn($query->qualifyColumn('contract_no'), $contracts),
                };
            });
    }

    public static function withoutRegisteredOrderFilter(string $relation = 'registeredOrders', ?Closure $apply = null): Filter
    {
        return Filter::make('without_ro')
            ->label(__('resources/general/strings.filters.without_ro'))
            ->query(fn (Builder $query): Builder => $apply
                ? $apply($query)
                : $query->whereDoesntHave($relation))
            ->toggle();
    }

    private static function productOptions(string $search): array
    {
        $like = '%'.addcslashes($search, '%_\\').'%';

        return Product::query()
            ->select(['id', 'name', 'english_name', 'code'])
            ->where(fn (Builder $match): Builder => $match
                ->where('name', 'like', $like)
                ->orWhere('english_name', 'like', $like)
                ->orWhere('code', 'like', $like))
            ->limit(static::OPTION_LIMIT)
            ->get()
            ->mapWithKeys(fn (Product $product): array => [$product->id => static::productLabel($product)])
            ->all();
    }

    private static function productLabels(array $ids): array
    {
        return Product::query()
            ->select(['id', 'name', 'english_name', 'code'])
            ->whereKey($ids)
            ->get()
            ->mapWithKeys(fn (Product $product): array => [$product->id => static::productLabel($product)])
            ->all();
    }

    private static function productLabel(Product $product): string
    {
        $name = trim((string) (app()->getLocale() === 'fa' ? ($product->name ?: $product->english_name) : ($product->english_name ?: $product->name)));

        return filled($product->code) ? "{$name} ({$product->code})" : $name;
    }

    private static function contractOptions(string $search, bool $withTrashed = false): array
    {
        return RegisteredOrder::query()
            ->when($withTrashed, fn (Builder $query): Builder => $query->withTrashed())
            ->where('contract_no', 'like', '%'.addcslashes($search, '%_\\').'%')
            ->where('contract_no', '!=', '')
            ->distinct()
            ->orderBy('contract_no')
            ->limit(static::OPTION_LIMIT)
            ->pluck('contract_no', 'contract_no')
            ->all();
    }

    public static function dateRangeFilter(
        string $name,
        string $column,
        string $fromField,
        string $untilField,
        string $fromLabel,
        string $untilLabel,
    ): Filter {
        return Filter::make($name)
            ->schema([
                DatePicker::make($fromField)
                    ->label($fromLabel)
                    ->native(false)
                    ->adaptive(),
                DatePicker::make($untilField)
                    ->label($untilLabel)
                    ->native(false)
                    ->adaptive(),
            ])
            ->columns(2)
            ->query(fn (Builder $query, array $data): Builder => $query
                ->when($data[$fromField] ?? null, fn (Builder $query, $date): Builder => $query->whereDate($column, '>=', $date))
                ->when($data[$untilField] ?? null, fn (Builder $query, $date): Builder => $query->whereDate($column, '<=', $date)));
    }
}
