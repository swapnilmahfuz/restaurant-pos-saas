<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Brand colour, the header that names brand and branch, and switching between brands of the same person. */
class BrandHeaderTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'local-test-password-123';

    private function brand(string $name, string $role = 'owner'): Staff
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $staff = $tenant->staff()->make(['name' => 'Person', 'email' => 'person@example.test', 'password' => Hash::make(self::PASSWORD)]);
        $staff->forceFill(['role' => $role])->save();

        return $staff->refresh();
    }

    public function test_the_owner_picks_one_colour_for_the_brand_and_every_screen_shows_it_with_the_brand_name(): void
    {
        $aurora = $this->brand('Aurora Bistro');
        $rimjhim = $this->brand('Rimjhim House');

        $this->actingAs($aurora, 'staff')->get(route('staff.password'))->assertOk()
            ->assertSee('data-accent="clay"', false)->assertSee('hdr-name', false)->assertSee('Aurora Bistro');

        $this->post(route('staff.brand.colour'), ['color' => 'rose'])->assertRedirect(route('staff.password'));
        $this->assertSame('rose', DB::table('restaurants')->where('id', $aurora->restaurant_id)->value('brand_color'));
        $this->assertSame('clay', DB::table('restaurants')->where('id', $rimjhim->restaurant_id)->value('brand_color'));
        $this->get(route('staff.password'))->assertSee('data-accent="rose"', false);

        $this->post(route('staff.brand.colour'), ['color' => '#ff0000'])->assertSessionHasErrors('color');
        $this->post(route('staff.brand.colour'), [])->assertSessionHasErrors('color');
        $this->assertSame('rose', DB::table('restaurants')->where('id', $aurora->restaurant_id)->value('brand_color'));
    }

    public function test_the_phone_header_has_a_more_menu_with_theme_and_sign_out(): void
    {
        $owner = $this->brand('Aurora Bistro');

        $this->actingAs($owner, 'staff')->get(route('staff.password'))->assertOk()
            ->assertSee('more-menu', false)->assertSee('Dark mode')->assertSee('My settings')->assertSee('Sign out');
    }

    public function test_only_the_owner_changes_the_brand_colour(): void
    {
        $manager = $this->brand('Aurora Bistro', 'manager');

        $this->actingAs($manager, 'staff')->post(route('staff.brand.colour'), ['color' => 'navy'])->assertForbidden();
        $this->assertSame('clay', DB::table('restaurants')->where('id', $manager->restaurant_id)->value('brand_color'));
        $this->get(route('staff.password'))->assertOk()->assertDontSee('Brand colour');
    }

    public function test_one_person_in_two_brands_can_switch_without_a_password_but_only_between_verified_brands(): void
    {
        $aurora = $this->brand('Aurora Bistro');
        $rimjhim = $this->brand('Rimjhim House');
        $other = Restaurant::create(['name' => 'Stranger Grill', 'email' => 'stranger@example.test'])->staff()->make(['name' => 'Else', 'email' => 'else@example.test', 'password' => Hash::make('another-password-9')]);
        $other->forceFill(['role' => 'owner'])->save();
        DB::table('restaurants')->where('id', $rimjhim->restaurant_id)->update(['brand_color' => 'navy']);

        $this->post('/staff/login', ['email' => 'person@example.test', 'password' => self::PASSWORD])->assertRedirectToRoute('staff.login.choose');
        $this->post('/staff/login/choose', ['staff' => $aurora->id])->assertRedirectToRoute('staff.home');
        $this->assertAuthenticatedAs($aurora, 'staff');

        $this->get(route('staff.password'))->assertSee('Switch brand')->assertSee('Rimjhim House')->assertSee('bdot-navy', false)->assertDontSee('Stranger Grill');

        $this->post(route('staff.brand.switch'), ['staff' => $other->id])->assertForbidden();         // not verified with this password
        $this->assertAuthenticatedAs($aurora, 'staff');

        $this->post(route('staff.brand.switch'), ['staff' => $rimjhim->id])->assertRedirectToRoute('staff.home');
        $this->assertAuthenticatedAs($rimjhim, 'staff');
        $this->get(route('staff.password'))->assertSee('data-accent="navy"', false)->assertSee('Aurora Bistro');

        DB::table('staff')->where('id', $aurora->id)->update(['is_active' => false]);                  // switching re-checks the record
        $this->post(route('staff.brand.switch'), ['staff' => $aurora->id])->assertForbidden();
        $this->assertAuthenticatedAs($rimjhim, 'staff');
    }

    public function test_a_person_signed_in_to_one_brand_sees_no_switcher_and_cannot_switch(): void
    {
        $solo = $this->brand('Solo Cafe');

        $this->post('/staff/login', ['email' => 'person@example.test', 'password' => self::PASSWORD])->assertRedirectToRoute('staff.home');
        $this->get(route('staff.password'))->assertDontSee('Switch brand');
        $this->post(route('staff.brand.switch'), ['staff' => $solo->id])->assertRedirectToRoute('staff.home');   // switching to yourself is harmless
        $this->post(route('staff.brand.switch'), ['staff' => 999999])->assertForbidden();
    }
}
