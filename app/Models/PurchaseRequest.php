<?php

namespace App\Models;

use App\Models\Traits\General\GroupsItems;
use App\Models\Traits\General\HasCustomAttributes;
use App\Models\Traits\General\HasReliableCodeGeneration;
use App\Models\Traits\General\LogsAudit;
use App\Models\Traits\General\Relationships;
use App\Models\Traits\General\TracksStatusHistory;
use App\Models\Traits\General\UserStamps;
use App\Models\Traits\PurchaseRequest\HasFormattedName;
use App\Models\Traits\PurchaseRequest\HasSearchableRelations;
use App\Models\Traits\PurchaseRequest\Relationships as ExclusiveRelationships;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PurchaseRequest extends Model
{
    use ExclusiveRelationships,
        GroupsItems,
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

    public const SCANNABLE_TABLE = 'purchase_requests';

    public const SCANNABLE_IDENTIFIER = 'pr_number';

    public const TYPE_PURCHASE_REQUEST = 'Purchase Request Status';

    public static function auditColumns(): array
    {
        return ['requester_id', 'department_id', 'cost_center_id', 'required_by_date', 'total_estimated_cost', 'urgency_level', 'approver_id', 'approval_date'];
    }

    protected $fillable = [
        'pr_number',
        'requester_id',
        'department_id',
        'cost_center_id',
        'required_by_date',
        'total_estimated_cost',
        'urgency_level',
        'status_id',
        'approver_id',
        'approval_date',
        'rejection_reason',
        'notes',
        'user_id',
        'updated_by_id',
    ];

    protected $casts = [
        'required_by_date' => 'date',
        'approval_date' => 'datetime',
        'total_estimated_cost' => 'decimal:5',
    ];

    protected function itemLineAmount($line): float
    {
        return (float) $line->quantity * (float) $line->estimated_cost;
    }
}
