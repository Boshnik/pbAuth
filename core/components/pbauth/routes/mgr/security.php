<?php

use Boshnik\PageBlocks\Facades\Route;
use Boshnik\PbAuth\Support\Controllers;

// Маршруты вкладки «Безопасность (pbAuth)» в менеджере MODX.
// Загружаются в контексте `mgr`, поэтому PageBlocks автоматически вешает
// middleware `modauth` (сессия менеджера + HTTP_MODAUTH).
Route::get('/mgr/pba/user/{id}/security', Controllers::action('manager_security', 'summary'))
    ->where(['id' => '[0-9]+'])
    ->name('mgrUserSecurity');

Route::post('/mgr/pba/user/{id}/two-factor/reset', Controllers::action('manager_security', 'resetTwoFactor'))
    ->where(['id' => '[0-9]+'])
    ->name('mgrUserResetTwoFactor');

Route::post('/mgr/pba/user/{id}/logout-everywhere', Controllers::action('manager_security', 'logoutEverywhere'))
    ->where(['id' => '[0-9]+'])
    ->name('mgrUserLogoutEverywhere');

Route::post('/mgr/pba/user/{id}/trusted-devices/forget', Controllers::action('manager_security', 'forgetTrustedDevices'))
    ->where(['id' => '[0-9]+'])
    ->name('mgrUserForgetTrustedDevices');

Route::post('/mgr/pba/user/{id}/passkeys/delete', Controllers::action('manager_security', 'deletePasskey'))
    ->where(['id' => '[0-9]+'])
    ->name('mgrUserDeletePasskey');

Route::post('/mgr/pba/user/{id}/social/unlink', Controllers::action('manager_security', 'unlinkSocial'))
    ->where(['id' => '[0-9]+'])
    ->name('mgrUserUnlinkSocial');
