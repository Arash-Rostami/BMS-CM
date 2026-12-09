<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\BankProfileResource;
use App\Filament\Resources\General\TableComponents;
use App\Filament\Resources\PaymentResource;
use App\Filament\Resources\ShipmentResource;
use App\Models\Payment;
use App\Models\Product;
use App\Models\PurchaseRequest;
use App\Models\RegisteredOrder;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

class TableComponentsTest extends TestCase
{
    public static function contractStateProvider(): array
    {
        return [
            'single contract' => ['CT-2601', 'CT-2601'],
            'multiple contracts join with a dot separator' => [['CT-2601', 'CT-2602'], 'CT-2601 · CT-2602'],
            'duplicate contracts collapse' => [['CT-2601', ' CT-2601 '], 'CT-2601'],
        ];
    }

    #[DataProvider('contractStateProvider')]
    public function test_ro_contract_column_formats_linked_contracts(mixed $state, string $expected): void
    {
        app()->setLocale('en');

        $this->assertSame($expected, (string) TableComponents::showRoContract('registeredOrder')->formatState($state));
    }

    public function test_ro_contract_column_uses_the_empty_placeholder_when_no_contract_exists(): void
    {
        app()->setLocale('en');

        $column = TableComponents::showRoContract('registeredOrder');

        $this->assertSame('No linked contract', $column->getPlaceholder());
        $this->assertNull($column->formatState(null));
        $this->assertNull($column->formatState([]));
        $this->assertNull($column->formatState(['']));
        $this->assertNull($column->formatState([null]));
    }

    public function test_item_summary_column_is_toggleable_visible_by_default_and_individually_searchable_only(): void
    {
        $column = TableComponents::showItemSummary();

        $this->assertTrue($column->isToggleable());
        $this->assertFalse($column->isToggledHiddenByDefault());
        $this->assertTrue($column->isIndividuallySearchable());
        $this->assertFalse($column->isGloballySearchable());
        $this->assertSame('item_summary', $column->getName());
        $this->assertFalse($column->shouldSplitIndividualSearchTerms());
    }

    public function test_every_text_column_gets_the_translated_empty_placeholder_unless_it_sets_its_own(): void
    {
        $this->assertSame(__('resources/general/strings.empty_value'), TextColumn::make('any')->getPlaceholder());
        $this->assertSame(__('resources/general/strings.relevant_module.table.not_related_to_contract'), TableComponents::showRoContract('registeredOrder')->getPlaceholder());
    }

    public function test_item_summary_search_closures_resolve_the_typed_text_for_the_shared_and_payment_columns(): void
    {
        $cases = [
            [TableComponents::showItemSummary(), PurchaseRequest::query()],
            [PaymentResource::showItemSummary(), Payment::query()],
        ];

        foreach ($cases as [$column, $base]) {
            $first = true;
            $query = $column->applySearchConstraint($base, 'bolt', $first);

            $this->assertStringContainsString('exists', $query->toSql());
        }
    }

    public static function sharedFilterProvider(): array
    {
        $all = ['getItemProductFilter', 'getRoContractFilter', 'getWithoutRegisteredOrderFilter'];

        return [
            'purchase request' => ['PurchaseRequest', $all],
            'proforma invoice' => ['ProformaInvoice', $all],
            'purchase order' => ['PurchaseOrder', $all],
            'registered order' => ['RegisteredOrder', ['getItemProductFilter', 'getRoContractFilter']],
            'shipment' => ['Shipment', $all],
            'custom' => ['Custom', $all],
            'bank profile' => ['BankProfile', $all],
            'payment' => ['Payment', $all],
        ];
    }

    #[DataProvider('sharedFilterProvider')]
    public function test_shared_item_contract_and_without_ro_filters_run_as_exists_subqueries_and_ignore_blank_selections(string $name, array $methods): void
    {
        $this->useMysql();
        $resource = "App\\Filament\\Resources\\{$name}Resource";
        $unfiltered = $resource::getModel()::query()->toSql();
        $real = [
            'getItemProductFilter' => Product::query()->value('id') ?? 0,
            'getRoContractFilter' => RegisteredOrder::query()->whereNotNull('contract_no')->value('contract_no') ?? 'none',
        ];

        foreach ($methods as $method) {
            $filter = $resource::$method();
            $isSelect = $filter instanceof SelectFilter;
            $data = $isSelect ? ['values' => [$real[$method]]] : ['isActive' => true];
            $query = $resource::getModel()::query();

            $filter->apply($query, $data);
            $query->limit(1)->get();

            $sql = strtolower($query->toSql());
            $this->assertStringContainsString($method === 'getRoContractFilter' && $name === 'RegisteredOrder' ? 'contract_no' : 'exists', $sql, "{$name}::{$method}");
            $this->assertStringNotContainsString('join', explode('exists (', $sql)[0], "{$name}::{$method}");
            if ($isSelect) {
                $this->assertSelectFilterIsLazyAndBlankSafe($filter, $resource, $unfiltered, (int) $real['getItemProductFilter']);
            }
        }
    }

    private function assertSelectFilterIsLazyAndBlankSafe(SelectFilter $filter, string $resource, string $unfiltered, int $productId): void
    {
        $this->assertTrue($filter->isMultiple());
        $this->assertTrue($filter->getSearchable());
        $this->assertFalse($filter->isPreloaded());

        foreach ([[], ['values' => []], ['values' => ['']], ['values' => [null, '']]] as $blank) {
            $query = $resource::getModel()::query();
            $filter->apply($query, $blank);
            $this->assertSame($unfiltered, $query->toSql());
        }

        $search = (new ReflectionProperty($filter, 'getSearchResultsUsing'))->getValue($filter);
        $labels = (new ReflectionProperty($filter, 'getOptionLabelsUsing'))->getValue($filter);
        $this->assertIsArray($search(''));
        $this->assertIsArray($search('5%'));
        $this->assertIsArray($labels($filter->getName() === 'item_product' ? [$productId] : ['x']));
    }

    private function useMysql(): void
    {
        $vals = [];
        foreach (explode("\n", (string) file_get_contents(base_path('.env'))) as $line) {
            if (preg_match('/^\s*(DB_HOST|DB_PORT|DB_DATABASE|DB_USERNAME|DB_PASSWORD)\s*=\s*(.*)$/', $line, $m)) {
                $vals[$m[1]] = trim(preg_replace('/\s+#.*$/', '', trim($m[2])), "\"' \t");
            }
        }
        $map = ['DB_HOST' => 'host', 'DB_PORT' => 'port', 'DB_DATABASE' => 'database', 'DB_USERNAME' => 'username', 'DB_PASSWORD' => 'password'];
        foreach (array_intersect_key($map, $vals) as $envKey => $cfgKey) {
            config(["database.connections.mysql.{$cfgKey}" => $vals[$envKey]]);
        }
        DB::purge('mysql');
        config(['database.default' => 'mysql']);
    }

    public function test_semantic_empty_placeholders_differ_from_the_generic_default_and_reach_their_columns(): void
    {
        $keys = array_keys(trans('resources/general/strings.empty', [], 'en'));

        $this->assertNotEmpty($keys);
        foreach (['en', 'fa', 'fr'] as $locale) {
            $generic = trans('resources/general/strings.empty_value', [], $locale);
            foreach ($keys as $key) {
                $label = trans("resources/general/strings.empty.{$key}", [], $locale);
                $this->assertNotSame("resources/general/strings.empty.{$key}", $label);
                $this->assertNotSame($generic, $label, "{$locale} empty.{$key}");
            }
        }

        app()->setLocale('en');
        $this->assertSame('Not issued yet', ShipmentResource::showBlNumber()->getPlaceholder());
        $this->assertSame('Not linked', BankProfileResource::showRegisteredOrder()->getPlaceholder());
        $this->assertSame('Not assigned', PaymentResource::showPayee()->getPlaceholder());
        $this->assertSame('Not linked', TableComponents::showRegisteredOrders()->getPlaceholder());
    }

    public function test_item_search_escapes_like_wildcards_and_matches_the_whole_phrase_once(): void
    {
        $bindings = TableComponents::matchItems(PurchaseRequest::query(), 'items', '50%_a\\b')->getQuery()->getBindings();

        $this->assertSame(['%50\%\_a\\\\b%'], array_values(array_unique($bindings)));
    }

    public static function itemSummaryPositionProvider(): array
    {
        return [
            'purchase request' => ['PurchaseRequest', ['showSource']],
            'proforma invoice' => ['ProformaInvoice', ['showSource']],
            'purchase order' => ['PurchaseOrder', ['showSource']],
            'registered order' => ['RegisteredOrder', ['showSource']],
            'shipment' => ['Shipment', ['showId', 'showRegisteredOrder']],
            'custom' => ['Custom', ['showShipment']],
            'bank profile' => ['BankProfile', ['showId', 'showRegisteredOrder']],
            'payment' => ['Payment', ['showTargetable']],
        ];
    }

    #[DataProvider('itemSummaryPositionProvider')]
    public function test_item_summary_is_the_second_visible_column_on_every_line_item_table(string $name, array $leading): void
    {
        $class = "App\\Filament\\Resources\\{$name}Resource";
        $source = (string) file_get_contents(app_path("Filament/Resources/{$name}Resource.php"));
        $entries = implode('\s*', array_map(fn (string $method): string => "static::{$method}\(\),", $leading));

        $this->assertMatchesRegularExpression('/->columns\(\[\s*'.$entries.'\s*(?:TableComponents|static)::showItemSummary\(/', $source);

        foreach ($leading as $index => $method) {
            $hidden = (new ReflectionMethod($class, $method))->invoke(null)->isToggledHiddenByDefault();

            $this->assertSame($index < count($leading) - 1, $hidden, "{$name}::{$method} visibility");
        }
    }

    public function test_ro_contract_column_is_wired_on_every_ro_linked_resource_table(): void
    {
        foreach ([
            'PurchaseRequestResource.php',
            'ProformaInvoiceResource.php',
            'PurchaseOrderResource.php',
            'PaymentResource.php',
            'ShipmentResource.php',
            'CustomResource.php',
            'BankProfileResource.php',
        ] as $file) {
            $this->assertStringContainsString(
                'TableComponents::showRoContract',
                (string) file_get_contents(app_path("Filament/Resources/{$file}")),
                "{$file} is missing the RO contract column."
            );
        }
    }
}
