<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Attendance with entry time: default start, grace, late minutes, red days, reports and rules. Lateness never changes salary. */
class HrAttendanceTest extends TestCase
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

    public function test_present_without_a_time_means_the_start_time_and_a_shift_start_wins(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $a = $this->employee($branch, 'Alpha');
        $b = $this->employee($branch, 'Beta');
        $this->post($this->hr($branch).'/attendance', ['employee_id' => $a, 'work_date' => '2027-01-05', 'status' => 'present', 'back' => 'attendance'])->assertRedirect($this->hr($branch).'/attendance?date=2027-01-05');
        $this->assertSame('10:00', DB::table('attendance')->where('employee_id', $a)->value('check_in'));
        $this->post($this->hr($branch).'/shifts', ['name' => 'Evening', 'starts_at' => '15:00', 'ends_at' => '23:00'])->assertRedirect();
        $this->post($this->hr($branch).'/roster', ['employee_id' => $b, 'work_date' => '2027-01-06', 'shift_id' => DB::table('shifts')->value('id')])->assertRedirect();
        $this->post($this->hr($branch).'/attendance', ['employee_id' => $b, 'work_date' => '2027-01-06', 'status' => 'present'])->assertRedirect();
        $this->assertSame('15:00', DB::table('attendance')->where('employee_id', $b)->value('check_in'));
        $this->post($this->hr($branch).'/attendance', ['employee_id' => $a, 'work_date' => '2027-01-07', 'status' => 'absent', 'check_in' => '10:30'])->assertRedirect();
        $this->assertNull(DB::table('attendance')->where('employee_id', $a)->where('work_date', '2027-01-07')->value('check_in'));
    }

    public function test_grace_late_minutes_and_red_days_in_the_day_report(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $ids = ['On' => '10:05', 'Soft' => '10:12', 'Red' => '10:27', 'Edge' => '10:15'];
        foreach ($ids as $name => $time) {
            $id = $this->employee($branch, $name);
            $this->post($this->hr($branch).'/attendance', ['employee_id' => $id, 'work_date' => '2027-01-05', 'status' => 'present', 'check_in' => $time])->assertRedirect();
        }
        $this->employee($branch, 'Gone');
        $this->post($this->hr($branch).'/attendance', ['employee_id' => DB::table('employees')->where('name', 'Gone')->value('id'), 'work_date' => '2027-01-05', 'status' => 'absent'])->assertRedirect();
        $page = $this->get($this->hr($branch).'/attendance/report?view=day&date=2027-01-05')->assertOk()->assertSee('Absent')->assertSee('Late 27 min')->assertSee('Late 12 min')->assertSee('Late 15 min');
        $html = $page->getContent();
        $this->assertSame(2, substr_count($html, 'class="hr-late"'));                    // 27 and exactly 15 are red, 12 is not
        $this->assertStringNotContainsString('Late 5 min', $html);                        // 10:05 is inside the 5 minute grace
        $this->get($this->hr($branch).'/attendance?date=2027-01-05')->assertOk()->assertSee('Not marked yet');
        $this->get($this->hr($branch).'/attendance?date=2027-01-20')->assertOk()->assertSee('future day');
    }

    public function test_month_summary_the_owner_rules_and_excel(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $emp = $this->employee($branch, 'Rafi');
        foreach (['2027-01-04' => '10:00', '2027-01-05' => '10:20', '2027-01-06' => '10:08'] as $date => $time) {
            $this->post($this->hr($branch).'/attendance', ['employee_id' => $emp, 'work_date' => $date, 'status' => 'present', 'check_in' => $time])->assertRedirect();
        }
        $this->post($this->hr($branch).'/attendance', ['employee_id' => $emp, 'work_date' => '2027-01-07', 'status' => 'absent'])->assertRedirect();
        $this->get($this->hr($branch).'/attendance/report?view=month&month=2027-01')->assertOk()->assertSee('Rafi')->assertSee('<b>28</b>', false);   // 20 + 8 late minutes
        $this->post($this->hr($branch).'/attendance/settings', ['start' => '09:30', 'grace' => 10, 'red' => 20])->assertRedirect();
        $this->assertSame([10, 20, '09:30'], [(int) DB::table('payroll_policies')->value('late_grace_minutes'), (int) DB::table('payroll_policies')->value('late_red_minutes'), DB::table('payroll_policies')->value('open_from')]);
        $this->post($this->hr($branch).'/attendance/settings', ['start' => '09:30', 'grace' => 10, 'red' => 17])->assertSessionHasErrors('red');
        $this->get($this->hr($branch).'/export/attendance.xlsx?month=2027-01')->assertOk();
        $manager = $this->staff($tenant, [$branch], 'manager');
        $this->as($manager)->get($this->hr($branch).'/attendance/settings')->assertForbidden();
        $this->post($this->hr($branch).'/attendance/settings', ['start' => '10:00', 'grace' => 5, 'red' => 15])->assertForbidden();
        $this->get($this->hr($branch).'/attendance')->assertOk();                         // a manager marks attendance
        $cashier = $this->staff($tenant, [$branch], 'cashier');
        $this->as($cashier)->get($this->hr($branch).'/attendance')->assertForbidden();
    }

    public function test_lateness_never_changes_salary_and_other_restaurants_are_kept_out(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $this->post($this->hr($branch).'/settings/salary', ['day_basis' => 'days30', 'absence_deducts' => 1, 'unpaid_leave_deducts' => 1, 'proration' => 'none', 'encash_holidays' => 0])->assertRedirect();
        $emp = $this->employee($branch, 'Rafi');
        $this->post($this->hr($branch).'/attendance', ['employee_id' => $emp, 'work_date' => '2026-12-10', 'status' => 'present', 'check_in' => '12:00'])->assertRedirect();
        $this->post($this->hr($branch).'/payroll/preview', ['month' => '2026-12'])->assertRedirect();
        $this->assertSame(0, (int) DB::table('payroll_lines')->value('deduction_minor'));
        $other = $this->fixture('Other');
        $this->as($other[2])->get($this->hr($branch).'/attendance')->assertNotFound();
        $this->get($this->hr($branch).'/attendance/report')->assertNotFound();
    }

    private function hr(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/hr';
    }

    private function employee(Branch $branch, string $name): int
    {
        $this->post($this->hr($branch).'/employees', ['name' => $name, 'nid' => (string) (1_000_000_000 + crc32($name) % 8_000_000_000), 'joined_on' => '2026-01-01', 'salary' => '30000', 'primary_branch_id' => $branch->id, 'branches' => [$branch->id], 'is_active' => 1])->assertSessionHasNoErrors()->assertRedirect();

        return (int) DB::table('employees')->where('name', $name)->value('id');
    }

    private function as(Staff $staff): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($staff, 'staff')->withSession(['hr_salary_until' => now()->getTimestamp() + 3600, 'hr_salary_staff' => $staff->id]);
    }

    private function fixture(string $name = 'Bistro'): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        foreach (['pos', 'payroll', 'reports'] as $code) {
            $id = DB::table('erp_modules')->where('code', $code)->value('id');
            DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $id, 'is_enabled' => true]);
            DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => $id, 'is_enabled' => true]);
        }
        DB::table('payroll_policies')->insert(['restaurant_id' => $tenant->id, 'salary_lock_hash' => Hash::make('salary-secret'), 'created_at' => now(), 'updated_at' => now()]);

        return [$tenant, $branch, $this->as($this->staff($tenant, [$branch], 'owner'))->staffOf($tenant)];
    }

    private function staffOf(Restaurant $tenant): Staff
    {
        return $tenant->staff()->where('role', 'owner')->firstOrFail();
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
