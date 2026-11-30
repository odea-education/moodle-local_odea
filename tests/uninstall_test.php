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

declare(strict_types=1);

namespace local_odea;

use advanced_testcase;

/**
 * Tests for the uninstall hook: everything provision_site() creates must be
 * gone afterwards, and what it switched on must be off again.
 *
 * @package    local_odea
 * @copyright  2026 Mouseion (https://mouseion.com)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::xmldb_local_odea_uninstall
 */
final class uninstall_test extends advanced_testcase {
    /**
     * The token, service, service account, role and LTI tool are all
     * removed by the uninstall hook.
     *
     * Verifies ODEA-MOODLE-41.
     */
    public function test_odea_moodle_41_uninstall_removes_everything_provisioned(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];
        (new connector())->provision_site();

        require_once($CFG->dirroot . '/local/odea/db/uninstall.php');
        $sink = $this->redirectEvents();
        $this->assertTrue(xmldb_local_odea_uninstall());
        $fired = [];
        foreach ($sink->get_events() as $event) {
            $fired[] = $event->eventname;
        }
        $sink->close();

        $this->assertContains('\\core\\event\\webservice_service_deleted', $fired);
        $this->assertContains('\\core\\event\\user_deleted', $fired);
        $this->assertContains('\\core\\event\\role_deleted', $fired);

        $this->assertFalse($DB->record_exists('external_services', ['shortname' => 'local_odea']));
        $this->assertFalse($DB->record_exists('user', [
            'username' => 'odea-service',
            'mnethostid' => $CFG->mnet_localhost_id,
            'deleted' => 0,
        ]));
        $this->assertFalse($DB->record_exists('role', ['shortname' => 'odeaws']));
        $this->assertEquals(0, $DB->count_records('lti_types'));
    }

    /**
     * A tool an administrator registered by hand for the same Odea address, and
     * a role they made under the plugin's role name, are used by Connect and
     * left in place by the uninstall hook.
     *
     * Verifies ODEA-MOODLE-42.
     */
    public function test_odea_moodle_42_uninstall_leaves_a_tool_and_a_role_made_by_hand(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/lti/locallib.php');
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];

        $type = new \stdClass();
        $type->state = LTI_TOOL_STATE_CONFIGURED;
        $config = new \stdClass();
        $config->lti_typename = 'Odea, registered by hand';
        $config->lti_toolurl = 'https://backend.odea.example/lti/launch';
        $config->lti_tooldomain = 'backend.odea.example';
        $config->lti_ltiversion = LTI_VERSION_1P3;
        $config->lti_coursevisible = LTI_COURSEVISIBLE_ACTIVITYCHOOSER;
        $toolid = lti_add_type($type, $config);
        $roleid = create_role('Made by hand', 'odeaws', '');

        $site = (new connector())->provision_site();
        $this->assertSame((string) $toolid, $site->toolid);

        require_once($CFG->dirroot . '/local/odea/db/uninstall.php');
        $this->assertTrue(xmldb_local_odea_uninstall());

        $this->assertTrue($DB->record_exists('lti_types', ['id' => $toolid]));
        $this->assertTrue($DB->record_exists('role', ['id' => $roleid]));
        $this->assertFalse($DB->record_exists('external_services', ['shortname' => 'local_odea']));
    }

    /**
     * Web services and REST, switched on by Connect, are off again after the
     * uninstall hook when no other service is enabled.
     *
     * Verifies ODEA-MOODLE-62.
     */
    public function test_odea_moodle_62_uninstall_switches_off_the_web_services_connect_switched_on(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];
        set_config('enablewebservices', 0);
        set_config('enablemobilewebservice', 0);
        set_config('webserviceprotocols', 'soap');
        (new connector())->provision_site();
        $this->assertNotEmpty($CFG->enablewebservices);

        require_once($CFG->dirroot . '/local/odea/db/uninstall.php');
        $this->assertTrue(xmldb_local_odea_uninstall());

        $this->assertEmpty($CFG->enablewebservices);
        $this->assertSame('soap', $CFG->webserviceprotocols);
    }

    /**
     * Web services and REST that were already on before Connect stay on.
     *
     * Verifies ODEA-MOODLE-63.
     */
    public function test_odea_moodle_63_uninstall_leaves_web_services_that_were_on_before(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];
        set_config('enablewebservices', 1);
        set_config('webserviceprotocols', 'rest');
        (new connector())->provision_site();

        require_once($CFG->dirroot . '/local/odea/db/uninstall.php');
        $this->assertTrue(xmldb_local_odea_uninstall());

        $this->assertNotEmpty($CFG->enablewebservices);
        $this->assertSame('rest', $CFG->webserviceprotocols);
    }

    /**
     * Web services and REST switched on by Connect stay on while another
     * service is enabled.
     *
     * Verifies ODEA-MOODLE-63.
     */
    public function test_odea_moodle_63_uninstall_leaves_web_services_another_service_uses(): void {
        global $CFG;
        require_once($CFG->dirroot . '/webservice/lib.php');
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];
        set_config('enablewebservices', 0);
        set_config('enablemobilewebservice', 0);
        set_config('webserviceprotocols', '');
        (new connector())->provision_site();
        (new \webservice())->add_external_service((object) [
            'name' => 'Another integration',
            'enabled' => 1,
            'restrictedusers' => 0,
            'downloadfiles' => 0,
            'uploadfiles' => 0,
        ]);

        require_once($CFG->dirroot . '/local/odea/db/uninstall.php');
        $this->assertTrue(xmldb_local_odea_uninstall());

        $this->assertNotEmpty($CFG->enablewebservices);
        $this->assertContains('rest', explode(',', $CFG->webserviceprotocols));
    }

    /**
     * Web services authentication, enabled by Connect, is disabled again by the uninstall hook.
     *
     * Verifies ODEA-MOODLE-66.
     */
    public function test_odea_moodle_66_uninstall_disables_the_web_services_authentication_connect_enabled(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];
        \core\plugininfo\auth::enable_plugin('webservice', 0);
        (new connector())->provision_site();
        $this->assertTrue(is_enabled_auth('webservice'));

        require_once($CFG->dirroot . '/local/odea/db/uninstall.php');
        $this->assertTrue(xmldb_local_odea_uninstall());

        $this->assertFalse(is_enabled_auth('webservice'));
    }

    /**
     * Web services authentication stays enabled when it was on before Connect, or when
     * another account uses it.
     *
     * Verifies ODEA-MOODLE-67.
     */
    public function test_odea_moodle_67_uninstall_leaves_web_services_authentication_another_account_uses(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];
        \core\plugininfo\auth::enable_plugin('webservice', 0);
        (new connector())->provision_site();
        $this->getDataGenerator()->create_user(['auth' => 'webservice']);

        require_once($CFG->dirroot . '/local/odea/db/uninstall.php');
        $this->assertTrue(xmldb_local_odea_uninstall());

        $this->assertTrue(is_enabled_auth('webservice'));
    }

    /**
     * Web services authentication that was enabled before Connect stays enabled.
     *
     * Verifies ODEA-MOODLE-67.
     */
    public function test_odea_moodle_67_uninstall_leaves_web_services_authentication_that_was_on(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];
        \core\plugininfo\auth::enable_plugin('webservice', 1);
        (new connector())->provision_site();

        require_once($CFG->dirroot . '/local/odea/db/uninstall.php');
        $this->assertTrue(xmldb_local_odea_uninstall());

        $this->assertTrue(is_enabled_auth('webservice'));
    }
}
