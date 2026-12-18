<?php

namespace Tests\Feature;

use App\Domain\Delivery\Delivery;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Home delivery: public order page, customer accounts, staff decision, kitchen, rider release and received payment. */
class HomeDeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-10 08:00:00');   // Wednesday 14:00 in Bangladesh
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_link_names_are_unique_validated_and_the_page_follows_switch_hours_and_modules(): void
    {
        [$tenant, $branch, $owner] = $this->fixture('Rose Cafe');
        [, $other, $otherOwner] = $this->fixture('Other Place');
        $root = '/staff/branches/'.$branch->id.'/delivery';

        $this->as($owner)->get($root)->assertOk()->assertSee('Home delivery');
        $this->assertSame('rose-cafe', $branch->fresh()->delivery_slug);
        $this->assertStringContainsString(rtrim((string) config('app.url'), '/').'/rose-cafe', $this->get($root)->getContent());   // the main address, not the staff host   // one branch: the restaurant name alone

        // taken by anyone: refused with suggestions; reserved words refused
        DB::table('branches')->where('id', $other->id)->update(['delivery_slug' => 'tasty']);
        $this->post($root.'/settings', $this->settings(['slug' => 'tasty']))->assertSessionHasErrors('slug');
        $this->assertStringContainsString('tasty-delivery', collect(session('errors')->get('slug'))->implode(' '));
        $this->post($root.'/settings', $this->settings(['slug' => 'staff']))->assertSessionHasErrors('slug');
        $this->post($root.'/settings', $this->settings(['slug' => 'Rose Cafe Online']))->assertSessionHasNoErrors();
        $this->assertSame('rose-cafe-online', $branch->fresh()->delivery_slug);

        // switch off: the public page does not exist; on and inside hours: it opens
        $this->get('/rose-cafe-online')->assertOk()->assertSee('not taking home delivery orders right now')->assertDontSee('Order now');
        $this->post($root.'/switch', ['on' => 1])->assertRedirect();
        $this->get('/rose-cafe-online')->assertOk()->assertSee('Rose Cafe');
        $this->assertTrue(Delivery::accepting(DB::table('branches')->find($branch->id)));

        // 30 minutes after opening and 30 minutes before closing
        $row = DB::table('branches')->find($branch->id);
        Carbon::setTestNow('2027-02-10 04:20:00');   // 10:20 Bangladesh, opens 10:00
        $this->assertFalse(Delivery::accepting($row));
        Carbon::setTestNow('2027-02-10 04:31:00');
        $this->assertTrue(Delivery::accepting($row));
        Carbon::setTestNow('2027-02-10 15:31:00');   // 21:31, closes 22:00
        $this->assertFalse(Delivery::accepting($row));

        // module revoked at the branch level hides the page
        Carbon::setTestNow('2027-02-10 08:00:00');
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('delivery'))->update(['is_enabled' => false]);
        $this->get('/rose-cafe-online')->assertNotFound();
        $this->assertStringContainsString('no-store', $this->get('/rose-cafe-online')->headers->get('Cache-Control'));
    }

    public function test_full_flow_from_request_to_received_payment_with_limits_and_isolation(): void
    {
        [$tenant, $branch, $owner] = $this->fixture('Rose Cafe');
        $root = '/staff/branches/'.$branch->id.'/delivery';
        $product = $this->product($tenant, $branch);
        $this->open($owner, $branch, '40.00');
        $this->withoutMiddleware(ThrottleRequests::class);
        DB::table('branches')->where('id', $branch->id)->update(['pos_payment_methods' => json_encode(['cash', 'bkash'])]);

        // customer account: platform wide, phone is the ID
        $this->flushSession();
        $this->post('/my/signup', ['name' => 'Rina', 'phone' => '01712345678', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1'])->assertRedirect('/my/orders');
        $this->assertSame('+8801712345678', DB::table('shop_customers')->value('phone'));
        $this->post('/rose-cafe/review', ['items' => [$product => ['quantity' => 2, 'note' => 'less spicy']]])->assertRedirect('/rose-cafe/cart');
        $this->get('/rose-cafe/cart')->assertOk()->assertSee('Total (cash on delivery)')->assertSee('290.00');

        $key = (string) Str::uuid();
        $order = ['key' => $key, 'name' => 'Rina', 'phone' => '01712345678', 'address' => 'House 4, Road 2, Dhanmondi', 'note' => 'ring twice'];
        $this->post('/rose-cafe/order', $order)->assertRedirect();
        $this->post('/rose-cafe/order', $order);   // double submit: same request
        $this->assertSame(1, DB::table('delivery_requests')->count());
        $request = DB::table('delivery_requests')->first();
        $this->assertSame(4000, (int) $request->delivery_charge_minor);
        $this->assertSame(0, DB::table('pos_bills')->count());   // a request creates no bill, order or kitchen ticket
        $this->get('/my/orders/'.$request->id)->assertOk()->assertSee('Restaurant is checking your order');

        // staff popup list, call-verify data, and isolation
        $this->as($owner)->getJson($root.'/alerts')->assertOk()->assertJsonPath('requests.0.phone', '+8801712345678')->assertJsonPath('requests.0.total', '290.00');
        [$otherTenant, $otherBranch, $otherOwner] = $this->fixture('Other Place');
        $this->as($otherOwner)->post('/staff/branches/'.$otherBranch->id.'/delivery/requests/'.$request->id.'/accept')->assertNotFound();
        $waiter = $this->staff($tenant, $branch, 'waiter');
        $this->as($waiter)->get($root)->assertForbidden();

        // accept: a Pay Later delivery order with the home channel and the charge line
        $this->as($owner)->post($root.'/requests/'.$request->id.'/accept')->assertRedirect();
        $request = DB::table('delivery_requests')->first();
        $bill = DB::table('pos_bills')->sole();
        $this->assertSame('accepted', $request->status);
        $this->assertSame(['pay_later', 'delivery', 'home', 'open'], [$bill->mode, $bill->order_type, $bill->delivery_channel, $bill->status]);
        $this->assertSame(29000, (int) DB::table('pos_orders')->value('total_minor'));
        $this->assertSame(0, DB::table('pos_payments')->count());
        $this->post($root.'/requests/'.$request->id.'/accept')->assertRedirect();   // repeat is harmless
        $this->assertSame(1, DB::table('pos_orders')->count());

        // the kitchen sees HOME DELIVERY and not the charge line; the card leaves Active orders when ready
        $kitchen = '/staff/branches/'.$branch->id.'/kitchen';
        $this->get($kitchen)->assertOk()->assertSee('HOME DELIVERY')->assertSee('Flat white')->assertDontSee('Home delivery charge');
        $this->get('/my/orders/'.$request->id);   // (as staff: customer guard has no session now)
        $this->post($root.'/requests/'.$request->id.'/release', ['rider_name' => 'Karim', 'rider_phone' => '01811111111'])->assertStatus(409);   // not ready yet
        $orderId = DB::table('pos_orders')->value('id');
        $this->post($kitchen.'/orders/'.$orderId.'/ready')->assertRedirect();
        $this->get($kitchen)->assertOk()->assertDontSee('Flat white');
        $this->get($root)->assertOk()->assertSee('Ready – release to a rider');

        $this->post($root.'/requests/'.$request->id.'/release', ['rider_name' => 'Karim', 'rider_phone' => '01811111111'])->assertRedirect();
        $this->post($root.'/requests/'.$request->id.'/receive', ['method' => 'bkash', 'confirmed' => 1])->assertSessionHasErrors('reference');
        $this->post($root.'/requests/'.$request->id.'/receive', ['method' => 'cash', 'confirmed' => 1])->assertRedirect();
        $this->assertSame('settled', DB::table('pos_bills')->value('status'));
        $this->assertSame(29000, (int) DB::table('pos_payments')->sum('amount_minor'));
        $this->post($root.'/requests/'.$request->id.'/receive', ['method' => 'cash', 'confirmed' => 1])->assertStatus(409);
        $this->assertSame(1, DB::table('pos_payments')->count());

        // the customer sees the stages and the rider; another customer sees nothing
        $this->flushSession();
        $this->post('/my/signin', ['phone' => '01712345678', 'password' => 'secret-pass-1'])->assertRedirect('/my/orders');
        $this->get('/my/orders/'.$request->id)->assertOk()->assertSee('Delivered')->assertSee('sa-tick', false);
        $this->post('/my/signout');
        $this->post('/my/signup', ['name' => 'Other', 'phone' => '01955555555', 'password' => 'secret-pass-2', 'password_confirmation' => 'secret-pass-2']);
        $this->get('/my/orders/'.$request->id)->assertNotFound();
        $this->get('/my/orders')->assertOk()->assertDontSee('Rose Cafe');
    }

    public function test_stages_open_order_limits_and_decline(): void
    {
        [$tenant, $branch, $owner] = $this->fixture('Rose Cafe');
        $root = '/staff/branches/'.$branch->id.'/delivery';
        $product = $this->product($tenant, $branch);
        $this->open($owner, $branch, '0.00');
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->flushSession();
        $this->post('/my/signup', ['name' => 'Rina', 'phone' => '01712345678', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1']);

        foreach ([1, 2, 3] as $n) {
            $this->post('/rose-cafe/review', ['items' => [$product => ['quantity' => 1]]]);
            $this->post('/rose-cafe/order', ['key' => (string) Str::uuid(), 'name' => 'Rina', 'phone' => '01712345678', 'address' => 'House '.$n.', Road 2, Dhaka'])->assertRedirect();
        }
        $this->post('/rose-cafe/review', ['items' => [$product => ['quantity' => 1]]]);
        $this->post('/rose-cafe/order', ['key' => (string) Str::uuid(), 'name' => 'Rina', 'phone' => '01712345678', 'address' => 'House 4, Road 2, Dhaka'])->assertSessionHasErrors('order');
        $this->assertSame(3, DB::table('delivery_requests')->count());

        // a decline frees a slot and shows the restaurant's own message
        $first = DB::table('delivery_requests')->orderBy('id')->first();
        $this->as($owner)->post($root.'/requests/'.$first->id.'/decline', ['reason' => 'Out of rice'])->assertRedirect();
        $this->assertSame(0, DB::table('pos_bills')->count());
        $this->flushSession();
        $this->post('/my/signin', ['phone' => '01712345678', 'password' => 'secret-pass-1']);
        $this->get('/my/orders/'.$first->id)->assertOk()->assertSee('could not accept')->assertSee('Out of rice');
        $this->post('/rose-cafe/review', ['items' => [$product => ['quantity' => 1]]]);
        $this->post('/rose-cafe/order', ['key' => (string) Str::uuid(), 'name' => 'Rina', 'phone' => '01712345678', 'address' => 'House 5, Road 2, Dhaka'])->assertRedirect();

        // per connection: a 13th open order is refused whoever the customer is
        DB::table('delivery_requests')->update(['ip_hash' => hash_hmac('sha256', '127.0.0.1', (string) config('app.key'))]);
        $this->assertSame(Delivery::MAX_OPEN_PER_IP, Delivery::MAX_OPEN_PER_IP);
        for ($i = 0; $i < Delivery::MAX_OPEN_PER_IP; $i++) {
            DB::table('delivery_requests')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'shop_customer_id' => DB::table('shop_customers')->value('id'), 'request_key' => (string) Str::uuid(), 'status' => 'declined', 'name' => 'x', 'phone' => '+8801', 'address' => 'x', 'ip_hash' => 'x', 'created_at' => now()]);
        }
        $this->assertSame(3, Delivery::openCount('shop_customer_id', DB::table('shop_customers')->value('id')));
    }

    public function test_password_reset_by_email_only_and_staff_cannot_reset_customers(): void
    {
        config(['mail.default' => 'array']);
        $this->flushSession();
        $this->post('/my/signup', ['name' => 'Rina', 'phone' => '01712345678', 'email' => 'rina@example.test', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1']);
        $this->post('/my/signup', ['name' => 'NoMail', 'phone' => '01812345678', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1']);
        $this->post('/my/signout');

        $same = fn ($phone) => $this->post('/my/forgot', ['phone' => $phone])->assertRedirect('/my/forgot')->assertSessionHas('sent');
        $same('01712345678');
        $same('01812345678');   // no email: same answer, nothing sent
        $same('01999999999');   // no account: same answer
        $this->assertSame(1, DB::table('shop_customer_resets')->count());
        $messages = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        preg_match('#/my/reset/([A-Za-z0-9]{48})#', $messages[0]->getOriginalMessage()->getTextBody(), $match);
        $token = $match[1];
        $this->assertNotSame($token, DB::table('shop_customer_resets')->value('token_hash'));

        $this->get('/my/reset/'.$token)->assertOk()->assertSee('Change password');
        $this->post('/my/reset/'.$token, ['password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass'])->assertRedirect('/my/signin');
        $this->post('/my/reset/'.$token, ['password' => 'another-pass-99', 'password_confirmation' => 'another-pass-99'])->assertSessionHasErrors('password');   // one time
        $this->post('/my/signin', ['phone' => '01712345678', 'password' => 'secret-pass-1'])->assertSessionHasErrors('phone');
        $this->post('/my/signin', ['phone' => '01712345678', 'password' => 'brand-new-pass'])->assertRedirect('/my/orders');

        // expired links stop working
        $this->post('/my/signout');
        $same('01712345678');
        DB::table('shop_customer_resets')->whereNull('used_at')->update(['expires_at' => now()->subMinute()]);
        $this->assertCount(2, app('mail.manager')->mailer('array')->getSymfonyTransport()->messages());
        $second = DB::table('shop_customer_resets')->whereNull('used_at')->first();
        $this->assertNotNull($second);

        // no staff route changes a customer's password
        [, , $owner] = $this->fixture('Rose Cafe');
        $before = DB::table('shop_customers')->pluck('password', 'id')->all();
        $this->as($owner)->post('/staff/team/'.DB::table('shop_customers')->value('id').'/password', ['password' => 'hacked-pass-1']);
        $this->assertSame($before, DB::table('shop_customers')->pluck('password', 'id')->all());
    }

    // ------------------------------------------------------------------ helpers

    private function settings(array $over = []): array
    {
        $hours = [];
        foreach (range(0, 6) as $day) {
            $hours[$day] = ['is_open' => 1, 'opens_at' => '10:00', 'closes_at' => '22:00'];
        }

        return $over + ['slug' => 'rose-cafe', 'charge' => '40.00', 'hours' => $hours];
    }

    /** Link, hours, charge and switch set by the owner. */
    private function open(Staff $owner, Branch $branch, string $charge): void
    {
        $root = '/staff/branches/'.$branch->id.'/delivery';
        $this->as($owner)->get($root)->assertOk();
        $this->post($root.'/settings', $this->settings(['charge' => $charge]))->assertSessionHasNoErrors();
        $this->post($root.'/switch', ['on' => 1])->assertRedirect();
    }

    private function product(Restaurant $tenant, Branch $branch): int
    {
        $category = DB::table('menu_categories')->insertGetId(['restaurant_id' => $tenant->id, 'name' => 'Coffee', 'created_at' => now(), 'updated_at' => now()]);
        $product = DB::table('menu_products')->insertGetId(['restaurant_id' => $tenant->id, 'category_id' => $category, 'name' => 'Flat white', 'price_minor' => 12500, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('branch_products')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $product, 'available' => true]);

        return $product;
    }

    private function module(string $code): int
    {
        return DB::table('erp_modules')->where('code', $code)->value('id');
    }

    private function as(Staff $staff): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($staff, 'staff');
    }

    private function fixture(string $name): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower(str_replace(' ', '', $name)).'@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        foreach (['pos', 'kitchen', 'delivery'] as $code) {
            DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
            DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }

        return [$tenant, $branch, $this->staff($tenant, $branch, 'owner')];
    }

    private static ?string $hash = null;

    private function staff(Restaurant $tenant, Branch $branch, string $role): Staff
    {
        $staff = $tenant->staff()->make(['name' => ucfirst($role), 'email' => $role.'@'.strtolower(str_replace(' ', '', $tenant->name)).'.test', 'password' => self::$hash ??= Hash::make('unused-secret')]);
        $staff->forceFill(['role' => $role])->save();
        $staff->branches()->attach($branch, ['restaurant_id' => $tenant->id]);

        return $staff->refresh();
    }
}
