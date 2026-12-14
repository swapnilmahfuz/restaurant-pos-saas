<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CentralAdmin;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Phase 9: employees, roster, attendance, leave, advances, payroll runs, payslips. */
class IntegrationsTest extends TestCase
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

    public function test_registry_is_owner_only_off_by_default_and_paid_needs_approved_cost(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $manager = $this->staff($tenant, [$branch], 'manager');
        $this->as($manager)->get($this->ops($branch))->assertForbidden();
        $this->as($owner)->post($this->ops($branch), ['kind' => 'payment_gateway', 'provider' => 'Any Gateway', 'label' => 'Cards'])->assertRedirect()->assertSessionHas('secret');
        $this->post($this->ops($branch), ['kind' => 'bogus', 'provider' => 'x', 'label' => 'y'])->assertSessionHasErrors('kind');
        $id = (int) DB::table('integrations')->value('id');
        $this->assertSame('disabled', DB::table('integrations')->value('status'));
        $this->assertStringNotContainsString('secret', (string) DB::table('integrations')->value('label'));
        $this->get($this->ops($branch))->assertOk()->assertSee('Cards');

        $this->post($this->ops($branch).'/'.$id.'/cost', ['is_paid' => 1, 'monthly_cost' => '1500.00'])->assertRedirect();
        $this->post($this->ops($branch).'/'.$id.'/enable')->assertStatus(409);                       // cost not approved
        $this->post($this->ops($branch).'/'.$id.'/approve-cost')->assertRedirect();
        $this->post($this->ops($branch).'/'.$id.'/enable')->assertStatus(409);                       // the platform has set no limit
        $this->patch('/central/restaurants/'.$tenant->id.'/connection-cap', ['cap' => '2000.00'])->assertRedirect('/central/login');   // staff are not central admins
        $this->assertNull($tenant->fresh()->paid_connection_cap_minor);
        $admin = CentralAdmin::create(['email' => 'super@example.test', 'password' => Hash::make('Correct-Horse-9')])->refresh();
        $this->actingAs($admin, 'central')->patch('/central/restaurants/'.$tenant->id.'/connection-cap', ['cap' => '1000.00'])->assertRedirect();
        $this->assertDatabaseHas('commercial_audit_events', ['event' => 'connections.cap', 'restaurant_id' => $tenant->id]);
        $this->as($owner)->post($this->ops($branch).'/'.$id.'/enable')->assertStatus(409);           // 1500 is above a 1000 limit
        $this->actingAs($admin, 'central')->patch('/central/restaurants/'.$tenant->id.'/connection-cap', ['cap' => '1500.00'])->assertRedirect();
        $this->as($owner)->post($this->ops($branch).'/'.$id.'/enable')->assertRedirect();
        $this->assertSame('enabled', DB::table('integrations')->value('status'));
        $this->get($this->ops($branch))->assertSee('1500.00');
        $this->post($this->ops($branch).'/'.$id.'/cost', ['is_paid' => 1, 'monthly_cost' => '2000.00'])->assertRedirect();
        $this->assertSame('disabled', DB::table('integrations')->value('status'));                    // a cost change withdraws approval and switches off
        $this->assertNull(DB::table('integrations')->value('cost_approved_at'));
        $this->get($this->ops($branch).'/'.$id)->assertOk()->assertSee('/hooks/');
    }

    public function test_signed_events_are_verified_and_replays_refused(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $this->as($owner)->post($this->ops($branch), ['kind' => 'attendance_device', 'provider' => 'Device', 'label' => 'Door'])->assertRedirect();
        $secret = session('secret');
        $row = DB::table('integrations')->first();
        $this->assertNotSame($secret, $row->secret);                                                  // stored encrypted
        $this->assertSame($secret, Crypt::decryptString($row->secret));
        $send = function (string $event, string $body, ?string $secret = null, ?int $at = null) use ($row) {
            $at ??= time();
            $sig = hash_hmac('sha256', $at.'.'.$event.'.'.$body, $secret ?? Crypt::decryptString(DB::table('integrations')->where('id', $row->id)->value('secret')));

            return $this->call('POST', '/hooks/'.$row->public_id, [], [], [], ['HTTP_X_TIMESTAMP' => (string) $at, 'HTTP_X_EVENT_ID' => $event, 'HTTP_X_SIGNATURE' => $sig, 'CONTENT_TYPE' => 'application/json'], $body);
        };
        $send('evt-00000001', '{"a":1}')->assertStatus(404);                                          // disabled endpoints reveal nothing
        $this->post($this->ops($branch).'/'.$row->id.'/enable')->assertRedirect();
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $send('evt-00000001', '{"a":1}')->assertStatus(202);
        $send('evt-00000001', '{"a":1}')->assertStatus(409);                                          // replay
        $send('evt-00000002', '{"a":1}', 'wrong-secret')->assertStatus(401);
        $send('evt-00000003', '{"a":1}', null, time() - 3600)->assertStatus(400);                      // stale
        $send('evt-00000004', str_repeat('x', 20000))->assertStatus(413);
        $this->call('POST', '/hooks/'.$row->public_id, [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(400);
        $this->call('POST', '/hooks/'.str_repeat('a', 32), [], [], [], [], '{}')->assertStatus(404);
        $this->assertSame(1, DB::table('integration_events')->where('outcome', 'accepted')->count());
        $this->assertSame(4, DB::table('integration_events')->where('outcome', 'rejected')->count());

        $this->as($owner)->post($this->ops($branch).'/'.$row->id.'/rotate')->assertRedirect()->assertSessionHas('secret');
        $send('evt-00000005', '{}', $secret)->assertStatus(401);                                      // the old secret no longer works
        $this->get($this->ops($branch).'/'.$row->id)->assertOk()->assertSee('Bad signature.');
    }

    public function test_other_restaurant_cannot_reach_a_connection_and_consolidated_view_lists_branches(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $this->as($owner)->post($this->ops($branch), ['kind' => 'weather', 'provider' => 'W', 'label' => 'Rain'])->assertRedirect();
        $id = (int) DB::table('integrations')->value('id');
        [, $otherBranch, $otherOwner] = $this->fixture('Other');
        $this->as($otherOwner)->get($this->ops($otherBranch).'/'.$id)->assertNotFound();
        $this->post($this->ops($otherBranch).'/'.$id.'/enable')->assertNotFound();
        $this->as($owner)->get($this->ops($branch).'/consolidated')->assertOk()->assertSee('Main')->assertSee('Total');
        $this->get($this->ops($branch).'/consolidated?from=2027-02-01&to=2027-01-01')->assertSessionHasErrors('to');
    }

    public function test_restore_check_command_runs_read_only(): void
    {
        $this->artisan('ops:verify-restore')->assertExitCode(0);
    }

    private function ops(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/operations';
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

    private function grantBranch(Restaurant $tenant, Branch $branch): void
    {
        foreach (['pos', 'operations', 'reports'] as $code) {
            DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }
    }

    private function fixture(string $name = 'Bistro'): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        foreach (['pos', 'operations', 'reports'] as $code) {
            DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }
        $this->grantBranch($tenant, $branch);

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
