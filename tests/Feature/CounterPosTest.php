<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CounterPosTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_are_one_short_page_per_topic_and_categories_live_on_food_items(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $root = '/staff/branches/'.$branch->id.'/pos';
        $this->actingAs($owner, 'staff');
        $this->get($root.'/manage')->assertRedirect($root.'/manage/billing');
        $this->get($root.'/manage/billing')->assertOk()->assertSee('Payment methods')->assertDontSee('Void password')->assertDontSee('Thermal paper width');
        $this->get($root.'/manage/printing')->assertOk()->assertSee('Thermal paper width')->assertSee('Receipt layout')->assertDontSee('Payment methods');
        $this->get($root.'/manage/others')->assertOk()->assertSee('Reservation length');
        $this->get($root.'/manage/access')->assertOk()->assertSee('allowed')->assertSee('Save permissions');
        $page = $this->get($root.'/manage/billing')->assertOk();
        $page->assertSee('Printing')->assertSee('Who may do what')->assertSee('Team members')->assertDontSee('#categories', false);

        // a printing change keeps the billing mode and payment methods, and returns to the Printing page
        $mode = DB::table('branches')->where('id', $branch->id)->value('pos_billing_mode');
        $this->from($root.'/manage/printing')->post($root.'/manage/settings', ['mode' => $mode, 'methods' => ['cash'], 'receipt_width' => '58'])->assertRedirect($root.'/manage/printing');
        $this->assertSame(58, (int) DB::table('branches')->where('id', $branch->id)->value('receipt_width'));
        $this->assertSame($mode, DB::table('branches')->where('id', $branch->id)->value('pos_billing_mode'));

        // a new category can be typed while adding a food item
        $category = DB::table('menu_categories')->insertGetId(['restaurant_id' => $tenant->id, 'name' => 'Seed', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->post($root.'/manage/products', ['name' => 'Brownie', 'new_category' => 'Desserts', 'price' => '120.00', 'active' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('Desserts', DB::table('menu_categories')->where('id', DB::table('menu_products')->where('name', 'Brownie')->value('category_id'))->value('name'));
        $this->post($root.'/manage/products', ['name' => 'Nothing', 'price' => '1.00', 'active' => '1'])->assertSessionHasErrors('category_id');
        $this->assertNotNull($category);
    }

    public function test_menu_management_and_pricing_are_scoped_and_bill_snapshots_survive_edits(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $otherBranch = $tenant->branches()->create(['name' => 'Second']);
        $this->grantBranch($tenant, $otherBranch);
        [$foreignTenant, $foreignBranch, $foreignOwner] = $this->fixture('Foreign');
        $this->actingAs($foreignOwner, 'staff');
        $foreignProduct = $this->product($foreignBranch);
        $this->actingAs($owner, 'staff');
        $root = $this->root($branch);
        $product = $this->product($branch);

        $this->get($root.'/manage/items')->assertOk()->assertSee('Flat white');
        $this->get($this->root($otherBranch).'/menu')->assertNotFound();
        $this->post($root.'/manage/availability', ['product_id' => $foreignProduct, 'available' => true])->assertNotFound();
        $owner->branches()->attach($otherBranch, ['restaurant_id' => $tenant->id]);
        $this->getJson($this->root($otherBranch).'/menu')->assertOk()->assertJsonCount(0, 'products');
        $this->post($this->root($otherBranch).'/manage/availability', [
            'product_id' => $product, 'available' => true, 'price' => '9.50',
        ])->assertRedirect();
        $this->getJson($this->root($otherBranch).'/menu?q=flat')->assertOk()->assertJsonPath('products.0.price_minor', 950);
        $this->getJson($root.'/menu')->assertOk()->assertJsonPath('products.0.price_minor', 1250);

        $order = $this->order($product);
        $receipt = $this->postJson($root.'/requests', $order)->assertOk()->json('bill_url');
        $category = DB::table('menu_categories')->where('restaurant_id', $tenant->id)->value('id');
        $this->post($root.'/manage/products', [
            'id' => $product, 'name' => 'Renamed', 'category_id' => $category, 'price' => '20.00', 'active' => false,
        ])->assertRedirect();
        $this->get($receipt)->assertOk()->assertSee('Flat white')->assertSee('12.50')->assertDontSee('Renamed');
        $this->getJson($root.'/menu')->assertOk()->assertJsonCount(0, 'products');
        $this->postJson($root.'/requests', array_replace($order, ['key' => $this->key()]))->assertConflict();
        $this->actingAs($foreignOwner, 'staff')->get($receipt)->assertNotFound();
    }

    public function test_confirming_orders_is_locked_on_phones_but_work_on_tablets_and_computers_and_waiters_collect_on_phones(): void
    {
        [, $branch, $owner] = $this->fixture();
        $this->actingAs($owner, 'staff');
        $root = $this->root($branch);
        $product = $this->product($branch);
        $phone = ['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148'];
        $android = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/120 Mobile Safari/537.36'];
        $tablet = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14; SM-X710) AppleWebKit/537.36 Chrome/120 Safari/537.36'];

        $this->withHeaders($phone)->get($root)->assertForbidden()->assertSee('not available on a phone');
        $this->flushHeaders()->withHeaders($android)->get($root)->assertForbidden();
        $this->flushHeaders()->withHeaders(['Sec-CH-UA-Mobile' => '?1'])->get($root)->assertForbidden();
        $this->flushHeaders()->withHeaders($phone)->postJson($root.'/requests', $this->order($product))->assertForbidden();
        $this->assertSame(0, DB::table('pos_orders')->count());
        $this->flushHeaders()->withHeaders($phone)->get('/staff/branches/'.$branch->id)->assertOk()->assertDontSee('New sale');

        $this->flushHeaders()->withHeaders($phone)->get($root.'?table_visit=1')->assertForbidden()->assertSee('not available on a phone');
        $this->flushHeaders()->withHeaders($tablet)->get($root)->assertOk()->assertSee('phone-lock', false);
        $this->flushHeaders()->get($root)->assertOk();
        $this->withHeaders($tablet)->postJson($root.'/requests', $this->order($product))->assertOk();

        $waiter = $this->staff($owner->restaurant, $branch, 'waiter');
        $this->actingAs($waiter, 'staff')->flushHeaders()->withHeaders($phone)->postJson($root.'/requests', $this->order($product))
            ->assertJsonMissing(['message' => 'Sales are taken on a tablet, computer or POS terminal, not on a phone.']);
    }

    public function test_owner_adds_a_food_item_with_vat_sd_and_service_typed_on_the_item(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $this->actingAs($owner, 'staff');
        $root = $this->root($branch);
        $this->product($branch);
        $category = DB::table('menu_categories')->where('restaurant_id', $tenant->id)->value('id');

        $this->post($root.'/manage/products', ['category_id' => $category, 'name' => 'Club sandwich', 'price' => '100.00', 'active' => 1,
            'vat_rate' => '5', 'vat_mode' => 'excl', 'sd_rate' => '10', 'sd_mode' => 'incl', 'service_rate' => '0', 'service_mode' => 'excl'])->assertRedirectToRoute('staff.pos.items', $branch);
        $id = (int) DB::table('menu_products')->where('name', 'Club sandwich')->value('id');
        $rows = DB::table('product_taxes as pt')->join('tax_rates as r', 'r.id', '=', 'pt.tax_rate_id')->where('pt.product_id', $id)->orderBy('r.kind')->get(['r.kind', 'r.rate_bp', 'pt.inclusive']);
        $this->assertSame([['sd', 1000, 1], ['vat', 500, 0]], $rows->map(fn ($r) => [$r->kind, (int) $r->rate_bp, (int) $r->inclusive])->all());   // 0% service adds nothing

        // a second item at the same VAT reuses the rate; "Not applicable" removes a charge on edit
        $this->post($root.'/manage/products', ['id' => $id, 'category_id' => $category, 'name' => 'Club sandwich', 'price' => '100.00', 'active' => 1,
            'vat_rate' => '5', 'vat_mode' => 'excl', 'sd_rate' => '10', 'sd_mode' => 'none', 'service_rate' => '0', 'service_mode' => 'excl'])->assertRedirect();
        $this->assertSame(1, DB::table('product_taxes')->where('product_id', $id)->count());
        $this->post($root.'/manage/products', ['category_id' => $category, 'name' => 'Tea', 'price' => '20.00', 'active' => 1, 'vat_rate' => '5', 'vat_mode' => 'excl'])->assertRedirect();
        $this->assertSame(1, DB::table('tax_rates')->where('restaurant_id', $tenant->id)->where('kind', 'vat')->count());
        $this->post($root.'/manage/products', ['category_id' => $category, 'name' => 'Bad', 'price' => '20.00', 'active' => 1, 'vat_rate' => '80', 'vat_mode' => 'excl'])->assertSessionHasErrors('vat_rate');

        $this->get($root.'/manage/items')->assertOk()->assertSee('Club sandwich')->assertSee('VAT 5% excl.')->assertSee('Taxes and charges');
        $this->get('/staff/branches/'.$branch->id.'/pos/manage/tax-rates')->assertOk()->assertDontSee('Club sandwich')->assertSee('Add a tax rate');
        $this->get($root.'/manage/items')->assertSee('Food items')->assertSee('Categories')->assertSee('Add category');
    }

    public function test_owner_deletes_a_menu_item_it_leaves_the_menu_and_old_bills_keep_its_name(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $manager = $this->staff($tenant, $branch, 'manager');
        [, $foreignBranch, $foreignOwner] = $this->fixture('Foreign');
        $this->actingAs($foreignOwner, 'staff');
        $foreignProduct = $this->product($foreignBranch);
        $this->actingAs($owner, 'staff');
        $root = $this->root($branch);
        $sold = $this->product($branch);
        $category = DB::table('menu_categories')->where('restaurant_id', $tenant->id)->value('id');
        $this->post($root.'/manage/products', ['category_id' => $category, 'name' => 'Cold brew', 'price' => '9.00', 'active' => true])->assertRedirect();
        $unsold = (int) DB::table('menu_products')->where('restaurant_id', $tenant->id)->where('name', 'Cold brew')->value('id');
        $receipt = $this->postJson($root.'/requests', $this->order($sold))->assertOk()->json('bill_url');

        $this->get($root.'/manage/items')->assertOk()->assertSee('Delete this item?')->assertSee('edit-p'.$unsold, false);
        $this->post($root.'/manage/products/'.$unsold.'/delete')->assertRedirect()->assertSessionHas('status');
        $this->assertSame(0, DB::table('menu_products')->where('id', $unsold)->count());      // never sold: removed completely
        $this->post($root.'/manage/products/'.$sold.'/delete')->assertRedirect()->assertSessionHas('status');
        $this->assertNotNull(DB::table('menu_products')->where('id', $sold)->value('deleted_at'));   // sold: hidden row stays
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'menu.product_deleted']);

        $this->getJson($root.'/menu')->assertOk()->assertJsonCount(0, 'products');
        $this->get($root.'/manage/items')->assertOk()->assertDontSee('Flat white');
        $this->get($receipt)->assertOk()->assertSee('Flat white')->assertSee('12.50');
        $this->post($root.'/manage/availability', ['product_id' => $sold, 'available' => true])->assertNotFound();
        $this->postJson($root.'/requests', array_replace($this->order($sold), ['key' => $this->key()]))->assertStatus(409);

        $this->post($root.'/manage/products/'.$foreignProduct.'/delete')->assertNotFound();
        $this->actingAs($manager, 'staff')->post($root.'/manage/products/'.$sold.'/delete')->assertForbidden();
        $this->get($root.'/manage/items')->assertOk()->assertDontSee('Delete this item?');
    }

    public function test_pay_first_requires_explicit_payment_and_reused_tokens_create_distinct_orders(): void
    {
        [, $branch, $owner] = $this->fixture();
        $this->actingAs($owner, 'staff');
        $product = $this->product($branch);
        $root = $this->root($branch);
        $this->get($root)->assertOk()->assertSee('Confirm &amp; Print Receipt', false)->assertHeader('Cache-Control', 'no-store, private');
        $order = array_replace($this->order($product), ['collection_token' => 'T-7']);
        $this->postJson($root.'/requests', array_replace($order, ['confirmed' => false]))->assertUnprocessable();
        $this->postJson($root.'/requests', array_replace($order, ['method' => 'card']))->assertUnprocessable();
        $this->postJson($root.'/requests', array_replace($order, ['paid_amount' => '12.49']))->assertConflict();
        $this->assertDatabaseCount('pos_orders', 0);
        $this->assertDatabaseCount('pos_payments', 0);

        $response = $this->postJson($root.'/requests', $order)->assertOk()->json();
        $this->postJson($root.'/requests', $order)->assertOk()->assertExactJson($response);
        $this->getJson($root.'/requests/'.$order['key'])->assertOk()->assertExactJson(array_diff_key($response, ['print' => 1]) + ['print' => ['receipt' => null, 'ticket' => null]]);   // a status check never asks for slips to be printed again
        $this->postJson($root.'/requests', array_replace($order, ['collection_token' => 'T-8']))->assertConflict();
        $this->postJson($root.'/requests', array_replace($order, ['key' => $this->key()]))->assertUnprocessable()->assertJsonValidationErrors('token');   // T-7 is still with the first order
        $this->postJson($root.'/requests', array_replace($order, ['key' => $this->key(), 'collection_token' => 'T-9']))->assertOk();
        $this->assertDatabaseCount('pos_bills', 2);
        $this->assertDatabaseCount('pos_payments', 2);
        $this->assertSame(2, DB::table('pos_orders')->whereIn('collection_token', ['T-7', 'T-9'])->where('preparation_status', 'queued')->distinct()->count('number'));
        $this->assertDatabaseHas('pos_bills', ['status' => 'settled', 'simulated' => false, 'settled_total_minor' => 1250]);
    }

    public function test_pay_later_accumulates_orders_then_settles_once_and_blocks_mode_changes_while_open(): void
    {
        [, $branch, $owner] = $this->fixture();
        $this->actingAs($owner, 'staff');
        $product = $this->product($branch);
        $root = $this->root($branch);
        $this->post($root.'/manage/settings', ['mode' => 'pay_later', 'methods' => ['cash', 'card']])->assertRedirect();
        $order = $this->unpaidOrder($product) + ['visit_label' => 'Dine-in', 'discount' => '0.25', 'vat' => '0.10', 'sd' => '0.20', 'service' => '0.05'];
        $order['expected_total'] = '12.60';
        $url = $this->postJson($root.'/requests', $order)->assertOk()->json('bill_url');
        $bill = DB::table('pos_bills')->sole();
        $this->assertNull($bill->settled_at);
        $this->assertDatabaseCount('pos_payments', 0);
        $this->assertDatabaseHas('pos_orders', [
            'bill_id' => $bill->id, 'subtotal_minor' => 1250, 'discount_minor' => 25, 'vat_minor' => 10,
            'sd_minor' => 20, 'service_minor' => 5, 'total_minor' => 1260, 'preparation_status' => 'queued',
        ]);
        $this->get($url)->assertOk()->assertSee('Unpaid bill')->assertSee('12.60');
        $this->postJson($root.'/manage/settings', ['mode' => 'pay_first', 'methods' => ['cash']])->assertUnprocessable();

        $this->postJson($root.'/requests', $this->unpaidOrder($product) + ['bill_id' => $bill->id])->assertOk();
        $this->assertDatabaseCount('pos_bills', 1);
        $this->assertDatabaseCount('pos_orders', 2);
        $this->get($url)->assertOk()->assertSee('25.10');

        $settle = $this->action('settle', $bill->id) + ['confirmed' => true, 'method' => 'card', 'paid_amount' => '25.10'];
        $this->postJson($root.'/requests', $settle)->assertUnprocessable();
        $settle['reference'] = 'card-terminal-4';
        $this->postJson($root.'/requests', array_replace($settle, ['paid_amount' => '12.60']))->assertConflict();
        $this->postJson($root.'/requests', $settle)->assertOk();
        $this->postJson($root.'/requests', $settle)->assertOk();
        $this->postJson($root.'/requests', array_replace($settle, ['key' => $this->key()]))->assertConflict();
        $this->assertDatabaseCount('pos_payments', 1);
        $this->assertDatabaseHas('pos_payments', ['amount_minor' => 2510, 'reference' => 'card-terminal-4', 'kind' => 'payment']);
        $this->assertDatabaseHas('pos_bills', ['status' => 'settled', 'settled_total_minor' => 2510]);
        $this->get($url)->assertOk()->assertSee('Paid order');
        $this->post($root.'/manage/settings', ['mode' => 'pay_first', 'methods' => ['cash']])->assertRedirect();
    }

    public function test_sensitive_actions_require_roles_and_financial_history_is_retained(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $cashier = $this->staff($tenant, $branch, 'cashier');
        $manager = $this->staff($tenant, $branch, 'manager');
        $this->actingAs($owner, 'staff');
        $root = $this->root($branch);
        $product = $this->product($branch);
        $this->post($root.'/manage/settings', ['mode' => 'pay_later', 'methods' => ['cash']])->assertRedirect();
        $this->actingAs($cashier, 'staff');
        $this->get($root.'/manage')->assertForbidden();
        $this->get($root.'/manage/items')->assertForbidden();
        // D8: cashiers may give any discount by default; charges stay manager-only
        $this->postJson($root.'/requests', $this->unpaidOrder($product) + ['vat' => '1.00', 'expected_total' => '13.50'])->assertForbidden();
        $this->postJson($root.'/requests', $this->unpaidOrder($product))->assertOk();
        $bill = DB::table('pos_bills')->sole();
        $order = DB::table('pos_orders')->sole();
        $cancel = $this->action('cancel', $bill->id) + ['order_id' => $order->id, 'reason' => 'Wrong item'];
        $void = $this->action('void', $bill->id) + ['reason' => 'Visit abandoned'];
        $this->postJson($root.'/requests', $cancel)->assertForbidden();
        $this->postJson($root.'/requests', $void)->assertForbidden();
        $this->actingAs($manager, 'staff');
        $this->postJson($root.'/manage/settings', ['mode' => 'pay_first', 'methods' => ['cash']])->assertForbidden();
        $this->postJson($root.'/requests', $cancel)->assertOk();
        $this->assertDatabaseHas('pos_orders', ['id' => $order->id, 'status' => 'cancelled', 'preparation_status' => 'cancelled']);
        $this->postJson($root.'/requests', $void)->assertOk();
        $this->assertDatabaseHas('pos_bills', ['id' => $bill->id, 'status' => 'voided', 'settled_at' => null]);

        $this->actingAs($owner, 'staff')->post($root.'/manage/settings', ['mode' => 'pay_first', 'methods' => ['cash']])->assertRedirect();
        $this->actingAs($cashier, 'staff')->postJson($root.'/requests', $this->order($product))->assertOk();
        $paid = DB::table('pos_bills')->where('status', 'settled')->sole();
        $refund = $this->action('refund', $paid->id) + ['reason' => 'Returned', 'confirmed' => true];
        $this->postJson($root.'/requests', $refund)->assertForbidden();
        $this->actingAs($manager, 'staff')->postJson($root.'/requests', $refund)->assertOk();
        $this->postJson($root.'/requests', array_replace($refund, ['key' => $this->key()]))->assertConflict();
        $this->assertDatabaseHas('pos_bills', ['id' => $paid->id, 'status' => 'refunded', 'settled_total_minor' => 1250]);
        $this->assertDatabaseHas('pos_payments', ['bill_id' => $paid->id, 'kind' => 'payment', 'amount_minor' => 1250]);
        $this->assertDatabaseHas('pos_payments', ['bill_id' => $paid->id, 'kind' => 'refund', 'amount_minor' => 1250]);
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'bill.refund', 'staff_id' => $manager->id]);
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'bill.void', 'staff_id' => $manager->id]);
        $this->assertDatabaseCount('pos_order_lines', 2);
    }

    public function test_pos_roles_grants_and_sandbox_bills_remain_isolated(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $cashier = $this->staff($tenant, $branch, 'cashier');
        $waiter = $this->staff($tenant, $branch, 'waiter');
        $root = $this->root($branch);
        $this->actingAs($waiter, 'staff')->get($root)->assertForbidden();
        $this->actingAs($owner, 'staff')->get($root)->assertOk();
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->update(['is_enabled' => false]);
        $this->actingAs($cashier, 'staff')->get($root)->assertForbidden();
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->update(['is_enabled' => true]);
        DB::table('restaurant_entitlements')->where('restaurant_id', $tenant->id)->update(['is_enabled' => false]);
        $this->get($root)->assertForbidden();

        foreach (['trial', 'demo'] as $type) {
            [$sample, $outlet, $staff] = $this->fixture($type);
            $sample->forceFill(['tenant_type' => $type, 'access_expires_at' => now()->addHour()])->save();
            $this->actingAs($staff, 'staff');
            $product = $this->product($outlet);
            $url = $this->postJson($this->root($outlet).'/requests', $this->order($product))->assertOk()->json('bill_url');
            $this->get($url)->assertOk()->assertSee('Payments and refunds are simulated.');
            $this->assertDatabaseHas('pos_bills', ['restaurant_id' => $sample->id, 'simulated' => true]);
            $this->actingAs($owner, 'staff')->get($url)->assertNotFound();
        }
    }

    private function fixture(string $name = 'Bistro'): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        $module = DB::table('erp_modules')->where('code', 'pos')->value('id');
        DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $module, 'is_enabled' => true]);
        $this->grantBranch($tenant, $branch);

        return [$tenant, $branch, $this->staff($tenant, $branch, 'owner')];
    }

    private function grantBranch(Restaurant $tenant, Branch $branch): void
    {
        DB::table('branch_entitlements')->insert([
            'restaurant_id' => $tenant->id, 'branch_id' => $branch->id,
            'erp_module_id' => DB::table('erp_modules')->where('code', 'pos')->value('id'), 'is_enabled' => true,
        ]);
    }

    private function staff(Restaurant $tenant, Branch $branch, string $role): Staff
    {
        $staff = $tenant->staff()->make(['name' => ucfirst($role), 'email' => $role.'@example.test', 'password' => 'unused']);
        $staff->forceFill(['role' => $role])->save();
        $staff->branches()->attach($branch, ['restaurant_id' => $tenant->id]);

        return $staff->refresh();
    }

    private function product(Branch $branch): int
    {
        $root = $this->root($branch);
        $this->post($root.'/manage/categories', ['name' => 'Coffee', 'active' => true])->assertRedirect();
        $category = DB::table('menu_categories')->where('restaurant_id', $branch->restaurant_id)->sole();
        $this->post($root.'/manage/products', [
            'category_id' => $category->id, 'name' => 'Flat white', 'description' => 'House espresso',
            'price' => '12.50', 'active' => true,
        ])->assertRedirect();

        return DB::table('menu_products')->where('restaurant_id', $branch->restaurant_id)->value('id');
    }

    private function root(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/pos';
    }

    private function key(): string
    {
        return (string) Str::uuid();
    }

    private function action(string $action, int $bill): array
    {
        return ['action' => $action, 'key' => $this->key(), 'bill_id' => $bill];
    }

    private function unpaidOrder(int $product): array
    {
        return [
            'action' => 'order', 'key' => $this->key(), 'mode' => 'pay_later', 'expected_total' => '12.50',
            'lines' => [['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => 1250, 'note' => 'No sugar']],
        ];
    }

    private function order(int $product): array
    {
        return array_replace($this->unpaidOrder($product), [
            'mode' => 'pay_first', 'collection_token' => 'T'.Str::random(8), 'confirmed' => true, 'method' => 'cash', 'paid_amount' => '12.50',
        ]);
    }
}
