<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\CampaignController;
use App\Http\Controllers\PaymentController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => view('dashboard'))->name('home');
Route::post('/login', [AdminController::class, 'login'])->middleware('guest');
Route::post('/2fa/verify', [AdminController::class, 'verifyTwoFactor'])->middleware('guest');
Route::post('/logout', [AdminController::class, 'logout'])->middleware('auth');

Route::post('/stripe/webhook', [PaymentController::class, 'webhook'])->name('stripe.webhook');

Route::middleware('auth')->prefix('api')->group(function () {
    Route::get('/me', [AdminController::class, 'me']);
    Route::post('/settings/2fa/setup', [AdminController::class, 'setupTwoFactor']);
    Route::post('/settings/2fa/confirm', [AdminController::class, 'confirmTwoFactor']);
    Route::get('/audit', [AdminController::class, 'auditLogs'])->middleware('role:super_admin');
    Route::get('/dashboard', [AdminController::class, 'dashboard'])->middleware('role:super_admin,finance,support');
    Route::get('/settings/stripe', [AdminController::class, 'stripeSettings'])->middleware('role:super_admin');
    Route::put('/settings/stripe', [AdminController::class, 'updateStripeSettings'])->middleware('role:super_admin');

    Route::middleware('role:super_admin,finance,support')->group(function () {
        Route::get('/organizations/export', [AdminController::class, 'exportOrganizations']);
        Route::get('/organizations', [AdminController::class, 'organizations']);
        Route::get('/organizations/{organization}', [AdminController::class, 'organization']);
        Route::get('/agents', [AdminController::class, 'agents']);
        Route::get('/packages', [AdminController::class, 'packages']);
        Route::get('/campaigns', [CampaignController::class, 'index']);
        Route::get('/campaigns/{campaign}', [CampaignController::class, 'show']);
        Route::get('/campaigns/{campaign}/report', [CampaignController::class, 'report']);
    });

    Route::middleware('role:super_admin')->group(function () {
        Route::post('/organizations', [AdminController::class, 'createOrganization']);
        Route::patch('/organizations/{organization}', [AdminController::class, 'updateOrganization']);
        Route::post('/organizations/bulk', [AdminController::class, 'bulkOrganizations']);
        Route::post('/agents', [AdminController::class, 'createAgent']);
        Route::patch('/agents/{agent}', [AdminController::class, 'updateAgent']);
        Route::post('/packages', [AdminController::class, 'createPackage']);
        Route::patch('/packages/{package}', [AdminController::class, 'updatePackage']);
    });

    Route::middleware('role:super_admin,finance')->group(function () {
        Route::get('/finance', [AdminController::class, 'finance']);
        Route::get('/finance/export', [AdminController::class, 'exportFinance']);
        Route::post('/organizations/{organization}/checkout/{package}', [PaymentController::class, 'checkout']);
    });

    Route::middleware('role:super_admin,support')->group(function () {
        Route::post('/campaigns', [CampaignController::class, 'store']);
        Route::post('/campaigns/{campaign}/pause', [CampaignController::class, 'pause']);
        Route::post('/campaigns/{campaign}/resume', [CampaignController::class, 'resume']);
        Route::post('/campaigns/{campaign}/stop', [CampaignController::class, 'stop']);
    });
});
