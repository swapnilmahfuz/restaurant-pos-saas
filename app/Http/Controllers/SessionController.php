<?php

namespace App\Http\Controllers;

use App\Models\Restaurant;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SessionController
{
    public function staffForm(Request $request): View
    {
        $company = $request->session()->get('login_company');
        $company = is_array($company) && is_string($company['email'] ?? null) && is_string($company['name'] ?? null) ? $company : null;

        return view('auth.login', ['central' => false, 'company' => $company]);
    }

    public function company(Request $request): RedirectResponse
    {
        $input = $request->validate(['restaurant_email' => ['required', 'email', 'max:254']]);
        $email = Str::lower($input['restaurant_email']);

        $restaurant = Restaurant::query()->where('email', $email)
            ->where('tenant_type', '!=', 'demo')->operational()->first();

        if (! $restaurant) {
            throw ValidationException::withMessages(['restaurant_email' => 'We could not find a company with that email.']);
        }

        $request->session()->put('login_company', ['email' => $email, 'name' => $restaurant->name]);

        return to_route('staff.login');
    }

    public function forgetCompany(Request $request): RedirectResponse
    {
        $request->session()->forget('login_company');

        return to_route('staff.login');
    }

    public function staff(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'restaurant_email' => ['required', 'email', 'max:254'],
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'regex:/\A[^\x00]{1,72}\z/s'],
        ]);

        $restaurantEmail = Str::lower($input['restaurant_email']);

        $response = $this->authenticate($request, 'staff', [
            'email' => Str::lower($input['email']),
            'password' => $input['password'],
            'is_active' => true,
            fn (Builder $staff) => $staff->whereHas('restaurant', fn (Builder $restaurant) => $restaurant
                ->where('email', $restaurantEmail)
                ->where('tenant_type', '!=', 'demo')->operational()),
        ]);
        $request->session()->forget('login_company');

        return $response;
    }

    public function central(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'regex:/\A[^\x00]{1,72}\z/s'],
        ]);

        return $this->authenticate($request, 'central', [
            'email' => Str::lower($input['email']),
            'password' => $input['password'],
            'is_active' => true,
        ]);
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('staff')->logout();
        Auth::guard('central')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('staff.login');
    }

    private function authenticate(Request $request, string $guard, array $credentials): RedirectResponse
    {
        if (! Auth::guard($guard)->attempt($credentials)) {
            throw ValidationException::withMessages(['email' => 'The supplied credentials are invalid.']);
        }

        Auth::guard($guard === 'staff' ? 'central' : 'staff')->logout();
        $request->session()->regenerate();

        return to_route($guard.'.home');
    }
}
