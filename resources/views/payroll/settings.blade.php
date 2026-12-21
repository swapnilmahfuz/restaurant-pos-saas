@extends('layout')
@section('title', 'HR settings')
@section('content')
    @include('payroll.nav')
    @php($days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'])
    <div class="hr-bar"><div><h2 class="sr-only">HR settings</h2><p>The owner decides these once. They apply to all branches.</p></div></div>
    <div class="hr-set">
        <nav class="hr-setnav" aria-label="HR settings">
            @foreach (['holidays' => ['Holidays & working days', 'Monthly holidays, open days and hours'], 'leave' => ['Leave types', 'Casual, sick, earned, special'], 'salary' => ['Salary rules', 'Day rate, absence, encashment'], 'privacy' => ['Salary password & privacy', 'Who sees salary, auto-lock']] as $key => [$title, $hint])
                <a href="{{ route('staff.payroll.settings', [$counter->branch, $key]) }}" @if ($section === $key) aria-current="page" @endif><b>{{ $title }}</b><small>{{ $hint }}</small></a>
            @endforeach
        </nav>
        <div>
            @if ($section === 'holidays')
                <form method="POST" class="hr-card" action="{{ route('staff.payroll.settings.holidays', $counter->branch) }}">@csrf
                    <h3>Weekly holidays</h3>
                    <div class="hr-form">
                        <label>Holidays each month, per employee<input type="number" name="monthly_holidays" min="0" max="10" value="{{ old('monthly_holidays', $policy->monthly_holidays ?? 4) }}" required></label>
                        <p class="hint wide">An employee takes these on any day of the month. Management records each one on the Holidays &amp; leave page.</p>
                    </div>
                    <h3>Default working days and hours</h3>
                    <p class="hint">Used for employees who have no roster or shift.</p>
                    <div class="hr-form">
                        <label>Weekly off day<select name="weekly_off">@foreach ($days as $i => $d)<option value="{{ $i }}" @selected((int) old('weekly_off', $policy->weekly_off ?? 5) === $i)>{{ $d }}</option>@endforeach</select></label><span></span>
                        <label>Opening time<input type="time" name="open_from" value="{{ old('open_from', $policy->open_from ?? '10:00') }}" required></label>
                        <label>Closing time<input type="time" name="open_to" value="{{ old('open_to', $policy->open_to ?? '23:00') }}" required></label>
                    </div>
                    <p><button type="submit">Save</button></p>
                </form>
            @elseif ($section === 'leave')
                <form method="POST" class="hr-card" action="{{ route('staff.payroll.settings.leave', $counter->branch) }}">@csrf
                    <h3>Leave types (days a year)</h3>
                    <div class="hr-form">
                        <label>Casual leave<input type="number" name="casual_days" min="0" max="60" value="{{ old('casual_days', $policy->casual_days ?? 10) }}" required></label>
                        <label>Sick leave<input type="number" name="sick_days" min="0" max="60" value="{{ old('sick_days', $policy->sick_days ?? 14) }}" required></label>
                        <label>Earned leave<input type="number" name="earned_days" min="0" max="60" value="{{ old('earned_days', $policy->earned_days ?? 12) }}" required></label><span></span>
                        <div class="sec">Special leave (you name it)</div>
                        <label>Name (for example marriage, Hajj)<input name="special_name" maxlength="40" value="{{ old('special_name', $policy->special_name ?? 'Special leave') }}" required></label>
                        <label>Days a year<input type="number" name="special_days" min="0" max="60" value="{{ old('special_days', $policy->special_days ?? 5) }}" required></label>
                        <label>Paid or unpaid<select name="special_paid"><option value="1" @selected(old('special_paid', $policy->special_paid ?? 1))>Paid</option><option value="0" @selected(! old('special_paid', $policy->special_paid ?? 1))>Unpaid</option></select></label>
                    </div>
                    <p class="hint">Casual, sick and earned leave are paid. Days beyond an allowance are unpaid.</p>
                    <p><button type="submit">Save</button></p>
                </form>
            @elseif ($section === 'salary')
                <form method="POST" class="hr-card" action="{{ route('staff.payroll.settings.salary', $counter->branch) }}">@csrf
                    <h3>Salary rules</h3>
                    @if (! \App\Domain\Payroll\Payroll::complete($policy))<p class="hr-note warn">No payroll can be prepared until these are saved once.</p>@endif
                    <div class="hr-form">
                        <label class="wide">One day's pay is worked out as<select name="day_basis"><option value="days30" @selected(($policy->day_basis ?? 'days30') === 'days30')>Gross ÷ 30</option><option value="less_holidays" @selected(($policy->day_basis ?? '') === 'less_holidays')>Gross ÷ (30 − monthly holidays) = ÷ {{ 30 - (int) ($policy->monthly_holidays ?? 4) }}</option></select></label>
                        <label>Absent days reduce pay<select name="absence_deducts"><option value="1" @selected($policy && $policy->absence_deducts)>Yes</option><option value="0" @selected($policy && $policy->absence_deducts === 0)>No</option></select></label>
                        <label>Unpaid leave reduces pay<select name="unpaid_leave_deducts"><option value="1" @selected($policy && $policy->unpaid_leave_deducts)>Yes</option><option value="0" @selected($policy && $policy->unpaid_leave_deducts === 0)>No</option></select></label>
                        <label>Joining and leaving month<select name="proration"><option value="none" @selected($policy && $policy->proration === 'none')>Full salary</option><option value="calendar" @selected($policy && $policy->proration === 'calendar')>By calendar days worked</option></select></label>
                        <label>Pay holidays not taken (encashment)<select name="encash_holidays"><option value="0" @selected(! ($policy->encash_holidays ?? false))>No, they are lost at month end</option><option value="1" @selected($policy->encash_holidays ?? false)>Yes, at one day's pay each</option></select></label>
                    </div>
                    <p class="hint">By default everyone is paid the full gross. Only absences and unpaid leave are deducted.</p>
                    <p><button type="submit">Save</button></p>
                </form>
            @else
                <div class="hr-card"><h3>Salary password</h3>
                    <p class="hint">One password for everyone who may see salary. It is different from the login and void passwords.</p>
                    <form method="POST" action="{{ route('staff.payroll.settings.password', $counter->branch) }}" class="hr-form">@csrf
                        @if ($isSet)<label class="wide">Current salary password<input type="password" name="current" autocomplete="off"></label>@endif
                        <label>New salary password (at least 6 characters)<input type="password" name="new" autocomplete="new-password" required></label>
                        <label>Repeat new password<input type="password" name="new_confirmation" autocomplete="new-password" required></label>
                        <label class="wide">{{ $isSet ? 'Forgot it? Enter your login password instead of the current one' : 'Your login password (to confirm it is you)' }}<input type="password" name="login_password" autocomplete="current-password"></label>
                        <p class="wide"><button type="submit">{{ $isSet ? 'Change password' : 'Set password' }}</button></p>
                    </form>
                </div>
                <form method="POST" class="hr-card" action="{{ route('staff.payroll.settings.access', $counter->branch) }}">@csrf
                    <h3>Who can see salary</h3>
                    <table class="hr-table"><tbody><tr><td><b>Owner</b></td><td class="r"><span class="hr-pill ok">Always</span></td></tr><tr><td><b>HR</b></td><td class="r"><span class="hr-pill ok">Always</span></td></tr>
                        <tr><td><b>Manager</b></td><td class="r"><select name="manager_sees_salary"><option value="1" @selected($policy->manager_sees_salary ?? true)>Allowed</option><option value="0" @selected(! ($policy->manager_sees_salary ?? true))>Not allowed</option></select></td></tr>
                        <tr><td><b>Cashier, waiter, other staff</b></td><td class="r"><span class="hr-pill bad">Never</span></td></tr></tbody></table>
                    <h3>Auto-lock</h3>
                    <div class="hr-form"><label>Lock salary again after no activity for<select name="minutes">@foreach ($minutes as $mm)<option value="{{ $mm }}" @selected((int) ($policy->salary_lock_minutes ?? 5) === $mm)>{{ $mm }} minute{{ $mm === 1 ? '' : 's' }}</option>@endforeach</select></label></div>
                    <p class="hint">Five wrong passwords block salary for 15 minutes. Every unlock and failed try is recorded below.</p>
                    <p><button type="submit">Save</button></p>
                </form>
                <div class="hr-card"><h3>Recent salary access</h3>
                    <table class="hr-table"><thead><tr><th>When</th><th>Who</th><th>What</th></tr></thead><tbody>
                        @forelse ($recent as $r)<tr><td>{{ \Illuminate\Support\Carbon::parse($r->created_at)->timezone('Asia/Dhaka')->format('d M H:i') }}</td><td>{{ $r->name }} ({{ $r->role }})</td><td><span class="hr-pill {{ in_array($r->event, ['salary.failed', 'salary.blocked'], true) ? 'bad' : 'ok' }}">{{ str_replace('_', ' ', substr($r->event, 7)) }}</span></td></tr>@empty<tr><td colspan="3">Nothing yet.</td></tr>@endforelse
                    </tbody></table>
                </div>
            @endif
        </div>
    </div>
@endsection
