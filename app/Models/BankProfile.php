<?php

namespace App\Models;

use App\Models\Traits\BankProfile\HasComputedAttributes;
use App\Models\Traits\BankProfile\HasSearchableRelations;
use App\Models\Traits\BankProfile\Relationships as ExclusiveRelationships;
use App\Models\Traits\General\GroupsItems;
use App\Models\Traits\General\HasCustomAttributes;
use App\Models\Traits\General\HasProductCategoryFormatting;
use App\Models\Traits\General\HasReliableCodeGeneration;
use App\Models\Traits\General\LogsAudit;
use App\Models\Traits\General\Relationships;
use App\Models\Traits\General\SearchTargetable;
use App\Models\Traits\General\TracksStatusHistory;
use App\Models\Traits\General\UserStamps;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class BankProfile extends Model
{
    use ExclusiveRelationships,
        GroupsItems,
        HasComputedAttributes,
        HasCustomAttributes,
        HasFactory,
        HasProductCategoryFormatting,
        HasReliableCodeGeneration,
        HasSearchableRelations,
        LogsAudit,
        Relationships,
        searchTargetable,
        SoftDeletes,
        TracksStatusHistory,
        UserStamps;

    public const TYPE_BANK_PROFILE = 'Bank Profile Status';

    public const SCANNABLE_TABLE = 'bank_profiles';

    public const SCANNABLE_IDENTIFIER = 'bp_number';

    public static function auditColumns(): array
    {
        return [
            'bank_id', 'supply_source', 'company_id', 'requested_amount', 'requested_currency_id', 'purchased_equivalent',
            'purchased_currency_id', 'commission_rate', 'exchange_rate', 'documents_amount', 'creation_date', 'allocation_date',
            'purchase_date', 'delivery_date', 'payment_due_date', 'commitment_payment_date',
        ];
    }

    protected $fillable = [
        'bp_number',
        'status_id',
        'registered_order_id',
        'company_id',
        'bank_id',
        'targetable_type',
        'targetable_id',
        'order_number',
        'supply_source',
        'requested_amount',
        'requested_currency_id',
        'purchased_equivalent',
        'purchased_currency_id',
        'commission_rate',
        'commission_amount_purchased',
        'exchange_rate',
        'final_rate',
        'conversion_rate',
        'documents_amount',
        'creation_date',
        'allocation_date',
        'purchase_date',
        'delivery_date',
        'payment_due_date',
        'commitment_payment_date',
        'notes',
        'user_id',
        'updated_by_id',
    ];

    protected $appends = [
        'commission_input_mode',
        'commission_equivalent',
        'final_equivalent',
        'final_rate_display',
        'remaining_commitment',
        'total_rial_remittance',
        'total_requested_remittance',
        'total_purchased_remittance',
        'waiting_duration',
    ];

    protected $casts = [
        'creation_date' => 'date',
        'allocation_date' => 'date',
        'purchase_date' => 'date',
        'delivery_date' => 'date',
        'payment_due_date' => 'date',
        'commitment_payment_date' => 'date',
        'requested_amount' => 'decimal:5',
        'purchased_equivalent' => 'decimal:5',
        'commission_rate' => 'decimal:5',
        'commission_amount_purchased' => 'decimal:5',
        'exchange_rate' => 'decimal:5',
        'final_rate' => 'decimal:5',
        'conversion_rate' => 'decimal:5',
        'documents_amount' => 'decimal:5',
    ];

    public const TARGET_LINE_PATHS = [
        Product::class => 'product_id',
        Category::class => 'product.category_id',
    ];

    public function summaryItems(): Collection
    {
        $this->loadMissing('registeredOrder.items.product');
        $items = $this->registeredOrder?->items ?? collect();
        $path = self::TARGET_LINE_PATHS[$this->targetable_type] ?? null;

        if (! $path) {
            return $items;
        }

        return $this->targetable_id
            ? $items->filter(fn ($line): bool => (int) data_get($line, $path) === (int) $this->targetable_id)->values()
            : collect();
    }

    protected function itemLineAmount($line): float
    {
        return $this->sourceLineAmount($line);
    }
}
