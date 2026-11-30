<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Upgrade steps for local_odea.
 *
 * @package    local_odea
 * @copyright  2026 Mouseion (https://mouseion.com)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Runs the upgrade steps between the installed version and this one.
 *
 * @param int $oldversion The version the site upgrades from.
 * @return bool
 */
function xmldb_local_odea_upgrade($oldversion): bool {
    global $CFG, $DB;

    if ($oldversion < 2026112700) {
        // Releases before 0.2.8 did not record which role and LTI tool they created,
        // and uninstalling now removes only recorded ones. A site connected with an
        // earlier release has both from that connect.
        $connector = new \local_odea\connector();
        if (get_config('local_odea', \local_odea\connector::ROLE_CONFIG) === false) {
            $roleid = $DB->get_field('role', 'id', ['shortname' => 'odeaws']);
            if ($roleid) {
                set_config(\local_odea\connector::ROLE_CONFIG, $roleid, 'local_odea');
            }
        }
        if (get_config('local_odea', \local_odea\connector::TOOL_CONFIG) === false && $connector->tool_domain() !== '') {
            $toolid = $DB->get_field('lti_types', 'id', ['tooldomain' => $connector->tool_domain()], IGNORE_MULTIPLE);
            if ($toolid) {
                set_config(\local_odea\connector::TOOL_CONFIG, $toolid, 'local_odea');
            }
        }
        // From 0.2.8 the service only answers its authorised users. This runs before Moodle
        // applies that restriction from db/services.php, so the existing token keeps working.
        $serviceid = $DB->get_field('external_services', 'id', ['shortname' => 'local_odea']);
        $serviceuserid = $DB->get_field('user', 'id', [
            'username' => 'odea-service',
            'mnethostid' => $CFG->mnet_localhost_id,
            'deleted' => 0,
        ]);
        if ($serviceid && $serviceuserid) {
            \local_odea\connector::authorise_service_user((int) $serviceid, (int) $serviceuserid);
        }
        upgrade_plugin_savepoint(true, 2026112700, 'local', 'odea');
    }

    if ($oldversion < 2026112800) {
        // The service account logs in nowhere: releases before this one created it with
        // manual authentication. One an administrator moved to another method stays there.
        $DB->set_field('user', 'auth', 'webservice', [
            'username' => 'odea-service',
            'mnethostid' => $CFG->mnet_localhost_id,
            'auth' => 'manual',
            'deleted' => 0,
        ]);
        upgrade_plugin_savepoint(true, 2026112800, 'local', 'odea');
    }

    if ($oldversion < 2026113000) {
        // 0.2.8 moved the service account to web services authentication without enabling
        // it, and Moodle refuses the token of an account whose method is disabled.
        $usesauth = $DB->record_exists('user', [
            'username' => 'odea-service',
            'mnethostid' => $CFG->mnet_localhost_id,
            'auth' => 'webservice',
            'deleted' => 0,
        ]);
        if ($usesauth) {
            \local_odea\connector::enable_webservice_auth();
        }
        upgrade_plugin_savepoint(true, 2026113000, 'local', 'odea');
    }

    return true;
}
