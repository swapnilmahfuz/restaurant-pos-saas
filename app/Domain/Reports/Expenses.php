<?php

namespace App\Domain\Reports;

use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Recorded expenses. The full amount counts in profit and loss on the owner's chosen date, paid or not. Nothing is deleted:
 * only the owner edits or voids, with a reason, and every change keeps the before and after values.
 */
final class Expenses
{
    public const CATEGORIES = ['Ingredients', 'Rent', 'Utilities', 'Salaries', 'VAT / SD paid', 'Maintenance', 'Marketing', 'Transport', 'Equipment', 'Other'];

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
        $hash = self::hash($input['expense_date'], $input['category'], $amount, $input['description']);
        if ($counter->rows('expenses')->where('dedupe_hash', $hash)->exists()) {
            throw ValidationException::withMessages(['description' => 'The same expense (date, category, amount and description) is already recorded.']);
        }
        try {
            $id = DB::table('expenses')->insertGetId($counter->scope() + [
                'expense_date' => $input['expense_date'], 'category' => $input['category'], 'description' => trim($input['description']),
                'amount_minor' => $amount, 'paid_minor' => $paid, 'reference' => $input['reference'] ?? null, 'status' => 'active',
                'dedupe_hash' => $hash, 'request_key' => $key, 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['description' => 'The same expense is already recorded.']);
        }
        self::event($counter, $id, 'created', null, self::snapshot($counter, $id), null);

        return [$id, true];
    }

    private static function managed(Counter $counter, int $id): bool
    {
        $restaurant = $counter->staff->restaurant_id;

        return DB::table('purchase_receipts')->where('restaurant_id', $restaurant)->where('expense_id', $id)->exists()
            || DB::table('employee_advances')->where('restaurant_id', $restaurant)->where('expense_id', $id)->exists()
            || DB::table('payroll_expenses')->where('restaurant_id', $restaurant)->where('expense_id', $id)->exists();
    }

    /** Used by purchasing: one expense per supplier receipt, counted in full when the goods arrive (payments only change "paid"). */
    public static function accrue(Counter $counter, string $date, string $description, int $amount, string $key, ?string $reference, string $category = 'Ingredients'): int
    {
        $id = DB::table('expenses')->insertGetId($counter->scope() + [
            'expense_date' => $date, 'category' => $category, 'description' => $description, 'amount_minor' => $amount, 'paid_minor' => 0, 'reference' => $reference,
            'status' => 'active', 'dedupe_hash' => hash('sha256', 'receipt|'.$key), 'request_key' => $key, 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        self::event($counter, $id, 'created', null, self::snapshot($counter, $id), 'Supplier receipt');

        return $id;
    }

    public static function addPayment(Counter $counter, int $id, int $amount, string $note): void
    {
        $before = self::snapshot($counter, $id);
        $counter->rows('expenses')->where('id', $id)->update(['paid_minor' => (int) $before['paid_minor'] + $amount, 'updated_at' => now()]);
        self::event($counter, $id, 'paid', $before, self::snapshot($counter, $id), $note);
    }

    public static function update(Counter $counter, int $id, array $input): void
    {
        abort_unless($counter->staff->role === 'owner', 403);
        $row = $counter->rows('expenses')->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless($row->status === 'active', 409, 'A voided expense cannot be edited.');
        abort_if(self::managed($counter, $id), 409, 'This expense is managed by Procurement or Payroll and cannot be changed here.');
        [$amount, $paid] = self::amounts($input);
        $hash = self::hash($input['expense_date'], $input['category'], $amount, $input['description']);
        if ($counter->rows('expenses')->where('dedupe_hash', $hash)->where('id', '!=', $id)->exists()) {
            throw ValidationException::withMessages(['description' => 'The same expense is already recorded.']);
        }
        $before = self::snapshot($counter, $id);
        $counter->rows('expenses')->where('id', $id)->update([
            'expense_date' => $input['expense_date'], 'category' => $input['category'], 'description' => trim($input['description']),
            'amount_minor' => $amount, 'paid_minor' => $paid, 'reference' => $input['reference'] ?? null,
            'dedupe_hash' => $hash, 'updated_by' => $counter->staff->id, 'updated_at' => now(),
        ]);
        self::event($counter, $id, 'edited', $before, self::snapshot($counter, $id), $input['reason']);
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
        return (array) $counter->rows('expenses')->where('id', $id)->first(['expense_date', 'category', 'description', 'amount_minor', 'paid_minor', 'reference', 'status', 'void_reason']);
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
