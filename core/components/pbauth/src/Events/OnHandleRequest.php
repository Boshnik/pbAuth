<?php

namespace Boshnik\PbAuth\Events;

use Boshnik\PbAuth\Support\LogoutEverywhere;
use Boshnik\PbAuth\Support\SingleSession;

/**
 * Проверки «выйти на всех устройствах» и «один вход на учётную запись» — на
 * каждом запросе к сайту.
 *
 * Обе берут строку `pba_user_state` из памяти UserState, так что запрос к
 * таблице один. «Выйти везде» — первой: «один вход» может закрепить сессию
 * записью, а запись сбрасывает запомненную строку, и вторая проверка
 * прочитала бы её заново.
 *
 * Событие то же, на котором PageBlocks разбирает маршруты, поэтому плагину
 * pbAuth задан приоритет пораньше: сессию надо закрыть до того, как страница
 * начнёт рисоваться под вошедшим пользователем.
 */
class OnHandleRequest extends Event
{
    public function run(): void
    {
        LogoutEverywhere::check($this->modx);
        SingleSession::check($this->modx);
    }
}
