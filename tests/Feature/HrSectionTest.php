<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The HR section: salary password and lock, fuller profile, ID card, bulk upload, leave allowances, day rate, encashment, payslips. */
class HrSectionTest extends TestCase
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

    public function test_salary_is_hidden_until_the_salary_password_is_entered(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $this->open($owner);
        $emp = $this->employee($branch, 'Rafi', '31000.00');
        $this->as($owner);
        $this->get($this->hr($branch))->assertOk()->assertSee('Rafi')->assertDontSee('31000.00')->assertSee('••••');
        $this->get($this->hr($branch).'/payroll')->assertRedirect($this->hr($branch).'/lock');
        $this->get($this->hr($branch).'/advances')->assertRedirect($this->hr($branch).'/lock');
        $this->get($this->hr($branch).'/export/payroll.xlsx?month=2026-12')->assertForbidden();
        $this->post($this->hr($branch).'/lock', ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->post($this->hr($branch).'/lock', ['password' => 'salary-secret'])->assertRedirect();
        $this->get($this->hr($branch))->assertSee('31000.00');
        $this->get($this->hr($branch).'/payroll')->assertOk();
        $this->post($this->hr($branch).'/lock/now')->assertRedirect();
        $this->get($this->hr($branch))->assertDontSee('31000.00');
        $this->assertSame(1, DB::table('pos_audit_events')->where('event', 'salary.unlocked')->count());
        $this->assertSame(1, DB::table('pos_audit_events')->where('event', 'salary.failed')->count());
        $this->assertNotNull($emp);
    }

    public function test_five_wrong_passwords_block_salary_and_unlocking_is_per_person(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $hr = $this->staff($tenant, [$branch], 'hr');
        $this->as($hr);
        for ($i = 0; $i < 5; $i++) {
            $this->post($this->hr($branch).'/lock', ['password' => 'nope'])->assertSessionHasErrors('password');
        }
        $this->post($this->hr($branch).'/lock', ['password' => 'salary-secret'])->assertSessionHasErrors('password');   // blocked even with the right one
        $this->assertSame(1, DB::table('pos_audit_events')->where('event', 'salary.blocked')->count());
        Carbon::setTestNow('2027-01-10 12:20:00 UTC');
        $this->post($this->hr($branch).'/lock', ['password' => 'salary-secret'])->assertSessionHasNoErrors();
        $this->get($this->hr($branch).'/payroll')->assertOk();
        // someone else on the same session does not inherit the unlock
        $this->actingAs($owner, 'staff');
        $this->get($this->hr($branch).'/payroll')->assertRedirect($this->hr($branch).'/lock');
    }

    public function test_the_unlock_times_out_and_the_owner_sets_who_may_see_salary(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $manager = $this->staff($tenant, [$branch], 'manager');
        $cashier = $this->staff($tenant, [$branch], 'cashier');
        $this->as($manager);
        $this->post($this->hr($branch).'/lock', ['password' => 'salary-secret'])->assertSessionHasNoErrors();
        $this->get($this->hr($branch).'/lock')->assertSee('Salary is unlocked');
        Carbon::setTestNow('2027-01-10 12:06:00 UTC');
        $this->get($this->hr($branch).'/lock')->assertSee('Salary is locked');
        $this->as($owner)->post($this->hr($branch).'/settings/access', ['manager_sees_salary' => 0, 'minutes' => 10])->assertRedirect();
        $this->as($manager)->get($this->hr($branch).'/lock')->assertForbidden();
        $this->as($cashier)->get($this->hr($branch).'/lock')->assertForbidden();
        $this->post($this->hr($branch).'/settings/access', ['manager_sees_salary' => 1, 'minutes' => 10])->assertForbidden();
        $this->as($owner)->post($this->hr($branch).'/settings/access', ['manager_sees_salary' => 1, 'minutes' => 3])->assertSessionHasErrors('minutes');
        $this->assertSame(10, (int) DB::table('payroll_policies')->value('salary_lock_minutes'));
    }

    public function test_only_the_owner_changes_the_salary_password_and_it_must_differ_from_the_login(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $hr = $this->staff($tenant, [$branch], 'hr');
        $this->as($hr)->post($this->hr($branch).'/settings/password', ['current' => 'salary-secret', 'new' => 'another-one', 'new_confirmation' => 'another-one'])->assertForbidden();
        $this->as($owner);
        $this->post($this->hr($branch).'/settings/password', ['current' => 'bad', 'new' => 'another-one', 'new_confirmation' => 'another-one'])->assertSessionHasErrors('current');
        $this->post($this->hr($branch).'/settings/password', ['current' => 'salary-secret', 'new' => 'unused-secret', 'new_confirmation' => 'unused-secret'])->assertSessionHasErrors('new');
        $this->post($this->hr($branch).'/settings/password', ['current' => 'salary-secret', 'new' => 'another-one', 'new_confirmation' => 'another-one'])->assertSessionHasNoErrors();
        $this->post($this->hr($branch).'/lock/now');
        $this->post($this->hr($branch).'/lock', ['password' => 'salary-secret'])->assertSessionHasErrors('password');
        $this->post($this->hr($branch).'/lock', ['password' => 'another-one'])->assertSessionHasNoErrors();
        // forgot it: the owner's login password proves who is asking
        $this->post($this->hr($branch).'/settings/password', ['login_password' => 'wrong', 'new' => 'third-one', 'new_confirmation' => 'third-one'])->assertSessionHasErrors('login_password');
        $this->post($this->hr($branch).'/settings/password', ['login_password' => 'unused-secret', 'new' => 'third-one', 'new_confirmation' => 'third-one'])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('third-one', DB::table('payroll_policies')->value('salary_lock_hash')));
        $this->get($this->hr($branch).'/settings/privacy')->assertOk()->assertSee('Recent salary access')->assertSee('password reset');
    }

    public function test_employee_profile_id_code_status_and_delete_rules(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $this->open($owner);
        $a = $this->employee($branch, 'Alpha', '20000.00');
        $b = $this->employee($branch, 'Beta', '21000.00');
        $this->assertSame(['BIS-0001', 'BIS-0002'], DB::table('employees')->orderBy('id')->pluck('code')->all());
        $base = ['name' => 'Gamma', 'joined_on' => '2026-01-01', 'salary' => '10000', 'primary_branch_id' => $branch->id, 'branches' => [$branch->id]];
        $this->post($this->hr($branch).'/employees', $base)->assertSessionHasErrors('nid');
        $this->post($this->hr($branch).'/employees', $base + ['nid' => '12345'])->assertSessionHasErrors('nid');
        $this->post($this->hr($branch).'/employees', $base + ['nid' => DB::table('employees')->where('id', $a)->value('nid')])->assertSessionHasErrors('nid');
        $this->post($this->hr($branch).'/employees', $base + ['nid' => '1234567890', 'blood_group' => 'Z+'])->assertSessionHasErrors('blood_group');
        Storage::fake('local');
        $this->post($this->hr($branch).'/employees', $base + ['nid' => '1234567890', 'blood_group' => 'B−', 'father_name' => 'Father', 'mother_name' => 'Mother', 'address' => 'Khulna', 'photo' => UploadedFile::fake()->image('p.png', 200, 200)])->assertSessionHasNoErrors();
        $g = DB::table('employees')->where('name', 'Gamma')->first();
        $this->assertSame('B-', $g->blood_group);
        $this->assertNotNull($g->photo_path);
        $this->get($this->hr($branch).'/employees/'.$g->id.'/photo')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $card = $this->get($this->hr($branch).'/employees/'.$g->id.'/id-card.pdf');
        $card->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $card->getContent());

        $this->post($this->hr($branch).'/employees/'.$a.'/deactivate')->assertRedirect();
        $this->assertSame(0, (int) DB::table('employees')->where('id', $a)->value('is_active'));
        $this->post($this->hr($branch).'/employees/'.$a.'/activate')->assertRedirect();
        $this->post($this->hr($branch).'/attendance', ['employee_id' => $b, 'work_date' => '2027-01-05', 'status' => 'absent'])->assertRedirect();
        $this->post($this->hr($branch).'/employees/'.$b.'/delete')->assertSessionHasErrors('employee');
        $this->assertDatabaseHas('employees', ['id' => $b]);
        $this->post($this->hr($branch).'/employees/'.$a.'/delete')->assertRedirect();
        $this->assertDatabaseMissing('employees', ['id' => $a]);

        $other = $this->fixture('Other');
        $this->as($other[2])->post($this->hr($branch).'/employees/'.$b.'/delete')->assertNotFound();
        $this->get($this->hr($branch).'/employees/'.$b.'/id-card.pdf')->assertNotFound();
    }

    public function test_bulk_upload_checks_every_row_and_imports_the_good_ones(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $this->open($owner);
        $this->employee($branch, 'Existing', '10000.00');
        $nid = DB::table('employees')->value('nid');
        $this->get($this->hr($branch).'/employees/template.csv')->assertOk()->assertSee('Full name *', false);
        $csv = "Full name *,Designation,Gross salary *,NID or birth reg. no *,Father name,Mother name,Address,Blood group,Phone,Joining date\n"
            ."Karim,Waiter,14000,1990123456789,,,,B+,01711,2027-01-01\n"
            ."Rina,Cashier,21000,2001234567891,,,,O-,,\n"
            ."NoNid,Cook,15000,,,,,,,\n"
            ."Dup,Cook,15000,{$nid},,,,,,\n"
            ."BadBlood,Cook,15000,1234567890,,,,C+,,\n";
        $file = UploadedFile::fake()->createWithContent('people.csv', $csv);
        $this->post($this->hr($branch).'/employees/bulk/check', ['file' => $file])->assertRedirect($this->hr($branch).'/employees/bulk');
        $this->get($this->hr($branch).'/employees/bulk')->assertOk()->assertSee('2</b> of 5 rows are ready', false)->assertSee('NID missing')->assertSee('NID already exists')->assertSee('Blood group not valid');
        $this->post($this->hr($branch).'/employees/bulk/confirm')->assertRedirect($this->hr($branch));
        $this->assertSame(['Existing', 'Karim', 'Rina'], DB::table('employees')->orderBy('id')->pluck('name')->all());
        $this->assertSame(['BIS-0001', 'BIS-0002', 'BIS-0003'], DB::table('employees')->orderBy('id')->pluck('code')->all());
        $this->assertSame(1_400_000, (int) DB::table('employees')->where('name', 'Karim')->value('salary_minor'));
        // importing salaries needs the salary password
        $this->post($this->hr($branch).'/lock/now');
        $this->post($this->hr($branch).'/employees/bulk/check', ['file' => UploadedFile::fake()->createWithContent('p.csv', "Zed,Cook,9000,1112223334,,,,,,\n")])->assertRedirect();
        $this->post($this->hr($branch).'/employees/bulk/confirm')->assertRedirect($this->hr($branch).'/lock');
        $this->assertDatabaseMissing('employees', ['name' => 'Zed']);
    }

    public function test_leave_allowances_split_extra_days_into_unpaid_and_holidays_are_per_month(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $this->open($owner);
        $this->post($this->hr($branch).'/settings/leave', ['casual_days' => 10, 'sick_days' => 14, 'earned_days' => 12, 'special_days' => 5, 'special_name' => 'Hajj', 'special_paid' => 0])->assertRedirect();
        $emp = $this->employee($branch, 'Rafi', '30000.00');
        $this->post($this->hr($branch).'/leaves', ['employee_id' => $emp, 'type' => 'casual', 'from_on' => '2027-02-01', 'to_on' => '2027-02-12'])->assertSessionHasNoErrors();
        $rows = DB::table('leaves')->orderBy('id')->get(['kind', 'type', 'from_on', 'to_on']);
        $this->assertSame(['paid', 'unpaid'], $rows->pluck('kind')->all());
        $this->assertSame('2027-02-10', substr($rows[0]->to_on, 0, 10));
        $this->assertSame('2027-02-11', substr($rows[1]->from_on, 0, 10));
        $this->post($this->hr($branch).'/leaves', ['employee_id' => $emp, 'type' => 'casual', 'from_on' => '2027-03-01', 'to_on' => '2027-03-02'])->assertSessionHasNoErrors();
        $this->assertSame('unpaid', DB::table('leaves')->orderByDesc('id')->value('kind'));       // the year's 10 days are used up
        $this->post($this->hr($branch).'/leaves', ['employee_id' => $emp, 'type' => 'special', 'from_on' => '2027-04-01', 'to_on' => '2027-04-02'])->assertSessionHasNoErrors();
        $this->assertSame('unpaid', DB::table('leaves')->orderByDesc('id')->value('kind'));      // special leave is unpaid here
        $this->get($this->hr($branch).'/leaves')->assertOk()->assertSee('Hajj');
        $this->post($this->hr($branch).'/leaves', ['employee_id' => $emp, 'type' => 'holiday', 'from_on' => '2027-05-01', 'to_on' => '2027-05-06'])->assertSessionHasNoErrors();
        $holidays = DB::table('leaves')->where('type', 'holiday')->orderBy('id')->pluck('kind')->all();
        $this->assertSame(['paid', 'unpaid'], $holidays);                                            // 4 holidays a month, 2 over
        $this->post($this->hr($branch).'/leaves', ['employee_id' => $emp, 'type' => 'holiday', 'from_on' => '2027-05-30', 'to_on' => '2027-06-02'])->assertSessionHasErrors('to_on');
    }

    public function test_day_rate_basis_holiday_encashment_and_advance_recovery_in_the_salary_sheet(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $this->open($owner);
        $this->post($this->hr($branch).'/settings/holidays', ['monthly_holidays' => 4, 'weekly_off' => 5, 'open_from' => '10:00', 'open_to' => '23:00'])->assertRedirect();
        $this->post($this->hr($branch).'/settings/salary', ['day_basis' => 'less_holidays', 'absence_deducts' => 1, 'unpaid_leave_deducts' => 1, 'proration' => 'none', 'encash_holidays' => 1])->assertRedirect();
        $this->assertSame(26, (int) DB::table('payroll_policies')->value('divisor_days'));
        $emp = $this->employee($branch, 'Rafi', '26000.00');
        $this->post($this->hr($branch).'/attendance', ['employee_id' => $emp, 'work_date' => '2026-12-05', 'status' => 'absent'])->assertRedirect();
        $this->post($this->hr($branch).'/leaves', ['employee_id' => $emp, 'type' => 'holiday', 'from_on' => '2026-12-10', 'to_on' => '2026-12-11'])->assertSessionHasNoErrors();
        $this->post($this->hr($branch).'/leaves/'.DB::table('leaves')->value('id').'/approved')->assertRedirect();
        $this->post($this->hr($branch).'/advances', ['employee_id' => $emp, 'key' => (string) Str::uuid(), 'amount' => '3000', 'months' => 3, 'method' => 'cash'])->assertRedirect($this->hr($branch).'/advances');
        $this->assertSame([300_000, 'out', 'cash'], [(int) DB::table('drawer_movements')->value('amount_minor'), DB::table('drawer_movements')->value('direction'), DB::table('expenses')->value('pay_method')]);   // cash advance leaves the drawer, so the Cash check shows it
        $this->post($this->hr($branch).'/payroll/preview', ['month' => '2026-12'])->assertRedirect();
        $line = DB::table('payroll_lines')->first();
        $this->assertSame(2_600_000, (int) $line->gross_minor);
        $this->assertSame(100_000, (int) $line->deduction_minor);          // one absent day = 26000 / 26
        $this->assertSame(200_000, (int) $line->encashment_minor);         // 4 holidays - 2 taken = 2 unused x 1000
        $this->assertSame(100_000, (int) $line->recovery_minor);           // 3000 over 3 months
        $this->assertSame(2_600_000 - 100_000 + 200_000 - 100_000, (int) $line->net_minor);
        $this->get($this->hr($branch).'/payroll/'.$line->run_id)->assertOk()->assertSee('Holiday encashment');
        // no encashment when the owner says no
        $this->post($this->hr($branch).'/settings/salary', ['day_basis' => 'days30', 'absence_deducts' => 1, 'unpaid_leave_deducts' => 1, 'proration' => 'none', 'encash_holidays' => 0])->assertRedirect();
        $this->post($this->hr($branch).'/payroll/preview', ['month' => '2026-12'])->assertRedirect();
        $line = DB::table('payroll_lines')->first();
        $this->assertSame(0, (int) $line->encashment_minor);
        $this->assertSame(86_667, (int) $line->deduction_minor);           // 26000 / 30
    }

    public function test_payslips_for_one_month_or_all_and_the_settings_pages_are_owner_only(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $this->open($owner);
        $this->post($this->hr($branch).'/settings/salary', ['day_basis' => 'days30', 'absence_deducts' => 1, 'unpaid_leave_deducts' => 1, 'proration' => 'none', 'encash_holidays' => 0])->assertRedirect();
        $emp = $this->employee($branch, 'Rafi', '30000.00');
        $this->employee($branch, 'Sumi', '22000.00');
        $this->post($this->hr($branch).'/payroll/preview', ['month' => '2026-12'])->assertRedirect();
        $run = DB::table('payroll_runs')->value('id');
        $one = $this->get($this->hr($branch).'/employees/'.$emp.'/payslip/2026-12.pdf');
        $one->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $one->getContent());
        $all = $this->get($this->hr($branch).'/payroll/'.$run.'/payslips.pdf');
        $all->assertOk();
        $this->assertGreaterThan(strlen($one->getContent()), strlen($all->getContent()));
        $this->get($this->hr($branch).'/employees/'.$emp.'/payslip/2026-11.pdf')->assertNotFound();
        $this->post($this->hr($branch).'/lock/now');
        $this->get($this->hr($branch).'/employees/'.$emp.'/payslip/2026-12.pdf')->assertRedirect($this->hr($branch).'/lock');
        $this->get($this->hr($branch).'/payroll/'.$run.'/payslips.pdf')->assertRedirect($this->hr($branch).'/lock');

        foreach (['holidays', 'leave', 'salary', 'privacy'] as $section) {
            $this->get($this->hr($branch).'/settings/'.$section)->assertOk();
        }
        $hr = $this->staff($tenant, [$branch], 'hr');
        $this->as($hr)->get($this->hr($branch).'/settings/holidays')->assertForbidden();
        $this->post($this->hr($branch).'/settings/holidays', ['monthly_holidays' => 4, 'weekly_off' => 5, 'open_from' => '10:00', 'open_to' => '23:00'])->assertForbidden();
    }

    private function hr(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/hr';
    }

    /** Signs in the person and unlocks salary, as they would in the browser. */
    private function open(Staff $staff): static
    {
        return $this->as($staff)->withSession(['hr_salary_until' => now()->getTimestamp() + 3600, 'hr_salary_staff' => $staff->id]);
    }

    private function employee(Branch $branch, string $name, string $salary): int
    {
        $this->post($this->hr($branch).'/employees', ['name' => $name, 'nid' => (string) (1_000_000_000 + crc32($name) % 8_000_000_000), 'joined_on' => '2026-01-01', 'salary' => $salary, 'primary_branch_id' => $branch->id, 'branches' => [$branch->id], 'is_active' => 1])->assertSessionHasNoErrors()->assertRedirect();

        return (int) DB::table('employees')->where('name', $name)->value('id');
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
        foreach (['pos', 'payroll', 'reports'] as $code) {
            DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
            DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }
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
