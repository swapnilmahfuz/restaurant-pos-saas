<?php

namespace App\Domain\Reports;

use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Recorded expenses. The full amount counts in profit and loss on the owner's chosen date, paid or not. Only the owner edits (with a reason, keeping before and after values) or deletes. A delete is for good and
 * is refused for a closed day; a short audit note is all that stays.
 */
final class Expenses
{
    public const CATEGORIES = ['Ingredients', 'Rent', 'Utilities', 'Salaries', 'VAT / SD paid', 'Maintenance', 'Marketing', 'Transport', 'Equipment', 'Other', 'Uncategorised'];

    /** The built-in categories plus the ones this business's owner added. */
    public static function categories(int $restaurant): array
    {
        $own = DB::table('expense_categories')->where('restaurant_id', $restaurant)->orderBy('name')->pluck('name')->all();

        return [...array_slice(self::CATEGORIES, 0, -1), ...$own, 'Uncategorised'];
    }

    public static function addCategory(Counter $counter, string $name): void
    {
        abort_unless($counter->staff->role === 'owner', 403);
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        $known = array_map('mb_strtolower', self::categories($counter->staff->restaurant_id));
        if ($name === '' || in_array(mb_strtolower($name), $known, true)) {
            throw ValidationException::withMessages(['category_name' => 'Enter a new category name that is not in the list yet.']);
        }
        DB::table('expense_categories')->insert(['restaurant_id' => $counter->staff->restaurant_id, 'name' => $name, 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now()]);
        $counter->audit('expense.category_added', ['name' => $name]);
    }

    /** Staff work on today only. The owner may use any earlier date. Never a future date. */
    private static function dates(Counter $counter, string $expenseDate, ?string $paymentDate): string
    {
        $today = $counter->businessDate();
        $paymentDate ??= $today;
        if ($counter->staff->role !== 'owner' && ($expenseDate !== $today || $paymentDate !== $today)) {
            throw ValidationException::withMessages(['expense_date' => 'Only the owner can use a date other than today.']);
        }
        if ($paymentDate > $today || $expenseDate > $today) {
            throw ValidationException::withMessages(['payment_date' => 'Dates cannot be in the future.']);
        }
        if ($paymentDate < $expenseDate) {
            throw ValidationException::withMessages(['payment_date' => 'The payment date cannot be before the expense date.']);
        }

        return $paymentDate;
    }

    /** When a cash payment is counted: now for today's, mid-day of the business day for an earlier date the owner chose. */
    private static function moment(Counter $counter, string $date): Carbon
    {
        if ($date === $counter->businessDate()) {
            return now();
        }
        abort_if(self::dayClosed($counter, $date), 409, 'The day of that payment date is closed. Reopen it in Cash checking first.');

        return Carbon::parse(Period::window($date, $date, $counter->branch->business_day_cutoff ?? '00:00')[0], 'UTC')->addHours(12);
    }

    /** Ids among these that Procurement or Payroll own, so they cannot be changed here. */
    public static function managedIds(Counter $counter, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $restaurant = $counter->staff->restaurant_id;

        return collect(['purchase_receipts', 'employee_advances', 'payroll_expenses', 'supplier_payments'])
            ->flatMap(fn ($table) => DB::table($table)->where('restaurant_id', $restaurant)->whereIn('expense_id', $ids)->pluck('expense_id'))->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    private static function hash(string $date, string $category, int $amount, string $description): string
    {
        return hash('sha256', implode('|', [$date, $category, $amount, mb_strtolower(preg_replace('/\s+/u', ' ', trim($description)))]));
    }

    /** @return array{0:int,1:bool} id and whether it was newly created */
    public static function record(Counter $counter, array $input): array
    {
        abort_unless($counter->can('reports.expenses'), 403);
        $key = strtolower($input['key']);
        $existing = $counter->rows('expenses')->where('request_key', $key)->first();
        if ($existing) {
            return [(int) $existing->id, false];
        }
        [$amount, $paid] = self::amounts($input);
        $paymentDate = self::dates($counter, $input['expense_date'], $input['payment_date'] ?? null);
        $moment = $paid > 0 && self::method($input) === 'cash' ? self::moment($counter, $paymentDate) : now();
        $hash = self::hash($input['expense_date'], $input['category'], $amount, $input['description']);
        if ($counter->rows('expenses')->where('dedupe_hash', $hash)->exists()) {
            throw ValidationException::withMessages(['description' => 'The same expense (date, category, amount and description) is already recorded.']);
        }
        try {
            $id = DB::table('expenses')->insertGetId($counter->scope() + [
                'expense_date' => $input['expense_date'], 'category' => $input['category'], 'description' => trim($input['description']),
                'amount_minor' => $amount, 'paid_minor' => $paid, 'reference' => $input['reference'] ?? null, 'status' => 'active', 'pay_method' => self::method($input),
                'dedupe_hash' => $hash, 'request_key' => $key, 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['description' => 'The same expense is already recorded.']);
        }
        self::event($counter, $id, 'created', null, self::snapshot($counter, $id), null);
        if (self::method($input) === 'cash') {
            self::drawer($counter, $id, 'out', $paid, $moment);
        }

        return [$id, true];
    }

    /** Paid-by choice from the form: a method code, or nothing when the money did not come out of the business's own tills. */
    private static function method(array $input): ?string
    {
        $method = $input['method'] ?? null;

        return $method === null || $method === 'none' ? null : $method;
    }

    /** Cash that left the till (out) or came back (in) because of an expense. Closing subtracts the net from the expected cash. */
    private static function drawer(Counter $counter, int $expense, string $direction, int $amount, ?Carbon $at = null): void
    {
        if ($amount > 0) {
            DB::table('drawer_movements')->insert($counter->scope() + ['expense_id' => $expense, 'direction' => $direction, 'amount_minor' => $amount, 'staff_id' => $counter->staff->id, 'created_at' => $at ?? now()]);
        }
    }

    /** A supplier payment: the purchase counts as an expense now, for exactly the amount paid (decision D46). */
    public static function payout(Counter $counter, string $description, int $amount, string $key, ?string $reference, string $method, string $category = 'Ingredients'): int
    {
        $id = DB::table('expenses')->insertGetId($counter->scope() + [
            'expense_date' => $counter->businessDate(), 'category' => $category, 'description' => $description, 'amount_minor' => $amount, 'paid_minor' => $amount, 'reference' => $reference,
            'status' => 'active', 'pay_method' => $method, 'dedupe_hash' => hash('sha256', 'payout|'.$key), 'request_key' => $key, 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        self::event($counter, $id, 'created', null, self::snapshot($counter, $id), 'Supplier payment');
        if ($method === 'cash') {
            self::drawer($counter, $id, 'out', $amount);
        }

        return $id;
    }

    private static function managed(Counter $counter, int $id): bool
    {
        $restaurant = $counter->staff->restaurant_id;

        return DB::table('purchase_receipts')->where('restaurant_id', $restaurant)->where('expense_id', $id)->exists()
            || DB::table('employee_advances')->where('restaurant_id', $restaurant)->where('expense_id', $id)->exists()
            || DB::table('payroll_expenses')->where('restaurant_id', $restaurant)->where('expense_id', $id)->exists()
            || DB::table('supplier_payments')->where('restaurant_id', $restaurant)->where('expense_id', $id)->exists();
    }

    /** Older supplier receipts only: counted in full when the goods arrived. New purchases use payout() when the supplier is paid. */
    public static function accrue(Counter $counter, string $date, string $description, int $amount, string $key, ?string $reference, string $category = 'Ingredients'): int
    {
        $id = DB::table('expenses')->insertGetId($counter->scope() + [
            'expense_date' => $date, 'category' => $category, 'description' => $description, 'amount_minor' => $amount, 'paid_minor' => 0, 'reference' => $reference,
            'status' => 'active', 'dedupe_hash' => hash('sha256', 'receipt|'.$key), 'request_key' => $key, 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        self::event($counter, $id, 'created', null, self::snapshot($counter, $id), 'Supplier receipt');

        return $id;
    }

    /** Records a payment on an expense. Paid in cash, it also leaves the drawer, so the Cash check shows it. */
    public static function addPayment(Counter $counter, int $id, int $amount, string $note, ?string $method = null): void
    {
        $before = self::snapshot($counter, $id);
        $update = ['paid_minor' => (int) $before['paid_minor'] + $amount, 'updated_at' => now()];
        if ($method !== null && ($before['pay_method'] ?? null) === null) {
            $update['pay_method'] = $method;
        }
        $counter->rows('expenses')->where('id', $id)->update($update);
        self::event($counter, $id, 'paid', $before, self::snapshot($counter, $id), $note);
        if ($method === 'cash') {
            self::drawer($counter, $id, 'out', $amount);
        }
    }

    public static function update(Counter $counter, int $id, array $input): void
    {
        abort_unless($counter->staff->role === 'owner', 403);
        $row = $counter->rows('expenses')->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless($row->status === 'active', 409, 'A voided expense cannot be edited.');
        abort_if(self::managed($counter, $id), 409, 'This expense is managed by Procurement or Payroll and cannot be changed here.');
        [$amount, $paid] = self::amounts($input);
        self::fresh($row, $input);
        $paymentDate = self::dates($counter, $input['expense_date'], $input['payment_date'] ?? null);
        $hash = self::hash($input['expense_date'], $input['category'], $amount, $input['description']);
        if ($counter->rows('expenses')->where('dedupe_hash', $hash)->where('id', '!=', $id)->exists()) {
            throw ValidationException::withMessages(['description' => 'The same expense is already recorded.']);
        }
        $before = self::snapshot($counter, $id);
        $counter->rows('expenses')->where('id', $id)->update([
            'expense_date' => $input['expense_date'], 'category' => $input['category'], 'description' => trim($input['description']),
            'amount_minor' => $amount, 'paid_minor' => $paid, 'reference' => $input['reference'] ?? null,
            'dedupe_hash' => $hash, 'updated_by' => $counter->staff->id, 'updated_at' => now(), 'version' => (int) $row->version + 1,
        ]);
        self::event($counter, $id, 'edited', $before, self::snapshot($counter, $id), $input['reason'] ?? null);
        if ($row->pay_method === 'cash' && $paid !== (int) $row->paid_minor) {
            self::drawer($counter, $id, $paid > (int) $row->paid_minor ? 'out' : 'in', abs($paid - (int) $row->paid_minor), self::moment($counter, $paymentDate));
        }
    }

    /** A form built from an older copy of the expense is refused, so two people cannot overwrite each other. */
    private static function fresh(object $row, array $input): void
    {
        if (isset($input['version']) && (int) $input['version'] !== (int) $row->version) {
            throw ValidationException::withMessages(['version' => 'This expense was changed by someone else. Reload the page and check it again.']);
        }
    }

    /** Pays the remaining balance now. Only the remainder is posted, today, so nothing is deducted twice. Retrying a settled expense changes nothing. */
    public static function markPaid(Counter $counter, int $id, ?string $method, ?int $version = null): void
    {
        abort_unless($counter->can('reports.expenses'), 403);
        $row = $counter->rows('expenses')->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless($row->status === 'active', 409, 'A voided expense cannot be paid.');
        abort_if(self::managed($counter, $id), 409, 'This expense is managed by Procurement or Payroll and cannot be changed here.');
        self::dates($counter, substr($row->expense_date, 0, 10), null);
        self::fresh($row, ['version' => $version]);
        $rest = (int) $row->amount_minor - (int) $row->paid_minor;
        if ($rest <= 0) {
            return;
        }
        $method = $method === null || $method === 'none' ? ($row->pay_method ?? null) : $method;
        $before = self::snapshot($counter, $id);
        $counter->rows('expenses')->where('id', $id)->update(['paid_minor' => $row->amount_minor, 'pay_method' => $row->pay_method ?? $method, 'updated_by' => $counter->staff->id, 'updated_at' => now(), 'version' => (int) $row->version + 1]);
        self::event($counter, $id, 'paid', $before, self::snapshot($counter, $id), 'Marked paid');
        if ($method === 'cash') {
            self::drawer($counter, $id, 'out', $rest);
        }
    }

    public static function void(Counter $counter, int $id, string $reason): void
    {
        abort_unless($counter->staff->role === 'owner', 403);
        $row = $counter->rows('expenses')->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless($row->status === 'active', 409, 'This expense is already voided.');
        abort_if(self::managed($counter, $id), 409, 'This expense is managed by Procurement or Payroll and cannot be changed here.');
        $before = self::snapshot($counter, $id);
        // the hash is freed so the same expense can be recorded correctly afterwards
        $counter->rows('expenses')->where('id', $id)->update(['status' => 'voided', 'void_reason' => $reason, 'dedupe_hash' => hash('sha256', 'void|'.$id), 'updated_by' => $counter->staff->id, 'updated_at' => now()]);
        self::event($counter, $id, 'voided', $before, self::snapshot($counter, $id), $reason);
        if ($row->pay_method === 'cash') {
            self::drawer($counter, $id, 'in', (int) $row->paid_minor);
        }
    }

    /**
     * Deletes an expense for good (owner decision). Blocked when the day is closed, or when Procurement or Payroll own the record.
     * Only a short audit note stays: who, when, what.
     */
    public static function delete(Counter $counter, int $id): void
    {
        abort_unless($counter->staff->role === 'owner', 403);
        $row = $counter->rows('expenses')->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_if(self::managed($counter, $id), 409, 'This expense is managed by Procurement or Payroll and cannot be deleted here.');
        abort_if(self::dayClosed($counter, substr($row->expense_date, 0, 10)), 409, 'This day is closed. A closed day\'s expense cannot be deleted; edit it with a reason instead.');
        $note = ['expense_id' => $id, 'date' => substr($row->expense_date, 0, 10), 'category' => $row->category, 'description' => $row->description, 'amount_minor' => (int) $row->amount_minor, 'paid_minor' => (int) $row->paid_minor, 'status' => $row->status];
        $counter->rows('drawer_movements')->where('expense_id', $id)->delete();
        $counter->rows('expense_events')->where('expense_id', $id)->delete();
        $counter->rows('expenses')->where('id', $id)->delete();
        $counter->audit('expense.deleted', $note);
    }

    public static function dayClosed(Counter $counter, string $date): bool
    {
        return CashCheck::dayClosed($counter, $date) || $counter->rows('cash_closings')->where('business_date', $date)->where('status', 'closed')->exists();
    }

    private static function amounts(array $input): array
    {
        $amount = Money::minor($input['amount']);
        $paid = isset($input['paid']) && $input['paid'] !== '' ? Money::minor($input['paid']) : $amount;
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'The amount must be more than zero.']);
        }
        if ($paid > $amount) {
            throw ValidationException::withMessages(['paid' => 'The paid amount cannot be more than the expense amount.']);
        }

        return [$amount, $paid];
    }

    private static function snapshot(Counter $counter, int $id): array
    {
        return (array) $counter->rows('expenses')->where('id', $id)->first(['expense_date', 'category', 'description', 'amount_minor', 'paid_minor', 'pay_method', 'reference', 'status', 'void_reason']);
    }

    private static function event(Counter $counter, int $id, string $event, ?array $before, ?array $after, ?string $reason): void
    {
        DB::table('expense_events')->insert($counter->scope() + [
            'expense_id' => $id, 'staff_id' => $counter->staff->id, 'event' => $event, 'reason' => $reason, 'created_at' => now(),
            'before' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR), 'after' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
        ]);
        $counter->audit('expense.'.$event, ['expense_id' => $id]);
    }
}
