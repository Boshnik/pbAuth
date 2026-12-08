<?php

$_lang['pbauth_setup_pageblocks_missing'] = 'Файл PageBlocks не знайдено: [[+path]]. PageBlocks встановлено?';
$_lang['pbauth_setup_migrate_no_exec'] = '[[+title]]: функцію exec() вимкнено на цьому хостингу, а встановлений PageBlocks не вміє проганяти міграції pbAuth без неї. Оновіть PageBlocks і перевстановіть pbAuth або виконайте з кореня сайту вручну: [[+command]]';
$_lang['pbauth_setup_phinx_failed'] = '[[+title]] завершився з кодом [[+code]]: [[+output]]';

$_lang['pbauth_setup_leftover'] = '[[+reason]] Таблиця прив\'язок соцмереж `pba_social_accounts` залишилася в базі. Щоб її видалити, за встановлених PageBlocks і pbAuth виконайте з кореня сайту: [[+command]]';
$_lang['pbauth_setup_no_migrations'] = 'Міграцій pbAuth на диску немає, відкочувати нічого.';
$_lang['pbauth_setup_no_pageblocks'] = 'PageBlocks не знайдено ([[+path]]), відкочувати міграції нічим.';
$_lang['pbauth_setup_rollback_no_exec'] = 'Функцію exec() вимкнено, а встановлений PageBlocks не вміє відкочувати міграції pbAuth без неї.';
$_lang['pbauth_setup_uninstall_stopped'] = 'Міграції не відкочено, тому видалення зупинено, нічого не видаливши: файли, налаштування, плагін і таблиці на місці, пакет лишається встановленим. Наступні рядки про vehicle, що не пройшли перевірку, — це залишені частини. Усуньте причину й видаліть пакет знову або відкотіть вручну з кореня сайту: [[+command]]';
$_lang['pbauth_setup_journal_dropped'] = 'Порожній журнал міграцій `[[+table]]` видалено.';
$_lang['pbauth_setup_journal_kept'] = 'Порожній журнал міграцій `[[+table]]` не видалено ([[+error]]). Схему відкочено, таблицю можна видалити вручну.';

$_lang['pbauth_setup_files_copied'] = 'Скопійовано файлів: [[+copied]], оновлено власних копій: [[+updated]], залишено файлів сайту: [[+kept]].';
$_lang['pbauth_setup_file_kept'] = 'App/[[+file]] змінено сайтом і залишено як є — зміни цієї версії до нього не потрапили. Звірте його з core/components/pbauth/[[+file]] вручну.';
$_lang['pbauth_setup_file_failed'] = 'App/[[+file]] не вдалося перезаписати — файл лишився попереднім, зміни цієї версії до нього не потрапили. Перевірте права на файл і повторіть оновлення.';
$_lang['pbauth_setup_file_retracted'] = 'Видалено власну незмінену копію App/[[+file]] — файл тепер подається з компонента.';
$_lang['pbauth_setup_files_removed'] = 'Видалено файлів: [[+removed]], залишено змінених сайтом: [[+kept]].';
