<?php

namespace Tests\Feature;

use App\Domain\Platform\Secrets;
use App\Models\CentralAdmin;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** D4: service keys are written by the Super Admin only, stored encrypted and never shown or audited in clear. */
class PlatformSecretsTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_central_admin_saves_keys_and_the_value_is_encrypted_and_never_shown(): void
    {
        $tenant = Restaurant::create(['name' => 'Bistro', 'email' => 'bistro@example.test']);
        $owner = $tenant->staff()->make(['name' => 'Owner', 'email' => 'o@example.test', 'password' => Hash::make('unused-secret')]);
        $owner->forceFill(['role' => 'owner'])->save();
        $this->actingAs($owner, 'staff')->get('/central/settings')->assertRedirect('/central/login');
        $this->put('/central/settings/messaging', ['value' => 'stolen'])->assertRedirect('/central/login');
        $this->assertSame(0, DB::table('platform_secrets')->count());

        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $admin = CentralAdmin::create(['email' => 'super@example.test', 'password' => Hash::make('Correct-Horse-9')])->refresh();
        $this->actingAs($admin, 'central')->get('/central/settings')->assertOk()->assertSee('SMS or messaging provider key')->assertSee('Not set');
        $this->put('/central/settings/messaging', ['value' => 'sk-live-ABC123'])->assertRedirect('/central/settings');
        $this->assertNotSame('sk-live-ABC123', DB::table('platform_secrets')->value('value'));
        $this->assertSame('sk-live-ABC123', Secrets::get('messaging'));
        $this->get('/central/settings')->assertOk()->assertSee('A key is saved')->assertDontSee('sk-live-ABC123');
        $this->assertStringNotContainsString('sk-live', (string) DB::table('commercial_audit_events')->where('event', 'platform.secret_set')->value('details'));
        $this->assertDatabaseHas('commercial_audit_events', ['event' => 'platform.secret_set']);

        $this->put('/central/settings/unknown', ['value' => 'x'])->assertNotFound();
        $this->put('/central/settings/messaging', ['value' => 'sk-live-NEW'])->assertRedirect();
        $this->assertSame(1, DB::table('platform_secrets')->count());
        $this->assertSame('sk-live-NEW', Secrets::get('messaging'));
        $this->put('/central/settings/messaging', ['clear' => 1])->assertRedirect();
        $this->assertNull(Secrets::get('messaging'));
    }
}
