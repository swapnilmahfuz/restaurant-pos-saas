<?php

namespace App\Http\Middleware;

use App\Domain\Payroll\Salary;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Salary pages open only after the salary password was entered (and not timed out). Others are sent to the unlock page. */
final class RequireSalaryUnlock
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Salary::open()) {
            return $next($request);
        }
        if ($request->isMethod('GET')) {
            session(['hr_intended' => $request->getRequestUri()]);
        }

        return redirect()->route('staff.payroll.lock', ['branch' => $request->route('branch')])->with('status', 'Enter the salary password to continue.');
    }
}
