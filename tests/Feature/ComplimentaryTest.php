<?php

namespace Tests\Feature;

use App\Domain\Reports\Sales;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Complimentary (free) units: priced at zero, kept for the kitchen, reason private to the owner. */
class ComplimentaryTest extends TestCase
{
    use RefreshDatabase;

    private function vat(Branch $branch, int $product, string $mode): void
    {
        $root = $this->root($branch);
        $this->post($root.'/manage/taxes', ['name' => 'VAT 5', 'kind' => 'vat', 'rate' => '5', 'is_active' => 1])->assertRedirect();
        $rate = (int) DB::table('tax_rates')->value('id');
        $this->post($root.'/manage/products', ['id' => $product, 'name' => 'Coffee', 'category_id' => DB::table('menu_categories')->value('id'), 'price' => '105.00', 'active' => 1, 'taxes' => [$rate => $mode]])->assertRedirect();
    }

    private function send(Branch $branch, int $product, int $qty, int $comp, string $total, array $extra = [], string $reason = 'Regular guest'): TestResponse
    {
        $order = array_replace($this->order([[$product, $qty]], $total), $extra);
        if ($comp > 0) {
            $order['lines'][0]['comp'] = $comp;
            $order['lines'][0]['comp_reason'] = $reason;
        }
        if ($total === '0.00') {
            unset($order['method'], $order['paid_amount']);
        }

        return $this->postJson($this->root($branch).'/requests', $order);
    }

    public function test_three_coffees_one_free_with_included_vat(): void
    {
        [, $branch, $owner] = $this->fixture();
        $this->as($owner);
        $product = $this->product($branch, 'Coffee', '105.00');
        $this->vat($branch, $product, 'incl');
        $quote = $this->postJson($this->root($branch).'/quote', ['lines' => [['product_id' => $product, 'quantity' => 3, 'comp' => 1]]])->assertOk();
        $quote->assertJsonPath('subtotal_minor', 21_000)->assertJsonPath('vat_incl_minor', 1000)->assertJsonPath('total_minor', 21_000);
        $this->send($branch, $product, 3, 1, '210.00')->assertOk();
        $line = DB::table('pos_order_lines')->first();
        $this->assertSame([3, 1], [(int) $line->quantity, (int) $line->comp_quantity]);
        $this->assertSame(21_000, (int) DB::table('pos_orders')->value('total_minor'));
        $this->assertSame(21_000, (int) DB::table('pos_payments')->sum('amount_minor'));
        $this->assertSame(1000, (int) DB::table('pos_orders')->value('vat_incl_minor'));
        $this->assertSame('Regular guest', DB::table('pos_line_complimentary')->value('reason'));
        $this->assertSame(3, (int) DB::table('pos_order_lines')->sum('quantity'));      // kitchen and stock still see all three
    }

    public function test_exclusive_vat_and_discounts_apply_to_paid_units_only(): void
    {
        [, $branch, $owner] = $this->fixture();
        $this->as($owner);
        $product = $this->product($branch, 'Coffee', '105.00');
        $this->vat($branch, $product, 'excl');
        $root = $this->root($branch);
        $lines = [['product_id' => $product, 'quantity' => 3, 'comp' => 1]];
        $this->postJson($root.'/quote', ['lines' => $lines])->assertJsonPath('total_minor', 22_050)->assertJsonPath('vat_minor', 1050);
        $this->postJson($root.'/quote', ['lines' => $lines, 'discount_percent' => '10'])->assertJsonPath('discount_minor', 2100)->assertJsonPath('total_minor', 19_950);
        $this->postJson($root.'/quote', ['lines' => $lines, 'discount' => '21.00'])->assertJsonPath('discount_minor', 2100);
        $this->postJson($root.'/quote', ['lines' => $lines, 'discount' => '211.00'])->assertUnprocessable();   // more than the paid units
    }

    public function test_everything_free_needs_confirmation_and_records_no_payment(): void
    {
        [, $branch, $owner] = $this->fixture();
        $this->as($owner);
        $product = $this->product($branch, 'Coffee', '105.00');
        $this->vat($branch, $product, 'incl');
        $this->send($branch, $product, 3, 3, '0.00', ['confirmed' => false])->assertUnprocessable();
        $this->assertSame(0, DB::table('pos_orders')->count());
        $this->send($branch, $product, 3, 3, '0.00', ['payments' => [['method' => 'cash', 'amount' => '10.00']]])->assertUnprocessable();
        $this->send($branch, $product, 3, 3, '0.00')->assertOk();
        $this->assertSame(0, DB::table('pos_payments')->count());
        $this->assertSame('settled', DB::table('pos_bills')->value('status'));
        $this->assertSame([0, 0, 0], [(int) DB::table('pos_orders')->value('total_minor'), (int) DB::table('pos_orders')->value('vat_incl_minor'), (int) DB::table('pos_bills')->value('settled_total_minor')]);
        $this->assertSame('queued', DB::table('pos_orders')->value('preparation_status'));
    }

    public function test_invalid_quantities_and_blank_reasons_are_refused(): void
    {
        [, $branch, $owner] = $this->fixture();
        $this->as($owner);
        $product = $this->product($branch, 'Coffee', '105.00');
        $this->send($branch, $product, 3, 4, '210.00')->assertStatus(422);
        $order = $this->order([[$product, 3]], '315.00');
        $order['lines'][0]['comp'] = -1;
        $this->postJson($this->root($branch).'/requests', $order)->assertStatus(422);
        $order = $this->order([[$product, 3]], '210.00');
        $order['lines'][0]['comp'] = 1.5;
        $this->postJson($this->root($branch).'/requests', $order)->assertStatus(422);
        $this->send($branch, $product, 3, 1, '210.00', [], '   ')->assertStatus(422);
        $this->send($branch, $product, 3, 1, '210.00', [], str_repeat('x', 301))->assertStatus(422);
        $this->assertSame(0, DB::table('pos_orders')->count());
        $this->assertSame(0, DB::table('pos_line_complimentary')->count());
    }

    public function test_retry_does_not_duplicate_and_reason_stays_out_of_audit_receipt_and_reports(): void
    {
        [, $branch, $owner] = $this->fixture();
        $this->as($owner);
        $product = $this->product($branch, 'Coffee', '105.00');
        $order = $this->order([[$product, 3]], '210.00');
        $order['lines'][0]['comp'] = 1;
        $order['lines'][0]['comp_reason'] = 'SECRETREASON';
        $root = $this->root($branch);
        $this->postJson($root.'/requests', $order)->assertOk();
        $this->postJson($root.'/requests', $order)->assertOk();
        $this->assertSame(1, DB::table('pos_orders')->count());
        $this->assertSame(1, DB::table('pos_line_complimentary')->count());
        DB::table('branches')->where('id', $branch->id)->update(['receipt_mode' => 'printed']);
        $receipts = (int) DB::table('erp_modules')->where('code', 'receipts')->value('id');
        DB::table('restaurant_entitlements')->insert(['restaurant_id' => $branch->restaurant_id, 'erp_module_id' => $receipts, 'is_enabled' => true]);
        DB::table('branch_entitlements')->insert(['restaurant_id' => $branch->restaurant_id, 'branch_id' => $branch->id, 'erp_module_id' => $receipts, 'is_enabled' => true]);
        $bill = (int) DB::table('pos_bills')->value('id');
        $receipt = $this->get($root.'/bills/'.$bill.'/receipt')->assertOk();
        $receipt->assertSee('(complimentary)')->assertDontSee('SECRETREASON');
        $this->get($root.'/bills/'.$bill)->assertOk()->assertDontSee('SECRETREASON');
        $this->get($root.'/history')->assertOk()->assertDontSee('SECRETREASON')->assertSee('1 complimentary');
        $this->assertStringNotContainsString('SECRETREASON', DB::table('pos_audit_events')->pluck('details')->implode(' '));
        $this->get('/staff/branches/'.$branch->id.'/reports/dashboard?range=today')->assertDontSee('SECRETREASON');
    }

    public function test_only_the_owner_reads_reasons_and_staff_need_the_permission(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $this->as($owner);
        $product = $this->product($branch, 'Coffee', '105.00');
        $this->send($branch, $product, 2, 1, '105.00')->assertOk();
        $this->get($this->root($branch).'/complimentary')->assertOk()->assertSee('Regular guest');

        $manager = $this->staff($tenant, $branch, 'manager');
        $this->as($manager);
        $this->get($this->root($branch).'/complimentary')->assertForbidden();
        $this->send($branch, $product, 2, 1, '105.00')->assertOk();                                  // staff may give it

        DB::table('role_permissions')->insert(['restaurant_id' => $tenant->id, 'role' => 'manager', 'permission' => 'pos.complimentary', 'allowed' => false]);
        $this->send($branch, $product, 2, 1, '105.00')->assertForbidden();                           // and the owner can take it away
    }

    public function test_other_restaurants_cannot_see_reasons(): void
    {
        [, $branch, $owner] = $this->fixture();
        $this->as($owner);
        $product = $this->product($branch, 'Coffee', '105.00');
        $this->send($branch, $product, 2, 1, '105.00')->assertOk();
        [, $otherBranch, $otherOwner] = $this->fixture('Rival');
        $this->as($otherOwner);
        $this->get($this->root($branch).'/complimentary')->assertNotFound();
        $this->get($this->root($otherBranch).'/complimentary')->assertOk()->assertDontSee('Regular guest');
    }

    public function test_refund_covers_paid_units_only_and_reports_split_quantity(): void
    {
        [, $branch, $owner] = $this->fixture();
        $this->as($owner);
        $product = $this->product($branch, 'Coffee', '105.00');
        $root = $this->root($branch);
        $this->send($branch, $product, 3, 1, '210.00')->assertOk();
        $bill = (int) DB::table('pos_bills')->value('id');
        $lineId = (int) DB::table('pos_order_lines')->value('id');
        $refund = fn (array $extra) => $this->postJson($root.'/requests', ['action' => 'refund', 'key' => (string) Str::uuid(), 'bill_id' => $bill, 'reason' => 'Mistake', 'confirmed' => true] + $extra);
        $refund(['lines' => [['line_id' => $lineId, 'quantity' => 3]], 'method' => 'cash'])->assertUnprocessable();   // only two units were paid for
        $refund([])->assertOk();
        $this->assertSame(21_000, (int) DB::table('pos_payments')->where('kind', 'refund')->sum('amount_minor'));
        $this->assertSame('refunded', DB::table('pos_bills')->value('status'));

        $summary = (new Sales($branch->restaurant_id, true, [['id' => $branch->id, 'name' => 'Main', 'cutoff' => '00:00']]))->summary(now('Asia/Dhaka')->subDay()->toDateString(), now('Asia/Dhaka')->addDay()->toDateString());
        $this->assertSame([3, 1], [$summary['top'][0]['quantity'], $summary['top'][0]['comp']]);
        $this->assertSame(21_000, $summary['top'][0]['amount']);
    }

    public function test_new_sale_uses_token_wording_and_order_type_buttons(): void
    {
        [, $branch, $owner] = $this->fixture();
        $this->as($owner);
        $this->product($branch, 'Coffee', '105.00');
        $page = $this->get($this->root($branch))->assertOk();
        $page->assertSee('Token')->assertSee('type-chip', false)->assertSee('name="order_type"', false)->assertDontSee('Wooden')->assertDontSee('wooden');
        $page->assertSee('id="setup-close"', false)->assertSee('id="setup-dialog"', false)->assertSee('id="setup-open"', false)->assertSee('id="op-split"', false);
        $this->assertMatchesRegularExpression('/id="pay-modal".*name="collection_token"/s', $page->getContent());
        $this->assertDoesNotMatchRegularExpression('/id="setup-dialog".*name="collection_token".*<\/dialog>/sU', $page->getContent());
        $page->assertSee('side-min', false);
        $this->get($this->root($branch).'/history')->assertOk()->assertDontSee('Wooden')->assertDontSee('wooden');
    }

    private function enableMethods(Branch $branch, array $methods): void
    {
        DB::table('branches')->where('id', $branch->id)->update(['pos_payment_methods' => json_encode($methods)]);
    }

    private function as(Staff $staff): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($staff, 'staff');
    }

    private function root(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/pos';
    }

    private function product(Branch $branch, string $name, string $price): int
    {
        $root = $this->root($branch);
        if (! DB::table('menu_categories')->where('restaurant_id', $branch->restaurant_id)->exists()) {
            $this->post($root.'/manage/categories', ['name' => 'Menu', 'active' => true])->assertRedirect();
        }
        $this->post($root.'/manage/products', ['category_id' => DB::table('menu_categories')->where('restaurant_id', $branch->restaurant_id)->value('id'), 'name' => $name, 'price' => $price, 'active' => true])->assertRedirect();

        return (int) DB::table('menu_products')->where('restaurant_id', $branch->restaurant_id)->where('name', $name)->value('id');
    }

    /** @param array<int, array{0:int,1:int}> $items product and quantity */
    private function order(array $items, string $total): array
    {
        $lines = [];
        foreach ($items as [$product, $quantity]) {
            $lines[] = ['product_id' => $product, 'quantity' => $quantity, 'unit_price_minor' => (int) DB::table('menu_products')->where('id', $product)->value('price_minor')];
        }

        return ['action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_first', 'collection_token' => 'T'.Str::random(8), 'expected_total' => $total, 'lines' => $lines, 'confirmed' => true, 'method' => 'cash', 'paid_amount' => $total];
    }

    private function fixture(string $name = 'Bistro'): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => DB::table('erp_modules')->where('code', 'pos')->value('id'), 'is_enabled' => true]);
        DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => DB::table('erp_modules')->where('code', 'pos')->value('id'), 'is_enabled' => true]);

        return [$tenant, $branch, $this->staff($tenant, $branch, 'owner')];
    }

    private function staff(Restaurant $tenant, Branch $branch, string $role): Staff
    {
        $staff = $tenant->staff()->make(['name' => ucfirst($role), 'email' => $role.'@'.strtolower($tenant->name).'.test', 'password' => 'unused']);
        $staff->forceFill(['role' => $role])->save();
        $staff->branches()->attach($branch, ['restaurant_id' => $tenant->id]);

        return $staff->refresh();
    }
}
