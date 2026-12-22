<?php

namespace Tests\Feature;

use App\Domain\Pos\Tax;
use App\Domain\Receipts\Receipt;
use App\Domain\Reports\Period;
use App\Domain\Reports\Sales;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Named tax rates picked per item, split payments, and refunds by dish and quantity. */
class TaxSplitRefundTest extends TestCase
{
    use RefreshDatabase;

    public function test_tax_calculation_follows_the_owner_rules_exactly(): void
    {
        $lines = [['product_id' => 1, 'quantity' => 1, 'unit_price_minor' => 10_000]];
        $exclusive = ['service' => ['bp' => 1000, 'incl' => false], 'sd' => ['bp' => 500, 'incl' => false], 'vat' => ['bp' => 1500, 'incl' => false]];
        $out = Tax::calculate($lines, [1 => $exclusive]);
        $this->assertSame([1000, 500, 1725], [$out['service'], $out['sd'], $out['vat']]);        // VAT on 100.00 + 10.00 + 5.00 = 115.00 x 15% = 17.25
        $this->assertSame(0, $out['vat_incl']);

        // a 15% VAT already inside a 115.00 price: net 100.00, VAT 15.00
        $inclusive = Tax::calculate([['product_id' => 1, 'quantity' => 1, 'unit_price_minor' => 11_500]], [1 => ['vat' => ['bp' => 1500, 'incl' => true]]]);
        $this->assertSame([0, 1500], [$inclusive['vat'], $inclusive['vat_incl']]);

        // rounded once on the whole order, half up: three items of 0.10 at 5% is 0.015 -> 0.02, not 3 x 0.01
        $rounded = Tax::calculate([['product_id' => 1, 'quantity' => 3, 'unit_price_minor' => 10]], [1 => ['vat' => ['bp' => 500, 'incl' => false]]]);
        $this->assertSame(2, $rounded['vat']);
        $this->assertSame(2, $rounded['lines'][0]['excl']);
        $this->assertSame([4, 3, 3], Tax::split(10, [1, 1, 1]));
    }

    public function test_menu_taxes_work_end_to_end_with_discount_after_tax(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $this->as($owner);
        $a = $this->product($branch, 'Burger', '100.00');
        $b = $this->product($branch, 'Tea', '30.00');
        $root = $this->root($branch);
        $this->post($root.'/manage/taxes', ['name' => 'Service 10', 'kind' => 'service', 'rate' => '10', 'is_active' => 1])->assertRedirect();
        $this->post($root.'/manage/taxes', ['name' => 'VAT 15', 'kind' => 'vat', 'rate' => '15', 'is_active' => 1])->assertRedirect();
        $this->post($root.'/manage/taxes', ['name' => 'vat 15', 'kind' => 'vat', 'rate' => '15', 'is_active' => 1])->assertSessionHasErrors('name');
        $this->post($root.'/manage/taxes', ['name' => 'Huge', 'kind' => 'vat', 'rate' => '60', 'is_active' => 1])->assertSessionHasErrors('rate');
        $service = (int) DB::table('tax_rates')->where('name', 'Service 10')->value('id');
        $vat = (int) DB::table('tax_rates')->where('name', 'VAT 15')->value('id');
        $category = DB::table('menu_categories')->value('id');
        $edit = fn (int $id, string $name, string $price, array $taxes) => $this->post($root.'/manage/products', ['id' => $id, 'name' => $name, 'category_id' => $category, 'price' => $price, 'active' => 1, 'taxes' => $taxes])->assertRedirect();
        $edit($a, 'Burger', '100.00', [$service => 'excl', $vat => 'excl']);
        $edit($b, 'Tea', '30.00', [$vat => 'incl']);
        $this->post($root.'/manage/products', ['id' => $a, 'name' => 'Burger', 'category_id' => $category, 'price' => '100.00', 'active' => 1, 'taxes' => [$vat => 'excl', $service => 'excl']])->assertRedirect();

        // quote: burger 100 + service 10 + VAT 16.50; tea 30 already holds VAT 3.91 (30 - 30/1.15)
        $quote = $this->postJson($root.'/quote', ['lines' => [['product_id' => $a, 'quantity' => 1], ['product_id' => $b, 'quantity' => 1]], 'discount' => '20.00'])->assertOk();
        $quote->assertJsonPath('subtotal_minor', 13_000)->assertJsonPath('service_minor', 1000)->assertJsonPath('vat_minor', 1100 + 550)->assertJsonPath('vat_incl_minor', 391);
        $total = 13_000 + 1000 + 1650 - 2000;                                                       // tax is worked out before the discount
        $quote->assertJsonPath('total_minor', $total);
        $this->postJson($root.'/quote', ['lines' => [['product_id' => $a, 'quantity' => 1]], 'vat' => '5.00'])->assertUnprocessable();

        $order = $this->order([[$a, 1], [$b, 1]], '136.50') + ['discount' => '20.00'];
        $order['payments'] = [['method' => 'cash', 'amount' => '136.50']];
        $bill = $this->postJson($root.'/requests', $order)->assertOk()->json('bill_url');
        $this->get($bill)->assertOk()->assertSee('already in the prices')->assertSee('136.50');
        // settled sales count the whole bill: VAT and service charge are inside the total (item 100 + VAT 5 = 105 style)
        $settled = (new Sales($branch->restaurant_id, true, [['id' => $branch->id, 'cutoff' => '00:00']]))->summary(Period::today('00:00'), Period::today('00:00'));
        $this->assertSame(13_650, $settled['gross']);
        $this->assertSame([1650 + 391, 1000], [$settled['vat'], $settled['service']]);
        $row = DB::table('pos_orders')->first();
        $this->assertSame([13_000, 2000, 1000, 1650, 391, 13_650], [(int) $row->subtotal_minor, (int) $row->discount_minor, (int) $row->service_minor, (int) $row->vat_minor, (int) $row->vat_incl_minor, (int) $row->total_minor]);
        $lines = DB::table('pos_order_lines')->orderBy('id')->get();
        $this->assertSame(13_650, $lines->sum(fn ($l) => $l->quantity * $l->unit_price_minor - $l->discount_minor + $l->tax_excl_minor));   // line shares add up exactly
        $this->postJson($root.'/requests', $order)->assertOk();                                      // same key: no second order
        $this->assertSame(1, DB::table('pos_orders')->count());
    }

    public function test_split_payment_rules_and_change_from_cash_only(): void
    {
        [, $branch, $owner] = $this->fixture();
        $this->as($owner);
        $product = $this->product($branch, 'Pizza', '100.00');
        $root = $this->root($branch);
        $base = $this->order([[$product, 1]], '100.00');
        unset($base['method'], $base['paid_amount']);
        $this->enableMethods($branch, ['cash', 'bkash', 'card']);

        $send = fn (array $payments, ?array $extra = null) => $this->postJson($root.'/requests', array_replace($base, ['key' => (string) Str::uuid(), 'payments' => $payments] + ($extra ?? [])));
        $send([['method' => 'cash', 'amount' => '60.00'], ['method' => 'bkash', 'amount' => '30.00', 'reference' => 'T1']])->assertStatus(409);       // short by 10.00
        $send([['method' => 'cash', 'amount' => '60.00'], ['method' => 'bkash', 'amount' => '40.00']])->assertUnprocessable();                              // non-cash needs a reference
        $send([['method' => 'cash', 'amount' => '50.00'], ['method' => 'cash', 'amount' => '50.00']])->assertUnprocessable();                               // one row per method
        $send([['method' => 'cash', 'amount' => '60.00', 'tendered' => '50.00'], ['method' => 'bkash', 'amount' => '40.00', 'reference' => 'T1']])->assertUnprocessable();
        $this->assertSame(0, DB::table('pos_payments')->count());
        $bill = $send([['method' => 'cash', 'amount' => '60.00', 'tendered' => '100.00'], ['method' => 'bkash', 'amount' => '40.00', 'reference' => 'T1']])->assertOk()->json('bill_url');

        $payments = DB::table('pos_payments')->orderBy('seq')->get();
        $this->assertSame([[1, 'cash', 6000, 10_000], [2, 'bkash', 4000, null]], $payments->map(fn ($p) => [(int) $p->seq, $p->method, (int) $p->amount_minor, $p->tendered_minor === null ? null : (int) $p->tendered_minor])->all());
        $this->get($bill)->assertOk()->assertSee('change 40.00');

        // the customer receipt shows what was received and the change, for the cash part only
        $data = Receipt::build($branch->restaurant_id, $branch->id, DB::table('pos_bills')->value('id'));
        $html = view('receipts.body', ['data' => $data, 'logoUrl' => ''])->render();
        $this->assertStringContainsString('Received', $html);
        $this->assertStringContainsString('৳100.00', $html);
        $this->assertStringContainsString('Change', $html);
        $this->assertStringContainsString('৳40.00', $html);
        $this->assertStringStartsWith('%PDF', Receipt::pdf($data));
    }

    public function test_receipt_has_no_received_or_change_lines_without_cash_received(): void
    {
        [, $branch, $owner] = $this->fixture();
        $this->as($owner);
        $product = $this->product($branch, 'Pizza', '100.00');
        $root = $this->root($branch);
        $this->postJson($root.'/requests', $this->order([[$product, 1]], '100.00'))->assertOk();

        $data = Receipt::build($branch->restaurant_id, $branch->id, DB::table('pos_bills')->value('id'));
        $html = view('receipts.body', ['data' => $data, 'logoUrl' => ''])->render();
        $this->assertStringNotContainsString('Received', $html);
        $this->assertStringNotContainsString('Change', $html);
    }

    public function test_partial_refund_by_dish_returns_exact_amounts_through_paid_methods(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $manager = $this->staff($tenant, $branch, 'manager');
        $this->as($owner);
        $product = $this->product($branch, 'Pizza', '100.00');
        $drink = $this->product($branch, 'Cola', '10.00');
        $root = $this->root($branch);
        $this->enableMethods($branch, ['cash', 'bkash']);
        $order = $this->order([[$product, 2], [$drink, 3]], '230.00') + ['discount' => '23.00'];
        unset($order['method'], $order['paid_amount']);
        $order['expected_total'] = '207.00';
        $order['payments'] = [['method' => 'cash', 'amount' => '107.00'], ['method' => 'bkash', 'amount' => '100.00', 'reference' => 'B1']];
        $billUrl = $this->postJson($root.'/requests', $order)->assertOk()->json('bill_url');
        $bill = (int) DB::table('pos_bills')->value('id');
        $pizzaLine = (int) DB::table('pos_order_lines')->where('product_name', 'Pizza')->value('id');
        $colaLine = (int) DB::table('pos_order_lines')->where('product_name', 'Cola')->value('id');

        $this->as($manager);
        $refund = fn (array $extra) => $this->postJson($root.'/requests', ['action' => 'refund', 'key' => (string) Str::uuid(), 'bill_id' => $bill, 'reason' => 'Wrong dish', 'confirmed' => true] + $extra);
        $refund(['lines' => [['line_id' => $pizzaLine, 'quantity' => 3]], 'method' => 'cash'])->assertUnprocessable();         // only 2 on the bill
        $refund(['lines' => [['line_id' => $pizzaLine, 'quantity' => 1]], 'method' => 'bkash'])->assertUnprocessable();         // 90.00 needs a reference
        $refund(['lines' => [['line_id' => $pizzaLine, 'quantity' => 1]], 'method' => 'bkash', 'reference' => 'R1'])->assertOk(); // 100.00 - 10.00 discount share
        $this->assertSame(9000, (int) DB::table('pos_payments')->where('kind', 'refund')->sum('amount_minor'));
        $this->assertSame('settled', DB::table('pos_bills')->value('status'));
        $this->get($billUrl)->assertOk()->assertSee('refunded 1');

        $refund(['lines' => [['line_id' => $pizzaLine, 'quantity' => 1]], 'method' => 'bkash', 'reference' => 'R2'])->assertStatus(409);   // bkash has only 10.00 left
        $refund(['reference' => 'R3'])->assertOk();                                                                              // the rest: cash 107.00 first, then bkash 10.00
        $this->assertSame('refunded', DB::table('pos_bills')->value('status'));
        $this->assertSame(20_700, (int) DB::table('pos_payments')->where('kind', 'refund')->sum('amount_minor'));            // never more than was paid
        $this->assertSame(20_700, (int) DB::table('pos_refund_lines')->sum('amount_minor'));
        $refund(['reference' => 'R4'])->assertStatus(409);
    }

    public function test_full_refund_without_lines_splits_across_methods_and_closes_the_bill(): void
    {
        [, $branch, $owner] = $this->fixture();
        $this->as($owner);
        $product = $this->product($branch, 'Pizza', '100.00');
        $root = $this->root($branch);
        $this->enableMethods($branch, ['cash', 'bkash']);
        $order = $this->order([[$product, 1]], '100.00');
        unset($order['method'], $order['paid_amount']);
        $order['payments'] = [['method' => 'cash', 'amount' => '30.00'], ['method' => 'bkash', 'amount' => '70.00', 'reference' => 'B1']];
        $this->postJson($root.'/requests', $order)->assertOk();
        $bill = (int) DB::table('pos_bills')->value('id');
        $this->postJson($root.'/requests', ['action' => 'refund', 'key' => (string) Str::uuid(), 'bill_id' => $bill, 'reason' => 'x', 'confirmed' => true])->assertUnprocessable();   // bkash needs a reference
        $this->postJson($root.'/requests', ['action' => 'refund', 'key' => (string) Str::uuid(), 'bill_id' => $bill, 'reason' => 'x', 'confirmed' => true, 'reference' => 'R9'])->assertOk();
        $this->assertSame([['cash', 3000], ['bkash', 7000]], DB::table('pos_payments')->where('kind', 'refund')->orderBy('seq')->get()->map(fn ($p) => [$p->method, (int) $p->amount_minor])->all());
        $this->assertSame('refunded', DB::table('pos_bills')->value('status'));
        $this->postJson($root.'/requests', ['action' => 'refund', 'key' => (string) Str::uuid(), 'bill_id' => $bill, 'reason' => 'x', 'confirmed' => true, 'reference' => 'R9'])->assertStatus(409);
    }

    public function test_refund_amount_can_be_lowered_never_raised_and_started_food_needs_a_stock_choice(): void
    {
        [, $branch, $owner] = $this->fixture();
        $this->as($owner);
        $product = $this->product($branch, 'Pizza', '100.00');
        $root = $this->root($branch);
        $send = fn () => $this->postJson($root.'/requests', $this->order([[$product, 2]], '200.00'))->assertOk();
        $send();
        $bill = (int) DB::table('pos_bills')->value('id');
        $order = (int) DB::table('pos_orders')->value('id');
        $line = (int) DB::table('pos_order_lines')->value('id');
        $refund = fn (array $extra) => $this->postJson($root.'/requests', ['action' => 'refund', 'key' => (string) Str::uuid(), 'bill_id' => $bill, 'reason' => 'Complaint', 'confirmed' => true, 'method' => 'cash'] + $extra);

        $refund(['lines' => [['line_id' => $line, 'quantity' => 1]], 'amount' => '100.01'])->assertUnprocessable();    // more than the suggested 100.00
        DB::table('pos_orders')->where('id', $order)->update(['preparation_status' => 'preparing']);
        $refund(['lines' => [['line_id' => $line, 'quantity' => 1]], 'amount' => '60.00'])->assertUnprocessable();     // kitchen started: confirm and choose
        $refund(['lines' => [['line_id' => $line, 'quantity' => 1]], 'amount' => '60.00', 'kitchen_started' => true, 'stock' => 'waste'])->assertOk();
        $this->assertSame(6000, (int) DB::table('pos_payments')->where('kind', 'refund')->sum('amount_minor'));
        $this->assertSame([1, 6000], [(int) DB::table('pos_order_lines')->value('refunded_qty'), (int) DB::table('pos_order_lines')->value('refunded_minor')]);
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'bill.refund']);
        $this->assertStringContainsString('"suggested_minor":10000', DB::table('pos_audit_events')->where('event', 'bill.refund')->value('details'));
        $this->assertSame('preparing', DB::table('pos_orders')->value('preparation_status'));                              // order not fully refunded yet

        $refund(['lines' => [['line_id' => $line, 'quantity' => 1]], 'kitchen_started' => true, 'stock' => 'waste'])->assertOk();
        $this->assertSame('cancelled', DB::table('pos_orders')->value('preparation_status'));                              // fully refunded: the ticket is cancelled
        $this->assertSame('refunded', DB::table('pos_bills')->value('status'));
    }

    public function test_tax_setup_is_owner_only_and_isolated(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $manager = $this->staff($tenant, $branch, 'manager');
        $this->as($manager);
        $this->post($this->root($branch).'/manage/taxes', ['name' => 'VAT', 'kind' => 'vat', 'rate' => '15', 'is_active' => 1])->assertForbidden();
        [, $otherBranch, $otherOwner] = $this->fixture('Other');
        $this->as($owner)->post($this->root($branch).'/manage/taxes', ['name' => 'VAT', 'kind' => 'vat', 'rate' => '15', 'is_active' => 1])->assertRedirect();
        $id = (int) DB::table('tax_rates')->value('id');
        $this->as($otherOwner);
        $this->post($this->root($otherBranch).'/manage/taxes', ['id' => $id, 'name' => 'Stolen', 'kind' => 'vat', 'rate' => '5', 'is_active' => 1])->assertNotFound();
        $this->assertSame('VAT', DB::table('tax_rates')->value('name'));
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
