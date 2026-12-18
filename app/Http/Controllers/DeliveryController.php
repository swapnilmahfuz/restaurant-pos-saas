<?php

namespace App\Http\Controllers;

use App\Domain\Delivery\Delivery;
use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use App\Support\Images;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Staff pages of the Home delivery module. The customer side is ShopController. */
class DeliveryController
{
    private function counter(Request $request, string $branch): Counter
    {
        return Counter::open($request->user('staff'), $branch, 'delivery');
    }

    private function back(string $branch, string $message): RedirectResponse
    {
        return redirect()->route('staff.delivery.index', $branch)->with('status', $message);
    }

    public function index(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);
        if ($counter->can('delivery.manage') && $counter->branch->delivery_slug === null) {
            Delivery::saveSlug($counter, Delivery::proposal($counter));   // the first visit proposes a link made from the names
            $counter = $this->counter($request, $branch);
        }
        $rows = $counter->rows('delivery_requests')->where(fn ($q) => $q->whereIn('status', ['pending', 'accepted'])->orWhere('decided_at', '>=', now()->subDay()))->orderByDesc('id')->limit(120)->get();
        $ids = $rows->pluck('id');
        $prep = $counter->rows('pos_orders')->whereIn('id', $rows->pluck('order_id')->filter())->pluck('preparation_status', 'id');
        $lines = $counter->rows('delivery_request_lines')->whereIn('request_id', $ids)->orderBy('id')->get()->groupBy('request_id');
        $bills = $counter->rows('pos_bills')->whereIn('id', $rows->pluck('bill_id')->filter())->pluck('settled_total_minor', 'id');
        $group = ['pending' => [], 'cooking' => [], 'ready' => [], 'way' => [], 'done' => [], 'declined' => []];
        foreach ($rows as $row) {
            $key = match (true) {
                $row->status === 'pending' => 'pending',
                $row->status === 'declined' => 'declined',
                $row->delivered_at !== null => 'done',
                $row->released_at !== null => 'way',
                ($prep[$row->order_id] ?? null) === 'ready' => 'ready',
                default => 'cooking',
            };
            $group[$key][] = $row;
        }

        return view('delivery.index', [
            'counter' => $counter, 'group' => $group, 'lines' => $lines, 'prep' => $prep, 'bills' => $bills,
            'hours' => Delivery::hours($counter->staff->restaurant_id, $counter->branch->id),
            'canSettle' => $counter->can('pos.settle'), 'url' => $counter->branch->delivery_slug ? rtrim((string) config('app.url'), '/').'/'.$counter->branch->delivery_slug : null,
            'accepting' => Delivery::accepting($counter->branch),
        ]);
    }

    /** The popup list of requests still waiting for a decision. */
    public function alerts(Request $request, string $branch): JsonResponse
    {
        $counter = $this->counter($request, $branch);
        abort_unless($counter->can('delivery.requests'), 403);
        $rows = $counter->rows('delivery_requests')->where('status', 'pending')->orderBy('id')->limit(10)->get();
        $lines = $counter->rows('delivery_request_lines')->whereIn('request_id', $rows->pluck('id'))->orderBy('id')->get()->groupBy('request_id');

        return response()->json(['requests' => $rows->map(function ($row) use ($lines, $branch, $counter) {
            $items = $lines[$row->id] ?? collect();

            return [
                'id' => $row->id, 'kind' => 'delivery', 'name' => $row->name, 'phone' => $row->phone, 'address' => $row->address, 'note' => $row->note,
                'items' => $items->map(fn ($line) => $line->quantity.' × '.$line->product_name)->all(),
                'charge' => Money::display((int) $row->delivery_charge_minor),
                'total' => Money::display((int) $items->sum(fn ($line) => $line->quantity * $line->unit_price_minor) + (int) $row->delivery_charge_minor),
                'can_accept' => $counter->can('delivery.requests'),
                'take' => route('staff.delivery.accept', [$branch, $row->id]), 'reject' => route('staff.delivery.decline', [$branch, $row->id]),
            ];
        })->values()->all()]);
    }

    public function accept(Request $request, string $branch, string $deliveryRequest): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $counter->locked(fn (Counter $locked) => Delivery::accept($locked, (int) $deliveryRequest));

        return redirect()->back(fallback: route('staff.delivery.index', $branch))->with('status', 'Request accepted. The kitchen has the order.');
    }

    public function decline(Request $request, string $branch, string $deliveryRequest): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:250']])['reason'] ?? null;
        $counter->locked(fn (Counter $locked) => Delivery::decline($locked, (int) $deliveryRequest, filled($reason) ? trim($reason) : null));

        return redirect()->back(fallback: route('staff.delivery.index', $branch))->with('status', 'Request declined.');
    }

    public function release(Request $request, string $branch, string $deliveryRequest): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $input = $request->validate(['rider_name' => ['required', 'string', 'max:80'], 'rider_phone' => ['required', 'string', 'max:20', 'regex:/\A[0-9+\s()-]{6,20}\z/']]);
        $counter->locked(fn (Counter $locked) => Delivery::release($locked, (int) $deliveryRequest, trim($input['rider_name']), trim($input['rider_phone'])));

        return $this->back($branch, 'Order released for delivery.');
    }

    public function receive(Request $request, string $branch, string $deliveryRequest): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $input = $request->validate(['method' => ['required', Rule::in(array_keys(Counter::METHODS))], 'reference' => ['nullable', 'string', 'max:120'], 'confirmed' => ['accepted']]);
        abort_unless(in_array($input['method'], $counter->methods(), true), 422, 'This payment method is not enabled for the branch.');
        $reference = filled($input['reference'] ?? null) ? trim($input['reference']) : null;
        if ($input['method'] !== 'cash' && $reference === null) {
            return back()->withErrors(['reference' => 'Enter the payment reference for a non-cash payment.']);
        }
        $counter->locked(fn (Counter $locked) => Delivery::receive($locked, (int) $deliveryRequest, $input['method'], $reference));

        return $this->back($branch, 'Payment received and recorded.');
    }

    public function switch(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $on = (bool) $request->validate(['on' => ['required', 'boolean']])['on'];
        $counter->locked(fn (Counter $locked) => Delivery::setSwitch($locked, $on));

        return redirect()->back(fallback: route('staff.delivery.index', $branch))->with('status', 'Home delivery is now '.($on ? 'ON' : 'OFF').'.');
    }

    public function settings(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        abort_unless($counter->can('delivery.manage'), 403);
        $input = $request->validate([
            'slug' => ['required', 'string', 'max:80'], 'charge' => ['required', 'string', Money::INPUT],
            'cuisine' => ['nullable', 'string', 'max:80'], 'marketplace_listed' => ['nullable', 'boolean'],
            'cover' => ['nullable', ...Images::RULES], 'remove_cover' => ['nullable', 'boolean'],
            'hours' => ['nullable', 'array'], 'hours.*.is_open' => ['nullable', 'boolean'],
            'hours.*.opens_at' => ['nullable', 'string', 'max:5'], 'hours.*.closes_at' => ['nullable', 'string', 'max:5'],
        ]);
        $cover = $request->file('cover');
        $counter->locked(function (Counter $locked) use ($input, $cover) {
            if ($input['slug'] !== $locked->branch->delivery_slug) {
                Delivery::saveSlug($locked, $input['slug']);
            }
            Delivery::saveCharge($locked, Money::minor($input['charge']));
            Delivery::saveStorefront($locked, $input['cuisine'] ?? null, (bool) ($input['marketplace_listed'] ?? false), $cover, (bool) ($input['remove_cover'] ?? false));
            Delivery::saveHours($locked, collect($input['hours'] ?? [])->mapWithKeys(fn ($row, $day) => [(int) $day => $row])->all());
        });

        return $this->back($branch, 'Home delivery settings saved.');
    }
}
