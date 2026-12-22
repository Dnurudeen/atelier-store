<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminVerificationController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\CheckoutController;
use App\Http\Controllers\Api\SellerVerificationController;
use App\Http\Controllers\Api\ShipmentController;
use App\Http\Controllers\Api\SupportController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Api\VendorController;
use App\Http\Controllers\Api\VendorProductController;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureVendor;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware('throttle:api')->group(function () {
    Route::middleware('throttle:auth')->group(function () {
        Route::post('/auth/register', [AuthController::class, 'register']);
        Route::post('/auth/login', [AuthController::class, 'login']);
        Route::post('/auth/google', [AuthController::class, 'google']);
        Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword']);
        Route::post('/auth/reset-password', [AuthController::class, 'resetPassword']);
        Route::post('/auth/verify-email', [AuthController::class, 'verifyEmail']);
    });

    Route::get('/home-feed', [CatalogController::class, 'home']);
    Route::get('/categories', [CatalogController::class, 'categories']);
    Route::get('/brands', [CatalogController::class, 'brands']);
    Route::get('/banners', [CatalogController::class, 'banners']);
    Route::get('/products', [CatalogController::class, 'products']);
    Route::get('/products/{slug}', [CatalogController::class, 'product']);
    Route::get('/stores', [CatalogController::class, 'stores']);
    Route::get('/stores/{slug}', [CatalogController::class, 'store']);
    Route::get('/stores/{slug}/products', [CatalogController::class, 'storeProducts']);
    Route::get('/products/{slug}/related', [CatalogController::class, 'related']);
    Route::get('/search', [CatalogController::class, 'search']);
    Route::post('/cart/quote', [CartController::class, 'quote']);
    Route::get('/site', [SupportController::class, 'site']);
    Route::post('/newsletter', [SupportController::class, 'newsletter'])->middleware('throttle:10,1');
    Route::post('/contact', [SupportController::class, 'contact'])->middleware('throttle:5,1');

    Route::get('/shipments/{token}', [ShipmentController::class, 'show'])->middleware('throttle:30,1');

    Route::post('/webhooks/paystack', [CheckoutController::class, 'webhook'])->withoutMiddleware('throttle:api');

    Route::middleware([AuthenticateApiToken::class])->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/complete-onboarding', [AuthController::class, 'completeOnboarding']);
        Route::post('/auth/logout-all', [AuthController::class, 'logoutAll']);
        Route::get('/auth/sessions', [AuthController::class, 'sessions']);
        Route::put('/auth/password', [AuthController::class, 'changePassword']);
        Route::delete('/auth/account', [AuthController::class, 'deleteAccount']);
        Route::post('/auth/email/resend', [AuthController::class, 'resendVerification'])->middleware('throttle:auth');

        Route::post('/uploads', [UploadController::class, 'store'])->middleware('throttle:30,1');

        Route::post('/shipments/{token}/scan', [ShipmentController::class, 'scan'])->middleware('throttle:20,1');

        Route::post('/checkout', [CheckoutController::class, 'checkout']);
        Route::get('/payments/verify/{reference}', [CheckoutController::class, 'verify']);

        Route::get('/account/overview', [AccountController::class, 'overview']);
        Route::get('/account/orders', [AccountController::class, 'orders']);
        Route::get('/account/orders/{id}', [AccountController::class, 'order'])->whereNumber('id');
        Route::post('/account/orders/{order}/sub-orders/{subOrder}/cancel', [AccountController::class, 'cancelSubOrder'])->whereNumber(['order', 'subOrder']);
        Route::post('/account/orders/{order}/sub-orders/{subOrder}/confirm-received', [AccountController::class, 'confirmReceived'])->whereNumber(['order', 'subOrder']);
        Route::get('/account/returns', [AccountController::class, 'returns']);
        Route::post('/account/returns', [AccountController::class, 'requestReturn']);
        Route::post('/account/returns/{id}/escalate', [AccountController::class, 'escalateReturn'])->whereNumber('id');
        Route::get('/account/inbox', [AccountController::class, 'inbox']);
        Route::post('/account/inbox/read', [AccountController::class, 'markInboxRead']);
        Route::get('/account/reviews/pending', [AccountController::class, 'pendingReviews']);
        Route::get('/account/reviews', [AccountController::class, 'myReviews']);
        Route::get('/account/vouchers', [AccountController::class, 'vouchers']);
        Route::get('/account/addresses', [AccountController::class, 'addresses']);
        Route::post('/account/addresses', [AccountController::class, 'storeAddress']);
        Route::put('/account/addresses/{id}', [AccountController::class, 'updateAddress']);
        Route::delete('/account/addresses/{id}', [AccountController::class, 'deleteAddress']);
        Route::get('/account/wishlist', [AccountController::class, 'wishlist']);
        Route::post('/account/wishlist', [AccountController::class, 'toggleWishlist']);
        Route::post('/account/reviews', [AccountController::class, 'review']);
        Route::get('/account/follows', [AccountController::class, 'follows']);
        Route::post('/account/follows', [AccountController::class, 'toggleFollow']);
        Route::match(['get', 'put'], '/account/profile', [AccountController::class, 'profile']);

        Route::post('/vendor/onboarding', [VendorController::class, 'onboarding']);

        Route::prefix('vendor')->middleware([EnsureVendor::class])->group(function () {
            Route::get('/overview', [VendorController::class, 'overview']);
            Route::get('/products', [VendorProductController::class, 'index']);
            Route::post('/products', [VendorProductController::class, 'store']);
            Route::post('/products/inventory', [VendorProductController::class, 'bulkInventory']);
            Route::get('/products/{id}', [VendorProductController::class, 'show'])->whereNumber('id');
            Route::put('/products/{id}', [VendorProductController::class, 'update'])->whereNumber('id');
            Route::delete('/products/{id}', [VendorProductController::class, 'destroy'])->whereNumber('id');
            Route::post('/products/{id}/duplicate', [VendorProductController::class, 'duplicate'])->whereNumber('id');
            Route::get('/orders', [VendorController::class, 'orders']);
            Route::get('/orders/{id}', [VendorController::class, 'order'])->whereNumber('id');
            Route::get('/reviews', [VendorController::class, 'reviews']);
            Route::put('/reviews/{id}/reply', [VendorController::class, 'replyReview'])->whereNumber('id');
            Route::get('/products/export', [VendorController::class, 'exportProducts']);
            Route::put('/orders/{id}', [VendorController::class, 'updateOrder']);
            Route::post('/orders/{id}/package', [VendorController::class, 'createPackage'])->whereNumber('id');
            Route::get('/orders/{id}/label', [VendorController::class, 'label'])->whereNumber('id');
            Route::post('/orders/{id}/ship', [VendorController::class, 'ship'])->whereNumber('id');
            Route::post('/orders/{id}/delivery-failed', [VendorController::class, 'deliveryFailed'])->whereNumber('id');
            Route::get('/shipment-providers', [VendorController::class, 'shipmentProviders']);
            Route::get('/transactions', [VendorController::class, 'transactions']);
            Route::post('/scan', [VendorController::class, 'scanBarcode'])->middleware('throttle:60,1');
            Route::get('/verification', [SellerVerificationController::class, 'show']);
            Route::post('/verification', [SellerVerificationController::class, 'store']);
            Route::get('/verification/file/{kind}', [SellerVerificationController::class, 'file'])->whereIn('kind', ['id', 'cac']);
            Route::get('/earnings', [VendorController::class, 'earnings']);
            Route::get('/statements', [VendorController::class, 'statements']);
            Route::get('/sponsorships', [VendorController::class, 'sponsorships']);
            Route::post('/sponsorships', [VendorController::class, 'storeSponsorship']);
            Route::put('/sponsorships/{id}', [VendorController::class, 'updateSponsorship']);
            Route::put('/settings', [VendorController::class, 'settings']);
            Route::get('/returns', [VendorController::class, 'returns']);
            Route::put('/returns/{id}', [VendorController::class, 'updateReturn'])->whereNumber('id');
        });

        Route::prefix('admin')->middleware([EnsureAdmin::class])->group(function () {
            Route::get('/overview', [AdminController::class, 'overview']);

            Route::get('/users', [AdminController::class, 'users']);
            Route::get('/users/{id}', [AdminController::class, 'user'])->whereNumber('id');
            Route::put('/users/{id}', [AdminController::class, 'updateUser'])->whereNumber('id');

            Route::get('/vendors', [AdminController::class, 'vendors']);
            Route::get('/vendors/{id}', [AdminController::class, 'vendor'])->whereNumber('id');
            Route::put('/vendors/{id}', [AdminController::class, 'updateVendor'])->whereNumber('id');
            Route::post('/vendors/{id}/verify', [AdminVerificationController::class, 'verify'])->whereNumber('id')->middleware('throttle:20,1');
            Route::post('/vendors/{id}/verification/reveal', [AdminVerificationController::class, 'reveal'])->whereNumber('id');
            Route::get('/vendors/{id}/verification/{kind}', [AdminVerificationController::class, 'file'])->whereNumber('id')->whereIn('kind', ['id', 'cac']);
            Route::post('/scan', [AdminController::class, 'scanBarcode'])->middleware('throttle:60,1');

            Route::get('/products', [AdminController::class, 'products']);
            Route::get('/products/{id}', [AdminController::class, 'product'])->whereNumber('id');
            Route::put('/products/{id}', [AdminController::class, 'updateProduct'])->whereNumber('id');
            Route::delete('/products/{id}', [AdminController::class, 'destroyProduct'])->whereNumber('id');

            Route::get('/orders', [AdminController::class, 'orders']);
            Route::get('/orders/{id}', [AdminController::class, 'order'])->whereNumber('id');
            Route::put('/sub-orders/{id}', [AdminController::class, 'updateSubOrder'])->whereNumber('id');

            Route::get('/shipment-providers', [AdminController::class, 'shipmentProviders']);
            Route::post('/shipment-providers', [AdminController::class, 'storeShipmentProvider']);
            Route::put('/shipment-providers/{id}', [AdminController::class, 'updateShipmentProvider'])->whereNumber('id');
            Route::delete('/shipment-providers/{id}', [AdminController::class, 'destroyShipmentProvider'])->whereNumber('id');

            Route::get('/returns', [AdminController::class, 'returns']);
            Route::put('/returns/{id}', [AdminController::class, 'updateReturn'])->whereNumber('id');

            Route::get('/categories', [AdminController::class, 'categories']);
            Route::post('/categories', [AdminController::class, 'storeCategory']);
            Route::put('/categories/{id}', [AdminController::class, 'updateCategory'])->whereNumber('id');
            Route::delete('/categories/{id}', [AdminController::class, 'destroyCategory'])->whereNumber('id');

            Route::get('/brands', [AdminController::class, 'brands']);
            Route::post('/brands', [AdminController::class, 'storeBrand']);
            Route::put('/brands/{id}', [AdminController::class, 'updateBrand'])->whereNumber('id');
            Route::delete('/brands/{id}', [AdminController::class, 'destroyBrand'])->whereNumber('id');

            Route::get('/coupons', [AdminController::class, 'coupons']);
            Route::post('/coupons', [AdminController::class, 'storeCoupon']);
            Route::put('/coupons/{id}', [AdminController::class, 'updateCoupon'])->whereNumber('id');
            Route::delete('/coupons/{id}', [AdminController::class, 'destroyCoupon'])->whereNumber('id');

            Route::get('/banners', [AdminController::class, 'banners']);
            Route::post('/banners', [AdminController::class, 'storeBanner']);
            Route::put('/banners/{id}', [AdminController::class, 'updateBanner'])->whereNumber('id');
            Route::delete('/banners/{id}', [AdminController::class, 'destroyBanner'])->whereNumber('id');

            Route::get('/reviews', [AdminController::class, 'reviews']);
            Route::put('/reviews/{id}', [AdminController::class, 'updateReview'])->whereNumber('id');

            Route::get('/payouts', [AdminController::class, 'payouts']);
            Route::put('/payouts/{id}', [AdminController::class, 'updatePayout'])->whereNumber('id');
            Route::post('/statements/close', [AdminController::class, 'closeStatements']);

            Route::get('/messages', [AdminController::class, 'messages']);
            Route::put('/messages/{id}', [AdminController::class, 'updateMessage'])->whereNumber('id');
            Route::get('/subscribers', [AdminController::class, 'subscribers']);
            Route::get('/audits', [AdminController::class, 'audits']);

            Route::match(['get', 'put'], '/settings', [AdminController::class, 'settings']);
        });
    });
});
