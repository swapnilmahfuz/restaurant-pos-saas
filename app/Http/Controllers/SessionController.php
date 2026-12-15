<?php

namespace App\Http\Controllers;

use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SessionController
{
    /** Name of the encrypted cookie that remembers which restaurant this browser signed in to. */
    public const DEVICE_COOKIE = 'pos_device';

    public function staffForm(Request $request): View
    {
        $company = $request->session()->get('login_company');
        $company = is_array($company) && is_string($company['email'] ?? null) && is_string($company['name'] ?? null) ? $company : null;
        $profiles = null;
        $profile = null;

        // Only a browser that already signed in to a restaurant sees its staff profiles.
        if (! $company && ($remembered = $this->rememberedRestaurant($request))) {
            $company = ['email' => $remembered->email, 'name' => $remembered->name];

            if (! $request->boolean('email')) {
                $profiles = Staff::query()->where('restaurant_id', $remembered->id)->where('is_active', true)
                    ->orderBy('name')->get(['id', 'name', 'role']);
                $profile = $profiles->firstWhere('id', (int) $request->query('profile'));
            }
        }

        return view('auth.login', ['central' => false, 'company' => $company, 'profiles' => $profiles, 'profile' => $profile]);
    }

    public function profile(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'staff' => ['required', 'integer'],
            'password' => ['required', 'string', 'regex:/\A[^\x00]{1,72}\z/s'],
        ]);

        $restaurant = $this->rememberedRestaurant($request);
        $staff = $restaurant ? Staff::query()->where('restaurant_id', $restaurant->id)
            ->where('is_active', true)->find($input['staff']) : null;

        if (! $restaurant || ! $staff) {
            return to_route('staff.login');
        }

        try {
            return $this->signInStaff($request, $restaurant->email, $staff->email, $input['password']);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('staff.login', ['profile' => $staff->id]));
        }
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
        Cookie::queue(Cookie::forget(self::DEVICE_COOKIE));

        return to_route('staff.login');
    }

    public function staff(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'restaurant_email' => ['required', 'email', 'max:254'],
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'regex:/\A[^\x00]{1,72}\z/s'],
        ]);

        return $this->signInStaff($request, Str::lower($input['restaurant_email']), Str::lower($input['email']), $input['password']);
    }

    private function signInStaff(Request $request, string $restaurantEmail, string $staffEmail, string $password): RedirectResponse
    {
        $response = $this->authenticate($request, 'staff', [
            'email' => $staffEmail,
            'password' => $password,
            'is_active' => true,
            fn (Builder $staff) => $staff->whereHas('restaurant', fn (Builder $restaurant) => $restaurant
                ->where('email', $restaurantEmail)
                ->where('tenant_type', '!=', 'demo')->operational()),
        ]);
        $request->session()->forget('login_company');
        Cookie::queue(Cookie::make(self::DEVICE_COOKIE, (string) $request->user('staff')->restaurant_id, 60 * 24 * 365, '/', null, null, true, false, 'lax'));

        return $response;
    }

    private function rememberedRestaurant(Request $request): ?Restaurant
    {
        $id = $request->cookie(self::DEVICE_COOKIE);

        return is_string($id) && ctype_digit($id)
            ? Restaurant::query()->where('tenant_type', '!=', 'demo')->operational()->find((int) $id)
            : null;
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
