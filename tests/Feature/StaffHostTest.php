<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffHostTest extends TestCase
{
    use RefreshDatabase;

    public function test_without_a_staff_host_everything_stays_on_one_host(): void
    {
        config(['landing.staff_host' => null]);

        $this->get('http://anything.test/staff/login')->assertOk();
        $this->get('http://anything.test/')->assertOk()->assertSee('Our clients');
    }

    public function test_staff_pages_move_to_the_staff_host_and_the_company_page_stays_on_the_main_host(): void
    {
        config(['landing.staff_host' => 'staff.stoneboxlab.com']);

        $this->get('https://stoneboxlab.com/staff/login')->assertStatus(301)->assertRedirect('https://staff.stoneboxlab.com/staff/login');
        $this->get('https://stoneboxlab.com/staff?x=1')->assertStatus(301)->assertRedirect('https://staff.stoneboxlab.com/staff?x=1');
        $this->get('https://staff.stoneboxlab.com/staff/login')->assertOk()->assertSee('Your ID (email)');
        $this->get('https://staff.stoneboxlab.com/')->assertRedirect('https://staff.stoneboxlab.com/staff/login');
        $this->get('https://stoneboxlab.com/')->assertOk()->assertSee('Our clients')->assertDontSee('staff.stoneboxlab.com');
    }

    public function test_guest_qr_receipts_and_central_are_not_moved(): void
    {
        config(['landing.staff_host' => 'staff.stoneboxlab.com']);

        $this->get('https://stoneboxlab.com/central/login')->assertNotFound();
        $this->get('https://stoneboxlab.com/t/notarealtoken')->assertNotFound();
        $this->get('https://stoneboxlab.com/r/notarealtoken')->assertNotFound();
    }
}
