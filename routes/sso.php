<?php

use App\Sso\Http\SsoController;
use App\Sso\Http\SsoLinkController;
use Illuminate\Support\Facades\Route;

// The ACS takes a cross-site POST, so it runs without the web group: no session to overwrite, no CSRF token.
Route::get('sso/callback', [SsoController::class, 'callback'])->middleware('throttle:sso')->name('sso.callback');
Route::get('sso/callback/{connection}', [SsoController::class, 'callback'])->where('connection', '[a-z0-9]{24}')->middleware('throttle:sso')->name('sso.callback.connection');
Route::post('sso/discover', [SsoController::class, 'discover'])->middleware('throttle:sso-discover')->name('sso.discover');
Route::get('sso/saml/{connection}/metadata', [SsoController::class, 'metadata'])->where('connection', '[a-z0-9]{24}')->middleware('throttle:sso')->name('sso.saml.metadata');
Route::post('sso/saml/{connection}/acs', [SsoController::class, 'acs'])->where('connection', '[a-z0-9]{24}')->withoutMiddleware('web')->middleware('throttle:sso')->name('sso.saml.acs');
Route::get('sso/saml/{connection}/finish', [SsoController::class, 'samlFinish'])->where('connection', '[a-z0-9]{24}')->middleware('throttle:sso')->name('sso.saml.finish');
Route::match(['GET', 'POST'], 'sso/saml/{connection}/sls', [SsoController::class, 'sls'])->where('connection', '[a-z0-9]{24}')->withoutMiddleware('web')->middleware('throttle:sso')->name('sso.saml.sls');
Route::post('sso/oidc/backchannel-logout', [SsoController::class, 'backchannelLogout'])->withoutMiddleware('web')->middleware('throttle:sso')->name('sso.oidc.backchannel-logout');
Route::get('sso/link', [SsoLinkController::class, 'show'])->middleware('throttle:sso')->name('sso.link');
Route::post('sso/link', [SsoLinkController::class, 'password'])->middleware('throttle:sso')->name('sso.link.password');
Route::post('sso/link/code', [SsoLinkController::class, 'code'])->middleware('throttle:sso')->name('sso.link.code');
Route::get('sso/link/passkey/options', [SsoLinkController::class, 'passkeyOptions'])->middleware('throttle:sso')->name('sso.link.passkey-options');
Route::post('sso/link/passkey', [SsoLinkController::class, 'passkey'])->middleware('throttle:sso')->name('sso.link.passkey');
Route::get('sso/{slug}', [SsoController::class, 'start'])->where('slug', '[A-Za-z0-9-]+')->middleware('throttle:sso')->name('sso.start');
