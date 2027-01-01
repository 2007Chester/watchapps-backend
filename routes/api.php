<?php

use App\Http\Controllers\AdminAppVersionController;
use App\Http\Controllers\AdminBannerApplicationController;
use App\Http\Controllers\AdminBannerController;
use App\Http\Controllers\AdminBonusProgramController;
use App\Http\Controllers\AdminBroadcastCampaignController;
use App\Http\Controllers\AdminCatalogTransitionController;
use App\Http\Controllers\AdminCategoryController;
use App\Http\Controllers\AdminConstructorAssetController;
use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\AdminDeveloperController;
use App\Http\Controllers\AdminInAppMessageController;
use App\Http\Controllers\AdminInstallSettingController;
use App\Http\Controllers\AdminMaxController;
use App\Http\Controllers\AdminPurchasesController;
use App\Http\Controllers\AdminReviewComplaintController;
use App\Http\Controllers\AdminShowcaseController;
use App\Http\Controllers\AdminTelegramController;
use App\Http\Controllers\AdminUserController;
use App\Http\Controllers\AdminVipSubscriptionsController;
use App\Http\Controllers\AdminVkController;
use App\Http\Controllers\AdminWatchfaceConstructorController;
use App\Http\Controllers\AdminWatchfaceController;
use App\Http\Controllers\AppVersionController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\AwtrixController;
use App\Http\Controllers\BannerController;
use App\Http\Controllers\BroadcastCampaignEventController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\CatalogTransitionController;
use App\Http\Controllers\ConstructorAssetController;
use App\Http\Controllers\ConstructorController;
use App\Http\Controllers\DeveloperBannerApplicationController;
use App\Http\Controllers\DeveloperOfferController;
use App\Http\Controllers\DeveloperOnboardingController;
use App\Http\Controllers\DeveloperPurchasesController;
use App\Http\Controllers\DeveloperReviewsController;
use App\Http\Controllers\DeveloperStatsController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\EmailUnsubscribeController;
use App\Http\Controllers\FavoriteController;
use App\Http\Controllers\InAppMessageController;
use App\Http\Controllers\LinkCodeController;
use App\Http\Controllers\MaxSalesWebhookController;
use App\Http\Controllers\MaxWebhookController;
use App\Http\Controllers\MyWorksController;
use App\Http\Controllers\PaymentCallbackController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\RatingController;
use App\Http\Controllers\ShowcaseController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\Tc001Controller;
use App\Http\Controllers\TelegramBroadcastWebhookController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Controllers\UploadController;
use App\Http\Controllers\UserBonusController;
use App\Http\Controllers\UserNotificationController;
use App\Http\Controllers\VipSubscriptionController;
use App\Http\Controllers\WatchfaceController;
use App\Http\Controllers\WatchfaceLikeController;
use App\Http\Controllers\WatchfaceStatsController;
use App\Http\Controllers\WearRevenueComplicationController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Controllers\CsrfCookieController;

/*
||--------------------------------------------------------------------------
|| Sanctum CSRF Cookie (для SPA аутентификации)
||--------------------------------------------------------------------------
*/

Route::get('/sanctum/csrf-cookie', [CsrfCookieController::class, 'show']);

Route::match(['get', 'post'], '/email/unsubscribe/{user}', EmailUnsubscribeController::class)
    ->middleware('signed')
    ->name('email.unsubscribe');

/*
||--------------------------------------------------------------------------
|| AUTH (Публичные методы)
||--------------------------------------------------------------------------
*/

Route::post('/auth/register', [AuthController::class, 'register']);
Route::post('/auth/confirm-add-role', [AuthController::class, 'confirmAddRole']);
Route::post('/auth/login', [AuthController::class, 'login']);
Route::post('/auth/check-email', [AuthController::class, 'checkEmail']);
Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword']);
Route::post('/auth/reset-password', [AuthController::class, 'resetPassword']);
Route::get('/bonus-program/public-promo-settings', [UserBonusController::class, 'publicPromoSettings']);
Route::post('/device/auth/link', [LinkCodeController::class, 'redeem']);
Route::post('/device/auth/link-code', [LinkCodeController::class, 'generatePublic']);
Route::get('/device/auth/link/check', [LinkCodeController::class, 'check']);
Route::get('/device/auth/link/test', [LinkCodeController::class, 'test']);

/*
|--------------------------------------------------------------------------
| PAYMENTS CALLBACKS (Публичные)
|--------------------------------------------------------------------------
*/
Route::post('/payments/tinkoff/callback', [PaymentCallbackController::class, 'tinkoff']);
Route::middleware('auth:sanctum')->post('/payments/tinkoff/confirm', [PaymentCallbackController::class, 'confirm']);
Route::get('/payments/tinkoff/status', [PaymentCallbackController::class, 'status']);
Route::middleware('auth:sanctum')->post('/payments/tinkoff/refund', [PaymentCallbackController::class, 'refund']);
Route::post('/telegram/webhook', [TelegramWebhookController::class, 'handle']);
Route::post('/telegram/broadcast-webhook', [TelegramBroadcastWebhookController::class, 'handle']);
Route::post('/max/webhook', [MaxWebhookController::class, 'handle']);
Route::post('/max/sales-webhook', [MaxSalesWebhookController::class, 'handle']);

/*
|--------------------------------------------------------------------------
| TC001 (public device link)
|--------------------------------------------------------------------------
*/
Route::get('/tc001/{token}', [Tc001Controller::class, 'show'])->middleware('throttle:30,1');

/*
||--------------------------------------------------------------------------
|| AUTHENTICATED ROUTES (Общие для всех ролей)
||--------------------------------------------------------------------------
*/

Route::middleware('auth:sanctum')->group(function () {

    // User info + logout
    Route::get('/auth/user', [AuthController::class, 'user']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::post('/auth/link-code', [LinkCodeController::class, 'generate']);

    // Update profile
    Route::put('/auth/profile', [AuthController::class, 'updateProfile']);
    Route::put('/auth/watch-preview', [AuthController::class, 'updateWatchPreview']);
    Route::post('/auth/change-password', [AuthController::class, 'changePassword']);

    // Delete account
    Route::delete('/auth/account', [AuthController::class, 'deleteAccount']);

    /*
    |--------------------------------------------------------------------------
    | NOTIFICATION SETTINGS
    |--------------------------------------------------------------------------
    */
    Route::get('/auth/notification-settings', [AuthController::class, 'getNotificationSettings']);
    Route::put('/auth/notification-settings', [AuthController::class, 'updateNotificationSettings']);

    /*
    |--------------------------------------------------------------------------
    | IN-APP NOTIFICATIONS (колокольчик)
    |--------------------------------------------------------------------------
    */
    Route::get('/notifications', [UserNotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [UserNotificationController::class, 'unreadCount']);
    Route::post('/notifications/read-all', [UserNotificationController::class, 'markAllRead']);
    Route::delete('/notifications/read', [UserNotificationController::class, 'clearRead']);
    Route::post('/notifications/{id}/read', [UserNotificationController::class, 'markRead']);
    Route::delete('/notifications/{id}', [UserNotificationController::class, 'destroy']);

    /*
    |--------------------------------------------------------------------------
    | EMAIL VERIFICATION
    |--------------------------------------------------------------------------
    */
    Route::post('/auth/send-verification', [AuthController::class, 'sendVerification']);

    /*
    |--------------------------------------------------------------------------
    | DEVELOPER ONBOARDING (доступно без verified, но только для developer)
    |--------------------------------------------------------------------------
    */
    Route::middleware('role:developer')
        ->prefix('dev/onboarding')
        ->group(function () {
            Route::get('/', [DeveloperOnboardingController::class, 'show']);
            Route::put('/', [DeveloperOnboardingController::class, 'update']);
            Route::post('/complete', [DeveloperOnboardingController::class, 'complete']);
            Route::post('/change-password', [DeveloperOnboardingController::class, 'changePassword']);
            Route::post('/telegram/subscription', [DeveloperOnboardingController::class, 'subscribeTelegram']);
            Route::delete('/telegram/subscription', [DeveloperOnboardingController::class, 'unsubscribeTelegram']);
            Route::post('/telegram/link-token', [DeveloperOnboardingController::class, 'generateTelegramLinkToken']);
            Route::post('/max/subscription', [DeveloperOnboardingController::class, 'subscribeMax']);
            Route::delete('/max/subscription', [DeveloperOnboardingController::class, 'unsubscribeMax']);
            Route::post('/max/link-token', [DeveloperOnboardingController::class, 'generateMaxLinkToken']);
        });

    /*
    |--------------------------------------------------------------------------
    | PAYMENT INFO (доступно без verified, но только для developer)
    |--------------------------------------------------------------------------
    */
    Route::middleware('role:developer')
        ->prefix('dev/payment')
        ->group(function () {
            Route::get('/', [DeveloperOnboardingController::class, 'getPaymentInfo']);
            Route::put('/', [DeveloperOnboardingController::class, 'updatePaymentInfo']);
            Route::post('/send-for-approval', [DeveloperOnboardingController::class, 'sendPaymentForApproval']);
        });
});

/*
||--------------------------------------------------------------------------
|| UPLOAD API (доступно без verified)
||--------------------------------------------------------------------------
*/
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/upload', [UploadController::class, 'store']);
    Route::post('/upload/parse-apk', [UploadController::class, 'parseApk']);
    Route::post('/upload/parse-wff', [UploadController::class, 'parseWff']);
    Route::post('/upload/extract-watchface-assets', [UploadController::class, 'extractWatchfaceAssets']);
    Route::get('/uploads', [UploadController::class, 'index']);

    // Install status from device
    Route::post('/device/install-status', [DeviceController::class, 'installStatus']);
    // Register device
    Route::post('/device/register', [DeviceController::class, 'register']);
    // Register push token
    Route::post('/device/register-push-token', [DeviceController::class, 'registerPushToken']);
});

/*
||--------------------------------------------------------------------------
|| PURCHASE API (доступно без verified)
||--------------------------------------------------------------------------
*/
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user/bonus', [UserBonusController::class, 'show']);
    Route::get('/user/bonus/history', [UserBonusController::class, 'history']);
    Route::get('/products/{id}/bonus-preview', [UserBonusController::class, 'previewProduct']);

    Route::post('/purchase', [PurchaseController::class, 'purchase']);
    // Получить APK файл для установки (после покупки)
    Route::get('/watchfaces/{id}/apk', [PurchaseController::class, 'getApk']);
    // Проверить, купил ли пользователь циферблат
    Route::get('/watchfaces/{id}/purchased', [PurchaseController::class, 'checkPurchase']);
    // Получить все купленные циферблаты пользователя (только платные)
    Route::get('/my/purchases', [PurchaseController::class, 'myPurchases']);
    // Покупки для часового приложения (bearer токен)
    Route::get('/device/purchases', [PurchaseController::class, 'devicePurchases']);
    // Доход для усложнений часов: разработчик и администратор
    Route::get('/device/revenue-complication', [WearRevenueComplicationController::class, 'show']);
    // Запрос на установку с часов
    Route::post('/device/install-request', [DeviceController::class, 'installRequest']);
    // Получить статус установки по install_id (опрос с телефона)
    Route::get('/device/install-status/{installId}', [DeviceController::class, 'getInstallStatus']);
    // Сгенерировать подписанную ссылку на пакет (WFF/APK) для установки
    Route::get('/watchfaces/{id}/package-link', [PurchaseController::class, 'packageLink']);
    // Скачать пакет по подписанной ссылке
    Route::get('/watchfaces/package/download', [PurchaseController::class, 'downloadPackage']);
    // Получить историю установок пользователя (все установленные - платные и бесплатные)
    Route::get('/my/installations', [PurchaseController::class, 'myInstallations']);
    // Авторизованные устройства
    Route::get('/my/devices', [DeviceController::class, 'myDevices']);
    Route::delete('/my/devices/{id}', [DeviceController::class, 'removeMyDevice']);

    /*
    |--------------------------------------------------------------------------
    | FAVORITES API
    |--------------------------------------------------------------------------
    */
    // Получить все избранные циферблаты пользователя
    Route::get('/my/favorites', [FavoriteController::class, 'index']);
    // Добавить циферблат в избранное
    Route::post('/watchfaces/{id}/favorite', [FavoriteController::class, 'store']);
    // Удалить циферблат из избранного
    Route::delete('/watchfaces/{id}/favorite', [FavoriteController::class, 'destroy']);
    // Проверить, добавлен ли циферблат в избранное
    Route::get('/watchfaces/{id}/favorite', [FavoriteController::class, 'check']);

    /*
    |--------------------------------------------------------------------------
    | LIKES API
    |--------------------------------------------------------------------------
    */
    Route::post('/watchfaces/{id}/like', [WatchfaceLikeController::class, 'store']);
    Route::delete('/watchfaces/{id}/like', [WatchfaceLikeController::class, 'destroy']);
    Route::post('/watchfaces/{id}/like/toggle', [WatchfaceLikeController::class, 'toggle']);
    Route::get('/watchfaces/{id}/like', [WatchfaceLikeController::class, 'check']);

    /*
    |--------------------------------------------------------------------------
    | SHOWCASES API (Обзоры) — авторизованные действия
    |--------------------------------------------------------------------------
    */
    Route::get('/my/showcases', [ShowcaseController::class, 'mine']);
    Route::get('/showcases/eligible-watchfaces', [ShowcaseController::class, 'eligibleWatchfaces']);
    Route::post('/showcases', [ShowcaseController::class, 'store']);
    Route::delete('/showcases/{id}', [ShowcaseController::class, 'destroy'])->whereNumber('id');
    Route::post('/showcases/{id}/like', [ShowcaseController::class, 'like'])->whereNumber('id');
    Route::delete('/showcases/{id}/like', [ShowcaseController::class, 'unlike'])->whereNumber('id');
    Route::post('/showcases/{id}/like/toggle', [ShowcaseController::class, 'toggleLike'])->whereNumber('id');
    Route::post('/showcases/{id}/comments', [ShowcaseController::class, 'storeComment'])->whereNumber('id');
    Route::put('/showcases/{id}/comments/{commentId}', [ShowcaseController::class, 'updateComment'])
        ->whereNumber('id')
        ->whereNumber('commentId');
    Route::patch('/showcases/{id}/comments/{commentId}', [ShowcaseController::class, 'updateComment'])
        ->whereNumber('id')
        ->whereNumber('commentId');
    Route::delete('/showcases/{id}/comments/{commentId}', [ShowcaseController::class, 'destroyComment'])->whereNumber('id')->whereNumber('commentId');

    /*
    |--------------------------------------------------------------------------
    | MY WORKS API (Работы разработчика)
    |--------------------------------------------------------------------------
    */
    // Получить все опубликованные циферблаты разработчика
    Route::get('/my/works', [MyWorksController::class, 'index']);

    /*
    |--------------------------------------------------------------------------
    | CONSTRUCTOR API (личные сборки пользователей)
    |--------------------------------------------------------------------------
    */
    Route::get('/constructor/assets', [ConstructorAssetController::class, 'index']);
    Route::get('/constructor/works', [ConstructorController::class, 'index']);
    Route::post('/constructor/works', [ConstructorController::class, 'store']);
    Route::put('/constructor/works/{id}', [ConstructorController::class, 'update'])->whereNumber('id');
    Route::get('/constructor/works/{id}', [ConstructorController::class, 'show'])->whereNumber('id');
    Route::delete('/constructor/works/{id}', [ConstructorController::class, 'destroy'])->whereNumber('id');
    Route::post('/constructor/works/{id}/compile', [ConstructorController::class, 'compile'])->whereNumber('id');

    /*
    |--------------------------------------------------------------------------
    | VIP подписка конструктора (100 ₽/мес, 840 ₽/год −30%, Тинькофф Recurrent)
    |--------------------------------------------------------------------------
    */
    Route::get('/vip/subscription', [VipSubscriptionController::class, 'show']);
    Route::post('/vip/subscribe', [VipSubscriptionController::class, 'subscribe']);
    Route::post('/vip/cancel', [VipSubscriptionController::class, 'cancel']);
    Route::post('/vip/resume', [VipSubscriptionController::class, 'resume']);
});

/*
||--------------------------------------------------------------------------
|| DEV CONSOLE (доступно без verified, но только для developer)
||--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'role:developer,admin'])
    ->prefix('dev')
    ->group(function () {
        Route::get('/offer/status', [DeveloperOfferController::class, 'status']);
        Route::post('/offer/accept', [DeveloperOfferController::class, 'accept']);

        // Категории
        Route::get('/categories', [\App\Http\Controllers\CategoryController::class, 'index']);

        // Общая статистика разработчика
        Route::get('/statistics', [DeveloperStatsController::class, 'index']);

        // TC001: ссылка для часов
        Route::get('/tc001/link', [Tc001Controller::class, 'linkStatus']);
        Route::post('/tc001/link', [Tc001Controller::class, 'createLink']);
        Route::delete('/tc001/link', [Tc001Controller::class, 'revokeLink']);

        // AWTRIX: MQTT настройки и тест
        Route::get('/awtrix', [AwtrixController::class, 'show']);
        Route::put('/awtrix', [AwtrixController::class, 'update']);
        Route::post('/awtrix/generate', [AwtrixController::class, 'generate']);
        Route::post('/awtrix/test', [AwtrixController::class, 'test']);

        // Отзывы на приложения разработчика
        Route::get('/reviews', [DeveloperReviewsController::class, 'index']);
        Route::post('/reviews/{ratingId}/complaint', [DeveloperReviewsController::class, 'storeComplaint']);

        // Статистика по циферблату
        Route::get('/watchfaces/{id}/stats', [WatchfaceStatsController::class, 'stats']);

        // Список всех watchfaces текущего разработчика
        Route::get('/watchfaces', [WatchfaceController::class, 'index']);

        Route::get('/exchange-rates', [WatchfaceController::class, 'exchangeRates']);

        // Создать watchface
        Route::post('/animated-icons', [WatchfaceController::class, 'uploadAnimatedIcon'])->middleware('throttle:15,1');
        Route::post('/animated-icons/from-apk/{upload}', \App\Http\Controllers\WffPreviewController::class)->middleware('throttle:8,1');
        Route::get('/animated-icons/from-apk/{upload}', \App\Http\Controllers\WffPreviewController::class)->middleware('throttle:60,1');
        Route::post('/watchfaces', [WatchfaceController::class, 'store']);

        // Получить один watchface
        Route::get('/watchfaces/{id}', [WatchfaceController::class, 'show']);

        // Файлы
        Route::post('/watchfaces/{id}/files', [WatchfaceController::class, 'attachFiles']);
        Route::post('/watchfaces/{watchfaceId}/files/{fileId}/replace', [WatchfaceController::class, 'replaceFile']);
        Route::delete('/watchfaces/{watchfaceId}/files/{fileId}', [WatchfaceController::class, 'deleteFile']);
        Route::post('/watchfaces/{id}/screenshots/reorder', [WatchfaceController::class, 'reorderScreenshots']);
        Route::post('/watchfaces/{id}/watch-screenshots/reorder', [WatchfaceController::class, 'reorderWatchScreenshots']);
        Route::post('/watchfaces/{id}/aod-screenshots/reorder', [WatchfaceController::class, 'reorderAodScreenshots']);

        // Обновить watchface
        Route::put('/watchfaces/{id}', [WatchfaceController::class, 'update']);

        // Удалить watchface
        Route::delete('/watchfaces/{id}', [WatchfaceController::class, 'destroy']);

        // Publish / Unpublish
        Route::post('/watchfaces/{id}/publish', [WatchfaceController::class, 'publish']);
        Route::post('/watchfaces/{id}/unpublish', [WatchfaceController::class, 'unpublish']);

        // Уведомить о новой версии
        Route::post('/watchfaces/{id}/notify-update', [WatchfaceController::class, 'notifyUpdate']);

        // Продажи / покупки пользователей
        Route::get('/purchases', [DeveloperPurchasesController::class, 'index']);
        Route::post('/purchases/{sale}/refund', [DeveloperPurchasesController::class, 'refund']);

        // Заявки в подборки (баннеры)
        Route::get('/banner-applications/open-banners', [DeveloperBannerApplicationController::class, 'openBanners']);
        Route::get('/banner-applications', [DeveloperBannerApplicationController::class, 'index']);
        Route::post('/banner-applications', [DeveloperBannerApplicationController::class, 'store']);
        Route::delete('/banner-applications/{id}', [DeveloperBannerApplicationController::class, 'destroy']);
    });

/*
|--------------------------------------------------------------------------
| ADMIN PANEL
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'role:admin'])
    ->prefix('admin')
    ->group(function () {
        Route::get('/dashboard', [AdminDashboardController::class, 'dashboard']);
        Route::get('/revenue', \App\Http\Controllers\AdminRevenueController::class);
        Route::get('/install-all', [AdminInstallSettingController::class, 'show']);
        Route::put('/install-all', [AdminInstallSettingController::class, 'update']);
        Route::get('/transitions', [AdminCatalogTransitionController::class, 'index']);
        Route::get('/developers', [AdminDeveloperController::class, 'index']);
        Route::get('/developers/payouts', [AdminDeveloperController::class, 'payouts']);
        Route::get('/developers/{id}', [AdminDeveloperController::class, 'show']);
        Route::post('/developers/{id}/verify', [AdminDeveloperController::class, 'verify']);
        Route::post('/developers/{id}/reject', [AdminDeveloperController::class, 'reject']);
        Route::post('/developers/{id}/reset-request', [AdminDeveloperController::class, 'resetRequestCooldown']);
        Route::post('/developers/{id}/ban', [AdminDeveloperController::class, 'ban']);
        Route::post('/developers/{id}/unban', [AdminDeveloperController::class, 'unban']);
        Route::post('/developers/{id}/revenue/paid-months', [AdminDeveloperController::class, 'markUnpaidRevenuePaid']);
        Route::post('/developers/{id}/revenue/paid', [AdminDeveloperController::class, 'markRevenuePaid']);
        Route::post('/developers/{id}/delete-for-developer', [AdminDeveloperController::class, 'deleteForDeveloper']);
        Route::post('/developers/{id}/payment/approve', [AdminDeveloperController::class, 'approvePayment']);
        Route::post('/developers/{id}/message', [AdminDeveloperController::class, 'sendMessage']);
        Route::delete('/developers/{id}', [AdminDeveloperController::class, 'destroy']);

        Route::get('/users', [AdminUserController::class, 'index']);
        Route::post('/users', [AdminUserController::class, 'store']);
        Route::post('/users/{id}/ban', [AdminUserController::class, 'ban']);
        Route::post('/users/{id}/unban', [AdminUserController::class, 'unban']);
        Route::post('/users/{id}/vip', [AdminUserController::class, 'setVip']);
        Route::post('/me/vip', [AdminUserController::class, 'setMyVip']);
        Route::delete('/users/{id}', [AdminUserController::class, 'destroy']);

        Route::get('/telegram/chats', [AdminTelegramController::class, 'index']);
        Route::post('/telegram/chats/{chat}/toggle', [AdminTelegramController::class, 'toggle']);
        Route::post('/telegram/test', [AdminTelegramController::class, 'sendTest']);

        Route::get('/max/chats', [AdminMaxController::class, 'index']);
        Route::post('/max/chats/{chat}/toggle', [AdminMaxController::class, 'toggle']);
        Route::post('/max/test', [AdminMaxController::class, 'sendTest']);
        Route::post('/max/sync', [AdminMaxController::class, 'sync']);

        Route::get('/vk/status', [AdminVkController::class, 'status']);
        Route::post('/vk/toggle', [AdminVkController::class, 'toggle']);

        Route::get('/app-version', [AdminAppVersionController::class, 'show']);
        Route::put('/app-version', [AdminAppVersionController::class, 'update']);

        Route::get('/review-complaints', [AdminReviewComplaintController::class, 'index']);
        Route::post('/review-complaints/{id}/resolve', [AdminReviewComplaintController::class, 'resolve']);
        Route::delete('/ratings/{ratingId}', [AdminReviewComplaintController::class, 'destroyRating']);

        Route::get('/showcases', [AdminShowcaseController::class, 'index']);
        Route::get('/showcases/settings', [AdminShowcaseController::class, 'settings']);
        Route::put('/showcases/settings', [AdminShowcaseController::class, 'updateSettings']);
        Route::post('/showcases/{id}/approve', [AdminShowcaseController::class, 'approve']);
        Route::post('/showcases/{id}/reject', [AdminShowcaseController::class, 'reject']);
        Route::delete('/showcases/{id}', [AdminShowcaseController::class, 'destroy']);
        Route::get('/showcases/{id}/comments', [ShowcaseController::class, 'comments'])->whereNumber('id');
        Route::delete('/showcases/{id}/comments/{commentId}', [ShowcaseController::class, 'destroyComment'])
            ->whereNumber('id')
            ->whereNumber('commentId');

        Route::get('/watchfaces', [AdminWatchfaceController::class, 'index']);
        Route::get('/watchfaces/reports', [AdminWatchfaceController::class, 'reports']);
        Route::get('/watchfaces/developers', [AdminWatchfaceController::class, 'developers']);
        Route::post('/watchfaces/{id}/approve', [AdminWatchfaceController::class, 'approve']);
        Route::post('/watchfaces/{id}/ban', [AdminWatchfaceController::class, 'ban']);
        Route::post('/watchfaces/{id}/unban', [AdminWatchfaceController::class, 'unban']);
        Route::post('/watchfaces/{id}/grant-admin-purchase', [AdminWatchfaceController::class, 'grantAdminPurchase']);
        Route::delete('/watchfaces/{id}/grant-admin-purchase', [AdminWatchfaceController::class, 'revokeAdminPurchase']);
        Route::get('/watchfaces/publish-limit', [AdminWatchfaceController::class, 'getPublishLimit']);
        Route::put('/watchfaces/publish-limit', [AdminWatchfaceController::class, 'updatePublishLimit']);

        Route::get('/watchface-constructor/list', [AdminWatchfaceConstructorController::class, 'list']);
        Route::get('/watchface-constructor/load/{id}', [AdminWatchfaceConstructorController::class, 'load']);
        Route::post('/watchface-constructor/save', [AdminWatchfaceConstructorController::class, 'save']);
        Route::post('/watchface-constructor/compile', [AdminWatchfaceConstructorController::class, 'compile']);
        Route::get('/developer-offer', [DeveloperOfferController::class, 'adminShow']);
        Route::post('/developer-offer', [DeveloperOfferController::class, 'adminUpload']);
        Route::post('/developer-offer/remind-unaccepted', [DeveloperOfferController::class, 'adminRemindUnacceptedDevelopers']);
        Route::get('/developer-offer/developers', [DeveloperOfferController::class, 'adminApprovedDevelopers']);

        Route::get('/categories', [AdminCategoryController::class, 'index']);
        Route::post('/categories', [AdminCategoryController::class, 'store']);
        Route::put('/categories/{category}', [AdminCategoryController::class, 'update']);
        Route::delete('/categories/{category}', [AdminCategoryController::class, 'destroy']);
        Route::post('/categories/reorder', [AdminCategoryController::class, 'reorder']);

        Route::get('/purchases', [AdminPurchasesController::class, 'index']);
        Route::post('/purchases/grant', [AdminPurchasesController::class, 'grant']);
        Route::post('/purchases/{sale}/revoke-grant', [AdminPurchasesController::class, 'revokeGrant']);
        Route::post('/purchases/{sale}/refund', [AdminPurchasesController::class, 'refund']);
        Route::get('/vip-subscriptions', [AdminVipSubscriptionsController::class, 'index']);
        Route::post('/vip-subscriptions/{vipSubscription}/refund', [AdminVipSubscriptionsController::class, 'refund']);
        Route::get('/bonus-program/settings', [AdminBonusProgramController::class, 'settings']);
        Route::put('/bonus-program/settings', [AdminBonusProgramController::class, 'updateSettings']);
        Route::get('/bonus-program/settings/history', [AdminBonusProgramController::class, 'settingsHistory']);
        Route::post('/categories/{category}/watchfaces', [AdminCategoryController::class, 'attachWatchface']);
        Route::delete('/categories/{category}/watchfaces/{watchface}', [AdminCategoryController::class, 'detachWatchface']);
        Route::post('/categories/{category}/watchfaces/reorder', [AdminCategoryController::class, 'reorderWatchfaces']);
        Route::get('/banners', [AdminBannerController::class, 'index']);
        Route::post('/banners', [AdminBannerController::class, 'store']);
        Route::put('/banners/{banner}', [AdminBannerController::class, 'update']);
        Route::delete('/banners/{banner}', [AdminBannerController::class, 'destroy']);
        Route::post('/banners/reorder', [AdminBannerController::class, 'reorder']);
        Route::post('/banners/{banner}/watchfaces', [AdminBannerController::class, 'attachWatchface']);
        Route::delete('/banners/{banner}/watchfaces/{watchface}', [AdminBannerController::class, 'detachWatchface']);
        Route::post('/banners/{banner}/watchfaces/reorder', [AdminBannerController::class, 'reorderWatchfaces']);

        Route::get('/banner-applications', [AdminBannerApplicationController::class, 'index']);
        Route::post('/banner-applications/{id}/approve', [AdminBannerApplicationController::class, 'approve']);
        Route::post('/banner-applications/{id}/reject', [AdminBannerApplicationController::class, 'reject']);

        Route::get('/in-app-messages', [AdminInAppMessageController::class, 'index']);
        Route::post('/in-app-messages', [AdminInAppMessageController::class, 'store']);
        Route::put('/in-app-messages/{inAppMessage}', [AdminInAppMessageController::class, 'update']);
        Route::delete('/in-app-messages/{inAppMessage}', [AdminInAppMessageController::class, 'destroy']);

        Route::get('/broadcast-campaigns', [AdminBroadcastCampaignController::class, 'index']);
        Route::get('/broadcast-campaigns/{id}', [AdminBroadcastCampaignController::class, 'show']);
        Route::post('/broadcast-campaigns/editor-choice', [AdminBroadcastCampaignController::class, 'sendEditorChoice']);

        Route::get('/constructor-assets', [AdminConstructorAssetController::class, 'index']);
        Route::post('/constructor-assets', [AdminConstructorAssetController::class, 'store']);
        Route::put('/constructor-assets/{constructorAsset}', [AdminConstructorAssetController::class, 'update']);
        Route::delete('/constructor-assets/{constructorAsset}', [AdminConstructorAssetController::class, 'destroy']);
        Route::post('/notifications/push', [\App\Http\Controllers\AdminNotificationController::class, 'broadcastPush']);
        Route::post('/notifications/audience', [\App\Http\Controllers\AdminNotificationController::class, 'broadcastAudience']);
        Route::post('/notifications/weekly-best-watchface', [\App\Http\Controllers\AdminNotificationController::class, 'sendWeeklyBestWatchface']);
        Route::post('/notifications/monthly-best-watchface', [\App\Http\Controllers\AdminNotificationController::class, 'sendMonthlyBestWatchface']);
    });

/*
||--------------------------------------------------------------------------
|| EMAIL CONFIRM (public callback)
||--------------------------------------------------------------------------
*/

Route::get('/auth/verify/{token}', [AuthController::class, 'verifyEmail']);

/*
||--------------------------------------------------------------------------
|| PUBLIC CATALOG API
||--------------------------------------------------------------------------
*/

Route::get('/catalog/categories', [CatalogController::class, 'categories']);
Route::get('/catalog/search', [CatalogController::class, 'search']);
Route::get('/catalog/home', [CatalogController::class, 'home']);
Route::get('/catalog/top', [CatalogController::class, 'top']);
Route::get('/catalog/new', [CatalogController::class, 'new']);
Route::get('/catalog/discounts', [CatalogController::class, 'discounts']);
Route::get('/catalog/category/{slug}', [CatalogController::class, 'byCategory']);
Route::get('/catalog/developers', [CatalogController::class, 'developers']);
Route::get('/catalog/banners', [BannerController::class, 'index']);
Route::get('/catalog/banner/{slug}', [BannerController::class, 'show']);

Route::get('/app/version/check', [AppVersionController::class, 'checkUpdate']);

Route::get('/in-app-messages/active', [InAppMessageController::class, 'active']);
Route::post('/in-app-messages/{id}/event', [InAppMessageController::class, 'event']);
Route::middleware('auth:sanctum')->post('/in-app-messages/{id}/dismiss', [InAppMessageController::class, 'dismiss']);

Route::post('/broadcast-campaigns/{id}/event', [BroadcastCampaignEventController::class, 'store']);

Route::get('/watchface/{slug}', [CatalogController::class, 'show']);
Route::get('/watchfaces/{id}/likes', [WatchfaceLikeController::class, 'count']);
Route::get('/developer/{id}/watchfaces', [CatalogController::class, 'byDeveloper']);

/*
||--------------------------------------------------------------------------
|| SHOWCASES API (Обзоры) — публичная лента
||--------------------------------------------------------------------------
*/
Route::get('/showcases', [ShowcaseController::class, 'index']);
Route::get('/showcases/homepage', [ShowcaseController::class, 'homepage']);
Route::get('/showcases/{id}', [ShowcaseController::class, 'show'])->whereNumber('id');
Route::get('/showcases/{id}/og-image', [ShowcaseController::class, 'ogImage'])->whereNumber('id');
Route::post('/showcases/{id}/view', [ShowcaseController::class, 'view'])->whereNumber('id');
Route::get('/showcases/{id}/comments', [ShowcaseController::class, 'comments'])->whereNumber('id');

// Подписки на разработчиков
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/my/subscriptions', [SubscriptionController::class, 'index']);
    Route::post('/developers/{id}/subscribe', [SubscriptionController::class, 'store']);
    Route::delete('/developers/{id}/subscribe', [SubscriptionController::class, 'destroy']);
    Route::get('/developers/{id}/subscribe', [SubscriptionController::class, 'check']);
});

// Отзывы: получение публичное, создание/удаление/ответы — только авторизованные
Route::get('/watchface/{id}/ratings', [RatingController::class, 'index']);
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/watchface/{id}/ratings', [RatingController::class, 'store']);
    Route::delete('/watchface/{id}/ratings/{ratingId}', [RatingController::class, 'destroy']);
    // Ответы разработчика на отзывы
    Route::post('/watchface/{id}/ratings/{ratingId}/reply', [RatingController::class, 'reply']);
    Route::delete('/watchface/{id}/ratings/{ratingId}/reply', [RatingController::class, 'deleteReply']);
});

/*
||--------------------------------------------------------------------------
|| PUBLIC STATS API
||--------------------------------------------------------------------------
*/

Route::post('/watchface/{id}/log/view', [WatchfaceStatsController::class, 'logView']);
Route::post('/watchface/{id}/log/click', [WatchfaceStatsController::class, 'logClick']);
Route::post('/track/transition', [CatalogTransitionController::class, 'store']);
