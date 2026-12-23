<?php

namespace App\Http\Controllers;

use App\Domain\Commercial\CommercialAudit;
use App\Models\Staff;
use App\Support\BrandColors;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

/** Staff passwords (decision D11): the owner resets any password in the restaurant, staff change their own. */
class StaffAccountController
{
    public const PASSWORD = ['required', 'string', 'min:6', 'regex:/\A[^\x00]{1,72}\z/s'];

    /** The signed-in member's own screen colour. Saved on their account; nobody else's screen changes. */
    public function theme(Request $request): RedirectResponse
    {
        $input = $request->validate(['theme' => ['required', 'in:light,dark']]);
        $staff = $request->user('staff');
        abort_unless($staff, 403);
        Staff::query()->whereKey($staff->id)->where('restaurant_id', $staff->restaurant_id)->update(['theme' => $input['theme']]);

        return redirect()->back(fallback: route('staff.home'));
    }

    /** The owner's colour for this brand. It applies to every branch and to every person of the brand. */
    public function brandColor(Request $request): RedirectResponse
    {
        $staff = $request->user('staff');
        abort_unless($staff && $staff->role === 'owner', 403);
        $input = $request->validate(['color' => ['required', 'in:'.implode(',', array_keys(BrandColors::NAMES))]]);
        DB::table('restaurants')->where('id', $staff->restaurant_id)->update(['brand_color' => $input['color'], 'updated_at' => now()]);

        return redirect()->route('staff.password')->with('status', 'Brand colour saved for all branches.');
    }

    public function team(Request $request): View
    {
        $owner = $this->owner($request);

        return view('staff.team', [
            'members' => Staff::query()->where('restaurant_id', $owner->restaurant_id)->orderBy('name')->orderBy('id')->get(),
        ]);
    }

    public function reset(Request $request, string $member): RedirectResponse
    {
        $owner = $this->owner($request);
        $input = $request->validate(['password' => self::PASSWORD]);

        DB::transaction(function () use ($owner, $member, $input) {
            $target = Staff::query()->where('restaurant_id', $owner->restaurant_id)->lockForUpdate()->findOrFail($member);
            $target->forceFill(['password' => Hash::make($input['password'])])->save();
            CommercialAudit::record('staff.password_reset', $owner, $owner->restaurant, null, ['staff_id' => $target->id]);
        });

        return to_route('staff.team')->with('status', 'Password changed. That person is signed out everywhere.');
    }

    public function form(): View
    {
        return view('staff.password');
    }

    public function change(Request $request): RedirectResponse
    {
        $staff = $request->user('staff');
        $input = $request->validate([
            'current_password' => ['required', 'string', 'max:72'],
            'password' => [...self::PASSWORD, 'confirmed', 'different:current_password'],
        ]);
        if (! Hash::check($input['current_password'], $staff->password)) {
            return back()->withErrors(['current_password' => 'The current password is not correct.']);
        }

        $staff->forceFill(['password' => Hash::make($input['password'])])->save();
        // Signs this account out on every other browser (their stored password hash no longer matches).
        Auth::guard('staff')->logoutOtherDevices($input['password']);
        CommercialAudit::record('staff.password_changed', $staff, $staff->restaurant, null, ['staff_id' => $staff->id]);

        return to_route('staff.password')->with('status', 'Password changed.');
    }

    private function owner(Request $request): Staff
    {
        $staff = $request->user('staff');
        abort_unless($staff->role === 'owner', 403);

        return $staff;
    }
}
