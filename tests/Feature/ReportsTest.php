<?php

namespace Tests\Feature;

use App\Domain\Pos\Counter;
use App\Domain\Pos\Permissions;
use App\Domain\Reports\CashCheck;
use App\Domain\Reports\Closing;
use App\Domain\Reports\Export;
use App\Domain\Reports\ItemsSold;
use App\Domain\Reports\Period;
use App\Domain\Reports\Sales;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 4: sales dashboard, expenses, profit and loss, cash closing and Excel exports. */
class ReportsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_periods_use_dhaka_business_days_a_saturday_week_and_the_branch_cutoff(): void
    {
        Carbon::setTestNow('2026-12-16 21:30:00');   // Wed 17 Dec 03:30 in Dhaka
        $this->assertSame(['2026-12-17', '2026-12-17'], array_slice(Period::resolve('today', null, null, '00:00'), 0, 2));
        $this->assertSame(['2026-12-16', '2026-12-16'], array_slice(Period::resolve('today', null, null, '04:00'), 0, 2));   // before the 04:00 start
        $this->assertSame(['2026-12-16', '2026-12-16'], array_slice(Period::resolve('yesterday', null, null, '00:00'), 0, 2));
        $this->assertSame(['2026-12-12', '2026-12-17'], array_slice(Period::resolve('week', null, null, '00:00'), 0, 2));          // Saturday start
        $this->assertSame(['2026-12-05', '2026-12-11'], array_slice(Period::resolve('last_week', null, null, '00:00'), 0, 2));
        $this->assertSame(['2026-12-01', '2026-12-17'], array_slice(Period::resolve('month', null, null, '00:00'), 0, 2));
        $this->assertSame('2026-12-16', Period::businessDate('2026-12-16 21:30:00', '04:00'));
        $this->assertSame('2026-12-17', Period::businessDate('2026-12-16 21:30:00', '00:00'));
        $this->expectException(ValidationException::class);
        Period::resolve(null, '2026-12-10', '2026-12-01', '00:00');
    }

    public function test_dashboard_counts_paid_sales_once_and_leaves_out_voids_unpaid_and_other_restaurants(): void
    {
        Carbon::setTestNow('2026-12-17 08:30:00');   // 14:30 in Dhaka
        [$tenant, $branch, $owner] = $this->fixture();
        [$other, $otherBranch, $otherOwner] = $this->fixture('Other');
        $product = $this->product($branch, $owner);
        $otherProduct = $this->product($otherBranch, $otherOwner);
        $this->as($otherOwner)->postJson($this->pos($otherBranch).'/requests', $this->first($otherProduct))->assertOk();

        $this->as($owner);
        $this->postJson($this->pos($branch).'/requests', $this->first($product, ['discount' => '2.50', 'expected_total' => '10.00', 'paid_amount' => '10.00']))->assertOk();   // sold, 10.00
        $this->postJson($this->pos($branch).'/requests', $this->first($product, ['quantity' => 2, 'expected_total' => '25.00', 'paid_amount' => '25.00']))->assertOk();       // sold, 25.00
        $refunded = DB::table('pos_bills')->orderByDesc('id')->value('id');
        $this->postJson($this->pos($branch).'/requests', ['action' => 'refund', 'key' => (string) Str::uuid(), 'bill_id' => $refunded, 'reason' => 'x', 'confirmed' => true, 'method' => 'cash'])->assertOk();
        $this->settings($owner, $branch, ['mode' => 'pay_later']);
        $this->postJson($this->pos($branch).'/requests', $this->later($product))->assertOk();                                      // unpaid
        $voided = $this->postJson($this->pos($branch).'/requests', $this->later($product))->assertOk();
        $unpaid = DB::table('pos_bills')->where('status', 'open')->orderBy('id')->pluck('id')->all();
        $this->postJson($this->pos($branch).'/requests', ['action' => 'void', 'key' => (string) Str::uuid(), 'bill_id' => $unpaid[1], 'reason' => 'x'])->assertOk();

        $page = $this->get($this->reports($branch))->assertOk();
        $page->assertSee('Settled sales')->assertSee('35.00')->assertSee('Net sales after refunds')->assertSee('10.00')->assertSee('Sales details')->assertSee('Sales by order type');   // gross 35.00, refunds 25.00, net 10.00
        $summary = (new Sales($tenant->id, true, [['id' => $branch->id, 'name' => 'Main', 'cutoff' => '00:00']]))->summary('2026-12-17', '2026-12-17');
        $this->assertSame(3500, $summary['gross']);
        $this->assertSame(2500, $summary['refunds']);
        $this->assertSame(1000, $summary['net']);
        $this->assertSame(3750, $summary['subtotal']);   // before the 2.50 discount, with no taxes configured
        $this->assertSame(250, $summary['discount']);
        $this->assertSame(2, $summary['orders']);
        $this->assertSame(3, $summary['items']);
        $this->assertSame(1750, $summary['average']);
        $this->assertSame(3500, $summary['hours'][14]);
        $this->assertSame([['name' => 'Flat white', 'category' => 'Coffee', 'quantity' => 3, 'comp' => 0, 'amount' => 3750, 'deleted' => false]], $summary['top']);
        $page->assertSee('14:00–14:59')->assertSee('Top Selling Items')->assertSee('3 sold')->assertSee('Payment Breakdown')->assertSee('Order Status')->assertDontSee('Sales trend')->assertDontSee('Excel: whole month')->assertSee('Custom dates')->assertSee('name="range"', false);
        $this->assertSame(['preparing' => 2, 'ready' => 0, 'delivered' => 0], (new Sales($tenant->id, true, [['id' => $branch->id, 'name' => 'Main', 'cutoff' => '00:00']]))->orderStatus('2026-12-17', '2026-12-17'));
        $this->get($this->reports($branch))->assertHeader('Content-Security-Policy');
        $this->assertSame(['cash' => 3500], (new Sales($tenant->id, true, [['id' => $branch->id, 'name' => 'Main', 'cutoff' => '00:00']]))->paymentMix('2026-12-17', '2026-12-17'));

        // other days and ranges
        $this->get($this->reports($branch).'?range=yesterday')->assertOk()->assertSee('No sales in this period');
        $this->get($this->reports($branch).'?from=2026-12-01&to=2026-12-31')->assertOk()->assertSee('35.00');
        $this->get($this->reports($branch).'?from=2026-12-20&to=2026-12-01')->assertSessionHasErrors('from');
        $this->get($this->reports($branch).'?range=bogus')->assertSessionHasErrors('range');
        $this->assertStringContainsString('no-store', $this->get($this->reports($branch))->headers->get('Cache-Control'));
    }

    public function test_sandbox_sales_never_mix_with_production_reports(): void
    {
        Carbon::setTestNow('2026-12-17 08:30:00');
        [$tenant, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, $owner);
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->first($product))->assertOk();
        DB::table('pos_bills')->update(['simulated' => true]);   // such a bill was made while the account was a trial
        $this->get($this->reports($branch))->assertOk()->assertSee('No sales in this period');
        DB::table('restaurants')->where('id', $tenant->id)->update(['tenant_type' => 'trial', 'access_expires_at' => now()->addDay()]);
        $this->as($owner->refresh())->get($this->reports($branch))->assertOk()->assertSee('Sandbox')->assertSee('12.50');
    }

    public function test_mark_paid_payment_dates_categories_and_staff_limits(): void
    {
        Carbon::setTestNow('2026-12-17 08:30:00');
        [$tenant, $branch, $owner] = $this->fixture();
        $manager = $this->staff($tenant, $branch, 'manager');
        $url = $this->reports($branch).'/expenses';
        $base = fn (array $x) => array_merge(['key' => (string) Str::uuid(), 'expense_date' => '2026-12-17', 'category' => 'Utilities', 'description' => 'Electricity', 'amount' => '100.00', 'paid' => '40.00', 'method' => 'cash'], $x);
        $make = fn (array $x = []) => $base($x);

        // add: 40 of 100 paid in cash from the till, shown with its status and balance
        $this->as($manager)->get($url.'?range=today')->assertOk()->assertSee('Add expense')->assertSee('Total expense');
        $this->post($url, $make())->assertRedirect();
        $id = (int) DB::table('expenses')->value('id');
        $this->assertSame(4000, (int) DB::table('drawer_movements')->sum('amount_minor'));
        $this->get($url.'?range=today')->assertSee('Partially paid');

        // Mark Paid posts only the remainder, once; a retry (settled) changes nothing
        $this->post($url.'/'.$id.'/pay', ['method' => 'cash'])->assertRedirect();
        $this->post($url.'/'.$id.'/pay', ['method' => 'cash'])->assertRedirect();
        $this->assertSame(10000, (int) DB::table('expenses')->value('paid_minor'));
        $this->assertSame(10000, (int) DB::table('drawer_movements')->where('direction', 'out')->sum('amount_minor'));
        $this->assertSame(2, DB::table('drawer_movements')->count());

        // staff work on today only, and cannot edit, delete or add categories
        $this->post($url, $make(['description' => 'Old', 'expense_date' => '2026-12-10']))->assertSessionHasErrors('expense_date');
        $this->post($url.'/'.$id.'/update', ['expense_date' => '2026-12-17', 'category' => 'Rent', 'description' => 'x', 'amount' => '1', 'paid' => '1'])->assertForbidden();
        $this->post($url.'/'.$id.'/delete')->assertForbidden();
        $this->post($url.'/categories', ['category_name' => 'Gas'])->assertForbidden();

        // the owner adds a category (no duplicates), then uses it; a category change moves no money
        $this->as($owner)->post($url.'/categories', ['category_name' => 'Gas'])->assertRedirect();
        $this->post($url.'/categories', ['category_name' => 'gas'])->assertSessionHasErrors('category_name');
        $this->post($url, $make(['description' => 'Gas bottle', 'category' => 'Gas', 'paid' => '0']))->assertRedirect();
        $gas = (int) DB::table('expenses')->where('description', 'Gas bottle')->value('id');
        $moves = DB::table('drawer_movements')->count();
        $this->post($url.'/'.$gas.'/update', ['expense_date' => '2026-12-17', 'category' => 'Utilities', 'description' => 'Gas bottle', 'amount' => '100.00', 'paid' => '0'])->assertRedirect();
        $this->assertSame($moves, DB::table('drawer_movements')->count());
        $page = $this->get($url.'?range=today')->assertOk()->assertSee('Gas');
        $this->assertSame(20000, (int) DB::table('expenses')->sum('amount_minor'));   // by-category totals reconcile with the total card

        // a stale edit form is refused; a correct one works without any reason
        $this->post($url.'/'.$gas.'/update', ['version' => 1, 'expense_date' => '2026-12-17', 'category' => 'Utilities', 'description' => 'Gas bottle', 'amount' => '100.00', 'paid' => '0'])->assertSessionHasErrors('version');

        // the owner back-dates a payment: the cash leaves the till on that day, not today; a closed day refuses it
        $this->post($url.'/'.$gas.'/update', ['expense_date' => '2026-12-15', 'payment_date' => '2026-12-16', 'category' => 'Utilities', 'description' => 'Gas bottle', 'amount' => '100.00', 'paid' => '30.00', 'version' => (int) DB::table('expenses')->where('id', $gas)->value('version')])->assertRedirect();
        $movement = DB::table('drawer_movements')->where('expense_id', $gas)->sole();
        [$start, $end] = Period::window('2026-12-16', '2026-12-16', '00:00');
        $this->assertTrue((string) $movement->created_at >= $start && (string) $movement->created_at < $end);   // counted on the payment date, not today
        $this->post($url.'/'.$gas.'/update', ['expense_date' => '2026-12-15', 'payment_date' => '2026-12-18', 'category' => 'Utilities', 'description' => 'Gas bottle', 'amount' => '100.00', 'paid' => '40.00'])->assertSessionHasErrors('payment_date');   // future
        $this->post($this->reports($branch).'/cash', ['date' => '2026-12-16', 'shift' => 0, 'op' => (string) Str::uuid(), 'revision' => 0, 'counts' => ['1000' => 1], 'explanation' => 'x'])->assertRedirect();
        $this->post($this->reports($branch).'/cash/close', ['date' => '2026-12-16', 'shift' => 0])->assertRedirect();
        $this->post($url.'/'.$gas.'/update', ['expense_date' => '2026-12-15', 'payment_date' => '2026-12-16', 'category' => 'Utilities', 'description' => 'Gas bottle', 'amount' => '100.00', 'paid' => '50.00'])->assertStatus(409);

    }

    public function test_expenses_are_recorded_once_edited_only_by_the_owner_and_shape_the_profit(): void
    {
        Carbon::setTestNow('2026-12-17 08:30:00');
        [$tenant, $branch, $owner] = $this->fixture();
        $manager = $this->staff($tenant, $branch, 'manager');
        $product = $this->product($branch, $owner);
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->first($product, ['quantity' => 4, 'expected_total' => '50.00', 'paid_amount' => '50.00']))->assertOk();

        $key = (string) Str::uuid();
        $body = ['key' => $key, 'expense_date' => '2026-12-17', 'category' => 'Ingredients', 'description' => 'Milk', 'amount' => '20.00', 'paid' => '5.00'];
        $this->as($manager)->post($this->reports($branch).'/expenses', $body)->assertRedirect();
        $this->post($this->reports($branch).'/expenses', $body)->assertRedirect();                                                         // same form again
        $this->post($this->reports($branch).'/expenses', ['key' => (string) Str::uuid()] + $body)->assertSessionHasErrors('description');  // duplicate
        $this->post($this->reports($branch).'/expenses', ['key' => (string) Str::uuid(), 'expense_date' => '2026-12-17', 'category' => 'Bogus', 'description' => 'x', 'amount' => '1'])->assertSessionHasErrors('category');
        $this->post($this->reports($branch).'/expenses', ['key' => (string) Str::uuid(), 'expense_date' => '2026-12-17', 'category' => 'Rent', 'description' => 'x', 'amount' => '1', 'paid' => '2'])->assertSessionHasErrors('paid');
        $this->post($this->reports($branch).'/expenses', ['key' => (string) Str::uuid(), 'expense_date' => '2027-01-01', 'category' => 'Rent', 'description' => 'x', 'amount' => '1'])->assertSessionHasErrors('expense_date');
        $this->assertSame(1, DB::table('expenses')->count());
        $expense = DB::table('expenses')->sole();

        // the unpaid part still counts: profit = 50.00 - 20.00
        $this->get($this->reports($branch).'/pnl?range=today')->assertOk()->assertSee('30.00');
        $this->get($this->reports($branch).'/expenses?range=today')->assertSee('Total unpaid')->assertSee('15.00')->assertSee('Partially paid');

        $change = ['expense_date' => '2026-12-17', 'category' => 'Ingredients', 'description' => 'Milk and eggs', 'amount' => '25.00', 'paid' => '25.00'];
        $this->post($this->reports($branch).'/expenses/'.$expense->id.'/update', $change)->assertForbidden();
        $this->post($this->reports($branch).'/expenses/'.$expense->id.'/void', ['reason' => 'x'])->assertForbidden();
        $this->as($owner);
        $this->post($this->reports($branch).'/expenses/'.$expense->id.'/update', $change)->assertRedirect();
        $this->assertSame(2500, (int) DB::table('expenses')->value('amount_minor'));
        $event = DB::table('expense_events')->where('event', 'edited')->sole();
        $this->assertSame(2000, json_decode($event->before, true)['amount_minor']);
        $this->assertSame(2500, json_decode($event->after, true)['amount_minor']);
        $this->assertNull($event->reason);   // no reason is asked for an edit
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'expense.edited']);

        $this->post($this->reports($branch).'/expenses/'.$expense->id.'/void', ['reason' => 'Wrong branch'])->assertRedirect();
        $this->get($this->reports($branch).'/pnl?range=today')->assertSee('50.00');
        $this->post($this->reports($branch).'/expenses/'.$expense->id.'/update', $change)->assertStatus(409);
        $this->assertSame(1, DB::table('expenses')->count());   // nothing is ever deleted
        // a voided expense can be recorded again correctly
        $this->post($this->reports($branch).'/expenses', ['key' => (string) Str::uuid(), 'expense_date' => '2026-12-17', 'category' => 'Ingredients', 'description' => 'Milk', 'amount' => '20.00'])->assertRedirect();
    }

    public function test_cash_checking_saves_drafts_fixes_expected_cash_and_reopening_is_owner_only(): void
    {
        Carbon::setTestNow('2026-12-17 08:30:00');
        [$tenant, $branch, $owner] = $this->fixture();
        $manager = $this->staff($tenant, $branch, 'manager');
        $product = $this->product($branch, $owner);
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->first($product, ['quantity' => 4, 'expected_total' => '50.00', 'paid_amount' => '50.00']))->assertOk();
        $root = $this->reports($branch).'/cash';

        $draft = ['date' => '2026-12-17', 'shift' => 0, 'op' => (string) Str::uuid(), 'revision' => 0, 'starting' => '10.00', 'counts' => ['50' => 1, '10' => 1], 'explanation' => ''];
        $this->as($manager)->get($root)->assertOk()->assertSee('Cash Drawer Counting')->assertSee('Daily reports');
        $this->post($root, $draft)->assertRedirect();
        $row = DB::table('daily_cash_checks')->sole();
        $this->assertSame(1000, (int) $row->starting_minor);
        $this->assertSame(1, (int) $row->revision);
        $this->post($root, $draft)->assertRedirect();                          // same op: a repeated tap changes nothing
        $this->assertSame(1, (int) DB::table('daily_cash_checks')->value('revision'));
        $this->post($root, ['op' => (string) Str::uuid()] + $draft)->assertStatus(409);   // stale revision
        $this->post($root.'/close', ['date' => '2026-12-17', 'shift' => 0])->assertRedirect();
        $closed = DB::table('daily_cash_checks')->sole();
        $this->assertSame('closed', $closed->status);
        $this->assertSame(6000, (int) json_decode($closed->snapshot, true)['expected']);   // starting 10.00 + net sales 50.00
        $this->assertSame(0, (int) json_decode($closed->snapshot, true)['difference']);

        $this->post($root, ['op' => (string) Str::uuid(), 'revision' => 2] + $draft)->assertStatus(409);   // closed days do not take edits
        $this->post($root.'/reopen', ['date' => '2026-12-17', 'shift' => 0, 'reason' => 'miscount'])->assertForbidden();
        $this->as($owner)->post($root.'/reopen', ['date' => '2026-12-17', 'shift' => 0, 'reason' => 'miscount'])->assertRedirect();
        $this->assertSame('draft', DB::table('daily_cash_checks')->value('status'));
        $this->assertSame(1, (int) DB::table('daily_cash_checks')->value('reopened_count'));
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'cash.reopened']);
        $this->post($root, ['date' => '2099-01-01'] + $draft)->assertStatus(422);   // not the future
        $this->assertSame(1, DB::table('daily_cash_checks')->count());
    }

    public function test_cash_checking_expected_cash_rules_tolerance_and_explanations(): void
    {
        Carbon::setTestNow('2026-12-17 08:30:00');
        [$tenant, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, $owner);
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->first($product, ['quantity' => 4, 'expected_total' => '50.00', 'paid_amount' => '50.00']))->assertOk();
        $expense = ['category' => 'Ingredients', 'amount' => '20.00', 'paid' => '20.00', 'method' => 'cash', 'expense_date' => '2026-12-17'];
        $this->post($this->reports($branch).'/expenses', ['key' => (string) Str::uuid(), 'description' => 'Milk'] + $expense)->assertRedirect();
        $this->post($this->reports($branch).'/expenses', ['key' => (string) Str::uuid(), 'description' => 'Bank rent', 'method' => 'bank'] + $expense)->assertRedirect();
        $root = $this->reports($branch).'/cash';
        $base = ['date' => '2026-12-17', 'shift' => 0, 'starting' => '10.00', 'bank' => '5.00', 'savings' => '5.00'];
        // expected = 10 + 50 - 20 (cash expense only) - 5 bank POS - 5 savings = 30.00

        $report = CashCheck::report($this->counterFor($owner, $branch), '2026-12-17', 0);
        $this->assertSame(5000, $report['sales']);
        $this->assertSame(2000, $report['paid']);
        $this->assertSame(['Today\'s Expense'], array_column($report['expenses'], 'type'));

        // nothing counted yet is not a zero count, and cannot be closed
        $this->post($root, ['op' => (string) Str::uuid(), 'revision' => 0] + $base)->assertRedirect();
        $this->assertSame(3000, CashCheck::report($this->counterFor($owner, $branch), '2026-12-17', 0)['expected']);
        $this->assertNull(CashCheck::report($this->counterFor($owner, $branch), '2026-12-17', 0)['difference']);
        $this->post($root.'/close', ['date' => '2026-12-17', 'shift' => 0])->assertSessionHasErrors();
        $this->assertSame('draft', DB::table('daily_cash_checks')->value('status'));

        // within tolerance (1.00 short of 30.00, tolerance 100.00): closes without an explanation
        $this->post($root, ['op' => (string) Str::uuid(), 'revision' => 1, 'counts' => ['20' => 1, '5' => 1, '2' => 2]] + $base)->assertRedirect();
        $this->assertSame('tolerance', CashCheck::report($this->counterFor($owner, $branch), '2026-12-17', 0)['band']);

        // beyond tolerance: needs an explanation
        DB::table('branches')->where('id', $branch->id)->update(['cash_tolerance_minor' => 50]);
        $this->post($root.'/close', ['date' => '2026-12-17', 'shift' => 0])->assertSessionHasErrors('explanation');
        $this->post($root, ['op' => (string) Str::uuid(), 'revision' => 2, 'counts' => ['20' => 1, '5' => 1, '2' => 2], 'explanation' => 'Change given to a customer'] + $base)->assertRedirect();
        $this->post($root.'/close', ['date' => '2026-12-17', 'shift' => 0])->assertRedirect();
        $this->assertSame('closed', DB::table('daily_cash_checks')->value('status'));
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'cash.closed']);
        // a closed day is locked for expenses of that day
        $milk = DB::table('expenses')->where('description', 'Milk')->value('id');
        $this->post($this->reports($branch).'/expenses/'.$milk.'/delete')->assertStatus(409);
    }

    public function test_cash_checking_shifts_are_validated_and_split_the_day(): void
    {
        Carbon::setTestNow('2026-12-17 08:30:00');   // 14:30 in Dhaka
        [$tenant, $branch, $owner] = $this->fixture();
        $product = $this->product($branch, $owner);
        $this->as($owner);
        $settings = fn (array $extra) => $this->post($this->pos($branch).'/manage/settings', $extra + ['mode' => 'pay_first', 'cutoff' => '00:00', 'methods' => ['cash'], 'cash_settings' => 1]);
        $settings(['shifts_enabled' => 1, 'shift_name' => ['Day', 'Night'], 'shift_start' => ['06:00', '10:00'], 'shift_end' => ['12:00', '23:00']])->assertSessionHasErrors('shift_name');   // 06-12 and 10-23 overlap
        $settings(['shifts_enabled' => 1, 'shift_name' => ['Day'], 'shift_start' => ['06:00'], 'shift_end' => ['12:00']])->assertSessionHasErrors('shift_name');                        // one shift is not shifts
        $this->assertFalse((bool) DB::table('branches')->where('id', $branch->id)->value('shifts_enabled'));
        $settings(['shifts_enabled' => 1, 'cash_tolerance' => '100.00', 'shift_name' => ['Morning', 'Evening'], 'shift_start' => ['06:00', '12:00'], 'shift_end' => ['12:00', '23:00']])->assertRedirect();
        $this->assertTrue((bool) DB::table('branches')->where('id', $branch->id)->value('shifts_enabled'));

        $this->postJson($this->pos($branch).'/requests', $this->first($product, ['quantity' => 4, 'expected_total' => '50.00', 'paid_amount' => '50.00']))->assertOk();   // 14:30 = Evening
        $counter = $this->counterFor($owner, $branch);
        $this->assertSame(0, CashCheck::report($counter, '2026-12-17', 1)['sales']);
        $this->assertSame(5000, CashCheck::report($counter, '2026-12-17', 2)['sales']);
        $this->get($this->reports($branch).'/cash?shift=2')->assertOk()->assertSee('Evening')->assertSee('Morning');
        $this->post($this->reports($branch).'/cash', ['date' => '2026-12-17', 'shift' => 0, 'op' => (string) Str::uuid(), 'revision' => 0])->assertStatus(422);   // whole day is not a shift day
        $this->post($this->reports($branch).'/cash', ['date' => '2026-12-17', 'shift' => 2, 'op' => (string) Str::uuid(), 'revision' => 0, 'counts' => ['50' => 1]])->assertRedirect();
        $this->get($this->reports($branch).'/daily')->assertOk()->assertSee('Morning shift')->assertSee('Evening shift');
    }

    public function test_daily_report_csv_is_escaped_permissioned_and_isolated(): void
    {
        Carbon::setTestNow('2026-12-17 08:30:00');
        [$tenant, $branch, $owner] = $this->fixture();
        [$otherTenant, $otherBranch, $otherOwner] = $this->fixture('Other');
        $this->as($owner)->post($this->reports($branch).'/expenses', ['key' => (string) Str::uuid(), 'expense_date' => '2026-12-17', 'category' => 'Ingredients', 'description' => '=HYPERLINK("x")', 'amount' => '20.00', 'paid' => '20.00', 'method' => 'cash'])->assertRedirect();
        $this->as($otherOwner)->post($this->reports($otherBranch).'/expenses', ['key' => (string) Str::uuid(), 'expense_date' => '2026-12-17', 'category' => 'Ingredients', 'description' => 'Secret beans', 'amount' => '9.00', 'paid' => '9.00', 'method' => 'cash'])->assertRedirect();
        $this->as($owner);
        $csv = $this->get($this->reports($branch).'/daily.csv?date=2026-12-17')->assertOk()->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('Secret beans', $csv);
        $page = $this->get($this->reports($branch).'/daily?date=2026-12-17')->assertOk();
        $this->assertStringContainsString("script-src 'self'", $page->headers->get('Content-Security-Policy'));
        $this->as($this->staff($tenant, $branch, 'cashier'))->get($this->reports($branch).'/daily')->assertForbidden();
        $this->as($owner)->get($this->reports($otherBranch).'/daily')->assertNotFound();
    }

    public function test_sidebar_groups_replace_the_pill_tabs_and_follow_role(): void
    {
        Carbon::setTestNow('2026-12-17 08:30:00');
        [$tenant, $branch, $owner] = $this->fixture();
        $page = $this->as($owner)->get($this->reports($branch).'/cash?date=2026-12-17')->assertOk();
        $page->assertDontSee('class="pos-nav"', false)->assertDontSee('Reports workspace');
        $page->assertSeeInOrder(['Dashboard', 'New sale', 'Active orders', 'Order history', 'Expenses', 'Service', 'Cash checking', 'Reports']);
        $page->assertSeeInOrder(['Cash checking', 'Check cash', 'Daily reports']);
        $page->assertSee('Complimentary items')->assertDontSee('Free items');
        $this->as($this->staff($tenant, $branch, 'cashier'))->get($this->pos($branch))->assertDontSee('Complimentary items')->assertDontSee('Cash checking');
    }

    public function test_date_row_ready_range_wins_and_custom_dates_apply(): void
    {
        Carbon::setTestNow('2026-12-17 08:30:00');
        [$tenant, $branch, $owner] = $this->fixture();
        $this->as($owner);
        // the row always sends its dates: a ready-made range ignores them, "Custom dates" uses them
        $this->get($this->reports($branch).'?range=yesterday&from=2026-12-01&to=2026-12-17')->assertOk()->assertSee('Showing')->assertSee('2026-12-16 to 2026-12-16');
        $this->get($this->reports($branch).'?range=custom&from=2026-12-01&to=2026-12-10')->assertOk()->assertSee('2026-12-01 to 2026-12-10')->assertSee('<option value="custom" selected>', false);
        $this->get($this->reports($branch).'?from=2026-12-01&to=2026-12-10')->assertOk()->assertSee('2026-12-01 to 2026-12-10');
        $this->get($this->reports($branch).'/pnl')->assertOk()->assertSee('data-rangebar', false);
        $this->get($this->reports($branch).'/expenses')->assertOk()->assertSee('range.js', false);
    }

    public function test_excel_reports_are_permissioned_server_side_workbooks(): void
    {
        Carbon::setTestNow('2026-12-17 08:30:00');
        [$tenant, $branch, $owner] = $this->fixture();
        $manager = $this->staff($tenant, $branch, 'manager');
        $product = $this->product($branch, $owner);
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->first($product))->assertOk();
        $range = '?from=2026-12-01&to=2026-12-31';

        foreach (array_keys(Export::TYPES) as $type) {
            $response = $this->get($this->reports($branch).'/export/'.$type.'.xlsx'.$range)->assertOk();
            $this->assertStringContainsString('spreadsheetml', $response->headers->get('Content-Type'));
            $file = $response->baseResponse->getFile()->getPathname();
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($file));
            $this->assertNotFalse($zip->getFromName('xl/worksheets/sheet1.xml'), $type);
            $zip->close();
        }
        $this->get($this->reports($branch).'/export/nonsense.xlsx'.$range)->assertNotFound();
        $this->get($this->reports($branch).'/export/orders.xlsx')->assertSessionHasErrors('from');
        $this->assertSame(10, DB::table('pos_audit_events')->where('event', 'report.exported')->count());
        // the summary workbook has four sheets and can be asked for by month
        $month = $this->get($this->reports($branch).'/export/summary.xlsx?month=2026-12')->assertOk();
        $this->assertStringContainsString('summary-2026-12-01-2026-12-31', $month->headers->get('Content-Disposition'));
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($month->baseResponse->getFile()->getPathname()));
        $this->assertNotFalse($zip->getFromName('xl/worksheets/sheet4.xml'));
        $this->assertStringContainsString('Payment methods', $zip->getFromName('xl/workbook.xml'));
        $zip->close();
        $this->get($this->reports($branch).'/export/summary.xlsx?month=bogus')->assertSessionHasErrors('month');

        // the owner can switch exports off for managers; only owners may span branches
        $this->post($this->pos($branch).'/manage/permissions', ['allow' => ['manager' => array_values(array_diff(array_keys(Permissions::ACTIONS), ['reports.export']))]])->assertRedirect();
        $this->as($manager)->get($this->reports($branch).'/export/orders.xlsx'.$range)->assertForbidden();
        $this->get($this->reports($branch).'/export')->assertForbidden();
        $this->post($this->pos($branch).'/manage/permissions', [])->assertForbidden();
        $this->as($owner)->post($this->pos($branch).'/manage/permissions', ['allow' => ['manager' => array_keys(Permissions::ACTIONS)]])->assertRedirect();
        $this->as($manager)->get($this->reports($branch).'/export/orders.xlsx'.$range.'&all=1')->assertForbidden();
    }

    public function test_consolidated_view_is_owner_only_and_covers_only_their_restaurant(): void
    {
        Carbon::setTestNow('2026-12-17 08:30:00');
        [$tenant, $branch, $owner] = $this->fixture();
        [$other, $otherBranch, $otherOwner] = $this->fixture('Other');
        $second = $tenant->branches()->create(['name' => 'Second']);
        $this->grant($tenant, $second);
        $owner->branches()->attach($second, ['restaurant_id' => $tenant->id]);
        $product = $this->product($branch, $owner);
        $this->as($otherOwner)->postJson($this->pos($otherBranch).'/requests', $this->first($this->product($otherBranch, $otherOwner)))->assertOk();
        $this->as($owner)->postJson($this->pos($branch).'/requests', $this->first($product))->assertOk();
        $manager = $this->staff($tenant, $branch, 'manager');

        $this->as($owner)->get($this->reports($branch).'?all=1')->assertOk()->assertSee('12.50')->assertDontSee('25.00');
        $this->as($manager)->get($this->reports($branch).'?all=1')->assertForbidden();
        $this->get($this->reports($branch))->assertOk()->assertDontSee('All my branches');
    }

    public function test_access_follows_role_module_and_the_single_branch_landing_page(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $cashier = $this->staff($tenant, $branch, 'cashier');
        $chef = $this->staff($tenant, $branch, 'chef');

        $this->as($cashier)->get($this->reports($branch))->assertForbidden();
        $this->as($chef)->get($this->reports($branch))->assertForbidden();
        $this->as($owner)->get('/staff')->assertRedirect($this->reports($branch));
        $this->get('/staff?workspace=1')->assertOk();
        $this->get($this->reports($branch).'/cash')->assertOk();
        // the branch switcher sits beside Sign out even with one branch; there is no "all my branches" tick
        $this->get($this->reports($branch).'?range=today')->assertOk()->assertSee('branch-menu', false)->assertSee('Switch branch')->assertDontSee('All my branches')->assertDontSee('Combined view');

        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('reports'))->update(['is_enabled' => false]);
        $this->as($owner)->get($this->reports($branch))->assertForbidden();
        $this->get('/staff')->assertOk();   // no landing redirect without the module
        DB::table('branch_entitlements')->where('branch_id', $branch->id)->where('erp_module_id', $this->module('reports'))->update(['is_enabled' => true]);
        DB::table('staff')->where('id', $owner->id)->update(['is_active' => false]);
        $this->as($owner->refresh())->get($this->reports($branch))->assertStatus(403);
    }

    public function test_due_list_shows_unpaid_expenses_up_to_the_date_and_offers_the_picture_after_the_daily_report_is_saved(): void
    {
        Carbon::setTestNow('2026-12-17 08:30:00');
        [$tenant, $branch, $owner] = $this->fixture();
        [, $otherBranch, $otherOwner] = $this->fixture('Other');
        $url = $this->reports($branch).'/expenses';
        $add = fn (array $x) => $this->post($url, array_merge(['key' => (string) Str::uuid(), 'category' => 'Ingredients', 'method' => 'cash'], $x))->assertRedirect();
        $this->as($owner);
        $add(['expense_date' => '2026-12-15', 'description' => 'Vegetables', 'amount' => '100.00', 'paid' => '40.00']);   // 60.00 still due
        $add(['expense_date' => '2026-12-16', 'description' => 'Milk', 'amount' => '50.00', 'paid' => '50.00']);          // fully paid
        $add(['expense_date' => '2026-12-17', 'description' => 'Chicken', 'amount' => '80.00', 'paid' => '0']);           // 80.00 due today
        $this->as($otherOwner)->post($this->reports($otherBranch).'/expenses', ['key' => (string) Str::uuid(), 'category' => 'Ingredients', 'method' => 'cash', 'expense_date' => '2026-12-15', 'description' => 'Other shop', 'amount' => '999.00', 'paid' => '0'])->assertRedirect();

        $page = $this->as($owner)->get($this->reports($branch).'/due?date=2026-12-16')->assertOk();
        $page->assertSee('Vegetables')->assertSee('60.00')->assertDontSee('Chicken')->assertDontSee('Milk')->assertDontSee('Other shop')->assertSee('Total due: ');
        $this->get($this->reports($branch).'/due?date=2026-12-17')->assertSee('Chicken')->assertSee('140.00')->assertDontSee('Other shop');
        $this->get($this->reports($branch).'/due?date=2026-12-30')->assertOk()->assertSee('2026-12-17');   // a future date is held at today

        // the picture is off until the daily report of that day is saved in Cash checking
        $this->get($this->reports($branch).'/due?date=2026-12-17')->assertSee('id="due-png" disabled', false)->assertSee('not saved yet');
        $this->post($this->reports($branch).'/cash', ['date' => '2026-12-17', 'shift' => 0, 'op' => (string) Str::uuid(), 'revision' => 0, 'counts' => ['20' => 1]])->assertRedirect();
        $this->get($this->reports($branch).'/due?date=2026-12-17')->assertDontSee('id="due-png" disabled', false)->assertSee('id="due-png"', false);

        // only people allowed to see cash checking can open it, and the sidebar lists it
        $cashier = $this->staff($tenant, $branch, 'cashier');
        $this->as($cashier)->get($this->reports($branch).'/due')->assertForbidden();
        $this->as($owner)->get($this->reports($branch).'/due')->assertSee('Daily due list');
    }

    public function test_dashboard_cards_are_labelled_with_the_charges_and_link_to_their_pages_with_an_explanation(): void
    {
        Carbon::setTestNow('2026-12-17 08:30:00');
        [, $branch, $owner] = $this->fixture();
        $page = $this->as($owner)->get($this->reports($branch).'?range=today')->assertOk();
        $page->assertSee('Settled sales (incl. VAT)')->assertSee('class="dx-info"', false)->assertSee('including VAT and any service charge (SC) or SD', false);
        $page->assertSee($this->pos($branch).'/history?date=2026-12-17', false)->assertSee($this->pos($branch).'/ready', false)
            ->assertSee('delivered=1', false);

        // with the kitchen licensed, the Active card opens the kitchen board
        $kitchen = $this->module('kitchen');
        DB::table('restaurant_entitlements')->insert(['restaurant_id' => $branch->restaurant_id, 'erp_module_id' => $kitchen, 'is_enabled' => true]);
        DB::table('branch_entitlements')->insert(['restaurant_id' => $branch->restaurant_id, 'branch_id' => $branch->id, 'erp_module_id' => $kitchen, 'is_enabled' => true]);
        $this->get($this->reports($branch).'?range=today')->assertSee('/staff/branches/'.$branch->id.'/kitchen"', false);
        $this->get($this->reports($branch).'?range=week')->assertSee('from=2026-12-12&amp;to=2026-12-17', false);
        $this->get($this->pos($branch).'/history?from=2026-12-12&to=2026-12-17&delivered=1')->assertOk();
        $this->get($this->pos($branch).'/history?from=2026-12-12')->assertSessionHasErrors('to');
    }

    public function test_unpaid_bills_menu_shows_only_in_pay_later_mode(): void
    {
        [, $branch, $owner] = $this->fixture();
        $this->as($owner);
        $this->settings($owner, $branch, ['mode' => 'pay_first']);
        $this->get($this->pos($branch).'/history')->assertOk()->assertDontSee('Unpaid bills');
        $this->settings($owner, $branch, ['mode' => 'pay_later']);
        $this->get($this->pos($branch).'/history')->assertSee('Unpaid bills');
        $this->get($this->pos($branch).'/history?status=open')->assertSee('No unpaid bills right now.')->assertDontSee('Open visits');
    }

    // ---------------------------------------------------------------- helpers

    public function test_items_sold_matches_the_dashboard_lists_orders_per_item_and_stays_in_its_branch(): void
    {
        Carbon::setTestNow('2026-12-17 08:30:00');   // 14:30 in Dhaka
        [$tenant, $branch, $owner] = $this->fixture();
        [$other, $otherBranch, $otherOwner] = $this->fixture('Other');
        $product = $this->product($branch, $owner);
        $otherProduct = $this->product($otherBranch, $otherOwner);
        $this->as($otherOwner)->postJson($this->pos($otherBranch).'/requests', $this->first($otherProduct))->assertOk();
        $this->as($owner);
        $this->postJson($this->pos($branch).'/requests', $this->first($product, ['expected_total' => '12.50', 'paid_amount' => '12.50']))->assertOk();
        $this->postJson($this->pos($branch).'/requests', $this->first($product, ['quantity' => 2, 'expected_total' => '25.00', 'paid_amount' => '25.00']))->assertOk();
        $this->settings($owner, $branch, ['mode' => 'pay_later']);
        $this->postJson($this->pos($branch).'/requests', $this->later($product))->assertOk();   // unpaid: never counted
        $items = '/staff/branches/'.$branch->id.'/pos/items-sold';

        $this->get($items)->assertOk()->assertSee('Items sold')->assertSee('Flat white')->assertSee('Coffee')->assertSee('37.50')->assertSee('>3<', false)->assertDontSee('No sales in this period');
        $summary = (new Sales($tenant->id, true, [['id' => $branch->id, 'name' => 'Main', 'cutoff' => '00:00']]))->summary('2026-12-17', '2026-12-17');
        $this->assertSame($summary['top'][0]['quantity'], ItemsSold::report($this->counterForPos($owner, $branch), '2026-12-17', '2026-12-17', null, null, 'quantity', true)['items'][0]['quantity']);
        $this->get($items.'?item=Flat+white')->assertOk()->assertSee('The latest 2 orders');   // two paid orders, the unpaid one is left out
        $this->get($items.'?q=zzz')->assertOk()->assertSee('No sales in this period');
        $this->get($items.'?category=Coffee')->assertOk()->assertSee('Flat white');
        $this->get($items.'?category=Tea')->assertOk()->assertSee('No sales in this period');
        $this->get($items.'?range=yesterday')->assertOk()->assertSee('No sales in this period');
        $this->get($items.'?range=custom&from=2026-12-01&to=2026-12-31')->assertOk()->assertSee('Flat white');
        $this->get($items.'?range=custom&from=2026-09-01&to=2026-12-31')->assertSessionHasErrors('to');        // longer than 3 months
        $this->get($items.'?range=bogus')->assertSessionHasErrors('range');
        $this->get($items.'?sort=bogus')->assertSessionHasErrors('sort');

        // the other restaurant's branch is invisible, and its own sale never shows here
        $this->get('/staff/branches/'.$otherBranch->id.'/pos/items-sold')->assertNotFound();
        $this->as($otherOwner)->get('/staff/branches/'.$otherBranch->id.'/pos/items-sold')->assertOk()->assertSee('12.50');
        // Order History offers both tabs
        $this->as($owner)->get($this->pos($branch).'/history')->assertOk()->assertSee('Items sold')->assertSee('history-tabs', false);
    }

    private function counterForPos(Staff $staff, Branch $branch): Counter
    {
        return Counter::open($staff, (string) $branch->id);
    }

    private function settings(Staff $owner, Branch $branch, array $extra): void
    {
        $current = DB::table('branches')->where('id', $branch->id)->first();
        $this->as($owner)->post($this->pos($branch).'/manage/settings', $extra + ['mode' => $current->pos_billing_mode, 'cutoff' => $current->business_day_cutoff, 'methods' => ['cash']])->assertRedirect();
    }

    private function first(int $product, array $extra = []): array
    {
        $quantity = $extra['quantity'] ?? 1;
        unset($extra['quantity']);

        return $extra + [
            'action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_first', 'collection_token' => 'T'.Str::random(8), 'expected_total' => '12.50', 'confirmed' => true, 'method' => 'cash', 'paid_amount' => '12.50',
            'lines' => [['product_id' => $product, 'quantity' => $quantity, 'unit_price_minor' => 1250]],
        ];
    }

    private function later(int $product): array
    {
        return ['action' => 'order', 'key' => (string) Str::uuid(), 'mode' => 'pay_later', 'expected_total' => '12.50', 'lines' => [['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => 1250]]];
    }

    private function counterFor(Staff $staff, Branch $branch): Counter
    {
        return Counter::reports($staff, (string) $branch->id);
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
        foreach (['pos', 'reports'] as $code) {
            DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }
    }

    public function test_owner_deletes_an_open_day_expense_for_good_but_not_a_closed_day_or_managed_one(): void
    {
        Carbon::setTestNow('2026-12-17 08:30:00');
        [$tenant, $branch, $owner] = $this->fixture();
        $manager = $this->staff($tenant, $branch, 'manager');
        $base = ['category' => 'Ingredients', 'amount' => '20.00', 'paid' => '20.00', 'method' => 'cash'];
        $this->as($owner)->post($this->reports($branch).'/expenses', ['key' => (string) Str::uuid(), 'expense_date' => '2026-12-17', 'description' => 'Milk'] + $base)->assertRedirect();
        $this->post($this->reports($branch).'/expenses', ['key' => (string) Str::uuid(), 'expense_date' => '2026-12-16', 'description' => 'Gas'] + $base)->assertRedirect();
        $milk = DB::table('expenses')->where('description', 'Milk')->value('id');
        $gas = DB::table('expenses')->where('description', 'Gas')->value('id');
        $this->assertSame(1, DB::table('drawer_movements')->where('expense_id', $milk)->count());

        $page = $this->get($this->reports($branch).'/expenses?range=month')->assertOk();
        $page->assertSee('Delete this expense?')->assertSee('delete-'.$milk, false)->assertSee('edit-'.$milk, false);

        // close 16 Dec: that day's expense can no longer be deleted
        $this->post($this->reports($branch).'/cash', ['date' => '2026-12-16', 'shift' => 0, 'op' => (string) Str::uuid(), 'revision' => 0, 'counts' => ['1000' => 1], 'explanation' => 'Not counted for real'])->assertRedirect();
        $this->post($this->reports($branch).'/cash/close', ['date' => '2026-12-16', 'shift' => 0])->assertRedirect();
        $this->post($this->reports($branch).'/expenses/'.$gas.'/delete')->assertStatus(409);
        $this->assertSame(1, DB::table('expenses')->where('id', $gas)->count());
        $this->get($this->reports($branch).'/expenses?range=month')->assertSee('Day closed');

        // only the owner deletes; an open-day delete removes the row, its drawer movement and history for good
        $this->as($manager)->post($this->reports($branch).'/expenses/'.$milk.'/delete')->assertForbidden();
        $this->as($owner)->post($this->reports($branch).'/expenses/'.$milk.'/delete')->assertRedirect();
        $this->assertSame(0, DB::table('expenses')->where('id', $milk)->count());
        $this->assertSame(0, DB::table('drawer_movements')->where('expense_id', $milk)->count());
        $this->assertSame(0, DB::table('expense_events')->where('expense_id', $milk)->count());
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'expense.deleted']);
        $this->as($manager)->get($this->reports($branch).'/expenses?range=month')->assertDontSee('Delete this expense?');

        // another restaurant's expense is not reachable
        [$other, $otherBranch, $otherOwner] = $this->fixture('Other');
        $this->as($otherOwner)->post($this->reports($otherBranch).'/expenses/'.$gas.'/delete')->assertNotFound();
    }

    public function test_sidebar_shows_the_daily_tabs_and_a_branch_switcher_with_a_combined_view_for_owners_only(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $second = $tenant->branches()->create(['name' => 'Second']);
        $this->grant($tenant, $second);
        $owner->branches()->attach($second, ['restaurant_id' => $tenant->id]);
        [$foreign] = $this->fixture('Other');
        $foreignBranch = $foreign->branches()->first();

        $page = $this->as($owner)->get($this->reports($branch).'?range=today')->assertOk();
        foreach (['Dashboard', 'New sale', 'Active orders', 'Order history', 'Expenses', 'Cash checking', 'Reports', 'Menu management', 'Printing', 'Settings', 'Users and access', 'Switch branch', 'Combined view'] as $text) {
            $page->assertSee($text);
        }
        $page->assertSee('Second')->assertDontSee('/staff/branches/'.$foreignBranch->id.'/');
        $this->get($this->reports($branch).'?all=1&range=today')->assertOk()->assertSee('All branches');

        $manager = $this->staff($tenant, $branch, 'manager');
        $manager->branches()->attach($second, ['restaurant_id' => $tenant->id]);
        $this->as($manager)->get($this->reports($branch).'?range=today')->assertOk()->assertSee('Switch branch')->assertDontSee('Combined view')->assertDontSee('Users and access');
    }

    private function fixture(string $name = 'Bistro'): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        foreach (['pos', 'reports'] as $code) {
            DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $this->module($code), 'is_enabled' => true]);
        }
        $this->grant($tenant, $branch);

        return [$tenant, $branch, $this->staff($tenant, $branch, 'owner')];
    }

    private static ?string $hash = null;

    private function staff(Restaurant $tenant, Branch $branch, string $role): Staff
    {
        $staff = $tenant->staff()->make(['name' => ucfirst($role), 'email' => $role.'@'.strtolower($tenant->name).'.test', 'password' => self::$hash ??= Hash::make('unused-secret')]);
        $staff->forceFill(['role' => $role])->save();
        $staff->branches()->attach($branch, ['restaurant_id' => $tenant->id]);

        return $staff->refresh();
    }

    private function pos(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/pos';
    }

    private function reports(Branch $branch): string
    {
        return '/staff/branches/'.$branch->id.'/reports';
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
