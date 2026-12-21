<?php

namespace App\Http\Controllers;

use App\Domain\Crm\Customers;
use App\Domain\Pos\Menu;
use App\Domain\Pos\Money;
use App\Domain\Tables\Floor;
use App\Support\Images;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Public QR pages. Nothing here identifies a guest, and every failure looks the same. */
class GuestController
{
    private function table(string $token): object
    {
        $table = Floor::resolve($token);
        if (! $table) {
            abort(response()->view('guest.unavailable', [], 404));
        }

        return $table;
    }

    public function show(string $token): View
    {
        $table = $this->table($token);
        $cart = session('guest_cart');

        return view('guest.menu', [
            'table' => $table, 'token' => $token, 'hasLogo' => $this->hasLogo($table),
            'cart' => is_array($cart) && ($cart['token'] ?? null) === $token ? ($cart['items'] ?? []) : [],
            'products' => Menu::forBranch($table->restaurant_id, $table->branch_id)->addSelect('p.photo_path')->orderBy('c.name')->orderBy('p.name')->orderBy('p.id')->limit(300)->get()->groupBy('category'),
        ]);
    }

    /** Step two: the guest sees what was chosen, with a note and the optional details, before placing the order. Nothing is stored yet. */
    public function review(Request $request, string $token): View|RedirectResponse
    {
        $table = $this->table($token);
        $input = $request->validate([
            'items' => ['required', 'array', 'max:300'],
            'items.*.quantity' => ['nullable', 'integer', 'min:0', 'max:20'],
            'items.*.note' => ['nullable', 'string', 'max:120'],
        ]);
        $items = $this->items($input['items']);
        session(['guest_cart' => ['token' => $token, 'items' => $items]]);
        $menu = Menu::forBranch($table->restaurant_id, $table->branch_id)->whereIn('p.id', array_keys($items))->get()->keyBy('id');
        $lines = collect($items)->filter(fn ($item, $id) => $menu->has($id))->map(fn ($item, $id) => (object) [
            'id' => $id, 'name' => $menu[$id]->name, 'price_minor' => (int) $menu[$id]->price_minor, 'quantity' => $item['quantity'], 'note' => $item['note'],
        ])->values();
        if ($lines->isEmpty()) {
            return redirect()->route('guest.table', $token)->withErrors(['items' => 'Those items are no longer available. Please choose again.']);
        }

        return view('guest.review', [
            'table' => $table, 'token' => $token, 'hasLogo' => $this->hasLogo($table), 'key' => (string) Str::uuid(),
            'askCustomer' => Customers::enabled($table->restaurant_id, $table->branch_id), 'lines' => $lines,
            'total' => (int) $lines->sum(fn ($line) => $line->price_minor * $line->quantity),
        ]);
    }

    public function logo(string $token)
    {
        $table = $this->table($token);

        return Images::response(DB::table('restaurants')->where('id', $table->restaurant_id)->value('logo_path'));
    }

    /** A food photo, only for an item this branch sells right now. */
    public function photo(string $token, string $product)
    {
        $table = $this->table($token);
        $row = Menu::forBranch($table->restaurant_id, $table->branch_id)->addSelect('p.photo_path')->where('p.id', $product)->first();
        abort_unless($row, 404);

        return Images::response($row->photo_path);
    }

    private function hasLogo(object $table): bool
    {
        return DB::table('restaurants')->where('id', $table->restaurant_id)->whereNotNull('logo_path')->exists();
    }

    /** @return array<int, array{quantity:int, note:?string}> */
    private function items(array $input): array
    {
        $items = [];
        foreach ($input as $product => $item) {
            if (! is_int($product) && ! ctype_digit((string) $product)) {
                throw ValidationException::withMessages(['items' => 'Invalid item.']);
            }
            if ((int) ($item['quantity'] ?? 0) > 0) {
                $items[(int) $product] = ['quantity' => (int) $item['quantity'], 'note' => filled($item['note'] ?? null) ? trim($item['note']) : null];
            }
        }
        if (! $items) {
            throw ValidationException::withMessages(['items' => 'Choose at least one item.']);
        }
        if (count($items) > 30) {
            throw ValidationException::withMessages(['items' => 'Please choose at most 30 different items.']);
        }

        return $items;
    }

    public function submit(Request $request, string $token): RedirectResponse
    {
        $table = $this->table($token);
        $input = $request->validate([
            'key' => ['required', 'uuid'],
            'items' => ['required', 'array', 'max:300'],
            'items.*.quantity' => ['nullable', 'integer', 'min:0', 'max:20'],
            'items.*.note' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:250'],
            'customer_name' => ['nullable', 'string', 'max:80'], 'customer_phone' => ['nullable', 'string', 'max:25'], 'marketing_consent' => ['nullable', 'boolean'],
        ]);
        $customer = [];
        if (Customers::enabled($table->restaurant_id, $table->branch_id) && (filled($input['customer_name'] ?? null) || filled($input['customer_phone'] ?? null))) {
            $customer = ['name' => filled($input['customer_name'] ?? null) ? trim($input['customer_name']) : null, 'phone' => Customers::phone($input['customer_phone'] ?? null), 'consent' => (bool) ($input['marketing_consent'] ?? false)];
        }
        $items = $this->items($input['items']);
        [$key] = Floor::submitGuest($table, strtolower($input['key']), $items, filled($input['note'] ?? null) ? trim($input['note']) : null, $customer);

        session()->forget('guest_cart');

        return redirect()->route('guest.status', [$token, $key]);
    }

    public function status(string $token, string $key): View
    {
        $table = $this->table($token);
        $record = Floor::guestRequest($table, strtolower($key));
        abort_unless($record, 404);
        $lines = DB::table('guest_request_lines')->where('request_id', $record->id)->orderBy('id')->get();

        return view('guest.status', [
            'table' => $table, 'token' => $token, 'hasLogo' => $this->hasLogo($table), 'record' => $record, 'lines' => $lines,
            'total' => Money::display((int) $lines->sum(fn ($line) => $line->unit_price_minor * $line->quantity)),
        ]);
    }
}
