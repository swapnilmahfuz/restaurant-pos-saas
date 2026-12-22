<?php

namespace App\Domain\Receipts;

use App\Domain\Commercial\ModuleAccess;
use App\Domain\Pos\Billing;
use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use App\Domain\Tables\Floor;
use App\Support\Images;
use FPDF;
use Illuminate\Support\Facades\DB;

/**
 * Paid receipts and unpaid payment slips (kept distinct), as data for print pages, the secured web receipt and the PDF.
 * An unpaid bill never gets a receipt, a share link or a "paid" wording.
 */
final class Receipt
{
    /** @return array<string,mixed> */
    public static function build(int $restaurant, int $branch, int|string $billId): array
    {
        $scope = ['restaurant_id' => $restaurant, 'branch_id' => $branch];
        $bill = DB::table('pos_bills')->where($scope)->where('id', $billId)->firstOrFail();
        abort_if($bill->status === 'voided', 404);
        $outlet = DB::table('branches')->where('restaurant_id', $restaurant)->where('id', $branch)->first();
        $orders = DB::table('pos_orders')->where($scope)->where('bill_id', $bill->id)->whereIn('status', ['accepted', 'refunded'])->orderBy('id')->get();
        $lines = DB::table('pos_order_lines')->where($scope)->whereIn('order_id', $orders->pluck('id'))->orderBy('id')->get()->groupBy('order_id');
        $columns = ['subtotal', 'discount', 'vat', 'sd', 'service', 'rounding', 'total', 'vat_incl', 'sd_incl', 'service_incl'];
        $totals = array_map('intval', (array) DB::table('pos_orders')->where($scope)->where('bill_id', $bill->id)->whereIn('status', ['accepted', 'refunded'])
            ->selectRaw(implode(', ', array_map(fn ($column) => "COALESCE(SUM({$column}_minor), 0) as {$column}_minor", $columns)))->first());
        $payments = DB::table('pos_payments')->where($scope)->where('bill_id', $bill->id)->orderBy('id')->get();
        $table = $orders->pluck('table_id')->filter()->first();

        return [
            'kind' => $bill->status === 'open' ? 'slip' : 'receipt',
            'refunded' => $bill->status === 'refunded',
            'restaurant' => DB::table('restaurants')->where('id', $restaurant)->value('name'),
            'branch' => $outlet->name, 'header' => $outlet->receipt_header, 'footer' => $outlet->receipt_footer,
            'logo' => $outlet->receipt_show_logo ? DB::table('restaurants')->where('id', $restaurant)->value('logo_path') : null,
            'order_type' => $bill->order_type, 'delivery_channel' => $bill->delivery_channel, 'width' => (int) $outlet->receipt_width, 'mode' => $outlet->receipt_mode,
            'sandbox' => (bool) $bill->simulated, 'bill' => $bill, 'orders' => $orders, 'lines' => $lines, 'totals' => $totals,
            'payments' => $payments, 'table' => $table ? DB::table('dining_tables')->where($scope)->where('id', $table)->value('code') : null,
            'token' => $bill->receipt_token,
        ];
    }

    /** Staff side: needs the Receipts module for this staff member and branch. */
    public static function allowed(Counter $counter): bool
    {
        return $counter->hasModule('receipts');
    }

    public static function link(Counter $counter, int $bill): void
    {
        $row = $counter->rows('pos_bills')->where('id', $bill)->lockForUpdate()->firstOrFail();
        abort_unless(in_array($row->status, ['settled', 'refunded'], true), 409, 'Only a paid bill can have a receipt link.');
        abort_unless(in_array($counter->branch->receipt_mode, ['digital', 'hybrid'], true), 409, 'Digital receipts are off for this branch.');
        if ($row->receipt_token === null) {
            $counter->rows('pos_bills')->where('id', $bill)->update(['receipt_token' => Floor::newToken()]);
            $counter->audit('receipt.link_created', ['bill_id' => $bill]);
        }
    }

    public static function revoke(Counter $counter, int $bill): void
    {
        $row = $counter->rows('pos_bills')->where('id', $bill)->lockForUpdate()->firstOrFail();
        if ($row->receipt_token !== null) {
            $counter->rows('pos_bills')->where('id', $bill)->update(['receipt_token' => null]);
            $counter->audit('receipt.link_revoked', ['bill_id' => $bill]);
        }
    }

    public static function url(string $token): string
    {
        return rtrim((string) config('app.url'), '/').route('receipt.show', $token, false);
    }

    /** Public side: null for every failure (unknown, revoked, unpaid, module or branch off, digital receipts off). */
    public static function resolve(string $token): ?array
    {
        if (! preg_match('/\A[A-Za-z0-9]{43}\z/', $token)) {
            return null;
        }
        $bill = DB::table('pos_bills')->where('receipt_token', $token)->whereIn('status', ['settled', 'refunded'])->first();
        if (! $bill) {
            return null;
        }
        $access = app(ModuleAccess::class);
        if (! $access->branchHasModule($bill->restaurant_id, $bill->branch_id, 'pos') || ! $access->branchHasModule($bill->restaurant_id, $bill->branch_id, 'receipts')) {
            return null;
        }
        $data = self::build($bill->restaurant_id, $bill->branch_id, $bill->id);

        return in_array($data['mode'], ['digital', 'hybrid'], true) ? $data : null;
    }

    public static function pdf(array $data): string
    {
        $width = $data['width'];
        $rows = 27 + count($data['payments']) * 4 + ($data['logo'] ? 5 : 0);
        foreach ($data['orders'] as $order) {
            $rows += 3 + count($data['lines']->get($order->id, []));
        }
        $pdf = new FPDF('P', 'mm', [$width, max(80, $rows * 5 + 20)]);
        $pdf->SetMargins(3, 3, 3);
        $pdf->SetAutoPageBreak(false);
        $pdf->AddPage();
        $inner = $width - 6;
        $text = fn (string $value) => mb_convert_encoding($value, 'ISO-8859-1', 'UTF-8');
        $centre = function (string $value, int $size = 9, string $style = '') use ($pdf, $inner, $text) {
            $pdf->SetFont('Helvetica', $style, $size);
            $pdf->MultiCell($inner, 5, $text($value), 0, 'C');
        };
        $pair = function (string $left, string $right, string $style = '') use ($pdf, $inner, $text) {
            $pdf->SetFont('Helvetica', $style, 8);
            $pdf->Cell($inner - 22, 4.5, $text(mb_substr($left, 0, $inner > 60 ? 44 : 26)));
            $pdf->Cell(22, 4.5, $text($right), 0, 1, 'R');
        };

        if ($logo = Images::file($data['logo'])) {
            $size = min(18, $inner);
            $pdf->Image($logo, ($width - $size) / 2, $pdf->GetY(), $size, 0, 'JPG');
            $pdf->Ln($size + 2);
        }
        $centre($data['restaurant'], 11, 'B');
        $centre($data['branch'], 9);
        if ($data['header']) {
            $centre($data['header'], 8);
        }
        $centre($data['kind'] === 'slip' ? 'PAYMENT SLIP - NOT A RECEIPT (UNPAID)' : ($data['refunded'] ? 'RECEIPT - REFUNDED' : 'PAID RECEIPT'), 9, 'B');
        if ($data['sandbox']) {
            $centre('SANDBOX - not a real sale', 8);
        }
        $centre(Billing::ORDER_TYPES[$data['order_type']].($data['delivery_channel'] ? ' - '.Billing::DELIVERY_CHANNELS[$data['delivery_channel']] : ''), 8);
        $centre(($data['table'] ? 'Table '.$data['table'].' - ' : '').$data['bill']->created_at, 8);
        foreach ($data['orders'] as $order) {
            $centre('Order #'.$order->order_ref.($order->collection_token ? ' - Token '.$order->collection_token : ''), 8, 'B');
            foreach ($data['lines']->get($order->id, []) as $line) {
                if ($line->quantity > $line->comp_quantity) {
                    $pair(($line->quantity - $line->comp_quantity).' x '.$line->product_name, Money::display(($line->quantity - $line->comp_quantity) * $line->unit_price_minor));
                }
                if ($line->comp_quantity > 0) {
                    $pair($line->comp_quantity.' x '.$line->product_name.' (complimentary)', Money::display(0));
                }
            }
        }
        $pdf->Ln(1);
        foreach (['subtotal' => 'Subtotal', 'discount' => 'Discount', 'vat' => 'VAT', 'sd' => 'SD', 'service' => 'Service charge'] as $key => $label) {
            if ($key === 'subtotal' || $data['totals'][$key.'_minor'] > 0) {
                $pair($label, ($key === 'discount' ? '-' : '').Money::display($data['totals'][$key.'_minor']));
            }
        }
        if ($data['totals']['rounding_minor'] !== 0) {
            $pair('Rounding', ($data['totals']['rounding_minor'] < 0 ? '-' : '').Money::display(abs($data['totals']['rounding_minor'])));
        }
        $pair('TOTAL', Money::display($data['totals']['total_minor']), 'B');
        foreach (['vat_incl' => 'VAT', 'sd_incl' => 'SD', 'service_incl' => 'Service charge'] as $key => $label) {
            if ($data['totals'][$key.'_minor'] > 0) {
                $pair('incl. '.$label, Money::display($data['totals'][$key.'_minor']));
            }
        }
        foreach ($data['payments'] as $payment) {
            $pair(ucfirst($payment->kind).' ('.(Counter::METHODS[$payment->method] ?? $payment->method).')', Money::display($payment->amount_minor));
            if ($payment->kind === 'payment' && $payment->method === 'cash' && $payment->tendered_minor !== null && $payment->tendered_minor >= $payment->amount_minor) {
                $pair('Received', Money::display($payment->tendered_minor));
                $pair('Change', Money::display($payment->tendered_minor - $payment->amount_minor));
            }
        }
        if ($data['footer']) {
            $pdf->Ln(2);
            $centre($data['footer'], 8);
        }

        return $pdf->Output('S');
    }
}
