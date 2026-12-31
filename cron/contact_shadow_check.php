#!/usr/bin/php
<?php
/**
 * ksf_FA_Contact nightly shadow integrity check.
 *
 * Finds contact relations in native 0_crm_contacts missing from shadow table
 * 0_ksf_crm_contacts_shadow, and auto-syncs them via contact_sync_shadow_from_native().
 *
 * Intended to be run via cron (e.g. nightly) inside the FA container context
 * where FA includes are available.
 *
 * Usage: php cron/contact_shadow_check.php [--fix]
 */

declare(strict_types=1);

$fix = in_array('--fix', $argv);

$path_to_root = isset($argv[1]) && $argv[1] !== '--fix' ? $argv[1] : '/var/www/html';
require_once $path_to_root . '/includes/session.inc';
require_once $path_to_root . '/includes/db/connect_db_mysqli.inc';
require_once $path_to_root . '/includes/ui.inc';

$moduleDir = dirname(__FILE__);
require_once $moduleDir . '/../includes/contacts_db.inc';

use Ksfraser\FrontAccounting\Contact\contact_shadow_mismatches;
use Ksfraser\FrontAccounting\Contact\contact_sync_shadow_from_native;

set_global_connection(0);

$missing = contact_shadow_mismatches();
echo "Contacts in native but missing from shadow: " . count($missing) . "\n";

foreach ($missing as $contactId) {
    echo "  - contact id $contactId\n";
    if ($fix) {
        contact_sync_shadow_from_native($contactId);
        echo "    -> synced\n";
    }
}

set_global_connection();
echo "Done.\n";
