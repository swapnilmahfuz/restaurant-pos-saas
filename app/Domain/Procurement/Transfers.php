<?php

namespace App\Domain\Procurement;

use App\Domain\Inventory\Stock;
use App\Domain\Inventory\Units;
use App\Domain\Pos\Counter;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Optional two-sided transfers between branches of one restaurant. The sending branch books the stock out when it ships; the

 * receiving branch books the counted quantity in when it confirms. What arrived is what counts; any shortfall is written off as a
 * transfer loss (D47), valued at the cost when it was sent, and shown on the transfer and in the audit trail. A count above what
 * was sent is refused. Each side needs its own staff member assigned to that branch.
 */
final class Transfers
{
    public static function mine(Counter $counter)
    {
        return DB::table('transfers as t')->join('branches as f', fn ($j) => $j->on('f.restaurant_id', '=', 't.restaurant_id')->on('f.id', '=', 't.from_branch_id'))
            ->join('branches as b', fn ($j) => $j->on('b.restaurant_id', '=', 't.restaurant_id')->on('b.id', '=', 't.to_branch_id'))
            ->where('t.restaurant_id', $counter->staff->restaurant_id)->where(fn ($q) => $q->where('t.from_branch_id', $counter->branch->id)->orWhere('t.to_branch_id', $counter->branch->id))
            ->orderByDesc('t.id')->limit(100)->get(['t.*', 'f.name as from_name', 'b.name as to_name']);
    }

    public static function find(Counter $counter, int|string $id): object
    {
        return DB::table('transfers')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $id)
            ->where(fn ($q) => $q->where('from_branch_id', $counter->branch->id)->orWhere('to_branch_id', $counter->branch->id))->firstOrFail();
    }

    public static function lines(Counter $counter, int $id)
    {
        return DB::table('transfer_lines as l')->join('ingredients as i', fn ($j) => $j->on('i.restaurant_id', '=', 'l.restaurant_id')->on('i.id', '=', 'l.ingredient_id'))
            ->where('l.restaurant_id', $counter->staff->restaurant_id)->where('l.transfer_id', $id)->orderBy('l.id')->get(['l.*', 'i.name as ingredient', 'i.base_unit']);
    }

    /** Other branches of this restaurant that are active. */
    public static function destinations(Counter $counter)
    {
        return DB::table('branches')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', '!=', $counter->branch->id)->where('is_active', true)->orderBy('name')->get(['id', 'name']);
    }

    /** @param array<int,array{ingredient_id:int,quantity:string,unit:string}> $lines */
    public static function send(Counter $counter, int $to, array $lines, ?string $note): int
    {
        abort_unless($counter->can('procurement.transfer'), 403);
        $restaurant = $counter->staff->restaurant_id;
        abort_unless(self::destinations($counter)->contains('id', $to), 422, 'Choose another active branch of this restaurant.');
        $prepared = [];
        foreach ($lines as $line) {
            if (blank($line['quantity'] ?? null)) {
                continue;
            }
            $ingredient = Stock::find($counter, $line['ingredient_id']);
            $milli = Units::milli($line['quantity'], $line['unit'], $ingredient->base_unit);
            $have = (int) $counter->rows('stock_movements')->where('ingredient_id', $ingredient->id)->sum('quantity_milli');
            if ($milli > $have) {
                throw ValidationException::withMessages(['quantity' => 'Only '.Units::show($have, $ingredient->base_unit)." of {$ingredient->name} is on hand."]);
            }
            if (isset($prepared[$ingredient->id])) {
                throw ValidationException::withMessages(['quantity' => 'List each ingredient once.']);
            }
            $prepared[$ingredient->id] = [$ingredient, $milli];
        }
        if (! $prepared) {
            throw ValidationException::withMessages(['quantity' => 'Enter at least one quantity.']);
        }
        $id = DB::table('transfers')->insertGetId(['restaurant_id' => $restaurant, 'from_branch_id' => $counter->branch->id, 'to_branch_id' => $to, 'status' => 'sent', 'note' => $note, 'created_by' => $counter->staff->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($prepared as [$ingredient, $milli]) {
            $movement = DB::table('stock_movements')->insertGetId($counter->scope() + [
                'ingredient_id' => $ingredient->id, 'kind' => 'transfer_out', 'quantity_milli' => -$milli, 'unit_cost_minor' => (int) $ingredient->cost_minor,
                'reference' => 'TR-'.$id, 'staff_id' => $counter->staff->id, 'created_at' => now(),
            ]);
            DB::table('transfer_lines')->insert(['restaurant_id' => $restaurant, 'transfer_id' => $id, 'ingredient_id' => $ingredient->id, 'sent_milli' => $milli, 'out_movement_id' => $movement]);
        }
        $counter->audit('transfer.sent', ['transfer_id' => $id, 'to_branch_id' => $to]);

        return $id;
    }

    /** @param array<int,array{quantity:string,unit:string}> $counted ingredient id => counted quantity */
    public static function receive(Counter $counter, int $id, array $counted): void
    {
        abort_unless($counter->can('procurement.transfer'), 403);
        $transfer = DB::table('transfers')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $id)->where('to_branch_id', $counter->branch->id)->lockForUpdate()->firstOrFail();
        abort_unless($transfer->status === 'sent', 409, 'This transfer is not waiting to be received.');
        $variance = 0;
        $loss = 0;
        foreach (self::lines($counter, $id) as $line) {
            $entry = $counted[$line->ingredient_id] ?? ['quantity' => '', 'unit' => $line->base_unit];
            $milli = Units::milli(blank($entry['quantity']) ? '0' : $entry['quantity'], $entry['unit'] ?? $line->base_unit, $line->base_unit, 'quantity', true);
            if ($milli > $line->sent_milli) {
                throw ValidationException::withMessages(['quantity' => "More than was sent for {$line->ingredient}. Count again, or ask the sending branch to correct the transfer."]);
            }
            $cost = (int) DB::table('ingredients')->where('restaurant_id', $line->restaurant_id)->where('id', $line->ingredient_id)->value('cost_minor');
            $sentCost = (int) DB::table('stock_movements')->where('id', $line->out_movement_id)->value('unit_cost_minor');
            $movement = null;
            if ($milli > 0) {
                $movement = DB::table('stock_movements')->insertGetId($counter->scope() + [
                    'ingredient_id' => $line->ingredient_id, 'kind' => 'transfer_in', 'quantity_milli' => $milli, 'unit_cost_minor' => $cost,
                    'reference' => 'TR-'.$id, 'staff_id' => $counter->staff->id, 'created_at' => now(),
                ]);
            }
            $lost = $line->sent_milli - $milli;
            DB::table('transfer_lines')->where('id', $line->id)->update([
                'received_milli' => $milli, 'in_movement_id' => $movement, 'loss_milli' => $lost, 'loss_minor' => $lost > 0 ? Units::cost([$lost, 1], $sentCost, $line->base_unit) : 0,
            ]);
            $variance += $lost;
            $loss += $lost > 0 ? Units::cost([$lost, 1], $sentCost, $line->base_unit) : 0;
        }
        DB::table('transfers')->where('id', $id)->update(['status' => 'received', 'received_by' => $counter->staff->id, 'received_at' => now(), 'updated_at' => now()]);
        $counter->audit('transfer.received', ['transfer_id' => $id, 'from_branch_id' => $transfer->from_branch_id, 'variance_milli' => $variance, 'loss_minor' => $loss]);
    }

    /** The sender takes the shipment back before it is received: the stock returns to the sending branch. */
    public static function cancel(Counter $counter, int $id, ?string $reason): void
    {
        abort_unless($counter->can('procurement.transfer'), 403);
        $transfer = DB::table('transfers')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $id)->where('from_branch_id', $counter->branch->id)->lockForUpdate()->firstOrFail();
        abort_unless($transfer->status === 'sent', 409, 'This transfer is no longer on its way.');
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Write the reason.']);
        }
        foreach (self::lines($counter, $id) as $line) {
            $movement = DB::table('stock_movements')->insertGetId($counter->scope() + [
                'ingredient_id' => $line->ingredient_id, 'kind' => 'transfer_in', 'quantity_milli' => $line->sent_milli, 'unit_cost_minor' => 0,
                'reason' => 'Transfer cancelled: '.trim($reason), 'reference' => 'TR-'.$id, 'staff_id' => $counter->staff->id, 'created_at' => now(),
            ]);
            DB::table('transfer_lines')->where('id', $line->id)->update(['in_movement_id' => $movement]);
        }
        DB::table('transfers')->where('id', $id)->update(['status' => 'cancelled', 'note' => trim($reason), 'updated_at' => now()]);
        $counter->audit('transfer.cancelled', ['transfer_id' => $id, 'reason' => $reason]);
    }
}
