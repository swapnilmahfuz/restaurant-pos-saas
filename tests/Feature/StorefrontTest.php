<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CentralAdmin;
use App\Models\Restaurant;
use App\Models\Staff;
use App\Support\Images;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Storefront: photos, cover, marketplace opt-in and block, one-restaurant cart, popular items from real sales. */
class StorefrontTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-10 08:00:00');
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_cover_photo_cuisine_and_food_photos_are_public_only_for_sellable_items_and_cacheable(): void
    {
        [$tenant, $branch, $owner] = $this->restaurant('Aurora Cafe');
        $this->settings($owner, $branch, ['cuisine' => 'Cafe · Burgers', 'cover' => UploadedFile::fake()->image('cover.png', 1600, 900)]);
        $this->assertNotNull($branch->fresh()->delivery_cover_path);
        $product = $this->product($tenant, $branch, 'Burger');
        $hidden = $this->product($tenant, $branch, 'Hidden', false);
        DB::table('menu_products')->whereIn('id', [$product, $hidden])->update(['photo_path' => Images::store(UploadedFile::fake()->image('f.png', 600, 600), $tenant->id, 'food', 480)]);

        $page = $this->get('/aurora-cafe')->assertOk()->assertSee('Cafe · Burgers')->assertSee('/aurora-cafe/cover', false)->assertSee('/aurora-cafe/photo/'.$product, false)->assertSee('shop.js', false);
        $this->assertStringContainsString("script-src 'self'", $page->headers->get('Content-Security-Policy'));
        $this->get('/aurora-cafe/cover')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('max-age=300', $this->get('/aurora-cafe/photo/'.$product)->headers->get('Cache-Control'));
        $this->get('/aurora-cafe/photo/'.$hidden)->assertNotFound();       // not sold at this branch right now
        $this->get('/aurora-cafe/logo')->assertNotFound();                  // no logo uploaded
        $this->assertStringContainsString('no-store', $this->get('/aurora-cafe')->headers->get('Cache-Control'));

        // another restaurant's item is not reachable through this link
        [$otherTenant, $otherBranch] = $this->restaurant('Other Place');
        $foreign = $this->product($otherTenant, $otherBranch, 'Foreign');
        $this->get('/aurora-cafe/photo/'.$foreign)->assertNotFound();
    }

    public function test_marketplace_listing_needs_owner_choice_and_central_can_block(): void
    {
        [, $branch, $owner] = $this->restaurant('Aurora Cafe');
        [, $other, $otherOwner] = $this->restaurant('Burger House');
        $this->settings($owner, $branch);
        $this->settings($otherOwner, $other, ['cuisine' => 'Burgers']);

        $this->get('/aurora-cafe')->assertOk()->assertSee('No other restaurants are listed yet')->assertDontSee('Burger House');
        $this->settings($otherOwner, $other, ['cuisine' => 'Burgers', 'marketplace_listed' => 1]);
        $this->get('/aurora-cafe')->assertOk()->assertSee('Burger House')->assertSee('Open');

        // central blocks it whatever the owner chose
        $admin = CentralAdmin::query()->forceCreate(['email' => 'admin@example.test', 'password' => Hash::make('x-secret-123'), 'is_active' => true]);
        $this->actingAs($admin, 'central')->patch('/central/restaurants/'.$other->restaurant_id.'/branches/'.$other->id.'/marketplace', ['blocked' => 1])->assertRedirect();
        $this->app['auth']->forgetGuards();
        $this->get('/aurora-cafe')->assertOk()->assertDontSee('Burger House');
        // staff cannot use the central route
        $this->actingAs($otherOwner, 'staff')->patch('/central/restaurants/'.$other->restaurant_id.'/branches/'.$other->id.'/marketplace', ['blocked' => 0])->assertNotFound();
        $this->assertTrue((bool) DB::table('branches')->where('id', $other->id)->value('marketplace_blocked'));
    }

    public function test_one_restaurant_cart_asks_before_replacing_and_popular_needs_real_sales(): void
    {
        [$tenant, $branch, $owner] = $this->restaurant('Aurora Cafe');
        [$tenant2, $branch2, $owner2] = $this->restaurant('Burger House');
        $this->settings($owner, $branch);
        $this->settings($owner2, $branch2);
        $a = $this->product($tenant, $branch, 'Latte');
        $b = $this->product($tenant2, $branch2, 'Whopper');
        $this->flushSession();

        $this->get('/aurora-cafe')->assertOk()->assertDontSee('Popular with customers');
        $this->post('/aurora-cafe/review', ['items' => [$a => ['quantity' => 2]]])->assertRedirect('/aurora-cafe/cart');
        $this->post('/burger-house/review', ['items' => [$b => ['quantity' => 1]]])->assertRedirect('/burger-house/replace');
        $this->get('/burger-house/replace')->assertOk()->assertSee('Aurora Cafe')->assertSee('Clear and start new');
        $this->assertSame('aurora-cafe', session('shop_cart.slug'));          // nothing was removed silently

        $this->post('/burger-house/replace', ['choice' => 'keep'])->assertRedirect('/aurora-cafe');
        $this->assertSame('aurora-cafe', session('shop_cart.slug'));
        $this->post('/burger-house/review', ['items' => [$b => ['quantity' => 1]]]);
        $this->post('/burger-house/replace', ['choice' => 'new'])->assertRedirect('/burger-house/cart');
        $this->assertSame('burger-house', session('shop_cart.slug'));
        $this->get('/aurora-cafe/cart')->assertRedirect('/aurora-cafe');       // the old cart is gone

        // "Popular" appears only from real, non-demo sales
        $this->sale($tenant, $branch, $a, 3, false);
        $this->get('/aurora-cafe')->assertOk()->assertSee('Popular with customers');
        DB::table('pos_bills')->update(['simulated' => true]);
        $this->get('/aurora-cafe')->assertOk()->assertDontSee('Popular with customers');
    }

    // ------------------------------------------------------------------ helpers

    private function settings(Staff $owner, Branch $branch, array $over = []): void
    {
        $hours = [];
        foreach (range(0, 6) as $day) {
            $hours[$day] = ['is_open' => 1, 'opens_at' => '10:00', 'closes_at' => '22:00'];
        }
        $slug = $branch->fresh()->delivery_slug;
        $root = '/staff/branches/'.$branch->id.'/delivery';
        $this->actingAs($owner, 'staff')->get($root)->assertOk();
        $this->post($root.'/settings', $over + ['slug' => $branch->fresh()->delivery_slug, 'charge' => '40.00', 'hours' => $hours])->assertSessionHasNoErrors();
        $this->post($root.'/switch', ['on' => 1]);
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    private function sale(Restaurant $tenant, Branch $branch, int $product, int $quantity, bool $simulated): void
    {
        $staff = Staff::query()->where('restaurant_id', $tenant->id)->first();
        $bill = DB::table('pos_bills')->insertGetId(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'mode' => 'pay_later', 'status' => 'settled', 'simulated' => $simulated, 'created_at' => now(), 'updated_at' => now()]);
        $order = DB::table('pos_orders')->insertGetId(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'bill_id' => $bill, 'number' => (string) Str::ulid(), 'status' => 'accepted', 'preparation_status' => 'ready', 'staff_id' => $staff->id, 'subtotal_minor' => 100, 'discount_minor' => 0, 'vat_minor' => 0, 'sd_minor' => 0, 'service_minor' => 0, 'total_minor' => 100, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pos_order_lines')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'order_id' => $order, 'product_id' => $product, 'product_name' => 'x', 'quantity' => $quantity, 'unit_price_minor' => 100]);
    }

    private function module(string $code): int
    {
        return DB::table('erp_modules')->where('code', $code)->value('id');
    }

    private function product(Restaurant $tenant, Branch $branch, string $name, bool $available = true): int
    {
        $category = DB::table('menu_categories')->where('restaurant_id', $tenant->id)->value('id')
            ?? DB::table('menu_categories')->insertGetId(['restaurant_id' => $tenant->id, 'name' => 'Mains', 'created_at' => now(), 'updated_at' => now()]);
        $product = DB::table('menu_products')->insertGetId(['restaurant_id' => $tenant->id, 'category_id' => $category, 'name' => $name, 'price_minor' => 12000, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('branch_products')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product, 'available' => $available]);

        return $product;
    }

    /** @return array{0:Restaurant,1:Branch,2:Staff} */
    private function restaurant(string $name): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower(str_replace(' ', '', $name)).'@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        foreach (['pos', 'kitchen', 'delivery'] as $code) {
            DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
            DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }
        $owner = $tenant->staff()->make(['name' => 'Owner', 'email' => 'owner@'.strtolower(str_replace(' ', '', $name)).'.test', 'password' => Hash::make('unused-secret')]);
        $owner->forceFill(['role' => 'owner'])->save();
        $owner->branches()->attach($branch, ['restaurant_id' => $tenant->id]);

        return [$tenant, $branch, $owner->refresh()];
    }
}
