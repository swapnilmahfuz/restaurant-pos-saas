<?php

namespace App\Domain\Crm;

use App\Domain\Commercial\ModuleAccess;
use App\Domain\Pos\Counter;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Optional customer capture and the restaurant-wide customer list. Collecting a name or phone is never required to order or
 * pay. Marketing consent is a separate, unticked-by-default choice and every change is kept in customer_consents.
 */
final class Customers
{
    /** Phones are kept as +<digits> so the same person matches however it was typed. */
    public static function phone(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        $digits = preg_replace('/[\s().-]/', '', $raw);
        if (str_starts_with($digits, '00')) {
            $digits = '+'.substr($digits, 2);
        }
        if (preg_match('/\A01[3-9][0-9]{8}\z/', $digits)) {
            $digits = '+88'.$digits;                       // Bangladesh mobile written locally
        } elseif (preg_match('/\A8801[3-9][0-9]{8}\z/', $digits)) {
            $digits = '+'.$digits;
        }
        if (! preg_match('/\A\+?[1-9][0-9]{6,14}\z/', $digits)) {
            throw ValidationException::withMessages(['customer_phone' => 'Enter a phone number with 7 to 15 digits, or leave it empty.']);
        }

        return str_starts_with($digits, '+') ? $digits : '+'.$digits;
    }

    /** Capture needs the CRM module granted to the branch (restaurant and branch) and the staff member's permission. */
    public static function canCapture(Counter $counter): bool
    {
        return $counter->can('crm.capture') && self::enabled($counter->staff->restaurant_id, $counter->branch->id);
    }

    public static function enabled(int $restaurant, int $branch): bool
    {
        return app(ModuleAccess::class)->branchHasModule($restaurant, $branch, 'crm');
    }

    public const DEFAULT_CONSENT = 'I agree to receive offers and news.';

    /** The one consent wording of the restaurant (owner written); a plain default until the owner writes one. */
    public static function consentText(int $restaurant): string
    {
        return DB::table('restaurants')->where('id', $restaurant)->value('customer_consent_text') ?: self::DEFAULT_CONSENT;
    }

    public static function saveConsentText(Counter $counter, ?string $text): void
    {
        abort_unless($counter->staff->role === 'owner', 403);
        $text = filled($text) ? trim($text) : null;
        DB::table('restaurants')->where('id', $counter->staff->restaurant_id)->update(['customer_consent_text' => $text, 'updated_at' => now()]);
        $counter->audit('customer.consent_text', ['custom' => $text !== null]);
    }

    /** True when the input names a customer at all. A lone consent tick without a name or phone is ignored. */
    public static function given(array $input): bool
    {
        return filled($input['customer_name'] ?? null) || filled($input['customer_phone'] ?? null);
    }

    /**
     * Find or create the customer for a name and/or phone. An existing phone matches the existing customer; its stored
     * details are never overwritten by a till entry. Consent can only be switched ON here, never silently off.
     */
    public static function capture(Counter $counter, array $input, string $source): ?int
    {
        if (! self::given($input)) {
            return null;
        }

        return self::upsert($counter->staff->restaurant_id, $counter->branch->id, $counter->staff->id, $input['customer_name'] ?? null, $input['customer_phone'] ?? null, (bool) ($input['marketing_consent'] ?? false), $source);
    }

    public static function upsert(int $restaurant, int $branch, ?int $staff, ?string $name, ?string $phone, bool $consent, string $source): int
    {
        $name = filled($name) ? mb_substr(trim(preg_replace('/\s+/u', ' ', $name)), 0, 80) : null;
        $phone = self::phone($phone);
        $find = fn () => $phone === null ? null : DB::table('customers')->where('restaurant_id', $restaurant)->where('phone', $phone)->whereNull('anonymized_at')->lockForUpdate()->first();
        $row = $find();
        if (! $row) {
            try {
                $id = DB::table('customers')->insertGetId([
                    'restaurant_id' => $restaurant, 'name' => $name, 'phone' => $phone, 'marketing_consent' => false, 'first_branch_id' => $branch,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                $row = $find();   // another till created the same phone a moment ago
            }
        }
        $id = $row->id ?? $id;
        if ($consent && ! ($row->marketing_consent ?? false)) {
            self::consent($restaurant, $id, true, $source, $staff, $branch);
        }
        if ($row && $row->name === null && $name !== null) {
            DB::table('customers')->where('restaurant_id', $restaurant)->where('id', $id)->update(['name' => $name, 'updated_at' => now()]);   // fills a blank only
        }

        return (int) $id;
    }

    public static function consent(int $restaurant, int $customer, bool $consent, string $source, ?int $staff, ?int $branch): void
    {
        DB::table('customers')->where('restaurant_id', $restaurant)->where('id', $customer)->update(['marketing_consent' => $consent, 'consent_updated_at' => now(), 'updated_at' => now()]);
        DB::table('customer_consents')->insert([
            'restaurant_id' => $restaurant, 'customer_id' => $customer, 'consent' => $consent, 'source' => $source, 'staff_id' => $staff, 'branch_id' => $branch, 'created_at' => now(),
        ]);
    }

    /** Link a customer to a bill that has none yet. Returns false when the bill already has a customer. */
    public static function linkBill(Counter $counter, int $bill, int $customer): bool
    {
        return $counter->rows('pos_bills')->where('id', $bill)->whereNull('customer_id')->update(['customer_id' => $customer, 'updated_at' => now()]) > 0;
    }

    public static function attachToBill(Counter $counter, int $bill, array $input): void
    {
        abort_unless(self::canCapture($counter), 403);
        $row = $counter->rows('pos_bills')->where('id', $bill)->lockForUpdate()->firstOrFail();
        abort_if($row->status === 'voided', 409, 'This bill was voided.');
        abort_if($row->customer_id !== null, 409, 'This bill already has a customer.');
        $customer = self::capture($counter, $input, 'counter');
        if ($customer === null) {
            throw ValidationException::withMessages(['customer_name' => 'Enter a name or a phone number.']);
        }
        self::linkBill($counter, $bill, $customer);
        $counter->audit('customer.captured', ['bill_id' => $bill, 'customer_id' => $customer]);
    }

    /** Waiters note the customer on the table visit; the bill picks it up when it is created. */
    public static function attachToVisit(Counter $counter, int $visit, array $input): void
    {
        abort_unless(self::canCapture($counter), 403);
        $row = $counter->rows('table_visits')->where('id', $visit)->lockForUpdate()->firstOrFail();
        abort_unless($row->status === 'open', 409, 'This visit is closed.');
        abort_if($counter->staff->role === 'waiter' && (int) $row->waiter_id !== $counter->staff->id, 403, 'This table is not assigned to you.');
        abort_if($row->customer_id !== null, 409, 'This table already has a customer.');
        $customer = self::capture($counter, $input, 'table');
        if ($customer === null) {
            throw ValidationException::withMessages(['customer_name' => 'Enter a name or a phone number.']);
        }
        $counter->rows('table_visits')->where('id', $visit)->update(['customer_id' => $customer]);
        $bill = $counter->rows('pos_bills')->where('table_visit_id', $visit)->first();
        if ($bill) {
            self::linkBill($counter, $bill->id, $customer);
        }
        $counter->audit('customer.captured', ['visit_id' => $visit, 'customer_id' => $customer]);
    }

    // ------------------------------------------------------------------ CRM views

    /** Branch ids whose visits this staff member may see. */
    public static function branchIds(Counter $counter): array
    {
        return $counter->staff->activeBranches()->pluck('branches.id')->all();
    }

    public static function query(Counter $counter, ?string $search = null, bool $consentOnly = false): Builder
    {
        $production = $counter->staff->restaurant->tenant_type === 'production';
        $branches = self::branchIds($counter);
        $query = DB::table('customers as c')
            ->leftJoin('pos_bills as b', function ($join) use ($production, $branches) {
                $join->on('b.restaurant_id', '=', 'c.restaurant_id')->on('b.customer_id', '=', 'c.id')
                    ->whereIn('b.status', ['settled', 'refunded'])->where('b.simulated', ! $production)->whereIn('b.branch_id', $branches);
            })
            ->where('c.restaurant_id', $counter->staff->restaurant_id)
            ->groupBy('c.id', 'c.restaurant_id', 'c.name', 'c.phone', 'c.marketing_consent', 'c.consent_updated_at', 'c.anonymized_at', 'c.first_branch_id', 'c.created_at', 'c.updated_at')
            ->selectRaw("c.*, COUNT(b.id) as visits, COALESCE(SUM(CASE WHEN b.status = 'settled' THEN b.settled_total_minor ELSE 0 END), 0) as spent_minor, MAX(b.settled_at) as last_visit");
        if ($counter->staff->role !== 'owner') {
            $query->havingRaw('COUNT(b.id) > 0');   // others see customers who visited their own branches
        }
        if (filled($search)) {
            $literal = '%'.strtr(trim($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match->whereRaw("c.name LIKE ? ESCAPE '!'", [$literal])->orWhereRaw("c.phone LIKE ? ESCAPE '!'", [$literal]));
        }
        if ($consentOnly) {
            $query->where('c.marketing_consent', true);
        }

        return $query;
    }

    public static function find(Counter $counter, int|string $id): object
    {
        return self::query($counter)->where('c.id', $id)->firstOrFail();
    }

    public static function bills(Counter $counter, int $customer)
    {
        $production = $counter->staff->restaurant->tenant_type === 'production';

        return DB::table('pos_bills as b')->join('branches as br', fn ($join) => $join->on('br.restaurant_id', '=', 'b.restaurant_id')->on('br.id', '=', 'b.branch_id'))
            ->where('b.restaurant_id', $counter->staff->restaurant_id)->where('b.customer_id', $customer)->whereIn('b.branch_id', self::branchIds($counter))
            ->where('b.simulated', ! $production)->whereIn('b.status', ['settled', 'refunded'])->orderByDesc('b.id')->limit(50)
            ->get(['b.id', 'b.branch_id', 'br.name as branch', 'b.status', 'b.settled_total_minor', 'b.settled_at']);
    }

    public static function consents(Counter $counter, int $customer)
    {
        return DB::table('customer_consents')->where('restaurant_id', $counter->staff->restaurant_id)->where('customer_id', $customer)->orderByDesc('id')->limit(20)->get();
    }

    public static function update(Counter $counter, int $id, array $input): void
    {
        abort_unless($counter->can('crm.manage'), 403);
        $row = self::find($counter, $id);   // visible customers only
        abort_if($row->anonymized_at !== null, 409, 'This customer was anonymised.');
        $phone = self::phone($input['customer_phone'] ?? null);
        $name = filled($input['customer_name'] ?? null) ? trim($input['customer_name']) : null;
        if ($name === null && $phone === null) {
            throw ValidationException::withMessages(['customer_name' => 'Keep a name or a phone number, or anonymise the customer instead.']);
        }
        try {
            DB::table('customers')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $id)->update(['name' => $name, 'phone' => $phone, 'updated_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['customer_phone' => 'Another customer already has this phone number.']);
        }
        $consent = (bool) ($input['marketing_consent'] ?? false);
        if ($consent !== (bool) $row->marketing_consent) {
            self::consent($counter->staff->restaurant_id, $id, $consent, 'staff', $counter->staff->id, $counter->branch->id);
        }
        $counter->audit('customer.updated', ['customer_id' => $id, 'consent_changed' => $consent !== (bool) $row->marketing_consent]);
    }

    /** Owner only: removes the name and phone for good and withdraws consent. Bills and sales totals stay. */
    public static function anonymize(Counter $counter, int $id): void
    {
        abort_unless($counter->staff->role === 'owner', 403);
        $row = DB::table('customers')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $id)->lockForUpdate()->firstOrFail();
        if ($row->anonymized_at !== null) {
            return;
        }
        if ($row->marketing_consent) {
            self::consent($counter->staff->restaurant_id, $id, false, 'staff', $counter->staff->id, $counter->branch->id);
        }
        DB::table('customers')->where('restaurant_id', $counter->staff->restaurant_id)->where('id', $id)->update(['name' => null, 'phone' => null, 'anonymized_at' => now(), 'updated_at' => now()]);
        $counter->audit('customer.anonymised', ['customer_id' => $id]);
    }

    /** Writes the customer list to a temporary workbook (contains phone numbers: permissioned and audited by the caller). */
    public static function export(Counter $counter, bool $consentOnly): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName('Customers');
        $writer->addRow(Row::fromValues(['Name', 'Phone', 'Marketing consent', 'Consent updated', 'Visits', 'Spent', 'Last visit (Dhaka)', 'Customer since']));
        $count = 0;
        foreach (self::query($counter, null, $consentOnly)->orderBy('c.id')->limit(50000)->cursor() as $c) {
            $count++;
            $writer->addRow(Row::fromValues([
                $c->name, $c->phone, $c->marketing_consent ? 'Yes' : 'No', $c->consent_updated_at, (int) $c->visits, round(((int) $c->spent_minor) / 100, 2),
                $c->last_visit ? Carbon::parse($c->last_visit, 'UTC')->setTimezone('Asia/Dhaka')->format('Y-m-d H:i') : null, substr((string) $c->created_at, 0, 10),
            ]));
        }
        $writer->close();
        $counter->audit('customers.exported', ['rows' => $count, 'consent_only' => $consentOnly]);

        return $path;
    }
}
