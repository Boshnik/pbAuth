<?php

$_lang['pbauth_setup_pageblocks_missing'] = 'PageBlocks-Datei nicht gefunden: [[+path]]. Ist PageBlocks installiert?';
$_lang['pbauth_setup_migrate_no_exec'] = '[[+title]]: exec() ist auf diesem Hosting deaktiviert, und das installierte PageBlocks kann die pbAuth-Migrationen ohne diese Funktion nicht ausführen. Aktualisieren Sie PageBlocks und installieren Sie pbAuth neu, oder führen Sie im Stammverzeichnis der Website von Hand aus: [[+command]]';
$_lang['pbauth_setup_phinx_failed'] = '[[+title]] wurde mit Code [[+code]] beendet: [[+output]]';

$_lang['pbauth_setup_leftover'] = '[[+reason]] Die Tabelle der Social-Konten `pba_social_accounts` bleibt in der Datenbank. Um sie zu entfernen, führen Sie bei installiertem PageBlocks und pbAuth im Stammverzeichnis der Website aus: [[+command]]';
$_lang['pbauth_setup_no_migrations'] = 'Die pbAuth-Migrationen liegen nicht auf der Festplatte, es gibt nichts zurückzurollen.';
$_lang['pbauth_setup_no_pageblocks'] = 'PageBlocks nicht gefunden ([[+path]]), die Migrationen können nicht zurückgerollt werden.';
$_lang['pbauth_setup_rollback_no_exec'] = 'exec() ist deaktiviert, und das installierte PageBlocks kann die pbAuth-Migrationen ohne diese Funktion nicht zurückrollen.';
$_lang['pbauth_setup_uninstall_stopped'] = 'Die Migrationen wurden nicht zurückgerollt, daher wurde die Deinstallation angehalten, ohne etwas zu entfernen: Dateien, Einstellungen, das Plugin und die Tabellen sind vorhanden, das Paket bleibt installiert. Die folgenden Zeilen über Vehicles, die die Prüfung nicht bestanden haben, sind die verbliebenen Teile. Beheben Sie die Ursache und deinstallieren Sie das Paket erneut, oder rollen Sie im Stammverzeichnis der Website von Hand zurück: [[+command]]';
$_lang['pbauth_setup_journal_dropped'] = 'Leeres Migrationsjournal `[[+table]]` entfernt.';
$_lang['pbauth_setup_journal_kept'] = 'Leeres Migrationsjournal `[[+table]]` wurde nicht entfernt ([[+error]]). Das Schema ist zurückgerollt, die Tabelle kann von Hand entfernt werden.';

$_lang['pbauth_setup_files_copied'] = 'Dateien kopiert: [[+copied]], eigene Kopien aktualisiert: [[+updated]], Dateien der Website belassen: [[+kept]].';
$_lang['pbauth_setup_file_kept'] = 'App/[[+file]] wurde von der Website bearbeitet und unverändert belassen — die Änderungen dieser Version sind darin nicht angekommen. Vergleichen Sie die Datei von Hand mit core/components/pbauth/[[+file]].';
$_lang['pbauth_setup_file_failed'] = 'App/[[+file]] konnte nicht überschrieben werden — die Datei bleibt unverändert, die Änderungen dieser Version sind darin nicht angekommen. Prüfen Sie die Dateirechte und wiederholen Sie das Update.';
$_lang['pbauth_setup_file_retracted'] = 'Unveränderte eigene Kopie App/[[+file]] entfernt — die Datei wird jetzt aus der Komponente geliefert.';
$_lang['pbauth_setup_files_removed'] = 'Dateien entfernt: [[+removed]], von der Website bearbeitet und belassen: [[+kept]].';
