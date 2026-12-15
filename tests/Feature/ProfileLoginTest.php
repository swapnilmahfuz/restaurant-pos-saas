<?php

namespace Tests\Feature;

use App\Http\Controllers\SessionController;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Profile chooser on a browser that already signed in to a restaurant. */
class ProfileLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_browser_sees_no_profiles_and_a_successful_email_login_remembers_the_restaurant(): void
    {
        [$tenant, $owner] = $this->restaurant('Bistro');

        $this->get('/staff/login')->assertOk()->assertSee('Find your company')->assertDontSee('Aurora Owner');

        $response = $this->post('/staff/login', ['restaurant_email' => $tenant->email, 'email' => $owner->email, 'password' => 'secret-pass-1'])
            ->assertRedirectToRoute('staff.home');
        $response->assertCookie(SessionController::DEVICE_COOKIE);
    }

    public function test_a_remembered_browser_lists_only_active_staff_of_that_restaurant(): void
    {
        [$tenant, $owner] = $this->restaurant('Bistro');
        $cashier = $this->staff($tenant, 'cashier', 'Rina Cashier');
        $gone = $this->staff($tenant, 'waiter', 'Gone Waiter');
        $gone->forceFill(['is_active' => false])->save();
        [, $other] = $this->restaurant('Rival');

        $page = $this->withCookie(SessionController::DEVICE_COOKIE, (string) $tenant->id)->get('/staff/login');
        $page->assertOk()->assertSee('Who is signing in?')->assertSee($owner->name)->assertSee('Rina Cashier')
            ->assertDontSee('Gone Waiter')->assertDontSee($owner->email);
        $this->assertStringNotContainsString($other->name, $page->getContent());

        $this->withCookie(SessionController::DEVICE_COOKIE, (string) $tenant->id)->get('/staff/login?profile='.$cashier->id)
            ->assertOk()->assertSee('Enter your password')->assertSee('Rina Cashier')->assertDontSee($cashier->email);
        $this->withCookie(SessionController::DEVICE_COOKIE, (string) $tenant->id)->get('/staff/login?email=1')
            ->assertOk()->assertSee('Staff email')->assertDontSee('Who is signing in?');
    }

    public function test_a_profile_signs_in_with_a_password_only(): void
    {
        [$tenant] = $this->restaurant('Bistro');
        $cashier = $this->staff($tenant, 'cashier', 'Rina Cashier');
        $cookie = [SessionController::DEVICE_COOKIE => (string) $tenant->id];

        $this->withCookies($cookie)->post('/staff/login/profile', ['staff' => $cashier->id, 'password' => 'wrong-password'])
            ->assertRedirect('/staff/login?profile='.$cashier->id)->assertSessionHasErrors('email');
        $this->assertGuest('staff');

        $this->withCookies($cookie)->post('/staff/login/profile', ['staff' => $cashier->id, 'password' => 'secret-pass-1'])
            ->assertRedirectToRoute('staff.home');
        $this->assertAuthenticatedAs($cashier, 'staff');
    }

    public function test_a_profile_cannot_cross_restaurants_or_use_inactive_staff_or_a_missing_cookie(): void
    {
        [$tenant] = $this->restaurant('Bistro');
        [, $rivalOwner] = $this->restaurant('Rival');
        $inactive = $this->staff($tenant, 'waiter', 'Gone Waiter');
        $inactive->forceFill(['is_active' => false])->save();
        $cookie = [SessionController::DEVICE_COOKIE => (string) $tenant->id];

        $this->withCookies($cookie)->post('/staff/login/profile', ['staff' => $rivalOwner->id, 'password' => 'secret-pass-1'])->assertRedirectToRoute('staff.login');
        $this->withCookies($cookie)->post('/staff/login/profile', ['staff' => $inactive->id, 'password' => 'secret-pass-1'])->assertRedirectToRoute('staff.login');
        $this->post('/staff/login/profile', ['staff' => $rivalOwner->id, 'password' => 'secret-pass-1'])->assertRedirectToRoute('staff.login');
        $this->withCookies([SessionController::DEVICE_COOKIE => '999999'])->get('/staff/login')->assertSee('Find your company');
        $this->assertGuest('staff');
    }

    public function test_a_suspended_or_demo_restaurant_is_not_remembered(): void
    {
        [$tenant] = $this->restaurant('Bistro');
        DB::table('restaurants')->where('id', $tenant->id)->update(['tenant_type' => 'demo']);

        $this->withCookie(SessionController::DEVICE_COOKIE, (string) $tenant->id)->get('/staff/login')->assertSee('Find your company');
    }

    public function test_changing_the_restaurant_forgets_the_browser(): void
    {
        [$tenant] = $this->restaurant('Bistro');

        $response = $this->withCookie(SessionController::DEVICE_COOKIE, (string) $tenant->id)->post('/staff/login/change-company');
        $response->assertRedirectToRoute('staff.login');
        $cookie = collect($response->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === SessionController::DEVICE_COOKIE);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isCleared());
    }

    private function restaurant(string $name): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);

        return [$tenant, $this->staff($tenant, 'owner', $name === 'Bistro' ? 'Aurora Owner' : $name.' Owner')];
    }

    private function staff(Restaurant $tenant, string $role, string $name): Staff
    {
        static $hash = null;
        $hash ??= Hash::make('secret-pass-1');
        $staff = $tenant->staff()->make(['name' => $name, 'email' => $role.'-'.strtolower(str_replace(' ', '', $name)).'@'.strtolower($tenant->name).'.test', 'password' => $hash]);
        $staff->forceFill(['role' => $role])->save();

        return $staff->refresh();
    }
}
