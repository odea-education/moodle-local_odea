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
 * English language strings for local_odea.
 *
 * @package    local_odea
 * @copyright  2026 Mouseion (https://mouseion.com)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['checkedstillpending'] = 'Odea has not approved this site yet.';
$string['checkstatusbutton'] = 'Check status';
$string['connectbutton'] = 'Connect to Odea';
$string['connectdocs'] = 'The <a href="{$a}">plugin documentation</a> lists every setting this changes and the data Odea reads.';
$string['connectheading'] = 'Connect this site to Odea';
$string['connectintro'] = 'Connecting sets up everything Odea needs on this site:';
$string['connectstepaccount'] = 'It creates a dedicated service account with a read-only role and a web service token.';
$string['connectstepreport'] = 'It sends the site address, the token and the contact below to Odea.';
$string['connectsteptool'] = 'It registers Odea as an LTI 1.3 tool, so teachers can add it to their courses.';
$string['connectstepwebservice'] = 'It enables web services and the REST protocol, which Odea reads courses through.';
$string['contactemail'] = 'Your work email';
$string['contactemail_help'] = 'Use your institutional address. Its domain tells Odea which email domains belong to your school and is used to contact you about this installation.';
$string['contactname'] = 'Your name';
$string['errorgeneric'] = 'The connection could not be completed: {$a}';
$string['errorltidisabled'] = 'The External tool activity is disabled on this site, so teachers could not add Odea to a course. Enable it under Site administration, Plugins, Activity modules, Manage activities, then connect. Nothing was changed.';
$string['errornothttps'] = 'Odea can only connect to a site served over HTTPS. This site is at {$a}. Nothing was changed.';
$string['errornotprovisioned'] = 'This site is no longer set up for Odea: the web service token or the Odea tool is gone. Connect the site again.';
$string['errorprivatehost'] = 'Odea cannot reach a site on localhost or a private network. This site is at {$a}. Nothing was changed.';
$string['errorrefused'] = 'Odea did not accept this site: {$a}';
$string['errorsubdirectory'] = 'Odea can only connect to a site at the root of its host, such as https://moodle.example.edu. This site is at {$a}. Nothing was changed.';
$string['errorunavailable'] = 'Odea is temporarily unavailable (HTTP {$a}). Try again in a few minutes. If it keeps failing, contact support@mouseion.com.';
$string['errorunreachable'] = 'This site could not reach Odea at {$a->endpoint} ({$a->error}). Try again in a few minutes. If it keeps failing, check that this server can make outgoing HTTPS requests and that the HTTP security settings of this site (Site administration, General, Security) do not block that address.';
$string['event_site_connected'] = 'Site connected to Odea';
$string['event_site_connection_failed'] = 'Connecting site to Odea failed';
$string['pluginname'] = 'Odea';
$string['privacy:metadata:odea'] = 'In order to register this site with Odea, identify the administrator responsible for it, and let Odea sync courses, the following data is sent to the Odea backend.';
$string['privacy:metadata:odea:contactemail'] = 'The work email address of the administrator who ran the connect flow, used to contact them about this installation.';
$string['privacy:metadata:odea:contactname'] = 'The name of the administrator who ran the connect flow, entered on the connect page.';
$string['privacy:metadata:odea:coursecontent'] = 'The sections, activities, resources and files of a course a teacher connects, read through the dedicated web service. They can contain personal data their authors put in them.';
$string['privacy:metadata:odea:platformurl'] = 'This site\'s root URL, used by Odea as the LTI issuer identifying this Moodle site.';
$string['privacy:metadata:odea:useremail'] = 'The email address of an enrolled user, read through the dedicated web service and sent on LTI launches, so Odea can sync courses and identify the launching user.';
$string['privacy:metadata:odea:userenrolments'] = 'Which courses a user is enrolled in, read through the dedicated web service so Odea can keep its copy of course membership in sync.';
$string['privacy:metadata:odea:userfullname'] = 'The full name of an enrolled user, read through the dedicated web service and sent on LTI launches, so Odea can sync courses and identify the launching user.';
$string['privacy:metadata:odea:userid'] = 'The Moodle id of a user and the id Moodle sends for them on LTI launches, so Odea can match the same person across syncs and launches.';
$string['privacy:metadata:odea:userprofile'] = 'Other profile fields Moodle\'s web service functions return with a user, such as the username, the profile picture address, the city and the country, depending on what this site lets the service account see.';
$string['privacy:metadata:odea:userroles'] = 'The roles a user holds in a course, read through the dedicated web service and sent on LTI launches, so Odea knows who teaches and who studies.';
$string['reconnectbutton'] = 'Reconnect';
$string['roledescription'] = 'Grants the Odea service account read access to courses, contents and enrolments over the web service API.';
$string['rolename'] = 'Odea web service';
$string['serviceuserlastname'] = 'service account';
$string['statusactive'] = 'Connected. Odea is active for your institution. Teachers can add Odea to their courses from the activity chooser.';
$string['statuschecked'] = 'Odea last answered on {$a}.';
$string['statuspending'] = 'Almost there. Everything is set up on this site, and Odea verifies your institution by hand, usually within a working day. Teachers can already add Odea to their courses, but it opens only after approval. We email you as soon as it is approved. You can also click Check status to see whether your institution has been approved.';
$string['statusrefused'] = 'Odea did not accept this site. Click Reconnect to see the reason, or contact support@mouseion.com.';
$string['statusunknown'] = 'This site is set up for Odea, but Odea has not confirmed the connection. Click Reconnect to finish connecting.';
$string['tooldescription'] = 'Students ask questions about this course and get answers from its own materials.';
$string['toolname'] = 'Odea';
