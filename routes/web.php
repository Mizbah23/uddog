<?php

use App\Http\Controllers\BranchController;
use App\Http\Controllers\CashMovementController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ContactDirectoryController;
use App\Http\Controllers\EcommerceController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\GoldStoreController;
use App\Http\Controllers\PasswordRecoveryController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\ProductDamageController;
use App\Http\Controllers\ProductImageController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ResourceUsageController;
use App\Http\Controllers\SaleCourierController;
use App\Http\Controllers\SalesTargetController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\StockCheckController;
use App\Http\Controllers\StockTransferController;
use App\Http\Controllers\StoreBackupController;
use App\Http\Controllers\SupplierAdvanceController;
use App\Http\Controllers\SupportImpersonationController;
use App\Http\Controllers\SystemSetupController;
use App\Http\Controllers\SystemUpdateController;
use App\Http\Controllers\UserManagementController;
use App\Http\Controllers\WarrantyController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Middleware\ResolveTenant;
use App\Support\StorefrontDomains;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware(ResolveTenant::class)->group(function () {
    Route::get('/online-store', [EcommerceController::class, 'show'])->name('ecommerce.storefront');
    Route::get('/ecomm', fn (Request $request) => redirect('/online-store'.($request->getQueryString() ? '?'.$request->getQueryString() : ''), 301));
    Route::get('/ecomm/catalog', [EcommerceController::class, 'catalog']);
    Route::post('/ecomm/orders', [EcommerceController::class, 'checkout'])->middleware('throttle:5,1');
    Route::get('/online-store/branding/{image}', [EcommerceController::class, 'branding'])
        ->where('image', '[a-zA-Z0-9]+\.(?:png|jpe?g|webp)')->name('ecommerce.branding');
    Route::get('/online-store/catalog', [EcommerceController::class, 'catalog']);
    Route::get('/online-store/order-status', [EcommerceController::class, 'track'])->middleware('throttle:30,1');
    Route::post('/online-store/order-status', [EcommerceController::class, 'track'])->middleware('throttle:10,1');
    Route::get('/online-store/products/{product}', [EcommerceController::class, 'product'])->whereNumber('product')->name('ecommerce.products.show');
    Route::get('/online-store/products/{product}/images/{image}', [EcommerceController::class, 'image'])->where('image', '[a-zA-Z0-9.-]+');
    Route::post('/online-store/orders', [EcommerceController::class, 'checkout'])->middleware('throttle:5,1');
});

Route::prefix('api')->middleware(ResolveTenant::class)->group(function () {
    Route::get('session', [WorkspaceController::class, 'session']);
    Route::post('setup', [WorkspaceController::class, 'setup'])->middleware('throttle:3,1');
    Route::post('login', [WorkspaceController::class, 'login'])->middleware('throttle:5,1');
    Route::post('password/forgot', [PasswordRecoveryController::class, 'sendLink'])->middleware('throttle:3,1');
    Route::post('password/reset', [PasswordRecoveryController::class, 'reset'])->middleware('throttle:5,1');
    Route::middleware(['auth', 'active'])->group(function () {
        Route::post('logout', [WorkspaceController::class, 'logout']);
        Route::get('profile', [ProfileController::class, 'show']);
        Route::put('profile', [ProfileController::class, 'update']);
        Route::delete('support-session', [SupportImpersonationController::class, 'destroy']);

        Route::middleware('subscribed')->group(function () {
            Route::get('store-backup', StoreBackupController::class)->middleware(['role:admin', 'throttle:3,1']);
            Route::get('ecommerce/orders', [EcommerceController::class, 'orders'])->middleware(['role:admin', 'permission:sales']);
            Route::get('ecommerce/flagged-customers', [EcommerceController::class, 'flaggedCustomers'])->middleware(['role:admin', 'permission:sales']);
            Route::put('ecommerce/orders/{order}/flag', [EcommerceController::class, 'updateOrderFlag'])->whereNumber('order')->middleware(['role:admin', 'permission:sales']);
            Route::middleware(['role:admin', 'permission:sales', 'throttle:30,1'])->group(function () {
                Route::get('sales/{document}/courier', [SaleCourierController::class, 'show'])->whereNumber('document');
                Route::post('sales/{document}/courier', [SaleCourierController::class, 'update'])->whereNumber('document');
                Route::get('sales/{document}/courier/status', [SaleCourierController::class, 'status'])->whereNumber('document');
            });
            Route::get('ecommerce/courier', [EcommerceController::class, 'courierSettings'])->middleware(['role:admin', 'permission:sales']);
            Route::put('ecommerce/courier', [EcommerceController::class, 'updateCourierSettings'])->middleware(['role:admin', 'permission:sales']);
            Route::get('ecommerce/orders/{order}/courier-status', [EcommerceController::class, 'courierStatus'])->middleware(['role:admin', 'permission:sales', 'throttle:30,1']);
            Route::post('ecommerce/orders/{order}/process', [EcommerceController::class, 'process'])->middleware(['role:admin', 'permission:sales']);
            Route::put('products/{product}/ecommerce', [EcommerceController::class, 'visibility'])->middleware('permission:products');
            Route::post('products/{product}/images', [ProductImageController::class, 'store'])->middleware('permission:products');
            Route::get('products/{product}/images/{image}', [ProductImageController::class, 'show'])->middleware('permission:products')->where('image', '[a-zA-Z0-9.-]+');
            Route::get('branches', [BranchController::class, 'index']);
            Route::put('branches/{branch}', [BranchController::class, 'update'])->middleware('permission:branches');
            Route::get('overview', [WorkspaceController::class, 'overview'])->middleware('permission:dashboard');
            Route::post('cash/transfer', [CashMovementController::class, 'transfer']);
            Route::post('cash/withdraw', [CashMovementController::class, 'withdraw'])->middleware('role:admin');
            Route::get('expenses', [ExpenseController::class, 'index'])->middleware('permission:expenses');
            Route::post('expenses', [ExpenseController::class, 'store'])->middleware('permission:expenses');
            Route::put('expenses/{expense}', [ExpenseController::class, 'update'])->middleware('permission:expenses');
            Route::delete('expenses/{expense}', [ExpenseController::class, 'destroy'])->middleware('permission:expenses');
            Route::get('reports', [ReportController::class, 'index']);
            Route::get('reports/customer-ledger/invoices/{document}', [ReportController::class, 'customerLedgerInvoice']);
            Route::get('reports/general-ledger/invoices/{document}', [ReportController::class, 'generalLedgerInvoice']);
            Route::get('reports/supplier-ledger/invoices/{document}', [ReportController::class, 'supplierLedgerInvoice']);
            Route::get('gold/rates', [GoldStoreController::class, 'rates'])->middleware('permission:products,purchases,sales,pos_sale');
            Route::middleware('permission:products,purchases,sales')->group(function () {
                Route::post('gold/rates', [GoldStoreController::class, 'saveRate'])->middleware('role:admin,manager');
                Route::get('gold/summary', [GoldStoreController::class, 'summary']);
            });
            Route::middleware('permission:contacts,purchases,sales')->group(function () {
                Route::get('gold/jobs', [GoldStoreController::class, 'jobs']);
                Route::post('gold/jobs', [GoldStoreController::class, 'saveJob']);
                Route::put('gold/jobs/{job}', [GoldStoreController::class, 'updateJob']);
            });
            Route::get('products', [WorkspaceController::class, 'products'])->middleware('permission:products,purchases,sales,pos_sale,resales,purchase_returns,inventory,stock_adjustments,stock_transfers,product_damages');
            Route::post('products', [WorkspaceController::class, 'saveProduct'])->middleware('permission:products,purchases');
            Route::put('products/{product}', [WorkspaceController::class, 'saveProduct'])->middleware('permission:products');
            Route::delete('products/{product}', [WorkspaceController::class, 'deleteProduct'])->middleware(['role:superadmin,admin', 'permission:products']);
            Route::get('categories', [CategoryController::class, 'index'])->middleware('permission:categories,products,purchases,pos_sale');
            Route::post('categories', [CategoryController::class, 'store'])->middleware('permission:categories');
            Route::put('categories/{category}', [CategoryController::class, 'update'])->middleware('permission:categories');
            Route::delete('categories/{category}', [CategoryController::class, 'destroy'])->middleware('permission:categories');
            Route::get('contacts', [WorkspaceController::class, 'contacts'])->middleware('permission:contacts,purchases,sales,pos_sale,resales,purchase_returns');
            Route::get('customers', [ContactDirectoryController::class, 'customers'])->middleware('permission:contacts');
            Route::post('customers/{contact}/opening-due-payments', [ContactDirectoryController::class, 'collectOpeningDue'])->middleware(['permission:contacts', 'permission:sales,resales']);
            Route::get('suppliers', [ContactDirectoryController::class, 'suppliers'])->middleware('permission:contacts');
            Route::post('contacts', [WorkspaceController::class, 'saveContact'])->middleware('permission:contacts,purchases,sales,pos_sale,resales,purchase_returns');
            Route::put('contacts/{contact}', [WorkspaceController::class, 'saveContact'])->middleware('permission:contacts');
            Route::delete('contacts/{contact}', [WorkspaceController::class, 'deleteContact'])->middleware(['role:superadmin,admin', 'permission:contacts']);
            Route::get('documents', [WorkspaceController::class, 'documents'])->middleware('permission:purchases,sales,sales_returns,resales,purchase_returns');
            Route::post('documents', [WorkspaceController::class, 'saveDocument'])->middleware('permission:purchases,sales,pos_sale,sales_returns,resales,purchase_returns');
            Route::delete('documents/{document}', [WorkspaceController::class, 'deleteDocument'])->middleware('role:admin');
            Route::post('documents/{document}/corrections', [WorkspaceController::class, 'correctSale'])->middleware('role:admin');
            Route::delete('documents/{document}/payments/{payment}', [WorkspaceController::class, 'deleteDocumentPayment'])->middleware('role:admin');
            Route::post('documents/{document}/payments', [WorkspaceController::class, 'recordSalePayment'])->middleware('permission:sales,pos_sale,resales');
            Route::post('purchases/{document}/payments', [WorkspaceController::class, 'recordPurchasePayment'])->middleware('permission:purchases');
            Route::get('supplier-advances', [SupplierAdvanceController::class, 'index'])->middleware('permission:supplier_advances');
            Route::post('supplier-advances', [SupplierAdvanceController::class, 'store'])->middleware('permission:supplier_advances');
            Route::post('supplier-advance-deliveries', [SupplierAdvanceController::class, 'deliver'])->middleware('permission:supplier_advances');
            Route::delete('supplier-advance-deliveries/{delivery}', [SupplierAdvanceController::class, 'reverseDelivery'])->middleware('permission:supplier_advances');
            Route::post('supplier-tt-entries', [SupplierAdvanceController::class, 'storeEntry'])->middleware('permission:supplier_advances');
            Route::delete('supplier-tt-entries/{entry}', [SupplierAdvanceController::class, 'destroyEntry'])->middleware('permission:supplier_advances');
            Route::delete('supplier-advances/{advance}', [SupplierAdvanceController::class, 'destroy'])->middleware('permission:supplier_advances');
            Route::get('movements', [WorkspaceController::class, 'movements'])->middleware('permission:inventory,stock_adjustments');
            Route::post('products/{product}/adjust', [WorkspaceController::class, 'adjust'])->middleware('permission:stock_adjustments');
            Route::middleware('permission:product_damages')->group(function () {
                Route::get('product-damages', [ProductDamageController::class, 'index']);
                Route::get('product-damages/purchases', [ProductDamageController::class, 'purchases']);
                Route::get('product-damages/timeline/{product}', [ProductDamageController::class, 'timeline']);
                Route::post('product-damages', [ProductDamageController::class, 'store']);
            });
            Route::get('stock-checks', [StockCheckController::class, 'index'])->middleware('permission:stock_checks');
            Route::post('stock-checks', [StockCheckController::class, 'store'])->middleware('permission:stock_checks');
            Route::put('stock-checks/{stockCheck}', [StockCheckController::class, 'update'])->middleware('permission:stock_checks');
            Route::post('stock-checks/{stockCheck}/complete', [StockCheckController::class, 'complete'])->middleware('permission:stock_checks');
            Route::get('stock-transfers', [StockTransferController::class, 'index'])->middleware('permission:stock_transfers');
            Route::post('stock-transfers', [StockTransferController::class, 'store'])->middleware('permission:stock_transfers');
            Route::get('warranties', [WarrantyController::class, 'index'])->middleware('permission:warranty_search');
            Route::get('sales-targets', [SalesTargetController::class, 'index'])->middleware('permission:sales_targets');
            Route::post('sales-targets', [SalesTargetController::class, 'store'])->middleware('permission:sales_targets');
            Route::put('sales-targets/{salesTarget}', [SalesTargetController::class, 'update'])->middleware('permission:sales_targets');
            Route::delete('sales-targets/{salesTarget}', [SalesTargetController::class, 'destroy'])->middleware('permission:sales_targets');

            Route::middleware('role:admin')->group(function () {
                Route::get('staff', [StaffController::class, 'index']);
                Route::post('staff', [StaffController::class, 'store']);
                Route::put('staff/{staffMember}', [StaffController::class, 'update']);
                Route::delete('staff/{staffMember}', [StaffController::class, 'destroy']);
                Route::get('payroll', [PayrollController::class, 'index']);
                Route::post('payroll', [PayrollController::class, 'store']);
                Route::get('system-setup', [SystemSetupController::class, 'show']);
                Route::put('system-setup', [SystemSetupController::class, 'update']);
            });

            Route::middleware('role:superadmin,admin')->group(function () {
                Route::get('users', [UserManagementController::class, 'index']);
                Route::post('users', [UserManagementController::class, 'store']);
                Route::put('users/{managedUser}', [UserManagementController::class, 'update']);
            });
            Route::middleware('role:admin')->group(function () {
                Route::post('users/{managedUser}/impersonate', [UserManagementController::class, 'impersonate']);
                Route::delete('users/{managedUser}', [UserManagementController::class, 'destroy']);
            });
        });

        Route::middleware('role:superadmin')->group(function () {
            Route::get('resource-usage', ResourceUsageController::class)->middleware('throttle:12,1');
            Route::get('system-updates', [SystemUpdateController::class, 'show']);
            Route::post('system-updates', [SystemUpdateController::class, 'store'])->middleware('throttle:2,1');
            Route::get('clients', [ClientController::class, 'index']);
            Route::get('clients/{client}', [ClientController::class, 'show']);
            Route::post('clients/{client}/branches', [BranchController::class, 'storeForClient']);
            Route::delete('clients/{client}/branches/{branch}', [BranchController::class, 'destroyForClient']);
            Route::post('clients', [ClientController::class, 'store']);
            Route::post('clients/{client}/provision', [ClientController::class, 'provision'])->middleware('throttle:2,1');
            Route::put('clients/{client}', [ClientController::class, 'update']);
            Route::post('clients/{client}/renew', [ClientController::class, 'renew']);
            Route::put('clients/{client}/access', [ClientController::class, 'updateAccess']);
            Route::put('users/{managedUser}/access', [UserManagementController::class, 'updateAccess']);
            Route::post('clients/{client}/impersonate', [SupportImpersonationController::class, 'store']);
        });
    });
});

Route::view('/password/reset/{token}', 'app')->middleware(ResolveTenant::class)->name('password.reset');
Route::view('/app', 'app')->middleware(ResolveTenant::class)->name('app.home');
Route::permanentRedirect('/fake_orders', '/fake-orders')->middleware(ResolveTenant::class);
Route::view('/{workspacePage}', 'app')
    ->where('workspacePage', 'ecommerce_orders|fake-orders|dashboard|products|categories|branches|customers|suppliers|supplier_advances|purchase|pos|sale|sale_return|resale|purchase_return|inventory|product_damages|stock_checks|stock_transfers|warranties|sales_targets|expenses|gold_rates|gold_jobs|gold_report|reports|admin_dashboard|clients|access_control|users|staff|system_setup|roadmap|resource-usage|profile')
    ->middleware(ResolveTenant::class);

Route::get('/', function (Request $request) {
    $host = strtolower($request->getHost());
    if ($request->attributes->has(StorefrontDomains::REQUEST_COMPANY)) {
        return app(ResolveTenant::class)->handle($request, fn () => app(EcommerceController::class)->show($request));
    }
    if (config('tenancy.enabled') && $host === 'www.'.strtolower((string) config('tenancy.base_domain'))) {
        return redirect()->away(rtrim((string) config('marketing.url'), '/').'/', 301);
    }

    $centralHosts = array_map('strtolower', array_filter([
        config('tenancy.central_host'),
        config('tenancy.base_domain'),
    ]));

    if (! config('tenancy.enabled') || in_array($host, $centralHosts, true)) {
        return view('marketing.home');
    }

    return app(ResolveTenant::class)->handle($request, fn () => response()->view('app'));
})->name('marketing.home');

Route::get('/sitemap.xml', function (Request $request) {
    $host = strtolower($request->getHost());
    if (config('tenancy.enabled') && $host === 'www.'.strtolower((string) config('tenancy.base_domain'))) {
        return redirect()->away(rtrim((string) config('marketing.url'), '/').'/sitemap.xml', 301);
    }

    $centralHosts = array_map('strtolower', array_filter([
        config('tenancy.central_host'),
        config('tenancy.base_domain'),
    ]));

    if ($request->attributes->has(StorefrontDomains::REQUEST_COMPANY)
        || (! in_array($host, $centralHosts, true)
            && (config('tenancy.enabled') || str_ends_with($host, '.'.strtolower((string) config('tenancy.base_domain')))))) {
        return app(ResolveTenant::class)->handle($request, fn () => app(EcommerceController::class)->sitemap($request));
    }

    return response()->view('marketing.sitemap', [
        'homepageUrl' => rtrim((string) config('marketing.url'), '/').'/',
    ])->header('Content-Type', 'application/xml; charset=UTF-8');
});
