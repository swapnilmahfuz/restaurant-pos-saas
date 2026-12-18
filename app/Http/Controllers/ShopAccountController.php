<?php

namespace App\Http\Controllers;

use App\Domain\Crm\Customers;
use App\Domain\Delivery\Delivery;
use App\Models\ShopCustomer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The customer's own account: one per person for the whole platform. Restaurants never see it, and no restaurant staff member
 * can change a customer's password (decision: no staff-assisted reset).
 */
class ShopAccountController
{
    private const RESET_MINUTES = 60;

    private function phone(string $raw): string
    {
        try {
            return (string) Customers::phone($raw);
        } catch (ValidationException) {
            throw ValidationException::withMessages(['phone' => 'Enter a valid mobile number.']);
        }
    }

    /** Only an address inside this site is followed after signing in. */
    private function next(Request $request): string
    {
        $next = (string) $request->input('next', $request->query('next', ''));

        return preg_match('#\A/(my/orders|[a-z0-9]+(-[a-z0-9]+)*/(cart|review))\z#', $next) ? $next : '/my/orders';
    }

    public function signupForm(Request $request): View
    {
        return view('shop.signup', ['next' => $this->next($request)]);
    }

    public function signup(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:80'], 'phone' => ['required', 'string', 'max:25'],
            'email' => ['nullable', 'email:rfc', 'max:120'], 'password' => ['required', 'string', 'min:8', 'max:100', 'confirmed'],
        ]);
        $phone = $this->phone($input['phone']);
        if (ShopCustomer::query()->where('phone', $phone)->exists()) {
            throw ValidationException::withMessages(['phone' => 'This number already has an account. Please sign in.']);
        }
        $customer = ShopCustomer::query()->create(['name' => trim($input['name']), 'phone' => $phone, 'email' => filled($input['email'] ?? null) ? Str::lower(trim($input['email'])) : null, 'password' => $input['password']]);
        Auth::guard('customer')->login($customer);
        $request->session()->regenerate();

        return redirect($this->next($request));
    }

    public function signinForm(Request $request): View
    {
        return view('shop.signin', ['next' => $this->next($request)]);
    }

    public function signin(Request $request): RedirectResponse
    {
        $input = $request->validate(['phone' => ['required', 'string', 'max:25'], 'password' => ['required', 'string', 'max:100']]);
        try {
            $phone = $this->phone($input['phone']);
        } catch (ValidationException) {
            $phone = '';
        }
        if ($phone === '' || ! Auth::guard('customer')->attempt(['phone' => $phone, 'password' => $input['password']])) {
            throw ValidationException::withMessages(['phone' => 'The mobile number or password is not right.']);
        }
        $request->session()->regenerate();

        return redirect($this->next($request));
    }

    public function signout(Request $request): RedirectResponse
    {
        Auth::guard('customer')->logout();
        $request->session()->regenerateToken();

        return redirect()->route('shop.signin');
    }

    public function forgotForm(): View
    {
        return view('shop.forgot');
    }

    /** Always the same answer, whether or not an account (or an email) exists. */
    public function forgot(Request $request): RedirectResponse
    {
        $input = $request->validate(['phone' => ['required', 'string', 'max:25']]);
        try {
            $customer = ShopCustomer::query()->where('phone', $this->phone($input['phone']))->first();
        } catch (ValidationException) {
            $customer = null;
        }
        if ($customer && $customer->email) {
            $token = Str::random(48);
            DB::table('shop_customer_resets')->insert(['shop_customer_id' => $customer->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addMinutes(self::RESET_MINUTES), 'created_at' => now()]);
            $link = url('/my/reset/'.$token);
            try {
                Mail::raw("Hello {$customer->name},\n\nUse this link to choose a new password. It works once and expires in ".self::RESET_MINUTES." minutes:\n\n{$link}\n\nIf you did not ask for this, ignore this message; your password is unchanged.", fn ($mail) => $mail->to($customer->email)->subject('Reset your password'));
            } catch (\Throwable $e) {
                report($e);   // the answer to the visitor stays the same
            }
        }

        return redirect()->route('shop.forgot')->with('sent', true);
    }

    private function resetRow(string $token): ?object
    {
        if (! preg_match('/\A[A-Za-z0-9]{48}\z/', $token)) {
            return null;
        }

        return DB::table('shop_customer_resets')->where('token_hash', hash('sha256', $token))->whereNull('used_at')->where('expires_at', '>', now())->first();
    }

    public function resetForm(string $token): View
    {
        return view('shop.reset', ['token' => $token, 'valid' => $this->resetRow($token) !== null]);
    }

    public function reset(Request $request, string $token): RedirectResponse
    {
        $input = $request->validate(['password' => ['required', 'string', 'min:8', 'max:100', 'confirmed']]);
        $row = $this->resetRow($token);
        if (! $row) {
            throw ValidationException::withMessages(['password' => 'This link has expired or was already used. Ask for a new one.']);
        }
        DB::transaction(function () use ($row, $input) {
            $used = DB::table('shop_customer_resets')->where('id', $row->id)->whereNull('used_at')->update(['used_at' => now()]);
            abort_unless($used === 1, 409);
            DB::table('shop_customer_resets')->where('shop_customer_id', $row->shop_customer_id)->whereNull('used_at')->update(['used_at' => now()]);
            $customer = ShopCustomer::query()->findOrFail($row->shop_customer_id);
            $customer->forceFill(['password' => $input['password'], 'remember_token' => Str::random(60)])->save();   // other signed-in devices lose their session
        });

        return redirect()->route('shop.signin')->with('status', 'Your password was changed. Please sign in.');
    }

    public function orders(Request $request): View
    {
        $rows = $this->mine($request)->orderByDesc('r.id')->limit(50)->get();

        return view('shop.orders', ['rows' => $rows, 'customer' => $request->user('customer')]);
    }

    public function order(Request $request, string $id): View
    {
        $row = $this->mine($request)->where('r.id', $id)->first();
        abort_unless($row, 404);
        $lines = DB::table('delivery_request_lines')->where('request_id', $row->id)->orderBy('id')->get();

        return view('shop.status', [
            'row' => $row, 'lines' => $lines, 'stage' => Delivery::stage($row),
            'total' => (int) $lines->sum(fn ($line) => $line->quantity * $line->unit_price_minor) + (int) $row->delivery_charge_minor,
        ]);
    }

    /** Only this customer's own requests, with the restaurant name for display. */
    private function mine(Request $request)
    {
        return DB::table('delivery_requests as r')
            ->join('branches as b', fn ($join) => $join->on('b.restaurant_id', '=', 'r.restaurant_id')->on('b.id', '=', 'r.branch_id'))
            ->join('restaurants as s', 's.id', '=', 'r.restaurant_id')
            ->where('r.shop_customer_id', $request->user('customer')->id)
            ->select('r.*', 'b.name as branch_name', 'b.delivery_slug', 's.name as restaurant_name');
    }
}
