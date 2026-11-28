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
 * Event fired when an administrator deletes every saved personal AI key.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\event;

/**
 * Records who deleted the saved personal AI keys of the PlayerHUD, and for how many users.
 *
 * The 'other' payload carries the number of 'users' whose keys were deleted.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class personal_keys_purged extends \core\event\base {
    #[\Override]
    protected function init(): void {
        $this->data['crud']     = 'd';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * Returns the human-readable event name.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('event_personal_keys_purged', 'block_playerhud');
    }

    /**
     * Returns a description of what happened.
     *
     * @return string
     */
    public function get_description(): string {
        $users = $this->other['users'] ?? 0;
        return "The user with id '{$this->userid}' deleted the saved personal AI keys of {$users} users in the PlayerHUD.";
    }

    #[\Override]
    protected function validate_data(): void {
        parent::validate_data();
        if (!array_key_exists('users', $this->other ?? [])) {
            throw new \coding_exception("The 'users' value must be set in other.");
        }
    }

    #[\Override]
    public static function get_other_mapping(): bool {
        return false;
    }
}
