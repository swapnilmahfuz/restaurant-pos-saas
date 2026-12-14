<?php

namespace App\Http\Controllers;

use App\Domain\Platform\Secrets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PlatformSettingsController
{
    public function index(): View
    {
        return view('central.settings', ['slots' => Secrets::status()]);
    }

    public function update(Request $request, string $slot): RedirectResponse
    {
        $input = $request->validate(['value' => ['nullable', 'string', 'max:500'], 'clear' => ['nullable', 'boolean']]);
        Secrets::put($request->user('central'), $slot, ($input['clear'] ?? false) ? null : ($input['value'] ?? null));

        return to_route('central.settings')->with('status', 'Saved.');
    }
}
