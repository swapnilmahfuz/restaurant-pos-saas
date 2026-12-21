@extends('layout')
@section('title', $employee->name ?? 'New employee')
@section('content')
    @include('payroll.nav')
    @php($m = \App\Domain\Pos\Money::display(...))
    @php($unlocked = \App\Domain\Payroll\Salary::visible($counter))
    <div class="hr-bar">
        <div><h2 class="sr-only">{{ $employee->name ?? 'Add employee' }}</h2><p>{{ isset($employee) ? $employee->code.' · '.($employee->is_active ? 'Active' : 'Inactive') : 'The ID code is made for you.' }}</p></div>
        <div class="hr-actions">
            <a class="hr-btn g" href="{{ route('staff.payroll.index', $counter->branch) }}">← Back to list</a>
            @if (isset($employee) && $counter->can('payroll.export'))<a class="hr-btn o" href="{{ route('staff.payroll.employee.card', [$counter->branch, $employee->id]) }}">ID card (PDF)</a>@endif
        </div>
    </div>
    @if ($counter->can('payroll.employees'))
        <form method="POST" enctype="multipart/form-data" class="hr-card" action="{{ route('staff.payroll.employee.save', $counter->branch) }}">@csrf
            <input type="hidden" name="id" value="{{ $employee->id ?? '' }}">
            <div class="hr-form">
                <div class="sec">Photo</div>
                <div class="hr-photo"><span class="hr-av big">@if (isset($employee) && $employee->photo_path)<img src="{{ route('staff.payroll.employee.photo', [$counter->branch, $employee->id]) }}" alt="">@else{{ mb_strtoupper(mb_substr($employee->name ?? '?', 0, 1)) }}@endif</span>
                    <div><input type="file" name="photo" accept="image/jpeg,image/png,image/webp" aria-label="Photo">@if (isset($employee) && $employee->photo_path)<label class="option"><input type="checkbox" name="remove_photo" value="1"> Remove the photo</label>@endif</div></div>
                <div class="sec">Personal</div>
                <label>Full name <span class="req">*</span><input name="name" value="{{ old('name', $employee->name ?? '') }}" maxlength="80" required></label>
                <label>Designation<input name="designation" value="{{ old('designation', $employee->designation ?? '') }}" maxlength="60"></label>
                <label>Father's name<input name="father_name" value="{{ old('father_name', $employee->father_name ?? '') }}" maxlength="80"></label>
                <label>Mother's name<input name="mother_name" value="{{ old('mother_name', $employee->mother_name ?? '') }}" maxlength="80"></label>
                <label>NID or birth registration number <span class="req">*</span><input name="nid" value="{{ old('nid', $employee->nid ?? '') }}" inputmode="numeric" placeholder="10, 13 or 17 digits" required></label>
                <label>Blood group<select name="blood_group"><option value="">—</option>@foreach (\App\Domain\Payroll\Hr::BLOOD as $b)<option value="{{ $b }}" @selected(old('blood_group', $employee->blood_group ?? '') === $b)>{{ $b }}</option>@endforeach</select></label>
                <label>Phone<input name="phone" value="{{ old('phone', $employee->phone ?? '') }}" maxlength="25"></label>
                <label>Attendance device number (optional)<input name="device_user_id" value="{{ old('device_user_id', $employee->device_user_id ?? '') }}" maxlength="40"></label>
                <label class="wide">Address<textarea name="address" rows="2" maxlength="250">{{ old('address', $employee->address ?? '') }}</textarea></label>
                <div class="sec">Work and pay</div>
                <label>Joined <span class="req">*</span><input type="date" name="joined_on" value="{{ old('joined_on', isset($employee) ? substr($employee->joined_on, 0, 10) : $counter->businessDate()) }}" required></label>
                <label>Left (leave blank if still working)<input type="date" name="left_on" value="{{ old('left_on', isset($employee) && $employee->left_on ? substr($employee->left_on, 0, 10) : '') }}"></label>
                @if (\App\Domain\Payroll\Salary::allowed($counter))
                    @if ($unlocked)
                        <label>Gross monthly salary (৳) <span class="req">*</span><input name="salary" value="{{ isset($employee) ? $m((int) $employee->salary_minor) : old('salary') }}" inputmode="decimal"></label>
                    @else
                        <div class="hr-note warn">Salary is locked. <a href="{{ route('staff.payroll.lock', $counter->branch) }}">Unlock it</a> to set the gross salary. An existing salary stays as it is until then.</div>
                    @endif
                @endif
                <label>Main branch<select name="primary_branch_id">@foreach ($branches as $id => $name)<option value="{{ $id }}" @selected((int) ($employee->primary_branch_id ?? $counter->branch->id) === (int) $id)>{{ $name }}</option>@endforeach</select></label>
                <fieldset class="wide"><legend>Works at</legend>
                    @foreach ($branches as $id => $name)<label class="option"><input type="checkbox" name="branches[]" value="{{ $id }}" @checked(in_array((int) $id, $assigned, true))> {{ $name }}</label>@endforeach
                </fieldset>
                <label>POS login (optional)<select name="staff_id"><option value="">None</option>@foreach ($logins as $login)<option value="{{ $login->id }}" @selected((int) ($employee->staff_id ?? 0) === (int) $login->id)>{{ $login->name }} ({{ $login->role }})</option>@endforeach</select></label>
                <label class="option"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $employee->is_active ?? true))> Active</label>
            </div>
            <p><button type="submit">Save employee</button></p>
        </form>
    @endif
    @isset($employee)
        <div class="hr-card"><h3>Advances</h3>
            <ul>@forelse ($advances as $a)<li>{{ substr($a->given_at, 0, 10) }} · {{ $unlocked ? $m((int) $a->amount_minor).' over '.$a->months.' months · recovered '.$m((int) $a->recovered_minor) : '••••' }}</li>@empty<li>None.</li>@endforelse</ul>
            @if ($counter->can('payroll.advances'))<a class="hr-btn o s" href="{{ route('staff.payroll.advances', $counter->branch) }}">Give an advance</a>@endif
        </div>
    @endisset
@endsection
