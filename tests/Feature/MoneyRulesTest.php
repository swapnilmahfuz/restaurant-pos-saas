<?php

namespace Tests\Feature;

use App\Domain\Pos\Counter;
use App\Domain\Reports\Closing;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Owner money rules: cash expenses leave the till (D26) and are voidable without hiding the movement. */
class MoneyRulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-10 12:00:00 UTC');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_cash_expenses_reduce_expected_cash_and_follow_edits_and_voids(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $this->as($owner);
        $reports = '/staff/branches/'.$branch->id.'/reports';
        $expense = fn (string $description, string $amount, array $extra = []) => $this->post($reports.'/expenses', ['key' => (string) Str::uuid(), 'expense_date' => '2027-01-10', 'category' => 'Transport', 'description' => $description, 'amount' => $amount] + $extra)->assertRedirect();
        $paidOut = fn () => Closing::cash(Counter::reports($owner->fresh(), (string) $branch->id), '2027-01-10')['paid_out'];

        $expense('Taxi', '100.00', ['method' => 'cash']);
        $expense('Bank fee', '50.00', ['method' => 'none']);                                  // not from the till
        $expense('Courier', '80.00', ['method' => 'bkash']);                                  // another method: not the drawer
        $expense('Unpaid bill', '70.00', ['method' => 'cash', 'paid' => '20.00']);            // only what was paid left the till
        $this->assertSame(12000, $paidOut());

        $id = (int) DB::table('expenses')->where('description', 'Taxi')->value('id');
        $this->post($reports.'/expenses/'.$id.'/update', ['expense_date' => '2027-01-10', 'category' => 'Transport', 'description' => 'Taxi', 'amount' => '100.00', 'paid' => '60.00', 'reason' => 'Part was refunded'])->assertRedirect();
        $this->assertSame(8000, $paidOut());                                                  // 40.00 came back
        $this->post($reports.'/expenses/'.$id.'/void', ['reason' => 'Entered twice'])->assertRedirect();
        $this->assertSame(2000, $paidOut());                                                  // the voided expense's cash is back too
        $this->assertSame(4, DB::table('drawer_movements')->count());                         // nothing is rewritten; every change is its own movement
    }

    private function as(Staff $staff): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($staff, 'staff');
    }

    private function fixture(): array
    {
        $tenant = Restaurant::create(['name' => 'Bistro', 'email' => 'bistro@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        foreach (['pos', 'reports'] as $code) {
            $module = DB::table('erp_modules')->where('code', $code)->value('id');
            DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $module, 'is_enabled' => true]);
            DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => $module, 'is_enabled' => true]);
        }
        DB::table('branches')->where('id', $branch->id)->update(['pos_payment_methods' => json_encode(['cash', 'bkash'])]);
        $owner = $tenant->staff()->make(['name' => 'Owner', 'email' => 'owner@bistro.test', 'password' => 'unused']);
        $owner->forceFill(['role' => 'owner'])->save();
        $owner->branches()->attach($branch, ['restaurant_id' => $tenant->id]);

        return [$tenant, $branch, $owner->refresh()];
    }
}
