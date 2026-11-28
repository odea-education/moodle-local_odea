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
 * The Odea connect page: connects the site, and shows what Odea last answered.
 *
 * @package    local_odea
 * @copyright  2026 Mouseion (https://mouseion.com)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

admin_externalpage_setup('local_odea');
$PAGE->set_title(get_string('connectheading', 'local_odea'));

$connector = new \local_odea\connector();
$status = $connector->last_status();
$ispending = $status === 'pending';
$isprovisioned = $status !== '' || $connector->has_token();

if ($ispending && optional_param('checkstatus', false, PARAM_BOOL)) {
    require_sesskey();
    try {
        if ($connector->check_status()->status === 'pending') {
            \core\notification::info(get_string('checkedstillpending', 'local_odea'));
        }
    } catch (moodle_exception $exception) {
        \core\notification::error(s($exception->getMessage()));
    }
    redirect($PAGE->url);
}

$form = new \local_odea\form\connect_form(null, [
    'submitlabel' => get_string($isprovisioned ? 'reconnectbutton' : 'connectbutton', 'local_odea'),
]);
$form->set_data(['contactname' => fullname($USER), 'contactemail' => $USER->email]);

$contact = $form->get_data();
if ($contact) {
    try {
        $connector->connect(trim($contact->contactname), $contact->contactemail);
        $connected = true;
    } catch (moodle_exception $exception) {
        $connected = false;
        \core\notification::error(s($exception->getMessage()));
    }
    if ($connected) {
        // The page reads the stored status after the redirect, so a reload cannot connect twice.
        redirect($PAGE->url);
    }
    // A failed attempt stays on the form, with what was typed, and may have set the site up.
    $isprovisioned = $connector->has_token();
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('connectheading', 'local_odea'));

$statustime = $connector->last_status_time();

if ($ispending) {
    echo $OUTPUT->notification(
        get_string('statuspending', 'local_odea'),
        \core\output\notification::NOTIFY_INFO,
        false
    );
    // Asking again needs no contact details, so the form is not shown here.
    echo $OUTPUT->single_button(
        new moodle_url($PAGE->url, ['checkstatus' => 1]),
        get_string('checkstatusbutton', 'local_odea'),
        'post',
        ['type' => \core\output\single_button::BUTTON_PRIMARY]
    );
    if ($statustime) {
        echo html_writer::tag('p', get_string('statuschecked', 'local_odea', userdate($statustime)));
    }
} else {
    if ($status === 'active') {
        echo $OUTPUT->notification(
            get_string('statusactive', 'local_odea'),
            \core\output\notification::NOTIFY_SUCCESS,
            false
        );
    } else if ($status === \local_odea\connector::STATUS_REFUSED) {
        echo $OUTPUT->notification(
            get_string('statusrefused', 'local_odea'),
            \core\output\notification::NOTIFY_WARNING,
            false
        );
    } else if ($isprovisioned) {
        // Set up here, but Odea never confirmed it, or answered something this release does not know.
        echo $OUTPUT->notification(
            get_string('statusunknown', 'local_odea'),
            \core\output\notification::NOTIFY_WARNING,
            false
        );
    }

    if ($statustime && $status !== '') {
        echo html_writer::tag('p', get_string('statuschecked', 'local_odea', userdate($statustime)));
    }

    echo html_writer::tag('p', get_string('connectintro', 'local_odea'));
    echo html_writer::alist([
        get_string('connectstepwebservice', 'local_odea'),
        get_string('connectstepaccount', 'local_odea'),
        get_string('connectsteptool', 'local_odea'),
        get_string('connectstepreport', 'local_odea'),
    ]);
    echo html_writer::tag(
        'p',
        get_string('connectdocs', 'local_odea', 'https://github.com/odea-education/moodle-local_odea#readme')
    );

    $form->display();
}

echo $OUTPUT->footer();
