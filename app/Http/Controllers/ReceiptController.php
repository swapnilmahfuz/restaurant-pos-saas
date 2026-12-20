<?php

namespace App\Http\Controllers;

use App\Domain\Pos\Counter;
use App\Domain\Receipts\Receipt;
use App\Domain\Tables\Qr;
use App\Support\Images;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ReceiptController
{
    private function counter(Request $request, string $branch): Counter
    {
        $counter = Counter::open($request->user('staff'), $branch);
        abort_unless(Receipt::allowed($counter), 403);

        return $counter;
    }

    /** Print view (thermal 58/80 mm or A4): a paid receipt, or a payment slip while the bill is unpaid. */
    public function print(Request $request, string $branch, string $bill): View
    {
        $counter = $this->counter($request, $branch);
        abort_unless(in_array($counter->branch->receipt_mode, ['printed', 'hybrid'], true), 404);
        $width = $request->validate(['width' => ['sometimes', 'in:58,80']])['width'] ?? $counter->branch->receipt_width;

        $data = Receipt::build($counter->staff->restaurant_id, $counter->branch->id, $bill);
        // the first time a receipt is opened for printing it is the original; every later print is a DUPLICATE
        $printed = DB::table('pos_bills')->where('id', $data['bill']->id)->whereNull('receipt_printed_at')->update(['receipt_printed_at' => now()]) === 0;

        return view('receipts.print', ['data' => $data, 'width' => (int) $width, 'counter' => $counter, 'duplicate' => $printed]);
    }

    public function logo(Request $request, string $branch)
    {
        $counter = $this->counter($request, $branch);

        return Images::response(DB::table('restaurants')->where('id', $counter->staff->restaurant_id)->value('logo_path'));
    }

    public function link(Request $request, string $branch, string $bill): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $counter->locked(fn (Counter $locked) => Receipt::link($locked, (int) $bill));

        return to_route('staff.pos.bill', [$branch, $bill])->with('status', 'Receipt link created.');
    }

    public function revoke(Request $request, string $branch, string $bill): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $counter->locked(fn (Counter $locked) => Receipt::revoke($locked, (int) $bill));

        return to_route('staff.pos.bill', [$branch, $bill])->with('status', 'Receipt link revoked. The old link and QR code no longer work.');
    }

    public function qr(Request $request, string $branch, string $bill): Response
    {
        $counter = $this->counter($request, $branch);
        $row = $counter->rows('pos_bills')->where('id', $bill)->firstOrFail();
        abort_if($row->receipt_token === null, 404);

        return response(Qr::png(Receipt::url($row->receipt_token)), 200, ['Content-Type' => 'image/png']);
    }

    // ---- public secured receipt

    public function show(string $token): View
    {
        $data = Receipt::resolve($token);
        if (! $data) {
            abort(response()->view('receipts.unavailable', [], 404));
        }

        return view('receipts.show', ['data' => $data, 'token' => $token]);
    }

    public function publicLogo(string $token)
    {
        $data = Receipt::resolve($token);
        abort_unless($data && $data['logo'], 404);

        return Images::response($data['logo']);
    }

    public function download(string $token): Response
    {
        $data = Receipt::resolve($token);
        if (! $data) {
            abort(response()->view('receipts.unavailable', [], 404));
        }

        return response(Receipt::pdf($data), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="receipt-'.$data['bill']->id.'.pdf"']);
    }
}
