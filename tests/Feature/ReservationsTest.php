<?php

namespace Tests\Feature;

use App\Domain\Pos\Counter;
use App\Domain\Reports\Closing;
use App\Domain\Reservations\Bookings;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Phase 6: reservations, table conflicts, arrival and seating, and advances that are applied once at settlement. */
class ReservationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-10 12:00:00 UTC');   // 18:00 in Dhaka
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_conflicts_capacity_inactive_tables_and_past_times_are_refused(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $table = $this->table($branch, $owner, 'T1', 4);
        $other = $this->table($branch, $owner, 'T2', 2);

        $this->as($owner)->post($this->res($branch), $this->booking($table))->assertRedirect();
        $first = DB::table('reservations')->sole();
        $this->assertSame('pending', $first->status);
        $this->assertSame('2027-01-10 20:00:00', $first->starts_at);
        $this->assertSame('2027-01-10 21:30:00', $first->ends_at);                       // 90 minute default
        $this->assertSame('+8801712345678', $first->phone);

        // overlap on the same table is refused; touching slots and other tables are fine
        $this->post($this->res($branch), $this->booking($table, ['time' => '21:00', 'name' => 'Clash']))->assertSessionHasErrors('table_id');
        $this->post($this->res($branch), $this->booking($table, ['time' => '18:45', 'name' => 'Early']))->assertSessionHasErrors('table_id');
        $this->post($this->res($branch), $this->booking($table, ['time' => '21:30', 'name' => 'After']))->assertSessionHasNoErrors();
        $this->post($this->res($branch), $this->booking($other, ['time' => '20:30', 'party_size' => 2, 'name' => 'Elsewhere']))->assertSessionHasNoErrors();
        $this->assertSame(3, DB::table('reservations')->count());

        // capacity, past time, inactive table, bad phone
        $this->post($this->res($branch), $this->booking($other, ['time' => '23:00', 'party_size' => 3]))->assertSessionHasErrors('party_size');
        $this->post($this->res($branch), $this->booking($table, ['time' => '17:00', 'name' => 'Past']))->assertSessionHasErrors('time');
        $this->post($this->res($branch), $this->booking($table, ['phone' => 'abc', 'time' => '23:30']))->assertSessionHasErrors();
        $this->post($this->res($branch).'/../tables/'.$other.'/status', [])->assertNotFound();
        $this->post('/staff/branches/'.$branch->id.'/tables/'.$other.'/status', ['active' => 0])->assertRedirect();
        $this->post($this->res($branch), $this->booking($other, ['time' => '23:30', 'party_size' => 1]))->assertSessionHasErrors('table_id');

        // a cancelled booking frees its slot; editing may not clash with another booking
        $this->post($this->res($branch).'/'.$first->id.'/cancel', ['reason' => 'Guest called'])->assertRedirect();
        $this->post($this->res($branch), $this->booking($table, ['name' => 'Taken over']))->assertSessionHasNoErrors();
        $after = DB::table('reservations')->where('name', 'After')->first();
        $this->post($this->res($branch).'/'.$after->id, $this->booking($table, ['time' => '20:30']))->assertSessionHasErrors('table_id');
        $this->post($this->res($branch).'/'.$after->id, $this->booking($table, ['time' => '22:00', 'party_size' => 2]))->assertSessionHasNoErrors();
        $this->assertSame('22:00', substr(DB::table('reservations')->where('id', $after->id)->value('starts_at'), 11, 5));
        $this->assertSame(1, DB::table('pos_audit_events')->where('event', 'reservation.cancelled')->count());
    }

    public function test_access_and_isolation(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $second = $tenant->branches()->create(['name' => 'Second']);
        $this->grant($tenant, $second);
        $table = $this->table($branch, $owner, 'T1', 4);
        $this->as($owner)->post($this->res($branch), $this->booking($table))->assertRedirect();
        $id = DB::table('reservations')->value('id');

        $cashier = $this->staff($tenant, [$branch], 'cashier');
        $waiter = $this->staff($tenant, [$branch], 'waiter');
        $chef = $this->staff($tenant, [$branch], 'chef');
        $this->as($waiter)->get($this->res($branch))->assertOk();                          // waiters see the book...
        $this->get($this->res($branch).'/'.$id)->assertOk()->assertDontSee('Record advance');
        $this->post($this->res($branch), $this->booking($table, ['time' => '23:00']))->assertForbidden();   // ...but cannot change it
        $this->post($this->res($branch).'/'.$id.'/confirm')->assertForbidden();
        $this->as($chef)->get($this->res($branch))->assertForbidden();
        $this->as($cashier)->post($this->res($branch).'/'.$id.'/confirm')->assertRedirect();
        $this->post($this->res($branch).'/'.$id.'/advance', ['amount' => '10', 'method' => 'cash', 'confirmed' => 1])->assertRedirect();
        $this->post($this->res($branch).'/'.$id.'/advance/refund', ['amount' => '10', 'reason' => 'x', 'confirmed' => 1])->assertForbidden();   // refund is a manager action by default

        // another branch of the same restaurant, and another restaurant, see nothing
        $manager2 = $this->staff($tenant, [$second], 'manager');
        $this->as($manager2)->get($this->res($second))->assertOk()->assertDontSee('Taylor');
        $this->get($this->res($second).'/'.$id)->assertNotFound();
        $this->post($this->res($second).'/'.$id.'/cancel', ['reason' => 'x'])->assertNotFound();
        $this->get($this->res($branch))->assertNotFound();
        [$tenant2, $branch2, $owner2] = $this->fixture('Other');
        $this->as($owner2)->get($this->res($branch2).'/'.$id)->assertNotFound();
        $this->get($this->res($branch))->assertNotFound();

        // module switched off at branch level blocks everyone
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('reservations'))->update(['is_enabled' => false]);
        $this->as($owner)->get($this->res($branch))->assertForbidden();
    }

    public function test_status_flow_seating_and_automatic_completion(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $table = $this->table($branch, $owner, 'T1', 4);
        $this->as($owner)->post($this->res($branch), $this->booking($table))->assertRedirect();
        $id = DB::table('reservations')->value('id');
        $url = $this->res($branch).'/'.$id;

        $this->post($url.'/seat')->assertStatus(409);                                   // not arrived yet
        $this->post($url.'/cancel')->assertSessionHasErrors('reason');
        $this->post($url.'/confirm')->assertRedirect();
        $this->post($url.'/confirm')->assertStatus(409);
        $this->post($url.'/arrive')->assertRedirect();
        $this->post($url.'/no_show', ['reason' => 'x'])->assertStatus(409);               // they came

        // an occupied table cannot be seated; closing that visit lets the party in
        $this->post('/staff/branches/'.$branch->id.'/tables/'.$table.'/visit', ['guests' => 2])->assertRedirect();
        $this->post($url.'/seat')->assertStatus(409);
        $walkIn = DB::table('table_visits')->value('id');
        $this->post('/staff/branches/'.$branch->id.'/tables/visits/'.$walkIn.'/close')->assertRedirect();
        $this->post($url.'/seat')->assertRedirect();
        $row = DB::table('reservations')->first();
        $this->assertSame('seated', $row->status);
        $visit = DB::table('table_visits')->where('id', $row->table_visit_id)->sole();
        $this->assertSame('open', $visit->status);
        $this->assertSame(4, (int) $visit->guests);
        $this->post($url.'/cancel', ['reason' => 'x'])->assertStatus(409);
        $this->post($url, $this->booking($table))->assertStatus(409);                    // seated bookings are not edited

        $this->post('/staff/branches/'.$branch->id.'/tables/visits/'.$visit->id.'/close')->assertRedirect();
        $this->assertSame('completed', DB::table('reservations')->value('status'));

        // a no-show keeps its reason
        $this->post($this->res($branch), $this->booking($table, ['time' => '22:00', 'name' => 'Ghost']))->assertRedirect();
        $ghost = DB::table('reservations')->where('name', 'Ghost')->value('id');
        $this->post($this->res($branch).'/'.$ghost.'/no_show', ['reason' => 'Never came'])->assertRedirect();
        $this->assertSame(['no_show', 'Never came'], [DB::table('reservations')->where('id', $ghost)->value('status'), DB::table('reservations')->where('id', $ghost)->value('status_reason')]);
    }

    public function test_advance_is_applied_once_at_settlement_and_counted_in_cash(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $this->as($owner)->post('/staff/branches/'.$branch->id.'/pos/manage/settings', ['mode' => 'pay_later', 'cutoff' => '00:00', 'methods' => ['cash', 'bkash']])->assertRedirect();
        $product = $this->product($branch);
        $table = $this->table($branch, $owner, 'T1', 4);
        $this->post($this->res($branch), $this->booking($table))->assertRedirect();
        $id = DB::table('reservations')->value('id');
        $url = $this->res($branch).'/'.$id;

        // taking an advance: amount, method, confirmation, reference for non-cash
        $this->post($url.'/advance', ['amount' => '0', 'method' => 'cash', 'confirmed' => 1])->assertSessionHasErrors('amount');
        $this->post($url.'/advance', ['amount' => '10', 'method' => 'bkash', 'confirmed' => 1])->assertSessionHasErrors('amount');
        $this->post($url.'/advance', ['amount' => '10', 'method' => 'card', 'confirmed' => 1, 'reference' => 'r'])->assertSessionHasErrors('amount');
        $this->post($url.'/advance', ['amount' => '10', 'method' => 'cash'])->assertSessionHasErrors();
        $this->post($url.'/advance', ['amount' => '20.00', 'method' => 'cash', 'confirmed' => 1])->assertRedirect();
        $this->post($url.'/advance', ['amount' => '5', 'method' => 'cash', 'confirmed' => 1])->assertStatus(409);
        $this->assertSame(2000, (int) DB::table('reservation_advances')->value('amount_minor'));

        $this->post($url.'/arrive')->assertRedirect();
        $this->post($url.'/seat')->assertRedirect();
        $visit = (int) DB::table('reservations')->value('table_visit_id');
        // 12.50 x 3 = 37.50 bill; 20.00 advance applies, 17.50 is paid now
        $this->postJson($this->pos($branch).'/requests', [
            'action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_later', 'table_visit_id' => $visit, 'expected_total' => '37.50',
            'lines' => [['product_id' => $product, 'quantity' => 3, 'unit_price_minor' => 1250]],
        ])->assertOk();
        $bill = (int) DB::table('pos_bills')->value('id');
        // the order window shows the advance held for the seated table (information only), and the table is the visit's table
        $this->get($this->pos($branch))->assertOk()->assertSee('data-advances="{&quot;'.$table.'&quot;:2000}"', false);
        $this->get($this->pos($branch).'/bills/'.$bill)->assertOk()->assertSee('Reservation advance applied')->assertSee('data-amount="17.50"', false);

        $settle = ['action' => 'settle', 'bill_id' => $bill, 'confirmed' => true, 'method' => 'cash'];
        $this->postJson($this->pos($branch).'/requests', $settle + ['key' => (string) Str::uuid(), 'paid_amount' => '37.50'])->assertStatus(409);   // full price is wrong
        $this->postJson($this->pos($branch).'/requests', $settle + ['key' => (string) Str::uuid(), 'paid_amount' => '17.50'])->assertOk();

        $paid = DB::table('pos_payments')->where('bill_id', $bill)->get();
        $this->assertSame([1750], $paid->pluck('amount_minor')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(3750, (int) DB::table('pos_bills')->where('id', $bill)->value('settled_total_minor'));   // sale recognised once, in full
        $advance = DB::table('reservation_advances')->sole();
        $this->assertSame([2000, 0, $bill], [(int) $advance->applied_minor, (int) $advance->refunded_minor + (int) $advance->forfeited_minor, (int) $advance->applied_bill_id]);
        $this->assertSame(['received', 'applied'], DB::table('reservation_advance_events')->orderBy('id')->pluck('event')->all());
        $this->assertSame('completed', DB::table('reservations')->value('status'));
        $this->get($this->pos($branch).'/bills/'.$bill)->assertSee('Reservation advance applied');

        // cash in the drawer: 20.00 advance + 17.50 payment, with sales of 37.50 (not 57.50)
        $date = now('Asia/Dhaka')->toDateString();
        $cash = Closing::cash(Counter::reports($owner->fresh(), (string) $branch->id), $date);
        $this->assertSame([3750, 0], [$cash['in'], $cash['refunded']]);
        $this->assertSame(3750, (int) DB::table('pos_bills')->where('status', 'settled')->sum('settled_total_minor'));

        // a bill that used an advance cannot be refunded automatically (owner policy pending)
        $this->postJson($this->pos($branch).'/requests', ['action' => 'refund', 'key' => (string) Str::uuid(), 'bill_id' => $bill, 'reason' => 'x', 'confirmed' => true, 'method' => 'cash'])->assertStatus(409);
        $this->assertSame('settled', DB::table('pos_bills')->where('id', $bill)->value('status'));
        $this->assertSame(0, DB::table('pos_payments')->where('kind', 'refund')->count());
    }

    public function test_advance_larger_than_the_bill_and_advance_covering_it_all(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $this->as($owner)->post('/staff/branches/'.$branch->id.'/pos/manage/settings', ['mode' => 'pay_later', 'cutoff' => '00:00', 'methods' => ['cash', 'bkash']])->assertRedirect();
        $product = $this->product($branch);
        $table = $this->table($branch, $owner, 'T1', 4);
        $this->post($this->res($branch), $this->booking($table))->assertRedirect();
        $id = DB::table('reservations')->value('id');
        $url = $this->res($branch).'/'.$id;
        $this->post($url.'/advance', ['amount' => '50', 'method' => 'bkash', 'reference' => 'TX1', 'confirmed' => 1])->assertRedirect();
        $this->post($url.'/arrive');
        $this->post($url.'/seat');
        $visit = (int) DB::table('reservations')->value('table_visit_id');
        $this->postJson($this->pos($branch).'/requests', [
            'action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_later', 'table_visit_id' => $visit, 'expected_total' => '12.50',
            'lines' => [['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => 1250]],
        ])->assertOk();
        $bill = (int) DB::table('pos_bills')->value('id');

        $this->postJson($this->pos($branch).'/requests', ['action' => 'settle', 'key' => (string) Str::uuid(), 'bill_id' => $bill, 'paid_amount' => '0.00'])->assertStatus(422);   // needs the confirmation
        $this->postJson($this->pos($branch).'/requests', ['action' => 'settle', 'key' => (string) Str::uuid(), 'bill_id' => $bill, 'paid_amount' => '0.00', 'confirmed' => true])->assertOk();
        $this->assertSame(0, DB::table('pos_payments')->count());
        $this->assertSame(1250, (int) DB::table('pos_bills')->value('settled_total_minor'));
        $advance = DB::table('reservation_advances')->sole();
        $this->assertSame(1250, (int) $advance->applied_minor);

        // 37.50 is still held and must be decided by a person with a reason
        $this->post($url.'/advance/keep', ['amount' => '37.50', 'reason' => 'x', 'confirmed' => 1])->assertSessionHasNoErrors();
        $this->assertSame(3750, (int) DB::table('reservation_advances')->value('forfeited_minor'));
        $this->post($url.'/advance/refund', ['amount' => '1', 'reason' => 'x', 'reference' => 'r', 'confirmed' => 1])->assertSessionHasErrors('amount');   // nothing left
        $this->assertSame(1, DB::table('pos_audit_events')->where('event', 'advance.forfeited')->count());
    }

    public function test_refund_and_keep_rules_and_cash_closing(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $table = $this->table($branch, $owner, 'T1', 4);
        $this->as($owner)->post($this->res($branch), $this->booking($table))->assertRedirect();
        $id = DB::table('reservations')->value('id');
        $url = $this->res($branch).'/'.$id;
        $this->post($url.'/advance', ['amount' => '30', 'method' => 'cash', 'confirmed' => 1])->assertRedirect();

        $this->post($url.'/advance/keep', ['amount' => '30', 'reason' => 'x', 'confirmed' => 1])->assertStatus(409);               // still live
        $this->post($url.'/advance/refund', ['amount' => '40', 'reason' => 'x', 'confirmed' => 1])->assertSessionHasErrors('amount');   // more than held
        $this->post($url.'/advance/refund', ['amount' => '10', 'confirmed' => 1])->assertSessionHasErrors('reason');
        $this->post($url.'/advance/refund', ['amount' => '10', 'reason' => 'Guest changed plan'])->assertSessionHasErrors('amount');   // not confirmed
        $this->post($url.'/advance/refund', ['amount' => '10', 'reason' => 'Guest changed plan', 'confirmed' => 1])->assertRedirect();
        $this->post($url.'/cancel', ['reason' => 'Guest cancelled'])->assertRedirect();
        $this->assertSame(2000, Bookings::remaining(DB::table('reservation_advances')->first()));   // cancelling does not move money by itself

        $this->post($url.'/advance/keep', ['amount' => '20', 'reason' => 'Owner agreed: late cancellation', 'confirmed' => 1])->assertRedirect();
        $this->assertSame(0, Bookings::remaining(DB::table('reservation_advances')->first()));
        $this->assertSame(['received', 'refunded', 'forfeited'], DB::table('reservation_advance_events')->orderBy('id')->pluck('event')->all());

        $cash = Closing::cash(Counter::reports($owner->fresh(), (string) $branch->id), now('Asia/Dhaka')->toDateString());
        $this->assertSame([3000, 1000], [$cash['in'], $cash['refunded']]);
        $this->assertSame(0, DB::table('pos_payments')->count());                                // advances are not sales payments

        $this->get($this->res($branch).'/'.$id)->assertOk()->assertSee('Still held')->assertSee('Guest changed plan');
        $this->get('/staff/branches/'.$branch->id.'/reports/export/reservations.xlsx?from=2027-01-10&to=2027-01-10')->assertOk();
    }

    // ---------------------------------------------------------------- helpers

    private function booking(int $table, array $extra = []): array
    {
        return $extra + ['name' => 'Taylor', 'phone' => '01712 345678', 'party_size' => 4, 'date' => '2027-01-10', 'time' => '20:00', 'table_id' => $table, 'notes' => 'Window seat'];
    }

    private function res(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/reservations';
    }

    private function pos(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/pos';
    }

    private function table(Branch $branch, Staff $owner, string $code, int $capacity): int
    {
        $this->as($owner)->post('/staff/branches/'.$branch->id.'/tables', ['code' => $code, 'type' => 'family', 'capacity' => $capacity])->assertRedirect();

        return (int) DB::table('dining_tables')->where('branch_id', $branch->id)->where('code', $code)->value('id');
    }

    private function product(Branch $branch): int
    {
        $this->post($this->pos($branch).'/manage/categories', ['name' => 'Coffee', 'active' => true])->assertRedirect();
        $category = DB::table('menu_categories')->where('restaurant_id', $branch->restaurant_id)->value('id');
        $this->post($this->pos($branch).'/manage/products', ['category_id' => $category, 'name' => 'Flat white', 'price' => '12.50', 'active' => true])->assertRedirect();

        return (int) DB::table('menu_products')->where('restaurant_id', $branch->restaurant_id)->value('id');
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

    private function grant(Restaurant $tenant, Branch $branch): void
    {
        foreach (['pos', 'tables', 'reservations', 'reports'] as $code) {
            DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }
    }

    private function fixture(string $name = 'Bistro'): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        foreach (['pos', 'tables', 'reservations', 'reports'] as $code) {
            DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }
        $this->grant($tenant, $branch);

        return [$tenant, $branch, $this->staff($tenant, [$branch], 'owner')];
    }

    private static ?string $hash = null;

    private function staff(Restaurant $tenant, array $branches, string $role): Staff
    {
        $label = $role.($branches[0]->name === 'Second' ? 'b' : '');
        $staff = $tenant->staff()->make(['name' => ucfirst($label), 'email' => $label.'@'.strtolower($tenant->name).'.test', 'password' => self::$hash ??= Hash::make('unused-secret')]);
        $staff->forceFill(['role' => $role])->save();
        foreach ($branches as $branch) {
            $staff->branches()->attach($branch, ['restaurant_id' => $tenant->id]);
        }

        return $staff->refresh();
    }
}
