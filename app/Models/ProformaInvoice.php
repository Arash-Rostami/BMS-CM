<?php

namespace App\Models;

use App\Models\Traits\General\GroupsItems;
use App\Models\Traits\General\HasCustomAttributes;
use App\Models\Traits\General\HasReliableCodeGeneration;
use App\Models\Traits\General\LogsAudit;
use App\Models\Traits\General\Relationships;
use App\Models\Traits\General\UserStamps;
use App\Models\Traits\ProformaInvoice\HasFormattedName;
use App\Models\Traits\ProformaInvoice\HasSearchableRelations;
use App\Models\Traits\ProformaInvoice\Relationships as ExclusiveRelationships;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProformaInvoice extends Model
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
        UserStamps;

    public const SCANNABLE_TABLE = 'proforma_invoices';

    public const SCANNABLE_IDENTIFIER = 'invoice_no';

    public static function auditColumns(): array
    {
        return [
            'invoice_date', 'contract_no', 'seller_id', 'buyer_id', 'validity_date', 'delivery_terms', 'main_currency_id',
            'secondary_currency_id', 'discount', 'freight_charges', 'other_charges', 'total_amount', 'transport_mode',
            'origin_country', 'destination_country', 'port_of_loading', 'port_of_discharge',
        ];
    }

    protected $fillable = [
        'invoice_no',
        'invoice_date',
        'contract_no',
        'buyer_comm_card_num',
        'seller_id',
        'buyer_id',
        'validity_date',
        'beneficiary_country',
        'origin_country',
        'destination_country',
        'transport_mode',
        'port_of_discharge',
        'port_of_loading',
        'delivery_terms',
        'main_currency_id',
        'secondary_currency_id',
        'discount',
        'freight_charges',
        'other_charges',
        'total_amount',
        'notes',
        'user_id',
        'updated_by_id',
    ];

    protected $casts = [
        'invoice_date' => 'date',
        'validity_date' => 'date',
        'discount' => 'decimal:5',
        'freight_charges' => 'decimal:5',
        'other_charges' => 'decimal:5',
        'total_amount' => 'decimal:5',
    ];

    protected function itemLineAmount($line): float
    {
        return (float) $line->total_amount;
    }
}
