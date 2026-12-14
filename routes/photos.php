<?php

use App\Http\Controllers\Api\PhotoController;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsureRole;
use Illuminate\Support\Facades\Route;

// Loaded from the end of routes/api.php: require __DIR__ . '/photos.php';
Route::prefix('v1')->middleware(['auth:sanctum', EnsureAccountActive::class, 'throttle:60,1'])->group(function () {
    Route::post('profile/avatar', [PhotoController::class, 'storeAvatar']);
    Route::delete('profile/avatar', [PhotoController::class, 'destroyAvatar']);

    Route::get('profile/gallery', [PhotoController::class, 'myGallery']);
    Route::post('profile/gallery', [PhotoController::class, 'storeGallery']);
    Route::delete('profile/gallery/{name}', [PhotoController::class, 'destroyGallery']);

    Route::get('profiles/{id}/gallery', [PhotoController::class, 'memberGallery']);

    Route::middleware(EnsureRole::class . ':admin')->group(function () {
        Route::delete('admin/profiles/{id}/avatar', [PhotoController::class, 'adminDestroyAvatar']);
        Route::delete('admin/profiles/{id}/gallery/{name}', [PhotoController::class, 'adminDestroyGallery']);
    });
});