<?php

namespace Tests\Feature;

use App\Models\CentralAdmin;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** One form per restaurant or branch: tick modules, or enable or disable them all at once. */
class LicenseBulkTest extends TestCase
{
    use RefreshDatabase;

    public function test_central_admin_saves_ticked_modules_or_all_or_none_for_restaurant_and_branch(): void
    {
        $tenant = Restaurant::create(['name' => 'Bistro', 'email' => 'bistro@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        $other = Restaurant::create(['name' => 'Cafe', 'email' => 'cafe@example.test']);
        $otherBranch = $other->branches()->create(['name' => 'West']);
        $url = '/central/restaurants/'.$tenant->id;
        $count = fn (string $table, array $where = []) => DB::table($table)->where('restaurant_id', $tenant->id)->where($where)->where('is_enabled', true)->count();

        $this->put($url.'/licenses', ['mode' => 'all'])->assertNotFound();   // not signed in
        $admin = CentralAdmin::create(['email' => 'super@example.test', 'password' => Hash::make('Correct-Horse-9')])->refresh();
        $this->actingAs($admin, 'central');

        $this->put($url.'/licenses', ['mode' => 'save', 'modules' => ['pos', 'kitchen']])->assertRedirect();
        $this->assertSame(2, $count('restaurant_entitlements'));
        $this->get($url.'?tab=licences')->assertOk()->assertSee('Select all')->assertSee('Save licenses')->assertSee('licenses.js');
        $this->put($url.'/licenses', ['mode' => 'save', 'modules' => ['pos']])->assertRedirect();      // unticking kitchen switches it off
        $this->assertSame(1, $count('restaurant_entitlements'));
        $this->put($url.'/licenses', ['mode' => 'all'])->assertRedirect();
        $this->assertSame(12, $count('restaurant_entitlements'));
        $this->put($url.'/licenses', ['mode' => 'none'])->assertRedirect();
        $this->assertSame(0, $count('restaurant_entitlements'));
        $this->put($url.'/licenses', ['mode' => 'bogus'])->assertSessionHasErrors('mode');
        $this->put($url.'/licenses', ['mode' => 'save', 'modules' => ['nonsense']])->assertSessionHasErrors('modules.0');

        $this->put($url.'/branches/'.$branch->id.'/licenses', ['mode' => 'all'])->assertRedirect();
        $this->assertSame(12, $count('branch_entitlements', ['branch_id' => $branch->id]));
        $this->assertSame(0, DB::table('branch_entitlements')->where('restaurant_id', $other->id)->count());
        $this->put($url.'/branches/'.$otherBranch->id.'/licenses', ['mode' => 'all'])->assertNotFound();   // another restaurant's branch
        $this->assertSame(0, DB::table('branch_entitlements')->where('restaurant_id', $other->id)->count());
        $this->put($url.'/branches/'.$branch->id.'/licenses', ['mode' => 'none'])->assertRedirect();
        $this->assertSame(0, $count('branch_entitlements', ['branch_id' => $branch->id]));
        $this->assertGreaterThan(5, DB::table('commercial_audit_events')->where('event', 'like', 'license.%')->count());
    }
}
