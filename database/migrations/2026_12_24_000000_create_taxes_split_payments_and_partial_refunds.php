<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Named tax rates picked per menu item (inclusive or exclusive), split payments, and refunds by dish and quantity.
 * Order lines now carry their own share of the discount and tax so any part of an order can be refunded exactly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->string('name', 60);
            $table->string('kind', 8);                       // vat | service | sd
            $table->unsignedSmallInteger('rate_bp');         // basis points: 1500 = 15%
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->foreign('restaurant_id')->references('id')->on('restaurants')->restrictOnDelete();
            $table->unique(['restaurant_id', 'id']);
            $table->unique(['restaurant_id', 'name']);
        });
        Schema::create('product_taxes', function (Blueprint $table) {
            $table->foreignId('restaurant_id');
            $table->foreignId('product_id');
            $table->foreignId('tax_rate_id');
            $table->boolean('inclusive')->default(false);
            $table->primary(['product_id', 'tax_rate_id']);
            $table->foreign(['restaurant_id', 'product_id'])->references(['restaurant_id', 'id'])->on('menu_products')->cascadeOnDelete();
            $table->foreign(['restaurant_id', 'tax_rate_id'])->references(['restaurant_id', 'id'])->on('tax_rates')->restrictOnDelete();
        });

        Schema::table('pos_orders', function (Blueprint $table) {
            foreach (['vat', 'sd', 'service'] as $kind) {
                $table->unsignedBigInteger($kind.'_incl_minor')->default(0);   // tax already inside the listed prices
            }
        });
        Schema::table('pos_order_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('discount_minor')->default(0);
            $table->unsignedBigInteger('tax_excl_minor')->default(0);          // added on top of the price
            $table->unsignedBigInteger('tax_incl_minor')->default(0);          // contained in the price
            $table->unsignedInteger('refunded_qty')->default(0);
            $table->unsignedBigInteger('refunded_minor')->default(0);
            $table->unique(['restaurant_id', 'branch_id', 'id'], 'order_lines_owner_unique');
        });
        Schema::table('pos_payments', function (Blueprint $table) {
            $table->unsignedSmallInteger('seq')->default(1);
            $table->unsignedBigInteger('tendered_minor')->nullable();           // cash handed over; the change is tendered - amount
            $table->unique(['restaurant_id', 'branch_id', 'bill_id', 'kind', 'seq'], 'pos_payment_seq_unique');
        });
        Schema::table('pos_payments', fn (Blueprint $table) => $table->dropUnique('pos_payment_once_per_kind'));
        Schema::create('pos_refund_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id');
            $table->foreignId('branch_id');
            $table->foreignId('bill_id');
            $table->foreignId('order_line_id');
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('amount_minor');
            $table->foreignId('staff_id');
            $table->string('reason', 250);
            $table->timestamp('created_at');
            $table->foreign(['restaurant_id', 'branch_id', 'bill_id'])->references(['restaurant_id', 'branch_id', 'id'])->on('pos_bills')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'branch_id', 'order_line_id'], 'refund_lines_line_fk')->references(['restaurant_id', 'branch_id', 'id'])->on('pos_order_lines')->restrictOnDelete();
            $table->foreign(['restaurant_id', 'staff_id'])->references(['restaurant_id', 'id'])->on('staff')->restrictOnDelete();
        });

        // Orders taken before this phase keep their order-level amounts; give each line its share so it can be refunded.
        foreach (DB::table('pos_orders')->get() as $order) {
            $lines = DB::table('pos_order_lines')->where('order_id', $order->id)->orderBy('id')->get();
            $weights = $lines->map(fn ($line) => (int) $line->quantity * (int) $line->unit_price_minor)->all();
            $discount = self::split((int) $order->discount_minor, $weights);
            $tax = self::split((int) $order->vat_minor + (int) $order->sd_minor + (int) $order->service_minor, $weights);
            foreach ($lines as $i => $line) {
                $refunded = $order->status === 'refunded';
                DB::table('pos_order_lines')->where('id', $line->id)->update([
                    'discount_minor' => $discount[$i], 'tax_excl_minor' => $tax[$i],
                    'refunded_qty' => $refunded ? $line->quantity : 0, 'refunded_minor' => $refunded ? $weights[$i] - $discount[$i] + $tax[$i] : 0,
                ]);
            }
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE tax_rates ADD CONSTRAINT tax_rates_kind_chk CHECK (kind IN ('vat','service','sd') AND rate_bp <= 5000)");
            DB::statement('ALTER TABLE pos_order_lines ADD CONSTRAINT order_lines_refunded_chk CHECK (refunded_qty <= quantity)');
        }
    }

    /** Largest-remainder split of a whole amount over weights, so the parts always add up exactly. */
    private static function split(int $amount, array $weights): array
    {
        $sum = array_sum($weights);
        $parts = array_fill(0, count($weights), 0);
        if ($amount === 0 || $sum === 0) {
            return $parts;
        }
        $remainders = [];
        foreach ($weights as $i => $weight) {
            $parts[$i] = intdiv($amount * $weight, $sum);
            $remainders[$i] = ($amount * $weight) % $sum;
        }
        arsort($remainders);
        foreach (array_slice(array_keys($remainders), 0, $amount - array_sum($parts)) as $i) {
            $parts[$i]++;
        }

        return $parts;
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_refund_lines');
        Schema::table('pos_payments', function (Blueprint $table) {
            $table->unique(['restaurant_id', 'branch_id', 'bill_id', 'kind'], 'pos_payment_once_per_kind');
        });
        Schema::table('pos_payments', function (Blueprint $table) {
            $table->dropUnique('pos_payment_seq_unique');
            $table->dropColumn(['seq', 'tendered_minor']);
        });
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE pos_order_lines DROP CONSTRAINT order_lines_refunded_chk');
        }
        Schema::table('pos_order_lines', function (Blueprint $table) {
            $table->dropUnique('order_lines_owner_unique');
            $table->dropColumn(['discount_minor', 'tax_excl_minor', 'tax_incl_minor', 'refunded_qty', 'refunded_minor']);
        });
        Schema::table('pos_orders', fn (Blueprint $table) => $table->dropColumn(['vat_incl_minor', 'sd_incl_minor', 'service_incl_minor']));
        Schema::dropIfExists('product_taxes');
        Schema::dropIfExists('tax_rates');
    }
};
