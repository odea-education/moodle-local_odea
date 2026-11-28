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
use curl;
use local_odea\event\site_connected;
use local_odea\event\site_connection_failed;
use moodle_exception;

/**
 * Tests for {@see connector::connect()}: the full flow including the report
 * to Odea, with the outbound HTTP call mocked via {@see curl::mock_response()}
 * so no network access happens. Covers the happy path, the failure path, and
 * the events each one fires, and the answer the connect page later shows.
 *
 * @package    local_odea
 * @copyright  2026 Mouseion (https://mouseion.com)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_odea\connector
 */
final class connect_test extends advanced_testcase {
    /**
     * A successful report triggers site_connected with the backend's status,
     * and connect() returns that status to the caller.
     *
     * Verifies ODEA-MOODLE-23, ODEA-MOODLE-38.
     */
    public function test_odea_moodle_23_connect_success_triggers_site_connected_event(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];
        curl::mock_response(json_encode(['status' => 'active', 'message' => 'Welcome to Odea.']));

        $sink = $this->redirectEvents();
        $result = (new connector())->connect('Jane Admin', 'jane@school.example');
        $events = $sink->get_events();
        $sink->close();

        $this->assertSame('active', $result->status);
        $this->assertSame('Welcome to Odea.', $result->message);

        $connected = array_values(array_filter(
            $events,
            fn ($event): bool => $event instanceof site_connected
        ));
        $this->assertCount(1, $connected);
        $this->assertSame('active', $connected[0]->other['status']);
        $this->assertStringContainsString('active', $connected[0]->get_description());
    }

    /**
     * A malformed backend response triggers site_connection_failed and
     * propagates the moodle_exception to the caller — it never carries the
     * web service token.
     *
     * Verifies ODEA-MOODLE-33, ODEA-MOODLE-39, ODEA-MOODLE-40.
     */
    public function test_odea_moodle_33_connect_failure_triggers_site_connection_failed_event(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];
        curl::mock_response('not valid json');

        $sink = $this->redirectEvents();
        try {
            (new connector())->connect('Jane Admin', 'jane@school.example');
            $this->fail('Expected a moodle_exception.');
        } catch (moodle_exception $exception) {
            $this->assertStringNotContainsString('wstoken', $exception->getMessage());
        }
        $events = $sink->get_events();
        $sink->close();

        $failed = array_values(array_filter(
            $events,
            fn ($event): bool => $event instanceof site_connection_failed
        ));
        $this->assertCount(1, $failed);
        $this->assertStringNotContainsString('wstoken', $failed[0]->other['reason']);

        $connected = array_filter($events, fn ($event): bool => $event instanceof site_connected);
        $this->assertCount(0, $connected);

        // The unparsable body goes to the developer log, never into the exception
        // message or the event the caller reads.
        $this->assertDebuggingCalled();
    }

    /**
     * No answer from Odea — here a port nothing listens on — fails with the
     * reason curl gave, in the message and in the event.
     *
     * Verifies ODEA-MOODLE-29, ODEA-MOODLE-39.
     */
    public function test_odea_moodle_29_connect_without_an_answer_says_why(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'http://localhost:4000'];

        $sink = $this->redirectEvents();
        try {
            (new connector())->connect('Jane Admin', 'jane@school.example');
            $this->fail('Expected a moodle_exception.');
        } catch (moodle_exception $exception) {
            $this->assertSame('errorunreachable', $exception->errorcode);
            $this->assertNotSame('', $exception->a['error']);
            $this->assertStringContainsString($exception->a['error'], $exception->getMessage());
        }
        $failed = array_values(array_filter(
            $sink->get_events(),
            fn ($event): bool => $event instanceof site_connection_failed
        ));
        $sink->close();

        $this->assertCount(1, $failed);
        $this->assertStringContainsString('http://localhost:4000/lti/plugin/install', $failed[0]->other['reason']);
    }

    /**
     * A URL this site's own HTTP security refuses to call is never requested,
     * so curl holds no HTTP code at all. That is a failure to reach Odea too.
     *
     * Verifies ODEA-MOODLE-30.
     */
    public function test_odea_moodle_30_connect_to_a_blocked_url_fails_as_unreachable(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'http://localhost:4000'];
        set_config('curlsecurityblockedhosts', 'localhost');

        try {
            (new connector())->connect('Jane Admin', 'jane@school.example');
            $this->fail('Expected a moodle_exception.');
        } catch (moodle_exception $exception) {
            $this->assertSame('errorunreachable', $exception->errorcode);
            $this->assertSame(get_string('curlsecurityurlblocked', 'admin'), $exception->a['error']);
        }
        // Moodle announces every blocked URL through debugging() itself.
        $this->resetDebugging();
    }

    /**
     * A step on this site that fails before anything is sent to Odea is
     * logged as a failed connection too.
     *
     * Verifies ODEA-MOODLE-35.
     */
    public function test_odea_moodle_35_failed_local_step_triggers_site_connection_failed_event(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];
        $DB->delete_records('external_services', ['shortname' => 'local_odea']);

        $sink = $this->redirectEvents();
        try {
            (new connector())->connect('Jane Admin', 'jane@school.example');
            $this->fail('Expected a moodle_exception.');
        } catch (moodle_exception $exception) {
            $failed = array_filter(
                $sink->get_events(),
                fn ($event): bool => $event instanceof site_connection_failed
            );
            $this->assertCount(1, $failed);
        }
        $sink->close();
    }

    /**
     * A backend response carrying HTML/script markup (e.g. an error page from a
     * misconfigured reverse proxy) never reaches the exception message or the
     * event's reason: both must be plain text with no markup, since index.php
     * displays the exception message and Moodle's event viewer displays
     * get_description() to admins.
     *
     * Verifies ODEA-MOODLE-34.
     */
    public function test_odea_moodle_34_connect_never_carries_markup_from_the_backend_body(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];
        curl::mock_response('<html><body><script>alert(1)</script>Server error</body></html>');

        $sink = $this->redirectEvents();
        try {
            (new connector())->connect('Jane Admin', 'jane@school.example');
            $this->fail('Expected a moodle_exception.');
        } catch (moodle_exception $exception) {
            $this->assertStringNotContainsString('<script', $exception->getMessage());
            $this->assertStringNotContainsString('<html', $exception->getMessage());
        }
        $events = $sink->get_events();
        $sink->close();

        $failed = array_values(array_filter(
            $events,
            fn ($event): bool => $event instanceof site_connection_failed
        ));
        $this->assertCount(1, $failed);
        $this->assertStringNotContainsString('<script', $failed[0]->other['reason']);
        $this->assertStringNotContainsString('<script', $failed[0]->get_description());

        $this->assertDebuggingCalled();
    }

    /**
     * The page reads the last status on every visit: it must be what Odea said,
     * and empty before Odea ever accepted a report.
     *
     * Verifies ODEA-MOODLE-23.
     */
    public function test_odea_moodle_23_connect_remembers_what_odea_answered(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];
        $connector = new connector();
        $this->assertSame('', $connector->last_status());

        curl::mock_response(json_encode(['status' => 'pending', 'message' => 'Waiting for review.']));
        $connector->connect('Jane Admin', 'jane@school.example');
        $this->assertSame('pending', $connector->last_status());

        curl::mock_response(json_encode(['status' => 'active', 'message' => 'Welcome to Odea.']));
        $connector->connect('Jane Admin', 'jane@school.example');
        $this->assertSame('active', $connector->last_status());
    }

    /**
     * A report Odea did not accept says nothing about the site's status, so the
     * last accepted status stands — and a site Odea never accepted has none.
     *
     * Verifies ODEA-MOODLE-24.
     */
    public function test_odea_moodle_24_failed_report_leaves_the_last_status_untouched(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];
        $connector = new connector();

        curl::mock_response('not valid json');
        try {
            $connector->connect('Jane Admin', 'jane@school.example');
            $this->fail('Expected a moodle_exception.');
        } catch (moodle_exception $exception) {
            $this->assertTrue($connector->has_token());
            $this->assertSame('', $connector->last_status());
        }
        $this->assertDebuggingCalled();

        curl::mock_response(json_encode(['status' => 'active', 'message' => '']));
        $connector->connect('Jane Admin', 'jane@school.example');

        curl::mock_response('not valid json');
        try {
            $connector->connect('Jane Admin', 'jane@school.example');
            $this->fail('Expected a moodle_exception.');
        } catch (moodle_exception $exception) {
            $this->assertSame('active', $connector->last_status());
        }
        $this->assertDebuggingCalled();
    }

    /**
     * A site Odea cannot reach is refused before anything is set up on it: not
     * over HTTPS, in a subdirectory, or on a host that is not public. A site at
     * the root of a public HTTPS host connects.
     *
     * Verifies ODEA-MOODLE-49.
     */
    public function test_odea_moodle_49_connect_refuses_a_site_odea_cannot_reach_and_changes_nothing(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $connector = new connector();
        $refused = [
            'http://moodle.example.edu' => 'errornothttps',
            'https://example.edu/moodle' => 'errorsubdirectory',
            'https://localhost' => 'errorprivatehost',
            'https://192.168.1.20' => 'errorprivatehost',
        ];

        foreach ($refused as $wwwroot => $errorcode) {
            $CFG->wwwroot = $wwwroot;
            try {
                $connector->connect('Jane Admin', 'jane@school.example');
                $this->fail('Expected a moodle_exception for ' . $wwwroot);
            } catch (moodle_exception $exception) {
                $this->assertSame($errorcode, $exception->errorcode);
            }
            $this->assertFalse($connector->has_token());
            $this->assertFalse($DB->record_exists('user', ['username' => 'odea-service']));
        }

        $CFG->wwwroot = 'https://moodle.example.edu';
        curl::mock_response(json_encode(['status' => 'pending', 'message' => '']));
        $this->assertSame('pending', $connector->connect('Jane Admin', 'jane@school.example')->status);
    }

    /**
     * Check status stores what Odea answers now, and is not a new connection:
     * it creates nothing on the site and logs no connect.
     *
     * Verifies ODEA-MOODLE-50.
     */
    public function test_odea_moodle_50_check_status_stores_what_odea_answers(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];
        $connector = new connector();
        curl::mock_response(json_encode(['status' => 'pending', 'message' => '']));
        $connector->connect('Jane Admin', 'jane@school.example');
        $tokens = $DB->count_records('external_tokens');
        $tools = $DB->count_records('lti_types');

        curl::mock_response(json_encode(['status' => 'active', 'message' => '']));
        $sink = $this->redirectEvents();
        $result = $connector->check_status();
        $events = $sink->get_events();
        $sink->close();

        $this->assertSame('active', $result->status);
        $this->assertSame('active', $connector->last_status());
        $this->assertSame($tokens, $DB->count_records('external_tokens'));
        $this->assertSame($tools, $DB->count_records('lti_types'));
        $this->assertCount(0, array_filter($events, fn ($event): bool => $event instanceof site_connected));
    }

    /**
     * When the tool an earlier Connect registered is gone, Check status sends
     * nothing, forgets the stored status and asks to connect again.
     *
     * Verifies ODEA-MOODLE-51.
     */
    public function test_odea_moodle_51_check_status_on_a_site_no_longer_set_up_asks_to_connect_again(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];
        $connector = new connector();
        curl::mock_response(json_encode(['status' => 'pending', 'message' => '']));
        $connector->connect('Jane Admin', 'jane@school.example');
        $DB->delete_records('lti_types');

        try {
            $connector->check_status();
            $this->fail('Expected a moodle_exception.');
        } catch (moodle_exception $exception) {
            $this->assertSame('errornotprovisioned', $exception->errorcode);
        }
        $this->assertSame('', $connector->last_status());
    }

    /**
     * With the External tool activity disabled, teachers could not add Odea,
     * so Connect stops before it sets anything up.
     *
     * Verifies ODEA-MOODLE-54.
     */
    public function test_odea_moodle_54_connect_refuses_a_site_without_the_external_tool_activity(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];
        \core\plugininfo\mod::enable_plugin('lti', 0);
        $connector = new connector();

        try {
            $connector->connect('Jane Admin', 'jane@school.example');
            $this->fail('Expected a moodle_exception.');
        } catch (moodle_exception $exception) {
            $this->assertSame('errorltidisabled', $exception->errorcode);
        }
        $this->assertFalse($connector->has_token());
    }

    /**
     * The page says when Odea last answered: never before the first accepted
     * report, and at the time of each one after.
     *
     * Verifies ODEA-MOODLE-57.
     */
    public function test_odea_moodle_57_connect_and_check_status_record_when_odea_answered(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->forced_plugin_settings['local_odea'] = ['baseurl' => 'https://backend.odea.example'];
        $connector = new connector();
        $this->assertSame(0, $connector->last_status_time());

        $before = time();
        curl::mock_response(json_encode(['status' => 'pending', 'message' => '']));
        $connector->connect('Jane Admin', 'jane@school.example');
        $this->assertGreaterThanOrEqual($before, $connector->last_status_time());

        set_config('statustime', 1, 'local_odea');
        curl::mock_response(json_encode(['status' => 'pending', 'message' => '']));
        $connector->check_status();
        $this->assertGreaterThanOrEqual($before, $connector->last_status_time());
    }
}
