<?php

namespace App\Services\Search\Support;

use App\Models\Bank;
use App\Models\BankProfile;
use App\Models\Category;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Custom;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProformaInvoice;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\RegisteredOrder;
use App\Models\Shipment;
use App\Models\Status;

class SearchRegistry
{
    public const THEME = [
        'blue' => 'bg-blue-50 dark:bg-blue-500/10 text-blue-700 dark:text-blue-400 border border-blue-200 dark:border-blue-500/20',
        'green' => 'bg-green-50 dark:bg-green-500/10 text-green-700 dark:text-green-400 border border-green-200 dark:border-green-500/20',
        'yellow' => 'bg-yellow-50 dark:bg-yellow-500/10 text-yellow-800 dark:text-yellow-400 border border-yellow-200 dark:border-yellow-500/20',
        'red' => 'bg-red-50 dark:bg-red-500/10 text-red-700 dark:text-red-400 border border-red-200 dark:border-red-500/20',
        'slate' => 'bg-slate-100 dark:bg-white/5 text-slate-500 dark:text-slate-400 border border-slate-200 dark:border-white/10',
    ];

    public const PIPELINE = [
        'purchaseRequest', 'proformaInvoice', 'purchaseOrder', 'registeredOrder',
        'bankProfile', 'payment', 'shipment', 'custom',
    ];

    public const LINK_STAGES = ['purchaseRequest', 'proformaInvoice', 'purchaseOrder', 'registeredOrder'];

    private ?array $registry = null;

    private array $permissions = [];

    public function all(): array
    {
        return $this->registry ??= $this->build();
    }

    public function can(string $model): bool
    {
        return $this->permissions[$model] ??= userCan($model);
    }

    public function registerUrl(?string $stage = null, ?int $id = null): ?string
    {
        if (! $this->can(RegisteredOrder::class) || ! userCan(RegisteredOrder::class, 'create')) {
            return null;
        }

        $param = ['purchaseRequest' => 'purchase_request_id', 'proformaInvoice' => 'proforma_invoice_id', 'purchaseOrder' => 'purchase_order_id'][$stage] ?? null;

        return route('filament.dashboard.resources.registered-orders.create', $param ? [$param => $id] : []);
    }

    public function meta(): array
    {
        return [...$this->requestMeta(), ...$this->fulfilmentMeta()];
    }

    private function requestMeta(): array
    {
        return [
            'purchaseRequest' => [
                'identifier' => ['pr_number'],
                'status_columns' => ['status_id'],
                'extra' => [
                    ['col' => 'required_by_date', 'type' => 'date'],
                    ['col' => 'urgency_level', 'type' => 'enum:resources/purchaseRequest/strings.general.urgency'],
                    ['col' => 'total_estimated_cost', 'type' => 'money'],
                ],
                'compare' => [],
                'ros' => ['relation' => 'registeredOrders'],
                'fetch' => fn ($ctx) => PurchaseRequest::whereKey($ctx['ids']['purchaseRequest'] ?? []),
            ],
            'proformaInvoice' => [
                'identifier' => ['invoice_no', 'contract_no'],
                'status_columns' => [],
                'extra' => [
                    ['col' => 'seller_id', 'type' => 'company', 'label' => __('resources/proformaInvoice/strings.form.seller_company')],
                    ['col' => 'total_amount', 'type' => 'money', 'currency' => 'main_currency_id'],
                    ['col' => 'invoice_date', 'type' => 'date'],
                ],
                'compare' => ['contract' => 'contract_no', 'currency' => 'main_currency_id', 'seller' => 'seller_id', 'buyer' => 'buyer_id'],
                'ros' => ['relation' => 'registeredOrders'],
                'fetch' => fn ($ctx) => ProformaInvoice::whereKey($ctx['ids']['proformaInvoice'] ?? []),
            ],
            'purchaseOrder' => [
                'identifier' => ['po_number'],
                'status_columns' => ['status_id'],
                'extra' => [
                    ['col' => 'seller_id', 'type' => 'company'],
                    ['col' => 'order_date', 'type' => 'date'],
                    ['col' => 'incoterms', 'type' => 'enum:resources/purchaseOrder/strings.general.delivery_terms'],
                ],
                'compare' => ['currency' => 'currency_id', 'seller' => 'seller_id', 'buyer' => 'buyer_id', 'incoterms' => 'incoterms'],
                'ros' => ['relation' => 'registeredOrders'],
                'fetch' => fn ($ctx) => PurchaseOrder::whereKey($ctx['ids']['purchaseOrder'] ?? []),
            ],
            'registeredOrder' => [
                'identifier' => ['ro_number', 'official_registration_no'],
                'status_columns' => ['status_id'],
                'extra' => [
                    ['col' => 'currency_id', 'type' => 'currency'],
                    ['col' => 'incoterms', 'type' => 'enum:resources/registeredOrder/strings.general.delivery_terms'],
                ],
                'compare' => ['contract' => 'contract_no', 'currency' => 'currency_id', 'seller' => 'seller_id', 'buyer' => 'buyer_id', 'incoterms' => 'incoterms'],
                'ros' => ['self' => true],
                'fetch' => fn ($ctx) => RegisteredOrder::whereKey($ctx['ids']['registeredOrder'] ?? []),
            ],
        ];
    }

    private function fulfilmentMeta(): array
    {
        return [
            'bankProfile' => [
                'identifier' => ['bp_number'],
                'status_columns' => ['status_id'],
                'extra' => [
                    ['col' => 'bank_id', 'type' => 'bank'],
                    ['col' => 'requested_amount', 'type' => 'money', 'currency' => 'requested_currency_id'],
                    ['col' => 'exchange_rate', 'type' => 'text'],
                ],
                'compare' => ['currency' => 'requested_currency_id'],
                'ros' => ['relation' => 'registeredOrder'],
                'fetch' => fn ($ctx) => BankProfile::whereIn('registered_order_id', $ctx['roIds']),
            ],
            'payment' => [
                'identifier' => ['payment_no'],
                'status_columns' => ['status_id'],
                'extra' => [
                    ['col' => 'total_amount', 'type' => 'money', 'currency' => 'currency_id'],
                    ['col' => 'payment_date', 'type' => 'date'],
                    ['col' => 'payment_deadline', 'type' => 'date'],
                ],
                'compare' => [],
                'ros' => ['payment' => true],
                'fetch' => fn ($ctx) => Payment::where(fn ($q) => $q->where('targetable_type', RegisteredOrder::class)->whereIn('targetable_id', $ctx['roIds']))
                    ->orWhere(fn ($q) => $q->where('targetable_type', PurchaseOrder::class)->whereIn('targetable_id', $ctx['poIds'])),
            ],
            'shipment' => [
                'identifier' => ['shipment_no'],
                'status_columns' => ['status_id', 'container_status_id', 'operation_status_id', 'shipment_status_id', 'doc_status_id'],
                'extra' => [
                    ['col' => 'container_no', 'type' => 'text'],
                    ['col' => 'eta', 'type' => 'date'],
                    ['col' => 'bl_number', 'type' => 'text'],
                ],
                'compare' => ['contract' => 'contract_no'],
                'ros' => ['relation' => 'registeredOrder'],
                'fetch' => fn ($ctx) => Shipment::whereIn('registered_order_id', $ctx['roIds']),
            ],
            'custom' => [
                'identifier' => ['declaration_no', 'custom_no'],
                'status_columns' => ['clearance_status_id', 'bank_guarantee_status_id', 'commitment_status_id'],
                'extra' => [
                    ['col' => 'declaration_no', 'type' => 'text'],
                    ['col' => 'clearance_date', 'type' => 'date'],
                    ['col' => 'clearance_type', 'type' => 'enum:resources/custom/strings.general.clearance_types'],
                ],
                'compare' => ['contract' => 'contract_no'],
                'ros' => ['relation' => 'registeredOrder'],
                'fetch' => fn ($ctx) => Custom::where(fn ($q) => $q->whereIn('registered_order_id', $ctx['roIds']))
                    ->orWhere(fn ($q) => $q->whereNull('registered_order_id')->whereIn('shipment_id', $ctx['shipmentIds'])),
            ],
        ];
    }

    private function build(): array
    {
        return [...$this->documents(), ...$this->fulfilment(), ...$this->master()];
    }

    private function documents(): array
    {
        return [
            'purchaseRequest' => [
                'model' => PurchaseRequest::class,
                'icon' => 'shopping-cart',
                'color' => 'blue',
                'by_user' => true,
                'url' => fn ($r) => route('filament.dashboard.resources.purchase-requests.edit', ['record' => $r->id]),
                'label' => __('resources/purchaseRequest/strings.general.model_label'),
                'search' => ['pr_number', 'rejection_reason'],
                'with' => ['status', 'requester', 'department', 'costCenter'],
                'progress' => ['pr_number', 'status_id', 'requester_id', 'required_by_date', 'urgency_level', 'department_id', 'cost_center_id'],
                'title' => fn ($r) => $r->pr_number ?? ('#'.$r->id),
                'details' => [
                    [__('resources/purchaseRequest/strings.form.status'), fn ($r) => $r->status?->localized_name],
                    [__('resources/purchaseRequest/strings.form.requester'), fn ($r) => $r->requester?->name],
                    [__('resources/purchaseRequest/strings.form.department'), fn ($r) => $r->department?->localized_name],
                    [__('resources/purchaseRequest/strings.form.rejection_reason'), fn ($r) => $r->rejection_reason],
                ],
            ],

            'proformaInvoice' => [
                'model' => ProformaInvoice::class,
                'icon' => 'document-text',
                'color' => 'blue',
                'by_user' => true,
                'url' => fn ($r) => route('filament.dashboard.resources.proforma-invoices.edit', ['record' => $r->id]),
                'label' => __('resources/proformaInvoice/strings.general.model_label'),
                'search' => ['invoice_no', 'contract_no'],
                'with' => ['sellerCompany', 'buyerCompany', 'mainCurrency'],
                'progress' => ['invoice_no', 'contract_no', 'seller_id', 'buyer_id', 'invoice_date', 'validity_date', 'main_currency_id'],
                'title' => fn ($r) => $r->invoice_no ?? $r->contract_no ?? ('#'.$r->id),
                'details' => [
                    [__('resources/proformaInvoice/strings.form.invoice_no'), fn ($r) => $r->invoice_no],
                    [__('resources/proformaInvoice/strings.form.buyer_company'), fn ($r) => $r->buyerCompany?->localized_name],
                    [__('resources/proformaInvoice/strings.form.contract_no'), fn ($r) => $r->contract_no],
                    [__('resources/proformaInvoice/strings.form.validity_date'), fn ($r) => SearchLabels::d($r->validity_date)],
                    [__('resources/proformaInvoice/strings.form.delivery_terms'), fn ($r) => SearchLabels::enumLabel('resources/proformaInvoice/strings.general.delivery_terms', $r->delivery_terms)],
                ],
            ],

            'registeredOrder' => [
                'model' => RegisteredOrder::class,
                'icon' => 'document-check',
                'color' => 'green',
                'by_user' => true,
                'url' => fn ($r) => route('filament.dashboard.resources.registered-orders.edit', ['record' => $r->id]),
                'label' => __('resources/registeredOrder/strings.general.model_label'),
                'search' => ['ro_number', 'contract_no', 'official_registration_no', 'insurance_number', 'insurance_provider'],
                'with' => ['sellerCompanyExclusive', 'buyerCompany', 'status', 'currency'],
                'progress' => ['ro_number', 'contract_no', 'seller_id', 'buyer_id', 'status_id', 'order_date'],
                'title' => fn ($r) => $r->ro_number ?? $r->contract_no ?? ('#'.$r->id),
                'details' => [
                    [__('resources/registeredOrder/strings.form.seller'), fn ($r) => $r->sellerCompanyExclusive?->localized_name],
                    [__('resources/registeredOrder/strings.form.buyer'), fn ($r) => $r->buyerCompany?->localized_name],
                    [__('resources/registeredOrder/strings.form.status'), fn ($r) => $r->status?->localized_name],
                    [__('resources/registeredOrder/strings.form.official_registration_no'), fn ($r) => $r->official_registration_no],
                    [__('resources/registeredOrder/strings.form.order_date'), fn ($r) => SearchLabels::d($r->order_date)],
                    [__('resources/registeredOrder/strings.form.validity_date'), fn ($r) => SearchLabels::d($r->validity_date)],
                    [__('resources/registeredOrder/strings.form.insurance_number'), fn ($r) => $r->insurance_number],
                    [__('resources/registeredOrder/strings.form.insurance_provider'), fn ($r) => $r->insurance_provider],
                    [__('resources/registeredOrder/strings.form.expected_delivery_date'), fn ($r) => SearchLabels::d($r->expected_delivery_date)],
                    [__('resources/registeredOrder/strings.form.total_amount'), fn ($r) => SearchLabels::formatMoney($r->total_amount, $r->currency?->localized_name)],
                ],
            ],

            'bankProfile' => [
                'model' => BankProfile::class,
                'icon' => 'building-office',
                'color' => 'green',
                'by_user' => true,
                'url' => fn ($r) => route('filament.dashboard.resources.bank-profiles.edit', ['record' => $r->id]),
                'label' => __('resources/bankProfile/strings.general.model_label'),
                'search' => ['bp_number', 'order_number'],
                'with' => ['bank', 'company', 'status', 'requestedCurrency', 'purchasedCurrency'],
                'progress' => ['bp_number', 'bank_id', 'company_id', 'status_id', 'order_number', 'payment_due_date'],
                'title' => fn ($r) => $r->bp_number ?? ('#'.$r->id),
                'details' => [
                    [__('resources/bankProfile/strings.form.company'), fn ($r) => $r->company?->localized_name],
                    [__('resources/bankProfile/strings.form.status'), fn ($r) => $r->status?->localized_name],
                    [__('resources/bankProfile/strings.form.order_number'), fn ($r) => $r->order_number],
                    [__('resources/bankProfile/strings.form.payment_due_date'), fn ($r) => SearchLabels::d($r->payment_due_date)],
                    [__('resources/bankProfile/strings.form.purchased_equivalent'), fn ($r) => SearchLabels::formatMoney($r->purchased_equivalent, $r->purchasedCurrency?->localized_name)],
                ],
            ],

        ];
    }

    private function fulfilment(): array
    {
        return [
            'purchaseOrder' => [
                'model' => PurchaseOrder::class,
                'icon' => 'shopping-bag',
                'color' => 'yellow',
                'by_user' => true,
                'url' => fn ($r) => route('filament.dashboard.resources.purchase-orders.edit', ['record' => $r->id]),
                'label' => __('resources/purchaseOrder/strings.general.model_label'),
                'search' => ['po_number'],
                'with' => ['sellerCompanyExclusive', 'buyerCompany', 'currency', 'status'],
                'progress' => ['po_number', 'seller_id', 'buyer_id', 'currency_id', 'status_id', 'order_date'],
                'title' => fn ($r) => $r->po_number ?? ('#'.$r->id),
                'details' => [
                    [__('resources/purchaseOrder/strings.form.buyer'), fn ($r) => $r->buyerCompany?->localized_name],
                    [__('resources/purchaseOrder/strings.form.currency'), fn ($r) => $r->currency?->localized_name],
                    [__('resources/purchaseOrder/strings.form.status'), fn ($r) => $r->status?->localized_name],
                    [__('resources/purchaseOrder/strings.form.expected_delivery_date'), fn ($r) => SearchLabels::d($r->expected_delivery_date)],
                    [__('resources/purchaseOrder/strings.form.total_amount'), fn ($r) => SearchLabels::formatMoney($r->total_amount, $r->currency?->localized_name)],
                ],
            ],

            'payment' => [
                'model' => Payment::class,
                'icon' => 'banknotes',
                'color' => 'yellow',
                'by_user' => true,
                'url' => fn ($r) => route('filament.dashboard.resources.payments.edit', ['record' => $r->id]),
                'label' => __('resources/payment/strings.general.model_label'),
                'search' => ['payment_no', 'beneficiary_name', 'account_no', 'swift', 'iban'],
                'with' => ['payor', 'payee', 'status', 'currency'],
                'progress' => ['payment_no', 'payor_id', 'payee_id', 'status_id', 'payment_date', 'beneficiary_name', 'account_no'],
                'title' => fn ($r) => $r->payment_no ?? ('#'.$r->id),
                'details' => [
                    [__('resources/payment/strings.form.payor'), fn ($r) => $r->payor?->localized_name],
                    [__('resources/payment/strings.form.payee'), fn ($r) => $r->payee?->localized_name],
                    [__('resources/payment/strings.form.status'), fn ($r) => $r->status?->localized_name],
                    [__('resources/payment/strings.form.beneficiary_name'), fn ($r) => $r->beneficiary_name],
                    [__('resources/payment/strings.form.account_no'), fn ($r) => $r->account_no],
                    [__('resources/payment/strings.form.swift'), fn ($r) => $r->swift],
                    [__('resources/payment/strings.form.iban'), fn ($r) => $r->iban],
                    [__('resources/payment/strings.form.payable_amount'), fn ($r) => SearchLabels::formatMoney($r->payable_amount, $r->currency?->localized_name)],
                ],
            ],

            'shipment' => [
                'model' => Shipment::class,
                'icon' => 'truck',
                'color' => 'red',
                'by_user' => true,
                'url' => fn ($r) => route('filament.dashboard.resources.shipments.edit', ['record' => $r->id]),
                'label' => __('resources/shipment/strings.general.model_label'),
                'search' => ['shipment_no', 'bl_number', 'booking_no', 'container_no', 'contract_no', 'notes'],
                'with' => ['carrier', 'status'],
                'progress' => ['shipment_no', 'bl_number', 'company_id', 'status_id', 'contract_no', 'booking_no'],
                'title' => fn ($r) => $r->shipment_no ?? $r->bl_number ?? ('#'.$r->id),
                'details' => [
                    [__('resources/shipment/strings.form.booking_no'), fn ($r) => $r->booking_no],
                    [__('resources/shipment/strings.form.carrier'), fn ($r) => $r->carrier?->localized_name],
                    [__('resources/shipment/strings.form.status'), fn ($r) => $r->status?->localized_name],
                    [__('resources/shipment/strings.form.contract_no'), fn ($r) => $r->contract_no],
                    [__('resources/shipment/strings.form.etd'), fn ($r) => SearchLabels::d($r->etd)],
                ],
            ],

            'custom' => [
                'model' => Custom::class,
                'icon' => 'clipboard-document-check',
                'color' => 'red',
                'by_user' => true,
                'url' => fn ($r) => route('filament.dashboard.resources.customs.edit', ['record' => $r->id]),
                'label' => __('resources/custom/strings.general.model_label'),
                'search' => ['declaration_no', 'shipment_no', 'contract_no', 'custom_no'],
                'with' => ['clearanceStatus', 'shipment'],
                'progress' => ['declaration_no', 'custom_no', 'contract_no', 'clearance_status_id', 'shipment_id'],
                'title' => fn ($r) => $r->declaration_no ?? $r->custom_no ?? ('#'.$r->id),
                'details' => [
                    [__('resources/custom/strings.form.contract_no'), fn ($r) => $r->contract_no],
                    [__('resources/custom/strings.form.shipment'), fn ($r) => $this->can(Shipment::class) ? $r->shipment?->shipment_no : null],
                    [__('resources/custom/strings.form.clearance_status'), fn ($r) => $r->clearanceStatus?->localized_name],
                    [__('resources/custom/strings.form.custom_no'), fn ($r) => $r->custom_no],
                ],
            ],

        ];
    }

    private function master(): array
    {
        return [
            'company' => $this->masterEntry('company', Company::class, 'building-office-2', 'companies', ['name', 'english_name'], [], ['description' => fn ($r) => $r->description]),
            'bank' => $this->masterEntry('bank', Bank::class, 'building-library', 'banks', ['name', 'english_name'], [], ['description' => fn ($r) => $r->description]),
            'currency' => $this->masterEntry('currency', Currency::class, 'currency-dollar', 'currencies', ['name', 'english_name'], [], ['description' => fn ($r) => $r->description]),
            'product' => $this->masterEntry('product', Product::class, 'cube', 'products', ['name', 'english_name', 'code'], ['category'], [
                'code' => fn ($r) => $r->code,
                'category' => fn ($r) => $r->category?->localized_name,
            ]),
            'category' => $this->masterEntry('category', Category::class, 'tag', 'categories', ['name', 'english_name'], ['parent'], ['parent' => fn ($r) => $r->parent?->localized_name]),
            'status' => $this->masterEntry('status', Status::class, 'check-badge', 'statuses', ['name', 'english_name', 'english_type'], [], ['english_type' => fn ($r) => $r->english_type]),
        ];
    }

    private function masterEntry(string $key, string $model, string $icon, string $slug, array $search, array $with, array $extra): array
    {
        $fields = ['english_name' => fn ($r) => $r->english_name, 'name' => fn ($r) => $r->name, ...$extra];

        return [
            'model' => $model,
            'icon' => $icon,
            'color' => 'slate',
            'by_user' => false,
            'url' => fn ($r) => route("filament.dashboard.resources.{$slug}.index", ['search' => $r->english_name ?? $r->name]),
            'label' => __("resources/{$key}/strings.general.model_label"),
            'search' => $search,
            'with' => $with,
            'progress' => [],
            'title' => fn ($r) => $r->localized_name ?? ('#'.$r->id),
            'details' => array_map(fn ($field, $get) => [__("resources/{$key}/strings.form.{$field}"), $get], array_keys($fields), $fields),
        ];
    }
}
