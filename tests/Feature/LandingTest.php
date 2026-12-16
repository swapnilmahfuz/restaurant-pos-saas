<?php

namespace Tests\Feature;

use App\Models\CentralAdmin;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LandingTest extends TestCase
{
    use RefreshDatabase;

    public function test_landing_page_is_public_and_hides_the_central_login(): void
    {
        $this->get('/')->assertOk()->assertSee('Stonebox Lab')->assertSee('Restaurant POS &amp; ERP', false)
            ->assertSee('Turf Management Software')->assertSee('Request a demo')->assertSee('Our clients')
            ->assertSee('Khulna Turf')->assertSee('Café Rimjhim')->assertSee(route('demo.request'), false)
            ->assertDontSee('central/login')->assertDontSee('Central')->assertDontSee('staff/login')
            ->assertDontSee('Staff sign in')->assertDontSee('Coming soon', false)->assertDontSee('style=', false);
    }

    public function test_landing_page_shows_the_company_phone_number_and_the_demo_form_repeats_it(): void
    {
        $this->get('/')->assertSee('01997509956')->assertSee('tel:01997509956', false);
        $this->get('/demo-request')->assertOk()->assertSee('01997509956')->assertSee('tel:01997509956', false);
    }

    public function test_demo_request_is_stored_and_shown_to_central_only(): void
    {
        $this->post('/demo-request', ['name' => 'Rahim', 'phone' => '+880 1711-000000', 'restaurant_name' => 'Cafe X'])
            ->assertRedirectToRoute('demo.received');
        $this->assertDatabaseHas('demo_requests', ['name' => 'Rahim', 'status' => 'new']);
        $this->post('/demo-request', ['name' => 'Bot', 'phone' => 'abc'])->assertSessionHasErrors('phone');
        $this->post('/demo-request', ['name' => 'Bot', 'phone' => '01711000000', 'website' => 'spam'])->assertSessionHasErrors('website');
        $this->assertSame(1, DB::table('demo_requests')->count());

        $this->get('/central/demo-requests')->assertRedirect();
        $admin = CentralAdmin::create(['email' => 'admin@example.test', 'password' => Hash::make('local-test-password-123')])->forceFill(['is_active' => true]);
        $admin->save();
        $id = DB::table('demo_requests')->value('id');
        $this->actingAs($admin, 'central')->get('/central/demo-requests')->assertOk()->assertSee('Rahim')->assertSee('Mark contacted');
        $this->patch('/central/demo-requests/'.$id)->assertRedirect();
        $this->assertDatabaseHas('demo_requests', ['id' => $id, 'status' => 'contacted']);
        $this->patch('/central/demo-requests/999')->assertNotFound();
    }

    public function test_demo_request_is_throttled(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/demo-request', ['name' => 'A', 'phone' => '01711000000']);
        }
        $this->post('/demo-request', ['name' => 'A', 'phone' => '01711000000'])->assertStatus(429);
    }

    public function test_landing_client_logos_are_fixed_and_the_central_listing_flag_still_toggles(): void
    {
        $shown = Restaurant::create(['name' => 'Aurora Cafe', 'email' => 'a@example.test']);
        $shown->forceFill(['approval_status' => 'approved', 'is_active' => true, 'show_on_landing' => true])->save();
        $hidden = Restaurant::create(['name' => 'Secret Diner', 'email' => 's@example.test']);
        $hidden->forceFill(['approval_status' => 'approved', 'is_active' => true])->save();

        $this->get('/')->assertDontSee('Secret Diner');

        $admin = CentralAdmin::create(['email' => 'admin@example.test', 'password' => Hash::make('local-test-password-123')])->forceFill(['is_active' => true]);
        $admin->save();
        $this->actingAs($admin, 'central')->patch('/central/restaurants/'.$hidden->id.'/landing', ['show' => 1])->assertRedirect();
        $this->assertTrue((bool) $hidden->fresh()->show_on_landing);
        $this->patch('/central/restaurants/'.$hidden->id.'/landing', ['show' => 0]);
        $this->assertFalse((bool) $hidden->fresh()->show_on_landing);
        $this->get('/')->assertDontSee('Secret Diner')->assertDontSee('Aurora Cafe');
    }

    public function test_central_sets_the_call_number_shown_on_the_landing_page(): void
    {
        $admin = CentralAdmin::create(['email' => 'admin@example.test', 'password' => Hash::make('local-test-password-123')])->forceFill(['is_active' => true]);
        $admin->save();
        $this->put('/central/settings-contact', ['phone' => '01711000000'])->assertRedirect();
        $this->actingAs($admin, 'central')->put('/central/settings-contact', ['phone' => 'nope'])->assertSessionHasErrors('phone');
        $this->put('/central/settings-contact', ['phone' => '+880 1711-000000'])->assertRedirectToRoute('central.settings');
        $this->get('/central/settings')->assertSee('+880 1711-000000');
        $this->get('/')->assertSee('+880 1711-000000')->assertSee('tel:+8801711000000', false)->assertDontSee('01997509956');
        $this->put('/central/settings-contact', ['phone' => ''])->assertRedirect();
        $this->get('/')->assertDontSee('tel:');
    }
}
