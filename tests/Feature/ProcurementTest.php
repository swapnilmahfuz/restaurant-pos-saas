<?php

namespace Tests\Feature;

use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use App\Domain\Procurement\Forecast;
use App\Domain\Procurement\SupplierPlan;
use App\Domain\Reports\Closing;
use App\Domain\Reports\Scope;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Phase 8: suppliers, transparent forecasts, requisitions, purchase orders, receipts and payables, transfers. */
class ProcurementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-10 12:00:00 UTC');   // 18:00 in Dhaka
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_forecast_is_transparent_and_follows_lead_time_buffer_and_demand_notes(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $buyer = $this->staff($tenant, [$branch], 'procurement');
        $flour = $this->ingredient('Flour', 'g', 8000);
        $this->history($branch, $flour, 14, 1_000_000, 3_500_000);     // 1 kg a day for 14 days; 3.5 kg on hand

        $row = fn () => collect(Forecast::run(Counter::procurement($buyer->fresh(), (string) $branch->id)))->firstWhere('ingredient.id', $flour);
        $this->assertSame('reorder_soon', $row()['status']);                      // default lead 2 days: 2 kg needed, 5 kg to be comfortable
        $this->assertSame('medium', $row()['confidence']);
        $this->assertNotEmpty($row()['assumptions']);

        $this->as($buyer)->post($this->pro($branch).'/suppliers', ['name' => 'Mill Co'])->assertRedirect();
        $supplier = (int) DB::table('suppliers')->value('id');
        $this->post($this->pro($branch).'/suppliers', ['name' => 'mill co'])->assertSessionHasErrors('name');
        $item = ['ingredient_id' => $flour, 'lead_days' => 3, 'pack' => '5', 'pack_unit' => 'kg', 'min_packs' => 1, 'price' => '75.00', 'preferred' => 1];
        $this->post($this->pro($branch).'/suppliers/'.$supplier.'/items', $item)->assertRedirect();
        $this->post($this->pro($branch).'/safety', ['ingredient_id' => $flour, 'quantity' => '1', 'unit' => 'kg'])->assertRedirect();
        $this->assertSame('order_now', $row()['status']);                         // 3 kg for lead + 1 kg buffer = 4 kg > 3.5 kg
        $this->assertSame(10_000_000, $row()['quantity']);                         // 10 kg + 1 kg buffer - 3.5 kg = 7.5 kg -> two 5 kg packs

        // a longer lead time moves the warning and says so
        $this->post($this->pro($branch).'/suppliers/'.$supplier.'/items', ['lead_days' => 5] + $item)->assertSessionHas('status', fn ($message) => str_contains($message, '1 ingredient'));
        $this->assertSame('stockout', $row()['status']);
        $this->post($this->pro($branch).'/suppliers/'.$supplier.'/items', ['lead_days' => 3] + $item)->assertRedirect();

        // a promotion doubles expected demand
        $this->post($this->pro($branch).'/demand', ['kind' => 'promotion', 'label' => 'Eid offer', 'starts_on' => '2027-01-10', 'ends_on' => '2027-02-10', 'change' => '100'])->assertRedirect();
        $this->assertSame(20_000_000, $row()['quantity']);
        $this->assertTrue(collect($row()['assumptions'])->contains(fn ($line) => str_contains($line, 'Eid offer')));
        $event = (int) DB::table('demand_events')->value('id');
        $this->post($this->pro($branch).'/demand/'.$event.'/toggle')->assertRedirect();
        $this->assertSame(10_000_000, $row()['quantity']);
        $this->post($this->pro($branch).'/demand', ['kind' => 'weather', 'label' => 'x', 'starts_on' => '2027-01-10', 'ends_on' => '2027-01-09', 'change' => '10'])->assertSessionHasErrors('ends_on');
        $this->get($this->pro($branch))->assertOk()->assertSee('Order now')->assertSee('Why');

        // no history: no recommendation, no invented numbers
        $rice = $this->ingredient('Rice', 'g', 6000);
        $this->assertSame('no_data', collect(Forecast::run(Counter::procurement($buyer->fresh(), (string) $branch->id)))->firstWhere('ingredient.id', $rice)['status']);
    }

    public function test_the_supplier_of_the_day_follows_the_day_of_the_month_and_a_branch_rule_wins(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $buyer = $this->staff($tenant, [$branch], 'procurement');
        $flour = $this->ingredient('Flour', 'g', 8000);
        $this->as($buyer);
        $item = ['ingredient_id' => $flour, 'lead_days' => 1, 'pack' => '5', 'pack_unit' => 'kg', 'min_packs' => 1, 'price' => '75.00'];
        $this->post($this->pro($branch).'/suppliers', ['name' => 'Fresh Farms']);
        $this->post($this->pro($branch).'/suppliers', ['name' => 'City Mill']);
        [$farms, $mill] = [(int) DB::table('suppliers')->where('name', 'Fresh Farms')->value('id'), (int) DB::table('suppliers')->where('name', 'City Mill')->value('id')];
        $this->post($this->pro($branch).'/suppliers/'.$farms.'/items', $item + ['preferred' => 1])->assertRedirect();
        $this->post($this->pro($branch).'/suppliers/'.$mill.'/items', ['price' => '80.00'] + $item)->assertRedirect();
        $plan = $this->pro($branch).'/supplier-days';
        $on = fn (string $date) => SupplierPlan::onDate(Counter::procurement($buyer->fresh(), (string) $branch->id), $date)->get($flour)->supplier;

        $this->assertSame('Fresh Farms', $on('2027-01-20'));                                  // no rule: the preferred supplier
        $this->post($plan, ['ingredient_id' => $flour, 'supplier_id' => $mill, 'day_from' => 26, 'day_to' => 31, 'scope' => 'restaurant'])->assertSessionHasNoErrors();
        $this->assertSame('Fresh Farms', $on('2027-01-25'));
        $this->assertSame('City Mill', $on('2027-01-26'));
        $this->assertSame('City Mill', $on('2027-02-28'));                                    // 31 covers the end of a short month

        $this->post($plan, ['ingredient_id' => $flour, 'supplier_id' => $farms, 'day_from' => 28, 'day_to' => 30, 'scope' => 'restaurant'])->assertSessionHasErrors('day_from');   // overlaps
        $this->post($plan, ['ingredient_id' => $flour, 'supplier_id' => $farms, 'day_from' => 20, 'day_to' => 10, 'scope' => 'branch'])->assertSessionHasErrors();
        $other = $this->ingredient('Rice', 'g', 6000);
        $this->post($plan, ['ingredient_id' => $other, 'supplier_id' => $farms, 'day_from' => 1, 'day_to' => 5, 'scope' => 'branch'])->assertSessionHasErrors('supplier_id');   // the supplier does not list rice

        $this->post($plan, ['ingredient_id' => $flour, 'supplier_id' => $farms, 'day_from' => 26, 'day_to' => 31, 'scope' => 'branch'])->assertSessionHasNoErrors();   // this branch only
        $this->assertSame('Fresh Farms', $on('2027-01-28'));                                  // the branch rule beats the restaurant rule
        $this->get($plan.'?ingredient='.$flour)->assertOk()->assertSee('Fresh Farms')->assertSee('City Mill')->assertSee('This branch')->assertSee('Whole restaurant');

        $manager = $this->staff($tenant, [$branch], 'manager');
        $this->as($manager)->post($plan, ['ingredient_id' => $flour, 'supplier_id' => $mill, 'day_from' => 1, 'day_to' => 5, 'scope' => 'restaurant'])->assertSessionHasErrors('scope');

        $rule = (int) DB::table('supplier_ranges')->whereNull('branch_id')->value('id');
        $this->post($plan.'/'.$rule.'/remove')->assertForbidden();                           // a manager cannot remove a restaurant-wide rule
        $this->as($buyer)->post($plan.'/'.$rule.'/remove')->assertRedirect();
        $this->assertSame('Fresh Farms', $on('2027-02-27'));

        // another restaurant cannot see or remove it
        [$tenant2, $branch2] = $this->fixture('Rival');
        $this->as($this->staff($tenant2, [$branch2], 'procurement'))->post($this->pro($branch2).'/supplier-days/'.DB::table('supplier_ranges')->value('id').'/remove')->assertNotFound();
        $this->assertSame(1, DB::table('supplier_ranges')->count());
    }

    public function test_chef_orders_for_a_date_the_supply_manager_is_told_and_turns_it_into_supplier_drafts(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $chef = $this->staff($tenant, [$branch], 'chef');
        $buyer = $this->staff($tenant, [$branch], 'procurement');
        $flour = $this->ingredient('Flour', 'g', 8000);
        $rice = $this->ingredient('Rice', 'g', 6000);
        $this->as($buyer);
        $this->post($this->pro($branch).'/suppliers', ['name' => 'Fresh Farms']);
        $this->post($this->pro($branch).'/suppliers', ['name' => 'City Mill']);
        [$farms, $mill] = [(int) DB::table('suppliers')->where('name', 'Fresh Farms')->value('id'), (int) DB::table('suppliers')->where('name', 'City Mill')->value('id')];
        $item = fn ($ingredient, $price) => ['ingredient_id' => $ingredient, 'lead_days' => 1, 'pack' => '1', 'pack_unit' => 'kg', 'min_packs' => 1, 'price' => $price];
        $this->post($this->pro($branch).'/suppliers/'.$farms.'/items', $item($flour, '70') + ['preferred' => 1]);
        $this->post($this->pro($branch).'/suppliers/'.$mill.'/items', $item($flour, '80'));
        $this->post($this->pro($branch).'/suppliers/'.$farms.'/items', $item($rice, '60') + ['preferred' => 1]);
        $this->history($branch, $flour, 7, 1_000_000, 2_000_000);

        // the chef sees stock and no prices; tomorrow is the default date
        $store = $this->pro($branch).'/order-store';
        $this->as($chef)->get($store)->assertOk()->assertSee('Flour')->assertSee('In stock')->assertSee('tomorrow')->assertDontSee('70.00')->assertDontSee('Supplier');
        $this->get($this->pro($branch).'/desk')->assertForbidden();
        $this->get($this->pro($branch))->assertForbidden();
        $this->post($store, ['date' => '2027-01-09', 'ingredient_id' => $flour, 'quantity' => '3'])->assertSessionHasErrors('date');   // yesterday
        $this->post($store, ['date' => '2027-01-11', 'ingredient_id' => $flour, 'quantity' => '3', 'remarks' => 'for the party'])->assertSessionHasNoErrors();
        $this->post($store, ['date' => '2027-01-11', 'ingredient_id' => $rice, 'quantity' => '2'])->assertSessionHasNoErrors();
        $this->assertSame(3_000_000, (int) DB::table('chef_demand_lines')->where('ingredient_id', $flour)->value('quantity_milli'));
        $this->post($store, ['date' => '2027-01-11', 'ingredient_id' => $flour, 'quantity' => '4', 'remarks' => 'for the party'])->assertSessionHasNoErrors();   // change after submitting
        $this->assertSame(1, DB::table('chef_demand_lines')->where('ingredient_id', $flour)->count());

        // the Supply Chain Manager is told, sees the merged demand and orders from it
        $this->as($buyer)->get($this->pro($branch).'/desk')->assertOk()->assertSee('asked for')->assertSee('changed Flour');
        $this->get($this->pro($branch).'/desk?tab=demand&date=2027-01-11')->assertOk()->assertSee('4 kg')->assertSee('for the party')->assertSee('Fresh Farms');
        $this->assertSame('seen', DB::table('chef_demand_lines')->where('ingredient_id', $flour)->value('status'));
        $this->post($this->pro($branch).'/desk/acknowledge')->assertRedirect();
        $this->assertSame(0, DB::table('chef_demand_log')->whereNull('acknowledged_at')->count());
        $this->post($this->pro($branch).'/desk/orders', ['date' => '2027-01-11', 'source' => 'chef', 'ingredients' => []])->assertSessionHasErrors('ingredients');
        $this->post($this->pro($branch).'/desk/orders', ['date' => '2027-01-11', 'source' => 'chef', 'ingredients' => [$flour, $rice]])->assertRedirect();
        $this->assertSame(1, DB::table('purchase_orders')->count());                          // both from Fresh Farms
        $this->assertSame(2, DB::table('purchase_order_lines')->count());
        $this->assertSame(4_000_000, (int) DB::table('purchase_order_lines')->where('ingredient_id', $flour)->value('ordered_milli'));
        $this->assertSame(7000, (int) DB::table('purchase_order_lines')->where('ingredient_id', $flour)->value('price_minor'));
        $this->post($this->pro($branch).'/desk/orders', ['date' => '2027-01-11', 'source' => 'chef', 'ingredients' => [$flour]])->assertSessionHasErrors('ingredients');   // already in a purchase order

        // a line in a purchase order is locked for the chef
        $this->as($chef)->post($store, ['date' => '2027-01-11', 'ingredient_id' => $flour, 'quantity' => '9'])->assertSessionHasErrors('quantity');
        $this->get($store.'?date=2027-01-11')->assertSee('In a purchase order');

        // the manager changes one line to another supplier; price follows; reason is kept
        $line = (int) DB::table('purchase_order_lines')->where('ingredient_id', $flour)->value('id');
        $po = (int) DB::table('purchase_orders')->value('id');
        $this->as($buyer)->post($this->pro($branch).'/orders/'.$po.'/lines/'.$line.'/supplier', ['supplier_id' => $mill, 'reason' => ''])->assertSessionHasErrors('reason');
        $this->post($this->pro($branch).'/orders/'.$po.'/lines/'.$line.'/supplier', ['supplier_id' => $farms + 99, 'reason' => 'cheaper'])->assertSessionHasErrors('supplier_id');
        $this->post($this->pro($branch).'/orders/'.$po.'/lines/'.$line.'/supplier', ['supplier_id' => $mill, 'reason' => 'Farms is out of stock'])->assertRedirect();
        $this->assertSame(2, DB::table('purchase_orders')->count());
        $this->assertSame(8000, (int) DB::table('purchase_order_lines')->where('ingredient_id', $flour)->value('price_minor'));
        $this->assertTrue(DB::table('pos_audit_events')->where('event', 'purchase_order.supplier_changed')->exists());

        // cancelling an order frees the chef's line again
        $new = (int) DB::table('purchase_order_lines')->where('ingredient_id', $flour)->value('purchase_order_id');
        $this->post($this->pro($branch).'/orders/'.$new.'/cancel', ['reason' => 'not needed'])->assertRedirect();
        $this->assertNull(DB::table('chef_demand_lines')->where('ingredient_id', $flour)->value('purchase_order_id'));
        $this->as($chef)->post($store, ['date' => '2027-01-11', 'ingredient_id' => $flour, 'quantity' => ''])->assertSessionHasNoErrors();   // removing
        $this->assertSame(0, DB::table('chef_demand_lines')->where('ingredient_id', $flour)->count());

        // another restaurant has none of this
        [$tenant2, $branch2] = $this->fixture('Rival');
        $this->as($this->staff($tenant2, [$branch2], 'chef'))->get($this->pro($branch2).'/order-store')->assertOk()->assertDontSee('Flour');
        $this->post($this->pro($branch2).'/order-store', ['date' => '2027-01-11', 'ingredient_id' => $flour, 'quantity' => '1'])->assertSessionHasErrors('ingredient_id');
    }

    public function test_requisition_to_payment_counts_the_purchase_once(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $buyer = $this->staff($tenant, [$branch], 'procurement');
        $manager = $this->staff($tenant, [$branch], 'manager');
        $flour = $this->ingredient('Flour', 'g', 8000);
        $supplier = $this->supplier($buyer, $branch, $flour);

        $this->as($buyer)->post($this->pro($branch).'/requisitions', ['note' => 'Weekly'])->assertRedirect();
        $req = (int) DB::table('requisitions')->value('id');
        $this->post($this->pro($branch).'/requisitions/'.$req.'/lines', ['ingredient_id' => $flour, 'quantity' => '10', 'unit' => 'kg'])->assertRedirect();
        $this->post($this->pro($branch).'/requisitions/'.$req.'/lines', ['ingredient_id' => $flour, 'quantity' => '1', 'unit' => 'kg'])->assertSessionHasErrors('quantity');
        $this->post($this->pro($branch).'/requisitions/'.$req.'/submit')->assertRedirect();
        $this->post($this->pro($branch).'/requisitions/'.$req.'/lines', ['ingredient_id' => $flour, 'quantity' => '1', 'unit' => 'kg'])->assertStatus(409);
        $this->post($this->pro($branch).'/requisitions/'.$req.'/approve')->assertForbidden();           // buyers cannot approve
        $this->as($manager)->post($this->pro($branch).'/requisitions/'.$req.'/approve')->assertRedirect();
        $this->post($this->pro($branch).'/requisitions/'.$req.'/approve')->assertStatus(409);
        $po = DB::table('purchase_orders')->sole();
        $this->assertSame(['draft', 'PO-00001', $supplier], [$po->status, $po->number, (int) $po->supplier_id]);
        $this->assertSame(7500, (int) DB::table('purchase_order_lines')->value('price_minor'));
        $this->assertSame(0, DB::table('stock_movements')->count());                                     // nothing arrives by approval

        $this->as($this->staff($tenant, [$branch], 'chef'))->post($this->pro($branch).'/orders/'.$po->id.'/place')->assertForbidden();   // a chef cannot place orders
        $this->as($buyer)->get($this->pro($branch).'/orders/'.$po->id)->assertSee('Place order with supplier');          // the Supply Chain Manager can: no extra approval
        $this->as($manager)->post($this->pro($branch).'/orders/'.$po->id.'/place')->assertRedirect();
        $this->assertSame('2027-01-13', DB::table('purchase_orders')->value('expected_on'));

        $key = (string) Str::uuid();
        $line = (int) DB::table('purchase_order_lines')->value('id');
        $this->as($buyer)->post($this->pro($branch).'/orders/'.$po->id.'/receive', ['key' => (string) Str::uuid(), 'lines' => [$line => ['quantity' => '11', 'unit' => 'kg']]])->assertSessionHasErrors('quantity');
        $this->post($this->pro($branch).'/orders/'.$po->id.'/receive', ['key' => $key, 'invoice' => 'INV-9', 'lines' => [$line => ['quantity' => '6', 'unit' => 'kg']]])->assertRedirect();
        $this->post($this->pro($branch).'/orders/'.$po->id.'/receive', ['key' => $key, 'invoice' => 'INV-9', 'lines' => [$line => ['quantity' => '6', 'unit' => 'kg']]])->assertRedirect();   // double submit
        $this->assertSame(1, DB::table('purchase_receipts')->count());
        $this->assertSame(6_000_000, (int) DB::table('stock_movements')->where('kind', 'receipt')->sum('quantity_milli'));
        $this->assertSame('partial', DB::table('purchase_orders')->value('status'));
        $this->assertSame(0, DB::table('expenses')->count());                       // D46: goods arriving is a payable, not yet an expense
        $this->assertSame(45000, (int) DB::table('purchase_receipts')->value('total_minor'));

        $this->post($this->pro($branch).'/orders/'.$po->id.'/receive', ['key' => (string) Str::uuid(), 'lines' => [$line => ['quantity' => '4', 'unit' => 'kg']]])->assertRedirect();
        $this->assertSame('received', DB::table('purchase_orders')->value('status'));
        $this->assertSame(0, DB::table('expenses')->count());
        $this->post($this->pro($branch).'/orders/'.$po->id.'/receive', ['key' => (string) Str::uuid(), 'lines' => [$line => ['quantity' => '1', 'unit' => 'kg']]])->assertStatus(409);   // fully received

        // payables: only the manager pays, never more than is owed, and payments only change "paid" on the one expense
        $receipt = (int) DB::table('purchase_receipts')->orderBy('id')->value('id');
        $pay = fn (string $amount) => $this->post($this->pro($branch).'/orders/'.$po->id.'/receipts/'.$receipt.'/pay', ['key' => (string) Str::uuid(), 'amount' => $amount, 'method' => 'cash']);
        $pay('200')->assertForbidden();
        $this->as($manager);
        $pay('460')->assertSessionHasErrors('amount');
        $pay('200')->assertRedirect();
        $pay('250')->assertRedirect();
        $pay('1')->assertSessionHasErrors('amount');
        // each payment is its own expense for exactly what was paid, dated when it was paid
        $this->assertSame([20000, 25000], DB::table('expenses')->orderBy('id')->pluck('amount_minor')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(['Ingredients', 'cash'], [DB::table('expenses')->value('category'), DB::table('expenses')->value('pay_method')]);
        $this->assertSame(2, DB::table('supplier_payments')->whereNotNull('expense_id')->count());
        $expense = DB::table('expenses')->orderBy('id')->first();
        $this->as($owner)->post('/staff/branches/'.$branch->id.'/reports/expenses/'.$expense->id.'/void', ['reason' => 'x'])->assertStatus(409);   // managed by purchasing
        // cash paid to the supplier leaves the till (D26)
        $cash = Closing::cash(Counter::reports($owner->fresh(), (string) $branch->id), '2027-01-10');
        $this->assertSame(45000, $cash['paid_out']);
        $this->get($this->pro($branch).'/orders/'.$po->id)->assertOk()->assertSee('INV-9');
    }

    public function test_forecast_uses_the_same_weekday_over_the_last_eight_weeks(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $buyer = $this->staff($tenant, [$branch], 'procurement');
        $flour = $this->ingredient('Flour', 'g', 8000);
        $rows = [['restaurant_id' => $branch->restaurant_id, 'branch_id' => $branch->id, 'ingredient_id' => $flour, 'kind' => 'receipt', 'quantity_milli' => 70_000, 'unit_cost_minor' => 0, 'created_at' => now()->subDays(60)]];
        for ($d = 1; $d <= 56; $d++) {                                  // Fridays use double
            $perDay = now()->subDays($d)->setTimezone('Asia/Dhaka')->dayOfWeek === Carbon::FRIDAY ? 2000 : 1000;
            $rows[] = ['restaurant_id' => $branch->restaurant_id, 'branch_id' => $branch->id, 'ingredient_id' => $flour, 'kind' => 'consumption', 'quantity_milli' => -$perDay, 'unit_cost_minor' => 0, 'created_at' => now()->subDays($d)];
        }
        DB::table('stock_movements')->insert($rows);                    // on hand: 70000 - 64000 = 6000
        $this->as($buyer)->post($this->pro($branch).'/suppliers', ['name' => 'Mill Co'])->assertRedirect();
        $supplier = (int) DB::table('suppliers')->value('id');
        $this->post($this->pro($branch).'/suppliers/'.$supplier.'/items', ['ingredient_id' => $flour, 'lead_days' => 6, 'pack' => '5', 'pack_unit' => 'kg', 'min_packs' => 1, 'price' => '75.00', 'preferred' => 1])->assertRedirect();
        DB::table('stock_movements')->insert(['restaurant_id' => $branch->restaurant_id, 'branch_id' => $branch->id, 'ingredient_id' => $flour, 'kind' => 'receipt', 'quantity_milli' => 900, 'unit_cost_minor' => 0, 'created_at' => now()]);   // 6900 on hand

        $row = collect(Forecast::run(Counter::procurement($buyer->fresh(), (string) $branch->id)))->firstWhere('ingredient.id', $flour);
        // today is Sunday: the next six days (Sun to Fri) need 5 x 1000 + 2000 = 7000, a flat average of 1143 a day would say 6857
        $this->assertSame('stockout', $row['status']);
        $this->assertSame('high', $row['confidence']);
        $this->assertTrue(collect($row['assumptions'])->contains(fn ($line) => str_contains($line, 'same weekday over the last 8 weeks')));
    }

    public function test_transfers_are_two_sided_and_isolated(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $second = $tenant->branches()->create(['name' => 'Second']);
        $third = $tenant->branches()->create(['name' => 'Third']);
        $this->grant($tenant, $second);
        $this->grant($tenant, $third);
        $fromManager = $this->staff($tenant, [$branch], 'manager');
        $toManager = $this->staff($tenant, [$second], 'manager');
        $other = $this->staff($tenant, [$third], 'manager');
        $flour = $this->ingredient('Flour', 'g', 8000);
        DB::table('stock_movements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'ingredient_id' => $flour, 'kind' => 'receipt', 'quantity_milli' => 10_000_000, 'unit_cost_minor' => 8000, 'created_at' => now()]);

        $send = fn (string $qty) => $this->post($this->pro($branch).'/transfers', ['to' => $second->id, 'lines' => [$flour => ['ingredient_id' => $flour, 'quantity' => $qty, 'unit' => 'kg']]]);
        $this->as($fromManager);
        $send('11')->assertSessionHasErrors('quantity');                                   // not enough on hand
        $this->post($this->pro($branch).'/transfers', ['to' => $branch->id, 'lines' => [$flour => ['ingredient_id' => $flour, 'quantity' => '1', 'unit' => 'kg']]])->assertStatus(422);
        $send('3')->assertRedirect();
        $transfer = (int) DB::table('transfers')->value('id');
        $this->assertSame(7_000_000, (int) DB::table('stock_movements')->where('branch_id', $branch->id)->sum('quantity_milli'));
        $this->assertSame(0, DB::table('stock_movements')->where('branch_id', $second->id)->count());     // still on its way

        $this->post($this->pro($branch).'/transfers/'.$transfer.'/receive', ['counted' => []])->assertNotFound();      // the sender cannot receive
        $this->as($other)->get($this->pro($third).'/transfers/'.$transfer)->assertNotFound();
        $this->as($toManager)->get($this->pro($second).'/transfers/'.$transfer)->assertOk()->assertSee('Confirm what arrived');
        $this->post($this->pro($second).'/transfers/'.$transfer.'/receive', ['counted' => [$flour => ['quantity' => '4', 'unit' => 'kg']]])->assertSessionHasErrors('quantity');   // more than was sent
        $this->assertSame('sent', DB::table('transfers')->value('status'));
        $this->post($this->pro($second).'/transfers/'.$transfer.'/receive', ['counted' => [$flour => ['quantity' => '2.5', 'unit' => 'g']]])->assertRedirect();
        $line = DB::table('transfer_lines')->first();                                       // D47: the shortfall is written off as a visible, valued loss
        $this->assertSame([2_997_500, true], [(int) $line->loss_milli, $line->loss_minor > 0]);
        $this->get($this->pro($second).'/transfers/'.$transfer)->assertOk()->assertSee('transfer loss');
        // the loss is a cost of the receiving branch in profit and loss, not of the sender
        $today = now('Asia/Dhaka')->toDateString();
        $pnl = fn (Branch $b) => $this->get('/staff/branches/'.$b->id.'/reports/pnl?range=today')->assertOk();
        $lossText = Money::display((int) $line->loss_minor);
        $this->assertSame((int) $line->loss_minor, collect(Scope::sales(Counter::reports($toManager->fresh(), (string) $second->id), false)->profit($today, $today, 'day'))->sum('transfer_loss'));
        $pnl($second)->assertSee('Transfer loss')->assertSee($lossText);
        $this->as($fromManager);
        $this->assertSame(0, collect(Scope::sales(Counter::reports($fromManager->fresh(), (string) $branch->id), false)->profit($today, $today, 'day'))->sum('transfer_loss'));
        $this->as($toManager);
        $this->assertSame(2500, (int) DB::table('stock_movements')->where('branch_id', $second->id)->sum('quantity_milli'));   // 2.5 g counted, as typed
        $this->post($this->pro($second).'/transfers/'.$transfer.'/receive', ['counted' => []])->assertStatus(409);
        $this->assertSame(1, DB::table('pos_audit_events')->where('event', 'transfer.received')->count());

        // a cancelled transfer returns the stock to the sender and cannot then be received
        $this->as($fromManager);
        $send('2')->assertRedirect();
        $second_transfer = (int) DB::table('transfers')->max('id');
        $this->assertSame(5_000_000, (int) DB::table('stock_movements')->where('branch_id', $branch->id)->sum('quantity_milli'));
        $this->post($this->pro($branch).'/transfers/'.$second_transfer.'/cancel', [])->assertSessionHasErrors('reason');
        $this->post($this->pro($branch).'/transfers/'.$second_transfer.'/cancel', ['reason' => 'Wrong branch'])->assertRedirect();
        $this->assertSame(7_000_000, (int) DB::table('stock_movements')->where('branch_id', $branch->id)->sum('quantity_milli'));
        $this->as($toManager)->post($this->pro($second).'/transfers/'.$second_transfer.'/receive', ['counted' => []])->assertStatus(409);
    }

    public function test_access_gates_and_isolation(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $chef = $this->staff($tenant, [$branch], 'chef');
        $cashier = $this->staff($tenant, [$branch], 'cashier');
        $buyer = $this->staff($tenant, [$branch], 'procurement');
        $this->as($chef)->get($this->pro($branch))->assertForbidden();
        $this->as($cashier)->get($this->pro($branch))->assertForbidden();
        $this->as($buyer)->get($this->pro($branch))->assertOk();
        [$tenant2, $branch2, $owner2] = $this->fixture('Other');
        $this->as($owner2)->get($this->pro($branch))->assertNotFound();
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('procurement'))->update(['is_enabled' => false]);
        $this->as($owner)->get($this->pro($branch))->assertForbidden();
    }

    // ---------------------------------------------------------------- helpers

    private function supplier(Staff $buyer, Branch $branch, int $ingredient): int
    {
        $this->as($buyer)->post($this->pro($branch).'/suppliers', ['name' => 'Mill Co'])->assertRedirect();
        $supplier = (int) DB::table('suppliers')->value('id');
        $this->post($this->pro($branch).'/suppliers/'.$supplier.'/items', ['ingredient_id' => $ingredient, 'lead_days' => 3, 'pack' => '5', 'pack_unit' => 'kg', 'min_packs' => 1, 'price' => '75.00', 'preferred' => 1])->assertRedirect();

        return $supplier;
    }

    /** Consumption of $perDay each day for the last $days days, and $onHand in stock today. */
    private function history(Branch $branch, int $ingredient, int $days, int $perDay, int $onHand): void
    {
        $rows = [['restaurant_id' => $branch->restaurant_id, 'branch_id' => $branch->id, 'ingredient_id' => $ingredient, 'kind' => 'receipt', 'quantity_milli' => $onHand + $days * $perDay, 'unit_cost_minor' => 0, 'created_at' => now()->subDays($days + 1)]];
        for ($d = 1; $d <= $days; $d++) {
            $rows[] = ['restaurant_id' => $branch->restaurant_id, 'branch_id' => $branch->id, 'ingredient_id' => $ingredient, 'kind' => 'consumption', 'quantity_milli' => -$perDay, 'unit_cost_minor' => 0, 'created_at' => now()->subDays($d)];
        }
        DB::table('stock_movements')->insert($rows);
    }

    private function ingredient(string $name, string $unit, int $cost): int
    {
        return DB::table('ingredients')->insertGetId(['restaurant_id' => Restaurant::query()->orderByDesc('id')->value('id'), 'name' => $name, 'base_unit' => $unit, 'cost_minor' => $cost, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function pro(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/procurement';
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

    private const MODULES = ['pos', 'inventory', 'procurement', 'reports'];

    private function grant(Restaurant $tenant, Branch $branch): void
    {
        foreach (self::MODULES as $code) {
            DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }
    }

    private function fixture(string $name = 'Bistro'): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        foreach (self::MODULES as $code) {
            DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }
        $this->grant($tenant, $branch);

        return [$tenant, $branch, $this->staff($tenant, [$branch], 'owner')];
    }

    private static ?string $hash = null;

    private function staff(Restaurant $tenant, array $branches, string $role): Staff
    {
        $label = $role.$branches[0]->name;
        $staff = $tenant->staff()->make(['name' => ucfirst($label), 'email' => $label.'@'.strtolower($tenant->name).'.test', 'password' => self::$hash ??= Hash::make('unused-secret')]);
        $staff->forceFill(['role' => $role])->save();
        foreach ($branches as $branch) {
            $staff->branches()->attach($branch, ['restaurant_id' => $tenant->id]);
        }

        return $staff->refresh();
    }
}
