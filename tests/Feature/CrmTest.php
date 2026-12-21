<?php

namespace Tests\Feature;

use App\Domain\Crm\Customers;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 5: optional customer capture, separate marketing consent and the permissioned restaurant-wide CRM. */
class CrmTest extends TestCase
{
    use RefreshDatabase;

    public function test_phones_are_normalised_and_bad_ones_refused(): void
    {
        $this->assertSame('+8801712345678', Customers::phone('01712-345 678'));
        $this->assertSame('+8801712345678', Customers::phone('8801712345678'));
        $this->assertSame('+8801712345678', Customers::phone('+880 1712 345678'));
        $this->assertSame('+447911123456', Customers::phone('00447911123456'));
        $this->assertNull(Customers::phone('  '));
        $this->expectException(ValidationException::class);
        Customers::phone('12ab');
    }

    public function test_capture_is_optional_matches_by_phone_and_never_changes_consent_silently(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $cashier = $this->staff($tenant, [$branch], 'cashier');
        $product = $this->product($branch, $owner);

        $this->as($cashier)->postJson($this->pos($branch).'/requests', $this->sale($product))->assertOk();            // no customer at all
        $this->assertSame(0, DB::table('customers')->count());
        $this->assertNull(DB::table('pos_bills')->value('customer_id'));

        $this->postJson($this->pos($branch).'/requests', $this->sale($product, ['customer_name' => '  Rina   Akter ', 'customer_phone' => '01712 345678']))->assertOk();
        $customer = DB::table('customers')->sole();
        $this->assertSame('Rina Akter', $customer->name);
        $this->assertSame('+8801712345678', $customer->phone);
        $this->assertFalse((bool) $customer->marketing_consent);                        // consent is never assumed
        $this->assertSame(0, DB::table('customer_consents')->count());
        $this->assertSame($customer->id, (int) DB::table('pos_bills')->orderByDesc('id')->value('customer_id'));

        // the same phone, written differently and with the consent box ticked
        $this->postJson($this->pos($branch).'/requests', $this->sale($product, ['customer_phone' => '+8801712345678', 'marketing_consent' => true]))->assertOk();
        $this->assertSame(1, DB::table('customers')->count());
        $this->assertTrue((bool) DB::table('customers')->value('marketing_consent'));
        $this->assertSame(1, DB::table('customer_consents')->where('consent', true)->count());
        // an unticked box later does not withdraw it, and a tick with no name or phone creates nothing
        $this->postJson($this->pos($branch).'/requests', $this->sale($product, ['customer_phone' => '01712345678']))->assertOk();
        $this->assertTrue((bool) DB::table('customers')->value('marketing_consent'));
        $this->postJson($this->pos($branch).'/requests', $this->sale($product, ['marketing_consent' => true]))->assertOk();
        $this->assertSame(1, DB::table('customers')->count());
        $this->postJson($this->pos($branch).'/requests', $this->sale($product, ['customer_phone' => 'abc']))->assertStatus(422);   // bad phone, nothing sold
        $this->assertSame(5, DB::table('pos_bills')->count());
    }

    public function test_capture_needs_the_crm_module_and_the_permission_but_never_blocks_a_sale(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $cashier = $this->staff($tenant, [$branch], 'cashier');
        $product = $this->product($branch, $owner);

        $this->as($owner)->post($this->pos($branch).'/manage/permissions', ['allow' => ['cashier' => ['pos.settle']]])->assertRedirect();
        $this->as($cashier)->postJson($this->pos($branch).'/requests', $this->sale($product, ['customer_phone' => '01712345678']))->assertOk();
        $this->assertSame(0, DB::table('customers')->count());                           // permission off: ignored

        $this->as($owner)->post($this->pos($branch).'/manage/permissions', ['allow' => ['cashier' => ['pos.settle', 'crm.capture']]])->assertRedirect();
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('crm'))->update(['is_enabled' => false]);
        $this->as($cashier)->postJson($this->pos($branch).'/requests', $this->sale($product, ['customer_phone' => '01712345678']))->assertOk();
        $this->assertSame(0, DB::table('customers')->count());                           // module off: ignored
        $bill = DB::table('pos_bills')->orderByDesc('id')->value('id');
        $this->post($this->pos($branch).'/bills/'.$bill.'/customer', ['customer_phone' => '01712345678'])->assertForbidden();
        $this->get($this->pos($branch).'/bills/'.$bill)->assertDontSee('Customer (optional)');
    }

    public function test_a_customer_can_be_added_to_a_bill_afterwards_once(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, $owner);
        $this->postJson($this->pos($branch).'/requests', $this->sale($product))->assertOk();
        $bill = DB::table('pos_bills')->value('id');
        $url = $this->pos($branch).'/bills/'.$bill.'/customer';

        $this->get($this->pos($branch).'/bills/'.$bill)->assertSee('Customer (optional)');
        $this->post($url, [])->assertSessionHasErrors('customer_name');
        $this->post($url, ['customer_name' => 'Karim', 'marketing_consent' => 1])->assertRedirect();
        $this->assertSame('Karim', DB::table('customers')->value('name'));
        $this->assertTrue((bool) DB::table('customers')->value('marketing_consent'));
        $this->post($url, ['customer_name' => 'Someone else'])->assertStatus(409);
        $this->get($this->pos($branch).'/bills/'.$bill)->assertSee('Karim')->assertDontSee('Save customer');
    }

    public function test_waiters_note_a_customer_on_their_table_and_the_bill_carries_it(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $waiter = $this->staff($tenant, [$branch], 'waiter');
        $other = $this->staff($tenant, [$branch], 'waiter', '2');
        $product = $this->product($branch, $owner);
        $this->settings($owner, $branch, ['mode' => 'pay_later']);
        $tables = '/staff/branches/'.$branch->id.'/tables';
        $this->as($owner)->post($tables, ['code' => 'T1', 'type' => 'four_seater', 'capacity' => 4])->assertRedirect();
        $this->post($tables.'/'.DB::table('dining_tables')->value('id').'/visit', [])->assertRedirect();
        $visit = DB::table('table_visits')->value('id');
        $this->post($tables.'/visits/'.$visit.'/waiter', ['waiter_id' => $waiter->id])->assertRedirect();

        $this->as($other)->post($tables.'/visits/'.$visit.'/customer', ['customer_name' => 'X'])->assertForbidden();
        $this->as($waiter)->get($tables)->assertOk()->assertSee('Add customer (optional)');
        $this->post($tables.'/visits/'.$visit.'/customer', ['customer_name' => 'Nusrat', 'customer_phone' => '01812345678'])->assertRedirect();
        $this->assertSame('Nusrat', DB::table('customers')->value('name'));
        $this->postJson($this->pos($branch).'/requests', ['action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_later', 'table_visit_id' => $visit,
            'expected_total' => '12.50', 'lines' => [['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => 1250]]])->assertOk();
        $this->assertSame((int) DB::table('customers')->value('id'), (int) DB::table('pos_bills')->value('customer_id'));
    }

    public function test_guest_details_are_optional_separate_from_consent_and_cleared_when_staff_decide(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, $owner);
        $tables = '/staff/branches/'.$branch->id.'/tables';
        $this->as($owner)->post($tables, ['code' => 'T1', 'type' => 'four_seater', 'capacity' => 4])->assertRedirect();
        $token = DB::table('dining_tables')->value('public_token');
        $this->post($tables.'/guest-ordering', ['enabled' => 1])->assertRedirect();
        $this->settings($owner, $branch, ['mode' => 'pay_later']);
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        $item = [$product => ['quantity' => 1]];
        $this->post('/t/'.$token.'/review', ['items' => $item])->assertOk()->assertSee('About you')->assertSee('I agree to receive offers and news.');
        $this->post('/t/'.$token.'/requests', ['key' => (string) Str::uuid(), 'items' => $item])->assertRedirect();                       // no details: fine
        $this->post('/t/'.$token.'/requests', ['key' => (string) Str::uuid(), 'items' => $item, 'customer_name' => 'Tania', 'customer_phone' => '01912345678', 'marketing_consent' => 1])->assertRedirect();
        $this->post('/t/'.$token.'/requests', ['key' => (string) Str::uuid(), 'items' => $item, 'customer_name' => 'Rafi', 'customer_phone' => '01512345678'])->assertRedirect();
        $this->post('/t/'.$token.'/requests', ['key' => (string) Str::uuid(), 'items' => $item, 'customer_phone' => 'nonsense'])->assertSessionHasErrors();
        $this->assertSame(0, DB::table('customers')->count());                           // a request is not a customer yet
        [$plain, $tania, $rafi] = DB::table('guest_requests')->orderBy('id')->pluck('id')->all();

        $this->as($owner)->get($tables.'/requests')->assertSee('Tania')->assertSee('+8801912345678');
        $this->post($tables.'/requests/'.$tania.'/verify')->assertRedirect();
        $this->post($tables.'/requests/'.$tania.'/accept')->assertRedirect();
        $customer = DB::table('customers')->sole();
        $this->assertSame('Tania', $customer->name);
        $this->assertTrue((bool) $customer->marketing_consent);
        $this->assertSame('guest', DB::table('customer_consents')->value('source'));
        $this->assertSame($customer->id, (int) DB::table('pos_bills')->value('customer_id'));
        $this->assertNull(DB::table('guest_requests')->where('id', $tania)->value('customer_phone'));   // moved, not duplicated

        $this->post($tables.'/requests/'.$rafi.'/reject', ['reason' => 'No'])->assertRedirect();
        $this->assertNull(DB::table('guest_requests')->where('id', $rafi)->value('customer_name'));    // rejected: personal details dropped
        $this->assertNull(DB::table('guest_requests')->where('id', $rafi)->value('customer_phone'));
        $this->assertSame(1, DB::table('customers')->count());

        // with the module off the guest page does not ask and nothing is stored
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('crm'))->update(['is_enabled' => false]);
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->get('/t/'.$token)->assertDontSee('About you');
        $this->post('/t/'.$token.'/requests', ['key' => (string) Str::uuid(), 'items' => $item, 'customer_name' => 'Hidden', 'customer_phone' => '01612345678'])->assertRedirect();
        $this->assertNull(DB::table('guest_requests')->orderByDesc('id')->value('customer_phone'));
    }

    public function test_crm_shows_visits_spending_and_last_visit_only_for_the_staffs_own_branches(): void
    {
        [$tenant, $a, $owner] = $this->fixture();
        $b = $tenant->branches()->create(['name' => 'Second']);
        $this->grant($tenant, $b);
        $owner->branches()->attach($b, ['restaurant_id' => $tenant->id]);
        $managerA = $this->staff($tenant, [$a], 'manager');
        $managerB = $this->staff($tenant, [$b], 'manager');
        [$other, $otherBranch, $otherOwner] = $this->fixture('Other');
        $product = $this->product($a, $owner);
        $this->as($otherOwner)->postJson($this->pos($otherBranch).'/requests', $this->sale($this->product($otherBranch, $otherOwner), ['customer_name' => 'Foreign', 'customer_phone' => '01411111111']))->assertOk();

        $this->as($owner);
        DB::table('branch_products')->updateOrInsert(['restaurant_id' => $tenant->id, 'branch_id' => $b->id, 'product_id' => $product], ['available' => true]);
        $this->postJson($this->pos($a).'/requests', $this->sale($product, ['customer_name' => 'Rina', 'customer_phone' => '01712345678']))->assertOk();
        $this->postJson($this->pos($a).'/requests', $this->sale($product, ['customer_phone' => '01712345678']))->assertOk();
        $this->postJson($this->pos($b).'/requests', $this->sale($product, ['customer_phone' => '01712345678']))->assertOk();
        $this->postJson($this->pos($b).'/requests', $this->sale($product, ['customer_name' => 'Only B', 'customer_phone' => '01812345678']))->assertOk();
        $refunded = DB::table('pos_bills')->orderByDesc('id')->value('id');
        $this->postJson($this->pos($b).'/requests', ['action' => 'refund', 'key' => (string) Str::uuid(), 'bill_id' => $refunded, 'reason' => 'x', 'confirmed' => true, 'method' => 'cash'])->assertOk();

        $page = $this->get($this->crm($a))->assertOk();
        $page->assertSee('Rina')->assertSee('Only B')->assertDontSee('Foreign');           // owner sees the whole restaurant
        $rina = DB::table('customers')->where('name', 'Rina')->value('id');
        $this->get($this->crm($a).'/'.$rina)->assertOk()->assertSee('37.50')->assertSee('Main')->assertSee('Second');   // 3 paid visits across branches
        $this->get($this->crm($a).'?q=0171')->assertSee('Rina')->assertDontSee('Only B');
        $this->get($this->crm($a).'?q=%25')->assertSee('No customers found');              // a wildcard is plain text

        $this->as($managerA)->get($this->crm($a))->assertOk()->assertSee('Rina')->assertDontSee('Only B');
        $this->get($this->crm($a).'/'.$rina)->assertOk()->assertSee('25.00')->assertDontSee('Second');                   // only branch A visits and spending
        $onlyB = DB::table('customers')->where('name', 'Only B')->value('id');
        $this->get($this->crm($a).'/'.$onlyB)->assertNotFound();
        $this->as($managerB)->get($this->crm($b))->assertOk()->assertSee('Only B')->assertSee('Rina');
        $this->get($this->crm($b).'/'.$onlyB)->assertOk()->assertSee('Refunded')->assertSee('0.00');
        $foreign = DB::table('customers')->where('name', 'Foreign')->value('id');
        $this->get($this->crm($b).'/'.$foreign)->assertNotFound();
        $this->assertStringContainsString('no-store', $this->get($this->crm($b))->headers->get('Cache-Control'));
    }

    public function test_crm_access_follows_role_permission_module_and_sandbox(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $cashier = $this->staff($tenant, [$branch], 'cashier');
        $waiter = $this->staff($tenant, [$branch], 'waiter');
        $chef = $this->staff($tenant, [$branch], 'chef');
        $product = $this->product($branch, $owner);
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->sale($product, ['customer_name' => 'Rina', 'customer_phone' => '01712345678']))->assertOk();

        foreach ([$cashier, $waiter, $chef] as $staff) {
            $this->as($staff)->get($this->crm($branch))->assertForbidden();
        }
        $this->as($owner)->post($this->pos($branch).'/manage/permissions', ['allow' => ['cashier' => ['pos.settle', 'crm.view']]])->assertRedirect();
        $this->as($cashier)->get($this->crm($branch))->assertOk()->assertSee('Rina');
        $id = DB::table('customers')->value('id');
        $this->post($this->crm($branch).'/'.$id, ['customer_name' => 'Hacked'])->assertForbidden();
        $this->get($this->crm($branch).'/export.xlsx')->assertForbidden();

        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('crm'))->update(['is_enabled' => false]);
        $this->as($owner)->get($this->crm($branch))->assertForbidden();
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('crm'))->update(['is_enabled' => true]);

        // visits made while the account was a sandbox stay out of production figures
        DB::table('pos_bills')->update(['simulated' => true]);
        $this->as($owner)->get($this->crm($branch))->assertOk()->assertSee('Rina')->assertSee('<td>0</td>', false);
    }

    public function test_corrections_consent_changes_and_anonymising_are_audited_and_owner_controlled(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $manager = $this->staff($tenant, [$branch], 'manager');
        $product = $this->product($branch, $owner);
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->sale($product, ['customer_name' => 'Rina', 'customer_phone' => '01712345678', 'marketing_consent' => true]))->assertOk();
        $this->postJson($this->pos($branch).'/requests', $this->sale($product, ['customer_name' => 'Karim', 'customer_phone' => '01812345678']))->assertOk();
        [$rina, $karim] = DB::table('customers')->orderBy('id')->pluck('id')->all();
        $url = $this->crm($branch).'/'.$rina;

        $this->as($manager)->post($url, ['customer_name' => 'Rina A.', 'customer_phone' => '01812345678'])->assertSessionHasErrors('customer_phone');   // belongs to Karim
        $this->post($url, ['customer_name' => '', 'customer_phone' => ''])->assertSessionHasErrors('customer_name');
        $this->post($url, ['customer_name' => 'Rina A.', 'customer_phone' => '01712345679'])->assertRedirect();       // consent box left off = withdrawn
        $row = DB::table('customers')->where('id', $rina)->first();
        $this->assertSame('Rina A.', $row->name);
        $this->assertFalse((bool) $row->marketing_consent);
        $this->assertSame([1, 0], DB::table('customer_consents')->where('customer_id', $rina)->orderBy('id')->pluck('consent')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('staff', DB::table('customer_consents')->where('customer_id', $rina)->orderByDesc('id')->value('source'));
        $this->get($url)->assertSee('Withdrawn')->assertSee('Agreed');

        $this->post($url.'/anonymize', ['confirm' => 1])->assertForbidden();
        $this->as($owner)->post($url.'/anonymize', [])->assertSessionHasErrors('confirm');
        $this->post($url.'/anonymize', ['confirm' => 1])->assertRedirect();
        $row = DB::table('customers')->where('id', $rina)->first();
        $this->assertNull($row->name);
        $this->assertNull($row->phone);
        $this->assertNotNull($row->anonymized_at);
        $this->assertSame(1, DB::table('pos_bills')->where('customer_id', $rina)->count());      // the sale itself stays
        $this->get($this->crm($branch))->assertSee('Anonymised')->assertDontSee('Rina');
        $this->post($url, ['customer_name' => 'again'])->assertStatus(409);
        $this->postJson($this->pos($branch).'/requests', $this->sale($product, ['customer_name' => 'New Rina', 'customer_phone' => '01712345679']))->assertOk();   // the phone is free again
        $this->assertNotSame($rina, (int) DB::table('pos_bills')->orderByDesc('id')->value('customer_id'));
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'customer.anonymised']);
    }

    public function test_customer_export_is_permissioned_audited_and_can_be_limited_to_consenting_customers(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $manager = $this->staff($tenant, [$branch], 'manager');
        $product = $this->product($branch, $owner);
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->sale($product, ['customer_name' => 'Yes Person', 'customer_phone' => '01712345678', 'marketing_consent' => true]))->assertOk();
        $this->postJson($this->pos($branch).'/requests', $this->sale($product, ['customer_name' => 'No Person', 'customer_phone' => '01812345678']))->assertOk();

        $this->as($manager)->get($this->crm($branch).'/export.xlsx')->assertForbidden();   // sensitive: owner only until granted
        $this->as($owner)->post($this->pos($branch).'/manage/permissions', ['allow' => ['manager' => ['crm.view', 'crm.export']]])->assertRedirect();
        $this->as($manager)->get($this->crm($branch))->assertSee('Download this list');

        $read = function ($response): string {
            $zip = new \ZipArchive;
            $zip->open($response->baseResponse->getFile()->getPathname());
            $text = $zip->getFromName('xl/sharedStrings.xml').$zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();

            return $text;
        };
        $all = $read($this->get($this->crm($branch).'/export.xlsx')->assertOk());
        $this->assertStringContainsString('Yes Person', $all);
        $this->assertStringContainsString('No Person', $all);
        $consenting = $read($this->get($this->crm($branch).'/export.xlsx?consent=1')->assertOk());
        $this->assertStringContainsString('Yes Person', $consenting);
        $this->assertStringNotContainsString('No Person', $consenting);
        $this->assertStringNotContainsString('+8801812345678', $consenting);
        $this->assertSame(2, DB::table('pos_audit_events')->where('event', 'customers.exported')->count());
    }

    // ---------------------------------------------------------------- helpers

    private function settings(Staff $owner, Branch $branch, array $extra): void
    {
        $current = DB::table('branches')->where('id', $branch->id)->first();
        $this->as($owner)->post($this->pos($branch).'/manage/settings', $extra + ['mode' => $current->pos_billing_mode, 'cutoff' => $current->business_day_cutoff, 'methods' => ['cash']])->assertRedirect();
    }

    private function sale(int $product, array $extra = []): array
    {
        return $extra + [
            'action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_first', 'collection_token' => 'T'.Str::random(8), 'expected_total' => '12.50', 'confirmed' => true, 'method' => 'cash', 'paid_amount' => '12.50',
            'lines' => [['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => 1250]],
        ];
    }

    private function as(Staff $staff): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($staff, 'staff');
    }

    private function module(string $code): int
    {
        return DB::table('erp_modules')->where('code', $code)->value('id');
    }

    private function grant(Restaurant $tenant, Branch $branch): void
    {
        foreach (['pos', 'tables', 'crm'] as $code) {
            DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }
    }

    private function fixture(string $name = 'Bistro'): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        foreach (['pos', 'tables', 'crm'] as $code) {
            DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }
        $this->grant($tenant, $branch);

        return [$tenant, $branch, $this->staff($tenant, [$branch], 'owner')];
    }

    private static ?string $hash = null;

    private function staff(Restaurant $tenant, array $branches, string $role, string $suffix = ''): Staff
    {
        $label = $role.$suffix.($branches[0]->name === 'Second' ? 'b' : '');
        $staff = $tenant->staff()->make(['name' => ucfirst($label), 'email' => $label.'@'.strtolower($tenant->name).'.test', 'password' => self::$hash ??= Hash::make('unused-secret')]);
        $staff->forceFill(['role' => $role])->save();
        foreach ($branches as $branch) {
            $staff->branches()->attach($branch, ['restaurant_id' => $tenant->id]);
        }

        return $staff->refresh();
    }

    private function pos(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/pos';
    }

    private function crm(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/customers';
    }

    private function product(Branch $branch, Staff $owner): int
    {
        $this->as($owner);
        $this->post($this->pos($branch).'/manage/categories', ['name' => 'Coffee', 'active' => true])->assertRedirect();
        $category = DB::table('menu_categories')->where('restaurant_id', $branch->restaurant_id)->value('id');
        $this->post($this->pos($branch).'/manage/products', ['category_id' => $category, 'name' => 'Flat white', 'price' => '12.50', 'active' => true])->assertRedirect();

        return DB::table('menu_products')->where('restaurant_id', $branch->restaurant_id)->value('id');
    }
}
