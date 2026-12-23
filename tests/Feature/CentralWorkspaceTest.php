<?php

namespace Tests\Feature;

use App\Models\CentralAdmin;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** The redesigned central administration: overview, restaurant list with search, inbox and restaurant tabs. */
class CentralWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): void
    {
        CentralAdmin::create(['email' => 'admin@example.test', 'password' => Hash::make('local-test-password-123')]);
        $this->post('/staff/login', ['email' => 'admin@example.test', 'password' => 'local-test-password-123'])->assertRedirectToRoute('central.home');
    }

    public function test_the_overview_lists_what_needs_a_person(): void
    {
        $this->admin();
        $waiting = Restaurant::create(['name' => 'Tandoori Nights', 'email' => 'tandoori@example.test']);
        $waiting->forceFill(['approval_status' => 'pending'])->save();
        $live = Restaurant::create(['name' => 'Rimjhim House', 'email' => 'rimjhim@example.test']);
        DB::table('branches')->insert(['restaurant_id' => $live->id, 'name' => 'Uttara', 'approval_status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('demo_requests')->insert(['name' => 'Kamal', 'phone' => '01711000111', 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);

        $this->get('/central')->assertOk()->assertSee('Needs your attention')
            ->assertSee('Tandoori Nights: new restaurant waiting for approval')
            ->assertSee('Rimjhim House: branch "Uttara" waiting for approval', false)
            ->assertSee('1 new demo request');
        $this->get('/central/inbox')->assertOk()->assertSee('Tandoori Nights')->assertSee('Kamal')->assertSee('Mark contacted');
    }

    public function test_the_restaurant_list_searches_by_name_or_staff_email_and_filters(): void
    {
        $this->admin();
        $aurora = Restaurant::create(['name' => 'Aurora Bistro', 'email' => 'aurora@example.test']);
        $rimjhim = Restaurant::create(['name' => 'Rimjhim House', 'email' => 'rimjhim@example.test']);
        $rimjhim->staff()->make(['name' => 'Owner', 'email' => 'boss@example.test', 'password' => Hash::make('unused-secret')])->forceFill(['role' => 'owner'])->save();
        $rimjhim->forceFill(['tenant_type' => 'trial'])->save();

        $this->get('/central/restaurants')->assertOk()->assertSee('Aurora Bistro')->assertSee('Rimjhim House');
        $this->get('/central/restaurants?q=boss@example')->assertOk()->assertSee('Rimjhim House')->assertDontSee('Aurora Bistro');
        $this->get('/central/restaurants?q=Aurora')->assertOk()->assertSee('Aurora Bistro')->assertDontSee('Rimjhim House');
        $this->get('/central/restaurants?f=trial')->assertOk()->assertSee('Rimjhim House')->assertDontSee('Aurora Bistro');
        $this->get('/central/restaurants?q=%25')->assertOk()->assertDontSee('Aurora Bistro');   // a % is searched for, not a wildcard
        $this->assertNotNull($aurora->id);
    }

    public function test_a_restaurant_page_has_tabs_and_unknown_tabs_fall_back_to_overview(): void
    {
        $this->admin();
        $tenant = Restaurant::create(['name' => 'Aurora Bistro', 'email' => 'aurora@example.test']);

        foreach (['overview', 'branches', 'people', 'licences', 'activity'] as $tab) {
            $this->get('/central/restaurants/'.$tenant->id.'?tab='.$tab)->assertOk()->assertSee('Restaurant sections');
        }
        $this->get('/central/restaurants/'.$tenant->id.'?tab=anything')->assertOk()->assertSee('Public client list');
        $this->get('/central/restaurants/'.$tenant->id.'?tab=branches')->assertSee('Add and approve branch');
    }

    public function test_restaurant_staff_and_owner_passwords_need_six_characters_not_fifteen(): void
    {
        $this->admin();
        $tenant = Restaurant::create(['name' => 'Aurora Bistro', 'email' => 'aurora@example.test']);
        $tenant->branches()->create(['name' => 'Main']);

        $this->post('/central/restaurants/'.$tenant->id.'/staff', ['name' => 'Sumi', 'email' => 'sumi@example.test', 'role' => 'cashier', 'password' => 'abc12'])->assertSessionHasErrors('password');
        $this->post('/central/restaurants/'.$tenant->id.'/staff', ['name' => 'Sumi', 'email' => 'sumi@example.test', 'role' => 'cashier', 'password' => 'abc123'])->assertSessionHasNoErrors();
        $this->assertSame(1, $tenant->staff()->count());
    }
}
