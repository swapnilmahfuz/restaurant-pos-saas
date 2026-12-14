<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** D57: signed device check-ins mark attendance by themselves, never over a person's entry or in a locked month. */
class DeviceCheckInTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_device_events_mark_attendance_and_respect_manual_entries_and_locks(): void
    {
        Carbon::setTestNow('2027-01-10 12:00:00 UTC');   // 18:00 in Dhaka
        [$tenant, $branch, $hook, $secret, $employee] = $this->fixture('Bistro');
        [$other, $otherBranch, $otherHook, $otherSecret, $otherEmployee] = $this->fixture('Cafe');
        $n = 0;
        $send = function (string $hookId, string $secret, array $payload, ?string $status = null) use (&$n) {
            $body = json_encode($payload);
            $at = time();
            $event = 'evt-'.str_pad((string) ++$n, 8, '0', STR_PAD_LEFT);

            return $this->call('POST', '/hooks/'.$hookId, [], [], [], ['HTTP_X_TIMESTAMP' => (string) $at, 'HTTP_X_EVENT_ID' => $event, 'HTTP_X_SIGNATURE' => hash_hmac('sha256', $at.'.'.$event.'.'.$body, $secret), 'CONTENT_TYPE' => 'application/json'], $body);
        };

        $send($hook, $secret, ['device_user_id' => '17', 'at' => '2027-01-10T09:02:11+06:00'])->assertStatus(202);
        $row = DB::table('attendance')->where('employee_id', $employee)->sole();
        $this->assertSame(['present', '09:02', 'device', null], [$row->status, $row->check_in, $row->source, $row->recorded_by]);
        $this->assertNull($row->check_out);
        $send($hook, $secret, ['device_user_id' => '17', 'at' => '2027-01-10T17:30:00+06:00'])->assertStatus(202);   // the later scan is the check-out
        $this->assertSame('17:30', DB::table('attendance')->where('employee_id', $employee)->value('check_out'));
        $this->assertSame(1, DB::table('attendance')->count());
        $this->assertSame(2, DB::table('attendance_events')->where('employee_id', $employee)->count());
        $this->assertSame('check-out recorded', DB::table('integration_events')->orderByDesc('id')->value('reason'));

        // unknown numbers, other restaurants' numbers, future times and junk change nothing
        foreach ([['device_user_id' => '99', 'at' => '2027-01-10T10:00:00+06:00'], ['device_user_id' => '17', 'at' => '2027-01-11T10:00:00+06:00'], ['nonsense' => 1]] as $payload) {
            $send($hook, $secret, $payload)->assertStatus(202);
        }
        $this->assertSame(1, DB::table('attendance')->count());
        $send($otherHook, $otherSecret, ['device_user_id' => '17', 'at' => '2027-01-10T09:30:00+06:00'])->assertStatus(202);
        $this->assertSame($otherEmployee, (int) DB::table('attendance')->where('restaurant_id', $other->id)->value('employee_id'));
        $this->assertSame(1, DB::table('attendance')->where('restaurant_id', $tenant->id)->count());
        $send($hook, 'wrong-secret-wrong-secret-wrong-secret', ['device_user_id' => '17', 'at' => '2027-01-10T18:00:00+06:00'])->assertStatus(401);

        // a day a person recorded is never overwritten; a locked month is never touched
        DB::table('attendance')->where('employee_id', $employee)->update(['source' => 'manual', 'recorded_by' => null]);
        $send($hook, $secret, ['device_user_id' => '17', 'at' => '2027-01-10T19:00:00+06:00'])->assertStatus(202);
        $this->assertSame('17:30', DB::table('attendance')->where('employee_id', $employee)->value('check_out'));
        DB::table('payroll_runs')->insert(['restaurant_id' => $tenant->id, 'month' => '2027-01', 'status' => 'approved', 'policy' => '{}', 'created_by' => $this->owner($tenant, 'p'), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('attendance')->where('employee_id', $employee)->delete();
        $send($hook, $secret, ['device_user_id' => '17', 'at' => '2027-01-10T09:00:00+06:00'])->assertStatus(202);
        $this->assertSame(0, DB::table('attendance')->where('restaurant_id', $tenant->id)->count());
        $this->assertSame('ignored: payroll month is locked', DB::table('integration_events')->orderByDesc('id')->value('reason'));
    }

    private function fixture(string $name): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        $secret = 'device-secret-'.strtolower($name).'-0123456789';
        $public = str_pad('hook'.strtolower($name), 32, '0');
        DB::table('integrations')->insert([
            'restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'kind' => 'attendance_device', 'provider' => 'Any device', 'label' => 'Door', 'status' => 'enabled',
            'public_id' => $public, 'secret' => Crypt::encryptString($secret), 'created_by' => $this->owner($tenant, 'o'), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $employee = DB::table('employees')->insertGetId([
            'restaurant_id' => $tenant->id, 'name' => 'Rahim', 'joined_on' => '2026-01-01', 'salary_minor' => 3000000, 'primary_branch_id' => $branch->id, 'device_user_id' => '17', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('employee_branches')->insert(['restaurant_id' => $tenant->id, 'employee_id' => $employee, 'branch_id' => $branch->id]);

        return [$tenant, $branch, $public, $secret, $employee];
    }

    private function owner(Restaurant $tenant, string $tag): int
    {
        $owner = $tenant->staff()->make(['name' => 'Owner', 'email' => $tag.'@'.strtolower($tenant->name).'.test', 'password' => 'unused-secret']);
        $owner->forceFill(['role' => 'owner'])->save();

        return $owner->id;
    }
}
