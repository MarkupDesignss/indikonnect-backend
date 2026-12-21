<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\API\AuthController;
use App\Http\Middleware\EnsureAdmin;

Route::middleware(['auth:sanctum',EnsureAdmin::class,'throttle:20,1'])
    ->prefix('admin/member-completion')->group(function () {
        Route::get('{ba}',[AuthController::class,'completionRead']);
        Route::post('{ba}',[AuthController::class,'completionWrite']);
    });
Route::post('member-completion',[AuthController::class,'completionMember'])->middleware('throttle:10,1');
