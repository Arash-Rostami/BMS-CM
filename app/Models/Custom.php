<?php

namespace App\Models;

use App\Models\Traits\Custom\HasComputedAttributes;
use App\Models\Traits\Custom\HasFormattedName;
use App\Models\Traits\Custom\HasSearchableRelations;
use App\Models\Traits\Custom\Relationships as ExclusiveRelationships;
use App\Models\Traits\General\GroupsItems;
use App\Models\Traits\General\HasCustomAttributes;
use App\Models\Traits\General\HasReliableCodeGeneration;
use App\Models\Traits\General\LogsAudit;
use App\Models\Traits\General\Relationships;
use App\Models\Traits\General\TracksStatusHistory;
use App\Models\Traits\General\UserStamps;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class Custom extends Model
{
    use ExclusiveRelationships,
        GroupsItems,
        HasComputedAttributes,
        HasCustomAttributes,
        HasFactory,
        HasFormattedName,
        HasReliableCodeGeneration,
        HasSearchableRelations,
        LogsAudit,
        Relationships,
        SoftDeletes,
        TracksStatusHistory,
        UserStamps;

    const SCANNABLE_TABLE = 'customs';

    public const SCANNABLE_IDENTIFIER = 'custom_no';

    public const TYPE_CLEARANCE_STATUS = 'Clearance Status';

    public const TYPE_BANK_GUARANTEE_STATUS = 'Guarantee Status';

    public const TYPE_COMMITMENT_STATUS = 'Commitment Fulfillment Status';

    protected $table = 'customs';

    protected $appends = [
        'clearance_aging_days',
    ];

    public static function auditColumns(): array
    {
        return ['custom_no', 'declaration_no', 'clearance_type', 'commitment_balance', 'clearance_date', 'doc_submission_date', 'ten_percent_exit_date', 'rial_return_date'];
    }

    protected $fillable = [
        'custom_no',
        'shipment_id',
        'registered_order_id',
        'shipment_no',
        'contract_no',
        'declaration_no',
        'clearance_type',
        'commitment_balance',
        'clearance_date',
        'doc_submission_date',
        'ten_percent_exit_date',
        'rial_return_date',
        'clearance_status_id',
        'bank_guarantee_status_id',
        'commitment_status_id',
        'notes',
        'user_id',
        'updated_by_id',
    ];

    protected $casts = [
        'commitment_balance' => 'decimal:5',
        'clearance_date' => 'date',
        'doc_submission_date' => 'date',
        'ten_percent_exit_date' => 'date',
        'rial_return_date' => 'date',
    ];

    public static function statusHistoryColumns(): array
    {
        return ['clearance_status_id', 'bank_guarantee_status_id', 'commitment_status_id'];
    }

    public function summaryItems(): Collection
    {
        $this->loadMissing('shipment.items.product');

        return $this->shipment?->items ?? collect();
    }

    protected function itemLineAmount($line): float
    {
        return (float) $line->total_amount;
    }
}
