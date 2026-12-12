<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PbAuth\Events\Dispatcher;
use Boshnik\PbAuth\Models\PbaSocialAccount;
use Boshnik\PbAuth\Support\Config;

class ProfileController extends AuthController
{
    public function show()
    {
        return $this->page('profile', 'profile', [
            'title' => lang('auth.profile_title'),
            // Какие сети уже привязаны — чтобы чанк показал «отвязать» вместо
            // «привязать». Ключ провайдера => true.
            'social_linked' => $this->linkedProviders(),
        ]);
    }

    protected function linkedProviders(): array
    {
        $user = $this->modx->user;
        if (!$user || !$user->id) {
            return [];
        }

        $linked = [];
        foreach (PbaSocialAccount::forUser((int)$user->id) as $account) {
            $linked[$account->provider] = true;
        }

        return $linked;
    }

    /**
     * Новый логин совпадает с адресом почты другого пользователя.
     *
     * Вход ищет сначала по логину, потом по почте, поэтому такой логин
     * перехватил бы вход владельцу адреса: он вводит свою почту и попадает на
     * чужой аккаунт с чужим паролем, то есть не входит вовсе. Свой адрес
     * логином взять можно — так у многих перенесённых пользователей. Прежний
     * логин не проверяется: запрет мешает занимать чужое, а не сохранять
     * профиль с тем, что уже есть.
     */
    protected function usernameIsOthersEmail(string $username, $user): bool
    {
        if ($username === '' || strpos($username, '@') === false) {
            return false;
        }

        if (strcasecmp($username, (string)$user->get('username')) === 0) {
            return false;
        }

        $profiles = $this->modx->getIterator($this->profileClassKey, [
            'email' => $username,
            'internalKey:!=' => (int)$user->get('id'),
        ]);

        foreach ($profiles as $profile) {
            // Профиль без пользователя остался от удалённого аккаунта: войти
            // по его почте некому.
            if ($profile->getOne('User')) {
                return true;
            }
        }

        return false;
    }

    public function updateProfile(Request $request)
    {
        $user = $this->modx->user;
        $profile = $user->getOne('Profile');

        // Своё сообщение на `regex`: общее у валидатора говорит «неверный
        // формат», и набравший `Иван & Co` не узнает, что мешает амперсанд.
        $validated = $request->validate(
            Config::rules('profile', [
                ':user_id' => $user->id,
                ':profile_id' => $profile->id,
            ]),
            ['username.regex' => lang('auth.username_forbidden_chars')]
        );

        if ($this->usernameIsOthersEmail((string)($validated['username'] ?? ''), $user)) {
            return response()->error('', [
                'username' => lang('auth.username_is_others_email'),
            ]);
        }

        // Путь к аватару ставит сервер, и только он. Форма присылает намерение
        // - файл или отметку «удалить», - а не путь: присланный путь означал
        // бы, что картинку в чужом профиле выбирает тот, кто отправил запрос.
        // Третий случай - не трогать: ключа в `$validated` нет, и `fromArray()`
        // оставляет сохранённое как есть.
        if ($request->hasFile('newphoto')) {
            $path = strtr(Config::get('avatar_path'), [':user_id' => $user->id]);
            $photo = $request->file('newphoto')->store($path);
            $validated['photo'] = $photo['url'];
        } elseif ($request->input('delete_photo')) {
            $validated['photo'] = '';
        }

        $user->fromArray($validated);
        $profile->fromArray($validated);

        // Поля, которых нет среди колонок modUserProfile, сайт раскладывает сам
        // — обычно в `extended`. Событие для того и стоит перед save().
        Dispatcher::fire(Dispatcher::USER_SAVING, [
            'user' => $user,
            'profile' => $profile,
            'validated' => $validated,
            'action' => 'profile',
        ]);

        $user->save();
        $profile->save();

        Dispatcher::fire(Dispatcher::AFTER_PROFILE_UPDATE, [
            'user' => $user,
            'profile' => $profile,
            'validated' => $validated,
        ]);

        return response()->success(lang('auth.update_profile_success'));
    }
}
