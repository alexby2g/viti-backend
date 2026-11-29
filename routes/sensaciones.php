<?php
use App\Http\Controllers\Sensaciones\MediaController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Sensaciones\SettingsController;
use App\Http\Controllers\Sensaciones\CollectionController;
use App\Http\Controllers\Sensaciones\DirectUploadController;
use App\Http\Controllers\Sensaciones\CommunityController;
use App\Http\Controllers\Sensaciones\CommunityAssetController;
use App\Http\Controllers\Sensaciones\CreatorProfileController;

Route::prefix('sensaciones')->group(function () {
    Route::get('sitemap.xml',[\App\Http\Controllers\Sensaciones\SitemapController::class,'index'])->middleware('throttle:60,1');
    Route::get('community/assets/{id}/file',[CommunityAssetController::class,'file'])->whereNumber('id')->middleware('throttle:120,1');
    Route::get('community/creators',[CreatorProfileController::class,'index'])->middleware('throttle:60,1');
    Route::get('community/creators/{id}',[CreatorProfileController::class,'show'])->whereNumber('id')->middleware('throttle:60,1');
    Route::get('community',[CommunityController::class,'index'])->middleware('throttle:60,1');
    Route::post('community/proposals',[CommunityController::class,'submit'])->middleware('throttle:3,10');
    Route::get('settings',[SettingsController::class,'show'])->middleware('throttle:60,1');
    Route::get('collections',[CollectionController::class,'index'])->middleware('throttle:60,1');
    Route::get('media', [MediaController::class,'index'])->middleware('throttle:60,1');
    Route::get('media/{id}/poster',[MediaController::class,'poster'])->whereNumber('id')->middleware('throttle:120,1');
    Route::get('media/{id}/file', [MediaController::class,'file'])->whereNumber('id')->middleware('throttle:120,1');
    Route::middleware(['auth:sanctum','superadmin','throttle:30,1'])->group(function () {
        Route::post('studio/community/{id}/asset',[CommunityAssetController::class,'store'])->whereNumber('id');
        Route::patch('studio/community/assets/{id}',[CommunityAssetController::class,'visibility'])->whereNumber('id');
        Route::get('studio/community/creators',[CreatorProfileController::class,'studio']);
        Route::post('studio/community/creators',[CreatorProfileController::class,'create']);
        Route::get('studio/community/creators/{id}',[CreatorProfileController::class,'studioShow'])->whereNumber('id');
        Route::put('studio/community/creators/{id}',[CreatorProfileController::class,'update'])->whereNumber('id');
        Route::post('studio/community/creators/{id}/works',[CreatorProfileController::class,'link'])->whereNumber('id');
        Route::delete('studio/community/creators/{id}/works/{proposalId}',[CreatorProfileController::class,'unlink'])->whereNumber('id')->whereNumber('proposalId');
        Route::get('studio/community',[CommunityController::class,'studio']);
        Route::patch('studio/community/{id}',[CommunityController::class,'review'])->whereNumber('id');
        Route::get('studio/overview',[\App\Http\Controllers\Sensaciones\StudioOverviewController::class,'show']);
        Route::patch('studio/media/{id}/metadata',[MediaController::class,'edit'])->whereNumber('id');
        Route::get('studio/settings',[SettingsController::class,'studio']);
        Route::put('studio/settings',[SettingsController::class,'save']);
        Route::get('studio/collections',[CollectionController::class,'studio']);
        Route::post('studio/collections',[CollectionController::class,'save']);
        Route::put('studio/collections/{id}',[CollectionController::class,'save'])->whereNumber('id');
        Route::post('studio/uploads',[DirectUploadController::class,'begin'])->middleware('throttle:6,1');
        Route::post('studio/uploads/{id}/finish',[DirectUploadController::class,'finish'])->whereUuid('id');
        Route::post('studio/media/{id}/poster',[MediaController::class,'savePoster'])->whereNumber('id');
        Route::get('studio/media', [MediaController::class,'studio']);
        Route::post('studio/media', [MediaController::class,'store']);
        Route::patch('studio/media/{id}', [MediaController::class,'publish'])->whereNumber('id');
    });
});
