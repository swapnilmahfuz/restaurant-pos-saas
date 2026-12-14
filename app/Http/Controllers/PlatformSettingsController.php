<?php

namespace App\Http\Controllers;

use App\Domain\Commercial\CommercialAudit;
use App\Domain\Platform\Secrets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PlatformSettingsController
{
    public function index(): View
    {
        return view('central.settings', ['slots' => Secrets::status(), 'callPhone' => DB::table('site_settings')->where('name', 'call_phone')->value('value')]);
    }

    public function update(Request $request, string $slot): RedirectResponse
    {
        $input = $request->validate(['value' => ['nullable', 'string', 'max:500'], 'clear' => ['nullable', 'boolean']]);
        Secrets::put($request->user('central'), $slot, ($input['clear'] ?? false) ? null : ($input['value'] ?? null));

        return to_route('central.settings')->with('status', 'Saved.');
    }

    public function contact(Request $request): RedirectResponse
    {
        $input = $request->validate(['phone' => ['nullable', 'string', 'regex:/\A\+?[0-9][0-9 \-]{6,22}[0-9]\z/']], ['phone.regex' => 'Enter a valid phone number.']);
        $phone = filled($input['phone'] ?? null) ? trim($input['phone']) : null;
        DB::transaction(function () use ($request, $phone): void {
            DB::table('site_settings')->upsert(['name' => 'call_phone', 'value' => $phone, 'updated_at' => now()], ['name'], ['value', 'updated_at']);
            CommercialAudit::record('platform.call_phone', $request->user('central'), details: ['phone' => $phone]);
        });

        return to_route('central.settings')->with('status', 'Call number saved.');
    }
}
