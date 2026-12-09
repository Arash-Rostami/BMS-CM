<?php

namespace Tests\Feature\Services\Search;

use App\Models\Company;
use App\Models\Currency;
use App\Models\Custom;
use App\Models\EntityAttribute;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\ProformaInvoice;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\RegisteredOrder;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\Status;
use App\Models\StatusHistory;
use App\Models\User;
use App\Services\AuditChanges;
use App\Services\Search\SearchAuditor;
use App\Services\Search\SearchLinkService;
use App\Services\Search\SearchService;
use App\Services\Search\Support\SearchLabels;
use App\Services\Search\Support\SearchRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SearchSubsystemTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->useMysql();
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function useMysql(): void
    {
        $env = base_path('.env');
        if (is_file($env)) {
            $vals = [];
            foreach (explode("\n", (string) file_get_contents($env)) as $line) {
                if (preg_match('/^\s*(DB_HOST|DB_PORT|DB_DATABASE|DB_USERNAME|DB_PASSWORD)\s*=\s*(.*)$/', $line, $m)) {
                    $vals[$m[1]] = trim(preg_replace('/\s+#.*$/', '', trim($m[2])), "\"' \t");
                }
            }
            $map = ['DB_HOST' => 'host', 'DB_PORT' => 'port', 'DB_DATABASE' => 'database', 'DB_USERNAME' => 'username', 'DB_PASSWORD' => 'password'];
            foreach ($map as $envKey => $cfgKey) {
                if (isset($vals[$envKey])) {
                    config(['database.connections.mysql.'.$cfgKey => $vals[$envKey]]);
                }
            }
        }
        DB::purge('mysql');
        config(['database.default' => 'mysql']);
    }

    private function actingAsUserWithPermissions(array $permissionNames): User
    {
        $user = User::factory()->create();

        $role = Role::create(['name' => 'test_role_'.uniqid(), 'guard_name' => 'web']);
        foreach ($permissionNames as $permissionName) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permissionName, 'guard_name' => 'web']));
        }
        $user->assignRole($role);
        $this->actingAs($user);

        return $user;
    }

    private function requestStatus(string $name): Status
    {
        return Status::factory()->create([
            'type' => PurchaseRequest::TYPE_PURCHASE_REQUEST,
            'english_type' => PurchaseRequest::TYPE_PURCHASE_REQUEST,
            'english_name' => $name,
        ]);
    }

    public function test_empty_response_marks_every_pipeline_stage_upcoming(): void
    {
        $response = app(SearchService::class)->emptyResponse();

        $this->assertSame([], $response['results']);
        $this->assertNull($response['by_user']);
        $this->assertSame(
            ['purchaseRequest', 'proformaInvoice', 'purchaseOrder', 'registeredOrder', 'bankProfile', 'payment', 'shipment', 'custom'],
            array_keys($response['breadcrumb'])
        );
        $this->assertTrue(collect($response['breadcrumb'])->every(fn ($stage) => $stage['state'] === 'upcoming'));
    }

    public function test_search_finds_a_record_by_its_identifier_for_an_authorized_user(): void
    {
        $this->actingAsUserWithPermissions(['purchase_request.view']);

        $request = PurchaseRequest::factory()->create();
        $term = 'FIND'.strtoupper(uniqid());
        PurchaseRequest::whereKey($request->id)->update(['pr_number' => $term]);

        $response = app(SearchService::class)->search($term);

        $this->assertCount(1, $response['results']);
        $this->assertSame('purchaseRequest', $response['results'][0]['type']);
        $this->assertSame($request->id, $response['results'][0]['id']);
        $this->assertSame('completed', $response['breadcrumb']['purchaseRequest']['state']);
    }

    public function test_search_results_carry_the_localized_status_name(): void
    {
        app()->setLocale('en');
        $this->actingAsUserWithPermissions(['purchase_request.view']);

        $status = Status::factory()->create([
            'type' => PurchaseRequest::TYPE_PURCHASE_REQUEST,
            'english_type' => PurchaseRequest::TYPE_PURCHASE_REQUEST,
            'name' => 'درخواست باز',
            'english_name' => 'Open '.strtoupper(uniqid()),
        ]);

        $request = PurchaseRequest::factory()->create(['status_id' => $status->id]);
        $term = 'FIND'.strtoupper(uniqid());
        PurchaseRequest::whereKey($request->id)->update(['pr_number' => $term]);

        $response = app(SearchService::class)->search($term);

        $this->assertSame($status->english_name, $response['results'][0]['status']);
    }

    public function test_search_hides_models_the_user_cannot_view(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $request = PurchaseRequest::factory()->create();
        $term = 'FIND'.strtoupper(uniqid());
        PurchaseRequest::whereKey($request->id)->update(['pr_number' => $term]);

        $response = app(SearchService::class)->search($term);

        $this->assertSame([], $response['results']);
    }

    public function test_search_escapes_like_wildcards_instead_of_matching_everything(): void
    {
        $this->actingAsUserWithPermissions(['purchase_request.view']);

        $response = app(SearchService::class)->search('%_');

        $this->assertSame([], $response['results']);
        $this->assertTrue(collect($response['breadcrumb'])->every(fn ($stage) => $stage['state'] === 'upcoming'));
    }

    public function test_search_resolves_by_user_when_the_term_matches_a_user_name(): void
    {
        $user = User::factory()->create(['name' => 'Zubair Wick '.uniqid()]);
        $this->actingAs(User::factory()->create());

        $this->assertNull(app(SearchService::class)->search($user->name)['by_user']);

        $this->actingAsUserWithPermissions(['user.view']);
        $response = app(SearchService::class)->search($user->name);

        $this->assertSame(['id' => $user->id, 'name' => $user->name], $response['by_user']);
        $this->assertSame([], $response['results']);
    }

    public function test_chain_returns_an_empty_response_for_an_unknown_type(): void
    {
        $this->actingAsUserWithPermissions(['purchase_request.view']);

        $response = app(SearchService::class)->chain('notAType', 1);

        $this->assertSame(['anchor' => null, 'chain' => []], $response);
    }

    public function test_chain_returns_an_empty_response_when_the_user_cannot_view_the_anchor_type(): void
    {
        $this->actingAsUserWithPermissions(['payment.view']);

        $response = app(SearchService::class)->chain('purchaseRequest', 1);

        $this->assertSame(['anchor' => null, 'chain' => []], $response);
    }

    public function test_chain_returns_an_empty_response_for_a_missing_record(): void
    {
        $this->actingAsUserWithPermissions(['purchase_request.view']);

        $response = app(SearchService::class)->chain('purchaseRequest', 999999999);

        $this->assertSame(['anchor' => null, 'chain' => []], $response);
    }

    public function test_chain_walks_the_pipeline_from_a_registered_order_anchor(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view']);

        $order = RegisteredOrder::factory()->create();

        $response = app(SearchService::class)->chain('registeredOrder', $order->id);

        $this->assertSame(['type', 'id', 'details'], array_keys($response['anchor']));
        $this->assertSame(['registeredOrder', $order->id], [$response['anchor']['type'], $response['anchor']['id']]);
        $this->assertNull($response['register_url']);
        $this->assertCount(8, $response['chain']);

        $entries = collect($response['chain'])->keyBy('key');
        $this->assertTrue($entries['registeredOrder']['attached']);
        $this->assertSame($order->ro_number, $entries['registeredOrder']['records'][0]['identifier']);
        $this->assertFalse($entries['purchaseRequest']['attached']);
        $this->assertSame('completed', $response['breadcrumb']['registeredOrder']['state']);
        $this->assertSame('missing', $response['breadcrumb']['purchaseRequest']['state']);
    }

    public function test_chain_hides_record_data_of_stages_the_user_cannot_view(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view']);

        $order = RegisteredOrder::factory()->create();

        $response = app(SearchService::class)->chain('registeredOrder', $order->id);

        $entries = collect($response['chain'])->keyBy('key');
        $this->assertNotEmpty($entries['registeredOrder']['records']);
        $this->assertSame([], $entries['shipment']['records']);
    }

    private function viewer(array $extra = []): User
    {
        return $this->actingAsUserWithPermissions(array_merge(
            ['purchase_request.view', 'proforma_invoice.view', 'purchase_order.view', 'registered_order.view'],
            $extra
        ));
    }

    private function made(string $model, array $attributes): Model
    {
        $record = $model::factory()->create();
        $model::whereKey($record->id)->update($attributes);

        return $record->refresh();
    }

    private function token(): string
    {
        return (string) random_int(100000, 999999);
    }

    private function stages(array $response): Collection
    {
        return collect($response['chain'])->keyBy('key');
    }

    private function stageRecord(array $response, string $stage, int $id): array
    {
        return collect($this->stages($response)[$stage]['records'])->firstWhere('id', $id);
    }

    public function test_search_ranks_the_exact_match_first_among_prefix_matches(): void
    {
        $this->viewer();
        $t = $this->token();
        $this->made(RegisteredOrder::class, ['ro_number' => "ZRO-{$t}-1"]);
        $exact = $this->made(RegisteredOrder::class, ['ro_number' => "ZRO-{$t}"]);
        $this->made(RegisteredOrder::class, ['ro_number' => "ZRO-{$t}-2"]);

        $results = app(SearchService::class)->search("ZRO-{$t}")['results'];

        $this->assertCount(3, $results);
        $this->assertSame($exact->id, $results[0]['id']);
        $this->assertSame('best', $results[0]['group']);
        $this->assertTrue($results[0]['exact']);
        $this->assertSame(['deal', 'deal'], [$results[1]['group'], $results[2]['group']]);
    }

    public function test_search_ignores_case_separators_and_localized_digits(): void
    {
        $this->viewer();
        $t = $this->token();
        $order = $this->made(RegisteredOrder::class, ['ro_number' => "ZRO-{$t}"]);
        $persian = strtr($t, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);

        foreach (["zro {$t}", "ZRO{$t}", "zro-{$persian}", "ZRO_{$t}"] as $term) {
            $this->assertSame([$order->id], array_column(app(SearchService::class)->search($term)['results'], 'id'), $term);
        }
    }

    public function test_search_folds_a_shared_contract_number_into_one_deal_card(): void
    {
        $this->viewer();
        $contract = 'CT-'.$this->token();
        $order = $this->made(RegisteredOrder::class, ['contract_no' => $contract]);
        $invoice = $this->made(ProformaInvoice::class, ['contract_no' => $contract]);
        $order->proformaInvoices()->attach($invoice->id);

        $results = app(SearchService::class)->search($contract)['results'];

        $this->assertCount(1, $results);
        $this->assertSame('registeredOrder', $results[0]['type']);
        $this->assertSame('deal', $results[0]['group']);
        $this->assertSame($contract, $results[0]['contract']);
        $this->assertCount(1, $results[0]['matched']);
        $this->assertEquals(
            ['type' => 'proformaInvoice', 'id' => $invoice->id, 'title' => $invoice->invoice_no, 'icon' => 'document-text', 'status_en' => $invoice->status?->english_name ?? ''],
            array_diff_key($results[0]['matched'][0], ['mismatch' => 1]),
        );
    }

    public function test_search_flags_a_deal_chip_whose_contract_differs_from_the_registered_order(): void
    {
        $this->viewer();
        $token = $this->token();
        $order = $this->made(RegisteredOrder::class, ['contract_no' => "CT-{$token}"]);
        $invoice = $this->made(ProformaInvoice::class, ['contract_no' => "CT-{$token}E", 'seller_id' => $order->seller_id, 'buyer_id' => $order->buyer_id, 'main_currency_id' => $order->currency_id]);
        $order->proformaInvoices()->attach($invoice->id);

        $chip = app(SearchService::class)->search($token)['results'][0]['matched'][0];

        $this->assertSame(['contract'], $chip['mismatch']);
    }

    public function test_buyer_and_incoterms_are_compared_for_orders_and_buyer_for_invoices(): void
    {
        $meta = (new SearchRegistry)->meta();
        $baseline = ['contract' => null, 'currency' => null, 'seller' => null, 'buyer' => 1, 'incoterms' => 'cfr'];
        $order = (new PurchaseOrder)->forceFill(['buyer_id' => 2, 'incoterms' => 'cpt']);
        $invoice = (new ProformaInvoice)->forceFill(['buyer_id' => 2]);

        $this->assertSame(['buyer', 'incoterms'], array_keys(SearchLabels::mismatches($meta['purchaseOrder']['compare'], $order, $baseline)));
        $this->assertSame(['buyer'], array_keys(SearchLabels::mismatches($meta['proformaInvoice']['compare'], $invoice, $baseline)));
    }

    public function test_search_flags_records_without_a_registered_order_and_offers_registration_only_when_allowed(): void
    {
        $this->viewer();
        $t = $this->token();
        $exact = $this->made(ProformaInvoice::class, ['invoice_no' => "ZPI-{$t}"]);
        $prefix = $this->made(ProformaInvoice::class, ['invoice_no' => "ZPI-{$t}-B"]);

        $results = collect(app(SearchService::class)->search("ZPI-{$t}")['results'])->keyBy('id');

        $this->assertSame('best', $results[$exact->id]['group']);
        $this->assertSame('unregistered', $results[$prefix->id]['group']);
        $this->assertTrue($results[$prefix->id]['no_ro']);
        $this->assertNull($results[$prefix->id]['register_url']);

        $this->viewer(['registered_order.create']);
        $again = collect(app(SearchService::class)->search("ZPI-{$t}")['results'])->keyBy('id');
        $this->assertStringContainsString('registered-orders', $again[$prefix->id]['register_url']);
    }

    public function test_search_reads_entity_attributes_only_when_operational_hits_are_scarce(): void
    {
        $this->viewer();
        $t = $this->token();
        $viaEav = PurchaseRequest::factory()->create();
        EntityAttribute::create(['entity_type' => PurchaseRequest::class, 'entity_id' => $viaEav->id, 'key' => 'ref', 'value' => "eav{$t}"]);

        $this->assertSame([$viaEav->id], array_column(app(SearchService::class)->search("eav{$t}")['results'], 'id'));

        $u = $this->token();
        foreach (['A', 'B', 'C'] as $suffix) {
            PurchaseRequest::whereKey(PurchaseRequest::factory()->create()->id)->update(['pr_number' => "ZPR-{$u}-{$suffix}"]);
        }
        $hidden = PurchaseRequest::factory()->create();
        EntityAttribute::create(['entity_type' => PurchaseRequest::class, 'entity_id' => $hidden->id, 'key' => 'ref', 'value' => "ZPR-{$u}"]);

        $ids = array_column(app(SearchService::class)->search("ZPR-{$u}")['results'], 'id');

        $this->assertCount(3, $ids);
        $this->assertNotContains($hidden->id, $ids);
    }

    public function test_search_stays_within_its_query_budget(): void
    {
        $this->viewer();
        $t = $this->token();
        $this->made(RegisteredOrder::class, ['ro_number' => "ZRO-{$t}"]);

        DB::enableQueryLog();
        app(SearchService::class)->search("ZRO-{$t}");
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(39, $queries);
    }

    public function test_chain_tags_a_record_reachable_only_through_another_as_indirect(): void
    {
        $this->viewer();
        $order = RegisteredOrder::factory()->create();
        $invoice = $this->made(ProformaInvoice::class, ['invoice_no' => 'ZPI-'.$this->token()]);
        $request = PurchaseRequest::factory()->create();
        $order->proformaInvoices()->attach($invoice->id);
        $invoice->purchaseRequests()->attach($request->id);

        $response = app(SearchService::class)->chain('registeredOrder', $order->id);

        $this->assertSame($order->id, $response['reference']['id']);
        $this->assertSame('direct', $this->stageRecord($response, 'proformaInvoice', $invoice->id)['tag']);
        $linked = $this->stageRecord($response, 'purchaseRequest', $request->id);
        $this->assertSame('indirect', $linked['tag']);
        $this->assertSame($invoice->invoice_no, $linked['via']);
        $this->assertNull($this->stageRecord($response, 'registeredOrder', $order->id)['tag']);
    }

    public function test_chain_reaches_a_registered_order_three_links_away_and_uses_it_as_reference(): void
    {
        $this->viewer();
        $request = PurchaseRequest::factory()->create();
        $invoice = $this->made(ProformaInvoice::class, ['invoice_no' => 'ZPI-'.$this->token()]);
        $purchase = PurchaseOrder::factory()->create();
        $order = RegisteredOrder::factory()->create();
        $invoice->purchaseRequests()->attach($request->id);
        $invoice->purchaseOrders()->attach($purchase->id);
        $purchase->registeredOrders()->attach($order->id);

        $response = app(SearchService::class)->chain('purchaseRequest', $request->id);

        $this->assertSame(['type' => 'registeredOrder', 'id' => $order->id], array_intersect_key($response['reference'], ['type' => 1, 'id' => 1]));
        $record = $this->stageRecord($response, 'purchaseRequest', $request->id);
        $this->assertTrue($record['opened']);
        $this->assertSame('indirect', $record['tag']);
        $this->assertSame($invoice->invoice_no, $record['via']);
    }

    public function test_chain_uses_the_anchor_as_reference_when_no_registered_order_exists(): void
    {
        $this->viewer();
        $request = PurchaseRequest::factory()->create();
        $invoice = ProformaInvoice::factory()->create();
        $invoice->purchaseRequests()->attach($request->id);

        $response = app(SearchService::class)->chain('purchaseRequest', $request->id);

        $this->assertSame('purchaseRequest', $response['reference']['type']);
        $this->assertSame($request->id, $response['reference']['id']);
        $this->assertSame('direct', $this->stageRecord($response, 'proformaInvoice', $invoice->id)['tag']);
        $this->assertSame(0, $this->stages($response)['registeredOrder']['count']);
    }

    public function test_chain_does_not_pull_in_the_records_of_a_second_registered_order(): void
    {
        $this->viewer();
        $first = RegisteredOrder::factory()->create();
        $second = RegisteredOrder::factory()->create();
        $purchase = PurchaseOrder::factory()->create();
        $foreign = ProformaInvoice::factory()->create();
        $purchase->registeredOrders()->attach([$first->id, $second->id]);
        $second->proformaInvoices()->attach($foreign->id);

        $response = app(SearchService::class)->chain('purchaseOrder', $purchase->id);
        $stages = $this->stages($response);

        $this->assertSame($first->id, $response['reference']['id']);
        $this->assertSame([['type' => 'registeredOrder', 'id' => $second->id, 'identifier' => $second->ro_number, 'url' => route('filament.dashboard.resources.registered-orders.edit', ['record' => $second->id])]], $response['reference']['others']);
        $this->assertSame(1, $stages['registeredOrder']['count']);
        $this->assertSame(0, $stages['proformaInvoice']['count']);
    }

    public function test_chain_drops_the_dependents_of_a_trashed_bridge_record(): void
    {
        $this->viewer();
        $order = RegisteredOrder::factory()->create();
        $purchase = PurchaseOrder::factory()->create();
        $invoice = ProformaInvoice::factory()->create();
        $request = PurchaseRequest::factory()->create();
        $order->purchaseOrders()->attach($purchase->id);
        $purchase->proformaInvoices()->attach($invoice->id);
        $invoice->purchaseRequests()->attach($request->id);
        $invoice->delete();

        $stages = $this->stages(app(SearchService::class)->chain('registeredOrder', $order->id));

        $this->assertSame(1, $stages['purchaseOrder']['count']);
        $this->assertSame(0, $stages['proformaInvoice']['count']);
        $this->assertSame(0, $stages['purchaseRequest']['count']);
    }

    public function test_chain_flags_a_contract_mismatch_with_the_records_own_value_within_its_query_budget(): void
    {
        $this->viewer();
        $order = $this->made(RegisteredOrder::class, ['contract_no' => 'CT-'.$this->token()]);
        $invoice = $this->made(ProformaInvoice::class, ['contract_no' => 'CT-'.$this->token().'X']);
        $same = $this->made(ProformaInvoice::class, [
            'contract_no' => $order->contract_no,
            'seller_id' => $order->seller_id,
            'buyer_id' => $order->buyer_id,
            'main_currency_id' => $order->currency_id,
        ]);
        $order->proformaInvoices()->attach([$invoice->id, $same->id]);

        DB::enableQueryLog();
        $response = app(SearchService::class)->chain('registeredOrder', $order->id);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($order->contract_no, $response['reference']['contract']);
        $this->assertSame($invoice->contract_no, $this->stageRecord($response, 'proformaInvoice', $invoice->id)['mismatch']->contract);
        $this->assertSame('{}', json_encode($this->stageRecord($response, 'proformaInvoice', $same->id)['mismatch']));
        $this->assertLessThanOrEqual(31, $queries);
    }

    public function test_chain_falls_back_to_the_raw_id_when_a_mismatching_company_is_gone(): void
    {
        $this->viewer();
        $order = RegisteredOrder::factory()->create();
        $invoice = ProformaInvoice::factory()->create();
        $order->proformaInvoices()->attach($invoice->id);
        $sellerId = $invoice->seller_id;
        Company::whereKey($sellerId)->delete();

        $mismatch = $this->stageRecord(app(SearchService::class)->chain('registeredOrder', $order->id), 'proformaInvoice', $invoice->id)['mismatch'];

        $this->assertSame("#{$sellerId}", $mismatch->seller);
    }

    public function test_search_resolves_a_registered_order_reached_only_through_another_record(): void
    {
        $this->viewer();
        $t = $this->token();
        $order = RegisteredOrder::factory()->create();
        $invoice = ProformaInvoice::factory()->create();
        $request = $this->made(PurchaseRequest::class, ['pr_number' => "ZPR-{$t}-B"]);
        $order->proformaInvoices()->attach($invoice->id);
        $invoice->purchaseRequests()->attach($request->id);

        $results = app(SearchService::class)->search("ZPR-{$t}")['results'];

        $this->assertCount(1, $results);
        $this->assertSame($order->id, $results[0]['id']);
        $this->assertSame('deal', $results[0]['group']);
        $this->assertFalse($results[0]['no_ro']);
        $this->assertNull($results[0]['register_url']);
        $this->assertSame($request->id, $results[0]['matched'][0]['id']);
    }

    public function test_search_survives_a_very_long_term(): void
    {
        $this->viewer();

        $this->assertSame([], app(SearchService::class)->search(str_repeat('a', 5000))['results']);
    }

    public function test_chain_reveals_nothing_about_a_stage_the_user_cannot_view(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view']);
        $order = RegisteredOrder::factory()->create();
        $order->proformaInvoices()->attach(ProformaInvoice::factory()->create()->id);

        $response = app(SearchService::class)->chain('registeredOrder', $order->id);
        $stage = $this->stages($response)['proformaInvoice'];

        $this->assertSame([], $stage['records']);
        $this->assertSame(0, $stage['count']);
        $this->assertFalse($stage['attached']);
        $this->assertFalse($stage['truncated']);
        $this->assertSame('missing', $response['breadcrumb']['proformaInvoice']['state']);
    }

    public function test_chain_falls_back_to_the_anchor_when_the_user_cannot_view_registered_orders(): void
    {
        $this->actingAsUserWithPermissions(['proforma_invoice.view']);
        $order = RegisteredOrder::factory()->create();
        $invoice = ProformaInvoice::factory()->create();
        $order->proformaInvoices()->attach($invoice->id);

        $response = app(SearchService::class)->chain('proformaInvoice', $invoice->id);

        $this->assertSame(['type' => 'proformaInvoice', 'id' => $invoice->id], array_intersect_key($response['reference'], ['type' => 1, 'id' => 1]));
        $this->assertSame([], $response['reference']['others']);
        $this->assertStringNotContainsString((string) $order->ro_number, json_encode($response));
    }

    public function test_chain_leaves_out_records_that_belong_to_a_different_registered_order(): void
    {
        $this->viewer();
        $reference = RegisteredOrder::factory()->create();
        $other = RegisteredOrder::factory()->create();
        $purchase = PurchaseOrder::factory()->create();
        $foreign = ProformaInvoice::factory()->create();
        $reference->purchaseOrders()->attach($purchase->id);
        $purchase->proformaInvoices()->attach($foreign->id);
        $other->proformaInvoices()->attach($foreign->id);

        $stages = $this->stages(app(SearchService::class)->chain('registeredOrder', $reference->id));

        $this->assertSame(1, $stages['purchaseOrder']['count']);
        $this->assertSame(0, $stages['proformaInvoice']['count']);
    }

    public function test_chain_ignores_a_deleted_bridge_but_keeps_a_record_with_a_live_alternate_path(): void
    {
        $this->viewer();
        $order = RegisteredOrder::factory()->create();
        $deadInvoice = ProformaInvoice::factory()->create();
        $livePurchase = PurchaseOrder::factory()->create();
        $request = PurchaseRequest::factory()->create();
        $lonely = PurchaseRequest::factory()->create();
        $order->proformaInvoices()->attach($deadInvoice->id);
        $deadInvoice->purchaseRequests()->attach([$request->id, $lonely->id]);
        $order->purchaseOrders()->attach($livePurchase->id);
        $livePurchase->purchaseRequests()->attach($request->id);
        $deadInvoice->delete();

        $stages = $this->stages(app(SearchService::class)->chain('registeredOrder', $order->id));

        $this->assertSame([$request->id], array_column($stages['purchaseRequest']['records'], 'id'));
        $this->assertSame('indirect', $stages['purchaseRequest']['records'][0]['tag']);
        $this->assertSame('purchaseRequest', app(SearchService::class)->chain('purchaseRequest', $lonely->id)['reference']['type']);
    }

    public function test_search_adds_a_shared_record_to_every_deal_it_belongs_to(): void
    {
        $this->viewer();
        $t = $this->token();
        $first = RegisteredOrder::factory()->create();
        $second = RegisteredOrder::factory()->create();
        $purchase = $this->made(PurchaseOrder::class, ['po_number' => "ZPO-{$t}-B"]);
        $first->purchaseOrders()->attach($purchase->id);
        $second->purchaseOrders()->attach($purchase->id);

        $results = collect(app(SearchService::class)->search("ZPO-{$t}")['results']);

        $this->assertEqualsCanonicalizing([$first->id, $second->id], $results->pluck('id')->all());
        $this->assertSame([$purchase->id, $purchase->id], $results->map(fn ($card) => $card['matched'][0]['id'])->all());
    }

    public function test_search_lists_an_exact_match_in_its_deal_besides_its_best_card(): void
    {
        $this->viewer();
        $t = $this->token();
        $order = RegisteredOrder::factory()->create();
        $purchase = $this->made(PurchaseOrder::class, ['po_number' => "ZPO-{$t}"]);
        $order->purchaseOrders()->attach($purchase->id);

        $results = collect(app(SearchService::class)->search("ZPO-{$t}")['results']);

        $this->assertSame(['best', 'deal'], $results->pluck('group')->all());
        $this->assertSame($purchase->id, $results[1]['matched'][0]['id']);
    }

    public function test_search_results_carry_a_by_line_and_the_shipment_contract(): void
    {
        $user = $this->actingAsUserWithPermissions(['shipment.view']);
        $t = $this->token();
        $shipment = Shipment::factory()->create();
        Shipment::whereKey($shipment->id)->update(['contract_no' => "CT-{$t}", 'user_id' => $user->id]);

        $card = app(SearchService::class)->search("CT-{$t}")['results'][0];

        $this->assertSame("CT-{$t}", $card['contract']);
        $this->assertSame($user->name, $card['by']['creator']);
        $this->assertNull($card['by']['editor']);
    }

    public function test_register_url_needs_view_and_create_and_prefills_the_source_record(): void
    {
        $this->actingAsUserWithPermissions(['proforma_invoice.view', 'registered_order.create']);
        $t = $this->token();
        $invoice = $this->made(ProformaInvoice::class, ['invoice_no' => "ZPI-{$t}"]);

        $this->assertNull(app(SearchService::class)->search("ZPI-{$t}")['results'][0]['register_url']);

        $this->actingAsUserWithPermissions(['proforma_invoice.view', 'registered_order.create', 'registered_order.view']);
        $url = app(SearchService::class)->search("ZPI-{$t}")['results'][0]['register_url'];

        $this->assertStringContainsString("proforma_invoice_id={$invoice->id}", $url);
    }

    public function test_chain_register_url_is_top_level_gated_and_absent_from_the_stage(): void
    {
        $this->actingAsUserWithPermissions(['proforma_invoice.view']);
        $invoice = ProformaInvoice::factory()->create();

        $this->assertNull(app(SearchService::class)->chain('proformaInvoice', $invoice->id)['register_url']);

        $this->actingAsUserWithPermissions(['proforma_invoice.view', 'registered_order.view', 'registered_order.create']);
        $response = app(SearchService::class)->chain('proformaInvoice', $invoice->id);

        $this->assertStringContainsString("proforma_invoice_id={$invoice->id}", $response['register_url']);
        $this->assertArrayNotHasKey('register_url', collect($response['chain'])->firstWhere('key', 'registeredOrder'));
    }

    public function test_chain_register_url_is_null_once_the_record_has_a_registered_order(): void
    {
        $this->actingAsUserWithPermissions(['proforma_invoice.view', 'registered_order.view', 'registered_order.create']);
        $invoice = ProformaInvoice::factory()->create();
        $order = RegisteredOrder::factory()->create();
        $order->proformaInvoices()->attach($invoice->id);

        $service = app(SearchService::class);

        $this->assertNull($service->chain('proformaInvoice', $invoice->id)['register_url']);
        $this->assertNull($service->chain('registeredOrder', $order->id)['register_url']);
    }

    public function test_chain_register_url_is_blank_create_for_other_anchors_and_null_for_master_data(): void
    {
        $this->actingAsUserWithPermissions(['payment.view', 'company.view', 'purchase_order.view', 'registered_order.view', 'registered_order.create']);
        $payment = Payment::factory()->create();
        $payment->update(['targetable_type' => PurchaseOrder::class, 'targetable_id' => PurchaseOrder::factory()->create()->id]);
        $company = Company::factory()->create();

        $url = app(SearchService::class)->chain('payment', $payment->id)['register_url'];
        $master = app(SearchService::class)->chain('company', $company->id);

        $this->assertStringEndsWith('registered-orders/create', $url);
        $this->assertSame([], $master['chain']);
        $this->assertNull($master['register_url']);
    }

    public function test_chain_returns_non_empty_details_for_every_registry_type_and_none_without_permission(): void
    {
        $registry = (new SearchRegistry)->all();
        $this->actingAsUserWithPermissions(array_map(fn ($c) => \Illuminate\Support\Str::snake(class_basename($c['model'])).'.view', $registry));

        $ids = [];
        foreach ($registry as $type => $cfg) {
            $ids[$type] = $cfg['model']::factory()->create()->id;
            $anchor = app(SearchService::class)->chain($type, $ids[$type])['anchor'];

            $this->assertNotEmpty($anchor['details'] ?? [], "{$type} details empty");
            $this->assertSame(['label', 'value'], array_keys($anchor['details'][0]));
        }

        $this->actingAsUserWithPermissions(['payment.view']);
        $this->assertNull(app(SearchService::class)->chain('company', $ids['company'])['anchor']);
    }

    public function test_spotlight_results_carry_no_details(): void
    {
        $this->viewer();
        $t = $this->token();
        $this->made(ProformaInvoice::class, ['invoice_no' => "ZPI-{$t}"]);

        $this->assertArrayNotHasKey('details', app(SearchService::class)->search("ZPI-{$t}")['results'][0]);
    }

    public function test_search_never_matches_a_nested_attribute_name_in_the_fallback(): void
    {
        $this->viewer();
        $t = $this->token();
        $request = PurchaseRequest::factory()->create();
        EntityAttribute::create(['entity_type' => PurchaseRequest::class, 'entity_id' => $request->id, 'key' => 'ref', 'value' => ["nested{$t}" => 'x']]);

        $this->assertSame([], app(SearchService::class)->search("nested{$t}")['results']);
    }

    public function test_search_cannot_reveal_registration_to_a_user_without_registered_order_access(): void
    {
        $this->actingAsUserWithPermissions(['proforma_invoice.view']);
        $t = $this->token();
        $linked = $this->made(ProformaInvoice::class, ['invoice_no' => "ZPI-{$t}-A"]);
        $this->made(ProformaInvoice::class, ['invoice_no' => "ZPI-{$t}-B"]);
        RegisteredOrder::factory()->create()->proformaInvoices()->attach($linked->id);

        $results = app(SearchService::class)->search("ZPI-{$t}")['results'];

        $this->assertCount(2, $results);
        $this->assertSame(['other', 'other'], array_column($results, 'group'));
        $this->assertSame([false, false], array_column($results, 'no_ro'));
        $this->assertSame([null, null], array_column($results, 'register_url'));
    }

    public function test_chain_keeps_a_record_reachable_through_a_valid_path_when_a_foreign_record_also_reaches_it(): void
    {
        $this->viewer();
        $reference = RegisteredOrder::factory()->create();
        $other = RegisteredOrder::factory()->create();
        $foreignPo = PurchaseOrder::factory()->create();
        $validPo = PurchaseOrder::factory()->create();
        $foreignInvoice = ProformaInvoice::factory()->create();
        $validInvoice = ProformaInvoice::factory()->create();
        $request = PurchaseRequest::factory()->create();
        $reference->purchaseOrders()->attach([$foreignPo->id, $validPo->id]);
        $foreignPo->proformaInvoices()->attach($foreignInvoice->id);
        $validPo->proformaInvoices()->attach($validInvoice->id);
        $other->proformaInvoices()->attach($foreignInvoice->id);
        $foreignInvoice->purchaseRequests()->attach($request->id);
        $validInvoice->purchaseRequests()->attach($request->id);

        $stages = $this->stages(app(SearchService::class)->chain('registeredOrder', $reference->id));

        $this->assertSame([$validInvoice->id], array_column($stages['proformaInvoice']['records'], 'id'));
        $this->assertSame([$request->id], array_column($stages['purchaseRequest']['records'], 'id'));
    }

    public function test_chain_keeps_a_custom_assigned_to_another_order_out_of_this_one(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view', 'shipment.view', 'custom.view']);
        $first = RegisteredOrder::factory()->create();
        $second = RegisteredOrder::factory()->create();
        $shipment = Shipment::factory()->create();
        Shipment::whereKey($shipment->id)->update(['registered_order_id' => $first->id]);
        $custom = Custom::factory()->create();
        Custom::whereKey($custom->id)->update(['registered_order_id' => $second->id, 'shipment_id' => $shipment->id]);

        $stages = $this->stages(app(SearchService::class)->chain('registeredOrder', $first->id));

        $this->assertSame(1, $stages['shipment']['count']);
        $this->assertSame(0, $stages['custom']['count']);
    }

    public function test_chain_never_picks_a_deleted_registered_order_as_reference(): void
    {
        $this->actingAsUserWithPermissions(['payment.view', 'registered_order.view']);
        $order = RegisteredOrder::factory()->create();
        $payment = Payment::factory()->create();
        Payment::whereKey($payment->id)->update(['targetable_type' => RegisteredOrder::class, 'targetable_id' => $order->id]);
        $order->delete();

        $response = app(SearchService::class)->chain('payment', $payment->id);

        $this->assertSame(['payment', $payment->id], [$response['reference']['type'], $response['reference']['id']]);
    }

    public function test_chain_reserves_a_slot_for_the_opened_record_when_a_stage_is_capped(): void
    {
        $this->viewer();
        $order = RegisteredOrder::factory()->create();
        $invoice = ProformaInvoice::factory()->create();
        $opened = PurchaseRequest::factory()->create();
        $order->proformaInvoices()->attach($invoice->id);
        $invoice->purchaseRequests()->attach($opened->id);
        $order->purchaseRequests()->attach(PurchaseRequest::factory()->count(51)->create()->modelKeys());

        $stage = $this->stages(app(SearchService::class)->chain('purchaseRequest', $opened->id))['purchaseRequest'];
        $record = collect($stage['records'])->firstWhere('id', $opened->id);

        $this->assertSame(50, $stage['count']);
        $this->assertTrue($stage['truncated']);
        $this->assertTrue($record['opened']);
        $this->assertSame('indirect', $record['tag']);
        $this->assertSame($invoice->refresh()->invoice_no, $record['via']);
    }

    public function test_chain_never_admits_a_foreign_invoice_beyond_the_stage_cap_and_keeps_the_valid_alternate_path(): void
    {
        $this->viewer();
        $reference = RegisteredOrder::factory()->create();
        $other = RegisteredOrder::factory()->create();
        $purchase = PurchaseOrder::factory()->create();
        $request = PurchaseRequest::factory()->create();
        $invoices = ProformaInvoice::factory()->count(51)->create();
        $reference->purchaseOrders()->attach($purchase->id);
        $purchase->purchaseRequests()->attach($request->id);
        $purchase->proformaInvoices()->attach($invoices->modelKeys());
        $other->proformaInvoices()->attach($invoices->modelKeys());
        $invoices->first()->purchaseRequests()->attach($request->id);

        $stages = $this->stages(app(SearchService::class)->chain('registeredOrder', $reference->id));

        $this->assertSame([], $stages['proformaInvoice']['records']);
        $this->assertSame([$request->id], array_column($stages['purchaseRequest']['records'], 'id'));
    }

    public function test_chain_and_search_ignore_a_payment_whose_target_purchase_order_is_deleted(): void
    {
        $this->actingAsUserWithPermissions(['payment.view', 'purchase_order.view', 'registered_order.view']);
        $t = $this->token();
        $purchase = PurchaseOrder::factory()->create();
        RegisteredOrder::factory()->create()->purchaseOrders()->attach($purchase->id);
        $payment = $this->made(Payment::class, ['payment_no' => "ZPAY-{$t}", 'targetable_type' => PurchaseOrder::class, 'targetable_id' => $purchase->id]);
        $purchase->delete();

        $reference = app(SearchService::class)->chain('payment', $payment->id)['reference'];
        $card = app(SearchService::class)->search("ZPAY-{$t}")['results'][0];

        $this->assertSame(['payment', $payment->id], [$reference['type'], $reference['id']]);
        $this->assertTrue($card['no_ro']);
    }

    public function test_chain_of_a_payment_reaches_the_order_through_its_live_purchase_order_and_invoice(): void
    {
        $this->actingAsUserWithPermissions(['payment.view', 'purchase_order.view', 'proforma_invoice.view', 'registered_order.view']);
        $t = $this->token();
        $purchase = $this->made(PurchaseOrder::class, ['po_number' => "ZPO-{$t}"]);
        $invoice = ProformaInvoice::factory()->create();
        $order = RegisteredOrder::factory()->create();
        $order->proformaInvoices()->attach($invoice->id);
        $invoice->purchaseOrders()->attach($purchase->id);
        $payment = $this->made(Payment::class, ['targetable_type' => PurchaseOrder::class, 'targetable_id' => $purchase->id]);

        $response = app(SearchService::class)->chain('payment', $payment->id);
        $record = $this->stageRecord($response, 'payment', $payment->id);

        $this->assertSame(['registeredOrder', $order->id], [$response['reference']['type'], $response['reference']['id']]);
        $this->assertSame(1, $this->stages($response)['purchaseOrder']['count']);
        $this->assertSame(['indirect', "ZPO-{$t}"], [$record['tag'], $record['via']]);
    }

    public function test_chain_of_a_payment_whose_purchase_order_has_no_order_references_that_purchase_order(): void
    {
        $this->actingAsUserWithPermissions(['payment.view', 'purchase_order.view', 'registered_order.view']);
        $purchase = PurchaseOrder::factory()->create();
        $payment = $this->made(Payment::class, ['targetable_type' => PurchaseOrder::class, 'targetable_id' => $purchase->id]);

        $response = app(SearchService::class)->chain('payment', $payment->id);

        $this->assertSame(['purchaseOrder', $purchase->id], [$response['reference']['type'], $response['reference']['id']]);
        $this->assertSame([1, 1], [$this->stages($response)['purchaseOrder']['count'], $this->stages($response)['payment']['count']]);
    }

    public function test_search_classifies_a_shipment_of_a_deleted_order_as_unregistered(): void
    {
        $this->actingAsUserWithPermissions(['shipment.view', 'registered_order.view']);
        $t = $this->token();
        $order = RegisteredOrder::factory()->create();
        $this->made(Shipment::class, ['shipment_no' => "ZSH-{$t}-X", 'registered_order_id' => $order->id]);
        $order->delete();

        $card = app(SearchService::class)->search("ZSH-{$t}")['results'][0];

        $this->assertSame(['unregistered', true], [$card['group'], $card['no_ro']]);
    }

    public function test_search_reports_which_groups_were_cut_off(): void
    {
        $this->viewer();
        $t = $this->token();
        foreach (range(1, 7) as $i) {
            $this->made(ProformaInvoice::class, ['invoice_no' => "ZPI-{$t}-{$i}"]);
        }

        $response = app(SearchService::class)->search("ZPI-{$t}");

        $this->assertCount(6, $response['results']);
        $this->assertTrue($response['truncated']);
        $this->assertContains('unregistered', $response['groups_truncated']);
    }

    public function test_search_ranks_own_numbers_above_contracts_that_equal_them(): void
    {
        $this->viewer();
        $t = $this->token();
        $old = $this->made(ProformaInvoice::class, ['invoice_no' => "ZPI-{$t}"]);
        foreach (range(1, 6) as $i) {
            $this->made(ProformaInvoice::class, ['invoice_no' => "ZOTH-{$t}-{$i}", 'contract_no' => "ZPI-{$t}"]);
        }

        $card = collect(app(SearchService::class)->search("ZPI-{$t}")['results'])->firstWhere('id', $old->id);

        $this->assertSame(['best', true], [$card['group'], $card['exact']]);
    }

    public function test_chain_via_is_deterministic_for_equal_depth_paths(): void
    {
        $this->viewer();
        $t = $this->token();
        $purchase = $this->made(PurchaseOrder::class, ['po_number' => "ZPO-{$t}"]);
        $invoice = $this->made(ProformaInvoice::class, ['invoice_no' => "ZPI-{$t}"]);
        $request = PurchaseRequest::factory()->create();
        $order = RegisteredOrder::factory()->create();
        $order->purchaseOrders()->attach($purchase->id);
        $order->proformaInvoices()->attach($invoice->id);
        $purchase->purchaseRequests()->attach($request->id);
        $invoice->purchaseRequests()->attach($request->id);

        $record = $this->stageRecord(app(SearchService::class)->chain('registeredOrder', $order->id), 'purchaseRequest', $request->id);

        $this->assertSame(['indirect', "ZPI-{$t}"], [$record['tag'], $record['via']]);
    }

    public function test_chain_admits_the_newest_records_when_a_stage_is_capped_and_keeps_an_older_opened_one(): void
    {
        $this->viewer();
        $order = RegisteredOrder::factory()->create();
        $ids = PurchaseRequest::factory()->count(51)->create()->modelKeys();
        $order->purchaseRequests()->attach($ids);

        $kept = array_column($this->stages(app(SearchService::class)->chain('registeredOrder', $order->id))['purchaseRequest']['records'], 'id');
        $opened = $this->stageRecord(app(SearchService::class)->chain('purchaseRequest', min($ids)), 'purchaseRequest', min($ids));

        $this->assertNotContains(min($ids), $kept);
        $this->assertSame(['direct', true], [$opened['tag'], $opened['opened']]);
    }

    public function test_history_keeps_an_older_row_with_the_newest_timestamp_and_shows_the_time(): void
    {
        $user = $this->actingAsUserWithPermissions(['purchase_request.view']);
        $request = PurchaseRequest::factory()->create();
        $status = Status::factory()->create();
        StatusHistory::where('statusable_id', $request->id)->where('statusable_type', PurchaseRequest::class)->delete();
        $first = StatusHistory::create(['statusable_type' => PurchaseRequest::class, 'statusable_id' => $request->id, 'field' => 'status_id', 'to_status_id' => $status->id, 'user_id' => $user->id, 'reason' => 'NEWEST']);
        foreach (range(1, 12) as $i) {
            StatusHistory::create(['statusable_type' => PurchaseRequest::class, 'statusable_id' => $request->id, 'field' => 'status_id', 'to_status_id' => $status->id, 'user_id' => $user->id]);
        }
        StatusHistory::whereKey($first->id)->update(['created_at' => now()->addHour()]);

        $rows = app(SearchService::class)->history('purchaseRequest', $request->id)['rows'];

        $this->assertStringContainsString('NEWEST', $rows[0]['text']);
        $this->assertStringContainsString(':', $rows[0]['at']);
    }

    public function test_chain_of_a_payment_shows_its_purchase_order_side_without_registered_order_access(): void
    {
        $this->actingAsUserWithPermissions(['payment.view', 'purchase_order.view', 'purchase_request.view']);
        $purchase = PurchaseOrder::factory()->create();
        $purchase->purchaseRequests()->attach(PurchaseRequest::factory()->create()->id);
        $payment = $this->made(Payment::class, ['targetable_type' => PurchaseOrder::class, 'targetable_id' => $purchase->id]);

        $response = app(SearchService::class)->chain('payment', $payment->id);

        $this->assertSame(['purchaseOrder', 1, 1], [$response['reference']['type'], $this->stages($response)['purchaseOrder']['count'], $this->stages($response)['purchaseRequest']['count']]);
    }

    public function test_anchor_details_localize_enum_values(): void
    {
        $this->actingAsUserWithPermissions(['proforma_invoice.view']);
        $invoice = $this->made(ProformaInvoice::class, ['delivery_terms' => 'cpt']);

        $details = collect(app(SearchService::class)->chain('proformaInvoice', $invoice->id)['anchor']['details']);

        $this->assertSame(__('resources/proformaInvoice/strings.general.delivery_terms.cpt'), $details->firstWhere('label', __('resources/proformaInvoice/strings.form.delivery_terms'))['value']);
    }

    public function test_anchor_details_format_money(): void
    {
        $this->actingAsUserWithPermissions(['payment.view']);
        $payment = $this->made(Payment::class, ['payable_amount' => 94500]);

        $details = collect(app(SearchService::class)->chain('payment', $payment->id)['anchor']['details']);

        $this->assertStringContainsString('94,500.00', $details->firstWhere('label', __('resources/payment/strings.form.payable_amount'))['value']);
    }

    public function test_chain_still_labels_a_deleted_status(): void
    {
        $this->actingAsUserWithPermissions(['purchase_request.view']);
        $status = Status::factory()->create();
        $request = $this->made(PurchaseRequest::class, ['status_id' => $status->id]);
        $status->delete();

        $record = $this->stageRecord(app(SearchService::class)->chain('purchaseRequest', $request->id), 'purchaseRequest', $request->id);

        $this->assertSame($status->localized_name, $record['statuses'][0]['value']);
        $this->assertFalse($record['statuses'][0]['live']);
    }

    public function test_search_ignores_tabs_inside_stored_numbers(): void
    {
        $this->viewer();
        $t = $this->token();
        $purchase = $this->made(PurchaseOrder::class, ['po_number' => "ZPO\t{$t}"]);

        $results = app(SearchService::class)->search("ZPO{$t}")['results'];

        $this->assertSame($purchase->id, $results[0]['id']);
    }

    public function test_extras_carry_localized_enum_labels(): void
    {
        $this->actingAsUserWithPermissions(['purchase_request.view', 'purchase_order.view', 'custom.view', 'registered_order.view']);
        $request = $this->made(PurchaseRequest::class, ['urgency_level' => 'high']);
        $purchase = $this->made(PurchaseOrder::class, ['incoterms' => 'fob']);
        $custom = $this->made(Custom::class, ['clearance_type' => 'definitive']);
        $service = app(SearchService::class);

        $extra = fn ($response, $stage, $id, $label) => collect($this->stageRecord($response, $stage, $id)['extras'])->firstWhere('label', $label)['value'];

        $this->assertSame(__('resources/purchaseRequest/strings.general.urgency.high'), $extra($service->chain('purchaseRequest', $request->id), 'purchaseRequest', $request->id, __('resources/purchaseRequest/strings.form.urgency_level')));
        $this->assertSame(__('resources/purchaseOrder/strings.general.delivery_terms.fob'), $extra($service->chain('purchaseOrder', $purchase->id), 'purchaseOrder', $purchase->id, __('resources/purchaseOrder/strings.form.incoterms')));
        $this->assertSame(__('resources/custom/strings.general.clearance_types.definitive'), $extra($service->chain('custom', $custom->id), 'custom', $custom->id, __('resources/custom/strings.form.clearance_type')));
    }

    public function test_history_merges_status_changes_and_audit_rows_newest_first_within_ten(): void
    {
        $user = $this->actingAsUserWithPermissions(['purchase_request.view', 'activity.view']);
        $request = PurchaseRequest::factory()->create();
        $status = Status::factory()->create();
        StatusHistory::where('statusable_id', $request->id)->where('statusable_type', PurchaseRequest::class)->delete();
        foreach (range(1, 3) as $i) {
            $row = StatusHistory::create(['statusable_type' => PurchaseRequest::class, 'statusable_id' => $request->id, 'field' => 'status_id', 'to_status_id' => $status->id]);
            StatusHistory::whereKey($row->id)->update(['created_at' => now()->addHour()]);
        }
        foreach (range(1, 12) as $i) {
            activity(AuditChanges::LOG_NAME)->performedOn($request)->causedBy($user)->event('updated')
                ->withProperties(['attributes' => ['notes' => "n{$i}"], 'old' => ['notes' => 'x']])->log('updated');
        }

        $who = array_column(app(SearchService::class)->history('purchaseRequest', $request->id)['rows'], 'who');

        $this->assertSame(array_merge(array_fill(0, 3, __('resources/general/strings.audit.system')), array_fill(0, 7, $user->name)), $who);
    }

    public function test_history_skips_audit_rows_without_activity_permission_and_uses_only_audit_when_the_model_has_no_status_history(): void
    {
        $user = $this->actingAsUserWithPermissions(['purchase_request.view', 'proforma_invoice.view']);
        $request = PurchaseRequest::factory()->create();
        $invoice = ProformaInvoice::factory()->create();
        $status = Status::factory()->create();
        StatusHistory::where('statusable_id', $request->id)->where('statusable_type', PurchaseRequest::class)->delete();
        StatusHistory::create(['statusable_type' => PurchaseRequest::class, 'statusable_id' => $request->id, 'field' => 'status_id', 'to_status_id' => $status->id]);
        foreach ([$request, $invoice] as $record) {
            activity(AuditChanges::LOG_NAME)->performedOn($record)->causedBy($user)->event('updated')->withProperties(['attributes' => ['notes' => 'n'], 'old' => ['notes' => 'x']])->log('updated');
        }

        $this->assertSame([__('resources/general/strings.audit.system')], array_column(app(SearchService::class)->history('purchaseRequest', $request->id)['rows'], 'who'));
        $this->assertSame([], app(SearchService::class)->history('proformaInvoice', $invoice->id)['rows']);

        $this->actingAsUserWithPermissions(['proforma_invoice.view', 'activity.view']);
        $this->assertNotEmpty(app(SearchService::class)->history('proformaInvoice', $invoice->id)['rows']);
    }

    public function test_chain_and_search_stay_within_their_query_budgets_on_branched_data(): void
    {
        $this->viewer([
            'bank_profile.view', 'payment.view', 'shipment.view', 'custom.view', 'activity.view',
            'company.view', 'bank.view', 'currency.view', 'product.view', 'category.view', 'status.view',
        ]);
        $t = $this->token();
        $request = PurchaseRequest::factory()->create();
        $invoice = ProformaInvoice::factory()->create();
        $purchase = $this->made(PurchaseOrder::class, ['po_number' => "ZPO-{$t}"]);
        $order = RegisteredOrder::factory()->create();
        $invoice->purchaseRequests()->attach($request->id);
        $invoice->purchaseOrders()->attach($purchase->id);
        $purchase->purchaseRequests()->attach($request->id);
        $purchase->registeredOrders()->attach($order->id);
        $order->proformaInvoices()->attach(ProformaInvoice::factory()->create()->id);
        $viaEav = PurchaseRequest::factory()->create();
        EntityAttribute::create(['entity_type' => PurchaseRequest::class, 'entity_id' => $viaEav->id, 'key' => 'ref', 'value' => "ZPO-{$t}"]);

        DB::enableQueryLog();
        app(SearchService::class)->chain('purchaseRequest', $request->id);
        $chainQueries = count(DB::getQueryLog());
        DB::flushQueryLog();
        app(SearchService::class)->search("ZPO-{$t}");
        $searchQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(31, $chainQueries);
        $this->assertLessThanOrEqual(39, $searchQueries);
    }

    public function test_history_is_capped_at_ten_rows_of_the_audit_log_when_visible(): void
    {
        $user = $this->actingAsUserWithPermissions(['purchase_request.view', 'activity.view']);
        $request = PurchaseRequest::factory()->create();
        foreach (range(1, 12) as $i) {
            activity(AuditChanges::LOG_NAME)->performedOn($request)->causedBy($user)->event('updated')
                ->withProperties(['attributes' => ['notes' => "n{$i}"], 'old' => ['notes' => 'x']])->log('updated');
        }

        $rows = app(SearchService::class)->history('purchaseRequest', $request->id)['rows'];

        $this->assertCount(10, $rows);
        $this->assertSame(['at', 'who', 'text'], array_keys($rows[0]));
        $this->assertSame($user->name, $rows[0]['who']);
    }

    public function test_history_falls_back_to_status_history_and_answers_empty_without_view_permission(): void
    {
        $user = $this->actingAsUserWithPermissions(['purchase_request.view']);
        $request = PurchaseRequest::factory()->create();
        $status = Status::factory()->create();
        StatusHistory::where('statusable_id', $request->id)->where('statusable_type', PurchaseRequest::class)->delete();
        foreach (range(1, 12) as $i) {
            StatusHistory::create(['statusable_type' => PurchaseRequest::class, 'statusable_id' => $request->id, 'field' => 'status_id', 'to_status_id' => $status->id, 'user_id' => $user->id]);
        }

        $this->assertCount(10, app(SearchService::class)->history('purchaseRequest', $request->id)['rows']);

        $this->actingAsUserWithPermissions(['payment.view']);
        $this->assertSame(['rows' => []], app(SearchService::class)->history('purchaseRequest', $request->id));
        $this->assertSame(['rows' => []], app(SearchService::class)->history('notAType', 1));
    }

    public function test_attach_of_an_ineligible_status_is_422_but_detach_of_an_existing_link_is_allowed(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'purchase_request.view']);
        $order = RegisteredOrder::factory()->create();
        $request = PurchaseRequest::factory()->create(['status_id' => $this->requestStatus('Declined')->id]);
        $service = app(SearchLinkService::class);

        $this->assertSame(422, $service->link('attach', $order->id, 'purchaseRequest', $request->id)['status']);
        $this->assertFalse($order->purchaseRequests()->exists());

        $order->purchaseRequests()->attach($request->id);
        $this->assertTrue($service->link('detach', $order->id, 'purchaseRequest', $request->id)['body']['changed']);
    }

    public function test_attach_of_an_already_linked_record_stays_a_no_op_after_it_leaves_the_eligible_status(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'purchase_order.view']);
        $order = RegisteredOrder::factory()->create();
        $status = Status::factory()->create([
            'type' => PurchaseOrder::TYPE_PURCHASE_ORDER,
            'english_type' => PurchaseOrder::TYPE_PURCHASE_ORDER,
            'english_name' => 'Cancelled',
        ]);
        $purchase = PurchaseOrder::factory()->create(['status_id' => $status->id]);
        $order->purchaseOrders()->attach($purchase->id);

        $this->assertSame(['status' => 200, 'body' => ['ok' => true, 'changed' => false]], app(SearchLinkService::class)->link('attach', $order->id, 'purchaseOrder', $purchase->id));
    }

    public function test_chain_shows_the_attached_record_as_direct_and_drops_it_after_detach(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'purchase_request.view']);
        $order = RegisteredOrder::factory()->create();
        $request = PurchaseRequest::factory()->create(['status_id' => $this->requestStatus('Authorized')->id]);
        $service = app(SearchLinkService::class);

        $service->link('attach', $order->id, 'purchaseRequest', $request->id);
        $records = collect(app(SearchService::class)->chain('registeredOrder', $order->id)['chain'])->keyBy('key')['purchaseRequest']['records'];
        $this->assertSame([$request->id], array_column($records, 'id'));
        $this->assertSame('direct', $records[0]['tag']);

        $service->link('detach', $order->id, 'purchaseRequest', $request->id);
        $this->assertSame([], collect(app(SearchService::class)->chain('registeredOrder', $order->id)['chain'])->keyBy('key')['purchaseRequest']['records']);
    }

    public function test_chain_exposes_the_link_statuses_map_only_when_linking_is_possible(): void
    {
        $order = RegisteredOrder::factory()->create();
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'purchase_request.view']);

        $this->assertSame(
            ['purchaseRequest' => ['Authorized', 'Conditional'], 'proformaInvoice' => [], 'purchaseOrder' => ['Approved']],
            app(SearchService::class)->chain('registeredOrder', $order->id)['link_statuses']
        );

        $labels = app(SearchService::class)->chain('registeredOrder', $order->id)['link_status_labels'];
        $this->assertEmpty(array_diff(array_keys($labels), ['Authorized', 'Conditional', 'Approved']));

        $this->actingAsUserWithPermissions(['registered_order.view']);
        $this->assertSame([], app(SearchService::class)->chain('registeredOrder', $order->id)['link_statuses']);
        $this->assertSame([], app(SearchService::class)->chain('registeredOrder', $order->id)['link_status_labels']);
    }

    public function test_view_types_follow_the_users_view_permissions(): void
    {
        $this->actingAsUserWithPermissions(['purchase_order.view', 'proforma_invoice.view']);

        $this->assertSame(['proformaInvoice', 'purchaseOrder'], SearchLinkService::viewableTypes());
    }

    public function test_attach_then_detach_round_trips_with_audit_entries_and_the_causer(): void
    {
        $user = $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'purchase_request.view']);
        $order = RegisteredOrder::factory()->create();
        $request = PurchaseRequest::factory()->create(['status_id' => $this->requestStatus('Conditional')->id]);
        $service = app(SearchLinkService::class);

        $attached = $service->link('attach', $order->id, 'purchaseRequest', $request->id);
        $this->assertSame(['status' => 200, 'body' => ['ok' => true, 'changed' => true]], $attached);
        $this->assertSame(1, $order->purchaseRequests()->whereKey($request->id)->count());

        $entry = $order->activities()->inLog(AuditChanges::LOG_NAME)->latest('id')->first();
        $this->assertSame($request->pr_number, $entry->properties['attributes']['purchase_requests']);
        $this->assertSame($user->id, $entry->causer_id);

        $this->assertSame(['status' => 200, 'body' => ['ok' => true, 'changed' => false]], $service->link('attach', $order->id, 'purchaseRequest', $request->id));
        $this->assertSame(1, $order->activities()->inLog(AuditChanges::LOG_NAME)->where('properties->attributes->purchase_requests', $request->pr_number)->count());

        $this->assertTrue($service->link('detach', $order->id, 'purchaseRequest', $request->id)['body']['changed']);
        $this->assertFalse($order->purchaseRequests()->exists());
        $detached = $order->activities()->inLog(AuditChanges::LOG_NAME)->latest('id')->first();
        $this->assertSame($request->pr_number, $detached->properties['old']['purchase_requests']);
        $this->assertNull($detached->properties['attributes']['purchase_requests']);
        $this->assertFalse($service->link('detach', $order->id, 'purchaseRequest', $request->id)['body']['changed']);
    }

    public function test_statuses_for_permission_missing_record_and_invalid_input(): void
    {
        $order = RegisteredOrder::factory()->create();
        $request = PurchaseRequest::factory()->create();
        $service = app(SearchLinkService::class);

        $this->actingAsUserWithPermissions(['purchase_request.view']);
        $this->assertSame(403, $service->link('attach', $order->id, 'purchaseRequest', $request->id)['status']);

        $this->actingAsUserWithPermissions(['registered_order.edit', 'purchase_request.view']);
        $this->assertSame(403, $service->link('attach', $order->id, 'purchaseRequest', $request->id)['status']);

        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'purchase_request.view']);
        $this->assertSame(404, $service->link('attach', $order->id, 'purchaseRequest', 999999999)['status']);
        $this->assertSame(404, $service->link('attach', 999999999, 'purchaseRequest', $request->id)['status']);
        $this->assertSame(422, $service->link('merge', $order->id, 'purchaseRequest', $request->id)['status']);
        $this->assertSame(422, $service->link('attach', $order->id, 'shipment', $request->id)['status']);
        $this->assertFalse($order->purchaseRequests()->exists());
    }

    private function auditUser(): void
    {
        $this->actingAsUserWithPermissions([
            'registered_order.view', 'registered_order.edit', 'purchase_request.view', 'proforma_invoice.view', 'purchase_order.view',
        ]);
    }

    private function auditRow(array $result, string $type, int $id): ?array
    {
        return collect($result['rows'])->first(fn ($row) => $row['type'] === $type && $row['id'] === $id);
    }

    public function test_audit_indirect_lists_only_records_without_a_direct_link_to_the_order(): void
    {
        $this->auditUser();
        $token = strtoupper(uniqid());
        $order = RegisteredOrder::factory()->create();
        $request = PurchaseRequest::factory()->create();
        $direct = ProformaInvoice::factory()->create(['invoice_no' => "AUDDIR{$token}"]);
        $indirect = ProformaInvoice::factory()->create(['invoice_no' => "AUDIND{$token}"]);
        $order->purchaseRequests()->attach($request->id);
        $order->proformaInvoices()->attach($direct->id);
        $direct->purchaseRequests()->attach($request->id);
        $indirect->purchaseRequests()->attach($request->id);

        $row = $this->auditRow(app(SearchService::class)->audit('indirect'), 'registeredOrder', $order->id);

        $this->assertNotNull($row);
        $this->assertSame([$indirect->id], array_column($row['records'], 'id'));
        $this->assertSame('proformaInvoice', $row['records'][0]['type']);
        $this->assertSame($indirect->fresh()->formatted_name_without_date, $row['records'][0]['name']);
        $this->assertSame(0, $row['more']);
        $this->assertArrayNotHasKey('detail', $row);
    }

    public function test_audit_indirect_skips_records_attached_to_a_different_live_order(): void
    {
        $this->auditUser();
        $token = strtoupper(uniqid());
        [$orderA, $orderB] = [RegisteredOrder::factory()->create(), RegisteredOrder::factory()->create()];
        $order = PurchaseOrder::factory()->create(['po_number' => "AUDPO{$token}"]);
        $foreign = ProformaInvoice::factory()->create(['invoice_no' => "AUDFOR{$token}"]);
        $free = ProformaInvoice::factory()->create(['invoice_no' => "AUDFREE{$token}"]);
        $orderA->purchaseOrders()->attach($order->id);
        $orderB->proformaInvoices()->attach($foreign->id);
        $foreign->purchaseOrders()->attach($order->id);
        $free->purchaseOrders()->attach($order->id);

        $result = app(SearchService::class)->audit('indirect');

        $this->assertSame([$free->id], array_column($this->auditRow($result, 'registeredOrder', $orderA->id)['records'], 'id'));
        $this->assertNull($this->auditRow($result, 'registeredOrder', $orderB->id));
    }

    public function test_audit_caps_the_records_per_order_and_reports_the_overflow(): void
    {
        $this->auditUser();
        $order = RegisteredOrder::factory()->create();
        $request = PurchaseRequest::factory()->create();
        $order->purchaseRequests()->attach($request->id);
        $invoices = ProformaInvoice::factory()->count(5)->create();
        $request->proformaInvoices()->attach($invoices->pluck('id')->all());
        $auditor = (new SearchAuditor(new SearchRegistry))->withDetailCap(3);

        $row = $this->auditRow($auditor->run('indirect'), 'registeredOrder', $order->id);

        $this->assertSame(SearchAuditor::ROW_CAP, SearchAuditor::DETAIL_CAP);
        $this->assertCount(3, $row['records']);
        $this->assertSame(2, $row['more']);
        $this->assertSame(SearchAuditor::ROW_CAP, app(SearchService::class)->audit('indirect')['limit']);
        $this->assertArrayNotHasKey('url', $row['records'][0]);
    }

    public function test_audit_orphans_carry_a_created_date_and_a_register_link_only_when_permitted(): void
    {
        $this->auditUser();
        $orphan = PurchaseRequest::factory()->create();

        $row = $this->auditRow(app(SearchService::class)->audit('orphan'), 'purchaseRequest', $orphan->id);

        $this->assertNotEmpty($row['created']);
        $this->assertNull($row['register_url']);

        $this->actingAsUserWithPermissions([
            'registered_order.view', 'registered_order.edit', 'registered_order.create', 'purchase_request.view',
        ]);
        $row = $this->auditRow(app(SearchService::class)->audit('orphan'), 'purchaseRequest', $orphan->id);

        $this->assertStringContainsString('purchase_request_id='.$orphan->id, $row['register_url']);
    }

    public function test_audit_orphan_follows_the_same_reach_as_the_chain(): void
    {
        $this->auditUser();
        $order = RegisteredOrder::factory()->create();
        $unlinked = PurchaseRequest::factory()->create();
        $near = PurchaseRequest::factory()->create();
        $far = PurchaseRequest::factory()->create();
        [$nearInvoice, $farInvoice] = [ProformaInvoice::factory()->create(), ProformaInvoice::factory()->create()];
        [$nearOrder, $farOrder, $farEnd] = [PurchaseOrder::factory()->create(), PurchaseOrder::factory()->create(), PurchaseRequest::factory()->create()];

        $nearInvoice->purchaseRequests()->attach($near->id);
        $nearInvoice->purchaseOrders()->attach($nearOrder->id);
        $order->purchaseOrders()->attach($nearOrder->id);

        $farInvoice->purchaseRequests()->attach($far->id);
        $farInvoice->purchaseOrders()->attach($farOrder->id);
        $farOrder->purchaseRequests()->attach($farEnd->id);
        $order->purchaseRequests()->attach($farEnd->id);

        $result = app(SearchService::class)->audit('orphan');

        $this->assertNotNull($this->auditRow($result, 'purchaseRequest', $unlinked->id));
        $this->assertNotEmpty($this->auditRow($result, 'purchaseRequest', $unlinked->id)['url']);
        $this->assertNull($this->auditRow($result, 'purchaseRequest', $near->id));
        $this->assertNotNull($this->auditRow($result, 'purchaseRequest', $far->id));
        $this->assertNull($this->auditRow($result, 'purchaseRequest', $farEnd->id));
    }

    public function test_audit_reports_unavailable_when_no_covered_type_is_viewable(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit']);

        $result = app(SearchService::class)->audit('orphan');

        $this->assertTrue($result['unavailable']);
        $this->assertSame([], $result['rows']);
        $this->assertTrue(app(SearchService::class)->audit('mismatch')['unavailable']);
    }

    public function test_audit_segment_lookahead_distinguishes_an_exactly_full_segment_from_more_records(): void
    {
        Schema::create('audit_probe', function ($table) {
            $table->temporary();
            $table->unsignedBigInteger('id')->primary();
        });
        $probe = new class extends Model
        {
            protected $table = 'audit_probe';

            public $timestamps = false;
        };
        $method = new \ReflectionMethod(SearchAuditor::class, 'segmentIds');
        $auditor = (new SearchAuditor(new SearchRegistry))->withSegment(2);

        DB::table('audit_probe')->insert([['id' => 1], ['id' => 2]]);
        $cursor = null;
        $args = [get_class($probe), &$cursor];
        $this->assertSame([[2, 1], false], $method->invokeArgs($auditor, $args));

        DB::table('audit_probe')->insert([['id' => 3]]);
        $cursor = null;
        $args = [get_class($probe), &$cursor];
        $this->assertSame([[3, 2], true], $method->invokeArgs($auditor, $args));
        $this->assertSame(2, $cursor);
    }

    public function test_audit_orphan_reads_every_type_before_applying_the_cap(): void
    {
        $this->auditUser();
        PurchaseRequest::factory()->count(51)->create();
        $newest = PurchaseOrder::factory()->create(['created_at' => now()->addDay()]);

        $result = app(SearchService::class)->audit('orphan');

        $this->assertNotNull($this->auditRow($result, 'purchaseOrder', $newest->id));
    }

    public function test_audit_mismatch_flags_only_records_whose_compared_fields_differ(): void
    {
        $this->auditUser();
        $order = RegisteredOrder::factory()->create();
        RegisteredOrder::whereKey($order->id)->update(['contract_no' => 'CT-100']);
        $same = ['seller_id' => $order->seller_id, 'buyer_id' => $order->buyer_id, 'main_currency_id' => $order->currency_id];
        $bad = ProformaInvoice::factory()->create($same + ['contract_no' => 'CT-200', 'invoice_no' => 'AUD-BAD-'.uniqid()]);
        $good = ProformaInvoice::factory()->create($same + ['contract_no' => 'ct 100', 'invoice_no' => 'AUD-OK-'.uniqid()]);
        $order->proformaInvoices()->attach([$bad->id, $good->id]);

        $row = $this->auditRow(app(SearchService::class)->audit('mismatch'), 'registeredOrder', $order->id);

        $this->assertNotNull($row);
        $this->assertSame([$bad->id], array_column($row['records'], 'id'));
        $this->assertSame([__('dashboard/strings.search_audit_kind_contract')], $row['records'][0]['kinds']);
        $this->assertSame(
            [__('dashboard/strings.search_audit_difference', [
                'field' => __('dashboard/strings.search_audit_kind_contract'),
                'record' => 'CT-200',
                'order' => 'CT-100',
            ])],
            $row['records'][0]['diffs']
        );
        $this->assertNotEmpty($row['created']);
        $this->assertSame('CT-200', $row['records'][0]['contract']);
        $this->assertSame($bad->fresh()->formatted_name_without_date, $row['records'][0]['name']);
        $this->assertSame('CT-100', $row['contract']);
        $this->assertSame($order->fresh()->formatted_name_without_date, $row['name']);
    }

    public function test_audit_mismatch_diffs_show_company_and_currency_names_not_ids(): void
    {
        $this->auditUser();
        $order = RegisteredOrder::factory()->create();
        $seller = Company::factory()->create(['name' => 'Seller Alpha', 'english_name' => 'Seller Alpha']);
        $currency = Currency::factory()->create(['name' => 'Coin Beta', 'english_name' => 'Coin Beta']);
        $invoice = ProformaInvoice::factory()->create([
            'seller_id' => $seller->id, 'main_currency_id' => $currency->id, 'invoice_no' => 'AUD-NAME-'.uniqid(),
        ]);
        $order->proformaInvoices()->attach($invoice->id);

        $row = $this->auditRow(app(SearchService::class)->audit('mismatch'), 'registeredOrder', $order->id);
        $diffs = implode(' | ', $row['records'][0]['diffs']);

        $this->assertStringContainsString('Seller Alpha', $diffs);
        $this->assertStringContainsString('Coin Beta', $diffs);
        $this->assertStringContainsString(Company::find($order->seller_id)->localized_name, $diffs);
        $this->assertStringNotContainsString("#{$seller->id}", $diffs);
        $this->assertStringNotContainsString("#{$currency->id}", $diffs);
    }

    public function test_audit_rows_carry_the_contract_only_when_the_record_has_one(): void
    {
        $this->auditUser();
        $withContract = RegisteredOrder::factory()->create();
        $request = PurchaseRequest::factory()->create();
        $invoice = ProformaInvoice::factory()->create();
        $invoice->purchaseRequests()->attach($request->id);
        $withContract->purchaseRequests()->attach($request->id);
        $orphan = PurchaseRequest::factory()->create();

        $result = app(SearchService::class)->audit('indirect');
        $row = $this->auditRow($result, 'registeredOrder', $withContract->id);

        $this->assertSame($withContract->fresh()->contract_no, $row['contract']);
        $this->assertNull($this->auditRow(app(SearchService::class)->audit('orphan'), 'purchaseRequest', $orphan->id)['contract']);
        $cfg = (new SearchRegistry)->all()['registeredOrder'];
        $this->assertSame($cfg['label'], $row['label']);
        $this->assertSame($cfg['icon'], $row['icon']);
        $this->assertSame($cfg['color'], $row['color']);
        $this->assertSame(SearchRegistry::THEME[$cfg['color']], $row['theme']);
        $this->assertArrayHasKey('status', $row);
        $this->assertArrayHasKey('status_en', $row);
        $this->assertArrayNotHasKey('_status', $row);
    }

    public function test_audit_caps_rows_at_the_row_cap_and_flags_truncation(): void
    {
        $this->auditUser();
        PurchaseRequest::factory()->count(SearchAuditor::ROW_CAP + 1)->create();

        $result = app(SearchService::class)->audit('orphan');

        $this->assertCount(SearchAuditor::ROW_CAP, $result['rows']);
        $this->assertTrue($result['capped']);
        $this->assertTrue($result['truncated']);
    }

    public function test_audit_distinguishes_a_spent_scan_budget_from_a_capped_list(): void
    {
        $this->auditUser();
        PurchaseRequest::factory()->count(SearchAuditor::MAX_SEGMENTS + 2)->create();

        $result = (new SearchAuditor(new SearchRegistry))->withSegment(1)->run('orphan');

        $this->assertFalse($result['capped']);
        $this->assertTrue($result['window_ended']);
        $this->assertTrue($result['truncated']);
        $this->assertLessThanOrEqual(SearchAuditor::MAX_SEGMENTS, count($result['rows']));
    }

    public function test_audit_orphans_are_listed_newest_first(): void
    {
        $this->auditUser();
        $older = PurchaseRequest::factory()->create(['created_at' => now()->subMinutes(2)]);
        $newer = PurchaseRequest::factory()->create();

        $ids = array_column(app(SearchService::class)->audit('orphan')['rows'], 'id');

        $this->assertLessThan(array_search($older->id, $ids), array_search($newer->id, $ids));
    }

    public function test_audit_reports_which_types_it_actually_checked(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'purchase_request.view']);

        $this->assertSame(
            [__('resources/purchaseRequest/strings.general.model_label')],
            app(SearchService::class)->audit('orphan')['checked']
        );
    }

    public function test_audit_scans_segment_by_segment_within_a_bounded_query_count(): void
    {
        $this->auditUser();
        $orphans = PurchaseRequest::factory()->count(5)->create();
        $auditor = (new SearchAuditor(new SearchRegistry))->withSegment(2);

        DB::enableQueryLog();
        $result = $auditor->run('orphan');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        foreach ($orphans as $orphan) {
            $this->assertNotNull($this->auditRow($result, 'purchaseRequest', $orphan->id));
        }
        $this->assertLessThanOrEqual(SearchAuditor::MAX_SEGMENTS * 7 + 5, $queries);

        foreach (['mismatch' => 13, 'indirect' => 17] as $check => $perSegment) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            (new SearchAuditor(new SearchRegistry))->run($check);
            $this->assertLessThanOrEqual(SearchAuditor::MAX_SEGMENTS * $perSegment + 5, count(DB::getQueryLog()), $check);
            DB::disableQueryLog();
        }
    }

    public function test_audit_is_gated_and_unknown_checks_are_empty(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view', 'purchase_request.view']);
        $this->assertNull(app(SearchService::class)->audit('orphan'));

        $this->actingAsUserWithPermissions(['registered_order.edit', 'purchase_request.view']);
        $this->assertNull(app(SearchService::class)->audit('orphan'));

        $this->auditUser();
        $this->assertEquals(
            ['check' => 'nope', 'limit' => SearchAuditor::ROW_CAP, 'checked' => [], 'rows' => [], 'capped' => false, 'window_ended' => false, 'truncated' => false, 'unavailable' => false],
            app(SearchService::class)->audit('nope')
        );
    }
}
