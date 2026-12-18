<?php

namespace App\Http\Controllers;

use App\Domain\Crm\Customers;
use App\Domain\Delivery\Delivery;
use App\Domain\Pos\Menu;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The public order page of a branch (home delivery). Nothing is created until staff accept the request. */
class ShopController
{
    private function branch(string $slug): object
    {
        $branch = Delivery::resolve($slug);
        if (! $branch) {
            abort(response()->view('shop.unavailable', [], 404));
        }

        return $branch;
    }

    public function show(string $slug): View
    {
        $branch = $this->branch($slug);

        return view('shop.menu', [
            'branch' => $branch, 'slug' => $slug, 'open' => Delivery::accepting($branch),
            'products' => Delivery::menu($branch), 'cart' => session('shop_cart.'.$slug, []),
            'customer' => Auth::guard('customer')->user(),
        ]);
    }

    /** Step one: keep the chosen quantities in the session and show the summary. */
    public function review(Request $request, string $slug): RedirectResponse
    {
        $branch = $this->branch($slug);
        $input = $request->validate(['items' => ['required', 'array', 'max:300'], 'items.*.quantity' => ['nullable', 'integer', 'min:0', 'max:20'], 'items.*.note' => ['nullable', 'string', 'max:120']]);
        $items = [];
        foreach ($input['items'] as $product => $item) {
            if ((! is_int($product) && ! ctype_digit((string) $product)) || (int) ($item['quantity'] ?? 0) < 1) {
                continue;
            }
            $items[(int) $product] = ['quantity' => (int) $item['quantity'], 'note' => filled($item['note'] ?? null) ? trim($item['note']) : null];
        }
        if (! $items) {
            throw ValidationException::withMessages(['items' => 'Choose at least one item.']);
        }
        if (count($items) > 30) {
            throw ValidationException::withMessages(['items' => 'Please choose at most 30 different items.']);
        }
        session(['shop_cart.'.$slug => $items]);

        return redirect()->route('shop.cart', $slug);
    }

    public function cart(string $slug): View|RedirectResponse
    {
        $branch = $this->branch($slug);
        $cart = session('shop_cart.'.$slug, []);
        if (! $cart) {
            return redirect()->route('shop.show', $slug);
        }
        $menu = Menu::forBranch($branch->restaurant_id, $branch->id)->whereIn('p.id', array_keys($cart))->get()->keyBy('id');
        $lines = [];
        foreach ($cart as $product => $item) {
            if ($menu->has($product)) {
                $lines[] = ['name' => $menu[$product]->name, 'price' => (int) $menu[$product]->price_minor, 'quantity' => $item['quantity'], 'note' => $item['note']];
            }
        }
        $subtotal = array_sum(array_map(fn ($line) => $line['price'] * $line['quantity'], $lines));
        $customer = Auth::guard('customer')->user();

        return view('shop.cart', [
            'branch' => $branch, 'slug' => $slug, 'lines' => $lines, 'subtotal' => $subtotal, 'charge' => (int) $branch->delivery_charge_minor,
            'missing' => count($lines) < count($cart), 'open' => Delivery::accepting($branch), 'customer' => $customer, 'key' => (string) Str::uuid(),
        ]);
    }

    public function order(Request $request, string $slug): RedirectResponse
    {
        $branch = $this->branch($slug);
        $customer = Auth::guard('customer')->user();
        if (! $customer) {
            return redirect()->route('shop.signin', ['next' => '/'.$slug.'/cart']);
        }
        $input = $request->validate([
            'key' => ['required', 'uuid'], 'name' => ['required', 'string', 'max:80'], 'phone' => ['required', 'string', 'max:25'],
            'address' => ['required', 'string', 'min:8', 'max:250'], 'note' => ['nullable', 'string', 'max:250'],
        ]);
        $cart = session('shop_cart.'.$slug, []);
        if (! $cart) {
            throw ValidationException::withMessages(['order' => 'Your cart is empty.']);
        }
        try {
            $phone = Customers::phone($input['phone']);
        } catch (ValidationException) {
            throw ValidationException::withMessages(['phone' => 'Enter a valid mobile number.']);
        }
        [$id] = Delivery::submit($branch, $customer, strtolower($input['key']), $cart, trim($input['name']), (string) $phone, trim($input['address']), filled($input['note'] ?? null) ? trim($input['note']) : null, (string) $request->ip());
        $request->session()->forget('shop_cart.'.$slug);

        return redirect()->route('shop.order', $id);
    }
}
