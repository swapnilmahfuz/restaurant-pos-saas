<?php

namespace App\Http\Controllers;

use App\Domain\Crm\Customers;
use App\Domain\Delivery\Delivery;
use App\Domain\Pos\Menu;
use App\Support\Images;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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
        session(['shop_last' => $slug]);
        $products = Delivery::menu($branch);
        $popular = Delivery::popular($branch);

        return view('shop.menu', [
            'branch' => $branch, 'slug' => $slug, 'open' => Delivery::accepting($branch), 'closesLine' => Delivery::closesLine($branch),
            'products' => $products, 'popular' => $popular ? $products->flatten()->whereIn('id', $popular)->values() : collect(),
            'cart' => $this->items($slug), 'customer' => Auth::guard('customer')->user(),
            'hasLogo' => DB::table('restaurants')->where('id', $branch->restaurant_id)->whereNotNull('logo_path')->exists(),
            'others' => Delivery::others($branch),
        ]);
    }

    /** The cart belongs to one restaurant at a time; this is its items when it is for this link, else none. */
    private function items(string $slug): array
    {
        $cart = session('shop_cart');

        return is_array($cart) && ($cart['slug'] ?? null) === $slug ? ($cart['items'] ?? []) : [];
    }

    public function logo(string $slug)
    {
        $branch = $this->branch($slug);

        return Images::response(DB::table('restaurants')->where('id', $branch->restaurant_id)->value('logo_path'));
    }

    public function cover(string $slug)
    {
        return Images::response($this->branch($slug)->delivery_cover_path);
    }

    /** A food photo, only for an item this branch sells right now. */
    public function photo(string $slug, string $product)
    {
        $branch = $this->branch($slug);
        $row = Menu::forBranch($branch->restaurant_id, $branch->id)->addSelect('p.photo_path')->where('p.id', $product)->first();
        abort_unless($row, 404);

        return Images::response($row->photo_path);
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
        $current = session('shop_cart');
        if (is_array($current) && ! empty($current['items']) && ($current['slug'] ?? null) !== $slug) {
            // one order comes from one restaurant: ask before the other cart is replaced
            session(['shop_pending' => ['slug' => $slug, 'items' => $items]]);

            return redirect()->route('shop.replace', $slug);
        }
        session(['shop_cart' => ['slug' => $slug, 'items' => $items]]);

        return redirect()->route('shop.cart', $slug);
    }

    public function replaceForm(string $slug): View|RedirectResponse
    {
        $this->branch($slug);
        $pending = session('shop_pending');
        $current = session('shop_cart');
        if (! is_array($pending) || ($pending['slug'] ?? null) !== $slug || ! is_array($current)) {
            return redirect()->route('shop.show', $slug);
        }
        $old = Delivery::resolve((string) ($current['slug'] ?? ''));

        return view('shop.replace', ['slug' => $slug, 'branch' => Delivery::resolve($slug), 'old' => $old, 'oldSlug' => $current['slug'] ?? null]);
    }

    public function replace(Request $request, string $slug): RedirectResponse
    {
        $this->branch($slug);
        $pending = session('shop_pending');
        $current = session('shop_cart');
        $keep = $request->input('choice') === 'keep';
        $request->session()->forget('shop_pending');
        if ($keep || ! is_array($pending) || ($pending['slug'] ?? null) !== $slug) {
            return redirect()->route('shop.show', is_array($current) && ! empty($current['slug']) ? $current['slug'] : $slug);
        }
        session(['shop_cart' => $pending]);

        return redirect()->route('shop.cart', $slug);
    }

    public function cart(string $slug): View|RedirectResponse
    {
        $branch = $this->branch($slug);
        $cart = $this->items($slug);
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
        $cart = $this->items($slug);
        if (! $cart) {
            throw ValidationException::withMessages(['order' => 'Your cart is empty.']);
        }
        try {
            $phone = Customers::phone($input['phone']);
        } catch (ValidationException) {
            throw ValidationException::withMessages(['phone' => 'Enter a valid mobile number.']);
        }
        [$id] = Delivery::submit($branch, $customer, strtolower($input['key']), $cart, trim($input['name']), (string) $phone, trim($input['address']), filled($input['note'] ?? null) ? trim($input['note']) : null, (string) $request->ip());
        $request->session()->forget('shop_cart');

        return redirect()->route('shop.order', $id);
    }
}
