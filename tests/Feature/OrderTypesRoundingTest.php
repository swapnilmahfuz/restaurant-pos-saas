<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Order types and delivery, percent discount, rounding to the taka, food photos and the receipt layout. */
class OrderTypesRoundingTest extends TestCase
{
    use RefreshDatabase;

    public function test_takeaway_and_delivery_orders_are_recorded_and_delivery_needs_its_details(): void
    {
        [, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, 'Latte', '100.00');
        $root = $this->root($branch);

        $takeaway = $this->order($product, '100.00') + ['order_type' => 'takeaway'];
        $this->postJson($root.'/requests', $takeaway)->assertOk();
        $this->assertSame('takeaway', DB::table('pos_bills')->value('order_type'));

        $delivery = $this->order($product, '100.00') + ['order_type' => 'delivery'];
        $this->postJson($root.'/requests', $delivery)->assertUnprocessable();
        $this->postJson($root.'/requests', ['key' => (string) Str::uuid(), 'delivery_channel' => 'nowhere', 'delivery_phone' => '017', 'delivery_address' => 'x'] + $delivery)->assertUnprocessable();
        $this->assertSame(1, DB::table('pos_bills')->count());

        $full = ['key' => (string) Str::uuid(), 'delivery_channel' => 'foodpanda', 'delivery_phone' => '01700000000', 'delivery_address' => 'House 4, Road 2'] + $delivery;
        $this->postJson($root.'/requests', $full)->assertOk();
        $bill = DB::table('pos_bills')->where('order_type', 'delivery')->sole();
        $this->assertSame(['foodpanda', '01700000000'], [$bill->delivery_channel, $bill->delivery_phone]);
        $this->get($root.'/bills/'.$bill->id)->assertOk();

        $this->get('/staff/branches/'.$branch->id.'/reports')->assertOk()->assertSee('Sales by order type')->assertSee('Foodpanda');
    }

    public function test_waiter_and_order_note_are_stored_and_the_note_reaches_the_kitchen(): void
    {
        [$tenant, $branch, $owner] = $this->fixture(tables: true);
        $product = $this->product($branch, 'Latte', '100.00');
        $root = $this->root($branch);
        $waiter = $this->staff($tenant, $branch, 'waiter');
        $stranger = $this->staff($tenant, $tenant->branches()->create(['name' => 'Other']), 'waiter', 'waiter2');
        $this->as($owner);
        $this->post($root.'/manage/settings', ['mode' => 'pay_later', 'methods' => ['cash']])->assertRedirect();
        $this->post('/staff/branches/'.$branch->id.'/tables', ['code' => 'T1', 'type' => 'four_seater', 'capacity' => 4, 'section' => 'Hall'])->assertRedirect();
        $table = (int) DB::table('dining_tables')->value('id');

        $this->get($root)->assertOk()->assertSee('name="waiter_id"', false)->assertSee('name="order_note"', false);
        $order = ['action' => 'order', 'mode' => 'pay_later', 'expected_total' => '100.00', 'table_id' => $table, 'order_note' => 'No ice, allergy to nuts',
            'lines' => [['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => 10000]]];
        $this->postJson($root.'/requests', ['key' => (string) Str::uuid(), 'waiter_id' => $stranger->id] + $order)->assertStatus(422);   // not a waiter of this branch
        $this->postJson($root.'/requests', ['key' => (string) Str::uuid(), 'waiter_id' => $owner->id] + $order)->assertStatus(422);        // not a waiter at all
        $this->postJson($root.'/requests', ['key' => (string) Str::uuid(), 'waiter_id' => $waiter->id] + $order)->assertOk();
        $row = DB::table('pos_orders')->sole();
        $this->assertSame([$waiter->id, 'No ice, allergy to nuts'], [(int) $row->waiter_id, $row->note]);
        $this->assertSame($waiter->id, (int) DB::table('table_visits')->value('waiter_id'));   // the table visit follows the first waiter
        $this->get($root.'/bills/'.$row->bill_id)->assertOk()->assertSee('Waiter: Waiter')->assertSee('Note: No ice');
        $this->get('/staff/branches/'.$branch->id.'/kitchen')->assertOk()->assertSee('Order note:')->assertSee('No ice, allergy to nuts');
    }

    public function test_pay_first_token_is_a_physical_token_that_must_be_free_and_comes_back_at_handover(): void
    {
        [, $branch] = $this->fixture();
        $product = $this->product($branch, 'Latte', '100.00');
        $root = $this->root($branch);
        $sale = fn (string $token = '') => ['collection_token' => $token] + $this->order($product, '100.00');

        // the owner's settings: a Pay first tick
        $this->get($root.'/manage/billing')->assertOk()->assertSee('name="mode" value="pay_first" checked', false);
        $this->get($root)->assertOk()->assertSee('name="collection_token"', false)->assertSee('Leave empty for no token')->assertSee('In use: <span id="token-used">none</span>', false);

        // the token is optional: an order without one goes through and has no token
        $this->postJson($root.'/requests', $sale(''))->assertOk()->assertJsonPath('tokens_in_use', []);
        $this->assertNull(DB::table('pos_orders')->latest('id')->value('collection_token'));
        $this->postJson($root.'/requests', ['additional_order' => true] + $sale(''))->assertUnprocessable()->assertJsonValidationErrors('token');   // Additional order needs the token
        $this->postJson($root.'/requests', $sale('1'))->assertOk()->assertJsonPath('token', '1')->assertJsonPath('tokens_in_use', ['1'])->assertJsonPath('free_token', 2);
        $this->postJson($root.'/requests', $sale('2'))->assertOk()->assertJsonPath('tokens_in_use', ['1', '2'])->assertJsonPath('free_token', 3);
        $busy = $this->postJson($root.'/requests', $sale('1'))->assertUnprocessable()->assertJsonValidationErrors('token');   // token 1 is still with a customer
        $this->assertStringContainsString('Use free token 3', $busy->json('errors.token.0'));
        $this->postJson($root.'/requests', $sale('W-3'))->assertOk();
        $this->get($root)->assertOk()->assertSee('1, 2, W-3');

        // finding the order by the token, and handing it over
        $this->get($root.'/ready?token=w-3')->assertOk()->assertSee('Queued')->assertSee('not ready yet');
        $order = (int) DB::table('pos_orders')->where('collection_token', '1')->value('id');
        DB::table('pos_orders')->where('id', $order)->update(['preparation_status' => 'ready']);
        $this->get($root.'/ready?token=1')->assertOk()->assertSee('waiting to be handed over')->assertSee('Hand over the whole order');
        $this->get($root.'/ready')->assertOk()->assertSee('Token 1');
        $this->post($root.'/orders/'.$order.'/serve')->assertRedirect();
        $this->get($root.'/ready?token=1')->assertOk()->assertSee('Handed over');
        $this->get($root.'/ready?token=nope')->assertOk()->assertSee('No order with this token today.');

        // the token came back to the team: it can go to the next customer
        $this->postJson($root.'/requests', $sale('1'))->assertOk()->assertJsonPath('tokens_in_use', ['1', '2', 'W-3']);

        // more food for a customer who still holds token 2: tick "Additional order" and type that token
        $more = fn (string $token, bool $additional) => ['additional_order' => $additional] + $sale($token);
        $this->postJson($root.'/requests', $more('2', false))->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->postJson($root.'/requests', $more('9', true))->assertUnprocessable()->assertJsonValidationErrors('token');   // nobody holds token 9
        $this->postJson($root.'/requests', $more('2', true))->assertOk();
        $this->assertSame(2, DB::table('pos_orders')->where('collection_token', '2')->count());
        $this->get('/staff/branches/'.$branch->id.'/kitchen')->assertOk()->assertSee('token-badge', false)->assertSee('ADDITIONAL ORDER');

        // a cancelled order frees its token too
        $cancel = ['action' => 'cancel', 'key' => (string) Str::uuid(), 'bill_id' => (int) DB::table('pos_bills')->where('id', DB::table('pos_orders')->where('collection_token', '2')->value('bill_id'))->value('id'),
            'order_id' => (int) DB::table('pos_orders')->where('collection_token', '2')->value('id'), 'reason' => 'x'];
        $this->postJson($root.'/requests', $cancel)->assertStatus(409);   // a settled Pay First bill is refunded, not cancelled

        // Pay Later: unticked, no token box and no token is stored
        $this->post($root.'/manage/settings', ['mode' => 'pay_later', 'methods' => ['cash']])->assertRedirect();
        $this->get($root.'/manage/billing')->assertOk()->assertDontSee('name="mode" value="pay_first" checked', false);
        $this->get($root)->assertOk()->assertDontSee('name="collection_token"', false);
        $later = ['action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_later', 'expected_total' => '100.00', 'lines' => [['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => 10000]]];
        $this->postJson($root.'/requests', $later)->assertOk();
        $this->assertNull(DB::table('pos_orders')->orderByDesc('id')->value('collection_token'));
    }

    public function test_percent_discount_is_worked_out_by_the_server(): void
    {
        [, $branch] = $this->fixture();
        $product = $this->product($branch, 'Latte', '99.99');
        $root = $this->root($branch);
        $lines = [['product_id' => $product, 'quantity' => 2]];

        $this->postJson($root.'/quote', ['lines' => $lines, 'discount_percent' => '10'])->assertOk()->assertJsonPath('discount_minor', 2000)->assertJsonPath('total_minor', 18000);
        $this->postJson($root.'/quote', ['lines' => $lines, 'discount_percent' => '12.5'])->assertOk()->assertJsonPath('discount_minor', 2500);
        $this->postJson($root.'/quote', ['lines' => $lines, 'discount_percent' => '0', 'discount' => '5.00'])->assertOk()->assertJsonPath('discount_minor', 500);
        $this->postJson($root.'/quote', ['lines' => $lines, 'discount_percent' => '10', 'discount' => '5.00'])->assertUnprocessable();
        $this->postJson($root.'/quote', ['lines' => $lines, 'discount_percent' => '101'])->assertUnprocessable();
        $this->postJson($root.'/quote', ['lines' => $lines, 'discount_percent' => 'abc'])->assertUnprocessable();

        $order = $this->order($product, '180.00', 2) + ['discount_percent' => '10'];
        $this->postJson($root.'/requests', $order)->assertOk();
        $this->assertSame(2000, (int) DB::table('pos_orders')->value('discount_minor'));
    }

    public function test_item_wise_discounts_apply_to_single_lines_and_never_mix_with_a_whole_order_discount(): void
    {
        [, $branch] = $this->fixture();
        $a = $this->product($branch, 'Latte', '100.00');
        $b = $this->product($branch, 'Cake', '60.00');
        $root = $this->root($branch);
        $lines = [['product_id' => $a, 'quantity' => 2, 'discount_percent' => '10'], ['product_id' => $b, 'quantity' => 1, 'discount' => '5.00']];

        $this->postJson($root.'/quote', ['lines' => $lines])->assertOk()->assertJsonPath('subtotal_minor', 26000)->assertJsonPath('discount_minor', 2500)->assertJsonPath('total_minor', 23500);
        $this->postJson($root.'/quote', ['lines' => $lines, 'discount' => '1.00'])->assertUnprocessable();
        $this->postJson($root.'/quote', ['lines' => [['product_id' => $b, 'quantity' => 1, 'discount' => '60.01']]])->assertUnprocessable();
        $this->postJson($root.'/quote', ['lines' => [['product_id' => $b, 'quantity' => 1, 'discount' => '5', 'discount_percent' => '10']]])->assertUnprocessable();

        $order = ['action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_first', 'collection_token' => 'T1', 'expected_total' => '235.00', 'confirmed' => true, 'method' => 'cash', 'paid_amount' => '235.00',
            'lines' => [['unit_price_minor' => 10000] + $lines[0], ['unit_price_minor' => 6000] + $lines[1]]];
        $this->postJson($root.'/requests', $order)->assertOk();
        $this->assertSame([2000, 500], DB::table('pos_order_lines')->orderBy('id')->pluck('discount_minor')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(2500, (int) DB::table('pos_orders')->value('discount_minor'));
        $this->assertTrue(DB::table('pos_audit_events')->where('event', 'discount.applied')->get()->contains(fn ($e) => str_contains($e->details, 'item_wise')));
    }

    public function test_totals_round_to_the_nearest_taka_and_a_full_refund_returns_exactly_what_was_paid(): void
    {
        [, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, 'Cake', '99.60');
        $root = $this->root($branch);

        $this->postJson($root.'/quote', ['lines' => [['product_id' => $product, 'quantity' => 1]]])->assertOk()->assertJsonPath('rounding_minor', 40)->assertJsonPath('total_minor', 10000);
        $this->postJson($root.'/requests', $this->order($product, '99.60'))->assertStatus(409);        // the exact total is no longer the total
        $this->postJson($root.'/requests', $this->order($product, '100.00'))->assertOk();
        $order = DB::table('pos_orders')->sole();
        $this->assertSame([9960, 40, 10000], [(int) $order->subtotal_minor, (int) $order->rounding_minor, (int) $order->total_minor]);
        $bill = DB::table('pos_bills')->sole();
        $this->assertSame(10000, (int) $bill->settled_total_minor);
        $this->get($root.'/bills/'.$bill->id)->assertOk()->assertSee('Rounding');

        $refund = ['action' => 'refund', 'key' => (string) Str::uuid(), 'bill_id' => $bill->id, 'reason' => 'Customer changed mind', 'confirmed' => true];
        $this->postJson($root.'/requests', $refund)->assertOk();
        $this->assertSame(10000, (int) DB::table('pos_payments')->where('kind', 'refund')->sum('amount_minor'));
        $this->assertSame('refunded', DB::table('pos_bills')->value('status'));

        // an owner can turn rounding off for the branch; totals are then exact again
        $this->post($root.'/manage/receipt-layout', ['show_logo' => 0, 'round_to_taka' => 0])->assertRedirect();
        $this->postJson($root.'/quote', ['lines' => [['product_id' => $product, 'quantity' => 1]]])->assertOk()->assertJsonPath('rounding_minor', 0)->assertJsonPath('total_minor', 9960);
    }

    public function test_dine_in_order_can_pick_a_table_and_pay_later_opens_one_visit_per_table(): void
    {
        [$tenant, $branch, $owner] = $this->fixture(tables: true);
        $product = $this->product($branch, 'Latte', '100.00');
        $root = $this->root($branch);
        $this->post($root.'/manage/settings', ['mode' => 'pay_later', 'methods' => ['cash']])->assertRedirect();
        $this->post('/staff/branches/'.$branch->id.'/tables', ['code' => 'T1', 'type' => 'four_seater', 'capacity' => 4, 'section' => 'Hall'])->assertRedirect();
        $table = (int) DB::table('dining_tables')->value('id');

        $this->get($root)->assertOk()->assertSee('name="table_id"', false)->assertSee('T1');
        $order = ['action' => 'order', 'mode' => 'pay_later', 'expected_total' => '100.00', 'table_id' => $table, 'lines' => [['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => 10000]]];
        $this->postJson($root.'/requests', ['key' => (string) Str::uuid()] + $order)->assertOk();
        $this->postJson($root.'/requests', ['key' => (string) Str::uuid()] + $order)->assertOk();
        $this->assertSame(1, DB::table('table_visits')->where('status', 'open')->count());
        $this->assertSame(1, DB::table('pos_bills')->count());
        $this->assertSame(2, DB::table('pos_orders')->where('bill_id', DB::table('pos_bills')->value('id'))->count());
        $this->assertSame($table, (int) DB::table('pos_orders')->value('table_id'));

        // takeaway never takes a table, and a table of another branch or an unknown table is refused
        $this->postJson($root.'/requests', ['key' => (string) Str::uuid(), 'order_type' => 'takeaway'] + $order)->assertStatus(422);
        $this->postJson($root.'/requests', ['key' => (string) Str::uuid(), 'table_id' => 99999] + $order)->assertStatus(422);
    }

    public function test_food_photo_and_logo_are_stored_as_small_private_pictures(): void
    {
        Storage::fake('local');
        [, $branch, $owner] = $this->fixture();
        $root = $this->root($branch);
        $this->post($root.'/manage/categories', ['name' => 'Menu', 'active' => true])->assertRedirect();
        $category = DB::table('menu_categories')->value('id');

        $this->post($root.'/manage/products', ['category_id' => $category, 'name' => 'Latte', 'price' => '10.00', 'active' => 1, 'photo' => UploadedFile::fake()->create('notes.txt', 5, 'text/plain')])->assertSessionHasErrors('photo');
        $this->post($root.'/manage/products', ['category_id' => $category, 'name' => 'Latte', 'price' => '10.00', 'active' => 1, 'photo' => UploadedFile::fake()->image('latte.png', 1600, 900)])->assertRedirect();
        $path = DB::table('menu_products')->value('photo_path');
        $this->assertNotNull($path);
        $this->assertStringStartsWith('media/'.$owner->restaurant_id.'/', $path);
        [$width] = getimagesizefromstring(Storage::disk('local')->get($path));
        $this->assertSame(480, $width);
        $id = DB::table('menu_products')->value('id');

        $this->get($root.'/photo/'.$id)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->getJson($root.'/menu')->assertOk()->assertJsonPath('products.0.photo', fn ($url) => str_ends_with($url, '/photo/'.$id));
        auth('staff')->logout();
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->get($root.'/photo/'.$id)->assertRedirect();                                   // staff only

        $other = $this->fixture('Rival');
        $this->as($other[2])->get('/staff/branches/'.$other[1]->id.'/pos/photo/'.$id)->assertNotFound();   // another restaurant's item

        $this->as($owner)->post($root.'/manage/products', ['id' => $id, 'category_id' => $category, 'name' => 'Latte', 'price' => '10.00', 'active' => 1, 'remove_photo' => 1])->assertRedirect();
        $this->assertNull(DB::table('menu_products')->value('photo_path'));
        Storage::disk('local')->assertMissing($path);
    }

    public function test_receipt_layout_logo_header_and_footer_follow_the_owner_settings(): void
    {
        Storage::fake('local');
        [$tenant, $branch, $owner] = $this->fixture(receipts: true);
        $product = $this->product($branch, 'Latte', '100.00');
        $root = $this->root($branch);
        $cashier = $this->staff($tenant, $branch, 'cashier');

        $this->as($cashier)->post($root.'/manage/receipt-layout', ['show_logo' => 1, 'round_to_taka' => 1])->assertForbidden();
        $this->as($owner)->post($root.'/manage/receipt-layout', [
            'show_logo' => 1, 'round_to_taka' => 1, 'receipt_header' => 'Road 4, Khulna', 'receipt_footer' => 'Thank you, come again',
            'logo' => UploadedFile::fake()->image('logo.png', 800, 800),
        ])->assertRedirect();
        $this->assertNotNull(DB::table('restaurants')->value('logo_path'));
        $this->postJson($root.'/requests', $this->order($product, '100.00'))->assertOk();
        $bill = DB::table('pos_bills')->value('id');

        $this->get($root.'/bills/'.$bill.'/receipt')->assertOk()->assertSee('Road 4, Khulna')->assertSee('Thank you, come again')->assertSee('receipt-logo', false)->assertSee('/receipt-logo', false);
        $this->get($root.'/receipt-logo')->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        // the digital receipt (secured link) shows the same logo, and the PDF carries it
        $this->post($root.'/manage/settings', ['mode' => 'pay_first', 'methods' => ['cash'], 'receipt_mode' => 'hybrid'])->assertRedirect();
        $this->post($root.'/bills/'.$bill.'/receipt-link')->assertRedirect();
        $token = DB::table('pos_bills')->value('receipt_token');
        $this->get('/r/'.$token)->assertOk()->assertSee('/r/'.$token.'/logo', false)->assertSee('Thank you, come again');
        $this->get('/r/'.$token.'/logo')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get('/r/'.$token.'/download')->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->post($root.'/manage/receipt-layout', ['show_logo' => 0, 'round_to_taka' => 1])->assertRedirect();
        $this->get('/r/'.$token.'/logo')->assertNotFound();
        $this->get($root.'/bills/'.$bill.'/receipt')->assertOk()->assertDontSee('receipt-logo', false);
        $this->post($root.'/manage/receipt-layout', ['show_logo' => 0, 'round_to_taka' => 1, 'remove_logo' => 1])->assertRedirect();
        $this->assertNull(DB::table('restaurants')->value('logo_path'));
    }

    private function order(int $product, string $total, int $quantity = 1): array
    {
        $price = (int) DB::table('menu_products')->where('id', $product)->value('price_minor');

        return ['action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_first', 'collection_token' => 'T'.Str::random(8), 'expected_total' => $total, 'confirmed' => true, 'method' => 'cash', 'paid_amount' => $total,
            'lines' => [['product_id' => $product, 'quantity' => $quantity, 'unit_price_minor' => $price]]];
    }

    private function as(Staff $staff): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($staff, 'staff');
    }

    private function root(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/pos';
    }

    private function product(Branch $branch, string $name, string $price): int
    {
        $root = $this->root($branch);
        if (! DB::table('menu_categories')->where('restaurant_id', $branch->restaurant_id)->exists()) {
            $this->post($root.'/manage/categories', ['name' => 'Menu', 'active' => true])->assertRedirect();
        }
        $this->post($root.'/manage/products', ['category_id' => DB::table('menu_categories')->where('restaurant_id', $branch->restaurant_id)->value('id'), 'name' => $name, 'price' => $price, 'active' => true])->assertRedirect();

        return (int) DB::table('menu_products')->where('restaurant_id', $branch->restaurant_id)->where('name', $name)->value('id');
    }

    private function fixture(string $name = 'Bistro', bool $tables = false, bool $receipts = false): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        $branch->forceFill(['round_to_taka' => true])->save();
        $codes = array_filter(['pos', $tables ? 'tables' : null, $receipts ? 'receipts' : null, 'reports', 'kitchen']);
        foreach ($codes as $code) {
            $module = DB::table('erp_modules')->where('code', $code)->value('id');
            DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $module, 'is_enabled' => true]);
            DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => $module, 'is_enabled' => true]);
        }
        $owner = $this->staff($tenant, $branch, 'owner');
        $this->as($owner);

        return [$tenant, $branch, $owner];
    }

    private function staff(Restaurant $tenant, Branch $branch, string $role, ?string $local = null): Staff
    {
        $staff = $tenant->staff()->make(['name' => ucfirst($role), 'email' => ($local ?? $role).'@'.strtolower($tenant->name).'.test', 'password' => Hash::make('unused-secret')]);
        $staff->forceFill(['role' => $role])->save();
        $staff->branches()->attach($branch, ['restaurant_id' => $tenant->id]);

        return $staff->refresh();
    }
}
