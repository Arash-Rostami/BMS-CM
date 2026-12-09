<?php

namespace App\Models;

use App\Models\Traits\General\GroupsItems;
use App\Models\Traits\General\HasCustomAttributes;
use App\Models\Traits\General\HasReliableCodeGeneration;
use App\Models\Traits\General\LogsAudit;
use App\Models\Traits\General\Relationships;
use App\Models\Traits\General\TracksStatusHistory;
use App\Models\Traits\General\UserStamps;
use App\Models\Traits\Payment\HasComputedAttributes;
use App\Models\Traits\Payment\HasSearchableRelations;
use App\Models\Traits\Payment\HasTargetableDisplay;
use App\Models\Traits\Payment\Relationships as ExclusiveRelationship;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class Payment extends Model
{
    use ExclusiveRelationship,
        GroupsItems,
        HasComputedAttributes,
        HasCustomAttributes,
        HasFactory,
        HasReliableCodeGeneration,
        HasSearchableRelations,
        HasTargetableDisplay,
        LogsAudit,
        Relationships,
        SoftDeletes,
        TracksStatusHistory,
        UserStamps;

    const SCANNABLE_TABLE = 'payments';

    public const SCANNABLE_IDENTIFIER = 'payment_no';

    public const TYPE_PAYMENT = 'Payment Status';

    public static function auditColumns(): array
    {
        return [
            'payment_date', 'payment_deadline', 'payor_id', 'payee_id', 'currency_id', 'payable_amount', 'total_amount',
            'exchange_rate', 'bank_charges', 'bank_id', 'account_no', 'iban',
        ];
    }

    protected $fillable = [
        'payment_no',
        'payment_date',
        'payment_deadline',
        'status_id',
        'payor_id',
        'payee_id',
        'currency_id',
        'targetable_type',
        'targetable_id',
        'payable_amount',
        'total_amount',
        'exchange_rate',
        'bank_charges',
        'beneficiary_name',
        'beneficiary_address',
        'bank_id',
        'bank_address',
        'account_no',
        'swift',
        'iban',
        'notes',
        'user_id',
        'updated_by_id',
    ];

    protected $appends = [
        'calculated_total',
        'total_ratio',
    ];

    public function getAppends(): array
    {
        return array_merge(parent::getAppends(), ['calculated_total', 'total_ratio']);
    }

    protected $casts = [
        'payment_date' => 'date',
        'payment_deadline' => 'date',
        'payable_amount' => 'decimal:5',
        'total_amount' => 'decimal:5',
        'exchange_rate' => 'decimal:5',
        'bank_charges' => 'decimal:5',
    ];

    public function summaryItems(): Collection
    {
        $this->loadMissing('targetable');
        $target = $this->targetable;

        return match (true) {
            $target instanceof RegisteredOrder, $target instanceof PurchaseOrder => $target->loadMissing('items.product')->items,
            $target instanceof BankProfile => $target->summaryItems(),
            default => collect(),
        };
    }

    protected function itemLineAmount($line): float
    {
        return $this->sourceLineAmount($line);
    }
}
