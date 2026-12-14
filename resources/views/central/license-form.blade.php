{{-- One form for all module licenses of a restaurant or a branch. $action, $granted (module id => bool), $modules --}}
<form method="POST" action="{{ $action }}" class="license-form">
    @csrf
    @method('PUT')
    <label class="option license-all"><input type="checkbox" class="select-all" data-scope="{{ $scope }}"> <strong>Select all</strong></label>
    <div class="license-grid">
        @foreach ($modules as $module)
            <label class="option"><input type="checkbox" name="modules[]" value="{{ $module->code }}" @checked($granted[$module->id] ?? false)> {{ $module->name }} <small>{{ $module->tier }}@if (! $module->is_enabled) · disabled platform-wide @endif</small></label>
        @endforeach
    </div>
    <div class="license-actions">
        <button type="submit" name="mode" value="save">Save licenses</button>
        <button type="submit" name="mode" value="all" class="secondary">Enable all</button>
        <button type="submit" name="mode" value="none" class="secondary">Disable all</button>
    </div>
</form>
