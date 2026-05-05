<?php

use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\Billing\BillingSetupController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\InvoiceWorkflowController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\TaxController;
use App\Http\Controllers\UserController;
use App\Models\User;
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
    Route::post('logout', [AuthController::class, 'logout'])->middleware('jwt');
    Route::post('refresh', [AuthController::class, 'refresh']);
});

Route::prefix('roles')->group(function () {
    Route::get('/', [RoleController::class, 'index']);
    Route::post('/', [RoleController::class, 'create']);
    Route::get('/{id}', [RoleController::class, 'show']);
    Route::put('/{id}', [RoleController::class, 'edit']);
    Route::delete('/{id}', [RoleController::class, 'softDelete']);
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

Route::prefix('categories')->group(function () {
    Route::get('/', [CategoryController::class, 'index']);
    Route::post('/', [CategoryController::class, 'create']);
    Route::get('/{id}', [CategoryController::class, 'show']);
    Route::put('/{id}', [CategoryController::class, 'edit']);
    Route::delete('/{id}', [CategoryController::class, 'softDelete']);
});

Route::prefix('companies')->group(function () {
    Route::get('/', [CompanyController::class, 'index']);
    Route::post('/', [CompanyController::class, 'create']);
    Route::get('/{id}', [CompanyController::class, 'show']);
    Route::put('/{id}', [CompanyController::class, 'edit']);
    Route::delete('/{id}', [CompanyController::class, 'softDelete']);
});

Route::prefix('products')->group(function () {
    Route::get('/', [ProductController::class, 'index']);
    Route::post('/', [ProductController::class, 'create']);
    Route::get('/{id}', [ProductController::class, 'show']);
    Route::put('/{id}', [ProductController::class, 'edit']);
    Route::delete('/{id}', [ProductController::class, 'softDelete']);
});

Route::prefix('logs')->group(function () {
    Route::get('/', [AuditLogController::class, 'index']);
});

Route::prefix('invoices')->group(function () {
    Route::post('/', [InvoiceWorkflowController::class, 'store']);
    Route::get('{document}', [InvoiceWorkflowController::class, 'show']);
    Route::get('{document}/xml', [InvoiceWorkflowController::class, 'xml']);
    Route::post('{document}/issue', [InvoiceWorkflowController::class, 'issue']);
});

Route::prefix('taxes')->group(function(){
    Route::get('/',[TaxController::class, 'index']);
    Route::post('/',[TaxController::class, 'create']);
    Route::get('/',[TaxController::class, 'show']);
    Route::put('/',[TaxController::class, 'edit']);
    Route::delete('/',[TaxController::class, 'softDelete']);
});
