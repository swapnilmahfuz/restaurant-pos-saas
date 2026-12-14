<?php

namespace Tests\Feature;

use App\Domain\Retention\Retention;
use App\Models\CentralAdmin;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Customer anonymisation after two idle years, trial data retention, and the owner-written consent wording. */
class RetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_customers_idle_for_two_years_are_anonymised_in_production_only(): void
    {
        Carbon::setTestNow('2027-01-10 12:00:00 UTC');
        [$tenant, $branch, $owner] = $this->fixture('Bistro', 'production');
        [$trial, $trialBranch] = $this->fixture('Trial', 'trial');
        $old = Carbon::now()->subYears(3);
        $idle = $this->customer($tenant, $branch, 'Idle', '+8801711000001', $old, true);
        $recent = $this->customer($tenant, $branch, 'Active', '+8801711000002', $old);
        $fresh = $this->customer($tenant, $branch, 'New', '+8801711000003', Carbon::now()->subMonths(3));
        $trialOld = $this->customer($trial, $trialBranch, 'Sandbox', '+8801711000004', $old);
        $this->bill($tenant, $branch, $recent, Carbon::now()->subMonths(5));

        $this->assertSame(1, Retention::anonymiseCustomers());

        $gone = DB::table('customers')->find($idle);
        $this->assertNull($gone->name);
        $this->assertNull($gone->phone);
        $this->assertNotNull($gone->anonymized_at);
        $this->assertFalse((bool) $gone->marketing_consent);
        $this->assertDatabaseHas('customer_consents', ['customer_id' => $idle, 'consent' => false, 'source' => 'system']);
        $this->assertDatabaseHas('commercial_audit_events', ['event' => 'customer.retention', 'restaurant_id' => $tenant->id]);
        foreach ([$recent, $fresh, $trialOld] as $kept) {
            $this->assertNull(DB::table('customers')->find($kept)->anonymized_at);
        }
        $this->assertSame(0, Retention::anonymiseCustomers());   // nothing left to do
        $this->artisan('ops:retention')->assertSuccessful();
    }

    public function test_trial_data_is_deleted_after_its_retention_days_and_only_central_changes_them(): void
    {
        Carbon::setTestNow('2027-01-10 12:00:00 UTC');
        [$a, $aBranch, $aOwner] = $this->fixture('TrialA', 'trial');     // default 10 days
        [$b] = $this->fixture('TrialB', 'trial');
        [$live, $liveBranch] = $this->fixture('Live', 'production');
        $customer = $this->customer($a, $aBranch, 'Guest', '+8801711000009', Carbon::now());
        $this->bill($a, $aBranch, $customer, Carbon::now());
        $this->assertSame(10, $a->fresh()->trial_retention_days);
        $a->forceFill(['access_expires_at' => now()->subDays(9)])->save();
        $b->forceFill(['access_expires_at' => now()->subDays(11), 'trial_retention_days' => 30])->save();

        $this->assertSame(0, Retention::purgeTrials());                    // A is ended 9 days, B has 30 days kept

        $a->forceFill(['access_expires_at' => now()->subDays(11)])->save();
        $this->assertSame(1, Retention::purgeTrials());
        $this->assertNotNull($a->fresh()->purged_at);
        $this->assertSame(0, DB::table('customers')->where('restaurant_id', $a->id)->count());
        $this->assertSame(0, DB::table('branches')->where('restaurant_id', $a->id)->count());
        $this->assertSame(0, DB::table('staff')->where('restaurant_id', $a->id)->count());
        $this->assertNull($b->fresh()->purged_at);
        $this->assertNull($live->fresh()->purged_at);
        $this->assertSame(1, DB::table('branches')->where('restaurant_id', $live->id)->count());
        $this->assertDatabaseHas('commercial_audit_events', ['event' => 'trial.purged', 'restaurant_id' => $a->id]);

        // staff cannot change retention; the central admin can, for trials only
        $this->as($this->staff($b, 'owner', 'Boss'))->patch('/central/restaurants/'.$b->id.'/expiration', ['access_days' => 5, 'retention_days' => 1])->assertRedirect();
        $this->assertSame(30, $b->fresh()->trial_retention_days);
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $admin = CentralAdmin::create(['email' => 'super@example.test', 'password' => Hash::make('Correct-Horse-9')])->refresh();
        $this->actingAs($admin, 'central')->get('/central/restaurants/'.$b->id)->assertOk()->assertSee('Keep trial data');
        $this->patch('/central/restaurants/'.$b->id.'/expiration', ['access_days' => 5, 'retention_days' => 20])->assertRedirect();
        $this->assertSame(20, $b->fresh()->trial_retention_days);
        $this->patch('/central/restaurants/'.$live->id.'/expiration', ['access_days' => 5, 'retention_days' => 20])->assertRedirect();
        $this->assertSame(10, $live->fresh()->trial_retention_days);       // production tenants keep the default
        $this->patch('/central/restaurants/'.$b->id.'/expiration', ['access_days' => 5, 'retention_days' => 999])->assertSessionHasErrors('retention_days');
    }

    public function test_each_restaurant_writes_its_own_single_consent_wording(): void
    {
        [$tenant, $branch, $owner] = $this->fixture('Bistro', 'production');
        [$other, $otherBranch, $otherOwner] = $this->fixture('Cafe', 'production');
        $cashier = $this->staff($tenant, 'cashier', 'Till');
        $crm = '/staff/branches/'.$branch->id.'/customers';

        $this->as($owner)->get($crm)->assertOk()->assertSee('Consent wording');
        $this->post($crm.'/consent-text', ['consent_text' => 'Bistro may SMS me weekly offers.'])->assertRedirect();
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'customer.consent_text']);
        $this->get('/staff/branches/'.$branch->id.'/pos')->assertOk()->assertSee('Bistro may SMS me weekly offers.')->assertDontSee('Marketing consent is separate');
        $this->as($otherOwner)->get('/staff/branches/'.$otherBranch->id.'/pos')->assertOk()->assertDontSee('Bistro may SMS')->assertSee('I agree to receive offers and news.');
        $this->as($cashier)->post($crm.'/consent-text', ['consent_text' => 'Hacked'])->assertForbidden();
        $this->as($owner)->post($crm.'/consent-text', ['consent_text' => str_repeat('x', 301)])->assertSessionHasErrors('consent_text');
        $this->post($crm.'/consent-text', ['consent_text' => ''])->assertRedirect();
        $this->assertNull($tenant->fresh()->customer_consent_text);
    }

    private function bill(Restaurant $tenant, $branch, int $customer, Carbon $settled): void
    {
        DB::table('pos_bills')->insert([
            'restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'customer_id' => $customer, 'mode' => 'pay_first', 'simulated' => false, 'status' => 'settled',
            'settled_at' => $settled, 'settled_total_minor' => 1000, 'created_at' => $settled, 'updated_at' => $settled,
        ]);
    }

    private function customer(Restaurant $tenant, $branch, string $name, string $phone, Carbon $created, bool $consent = false): int
    {
        return DB::table('customers')->insertGetId([
            'restaurant_id' => $tenant->id, 'name' => $name, 'phone' => $phone, 'marketing_consent' => $consent, 'first_branch_id' => $branch->id,
            'created_at' => $created, 'updated_at' => $created,
        ]);
    }

    private function module(string $code): int
    {
        return DB::table('erp_modules')->where('code', $code)->value('id');
    }

    private function fixture(string $name, string $type): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $tenant->forceFill(['tenant_type' => $type, 'access_expires_at' => $type === 'trial' ? now()->addDays(30) : null])->save();
        $branch = $tenant->branches()->create(['name' => 'Main']);
        foreach (['pos', 'tables', 'crm'] as $code) {
            DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
            DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }

        return [$tenant, $branch, $this->staff($tenant, 'owner', 'Owner')];
    }

    private function staff(Restaurant $tenant, string $role, string $name): Staff
    {
        $staff = $tenant->staff()->make(['name' => $name, 'email' => strtolower($name).'@'.strtolower($tenant->name).'.test', 'password' => Hash::make('unused-secret')]);
        $staff->forceFill(['role' => $role])->save();
        foreach ($tenant->branches as $branch) {
            $staff->branches()->attach($branch, ['restaurant_id' => $tenant->id]);
        }

        return $staff->refresh();
    }

    private function as(Staff $staff): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($staff, 'staff');
    }
}
