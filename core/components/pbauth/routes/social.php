<?php

use Boshnik\PageBlocks\Facades\Route;
use Boshnik\PbAuth\Support\Controllers;

// Без middleware 'guest': эти же адреса используются для привязки сети к уже
// открытому аккаунту, и контроллер сам разбирает, вход это или привязка.
Route::get('/auth/{provider}', Controllers::action('social', 'redirect'))
    ->where(['provider' => '[a-z0-9_]+'])
    ->name('socialRedirect');

Route::get('/auth/{provider}/callback', Controllers::action('social', 'callback'))
    ->where(['provider' => '[a-z0-9_]+'])
    ->name('socialCallback');

// Внешний POST-callback (Telegram, Sign in with Apple и др.) не несёт CSRF
// и reCAPTCHA сайта — запрос проверяется меткой состояния и подписью провайдера.
Route::post('/auth/{provider}/callback', Controllers::action('social', 'callback'))
    ->where(['provider' => '[a-z0-9_]+'])
    ->withoutMiddleware(['csrf', 'g-recaptcha-v3'])
    ->name('socialCallbackPost');

Route::middleware('guest')->group(function () {
    Route::get('/auth-email', Controllers::action('social', 'emailForm'))->name('pageSocialEmail');
    Route::post('/auth-email', Controllers::action('social', 'saveEmail'))->name('socialEmail');
});

Route::middleware('auth')->withoutMiddleware('g-recaptcha-v3')->group(function () {
    Route::post('/profile/social/{provider}/unlink', Controllers::action('social', 'unlink'))
        ->where(['provider' => '[a-z0-9_]+'])
        ->name('socialUnlink');
});
