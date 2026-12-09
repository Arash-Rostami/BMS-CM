<?php

namespace App\Filament\Resources\General;

use App\Models\BankProfile;
use Closure;
use Filament\Actions\Action;
use Filament\Support\Enums\Alignment;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

class TableComponents
{
    public static function emptyState(Table $table): Table
    {
        return $table
            ->emptyStateIcon(fn (Table $table) => filled($table->getFilterIndicators())
                ? 'heroicon-o-magnifying-glass'
                : 'heroicon-o-inbox')
            ->emptyStateHeading(fn (Table $table) => filled($table->getFilterIndicators())
                ? __('resources/general/strings.empty_state.filtered_heading')
                : __('resources/general/strings.empty_state.heading'))
            ->emptyStateDescription(fn (Table $table) => filled($table->getFilterIndicators())
                ? __('resources/general/strings.empty_state.filtered_description')
                : __('resources/general/strings.empty_state.description'))
            ->emptyStateActions([
                Action::make('resetFilteredEmptyState')
                    ->label(__('resources/general/strings.empty_state.reset_filters'))
                    ->link()
                    ->visible(fn (Table $table) => filled($table->getFilterIndicators()))
                    ->action(fn ($livewire) => $livewire->removeTableFilters()),
            ]);
    }

    public static function gatedEmptyState(Table $table): Table
    {
        return $table
            ->emptyStateIcon('heroicon-o-lock-closed')
            ->emptyStateHeading(__('resources/general/strings.empty_state.gated_heading'))
            ->emptyStateDescription(__('resources/general/strings.empty_state.gated_description'));
    }

    public static function showProformaInvoices(): TextColumn
    {
        return TextColumn::make('proformaInvoices')
            ->placeholder(__('resources/general/strings.empty.not_linked'))
            ->label(__('resources/general/strings.relevant_module.table.proforma_invoices'))
            ->html()
            ->badge()
            ->default('-')
            ->wrap()
            ->formatStateUsing(fn ($state) => $state?->formatted_name_without_date ?? '-')
            ->searchable(
                query: fn (Builder $query, string $search) => $query->whereHas(
                    'proformaInvoices',
                    fn (Builder $q) => $q->searchAll($search)
                ), isIndividual: true)
            ->toggleable(isToggledHiddenByDefault: true);
    }

    public static function showPurchaseOrders(): TextColumn
    {
        return TextColumn::make('purchaseOrders')
            ->placeholder(__('resources/general/strings.empty.not_linked'))
            ->label(__('resources/general/strings.relevant_module.table.purchase_orders'))
            ->html()
            ->badge()
            ->default('-')
            ->wrap()
            ->formatStateUsing(fn ($state) => $state?->formatted_name_without_date ?? '-')
//            ->searchable(query: fn($query, $search) => $query->whereHas('', fn($sq) => $sq->searchAll($search)), isIndividual: true)
            ->searchable(
                query: fn (Builder $query, string $search) => $query->whereHas(
                    'purchaseOrders',
                    fn (Builder $q) => $q->searchAll($search)
                ), isIndividual: true)
            ->toggleable(isToggledHiddenByDefault: true);
    }

    public static function showPurchaseRequests(): TextColumn
    {
        return TextColumn::make('purchaseRequests')
            ->placeholder(__('resources/general/strings.empty.not_linked'))
            ->label(__('resources/general/strings.relevant_module.table.purchase_requests'))
            ->html()
            ->badge()
            ->default('-')
            ->wrap()
            ->formatStateUsing(fn ($state) => $state?->formatted_name_without_date ?? '-')
            ->searchable(
                query: fn (Builder $query, string $search) => $query->whereHas(
                    'purchaseRequests',
                    fn (Builder $q) => $q->searchAll($search)
                ), isIndividual: true)
            ->toggleable(isToggledHiddenByDefault: true);
    }

    public static function showRegisteredOrders(): TextColumn
    {
        return TextColumn::make('registeredOrders')
            ->placeholder(__('resources/general/strings.empty.not_linked'))
            ->label(__('resources/general/strings.relevant_module.table.registered_orders'))
            ->html()
            ->badge()
            ->default('-')
            ->wrap()
            ->formatStateUsing(fn ($state) => $state?->formatted_name_without_date ?? '-')
            ->searchable(
                query: fn (Builder $query, string $search) => $query->whereHas(
                    'registeredOrders',
                    fn (Builder $q) => $q->searchAll($search)
                ), isIndividual: true)
            ->toggleable(isToggledHiddenByDefault: true);
    }

    public static function showItemSummary(string $relation = 'items', bool $ownNames = false, ?Closure $search = null): TextColumn
    {
        return TextColumn::make('item_summary')
            ->label(__('resources/general/strings.relevant_module.table.items'))
            ->alignment(Alignment::Start)
            ->listWithLineBreaks()
            ->limitList(3)
            ->expandableLimitedList()
            ->extraAttributes(fn ($record): array => [
                'class' => 'pr-items',
                'title' => implode("\n", $record->groupedItemLines()),
            ])
            ->placeholder(__('resources/general/strings.relevant_module.table.no_items'))
            ->getStateUsing(fn ($record): array => array_map(
                fn (array $row): string => $row['name'].' ↔ '.$row['qty'],
                $record->groupedItemRows(),
            ))
            ->searchable(
                query: $search ?? fn (Builder $query, string $search): Builder => static::matchItems($query, $relation, $search, $ownNames),
                isIndividual: true,
                isGlobal: false,
            )
            ->splitIndividualSearchTerms(false)
            ->toggleable();
    }

    public static function matchItems(Builder $query, string $relation, string $search, bool $ownNames = false, ?Closure $restrict = null): Builder
    {
        return $query->whereHas($relation, function (Builder $line) use ($search, $ownNames, $restrict): void {
            static::searchConstraint($search, $ownNames)($line);
            if ($restrict) {
                $restrict($line);
            }
        });
    }

    public static function searchConstraint(string $search, bool $ownNames = false): Closure
    {
        $like = '%'.addcslashes($search, '%_\\').'%';
        $named = fn (Builder $named): Builder => $named
            ->where('name', 'like', $like)
            ->orWhere('english_name', 'like', $like);

        return fn (Builder $line): Builder => $line->where(function (Builder $any) use ($like, $named, $ownNames): void {
            $any->whereHas('product', fn (Builder $product): Builder => $product->where(
                fn (Builder $match): Builder => $named($match)->orWhere('code', 'like', $like)
            ));
            if ($ownNames) {
                $any->orWhere(fn (Builder $own): Builder => $named($own));
            }
        });
    }

    public static function matchBankProfileItems(Builder $profiles, string $search): Builder
    {
        return static::targetedBankProfileLines($profiles, static::searchConstraint($search));
    }

    public static function targetedBankProfileLines(Builder $profiles, Closure $constrain): Builder
    {
        $types = array_keys(BankProfile::TARGET_LINE_PATHS);

        return $profiles->where(function (Builder $any) use ($types, $constrain): void {
            foreach (BankProfile::TARGET_LINE_PATHS as $type => $path) {
                $any->orWhere(fn (Builder $branch): Builder => static::bankProfileLines(
                    $branch->where('bank_profiles.targetable_type', $type),
                    $constrain,
                    static::lineMatchesTarget($path)
                ));
            }
            $any->orWhere(fn (Builder $branch): Builder => static::bankProfileLines(
                $branch->where(fn (Builder $open): Builder => $open
                    ->whereNull('bank_profiles.targetable_type')
                    ->orWhereNotIn('bank_profiles.targetable_type', $types)),
                $constrain,
            ));
        });
    }

    private static function bankProfileLines(Builder $branch, Closure $constrain, ?Closure $target = null): Builder
    {
        return $branch->whereHas('registeredOrder.items', function (Builder $line) use ($constrain, $target): void {
            $constrain($line);
            if ($target) {
                $target($line);
            }
        });
    }

    private static function lineMatchesTarget(string $path): Closure
    {
        [$relation, $column] = str_contains($path, '.') ? explode('.', $path, 2) : [null, $path];

        return fn (Builder $line): Builder => $relation
            ? $line->whereHas($relation, fn (Builder $related): Builder => $related->whereColumn($column, 'bank_profiles.targetable_id'))
            : $line->whereColumn($column, 'bank_profiles.targetable_id');
    }

    public static function showRoContract(string $relation, ?Closure $contractsUsing = null): TextColumn
    {
        $column = TextColumn::make($contractsUsing ? 'ro_contract' : "{$relation}.contract_no")
            ->label(__('resources/general/strings.relevant_module.table.ro_contract'))
            ->badge()
            ->wrap()
            ->placeholder(__('resources/general/strings.relevant_module.table.not_related_to_contract'))
            ->formatStateUsing(fn ($state): ?string => ($contracts = static::roContractValues($state))->isNotEmpty()
                ? $contracts->implode(' · ')
                : null)
            ->color(fn ($state): string => static::roContractValues($state)->isNotEmpty() ? 'primary' : 'gray')
            ->toggleable();

        return $contractsUsing
            ? $column->getStateUsing(function ($record) use ($contractsUsing): ?array {
                $contracts = static::roContractValues($contractsUsing($record));

                return $contracts->isNotEmpty() ? $contracts->all() : null;
            })
            : $column;
    }

    private static function roContractValues(mixed $state): \Illuminate\Support\Collection
    {
        $contracts = collect(Arr::wrap($state))
            ->map(fn ($contract) => trim((string) $contract))
            ->filter()
            ->unique();

        return $contracts;
    }
}
