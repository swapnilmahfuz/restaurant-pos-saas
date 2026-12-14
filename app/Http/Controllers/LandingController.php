<?php

namespace App\Http\Controllers;

use App\Domain\Commercial\CommercialAudit;
use App\Models\Restaurant;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LandingController
{
    public function welcome(): View
    {
        $clients = Restaurant::query()->where('show_on_landing', true)
            ->where('tenant_type', 'production')->operational()->orderBy('name')->limit(24)->pluck('name');

        return view('welcome', ['clients' => $clients, 'phone' => DB::table('site_settings')->where('name', 'call_phone')->value('value')]);
    }

    public function requestDemo(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'regex:/\A\+?[0-9][0-9 \-]{6,22}[0-9]\z/'],
            'restaurant_name' => ['nullable', 'string', 'max:120'],
            'website' => ['nullable', 'string', 'max:0'],
        ], ['phone.regex' => 'Enter a valid phone number.']);

        DB::table('demo_requests')->insert([
            'name' => trim($input['name']), 'phone' => $input['phone'],
            'restaurant_name' => filled($input['restaurant_name'] ?? null) ? trim($input['restaurant_name']) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return to_route('demo.received');
    }

    public function index(): View
    {
        return view('central.demo-requests', ['requests' => DB::table('demo_requests')->orderByRaw("status = 'new' desc")->orderByDesc('created_at')->limit(200)->get()]);
    }

    public function contacted(Request $request, int $demoRequest): RedirectResponse
    {
        $done = DB::table('demo_requests')->where('id', $demoRequest)->where('status', 'new')
            ->update(['status' => 'contacted', 'contacted_at' => now(), 'updated_at' => now()]);
        abort_unless($done || DB::table('demo_requests')->where('id', $demoRequest)->exists(), 404);

        return to_route('central.demo-requests')->with('status', 'Marked as contacted.');
    }

    public function showOnLanding(Request $request, Restaurant $restaurant): RedirectResponse
    {
        $input = $request->validate(['show' => ['required', 'boolean']]);
        abort_if($restaurant->tenant_type === 'demo' || $restaurant->retired_at, 409);
        $restaurant->forceFill(['show_on_landing' => (bool) $input['show']])->save();
        CommercialAudit::record('restaurant.landing_listing', $request->user('central'), $restaurant, details: ['shown' => (bool) $input['show']]);

        return to_route('central.restaurants.show', $restaurant)->with('status', 'Client list updated.');
    }
}
