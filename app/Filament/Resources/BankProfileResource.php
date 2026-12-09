<?php

namespace App\Filament\Resources;

use App\Filament\Resources\General\FormComponents;
use App\Filament\Resources\General\InfoComponents;
use App\Filament\Resources\General\TableComponents;
use App\Filament\Resources\Operational\BankProfileResource\Pages\CreateBankProfile;
use App\Filament\Resources\Operational\BankProfileResource\Pages\EditBankProfile;
use App\Filament\Resources\Operational\BankProfileResource\Pages\ListBankProfiles;
use App\Filament\Resources\Operational\BankProfileResource\RelationManagers\RegisteredOrdersRelationManager;
use App\Filament\Resources\Operational\BankProfileResource\Traits\Filters as BankProfileFilters;
use App\Filament\Resources\Operational\BankProfileResource\Traits\Form as BankProfileForm;
use App\Filament\Resources\Operational\BankProfileResource\Traits\Infolist as BankProfileInfolist;
use App\Filament\Resources\Operational\BankProfileResource\Traits\Table as BankProfileTable;
use App\Filament\Traits\HasDeskReferenceAction;
use App\Filament\Traits\HasExtraAttributesManagement;
use App\Filament\Traits\HasGlobalSearchConvention;
use App\Filament\Traits\HasResourcePermissions;
use App\Filament\Traits\HasStatusWorkflow;
use App\Models\BankProfile;
use App\Models\Category;
use App\Models\Product;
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
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Tables\Grouping\Group as TableGroup;
use Filament\Tables\Table as FilamentTable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class BankProfileResource extends Resource
{
    use BankProfileFilters, BankProfileForm, BankProfileInfolist, BankProfileTable, HasDeskReferenceAction, HasExtraAttributesManagement, HasGlobalSearchConvention, HasResourcePermissions, HasStatusWorkflow;

    protected static ?string $model = BankProfile::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office';

    protected static ?int $navigationSort = 2;

    public static function statusWorkflowType(): string
    {
        return BankProfile::TYPE_BANK_PROFILE;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('Bank Profile')
                    ->tabs([
                        Tab::make(__('resources/bankProfile/strings.form.tab_general'))
                            ->icon('heroicon-o-clipboard-document-list')
                            ->schema([
                                Group::make()
                                    ->schema([
                                        Section::make(__('resources/bankProfile/strings.form.section_main'))
                                            ->schema([
                                                static::getRegisteredOrderField(),
                                                static::getTargetableField(),
                                                static::getBpNumberField(),
                                                static::getOrderNumberField(),
                                                static::getBankField(),
                                                static::getSupplySourceField(),
                                                static::getCompanyField(),
                                                static::getStatusField(),
                                            ])->columns(2),
                                    ])
                                    ->columnSpan(['lg' => 2]),
                                Group::make()
                                    ->schema([
                                        Section::make(__('resources/bankProfile/strings.form.section_dates_notes'))
                                            ->schema([
                                                static::getWaitingDurationField(),
                                                static::getCreationDateField(),
                                                static::getAllocationDateField(),
                                                static::getPurchaseDateField(),
                                                static::getDeliveryDateField(),
                                                static::getPaymentDueDateField(),
                                                static::getCommitmentPaymentDateField(),
                                                static::getNotesField(),
                                                FormComponents::getAttachmentsField(),
                                                FormComponents::getAttachmentStatusManager(),
                                            ])
                                            ->columns(2),
                                    ])
                                    ->columnSpan(['lg' => 1]),
                            ])->columns(3),

                        Tab::make(__('resources/bankProfile/strings.form.tab_details'))
                            ->icon('heroicon-o-cog-6-tooth')
                            ->schema([
                                Group::make()
                                    ->schema([
                                        Section::make(__('resources/bankProfile/strings.form.section_financial'))
                                            ->schema([
                                                static::getCurrencyField(),
                                                static::getRequestedAmountField(),
                                                static::getPurchasedCurrencyField(),
                                                static::getPurchasedEquivalentField(),
                                                static::getFinalRateField(),
                                            ])->columns(6),

                                        Section::make(__('resources/bankProfile/strings.form.section_rates'))
                                            ->schema([
                                                static::getCommissionInputModeField(),
                                                static::getCommissionRateField(),
                                                static::getCommissionAmountPurchasedField(),
                                                static::getExchangeRateField(),
                                                static::getConversionRateField(),
                                                static::getDocumentsAmountField(),
                                            ])->columns(3),
                                    ])
                                    ->columnSpan(['lg' => 2]),
                                Group::make()
                                    ->schema([
                                        Section::make(__('resources/bankProfile/strings.form.section_summary'))
                                            ->schema(static::getSummaryFields())
                                            ->columns(2),
                                    ])
                                    ->columnSpan(['lg' => 1]),
                            ])->columns(3),
                        static::getExtraAttributesFormTab(),
                    ])
                    ->columnSpan('full'),
            ]);
    }

    public static function eagerRelations(): array
    {
        return [
            'creator',
            'updater',
            'attachments',
            'extraAttributes',
            'bank',
            'company',
            'requestedCurrency',
            'purchasedCurrency',
            'targetable' => fn (MorphTo $morphTo) => $morphTo->morphWith([Product::class, Category::class]),
            'registeredOrder',
            'status',
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(static::eagerRelations())
            ->with('registeredOrder.items.product')
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    protected static function globalSearchRelations(): array
    {
        return ['bank', 'company', 'status'];
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return [
            __('resources/bankProfile/strings.form.bank') => $record->bank?->localized_name ?? '—',
            __('resources/bankProfile/strings.form.company') => $record->company?->localized_name ?? '—',
            __('resources/bankProfile/strings.form.status') => $record->status?->localized_name ?? '—',
        ];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return '🏦 '.($record->bp_number ?? $record->id ?? '—');
    }

    public static function getGloballySearchableAttributes(): array
    {
        return static::withExtraAttributesSearch(['bp_number', 'order_number']);
    }

    public static function getModelLabel(): string
    {
        return __('resources/bankProfile/strings.general.model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('resources/dashboard/strings.navigation_group.operational_second');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBankProfiles::route('/'),
            'create' => CreateBankProfile::route('/create'),
            'edit' => EditBankProfile::route('/{record}/edit'),
        ];
    }

    public static function getPluralModelLabel(): string
    {
        return __('resources/bankProfile/strings.general.plural_model_label');
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RegisteredOrdersRelationManager::class,
        ];
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('Details')->tabs([
                    Tab::make(__('resources/bankProfile/strings.infolist.tab_general'))
                        ->icon('heroicon-o-building-office')
                        ->schema([
                            Section::make()
                                ->schema([
                                    static::viewRegisteredOrder(),
                                    static::viewBpNumber(),
                                    static::viewOrderNumber(),
                                    static::viewCompany(),
                                    static::viewBank(),
                                    static::viewTargetable(),
                                    static::viewSupplySource(),
                                    static::viewStatus(),
                                    static::viewCreationDate(),
                                    static::viewAllocationDate(),
                                    static::viewWaitingDuration(),
                                    static::viewPurchaseDate(),
                                    static::viewDeliveryDate(),
                                    static::viewPaymentDueDate(),
                                    static::viewCommitmentPaymentDate(),
                                    static::viewNotes(),
                                    static::viewCreator(),
                                    static::viewUpdater(),
                                    static::viewCreatedAt(),
                                    static::viewUpdatedAt(),
                                ])->columns(3),
                        ]),
                    Tab::make(__('resources/bankProfile/strings.infolist.tab_summary'))
                        ->icon('heroicon-o-calculator')
                        ->schema([
                            Section::make()
                                ->schema([
                                    static::viewRequestedCurrency(),
                                    static::viewRequestedAmount(),
                                    static::viewPurchasedCurrency(),
                                    static::viewPurchasedEquivalent(),
                                    static::viewCommissionRate(),
                                    static::viewExchangeRate(),
                                    static::viewFinalRate(),
                                    static::viewConversionRate(),
                                    static::viewDocumentsAmount(),
                                    static::viewCommissionAmountPurchased(),
                                    static::viewCommissionEquivalent(),
                                    static::viewFinalEquivalent(),
                                    static::viewRemainingCommitment(),
                                    static::viewTotalPurchasedRemittance(),
                                    static::viewTotalRequestedRemittance(),
                                    static::viewTotalRialRemittance(),
                                ])->columns(3),
                        ]),
                    Tab::make(__('resources/bankProfile/strings.infolist.tab_documents'))
                        ->icon('heroicon-o-paper-clip')
                        ->schema([
                            Section::make()->schema([static::viewAttachments()]),
                        ])
                        ->label(fn ($record) => tabBadge(
                            __('resources/bankProfile/strings.infolist.tab_documents'),
                            $record?->attachments->count() ?? 0,
                            'info'
                        )),
                    InfoComponents::getStatusHistoryTab(),
                    static::getExtraAttributesInfolistTab(),
                ])->columnSpanFull(),
            ]);
    }

    public static function table(FilamentTable $table): FilamentTable
    {
        return TableComponents::emptyState($table
            ->columns([
                static::showId(),
                static::showRegisteredOrder(),
                TableComponents::showItemSummary(search: fn (Builder $query, string $search): Builder => TableComponents::matchBankProfileItems($query, $search)),
                TableComponents::showRoContract('registeredOrder'),
                static::showBpNumber(),
                static::showTargetable(),
                static::showBank(),
                static::showCompany(),
                static::showStatus(),
                static::showRequestedAmount(),
                static::showRequestedCurrency(),
                static::showPaymentDueDate(),
                static::showCommitmentPaymentDate(),
                static::showCreator(),
                static::showUpdater(),
                static::showCreationTime(),
                static::showUpdateTime(),
                static::getStatusWorkflowProgressColumn(),
            ])
            ->filters([
                static::getRegisteredOrderFilter(),
                static::getStatusFilter(),
                static::getPaymentDueDateFilter(),
                static::getBankFilter(),
                static::getCompanyFilter(),
                static::getCreatorFilter(),
                static::getTrashedFilter(),
                static::getItemProductFilter(),
                static::getRoContractFilter(),
                static::getWithoutRegisteredOrderFilter(),
                static::getCreationDateFilter(),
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
                TableGroup::make('bank.name')
                    ->label(__('resources/bankProfile/strings.filters.group_bank'))
                    ->getTitleFromRecordUsing(fn (Model $record): ?string => $record->bank?->getLocalizedNameAttribute()),
                TableGroup::make('company.name')
                    ->label(__('resources/bankProfile/strings.filters.group_company'))
                    ->getTitleFromRecordUsing(fn (Model $record): ?string => $record->company?->getLocalizedNameAttribute()),
                TableGroup::make('registeredOrder.ro_number')
                    ->label(__('resources/bankProfile/strings.filters.group_registered_order'))
                    ->getTitleFromRecordUsing(fn (Model $record): ?string => $record->registeredOrder?->formatted_name ?? '-'),
                TableGroup::make('targetable_type')
                    ->label(__('resources/bankProfile/strings.filters.group_targetable'))
                    ->getTitleFromRecordUsing(fn (Model $record): ?string => $record->getTargetableFormatted('table')),
            ])
            ->striped()
            ->searchDebounce('1000ms')
            ->recordUrl(null)
            ->reorderableColumns()
            ->defaultSort('id', 'desc'));
    }
}
