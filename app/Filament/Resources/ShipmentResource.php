<?php

namespace App\Filament\Resources;

use App\Filament\Resources\General\FormComponents;
use App\Filament\Resources\General\InfoComponents;
use App\Filament\Resources\General\TableComponents;
use App\Filament\Resources\Operational\RegisteredOrderResource\RelationManagers\CorrespondenceRelationManager;
use App\Filament\Resources\Operational\ShipmentResource\Pages\CreateShipment;
use App\Filament\Resources\Operational\ShipmentResource\Pages\EditShipment;
use App\Filament\Resources\Operational\ShipmentResource\Pages\ListShipments;
use App\Filament\Resources\Operational\ShipmentResource\RelationManagers\CustomsRelationManager;
use App\Filament\Resources\Operational\ShipmentResource\RelationManagers\RegisteredOrderRelationManager;
use App\Filament\Resources\Operational\ShipmentResource\Traits\Filters as ShipmentFilters;
use App\Filament\Resources\Operational\ShipmentResource\Traits\Form as ShipmentForm;
use App\Filament\Resources\Operational\ShipmentResource\Traits\Infolist as ShipmentInfolist;
use App\Filament\Resources\Operational\ShipmentResource\Traits\InvoiceForm as ShipmentInvoiceForm;
use App\Filament\Resources\Operational\ShipmentResource\Traits\Table as ShipmentTable;
use App\Filament\Traits\HasDeskReferenceAction;
use App\Filament\Traits\HasExtraAttributesManagement;
use App\Filament\Traits\HasGlobalSearchConvention;
use App\Filament\Traits\HasItemsView;
use App\Filament\Traits\HasResourcePermissions;
use App\Filament\Traits\HasStatusWorkflow;
use App\Models\Shipment;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Tables\Grouping\Group as TableGroup;
use Filament\Tables\Table as FilamentTable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Str;

class ShipmentResource extends Resource
{
    use HasDeskReferenceAction, HasExtraAttributesManagement, HasGlobalSearchConvention, HasItemsView, HasResourcePermissions, HasStatusWorkflow, ShipmentFilters, ShipmentForm, ShipmentInfolist, ShipmentInvoiceForm, ShipmentTable;

    protected static ?string $model = Shipment::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-truck';

    protected static ?int $navigationSort = 1;

    public static function statusWorkflowType(): string
    {
        return Shipment::TYPE_SHIPMENT_STATUS;
    }

    public static function statusWorkflowColumns(): array
    {
        return Shipment::statusHistoryColumns();
    }

    protected static function statusWorkflowRelation(string $column): string
    {
        return $column === 'shipment_status_id' ? 'trackingStatus' : Str::camel(Str::beforeLast($column, '_id'));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('Shipment Tabs')
                    ->tabs([
                        Tab::make(__('resources/shipment/strings.form.tab_general'))
                            ->icon('heroicon-o-document-text')
                            ->schema([
                                Group::make()
                                    ->schema([
                                        Section::make(__('resources/shipment/strings.form.section_general'))
                                            ->schema([
                                                static::getRegisteredOrderField(),
                                                static::getContractNoField(),
                                                static::getShipmentNoField(),
                                                static::getPartField(),
                                                static::getCompanyField(),
                                            ])->columns(2),
                                        Section::make(__('resources/shipment/strings.form.docs'))
                                            ->schema([
                                                static::getSmartTracerField(),
                                                static::getDocsField(),
                                            ])
                                            ->collapsible()
                                            ->collapsed(fn ($operation) => $operation !== 'edit')
                                            ->columns(2),
                                    ])->columnSpan(['lg' => 2]),

                                Group::make()
                                    ->schema([
                                        Section::make(__('resources/shipment/strings.form.section_docs_notes'))
                                            ->schema([
                                                static::getNotesField(),
                                                FormComponents::getAttachmentsField(),
                                                FormComponents::getAttachmentStatusManager(),
                                            ]),
                                    ])->columnSpan(['lg' => 1]),
                            ])->columns(3),

                        Tab::make(__('resources/shipment/strings.form.tab_logistics'))
                            ->icon('heroicon-o-map')
                            ->schema([
                                Group::make()
                                    ->schema([
                                        Section::make(__('resources/shipment/strings.form.section_dates'))
                                            ->schema([
                                                static::getWarehouseDateField(),
                                                static::getExitDateField(),
                                                static::getEtdField(),
                                                static::getEtaField(),
                                            ])
                                            ->columns(4),

                                        Section::make(__('resources/shipment/strings.form.section_logistics'))
                                            ->schema([
                                                static::getContainerNoField(),
                                                static::getContainerTypeField(),
                                                static::getBlNumberField(),
                                                static::getBookingNoField(),
                                            ])->columns(2),

                                        Section::make(__('resources/shipment/strings.form.section_amounts'))
                                            ->schema([
                                                static::getRemittanceAmountField(),
                                                static::getCustomsQuantityField(),
                                                static::getShippedQuantityField(),
                                            ])->columns(3),
                                    ])->columnSpan(['lg' => 2]),

                                Group::make()
                                    ->schema([
                                        Section::make(__('resources/shipment/strings.form.section_status'))
                                            ->schema([
                                                static::getStatusField(),
                                                static::getShipmentStatusField(),
                                                static::getOperationStatusField(),
                                                static::getContainerStatusField(),
                                                static::getDocStatusField(),
                                            ])->columns(1),
                                    ])->columnSpan(['lg' => 1]),
                            ])->columns(3),
                        static::getInvoiceFormTab(),
                        static::getExtraAttributesFormTab(),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function eagerRelations(): array
    {
        return [
            'creator',
            'updater',
            'extraAttributes',
            'registeredOrder',
            'carrier',
            'status',
            'containerStatus',
            'operationStatus',
            'trackingStatus',
            'docStatus',
            'attachments',
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with([...static::eagerRelations(), 'items.product'])
            ->withExists(['customAttributes as has_commercial_invoice' => fn (Builder $query) => $query->where('key', 'commercial_invoice')])
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    protected static function globalSearchRelations(): array
    {
        return ['carrier', 'status'];
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return [
            __('resources/shipment/strings.form.bl_number') => $record->bl_number ?? '—',
            __('resources/shipment/strings.form.carrier') => $record->carrier?->localized_name ?? '—',
            __('resources/shipment/strings.form.status') => $record->status?->localized_name ?? '—',
        ];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return '🚢 '.($record->shipment_no ?? $record->bl_number ?? '—');
    }

    public static function getGloballySearchableAttributes(): array
    {
        return static::withExtraAttributesSearch(['shipment_no', 'bl_number', 'booking_no', 'container_no']);
    }

    public static function getModelLabel(): string
    {
        return __('resources/shipment/strings.general.model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('resources/dashboard/strings.navigation_group.operational_fourth');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListShipments::route('/'),
            'create' => CreateShipment::route('/create'),
            'edit' => EditShipment::route('/{record}/edit'),
        ];
    }

    public static function getPluralModelLabel(): string
    {
        return __('resources/shipment/strings.general.plural_model_label');
    }

    public static function getRelations(): array
    {
        return [
            CorrespondenceRelationManager::class,
            RegisteredOrderRelationManager::class,
            CustomsRelationManager::class,
        ];
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('Details')
                    ->tabs([
                        Tab::make(__('resources/shipment/strings.infolist.tab_general'))
                            ->icon('heroicon-o-document-text')
                            ->schema([
                                Section::make()
                                    ->schema([
                                        static::viewRegisteredOrder(),
                                        static::viewContractNo(),
                                        static::viewShipmentNo(),
                                        static::viewPart(),
                                        static::viewCarrier(),
                                        static::viewRemittanceAmount(),
                                        static::viewShippedQuantity(),
                                        static::viewCustomsQuantity(),
                                        static::viewStatus(),
                                        static::viewNotes(),
                                        static::viewCreator(),
                                        static::viewUpdater(),
                                        static::viewCreatedAt(),
                                        static::viewUpdatedAt(),
                                    ])->columns(3),
                            ]),
                        Tab::make(__('resources/shipment/strings.infolist.tab_logistics'))
                            ->icon('heroicon-o-map')
                            ->schema([
                                Section::make()
                                    ->hiddenLabel()
                                    ->schema([
                                        Grid::make(4)
                                            ->schema([
                                                static::viewBlNumber(),
                                                static::viewBookingNo(),
                                                static::viewContainerNo(),
                                                static::viewContainerType(),
                                            ]),
                                        Grid::make(4)
                                            ->schema([
                                                static::viewWarehouseDate(),
                                                static::viewExitDate(),
                                                static::viewEtd(),
                                                static::viewEta(),
                                            ])
                                            ->extraAttributes(['style' => 'margin-top: 2rem;']),
                                        Grid::make(4)
                                            ->schema([
                                                static::viewTrackingStatus(),
                                                static::viewOperationStatus(),
                                                static::viewContainerStatus(),
                                                static::viewDocStatus(),
                                            ])
                                            ->extraAttributes(['style' => 'margin-top: 2rem;']),
                                    ])
                                    ->columnSpanFull(),
                            ]),
                        Tab::make(__('resources/shipment/strings.infolist.tab_docs'))
                            ->label(fn ($record) => tabBadge(
                                __('resources/shipment/strings.infolist.tab_docs'),
                                collect($record->docs)->count(),
                                'warning'
                            ))
                            ->icon('heroicon-o-document')
                            ->schema([
                                Section::make(' ')
                                    ->hiddenLabel()
                                    ->schema([static::viewDocs()])->columnSpanFull(),
                            ]),
                        Tab::make(__('resources/shipment/strings.infolist.tab_documents'))
                            ->label(fn ($record) => tabBadge(
                                __('resources/shipment/strings.infolist.tab_documents'),
                                collect($record->docs['items'] ?? [])->count(),
                                'info'
                            ))
                            ->icon('heroicon-o-paper-clip')
                            ->schema([Section::make()->schema([static::viewAttachments()])]),
                        InfoComponents::getStatusHistoryTab(),
                        static::getExtraAttributesInfolistTab(),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(FilamentTable $table): FilamentTable
    {
        return TableComponents::emptyState($table
            ->columns([
                static::showId(),
                static::showRegisteredOrder(),
                TableComponents::showItemSummary(ownNames: true),
                TableComponents::showRoContract('registeredOrder'),
                static::showShipmentNo(),
                static::showCarrier(),
                static::showPart(),
                static::showBlNumber(),
                static::showEtaStatus(),
                static::showDocsProgress(),
                static::showStatus(),
                static::showTrackingStatus(),
                static::showContainerStatus(),
                static::showOperationStatus(),
                static::showDocStatus(),
                static::showCreator(),
                static::showUpdater(),
                static::showCreationTime(),
                static::showUpdateTime(),
                static::getStatusWorkflowProgressColumn('status_id', Shipment::TYPE_SHIPMENT_STATUS, qualifierLabel: __('resources/shipment/strings.table.status')),
                static::getStatusWorkflowProgressColumn('shipment_status_id', Shipment::TYPE_TRACKING_STATUS, toggledHiddenByDefault: true, qualifierLabel: __('resources/shipment/strings.table.tracking_status')),
                static::showTotalNetWeight(),
                static::showTotalGrossWeight(),
                static::showGrandTotal(),
                static::showCommercialInvoice(),
            ])
            ->filters([
                static::getCarrierFilter(),
                static::getStatusFilter(),
                static::getTrackingStatusFilter(),
                static::getContainerStatusFilter(),
                static::getDocStatusFilter(),
                static::getOperationStatusFilter(),
                static::getEtaFilter(),
                static::getOverdueFilter(),
                static::getCreationDateFilter(),
                static::getTrashedFilter(),
                static::getItemProductFilter(),
                static::getRoContractFilter(),
                static::getWithoutRegisteredOrderFilter(),
            ])
            ->filtersFormColumns(3)
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                    DeleteAction::make(),
                    RestoreAction::make(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    static::getExportBulkAction(),
                    DeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ])
            ->groups([
                TableGroup::make('registeredOrder.ro_number')
                    ->label(__('resources/shipment/strings.form.registered_order'))
                    ->getTitleFromRecordUsing(fn (Model $record) => $record->registeredOrder?->formatted_name_without_date),
                TableGroup::make('carrier.name')
                    ->label(__('resources/shipment/strings.form.carrier'))
                    ->getTitleFromRecordUsing(fn (Model $record) => $record->carrier?->getLocalizedNameAttribute()),
                TableGroup::make('status.name')
                    ->label(__('resources/shipment/strings.form.status'))
                    ->getTitleFromRecordUsing(fn (Model $record) => $record->status?->getLocalizedNameAttribute()),
                TableGroup::make('trackingStatus.name')
                    ->label(__('resources/shipment/strings.form.shipment_status'))
                    ->getTitleFromRecordUsing(fn (Model $record) => $record->trackingStatus?->getLocalizedNameAttribute()),
            ])
            ->striped()
            ->searchDebounce('1000ms')
            ->recordUrl(null)
            ->reorderableColumns()
            ->defaultSort('id', 'desc'));
    }
}
