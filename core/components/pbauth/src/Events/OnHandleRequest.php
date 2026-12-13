<?php

namespace Boshnik\PbAuth\Events;

use Boshnik\PbAuth\Support\Impersonation;
use Boshnik\PbAuth\Support\LogoutEverywhere;
use Boshnik\PbAuth\Support\SingleSession;

/**
 * Проверки сессии сайта на каждом запросе: режим менеджера под пользователем,
 * «выйти на всех устройствах» и «один вход на учётную запись».
 *
 * Режим менеджера — первым: он читает только `$_SESSION` и, разойдясь,
 * закрывает сессию сайта и снимает пометку EXEMPT. Остальные после него видят
 * либо гостя, либо обычную сессию без пометки — закрытую сессию они уже не
 * трогают, а снятая пометка возвращает её под их проверку.
 *
 * Две следующие берут строку `pba_user_state` из памяти UserState, так что
 * запрос к таблице один. «Выйти везде» — раньше «одного входа»: тот может
 * закрепить сессию записью, а запись сбрасывает запомненную строку, и вторая
 * проверка прочитала бы её заново.
 *
 * Событие то же, на котором PageBlocks разбирает маршруты, поэтому плагину
 * pbAuth задан приоритет пораньше: сессию надо закрыть до того, как страница
 * начнёт рисоваться под вошедшим пользователем.
 */
class OnHandleRequest extends Event
{
    public function run(): void
    {
        Impersonation::check($this->modx);
        LogoutEverywhere::check($this->modx);
        SingleSession::check($this->modx);
    }
}
