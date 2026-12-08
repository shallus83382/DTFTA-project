<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\CrmController;
use App\Http\Controllers\Api\Auth\LoginController;
use App\Http\Controllers\Api\Auth\PasswordResetController;
use App\Http\Controllers\Api\Auth\UserManagementController;
use App\Http\Controllers\PrintAreaController;
use App\Http\Controllers\StaticAssetController;
use App\Http\Controllers\ProductCategoryController;

Route::get('/', [CrmController::class, 'landing']);

Route::get('/login', [CrmController::class, 'landing'])->name('login');
Route::get('/forgot-password', [CrmController::class, 'forgotPassword'])->name('forgot-password');
Route::get('/reset-password', [CrmController::class, 'resetPassword'])->name('reset-password');

Route::post('/auth/login', [LoginController::class, 'login'])->name('auth.login');
Route::post('/forgot-password', [PasswordResetController::class, 'forgotPassword'])->name('forgot-password.submit');
Route::post('/reset-password', [PasswordResetController::class, 'resetPassword'])->name('reset-password.submit');

Route::middleware('auth')->group(function () {
    Route::post('/auth/logout', [LoginController::class, 'logout'])->name('logout');
    Route::get('/auth/me', [LoginController::class, 'me'])->name('auth.me');
    Route::post('/auth/change-password', [PasswordResetController::class, 'changePassword'])->name('auth.change-password');
    Route::get('/crm/notifications/recent', [CrmController::class, 'getRealtimeNotifications'])->name('crm.notifications.recent');
    Route::get('/crm/notifications/data', [CrmController::class, 'getNotifications'])->name('crm.notifications.data');
    Route::post('/crm/notifications/mark-read', [CrmController::class, 'markNotificationsRead'])->name('crm.notifications.mark-read');

    Route::get('/asset-categories/{category}/assets', [StaticAssetController::class, 'assetsByCategory']);

    Route::get('/crm/dashboard', [CrmController::class, 'dashboard'])->name('crm.dashboard');
    Route::get('/crm/orders', [CrmController::class, 'orders'])->name('crm.orders');
    Route::get('/crm/orders/{jobId}', [CrmController::class, 'jobDetail'])->name('crm.job-detail');
    Route::delete('/crm/orders/{jobId}', [CrmController::class, 'destroyJob'])->name('crm.orders.destroy');
    Route::get('/crm/transactions', [CrmController::class, 'transactions'])->name('crm.transactions');
    Route::get('/crm/shipping', [CrmController::class, 'shipping'])->name('crm.shipping');
    Route::get('/crm/shipping/detail/{shipmentId}', [CrmController::class, 'shippingDetail'])->name('crm.shipping-detail');
    Route::get('/crm/stores', [CrmController::class, 'stores'])->name('crm.stores');
    Route::get('/crm/products', [CrmController::class, 'products'])->name('crm.products');
    Route::get('/crm/product-categories', [ProductCategoryController::class, 'index'])->name('crm.product-categories.index');
    Route::post('/crm/product-categories', [ProductCategoryController::class, 'store'])->name('crm.product-categories.store');
    Route::put('/crm/product-categories/{productCategory}', [ProductCategoryController::class, 'update'])->name('crm.product-categories.update');
    Route::delete('/crm/product-categories/{productCategory}', [ProductCategoryController::class, 'destroy'])->name('crm.product-categories.destroy');
    Route::get('/crm/products/add', [CrmController::class, 'createProduct'])->name('crm.products.create');
    Route::get('/crm/products/{productId}', [CrmController::class, 'viewProduct'])->name('crm.products.view');
    Route::get('/crm/products/{productId}/edit', [CrmController::class, 'editProduct'])->name('crm.products.edit');
    Route::post('/crm/products', [CrmController::class, 'storeProduct'])->name('crm.products.store');
    Route::post('/crm/products/{productId}', [CrmController::class, 'updateProduct'])->name('crm.products.update');
    Route::delete('/crm/products/{productId}', [CrmController::class, 'destroyProduct'])->name('crm.products.destroy');
    Route::get('/crm/reports', [CrmController::class, 'reports'])->name('crm.reports');
    Route::get('/crm/reports/export-csv', [CrmController::class, 'exportReportsCsv'])->name('crm.reports.export-csv');
    Route::get('/crm/settings', [CrmController::class, 'settings'])->name('crm.settings');
    Route::get('/crm/notifications', [CrmController::class, 'notifications'])->name('crm.notifications');
    Route::middleware('admin')->group(function () {
        Route::get('/crm/users', [CrmController::class, 'users'])->name('crm.users');
        Route::get('/crm/admin/users', [UserManagementController::class, 'index'])->name('crm.admin.users.index');
        Route::post('/crm/admin/users', [UserManagementController::class, 'store'])->name('crm.admin.users.store');
        Route::get('/crm/admin/users/{user}', [UserManagementController::class, 'show'])->name('crm.admin.users.show');
        Route::put('/crm/admin/users/{user}', [UserManagementController::class, 'update'])->name('crm.admin.users.update');
        Route::delete('/crm/admin/users/{user}', [UserManagementController::class, 'destroy'])->name('crm.admin.users.destroy');
        Route::get('/crm/admin/activity-logs', [UserManagementController::class, 'activityLogs'])->name('crm.admin.activity-logs');
    });
    Route::get('/crm/order/detail/{orderId}', [CrmController::class, 'orderdetails'])->name('crm.order-detail');
    Route::get('/crm/store/detail/{storeId}', [CrmController::class, 'storedetails'])->name('crm.store-detail');
    Route::post('/crm/store/{storeId}/status', [CrmController::class, 'updateStoreStatus'])->name('crm.store.update-status');
    Route::post('/crm/store/{storeId}/partner-profile', [CrmController::class, 'upsertPartnerProfile'])->name('crm.store.upsert-profile');

    Route::get('/crm/print-areas/list', [PrintAreaController::class, 'index'])->name('crm.print-areas.index');

        Route::get('/crm/print-areas/designer', [PrintAreaController::class, 'designer'])->name('crm.print-areas.designer');
        Route::post('/crm/print-areas/{id}/region', [PrintAreaController::class, 'updateRegion'])->whereNumber('id')->name('crm.print-areas.region.update');

        Route::get('/crm/print-areas/create', [PrintAreaController::class, 'create'])->name('crm.print-areas.create');
        Route::post('/crm/print-areas/store', [PrintAreaController::class, 'store'])->name('crm.print-areas.store');

        Route::get('/crm/print-areas/view/{id}', [PrintAreaController::class, 'show'])->name('crm.print-areas.show');

        Route::get('/crm/print-areas/edit/{id}', [PrintAreaController::class, 'edit'])->name('crm.print-areas.edit');
        Route::post('/crm/print-areas/update/{id}', [PrintAreaController::class, 'update'])->name('crm.print-areas.update');

        Route::delete('/crm/print-areas/delete/{id}', [PrintAreaController::class, 'destroy'])->name('crm.print-areas.delete');
});
