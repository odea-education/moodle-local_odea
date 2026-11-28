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

namespace local_odea\event;

use moodle_url;

/**
 * Triggered when an administrator attempts to connect this site to
 * Odea and it fails: a step on this site failed, the backend could not be
 * reached, or it rejected the install report. Never carries the web service
 * token or any other credential.
 *
 * @package    local_odea
 * @copyright  2026 Mouseion (https://mouseion.com)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class site_connection_failed extends \core\event\base {
    /**
     * Sets the basic properties for the event.
     */
    protected function init(): void {
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * Returns localised event name.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('event_site_connection_failed', 'local_odea');
    }

    /**
     * Returns non-localised event description with id's for admin use only.
     *
     * @return string
     */
    public function get_description(): string {
        return "The user with id '{$this->userid}' tried to connect this site to Odea and it failed: "
            . "'{$this->other['reason']}'.";
    }

    /**
     * Refuses an event without the reason its description reads.
     */
    protected function validate_data(): void {
        parent::validate_data();
        if (!isset($this->other['reason'])) {
            throw new \coding_exception("The 'reason' value must be set in other.");
        }
    }

    /**
     * Nothing in other refers to a record a restore would have to remap.
     *
     * @return bool
     */
    public static function get_other_mapping(): bool {
        return false;
    }

    /**
     * Returns the connect page URL.
     *
     * @return moodle_url
     */
    public function get_url(): moodle_url {
        return new moodle_url('/local/odea/index.php');
    }
}
