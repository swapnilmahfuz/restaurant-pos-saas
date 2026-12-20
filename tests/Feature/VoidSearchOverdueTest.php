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

/** Void password, history search and the 30-minute overdue warning. */
class VoidSearchOverdueTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_void_password_is_set_by_the_owner_and_asked_for_cancel_void_and_refund(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $cashier = $this->staff($tenant, $branch, 'cashier');
        $product = $this->product($branch, $owner);
        $root = $this->pos($branch);
        $this->as($owner);

        // not set yet: the actions are limited by permissions only, and the page says so
        $this->get($root.'/manage/void-pin')->assertOk()->assertSee('No void password is set yet');
        $paid = $this->postJson($root.'/requests', $this->order($product))->assertOk()->json();
        $billOne = DB::table('pos_bills')->value('id');

        // only the owner sets it, and only with their own password
        $this->as($cashier)->post($root.'/manage/void-password', ['current_password' => 'unused-secret', 'void_password' => 'void-123', 'void_password_confirmation' => 'void-123'])->assertForbidden();
        $this->as($owner)->post($root.'/manage/void-password', ['current_password' => 'wrong', 'void_password' => 'void-123', 'void_password_confirmation' => 'void-123'])->assertSessionHasErrors('current_password');
        $this->post($root.'/manage/void-password', ['current_password' => 'unused-secret', 'void_password' => 'abc', 'void_password_confirmation' => 'abc'])->assertSessionHasErrors('void_password');
        $this->post($root.'/manage/void-password', ['current_password' => 'unused-secret', 'void_password' => 'void-123', 'void_password_confirmation' => 'void-123'])->assertRedirect();
        $this->assertTrue(Hash::check('void-123', DB::table('restaurants')->where('id', $tenant->id)->value('void_password')));
        $this->get($root.'/bills/'.$billOne)->assertOk()->assertSee('Void password');
        $this->assertStringNotContainsString('void-123', (string) DB::table('pos_audit_events')->pluck('details')->implode(' '));

        // a refund without the password, or with a wrong one, changes nothing
        $refund = ['action' => 'refund', 'bill_id' => $billOne, 'reason' => 'Wrong dish', 'confirmed' => true, 'method' => 'cash'];
        $this->postJson($root.'/requests', $refund + ['key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('void_password');
        $this->postJson($root.'/requests', $refund + ['key' => (string) Str::uuid(), 'void_password' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors('void_password');
        $this->assertSame('settled', DB::table('pos_bills')->where('id', $billOne)->value('status'));
        $this->assertSame(2, DB::table('pos_audit_events')->where('event', 'void_password.failed')->count());

        // the right password lets the owner refund; it is never stored with the request
        $this->postJson($root.'/requests', $refund + ['key' => (string) Str::uuid(), 'void_password' => 'void-123'])->assertOk();
        $this->assertSame('refunded', DB::table('pos_bills')->where('id', $billOne)->value('status'));
        $this->assertStringNotContainsString('void-123', json_encode(DB::table('pos_requests')->get()));

        // cancel and void ask for it as well (pay later keeps the bill open)
        $this->post($root.'/manage/settings', ['mode' => 'pay_later', 'cutoff' => DB::table('branches')->value('business_day_cutoff'), 'methods' => ['cash']])->assertRedirect();
        $this->postJson($root.'/requests', $this->later($product))->assertOk();
        $open = DB::table('pos_bills')->where('status', 'open')->value('id');
        $void = ['action' => 'void', 'bill_id' => $open, 'reason' => 'Walked out'];
        $this->postJson($root.'/requests', $void + ['key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('void_password');
        $this->postJson($root.'/requests', $void + ['key' => (string) Str::uuid(), 'void_password' => 'void-123'])->assertOk();
        $this->assertSame('voided', DB::table('pos_bills')->where('id', $open)->value('status'));
        $this->assertNotNull($paid);
    }

    public function test_simple_void_window_refunds_any_amount_from_zero_up_to_what_was_paid(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, $owner);
        $root = $this->pos($branch);
        $this->as($owner);
        $this->post($root.'/manage/void-password', ['current_password' => 'unused-secret', 'void_password' => 'void-123', 'void_password_confirmation' => 'void-123'])->assertRedirect();
        $this->postJson($root.'/requests', $this->order($product))->assertOk();
        $bill = DB::table('pos_bills')->value('id');
        $paid = (int) DB::table('pos_payments')->where('bill_id', $bill)->where('kind', 'payment')->sum('amount_minor');

        $this->get($root.'/history')->assertOk()->assertSee('Refundable amount')->assertSee('Void PIN');
        $post = fn (array $extra) => $this->post($root.'/bills/'.$bill.'/reverse', ['key' => (string) Str::uuid()] + $extra);
        $post(['amount' => '0'])->assertSessionHasErrors('void_password');
        $post(['void_password' => 'void-123', 'amount' => number_format(($paid + 1) / 100, 2, '.', '')])->assertSessionHasErrors('amount');
        $this->assertSame('settled', DB::table('pos_bills')->where('id', $bill)->value('status'));

        $post(['void_password' => 'void-123', 'amount' => '0'])->assertRedirect();
        $this->assertSame('refunded', DB::table('pos_bills')->where('id', $bill)->value('status'));
        $this->assertSame(0, (int) DB::table('pos_payments')->where('bill_id', $bill)->where('kind', 'refund')->sum('amount_minor'));

        $this->postJson($root.'/requests', $this->order($product, ['collection_token' => '88']))->assertOk();
        $second = DB::table('pos_bills')->where('status', 'settled')->value('id');
        $this->post($root.'/bills/'.$second.'/reverse', ['key' => (string) Str::uuid(), 'void_password' => 'void-123', 'amount' => number_format($paid / 200, 2, '.', '')])->assertRedirect();
        $this->assertSame((int) round($paid / 2), (int) DB::table('pos_payments')->where('bill_id', $second)->where('kind', 'refund')->sum('amount_minor'));
        $this->assertSame('refunded', DB::table('pos_bills')->where('id', $second)->value('status'));

        // an unpaid bill is simply voided, and the amount is ignored
        $this->post($root.'/manage/settings', ['mode' => 'pay_later', 'cutoff' => DB::table('branches')->value('business_day_cutoff'), 'methods' => ['cash']])->assertRedirect();
        $this->postJson($root.'/requests', $this->later($product))->assertOk();
        $open = DB::table('pos_bills')->where('status', 'open')->value('id');
        $this->post($root.'/bills/'.$open.'/reverse', ['key' => (string) Str::uuid(), 'void_password' => 'void-123', 'amount' => '5'])->assertRedirect();
        $this->assertSame('voided', DB::table('pos_bills')->where('id', $open)->value('status'));
    }

    public function test_wrong_void_passwords_lock_the_person_out_for_a_while(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, $owner);
        $root = $this->pos($branch);
        $this->as($owner);
        $this->post($root.'/manage/void-password', ['current_password' => 'unused-secret', 'void_password' => 'void-123', 'void_password_confirmation' => 'void-123'])->assertRedirect();
        $this->postJson($root.'/requests', $this->order($product))->assertOk();
        $bill = DB::table('pos_bills')->value('id');
        $refund = ['action' => 'refund', 'bill_id' => $bill, 'reason' => 'x', 'confirmed' => true, 'method' => 'cash'];

        for ($i = 0; $i < 5; $i++) {
            $this->postJson($root.'/requests', $refund + ['key' => (string) Str::uuid(), 'void_password' => 'bad'.$i])->assertUnprocessable();
        }
        $this->postJson($root.'/requests', $refund + ['key' => (string) Str::uuid(), 'void_password' => 'void-123'])
            ->assertUnprocessable()->assertJsonPath('errors.void_password.0', 'Too many wrong void passwords. Wait a few minutes and try again.');
        $this->assertSame('settled', DB::table('pos_bills')->where('id', $bill)->value('status'));
    }

    public function test_history_lists_orders_and_finds_them_by_order_number_or_token_and_date(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, $owner);
        $root = $this->pos($branch);
        $this->as($owner);
        $this->postJson($root.'/requests', $this->order($product, ['collection_token' => 'W-7']))->assertOk();
        $this->postJson($root.'/requests', $this->order($product, ['collection_token' => 'K-2']))->assertOk();
        $refs = DB::table('pos_orders')->orderBy('id')->pluck('order_ref')->all();
        $today = DB::table('pos_orders')->value('business_date');

        $this->assertMatchesRegularExpression('/^\d{6}$/', $refs[0]);
        $this->assertNotSame($refs[0], $refs[1]);
        $this->get($root.'/history')->assertOk()->assertSee($refs[0])->assertSee($refs[1])->assertSee('W-7')->assertDontSee('Bill #');
        $this->get($root.'/history?q=w-7')->assertOk()->assertSee($refs[0])->assertDontSee($refs[1]);
        $this->get($root.'/history?q='.$refs[1])->assertOk()->assertSee($refs[1])->assertDontSee($refs[0]);
        $this->get($root.'/history?q=K-2&date='.$today)->assertOk()->assertSee($refs[1])->assertDontSee($refs[0]);
        $this->get($root.'/history?q=K-2&date=2020-01-01')->assertOk()->assertSee('No orders found.');
        $this->get($root.'/history?date=2020-01-01')->assertOk()->assertSee('No orders found.');
        $this->get($root.'/history?date=not-a-date')->assertSessionHasErrors('date');
        $this->get($root.'/history?sort=highest')->assertOk();
        $this->get($root.'/history?sort=bogus')->assertSessionHasErrors('sort');
        $this->get($root.'/history')->assertSee('Receipt')->assertSee('Details');

        // another restaurant's bills never show up, whatever is typed
        [$rival, $rivalBranch, $rivalOwner] = $this->fixture('Rival');
        $rivalProduct = $this->product($rivalBranch, $rivalOwner);
        $this->postJson($this->pos($rivalBranch).'/requests', $this->order($rivalProduct, ['collection_token' => 'R-9']))->assertOk();
        $this->as($owner)->get($root.'/history?q=R-9')->assertOk()->assertDontSee('Token R-9');
        $this->assertNotNull($rival);
    }

    public function test_orders_not_ready_after_30_minutes_raise_a_warning_until_ready(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, $owner);
        $root = $this->pos($branch);
        $kitchen = '/staff/branches/'.$branch->id.'/kitchen';
        $this->as($owner);
        $this->postJson($root.'/requests', $this->order($product))->assertOk();
        $order = DB::table('pos_orders')->value('id');

        $this->get($kitchen)->assertOk()->assertDontSee('waiting more than 30 minutes');
        Carbon::setTestNow(now()->addMinutes(29));
        $this->get($kitchen)->assertDontSee('waiting more than 30 minutes');
        Carbon::setTestNow(now()->addMinutes(2));
        $this->get($kitchen)->assertSee('1 order waiting more than 30 minutes')->assertSee('late');
        $this->get($root)->assertOk()->assertSee('1 order waiting more than 30 minutes');

        // ready clears the warning even while the food waits to be handed over
        DB::table('pos_order_lines')->where('order_id', $order)->update(['ready_at' => now()]);
        $this->post($kitchen.'/orders/'.$order.'/ready')->assertRedirect();
        $this->get($kitchen)->assertDontSee('waiting more than 30 minutes');
        $this->get($root)->assertDontSee('waiting more than 30 minutes');
    }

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
