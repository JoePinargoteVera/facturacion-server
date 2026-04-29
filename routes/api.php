<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\Billing\BillingSetupController;
use App\Http\Controllers\InvoiceWorkflowController;
use App\Http\Controllers\RoleController;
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
    Route::post('logout', [AuthController::class, 'logout']);
    Route::post('refresh', [AuthController::class, 'refresh']);
});

Route::prefix('roles')->group(function () {
    Route::get('/', [RoleController::class, 'index']);
    Route::post('/', [RoleController::class, 'create']);
    Route::get('/{id}', [RoleController::class, 'show']);
    Route::put('/{id}', [RoleController::class, 'update']);
    Route::delete('/{id}', [RoleController::class, 'destroy']);
});

Route::prefix('users')->group(function () {
    Route::get('/', [UserController::class, 'index']);
    Route::post('/', [UserController::class, 'store']);
    Route::get('/{id}', [UserController::class, 'show']);
    Route::put('/{id}', [UserController::class, 'update']);
    Route::delete('/{id}', [UserController::class, 'drop']);
});

Route::prefix('invoices')->group(function () {
    Route::post('/', [InvoiceWorkflowController::class, 'store']);
    Route::get('{document}', [InvoiceWorkflowController::class, 'show']);
    Route::get('{document}/xml', [InvoiceWorkflowController::class, 'xml']);
    Route::post('{document}/issue', [InvoiceWorkflowController::class, 'issue']);
});
