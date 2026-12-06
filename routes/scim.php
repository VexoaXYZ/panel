<?php

use App\Scim\Http\AuthenticateScimToken;
use App\Scim\Http\ScimController;
use App\Scim\Http\ScimGroupController;
use App\Scim\Http\ScimUserController;
use Illuminate\Support\Facades\Route;

Route::middleware('api')->group(fn () => Route::domain((string) config('app.domain'))
    ->prefix('scim/v2/{tenant}')
    ->whereNumber('tenant')
    ->middleware(AuthenticateScimToken::class)
    ->group(function () {
        Route::get('ServiceProviderConfig', [ScimController::class, 'serviceProviderConfig'])->name('scim.service-provider-config');
        Route::get('ResourceTypes', [ScimController::class, 'resourceTypes'])->name('scim.resource-types');
        Route::get('ResourceTypes/{id}', [ScimController::class, 'resourceType'])->name('scim.resource-type');
        Route::get('Schemas', [ScimController::class, 'schemas'])->name('scim.schemas');
        Route::get('Schemas/{id}', [ScimController::class, 'schema'])->name('scim.schema');

        Route::get('Users', [ScimUserController::class, 'index'])->name('scim.users.index');
        Route::post('Users', [ScimUserController::class, 'store'])->name('scim.users.store');
        Route::post('Users/.search', [ScimUserController::class, 'search'])->name('scim.users.search');
        Route::get('Users/{id}', [ScimUserController::class, 'show'])->name('scim.users.show');
        Route::put('Users/{id}', [ScimUserController::class, 'update'])->name('scim.users.update');
        Route::patch('Users/{id}', [ScimUserController::class, 'patch'])->name('scim.users.patch');
        Route::delete('Users/{id}', [ScimUserController::class, 'destroy'])->name('scim.users.destroy');

        Route::get('Groups', [ScimGroupController::class, 'index'])->name('scim.groups.index');
        Route::post('Groups', [ScimGroupController::class, 'store'])->name('scim.groups.store');
        Route::post('Groups/.search', [ScimGroupController::class, 'search'])->name('scim.groups.search');
        Route::get('Groups/{id}', [ScimGroupController::class, 'show'])->name('scim.groups.show');
        Route::put('Groups/{id}', [ScimGroupController::class, 'update'])->name('scim.groups.update');
        Route::patch('Groups/{id}', [ScimGroupController::class, 'patch'])->name('scim.groups.patch');
        Route::delete('Groups/{id}', [ScimGroupController::class, 'destroy'])->name('scim.groups.destroy');
    }));
