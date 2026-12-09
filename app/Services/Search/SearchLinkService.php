<?php

namespace App\Services\Search;

use App\Models\ProformaInvoice;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\RegisteredOrder;
use App\Models\Status;
use App\Services\AuditChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class SearchLinkService
{
    public const ACTIONS = ['attach', 'detach'];

    public const TYPES = [
        'purchaseRequest' => ['model' => PurchaseRequest::class, 'relation' => 'purchaseRequests', 'column' => 'purchase_requests'],
        'proformaInvoice' => ['model' => ProformaInvoice::class, 'relation' => 'proformaInvoices', 'column' => 'proforma_invoices'],
        'purchaseOrder' => ['model' => PurchaseOrder::class, 'relation' => 'purchaseOrders', 'column' => 'purchase_orders'],
    ];

    /**
     * @return array<int, string>
     */
    public static function viewableTypes(): array
    {
        return array_keys(array_filter(self::TYPES, fn (array $cfg): bool => userCan($cfg['model'])));
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function linkStatuses(): array
    {
        return array_map(fn (array $cfg): array => RegisteredOrder::LINKABLE_STATUSES[$cfg['relation']] ?? [], self::TYPES);
    }

    /**
     * @return array<string, string>
     */
    public static function statusLabels(): array
    {
        return Status::whereIn('type', [PurchaseRequest::TYPE_PURCHASE_REQUEST, PurchaseOrder::TYPE_PURCHASE_ORDER])
            ->whereIn('english_name', array_unique(array_merge(...array_values(RegisteredOrder::LINKABLE_STATUSES))))
            ->get()->unique('english_name')
            ->mapWithKeys(fn (Status $status): array => [$status->english_name => $status->localized_name])->all();
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function link(string $action, int $roId, string $type, int $id): array
    {
        $cfg = self::TYPES[$type] ?? null;

        if (! $cfg || ! in_array($action, self::ACTIONS, true) || $roId <= 0 || $id <= 0) {
            return $this->reply(422, 'search_link_error_invalid');
        }

        if (! $this->canLink($cfg)) {
            return $this->reply(403, 'search_link_forbidden');
        }

        return DB::transaction(fn (): array => $this->locked($action === 'attach', $roId, $id, $cfg));
    }

    private function canLink(array $cfg): bool
    {
        return userCan(RegisteredOrder::class) && userCan(RegisteredOrder::class, 'edit') && userCan($cfg['model']);
    }

    private function locked(bool $attach, int $roId, int $id, array $cfg): array
    {
        $order = RegisteredOrder::whereKey($roId)->lockForUpdate()->first();
        $record = $cfg['model']::whereKey($id)->lockForUpdate()->first();

        if (! $order || ! $record) {
            return $this->reply(404, 'search_link_error_missing');
        }

        if ($attach && ! $order->{$cfg['relation']}()->whereKey($id)->exists() && ! $this->eligible($cfg, $id)) {
            return $this->reply(422, 'search_link_error_ineligible');
        }

        return ['status' => 200, 'body' => ['ok' => true, 'changed' => $this->apply($attach, $order, $record, $cfg)]];
    }

    private function eligible(array $cfg, int $id): bool
    {
        $statuses = RegisteredOrder::LINKABLE_STATUSES[$cfg['relation']] ?? null;

        return $statuses === null
            || $cfg['model']::whereKey($id)->whereHas('status', fn ($q) => $q->whereIn('english_name', $statuses))->exists();
    }

    private function apply(bool $attach, RegisteredOrder $order, Model $record, array $cfg): bool
    {
        $relation = $order->{$cfg['relation']}();

        $changed = $attach
            ? $relation->syncWithoutDetaching([$record->id])['attached'] !== []
            : $relation->detach($record->id) > 0;

        if ($changed) {
            $this->audit($order, $record, $cfg['column'], $attach);
            $order->save();
        }

        return $changed;
    }

    private function audit(RegisteredOrder $order, Model $record, string $column, bool $attach): void
    {
        $label = (string) ($record->{$record::SCANNABLE_IDENTIFIER} ?: $record->contract_no ?: '#'.$record->id);

        activity(AuditChanges::LOG_NAME)
            ->performedOn($order)
            ->event('updated')
            ->withProperties([
                'attributes' => [$column => $attach ? $label : null],
                'old' => [$column => $attach ? null : $label],
            ])
            ->log('updated');
    }

    private function reply(int $status, string $key): array
    {
        return ['status' => $status, 'body' => ['message' => __('dashboard/strings.'.$key)]];
    }
}
