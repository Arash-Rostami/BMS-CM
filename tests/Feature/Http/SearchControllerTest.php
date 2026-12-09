<?php

namespace Tests\Feature\Http;

use App\Models\Permission;
use App\Models\ProformaInvoice;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\RegisteredOrder;
use App\Models\Role;
use App\Models\Status;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SearchControllerTest extends TestCase
{
    private const EMPTY_CHAIN = ['anchor' => null, 'chain' => []];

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

        $role = Role::create(['name' => 'search_controller_test_role_'.uniqid(), 'guard_name' => 'web']);
        foreach ($permissionNames as $permissionName) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permissionName, 'guard_name' => 'web']));
        }
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($user);

        return $user;
    }

    private function request(string $number): PurchaseRequest
    {
        $request = PurchaseRequest::factory()->create();
        PurchaseRequest::whereKey($request->id)->update(['pr_number' => $number]);

        return $request;
    }

    public function test_both_endpoints_require_a_signed_in_user(): void
    {
        $this->getJson(route('search.spotlight', ['q' => 'anything']))->assertUnauthorized();
        $this->getJson(route('search.chain', ['type' => 'purchaseRequest', 'id' => 1]))->assertUnauthorized();
    }

    #[DataProvider('shortTerms')]
    public function test_spotlight_answers_the_empty_shape_without_searching_for_a_missing_or_one_character_term(array $query): void
    {
        $this->actingAsUserWithPermissions(['purchase_request.view']);
        $this->request('A');

        $this->getJson(route('search.spotlight', $query))
            ->assertOk()
            ->assertJsonPath('results', [])
            ->assertJsonPath('by_user', null)
            ->assertJsonCount(8, 'breadcrumb')
            ->assertJsonPath('breadcrumb.purchaseRequest.state', 'upcoming');
    }

    public static function shortTerms(): array
    {
        return ['missing' => [[]], 'empty' => [['q' => '']], 'one char' => [['q' => 'A']], 'padded one char' => [['q' => '  A  ']], 'spaces' => [['q' => '   ']]];
    }

    public function test_spotlight_finds_a_viewable_record_by_identifier_and_trims_the_term(): void
    {
        $this->actingAsUserWithPermissions(['purchase_request.view']);
        $term = 'HTTP'.strtoupper(uniqid());
        $request = $this->request($term);

        $this->getJson(route('search.spotlight', ['q' => "  {$term}  "]))
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.type', 'purchaseRequest')
            ->assertJsonPath('results.0.id', $request->id)
            ->assertJsonPath('breadcrumb.purchaseRequest.state', 'completed');
    }

    public function test_spotlight_returns_nothing_for_a_module_the_user_cannot_view(): void
    {
        $this->actingAsUserWithPermissions(['payment.view']);
        $term = 'HTTP'.strtoupper(uniqid());
        $this->request($term);

        $this->getJson(route('search.spotlight', ['q' => $term]))
            ->assertOk()
            ->assertJsonPath('results', []);
    }

    public function test_spotlight_treats_like_wildcards_literally(): void
    {
        $this->actingAsUserWithPermissions(['purchase_request.view']);
        $prefix = 'HPW'.strtoupper(uniqid());
        $literal = $this->request("{$prefix}%X");
        $this->request("{$prefix}ZX");

        $this->getJson(route('search.spotlight', ['q' => "{$prefix}%X"]))
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.id', $literal->id);
    }

    public function test_spotlight_matches_nothing_for_a_pure_wildcard_term(): void
    {
        $this->actingAsUserWithPermissions(['purchase_request.view']);
        $this->request('HPW'.strtoupper(uniqid()).'ZX');

        $this->getJson(route('search.spotlight', ['q' => '%%']))
            ->assertOk()
            ->assertJsonPath('results', []);
    }

    private function purchaseOrder(string $number, string $statusName): PurchaseOrder
    {
        $status = Status::factory()->create([
            'type' => PurchaseOrder::TYPE_PURCHASE_ORDER,
            'english_type' => PurchaseOrder::TYPE_PURCHASE_ORDER,
            'english_name' => $statusName,
        ]);
        $order = PurchaseOrder::factory()->create(['status_id' => $status->id]);
        PurchaseOrder::whereKey($order->id)->update(['po_number' => $number]);

        return $order;
    }

    public function test_spotlight_with_a_linkable_type_spends_the_limit_on_eligible_records_only(): void
    {
        $this->actingAsUserWithPermissions(['purchase_order.view', 'purchase_request.view']);
        $prefix = 'ELG'.strtoupper(uniqid());
        foreach (range(1, 7) as $i) {
            $this->purchaseOrder("{$prefix}D{$i}", 'Draft');
        }
        $approved = $this->purchaseOrder("{$prefix}A", 'Approved');
        $this->request("{$prefix}R");

        $this->getJson(route('search.spotlight', ['q' => $prefix, 'type' => 'purchaseOrder']))
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.id', $approved->id)
            ->assertJsonPath('results.0.type', 'purchaseOrder');
    }

    public function test_spotlight_ignores_an_invalid_type_filter(): void
    {
        $this->actingAsUserWithPermissions(['purchase_request.view']);
        $term = 'HTTP'.strtoupper(uniqid());
        $request = $this->request($term);

        $this->getJson(route('search.spotlight', ['q' => $term, 'type' => 'shipment']))
            ->assertOk()
            ->assertJsonPath('results.0.id', $request->id);
    }

    public function test_spotlight_survives_a_non_string_term_without_a_server_error(): void
    {
        $this->actingAsUserWithPermissions(['purchase_request.view']);

        $this->getJson(route('search.spotlight').'?q[]=abc')->assertOk();
    }

    #[DataProvider('invalidChainParameters')]
    public function test_chain_answers_the_empty_shape_for_missing_or_invalid_parameters(array $query): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view']);

        $this->getJson(route('search.chain', $query))->assertOk()->assertExactJson(self::EMPTY_CHAIN);
    }

    public static function invalidChainParameters(): array
    {
        return [
            'nothing' => [[]],
            'type only' => [['type' => 'registeredOrder']],
            'id only' => [['id' => 5]],
            'blank type' => [['type' => '', 'id' => 5]],
            'zero id' => [['type' => 'registeredOrder', 'id' => 0]],
            'negative id' => [['type' => 'registeredOrder', 'id' => -3]],
            'text id' => [['type' => 'registeredOrder', 'id' => 'abc']],
            'decimal id' => [['type' => 'registeredOrder', 'id' => '1.5']],
            'exponent id' => [['type' => 'registeredOrder', 'id' => '1e3']],
            'huge id' => [['type' => 'registeredOrder', 'id' => '99999999999999999999']],
            'array type' => [['type' => ['x'], 'id' => 5]],
        ];
    }

    public function test_spotlight_survives_a_very_long_term(): void
    {
        $this->actingAsUserWithPermissions(['purchase_request.view']);

        $this->getJson(route('search.spotlight', ['q' => str_repeat('a', 5000)]))->assertOk()->assertJsonPath('results', []);
    }

    public function test_history_requires_a_signed_in_user(): void
    {
        $this->getJson(route('search.history', ['type' => 'purchaseRequest', 'id' => 1]))->assertUnauthorized();
    }

    #[DataProvider('invalidChainParameters')]
    public function test_history_answers_empty_rows_for_missing_or_invalid_parameters(array $query): void
    {
        $this->actingAsUserWithPermissions(['purchase_request.view']);

        $this->getJson(route('search.history', $query))->assertOk()->assertExactJson(['rows' => []]);
    }

    public function test_history_answers_empty_rows_for_an_unknown_type(): void
    {
        $this->actingAsUserWithPermissions(['purchase_request.view']);

        $this->getJson(route('search.history', ['type' => 'notAType', 'id' => 1]))->assertOk()->assertExactJson(['rows' => []]);
    }

    public function test_chain_answers_the_empty_shape_for_an_unknown_type(): void
    {
        $order = RegisteredOrder::factory()->create();
        $this->actingAsUserWithPermissions(['registered_order.view']);

        $this->getJson(route('search.chain', ['type' => 'notAType', 'id' => $order->id]))->assertOk()->assertExactJson(self::EMPTY_CHAIN);
    }

    public function test_chain_answers_the_empty_shape_for_a_missing_record(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view']);

        $this->getJson(route('search.chain', ['type' => 'registeredOrder', 'id' => 999999999]))->assertOk()->assertExactJson(self::EMPTY_CHAIN);
    }

    public function test_chain_answers_the_empty_shape_when_the_user_cannot_view_the_anchor_module(): void
    {
        $order = RegisteredOrder::factory()->create();
        $this->actingAsUserWithPermissions(['payment.view']);

        $this->getJson(route('search.chain', ['type' => 'registeredOrder', 'id' => $order->id]))->assertOk()->assertExactJson(self::EMPTY_CHAIN);
    }

    public function test_chain_returns_the_pipeline_around_a_viewable_anchor_and_hides_stages_the_user_cannot_view(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view']);
        $order = RegisteredOrder::factory()->create();

        $response = $this->getJson(route('search.chain', ['type' => 'registeredOrder', 'id' => $order->id]))
            ->assertOk()
            ->assertJsonPath('anchor.type', 'registeredOrder')
            ->assertJsonPath('anchor.id', $order->id)
            ->assertJsonStructure(['anchor' => ['details']])
            ->assertJsonCount(8, 'chain');

        $entries = collect($response->json('chain'))->keyBy('key');
        $this->assertTrue($entries['registeredOrder']['attached']);
        $this->assertSame($order->ro_number, $entries['registeredOrder']['records'][0]['identifier']);
        $this->assertSame([], $entries['shipment']['records']);
    }

    private function requestStatus(string $name): Status
    {
        return Status::factory()->create([
            'type' => PurchaseRequest::TYPE_PURCHASE_REQUEST,
            'english_type' => PurchaseRequest::TYPE_PURCHASE_REQUEST,
            'english_name' => $name,
        ]);
    }

    private function link(string $action, RegisteredOrder $order, string $type, int $id): TestResponse
    {
        return $this->postJson(route('search.link'), ['action' => $action, 'ro_id' => $order->id, 'type' => $type, 'id' => $id]);
    }

    public function test_link_requires_a_signed_in_user(): void
    {
        $this->postJson(route('search.link'), [])->assertUnauthorized();
    }

    public function test_attach_answers_changed_true_for_a_new_link(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'purchase_request.view']);
        $order = RegisteredOrder::factory()->create();
        $request = PurchaseRequest::factory()->create(['status_id' => $this->requestStatus('Authorized')->id]);

        $this->link('attach', $order, 'purchaseRequest', $request->id)->assertOk()->assertExactJson(['ok' => true, 'changed' => true]);
    }

    public function test_attach_of_an_ineligible_status_is_rejected_with_422(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'purchase_request.view']);
        $order = RegisteredOrder::factory()->create();
        $request = PurchaseRequest::factory()->create(['status_id' => $this->requestStatus('Declined')->id]);

        $this->link('attach', $order, 'purchaseRequest', $request->id)->assertStatus(422)->assertJsonStructure(['message']);
    }

    public function test_attach_of_an_existing_link_is_idempotent(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'proforma_invoice.view']);
        $order = RegisteredOrder::factory()->create();
        $invoice = ProformaInvoice::factory()->create();
        $order->proformaInvoices()->attach($invoice->id);

        $this->link('attach', $order, 'proformaInvoice', $invoice->id)->assertOk()->assertExactJson(['ok' => true, 'changed' => false]);
    }

    public function test_detach_of_a_missing_link_is_ok(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'purchase_order.view']);
        $order = RegisteredOrder::factory()->create();
        $purchase = PurchaseOrder::factory()->create();

        $this->link('detach', $order, 'purchaseOrder', $purchase->id)->assertOk()->assertExactJson(['ok' => true, 'changed' => false]);
    }

    public function test_detach_answers_changed_true_for_an_existing_link(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'purchase_order.view']);
        $order = RegisteredOrder::factory()->create();
        $purchase = PurchaseOrder::factory()->create();
        $order->purchaseOrders()->attach($purchase->id);

        $this->link('detach', $order, 'purchaseOrder', $purchase->id)->assertOk()->assertExactJson(['ok' => true, 'changed' => true]);
    }

    public function test_link_is_forbidden_without_registered_order_edit_or_type_view(): void
    {
        $order = RegisteredOrder::factory()->create();
        $request = PurchaseRequest::factory()->create();
        $this->actingAsUserWithPermissions(['registered_order.view', 'purchase_request.view']);

        $this->link('attach', $order, 'purchaseRequest', $request->id)->assertForbidden()->assertJsonStructure(['message']);
    }

    public function test_link_is_forbidden_when_the_type_is_not_viewable(): void
    {
        $order = RegisteredOrder::factory()->create();
        $request = PurchaseRequest::factory()->create();
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit']);

        $this->link('attach', $order, 'purchaseRequest', $request->id)->assertForbidden();
    }

    public function test_link_answers_404_for_a_soft_deleted_order(): void
    {
        $order = RegisteredOrder::factory()->create();
        $request = PurchaseRequest::factory()->create();
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'purchase_request.view']);
        $order->delete();

        $this->link('attach', $order, 'purchaseRequest', $request->id)->assertNotFound()->assertJsonStructure(['message']);
    }

    public function test_link_answers_404_for_a_missing_record(): void
    {
        $order = RegisteredOrder::factory()->create();
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'purchase_request.view']);

        $this->link('attach', $order, 'purchaseRequest', 999999999)->assertNotFound();
    }

    #[DataProvider('badLinkInput')]
    public function test_link_rejects_invalid_input_with_422(array $body): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'purchase_request.view']);

        $this->postJson(route('search.link'), $body + ['action' => 'attach', 'ro_id' => 1, 'type' => 'purchaseRequest', 'id' => 1])
            ->assertStatus(422)->assertJsonStructure(['message']);
    }

    public static function badLinkInput(): array
    {
        return [
            'bad action' => [['action' => 'sync']],
            'bad type' => [['type' => 'shipment']],
            'array type' => [['type' => ['x']]],
            'zero id' => [['id' => 0]],
            'decimal id' => [['id' => '1.5']],
            'negative ro' => [['ro_id' => -3]],
            'missing ro' => [['ro_id' => null]],
        ];
    }

    public function test_chain_can_link_is_true_for_an_ro_reference_with_edit_permission(): void
    {
        $order = RegisteredOrder::factory()->create();
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'purchase_request.view']);

        $this->getJson(route('search.chain', ['type' => 'registeredOrder', 'id' => $order->id]))->assertOk()->assertJsonPath('can_link', true)->assertJsonPath('link_types', ['purchaseRequest']);
    }

    public function test_chain_can_link_is_false_when_no_linkable_type_is_viewable(): void
    {
        $order = RegisteredOrder::factory()->create();
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit']);

        $this->getJson(route('search.chain', ['type' => 'registeredOrder', 'id' => $order->id]))->assertOk()->assertJsonPath('can_link', false)->assertJsonPath('link_types', []);
    }

    public function test_chain_can_link_is_false_for_a_non_ro_reference(): void
    {
        $request = PurchaseRequest::factory()->create();
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'purchase_request.view']);

        $this->getJson(route('search.chain', ['type' => 'purchaseRequest', 'id' => $request->id]))->assertOk()->assertJsonPath('can_link', false);
    }

    public function test_chain_can_link_is_false_without_edit_permission(): void
    {
        $order = RegisteredOrder::factory()->create();
        $this->actingAsUserWithPermissions(['registered_order.view']);

        $this->getJson(route('search.chain', ['type' => 'registeredOrder', 'id' => $order->id]))->assertOk()->assertJsonPath('can_link', false);
    }

    public function test_audit_requires_a_signed_in_user(): void
    {
        $this->getJson(route('search.audit', ['check' => 'orphan']))->assertUnauthorized();
    }

    public function test_audit_rejects_an_unknown_or_malformed_check_with_422(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit']);

        $this->getJson(route('search.audit', ['check' => 'nope']))->assertStatus(422);
        $this->getJson(route('search.audit'))->assertStatus(422);
        $this->getJson(route('search.audit', ['check' => ['orphan']]))->assertStatus(422);
    }

    public function test_audit_is_forbidden_without_registered_order_edit(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view', 'purchase_request.view']);

        $this->getJson(route('search.audit', ['check' => 'orphan']))->assertForbidden();
    }

    public function test_audit_returns_the_result_shape_for_an_authorized_user(): void
    {
        $this->actingAsUserWithPermissions(['registered_order.view', 'registered_order.edit', 'purchase_request.view']);
        $request = PurchaseRequest::factory()->create();

        $this->getJson(route('search.audit', ['check' => 'orphan']))
            ->assertOk()
            ->assertJsonPath('check', 'orphan')
            ->assertJsonStructure(['check', 'limit', 'checked', 'rows', 'capped', 'window_ended', 'truncated', 'unavailable'])
            ->assertJsonFragment(['type' => 'purchaseRequest', 'id' => $request->id]);
    }
}
