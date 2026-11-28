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

namespace local_odea\form;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * The connect form: the contact Odea reaches about this installation.
 *
 * @package    local_odea
 * @copyright  2026 Mouseion (https://mouseion.com)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class connect_form extends \moodleform {
    /**
     * Defines the two contact fields and the submit button, labelled by the caller.
     */
    protected function definition(): void {
        $mform = $this->_form;

        $mform->addElement('text', 'contactname', get_string('contactname', 'local_odea'), ['maxlength' => 255]);
        $mform->setType('contactname', PARAM_TEXT);
        $mform->addRule('contactname', null, 'required', null, 'client');
        $mform->addRule('contactname', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');

        $mform->addElement('text', 'contactemail', get_string('contactemail', 'local_odea'), ['maxlength' => 320]);
        // An invalid address must come back to the form, where validation() names the problem.
        $mform->setType('contactemail', PARAM_RAW_TRIMMED);
        $mform->addRule('contactemail', null, 'required', null, 'client');
        $mform->addRule('contactemail', get_string('maximumchars', '', 320), 'maxlength', 320, 'client');
        $mform->addHelpButton('contactemail', 'contactemail', 'local_odea');

        $this->add_action_buttons(false, $this->_customdata['submitlabel']);
    }

    /**
     * Refuses a blank name and an address that is not an email address.
     *
     * @param array<string, mixed> $data The submitted values.
     * @param array<string, mixed> $files The submitted files, none here.
     * @return array<string, string> Error message by field name.
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        if (trim($data['contactname']) === '') {
            $errors['contactname'] = get_string('required');
        }
        if (!validate_email($data['contactemail'])) {
            $errors['contactemail'] = get_string('invalidemail');
        }
        return $errors;
    }
}
