<?php

use App\Scim\Http\WorkspaceScimController;
use App\Sso\Http\WorkspaceSsoController;
use Illuminate\Support\Facades\Route;

Route::post('settings/scim/tokens', [WorkspaceScimController::class, 'store'])->middleware('throttle:20,1')->name('workspace.settings.scim.tokens.store');
Route::delete('settings/scim/tokens/{token}', [WorkspaceScimController::class, 'destroy'])->withoutScopedBindings()->name('workspace.settings.scim.tokens.destroy');
Route::put('settings/scim/role', [WorkspaceScimController::class, 'updateRole'])->name('workspace.settings.scim.role');

Route::post('settings/sso', [WorkspaceSsoController::class, 'store'])->middleware('throttle:20,1')->name('workspace.settings.sso.store');
Route::put('settings/sso/{connection}', [WorkspaceSsoController::class, 'update'])->where('connection', '[a-z0-9]{24}')->middleware('throttle:30,1')->name('workspace.settings.sso.update');
Route::delete('settings/sso/{connection}', [WorkspaceSsoController::class, 'destroy'])->where('connection', '[a-z0-9]{24}')->name('workspace.settings.sso.destroy');
Route::put('settings/sso/{connection}/enabled', [WorkspaceSsoController::class, 'updateEnabled'])->where('connection', '[a-z0-9]{24}')->name('workspace.settings.sso.enabled');
Route::post('settings/sso/{connection}/rotation', [WorkspaceSsoController::class, 'startRotation'])->where('connection', '[a-z0-9]{24}')->middleware('throttle:10,1')->name('workspace.settings.sso.rotation.start');
Route::delete('settings/sso/{connection}/rotation', [WorkspaceSsoController::class, 'finishRotation'])->where('connection', '[a-z0-9]{24}')->name('workspace.settings.sso.rotation.finish');
Route::get('settings/sso/{connection}/certificate', [WorkspaceSsoController::class, 'certificate'])->where('connection', '[a-z0-9]{24}')->name('workspace.settings.sso.certificate');
Route::delete('settings/sso/identities/{identity}', [WorkspaceSsoController::class, 'unlink'])->whereNumber('identity')->name('workspace.settings.sso.identities.destroy');
Route::put('settings/require-sso', [WorkspaceSsoController::class, 'updateRequire'])->name('workspace.settings.require-sso');
Route::post('settings/sso/role-mappings', [WorkspaceSsoController::class, 'storeMapping'])->middleware('throttle:60,1')->name('workspace.settings.sso.mappings.store');
Route::put('settings/sso/role-mappings/{mapping}', [WorkspaceSsoController::class, 'updateMapping'])->withoutScopedBindings()->name('workspace.settings.sso.mappings.update');
Route::delete('settings/sso/role-mappings/{mapping}', [WorkspaceSsoController::class, 'destroyMapping'])->withoutScopedBindings()->name('workspace.settings.sso.mappings.destroy');
Route::post('sign-in/sso', [WorkspaceSsoController::class, 'signInAgain'])->middleware('throttle:10,1')->name('workspace.sso-sign-in');
