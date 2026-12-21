<?php

namespace App\Http\Controllers;

use App\Domain\Inventory\Consumption;
use App\Domain\Pos\BulkMenu;
use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use App\Domain\Pos\Permissions;
use App\Domain\Pos\SlipSize;
use App\Domain\Pos\Tax;
use App\Domain\Pos\VoidPassword;
use App\Domain\Reports\CashCheck;
use App\Models\MenuProduct;
use App\Support\Images;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PosManagementController
{
    /** The old one-page "Menu and settings": it now lives on one short page per topic. */
    public function menu(Request $request, string $branch): RedirectResponse
    {
        $this->manager($request, $branch);

        return to_route('staff.pos.billing', $branch);
    }

    /** Printing, Billing, Tax rates, Void PIN, Others and Who may do what (owner only, as before). */
    public function page(Request $request, string $branch, string $page): View
    {
        $counter = $this->manager($request, $branch);
        abort_unless($counter->staff->role === 'owner', 403);
        $restaurant = $counter->staff->restaurant_id;
        $data = ['counter' => $counter];
        if ($page === 'printing') {
            $data += ['logo' => DB::table('restaurants')->where('id', $restaurant)->value('logo_path') !== null];
        } elseif ($page === 'void-pin') {
            $data += ['voidProtected' => VoidPassword::isSet($counter)];
        } elseif ($page === 'taxes') {
            $data += ['rates' => Tax::rates($restaurant)];
        } elseif ($page === 'access') {
            $permissions = [];
            foreach (Permissions::ROLES as $role) {
                $saved = DB::table('role_permissions')->where('restaurant_id', $restaurant)->where('role', $role)->pluck('allowed', 'permission');
                foreach (array_keys(Permissions::ACTIONS) as $code) {
                    $permissions[$role][$code] = isset($saved[$code]) ? (bool) $saved[$code] : Permissions::default($role, $code);
                }
            }
            $data += ['permissions' => $permissions];
        }

        return view('pos.settings.'.$page, $data);
    }

    /** After saving, go back to the page the form was on. */
    private function backTo(string $branch, string $fallback = 'staff.pos.billing'): RedirectResponse
    {
        return redirect()->back(302, [], route($fallback, $branch));
    }

    public function items(Request $request, string $branch): View
    {
        $counter = $this->manager($request, $branch);
        $restaurant = $counter->staff->restaurant_id;
        $products = MenuProduct::query()->where('restaurant_id', $restaurant)->orderBy('name')->orderBy('id')->simplePaginate(25);
        $ids = $products->getCollection()->modelKeys();

        return view('pos.items', [
            'counter' => $counter, 'products' => $products, 'rates' => Tax::rates($restaurant),
            'taxProfiles' => Tax::profiles($restaurant, $ids),
            'categories' => DB::table('menu_categories')->where('restaurant_id', $restaurant)->orderBy('name')->get()->keyBy('id'),
            'options' => $counter->rows('branch_products')->whereIn('product_id', $ids)->get()->keyBy('product_id'),
        ]);
    }

    public function category(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->manager($request, $branch);
        $input = $request->validate([
            'id' => ['nullable', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:120'],
            'active' => ['required', 'boolean'],
        ]);

        try {
            $counter->locked(function (Counter $counter) use ($input) {
                abort_unless($counter->can('pos.menu'), 403);
                $restaurant = $counter->staff->restaurant_id;
                $values = ['name' => $input['name'], 'active' => (bool) $input['active'], 'updated_at' => now()];
                if (isset($input['id'])) {
                    abort_unless($counter->staff->role === 'owner', 403);
                    $category = DB::table('menu_categories')->where('restaurant_id', $restaurant)->where('id', $input['id']);
                    $category->firstOrFail();
                    $category->update($values);
                } else {
                    DB::table('menu_categories')->insert($values + ['restaurant_id' => $restaurant, 'created_at' => now()]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'A category with this name already exists.']);
        }

        return $this->backTo($branch, 'staff.pos.items')->with('status', 'Category saved.');
    }

    public function product(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->manager($request, $branch);
        $input = $request->validate([
            'id' => ['nullable', 'integer', 'min:1'],
            'category_id' => ['nullable', 'integer', 'min:1'], 'new_category' => ['nullable', 'string', 'max:120'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'price' => ['required', 'string', Money::INPUT],
            'active' => ['required', 'boolean'],
            'photo' => ['nullable', ...Images::RULES], 'remove_photo' => ['sometimes', 'boolean'],
            'taxes' => ['sometimes', 'array'], 'taxes.*' => ['nullable', Rule::in(['excl', 'incl'])],
            'vat_rate' => ['nullable', 'string', 'regex:/\A\d{1,2}(\.\d{1,2})?\z/'], 'vat_mode' => ['nullable', Rule::in(['excl', 'incl', 'none'])],
            'sd_rate' => ['nullable', 'string', 'regex:/\A\d{1,2}(\.\d{1,2})?\z/'], 'sd_mode' => ['nullable', Rule::in(['excl', 'incl', 'none'])],
            'service_rate' => ['nullable', 'string', 'regex:/\A\d{1,2}(\.\d{1,2})?\z/'], 'service_mode' => ['nullable', Rule::in(['excl', 'incl', 'none'])],
        ]);
        $charges = [];
        foreach (array_keys(Tax::KINDS) as $kind) {
            if (($input[$kind.'_mode'] ?? null) === null && ($input[$kind.'_rate'] ?? null) === null) {
                continue;
            }
            [$whole, $fraction] = array_pad(explode('.', $input[$kind.'_rate'] ?? '0', 2), 2, '');
            $bp = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
            if ($bp > 5000) {
                throw ValidationException::withMessages([$kind.'_rate' => 'A rate cannot be above 50%.']);
            }
            $charges[$kind] = ['bp' => $bp, 'mode' => $input[$kind.'_mode'] ?? 'excl'];
        }

        $photo = $request->file('photo');
        $counter->locked(function (Counter $counter) use ($input, $charges, $photo) {
            abort_unless($counter->can('pos.menu'), 403);
            $restaurant = $counter->staff->restaurant_id;
            if (filled($input['new_category'] ?? null) && ! isset($input['id'])) {
                $name = trim($input['new_category']);
                $existing = DB::table('menu_categories')->where('restaurant_id', $restaurant)->where('name', $name)->first();
                $input['category_id'] = $existing?->id ?? DB::table('menu_categories')->insertGetId(['restaurant_id' => $restaurant, 'name' => $name, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
            if (blank($input['category_id'] ?? null)) {
                throw ValidationException::withMessages(['category_id' => 'Choose a category or type a new one.']);
            }
            $category = DB::table('menu_categories')->where('restaurant_id', $restaurant)->where('id', $input['category_id'])->firstOrFail();
            $values = [
                'category_id' => $category->id, 'name' => $input['name'], 'description' => $input['description'] ?? null,
                'price_minor' => Money::minor($input['price']), 'active' => (bool) $input['active'],
            ];
            if (isset($input['id'])) {
                abort_unless($counter->staff->role === 'owner', 403);
                $product = MenuProduct::query()->where('restaurant_id', $restaurant)->findOrFail($input['id']);
                $product->update($values);
            } else {
                $product = MenuProduct::create($values + ['restaurant_id' => $restaurant]);
                DB::table('branch_products')->insert($counter->scope() + ['product_id' => $product->id, 'available' => true]);
            }
            if ($photo || ! empty($input['remove_photo'])) {
                $previous = DB::table('menu_products')->where('restaurant_id', $restaurant)->where('id', $product->id)->value('photo_path');
                DB::table('menu_products')->where('restaurant_id', $restaurant)->where('id', $product->id)
                    ->update(['photo_path' => $photo ? Images::store($photo, $restaurant, 'food', 480) : null]);
                Images::forget($previous);
            }
            if ($counter->staff->role === 'owner' && $charges !== []) {
                $assigned = [];
                foreach ($charges as $kind => $charge) {
                    if ($charge['bp'] > 0 && $charge['mode'] !== 'none') {
                        $assigned[Tax::rateFor($restaurant, $kind, $charge['bp'])] = $charge['mode'] === 'incl';
                    }
                }
                Tax::assign($restaurant, $product->id, $assigned);
            } elseif ($counter->staff->role === 'owner' && isset($input['taxes'])) {
                Tax::assign($restaurant, $product->id, collect($input['taxes'])->filter()->map(fn ($mode) => $mode === 'incl')->mapWithKeys(fn ($incl, $rate) => [(int) $rate => $incl])->all());
            }
        });

        return to_route('staff.pos.items', $branch)->with('status', 'Food item saved.');
    }

    /**
     * Deletes a menu item (owner decision). It leaves the menu and the management list at once. An item that was never sold is removed
     * completely; a sold item keeps a hidden row so old bills and reports still show its name as a deleted item.
     */
    public function deleteProduct(Request $request, string $branch, string $product): RedirectResponse
    {
        $counter = $this->manager($request, $branch);
        abort_unless($counter->staff->role === 'owner', 403);
        $restaurant = $counter->staff->restaurant_id;
        $found = MenuProduct::query()->where('restaurant_id', $restaurant)->findOrFail($product);

        $error = $counter->locked(function (Counter $counter) use ($restaurant, $found): ?string {
            $used = fn (string $table) => DB::table($table)->where('restaurant_id', $restaurant)->where('product_id', $found->id)->exists();
            if ($used('recipes')) {
                return '“'.$found->name.'” has a recipe. Remove the recipe first.';
            }
            $sold = $used('pos_order_lines') || $used('guest_request_lines');
            DB::table('product_taxes')->where('restaurant_id', $restaurant)->where('product_id', $found->id)->delete();
            if ($sold) {
                $found->delete();
            } else {
                DB::table('branch_products')->where('restaurant_id', $restaurant)->where('product_id', $found->id)->delete();
                $found->forceDelete();
            }
            $counter->audit('menu.product_deleted', ['product_id' => $found->id, 'name' => $found->name, 'price_minor' => (int) $found->price_minor, 'had_sales' => $sold]);

            return null;
        });

        return $error ? to_route('staff.pos.items', $branch)->withErrors(['product' => $error]) : to_route('staff.pos.items', $branch)->with('status', 'Menu item deleted.');
    }

    public function taxRate(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->manager($request, $branch);
        abort_unless($counter->staff->role === 'owner', 403);
        $input = $request->validate([
            'id' => ['nullable', 'integer', 'min:1'], 'name' => ['required', 'string', 'max:60'], 'kind' => ['required', Rule::in(array_keys(Tax::KINDS))],
            'rate' => ['required', 'string', 'regex:/\A\d{1,2}(\.\d{1,2})?\z/'], 'is_active' => ['required', 'boolean'],
        ]);
        [$whole, $fraction] = array_pad(explode('.', $input['rate'], 2), 2, '');
        $input['rate_bp'] = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        if ($input['rate_bp'] > 5000) {
            throw ValidationException::withMessages(['rate' => 'A rate cannot be above 50%.']);
        }
        $counter->locked(function (Counter $counter) use ($input) {
            Tax::save($counter->staff->restaurant_id, $input['id'] ?? null, $input);
            $counter->audit('tax.rate_saved', ['name' => $input['name'], 'kind' => $input['kind'], 'rate_bp' => $input['rate_bp'], 'active' => (bool) $input['is_active']]);
        });

        return $this->backTo($branch, 'staff.pos.tax-rates')->with('status', 'Tax rate saved. It applies to new orders only, and only to items you picked it for.');
    }

    public function availability(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->manager($request, $branch);
        $input = $request->validate([
            'product_id' => ['required', 'integer', 'min:1'],
            'price' => ['nullable', 'string', Money::INPUT],
            'available' => ['required', 'boolean'],
        ]);

        $counter->locked(function (Counter $counter) use ($input) {
            abort_unless($counter->can('pos.menu'), 403);
            $product = MenuProduct::query()->where('restaurant_id', $counter->staff->restaurant_id)->findOrFail($input['product_id']);
            DB::table('branch_products')->updateOrInsert($counter->scope() + ['product_id' => $product->id], [
                'available' => (bool) $input['available'],
                'price_minor' => isset($input['price']) ? Money::minor($input['price']) : null,
            ]);
        });

        return to_route('staff.pos.items', $branch);
    }

    public function settings(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->manager($request, $branch);
        abort_unless($counter->staff->role === 'owner', 403);
        $input = $request->validate([
            'mode' => ['required', Rule::in(['pay_first', 'pay_later'])],
            'methods' => ['required', 'array', 'list', 'min:1'],
            'methods.*' => ['distinct', Rule::in(array_keys(Counter::METHODS))],
            'cutoff' => ['sometimes', 'date_format:H:i'],
            'kitchen_output' => ['sometimes', Rule::in(['kds', 'print', 'both'])],
            'receipt_mode' => ['sometimes', Rule::in(['printed', 'digital', 'hybrid'])],
            'receipt_width' => ['sometimes', Rule::in(['58', '80'])],
            'receipt_footer' => ['sometimes', 'nullable', 'string', 'max:120'],
            'reservation_minutes' => ['sometimes', 'integer', 'min:30', 'max:480'],
            'inventory_trigger' => ['sometimes', Rule::in(array_keys(Consumption::TRIGGERS))],
            'cash_settings' => ['sometimes', 'boolean'], 'shifts_enabled' => ['sometimes', 'boolean'],
            'shift_name' => ['sometimes', 'array', 'max:4'], 'shift_name.*' => ['nullable', 'string', 'max:40'],
            'shift_start' => ['sometimes', 'array', 'max:4'], 'shift_start.*' => ['nullable', 'string', 'max:5'],
            'shift_end' => ['sometimes', 'array', 'max:4'], 'shift_end.*' => ['nullable', 'string', 'max:5'],
            'cash_tolerance' => ['sometimes', 'nullable', 'regex:/^\d{1,6}(\.\d{1,2})?$/'],
        ]);

        $counter->locked(function (Counter $counter) use ($input) {
            abort_unless($counter->staff->role === 'owner', 403);
            $outlet = $counter->branch;
            if ($outlet->pos_billing_mode !== $input['mode'] && ($counter->rows('pos_bills')->where('status', 'open')->exists() || $counter->rows('table_visits')->where('status', 'open')->exists())) {
                throw ValidationException::withMessages(['mode' => 'Settle or void all open visits before changing billing mode.']);
            }
            $outlet->pos_billing_mode = $input['mode'];
            $outlet->pos_payment_methods = $input['methods'];
            $outlet->business_day_cutoff = $input['cutoff'] ?? $outlet->business_day_cutoff;
            foreach (['kitchen_output', 'receipt_mode'] as $field) {
                $outlet->{$field} = $input[$field] ?? $outlet->{$field};
            }
            $outlet->inventory_trigger = $input['inventory_trigger'] ?? $outlet->inventory_trigger;
            $outlet->reservation_minutes = (int) ($input['reservation_minutes'] ?? $outlet->reservation_minutes);
            $outlet->receipt_width = (int) ($input['receipt_width'] ?? $outlet->receipt_width);
            if (array_key_exists('receipt_footer', $input)) {
                $outlet->receipt_footer = filled($input['receipt_footer']) ? trim($input['receipt_footer']) : null;
            }
            if (! empty($input['cash_settings'])) {
                $on = ! empty($input['shifts_enabled']);
                $outlet->shifts_enabled = $on;
                $outlet->shifts = $on ? CashCheck::validShifts($input['shift_name'] ?? [], $input['shift_start'] ?? [], $input['shift_end'] ?? [], $outlet->business_day_cutoff ?? '00:00') : $outlet->shifts;
                if (filled($input['cash_tolerance'] ?? null)) {
                    [$whole, $part] = array_pad(explode('.', $input['cash_tolerance']), 2, '');
                    $outlet->cash_tolerance_minor = (int) $whole * 100 + (int) str_pad($part, 2, '0');
                }
            }
            if ($outlet->isDirty()) {
                $counter->audit('settings.changed', [
                    'shifts_enabled' => $outlet->shifts_enabled, 'shifts' => $outlet->shifts, 'cash_tolerance_minor' => $outlet->cash_tolerance_minor,
                    'previous_mode' => $outlet->getOriginal('pos_billing_mode'),
                    'mode' => $input['mode'], 'methods' => $input['methods'],
                    'previous_cutoff' => $outlet->getOriginal('business_day_cutoff'), 'cutoff' => $outlet->business_day_cutoff,
                    'kitchen_output' => $outlet->kitchen_output, 'receipt_mode' => $outlet->receipt_mode, 'receipt_width' => $outlet->receipt_width, 'reservation_minutes' => $outlet->reservation_minutes, 'inventory_trigger' => $outlet->inventory_trigger,
                ]);
                $outlet->save();
            }
        });

        return $this->backTo($branch)->with('status', 'Saved.');
    }

    /** The receipt and bill layout: logo on or off, header and footer text, and whether bills round to the whole taka. */
    public function receiptLayout(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->manager($request, $branch);
        abort_unless($counter->staff->role === 'owner', 403);
        $input = $request->validate([
            'receipt_header' => ['nullable', 'string', 'max:120'], 'receipt_footer' => ['nullable', 'string', 'max:120'],
            'show_logo' => ['required', 'boolean'], 'round_to_taka' => ['required', 'boolean'],
            'logo' => ['nullable', ...Images::RULES], 'remove_logo' => ['sometimes', 'boolean'],
        ]);
        $logo = $request->file('logo');

        $counter->locked(function (Counter $counter) use ($input, $logo) {
            abort_unless($counter->staff->role === 'owner', 403);
            $outlet = $counter->branch;
            $outlet->receipt_header = filled($input['receipt_header'] ?? null) ? trim($input['receipt_header']) : null;
            $outlet->receipt_footer = filled($input['receipt_footer'] ?? null) ? trim($input['receipt_footer']) : null;
            $outlet->receipt_show_logo = (bool) $input['show_logo'];
            $outlet->round_to_taka = (bool) $input['round_to_taka'];
            if ($logo || ! empty($input['remove_logo'])) {
                $previous = DB::table('restaurants')->where('id', $counter->staff->restaurant_id)->value('logo_path');
                DB::table('restaurants')->where('id', $counter->staff->restaurant_id)->update(['logo_path' => $logo ? Images::store($logo, $counter->staff->restaurant_id, 'logo', 320) : null]);
                Images::forget($previous);
            }
            $counter->audit('receipt.layout', ['show_logo' => (bool) $input['show_logo'], 'logo_changed' => (bool) $logo, 'logo_removed' => ! $logo && ! empty($input['remove_logo']), 'round_to_taka' => (bool) $input['round_to_taka']]);
            $outlet->save();
        });

        return $this->backTo($branch, 'staff.pos.printing')->with('status', 'Receipt layout saved.');
    }

    /** How big the writing is on the kitchen token and the money receipt (percent of normal, steps of 5). */
    public function slipSize(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->manager($request, $branch);
        abort_unless($counter->staff->role === 'owner', 403);
        $rules = [];
        foreach (SlipSize::FIELDS as $field) {
            $rules[$field] = ['required', 'integer', 'between:'.SlipSize::MIN.','.SlipSize::MAX, 'multiple_of:5'];
        }
        $input = $request->validate($rules);

        $counter->locked(function (Counter $counter) use ($input) {
            abort_unless($counter->staff->role === 'owner', 403);
            foreach ($input as $field => $value) {
                $counter->branch->{$field} = (int) $value;
            }
            $counter->branch->save();
            $counter->audit('slip.sizes', $input);
        });

        return $this->backTo($branch, 'staff.pos.printing')->with('status', 'Text sizes saved. New slips print with these sizes.');
    }

    /** The void password: the owner sets it here; it is asked for when an order is cancelled, a bill voided or money refunded. */
    public function voidPassword(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->manager($request, $branch);
        abort_unless($counter->staff->role === 'owner', 403);
        $input = $request->validate([
            'current_password' => ['required', 'string', 'max:72'],
            'void_password' => ['required', 'string', 'min:6', 'max:72', 'confirmed'],
        ]);
        if (! Hash::check($input['current_password'], $counter->staff->password)) {
            throw ValidationException::withMessages(['current_password' => 'Your own sign-in password is not correct.']);
        }
        $counter->locked(fn (Counter $locked) => VoidPassword::set($locked, $input['void_password']));

        return $this->backTo($branch, 'staff.pos.void-pin')->with('status', 'Void password saved.');
    }

    public function permissions(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->manager($request, $branch);
        abort_unless($counter->staff->role === 'owner', 403);
        $input = $request->validate([
            'allow' => ['nullable', 'array'],
            'allow.*' => ['array'],
            'allow.*.*' => ['string', Rule::in(array_keys(Permissions::ACTIONS))],
        ]);

        $counter->locked(function (Counter $counter) use ($input) {
            abort_unless($counter->staff->role === 'owner', 403);
            $changes = [];
            foreach (Permissions::ROLES as $role) {
                $chosen = $input['allow'][$role] ?? [];
                foreach (array_keys(Permissions::ACTIONS) as $permission) {
                    $allowed = in_array($permission, $chosen, true);
                    $before = DB::table('role_permissions')->where('restaurant_id', $counter->staff->restaurant_id)->where('role', $role)->where('permission', $permission)->value('allowed');
                    if (($before === null ? Permissions::default($role, $permission) : (bool) $before) !== $allowed) {
                        $changes[] = "{$role}:{$permission}=".($allowed ? 'on' : 'off');
                    }
                    DB::table('role_permissions')->updateOrInsert(
                        ['restaurant_id' => $counter->staff->restaurant_id, 'role' => $role, 'permission' => $permission],
                        ['allowed' => $allowed, 'updated_at' => now(), 'created_at' => now()],
                    );
                }
            }
            if ($changes !== []) {
                $counter->audit('permissions.changed', ['changes' => $changes]);
            }
        });

        return $this->backTo($branch, 'staff.pos.access')->with('status', 'Permissions saved.');
    }

    // ---- bulk menu upload (owner only)

    private function owner(Request $request, string $branch): Counter
    {
        $counter = $this->manager($request, $branch);
        abort_unless($counter->staff->role === 'owner', 403);

        return $counter;
    }

    public function bulk(Request $request, string $branch): View
    {
        return view('pos.bulk', ['counter' => $this->owner($request, $branch), 'header' => BulkMenu::HEADER, 'max' => BulkMenu::MAX_ROWS, 'checked' => null, 'token' => null, 'done' => session('bulk')]);
    }

    public function bulkTemplate(Request $request, string $branch, string $format): BinaryFileResponse
    {
        $this->owner($request, $branch);
        abort_unless(in_array($format, ['xlsx', 'csv'], true), 404);

        return response()->download(BulkMenu::template($format), 'menu-template.'.$format)->deleteFileAfterSend();
    }

    public function bulkCheck(Request $request, string $branch): View
    {
        $counter = $this->owner($request, $branch);
        $request->validate(['file' => ['required', 'file', 'max:2048']]);
        $checked = BulkMenu::check($counter->staff->restaurant_id, BulkMenu::read($request->file('file')));

        return view('pos.bulk', ['counter' => $counter, 'header' => BulkMenu::HEADER, 'max' => BulkMenu::MAX_ROWS, 'checked' => $checked, 'token' => $checked['counts']['add'] > 0 ? BulkMenu::keep($counter, $checked) : null, 'done' => null]);
    }

    public function bulkConfirm(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->owner($request, $branch);
        $token = $request->validate(['token' => ['required', 'uuid']])['token'];
        $result = BulkMenu::commit($counter, $token);
        if ($result === null) {
            return to_route('staff.pos.bulk', $branch)->withErrors(['file' => 'That check has expired or was already used. Upload the file again.']);
        }

        return to_route('staff.pos.bulk', $branch)->with('bulk', $result);
    }

    private function manager(Request $request, string $branch): Counter
    {
        $counter = Counter::open($request->user('staff'), $branch);
        abort_unless($counter->manages(), 403);
        abort_unless($counter->can('pos.menu') || $counter->staff->role === 'owner', 403);

        return $counter;
    }
}
