<?php

namespace Tests\Feature;

use App\Domain\Pos\Permissions;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Phase 3: kitchen display and tickets, item delivery, receipts and payment slips. */
class KitchenReceiptsTest extends TestCase
{
    use RefreshDatabase;

    public function test_pay_first_tickets_exist_only_after_payment_and_the_board_shows_no_money(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $chef = $this->staff($tenant, $branch, 'chef');
        $product = $this->product($branch, $owner);
        $kitchen = '/staff/branches/'.$branch->id.'/kitchen';

        // an unpaid attempt creates nothing
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->order($product, ['paid_amount' => '1.00']))->assertStatus(409);
        $this->as($chef)->get($kitchen)->assertOk()->assertSee('No tickets waiting');

        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->order($product, ['collection_token' => 'W-17']))->assertOk();
        $page = $this->as($chef)->get($kitchen)->assertOk()->assertSee('Flat white')->assertSee('Token W-17')->assertSee('Items ticked: 0/1')->assertDontSee('Start preparing');
        $page->assertDontSee('12.50')->assertDontSee('1250');
        $orderId = DB::table('pos_orders')->value('id');

        $this->post($kitchen.'/orders/'.$orderId.'/ready')->assertRedirect();         // queued goes straight to ready once every item is
        $this->post($kitchen.'/orders/'.$orderId.'/ready')->assertRedirect();         // repeating is harmless
        $this->post($kitchen.'/orders/'.$orderId.'/preparing')->assertRedirect();     // going back is ignored once ready
        $this->assertNotNull(DB::table('pos_orders')->value('preparing_at'));
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'kitchen.preparing']);
        $this->assertSame('ready', DB::table('pos_orders')->value('preparation_status'));
        $this->assertSame($chef->id, (int) DB::table('pos_orders')->value('prepared_by'));
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'kitchen.ready']);

        // chefs get the kitchen only: no counter, no bills, no receipts
        $this->get($this->pos($branch))->assertForbidden();
        $this->get($this->pos($branch).'/history')->assertForbidden();
        $this->get($this->pos($branch).'/bills/'.DB::table('pos_bills')->value('id'))->assertForbidden();
    }

    public function test_pay_later_tickets_mark_additional_orders_and_cancelled_orders_leave_the_board(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $chef = $this->staff($tenant, $branch, 'chef');
        $product = $this->product($branch, $owner);
        $this->mode($owner, $branch, 'pay_later');
        $kitchen = '/staff/branches/'.$branch->id.'/kitchen';

        $first = $this->postJson($this->pos($branch).'/requests', $this->later($product))->assertOk()->json('bill_url');
        $bill = (int) DB::table('pos_bills')->value('id');
        $this->postJson($this->pos($branch).'/requests', $this->later($product, ['bill_id' => $bill]))->assertOk();
        [$a, $b] = DB::table('pos_orders')->orderBy('id')->pluck('id')->all();

        $board = $this->as($chef)->get($kitchen)->assertOk();
        $this->assertSame(1, substr_count($board->getContent(), 'ADDITIONAL ORDER'));

        $this->as($owner)->postJson($this->pos($branch).'/requests', ['action' => 'cancel', 'key' => (string) Str::uuid(), 'bill_id' => $bill, 'order_id' => $b, 'reason' => 'Guest changed mind'])->assertOk();
        $this->as($chef)->get($kitchen)->assertOk()->assertSee('#'.DB::table('pos_orders')->where('id', $a)->value('order_ref'));
        $this->post($kitchen.'/orders/'.$b.'/preparing')->assertStatus(409);
        $this->as($owner)->postJson($this->pos($branch).'/requests', ['action' => 'void', 'key' => (string) Str::uuid(), 'bill_id' => $bill, 'reason' => 'Walked out'])->assertOk();
        $this->as($chef)->get($kitchen)->assertSee('No tickets waiting');
    }

    public function test_kitchen_access_follows_module_role_and_restaurant(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        [$other, $otherBranch, $otherOwner] = $this->fixture('Other');
        $chef = $this->staff($tenant, $branch, 'chef');
        $cashier = $this->staff($tenant, $branch, 'cashier');
        $product = $this->product($branch, $owner);
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->order($product))->assertOk();
        $orderId = DB::table('pos_orders')->value('id');
        $kitchen = '/staff/branches/'.$branch->id.'/kitchen';

        $this->as($cashier)->get($kitchen)->assertOk();   // cashiers have full kitchen access (D65)
        $this->as($this->staff($tenant, $branch, 'waiter'))->get($kitchen)->assertForbidden();
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('kitchen'))->update(['is_enabled' => false]);
        $this->as($cashier)->get($kitchen)->assertForbidden();   // revoked branch grant still blocks the cashier
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('kitchen'))->update(['is_enabled' => true]);
        $this->as($otherOwner)->get($kitchen)->assertNotFound();
        $this->post('/staff/branches/'.$otherBranch->id.'/kitchen/orders/'.$orderId.'/preparing')->assertNotFound();   // own branch, foreign order id
        $this->assertSame('queued', DB::table('pos_orders')->value('preparation_status'));
        $this->as($cashier)->post($kitchen.'/orders/'.$orderId.'/preparing')->assertRedirect();   // the cashier moves tickets too
        $this->assertSame('preparing', DB::table('pos_orders')->value('preparation_status'));

        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('kitchen'))->update(['is_enabled' => false]);
        $this->as($chef)->get($kitchen)->assertForbidden();
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('kitchen'))->update(['is_enabled' => true]);
        $this->as($chef)->get($kitchen)->assertOk();
        DB::table('staff')->where('id', $chef->id)->update(['is_active' => false]);
        $this->as($chef->refresh())->get($kitchen)->assertStatus(403);
    }

    public function test_text_size_on_slips_is_set_by_the_owner_and_applied_to_both_slips(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $chef = $this->staff($tenant, $branch, 'chef');
        $product = $this->product($branch, $owner);
        $manage = '/staff/branches/'.$branch->id.'/pos/manage';
        $this->as($owner)->get($manage.'/printing')->assertOk()->assertSee('Text size on slips')->assertSee('Extra small')->assertSee('name="kot_item_pct"', false);

        $sizes = ['kot_item_pct' => 55, 'kot_token_pct' => 130, 'kot_text_pct' => 80, 'receipt_text_pct' => 60, 'receipt_token_pct' => 115];
        $this->post($manage.'/slip-size', $sizes)->assertRedirect();
        $this->assertSame(55, (int) DB::table('branches')->value('kot_item_pct'));
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'slip.sizes']);
        foreach ([['kot_item_pct' => 45], ['kot_token_pct' => 165], ['receipt_text_pct' => 52]] as $bad) {
            $this->post($manage.'/slip-size', $bad + $sizes)->assertSessionHasErrors(array_key_first($bad));
        }
        $this->assertSame(55, (int) DB::table('branches')->value('kot_item_pct'));

        $this->settings($owner, $branch, ['kitchen_output' => 'both']);
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->order($product, ['collection_token' => '']))->assertOk();
        $orderId = DB::table('pos_orders')->value('id');
        $billId = DB::table('pos_orders')->value('bill_id');
        $this->get('/staff/branches/'.$branch->id.'/kitchen/orders/'.$orderId.'/ticket')->assertOk()->assertSee('ki-55', false)->assertSee('tk-130', false)->assertSee('tx-80', false)->assertSee('No token');
        $this->get($this->pos($branch).'/bills/'.$billId.'/receipt')->assertOk()->assertSee('tx-60', false)->assertSee('tk-115', false)->assertDontSee('COLLECTION TOKEN');

        // only the owner may change it
        $this->as($chef)->post($manage.'/slip-size', $sizes)->assertForbidden();
    }

    public function test_printed_ticket_setting_controls_links_and_buttons(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $chef = $this->staff($tenant, $branch, 'chef');
        $product = $this->product($branch, $owner);
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->order($product))->assertOk();
        $orderId = DB::table('pos_orders')->value('id');
        $kitchen = '/staff/branches/'.$branch->id.'/kitchen';

        $this->as($chef)->get($kitchen.'/orders/'.$orderId.'/ticket')->assertNotFound();   // display only
        $this->settings($owner, $branch, ['kitchen_output' => 'both']);
        $this->as($chef)->get($kitchen)->assertSee('Print ticket')->assertSee('Delivered');
        $this->get($kitchen.'/orders/'.$orderId.'/ticket')->assertOk()->assertSee('Flat white')->assertDontSee('12.50');
        $this->settings($owner, $branch, ['kitchen_output' => 'print']);
        $this->as($chef)->get($kitchen)->assertSee('Print ticket')->assertDontSee('Food ready');
        $this->post($kitchen.'/orders/'.$orderId.'/preparing')->assertForbidden();
        $this->settings($owner, $branch, ['kitchen_output' => 'bogus'], false)->assertSessionHasErrors('kitchen_output');
    }

    public function test_the_board_has_food_ready_and_delivered_buttons_and_delivery_releases_the_token(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $chef = $this->staff($tenant, $branch, 'chef');
        $product = $this->product($branch, $owner);
        $kitchen = '/staff/branches/'.$branch->id.'/kitchen';

        $this->as($owner);
        $this->settings($owner, $branch, ['receipt_mode' => 'hybrid', 'kitchen_output' => 'both']);
        $first = $this->postJson($this->pos($branch).'/requests', $this->order($product, ['collection_token' => 'W-5']))->assertOk()->json();
        $this->assertSame(['receipt', 'ticket'], array_keys($first['print']));
        $this->assertStringContainsString('/receipt', $first['print']['receipt']);
        $this->assertStringContainsString('/ticket', $first['print']['ticket']);
        $orderId = DB::table('pos_orders')->value('id');

        // the owner sees both buttons, Delivered waits for Food ready; there is no Start preparing step
        $this->get($kitchen)->assertOk()->assertSee('Ready')->assertSee('Delivered')->assertDontSee('Start preparing');
        $this->post($this->pos($branch).'/orders/'.$orderId.'/serve', ['back' => 'kitchen'])->assertStatus(409);
        // a chef marks food ready but cannot hand it over
        $this->as($chef)->get($kitchen)->assertOk()->assertSee('Ready')->assertDontSee('ao-deliver', false);
        DB::table('pos_order_lines')->where('order_id', $orderId)->update(['ready_at' => now()]);
        $this->post($kitchen.'/orders/'.$orderId.'/ready')->assertRedirect();

        // while the order is with the customer the token stays frozen; delivering releases it
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->order($product, ['collection_token' => 'W-5']))->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->post($this->pos($branch).'/orders/'.$orderId.'/serve', ['back' => 'kitchen'])->assertRedirect($kitchen);
        $this->assertNotNull(DB::table('pos_orders')->value('delivered_at'));
        $this->get($kitchen)->assertSee('No tickets waiting');
        $this->postJson($this->pos($branch).'/requests', $this->order($product, ['collection_token' => 'W-5']))->assertOk();

        // the payment window has no "I confirm payment was received" tick
        $this->get($this->pos($branch))->assertOk()->assertDontSee('I confirm payment was received');
    }

    public function test_serving_is_separate_from_preparing_and_waiters_serve_only_their_tables(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $chef = $this->staff($tenant, $branch, 'chef');
        $waiter = $this->staff($tenant, $branch, 'waiter');
        $second = $this->staff($tenant, $branch, 'waiter', '2');
        $product = $this->product($branch, $owner);
        $this->mode($owner, $branch, 'pay_later');
        $tables = '/staff/branches/'.$branch->id.'/tables';
        $this->as($owner)->post($tables, ['code' => 'T1', 'type' => 'four_seater', 'capacity' => 4])->assertRedirect();
        $this->post($tables.'/'.DB::table('dining_tables')->value('id').'/visit', [])->assertRedirect();
        $visit = DB::table('table_visits')->value('id');
        $this->post($tables.'/visits/'.$visit.'/waiter', ['waiter_id' => $waiter->id])->assertRedirect();
        $this->postJson($this->pos($branch).'/requests', $this->later($product, ['table_visit_id' => $visit, 'lines' => [['product_id' => $product, 'quantity' => 2, 'unit_price_minor' => 1250]], 'expected_total' => '25.00']))->assertOk();
        $order = DB::table('pos_orders')->value('id');
        $serve = $this->pos($branch).'/orders/'.$order.'/serve';

        $this->as($waiter)->post($serve)->assertStatus(409);   // not ready yet
        $this->as($chef)->post('/staff/branches/'.$branch->id.'/kitchen/orders/'.$order.'/preparing')->assertRedirect();
        DB::table('pos_order_lines')->where('order_id', $order)->update(['ready_at' => now()]);
        $this->post('/staff/branches/'.$branch->id.'/kitchen/orders/'.$order.'/ready')->assertRedirect();

        $this->as($second)->post($serve)->assertForbidden();
        $this->get($this->pos($branch).'/ready')->assertOk()->assertDontSee('Flat white');
        $line = DB::table('pos_order_lines')->value('id');
        $this->as($waiter)->get($this->pos($branch).'/ready')->assertOk()->assertSee('Flat white')->assertSee('Table T1');
        $this->post($serve, ['line' => $line + 99])->assertNotFound();
        $this->post($serve, ['line' => $line])->assertRedirect();
        $this->assertNotNull(DB::table('pos_order_lines')->value('served_at'));
        $this->assertSame($waiter->id, (int) DB::table('pos_order_lines')->value('served_by'));
        $this->assertNotNull(DB::table('pos_orders')->value('delivered_at'));   // the only line was served, so the order is delivered
        $this->post($serve)->assertRedirect();                                    // repeating changes nothing
        $this->assertSame(1, DB::table('pos_audit_events')->where('event', 'order.served')->count());
        // serving never touches payment
        $this->assertSame('open', DB::table('pos_bills')->value('status'));
        $this->assertSame(0, DB::table('pos_payments')->count());

        // the owner can switch serving off for waiters
        $this->as($owner)->post($this->pos($branch).'/manage/permissions', ['allow' => ['manager' => array_keys(Permissions::ACTIONS), 'waiter' => ['tables.order']]])->assertRedirect();
        $this->as($waiter)->get($this->pos($branch).'/ready')->assertForbidden();
    }

    public function test_unpaid_bills_get_a_payment_slip_never_a_receipt_or_link(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $cashier = $this->staff($tenant, $branch, 'cashier');
        $product = $this->product($branch, $owner);
        $this->mode($owner, $branch, 'pay_later');
        $this->as($cashier)->postJson($this->pos($branch).'/requests', $this->later($product))->assertOk();
        $bill = DB::table('pos_bills')->value('id');
        $root = $this->pos($branch).'/bills/'.$bill;

        $this->get($root.'/receipt')->assertOk()->assertSee('PAYMENT SLIP')->assertSee('NOT A RECEIPT')->assertDontSee('PAID RECEIPT');
        $this->get($root)->assertOk()->assertSee('Print payment slip')->assertDontSee('Create share link');
        $this->post($root.'/receipt-link')->assertStatus(409);
        $this->assertNull(DB::table('pos_bills')->value('receipt_token'));
    }

    public function test_paid_receipt_print_digital_link_pdf_and_revocation(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $cashier = $this->staff($tenant, $branch, 'cashier');
        $product = $this->product($branch, $owner);
        $this->settings($owner, $branch, ['receipt_footer' => 'Thank you', 'receipt_width' => '58']);
        $this->as($cashier)->postJson($this->pos($branch).'/requests', $this->order($product, ['discount' => '2.50', 'expected_total' => '10.00', 'paid_amount' => '10.00']))->assertOk();
        $bill = DB::table('pos_bills')->value('id');
        $root = $this->pos($branch).'/bills/'.$bill;

        $this->get($root.'/receipt')->assertOk()->assertSee('PAID RECEIPT')->assertSee('Flat white')->assertSee('Thank you')->assertSee('receipt-58', false)->assertSee('Discount')->assertSee('10.00');
        $this->get($root.'/receipt?width=80')->assertSee('receipt-80', false);
        // the first print is the original, a later print is a duplicate
        DB::table('pos_bills')->update(['receipt_printed_at' => null]);
        $this->get($root.'/receipt')->assertDontSee('DUPLICATE')->assertSee('COLLECTION TOKEN')->assertSee('TOTAL');
        $this->get($root.'/receipt')->assertSee('DUPLICATE');
        $this->get($root.'/receipt?width=99')->assertSessionHasErrors('width');

        $this->post($root.'/receipt-link')->assertRedirect();
        $token = DB::table('pos_bills')->value('receipt_token');
        $this->assertSame(43, strlen($token));
        $this->get($root.'/receipt-qr.png')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->post($root.'/receipt-link')->assertRedirect();
        $this->assertSame($token, DB::table('pos_bills')->value('receipt_token'));

        // the guest sees the receipt without signing in, and nothing about staff
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $page = $this->get('/r/'.$token)->assertOk()->assertSee('PAID RECEIPT')->assertSee('Flat white')->assertSee('Download PDF')->assertDontSee('Cashier')->assertDontSee('cashier@');
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $this->get('/r/'.$token.'/download')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $unknown = $this->get('/r/'.Str::random(43))->assertNotFound()->getContent();

        $this->as($cashier)->post($root.'/receipt-revoke')->assertRedirect();
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->assertSame($unknown, $this->get('/r/'.$token)->assertNotFound()->getContent());
        $this->get('/r/'.$token.'/download')->assertNotFound();

        // gates: module, branch status and digital setting
        $this->as($cashier)->post($root.'/receipt-link')->assertRedirect();
        $token = DB::table('pos_bills')->value('receipt_token');
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('receipts'))->update(['is_enabled' => false]);
        $this->get('/r/'.$token)->assertNotFound();
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('receipts'))->update(['is_enabled' => true]);
        $this->get('/r/'.$token)->assertOk();
        DB::table('branches')->where('id', $branch->id)->update(['receipt_mode' => 'printed']);
        $this->get('/r/'.$token)->assertNotFound();
        DB::table('branches')->where('id', $branch->id)->update(['receipt_mode' => 'hybrid', 'is_active' => false]);
        $this->get('/r/'.$token)->assertNotFound();
    }

    public function test_refunded_receipts_say_so_and_receipts_are_isolated(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        [$other, $otherBranch, $otherOwner] = $this->fixture('Other');
        $product = $this->product($branch, $owner);
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->order($product))->assertOk();
        $bill = DB::table('pos_bills')->value('id');
        $this->postJson($this->pos($branch).'/requests', ['action' => 'refund', 'key' => (string) Str::uuid(), 'bill_id' => $bill, 'reason' => 'Wrong order', 'confirmed' => true, 'method' => 'cash'])->assertOk();
        $this->get($this->pos($branch).'/bills/'.$bill.'/receipt')->assertSee('REFUNDED')->assertSee('Refund');
        $this->post($this->pos($branch).'/bills/'.$bill.'/receipt-link')->assertRedirect();

        $this->as($otherOwner)->get($this->pos($otherBranch).'/bills/'.$bill.'/receipt')->assertNotFound();
        $this->post($this->pos($otherBranch).'/bills/'.$bill.'/receipt-link')->assertNotFound();
        $this->get($this->pos($branch).'/bills/'.$bill.'/receipt')->assertNotFound();   // not the owner's branch
    }

    public function test_receipts_follow_the_module_grant_and_branch_receipt_mode(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, $owner);
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->order($product))->assertOk();
        $bill = DB::table('pos_bills')->value('id');
        $root = $this->pos($branch).'/bills/'.$bill;

        $this->settings($owner, $branch, ['receipt_mode' => 'digital']);
        $this->get($root.'/receipt')->assertNotFound();
        $this->settings($owner, $branch, ['receipt_mode' => 'printed']);
        $this->post($root.'/receipt-link')->assertStatus(409);
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('receipts'))->update(['is_enabled' => false]);
        $this->get($root.'/receipt')->assertForbidden();
        $this->get($root)->assertOk()->assertDontSee('Print receipt');
    }

    // ---------------------------------------------------------------- helpers

    private function settings(Staff $owner, Branch $branch, array $extra, bool $assertOk = true)
    {
        $this->as($owner);
        $current = DB::table('branches')->where('id', $branch->id)->first();
        $response = $this->post($this->pos($branch).'/manage/settings', $extra + [
            'mode' => $current->pos_billing_mode, 'cutoff' => $current->business_day_cutoff, 'methods' => ['cash'],
        ]);
        if ($assertOk) {
            $response->assertRedirect();
        }

        return $response;
    }

    private function mode(Staff $owner, Branch $branch, string $mode): void
    {
        $this->settings($owner, $branch, ['mode' => $mode]);
    }

    private function order(int $product, array $extra = []): array
    {
        return $extra + [
            'action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_first', 'collection_token' => 'T'.Str::random(8), 'expected_total' => '12.50',
            'confirmed' => true, 'method' => 'cash', 'paid_amount' => '12.50',
            'lines' => [['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => 1250]],
        ];
    }

    private function later(int $product, array $extra = []): array
    {
        return $extra + [
            'action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_later', 'expected_total' => '12.50',
            'lines' => [['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => 1250]],
        ];
    }

    private function as(Staff $staff): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($staff, 'staff');
    }

    private function module(string $code): int
    {
        return DB::table('erp_modules')->where('code', $code)->value('id');
    }

    private function fixture(string $name = 'Bistro'): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        foreach (['pos', 'tables', 'kitchen', 'receipts'] as $code) {
            DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
            DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }

        return [$tenant, $branch, $this->staff($tenant, $branch, 'owner')];
    }

    private static ?string $hash = null;

    private function staff(Restaurant $tenant, Branch $branch, string $role, string $suffix = ''): Staff
    {
        $staff = $tenant->staff()->make(['name' => ucfirst($role).$suffix, 'email' => $role.$suffix.'@'.strtolower($tenant->name).'.test', 'password' => self::$hash ??= Hash::make('unused-secret')]);
        $staff->forceFill(['role' => $role])->save();
        $staff->branches()->attach($branch, ['restaurant_id' => $tenant->id]);

        return $staff->refresh();
    }

    private function pos(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/pos';
    }

    private function product(Branch $branch, Staff $owner): int
    {
        $this->as($owner);
        $this->post($this->pos($branch).'/manage/categories', ['name' => 'Coffee', 'active' => true])->assertRedirect();
        $category = DB::table('menu_categories')->where('restaurant_id', $branch->restaurant_id)->value('id');
        $this->post($this->pos($branch).'/manage/products', ['category_id' => $category, 'name' => 'Flat white', 'price' => '12.50', 'active' => true])->assertRedirect();

        return DB::table('menu_products')->where('restaurant_id', $branch->restaurant_id)->value('id');
    }
}
