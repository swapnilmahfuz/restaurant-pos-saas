<?php

use App\Domain\Commercial\ModuleCatalog;
use App\Http\Controllers\CentralWorkspaceController;
use App\Http\Controllers\CounterController;
use App\Http\Controllers\CrmController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\GuestController;
use App\Http\Controllers\HrAdminController;
use App\Http\Controllers\IntegrationsController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\KitchenController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\LicensingController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\PlatformSettingsController;
use App\Http\Controllers\PosManagementController;
use App\Http\Controllers\ProcurementController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\ReservationsController;
use App\Http\Controllers\SandboxController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\ShopAccountController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\StaffAccountController;
use App\Http\Controllers\StaffWorkspaceController;
use App\Http\Controllers\SupplyDeskController;
use App\Http\Controllers\TablesController;
use App\Http\Middleware\HideCentralFromGuests;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

foreach (['restaurant', 'branch', 'staff', 'member'] as $parameter) {
    Route::pattern($parameter, '[1-9][0-9]{0,17}');
}

Route::get('/', [LandingController::class, 'welcome'])->name('landing');
Route::view('demo-request', 'auth.demo-request')->name('demo.request');
Route::post('demo-request', [LandingController::class, 'requestDemo'])->middleware('throttle:demo-request');
Route::view('demo-request/received', 'auth.demo-received')->name('demo.received');
Route::view('register', 'auth.register')->name('registration.form');
Route::view('register/received', 'auth.registration-received')->name('registration.received');
Route::post('register', [OnboardingController::class, 'register'])->middleware('throttle:registration');
Route::post('demo', [SandboxController::class, 'demo'])->middleware('throttle:public-demo')->name('demo.start');

Route::prefix('t/{token}')->name('guest.')->where(['token' => '[A-Za-z0-9]{1,64}'])->group(function (): void {
    Route::get('/', [GuestController::class, 'show'])->middleware('throttle:guest-view')->name('table');
    Route::post('review', [GuestController::class, 'review'])->middleware('throttle:guest-order')->name('review');
    Route::get('logo', [GuestController::class, 'logo'])->middleware('throttle:guest-view')->name('logo');
    Route::get('photo/{product}', [GuestController::class, 'photo'])->whereNumber('product')->middleware('throttle:guest-view')->name('photo');
    Route::post('requests', [GuestController::class, 'submit'])->middleware('throttle:guest-order')->name('submit');
    Route::get('requests/{key}', [GuestController::class, 'status'])->whereUuid('key')->middleware('throttle:guest-view')->name('status');
});

Route::get('r/{token}', [ReceiptController::class, 'show'])->where('token', '[A-Za-z0-9]{1,64}')->middleware('throttle:guest-view')->name('receipt.show');
Route::get('r/{token}/logo', [ReceiptController::class, 'publicLogo'])->where('token', '[A-Za-z0-9]{1,64}')->middleware('throttle:guest-view')->name('receipt.logo');
Route::get('r/{token}/download', [ReceiptController::class, 'download'])->where('token', '[A-Za-z0-9]{1,64}')->middleware('throttle:guest-view')->name('receipt.download');

Route::post('logout', [SessionController::class, 'logout'])->name('logout');

Route::post('hooks/{publicId}', [IntegrationsController::class, 'receive'])->where('publicId', '[a-z0-9]{32}')->middleware('throttle:120,1')->name('hooks.receive');

Route::prefix('staff')->name('staff.')->group(function (): void {
    Route::get('login', [SessionController::class, 'staffForm'])->name('login');
    Route::get('login/choose', [SessionController::class, 'chooseForm'])->name('login.choose');
    Route::post('login/choose', [SessionController::class, 'choose'])->middleware('throttle:profile-login')->name('login.choose.submit');
    Route::post('login/profile', [SessionController::class, 'profile'])->middleware('throttle:profile-login')->name('login.profile');
    Route::post('login/change-company', [SessionController::class, 'forgetCompany'])->name('login.change');
    Route::post('login', [SessionController::class, 'staff'])->middleware('throttle:staff-login');

    Route::middleware(['auth:staff', AuthenticateSession::class, 'active:staff'])->group(function (): void {
        Route::get('team', [StaffAccountController::class, 'team'])->name('team');
        Route::post('team/{member}/password', [StaffAccountController::class, 'reset'])->middleware('throttle:20,1')->name('team.password');
        Route::post('brand-colour', [StaffAccountController::class, 'brandColor'])->middleware('throttle:30,1')->name('brand.colour');
        Route::post('brand', [SessionController::class, 'switchBrand'])->middleware('throttle:30,1')->name('brand.switch');
        Route::post('theme', [StaffAccountController::class, 'theme'])->middleware('throttle:60,1')->name('theme');
        Route::get('password', [StaffAccountController::class, 'form'])->name('password');
        Route::post('password', [StaffAccountController::class, 'change'])->middleware('throttle:6,1')->name('password.update');
        Route::get('/', [StaffWorkspaceController::class, 'index'])->name('home');
        Route::post('branch-requests', [OnboardingController::class, 'requestBranch'])->name('branches.request');
        Route::get('branches/{branch}/modules/{module}', [StaffWorkspaceController::class, 'module'])->name('branches.module');
        Route::get('branches/{branch}', [StaffWorkspaceController::class, 'show'])->name('branches.show');
        Route::prefix('branches/{branch}/pos')->name('pos.')->group(function (): void {
            Route::get('/', [CounterController::class, 'index'])->name('counter');
            Route::get('menu', [CounterController::class, 'menu'])->name('menu');
            Route::post('quote', [CounterController::class, 'quote'])->middleware('throttle:240,1')->name('quote');
            Route::get('history', [CounterController::class, 'history'])->name('history');
            Route::get('items-sold', [CounterController::class, 'itemsSold'])->name('items');
            Route::get('complimentary', [CounterController::class, 'complimentary'])->name('complimentary');
            Route::get('bills/{bill}', [CounterController::class, 'show'])->whereNumber('bill')->name('bill');
            Route::get('requests/{key}', [CounterController::class, 'status'])->whereUuid('key')->name('status');
            Route::post('requests', [CounterController::class, 'submit'])->name('submit');
            Route::post('bills/{bill}/reverse', [CounterController::class, 'reverse'])->middleware('throttle:30,1')->whereNumber('bill')->name('reverse');
            Route::post('bills/{bill}/customer', [CounterController::class, 'customer'])->whereNumber('bill')->name('customer');
            Route::get('ready', [CounterController::class, 'ready'])->name('ready');
            Route::post('orders/{order}/serve', [CounterController::class, 'serve'])->whereNumber('order')->name('serve');
            Route::get('bills/{bill}/receipt', [ReceiptController::class, 'print'])->whereNumber('bill')->name('receipt');
            Route::post('bills/{bill}/receipt-link', [ReceiptController::class, 'link'])->whereNumber('bill')->name('receipt.link');
            Route::post('bills/{bill}/receipt-revoke', [ReceiptController::class, 'revoke'])->whereNumber('bill')->name('receipt.revoke');
            Route::get('receipt-logo', [ReceiptController::class, 'logo'])->name('logo');
            Route::get('photo/{product}', [CounterController::class, 'photo'])->whereNumber('product')->name('photo');
            Route::get('bills/{bill}/receipt-qr.png', [ReceiptController::class, 'qr'])->whereNumber('bill')->name('receipt.qr');
            Route::get('manage', [PosManagementController::class, 'menu'])->name('manage');
            Route::get('manage/printing', [PosManagementController::class, 'page'])->defaults('page', 'printing')->name('printing');
            Route::get('manage/billing', [PosManagementController::class, 'page'])->defaults('page', 'billing')->name('billing');
            Route::get('manage/tax-rates', [PosManagementController::class, 'page'])->defaults('page', 'taxes')->name('tax-rates');
            Route::get('manage/void-pin', [PosManagementController::class, 'page'])->defaults('page', 'void-pin')->name('void-pin');
            Route::get('manage/others', [PosManagementController::class, 'page'])->defaults('page', 'others')->name('others');
            Route::get('manage/access', [PosManagementController::class, 'page'])->defaults('page', 'access')->name('access');
            Route::get('manage/items', [PosManagementController::class, 'items'])->name('items');
            Route::get('manage/bulk', [PosManagementController::class, 'bulk'])->name('bulk');
            Route::get('manage/bulk/template.{format}', [PosManagementController::class, 'bulkTemplate'])->where('format', 'xlsx|csv')->name('bulk.template');
            Route::post('manage/bulk/check', [PosManagementController::class, 'bulkCheck'])->middleware('throttle:20,1')->name('bulk.check');
            Route::post('manage/bulk/confirm', [PosManagementController::class, 'bulkConfirm'])->middleware('throttle:20,1')->name('bulk.confirm');
            Route::post('manage/categories', [PosManagementController::class, 'category'])->name('categories');
            Route::post('manage/products', [PosManagementController::class, 'product'])->name('products');
            Route::post('manage/products/{product}/delete', [PosManagementController::class, 'deleteProduct'])->whereNumber('product')->name('products.delete');
            Route::post('manage/taxes', [PosManagementController::class, 'taxRate'])->name('taxes');
            Route::post('manage/availability', [PosManagementController::class, 'availability'])->name('availability');
            Route::post('manage/settings', [PosManagementController::class, 'settings'])->name('settings');
            Route::post('manage/receipt-layout', [PosManagementController::class, 'receiptLayout'])->name('layout');
            Route::post('manage/slip-size', [PosManagementController::class, 'slipSize'])->name('slip-size');
            Route::post('manage/void-password', [PosManagementController::class, 'voidPassword'])->middleware('throttle:10,1')->name('void-password');
            Route::post('manage/permissions', [PosManagementController::class, 'permissions'])->name('permissions');
        });
        Route::prefix('branches/{branch}/customers')->name('crm.')->group(function (): void {
            Route::get('/', [CrmController::class, 'index'])->name('index');
            Route::post('consent-text', [CrmController::class, 'consentText'])->name('consent-text');
            Route::get('export.xlsx', [CrmController::class, 'export'])->middleware('throttle:10,1')->name('export');
            Route::get('{customer}', [CrmController::class, 'show'])->whereNumber('customer')->name('show');
            Route::post('{customer}', [CrmController::class, 'update'])->whereNumber('customer')->name('update');
            Route::post('{customer}/anonymize', [CrmController::class, 'anonymize'])->whereNumber('customer')->name('anonymize');
        });
        Route::prefix('branches/{branch}/reservations')->name('reservations.')->group(function (): void {
            Route::get('/', [ReservationsController::class, 'index'])->name('index');
            Route::post('/', [ReservationsController::class, 'store'])->name('store');
            Route::get('{reservation}', [ReservationsController::class, 'show'])->whereNumber('reservation')->name('show');
            Route::post('{reservation}', [ReservationsController::class, 'update'])->whereNumber('reservation')->name('update');
            Route::post('{reservation}/seat', [ReservationsController::class, 'seat'])->whereNumber('reservation')->name('seat');
            Route::post('{reservation}/advance', [ReservationsController::class, 'advance'])->whereNumber('reservation')->name('advance');
            Route::post('{reservation}/advance/{kind}', [ReservationsController::class, 'release'])->whereNumber('reservation')->whereIn('kind', ['refund', 'keep'])->name('release');
            Route::post('{reservation}/{action}', [ReservationsController::class, 'move'])->whereNumber('reservation')->whereIn('action', ['confirm', 'arrive', 'cancel', 'no_show'])->name('move');
        });
        Route::prefix('branches/{branch}/inventory')->name('inventory.')->group(function (): void {
            Route::get('/', [InventoryController::class, 'index'])->name('index');
            Route::get('ingredients', [InventoryController::class, 'ingredients'])->name('ingredients');
            Route::post('ingredients', [InventoryController::class, 'saveIngredient'])->name('ingredients.save');
            Route::post('receive', [InventoryController::class, 'receive'])->name('receive');
            Route::post('waste', [InventoryController::class, 'waste'])->name('waste');
            Route::post('count', [InventoryController::class, 'count'])->name('count');
            Route::get('ledger', [InventoryController::class, 'ledger'])->name('ledger');
            Route::get('export/{type}.xlsx', [InventoryController::class, 'export'])->middleware('throttle:20,1')->name('export');
            Route::get('recipes', [InventoryController::class, 'recipes'])->name('recipes');
            Route::post('recipes', [InventoryController::class, 'storeRecipe'])->name('recipes.store');
            Route::get('recipes/{recipe}', [InventoryController::class, 'recipe'])->whereNumber('recipe')->name('recipe');
            Route::post('recipes/{recipe}/versions', [InventoryController::class, 'newVersion'])->whereNumber('recipe')->name('versions.new');
            Route::post('recipes/{recipe}/versions/{version}', [InventoryController::class, 'saveVersion'])->whereNumber(['recipe', 'version'])->name('versions.save');
            Route::post('recipes/{recipe}/versions/{version}/lines', [InventoryController::class, 'addLine'])->whereNumber(['recipe', 'version'])->name('lines.add');
            Route::post('recipes/{recipe}/versions/{version}/lines/{line}/remove', [InventoryController::class, 'removeLine'])->whereNumber(['recipe', 'version', 'line'])->name('lines.remove');
            Route::post('recipes/{recipe}/versions/{version}/{action}', [InventoryController::class, 'step'])->whereNumber(['recipe', 'version'])->whereIn('action', ['submit', 'approve', 'reject'])->name('versions.step');
        });
        Route::prefix('branches/{branch}/procurement')->name('procurement.')->group(function (): void {
            Route::get('/', [ProcurementController::class, 'index'])->name('index');
            Route::post('safety', [ProcurementController::class, 'safety'])->name('safety');
            Route::get('suppliers', [ProcurementController::class, 'suppliers'])->name('suppliers');
            Route::post('suppliers', [ProcurementController::class, 'saveSupplier'])->name('suppliers.save');
            Route::get('suppliers/{supplier}', [ProcurementController::class, 'supplier'])->whereNumber('supplier')->name('supplier');
            Route::post('suppliers/{supplier}/items', [ProcurementController::class, 'saveItem'])->whereNumber('supplier')->name('items.save');
            Route::get('order-store', [SupplyDeskController::class, 'store'])->name('store');
            Route::post('order-store', [SupplyDeskController::class, 'saveStore'])->middleware('throttle:120,1')->name('store.save');
            Route::get('desk', [SupplyDeskController::class, 'desk'])->name('desk');
            Route::post('desk/acknowledge', [SupplyDeskController::class, 'acknowledge'])->name('desk.ack');
            Route::post('desk/orders', [SupplyDeskController::class, 'makeOrders'])->name('desk.orders');
            Route::post('orders/{order}/lines/{line}/supplier', [SupplyDeskController::class, 'changeSupplier'])->whereNumber(['order', 'line'])->name('order.supplier');
            Route::get('supplier-days', [ProcurementController::class, 'plan'])->name('plan');
            Route::post('supplier-days', [ProcurementController::class, 'saveRange'])->name('plan.save');
            Route::post('supplier-days/{range}/remove', [ProcurementController::class, 'removeRange'])->whereNumber('range')->name('plan.remove');
            Route::get('requisitions', [ProcurementController::class, 'requisitions'])->name('requisitions');
            Route::post('requisitions', [ProcurementController::class, 'storeRequisition'])->name('requisitions.store');
            Route::get('requisitions/{requisition}', [ProcurementController::class, 'requisition'])->whereNumber('requisition')->name('requisition');
            Route::post('requisitions/{requisition}/lines', [ProcurementController::class, 'addLine'])->whereNumber('requisition')->name('lines.add');
            Route::post('requisitions/{requisition}/lines/{line}/remove', [ProcurementController::class, 'removeLine'])->whereNumber(['requisition', 'line'])->name('lines.remove');
            Route::post('requisitions/{requisition}/{action}', [ProcurementController::class, 'step'])->whereNumber('requisition')->whereIn('action', ['submit', 'approve', 'reject'])->name('requisition.step');
            Route::get('orders', [ProcurementController::class, 'orders'])->name('orders');
            Route::get('orders/{order}', [ProcurementController::class, 'order'])->whereNumber('order')->name('order');
            Route::post('orders/{order}/receive', [ProcurementController::class, 'receive'])->whereNumber('order')->name('order.receive');
            Route::post('orders/{order}/receipts/{receipt}/pay', [ProcurementController::class, 'pay'])->whereNumber(['order', 'receipt'])->name('order.pay');
            Route::post('orders/{order}/{action}', [ProcurementController::class, 'orderStep'])->whereNumber('order')->whereIn('action', ['place', 'cancel'])->name('order.step');
            Route::get('transfers', [ProcurementController::class, 'transfers'])->name('transfers');
            Route::post('transfers', [ProcurementController::class, 'sendTransfer'])->name('transfers.send');
            Route::get('transfers/{transfer}', [ProcurementController::class, 'transfer'])->whereNumber('transfer')->name('transfer');
            Route::post('transfers/{transfer}/{action}', [ProcurementController::class, 'transferStep'])->whereNumber('transfer')->whereIn('action', ['receive', 'cancel'])->name('transfer.step');
            Route::get('demand', [ProcurementController::class, 'demand'])->name('demand');
            Route::post('demand', [ProcurementController::class, 'addDemand'])->name('demand.add');
            Route::post('demand/{event}/toggle', [ProcurementController::class, 'toggleDemand'])->whereNumber('event')->name('demand.toggle');
        });
        Route::prefix('branches/{branch}/operations')->name('integrations.')->group(function (): void {
            Route::get('/', [IntegrationsController::class, 'index'])->name('index');
            Route::post('/', [IntegrationsController::class, 'store'])->name('store');
            Route::get('consolidated', [IntegrationsController::class, 'consolidated'])->name('consolidated');
            Route::get('{integration}', [IntegrationsController::class, 'show'])->whereNumber('integration')->name('show');
            Route::post('{integration}/cost', [IntegrationsController::class, 'cost'])->whereNumber('integration')->name('cost');
            Route::post('{integration}/approve-cost', [IntegrationsController::class, 'approveCost'])->whereNumber('integration')->name('approve');
            Route::post('{integration}/{action}', [IntegrationsController::class, 'toggle'])->whereNumber('integration')->whereIn('action', ['enable', 'disable'])->name('toggle');
            Route::post('{integration}/rotate', [IntegrationsController::class, 'rotate'])->whereNumber('integration')->name('rotate');
        });
        Route::prefix('branches/{branch}/hr')->name('payroll.')->group(function (): void {
            Route::get('/', [PayrollController::class, 'index'])->name('index');
            Route::get('employees/new', [PayrollController::class, 'employee'])->name('employee.new');
            Route::get('employees/bulk', [HrAdminController::class, 'bulk'])->name('bulk');
            Route::get('employees/template.csv', [HrAdminController::class, 'template'])->name('bulk.template');
            Route::post('employees/bulk/check', [HrAdminController::class, 'bulkCheck'])->middleware('throttle:20,1')->name('bulk.check');
            Route::post('employees/bulk/confirm', [HrAdminController::class, 'bulkConfirm'])->middleware('throttle:10,1')->name('bulk.confirm');
            Route::get('employees/{employee}', [PayrollController::class, 'employee'])->whereNumber('employee')->name('employee');
            Route::get('employees/{employee}/photo', [HrAdminController::class, 'photo'])->whereNumber('employee')->name('employee.photo');
            Route::get('employees/{employee}/id-card.pdf', [HrAdminController::class, 'idCard'])->whereNumber('employee')->middleware('throttle:30,1')->name('employee.card');
            Route::post('employees/{employee}/{to}', [HrAdminController::class, 'status'])->whereNumber('employee')->whereIn('to', ['activate', 'deactivate'])->name('employee.status');
            Route::post('employees/{employee}/delete', [HrAdminController::class, 'destroy'])->whereNumber('employee')->name('employee.delete');
            Route::post('employees', [PayrollController::class, 'saveEmployee'])->name('employee.save');
            Route::get('lock', [HrAdminController::class, 'lock'])->name('lock');
            Route::post('lock', [HrAdminController::class, 'unlock'])->middleware('throttle:30,1')->name('unlock');
            Route::post('lock/now', [HrAdminController::class, 'lockNow'])->name('lock.now');
            Route::get('settings/{section?}', [HrAdminController::class, 'settings'])->whereIn('section', ['holidays', 'leave', 'salary', 'privacy'])->name('settings');
            Route::post('settings/holidays', [HrAdminController::class, 'saveHolidays'])->name('settings.holidays');
            Route::post('settings/leave', [HrAdminController::class, 'saveLeave'])->name('settings.leave');
            Route::post('settings/salary', [HrAdminController::class, 'saveSalary'])->name('settings.salary');
            Route::post('settings/password', [HrAdminController::class, 'savePassword'])->middleware('throttle:10,1')->name('settings.password');
            Route::post('settings/access', [HrAdminController::class, 'saveAccess'])->name('settings.access');
            Route::get('roster', [PayrollController::class, 'roster'])->name('roster');
            Route::post('roster', [PayrollController::class, 'setRoster'])->name('roster.set');
            Route::post('shifts', [PayrollController::class, 'shift'])->name('shift');
            Route::post('attendance', [PayrollController::class, 'mark'])->name('attendance');
            Route::get('attendance', [HrAdminController::class, 'attendance'])->name('attendance.day');
            Route::get('attendance/report', [HrAdminController::class, 'attendanceReport'])->name('attendance.report');
            Route::get('attendance/settings', [HrAdminController::class, 'attendanceSettings'])->name('attendance.settings');
            Route::post('attendance/settings', [HrAdminController::class, 'saveAttendanceSettings'])->name('attendance.settings.save');
            Route::post('holidays', [PayrollController::class, 'holiday'])->name('holiday');
            Route::get('leaves', [PayrollController::class, 'leaves'])->name('leaves');
            Route::post('leaves', [PayrollController::class, 'requestLeave'])->name('leaves.request');
            Route::post('leaves/{leave}/{to}', [PayrollController::class, 'decideLeave'])->whereNumber('leave')->whereIn('to', ['approved', 'rejected', 'cancelled'])->name('leaves.decide');
            Route::middleware('salary')->group(function (): void {
                Route::get('advances', [HrAdminController::class, 'advances'])->name('advances');
                Route::post('advances', [HrAdminController::class, 'giveAdvance'])->name('advances.give');
                Route::post('employees/{employee}/advances', [PayrollController::class, 'advance'])->whereNumber('employee')->name('advance');
                Route::get('payroll', [PayrollController::class, 'runs'])->name('runs');
                Route::post('payroll/policy', [PayrollController::class, 'savePolicy'])->name('policy');
                Route::post('payroll/preview', [PayrollController::class, 'preview'])->name('preview');
                Route::get('payroll/{run}', [PayrollController::class, 'run'])->whereNumber('run')->name('run');
                Route::post('payroll/{run}/{action}', [PayrollController::class, 'runStep'])->whereNumber('run')->whereIn('action', ['approve', 'finalize'])->name('run.step');
                Route::post('payroll/{run}/lines/{line}/pay', [PayrollController::class, 'pay'])->whereNumber(['run', 'line'])->name('pay');
                Route::post('payroll/{run}/lines/{line}/adjust', [PayrollController::class, 'adjust'])->whereNumber(['run', 'line'])->name('adjust');
                Route::get('payroll/{run}/lines/{line}/payslip.pdf', [PayrollController::class, 'payslip'])->whereNumber(['run', 'line'])->name('payslip');
                Route::get('payroll/{run}/payslips.pdf', [PayrollController::class, 'payslips'])->whereNumber('run')->middleware('throttle:20,1')->name('payslips');
                Route::get('employees/{employee}/payslip/{month}.pdf', [PayrollController::class, 'payslipMonth'])->whereNumber('employee')->where('month', '\d{4}-\d{2}')->middleware('throttle:30,1')->name('payslip.month');
            });
            Route::get('export/{type}.xlsx', [PayrollController::class, 'export'])->middleware('throttle:20,1')->name('export');
        });
        Route::prefix('branches/{branch}/reports')->name('reports.')->group(function (): void {
            Route::get('/', [ReportsController::class, 'dashboard'])->middleware('today')->name('dashboard');
            Route::get('pnl', [ReportsController::class, 'pnl'])->middleware('today')->name('pnl');
            Route::get('expenses', [ReportsController::class, 'expenses'])->middleware('today')->name('expenses');
            Route::post('expenses', [ReportsController::class, 'storeExpense'])->name('expenses.store');
            Route::post('expenses/categories', [ReportsController::class, 'addExpenseCategory'])->name('expenses.category');
            Route::post('expenses/{expense}/pay', [ReportsController::class, 'payExpense'])->whereNumber('expense')->name('expenses.pay');
            Route::post('expenses/{expense}/update', [ReportsController::class, 'updateExpense'])->whereNumber('expense')->name('expenses.update');
            Route::post('expenses/{expense}/void', [ReportsController::class, 'voidExpense'])->whereNumber('expense')->name('expenses.void');
            Route::post('expenses/{expense}/delete', [ReportsController::class, 'deleteExpense'])->whereNumber('expense')->name('expenses.delete');
            Route::get('cash', [ReportsController::class, 'cash'])->middleware('today')->name('cash');
            Route::get('daily', [ReportsController::class, 'daily'])->middleware('today')->name('daily');
            Route::get('due', [ReportsController::class, 'due'])->middleware('today')->name('due');
            Route::get('daily.csv', [ReportsController::class, 'dailyCsv'])->middleware('throttle:20,1')->name('daily.csv');
            Route::post('cash', [ReportsController::class, 'saveCash'])->middleware('throttle:60,1')->name('cash.save');
            Route::post('cash/close', [ReportsController::class, 'closeCash'])->name('cash.close');
            Route::post('cash/reopen', [ReportsController::class, 'reopenCash'])->name('cash.reopen');
            Route::get('export', [ReportsController::class, 'exports'])->name('export');
            Route::get('export/{type}.xlsx', [ReportsController::class, 'download'])->middleware('throttle:20,1')->name('download');
        });
        Route::prefix('branches/{branch}/kitchen')->name('kitchen.')->group(function (): void {
            Route::get('/', [KitchenController::class, 'index'])->name('index');
            Route::post('orders/{order}/{to}', [KitchenController::class, 'advance'])->whereNumber('order')->whereIn('to', ['preparing', 'ready'])->name('advance');
            Route::post('orders/{order}/lines/{line}', [KitchenController::class, 'line'])->whereNumber(['order', 'line'])->name('line');
            Route::post('orders/{order}/confirm-ready', [KitchenController::class, 'confirmReady'])->whereNumber('order')->name('confirm');
            Route::post('orders/{order}/deliver', [KitchenController::class, 'deliver'])->whereNumber('order')->name('deliver');
            Route::post('orders/{order}/reopen', [KitchenController::class, 'reopen'])->whereNumber('order')->name('reopen');
            Route::get('orders/{order}/ticket', [KitchenController::class, 'ticket'])->whereNumber('order')->name('ticket');
        });
        Route::prefix('branches/{branch}/delivery')->name('delivery.')->group(function (): void {
            Route::get('/', [DeliveryController::class, 'index'])->name('index');
            Route::get('alerts', [DeliveryController::class, 'alerts'])->name('alerts');
            Route::post('switch', [DeliveryController::class, 'switch'])->name('switch');
            Route::post('settings', [DeliveryController::class, 'settings'])->name('settings');
            Route::post('requests/{deliveryRequest}/accept', [DeliveryController::class, 'accept'])->whereNumber('deliveryRequest')->name('accept');
            Route::post('requests/{deliveryRequest}/decline', [DeliveryController::class, 'decline'])->whereNumber('deliveryRequest')->name('decline');
            Route::post('requests/{deliveryRequest}/release', [DeliveryController::class, 'release'])->whereNumber('deliveryRequest')->name('release');
            Route::post('requests/{deliveryRequest}/receive', [DeliveryController::class, 'receive'])->whereNumber('deliveryRequest')->name('receive');
        });
        Route::prefix('branches/{branch}/tables')->name('tables.')->group(function (): void {
            Route::get('/', [TablesController::class, 'index'])->name('index');
            Route::post('/', [TablesController::class, 'save'])->name('save');
            Route::post('floors', [TablesController::class, 'addFloor'])->name('floor.add');
            Route::post('floors/{floor}/areas', [TablesController::class, 'addArea'])->whereNumber('floor')->name('area.add');
            Route::post('floors/{floor}/remove', [TablesController::class, 'removeFloor'])->whereNumber('floor')->name('floor.remove');
            Route::post('areas/{area}/remove', [TablesController::class, 'removeArea'])->whereNumber('area')->name('area.remove');
            Route::post('areas/{area}/layout', [TablesController::class, 'layout'])->whereNumber('area')->name('layout');
            Route::post('guest-ordering', [TablesController::class, 'guestOrdering'])->name('guest');
            Route::get('qr.pdf', [TablesController::class, 'pdf'])->name('pdf.all');
            Route::get('requests', [TablesController::class, 'requests'])->name('requests');
            Route::get('requests/alerts', [TablesController::class, 'alerts'])->name('alerts');
            Route::get('plan/states', [TablesController::class, 'states'])->name('states');
            Route::get('requests/pending', [TablesController::class, 'pending'])->name('pending');
            Route::post('requests/{guestRequest}/verify', [TablesController::class, 'verify'])->whereNumber('guestRequest')->name('verify');
            Route::post('requests/{guestRequest}/take', [TablesController::class, 'take'])->whereNumber('guestRequest')->name('take');
            Route::post('requests/{guestRequest}/accept', [TablesController::class, 'accept'])->whereNumber('guestRequest')->name('accept');
            Route::post('requests/{guestRequest}/reject', [TablesController::class, 'reject'])->whereNumber('guestRequest')->name('reject');
            Route::post('visits/{visit}/close', [TablesController::class, 'closeVisit'])->whereNumber('visit')->name('visit.close');
            Route::post('visits/{visit}/waiter', [TablesController::class, 'assign'])->whereNumber('visit')->name('visit.waiter');
            Route::post('visits/{visit}/customer', [TablesController::class, 'customer'])->whereNumber('visit')->name('visit.customer');
            Route::post('visits/{visit}/claim', [TablesController::class, 'claim'])->whereNumber('visit')->name('visit.claim');
            Route::post('{table}/status', [TablesController::class, 'status'])->whereNumber('table')->name('status');
            Route::post('{table}/qr', [TablesController::class, 'qr'])->whereNumber('table')->name('qr');
            Route::post('{table}/visit', [TablesController::class, 'openVisit'])->whereNumber('table')->name('visit.open');
            Route::get('{table}/qr.png', [TablesController::class, 'png'])->whereNumber('table')->name('png');
            Route::get('{table}/qr.pdf', [TablesController::class, 'pdf'])->whereNumber('table')->name('pdf');
        });

    });
});

Route::prefix('central')->name('central.')->group(function (): void {
    // No central sign-in address exists: administrators use the normal sign-in page, and signed-out visitors get 404.
    Route::middleware([HideCentralFromGuests::class, 'active:central'])->scopeBindings()->group(function (): void {
        Route::get('/', [CentralWorkspaceController::class, 'index'])->name('home');
        Route::get('restaurants', [CentralWorkspaceController::class, 'restaurants'])->name('restaurants.index');
        Route::get('inbox', [CentralWorkspaceController::class, 'inbox'])->name('inbox');
        Route::get('demo-requests', [LandingController::class, 'index'])->name('demo-requests');
        Route::patch('demo-requests/{demoRequest}', [LandingController::class, 'contacted'])->whereNumber('demoRequest')->name('demo-requests.contacted');
        Route::get('modules', [LicensingController::class, 'index'])->name('modules.index');
        Route::patch('modules/{module}', [LicensingController::class, 'platform'])->name('modules.update');
        Route::get('settings', [PlatformSettingsController::class, 'index'])->name('settings');
        Route::put('settings-contact', [PlatformSettingsController::class, 'contact'])->name('settings.contact');
        Route::put('settings/{slot}', [PlatformSettingsController::class, 'update'])->name('settings.update');
        Route::get('trials/new', fn () => view('central.trial', ['modules' => ModuleCatalog::MODULES]))->name('trials.new');
        Route::post('trials', [SandboxController::class, 'trial'])->name('trials.store');
        Route::post('restaurants', [CentralWorkspaceController::class, 'createRestaurant'])->name('restaurants.store');

        Route::prefix('restaurants/{restaurant}')->name('restaurants.')->group(function (): void {
            Route::get('/', [CentralWorkspaceController::class, 'show'])->name('show');
            Route::patch('approval', [OnboardingController::class, 'decideRestaurant'])->name('approval');
            Route::patch('branches/{branch}/approval', [OnboardingController::class, 'decideBranch'])->name('branches.approval');
            Route::patch('expiration', [SandboxController::class, 'expiration'])->name('expiration');
            Route::post('replacement', [SandboxController::class, 'replaceTrial'])->name('replacement');
            Route::put('licenses', [LicensingController::class, 'restaurantBulk'])->name('licenses.bulk');
            Route::patch('licenses/{module}', [LicensingController::class, 'restaurant'])->name('licenses');
            Route::put('branches/{branch}/licenses', [LicensingController::class, 'branchBulk'])->name('branches.licenses.bulk');
            Route::patch('branches/{branch}/licenses/{module}', [LicensingController::class, 'branch'])->name('branches.licenses');
            Route::patch('staff/{staff}/role', [CentralWorkspaceController::class, 'updateRole'])->name('staff.role');
            Route::patch('status', [CentralWorkspaceController::class, 'updateRestaurantStatus'])->name('status');
            Route::patch('landing', [LandingController::class, 'showOnLanding'])->name('landing');
            Route::patch('connection-cap', [CentralWorkspaceController::class, 'updateConnectionCap'])->name('connection-cap');
            Route::post('branches', [CentralWorkspaceController::class, 'createBranch'])->name('branches.store');
            Route::patch('branches/{branch}/status', [CentralWorkspaceController::class, 'updateBranchStatus'])->name('branches.status');
            Route::patch('branches/{branch}/marketplace', [CentralWorkspaceController::class, 'updateMarketplace'])->name('branches.marketplace');
            Route::post('staff', [CentralWorkspaceController::class, 'createStaff'])->name('staff.store');
            Route::patch('staff/{staff}/status', [CentralWorkspaceController::class, 'updateStaffStatus'])->name('staff.status');
            Route::put('staff/{staff}/branches', [CentralWorkspaceController::class, 'updateAssignments'])->name('staff.branches');
        });
    });
});

// Customer accounts and the public order pages. Kept last: a branch link is one word that no earlier route uses.
Route::prefix('my')->name('shop.')->group(function (): void {
    Route::get('signup', [ShopAccountController::class, 'signupForm'])->middleware('throttle:shop-view')->name('signup');
    Route::post('signup', [ShopAccountController::class, 'signup'])->middleware('throttle:shop-signup');
    Route::get('signin', [ShopAccountController::class, 'signinForm'])->middleware('throttle:shop-view')->name('signin');
    Route::post('signin', [ShopAccountController::class, 'signin'])->middleware('throttle:shop-login');
    Route::post('signout', [ShopAccountController::class, 'signout'])->name('signout');
    Route::get('forgot', [ShopAccountController::class, 'forgotForm'])->middleware('throttle:shop-view')->name('forgot');
    Route::post('forgot', [ShopAccountController::class, 'forgot'])->middleware('throttle:shop-forgot');
    Route::get('reset/{token}', [ShopAccountController::class, 'resetForm'])->where('token', '[A-Za-z0-9]{1,64}')->middleware('throttle:shop-view')->name('reset');
    Route::post('reset/{token}', [ShopAccountController::class, 'reset'])->where('token', '[A-Za-z0-9]{1,64}')->middleware('throttle:shop-login');
    Route::middleware(['auth:customer', AuthenticateSession::class])->group(function (): void {
        Route::get('orders', [ShopAccountController::class, 'orders'])->name('orders');
        Route::get('orders/{id}', [ShopAccountController::class, 'order'])->whereNumber('id')->name('order');
    });
});

$shopSlug = '[a-z0-9]+(-[a-z0-9]+)*';
Route::get('{slug}', [ShopController::class, 'show'])->where('slug', $shopSlug)->middleware('throttle:shop-view')->name('shop.show');
Route::get('{slug}/logo', [ShopController::class, 'logo'])->where('slug', $shopSlug)->middleware('throttle:shop-view')->name('shop.logo');
Route::get('{slug}/cover', [ShopController::class, 'cover'])->where('slug', $shopSlug)->middleware('throttle:shop-view')->name('shop.cover');
Route::get('{slug}/photo/{product}', [ShopController::class, 'photo'])->where('slug', $shopSlug)->whereNumber('product')->middleware('throttle:240,1')->name('shop.photo');
Route::get('{slug}/replace', [ShopController::class, 'replaceForm'])->where('slug', $shopSlug)->middleware('throttle:shop-view')->name('shop.replace');
Route::post('{slug}/replace', [ShopController::class, 'replace'])->where('slug', $shopSlug)->middleware('throttle:shop-view')->name('shop.replace.choose');
Route::post('{slug}/review', [ShopController::class, 'review'])->where('slug', $shopSlug)->middleware('throttle:shop-view')->name('shop.review');
Route::get('{slug}/cart', [ShopController::class, 'cart'])->where('slug', $shopSlug)->middleware('throttle:shop-view')->name('shop.cart');
Route::post('{slug}/order', [ShopController::class, 'order'])->where('slug', $shopSlug)->middleware('throttle:shop-order')->name('shop.submit');
