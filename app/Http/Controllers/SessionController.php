<?php

namespace App\Http\Controllers;

use App\Models\CentralAdmin;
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

        return view('auth.login', ['company' => $company, 'profiles' => $profiles, 'profile' => $profile]);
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

    /**
     * One ID (email) and a password for everybody. A matching central administrator goes to central, a matching
     * staff member to their restaurant. The ID alone never reveals which kind of account exists.
     */
    public function staff(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'regex:/\A[^\x00]{1,72}\z/s'],
        ]);
        $email = Str::lower($input['email']);

        $matches = Staff::query()->where('email', $email)->where('is_active', true)
            ->whereHas('restaurant', fn (Builder $restaurant) => $restaurant->where('tenant_type', '!=', 'demo')->operational())
            ->with('restaurant:id,name')->orderBy('id')->limit(20)->get()
            ->filter(fn (Staff $staff) => Hash::check($input['password'], $staff->password))->values();

        $admin = CentralAdmin::query()->where('email', $email)->where('is_active', true)->first();
        $admin = $admin && Hash::check($input['password'], $admin->password) ? $admin : null;

        if ($matches->isEmpty() && ! $admin) {
            Hash::check($input['password'], self::DUMMY_HASH);   // keep the timing the same for unknown emails
            throw ValidationException::withMessages(['email' => 'The supplied credentials are invalid.']);
        }

        if ($matches->isEmpty()) {
            return $this->finishCentralSignIn($request, $admin);
        }

        if ($matches->count() === 1 && ! $admin) {
            return $this->finishStaffSignIn($request, $matches->first(), $matches->pluck('id')->all());
        }

        // Several verified accounts for this ID and password: the person picks one. Only verified ones are offered.
        $request->session()->put('login_choice', [
            'ids' => $matches->pluck('id')->all(),
            'central' => $admin?->id,
            'until' => now()->addMinutes(5)->timestamp,
        ]);

        return to_route('staff.login.choose');
    }

    public function chooseForm(Request $request): View|RedirectResponse
    {
        [$staff, $admin] = $this->pendingChoices($request);

        return $staff->isEmpty() && ! $admin ? to_route('staff.login') : view('auth.choose-business', ['choices' => $staff, 'admin' => $admin]);
    }

    public function choose(Request $request): RedirectResponse
    {
        $input = $request->validate(['staff' => ['nullable', 'integer'], 'central' => ['nullable', 'boolean']]);
        [$staff, $admin] = $this->pendingChoices($request);

        if ($request->boolean('central') && $admin) {
            return $this->finishCentralSignIn($request, $admin);
        }

        $chosen = isset($input['staff']) ? $staff->firstWhere('id', (int) $input['staff']) : null;

        return $chosen ? $this->finishStaffSignIn($request, $chosen, $staff->pluck('id')->all()) : to_route('staff.login');
    }

    /** @return array{0: Collection<int, Staff>, 1: ?CentralAdmin} */
    private function pendingChoices(Request $request): array
    {
        $pending = $request->session()->get('login_choice');

        if (! is_array($pending) || ! is_array($pending['ids'] ?? null) || (int) ($pending['until'] ?? 0) < now()->timestamp) {
            $request->session()->forget('login_choice');

            return [collect(), null];
        }

        $staff = Staff::query()->whereIn('id', array_map('intval', $pending['ids']))->where('is_active', true)
            ->whereHas('restaurant', fn (Builder $restaurant) => $restaurant->where('tenant_type', '!=', 'demo')->operational())
            ->with('restaurant:id,name')->orderBy('id')->get();
        $admin = is_int($pending['central'] ?? null) ? CentralAdmin::query()->where('is_active', true)->find($pending['central']) : null;

        return [$staff, $admin];
    }

    private function finishCentralSignIn(Request $request, CentralAdmin $admin): RedirectResponse
    {
        Auth::guard('central')->login($admin);
        Auth::guard('staff')->logout();
        $request->session()->regenerate();
        $request->session()->forget('login_choice');

        return to_route('central.home');
    }

    /**
     * Brand switching: only the accounts that were verified with this same ID and password at sign-in can be chosen,
     * and each is checked again (still active, business still operating) at the moment of switching.
     */
    public function switchBrand(Request $request): RedirectResponse
    {
        $input = $request->validate(['staff' => ['required', 'integer']]);
        $allowed = array_map('intval', (array) $request->session()->get('brand_ids', []));
        $current = $request->user('staff');
        abort_unless($current && in_array((int) $input['staff'], $allowed, true), 403);
        $target = Staff::query()->whereKey((int) $input['staff'])->where('is_active', true)
            ->whereHas('restaurant', fn (Builder $restaurant) => $restaurant->where('tenant_type', '!=', 'demo')->operational())->first();
        abort_unless($target, 403);

        return $this->finishStaffSignIn($request, $target, $allowed);
    }

    private function finishStaffSignIn(Request $request, Staff $staff, array $verified = []): RedirectResponse
    {
        Auth::guard('staff')->login($staff);
        Auth::guard('central')->logout();
        $request->session()->regenerate();
        $request->session()->forget('login_choice');
        $request->session()->put('brand_ids', array_values(array_unique(array_map('intval', $verified ?: [$staff->id]))));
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
