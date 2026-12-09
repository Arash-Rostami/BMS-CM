<?php

namespace App\Services\Search\History;

use App\Services\AuditChanges;
use App\Services\Search\Support\SearchLabels;
use Illuminate\Database\Eloquent\Model;

class HistoryFeed
{
    private const HISTORY_LIMIT = 10;

    public function rows(Model $record, string $type): array
    {
        $audit = method_exists($record, 'activities') && (auth()->user()?->can('activity.view') ?? false);
        $feed = array_merge(
            method_exists($record, 'statusHistories') ? $this->statusRows($record, $type) : [],
            $audit ? $this->auditRows($record) : []
        );

        usort($feed, fn ($a, $b) => [$b['ts'], $b['id']] <=> [$a['ts'], $a['id']]);

        return array_map(fn ($row) => array_diff_key($row, ['ts' => 0, 'id' => 0]), array_slice($feed, 0, self::HISTORY_LIMIT));
    }

    private function auditRows(Model $record): array
    {
        $audit = app(AuditChanges::class);

        return $record->activities()->inLog(AuditChanges::LOG_NAME)
            ->select(['id', 'subject_type', 'event', 'causer_type', 'causer_id', 'properties', 'created_at'])
            ->with(['causer' => fn ($relation) => $relation->withTrashed()])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::HISTORY_LIMIT)->get()
            ->map(fn ($a) => [
                'at' => SearchLabels::d($a->created_at, true),
                'who' => $a->causer?->name ?? __('resources/general/strings.audit.system'),
                'text' => trim(__('resources/general/strings.audit.events.'.$a->event).': '.$audit->summary($a), ': '),
                'ts' => $a->created_at?->getTimestamp() ?? 0,
                'id' => $a->id,
            ])->all();
    }

    private function statusRows(Model $record, string $type): array
    {
        return $record->statusHistories()
            ->select(['id', 'field', 'from_status_id', 'to_status_id', 'user_id', 'reason', 'created_at'])
            ->with(['status', 'fromStatus', 'user:id,name'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::HISTORY_LIMIT)->get()
            ->map(fn ($h) => [
                'at' => SearchLabels::d($h->created_at, true),
                'who' => $h->user?->name ?? __('resources/general/strings.audit.system'),
                'text' => SearchLabels::fieldLabel($type, (string) $h->field).': '.($h->fromStatus?->localized_name ?? '-').' → '.($h->status?->localized_name ?? '-').($h->reason ? " ({$h->reason})" : ''),
                'ts' => $h->created_at?->getTimestamp() ?? 0,
                'id' => $h->id,
            ])->all();
    }
}
