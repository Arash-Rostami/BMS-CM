<?php

namespace App\Models;

use App\Contracts\HasDocumentChecklist;
use App\Models\Traits\General\GroupsItems;
use App\Models\Traits\General\HasCustomAttributes;
use App\Models\Traits\General\HasReliableCodeGeneration;
use App\Models\Traits\General\LogsAudit;
use App\Models\Traits\General\Relationships;
use App\Models\Traits\General\TracksStatusHistory;
use App\Models\Traits\General\UserStamps;
use App\Models\Traits\Shipment\HasFormattedName;
use App\Models\Traits\Shipment\HasPartSelection;
use App\Models\Traits\Shipment\HasSearchableRelations;
use App\Models\Traits\Shipment\Relationships as ExclusiveRelationships;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Shipment extends Model implements HasDocumentChecklist
{
    use ExclusiveRelationships,
        GroupsItems,
        HasCustomAttributes,
        HasFactory,
        HasFormattedName,
        HasPartSelection,
        HasReliableCodeGeneration,
        HasSearchableRelations,
        LogsAudit,
        Relationships,
        SoftDeletes,
        TracksStatusHistory,
        UserStamps;

    public const SCANNABLE_TABLE = 'shipments';

    public const SCANNABLE_IDENTIFIER = 'shipment_no';

    public const TYPE_SHIPMENT_STATUS = 'Shipment Status';

    public const TYPE_CONTAINER_STATUS = 'Container Status';

    public const TYPE_OPERATION_STATUS = 'Operation Status';

    public const TYPE_TRACKING_STATUS = 'Tracking Status';

    public const TYPE_DOC_STATUS = 'Documentation Status';

    public function reservedCustomAttributeKeys(): array
    {
        return ['commercial_invoice'];
    }

    public static function auditColumns(): array
    {
        return [
            'contract_no', 'company_id', 'remittance_amount', 'shipped_quantity', 'customs_quantity', 'bl_number',
            'booking_no', 'container_no', 'warehouse_date', 'exit_date', 'etd', 'eta',
            'total_net_weight', 'total_gross_weight', 'grand_total',
        ];
    }

    protected $fillable = [
        'registered_order_id',
        'shipment_no',
        'company_id',
        'part',
        'contract_no',
        'warehouse_date',
        'exit_date',
        'remittance_amount',
        'customs_quantity',
        'shipped_quantity',
        'total_net_weight',
        'total_gross_weight',
        'grand_total',
        'bl_number',
        'booking_no',
        'eta',
        'etd',
        'container_no',
        'container_type',
        'container_status_id',
        'operation_status_id',
        'shipment_status_id',
        'status_id',
        'doc_status_id',
        'docs',
        'notes',
        'user_id',
        'updated_by_id',
    ];

    protected $casts = [
        'warehouse_date' => 'date',
        'exit_date' => 'date',
        'eta' => 'date',
        'etd' => 'date',
        'remittance_amount' => 'decimal:5',
        'customs_quantity' => 'decimal:5',
        'shipped_quantity' => 'decimal:5',
        'total_net_weight' => 'decimal:5',
        'total_gross_weight' => 'decimal:5',
        'grand_total' => 'decimal:5',
        'docs' => 'array',
    ];

    protected function itemLineAmount($line): float
    {
        return (float) $line->total_amount;
    }

    public static function statusHistoryColumns(): array
    {
        return ['status_id', 'container_status_id', 'operation_status_id', 'shipment_status_id', 'doc_status_id'];
    }

    public function documentChecklist(): array
    {
        $docs = $this->docs ?? [];

        return array_is_list($docs) ? $docs : ($docs['items'] ?? []);
    }

    public function documentChecklistOptions(): string
    {
        return 'resources/shipment/strings.form.docs_options';
    }

    public function isDocumentTrackingEnabled(): bool
    {
        $track = collect($this->documentChecklist())->firstWhere('name', 'track');

        return $track === null ? true : (bool) ($track['received'] ?? false);
    }

    public function setDocumentChecklist(array $rows): void
    {
        $this->docs = array_values($rows);
        $this->saveQuietly();
    }
}
