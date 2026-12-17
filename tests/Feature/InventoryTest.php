<?php

namespace Tests\Feature;

use App\Domain\Inventory\Consumption;
use App\Domain\Inventory\Units;
use App\Domain\Pos\Counter;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 7: ingredients, versioned recipes with sub-recipes and costing, and the once-only stock ledger. */
class InventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_units_are_exact(): void
    {
        $this->assertSame(1_500_000, Units::milli('1.5', 'kg', 'g'));
        $this->assertSame(250, Units::milli('0.25', 'g', 'g'));
        $this->assertSame(12_000, Units::milli('1', 'dozen', 'pc'));
        $this->assertSame(500_000, Units::milli('0.5', 'l', 'ml'));
        $this->assertSame('1.5 g', Units::show(1500, 'g'));
        $this->assertSame('-0.25 pc', Units::show(-250, 'pc'));
        // cost: 220 g at 80.00 per kg is 17.60; rounding is half up, once
        $this->assertSame(1760, Units::cost([220_000, 1], 8000, 'g'));
        $this->assertSame(1, Units::cost([1, 2], 1_000_000, 'g'));           // 0.5 rounds up
        foreach ([['1.5555', 'kg', 'g'], ['0', 'g', 'g'], ['-1', 'g', 'g'], ['1', 'l', 'g'], ['abc', 'g', 'g'], ['1', 'kg', 'pc']] as [$q, $u, $b]) {
            try {
                Units::milli($q, $u, $b);
                $this->fail("{$q} {$u} was accepted");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_stock_movements_are_idempotent_permissioned_and_isolated(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $second = $tenant->branches()->create(['name' => 'Second']);
        $this->grant($tenant, $second);
        $chef = $this->staff($tenant, [$branch], 'chef');
        $buyer = $this->staff($tenant, [$branch], 'procurement');
        $cashier = $this->staff($tenant, [$branch], 'cashier');

        $this->as($buyer)->post($this->inv($branch).'/ingredients', ['name' => 'Flour', 'base_unit' => 'g', 'cost' => '80.00'])->assertRedirect();
        $flour = (int) DB::table('ingredients')->value('id');
        $this->post($this->inv($branch).'/ingredients', ['name' => 'flour', 'base_unit' => 'g'])->assertSessionHasErrors('name');
        $key = (string) Str::uuid();
        $receipt = ['key' => $key, 'ingredient_id' => $flour, 'quantity' => '10', 'unit' => 'kg', 'unit_cost' => '75.50', 'reference' => 'INV-1'];
        $this->post($this->inv($branch).'/receive', $receipt)->assertRedirect();
        $this->post($this->inv($branch).'/receive', $receipt)->assertRedirect();                // double click
        $this->assertSame(1, DB::table('stock_movements')->count());
        $this->assertSame(10_000_000, (int) DB::table('stock_movements')->value('quantity_milli'));
        $this->assertSame(7550, (int) DB::table('stock_movements')->value('unit_cost_minor'));
        $this->assertSame(8000, (int) DB::table('ingredients')->value('cost_minor'));         // standard cost unchanged
        $this->post($this->inv($branch).'/receive', ['unit' => 'l'] + $receipt + ['key' => (string) Str::uuid()])->assertSessionHasErrors();   // litres of flour
        $this->post($this->inv($branch).'/waste', ['key' => (string) Str::uuid(), 'ingredient_id' => $flour, 'quantity' => '1', 'unit' => 'kg', 'category' => 'spoiled'])->assertForbidden();   // buyers do not record waste

        $this->as($chef)->post($this->inv($branch).'/waste', ['key' => (string) Str::uuid(), 'ingredient_id' => $flour, 'quantity' => '1.5', 'unit' => 'kg', 'category' => 'spoiled', 'note' => 'Damp'])->assertRedirect();
        $this->post($this->inv($branch).'/receive', ['key' => (string) Str::uuid(), 'ingredient_id' => $flour, 'quantity' => '1', 'unit' => 'kg'])->assertForbidden();
        $this->post($this->inv($branch).'/ingredients', ['name' => 'Rice', 'base_unit' => 'g'])->assertForbidden();
        $this->post($this->inv($branch).'/count', ['key' => (string) Str::uuid(), 'ingredient_id' => $flour, 'quantity' => '8.5', 'unit' => 'kg', 'reason' => 'x'])->assertSessionHasErrors('quantity');   // matches the ledger
        $this->post($this->inv($branch).'/count', ['key' => (string) Str::uuid(), 'ingredient_id' => $flour, 'quantity' => '8', 'unit' => 'kg', 'reason' => 'Shelf count'])->assertRedirect();
        $this->assertSame(8_000_000, (int) DB::table('stock_movements')->sum('quantity_milli'));
        $this->assertSame(['receipt', 'waste', 'correction'], DB::table('stock_movements')->orderBy('id')->pluck('kind')->all());
        $this->get($this->inv($branch))->assertOk()->assertSee('8000 g');
        $this->assertSame(1, DB::table('pos_audit_events')->where('event', 'stock.correction')->count());

        // unit cannot change once in use
        $this->as($owner)->post($this->inv($branch).'/ingredients', ['id' => $flour, 'name' => 'Flour', 'base_unit' => 'ml', 'cost' => '80'])->assertSessionHasErrors('base_unit');

        // other branch has its own ledger; staff of other places and roles are kept out
        $manager2 = $this->staff($tenant, [$second], 'manager');
        $this->as($manager2)->get($this->inv($second))->assertOk();
        $this->assertSame(0, DB::table('stock_movements')->where('branch_id', $second->id)->count());
        $this->get($this->inv($branch))->assertNotFound();
        $this->as($cashier)->get($this->inv($branch))->assertForbidden();
        [$tenant2, $branch2, $owner2] = $this->fixture('Other');
        $this->as($owner2)->get($this->inv($branch))->assertNotFound();
        $this->post($this->inv($branch2).'/waste', ['key' => (string) Str::uuid(), 'ingredient_id' => $flour, 'quantity' => '1', 'unit' => 'kg', 'category' => 'spoiled'])->assertNotFound();   // foreign ingredient
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('inventory'))->update(['is_enabled' => false]);
        $this->as($owner)->get($this->inv($branch))->assertForbidden();
    }

    public function test_recipe_versions_costing_sub_recipes_and_approval(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $chef = $this->staff($tenant, [$branch], 'chef');
        $manager = $this->staff($tenant, [$branch], 'manager');
        [$flour, $sugar, $water] = $this->ingredients($owner, $branch);
        $cake = $this->product($branch, $owner, 'Cake');

        // a prep item (syrup) with its own approved version
        $this->as($chef)->post($this->inv($branch).'/recipes', ['name' => 'Syrup', 'kind' => 'prep', 'yield_unit' => 'ml'])->assertRedirect();
        $syrup = (int) DB::table('recipes')->where('name', 'Syrup')->value('id');
        $v1 = (int) DB::table('recipe_versions')->where('recipe_id', $syrup)->value('id');
        $this->post($this->rv($branch, $syrup, $v1), ['yield' => '1', 'yield_unit' => 'l', 'waste' => '0'])->assertRedirect();
        $this->post($this->rv($branch, $syrup, $v1).'/lines', ['source' => 'ingredient', 'ingredient_id' => $sugar, 'quantity' => '600', 'unit' => 'g'])->assertRedirect();
        $this->post($this->rv($branch, $syrup, $v1).'/lines', ['source' => 'ingredient', 'ingredient_id' => $water, 'quantity' => '0.5', 'unit' => 'l'])->assertRedirect();
        $this->post($this->rv($branch, $syrup, $v1).'/lines', ['source' => 'ingredient', 'ingredient_id' => $water, 'quantity' => '1', 'unit' => 'l'])->assertSessionHasErrors('quantity');   // duplicate line
        $this->post($this->rv($branch, $syrup, $v1).'/approve')->assertForbidden();                     // chefs cannot approve
        $this->post($this->rv($branch, $syrup, $v1).'/submit')->assertRedirect();
        $this->post($this->rv($branch, $syrup, $v1).'/lines', ['source' => 'ingredient', 'ingredient_id' => $flour, 'quantity' => '1', 'unit' => 'g'])->assertStatus(409);   // locked once submitted
        $this->as($manager)->post($this->rv($branch, $syrup, $v1).'/reject')->assertSessionHasErrors('note');
        $this->post($this->rv($branch, $syrup, $v1).'/approve')->assertRedirect();
        $this->assertSame('approved', DB::table('recipe_versions')->where('id', $v1)->value('status'));
        $this->post($this->rv($branch, $syrup, $v1).'/approve')->assertStatus(409);

        // the dish uses 200 g flour and 50 ml syrup, plus 10% waste: 220 g and 55 ml
        $this->as($chef)->post($this->inv($branch).'/recipes', ['name' => 'Cake', 'kind' => 'dish', 'product_id' => $cake])->assertRedirect();
        $this->post($this->inv($branch).'/recipes', ['name' => 'Cake 2', 'kind' => 'dish', 'product_id' => $cake])->assertSessionHasErrors('product_id');
        $dish = (int) DB::table('recipes')->where('name', 'Cake')->value('id');
        $d1 = (int) DB::table('recipe_versions')->where('recipe_id', $dish)->value('id');
        $this->post($this->rv($branch, $dish, $d1), ['yield' => '1', 'yield_unit' => 'pc', 'waste' => '10'])->assertRedirect();
        $this->post($this->rv($branch, $dish, $d1).'/lines', ['source' => 'ingredient', 'ingredient_id' => $flour, 'quantity' => '200', 'unit' => 'g'])->assertRedirect();
        $this->post($this->rv($branch, $dish, $d1).'/lines', ['source' => 'prep', 'sub_recipe_id' => $syrup, 'quantity' => '50', 'unit' => 'ml'])->assertRedirect();
        $this->post($this->rv($branch, $dish, $d1).'/lines', ['source' => 'prep', 'sub_recipe_id' => $dish, 'quantity' => '1', 'unit' => 'ml'])->assertSessionHasErrors('sub_recipe_id');   // dishes are not prep items
        $this->get($this->inv($branch).'/recipes/'.$dish)->assertOk()->assertSee('estimated cost')->assertSee('21.56');
        $this->post($this->rv($branch, $dish, $d1).'/submit')->assertRedirect();
        $this->as($manager)->post($this->rv($branch, $dish, $d1).'/approve')->assertRedirect();

        // loops are refused: syrup may not use a dish-less cycle through itself
        $this->as($chef)->post($this->rv($branch, $syrup, $this->draftOf($branch, $syrup)).'/lines', ['source' => 'prep', 'sub_recipe_id' => $syrup, 'quantity' => '1', 'unit' => 'ml'])->assertSessionHasErrors('sub_recipe_id');

        // a new approved version retires the old one; branch versions win for their branch only
        $this->post($this->inv($branch).'/recipes/'.$dish.'/versions', ['copy' => $d1])->assertRedirect();
        $this->post($this->inv($branch).'/recipes/'.$dish.'/versions', ['copy' => $d1])->assertStatus(409);        // one open draft at a time
        $d2 = (int) DB::table('recipe_versions')->where('recipe_id', $dish)->where('version_no', 2)->value('id');
        $this->assertSame(2, DB::table('recipe_lines')->where('version_id', $d2)->count());
        $this->post($this->rv($branch, $dish, $d2), ['yield' => '2', 'yield_unit' => 'pc', 'waste' => '0'])->assertRedirect();
        $this->post($this->rv($branch, $dish, $d2).'/submit')->assertRedirect();
        $this->as($manager)->post($this->rv($branch, $dish, $d2).'/approve')->assertRedirect();
        $this->assertSame(['retired', 'approved'], DB::table('recipe_versions')->where('recipe_id', $dish)->orderBy('version_no')->pluck('status')->all());
        $this->assertSame(1, DB::table('recipe_lines')->where('version_id', $d1)->where('ingredient_id', $flour)->count());       // history kept
        $this->assertSame(['recipe.created', 'recipe.version_started', 'recipe.submitted', 'recipe.approved'], DB::table('pos_audit_events')->whereIn('event', ['recipe.created', 'recipe.version_started', 'recipe.submitted', 'recipe.approved'])->distinct()->orderByRaw("CASE event WHEN 'recipe.created' THEN 1 WHEN 'recipe.version_started' THEN 2 WHEN 'recipe.submitted' THEN 3 ELSE 4 END")->pluck('event')->all());

        // a chef cannot write for all branches
        $this->as($chef)->post($this->inv($branch).'/recipes/'.$dish.'/versions', ['copy' => $d2, 'all_branches' => 1])->assertForbidden();
    }

    public function test_consumption_posts_once_at_the_chosen_trigger_and_reverses_on_cancel(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $manager = $this->staff($tenant, [$branch], 'manager');
        [$flour, $sugar, $water, $cake] = $this->approvedCake($owner, $manager, $branch);
        $sale = function (int $quantity = 2, string $mode = 'pay_first') use ($cake) {
            $total = number_format(12.5 * $quantity, 2, '.', '');

            return ['action' => 'order', 'key' => (string) Str::uuid(), 'mode' => $mode, 'expected_total' => $total, 'lines' => [['product_id' => $cake, 'quantity' => $quantity, 'unit_price_minor' => 1250]]]
                + ($mode === 'pay_first' ? ['confirmed' => true, 'method' => 'cash', 'paid_amount' => $total, 'collection_token' => 'T'.Str::random(8)] : []);
        };

        // trigger "none": nothing is posted
        $this->as($owner)->postJson($this->pos($branch).'/requests', $sale())->assertOk();
        $this->assertSame(0, DB::table('stock_movements')->count());

        // settled: posts at payment, exactly once, with exact quantities (2 cakes = 440 g flour, 66 g sugar, 55 ml water at 10% waste)
        $this->settings($owner, $branch, 'settled');
        $this->postJson($this->pos($branch).'/requests', $sale())->assertOk();
        $order = (int) DB::table('pos_orders')->orderByDesc('id')->value('id');
        $moves = DB::table('stock_movements')->where('kind', 'consumption')->pluck('quantity_milli', 'ingredient_id')->map(fn ($v) => (int) $v)->all();
        ksort($moves);
        $this->assertSame([$flour => -440_000, $sugar => -66_000, $water => -55_000], $moves);
        $this->assertSame($order, (int) DB::table('stock_movements')->value('order_id'));
        Consumption::post(Counter::open($owner->fresh(), (string) $branch->id), $order, 'settled');   // a second call changes nothing
        $this->assertSame(3, DB::table('stock_movements')->count());
        $this->assertSame(1, DB::table('pos_audit_events')->where('event', 'stock.consumed')->count());

        // a sale of a product with no recipe still works and leaves a note
        $plain = $this->product($branch, $owner, 'Tea');
        $this->postJson($this->pos($branch).'/requests', ['lines' => [['product_id' => $plain, 'quantity' => 1, 'unit_price_minor' => 1250]]] + $sale(1))->assertOk();
        $this->assertSame(3, DB::table('stock_movements')->count());
        $this->assertSame(1, DB::table('pos_audit_events')->where('event', 'stock.no_recipe')->count());

        // pay later: nothing until the bill is paid; voiding after nothing posted reverses nothing
        $this->settings($owner, $branch, 'settled', 'pay_later');
        $this->postJson($this->pos($branch).'/requests', $sale(1, 'pay_later'))->assertOk();
        $bill = (int) DB::table('pos_bills')->orderByDesc('id')->value('id');
        $this->assertSame(3, DB::table('stock_movements')->count());
        $this->postJson($this->pos($branch).'/requests', ['action' => 'settle', 'key' => (string) Str::uuid(), 'bill_id' => $bill, 'paid_amount' => '12.50', 'confirmed' => true, 'method' => 'cash'])->assertOk();
        $this->assertSame(6, DB::table('stock_movements')->count());

        // "preparing" trigger: posts when the kitchen starts, and a cancel after that puts the stock back
        $this->settings($owner, $branch, 'preparing', 'pay_later');
        $this->postJson($this->pos($branch).'/requests', $sale(1, 'pay_later'))->assertOk();
        $open = (int) DB::table('pos_bills')->orderByDesc('id')->value('id');
        $order2 = (int) DB::table('pos_orders')->where('bill_id', $open)->value('id');
        $this->assertSame(6, DB::table('stock_movements')->count());
        $this->post('/staff/branches/'.$branch->id.'/kitchen/orders/'.$order2.'/preparing')->assertRedirect();
        DB::table('pos_order_lines')->where('order_id', $order2)->update(['ready_at' => now()]);
        $this->post('/staff/branches/'.$branch->id.'/kitchen/orders/'.$order2.'/ready')->assertRedirect();
        $this->assertSame(9, DB::table('stock_movements')->count());
        $this->postJson($this->pos($branch).'/requests', ['action' => 'cancel', 'key' => (string) Str::uuid(), 'bill_id' => $open, 'order_id' => $order2, 'reason' => 'Dropped'])->assertUnprocessable();   // food already started: the manager must choose (D42)
        $this->postJson($this->pos($branch).'/requests', ['action' => 'cancel', 'key' => (string) Str::uuid(), 'bill_id' => $open, 'order_id' => $order2, 'reason' => 'Dropped', 'kitchen_started' => true, 'stock' => 'return'])->assertOk();
        $this->assertSame(12, DB::table('stock_movements')->count());
        $this->assertSame(3, DB::table('stock_movements')->where('kind', 'reversal')->count());
        $this->assertSame(0, (int) DB::table('stock_movements')->where('order_id', $order2)->sum('quantity_milli'));

        $this->postJson($this->pos($branch).'/requests', ['action' => 'void', 'key' => (string) Str::uuid(), 'bill_id' => $open, 'reason' => 'Test'])->assertOk();

        // a refund before the kitchen started puts the stock back
        $this->settings($owner, $branch, 'settled', 'pay_first');
        $this->postJson($this->pos($branch).'/requests', $sale(1))->assertOk();
        $paid = (int) DB::table('pos_bills')->orderByDesc('id')->value('id');
        $this->assertSame(15, DB::table('stock_movements')->count());
        $this->postJson($this->pos($branch).'/requests', ['action' => 'refund', 'key' => (string) Str::uuid(), 'bill_id' => $paid, 'reason' => 'Changed mind', 'confirmed' => true, 'method' => 'cash'])->assertOk();
        $this->assertSame(18, DB::table('stock_movements')->count());

        // module off: sales still work and nothing posts
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('inventory'))->update(['is_enabled' => false]);
        $this->settings($owner, $branch, 'settled', 'pay_first');
        $this->postJson($this->pos($branch).'/requests', $sale(1))->assertOk();
        $this->assertSame(18, DB::table('stock_movements')->count());
    }

    public function test_exports_download(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $manager = $this->staff($tenant, [$branch], 'manager');
        $chef = $this->staff($tenant, [$branch], 'chef');
        $this->approvedCake($owner, $manager, $branch);
        foreach (['stock', 'ledger', 'recipes'] as $type) {
            $this->as($manager)->get($this->inv($branch).'/export/'.$type.'.xlsx')->assertOk();
        }
        $this->get($this->inv($branch).'/export/nonsense.xlsx')->assertNotFound();
        $this->as($chef)->get($this->inv($branch).'/export/stock.xlsx')->assertForbidden();
        $this->assertSame(3, DB::table('pos_audit_events')->where('event', 'inventory.exported')->count());
    }

    // ---------------------------------------------------------------- helpers

    /** @return array{0:int,1:int,2:int,3:int} flour, sugar, water ingredient ids and the cake product id with an approved recipe */
    private function approvedCake(Staff $owner, Staff $manager, Branch $branch): array
    {
        [$flour, $sugar, $water] = $this->ingredients($owner, $branch);
        $cake = $this->product($branch, $owner, 'Cake');
        $this->as($manager);
        $this->post($this->inv($branch).'/recipes', ['name' => 'Syrup', 'kind' => 'prep', 'yield_unit' => 'ml'])->assertRedirect();
        $syrup = (int) DB::table('recipes')->where('name', 'Syrup')->value('id');
        $v1 = (int) DB::table('recipe_versions')->where('recipe_id', $syrup)->value('id');
        $this->post($this->rv($branch, $syrup, $v1), ['yield' => '1', 'yield_unit' => 'l', 'waste' => '0']);
        $this->post($this->rv($branch, $syrup, $v1).'/lines', ['source' => 'ingredient', 'ingredient_id' => $sugar, 'quantity' => '600', 'unit' => 'g']);
        $this->post($this->rv($branch, $syrup, $v1).'/lines', ['source' => 'ingredient', 'ingredient_id' => $water, 'quantity' => '0.5', 'unit' => 'l']);
        $this->post($this->rv($branch, $syrup, $v1).'/submit')->assertRedirect();
        $this->post($this->rv($branch, $syrup, $v1).'/approve')->assertRedirect();
        $this->post($this->inv($branch).'/recipes', ['name' => 'Cake', 'kind' => 'dish', 'product_id' => $cake])->assertRedirect();
        $dish = (int) DB::table('recipes')->where('name', 'Cake')->value('id');
        $d1 = (int) DB::table('recipe_versions')->where('recipe_id', $dish)->value('id');
        $this->post($this->rv($branch, $dish, $d1), ['yield' => '1', 'yield_unit' => 'pc', 'waste' => '10']);
        $this->post($this->rv($branch, $dish, $d1).'/lines', ['source' => 'ingredient', 'ingredient_id' => $flour, 'quantity' => '200', 'unit' => 'g']);
        $this->post($this->rv($branch, $dish, $d1).'/lines', ['source' => 'prep', 'sub_recipe_id' => $syrup, 'quantity' => '50', 'unit' => 'ml']);
        $this->post($this->rv($branch, $dish, $d1).'/submit')->assertRedirect();
        $this->post($this->rv($branch, $dish, $d1).'/approve')->assertRedirect();

        return [$flour, $sugar, $water, $cake];
    }

    private function draftOf(Branch $branch, int $recipe): int
    {
        $this->post($this->inv($branch).'/recipes/'.$recipe.'/versions', ['copy' => DB::table('recipe_versions')->where('recipe_id', $recipe)->orderByDesc('version_no')->value('id')])->assertRedirect();

        return (int) DB::table('recipe_versions')->where('recipe_id', $recipe)->where('status', 'draft')->value('id');
    }

    private function ingredients(Staff $owner, Branch $branch): array
    {
        $this->as($owner);
        foreach ([['Flour', 'g', '80.00'], ['Sugar', 'g', '120.00'], ['Water', 'ml', '0']] as [$name, $unit, $cost]) {
            $this->post($this->inv($branch).'/ingredients', ['name' => $name, 'base_unit' => $unit, 'cost' => $cost])->assertRedirect();
        }

        return array_map(fn ($name) => (int) DB::table('ingredients')->where('name', $name)->value('id'), ['Flour', 'Sugar', 'Water']);
    }

    private function settings(Staff $owner, Branch $branch, string $trigger, string $mode = 'pay_first'): void
    {
        $this->as($owner)->post($this->pos($branch).'/manage/settings', ['mode' => $mode, 'cutoff' => '00:00', 'methods' => ['cash'], 'inventory_trigger' => $trigger])->assertRedirect();
    }

    private function inv(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/inventory';
    }

    private function rv(Branch $branch, int $recipe, int $version): string
    {
        return $this->inv($branch).'/recipes/'.$recipe.'/versions/'.$version;
    }

    private function pos(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/pos';
    }

    private function product(Branch $branch, Staff $owner, string $name): int
    {
        $this->as($owner);
        $this->post($this->pos($branch).'/manage/categories', ['name' => 'Menu '.$name, 'active' => true])->assertRedirect();
        $category = DB::table('menu_categories')->where('restaurant_id', $branch->restaurant_id)->where('name', 'Menu '.$name)->value('id');
        $this->post($this->pos($branch).'/manage/products', ['category_id' => $category, 'name' => $name, 'price' => '12.50', 'active' => true])->assertRedirect();

        return (int) DB::table('menu_products')->where('restaurant_id', $branch->restaurant_id)->where('name', $name)->value('id');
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

    private const MODULES = ['pos', 'kitchen', 'inventory', 'reports'];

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
        $label = $role.($branches[0]->name === 'Second' ? 'b' : '');
        $staff = $tenant->staff()->make(['name' => ucfirst($label), 'email' => $label.'@'.strtolower($tenant->name).'.test', 'password' => self::$hash ??= Hash::make('unused-secret')]);
        $staff->forceFill(['role' => $role])->save();
        foreach ($branches as $branch) {
            $staff->branches()->attach($branch, ['restaurant_id' => $tenant->id]);
        }

        return $staff->refresh();
    }
}
