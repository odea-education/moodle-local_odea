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
 * Uninstall hook: removes everything the connect flow provisioned.
 *
 * @package    local_odea
 * @copyright  2026 Mouseion (https://mouseion.com)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

/**
 * Removes the token, service and service account, and the role and LTI tool this plugin created,
 * and switches off the web services this plugin switched on.
 *
 * @return bool
 */
function xmldb_local_odea_uninstall(): bool {
    global $CFG, $DB;

    // The service, with its tokens.
    $serviceid = $DB->get_field('external_services', 'id', ['shortname' => 'local_odea']);
    if ($serviceid) {
        require_once($CFG->dirroot . '/webservice/lib.php');
        (new \webservice())->delete_service($serviceid);
        \core\event\webservice_service_deleted::create(['objectid' => $serviceid])->trigger();
    }

    // Web services and REST, when this plugin switched them on and no service is left to call.
    // The mobile app's service row is enabled on a new site also while the app is switched off.
    $hasotherservice = !empty($CFG->enablemobilewebservice) || $DB->record_exists_select(
        'external_services',
        'enabled = 1 AND (shortname IS NULL OR shortname <> ?)',
        [MOODLE_OFFICIAL_MOBILE_SERVICE]
    );
    if (!$hasotherservice) {
        $protocols = empty($CFG->webserviceprotocols) ? [] : explode(',', $CFG->webserviceprotocols);
        if (get_config('local_odea', \local_odea\connector::ENABLED_REST_CONFIG) && in_array('rest', $protocols, true)) {
            set_config('webserviceprotocols', implode(',', array_diff($protocols, ['rest'])), null, true);
        }
        if (get_config('local_odea', \local_odea\connector::ENABLED_WEBSERVICES_CONFIG)) {
            set_config('enablewebservices', 0, null, true);
        }
    }

    // The service account.
    $serviceuser = $DB->get_record('user', [
        'username' => 'odea-service',
        'mnethostid' => $CFG->mnet_localhost_id,
        'deleted' => 0,
    ]);
    if ($serviceuser) {
        // Moodle 5.3 deprecated user_delete_user(); 4.5 to 5.2 have no replacement.
        if ((int) $CFG->branch >= 503) {
            \core\user::delete_user($serviceuser);
        } else {
            require_once($CFG->dirroot . '/user/lib.php');
            user_delete_user($serviceuser);
        }
    }

    // Web services authentication, when this plugin enabled it and no other account uses it.
    $hasotherwsuser = $DB->record_exists_select(
        'user',
        "auth = 'webservice' AND deleted = 0 AND username <> 'odea-service'"
    );
    if (get_config('local_odea', \local_odea\connector::ENABLED_AUTH_CONFIG) && !$hasotherwsuser) {
        \core\plugininfo\auth::enable_plugin('webservice', 0);
    }

    // The role and the LTI tool, when this plugin created them. One an administrator
    // made by hand under the same name or for the same Odea address stays.
    $roleid = (int) get_config('local_odea', \local_odea\connector::ROLE_CONFIG);
    if ($roleid && $DB->record_exists('role', ['id' => $roleid, 'shortname' => 'odeaws'])) {
        delete_role($roleid);
    }

    $toolid = (int) get_config('local_odea', \local_odea\connector::TOOL_CONFIG);
    if ($toolid && \core\component::get_plugin_directory('mod', 'lti') !== null) {
        require_once($CFG->dirroot . '/mod/lti/locallib.php');
        if ($DB->record_exists('lti_types', ['id' => $toolid])) {
            lti_delete_type($toolid);
        }
    }

    return true;
}
