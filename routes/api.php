<?php

use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\Billing\BillingSetupController;
use App\Http\Controllers\BusinessNotificationController;
use App\Http\Controllers\BusinessPolicyController;
use App\Http\Controllers\CashRegisterController;
use App\Http\Controllers\CashSessionController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\CompanyInvitationController;
use App\Http\Controllers\CreditNoteController;
use App\Http\Controllers\CustomerPortalController;
use App\Http\Controllers\ExpenseAttachmentController;
use App\Http\Controllers\ExpenseCatalogController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\ExpenseRecurrenceController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\InventoryCountController;
use App\Http\Controllers\InvoiceWorkflowController;
use App\Http\Controllers\MailTestController;
use App\Http\Controllers\MobileOverviewController;
use App\Http\Controllers\OutgoingPaymentController;
use App\Http\Controllers\PartnerController;
use App\Http\Controllers\PayableController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PaymentMethodController;
use App\Http\Controllers\PaymentTermController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductImageController;
use App\Http\Controllers\PromotionController;
use App\Http\Controllers\PurchaseAttachmentController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\ReceivableController;
use App\Http\Controllers\ReportingController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\TaxController;
use App\Http\Controllers\UnitOfMeasureController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WarehouseController;
use App\Http\Controllers\WebPushSubscriptionController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::get('desktop/setup-status', [AuthController::class, 'desktopSetupStatus'])->middleware('throttle:30,1');
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:3,1');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1');
    Route::post('refresh', [AuthController::class, 'refresh'])->middleware('throttle:refresh');
    Route::get('invitations/{token}', [AuthController::class, 'invitation'])->middleware('throttle:20,1');
    Route::post('invitations/accept', [AuthController::class, 'acceptInvitation'])->middleware('throttle:5,1');
    Route::post('logout', [AuthController::class, 'logout'])->middleware(['jwt', 'tenant']);
    Route::get('me', [AuthController::class, 'me'])->middleware(['jwt', 'tenant']);
    Route::put('profile', [AuthController::class, 'updateProfile'])->middleware(['jwt', 'tenant']);
    Route::put('password', [AuthController::class, 'updatePassword'])->middleware(['jwt', 'tenant']);
});

Route::prefix('portal')->middleware('web.portal')->group(function () {
    Route::post('register', [CustomerPortalController::class, 'register'])->middleware('throttle:5,1');
    Route::post('login', [CustomerPortalController::class, 'login'])->middleware('throttle:login');
    Route::post('refresh', [CustomerPortalController::class, 'refresh'])->middleware('throttle:refresh');
    Route::post('email/verify', [CustomerPortalController::class, 'verifyEmail'])->middleware('throttle:10,1');
    Route::post('email/resend', [CustomerPortalController::class, 'resendVerification'])->middleware('throttle:5,1');
    Route::post('consumer-final/verify', [CustomerPortalController::class, 'verifyFinalConsumer'])->middleware('throttle:20,1');
    Route::post('consumer-final/ride', [CustomerPortalController::class, 'finalConsumerRide'])->middleware('throttle:20,1');
    Route::post('consumer-final/xml', [CustomerPortalController::class, 'finalConsumerXml'])->middleware('throttle:20,1');

    Route::middleware('customer.portal')->group(function () {
        Route::post('logout', [CustomerPortalController::class, 'logout']);
        Route::get('me', [CustomerPortalController::class, 'me']);
        Route::get('dashboard', [CustomerPortalController::class, 'dashboard']);
        Route::get('documents', [CustomerPortalController::class, 'documentHistory']);
        Route::get('documents/{document}', [CustomerPortalController::class, 'document']);
        Route::get('documents/{document}/ride', [CustomerPortalController::class, 'ride']);
        Route::get('documents/{document}/xml', [CustomerPortalController::class, 'xml']);
        Route::get('payments', [CustomerPortalController::class, 'payments']);
        Route::get('profile', [CustomerPortalController::class, 'profile']);
        Route::put('profile', [CustomerPortalController::class, 'updateProfile']);
        Route::get('catalog/categories', [CustomerPortalController::class, 'categories']);
        Route::get('catalog/products', [CustomerPortalController::class, 'products']);
        Route::get('catalog/products/{product}', [CustomerPortalController::class, 'product']);
        Route::post('quote/preview', [CustomerPortalController::class, 'quotePreview'])->middleware('throttle:30,1');
    });
});

Route::get('invoice-rides/{document}', [InvoiceWorkflowController::class, 'ride'])
    ->middleware(['signed:relative', 'throttle:30,1'])
    ->name('invoices.ride.view');

Route::middleware(['jwt', 'tenant'])->group(function () {
    Route::post('mail/test', MailTestController::class)
        ->middleware(['permission:settings.update', 'throttle:5,1']);
    Route::get('mobile/overview', MobileOverviewController::class)
        ->middleware('permission:dashboard.view|cash.sessions.read|inventory.read');
    Route::get('business-policy', [BusinessPolicyController::class, 'show'])->middleware('permission:settings.read');
    Route::put('business-policy', [BusinessPolicyController::class, 'update'])->middleware('admin');
    Route::get('business-notifications', [BusinessNotificationController::class, 'index']);
    Route::get('promotions/today', [PromotionController::class, 'today'])->middleware('permission:pos.use|products.read');
    Route::get('promotions', [PromotionController::class, 'index'])->middleware('permission:promotions.read');
    Route::put('promotions/enabled', [PromotionController::class, 'setEnabled'])->middleware('permission:promotions.manage');
    Route::post('promotions', [PromotionController::class, 'store'])->middleware('permission:promotions.manage');
    Route::put('promotions/{promotion}', [PromotionController::class, 'update'])->middleware('permission:promotions.manage');
    Route::patch('promotions/{promotion}/active', [PromotionController::class, 'toggle'])->middleware('permission:promotions.manage');
    Route::delete('promotions/{promotion}', [PromotionController::class, 'destroy'])->middleware('permission:promotions.manage');
    Route::post('festivities', [PromotionController::class, 'storeFestivity'])->middleware('permission:promotions.manage');
    Route::put('festivities/{festivity}', [PromotionController::class, 'updateFestivity'])->middleware('permission:promotions.manage');
    Route::post('business-notifications/{id}/read', [BusinessNotificationController::class, 'read']);
    Route::get('web-push/key', [WebPushSubscriptionController::class, 'key']);
    Route::post('web-push/subscription/status', [WebPushSubscriptionController::class, 'status']);
    Route::post('web-push/subscription', [WebPushSubscriptionController::class, 'store']);
    Route::delete('web-push/subscription', [WebPushSubscriptionController::class, 'destroy']);
    Route::get('units-of-measure', [UnitOfMeasureController::class, 'index'])
        ->middleware('permission:settings.read|products.read|products.create|products.update|purchases.read|purchases.create|inventory.read|pos.use');
    Route::get('dashboard', [ReportingController::class, 'dashboard'])->middleware('permission:dashboard.view');
    Route::get('reports/analytics', [ReportingController::class, 'analytics'])->middleware('permission:reports.view');
    Route::get('reports/analytics/export/{format}', [ReportingController::class, 'export'])
        ->whereIn('format', ['pdf', 'xlsx'])
        ->middleware('permission:reports.export');

    Route::prefix('setup')->group(function () {
        Route::get('companies', [BillingSetupController::class, 'listCompanies'])->middleware('permission:settings.read|documents.create|pos.use');

        Route::get('partners', [BillingSetupController::class, 'listPartners'])->middleware('permission:partners.read');
        Route::post('partners', [BillingSetupController::class, 'storePartner'])->middleware('permission:partners.create');

        Route::get('taxes', [BillingSetupController::class, 'listTaxes'])->middleware('permission:settings.read|documents.create|pos.use|products.read|products.create|products.update|purchases.read|purchases.create|expenses.read|expenses.create');
        Route::post('taxes', [BillingSetupController::class, 'storeTax'])->middleware('admin');

        Route::get('products', [BillingSetupController::class, 'listProducts'])->middleware('permission:products.read');
        Route::post('products', [BillingSetupController::class, 'storeProduct'])->middleware('permission:products.create');

        Route::get('sequences', [BillingSetupController::class, 'listSequences'])->middleware('admin');
        Route::post('sequences', [BillingSetupController::class, 'storeSequence'])->middleware(['admin', 'throttle:5,1']);

        Route::get('certificates', [BillingSetupController::class, 'listCertificates'])->middleware('admin');
        Route::post('certificates', [BillingSetupController::class, 'storeCertificate'])->middleware('admin');

        Route::get('payment-methods', [PaymentMethodController::class, 'index'])->middleware('permission:settings.read|documents.create|pos.use|purchases.read|purchases.create');
        Route::post('payment-methods', [PaymentMethodController::class, 'store'])->middleware('permission:settings.update');
        Route::put('payment-methods/{paymentMethod}', [PaymentMethodController::class, 'update'])->middleware('permission:settings.update');

        Route::get('payment-terms', [PaymentTermController::class, 'index'])->middleware('permission:settings.read|documents.create|pos.use|purchases.read|purchases.create');
        Route::post('payment-terms', [PaymentTermController::class, 'store'])->middleware('permission:settings.update');
        Route::put('payment-terms/{paymentTerm}', [PaymentTermController::class, 'update'])->middleware('permission:settings.update');
    });

    Route::prefix('partners')->group(function () {
        Route::get('/', [PartnerController::class, 'index'])->middleware('permission:partners.read');
        Route::post('/', [PartnerController::class, 'create'])->middleware('permission:partners.create');
        Route::get('/{id}', [PartnerController::class, 'show'])->middleware('permission:partners.read');
        Route::put('/{id}', [PartnerController::class, 'edit'])->middleware('permission:partners.update');
        Route::delete('/{id}', [PartnerController::class, 'softDelete'])->middleware('permission:partners.delete');
    });

    Route::prefix('categories')->group(function () {
        Route::get('/', [CategoryController::class, 'index'])->middleware('permission:categories.read');
        Route::post('/', [CategoryController::class, 'create'])->middleware('permission:categories.create');
        Route::get('/{id}', [CategoryController::class, 'show'])->middleware('permission:categories.read');
        Route::put('/{id}', [CategoryController::class, 'edit'])->middleware('permission:categories.update');
        Route::delete('/{id}', [CategoryController::class, 'softDelete'])->middleware('permission:categories.delete');
    });

    Route::prefix('companies')->middleware('admin')->group(function () {
        Route::get('/', [CompanyController::class, 'index']);
        Route::get('/{id}', [CompanyController::class, 'show']);
        Route::put('/{id}', [CompanyController::class, 'edit']);
    });

    Route::prefix('products')->group(function () {
        Route::get('/', [ProductController::class, 'index'])->middleware('permission:products.read');
        Route::post('/', [ProductController::class, 'create'])->middleware('permission:products.create');
        Route::get('/search', [ProductController::class, 'search'])->middleware('permission:products.read|pos.sell|inventory.read');
        Route::get('/by-barcode/{barcode}', [ProductController::class, 'byBarcode'])->middleware('permission:products.read|pos.sell|inventory.read');
        Route::get('/{id}/inventory', [ProductController::class, 'inventory'])->middleware('permission:inventory.read');
        Route::get('/{id}/inventory/lots/{lotId}/trace', [ProductController::class, 'lotTrace'])->middleware('permission:inventory.read');
        Route::post('/{id}/inventory/movements', [ProductController::class, 'storeInventoryMovement'])->middleware('permission:inventory.adjust|inventory.move');
        Route::post('/{id}/inventory/transfers', [ProductController::class, 'transferInventory'])->middleware('permission:inventory.move|inventory.adjust');
        Route::post('/{id}/production-orders', [ProductController::class, 'createProductionOrder'])->middleware('permission:inventory.adjust');
        Route::get('/{id}/production-orders', [ProductController::class, 'productionOrders'])->middleware('permission:inventory.read');
        Route::post('/{id}/production-orders/movements', [ProductController::class, 'multipleStoreInventoryMovementByProductionOrder'])->middleware('permission:inventory.adjust');
        Route::post('/{id}/production-orders/complete', [ProductController::class, 'completeProductionOrder'])->middleware('permission:inventory.adjust');
        Route::get('/{id}', [ProductController::class, 'show'])->middleware('permission:products.read');
        Route::post('/{product}/images', [ProductImageController::class, 'store'])->middleware('permission:products.update');
        Route::delete('/{product}/images/{image}', [ProductImageController::class, 'destroy'])->middleware('permission:products.update');
        Route::put('/{id}', [ProductController::class, 'edit'])->middleware('permission:products.update');
        Route::delete('/{id}', [ProductController::class, 'softDelete'])->middleware('permission:products.delete');
    });

    Route::prefix('taxes')->group(function () {
        Route::get('/', [TaxController::class, 'index'])->middleware('permission:settings.read|documents.create|pos.use|products.read|products.create|products.update|purchases.read|purchases.create|expenses.read|expenses.create');
        Route::post('/', [TaxController::class, 'create'])->middleware('permission:settings.update');
        Route::get('/{id}', [TaxController::class, 'show'])->middleware('permission:settings.read|documents.create|pos.use|products.read|products.create|products.update|purchases.read|purchases.create|expenses.read|expenses.create');
        Route::put('/{id}', [TaxController::class, 'edit'])->middleware('permission:settings.update');
        Route::delete('/{id}', [TaxController::class, 'softDelete'])->middleware('permission:settings.update');
    });

    Route::prefix('logs')->group(function () {
        Route::get('/', [AuditLogController::class, 'index'])->middleware('admin');
    });

    Route::prefix('credit-notes')->group(function () {
        Route::get('/', [CreditNoteController::class, 'index'])->middleware('permission:documents.read');
        Route::get('options', [CreditNoteController::class, 'options'])->middleware('permission:documents.read|documents.create');
        Route::get('source/{document}', [CreditNoteController::class, 'source'])->middleware('permission:documents.create');
        Route::post('preview', [CreditNoteController::class, 'preview'])->middleware('permission:documents.create');
        Route::post('/', [CreditNoteController::class, 'store'])->middleware(['permission:documents.create', 'idempotency'])->name('credit-notes.store');
        Route::get('{document}', [CreditNoteController::class, 'show'])->middleware('permission:documents.read');
        Route::post('{document}/issue', [CreditNoteController::class, 'issue'])->middleware(['permission:documents.issue', 'idempotency'])->name('credit-notes.issue');
        Route::post('{document}/discard', [CreditNoteController::class, 'discard'])->middleware(['permission:documents.cancel', 'idempotency'])->name('credit-notes.discard');
        Route::get('{document}/receivables', [CreditNoteController::class, 'receivables'])->middleware('permission:payments.create');
        Route::post('{document}/apply', [CreditNoteController::class, 'apply'])->middleware(['permission:payments.create', 'idempotency'])->name('credit-notes.apply');
        Route::post('{document}/refund', [CreditNoteController::class, 'refund'])->middleware(['permission:payments.create', 'idempotency'])->name('credit-notes.refund');
        Route::get('{document}/xml', [CreditNoteController::class, 'xml'])->middleware('permission:documents.read');
        Route::get('{document}/ride-url', [InvoiceWorkflowController::class, 'rideUrl'])->middleware('permission:documents.read');
        Route::get('{document}/ride', [InvoiceWorkflowController::class, 'ride'])->middleware('permission:documents.read');
        Route::post('{document}/send-email', [InvoiceWorkflowController::class, 'sendEmail'])->middleware('permission:documents.send');
    });

    Route::prefix('invoices')->group(function () {
        Route::get('/', [InvoiceWorkflowController::class, 'index'])->middleware('permission:documents.read');
        Route::post('preview', [InvoiceWorkflowController::class, 'preview'])->middleware('permission:documents.create');
        Route::post('/', [InvoiceWorkflowController::class, 'store'])
            ->middleware(['permission:documents.create', 'idempotency'])
            ->name('invoices.store');
        Route::get('{document}', [InvoiceWorkflowController::class, 'show'])->middleware('permission:documents.read');
        Route::get('{document}/sri-status', [InvoiceWorkflowController::class, 'sriStatus'])->middleware('permission:documents.read');
        Route::put('{document}', [InvoiceWorkflowController::class, 'update'])->middleware('permission:documents.update');
        Route::get('{document}/xml', [InvoiceWorkflowController::class, 'xml'])->middleware('permission:documents.read');
        Route::get('{document}/ride-url', [InvoiceWorkflowController::class, 'rideUrl'])->middleware('permission:documents.read');
        Route::get('{document}/ride', [InvoiceWorkflowController::class, 'ride'])->middleware('permission:documents.read');
        Route::post('{document}/send-email', [InvoiceWorkflowController::class, 'sendEmail'])->middleware('permission:documents.send');
        Route::post('{document}/issue', [InvoiceWorkflowController::class, 'issue'])
            ->middleware(['permission:documents.issue', 'idempotency'])
            ->name('invoices.issue');
        Route::post('{document}/sri-retry', [InvoiceWorkflowController::class, 'retrySri'])
            ->middleware(['permission:documents.issue', 'idempotency'])
            ->name('invoices.sri.retry');
        Route::post('{document}/cancel', [InvoiceWorkflowController::class, 'cancel'])->middleware('permission:documents.cancel');
    });

    Route::prefix('receivables')->group(function () {
        Route::get('/', [ReceivableController::class, 'index'])->middleware('permission:receivables.read');
        Route::get('aging', [ReceivableController::class, 'aging'])->middleware('permission:receivables.read');
    });

    Route::prefix('payments')->group(function () {
        Route::get('/', [PaymentController::class, 'index'])->middleware('permission:payments.read');
        Route::post('/', [PaymentController::class, 'store'])
            ->middleware(['permission:payments.create', 'idempotency'])
            ->name('payments.store');
        Route::get('{payment}', [PaymentController::class, 'show'])->middleware('permission:payments.read');
        Route::post('{payment}/allocations', [PaymentController::class, 'allocate'])
            ->middleware(['permission:payments.create', 'idempotency'])
            ->name('payments.allocate');
        Route::post('{payment}/reverse', [PaymentController::class, 'reverse'])
            ->middleware(['permission:payments.reverse', 'idempotency'])
            ->name('payments.reverse');
    });

    Route::prefix('warehouses')->group(function () {
        Route::get('/', [WarehouseController::class, 'index'])->middleware('permission:inventory.read|purchases.read|settings.read');
        Route::post('/', [WarehouseController::class, 'store'])->middleware('permission:settings.update');
        Route::put('{warehouse}', [WarehouseController::class, 'update'])->middleware('permission:settings.update');
    });

    Route::get('inventory', [InventoryController::class, 'index'])->middleware('permission:inventory.read');
    Route::post('inventory/counts', [InventoryCountController::class, 'store'])
        ->middleware(['permission:inventory.read', 'permission:inventory.adjust', 'idempotency'])->name('inventory.counts.store');

    Route::prefix('cash-registers')->group(function () {
        Route::get('/', [CashRegisterController::class, 'index'])->middleware('permission:cash.registers.read|cash.open');
        Route::post('/', [CashRegisterController::class, 'store'])->middleware('permission:cash.registers.manage');
        Route::put('{cashRegister}', [CashRegisterController::class, 'update'])->middleware('permission:cash.registers.manage');
        Route::delete('{cashRegister}', [CashRegisterController::class, 'destroy'])->middleware('permission:cash.registers.manage');
    });

    Route::prefix('cash-sessions')->group(function () {
        Route::get('/', [CashSessionController::class, 'index'])->middleware('permission:cash.sessions.read');
        Route::get('current', [CashSessionController::class, 'current'])->middleware('permission:pos.use|cash.open');
        Route::get('dashboard', [CashSessionController::class, 'dashboard'])->middleware('permission:cash.sessions.read');
        Route::post('open', [CashSessionController::class, 'open'])->middleware(['permission:cash.open', 'idempotency'])->name('cash-sessions.open');
        Route::post('{cashSession}/movements', [CashSessionController::class, 'movement'])
            ->middleware(['permission:cash.cash_in|cash.cash_out|cash.withdraw', 'idempotency'])->name('cash-sessions.movements');
        Route::post('{cashSession}/close', [CashSessionController::class, 'close'])->middleware(['permission:cash.close', 'idempotency'])->name('cash-sessions.close');
        Route::post('{cashSession}/approve-close', [CashSessionController::class, 'approveClose'])->middleware(['permission:cash.approve_difference', 'idempotency'])->name('cash-sessions.approve-close');
        Route::get('{cashSession}/report', [CashSessionController::class, 'report'])->middleware('permission:cash.sessions.read|cash.close');
    });

    Route::prefix('pos')->middleware('permission:pos.use')->group(function () {
        Route::get('setup', [PosController::class, 'setup']);
        Route::post('preview', [PosController::class, 'preview'])->middleware('permission:pos.sell');
        Route::get('customers/{partner}/credits', [PosController::class, 'customerCredits'])->middleware('permission:pos.sell');
        Route::get('sales', [PosController::class, 'sales'])->middleware('permission:pos.refund');
        Route::post('sales', [PosController::class, 'sell'])->middleware(['permission:pos.sell', 'idempotency'])->name('pos.sales.store');
        Route::post('sales/{document}/prints', [PosController::class, 'recordPrint'])->middleware('permission:pos.sell|pos.reprint');
        Route::post('sales/{document}/refunds', [PosController::class, 'refund'])->middleware(['permission:pos.refund', 'idempotency'])->name('pos.sales.refund');
        Route::get('suspended-sales', [PosController::class, 'suspended'])->middleware('permission:pos.resume_sale');
        Route::post('suspended-sales', [PosController::class, 'suspend'])->middleware(['permission:pos.suspend_sale', 'idempotency'])->name('pos.sales.suspend');
        Route::post('suspended-sales/{suspendedSale}/resume', [PosController::class, 'resume'])->middleware('permission:pos.resume_sale');
    });

    Route::prefix('purchases')->group(function () {
        Route::get('/', [PurchaseController::class, 'index'])->middleware('permission:purchases.read');
        Route::post('/', [PurchaseController::class, 'store'])->middleware(['permission:purchases.create', 'idempotency'])->name('purchases.store');
        Route::get('{purchase}', [PurchaseController::class, 'show'])->middleware('permission:purchases.read');
        Route::put('{purchase}', [PurchaseController::class, 'update'])->middleware('permission:purchases.update');
        Route::post('{purchase}/receive', [PurchaseController::class, 'receive'])->middleware(['permission:purchases.receive', 'idempotency'])->name('purchases.receive');
        Route::post('{purchase}/cancel', [PurchaseController::class, 'cancel'])->middleware('permission:purchases.cancel');
        Route::post('{purchase}/returns', [PurchaseController::class, 'returnPurchase'])->middleware(['permission:purchases.return', 'idempotency'])->name('purchases.return');
        Route::post('{purchase}/attachments', [PurchaseAttachmentController::class, 'store'])->middleware('permission:purchases.attach');
        Route::get('{purchase}/attachments/{attachment}', [PurchaseAttachmentController::class, 'download'])
            ->middleware('permission:purchases.read')->name('purchases.attachments.download');
        Route::delete('{purchase}/attachments/{attachment}', [PurchaseAttachmentController::class, 'destroy'])->middleware('permission:purchases.attach');
    });

    Route::prefix('payables')->group(function () {
        Route::get('/', [PayableController::class, 'index'])->middleware('permission:payables.read');
        Route::get('aging', [PayableController::class, 'aging'])->middleware('permission:payables.read');
    });

    Route::prefix('outgoing-payments')->group(function () {
        Route::get('/', [OutgoingPaymentController::class, 'index'])->middleware('permission:payables.read');
        Route::post('/', [OutgoingPaymentController::class, 'store'])->middleware(['permission:payables.pay', 'idempotency'])->name('outgoing-payments.store');
        Route::post('{payment}/allocations', [OutgoingPaymentController::class, 'allocate'])->middleware(['permission:payables.pay', 'idempotency'])->name('outgoing-payments.allocate');
        Route::post('{payment}/reverse', [OutgoingPaymentController::class, 'reverse'])->middleware(['permission:payables.reverse', 'idempotency'])->name('outgoing-payments.reverse');
    });

    Route::prefix('expense-categories')->group(function () {
        Route::get('/', [ExpenseCatalogController::class, 'categories'])->middleware('permission:expenses.read');
        Route::post('/', [ExpenseCatalogController::class, 'storeCategory'])->middleware('permission:expenses.create');
        Route::put('{category}', [ExpenseCatalogController::class, 'updateCategory'])->middleware('permission:expenses.update');
    });

    Route::prefix('cost-centers')->group(function () {
        Route::get('/', [ExpenseCatalogController::class, 'costCenters'])->middleware('permission:expenses.read');
        Route::post('/', [ExpenseCatalogController::class, 'storeCostCenter'])->middleware('permission:expenses.create');
        Route::put('{costCenter}', [ExpenseCatalogController::class, 'updateCostCenter'])->middleware('permission:expenses.update');
    });

    Route::prefix('expense-recurrences')->group(function () {
        Route::get('/', [ExpenseRecurrenceController::class, 'index'])->middleware('permission:expenses.read');
        Route::post('{recurrence}/cancel', [ExpenseRecurrenceController::class, 'cancel'])->middleware('permission:expenses.update');
    });

    Route::prefix('expenses')->group(function () {
        Route::get('/', [ExpenseController::class, 'index'])->middleware('permission:expenses.read');
        Route::get('summary', [ExpenseController::class, 'summary'])->middleware('permission:expenses.read');
        Route::post('/', [ExpenseController::class, 'store'])
            ->middleware(['permission:expenses.create', 'idempotency'])
            ->name('expenses.store');
        Route::get('{expense}', [ExpenseController::class, 'show'])->middleware('permission:expenses.read');
        Route::put('{expense}', [ExpenseController::class, 'update'])->middleware('permission:expenses.update');
        Route::post('{expense}/payments', [ExpenseController::class, 'pay'])
            ->middleware(['permission:expenses.pay', 'idempotency'])
            ->name('expenses.pay');
        Route::post('{expense}/payments/{payment}/reverse', [ExpenseController::class, 'reversePayment'])->middleware('permission:expenses.pay');
        Route::post('{expense}/cancel', [ExpenseController::class, 'cancel'])->middleware('permission:expenses.cancel');
        Route::post('{expense}/attachments', [ExpenseAttachmentController::class, 'store'])->middleware('permission:expenses.attach');
        Route::get('{expense}/attachments/{attachment}', [ExpenseAttachmentController::class, 'download'])
            ->middleware('permission:expenses.read')
            ->name('expenses.attachments.download');
        Route::delete('{expense}/attachments/{attachment}', [ExpenseAttachmentController::class, 'destroy'])->middleware('permission:expenses.attach');
    });
});

Route::middleware(['jwt', 'tenant', 'admin'])->group(function () {
    Route::prefix('invitations')->group(function () {
        Route::get('/', [CompanyInvitationController::class, 'index']);
        Route::post('/', [CompanyInvitationController::class, 'store']);
        Route::put('/{invitation}', [CompanyInvitationController::class, 'update']);
        Route::post('/{invitation}/resend', [CompanyInvitationController::class, 'resend']);
        Route::delete('/{invitation}', [CompanyInvitationController::class, 'revoke']);
    });

    Route::prefix('roles')->group(function () {
        Route::get('/', [RoleController::class, 'index']);
        Route::post('/', [RoleController::class, 'create']);
        Route::get('/{id}', [RoleController::class, 'show']);
        Route::put('/{id}', [RoleController::class, 'edit']);
        Route::delete('/{id}', [RoleController::class, 'softDelete']);
        Route::get('/{id}/permissions', [RoleController::class, 'showRolePermissions']);
        Route::put('/{id}/permissions', [RoleController::class, 'syncPermissions']);
    });

    Route::prefix('permissions')->group(function () {
        Route::get('/', [PermissionController::class, 'index']);
        Route::get('/{id}', [PermissionController::class, 'show']);
    });

    Route::prefix('users')->group(function () {
        Route::get('/', [UserController::class, 'index']);
        Route::get('/{id}', [UserController::class, 'show']);
        Route::put('/{id}', [UserController::class, 'edit']);
        Route::delete('/{id}', [UserController::class, 'softDelete']);
        Route::put('/{id}/roles', [UserController::class, 'syncRoles']);
    });
});
