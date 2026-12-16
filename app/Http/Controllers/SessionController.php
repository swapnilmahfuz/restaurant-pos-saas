<?php

namespace App\Http\Controllers;

use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SessionController
{
    /** Name of the encrypted cookie that remembers which restaurant this browser signed in to. */
    public const DEVICE_COOKIE = 'pos_device';

    /** Hash of a throw-away value, checked when no staff matches so the response time does not reveal unknown emails. */
    private const DUMMY_HASH = '$2y$12$VdLuGNsJc9qOXXLvVx4CgOEOq8mMhAZ.192xLihHOyuoC7VL44hMy';

    public function staffForm(Request $request): View
    {
        $company = null;
        $profiles = null;
        $profile = null;

        // Only a browser that already signed in to a restaurant sees its staff profiles.
        if ($remembered = $this->rememberedRestaurant($request)) {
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

    public function forgetCompany(Request $request): RedirectResponse
    {
        Cookie::queue(Cookie::forget(self::DEVICE_COOKIE));

        return to_route('staff.login');
    }

    /** One ID (the staff email) and a password. The restaurant is found from the matching staff record. */
    public function staff(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'regex:/\A[^\x00]{1,72}\z/s'],
        ]);

        $matches = Staff::query()->where('email', Str::lower($input['email']))->where('is_active', true)
            ->whereHas('restaurant', fn (Builder $restaurant) => $restaurant->where('tenant_type', '!=', 'demo')->operational())
            ->with('restaurant:id,name')->orderBy('id')->limit(20)->get()
            ->filter(fn (Staff $staff) => Hash::check($input['password'], $staff->password))->values();

        if ($matches->isEmpty()) {
            Hash::check($input['password'], self::DUMMY_HASH);   // keep the timing the same for unknown emails
            throw ValidationException::withMessages(['email' => 'The supplied credentials are invalid.']);
        }

        if ($matches->count() === 1) {
            return $this->finishStaffSignIn($request, $matches->first());
        }

        // Same ID and password in several businesses: the person picks one. Only verified matches are offered.
        $request->session()->put('login_choice', ['ids' => $matches->pluck('id')->all(), 'until' => now()->addMinutes(5)->timestamp]);

        return to_route('staff.login.choose');
    }

    public function chooseForm(Request $request): View|RedirectResponse
    {
        $staff = $this->pendingChoices($request);

        return $staff->isEmpty() ? to_route('staff.login') : view('auth.choose-business', ['choices' => $staff]);
    }

    public function choose(Request $request): RedirectResponse
    {
        $input = $request->validate(['staff' => ['required', 'integer']]);
        $chosen = $this->pendingChoices($request)->firstWhere('id', (int) $input['staff']);

        return $chosen ? $this->finishStaffSignIn($request, $chosen) : to_route('staff.login');
    }

    /** @return Collection<int, Staff> */
    private function pendingChoices(Request $request)
    {
        $pending = $request->session()->get('login_choice');

        if (! is_array($pending) || ! is_array($pending['ids'] ?? null) || (int) ($pending['until'] ?? 0) < now()->timestamp) {
            $request->session()->forget('login_choice');

            return collect();
        }

        return Staff::query()->whereIn('id', array_map('intval', $pending['ids']))->where('is_active', true)
            ->whereHas('restaurant', fn (Builder $restaurant) => $restaurant->where('tenant_type', '!=', 'demo')->operational())
            ->with('restaurant:id,name')->orderBy('id')->get();
    }

    private function finishStaffSignIn(Request $request, Staff $staff): RedirectResponse
    {
        Auth::guard('staff')->login($staff);
        Auth::guard('central')->logout();
        $request->session()->regenerate();
        $request->session()->forget('login_choice');
        Cookie::queue(Cookie::make(self::DEVICE_COOKIE, (string) $staff->restaurant_id, 60 * 24 * 365, '/', null, null, true, false, 'lax'));

        return to_route('staff.home');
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
