<?php

namespace Tests\Feature;

use App\Domain\Pos\Permissions;
use App\Models\Branch;
use App\Models\CentralAdmin;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Phase 1 hardening: permissions (D7, D8), daily order numbers (D9, D13), refunded orders (D10), passwords (D11), checks (D12). */
class HardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_cashiers_may_discount_by_default_and_the_discount_is_audited(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $cashier = $this->staff($tenant, $branch, 'cashier');
        $root = $this->root($branch);
        $product = $this->product($branch, $owner);

        $this->as($cashier)->get($root)->assertOk()->assertSee('Discount')->assertDontSee('VAT amount')->assertDontSee('Menu and settings');
        $this->as($cashier)->postJson($root.'/requests', $this->order($product, ['discount' => '2.50', 'expected_total' => '10.00', 'paid_amount' => '10.00']))->assertOk();

        $this->assertDatabaseHas('pos_orders', ['discount_minor' => 250, 'total_minor' => 1000]);
        $event = DB::table('pos_audit_events')->where('event', 'discount.applied')->sole();
        $this->assertSame($cashier->id, (int) $event->staff_id);
        $this->assertSame(250, json_decode($event->details, true)['discount_minor']);
    }

    public function test_owner_can_switch_actions_off_per_role_and_only_for_that_restaurant(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        [$other, $otherBranch, $otherOwner] = $this->fixture('Other');
        $cashier = $this->staff($tenant, $branch, 'cashier');
        $otherCashier = $this->staff($other, $otherBranch, 'cashier');
        $root = $this->root($branch);
        $product = $this->product($branch, $owner);
        $this->as($otherOwner);
        $otherProduct = $this->product($otherBranch, $otherOwner);

        // the owner turns discounts off for cashiers (manager keeps all defaults)
        $this->as($owner)->post($root.'/manage/permissions', ['allow' => [
            'manager' => array_keys(Permissions::ACTIONS), 'cashier' => ['pos.settle'],
        ]])->assertRedirect();
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'permissions.changed', 'staff_id' => $owner->id]);

        $discounted = ['discount' => '1.00', 'expected_total' => '11.50', 'paid_amount' => '11.50'];
        $this->as($cashier)->postJson($root.'/requests', $this->order($product, $discounted))->assertForbidden();
        $this->postJson($root.'/requests', $this->order($product))->assertOk();
        // the other restaurant's cashier is unaffected
        $this->as($otherCashier)->postJson($this->root($otherBranch).'/requests', $this->order($otherProduct, $discounted))->assertOk();

        // only the owner can change permissions, and only through their own restaurant
        $manager = $this->staff($tenant, $branch, 'manager');
        $this->as($manager)->post($root.'/manage/permissions', ['allow' => ['cashier' => ['pos.discount']]])->assertForbidden();
        $this->as($cashier)->post($root.'/manage/permissions', ['allow' => []])->assertForbidden();
        $this->as($otherOwner)->post($root.'/manage/permissions', ['allow' => []])->assertNotFound();
        $this->as($owner)->post($root.'/manage/permissions', ['allow' => ['cashier' => ['pos.bogus']]])->assertSessionHasErrors();

        // refunds: allowed for managers by default, revoked by the owner at once
        $paid = DB::table('pos_bills')->where('restaurant_id', $tenant->id)->where('status', 'settled')->sole();
        $refund = ['action' => 'refund', 'key' => (string) Str::uuid(), 'bill_id' => $paid->id, 'reason' => 'Returned', 'confirmed' => true];
        $this->as($owner)->post($root.'/manage/permissions', ['allow' => [
            'manager' => ['pos.discount', 'pos.charges', 'pos.cancel', 'pos.void', 'pos.menu'], 'cashier' => [],
        ]])->assertRedirect();
        $this->as($manager)->postJson($root.'/requests', $refund)->assertForbidden();
        $this->as($owner)->postJson($root.'/requests', array_replace($refund, ['key' => (string) Str::uuid()]))->assertOk();
    }

    public function test_short_order_numbers_restart_each_business_day_and_follow_the_owner_cutoff(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $second = $tenant->branches()->create(['name' => 'Second']);
        $this->grant($tenant, $second);
        $owner->branches()->attach($second, ['restaurant_id' => $tenant->id]);
        $root = $this->root($branch);
        $product = $this->product($branch, $owner);
        $this->as($owner)->post($this->root($second).'/manage/availability', ['product_id' => $product, 'available' => true])->assertRedirect();

        // 22:00 UTC on the 13th is 04:00 on the 14th in Asia/Dhaka
        Carbon::setTestNow('2026-12-13 22:00:00');
        $this->sell($root, $product);
        $this->sell($root, $product);
        $this->sell($this->root($second), $product);
        $this->assertSame([1, 2], DB::table('pos_orders')->where('branch_id', $branch->id)->orderBy('id')->pluck('day_number')->all());
        $this->assertSame([1], DB::table('pos_orders')->where('branch_id', $second->id)->pluck('day_number')->all());
        $this->assertSame('2026-12-14', DB::table('pos_orders')->where('branch_id', $branch->id)->value('business_date'));

        // the owner moves the day start to 06:00: 04:00 now belongs to the 13th, whose counter is empty
        $this->post($root.'/manage/settings', ['mode' => 'pay_first', 'methods' => ['cash'], 'cutoff' => '06:00'])->assertRedirect();
        $this->sell($root, $product);
        $this->assertDatabaseHas('pos_orders', ['branch_id' => $branch->id, 'business_date' => '2026-12-13', 'day_number' => 1]);

        // next morning the 14th starts again at 1
        Carbon::setTestNow('2026-12-14 02:00:00');
        $this->sell($root, $product);
        $this->assertDatabaseHas('pos_orders', ['branch_id' => $branch->id, 'business_date' => '2026-12-14', 'day_number' => 1]);

        $this->post($root.'/manage/settings', ['mode' => 'pay_first', 'methods' => ['cash'], 'cutoff' => '25:99'])->assertSessionHasErrors('cutoff');
        $manager = $this->staff($tenant, $branch, 'manager');
        $this->as($manager)->post($root.'/manage/settings', ['mode' => 'pay_first', 'methods' => ['cash'], 'cutoff' => '01:00'])->assertForbidden();
        $this->assertSame('06:00', Branch::find($branch->id)->business_day_cutoff);
        $this->assertSame(1, DB::table('pos_orders')->selectRaw('count(*) c')->groupBy('restaurant_id', 'branch_id', 'business_date', 'day_number')->get()->max('c'));
    }

    public function test_a_refund_marks_its_orders_refunded_and_keeps_the_original_totals(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $root = $this->root($branch);
        $product = $this->product($branch, $owner);
        $url = $this->as($owner)->postJson($root.'/requests', $this->order($product))->assertOk()->json('bill_url');
        $bill = DB::table('pos_bills')->sole();

        $this->postJson($root.'/requests', ['action' => 'refund', 'key' => (string) Str::uuid(), 'bill_id' => $bill->id, 'reason' => 'Returned', 'confirmed' => true])->assertOk();

        $this->assertDatabaseHas('pos_orders', ['bill_id' => $bill->id, 'status' => 'refunded', 'preparation_status' => 'cancelled']);
        $this->assertDatabaseHas('pos_bills', ['id' => $bill->id, 'status' => 'refunded', 'settled_total_minor' => 1250]);
        $this->get($url)->assertOk()->assertSee('Refunded')->assertSee('12.50');
    }

    public function test_owner_resets_passwords_inside_their_restaurant_and_the_old_session_ends(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        [$other, , $otherOwner] = $this->fixture('Other');
        $cashier = $this->staff($tenant, $branch, 'cashier', 'old-password');
        $manager = $this->staff($tenant, $branch, 'manager');

        $this->as($cashier)->get('/staff/branches/'.$branch->id)->assertOk();
        $this->as($manager)->get('/staff/team')->assertForbidden();
        $this->as($manager)->post('/staff/team/'.$cashier->id.'/password', ['password' => 'abcdef'])->assertForbidden();
        $this->as($owner)->get('/staff/team')->assertOk()->assertSee($cashier->email)->assertDontSee($otherOwner->email);
        $this->post('/staff/team/'.$otherOwner->id.'/password', ['password' => 'abcdef'])->assertNotFound();
        $this->post('/staff/team/'.$cashier->id.'/password', ['password' => 'abcde'])->assertSessionHasErrors('password');
        $this->post('/staff/team/'.$cashier->id.'/password', ['password' => 'abcdef'])->assertRedirect('/staff/team');

        $this->assertTrue(Hash::check('abcdef', $cashier->fresh()->password));
        $this->assertTrue(Hash::check('unused-secret', $otherOwner->fresh()->password));
        $this->assertDatabaseHas('commercial_audit_events', ['event' => 'staff.password_reset', 'restaurant_id' => $tenant->id, 'actor_id' => $owner->id]);
        $this->assertStringNotContainsString('abcdef', (string) DB::table('commercial_audit_events')->pluck('details')->implode(' '));
    }

    public function test_a_reset_signs_out_the_browser_that_was_already_logged_in(): void
    {
        [$tenant, $branch] = $this->fixture();
        $cashier = $this->staff($tenant, $branch, 'cashier', 'old-password');

        $this->post('/staff/login', ['restaurant_email' => $tenant->email, 'email' => $cashier->email, 'password' => 'old-password'])->assertRedirect('/staff');
        $this->get('/staff')->assertOk();

        DB::table('staff')->where('id', $cashier->id)->update(['password' => Hash::make('brand-new-pass')]);
        $this->app['auth']->forgetGuards();

        $this->get('/staff')->assertRedirect('/staff/login');
    }

    public function test_staff_change_their_own_password_with_the_current_one(): void
    {
        [$tenant, $branch] = $this->fixture();
        $cashier = $this->staff($tenant, $branch, 'cashier', 'old-password');
        $this->as($cashier);

        $this->post('/staff/password', ['current_password' => 'wrong', 'password' => 'new-pass', 'password_confirmation' => 'new-pass'])->assertSessionHasErrors('current_password');
        $this->post('/staff/password', ['current_password' => 'old-password', 'password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->post('/staff/password', ['current_password' => 'old-password', 'password' => 'new-pass', 'password_confirmation' => 'other'])->assertSessionHasErrors('password');
        $this->post('/staff/password', ['current_password' => 'old-password', 'password' => 'old-password', 'password_confirmation' => 'old-password'])->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check('old-password', $cashier->fresh()->password));
        $this->post('/staff/password', ['current_password' => 'old-password', 'password' => 'new-pass', 'password_confirmation' => 'new-pass'])->assertRedirect('/staff/password');
        $this->assertTrue(Hash::check('new-pass', $cashier->fresh()->password));
        $this->assertDatabaseHas('commercial_audit_events', ['event' => 'staff.password_changed', 'actor_id' => $cashier->id]);
    }

    public function test_central_can_create_staff_with_a_six_character_password_but_admins_keep_the_long_rule(): void
    {
        $tenant = Restaurant::create(['name' => 'Bistro', 'email' => 'bistro@example.test']);
        $tenant->forceFill(['approval_status' => 'approved', 'is_active' => true])->save();
        $admin = CentralAdmin::create(['email' => 'root@example.test', 'password' => Hash::make('a-long-central-password')])->refresh();

        $this->actingAs($admin, 'central')->post('/central/restaurants/'.$tenant->id.'/staff', ['name' => 'Sam', 'email' => 'sam@example.test', 'password' => 'abcde'])->assertSessionHasErrors('password');
        $this->post('/central/restaurants/'.$tenant->id.'/staff', ['name' => 'Sam', 'email' => 'sam@example.test', 'password' => 'abcdef'])->assertRedirect();
        $this->assertDatabaseHas('staff', ['restaurant_id' => $tenant->id, 'email' => 'sam@example.test']);
    }

    public function test_the_database_rejects_unknown_statuses_on_mariadb(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('CHECK constraints are only added on MariaDB/MySQL (SQLite cannot add them to existing tables).');
        }
        [$tenant, $branch, $owner] = $this->fixture();
        $this->as($owner)->postJson($this->root($branch).'/requests', $this->order($this->product($branch, $owner)))->assertOk();

        foreach ([['pos_bills', ['status' => 'frozen']], ['pos_orders', ['status' => 'lost']], ['pos_payments', ['method' => 'crypto']], ['branches', ['pos_billing_mode' => 'free']]] as [$table, $change]) {
            try {
                DB::table($table)->limit(1)->update($change);
                $this->fail("{$table} accepted {$change[array_key_first($change)]}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('CONSTRAINT', $e->getMessage());
            }
        }
    }

    public function test_migration_numbers_existing_orders_and_marks_refunded_ones(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, $owner);
        $this->as($owner);
        foreach (range(1, 3) as $i) {
            $this->sell($this->root($branch), $product);
        }
        DB::table('pos_bills')->where('id', DB::table('pos_bills')->min('id'))->update(['status' => 'refunded']);

        $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_12_14_000000_harden_core_pos.php', '--force' => true])->assertSuccessful();
        DB::table('pos_orders')->whereIn('id', DB::table('pos_orders')->pluck('id'))->update(['status' => 'accepted']);
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $this->assertSame([1, 2, 3], DB::table('pos_orders')->orderBy('id')->pluck('day_number')->all());
        $this->assertSame(['refunded', 'accepted', 'accepted'], DB::table('pos_orders')->orderBy('id')->pluck('status')->all());
        $this->assertSame(3, (int) DB::table('pos_order_counters')->sum('last_number'));
    }

    // ---- helpers

    /** Switch the signed-in staff member the way a different browser would: a fresh session. */
    private function as(Staff $staff): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($staff, 'staff');
    }

    private function sell(string $root, int $product): void
    {
        $this->postJson($root.'/requests', $this->order($product))->assertOk();
    }

    private function fixture(string $name = 'Bistro'): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $this->module(), 'is_enabled' => true]);
        $this->grant($tenant, $branch);

        return [$tenant, $branch, $this->staff($tenant, $branch, 'owner')];
    }

    private function module(): int
    {
        return DB::table('erp_modules')->where('code', 'pos')->value('id');
    }

    private function grant(Restaurant $tenant, Branch $branch): void
    {
        DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => $this->module(), 'is_enabled' => true]);
    }

    private function staff(Restaurant $tenant, Branch $branch, string $role, string $password = 'unused-secret'): Staff
    {
        $staff = $tenant->staff()->make(['name' => ucfirst($role), 'email' => $role.'@'.strtolower($tenant->name).'.test', 'password' => $password === 'unused-secret' ? self::sharedHash() : Hash::make($password)]);
        $staff->forceFill(['role' => $role])->save();
        $staff->branches()->attach($branch, ['restaurant_id' => $tenant->id]);

        return $staff->refresh();
    }

    private static ?string $hash = null;

    private static function sharedHash(): string
    {
        return self::$hash ??= Hash::make('unused-secret');
    }

    private function root(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/pos';
    }

    private function product(Branch $branch, Staff $owner): int
    {
        $this->as($owner);
        $root = $this->root($branch);
        $this->post($root.'/manage/categories', ['name' => 'Coffee', 'active' => true])->assertRedirect();
        $category = DB::table('menu_categories')->where('restaurant_id', $branch->restaurant_id)->value('id');
        $this->post($root.'/manage/products', ['category_id' => $category, 'name' => 'Flat white', 'price' => '12.50', 'active' => true])->assertRedirect();

        return DB::table('menu_products')->where('restaurant_id', $branch->restaurant_id)->value('id');
    }

    private function order(int $product, array $extra = []): array
    {
        return $extra + [
            'action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_first', 'collection_token' => 'T'.Str::random(8), 'expected_total' => '12.50',
            'confirmed' => true, 'method' => 'cash', 'paid_amount' => '12.50',
            'lines' => [['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => 1250]],
        ];
    }
}
