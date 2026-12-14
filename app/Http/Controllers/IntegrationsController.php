<?php

namespace App\Http\Controllers;

use App\Domain\Integrations\Consolidated;
use App\Domain\Integrations\Receiver;
use App\Domain\Integrations\Registry;
use App\Domain\Pos\Counter;
use App\Domain\Pos\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Phase 10 structure: owner-only registry of outside connections, signed inbound events, consolidated branch view. */
class IntegrationsController
{
    private function counter(Request $request, string $branch): Counter
    {
        return Counter::operations($request->user('staff'), $branch);
    }

    public function index(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);

        return view('integrations.index', ['counter' => $counter, 'rows' => Registry::all($counter), 'kinds' => Registry::KINDS, 'branches' => $counter->staff->activeBranches()->orderBy('name')->get(['branches.id', 'branches.name'])]);
    }

    public function store(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $input = $request->validate(['kind' => ['required', Rule::in(array_keys(Registry::KINDS))], 'provider' => ['required', 'string', 'max:60'], 'label' => ['required', 'string', 'max:80'], 'branch_id' => ['nullable', 'integer', 'min:1']]);
        $secret = $counter->locked(fn (Counter $locked) => Registry::create($locked, $input));

        return to_route('staff.integrations.index', $branch)->with('status', 'Connection saved and switched off.')->with('secret', $secret);
    }

    public function show(Request $request, string $branch, string $integration): View
    {
        $counter = $this->counter($request, $branch);
        $row = Registry::one($counter, $integration);

        return view('integrations.show', ['counter' => $counter, 'row' => $row, 'events' => Registry::events($counter, $row->id), 'kinds' => Registry::KINDS]);
    }

    public function cost(Request $request, string $branch, string $integration): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $input = $request->validate(['is_paid' => ['required', 'boolean'], 'monthly_cost' => ['nullable', 'string', Money::INPUT]]);
        $counter->locked(fn (Counter $locked) => Registry::setCost($locked, (int) $integration, (bool) $input['is_paid'], isset($input['monthly_cost']) ? Money::minor($input['monthly_cost']) : null));

        return to_route('staff.integrations.show', [$branch, $integration])->with('status', 'Cost saved. A paid connection stays off until you approve the cost.');
    }

    public function approveCost(Request $request, string $branch, string $integration): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $counter->locked(fn (Counter $locked) => Registry::approveCost($locked, (int) $integration));

        return to_route('staff.integrations.show', [$branch, $integration])->with('status', 'Monthly cost approved.');
    }

    public function toggle(Request $request, string $branch, string $integration, string $action): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $counter->locked(fn (Counter $locked) => Registry::toggle($locked, (int) $integration, $action === 'enable'));

        return to_route('staff.integrations.show', [$branch, $integration])->with('status', $action === 'enable' ? 'Connection switched on.' : 'Connection switched off.');
    }

    public function rotate(Request $request, string $branch, string $integration): RedirectResponse
    {
        $counter = $this->counter($request, $branch);
        $secret = $counter->locked(fn (Counter $locked) => Registry::rotate($locked, (int) $integration));

        return to_route('staff.integrations.show', [$branch, $integration])->with('status', 'Secret replaced. The old one stops working now.')->with('secret', $secret);
    }

    public function consolidated(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch);
        $input = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $today = Carbon::now('Asia/Dhaka');
        $from = $input['from'] ?? $today->copy()->startOfMonth()->toDateString();
        $to = $input['to'] ?? $today->toDateString();

        return view('integrations.consolidated', ['counter' => $counter, 'rows' => Consolidated::rows($counter, $from, $to), 'from' => $from, 'to' => $to]);
    }

    /** Public machine endpoint. Answers are deliberately short and reveal nothing about the restaurant. */
    public function receive(Request $request, string $publicId): JsonResponse
    {
        [$status, $message] = Receiver::accept($publicId, $request->header('X-Timestamp'), $request->header('X-Event-Id'), $request->header('X-Signature'), (string) $request->getContent());

        return response()->json(['message' => $message], $status);
    }
}
