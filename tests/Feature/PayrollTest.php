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

/** Phase 9: employees, roster, attendance, leave, advances, payroll runs, payslips. */
class PayrollTest extends TestCase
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

    public function test_payroll_cannot_be_prepared_until_the_owner_sets_the_policy(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $hr = $this->staff($tenant, [$branch], 'hr');
        $this->as($hr)->get($this->hr($branch).'/payroll')->assertOk()->assertSee('has not set the payroll policy');
        $this->post($this->hr($branch).'/payroll/preview', ['month' => '2026-12'])->assertSessionHasErrors('month');
        $this->post($this->hr($branch).'/payroll/policy', $this->policy())->assertForbidden();
        $this->as($owner)->post($this->hr($branch).'/payroll/policy', $this->policy())->assertRedirect();
        $this->as($hr)->post($this->hr($branch).'/payroll/preview', ['month' => '2026-12'])->assertRedirect();
        $this->post($this->hr($branch).'/payroll/preview', ['month' => '2027-03'])->assertSessionHasErrors('month');
    }

    public function test_exact_deductions_advance_recovery_and_one_expense_per_branch(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $hr = $this->staff($tenant, [$branch], 'hr');
        $this->as($owner)->post($this->hr($branch).'/payroll/policy', $this->policy())->assertRedirect();
        $this->as($hr);
        $emp = $this->employee($branch, 'Rafi', '31000.00');
        $this->post($this->hr($branch).'/attendance', ['employee_id' => $emp, 'work_date' => '2026-12-05', 'status' => 'absent'])->assertRedirect();
        $this->post($this->hr($branch).'/employees/'.$emp.'/advances', ['key' => (string) Str::uuid(), 'amount' => '600.00', 'months' => 3, 'method' => 'cash'])->assertRedirect();
        $this->assertSame(1, DB::table('expenses')->count());

        $this->post($this->hr($branch).'/payroll/preview', ['month' => '2026-12'])->assertRedirect();
        $line = DB::table('payroll_lines')->first();
        $this->assertSame(3_100_000, (int) $line->gross_minor);
        $this->assertSame(103_333, (int) $line->deduction_minor);          // 31000 x 2 halves / (2 x 30 days), half up
        $this->assertSame(20_000, (int) $line->recovery_minor);            // 600 / 3 months
        $this->assertSame(2_976_667, (int) $line->net_minor);
        $run = (int) DB::table('payroll_runs')->value('id');

        $this->post($this->hr($branch).'/payroll/'.$run.'/approve')->assertForbidden();                 // owner only
        $this->as($owner)->post($this->hr($branch).'/payroll/'.$run.'/approve')->assertRedirect();
        $this->post($this->hr($branch).'/payroll/preview', ['month' => '2026-12'])->assertStatus(409);
        $this->as($hr)->post($this->hr($branch).'/attendance', ['employee_id' => $emp, 'work_date' => '2026-12-06', 'status' => 'absent'])->assertStatus(409);   // month locked

        $this->post($this->hr($branch).'/payroll/'.$run.'/finalize')->assertRedirect();
        $this->assertSame(2, DB::table('expenses')->count());                                          // advance once, payroll once
        $this->assertSame(2_976_667, (int) DB::table('expenses')->where('category', 'Salaries')->orderByDesc('id')->value('amount_minor'));
        $this->assertSame(20_000, (int) DB::table('employee_advances')->value('recovered_minor'));
        $this->as($owner);
        foreach (DB::table('expenses')->pluck('id') as $id) {
            $this->post('/staff/branches/'.$branch->id.'/reports/expenses/'.$id.'/void', ['reason' => 'x'])->assertStatus(409);
        }

        $this->as($hr);
        $lineId = (int) $line->id;
        $this->post($this->hr($branch).'/payroll/'.$run.'/lines/'.$lineId.'/pay', ['method' => 'cash'])->assertRedirect();
        $this->assertSame(2_976_667, (int) DB::table('payroll_lines')->value('paid_minor'));
        $this->post($this->hr($branch).'/payroll/'.$run.'/lines/'.$lineId.'/adjust', ['amount' => '10', 'reason' => 'bonus'])->assertForbidden();
        $this->as($owner)->post($this->hr($branch).'/payroll/'.$run.'/lines/'.$lineId.'/adjust', ['amount' => '10.00', 'reason' => 'bonus'])->assertRedirect();
        $this->assertSame(2_977_667, (int) DB::table('payroll_lines')->value('net_minor'));
        $this->get($this->hr($branch).'/payroll/'.$run.'/lines/'.$lineId.'/payslip.pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($this->hr($branch).'/export/payroll.xlsx?month=2026-12')->assertOk();
        $this->get($this->hr($branch).'/payroll/'.$run)->assertOk()->assertSee('Rafi');
    }

    public function test_visibility_salary_and_isolation(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $second = $tenant->branches()->create(['name' => 'Second']);
        $this->grantBranch($tenant, $second);
        $hr = $this->staff($tenant, [$branch, $second], 'hr');
        $manager = $this->staff($tenant, [$branch], 'manager');
        $cashier = $this->staff($tenant, [$branch], 'cashier');
        $this->as($hr);
        $here = $this->employee($branch, 'Here', '20000.00');
        $this->employee($second, 'There', '20000.00');

        $this->as($manager)->get($this->hr($branch))->assertOk()->assertSee('Here')->assertDontSee('There')->assertDontSee('20,000');
        $this->get($this->hr($branch).'/employees/'.$here)->assertOk();
        $this->get($this->hr($branch).'/payroll')->assertForbidden();
        $this->as($cashier)->get($this->hr($branch))->assertForbidden();

        $other = $this->fixture('Other');
        $this->as($other[2])->get($this->hr($branch))->assertNotFound();
        $this->as($hr)->get($this->hr($branch).'/employees/'.DB::table('employees')->where('name', 'There')->value('id'))->assertOk();
        $this->as($manager)->get($this->hr($branch).'/employees/'.DB::table('employees')->where('name', 'There')->value('id'))->assertNotFound();
    }

    public function test_leave_and_roster_rules(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $hr = $this->staff($tenant, [$branch], 'hr');
        $this->as($owner)->post($this->hr($branch).'/payroll/policy', $this->policy())->assertRedirect();
        $this->as($hr);
        $emp = $this->employee($branch, 'Rafi', '30000.00');
        $this->post($this->hr($branch).'/shifts', ['name' => 'Day', 'starts_at' => '09:00', 'ends_at' => '17:00'])->assertRedirect();
        $shift = (int) DB::table('shifts')->value('id');
        $this->post($this->hr($branch).'/roster', ['employee_id' => $emp, 'work_date' => '2026-12-07', 'shift_id' => $shift])->assertRedirect();
        $this->post($this->hr($branch).'/roster', ['employee_id' => $emp, 'work_date' => '2026-12-08', 'shift_id' => 'off'])->assertRedirect();
        $this->get($this->hr($branch).'/roster?week=2026-12-07')->assertOk()->assertSee('Rafi');
        $this->post($this->hr($branch).'/leaves', ['employee_id' => $emp, 'from_on' => '2026-12-10', 'to_on' => '2026-12-11', 'kind' => 'unpaid'])->assertRedirect();
        $leave = (int) DB::table('leaves')->value('id');
        $this->post($this->hr($branch).'/leaves/'.$leave.'/approved')->assertRedirect();
        $this->get($this->hr($branch).'/leaves')->assertOk()->assertSee('Approved');
        $this->post($this->hr($branch).'/payroll/preview', ['month' => '2026-12'])->assertRedirect();
        $this->assertSame(200_000, (int) DB::table('payroll_lines')->value('deduction_minor'));   // 2 unpaid days of 30 on 30000.00
    }

    private function hr(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/hr';
    }

    private function policy(): array
    {
        return ['divisor_days' => 30, 'absence_deducts' => 1, 'unpaid_leave_deducts' => 1, 'proration' => 'calendar'];
    }

    private function employee(Branch $branch, string $name, string $salary): int
    {
        $this->post($this->hr($branch).'/employees', ['name' => $name, 'nid' => (string) (1_000_000_000 + crc32($name) % 8_000_000_000), 'joined_on' => '2026-01-01', 'salary' => $salary, 'primary_branch_id' => $branch->id, 'branches' => [$branch->id], 'is_active' => 1])->assertRedirect();

        return (int) DB::table('employees')->where('name', $name)->value('id');
    }

    private function as(Staff $staff): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        // The salary password is set and this person has unlocked salary, as the owner or HR would have done in the browser.
        return $this->actingAs($staff, 'staff')->withSession(['hr_salary_until' => now()->getTimestamp() + 3600, 'hr_salary_staff' => $staff->id]);
    }

    private function module(string $code): int
    {
        return DB::table('erp_modules')->where('code', $code)->value('id');
    }

    private function grantBranch(Restaurant $tenant, Branch $branch): void
    {
        foreach (['pos', 'payroll', 'reports'] as $code) {
            DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }
    }

    private function fixture(string $name = 'Bistro'): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        foreach (['pos', 'payroll', 'reports'] as $code) {
            DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }
        $this->grantBranch($tenant, $branch);
        DB::table('payroll_policies')->insert(['restaurant_id' => $tenant->id, 'salary_lock_hash' => Hash::make('salary-secret'), 'created_at' => now(), 'updated_at' => now()]);

        return [$tenant, $branch, $this->staff($tenant, [$branch], 'owner')];
    }

    private static ?string $hash = null;

    private function staff(Restaurant $tenant, array $branches, string $role): Staff
    {
        $label = $role.$branches[0]->name;
        $staff = $tenant->staff()->make(['name' => ucfirst($label), 'email' => $label.'@'.strtolower($tenant->name).'.test', 'password' => self::$hash ??= Hash::make('unused-secret')]);
        $staff->forceFill(['role' => $role])->save();
        foreach ($branches as $branch) {
            $staff->branches()->attach($branch, ['restaurant_id' => $tenant->id]);
        }

        return $staff->refresh();
    }
}
