<?php

namespace App\Filament\Resources\Operational\RegisteredOrderResource\Traits;

use App\Filament\Resources\Operational\ProformaInvoiceResource\Traits\UpdatesFromProformaInvoice;
use App\Filament\Resources\Operational\PurchaseOrderResource\Traits\UpdatesFromPurchaseOrders;
use App\Filament\Resources\Operational\PurchaseRequestResource\Traits\UpdatesFromPurchaseRequests;
use App\Models\RegisteredOrder;
use App\Models\Status;
use App\Services\CodeGenerator;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;

trait Form
{
    public static function getItemsSection(): Section
    {
        return Section::make(__('resources/registeredOrder/strings.form.section_line_items'))
            ->schema([
                static::itemsView(Repeater::make('items')->relationship()->hiddenLabel(), [
                    static::getItemProductIdField(),
                    static::getItemQuantityField(),
                    static::getItemUnitPriceField(),
                    static::getItemUnitField(),
                    static::getItemEntranceFeeField(),
                    static::getItemShippingCostField(),
                    static::getItemExtraCostField(),
                    static::getItemNetWeightField(),
                    static::getItemGrossWeightField(),
                    static::getItemLineTotalField(),
                    static::getItemPackingDetailsField(),
                    static::getItemNotesToggle(),
                    static::getItemDescriptionField(),
                ], 15)
                    ->defaultItems(0)
                    ->live()
                    ->addActionLabel(__('resources/registeredOrder/strings.form.add_item'))
                    ->afterStateUpdated(fn (Get $get, Set $set) => static::updateTotal($get, $set))
                    ->afterStateHydrated(fn (Get $get, Set $set) => static::updateTotal($get, $set))
                    ->deleteAction(fn ($action) => $action->after(fn (Get $get, Set $set) => static::updateTotal($get, $set)))
                    ->addAction(fn ($action) => $action->after(fn (Get $get, Set $set) => static::updateTotal($get, $set)))
                    ->mutateRelationshipDataBeforeFillUsing(fn (array $data): array => $data),
            ]);
    }

    use ItemCalculation,
        TotalCalculation,
        UpdatesFromProformaInvoice,
        UpdatesFromPurchaseOrders,
        UpdatesFromPurchaseRequests;

    public static function getBuyerField(): Select
    {
        return Select::make('buyer_id')
            ->label(__('resources/registeredOrder/strings.form.buyer'))
            ->relationship(
                name: 'buyerCompany',
                titleAttribute: app()->getLocale() === 'fa' ? 'name' : 'english_name',
            )
            ->searchable(['name', 'english_name'])
            ->preload()
            ->required()
            ->different('seller_id')
            ->validationMessages([
                'required' => __('resources/registeredOrder/strings.form.validation_required'),
                'different' => __('resources/registeredOrder/strings.form.validation_seller_buyer_different'),
                'in' => __('resources/registeredOrder/strings.form.validation_in'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.buyer'));
    }

    public static function getContractNumberField(): TextInput
    {
        return TextInput::make('contract_no')
            ->label(__('resources/registeredOrder/strings.form.contract_number'))
            ->maxLength(255)
            ->required()
            ->default(fn ($operation) => $operation == 'create' ? CodeGenerator::generate('contract_no') : null)
            ->validationMessages([
                'required' => __('resources/registeredOrder/strings.form.validation_required'),
                'max' => __('resources/registeredOrder/strings.form.validation_max_string'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.contract_number'))
            ->helperText(__('resources/registeredOrder/strings.form.helper_contract_number'));
    }

    public static function getCurrencyField(): Select
    {
        return Select::make('currency_id')
            ->label(__('resources/registeredOrder/strings.form.currency'))
            ->relationship(
                name: 'currency',
                titleAttribute: app()->getLocale() === 'fa' ? 'name' : 'english_name',
            )
            ->searchable()
            ->preload()
            ->required()
            ->validationMessages([
                'required' => __('resources/registeredOrder/strings.form.validation_required'),
                'in' => __('resources/registeredOrder/strings.form.validation_in'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.currency'));
    }

    public static function getCurrencyTypeField(): Select
    {
        return Select::make('currency_type')
            ->label(__('resources/registeredOrder/strings.form.currency_type'))
            ->options(__('resources/registeredOrder/strings.general.currency_types'))
            ->validationMessages([
                'in' => __('resources/registeredOrder/strings.form.validation_in'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.currency_type'))
            ->helperText(__('resources/registeredOrder/strings.form.helper_currency_type'));
    }

    public static function getExpectedDeliveryDateField()
    {
        return DatePicker::make('expected_delivery_date')
            ->label(__('resources/registeredOrder/strings.form.expected_delivery_date'))
            ->helperText(__('resources/registeredOrder/strings.form.helper_expected_delivery_date'))
            ->native(false)
            ->adaptive()
            ->afterOrEqual('order_date')
            ->validationMessages([
                'date' => __('resources/registeredOrder/strings.form.validation_date'),
                'after_or_equal' => __('resources/registeredOrder/strings.form.validation_after_or_equal_order_date'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.expected_delivery_date'));
    }

    public static function getIncotermsField(): Select
    {
        return Select::make('incoterms')
            ->label(__('resources/registeredOrder/strings.form.incoterms'))
            ->options(__('resources/registeredOrder/strings.general.delivery_terms'))
            ->searchable()
            ->validationMessages([
                'in' => __('resources/registeredOrder/strings.form.validation_in'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.incoterms'));
    }

    public static function getInsuranceDateField()
    {
        return DatePicker::make('insurance_date')
            ->label(__('resources/registeredOrder/strings.form.insurance_date'))
            ->adaptive()
            ->native(false)
            ->validationMessages([
                'date' => __('resources/registeredOrder/strings.form.validation_date'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.insurance_date'));
    }

    public static function getInsuranceNumberField(): TextInput
    {
        return TextInput::make('insurance_number')
            ->label(__('resources/registeredOrder/strings.form.insurance_number'))
            ->maxLength(255)
            ->validationMessages([
                'max' => __('resources/registeredOrder/strings.form.validation_max_string'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.insurance_number'));
    }

    public static function getInsuranceProviderField(): TextInput
    {
        return TextInput::make('insurance_provider')
            ->label(__('resources/registeredOrder/strings.form.insurance_provider'))
            ->maxLength(255)
            ->validationMessages([
                'max' => __('resources/registeredOrder/strings.form.validation_max_string'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.insurance_provider'));
    }

    public static function getItemDescriptionField(): Textarea
    {
        return Textarea::make('description')
            ->label(__('resources/registeredOrder/strings.form.item_description'))
            ->hiddenLabel()
            ->maxLength(65535)
            ->live()
            ->extraAttributes(fn (Get $get) => ['style' => ! $get('show_notes') ? 'display: none;' : ''])
            ->columnSpanFull()
            ->rules(['nullable', 'string', 'max:65535'])
            ->validationMessages([
                'string' => __('resources/registeredOrder/strings.form.validation_string'),
                'max' => __('resources/registeredOrder/strings.form.validation_max_string'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.item_description'));
    }

    public static function getItemNotesToggle(): Toggle
    {
        return Toggle::make('show_notes')
            ->label(__('resources/registeredOrder/strings.form.add_notes'))
            ->onIcon('heroicon-s-check-circle')
            ->offIcon('heroicon-s-x-circle')
            ->onColor('success')
            ->offColor('danger')
            ->columnSpanFull()
            ->live()
            ->afterStateHydrated(fn (Set $set, Get $get) => $set('show_notes', filled($get('description'))))
            ->afterStateUpdated(fn (?bool $state, Set $set) => ! $state ? $set('description', null) : null);
    }

    public static function getItemPackingDetailsField(): Textarea
    {
        return Textarea::make('packing_details')
            ->label(__('resources/registeredOrder/strings.form.packing_details'))
            ->rows(2)
            ->columnSpanFull()
            ->maxLength(65535)
            ->validationMessages(['max' => __('resources/registeredOrder/strings.form.validation_max_text')])
            ->validationAttribute(__('resources/registeredOrder/strings.form.packing_details'));
    }

    public static function getNotesField(): RichEditor
    {
        return RichEditor::make('notes')
            ->label(__('resources/registeredOrder/strings.form.notes'))
            ->toolbarButtons(['bold', 'underline', 'link', 'bulletList', 'orderedList'])
            ->columnSpanFull();
    }

    public static function getOfficialRegistrationNoField(): TextInput
    {
        return TextInput::make('official_registration_no')
            ->label(__('resources/registeredOrder/strings.form.official_registration_no'))
            ->maxLength(255)
            ->validationMessages([
                'max' => __('resources/registeredOrder/strings.form.validation_max_string'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.official_registration_no'))
            ->helperText(__('resources/registeredOrder/strings.form.helper_official_registration_no'));
    }

    public static function getOrderDateField()
    {
        return DatePicker::make('order_date')
            ->label(__('resources/registeredOrder/strings.form.order_date'))
            ->default(now())
            ->required()
            ->adaptive()
            ->native(false)
            ->validationMessages([
                'date' => __('resources/registeredOrder/strings.form.validation_date'),
                'required' => __('resources/registeredOrder/strings.form.validation_required'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.order_date'));
    }

    public static function getProformaInvoicesField(): Select
    {
        return Select::make('proformaInvoices')
            ->label(__('resources/registeredOrder/strings.form.proforma_invoices'))
            ->relationship(name: 'proformaInvoices')
            ->getOptionLabelFromRecordUsing(fn (Model $record) => $record->formatted_name)
            ->columnSpanFull()
            ->multiple()
            ->preload()
            ->live()
            ->searchable()
            ->afterStateUpdated(function ($state, Set $set, Get $get) {
                self::populateFromPI($state, $set);
                self::updateTotal($get, $set);
            })
            ->visible(fn (Get $get): bool => $get('source_type') === 'pi' || filled($get('proformaInvoices')))
            ->validationMessages([
                '*.in' => __('resources/registeredOrder/strings.form.validation_in'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.proforma_invoices'));
    }

    public static function getPurchaseOrdersField(): Select
    {
        return Select::make('purchaseOrders')
            ->label(__('resources/registeredOrder/strings.form.purchase_orders'))
            ->relationship(
                name: 'purchaseOrders',
                modifyQueryUsing: fn ($query) => $query->whereHas('status', fn ($statusQuery) => $statusQuery->whereIn('english_name', RegisteredOrder::LINKABLE_STATUSES['purchaseOrders']))->latest())
            ->getOptionLabelFromRecordUsing(fn (Model $record) => $record->formatted_name)
            ->columnSpanFull()
            ->multiple()
            ->preload()
            ->live()
            ->searchable()
            ->afterStateUpdated(function ($state, Set $set, Get $get) {
                self::populateFromPO($state, $set);
                self::updateTotal($get, $set);
            })
            ->visible(fn (Get $get): bool => $get('source_type') === 'po' || filled($get('purchaseOrders')))
            ->validationMessages([
                '*.in' => __('resources/registeredOrder/strings.form.validation_in'),
            ])
            ->validationAttribute(__('resources/general/strings.relevant_module.form.purchase_orders'));
    }

    public static function getPurchaseRequestsField(): Select
    {
        return Select::make('purchaseRequests')
            ->label(__('resources/registeredOrder/strings.form.purchase_requests'))
            ->relationship(
                name: 'purchaseRequests',
                modifyQueryUsing: fn ($query) => $query->whereHas('status', fn ($statusQuery) => $statusQuery->whereIn('english_name', RegisteredOrder::LINKABLE_STATUSES['purchaseRequests']))->latest())
            ->getOptionLabelFromRecordUsing(fn (Model $record) => $record->formatted_name)
            ->columnSpanFull()
            ->multiple()
            ->preload()
            ->live()
            ->searchable()
            ->afterStateUpdated(function ($state, Set $set, Get $get) {
                self::populateFromPR($state, $set);
                static::updateTotal($get, $set);
            })
            ->visible(fn (Get $get): bool => $get('source_type') === 'pr' || filled($get('purchaseRequests')))
            ->validationMessages([
                '*.in' => __('resources/registeredOrder/strings.form.validation_in'),
            ])
            ->validationAttribute(__('resources/general/strings.relevant_module.form.purchase_requests'));
    }

    public static function getRoNumberField(): TextInput
    {
        return TextInput::make('ro_number')
            ->label(__('resources/registeredOrder/strings.form.ro_number'))
            ->helperText(__('resources/registeredOrder/strings.form.helper_ro_number'))
            ->required()
            ->readOnly()
            ->maxLength(255)
            ->unique(ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->withoutTrashed())
            ->default(fn ($operation) => $operation == 'create' ? CodeGenerator::generate('ro_number') : null)
            ->validationMessages([
                'required' => __('resources/registeredOrder/strings.form.validation_required'),
                'unique' => __('resources/registeredOrder/strings.form.validation_unique'),
                'max' => __('resources/registeredOrder/strings.form.validation_max_string'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.ro_number'));
    }

    public static function getSellerField(): Select
    {
        return Select::make('seller_id')
            ->label(__('resources/registeredOrder/strings.form.seller'))
            ->helperText(__('resources/registeredOrder/strings.form.helper_seller'))
            ->relationship(
                name: 'sellerCompany',
                titleAttribute: app()->getLocale() === 'fa' ? 'name' : 'english_name',
            )
            ->searchable(['name', 'english_name'])
            ->preload()
            ->required()
            ->different('buyer_id')
            ->validationMessages([
                'required' => __('resources/registeredOrder/strings.form.validation_required'),
                'different' => __('resources/registeredOrder/strings.form.validation_seller_buyer_different'),
                'in' => __('resources/registeredOrder/strings.form.validation_in'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.seller'));
    }

    public static function getSourceTypeField(): Radio
    {
        return Radio::make('source_type')
            ->label(__('resources/general/strings.relevant_module.form.related_to'))
            ->helperText(__('resources/registeredOrder/strings.form.helper_source_type'))
            ->inline()
            ->options([
                'pr' => __('resources/registeredOrder/strings.form.purchase_requests_related'),
                'pi' => __('resources/registeredOrder/strings.form.proforma_invoices_related'),
                'po' => __('resources/registeredOrder/strings.form.purchase_orders_related'),
            ])
            ->columnSpanFull()
            ->default(null)
            ->live()
            ->validationMessages([
                'in' => __('resources/registeredOrder/strings.form.validation_in'),
            ])
            ->afterStateHydrated(function (Set $set, Get $get, ?Model $record) {
                if (filled($get('source_type'))) {
                    return;
                }

                $set('source_type', match (true) {
                    $record?->purchaseRequests()->exists() => 'pr',
                    $record?->proformaInvoices()->exists() => 'pi',
                    $record?->purchaseOrders()->exists() => 'po',
                    default => null,
                });
            });
    }

    public static function getStatusField(): Select
    {
        return static::getStatusWorkflowField('status_id', fn (Select $field) => $field
            ->label(__('resources/registeredOrder/strings.form.status'))
            ->searchable()
            ->preload()
            ->validationMessages([
                'required' => __('resources/registeredOrder/strings.form.validation_required'),
                'in' => __('resources/registeredOrder/strings.form.validation_in'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.status'))
            ->helperText(__('resources/registeredOrder/strings.form.helper_status')), null, fn () => Status::findBy(RegisteredOrder::TYPE_REGISTERED_ORDER, 'Submitted')?->id);
    }

    public static function getTotalAmountField(): TextEntry
    {
        return TextEntry::make('total_amount')
            ->label(__('resources/registeredOrder/strings.form.total_amount'))
            ->columnSpan(1)
            ->live()
            ->formatStateUsing(fn (Get $get) => is_numeric($get('total_amount')) ? '💰 '.preciseNumber($get('total_amount')) : $get('total_amount'));
    }

    public static function getTotalQuantityField(): TextEntry
    {
        return TextEntry::make('total_quantity')
            ->label(__('resources/registeredOrder/strings.form.total_quantity'))
            ->columnSpan(1)
            ->live()
            ->formatStateUsing(fn (Get $get) => is_numeric($get('total_quantity')) ? '📦 '.preciseNumber($get('total_quantity')) : $get('total_quantity'));
    }

    public static function getValidityDateField()
    {
        return DatePicker::make('validity_date')
            ->label(__('resources/registeredOrder/strings.form.validity_date'))
            ->helperText(__('resources/registeredOrder/strings.form.helper_validity_date'))
            ->native(false)
            ->adaptive()
            ->afterOrEqual('order_date')
            ->validationMessages([
                'date' => __('resources/registeredOrder/strings.form.validation_date'),
                'after_or_equal' => __('resources/registeredOrder/strings.form.validation_after_or_equal_order_date'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.validity_date'));
    }

    protected static function getItemEntranceFeeField(): TextInput
    {
        return TextInput::make('entrance_fee')
            ->label(__('resources/registeredOrder/strings.form.entrance_fee'))
            ->numeric()
            ->hint(fn (Get $get) => delimiter($get('entrance_fee')))
            ->minValue(0)
            ->columnSpan(4)
            ->live(onBlur: true)
            ->validationMessages([
                'numeric' => __('resources/registeredOrder/strings.form.validation_numeric'),
                'min' => __('resources/registeredOrder/strings.form.validation_min_numeric_zero'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.entrance_fee'));
    }

    protected static function getItemExtraCostField(): TextInput
    {
        return TextInput::make('extra_cost')
            ->label(__('resources/registeredOrder/strings.form.extra_cost'))
            ->numeric()
            ->afterStateUpdated(fn (Get $get, Set $set) => static::updateItemLineTotal($get, $set))
            ->hint(fn (Get $get) => delimiter($get('extra_cost')))
            ->minValue(0)
            ->columnSpan(4)
            ->live(onBlur: true)
            ->validationMessages([
                'numeric' => __('resources/registeredOrder/strings.form.validation_numeric'),
                'min' => __('resources/registeredOrder/strings.form.validation_min_numeric_zero'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.extra_cost'));
    }

    protected static function getItemGrossWeightField(): TextInput
    {
        return TextInput::make('gross_weight')
            ->label(__('resources/registeredOrder/strings.form.gross_weight'))
            ->prefix('⏲️')
            ->numeric()
            ->hint(fn (Get $get) => delimiter($get('gross_weight')))
            ->minValue(0)
            ->columnSpan(4)
            ->validationMessages([
                'numeric' => __('resources/registeredOrder/strings.form.validation_numeric'),
                'min' => __('resources/registeredOrder/strings.form.validation_min_numeric_zero'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.gross_weight'));
    }

    protected static function getItemLineTotalField(): TextInput
    {
        return TextInput::make('line_total')
            ->label(__('resources/registeredOrder/strings.form.line_total'))
            ->readOnly()
            ->columnSpan(4)
            ->live()
            ->dehydrateStateUsing(fn ($state) => is_numeric($state) ? $state : (float) preg_replace('/[^0-9.]/', '', $state))
            ->formatStateUsing(fn (Get $get) => is_numeric($get('line_total')) ? '💰 '.preciseNumber($get('line_total')) : $get('line_total'));
    }

    protected static function getItemNetWeightField(): TextInput
    {
        return TextInput::make('net_weight')
            ->label(__('resources/registeredOrder/strings.form.net_weight'))
            ->prefix('⏲️')
            ->numeric()
            ->hint(fn (Get $get) => delimiter($get('net_weight')))
            ->columnSpan(4)
            ->minValue(0)
            ->validationMessages([
                'numeric' => __('resources/registeredOrder/strings.form.validation_numeric'),
                'min' => __('resources/registeredOrder/strings.form.validation_min_numeric_zero'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.net_weight'));
    }

    //    protected static function getItemProductIdField(): Select
    //    {
    //        return Select::make('product_id')
    //            ->label(__('resources/registeredOrder/strings.form.product'))
    //            ->relationship('product', app()->getLocale() === 'fa' ? 'name' : 'english_name')
    //            ->searchable(['name', 'english_name', 'code'])
    //            ->preload()
    //            ->required()
    //            ->distinct()
    //            ->columnSpan(9)
    //            ->disableOptionsWhenSelectedInSiblingRepeaterItems()
    //            ->validationMessages([
    //                'required' => __('resources/registeredOrder/strings.form.validation_required'),
    //            ])
    //            ->validationAttribute(__('resources/registeredOrder/strings.form.product'));
    //    }

    protected static function getItemProductIdField(): Select
    {
        $titleAttribute = app()->getLocale() === 'fa' ? 'name' : 'english_name';

        return Select::make('product_id')
            ->label(__('resources/registeredOrder/strings.form.product'))
            ->relationship(
                name: 'product',
                titleAttribute: $titleAttribute,
                modifyQueryUsing: fn ($query) => $query->whereNotNull($titleAttribute)
            )
            ->searchable(['name', 'english_name', 'code'])
            ->preload()
            ->required()
            ->distinct()
            ->columnSpan(9)
            ->disableOptionsWhenSelectedInSiblingRepeaterItems()
            ->validationMessages([
                'required' => __('resources/registeredOrder/strings.form.validation_required'),
                'distinct' => __('resources/registeredOrder/strings.form.validation_distinct'),
                'in' => __('resources/registeredOrder/strings.form.validation_in'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.product'));
    }

    protected static function getItemQuantityField(): TextInput
    {
        return TextInput::make('quantity')
            ->label(__('resources/registeredOrder/strings.form.quantity'))
            ->helperText(__('resources/registeredOrder/strings.form.helper_quantity'))
            ->required()
            ->numeric()
            ->minValue(0.01)
            ->live(onBlur: true)
            ->columnSpan(3)
            ->afterStateUpdated(function (Get $get, Set $set) {
                static::updateItemLineTotal($get, $set);
            })
            ->validationMessages([
                'required' => __('resources/registeredOrder/strings.form.validation_required'),
                'numeric' => __('resources/registeredOrder/strings.form.validation_numeric'),
                'min' => __('resources/registeredOrder/strings.form.validation_min_numeric'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.quantity'));
    }

    protected static function getItemShippingCostField(): TextInput
    {
        return TextInput::make('shipping_cost')
            ->label(__('resources/registeredOrder/strings.form.shipping_cost'))
            ->numeric()
            ->hint(fn (Get $get) => delimiter($get('shipping_cost')))
            ->afterStateUpdated(fn (Get $get, Set $set) => static::updateItemLineTotal($get, $set))
            ->minValue(0)
            ->columnSpan(4)
            ->live(onBlur: true)
            ->validationMessages([
                'numeric' => __('resources/registeredOrder/strings.form.validation_numeric'),
                'min' => __('resources/registeredOrder/strings.form.validation_min_numeric_zero'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.shipping_cost'));
    }

    protected static function getItemUnitField(): Select
    {
        return Select::make('unit')
            ->label(__('resources/registeredOrder/strings.form.unit'))
            ->options(__('resources/general/strings.metrics'))
            ->required()
            ->columnSpan(3)
            ->validationMessages([
                'required' => __('resources/registeredOrder/strings.form.validation_required'),
                'in' => __('resources/registeredOrder/strings.form.validation_in'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.unit'));
    }

    protected static function getItemUnitPriceField(): TextInput
    {
        return TextInput::make('unit_price')
            ->label(__('resources/registeredOrder/strings.form.unit_price'))
            ->helperText(__('resources/registeredOrder/strings.form.helper_unit_price'))
            ->prefix('💰')
            ->required()
            ->numeric()
            ->columnSpan(3)
            ->minValue(0)
            ->live(onBlur: true)
            ->afterStateUpdated(fn (Get $get, Set $set) => static::updateItemLineTotal($get, $set))
            ->validationMessages([
                'required' => __('resources/registeredOrder/strings.form.validation_required'),
                'numeric' => __('resources/registeredOrder/strings.form.validation_numeric'),
                'min' => __('resources/registeredOrder/strings.form.validation_min_numeric_zero'),
            ])
            ->validationAttribute(__('resources/registeredOrder/strings.form.unit_price'));
    }
}
