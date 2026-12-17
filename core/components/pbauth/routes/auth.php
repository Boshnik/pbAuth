<?php

use Boshnik\PageBlocks\Facades\Route;
use Boshnik\PbAuth\Support\Controllers;

Route::middleware('guest')->group(function () {
    Route::get('/login', Controllers::action('login', 'show'))->name('pageLogin');
    Route::post('/login', Controllers::action('login', 'login'))->name('login');

    Route::get('/register', Controllers::action('register', 'show'))->name('pageRegister');
    Route::post('/register', Controllers::action('register', 'register'))->name('register');

    Route::get('/forgot-password', Controllers::action('forgot_password', 'show'))->name('pageForgotPassword');
    Route::post('/forgot-password', Controllers::action('forgot_password', 'forgotPassword'))->name('forgotPassword');

    Route::get('/resend-verification', Controllers::action('resend_verification', 'show'))->name('pageResendVerification');
    Route::post('/resend-verification', Controllers::action('resend_verification', 'resend'))->name('resendVerification');

    Route::get('/two-factor', Controllers::action('two_factor', 'show'))->name('pageTwoFactorChallenge');
    Route::post('/two-factor', Controllers::action('two_factor', 'verify'))->name('twoFactorChallenge');

    Route::get('/reset-password/{token}', Controllers::action('reset_password', 'show'))->name('pageResetPassword');
    Route::post('/reset-password', Controllers::action('reset_password', 'resetPassword'))->name('resetPassword');

    // Вход из письма (`email_login_enabled`): выключен — контроллер отвечает 404.
    Route::get('/login/email', Controllers::action('email_login', 'showRequest'))->name('pageEmailLogin');
    Route::post('/login/email', Controllers::action('email_login', 'request'))->name('emailLoginRequest');
    Route::get('/login/email/code', Controllers::action('email_login', 'showCode'))->name('pageEmailLoginCode');
    Route::post('/login/email/code', Controllers::action('email_login', 'code'))->name('emailLoginCode');

    // Вход ключом доступа (`passkeys_enabled`): выключено — контроллер отвечает 404.
    // Запросы шлёт passkeys.js без токена reCAPTCHA, поэтому снимаем g-recaptcha-v3.
    Route::post('/login/passkey/options', Controllers::action('passkey', 'loginOptions'))
        ->withoutMiddleware('g-recaptcha-v3')
        ->name('passkeyLoginOptions');
    Route::post('/login/passkey', Controllers::action('passkey', 'login'))
        ->withoutMiddleware('g-recaptcha-v3')
        ->name('passkeyLogin');
});

Route::middleware('auth')->withoutMiddleware('g-recaptcha-v3')->group(function () {
    Route::get('/profile', Controllers::action('profile', 'show'))->name('pageProfile');
    Route::post('/profile', Controllers::action('profile', 'updateProfile'))->name('updateProfile');
    Route::get('/profile/email/confirm/{token}', Controllers::action('profile', 'confirmEmailChange'))->name('confirmEmailChange');
    Route::post('/profile/email/cancel', Controllers::action('profile', 'cancelEmailChange'))->name('cancelEmailChange');

    Route::get('/profile/password', Controllers::action('change_password', 'show'))->name('pageChangePassword');
    Route::post('/profile/password', Controllers::action('change_password', 'changePassword'))->name('changePassword');

    Route::get('/profile/two-factor', Controllers::action('two_factor', 'settings'))->name('pageTwoFactorSettings');
    Route::post('/profile/two-factor', Controllers::action('two_factor', 'enable'))->name('twoFactorEnable');
    Route::post('/profile/two-factor/disable', Controllers::action('two_factor', 'disable'))->name('twoFactorDisable');
    Route::post('/profile/two-factor/backup-codes', Controllers::action('two_factor', 'backupCodes'))->name('twoFactorBackupCodes');

    Route::get('/profile/security', Controllers::action('security', 'show'))->name('pageSecurity');
    Route::post('/profile/security/logout-all', Controllers::action('security', 'logoutEverywhere'))->name('logoutEverywhere');
    Route::post('/profile/security/trusted-devices/forget', Controllers::action('security', 'forgetDevices'))->name('forgetTrustedDevices');
    Route::post('/profile/security/trusted-devices/delete', Controllers::action('security', 'removeDevice'))->name('removeTrustedDevice');
    Route::post('/profile/security/delete-account', Controllers::action('security', 'deleteAccount'))->name('deleteAccount');

    // Ключи доступа (`passkeys_enabled`): выключено — контроллер отвечает 404.
    Route::post('/profile/passkeys/options', Controllers::action('passkey', 'registerOptions'))->name('passkeyRegisterOptions');
    Route::post('/profile/passkeys', Controllers::action('passkey', 'register'))->name('passkeyRegister');
    Route::post('/profile/passkeys/rename', Controllers::action('passkey', 'rename'))->name('passkeyRename');
    Route::post('/profile/passkeys/delete', Controllers::action('passkey', 'delete'))->name('passkeyDelete');

    Route::post('/logout', Controllers::action('login', 'logout'))->name('logout');
});

// Подтверждение почты: GET показывает страницу с кнопкой (сканеры ссылок не
// сжигают одноразовый токен), POST подтверждает аккаунт и выполняет вход.
Route::get('/verify-email/{token}', Controllers::action('auth', 'verifyEmail'))->name('verifyEmail');
Route::post('/verify-email/confirm', Controllers::action('auth', 'confirmVerifyEmail'))
    ->withoutMiddleware('g-recaptcha-v3')
    ->name('verifyEmailConfirm');

// Ссылка из письма входа — вне `guest`: вошедшего контроллер сам уводит туда
// же, куда после входа, не тратя запрос.
Route::get('/login/email/{token}', Controllers::action('email_login', 'link'))->name('emailLoginLink');
Route::post('/login/email/confirm', Controllers::action('email_login', 'confirm'))
    ->withoutMiddleware('g-recaptcha-v3')
    ->name('emailLoginConfirm');
