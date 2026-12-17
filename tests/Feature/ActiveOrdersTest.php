<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Active Orders: item-by-item Ready, then a separate order Ready, then Delivered, all enforced on the server. */
class ActiveOrdersTest extends TestCase
{
    use RefreshDatabase;

    public function test_reload_of_a_past_report_falls_back_to_today(): void
    {
        [, $branch, $owner] = $this->fixture();
        $url = '/staff/branches/'.$branch->id.'/reports?range=custom&from=2026-01-01&to=2026-01-05&all=1';
        $this->as($owner)->get($url, ['Cache-Control' => 'max-age=0'])->assertRedirect('/staff/branches/'.$branch->id.'/reports?all=1');   // reload drops the dates
        $this->get($url)->assertStatus(403);   // a normal visit is not redirected: the dates stay (403 here only because this fixture grants no Reports)
        $this->get('/staff/branches/'.$branch->id.'/reports', ['Cache-Control' => 'max-age=0'])->assertStatus(403);   // nothing to drop, so no redirect loop
    }

    public function test_items_ready_one_by_one_then_order_ready_then_delivered_without_touching_money(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $chef = $this->staff($tenant, $branch, 'chef');
        $product = $this->product($branch, $owner);
        $root = '/staff/branches/'.$branch->id.'/kitchen';
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->order($product, ['lines' => [
            ['product_id' => $product, 'quantity' => 2, 'unit_price_minor' => 1250], ['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => 1250],
        ], 'expected_total' => '37.50', 'paid_amount' => '37.50']))->assertOk();
        $order = (int) DB::table('pos_orders')->value('id');
        [$a, $b] = DB::table('pos_order_lines')->where('order_id', $order)->orderBy('id')->pluck('id')->all();
        $payments = DB::table('pos_payments')->count();
        $sales = [DB::table('pos_bills')->count(), DB::table('pos_orders')->sum('total_minor')];
        $version = fn () => (int) DB::table('pos_orders')->where('id', $order)->value('kitchen_version');
        $line = fn (int $id, bool $ready, ?int $v = null, ?string $op = null) => $this->post($root.'/orders/'.$order.'/lines/'.$id, ['ready' => $ready ? 1 : 0, 'version' => $v ?? $version(), 'op' => $op ?? (string) Str::uuid()]);
        $confirm = fn () => $this->post($root.'/orders/'.$order.'/confirm-ready', ['version' => $version(), 'op' => (string) Str::uuid()]);
        $deliver = fn () => $this->post($root.'/orders/'.$order.'/deliver', ['version' => $version(), 'op' => (string) Str::uuid()]);

        $this->as($chef)->get($root)->assertOk()->assertSee('Items ticked: 0/2')->assertDontSee('37.50');

        $line($a, true)->assertRedirect();
        $this->assertSame('preparing', DB::table('pos_orders')->value('preparation_status'));   // first item starts preparing
        $this->assertNotNull(DB::table('pos_order_lines')->where('id', $a)->value('ready_at'));
        $this->assertNull(DB::table('pos_order_lines')->where('id', $b)->value('ready_at'));       // the other item is unchanged
        $line($a, false)->assertRedirect();                                                          // undo
        $this->assertNull(DB::table('pos_order_lines')->where('id', $a)->value('ready_at'));
        $line($a, true)->assertRedirect();
        $this->get($root)->assertSee('Items ticked: 1/2');
        $this->assertSame('preparing', DB::table('pos_orders')->value('preparation_status'));       // one of two ticked: still Preparing
        $deliver()->assertStatus(409);                                                               // Delivered needs Ready first
        $line($b, true)->assertRedirect();
        $this->assertSame('ready', DB::table('pos_orders')->value('preparation_status'));
        $this->assertNotNull(DB::table('pos_orders')->value('ready_at'));
        $line($b, false)->assertStatus(409);                                                         // items are locked after Ready
        $this->get($root)->assertOk()->assertSee('is-done', false)->assertDontSee('class="ao-ready"', false);   // Ready is replaced (a chef sees a Ready mark, no Delivered)
        $this->assertNotNull(DB::table('pos_order_lines')->where('id', $b)->value('ready_at'));
        $this->get($root)->assertOk()->assertSee('Flat white');                                      // still on the board
        $deliver()->assertStatus(403);                                                               // a chef cannot hand over

        $this->as($owner);
        $deliver()->assertRedirect();
        $order_ = DB::table('pos_orders')->first();
        $this->assertNotNull($order_->delivered_at);
        $this->assertSame($owner->id, (int) $order_->delivered_by);
        $this->get($root)->assertDontSee('Flat white');                                              // gone from Active
        $this->get($root.'?view=delivered')->assertOk()->assertSee('Flat white')->assertSee('Paid');  // in Delivered history, payment kept
        $this->assertSame($payments, DB::table('pos_payments')->count());                            // no payment or sale was created or changed
        $this->assertSame($sales, [DB::table('pos_bills')->count(), DB::table('pos_orders')->sum('total_minor')]);
        $this->assertSame('settled', DB::table('pos_bills')->value('status'));
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'kitchen.line_ready']);
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'kitchen.line_undo']);
        $deliver()->assertStatus(409);                                                               // Delivered is terminal
    }

    public function test_ready_without_ticking_items_marks_them_all_and_the_token_is_released_on_delivery(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, $owner);
        $root = '/staff/branches/'.$branch->id.'/kitchen';
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->order($product, ['collection_token' => '12']))->assertOk();
        $order = (int) DB::table('pos_orders')->value('id');
        $send = fn (string $action) => $this->post($root.'/orders/'.$order.'/'.$action, ['version' => (int) DB::table('pos_orders')->where('id', $order)->value('kitchen_version'), 'op' => (string) Str::uuid()]);

        // the token is with the customer while the order is open, and no new order may take it
        $this->postJson($this->pos($branch).'/requests', $this->order($product, ['collection_token' => '12']))->assertUnprocessable()->assertJsonValidationErrors('token');
        $send('deliver')->assertStatus(409);                                  // Ready comes first
        $send('confirm-ready')->assertRedirect();                             // one press: every item is marked and the order is Ready
        $this->assertSame(0, DB::table('pos_order_lines')->whereNull('ready_at')->count());
        $this->assertSame('ready', DB::table('pos_orders')->value('preparation_status'));
        $this->get($root)->assertSee('Flat white')->assertSee('ao-deliver', false);
        $send('deliver')->assertRedirect();                                   // Delivered: leaves Active, frees the token
        $this->get($root)->assertDontSee('Flat white');
        $this->postJson($this->pos($branch).'/requests', $this->order($product, ['collection_token' => '12']))->assertOk();   // the next order can use token 12
        $this->assertSame(2, DB::table('pos_orders')->where('collection_token', '12')->count());
    }

    public function test_the_four_cards_are_the_filters(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, $owner);
        $root = '/staff/branches/'.$branch->id.'/kitchen';
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->order($product))->assertOk();

        $page = $this->get($root)->assertOk()->assertDontSee('ao-tabs', false)->assertSee('Flat white');
        $this->assertSame(4, preg_match_all('/class="ao-kpi[ "]/', $page->getContent()));
        $this->get($root.'?view=preparing')->assertSee('Flat white')->assertSee('Show all active orders');
        $this->get($root.'?view=ready')->assertDontSee('Flat white');
        $this->get($root.'?view=overdue')->assertDontSee('Flat white');
        Carbon::setTestNow(now()->addMinutes(31));
        $this->get($root.'?view=overdue')->assertSee('Flat white');
        Carbon::setTestNow();
        $this->get($root.'?view=bogus')->assertOk()->assertSee('Flat white');   // an unknown filter shows everything
    }

    public function test_repeated_requests_stale_screens_reopen_and_isolation(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        [$other, $otherBranch, $otherOwner] = $this->fixture('Other');
        $product = $this->product($branch, $owner);
        $root = '/staff/branches/'.$branch->id.'/kitchen';
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->order($product, ['lines' => [['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => 1250], ['product_id' => $product, 'quantity' => 2, 'unit_price_minor' => 1250]], 'expected_total' => '37.50', 'paid_amount' => '37.50']))->assertOk();
        $order = (int) DB::table('pos_orders')->value('id');
        $lineId = (int) DB::table('pos_order_lines')->orderBy('id')->value('id');
        $op = (string) Str::uuid();

        $this->post($root.'/orders/'.$order.'/lines/'.$lineId, ['ready' => 1, 'version' => 0, 'op' => $op])->assertRedirect();
        $this->post($root.'/orders/'.$order.'/lines/'.$lineId, ['ready' => 1, 'version' => 0, 'op' => $op])->assertRedirect();   // a double tap is harmless
        $this->assertSame(1, DB::table('kitchen_ops')->where('op', $op)->count());
        $this->assertSame(1, DB::table('pos_audit_events')->where('event', 'kitchen.line_ready')->count());
        $this->post($root.'/orders/'.$order.'/lines/'.$lineId, ['ready' => 0, 'version' => 0, 'op' => (string) Str::uuid()])->assertStatus(409);   // a device with an old screen is refused
        $this->assertNotNull(DB::table('pos_order_lines')->value('ready_at'));
        $this->post($root.'/orders/'.$order.'/lines/'.$lineId, ['ready' => 1, 'op' => (string) Str::uuid()])->assertSessionHasErrors('version');
        $this->post($root.'/orders/'.$order.'/lines/999999', ['ready' => 1, 'version' => (int) DB::table('pos_orders')->value('kitchen_version'), 'op' => (string) Str::uuid()])->assertNotFound();

        $version = fn () => (int) DB::table('pos_orders')->where('id', $order)->value('kitchen_version');
        $this->post($root.'/orders/'.$order.'/confirm-ready', ['version' => $version(), 'op' => (string) Str::uuid()])->assertRedirect();
        $this->post($root.'/orders/'.$order.'/reopen', ['version' => $version(), 'op' => (string) Str::uuid(), 'reason' => ''])->assertSessionHasErrors('reason');
        $this->as($this->staff($tenant, $branch, 'cashier'))->post($root.'/orders/'.$order.'/reopen', ['version' => $version(), 'op' => (string) Str::uuid(), 'reason' => 'Wrong drink'])->assertForbidden();
        $this->as($owner)->post($root.'/orders/'.$order.'/reopen', ['version' => $version(), 'op' => (string) Str::uuid(), 'reason' => 'Wrong drink'])->assertRedirect();
        $this->assertSame('preparing', DB::table('pos_orders')->value('preparation_status'));
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'kitchen.reopened']);
        $this->post($root.'/orders/'.$order.'/confirm-ready', ['version' => $version(), 'op' => (string) Str::uuid()])->assertRedirect();   // ready again, once

        // another restaurant's owner can neither see nor change this order
        $this->as($otherOwner)->post('/staff/branches/'.$otherBranch->id.'/kitchen/orders/'.$order.'/lines/'.$lineId, ['ready' => 0, 'version' => $version(), 'op' => (string) Str::uuid()])->assertNotFound();
        $this->get('/staff/branches/'.$otherBranch->id.'/kitchen')->assertOk()->assertDontSee('Flat white');
        $this->as($this->staff($tenant, $branch, 'waiter'))->get($root)->assertForbidden();
    }

    private function order(int $product, array $extra = []): array
    {
        return $extra + [
            'action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_first', 'collection_token' => 'T'.Str::random(8), 'expected_total' => '12.50',
            'confirmed' => true, 'method' => 'cash', 'paid_amount' => '12.50',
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
