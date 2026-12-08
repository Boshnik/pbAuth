<?php

$_lang['pbauth_setup_pageblocks_missing'] = 'Файл PageBlocks не найден: [[+path]]. PageBlocks установлен?';
$_lang['pbauth_setup_migrate_no_exec'] = '[[+title]]: функция exec() отключена на этом хостинге, а установленный PageBlocks не умеет прогонять миграции pbAuth без неё. Обновите PageBlocks и переустановите pbAuth или выполните из корня сайта вручную: [[+command]]';
$_lang['pbauth_setup_phinx_failed'] = '[[+title]] завершился с кодом [[+code]]: [[+output]]';

$_lang['pbauth_setup_leftover'] = '[[+reason]] Таблица привязок соцсетей `pba_social_accounts` осталась в базе. Чтобы её удалить, при установленных PageBlocks и pbAuth выполните из корня сайта: [[+command]]';
$_lang['pbauth_setup_no_migrations'] = 'Миграций pbAuth на диске нет, откатывать нечего.';
$_lang['pbauth_setup_no_pageblocks'] = 'PageBlocks не найден ([[+path]]), откатывать миграции нечем.';
$_lang['pbauth_setup_rollback_no_exec'] = 'Функция exec() отключена, а установленный PageBlocks не умеет откатывать миграции pbAuth без неё.';
$_lang['pbauth_setup_uninstall_stopped'] = 'Миграции не откачены, поэтому удаление остановлено, ничего не удалив: файлы, настройки, плагин и таблицы на месте, пакет остаётся установленным. Следующие строки о vehicle, не прошедших проверку, — это оставленные части. Устраните причину и удалите пакет снова или откатите вручную из корня сайта: [[+command]]';
$_lang['pbauth_setup_journal_dropped'] = 'Пустой журнал миграций `[[+table]]` удалён.';
$_lang['pbauth_setup_journal_kept'] = 'Пустой журнал миграций `[[+table]]` не удалён ([[+error]]). Схема откачена, таблицу можно удалить вручную.';

$_lang['pbauth_setup_files_copied'] = 'Скопировано файлов: [[+copied]], обновлено своих копий: [[+updated]], оставлено файлов сайта: [[+kept]].';
$_lang['pbauth_setup_file_kept'] = 'App/[[+file]] правлен сайтом и оставлен как есть — правки этой версии в него не попали. Сверьте его с core/components/pbauth/[[+file]] вручную.';
$_lang['pbauth_setup_file_failed'] = 'App/[[+file]] не удалось перезаписать — файл остался прежним, правки этой версии в него не попали. Проверьте права на файл и повторите обновление.';
$_lang['pbauth_setup_file_retracted'] = 'Удалена своя неизменённая копия App/[[+file]] — файл теперь подаётся из компонента.';
$_lang['pbauth_setup_files_removed'] = 'Удалено файлов: [[+removed]], оставлено изменённых сайтом: [[+kept]].';
