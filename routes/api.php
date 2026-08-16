<?php

use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\Billing\BillingSetupController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\InvoiceWorkflowController;
use App\Http\Controllers\PartnerController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\TaxController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('setup')->group(function () {
    Route::get('companies', [BillingSetupController::class, 'listCompanies']);
    Route::post('companies', [BillingSetupController::class, 'storeCompany']);

    Route::get('partners', [BillingSetupController::class, 'listPartners']);
    Route::post('partners', [BillingSetupController::class, 'storePartner']);

    Route::get('taxes', [BillingSetupController::class, 'listTaxes']);
    Route::post('taxes', [BillingSetupController::class, 'storeTax']);

    Route::get('products', [BillingSetupController::class, 'listProducts']);
    Route::post('products', [BillingSetupController::class, 'storeProduct']);

    Route::get('sequences', [BillingSetupController::class, 'listSequences']);
    Route::post('sequences', [BillingSetupController::class, 'storeSequence']);

    Route::get('certificates', [BillingSetupController::class, 'listCertificates']);
    Route::post('certificates', [BillingSetupController::class, 'storeCertificate']);
});

Route::prefix('auth')->group(function () {
    Route::post('register', [AuthController::class, 'register']);
    Route::post('login', [AuthController::class, 'login']);
    Route::post('refresh', [AuthController::class, 'refresh']);
    Route::post('logout', [AuthController::class, 'logout'])->middleware('jwt');
    Route::get('me', [AuthController::class, 'me'])->middleware('jwt');
});

Route::middleware('jwt')->group(function () {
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

    Route::prefix('companies')->group(function () {
        Route::get('/', [CompanyController::class, 'index']);
        Route::post('/', [CompanyController::class, 'create']);
        Route::get('/{id}', [CompanyController::class, 'show']);
        Route::put('/{id}', [CompanyController::class, 'edit']);
        Route::delete('/{id}', [CompanyController::class, 'softDelete']);
    });

    Route::prefix('products')->group(function () {
        Route::get('/', [ProductController::class, 'index'])->middleware('permission:products.read');
        Route::post('/', [ProductController::class, 'create'])->middleware('permission:products.create');
        Route::get('/{id}/inventory', [ProductController::class, 'inventory'])->middleware('permission:inventory.read');
        Route::post('/{id}/inventory/movements', [ProductController::class, 'storeInventoryMovement'])->middleware('permission:inventory.adjust|inventory.move');
        Route::get('/{id}', [ProductController::class, 'show'])->middleware('permission:products.read');
        Route::put('/{id}', [ProductController::class, 'edit'])->middleware('permission:products.update');
        Route::delete('/{id}', [ProductController::class, 'softDelete'])->middleware('permission:products.delete');
    });

    Route::prefix('taxes')->group(function () {
        Route::get('/', [TaxController::class, 'index']);
        Route::post('/', [TaxController::class, 'create']);
        Route::get('/{id}', [TaxController::class, 'show']);
        Route::put('/{id}', [TaxController::class, 'edit']);
        Route::delete('/{id}', [TaxController::class, 'softDelete']);
    });

    Route::prefix('logs')->group(function () {
        Route::get('/', [AuditLogController::class, 'index'])->middleware('admin');
    });

    Route::prefix('invoices')->group(function () {
        Route::get('/', [InvoiceWorkflowController::class, 'index'])->middleware('permission:documents.read');
        Route::post('/', [InvoiceWorkflowController::class, 'store'])->middleware('permission:documents.create');
        Route::get('{document}', [InvoiceWorkflowController::class, 'show'])->middleware('permission:documents.read');
        Route::get('{document}/xml', [InvoiceWorkflowController::class, 'xml'])->middleware('permission:documents.read');
        Route::post('{document}/issue', [InvoiceWorkflowController::class, 'issue'])->middleware('permission:documents.issue');
    });
});

Route::middleware(['jwt', 'admin'])->group(function () {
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
        Route::post('/', [PermissionController::class, 'create']);
        Route::get('/{id}', [PermissionController::class, 'show']);
        Route::put('/{id}', [PermissionController::class, 'edit']);
        Route::delete('/{id}', [PermissionController::class, 'softDelete']);
    });

    Route::prefix('users')->group(function () {
        Route::get('/', [UserController::class, 'index']);
        Route::post('/', [UserController::class, 'create']);
        Route::get('/{id}', [UserController::class, 'show']);
        Route::put('/{id}', [UserController::class, 'edit']);
        Route::delete('/{id}', [UserController::class, 'softDelete']);
        Route::put('/{id}/roles', [UserController::class, 'syncRoles']);
    });
});
