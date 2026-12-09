<?php

namespace App\Filament\Resources\Operational\RegisteredOrderResource\Traits;

use App\Filament\Actions\GroupedImportAction;
use App\Filament\Resources\Operational\RegisteredOrderResource\Enums\Source;
use App\Filament\Resources\Operational\RegisteredOrderResource\Enums\Status;
use App\Filament\Resources\Operational\RegisteredOrderResource\Imports\RegisteredOrderImporter;
use App\Filament\Resources\RegisteredOrderResource;
use App\Jobs\ExportRegisteredOrders;
use App\Models\Company;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Enums\IconPosition;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

trait Table
{
    public static function getImportAction(): GroupedImportAction
    {
        return GroupedImportAction::make('importRegisteredOrders')
            ->label(__('resources/registeredOrder/strings.import.import_orders'))
            ->modalHeading(__('resources/registeredOrder/strings.import.import_orders'))
            ->icon('heroicon-o-arrow-up-tray')
            ->importer(RegisteredOrderImporter::class)
            ->resourceGate(RegisteredOrderResource::class)
            ->itemDiscriminatorColumn('product_id')
            ->itemOnlyColumns(['quantity', 'unit', 'unit_price', 'net_weight', 'gross_weight', 'entrance_fee', 'shipping_cost', 'extra_cost', 'packing_details', 'description']);
    }

    public static function getExportBulkAction(): BulkAction
    {
        return BulkAction::make('exportRegisteredOrders')
            ->label(__('resources/registeredOrder/strings.export.export_orders'))
            ->icon('heroicon-o-arrow-down-tray')
            ->authorize(fn (): bool => RegisteredOrderResource::canViewAny())
            ->action(function (Collection $records): void {
                ExportRegisteredOrders::dispatch($records->pluck('id')->all(), auth()->id(), app()->getLocale());

                Notification::make()
                    ->title(__('resources/general/strings.export.started'))
                    ->info()
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    public static function showBuyer(): TextColumn
    {
        return TextColumn::make('buyerCompany.name')
            ->placeholder(__('resources/general/strings.empty.not_assigned'))
            ->label(__('resources/registeredOrder/strings.table.buyer'))
            ->sortable()
            ->searchable(
                query: fn (Builder $query, string $search) => $query->whereHas('buyerCompany', fn ($q) => $q->searchCompany($search))
            )
            ->formatStateUsing(fn ($record): ?string => $record->buyerCompany?->getLocalizedNameAttribute())
            ->toggleable(isToggledHiddenByDefault: true);
    }

    public static function showCreationTime(): TextColumn
    {
        return TextColumn::make('created_at')
            ->label(__('resources/registeredOrder/strings.table.created_at'))->adaptiveDateTime()
            ->adaptiveDateTime()
            ->sortable()
            ->toggleable(isToggledHiddenByDefault: true);
    }

    public static function showCreator(): TextColumn
    {
        return TextColumn::make('creator.name')
            ->label(__('resources/registeredOrder/strings.table.created_by'))
            ->sortable()
            ->searchable()
            ->toggleable(isToggledHiddenByDefault: true);
    }

    public static function showId(): TextColumn
    {
        return TextColumn::make('id')
            ->label(__('resources/registeredOrder/strings.table.id'))
            ->sortable()
            ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('registered_orders.id', 'like', "%{$search}%"))
            ->toggleable(isToggledHiddenByDefault: true);
    }

    public static function showOrderDate(): TextColumn
    {
        return TextColumn::make('order_date')
            ->label(__('resources/registeredOrder/strings.table.order_date'))
            ->adaptiveDate()
            ->sortable()
            ->toggleable(isToggledHiddenByDefault: true);
    }

    public static function isValidityLapsed($record): bool
    {
        return $record?->validity_date
            && $record->validity_date->lt(today())
            && (int) ($record->purchase_orders_count ?? 0) === 0;
    }

    public static function showValidityDate(): TextColumn
    {
        return TextColumn::make('validity_date')
            ->placeholder(__('resources/general/strings.empty_value'))
            ->label(__('resources/registeredOrder/strings.form.validity_date'))
            ->formatStateUsing(fn (?string $state, $record) => match (true) {
                blank($state) => null,
                static::isValidityLapsed($record) => __('resources/registeredOrder/strings.table.validity_expired'),
                default => adaptiveDate($state),
            })
            ->badge(fn ($record): bool => static::isValidityLapsed($record))
            ->color(fn ($record): ?string => static::isValidityLapsed($record) ? 'danger' : null)
            ->sortable()
            ->toggleable(isToggledHiddenByDefault: true);
    }

    public static function showPurchaseOrdersCount(): TextColumn
    {
        return TextColumn::make('purchase_orders_count')
            ->label(__('resources/registeredOrder/strings.table.purchase_orders_count'))
            ->icon('heroicon-o-shopping-bag')
            ->alignEnd()
            ->badge()
            ->color(fn (?int $state): string => $state === 0 ? 'gray' : 'success')
            ->toggleable()
            ->sortable();
    }

    public static function showRoNumber(): TextColumn
    {
        return TextColumn::make('ro_number')
            ->label(__('resources/registeredOrder/strings.table.ro_number'))
            ->searchable(query: fn (Builder $query, string $search): Builder => RegisteredOrderResource::orWhereExtraAttributesMatch(
                $query->where('ro_number', 'like', "%{$search}%"),
                $search
            ))
            ->badge()
            ->copyable()
            ->sortable()
            ->tooltip(fn ($record) => adaptiveDate($record->order_date));
    }

    public static function showOfficialRegistrationNo(): TextColumn
    {
        return TextColumn::make('official_registration_no')
            ->placeholder(__('resources/general/strings.empty.not_issued'))
            ->label(__('resources/registeredOrder/strings.table.official_registration_no'))
            ->searchable()
            ->badge()
            ->copyable()
            ->sortable()
            ->toggleable(isToggledHiddenByDefault: true);
    }

    public static function showCtNumber(): TextColumn
    {
        return TextColumn::make('contract_no')
            ->placeholder(__('resources/general/strings.empty_value'))
            ->label(__('resources/registeredOrder/strings.table.contract_number'))
            ->searchable()
            ->badge()
            ->copyable()
            ->sortable()
            ->toggleable(isToggledHiddenByDefault: true);
    }

    public static function showSeller(): TextColumn
    {
        return TextColumn::make('sellerCompany.name')
            ->placeholder(__('resources/general/strings.empty.not_assigned'))
            ->label(__('resources/registeredOrder/strings.table.seller'))
            ->sortable(query: Company::getSellerCompanySort('registered_orders.seller_id'))
            ->searchable(
                query: fn (Builder $query, string $search) => $query->whereHas('sellerCompany', fn ($q) => $q->searchCompany($search))
            )
            ->toggleable()
            ->formatStateUsing(fn ($record): ?string => $record->sellerCompany?->getLocalizedNameAttribute());
    }

    public static function showStatus(): TextColumn
    {
        return TextColumn::make('status.name')
            ->label(__('resources/registeredOrder/strings.table.status'))
            ->badge()
            ->sortable()
            ->searchable(
                query: fn (Builder $query, string $search) => $query->orWhereHas('status', fn ($q) => $q->searchStatus($search))
            )
            ->formatStateUsing(fn ($record): ?string => $record->status?->getLocalizedNameAttribute())
            ->iconPosition(IconPosition::Before)
            ->icon(fn ($record): ?string => Status::tryFrom($record->status?->english_name)?->getIcon() ?? 'heroicon-o-question-mark-circle')
            ->color(fn ($record): string => Status::tryFrom($record->status?->english_name)?->getColor() ?? 'gray');
    }

    public static function showUpdateTime(): TextColumn
    {
        return TextColumn::make('updated_at')
            ->label(__('resources/registeredOrder/strings.table.updated_at'))
            ->adaptiveDateTime()
            ->sortable()
            ->toggleable(isToggledHiddenByDefault: true);
    }

    public static function showUpdater(): TextColumn
    {
        return TextColumn::make('updater.name')
            ->label(__('resources/registeredOrder/strings.table.updated_by'))
            ->sortable()
            ->toggleable(isToggledHiddenByDefault: true);
    }

    protected static function showSource(): TextColumn
    {
        return TextColumn::make('source')
            ->label(__('resources/general/strings.relevant_module.table.related_to'))
            ->badge()
            ->getStateUsing(fn ($record) => Source::getAllFromRecord($record))
            ->formatStateUsing(fn (?Source $state): ?string => $state?->getLabel())
            ->tooltip(fn (Source $state): ?string => $state->getTooltip())
            ->iconPosition(IconPosition::Before)
            ->icon(fn (Source $state): ?string => $state->getIcon())
            ->color(fn (Source $state): string => $state->getColor())
            ->wrap();
    }
}
