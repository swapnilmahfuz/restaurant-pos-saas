<?php

namespace Tests\Feature;

use App\Domain\Pos\Permissions;
use App\Domain\Tables\Floor;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Phase 2: tables, QR codes, visits, guest requests and waiter service. */
class TablesTest extends TestCase
{
    use RefreshDatabase;

    public function test_tables_are_managed_per_branch_with_unique_codes_history_and_qr_lifecycle(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        [$other, $otherBranch, $otherOwner] = $this->fixture('Other');
        $root = $this->root($branch);

        $this->as($owner)->post($root, ['code' => 'T1', 'type' => 'four_seater', 'capacity' => 4, 'section' => 'Hall'])->assertRedirect();
        $table = DB::table('dining_tables')->sole();
        $this->assertSame(43, strlen($table->public_token));
        $this->post($root, ['code' => 'T1', 'type' => 'single', 'capacity' => 1])->assertSessionHasErrors('code');
        $this->post($root, ['id' => $table->id, 'code' => 'T1', 'type' => 'family', 'capacity' => 8])->assertRedirect();
        $this->assertDatabaseHas('table_events', ['table_id' => $table->id, 'event' => 'table.updated']);

        // the same code is fine in another restaurant, and that owner cannot touch this table
        $this->as($otherOwner)->post($this->root($otherBranch), ['code' => 'T1', 'type' => 'single', 'capacity' => 1])->assertRedirect();
        $this->post($this->root($otherBranch).'/'.$table->id.'/status', ['active' => 0])->assertNotFound();
        $this->get($this->root($otherBranch).'/'.$table->id.'/qr.png')->assertNotFound();

        $this->as($owner)->get($root.'/'.$table->id.'/qr.png')->assertOk()->assertHeader('Content-Type', 'image/png');
        $size = getimagesizefromstring($this->get($root.'/'.$table->id.'/qr.png')->getContent());
        $this->assertSame([1000, 1400], [$size[0], $size[1]]);   // the framed card, not the bare QR
        $this->get($root.'/'.$table->id.'/qr.pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($root.'/qr.pdf')->assertOk();
        $this->assertStringContainsString('no-store', $this->get($root.'/'.$table->id.'/qr.png')->headers->get('Cache-Control'));

        $this->post($root.'/'.$table->id.'/qr', ['action' => 'revoke'])->assertRedirect();
        $this->assertNull(DB::table('dining_tables')->value('public_token'));
        $this->get($root.'/'.$table->id.'/qr.png')->assertNotFound();
        $this->post($root.'/'.$table->id.'/qr', ['action' => 'regenerate'])->assertRedirect();
        $this->assertSame(2, (int) DB::table('dining_tables')->value('qr_version'));
    }

    public function test_guest_request_never_creates_a_bill_order_or_payment_and_dead_qr_codes_look_alike(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, $owner);
        $token = $this->table($owner, $branch, 'T1');
        $this->guestOrdering($owner, $branch, true);

        $page = $this->get('/t/'.$token)->assertOk()->assertSee('Flat white')->assertSee('Nothing is charged now')->assertSee('Software provider')->assertSee('stoneboxlab.com');
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        // step two shows the chosen items and the button says Place order
        $this->post('/t/'.$token.'/review', ['items' => [$product => ['quantity' => 2, 'note' => 'less sugar']]])->assertOk()->assertSee('Place order')->assertSee('Flat white')->assertSee('less sugar');
        $this->post('/t/'.$token.'/review', ['items' => [$product => ['quantity' => 0]]])->assertSessionHasErrors('items');
        $key = (string) Str::uuid();
        $response = $this->post('/t/'.$token.'/requests', ['key' => $key, 'items' => [$product => ['quantity' => 2, 'note' => 'less sugar']], 'note' => 'near window']);
        $response->assertRedirect('/t/'.$token.'/requests/'.$key);
        $this->get('/t/'.$token.'/requests/'.$key)->assertOk()->assertSee('Order placed!');

        // a double click with the same key stays one request
        $this->post('/t/'.$token.'/requests', ['key' => $key, 'items' => [$product => ['quantity' => 2]]])->assertRedirect();
        $this->assertSame(1, DB::table('guest_requests')->count());
        $this->assertSame(2, (int) DB::table('guest_request_lines')->value('quantity'));
        foreach (['pos_bills', 'pos_orders', 'pos_payments', 'table_visits'] as $name) {
            $this->assertSame(0, DB::table($name)->count(), $name);
        }

        // unknown, malformed and revoked tokens all give the same answer
        $unknown = $this->get('/t/'.Str::random(43))->assertNotFound()->getContent();
        $this->assertSame($unknown, $this->get('/t/short')->assertNotFound()->getContent());
        $tableId = DB::table('dining_tables')->value('id');
        $this->as($owner)->post($this->root($branch).'/'.$tableId.'/qr', ['action' => 'regenerate'])->assertRedirect();
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->assertSame($unknown, $this->get('/t/'.$token)->assertNotFound()->getContent());
        $this->post('/t/'.$token.'/requests', ['key' => (string) Str::uuid(), 'items' => [$product => ['quantity' => 1]]])->assertNotFound();
        $this->assertSame(1, DB::table('guest_requests')->count());
    }

    public function test_guest_pages_follow_every_access_gate(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $this->product($branch, $owner);
        $token = $this->table($owner, $branch, 'T1');
        $this->get('/t/'.$token)->assertNotFound();   // guest ordering is off by default
        $this->guestOrdering($owner, $branch, true);
        $this->get('/t/'.$token)->assertOk();

        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('tables'))->update(['is_enabled' => false]);
        $this->get('/t/'.$token)->assertNotFound();
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('tables'))->update(['is_enabled' => true]);
        $this->get('/t/'.$token)->assertOk();

        DB::table('erp_modules')->where('code', 'tables')->update(['is_enabled' => false]);
        $this->get('/t/'.$token)->assertNotFound();
        DB::table('erp_modules')->where('code', 'tables')->update(['is_enabled' => true]);

        DB::table('restaurants')->where('id', $tenant->id)->update(['is_active' => false]);
        $this->get('/t/'.$token)->assertNotFound();
        DB::table('restaurants')->where('id', $tenant->id)->update(['is_active' => true]);
        DB::table('branches')->where('id', $branch->id)->update(['is_active' => false]);
        $this->get('/t/'.$token)->assertNotFound();
        DB::table('branches')->where('id', $branch->id)->update(['is_active' => true]);

        $this->as($owner)->post($this->root($branch).'/'.DB::table('dining_tables')->value('id').'/status', ['active' => 0])->assertRedirect();
        $this->get('/t/'.$token)->assertNotFound();
    }

    public function test_guest_input_is_limited_and_throttled(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, $owner);
        $token = $this->table($owner, $branch, 'T1');
        $this->guestOrdering($owner, $branch, true);

        $this->post('/t/'.$token.'/requests', ['key' => (string) Str::uuid(), 'items' => [$product => ['quantity' => 21]]])->assertSessionHasErrors();
        $this->post('/t/'.$token.'/requests', ['key' => (string) Str::uuid(), 'items' => [$product => ['quantity' => 0]]])->assertSessionHasErrors('items');
        $this->post('/t/'.$token.'/requests', ['key' => (string) Str::uuid(), 'items' => [999999 => ['quantity' => 1]]])->assertSessionHasErrors('items');
        $this->post('/t/'.$token.'/requests', ['key' => 'not-a-uuid', 'items' => [$product => ['quantity' => 1]]])->assertSessionHasErrors('key');
        $this->assertSame(0, DB::table('guest_requests')->count());

        for ($i = 0; $i < Floor::MAX_PENDING_PER_TABLE; $i++) {
            $this->post('/t/'.$token.'/requests', ['key' => (string) Str::uuid(), 'items' => [$product => ['quantity' => 1]]])->assertRedirect();
            $this->flushSession();
        }
        // the table is full of unattended requests (the per-minute throttle may answer first; both stop it)
        $this->post('/t/'.$token.'/requests', ['key' => (string) Str::uuid(), 'items' => [$product => ['quantity' => 1]]])->assertStatus(429);
        $this->assertSame(Floor::MAX_PENDING_PER_TABLE, DB::table('guest_requests')->count());
    }

    public function test_pay_later_acceptance_needs_verification_and_creates_one_order_on_the_table_visit(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $cashier = $this->staff($tenant, $branch, 'cashier');
        $product = $this->product($branch, $owner);
        $this->mode($owner, $branch, 'pay_later');
        $token = $this->table($owner, $branch, 'T1');
        $this->guestOrdering($owner, $branch, true);
        $this->guest($token, $product, 2);
        $request = DB::table('guest_requests')->sole();
        $root = $this->root($branch);

        $this->as($cashier)->get($root.'/requests')->assertOk()->assertSee('Flat white');
        $this->post($root.'/requests/'.$request->id.'/accept')->assertStatus(409);   // not verified yet
        $this->post($root.'/requests/'.$request->id.'/verify')->assertRedirect();
        $this->post($root.'/requests/'.$request->id.'/accept')->assertRedirect();
        $this->post($root.'/requests/'.$request->id.'/accept')->assertStatus(409);   // already decided

        $this->assertSame(1, DB::table('pos_orders')->count());
        $order = DB::table('pos_orders')->sole();
        $this->assertSame(2500, (int) $order->total_minor);
        $this->assertSame($request->id, (int) $order->guest_request_id);
        $visit = DB::table('table_visits')->sole();
        $this->assertSame('open', $visit->status);
        $this->assertSame($visit->id, (int) DB::table('pos_bills')->value('table_visit_id'));
        $this->assertSame('accepted', DB::table('guest_requests')->value('status'));
        $this->get('/t/'.$token.'/requests/'.$request->request_key)->assertSee('accepted your order');

        // the table keeps one open visit; the cashier adds an order from the counter, then settles, which closes the visit
        $this->get($this->pos($branch).'?table_visit='.$visit->id)->assertOk();
        $this->postJson($this->pos($branch).'/requests', ['action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_later', 'table_visit_id' => $visit->id,
            'expected_total' => '12.50', 'lines' => [['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => 1250]]])->assertOk();
        $this->assertSame(1, DB::table('pos_bills')->count());
        $this->assertSame(2, DB::table('pos_orders')->count());
        $bill = DB::table('pos_bills')->value('id');
        $this->postJson($this->pos($branch).'/requests', ['action' => 'settle', 'key' => (string) Str::uuid(), 'bill_id' => $bill, 'confirmed' => true, 'method' => 'cash', 'paid_amount' => '37.50'])->assertOk();
        $this->assertSame('closed', DB::table('table_visits')->value('status'));
        $this->assertNull(DB::table('table_visits')->value('active_table_id'));
    }

    public function test_floor_plan_floors_areas_and_table_placement(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $cashier = $this->staff($tenant, $branch, 'cashier');
        $this->table($owner, $branch, 'T1');   // created before any floor exists
        $root = $this->root($branch);

        // the cashier only reads: nothing is created for them
        $this->as($cashier)->get($root)->assertOk()->assertDontSee('Edit plan')->assertSee('Not on a plan yet: T1');
        $this->assertSame(0, DB::table('floors')->count());

        // the owner's first visit makes a floor and area and places the existing table
        $this->as($owner)->get($root)->assertOk()->assertSee('Edit plan')->assertSee('Main floor')->assertSee('Main area')->assertSee('data-kind="table"', false);
        $this->assertSame(1, DB::table('floors')->count());
        $area = (int) DB::table('floor_areas')->value('id');
        $this->assertSame($area, (int) DB::table('dining_tables')->value('area_id'));
        $this->assertSame(4, DB::table('plan_items')->where('area_id', $area)->count());   // four outer walls
        $this->get($root)->assertHeader('Content-Security-Policy')->assertSee('data-states=', false);
        $this->getJson($root.'/plan/states')->assertOk()->assertJsonPath('tables.'.DB::table('dining_tables')->value('id'), 'free');
        $this->get($root.'?edit=1')->assertDontSee('data-states=', false);
        $this->as($cashier)->get($root)->assertOk()->assertDontSee('Not on a plan yet');

        // floors and areas: names are unique, areas have their own plan
        $this->as($owner)->post($root.'/floors', ['name' => 'Rooftop'])->assertRedirect();
        $this->post($root.'/floors', ['name' => 'rooftop'])->assertSessionHasErrors('name');
        $floor = (int) DB::table('floors')->where('name', 'Rooftop')->value('id');
        $this->post($root.'/floors/'.$floor.'/areas', ['name' => 'Terrace'])->assertRedirect();
        $this->post($root.'/floors/'.$floor.'/areas', ['name' => 'Terrace'])->assertSessionHasErrors('name');
        $terrace = (int) DB::table('floor_areas')->where('name', 'Terrace')->value('id');
        $this->assertSame(4, DB::table('plan_items')->where('area_id', $terrace)->count());

        // a table goes into the chosen area; its code is unique inside the branch
        $this->post($root, ['code' => 'R1', 'type' => 'two_seater', 'capacity' => 2, 'shape' => 'round', 'area_id' => $terrace])->assertRedirect();
        $this->assertSame($terrace, (int) DB::table('dining_tables')->where('code', 'R1')->value('area_id'));
        $this->assertNotNull(DB::table('dining_tables')->where('code', 'R1')->value('plan_x'));
        $this->post($root, ['code' => 'R1', 'type' => 'two_seater', 'capacity' => 2, 'area_id' => $area])->assertSessionHasErrors('code');
        $other = $tenant->branches()->create(['name' => 'Second']);
        foreach (['pos', 'tables'] as $code) {
            DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $other->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }
        $owner->branches()->attach($other, ['restaurant_id' => $tenant->id]);
        $this->post($this->root($other), ['code' => 'R1', 'type' => 'two_seater', 'capacity' => 2])->assertRedirect();   // same code in another branch is fine
        $this->assertSame(2, DB::table('dining_tables')->where('code', 'R1')->count());
        // another branch cannot use this branch's area
        $this->post($this->root($other), ['code' => 'R2', 'type' => 'two_seater', 'capacity' => 2, 'area_id' => $terrace])->assertNotFound();

        // moving a table to another area places it there
        $id = (int) DB::table('dining_tables')->where('code', 'T1')->value('id');
        $this->post($root, ['id' => $id, 'code' => 'T1', 'type' => 'four_seater', 'capacity' => 4, 'area_id' => $terrace])->assertRedirect();
        $this->assertSame($terrace, (int) DB::table('dining_tables')->where('id', $id)->value('area_id'));
        $first = DB::table('dining_tables')->where('id', $id)->first();
        $second = DB::table('dining_tables')->where('code', 'R1')->where('branch_id', $branch->id)->first();
        $this->assertFalse($first->plan_x < $second->plan_x + $second->plan_w && $second->plan_x < $first->plan_x + $first->plan_w && $first->plan_y < $second->plan_y + $second->plan_h && $second->plan_y < $first->plan_y + $first->plan_h);

        // removal: only empty areas and floors; a floor keeps one area and the branch keeps one floor
        $this->post($root.'/areas/'.$terrace.'/remove')->assertStatus(409);
        $this->post($root.'/floors/'.$floor.'/remove')->assertStatus(409);
        $this->post($root.'/areas/'.$area.'/remove')->assertStatus(409);   // the only area of its floor
        $this->post($root.'/floors/'.$floor.'/areas', ['name' => 'Spare'])->assertRedirect();
        $spare = (int) DB::table('floor_areas')->where('name', 'Spare')->value('id');
        $this->post($root.'/areas/'.$spare.'/remove')->assertRedirect();
        $this->assertSame(0, DB::table('plan_items')->where('area_id', $spare)->count());
        $this->assertDatabaseMissing('floor_areas', ['id' => $spare]);
    }

    public function test_floor_plan_layout_is_checked_and_restricted_to_table_managers(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $cashier = $this->staff($tenant, $branch, 'cashier');
        $this->table($owner, $branch, 'T1');
        $this->table($owner, $branch, 'T2');
        $root = $this->root($branch);
        $this->as($owner)->get($root)->assertOk();
        $area = (int) DB::table('floor_areas')->value('id');
        $one = (int) DB::table('dining_tables')->where('code', 'T1')->value('id');
        $two = (int) DB::table('dining_tables')->where('code', 'T2')->value('id');
        $walls = DB::table('plan_items')->where('area_id', $area)->get(['kind', 'label', 'x', 'y', 'w', 'h'])->map(fn ($row) => (array) $row)->all();
        $layout = fn (array $tables, ?array $items = null) => ['layout' => json_encode(['tables' => $tables, 'items' => $items ?? $walls])];

        $this->as($owner)->get($root.'?edit=1')->assertOk()->assertSee('floor-plan.js', false)->assertSee('Save layout');
        $this->get($root)->assertDontSee('floor-plan.js', false);

        // a good layout with a bar counter and a door is saved
        $items = [...$walls, ['kind' => 'counter', 'label' => 'Bar counter', 'x' => 15, 'y' => 2, 'w' => 8, 'h' => 2], ['kind' => 'door', 'label' => null, 'x' => 10, 'y' => 15, 'w' => 3, 'h' => 1]];
        $this->post($root.'/areas/'.$area.'/layout', $layout([['id' => $one, 'x' => 5, 'y' => 6, 'w' => 3, 'h' => 3], ['id' => $two, 'x' => 10, 'y' => 6, 'w' => 3, 'h' => 3]], $items))->assertRedirect();
        $this->assertSame(5, (int) DB::table('dining_tables')->where('id', $one)->value('plan_x'));
        $this->assertSame(1, DB::table('plan_items')->where('area_id', $area)->where('kind', 'counter')->count());
        $this->assertSame(1, DB::table('plan_items')->where('area_id', $area)->where('kind', 'door')->count());

        // a table can be made long and narrow (single-side seating)
        $this->post($root.'/areas/'.$area.'/layout', $layout([['id' => $one, 'x' => 5, 'y' => 6, 'w' => 1, 'h' => 5], ['id' => $two, 'x' => 10, 'y' => 6, 'w' => 3, 'h' => 3]], $items))->assertRedirect();
        $this->assertSame([1, 5], [(int) DB::table('dining_tables')->where('id', $one)->value('plan_w'), (int) DB::table('dining_tables')->where('id', $one)->value('plan_h')]);
        $this->post($root.'/areas/'.$area.'/layout', $layout([['id' => $one, 'x' => 5, 'y' => 6, 'w' => 3, 'h' => 3], ['id' => $two, 'x' => 10, 'y' => 6, 'w' => 3, 'h' => 3]], $items))->assertRedirect();

        // overlaps, blocks outside the plan, missing or foreign tables are refused and nothing changes
        $this->post($root.'/areas/'.$area.'/layout', $layout([['id' => $one, 'x' => 5, 'y' => 6, 'w' => 3, 'h' => 3], ['id' => $two, 'x' => 6, 'y' => 7, 'w' => 3, 'h' => 3]], $items))->assertStatus(422);
        $this->post($root.'/areas/'.$area.'/layout', $layout([['id' => $one, 'x' => 0, 'y' => 6, 'w' => 3, 'h' => 3], ['id' => $two, 'x' => 10, 'y' => 6, 'w' => 3, 'h' => 3]], $items))->assertStatus(422);   // on the wall
        $this->post($root.'/areas/'.$area.'/layout', $layout([['id' => $one, 'x' => 24, 'y' => 6, 'w' => 3, 'h' => 3], ['id' => $two, 'x' => 10, 'y' => 6, 'w' => 3, 'h' => 3]], $items))->assertStatus(422);
        $this->post($root.'/areas/'.$area.'/layout', $layout([['id' => $one, 'x' => 5, 'y' => 6, 'w' => 3, 'h' => 3]], $items))->assertStatus(409);   // T2 missing
        $this->post($root.'/areas/'.$area.'/layout', ['layout' => 'not json'])->assertStatus(422);
        $this->assertSame(5, (int) DB::table('dining_tables')->where('id', $one)->value('plan_x'));

        // other tenants' areas do not exist for this staff member; cashiers cannot edit
        [, $foreignBranch, $foreignOwner] = $this->fixture('Other');
        $this->as($foreignOwner)->get($this->root($foreignBranch))->assertOk();
        $foreign = (int) DB::table('floor_areas')->where('branch_id', $foreignBranch->id)->value('id');
        $this->as($owner)->post($root.'/areas/'.$foreign.'/layout', $layout([]))->assertNotFound();
        $this->post($root.'/areas/'.$foreign.'/remove')->assertNotFound();
        $this->as($cashier)->post($root.'/areas/'.$area.'/layout', $layout([]))->assertForbidden();
        $this->post($root.'/floors', ['name' => 'Nope'])->assertForbidden();
        $this->assertSame(0, DB::table('floors')->where('name', 'Nope')->count());
    }

    public function test_seats_decide_the_type_and_the_owner_arranges_seats_around_the_table(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $root = $this->root($branch);
        $this->as($owner)->get($root)->assertOk();
        $this->post($root, ['code' => 'T1', 'capacity' => 2, 'shape' => 'square'])->assertRedirect();   // no type sent: seats decide
        $table = DB::table('dining_tables')->where('code', 'T1')->first();
        $this->assertSame('two_seater', $table->type);
        $this->get($root)->assertSee('2 seats');

        // seats per side must add up to the seats of the table; the default split is half and half
        $area = (int) $table->area_id;
        $walls = DB::table('plan_items')->where('area_id', $area)->get(['kind', 'label', 'x', 'y', 'w', 'h'])->map(fn ($row) => (array) $row)->all();
        $block = ['id' => $table->id, 'x' => 5, 'y' => 5, 'w' => 2, 'h' => 2];
        $save = fn (array $seats) => $this->post($root.'/areas/'.$area.'/layout', ['layout' => json_encode(['tables' => [$block + ['seats' => $seats]], 'items' => $walls])]);
        $save(['top' => 1, 'right' => 1, 'bottom' => 1, 'left' => 0])->assertStatus(422);
        $save(['top' => 1, 'right' => 1])->assertStatus(422);
        $save(['top' => 0, 'right' => 1, 'bottom' => 0, 'left' => 1])->assertRedirect();
        $this->assertSame([0, 1, 0, 1], array_map('intval', [DB::table('dining_tables')->value('seats_top'), DB::table('dining_tables')->value('seats_right'), DB::table('dining_tables')->value('seats_bottom'), DB::table('dining_tables')->value('seats_left')]));
        $this->get($root.'?edit=1')->assertSee('data-l="1"', false)->assertSee('data-r="1"', false);

        // more seats: same spot, bigger block, seats go back to the default split
        $this->post($root, ['id' => $table->id, 'code' => 'T1', 'capacity' => 6, 'shape' => 'square', 'area_id' => $area])->assertRedirect();
        $after = DB::table('dining_tables')->first();
        $this->assertSame('family', $after->type);
        $this->assertSame([5, 5, 4, 3], [(int) $after->plan_x, (int) $after->plan_y, (int) $after->plan_w, (int) $after->plan_h]);
        $this->assertNull($after->seats_top);
    }

    public function test_popup_lists_pending_requests_and_accepts_or_declines_directly(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $cashier = $this->staff($tenant, $branch, 'cashier');
        $waiter = $this->staff($tenant, $branch, 'waiter');
        $product = $this->product($branch, $owner);
        $this->mode($owner, $branch, 'pay_later');
        $token = $this->table($owner, $branch, 'T1');
        $this->guestOrdering($owner, $branch, true);
        $this->guest($token, $product, 2);
        $request = DB::table('guest_requests')->sole();
        $root = $this->root($branch);

        $this->as($waiter)->getJson($root.'/requests/alerts')->assertForbidden();
        $this->post($root.'/requests/'.$request->id.'/take')->assertForbidden();
        $this->as($cashier)->get($root.'/requests')->assertOk();
        $this->getJson($root.'/requests/alerts')->assertOk()->assertJsonPath('requests.0.id', $request->id)->assertJsonPath('requests.0.table', 'T1')
            ->assertJsonPath('requests.0.pay_first', false)->assertJsonPath('requests.0.can_accept', true)->assertJsonPath('requests.0.items.0', '2 × Flat white');
        $this->get($root.'/requests')->assertSee('guest-alerts.js', false)->assertHeader('Content-Security-Policy');

        // accepted straight from the popup: no separate "I checked" step, one order, and a repeat is refused
        $this->post($root.'/requests/'.$request->id.'/take')->assertRedirect();
        $this->assertSame('accepted', DB::table('guest_requests')->value('status'));
        $this->assertNotNull(DB::table('guest_requests')->value('verified_by'));
        $this->assertSame(1, DB::table('pos_orders')->count());
        $this->post($root.'/requests/'.$request->id.'/take')->assertStatus(409);
        $this->getJson($root.'/requests/alerts')->assertJsonCount(0, 'requests');

        // declined from the popup stays on the same page
        $this->guest($token, $product, 1);
        $second = DB::table('guest_requests')->where('status', 'pending')->sole();
        $this->from($root.'/requests')->post($root.'/requests/'.$second->id.'/reject', ['popup' => 1, 'reason' => 'Sold out'])->assertRedirect($root.'/requests');
        $this->assertSame('rejected', DB::table('guest_requests')->where('id', $second->id)->value('status'));
    }

    public function test_popup_for_pay_first_opens_the_payment_window(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $cashier = $this->staff($tenant, $branch, 'cashier');
        $product = $this->product($branch, $owner);
        $token = $this->table($owner, $branch, 'T1');
        $this->guestOrdering($owner, $branch, true);
        $this->guest($token, $product, 1);
        $request = DB::table('guest_requests')->sole();
        $root = $this->root($branch);

        $this->as($cashier)->getJson($root.'/requests/alerts')->assertJsonPath('requests.0.pay_first', true);
        $this->post($root.'/requests/'.$request->id.'/take')->assertRedirect($this->pos($branch).'?guest_request='.$request->id);
        $this->assertSame('pending', DB::table('guest_requests')->value('status'));
        $this->assertSame(0, DB::table('pos_orders')->count());
        $this->get($this->pos($branch).'?guest_request='.$request->id)->assertOk()->assertSee('data-prefill', false);
    }

    public function test_pay_first_request_is_accepted_only_by_the_payment(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $cashier = $this->staff($tenant, $branch, 'cashier');
        $product = $this->product($branch, $owner);
        $token = $this->table($owner, $branch, 'T1');
        $this->guestOrdering($owner, $branch, true);
        $this->guest($token, $product, 1);
        $request = DB::table('guest_requests')->sole();
        $root = $this->root($branch);

        $this->as($cashier)->post($root.'/requests/'.$request->id.'/accept')->assertStatus(409);
        $this->get($this->pos($branch).'?guest_request='.$request->id)->assertStatus(409);   // not verified
        $this->post($root.'/requests/'.$request->id.'/verify')->assertRedirect();
        $this->get($this->pos($branch).'?guest_request='.$request->id)->assertOk()->assertSee('data-prefill', false);
        $this->assertSame(0, DB::table('pos_orders')->count());

        $body = ['action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_first', 'collection_token' => 'T'.Str::random(8), 'guest_request_id' => $request->id, 'expected_total' => '12.50',
            'confirmed' => true, 'method' => 'cash', 'paid_amount' => '12.50', 'lines' => [['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => 1250]]];
        // items that differ from the request are refused
        $this->postJson($this->pos($branch).'/requests', array_replace($body, ['lines' => [['product_id' => $product, 'quantity' => 2, 'unit_price_minor' => 1250]], 'expected_total' => '25.00', 'paid_amount' => '25.00']))->assertStatus(409);
        $this->postJson($this->pos($branch).'/requests', $body)->assertOk();
        $this->postJson($this->pos($branch).'/requests', array_replace($body, ['key' => (string) Str::uuid()]))->assertStatus(409);   // decided already
        $this->assertSame(1, DB::table('pos_orders')->count());
        $this->assertSame('accepted', DB::table('guest_requests')->value('status'));
        $this->assertSame(DB::table('dining_tables')->value('id'), (int) DB::table('pos_orders')->value('table_id'));
    }

    public function test_rejection_is_audited_and_deactivating_a_table_rejects_waiting_requests(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, $owner);
        $token = $this->table($owner, $branch, 'T1');
        $this->guestOrdering($owner, $branch, true);
        $this->guest($token, $product, 1);
        $this->guest($token, $product, 1);
        $first = DB::table('guest_requests')->orderBy('id')->first();
        $root = $this->root($branch);

        $this->as($owner)->post($root.'/requests/'.$first->id.'/reject', ['reason' => 'Out of stock'])->assertRedirect();
        $this->assertDatabaseHas('table_events', ['event' => 'request.rejected']);
        $this->get('/t/'.$token.'/requests/'.$first->request_key)->assertSee('could not accept')->assertDontSee('Out of stock');
        $this->post($root.'/'.$first->table_id.'/status', ['active' => 0])->assertRedirect();
        $this->assertSame(0, DB::table('guest_requests')->where('status', 'pending')->count());
    }

    public function test_one_open_visit_per_table_and_closing_rules(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, $owner);
        $this->mode($owner, $branch, 'pay_later');
        $this->table($owner, $branch, 'T1');
        $tableId = DB::table('dining_tables')->value('id');
        $root = $this->root($branch);

        $this->as($owner)->post($root.'/'.$tableId.'/visit', ['guests' => 2])->assertRedirect();
        $this->post($root.'/'.$tableId.'/visit', ['guests' => 2])->assertStatus(409);
        $this->post($root.'/'.$tableId.'/status', ['active' => 0])->assertStatus(409);   // open visit
        $this->post($this->pos($branch).'/manage/settings', ['mode' => 'pay_first', 'cutoff' => '00:00'])->assertSessionHasErrors();
        $visit = DB::table('table_visits')->sole();

        $this->postJson($this->pos($branch).'/requests', ['action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_later', 'table_visit_id' => $visit->id,
            'expected_total' => '12.50', 'lines' => [['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => 1250]]])->assertOk();
        $this->post($root.'/visits/'.$visit->id.'/close')->assertStatus(409);   // unpaid order
        $bill = DB::table('pos_bills')->value('id');
        $this->postJson($this->pos($branch).'/requests', ['action' => 'void', 'key' => (string) Str::uuid(), 'bill_id' => $bill, 'reason' => 'Walked out'])->assertOk();
        $this->assertSame('closed', DB::table('table_visits')->value('status'));
        $this->post($root.'/'.$tableId.'/visit', ['guests' => 2])->assertRedirect();   // the table can be used again
        $this->assertSame(2, DB::table('table_visits')->count());
    }

    public function test_waiters_serve_only_their_tables_and_never_settle_unless_granted(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $waiter = $this->staff($tenant, $branch, 'waiter');
        $second = $this->staff($tenant, $branch, 'waiter', 'second');
        $product = $this->product($branch, $owner);
        $this->mode($owner, $branch, 'pay_later');
        $this->table($owner, $branch, 'T1');
        $this->table($owner, $branch, 'T2');
        $root = $this->root($branch);
        [$t1, $t2] = DB::table('dining_tables')->orderBy('id')->pluck('id')->all();

        $this->as($owner)->post($root.'/'.$t1.'/visit', [])->assertRedirect();
        $this->post($root.'/'.$t2.'/visit', [])->assertRedirect();
        [$v1, $v2] = DB::table('table_visits')->orderBy('id')->pluck('id')->all();
        $this->post($root.'/visits/'.$v1.'/waiter', ['waiter_id' => $waiter->id])->assertRedirect();
        $this->post($root.'/visits/'.$v1.'/waiter', ['waiter_id' => $owner->id])->assertStatus(422);   // not a waiter
        $this->assertSame(1, DB::table('table_visit_waiters')->whereNull('ended_at')->count());

        $line = fn ($visit) => ['action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_later', 'table_visit_id' => $visit,
            'expected_total' => '12.50', 'lines' => [['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => 1250]]];

        $this->as($waiter)->get($root)->assertOk()->assertSee('Table T1')->assertSee('Take an order');
        $this->get($this->pos($branch).'?table_visit='.$v1)->assertOk();
        $this->get($this->pos($branch))->assertForbidden();
        $this->get($this->pos($branch).'/history')->assertForbidden();
        $this->postJson($this->pos($branch).'/requests', $line($v1))->assertOk();
        $this->postJson($this->pos($branch).'/requests', $line($v2))->assertForbidden();                 // not their table
        $this->get($this->pos($branch).'?table_visit='.$v2)->assertForbidden();
        $this->postJson($this->pos($branch).'/requests', array_replace($line($v1), ['discount' => '1.00', 'expected_total' => '11.50']))->assertForbidden();
        $bill = DB::table('pos_bills')->value('id');
        foreach (['settle', 'void', 'cancel'] as $action) {
            $this->postJson($this->pos($branch).'/requests', ['action' => $action, 'key' => (string) Str::uuid(), 'bill_id' => $bill, 'order_id' => 1, 'reason' => 'x', 'confirmed' => true, 'method' => 'cash', 'paid_amount' => '12.50'])->assertForbidden();
        }
        $this->assertSame('open', DB::table('pos_bills')->value('status'));

        // another waiter can claim a free table but not a served one; claiming T2 then lets them order there
        $this->as($second)->post($root.'/visits/'.$v1.'/claim')->assertStatus(409);
        $this->post($root.'/visits/'.$v2.'/claim')->assertRedirect();
        $this->postJson($this->pos($branch).'/requests', $line($v2))->assertOk();
        $this->as($owner)->post($root.'/visits/'.$v2.'/waiter', ['waiter_id' => $waiter->id])->assertRedirect();
        $this->as($second)->postJson($this->pos($branch).'/requests', $line($v2))->assertForbidden();   // reassigned
        $this->assertGreaterThanOrEqual(3, DB::table('table_visit_waiters')->count());

        // the owner can grant a waiter settlement, per restaurant
        $this->as($owner)->post($this->pos($branch).'/manage/permissions', ['allow' => ['manager' => array_keys(Permissions::ACTIONS), 'waiter' => ['tables.order', 'pos.settle']]])->assertRedirect();
        $this->as($waiter)->postJson($this->pos($branch).'/requests', ['action' => 'settle', 'key' => (string) Str::uuid(), 'bill_id' => $bill, 'confirmed' => true, 'method' => 'cash', 'paid_amount' => '12.50'])->assertOk();
        $this->assertSame('closed', DB::table('table_visits')->where('id', $v1)->value('status'));
    }

    public function test_tables_are_isolated_and_revocation_stops_staff_access(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        [$other, $otherBranch, $otherOwner] = $this->fixture('Other');
        $cashier = $this->staff($tenant, $branch, 'cashier');
        $this->mode($owner, $branch, 'pay_later');
        $this->table($owner, $branch, 'T1');
        $tableId = DB::table('dining_tables')->value('id');

        $this->as($otherOwner)->get($this->root($branch))->assertNotFound();
        $this->post($this->root($otherBranch).'/'.$tableId.'/visit', [])->assertNotFound();
        $this->post($this->root($otherBranch).'/visits/1/close')->assertNotFound();

        // cashiers run the floor but cannot manage tables or QR codes
        $this->as($cashier)->get($this->root($branch))->assertOk()->assertDontSee('Edit table');
        $this->post($this->root($branch), ['code' => 'X', 'type' => 'single', 'capacity' => 1])->assertForbidden();
        $this->post($this->root($branch).'/guest-ordering', ['enabled' => 1])->assertForbidden();
        $this->get($this->root($branch).'/qr.pdf')->assertForbidden();

        // modules revoked: staff are locked out as well
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('tables'))->update(['is_enabled' => false]);
        $this->as($owner)->get($this->root($branch))->assertForbidden();
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('tables'))->update(['is_enabled' => true]);
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('pos'))->update(['is_enabled' => false]);
        $this->as($owner)->get($this->root($branch))->assertForbidden();
    }

    public function test_concurrent_accepts_of_the_same_request_create_one_order(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $a = $this->staff($tenant, $branch, 'cashier');
        $product = $this->product($branch, $owner);
        $this->mode($owner, $branch, 'pay_later');
        $token = $this->table($owner, $branch, 'T1');
        $this->guestOrdering($owner, $branch, true);
        $this->guest($token, $product, 1);
        $request = DB::table('guest_requests')->sole();
        $root = $this->root($branch);

        $this->as($a)->post($root.'/requests/'.$request->id.'/verify')->assertRedirect();
        $this->post($root.'/requests/'.$request->id.'/accept')->assertRedirect();
        $this->as($owner)->post($root.'/requests/'.$request->id.'/accept')->assertStatus(409);
        $this->assertSame(1, DB::table('pos_orders')->count());
        $this->assertSame(1, DB::table('pos_bills')->count());
    }

    // ---------------------------------------------------------------- helpers

    private function guest(string $token, int $product, int $quantity): void
    {
        $this->flushSession();
        $this->post('/t/'.$token.'/requests', ['key' => (string) Str::uuid(), 'items' => [$product => ['quantity' => $quantity]]])->assertRedirect();
        $this->flushSession();
    }

    private function table(Staff $owner, Branch $branch, string $code): string
    {
        $this->as($owner)->post($this->root($branch), ['code' => $code, 'type' => 'four_seater', 'capacity' => 4])->assertRedirect();

        return DB::table('dining_tables')->where('restaurant_id', $branch->restaurant_id)->where('code', $code)->value('public_token');
    }

    private function guestOrdering(Staff $owner, Branch $branch, bool $on): void
    {
        $this->as($owner)->post($this->root($branch).'/guest-ordering', ['enabled' => $on ? 1 : 0])->assertRedirect();
        $this->flushSession();
        $this->app['auth']->forgetGuards();
    }

    private function mode(Staff $owner, Branch $branch, string $mode): void
    {
        $this->as($owner)->post($this->pos($branch).'/manage/settings', ['mode' => $mode, 'cutoff' => '00:00', 'methods' => ['cash']])->assertRedirect();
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

    private function fixture(string $name = 'Bistro'): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        foreach (['pos', 'tables'] as $code) {
            DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
            DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }

        return [$tenant, $branch, $this->staff($tenant, $branch, 'owner')];
    }

    private static ?string $hash = null;

    private function staff(Restaurant $tenant, Branch $branch, string $role, string $name = ''): Staff
    {
        $staff = $tenant->staff()->make(['name' => ucfirst($role).$name, 'email' => $role.$name.'@'.strtolower($tenant->name).'.test', 'password' => self::$hash ??= Hash::make('unused-secret')]);
        $staff->forceFill(['role' => $role])->save();
        $staff->branches()->attach($branch, ['restaurant_id' => $tenant->id]);

        return $staff->refresh();
    }

    private function root(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/tables';
    }

    private function pos(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/pos';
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
