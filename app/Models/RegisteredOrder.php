<?php

namespace App\Models;

use App\Models\Traits\General\GroupsItems;
use App\Models\Traits\General\HasCustomAttributes;
use App\Models\Traits\General\HasReliableCodeGeneration;
use App\Models\Traits\General\LogsAudit;
use App\Models\Traits\General\Relationships;
use App\Models\Traits\General\TracksStatusHistory;
use App\Models\Traits\General\UserStamps;
use App\Models\Traits\RegisteredOrder\HasComputedAttributes;
use App\Models\Traits\RegisteredOrder\HasFormattedName;
use App\Models\Traits\RegisteredOrder\HasSearchableRelations;
use App\Models\Traits\RegisteredOrder\Relationships as ExclusiveRelationships;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class RegisteredOrder extends Model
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

    public const SCANNABLE_TABLE = 'registered_orders';

    public const SCANNABLE_IDENTIFIER = 'ro_number';

    public const TYPE_REGISTERED_ORDER = 'Registered Order Status';

    public const LINKABLE_STATUSES = [
        'purchaseRequests' => ['Authorized', 'Conditional'],
        'purchaseOrders' => ['Approved'],
    ];

    protected $appends = ['total_amount', 'total_quantity'];

    public static function auditColumns(): array
    {
        return ['contract_no', 'official_registration_no', 'seller_id', 'buyer_id', 'order_date', 'validity_date', 'expected_delivery_date', 'incoterms', 'currency_id'];
    }

    protected $fillable = [
        'ro_number',
        'contract_no',
        'official_registration_no',
        'seller_id',
        'buyer_id',
        'status_id',
        'order_date',
        'validity_date',
        'expected_delivery_date',
        'incoterms',
        'currency_id',
        'currency_type',
        'insurance_number',
        'insurance_provider',
        'insurance_date',
        'notes',
        'user_id',
        'updated_by_id',
    ];

    protected $casts = [
        'order_date' => 'date',
        'validity_date' => 'date',
        'expected_delivery_date' => 'date',
        'insurance_date' => 'date',
    ];

    protected function itemLineAmount($line): float
    {
        return (float) $line->line_total;
    }
}
