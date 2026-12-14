<?php

namespace App\Http\Controllers;

use App\Domain\Crm\Customers;
use App\Domain\Pos\Counter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CrmController
{
    private function counter(Request $request, string $branch, string $permission): Counter
    {
        $counter = Counter::crm($request->user('staff'), $branch);
        abort_unless($counter->can($permission), 403);

        return $counter;
    }

    public function index(Request $request, string $branch): View
    {
        $counter = $this->counter($request, $branch, 'crm.view');
        $input = $request->validate(['q' => ['nullable', 'string', 'max:80'], 'consent' => ['nullable', 'boolean']]);
        $list = Customers::query($counter, $input['q'] ?? null, (bool) ($input['consent'] ?? false))->orderByRaw('MAX(b.settled_at) IS NULL')->orderByDesc('last_visit')->orderByDesc('c.id')->simplePaginate(30)->withQueryString();

        return view('crm.index', ['counter' => $counter, 'list' => $list, 'q' => $input['q'] ?? '', 'consentOnly' => (bool) ($input['consent'] ?? false)]);
    }

    public function show(Request $request, string $branch, string $customer): View
    {
        $counter = $this->counter($request, $branch, 'crm.view');

        return view('crm.show', [
            'counter' => $counter, 'customer' => Customers::find($counter, $customer),
            'bills' => Customers::bills($counter, (int) $customer), 'consents' => Customers::consents($counter, (int) $customer),
        ]);
    }

    public function update(Request $request, string $branch, string $customer): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'crm.manage');
        $input = $request->validate(['customer_name' => ['nullable', 'string', 'max:80'], 'customer_phone' => ['nullable', 'string', 'max:25'], 'marketing_consent' => ['nullable', 'boolean']]);
        $counter->locked(fn (Counter $locked) => Customers::update($locked, (int) $customer, $input));

        return to_route('staff.crm.show', [$branch, $customer])->with('status', 'Customer saved.');
    }

    public function consentText(Request $request, string $branch): RedirectResponse
    {
        $counter = $this->counter($request, $branch, 'crm.manage');
        $input = $request->validate(['consent_text' => ['nullable', 'string', 'max:300']]);
        $counter->locked(fn (Counter $locked) => Customers::saveConsentText($locked, $input['consent_text'] ?? null));

        return to_route('staff.crm.index', $branch)->with('status', 'Consent wording saved.');
    }

    public function anonymize(Request $request, string $branch, string $customer): RedirectResponse
    {
        $counter = Counter::crm($request->user('staff'), $branch);
        $request->validate(['confirm' => ['accepted']]);
        $counter->locked(fn (Counter $locked) => Customers::anonymize($locked, (int) $customer));

        return to_route('staff.crm.show', [$branch, $customer])->with('status', 'The name and phone were removed for good.');
    }

    public function export(Request $request, string $branch): BinaryFileResponse
    {
        $counter = $this->counter($request, $branch, 'crm.export');
        $consentOnly = $request->boolean('consent');
        $path = $counter->locked(fn (Counter $locked) => Customers::export($locked, $consentOnly));

        return response()->download($path, 'customers-'.now('Asia/Dhaka')->format('Y-m-d').'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend(true);
    }
}
