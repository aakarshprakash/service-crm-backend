<?php

use App\Http\Controllers\Api\V1\AttendanceRequestController;
use App\Http\Controllers\Api\V1\Admin\PlatformController;
use App\Http\Controllers\Api\V1\AssetController;
use App\Http\Controllers\Api\V1\BooksController;
use App\Http\Controllers\Api\V1\BrandSpareController;
use App\Http\Controllers\Api\V1\FinancialYearController;
use App\Http\Controllers\Api\V1\SpareBulkController;
use App\Http\Controllers\Api\V1\SpareFileController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\EnquiryController;
use App\Http\Controllers\Api\V1\OfficeDayCloseController;
use App\Http\Controllers\Api\V1\ExpenseClaimController;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\IncomeController;
use App\Http\Controllers\Api\V1\HrController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CashAdvanceController;
use App\Http\Controllers\Api\V1\CashCloseController;
use App\Http\Controllers\Api\V1\WalletController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\EstimateController;
use App\Http\Controllers\Api\V1\HardDeleteController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\JobController;
use App\Http\Controllers\Api\V1\JobLocationController;
use App\Http\Controllers\Api\V1\JobPartController;
use App\Http\Controllers\Api\V1\MasterDataController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\Portal\PortalController;
use App\Http\Controllers\Api\V1\PublicPaymentController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\SalaryAdvanceController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\VisitController;
use App\Http\Controllers\Api\V1\WalkInBillController;
use Illuminate\Support\Facades\Route;

/*
| REST API v1 (§8). Tenant is always derived from the authenticated user
| (middleware "tenant"); every route is guarded by an explicit ability (§4).
*/

Route::prefix('v1')->group(function () {

    // ---- Public -----------------------------------------------------------
    Route::middleware('throttle:public')->group(function () {
        Route::get('plans', [AuthController::class, 'plans']);
        Route::get('version', fn () => response()->json(['data' => [
            'version' => config('app.version'), 'min_mobile_version' => config('app.min_mobile_version'), 'min_manager_version' => config('app.min_manager_version'),
        ]]));
        Route::get('portal/company/{slug}', [AuthController::class, 'portalCompany'])->where('slug', '[a-z0-9-]+');
        Route::get('pay/{token}', [PublicPaymentController::class, 'show']);
        Route::get('pay/{token}/pdf', [PublicPaymentController::class, 'pdf']);
        Route::get('pay/{token}/all/{key}', [PublicPaymentController::class, 'allPdf'])->where('key', '[a-f0-9]{40}');
        Route::post('pay/{token}/order', [PublicPaymentController::class, 'createOrder']);
        Route::post('pay/{token}/confirm', [PublicPaymentController::class, 'confirm']);
        // The estimate PDF behind the link shared with the customer.
        Route::get('estimate/{token}/pdf', [EstimateController::class, 'publicPdf'])->where('token', '[A-Za-z0-9]{40,64}')->name('estimates.public-pdf');
        // Customer shares their location for a job (link sent by SMS / WhatsApp).
        Route::get('share-location/{token}', [JobLocationController::class, 'publicShow']);
        Route::post('share-location/{token}', [JobLocationController::class, 'publicStore'])->middleware('throttle:10,1');
    });

    Route::post('payments/webhook/{driver}/{tenant?}', [PublicPaymentController::class, 'webhook'])
        ->middleware('throttle:120,1')->where(['driver' => '[a-z]+', 'tenant' => '[a-z0-9-]+']);

    Route::get('files/images/{image}', [VisitController::class, 'image'])->name('files.image')->middleware('signed');
    Route::get('files/voice/{note}', [VisitController::class, 'voice'])->name('files.voice')->middleware('signed');
    Route::get('files/receipts/{claim}', [ExpenseClaimController::class, 'receiptFile'])->name('files.receipt')->middleware('signed');

    Route::prefix('auth')->group(function () {
        Route::middleware('throttle:login')->group(function () {
            Route::post('login', [AuthController::class, 'login']);
            Route::post('token', [AuthController::class, 'token']);
            Route::post('register', [AuthController::class, 'register']);
            Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
            Route::post('reset-password', [AuthController::class, 'resetPassword']);
        });
        Route::middleware('throttle:otp')->group(function () {
            Route::post('otp/request', [AuthController::class, 'otpRequest']);
            Route::post('otp/verify', [AuthController::class, 'otpVerify']);
        });
    });

    // ---- Authenticated ------------------------------------------------------
    Route::middleware(['auth:sanctum', 'tenant', 'password.current', 'throttle:api', 'idempotent'])->group(function () {

        Route::prefix('auth')->group(function () {
            Route::get('me', [AuthController::class, 'me']);
            Route::post('logout', [AuthController::class, 'logout']);
            Route::put('profile', [AuthController::class, 'updateProfile']);
            Route::put('password', [AuthController::class, 'changePassword'])->middleware('throttle:login');
            Route::post('two-factor', [AuthController::class, 'twoFactorSetup'])->middleware('throttle:login');
            Route::post('two-factor/confirm', [AuthController::class, 'twoFactorConfirm'])->middleware('throttle:login');
            Route::delete('two-factor', [AuthController::class, 'twoFactorDisable']);
            // Own limit, outside the shared per-user API budget: technician app builds before
            // 2.1.2 re-register the push token in a loop, which must not lock the user out.
            Route::post('device', [AuthController::class, 'registerDevice'])->withoutMiddleware('throttle:api')->middleware('throttle:device');
            Route::post('device/test', [AuthController::class, 'testPush'])->middleware('throttle:5,1');
            // Pop-up notifications in the web app.
            Route::get('web-push', [AuthController::class, 'webPushKey']);
            Route::post('web-push', [AuthController::class, 'registerBrowser'])->middleware('throttle:20,1');
            Route::delete('web-push', [AuthController::class, 'unregisterBrowser']);
            Route::post('web-push/test', [AuthController::class, 'testBrowserPush'])->middleware('throttle:5,1');
            // Own signed-in devices: see them and sign out the others.
            Route::get('sessions', [AuthController::class, 'sessions']);
            Route::delete('sessions/{id}', [AuthController::class, 'revokeSession'])->whereNumber('id');
            Route::post('sessions/sign-out-others', [AuthController::class, 'signOutOthers']);
        });
        Route::post('impersonation/stop', [PlatformController::class, 'stopImpersonating']);

        // Super Admin (§5.1)
        Route::prefix('admin')->middleware('can:platform.manage')->group(function () {
            Route::get('metrics', [PlatformController::class, 'metrics']);
            Route::get('tenants', [PlatformController::class, 'tenants']);
            Route::post('tenants', [PlatformController::class, 'storeTenant']);
            Route::get('tenants/{id}', [PlatformController::class, 'showTenant'])->whereNumber('id');
            Route::patch('tenants/{id}', [PlatformController::class, 'updateTenant'])->whereNumber('id');
            Route::patch('tenants/{id}/status', [PlatformController::class, 'setTenantStatus'])->whereNumber('id');
            Route::delete('tenants/{id}', [PlatformController::class, 'destroyTenant'])->whereNumber('id');
            Route::post('tenants/{id}/impersonate', [PlatformController::class, 'impersonate'])->whereNumber('id');
            Route::get('plans', [PlatformController::class, 'plans']);
            Route::post('plans', [PlatformController::class, 'storePlan']);
            Route::patch('plans/{id}', [PlatformController::class, 'updatePlan'])->whereNumber('id');
            Route::get('audit-logs', [PlatformController::class, 'auditLogs']);
        });

        // Dashboards
        Route::get('dashboard', [DashboardController::class, 'tenant'])->middleware('can:dashboard.view');
        Route::get('dashboard/technician', [DashboardController::class, 'technician'])->middleware('can:visits.execute');
        Route::get('approvals', [DashboardController::class, 'approvals'])->middleware('can:dashboard.view');
        Route::get('approvals/summary', [DashboardController::class, 'approvalsSummary'])->middleware('can:dashboard.view');

        // Users & attendance
        Route::middleware('can:users.view')->group(function () {
            Route::get('users', [UserController::class, 'index']);
            Route::get('users/{id}', [UserController::class, 'show'])->whereNumber('id');
            Route::get('punch-logs', [UserController::class, 'punchLogs']);
        });
        Route::get('users/options', [UserController::class, 'options'])->middleware('can:users.options');
        Route::middleware('can:users.manage')->group(function () {
            Route::post('users', [UserController::class, 'store']);
            Route::patch('users/{id}', [UserController::class, 'update'])->whereNumber('id');
            Route::patch('users/{id}/status', [UserController::class, 'setStatus'])->whereNumber('id');
            Route::post('users/{id}/invite', [UserController::class, 'resendInvite'])->whereNumber('id');
            // Access control for staff logins (web, Technician app, Manager app).
            Route::get('users/{id}/sessions', [UserController::class, 'sessions'])->whereNumber('id');
            Route::delete('users/{id}/sessions/{session}', [UserController::class, 'revokeSession'])->whereNumber(['id', 'session']);
            Route::delete('users/{id}/two-factor', [UserController::class, 'resetTwoFactor'])->whereNumber('id');
            Route::post('users/{id}/sign-out', [UserController::class, 'signOutEverywhere'])->whereNumber('id');
            Route::post('users/{id}/password', [UserController::class, 'resetPassword'])->whereNumber('id')->middleware('throttle:20,1');
        });
        Route::post('punch', [HrController::class, 'punch'])->middleware('can:punch');

        // Master data (§5.14)
        Route::get('master/lookups', [MasterDataController::class, 'lookups'])->middleware('can:master.view');
        Route::post('master/quick/{type}', [MasterDataController::class, 'quickAdd'])->middleware(['can:master.quick_add', 'throttle:30,1']);
        Route::middleware('can:master.manage')->group(function () {
            Route::get('master/{type}', [MasterDataController::class, 'index']);
            Route::post('master/{type}', [MasterDataController::class, 'store']);
            Route::patch('master/{type}/{id}', [MasterDataController::class, 'update'])->whereNumber('id');
            Route::delete('master/{type}/{id}', [MasterDataController::class, 'destroy'])->whereNumber('id');
        });

        // Customers (§5.4)
        Route::middleware('can:customers.view')->group(function () {
            Route::get('customers', [CustomerController::class, 'index']);
            Route::get('customers/{id}', [CustomerController::class, 'show'])->whereNumber('id');
        });
        Route::middleware('can:customers.manage')->group(function () {
            Route::post('customers', [CustomerController::class, 'store']);
            Route::patch('customers/{id}', [CustomerController::class, 'update'])->whereNumber('id');
            Route::post('customers/{id}/products', [CustomerController::class, 'storeProduct'])->whereNumber('id');
            Route::patch('customers/{id}/products/{productId}', [CustomerController::class, 'updateProduct'])->whereNumber(['id', 'productId']);
        });
        Route::middleware('can:customers.privacy')->group(function () {
            Route::get('customers/{id}/export', [CustomerController::class, 'export'])->whereNumber('id');
            Route::delete('customers/{id}', [CustomerController::class, 'anonymize'])->whereNumber('id');
        });

        // Jobs (§5.5)
        Route::middleware('can:jobs.view')->group(function () {
            Route::get('jobs', [JobController::class, 'index']);
            Route::get('jobs/counts', [JobController::class, 'counts']);
            Route::get('jobs/quick-counts', [JobController::class, 'quickCounts']);
            Route::get('jobs/location-analysis', [JobController::class, 'locationAnalysis']);
            Route::get('jobs/calendar', [JobController::class, 'calendar']);
            Route::get('jobs/{id}', [JobController::class, 'show'])->whereNumber('id');
            Route::get('jobs/{id}/previous-services', [JobController::class, 'previousServicesList'])->whereNumber('id');
            Route::get('jobs/{id}/job-card', [JobController::class, 'jobCard'])->whereNumber('id');
            Route::get('jobs/{id}/photos.zip', [JobController::class, 'photosZip'])->whereNumber('id')->middleware('throttle:exports');
            Route::post('jobs/{id}/feedback', [JobController::class, 'feedback'])->whereNumber('id')->middleware('throttle:30,1');
            Route::post('jobs/{id}/invoice', [WalkInBillController::class, 'storeForJob'])->whereNumber('id')->middleware(['can:invoices.create_for_job', 'throttle:30,1']);
            // Made before the visit, for the technician's bill to start from (Settings → Preferences → Jobs).
            Route::post('jobs/{id}/pre-invoice', [WalkInBillController::class, 'storePrebill'])->whereNumber('id')->middleware(['can:invoices.prebill', 'throttle:30,1']);
            Route::patch('jobs/{id}/pre-invoice', [WalkInBillController::class, 'updatePrebill'])->whereNumber('id')->middleware(['can:invoices.prebill', 'throttle:30,1']);
            Route::delete('jobs/{id}/pre-invoice', [WalkInBillController::class, 'cancelPrebill'])->whereNumber('id')->middleware(['can:invoices.prebill', 'throttle:30,1']);
            Route::post('jobs/{id}/notes', [JobController::class, 'addNote'])->whereNumber('id')->middleware('throttle:30,1');
        });
        Route::middleware('can:jobs.approve_cancel')->group(function () {
            Route::post('jobs/{id}/cancel/approve', [JobController::class, 'approveCancel'])->whereNumber('id');
            Route::post('jobs/{id}/cancel/reject', [JobController::class, 'rejectCancel'])->whereNumber('id');
        });
        Route::middleware('can:jobs.approve_resume')->group(function () {
            Route::post('jobs/{id}/resume/approve', [JobController::class, 'approveResume'])->whereNumber('id');
            Route::post('jobs/{id}/resume/reject', [JobController::class, 'rejectResume'])->whereNumber('id');
        });
        Route::middleware('can:jobs.parts')->group(function () {
            Route::post('jobs/{id}/parts', [JobPartController::class, 'store'])->whereNumber('id');
            Route::patch('jobs/{id}/parts/{partId}', [JobPartController::class, 'update'])->whereNumber(['id', 'partId']);
            Route::delete('jobs/{id}/parts/{partId}', [JobPartController::class, 'destroy'])->whereNumber(['id', 'partId']);
        });
        Route::middleware('can:jobs.manage')->group(function () {
            Route::post('jobs', [JobController::class, 'store']);
            Route::patch('jobs/{id}', [JobController::class, 'update'])->whereNumber('id');
            Route::patch('jobs/{id}/assign', [JobController::class, 'assign'])->whereNumber('id');
            Route::post('jobs/{id}/unassign', [JobController::class, 'unassign'])->whereNumber('id');
            Route::post('jobs/{id}/auto-assign', [JobController::class, 'autoAssign'])->whereNumber('id');
            Route::patch('jobs/{id}/reschedule', [JobController::class, 'reschedule'])->whereNumber('id');
            Route::post('jobs/{id}/cancel', [JobController::class, 'cancel'])->whereNumber('id');
            Route::post('jobs/{id}/part-pending', [JobController::class, 'partPending'])->whereNumber('id');
            Route::post('jobs/{id}/part-received', [JobController::class, 'partReceived'])->whereNumber('id');
            Route::post('jobs/{id}/reopen', [JobController::class, 'reopen'])->whereNumber('id')->middleware('throttle:10,1');
            Route::post('jobs/{id}/status', [JobController::class, 'setStatus'])->whereNumber('id')->middleware('throttle:30,1');
            Route::post('jobs/{id}/follow-up', [JobController::class, 'followUp'])->whereNumber('id');
            Route::post('jobs/{id}/location', [JobLocationController::class, 'set'])->whereNumber('id')->middleware('throttle:30,1');
            Route::post('jobs/{id}/location-request', [JobLocationController::class, 'requestLink'])->whereNumber('id');
            Route::post('jobs/{id}/photos', [JobController::class, 'addPhoto'])->whereNumber('id')->middleware('throttle:uploads');
            Route::delete('jobs/{id}/photos/{imageId}', [JobController::class, 'removePhoto'])->whereNumber(['id', 'imageId']);
        });

        // Service execution (§5.6) – technician only
        Route::middleware('can:visits.execute')->group(function () {
            Route::post('jobs/{id}/visits/start', [VisitController::class, 'start'])->whereNumber('id');
            Route::patch('jobs/{id}/details', [VisitController::class, 'prepare'])->whereNumber('id');
            Route::post('jobs/{id}/cancel-request', [VisitController::class, 'requestCancel'])->whereNumber('id');
            Route::post('jobs/{id}/reschedule-visit', [VisitController::class, 'reschedule'])->whereNumber('id')->middleware('throttle:20,1');
            Route::post('jobs/{id}/resume-request', [VisitController::class, 'requestResume'])->whereNumber('id')->middleware('throttle:10,1');
            Route::post('jobs/{id}/customer-location', [JobLocationController::class, 'fromJob'])->whereNumber('id');
            Route::post('jobs/{id}/alternate-number', [VisitController::class, 'alternateNumber'])->whereNumber('id');
            Route::get('my/parts', [VisitController::class, 'myParts']);
            Route::get('visits/active', [VisitController::class, 'active']);
            Route::get('visits/{id}', [VisitController::class, 'show'])->whereNumber('id');
            Route::patch('visits/{id}', [VisitController::class, 'update'])->whereNumber('id');
            Route::post('visits/{id}/images', [VisitController::class, 'uploadImage'])->whereNumber('id')->middleware('throttle:uploads');
            Route::post('visits/{id}/signature', [VisitController::class, 'sign'])->whereNumber('id')->middleware('throttle:uploads');
            Route::post('visits/{id}/voice-notes', [VisitController::class, 'uploadVoice'])->whereNumber('id')->middleware('throttle:uploads');
            Route::delete('visits/{id}/voice-notes/{noteId}', [VisitController::class, 'deleteVoice'])->whereNumber(['id', 'noteId']);
            Route::post('visits/{id}/customer-location', [JobLocationController::class, 'fromSite'])->whereNumber('id');
            Route::delete('visits/{id}/images/{imageId}', [VisitController::class, 'deleteImage'])->whereNumber(['id', 'imageId']);
            Route::post('visits/{id}/spares', [VisitController::class, 'addSpare'])->whereNumber('id');
            Route::delete('visits/{id}/spares/{usageId}', [VisitController::class, 'removeSpare'])->whereNumber(['id', 'usageId']);
            Route::post('visits/{id}/parts', [VisitController::class, 'addPart'])->whereNumber('id');
            Route::patch('visits/{id}/parts/{partId}', [VisitController::class, 'updatePart'])->whereNumber(['id', 'partId']);
            Route::delete('visits/{id}/parts/{partId}', [VisitController::class, 'removePart'])->whereNumber(['id', 'partId']);
            Route::put('visits/{id}/charges', [VisitController::class, 'saveCharges'])->whereNumber('id');
            Route::post('visits/{id}/bill-preview', [VisitController::class, 'billPreview'])->whereNumber('id')->middleware('throttle:120,1');
            Route::post('visits/{id}/complete', [VisitController::class, 'complete'])->whereNumber('id');
            Route::post('invoices/{id}/collect', [InvoiceController::class, 'collect'])->whereNumber('id');
        });

        // Estimates (quotations) made by the office.
        Route::middleware('can:estimates.view')->group(function () {
            Route::get('estimates', [EstimateController::class, 'index']);
            Route::get('estimates/summary', [EstimateController::class, 'summary']);
            Route::get('estimates/{id}', [EstimateController::class, 'show'])->whereNumber('id');
            Route::get('estimates/{id}/pdf', [EstimateController::class, 'pdf'])->whereNumber('id');
        });
        Route::middleware('can:estimates.manage')->group(function () {
            Route::post('estimates', [EstimateController::class, 'store']);
            Route::patch('estimates/{id}', [EstimateController::class, 'update'])->whereNumber('id');
            Route::post('estimates/{id}/status', [EstimateController::class, 'setStatus'])->whereNumber('id');
            Route::post('estimates/{id}/duplicate', [EstimateController::class, 'duplicate'])->whereNumber('id');
            Route::delete('estimates/{id}', [EstimateController::class, 'destroy'])->whereNumber('id');
        });

        // SAPRE spare parts: parts the brand billed, returning the warranty ones, OW billing.
        Route::middleware('can:spares.view')->group(function () {
            Route::get('spares', [BrandSpareController::class, 'index']);
            Route::get('spares/summary', [BrandSpareController::class, 'summary']);
            Route::get('spares/recent', [BrandSpareController::class, 'recent']);
            Route::get('spares/export', [SpareFileController::class, 'export'])->middleware('throttle:10,1');
            Route::get('spares/template', [SpareFileController::class, 'template'])->middleware('throttle:10,1');
            Route::get('spares/imports', [SpareFileController::class, 'history']);
            Route::get('spares/{id}', [BrandSpareController::class, 'show'])->whereNumber('id');
            Route::get('spares/{id}/activity', [BrandSpareController::class, 'activity'])->whereNumber('id');
        });
        Route::middleware('can:spares.manage')->group(function () {
            Route::post('spares', [BrandSpareController::class, 'store']);
            Route::post('spares/bulk', SpareBulkController::class);
            Route::post('spares/import', [SpareFileController::class, 'import'])->middleware('throttle:20,1');
            Route::post('spares/company-pending', [SpareFileController::class, 'companyPending'])->middleware('throttle:20,1');
            Route::patch('spares/{id}', [BrandSpareController::class, 'update'])->whereNumber('id');
            Route::delete('spares/{id}', [BrandSpareController::class, 'destroy'])->whereNumber('id');
        });

        // Enquiries (leads) for repairs and sales.
        Route::middleware('can:enquiries.view')->group(function () {
            Route::get('enquiries', [EnquiryController::class, 'index']);
            Route::get('enquiries/summary', [EnquiryController::class, 'summary']);
            Route::get('enquiries/{id}', [EnquiryController::class, 'show'])->whereNumber('id');
        });
        Route::middleware('can:enquiries.manage')->group(function () {
            Route::post('enquiries', [EnquiryController::class, 'store']);
            Route::patch('enquiries/{id}', [EnquiryController::class, 'update'])->whereNumber('id');
            Route::post('enquiries/{id}/notes', [EnquiryController::class, 'note'])->whereNumber('id');
            Route::post('enquiries/{id}/status', [EnquiryController::class, 'status'])->whereNumber('id');
            Route::post('enquiries/{id}/customer', [EnquiryController::class, 'customer'])->whereNumber('id');
            Route::delete('enquiries/{id}', [EnquiryController::class, 'destroy'])->whereNumber('id');
        });

        // Walk-in (counter) bills, expenses and the mini accounts books.
        Route::post('walk-in-bills', [WalkInBillController::class, 'store'])->middleware('can:billing.walkin');
        Route::middleware('can:expenses.manage')->group(function () {
            Route::get('expenses', [ExpenseController::class, 'index']);
            Route::post('expenses', [ExpenseController::class, 'store']);
            Route::patch('expenses/{id}', [ExpenseController::class, 'update'])->whereNumber('id');
            Route::delete('expenses/{id}', [ExpenseController::class, 'destroy'])->whereNumber('id');
            Route::get('incomes', [IncomeController::class, 'index']);
            Route::post('incomes', [IncomeController::class, 'store']);
            Route::patch('incomes/{id}', [IncomeController::class, 'update'])->whereNumber('id');
            Route::delete('incomes/{id}', [IncomeController::class, 'destroy'])->whereNumber('id');
            Route::get('expense-claims', [ExpenseClaimController::class, 'index']);
            Route::patch('expense-claims/{id}', [ExpenseClaimController::class, 'update'])->whereNumber('id');
            Route::post('expense-claims', [ExpenseClaimController::class, 'storeForStaff']);
            Route::post('expense-claims/{id}/approve', [ExpenseClaimController::class, 'approve'])->whereNumber('id');
            Route::post('expense-claims/approve-group', [ExpenseClaimController::class, 'approveGroup']);
            Route::post('expense-claims/{id}/reject', [ExpenseClaimController::class, 'reject'])->whereNumber('id');
            Route::post('expense-claims/{id}/revert', [ExpenseClaimController::class, 'revert'])->whereNumber('id');
        });
        Route::middleware('can:accounts.view')->group(function () {
            Route::get('books/summary', [BooksController::class, 'summary']);
            Route::get('books/years', [BooksController::class, 'years']);
            Route::get('books/financial-years', [FinancialYearController::class, 'index']);
            Route::get('books/day-book', [BooksController::class, 'dayBook']);
            Route::get('books/overview', [BooksController::class, 'overview']);
            Route::get('books/ledger', [BooksController::class, 'ledger']);
            Route::get('books/register', [BooksController::class, 'register']);
            Route::get('books/receivables', [BooksController::class, 'receivables']);
            Route::get('books/profit-loss', [BooksController::class, 'profitLoss']);
            Route::get('books/transfers', [BooksController::class, 'transfers']);
            Route::get('books/accounts', [BooksController::class, 'accounts']);
            Route::get('books/accounts/ledger', [BooksController::class, 'accountLedger']);
            Route::get('books/accounts/customers', [BooksController::class, 'customerAccounts']);
        });
        Route::middleware('can:expenses.manage')->group(function () {
            Route::put('books/opening', [BooksController::class, 'updateOpening']);
            Route::delete('books/opening', [BooksController::class, 'undoOpening']);
            Route::put('books/years', [BooksController::class, 'updateYear']);
            Route::post('books/transfers', [BooksController::class, 'storeTransfer']);
            Route::delete('books/transfers/{id}', [BooksController::class, 'destroyTransfer'])->whereNumber('id');
        });
        // Closing a financial year locks everything in it; only an admin reopens one.
        Route::middleware('can:books.close')->group(function () {
            Route::get('books/financial-years/check', [FinancialYearController::class, 'check']);
            Route::post('books/financial-years/close', [FinancialYearController::class, 'close']);
            Route::put('books/financial-years/opening', [FinancialYearController::class, 'opening']);
        });
        Route::post('books/financial-years/reopen', [FinancialYearController::class, 'reopen'])->middleware('can:books.reopen');
        // The office's end-of-day cash count, which locks the office's entries up to that day.
        Route::get('books/day-close', [OfficeDayCloseController::class, 'show'])->middleware('can:accounts.view');
        Route::post('books/day-close', [OfficeDayCloseController::class, 'store'])->middleware('can:books.close');
        Route::delete('books/day-close/{id}', [OfficeDayCloseController::class, 'destroy'])->whereNumber('id')->middleware('can:books.reopen');

        // HR (v2.1): self service for every staff member…
        Route::middleware('can:self.service')->prefix('my')->group(function () {
            Route::get('punch', [HrController::class, 'myPunch']);
            Route::get('attendance', [HrController::class, 'myAttendance']);
            Route::get('leaves', [HrController::class, 'myLeaves']);
            Route::post('leaves', [HrController::class, 'applyLeave']);
            Route::post('leaves/{id}/cancel', [HrController::class, 'cancelLeave'])->whereNumber('id');
            Route::get('punch-corrections', [AttendanceRequestController::class, 'mine']);
            Route::post('punch-corrections', [AttendanceRequestController::class, 'store'])->middleware('throttle:20,1');
            Route::post('punch-corrections/{id}/cancel', [AttendanceRequestController::class, 'cancel'])->whereNumber('id');
            Route::get('salary-advances', [SalaryAdvanceController::class, 'mine']);
            Route::post('salary-advances', [SalaryAdvanceController::class, 'request'])->middleware('throttle:20,1');
            Route::post('salary-advances/{id}/cancel', [SalaryAdvanceController::class, 'cancelMine'])->whereNumber('id');
            Route::get('payslips', [HrController::class, 'myPayslips']);
            Route::get('payslips/{id}/pdf', [HrController::class, 'myPayslipPdf'])->whereNumber('id');
            // Field expense claims.
            Route::get('expenses', [ExpenseClaimController::class, 'mine']);
            Route::post('expenses', [ExpenseClaimController::class, 'store']);
            Route::patch('expenses/{id}', [ExpenseClaimController::class, 'updateMine'])->whereNumber('id');
            Route::post('expenses/{id}/receipt', [ExpenseClaimController::class, 'receipt'])->whereNumber('id')->middleware('throttle:uploads');
            Route::delete('expenses/{id}', [ExpenseClaimController::class, 'destroy'])->whereNumber('id');
        });
        // …and management.
        Route::prefix('hr')->group(function () {
            Route::middleware('can:hr.view')->group(function () {
                Route::get('attendance/daily', [HrController::class, 'daily']);
                Route::get('attendance/register', [HrController::class, 'register']);
                Route::get('trips', [HrController::class, 'trips']);
                Route::get('trips/{userId}', [HrController::class, 'tripDay'])->whereNumber('userId');
            });
            Route::post('attendance/adjust', [HrController::class, 'adjust'])->middleware('can:hr.manage');
            Route::middleware('can:hr.manage')->group(function () {
                Route::get('punch-corrections', [AttendanceRequestController::class, 'corrections']);
                Route::patch('punch-corrections/{id}', [AttendanceRequestController::class, 'decideCorrection'])->whereNumber('id');
            });
            Route::middleware('can:payroll.manage')->group(function () {
                Route::get('overtime', [AttendanceRequestController::class, 'overtime']);
                Route::post('overtime/decide', [AttendanceRequestController::class, 'decideOvertime']);
                Route::get('attendance-waiting', [AttendanceRequestController::class, 'waiting']);
            });
            Route::middleware('can:leave.approve')->group(function () {
                Route::get('leave-requests', [HrController::class, 'leaveRequests']);
                Route::patch('leave-requests/{id}', [HrController::class, 'decideLeave'])->whereNumber('id');
                Route::get('leave-balances', [HrController::class, 'leaveBalances']);
            });
            Route::middleware('can:payroll.manage')->group(function () {
                Route::get('employees', [EmployeeController::class, 'index']);
                Route::get('employees/export', [EmployeeController::class, 'export'])->middleware('throttle:exports');
                Route::prefix('employees/{userId}')->whereNumber('userId')->group(function () {
                    Route::get('/', [EmployeeController::class, 'show']);
                    Route::put('/', [EmployeeController::class, 'update']);
                    Route::put('salary', [EmployeeController::class, 'salary']);
                    Route::delete('salary/{revisionId}', [EmployeeController::class, 'dropSalary'])->whereNumber('revisionId');
                    Route::post('stage', [EmployeeController::class, 'stage']);
                    Route::post('checklist', [EmployeeController::class, 'tick']);
                    Route::post('documents', [EmployeeController::class, 'addDocument'])->middleware('throttle:uploads');
                    Route::get('documents/{documentId}', [EmployeeController::class, 'document'])->whereNumber('documentId');
                    Route::delete('documents/{documentId}', [EmployeeController::class, 'removeDocument'])->whereNumber('documentId');
                });
                Route::get('salary-components', [EmployeeController::class, 'components']);
                Route::post('salary-components', [EmployeeController::class, 'saveComponent']);
                Route::patch('salary-components/{id}', [EmployeeController::class, 'saveComponent'])->whereNumber('id');
                Route::delete('salary-components/{id}', [EmployeeController::class, 'removeComponent'])->whereNumber('id');
                Route::get('salary-advances', [SalaryAdvanceController::class, 'index']);
                Route::post('salary-advances', [SalaryAdvanceController::class, 'store']);
                Route::patch('salary-advances/{id}', [SalaryAdvanceController::class, 'decide'])->whereNumber('id');
                Route::put('salary-advances/{id}/plan', [SalaryAdvanceController::class, 'replan'])->whereNumber('id');
                Route::post('salary-advances/{id}/pay', [SalaryAdvanceController::class, 'pay'])->whereNumber('id');
                Route::delete('salary-advances/{id}/pay', [SalaryAdvanceController::class, 'undoPayment'])->whereNumber('id');
                Route::post('salary-advances/{id}/repay', [SalaryAdvanceController::class, 'repay'])->whereNumber('id');
                Route::post('payroll/{id}/recalculate', [HrController::class, 'recalculatePayroll'])->whereNumber('id');
                Route::post('payroll/{id}/leave-out', [HrController::class, 'leaveOut'])->whereNumber('id');
                Route::post('payroll/{id}/reopen', [HrController::class, 'reopenPayroll'])->whereNumber('id');
                Route::delete('payroll/{id}/pay', [HrController::class, 'undoPayroll'])->whereNumber('id');
                Route::get('payroll', [HrController::class, 'payrollRuns']);
                Route::post('payroll', [HrController::class, 'generatePayroll']);
                Route::get('payroll/{id}', [HrController::class, 'payrollRun'])->whereNumber('id');
                Route::delete('payroll/{id}', [HrController::class, 'deletePayroll'])->whereNumber('id');
                Route::patch('payroll/{id}/payslips/{slipId}', [HrController::class, 'adjustPayslip'])->whereNumber(['id', 'slipId']);
                Route::post('payroll/{id}/finalize', [HrController::class, 'finalizePayroll'])->whereNumber('id');
                Route::post('payroll/{id}/pay', [HrController::class, 'payPayroll'])->whereNumber('id');
                Route::get('payslips/{id}/pdf', [HrController::class, 'payslipPdf'])->whereNumber('id');
            });
        });

        // Assets: company tools / vehicles / devices issued to technicians.
        Route::get('my/assets', [AssetController::class, 'mine']);
        Route::middleware('can:assets.view')->group(function () {
            Route::get('assets', [AssetController::class, 'index']);
            Route::get('assets/{id}', [AssetController::class, 'show'])->whereNumber('id');
        });
        Route::middleware('can:assets.manage')->group(function () {
            Route::post('assets', [AssetController::class, 'store']);
            Route::patch('assets/{id}', [AssetController::class, 'update'])->whereNumber('id');
            Route::post('assets/{id}/issue', [AssetController::class, 'issue'])->whereNumber('id');
            Route::post('assets/{id}/return', [AssetController::class, 'return'])->whereNumber('id');
            Route::patch('assets/{id}/status', [AssetController::class, 'setStatus'])->whereNumber('id');
        });

        // Inventory (§5.7)
        Route::middleware('can:inventory.view')->group(function () {
            Route::get('inventory/items', [InventoryController::class, 'items']);
            Route::get('inventory/categories', [InventoryController::class, 'categories']);
            Route::get('inventory/items/{item}/availability', [InventoryController::class, 'availability'])->where('item', '[A-Za-z0-9._\-\/]+');
            Route::get('inventory/stock', [InventoryController::class, 'stock']);
            Route::get('inventory/items/{id}', [InventoryController::class, 'showItem'])->whereNumber('id');
        });
        Route::middleware('can:inventory.manage')->group(function () {
            Route::post('inventory/items', [InventoryController::class, 'storeItem']);
            Route::patch('inventory/items/{id}', [InventoryController::class, 'updateItem'])->whereNumber('id');
            Route::delete('inventory/items/{id}', [InventoryController::class, 'destroyItem'])->whereNumber('id');
            Route::get('inventory/items/template', [InventoryController::class, 'itemsTemplate'])->middleware('throttle:10,1');
            Route::post('inventory/items/import', [InventoryController::class, 'importItems'])->middleware('throttle:20,1');
            Route::post('inventory/stock-in', [InventoryController::class, 'stockIn']);
            Route::post('inventory/transfer', [InventoryController::class, 'transfer']);
            Route::post('inventory/adjust', [InventoryController::class, 'adjust']);
            Route::get('inventory/technician-stock', [InventoryController::class, 'technicianStock']);
            Route::get('inventory/technician-moves', [InventoryController::class, 'technicianMoves']);
            Route::post('inventory/technician-stock/allocate', [InventoryController::class, 'allocate']);
            Route::post('inventory/technician-stock/return', [InventoryController::class, 'returnAllocation']);
            Route::get('inventory/transactions', [InventoryController::class, 'transactions']);
            Route::get('suppliers', [InventoryController::class, 'suppliers']);
            Route::post('suppliers', [InventoryController::class, 'storeSupplier']);
            Route::get('suppliers/{id}', [InventoryController::class, 'showSupplier'])->whereNumber('id');
            Route::patch('suppliers/{id}',[InventoryController::class, 'updateSupplier'])->whereNumber('id');
        });

        // Invoices & payments (§5.10)
        Route::post('invoices/{id}/bill-type', [InvoiceController::class, 'changeBillType'])->whereNumber('id')->middleware('can:invoices.change_bill_type');
        Route::get('invoices/{id}/bill-type', [InvoiceController::class, 'billTypeOptions'])->whereNumber('id')->middleware('can:invoices.change_bill_type');
        // Editing bills: only while an admin has switched it on (with their password) under Settings → Preferences.
        Route::put('invoices/{id}', [WalkInBillController::class, 'update'])->whereNumber('id')->middleware(['can:invoices.edit', 'throttle:30,1']);
        Route::patch('invoices/{id}/date', [WalkInBillController::class, 'updateDate'])->whereNumber('id')->middleware(['can:invoices.edit', 'throttle:30,1']);
        Route::patch('payments/{id}', [InvoiceController::class, 'correctPayment'])->whereNumber('id')->middleware(['can:payments.edit', 'throttle:30,1']);
        Route::get('invoice-edit', [InvoiceController::class, 'editing'])->middleware('can:settings.manage');
        Route::put('invoice-edit', [InvoiceController::class, 'setEditing'])->middleware(['can:settings.manage', 'throttle:login']);
        Route::middleware('can:invoices.view')->group(function () {
            Route::get('invoices', [InvoiceController::class, 'index']);
            Route::get('invoices/{id}', [InvoiceController::class, 'show'])->whereNumber('id');
            Route::get('invoices/{id}/pdf', [InvoiceController::class, 'pdf'])->whereNumber('id');
            Route::get('invoices/{id}/share', [InvoiceController::class, 'share'])->whereNumber('id');
            Route::get('jobs/{id}/invoices/pdf', [InvoiceController::class, 'jobPdf'])->whereNumber('id');
            Route::get('jobs/{id}/invoices/share', [InvoiceController::class, 'jobShare'])->whereNumber('id');
        });
        Route::middleware('can:payments.record')->group(function () {
            Route::post('invoices/{id}/pay', [InvoiceController::class, 'recordPayment'])->whereNumber('id');
            Route::post('invoices/{id}/remind', [InvoiceController::class, 'sendReminder'])->whereNumber('id');
            Route::get('payments', [InvoiceController::class, 'payments']);
        });

        // Accounts – daily cash close (§5.15)
        Route::prefix('accounts')->group(function () {
            Route::middleware('can:cash.view')->group(function () {
                Route::get('cash-summary', [CashCloseController::class, 'summary']);
                Route::get('cash-close', [CashCloseController::class, 'index']);
                Route::get('cash-close/{id}', [CashCloseController::class, 'show'])->whereNumber('id');
                Route::get('ledger', [CashCloseController::class, 'ledger']);
                Route::get('wallet', [WalletController::class, 'show']);
            });
            Route::post('cash-close', [CashCloseController::class, 'submit'])->middleware('can:cash.submit');
            Route::middleware('can:cash.verify')->group(function () {
                Route::get('overview', [CashCloseController::class, 'overview']);
                Route::patch('cash-close/{id}/verify', [CashCloseController::class, 'verify'])->whereNumber('id');
                Route::post('cash-close/{id}/deposit', [CashCloseController::class, 'deposit'])->whereNumber('id');
                Route::post('cash-close/{id}/revert', [CashCloseController::class, 'revert'])->whereNumber('id')->middleware('throttle:30,1');
            });
            // Advances to technicians for job expenses.
            Route::middleware('can:expenses.manage')->group(function () {
                Route::post('advances', [CashAdvanceController::class, 'store']);
                Route::delete('advances/{id}', [CashAdvanceController::class, 'destroy'])->whereNumber('id');
                // The office wallet: money only for expenses, apart from the cash close.
                Route::post('wallet', [WalletController::class, 'store']);
                Route::delete('wallet/{id}', [WalletController::class, 'destroy'])->whereNumber('id');
            });
        });

        // Reports (§5.13)
        Route::middleware('can:reports.view')->group(function () {
            Route::get('reports', [ReportController::class, 'index']);
            Route::get('reports/exports', [ReportController::class, 'exports']);
            Route::get('reports/exports/{id}/download', [ReportController::class, 'download'])->whereNumber('id');
            Route::get('reports/{report}', [ReportController::class, 'show'])->where('report', '[a-z-]+');
            Route::get('reports/{report}/export', [ReportController::class, 'export'])->where('report', '[a-z-]+')->middleware('throttle:exports');
        });

        // Notifications (§5.12)
        Route::get('notifications', [NotificationController::class, 'mine']);
        Route::post('notifications/read', [NotificationController::class, 'markRead']);
        Route::post('notifications/clear', [NotificationController::class, 'clear']);
        Route::get('notifications/logs', [NotificationController::class, 'logs'])->middleware('can:notifications.logs');

        // Settings & audit
        Route::middleware('can:settings.manage')->prefix('settings')->group(function () {
            Route::get('/', [SettingsController::class, 'show']);
            Route::put('company', [SettingsController::class, 'updateCompany']);
            Route::put('preferences', [SettingsController::class, 'updateSettings']);
            Route::put('gateway', [SettingsController::class, 'updateGateway']);
            Route::put('email', [SettingsController::class, 'updateEmail']);
            Route::get('invoice-preview', [SettingsController::class, 'invoicePreview']);
            Route::get('estimate-preview', [SettingsController::class, 'estimatePreview']);
            Route::post('email/test', [SettingsController::class, 'testEmail'])->middleware('throttle:5,1');
            Route::post('logo', [SettingsController::class, 'uploadLogo']);
            Route::post('branding/{kind}', [SettingsController::class, 'uploadBrandImage'])->whereIn('kind', ['signature', 'stamp']);
            Route::delete('branding/{kind}', [SettingsController::class, 'deleteBrandImage'])->whereIn('kind', ['signature', 'stamp']);
            Route::get('templates', [SettingsController::class, 'templates']);
            Route::put('templates', [SettingsController::class, 'saveTemplate']);
        });
        // Permanent delete of test entries: switched on with the admin's password, off again by itself after a day.
        Route::middleware('can:records.hard_delete')->prefix('hard-delete')->group(function () {
            Route::get('/', [HardDeleteController::class, 'status']);
            Route::put('/', [HardDeleteController::class, 'toggle'])->middleware('throttle:login');
            Route::get('{type}/{id}', [HardDeleteController::class, 'preview'])->whereIn('type', ['job', 'customer', 'invoice', 'payment', 'expense', 'income'])->whereNumber('id');
            Route::delete('{type}/{id}', [HardDeleteController::class, 'destroy'])->whereIn('type', ['job', 'customer', 'invoice', 'payment', 'expense', 'income'])->whereNumber('id')->middleware('throttle:30,1');
        });
        Route::get('settings/logo', [SettingsController::class, 'logo'])->middleware('can:dashboard.view');
        Route::get('settings/branding/{kind}', [SettingsController::class, 'brandImage'])->whereIn('kind', ['signature', 'stamp'])->middleware('can:dashboard.view');
        Route::get('audit-logs', [SettingsController::class, 'auditLogs'])->middleware('can:audit.view');

        // Customer portal (§5.11)
        Route::prefix('customer')->middleware('can:portal')->group(function () {
            Route::get('overview', [PortalController::class, 'overview']);
            Route::get('jobs', [PortalController::class, 'jobs']);
            Route::get('jobs/{id}', [PortalController::class, 'job'])->whereNumber('id');
            Route::post('complaints', [PortalController::class, 'raiseComplaint'])->middleware('throttle:10,1');
            Route::get('complaint-types', [PortalController::class, 'complaintTypes']);
            Route::get('invoices', [PortalController::class, 'invoices']);
            Route::get('invoices/{id}/pdf', [PortalController::class, 'invoicePdf'])->whereNumber('id');
            Route::get('jobs/{id}/invoices/pdf', [PortalController::class, 'jobInvoicesPdf'])->whereNumber('id');
            Route::post('invoices/{id}/pay', [PortalController::class, 'payInvoice'])->whereNumber('id');
            Route::post('invoices/{id}/confirm', [PortalController::class, 'confirmPayment'])->whereNumber('id');
            Route::post('jobs/{id}/review', [PortalController::class, 'review'])->whereNumber('id');
        });
    });
});
