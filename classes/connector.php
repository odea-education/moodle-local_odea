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

use context_system;
use core\event\webservice_service_updated;
use core\event\webservice_token_created;
use core_external\util as external_util;
use curl;
use local_odea\event\site_connected;
use local_odea\event\site_connection_failed;
use moodle_exception;
use moodle_url;
use stdClass;

/**
 * Provisions everything Odea needs on this Moodle site and reports the
 * connection to the Odea backend.
 *
 * One call to {@see connector::connect()} performs, in order: check that Odea
 * can reach this site, enable web services + REST, enable the dedicated external service holding exactly the
 * read functions Odea calls, create the service account and its role,
 * mint a permanent token, register Odea as an Active LTI 1.3 tool, and
 * report the result to the Odea backend. Every step is idempotent,
 * so Reconnect is safe.
 *
 * @package    local_odea
 * @copyright  2026 Mouseion (https://mouseion.com)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class connector {
    /** @var string Origin of the Odea backend. */
    private const ODEA_BASE_URL = 'https://lti.odea.education';

    /** @var string Shortname of the dedicated external service. */
    private const SERVICE_SHORTNAME = 'local_odea';

    /** @var string Username of the dedicated service account. */
    private const SERVICE_USERNAME = 'odea-service';

    /** @var string Shortname of the role granting the service account read access. */
    private const ROLE_SHORTNAME = 'odeaws';

    /** @var string Plugin config key holding the status Odea last answered with. */
    private const STATUS_CONFIG = 'status';

    /** @var string Plugin config key holding when Odea last answered, as a Unix time. */
    private const STATUS_TIME_CONFIG = 'statustime';

    /** @var string The status stored when Odea refuses the site outright. Odea itself never answers it. */
    public const STATUS_REFUSED = 'refused';

    /** @var string Plugin config key holding the id of the LTI tool this plugin created. */
    public const TOOL_CONFIG = 'toolid';

    /** @var string Plugin config key holding the id of the role this plugin created. */
    public const ROLE_CONFIG = 'roleid';

    /** @var string Plugin config key set when this plugin switched web services on. */
    public const ENABLED_WEBSERVICES_CONFIG = 'enabledwebservices';

    /** @var string Plugin config key set when this plugin added REST to the enabled protocols. */
    public const ENABLED_REST_CONFIG = 'enabledrest';

    /** @var string Plugin config key set when this plugin enabled web services authentication. */
    public const ENABLED_AUTH_CONFIG = 'enabledauth';

    /** @var int Seconds to wait for the Odea backend to answer the install report. */
    private const REPORT_TIMEOUT_SECONDS = 10;

    /** @var int Seconds to wait for the TCP connection to the Odea backend. */
    private const REPORT_CONNECT_TIMEOUT_SECONDS = 5;

    /**
     * Capabilities the service account needs for the service's six functions
     * (db/services.php), allowed at system context through the plugin's role.
     * All are read-only. tests/service_account_capabilities_test.php calls the
     * six functions as this account and fails if one is missing.
     *
     * @var string[]
     */
    private const ROLE_CAPABILITIES = [
        // REST is the only protocol this plugin enables.
        'webservice/rest:use',
        // Lets a service account that is never enrolled pass require_login()
        // for every course (lib/accesslib.php::is_viewing()) — without it,
        // every one of the six calls below is rejected outright.
        'moodle/course:view',
        // Includes courses Odea has not published yet in course/get_contents
        // and course/get_courses_by_field (both otherwise skip them).
        'moodle/course:viewhiddencourses',
        // Hard-required by enrol_get_enrolled_users; it throws
        // required_capability_exception without it.
        'moodle/course:viewparticipants',
        // Exposes an enrolled user's email in enrol_get_enrolled_users when
        // their own maildisplay setting would otherwise hide it — the Odea
        // backend requires an email for every user.
        'moodle/course:useremail',
        // Hard-required by user_get_user_details (called with no course, from
        // core_user_get_users_by_field): without it every user is skipped.
        'moodle/user:viewdetails',
        // Without it, enrol_get_enrolled_users returns an empty array for any
        // course using separate groups mode, since the service account is a
        // member of none.
        'moodle/site:accessallgroups',
    ];

    /**
     * Runs the whole connection flow.
     *
     * @param string $contactname Name of the administrator running the install.
     * @param string $contactemail Work email of that administrator.
     * @return connect_result What the Odea backend answered.
     */
    public function connect(string $contactname, string $contactemail): connect_result {
        try {
            $this->require_connectable_site();
            $site = $this->provision_site();
            $result = $this->report_to_odea($site, [
                'contact_name' => $contactname,
                'contact_email' => $contactemail,
            ]);
        } catch (moodle_exception $exception) {
            site_connection_failed::create([
                'context' => context_system::instance(),
                'other' => ['reason' => $exception->getMessage()],
            ])->trigger();
            throw $exception;
        }

        $this->store_status($result->status);
        site_connected::create([
            'context' => context_system::instance(),
            'other' => ['status' => $result->status],
        ])->trigger();
        return $result;
    }

    /**
     * Asks Odea for this site's status again. Changes nothing on this site but
     * the stored status, and sends no contact details.
     *
     * @return connect_result What the Odea backend answered.
     */
    public function check_status(): connect_result {
        $site = $this->find_provisioned_site();
        if ($site === null) {
            // The page then offers the connect form again.
            unset_config(self::STATUS_CONFIG, 'local_odea');
            throw new moodle_exception('errornotprovisioned', 'local_odea');
        }
        try {
            $result = $this->report_to_odea($site, []);
        } catch (moodle_exception $exception) {
            if ($exception->errorcode === 'errorrefused') {
                // The site no longer waits for approval, so the page must stop saying it does.
                $this->store_status(self::STATUS_REFUSED);
            }
            throw $exception;
        }
        $this->store_status($result->status);
        return $result;
    }

    /**
     * When Odea last answered a report from this site.
     *
     * @return int A Unix time, 0 when Odea never answered or answered before this was recorded.
     */
    public function last_status_time(): int {
        return (int) get_config('local_odea', self::STATUS_TIME_CONFIG);
    }

    /**
     * The status Odea answered with the last time it accepted this site's report.
     *
     * @return string "active", "pending", "refused", or "" when Odea never accepted a report.
     */
    public function last_status(): string {
        return (string) get_config('local_odea', self::STATUS_CONFIG);
    }

    /**
     * Every local provisioning step, without the report to Odea:
     * web services + REST, the dedicated service and account, the permanent
     * token, and the Active LTI tool. Idempotent — running it again returns
     * the same credentials and creates nothing new.
     *
     * @return provisioned_site What the install report will carry.
     */
    public function provision_site(): provisioned_site {
        $this->enable_webservices();
        $service = $this->enable_service();
        $serviceuser = $this->ensure_service_user();
        self::enable_webservice_auth();
        $this->ensure_role($serviceuser);
        self::authorise_service_user((int) $service->id, (int) $serviceuser->id);
        $token = $this->ensure_token($service, $serviceuser);
        $toolid = $this->ensure_lti_tool();

        return new provisioned_site($token, $this->lti_client_id($toolid), (string) $toolid);
    }

    /**
     * Lets the service account, and nobody else, call the service. The service is
     * restricted to authorised users, so without this its own token is refused.
     *
     * @param int $serviceid The external_services id.
     * @param int $userid The service account's id.
     */
    public static function authorise_service_user(int $serviceid, int $userid): void {
        global $CFG, $DB;
        $authorisation = ['externalserviceid' => $serviceid, 'userid' => $userid];
        if ($DB->record_exists('external_services_users', $authorisation)) {
            return;
        }
        require_once($CFG->dirroot . '/webservice/lib.php');
        (new \webservice())->add_ws_authorised_user((object) $authorisation);
    }

    /**
     * Enables web services authentication, which the service account uses. Moodle refuses
     * the token of an account whose authentication method is disabled. Remembered, so
     * uninstalling can switch it off again.
     */
    public static function enable_webservice_auth(): void {
        if (in_array('webservice', get_enabled_auth_plugins(), true)) {
            return;
        }
        \core\plugininfo\auth::enable_plugin('webservice', 1);
        set_config(self::ENABLED_AUTH_CONFIG, 1, 'local_odea');
    }

    /**
     * Whether the connect flow ran on this site before, whether or not Odea
     * accepted its report.
     *
     * @return bool
     */
    public function has_token(): bool {
        global $DB;
        $serviceid = $DB->get_field(
            'external_services',
            'id',
            ['shortname' => self::SERVICE_SHORTNAME],
            MUST_EXIST
        );
        return $DB->record_exists('external_tokens', ['externalserviceid' => $serviceid]);
    }

    /**
     * Host of the Odea backend, with its port when the URL names one. Moodle
     * matches a tool's domain against its launch URL up to the first slash.
     *
     * @return string "" when the configured backend URL has no host.
     */
    public function tool_domain(): string {
        $base = $this->odea_base_url();
        $port = parse_url($base, PHP_URL_PORT);
        return (string) parse_url($base, PHP_URL_HOST) . ($port ? ':' . $port : '');
    }

    /**
     * Stops before anything changes on a site Odea cannot reach: Odea fetches the
     * site's LTI configuration and calls its web service at the root of a public
     * HTTPS host.
     */
    private function require_connectable_site(): void {
        global $CFG;
        // Teachers add Odea as an External tool activity. With that module off they could not.
        if (!array_key_exists('lti', \core\plugininfo\mod::get_enabled_plugins())) {
            throw new moodle_exception('errorltidisabled', 'local_odea');
        }
        // Odea's own development and tests connect local sites to a local backend.
        if (isset($CFG->forced_plugin_settings['local_odea']['baseurl'])) {
            return;
        }
        $host = (string) parse_url($CFG->wwwroot, PHP_URL_HOST);
        if (parse_url($CFG->wwwroot, PHP_URL_SCHEME) !== 'https') {
            throw new moodle_exception('errornothttps', 'local_odea', '', $CFG->wwwroot);
        }
        if (trim((string) parse_url($CFG->wwwroot, PHP_URL_PATH), '/') !== '') {
            throw new moodle_exception('errorsubdirectory', 'local_odea', '', $CFG->wwwroot);
        }
        if ($host === 'localhost' || (filter_var($host, FILTER_VALIDATE_IP) !== false && !ip_is_public($host))) {
            throw new moodle_exception('errorprivatehost', 'local_odea', '', $CFG->wwwroot);
        }
    }

    /**
     * Stores what Odea answered, and when.
     *
     * @param string $status The status to show on the connect page.
     */
    private function store_status(string $status): void {
        set_config(self::STATUS_CONFIG, $status, 'local_odea');
        set_config(self::STATUS_TIME_CONFIG, time(), 'local_odea');
    }

    /**
     * What an earlier Connect left on this site, read without changing anything.
     *
     * @return provisioned_site|null Null when the token or the tool is gone.
     */
    private function find_provisioned_site(): ?provisioned_site {
        global $DB;
        $serviceid = $DB->get_field('external_services', 'id', ['shortname' => self::SERVICE_SHORTNAME]);
        if (!$serviceid) {
            return null;
        }
        $token = $DB->get_field('external_tokens', 'token', ['externalserviceid' => $serviceid], IGNORE_MULTIPLE);
        $toolid = $this->find_tool_id();
        if (!$token || !$toolid) {
            return null;
        }
        return new provisioned_site((string) $token, $this->lti_client_id($toolid), (string) $toolid);
    }

    /**
     * The Odea tool on this site: the one this plugin created, or else one an
     * administrator registered by hand for the same Odea backend.
     *
     * @return int The lti_types id, 0 when there is none.
     */
    private function find_tool_id(): int {
        global $DB;
        $created = (int) get_config('local_odea', self::TOOL_CONFIG);
        if ($created && $DB->record_exists('lti_types', ['id' => $created])) {
            return $created;
        }
        // The baseurl column is text and Moodle DML forbids equality on text —
        // tooldomain (varchar) identifies the same tool.
        return (int) $DB->get_field('lti_types', 'id', ['tooldomain' => $this->tool_domain()], IGNORE_MULTIPLE);
    }

    /**
     * Enables web services and the REST protocol site-wide. Each change is
     * written to the config changes report, which set_config() only does when asked,
     * and remembered, so uninstalling can undo what this plugin switched on.
     */
    private function enable_webservices(): void {
        global $CFG;
        if (empty($CFG->enablewebservices)) {
            set_config('enablewebservices', 1, null, true);
            set_config(self::ENABLED_WEBSERVICES_CONFIG, 1, 'local_odea');
        }
        $protocols = empty($CFG->webserviceprotocols) ? [] : explode(',', $CFG->webserviceprotocols);
        if (!in_array('rest', $protocols, true)) {
            $protocols[] = 'rest';
            set_config('webserviceprotocols', implode(',', $protocols), null, true);
            set_config(self::ENABLED_REST_CONFIG, 1, 'local_odea');
        }
    }

    /**
     * Enables the dedicated external service. Moodle installs it, disabled,
     * from db/services.php.
     *
     * @return stdClass The external_services record.
     */
    private function enable_service(): stdClass {
        global $CFG;
        require_once($CFG->dirroot . '/webservice/lib.php');
        $manager = new \webservice();

        $service = $manager->get_external_service_by_shortname(self::SERVICE_SHORTNAME, MUST_EXIST);
        if (!$service->enabled) {
            $service->enabled = 1;
            $manager->update_external_service($service);
            webservice_service_updated::create(['objectid' => $service->id])->trigger();
        }
        return $service;
    }

    /**
     * Creates the dedicated service account if it does not exist yet.
     *
     * @return stdClass The user record.
     */
    private function ensure_service_user(): stdClass {
        global $CFG, $DB;
        $existing = $DB->get_record('user', [
            'username' => self::SERVICE_USERNAME,
            'mnethostid' => $CFG->mnet_localhost_id,
            'deleted' => 0,
        ]);
        if ($existing) {
            return $existing;
        }

        require_once($CFG->dirroot . '/user/lib.php');
        $user = new stdClass();
        $user->username = self::SERVICE_USERNAME;
        $user->firstname = get_string('pluginname', 'local_odea');
        $user->lastname = get_string('serviceuserlastname', 'local_odea');
        $user->email = 'noreply-odea-service@' . parse_url($CFG->wwwroot, PHP_URL_HOST);
        $user->password = generate_password(24);
        // Refuses every login with a password. A token call does not go through it.
        $user->auth = 'webservice';
        $user->confirmed = 1;
        $user->mnethostid = $CFG->mnet_localhost_id;
        // Moodle 5.3 deprecated user_create_user(); 4.5 to 5.2 have no replacement.
        if ((int) $CFG->branch >= 503) {
            $userid = \core\user::create_user($user);
        } else {
            $userid = user_create_user($user);
        }
        return $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);
    }

    /**
     * Creates the role carrying the required capabilities and assigns it to
     * the service account at system context.
     *
     * @param stdClass $serviceuser The service account.
     */
    private function ensure_role(stdClass $serviceuser): void {
        global $DB;
        $context = context_system::instance();

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => self::ROLE_SHORTNAME]);
        if (!$roleid) {
            $roleid = create_role(
                get_string('rolename', 'local_odea'),
                self::ROLE_SHORTNAME,
                get_string('roledescription', 'local_odea')
            );
            set_role_contextlevels($roleid, [CONTEXT_SYSTEM]);
            set_config(self::ROLE_CONFIG, $roleid, 'local_odea');
        }
        foreach (self::ROLE_CAPABILITIES as $capability) {
            assign_capability($capability, CAP_ALLOW, $roleid, $context->id, true);
        }
        $context->mark_dirty();
        role_assign($roleid, (int) $serviceuser->id, $context->id);
    }

    /**
     * Mints (or reuses) the permanent web service token for the service account.
     *
     * @param stdClass $service The external service.
     * @param stdClass $serviceuser The service account.
     * @return string The token.
     */
    private function ensure_token(stdClass $service, stdClass $serviceuser): string {
        global $DB;
        $existing = $DB->get_record('external_tokens', [
            'externalserviceid' => $service->id,
            'userid' => $serviceuser->id,
        ]);
        if ($existing) {
            return $existing->token;
        }
        $token = external_util::generate_token(
            EXTERNAL_TOKEN_PERMANENT,
            $service,
            (int) $serviceuser->id,
            context_system::instance(),
            0,
            '',
            'Odea'
        );
        webservice_token_created::create([
            'objectid' => $DB->get_field('external_tokens', 'id', ['token' => $token], MUST_EXIST),
            'relateduserid' => $serviceuser->id,
            'other' => ['auto' => false],
        ])->trigger();
        return $token;
    }

    /**
     * Registers Odea as a site-wide, Active LTI 1.3 tool. Reuses the
     * existing tool if one already points at this Odea backend. Only a tool
     * created here is recorded as the plugin's own, so uninstalling leaves a
     * tool an administrator registered by hand.
     *
     * @return int The lti_types id (the deployment id in launches).
     */
    private function ensure_lti_tool(): int {
        global $CFG;
        require_once($CFG->dirroot . '/mod/lti/locallib.php');

        $existing = $this->find_tool_id();
        if ($existing) {
            return $existing;
        }

        $base = $this->odea_base_url();
        $launchurl = $base . '/lti/launch';

        $type = new stdClass();
        // CONFIGURED is what the admin UI calls Active: no pending review step.
        $type->state = LTI_TOOL_STATE_CONFIGURED;

        $config = new stdClass();
        $config->lti_typename = get_string('toolname', 'local_odea');
        $config->lti_description = get_string('tooldescription', 'local_odea');
        $config->lti_toolurl = $launchurl;
        $config->lti_tooldomain = $this->tool_domain();
        $config->lti_icon = (new moodle_url('/local/odea/pix/icon.svg'))->out(false);
        $config->lti_secureicon = $config->lti_icon;
        $config->lti_ltiversion = LTI_VERSION_1P3;
        $config->lti_keytype = LTI_JWK_KEYSET;
        $config->lti_publickeyset = $base . '/lti/jwks';
        $config->lti_initiatelogin = $base . '/lti/login';
        $config->lti_redirectionuris = $launchurl;
        $config->lti_coursevisible = LTI_COURSEVISIBLE_ACTIVITYCHOOSER;
        $config->lti_launchcontainer = LTI_LAUNCH_CONTAINER_WINDOW;
        $config->lti_contentitem = 0;
        $config->lti_sendname = 1;
        $config->lti_sendemailaddr = 1;
        $config->lti_acceptgrades = 0;

        $toolid = lti_add_type($type, $config);
        set_config(self::TOOL_CONFIG, $toolid, 'local_odea');
        return $toolid;
    }

    /**
     * The client id Moodle stored for the tool (auto-generated by
     * lti_prepare_type_for_save when the tool was created).
     *
     * @param int $toolid The lti_types id.
     * @return string
     */
    private function lti_client_id(int $toolid): string {
        global $DB;
        return (string) $DB->get_field('lti_types', 'clientid', ['id' => $toolid], MUST_EXIST);
    }

    /**
     * POSTs the install report to the Odea backend and interprets the
     * JSON answer.
     *
     * @param provisioned_site $site The credentials provisioning produced.
     * @param string[] $contact The contact_name and contact_email of the
     *     administrator connecting the site. Empty when only the status is asked for.
     * @return connect_result
     */
    private function report_to_odea(provisioned_site $site, array $contact): connect_result {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $endpoint = $this->odea_base_url() . '/lti/plugin/install';
        $curl = new curl();
        $curl->setHeader('Content-Type: application/json');
        $response = $curl->post($endpoint, json_encode([
            // The LTI issuer.
            'platform_url' => $CFG->wwwroot,
            'client_id' => $site->clientid,
            'deployment_id' => $site->toolid,
            'wstoken' => $site->wstoken,
            'plugin_version' => (string) get_config('local_odea', 'version'),
        ] + $contact), [
            'CURLOPT_TIMEOUT' => self::REPORT_TIMEOUT_SECONDS,
            'CURLOPT_CONNECTTIMEOUT' => self::REPORT_CONNECT_TIMEOUT_SECONDS,
        ]);
        // A request this site's own HTTP security blocks never runs and leaves no info.
        $httpcode = (int) ($curl->get_info()['http_code'] ?? 0);

        if ($httpcode === 0) {
            // The error is curl's or Moodle's own text, never the backend's.
            throw new moodle_exception('errorunreachable', 'local_odea', '', [
                'endpoint' => $endpoint,
                'error' => $curl->error,
            ]);
        }
        if ($httpcode >= 500) {
            throw new moodle_exception('errorunavailable', 'local_odea', '', $httpcode);
        }

        $decoded = json_decode((string) $response, true);
        if (!is_array($decoded) || !isset($decoded['status'])) {
            // The response body is the backend's own output, untrusted markup that must
            // never reach a page: keep it out of the exception message (which the caller
            // displays) and only ever put it in the developer log.
            debugging(
                'Odea install report at ' . $endpoint . ' returned an unparsable response '
                    . '(HTTP ' . $httpcode . '): ' . substr((string) $response, 0, 1000),
                DEBUG_DEVELOPER
            );
            throw new moodle_exception('errorgeneric', 'local_odea', '', 'HTTP ' . $httpcode);
        }
        if ($httpcode >= 400) {
            throw new moodle_exception(
                // A 409 is Odea's answer about the site itself, not about this request.
                $httpcode === 409 ? 'errorrefused' : 'errorgeneric',
                'local_odea',
                '',
                (string) ($decoded['message'] ?? ('HTTP ' . $httpcode))
            );
        }
        return new connect_result(
            (string) $decoded['status'],
            (string) ($decoded['message'] ?? '')
        );
    }

    /**
     * The Odea backend origin, without a trailing slash. Not a setting: nothing in
     * Moodle can change it. config.php can force another one, for Odea's own
     * development and tests.
     *
     * @return string
     */
    private function odea_base_url(): string {
        global $CFG;
        $forced = $CFG->forced_plugin_settings['local_odea']['baseurl'] ?? self::ODEA_BASE_URL;
        return rtrim((string) $forced, '/');
    }
}
