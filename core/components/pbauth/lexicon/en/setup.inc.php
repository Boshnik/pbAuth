<?php

$_lang['pbauth_setup_pageblocks_missing'] = 'PageBlocks file not found: [[+path]]. Is PageBlocks installed?';
$_lang['pbauth_setup_migrate_no_exec'] = '[[+title]]: exec() is disabled on this hosting, and the installed PageBlocks cannot run pbAuth migrations without it. Update PageBlocks and reinstall pbAuth, or run by hand from the site root: [[+command]]';
$_lang['pbauth_setup_phinx_failed'] = '[[+title]] exited with code [[+code]]: [[+output]]';

$_lang['pbauth_setup_leftover'] = '[[+reason]] The social accounts table `pba_social_accounts` remains in the database. To drop it, with PageBlocks and pbAuth installed, run from the site root: [[+command]]';
$_lang['pbauth_setup_no_migrations'] = 'pbAuth migrations are not on disk, there is nothing to roll back.';
$_lang['pbauth_setup_no_pageblocks'] = 'PageBlocks not found ([[+path]]), there is nothing to roll back migrations with.';
$_lang['pbauth_setup_rollback_no_exec'] = 'exec() is disabled, and the installed PageBlocks cannot roll back pbAuth migrations without it.';
$_lang['pbauth_setup_uninstall_stopped'] = 'Migrations were not rolled back, so the uninstall stopped without removing anything: files, settings, the plugin and the tables are in place, and the package stays installed. The following lines about vehicles that failed validation are the parts left in place. Fix the cause and uninstall the package again, or roll back by hand from the site root: [[+command]]';
$_lang['pbauth_setup_journal_dropped'] = 'Empty migration journal `[[+table]]` dropped.';
$_lang['pbauth_setup_journal_kept'] = 'Empty migration journal `[[+table]]` was not dropped ([[+error]]). The schema is rolled back, the table can be dropped by hand.';

$_lang['pbauth_setup_files_copied'] = 'Files copied: [[+copied]], own copies updated: [[+updated]], site files left: [[+kept]].';
$_lang['pbauth_setup_file_kept'] = 'App/[[+file]] was edited by the site and left as it is — this version\'s changes did not reach it. Compare it with core/components/pbauth/[[+file]] by hand.';
$_lang['pbauth_setup_file_failed'] = 'App/[[+file]] could not be overwritten — the file stays as it was, and this version\'s changes did not reach it. Check the file permissions and run the upgrade again.';
$_lang['pbauth_setup_file_retracted'] = 'Removed the unchanged own copy App/[[+file]] — the file is now served from the component.';
$_lang['pbauth_setup_files_removed'] = 'Files removed: [[+removed]], left as edited by the site: [[+kept]].';
