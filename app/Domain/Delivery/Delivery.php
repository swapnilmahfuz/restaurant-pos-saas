<?php

namespace App\Domain\Delivery;

use App\Domain\Commercial\ModuleAccess;
use App\Domain\Pos\Billing;
use App\Domain\Pos\Counter;
use App\Domain\Pos\Menu;
use App\Domain\Pos\Money;
use App\Support\Images;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Home delivery. A customer sends a request from the public page of a branch; staff look at it, may call the customer, and
 * accept or decline. Acceptance creates a normal Pay Later order (kitchen ticket labelled HOME DELIVERY); nothing touches
 * bills, kitchen, stock or money before that. Payment is cash on delivery and is recorded by staff as "Received payment".
 */
final class Delivery
{
    public const CHANNEL = 'home';

    public const MAX_OPEN_PER_CUSTOMER = 3;

    public const MAX_OPEN_PER_IP = 12;

    /** Minutes after opening and before closing during which the public page stays closed. */
    public const MARGIN_MINUTES = 30;

    /** Words that already mean something on this site, so no branch link may use them. */
    public const RESERVED = ['staff', 'central', 't', 'r', 'my', 'login', 'logout', 'register', 'demo', 'demo-request', 'hooks', 'up', 'storage', 'install', 'admin', 'api', 'css', 'js', 'icons', 'build', 'favicon', 'robots', 'sitemap', 'orders', 'order', 'shop', 'public', 'vendor', 'assets', 'images'];

    // ------------------------------------------------------------------ the link

    public static function normalize(string $text): string
    {
        $text = Str::of(Str::ascii($text))->lower()->replaceMatches('/[^a-z0-9]+/', '-')->trim('-')->limit(60, '')->trim('-')->toString();

        return $text;
    }

    public static function validSlug(string $slug): bool
    {
        return strlen($slug) >= 3 && strlen($slug) <= 60 && preg_match('/\A[a-z0-9]+(-[a-z0-9]+)*\z/', $slug) === 1 && ! in_array($slug, self::RESERVED, true);
    }

    public static function taken(string $slug, ?int $exceptBranch = null): bool
    {
        return DB::table('branches')->where('delivery_slug', $slug)->when($exceptBranch, fn ($query) => $query->where('id', '!=', $exceptBranch))->exists();
    }

    /** Free, valid alternatives to a taken or reserved link. */
    public static function suggestions(string $slug, ?int $exceptBranch = null): array
    {
        $base = Str::limit($slug, 50, '');
        $out = [];
        foreach (['-delivery', '-online', '-home', '-2', '-3', '-bd'] as $suffix) {
            $candidate = trim($base, '-').$suffix;
            if (self::validSlug($candidate) && ! self::taken($candidate, $exceptBranch)) {
                $out[] = $candidate;
            }
            if (count($out) === 3) {
                break;
            }
        }

        return $out;
    }

    /** restaurantname-branchname, or just restaurantname when the restaurant has one branch. */
    public static function proposal(Counter $counter): string
    {
        $restaurant = $counter->staff->restaurant;
        $only = DB::table('branches')->where('restaurant_id', $restaurant->id)->count() === 1;
        $slug = self::normalize($restaurant->name.($only ? '' : ' '.$counter->branch->name));
        if (! self::validSlug($slug)) {
            $slug = 'restaurant-'.$counter->branch->id;
        }

        return self::taken($slug, $counter->branch->id) || ! self::validSlug($slug) ? (self::suggestions($slug, $counter->branch->id)[0] ?? $slug.'-'.$counter->branch->id) : $slug;
    }

    public static function saveSlug(Counter $counter, string $slug): void
    {
        abort_unless($counter->can('delivery.manage'), 403);
        $slug = self::normalize($slug);
        if (! self::validSlug($slug)) {
            throw ValidationException::withMessages(['slug' => 'Use 3 to 60 letters, numbers and single hyphens. Words the site already uses are not allowed.']);
        }
        if (self::taken($slug, $counter->branch->id)) {
            throw ValidationException::withMessages(['slug' => 'This link name is already taken. Try: '.implode(', ', self::suggestions($slug, $counter->branch->id) ?: ['a different name']).'.']);
        }
        try {
            DB::table('branches')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $counter->branch->id)->update(['delivery_slug' => $slug]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => 'This link name was just taken. Choose another.']);
        }
        $counter->audit('delivery.link', ['slug' => $slug]);
    }

    // ------------------------------------------------------------------ settings

    public static function setSwitch(Counter $counter, bool $on): void
    {
        abort_unless($counter->can('delivery.manage'), 403);
        DB::table('branches')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $counter->branch->id)->update(['delivery_switch' => $on]);
        $counter->audit('delivery.switch', ['on' => $on]);
    }

    public static function saveCharge(Counter $counter, int $minor): void
    {
        abort_unless($counter->can('delivery.manage'), 403);
        abort_if($minor > 100_000_00, 422, 'The delivery charge is too large.');
        DB::table('branches')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $counter->branch->id)->update(['delivery_charge_minor' => $minor]);
        $counter->audit('delivery.charge', ['charge_minor' => $minor]);
    }

    /** @param array<int,array{is_open:bool,opens_at:?string,closes_at:?string}> $days */
    public static function saveHours(Counter $counter, array $days): void
    {
        abort_unless($counter->can('delivery.manage'), 403);
        $rows = [];
        foreach (range(0, 6) as $day) {
            $row = $days[$day] ?? ['is_open' => false];
            $open = (bool) ($row['is_open'] ?? false);
            $from = (string) ($row['opens_at'] ?? '');
            $to = (string) ($row['closes_at'] ?? '');
            if ($open) {
                if (! preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $from) || ! preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $to) || $to <= $from) {
                    throw ValidationException::withMessages(['hours' => 'Each open day needs an opening time and a later closing time on the same day.']);
                }
                if ((self::minutes($to) - self::minutes($from)) <= 2 * self::MARGIN_MINUTES) {
                    throw ValidationException::withMessages(['hours' => 'Each open day must be longer than one hour, because ordering opens 30 minutes after opening and stops 30 minutes before closing.']);
                }
            }
            $rows[] = $counter->scope() + ['weekday' => $day, 'is_open' => $open, 'opens_at' => $open ? $from : '00:00', 'closes_at' => $open ? $to : '00:00'];
        }
        DB::table('branch_hours')->where($counter->scope())->delete();
        DB::table('branch_hours')->insert($rows);
        $counter->audit('delivery.hours', ['days' => count(array_filter(array_column($rows, 'is_open')))]);
    }

    public static function hours(int $restaurant, int $branch): array
    {
        return DB::table('branch_hours')->where('restaurant_id', $restaurant)->where('branch_id', $branch)->orderBy('weekday')->get()->keyBy('weekday')->all();
    }

    private static function minutes(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }

    /** Is the order page taking orders right now? The switch, then the day's hours with the 30-minute margins (Bangladesh time). */
    public static function accepting(object $branch, ?\DateTimeInterface $at = null): bool
    {
        if (! $branch->delivery_switch) {
            return false;
        }
        $now = CarbonImmutable::instance($at ?? now())->setTimezone('Asia/Dhaka');
        $hours = DB::table('branch_hours')->where('restaurant_id', $branch->restaurant_id)->where('branch_id', $branch->id)->where('weekday', $now->dayOfWeek)->first();
        if (! $hours || ! $hours->is_open) {
            return false;
        }
        $minute = $now->hour * 60 + $now->minute;

        return $minute >= self::minutes($hours->opens_at) + self::MARGIN_MINUTES && $minute < self::minutes($hours->closes_at) - self::MARGIN_MINUTES;
    }

    // ------------------------------------------------------------------ public side

    /** The branch behind a link, or null for every kind of failure. The module must be granted at all three levels. */
    public static function resolve(string $slug): ?object
    {
        if (! self::validSlug($slug)) {
            return null;
        }
        $branch = DB::table('branches')->where('delivery_slug', $slug)->first();
        if (! $branch) {
            return null;
        }
        $access = app(ModuleAccess::class);
        foreach (['pos', 'delivery'] as $module) {
            if (! $access->branchHasModule($branch->restaurant_id, $branch->id, $module)) {
                return null;
            }
        }
        $branch->restaurant_name = DB::table('restaurants')->where('id', $branch->restaurant_id)->value('name');

        return $branch;
    }

    public static function menu(object $branch)
    {
        return Menu::forBranch($branch->restaurant_id, $branch->id)->addSelect('p.photo_path')->orderBy('c.name')->orderBy('p.name')->orderBy('p.id')->limit(300)->get()->groupBy('category');
    }

    /** Best sellers of the last 30 days from real sales (not demo or trial data). Nothing is claimed until there are sales. */
    public static function popular(object $branch, int $limit = 6): array
    {
        return DB::table('pos_order_lines as l')
            ->join('pos_orders as o', fn ($join) => $join->on('o.restaurant_id', '=', 'l.restaurant_id')->on('o.branch_id', '=', 'l.branch_id')->on('o.id', '=', 'l.order_id'))
            ->join('pos_bills as b', fn ($join) => $join->on('b.restaurant_id', '=', 'o.restaurant_id')->on('b.branch_id', '=', 'o.branch_id')->on('b.id', '=', 'o.bill_id'))
            ->where('l.restaurant_id', $branch->restaurant_id)->where('l.branch_id', $branch->id)
            ->where('o.status', 'accepted')->where('b.simulated', false)->where('o.created_at', '>=', now()->subDays(30))
            ->groupBy('l.product_id')->havingRaw('SUM(l.quantity) >= 3')->orderByRaw('SUM(l.quantity) DESC')->limit($limit)->pluck('l.product_id')->all();
    }

    /** Other restaurants whose owners chose to appear in the marketplace and that central has not blocked. Live ones only. */
    public static function others(object $branch, int $limit = 12): array
    {
        $rows = DB::table('branches as b')->join('restaurants as r', 'r.id', '=', 'b.restaurant_id')
            ->where('b.marketplace_listed', true)->where('b.marketplace_blocked', false)->whereNotNull('b.delivery_slug')
            ->where('b.id', '!=', $branch->id)->orderBy('b.id')->limit(60)
            ->get(['b.id', 'b.restaurant_id', 'b.name as branch_name', 'b.delivery_slug', 'b.delivery_switch', 'b.delivery_cuisine', 'b.delivery_cover_path', 'b.delivery_charge_minor', 'r.name as restaurant_name']);
        $access = app(ModuleAccess::class);
        $out = [];
        foreach ($rows as $row) {
            if ($access->branchHasModule($row->restaurant_id, $row->id, 'pos') && $access->branchHasModule($row->restaurant_id, $row->id, 'delivery')) {
                $row->accepting = self::accepting((object) ['id' => $row->id, 'restaurant_id' => $row->restaurant_id, 'delivery_switch' => $row->delivery_switch]);
                $out[] = $row;
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /** "Orders until 9:30 PM" for today, or null when the branch is closed all day. */
    public static function closesLine(object $branch): ?string
    {
        $now = CarbonImmutable::now('Asia/Dhaka');
        $hours = DB::table('branch_hours')->where('restaurant_id', $branch->restaurant_id)->where('branch_id', $branch->id)->where('weekday', $now->dayOfWeek)->first();
        if (! $hours || ! $hours->is_open) {
            return null;
        }
        $last = self::minutes($hours->closes_at) - self::MARGIN_MINUTES;

        return CarbonImmutable::createFromTime(intdiv($last, 60), $last % 60, 0, 'Asia/Dhaka')->format('g:i A');
    }

    public static function saveStorefront(Counter $counter, ?string $cuisine, bool $listed, ?UploadedFile $cover, bool $removeCover): void
    {
        abort_unless($counter->can('delivery.manage'), 403);
        $changes = ['delivery_cuisine' => filled($cuisine) ? trim($cuisine) : null, 'marketplace_listed' => $listed];
        if ($cover || $removeCover) {
            $previous = DB::table('branches')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $counter->branch->id)->value('delivery_cover_path');
            $changes['delivery_cover_path'] = $cover ? Images::store($cover, $counter->staff->restaurant_id, 'cover', 1200) : null;
            Images::forget($previous);
        }
        DB::table('branches')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $counter->branch->id)->update($changes);
        $counter->audit('delivery.storefront', ['listed' => $listed, 'cover_changed' => (bool) $cover, 'cover_removed' => ! $cover && $removeCover]);
    }

    public static function openCount(string $column, mixed $value): int
    {
        return DB::table('delivery_requests')->where($column, $value)->whereIn('status', ['pending', 'accepted'])->whereNull('released_at')->count();
    }

    /**
     * Store a request. It is only a request: no bill, order, payment, kitchen ticket or stock is touched.
     *
     * @param  array<int,array{quantity:int,note:?string}>  $items  by product id
     * @return array{0:int,1:bool} request id and whether it is new
     */
    public static function submit(object $branch, object $customer, string $key, array $items, string $name, string $phone, string $address, ?string $note, string $ip): array
    {
        return DB::transaction(function () use ($branch, $customer, $key, $items, $name, $phone, $address, $note, $ip) {
            // lock the account so two quick submissions cannot both pass the limit
            DB::table('shop_customers')->where('id', $customer->id)->lockForUpdate()->first();
            $existing = DB::table('delivery_requests')->where('shop_customer_id', $customer->id)->where('request_key', $key)->first();
            if ($existing) {
                abort_unless((int) $existing->branch_id === (int) $branch->id && (int) $existing->restaurant_id === (int) $branch->restaurant_id, 409);

                return [(int) $existing->id, false];
            }
            $fresh = DB::table('branches')->where('restaurant_id', $branch->restaurant_id)->where('id', $branch->id)->first();
            if (! self::accepting($fresh)) {
                throw ValidationException::withMessages(['order' => 'This restaurant is not taking home delivery orders right now.']);
            }
            $hash = hash_hmac('sha256', $ip, (string) config('app.key'));
            if (self::openCount('shop_customer_id', $customer->id) >= self::MAX_OPEN_PER_CUSTOMER) {
                throw ValidationException::withMessages(['order' => 'You already have '.self::MAX_OPEN_PER_CUSTOMER.' orders on the way. You can order again once one of them has been handed to the rider.']);
            }
            if (self::openCount('ip_hash', $hash) >= self::MAX_OPEN_PER_IP) {
                throw ValidationException::withMessages(['order' => 'Too many orders are waiting from this connection. Please try again a little later.']);
            }
            $menu = Menu::forBranch($branch->restaurant_id, $branch->id)->whereIn('p.id', array_keys($items))->get()->keyBy('id');
            $scope = ['restaurant_id' => $branch->restaurant_id, 'branch_id' => $branch->id];
            $lines = [];
            foreach ($items as $product => $item) {
                $row = $menu->get($product);
                if (! $row) {
                    throw ValidationException::withMessages(['order' => 'An item is no longer available. Please check your cart again.']);
                }
                $lines[] = $scope + ['product_id' => $row->id, 'product_name' => $row->name, 'unit_price_minor' => $row->price_minor, 'quantity' => $item['quantity'], 'note' => $item['note']];
            }
            $request = DB::table('delivery_requests')->insertGetId($scope + [
                'shop_customer_id' => $customer->id, 'request_key' => $key, 'status' => 'pending', 'name' => $name, 'phone' => $phone,
                'address' => $address, 'note' => $note, 'delivery_charge_minor' => (int) $fresh->delivery_charge_minor, 'ip_hash' => $hash, 'created_at' => now(),
            ]);
            DB::table('delivery_request_lines')->insert(array_map(fn ($line) => $line + ['request_id' => $request], $lines));

            return [$request, true];
        }, 5);
    }

    /** What the customer sees: one of pending, preparing, ontheway, delivered, declined. */
    public static function stage(object $row): string
    {
        return match (true) {
            $row->status === 'declined' => 'declined',
            $row->status === 'pending' => 'pending',
            $row->delivered_at !== null => 'delivered',
            $row->released_at !== null => 'ontheway',
            default => 'preparing',
        };
    }

    // ------------------------------------------------------------------ staff side

    public static function pending(Counter $counter): int
    {
        return $counter->rows('delivery_requests')->where('status', 'pending')->count();
    }

    public static function total(Counter $counter, int $request): int
    {
        $lines = $counter->rows('delivery_request_lines')->where('request_id', $request)->get();

        return (int) $lines->sum(fn ($line) => $line->quantity * $line->unit_price_minor) + (int) $counter->rows('delivery_requests')->where('id', $request)->value('delivery_charge_minor');
    }

    public static function decline(Counter $counter, int $id, ?string $reason): void
    {
        abort_unless($counter->can('delivery.requests'), 403);
        $request = self::pendingRow($counter, $id);
        $counter->rows('delivery_requests')->where('id', $request->id)->update(['status' => 'declined', 'decided_by' => $counter->staff->id, 'decided_at' => now(), 'decision_reason' => $reason]);
        $counter->audit('delivery.declined', ['request_id' => $id]);
    }

    /** Accept: the request becomes a Pay Later order for the kitchen. Safe to repeat. */
    public static function accept(Counter $counter, int $id): int
    {
        abort_unless($counter->can('delivery.requests'), 403);
        $request = $counter->rows('delivery_requests')->where('id', $id)->lockForUpdate()->firstOrFail();
        if ($request->status === 'accepted') {
            return (int) $request->bill_id;
        }
        abort_unless($request->status === 'pending', 409, 'This request was already decided.');
        $menu = Menu::available($counter)->get()->keyBy('id');
        $rows = $counter->rows('delivery_request_lines')->where('request_id', $id)->orderBy('id')->get();
        $missing = $rows->filter(fn ($row) => ! $menu->has($row->product_id))->pluck('product_name');
        abort_if($missing->isNotEmpty(), 409, 'No longer available: '.$missing->unique()->implode(', ').'. Decline the request and ask the customer to order again.');
        $lines = [];
        foreach ($rows as $row) {
            $lines[] = ['product_id' => (int) $row->product_id, 'quantity' => (int) $row->quantity, 'unit_price_minor' => (int) $menu[$row->product_id]->price_minor, 'note' => $row->note];
        }
        $charge = (int) $request->delivery_charge_minor;
        $input = ['action' => 'order', 'key' => self::key('accept', $id), 'mode' => 'pay_later', 'home_delivery_id' => $id, 'lines' => $lines];
        if ($charge > 0) {
            $product = self::chargeProduct($counter->staff->restaurant_id);
            $input['home_charge_product'] = $product;
            $input['lines'][] = ['product_id' => $product, 'quantity' => 1, 'unit_price_minor' => $charge, 'note' => null];
        }
        $billing = app(Billing::class);
        [, $amounts] = $billing->pricing($counter, $input['lines'], $input + ['home_charge' => $charge], false);
        [$total] = $billing->rounded($counter, array_sum($amounts) - 2 * $amounts['discount_minor']);
        $input['expected_total'] = Money::display($total);

        return $billing->execute($counter, $input);
    }

    public static function release(Counter $counter, int $id, string $rider, string $phone): void
    {
        abort_unless($counter->can('delivery.requests'), 403);
        $request = $counter->rows('delivery_requests')->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless($request->status === 'accepted' && $request->released_at === null, 409, 'This order was already released or is not accepted.');
        $ready = $counter->rows('pos_orders')->where('id', $request->order_id)->where('status', 'accepted')->where('preparation_status', 'ready')->exists();
        abort_unless($ready, 409, 'The kitchen has not marked this order ready yet.');
        $counter->rows('delivery_requests')->where('id', $id)->update(['released_at' => now(), 'released_by' => $counter->staff->id, 'rider_name' => $rider, 'rider_phone' => $phone]);
        $counter->audit('delivery.released', ['request_id' => $id, 'order_id' => $request->order_id]);
    }

    /** Staff record the money at handover. This is the normal settlement of the bill, so sales and accounts see it. */
    public static function receive(Counter $counter, int $id, string $method, ?string $reference): int
    {
        abort_unless($counter->can('delivery.requests') && $counter->can('pos.settle'), 403);
        $request = $counter->rows('delivery_requests')->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless($request->status === 'accepted' && $request->released_at !== null && $request->delivered_at === null, 409, 'Release the order to a rider first, or the payment was already received.');
        $due = app(Billing::class)->totals($counter, (int) $request->bill_id)['total_minor'];
        $bill = app(Billing::class)->execute($counter, [
            'action' => 'settle', 'key' => self::key('settle', $id), 'bill_id' => (int) $request->bill_id,
            'method' => $method, 'paid_amount' => Money::display($due), 'reference' => $reference, 'confirmed' => true,
        ]);
        $counter->rows('delivery_requests')->where('id', $id)->update(['delivered_at' => now()]);

        return $bill;
    }

    private static function pendingRow(Counter $counter, int $id): object
    {
        $request = $counter->rows('delivery_requests')->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless($request->status === 'pending', 409, 'This request was already decided.');

        return $request;
    }

    /** A fixed idempotency key per request and step, so a repeat can never create a second order or payment. */
    public static function key(string $step, int $id): string
    {
        $hash = sha1('home-delivery|'.$step.'|'.$id);

        return substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-4'.substr($hash, 13, 3).'-a'.substr($hash, 17, 3).'-'.substr($hash, 20, 12);
    }

    /**
     * The hidden "Home delivery charge" product of a restaurant: kept deleted and inactive so it never appears in menus, and
     * used only for the charge line of an accepted request.
     */
    public static function chargeProduct(int $restaurant): int
    {
        $id = DB::table('menu_products')->where('restaurant_id', $restaurant)->where('is_system', true)->value('id');
        if ($id) {
            return (int) $id;
        }
        $category = DB::table('menu_categories')->where('restaurant_id', $restaurant)->where('name', 'Home delivery (system)')->value('id')
            ?? DB::table('menu_categories')->insertGetId(['restaurant_id' => $restaurant, 'name' => 'Home delivery (system)', 'active' => false, 'created_at' => now(), 'updated_at' => now()]);

        return (int) DB::table('menu_products')->insertGetId([
            'restaurant_id' => $restaurant, 'category_id' => $category, 'name' => 'Home delivery charge', 'price_minor' => 0, 'active' => false,
            'is_system' => true, 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => now(),
        ]);
    }

    /** Product ids of system lines, which the kitchen never sees. */
    public static function systemProducts(int $restaurant): array
    {
        return DB::table('menu_products')->where('restaurant_id', $restaurant)->where('is_system', true)->pluck('id')->all();
    }
}
