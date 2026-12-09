<?php

namespace App\Services\Search;

use App\Models\RegisteredOrder;
use App\Models\User;
use App\Services\Search\Chain\ChainBuilder;
use App\Services\Search\Chain\ChainContext;
use App\Services\Search\Chain\LinkWalker;
use App\Services\Search\History\HistoryFeed;
use App\Services\Search\Spotlight\HitFinder;
use App\Services\Search\Spotlight\ResultGrouper;
use App\Services\Search\Support\SearchLabels;
use App\Services\Search\Support\SearchRegistry;

class SearchService
{
    private SearchRegistry $registry;

    private HistoryFeed $feed;

    private HitFinder $finder;

    private ResultGrouper $grouper;

    private ChainBuilder $builder;

    private SearchAuditor $auditor;

    public function __construct()
    {
        $this->registry = new SearchRegistry;
        $walker = new LinkWalker;

        $this->feed = new HistoryFeed;
        $this->finder = new HitFinder($this->registry);
        $this->grouper = new ResultGrouper($this->registry, $walker);
        $this->builder = new ChainBuilder($this->registry, new ChainContext($this->registry, $walker));
        $this->auditor = new SearchAuditor($this->registry);
    }

    public function emptyResponse(): array
    {
        return $this->payload([], [], [], [], null);
    }

    public function search(string $term, ?string $only = null): array
    {
        $only = isset(SearchLinkService::TYPES[$only]) ? $only : null;
        $cut = [];
        $hits = $this->finder->findHits(SearchLabels::normalizeTerm($term), $cut, $only);
        $byUser = $hits || $only ? null : $this->userMatch($term);

        if ($byUser) {
            $hits = $this->finder->userHits($byUser->id);
        }

        $results = $this->grouper->withLookups($this->grouper->groupHits($hits));

        return $this->payload(
            $results,
            $cut,
            $this->grouper->truncatedGroups($results, $cut),
            array_unique(array_column($hits, 'key')),
            $byUser,
        );
    }

    /**
     * @return array{rows: array<int, array{at: ?string, who: string, text: string}>}
     */
    public function history(string $type, int $id): array
    {
        $model = $this->registry->all()[$type]['model'] ?? null;
        $record = in_array($type, SearchRegistry::PIPELINE, true) && $this->registry->can($model) ? $model::find($id) : null;

        return ['rows' => $record ? $this->feed->rows($record, $type) : []];
    }

    public function chain(string $type, int $id): array
    {
        $registry = $this->registry->all();
        $config = $registry[$type] ?? null;
        $anchor = $config && $this->registry->can($config['model']) ? $config['model']::find($id) : null;

        if (! $anchor) {
            return ['anchor' => null, 'chain' => []];
        }

        $details = $this->builder->details($config, $anchor);
        $meta = $this->registry->meta();

        $result = isset($meta[$type])
            ? ['register_url' => $this->registry->registerUrl($type, $id)] + $this->builder->pipeline($type, $anchor, $registry, $meta)
            : ['register_url' => null, 'reference' => null, 'chain' => [], 'breadcrumb' => []];

        $hasOrder = ($result['reference']['type'] ?? null) === 'registeredOrder';

        if ($hasOrder) {
            $result['register_url'] = null;
        }

        $linkTypes = $hasOrder && userCan(RegisteredOrder::class, 'edit') ? SearchLinkService::viewableTypes() : [];

        return [
            'anchor' => ['type' => $type, 'id' => $id, 'details' => $details],
            'can_link' => $linkTypes !== [],
            'link_types' => $linkTypes,
            'link_statuses' => $linkTypes ? SearchLinkService::linkStatuses() : [],
            'link_status_labels' => $linkTypes ? SearchLinkService::statusLabels() : [],
        ] + $result;
    }

    public function audit(string $check): ?array
    {
        return userCan(RegisteredOrder::class, 'edit') && $this->registry->can(RegisteredOrder::class)
            ? $this->auditor->run($check)
            : null;
    }

    private function userMatch(string $term): ?User
    {
        return $this->registry->can(User::class)
            ? User::select(['id', 'name'])->where('name', 'like', '%'.addcslashes($term, '%_\\').'%')->first()
            : null;
    }

    private function payload(array $results, array $cut, array $groups, array $keys, ?User $byUser): array
    {
        return [
            'results' => $results,
            'truncated' => (bool) $cut,
            'groups_truncated' => $groups,
            'breadcrumb' => $this->grouper->buildBreadcrumb($keys),
            'by_user' => $byUser ? ['id' => $byUser->id, 'name' => $byUser->name] : null,
        ];
    }
}
