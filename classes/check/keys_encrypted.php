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
 * Security check: are the stored AI API keys encrypted?
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\check;

use core\check\result;
use block_playerhud\local\key_store;
use block_playerhud\local\secret;

/**
 * Reports AI API keys still stored in plain text, and keys that can no longer be decrypted.
 *
 * Neither stops the plugin working (a plain key is still used, an unreadable one is treated as no key),
 * so the result is a warning, never an error.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class keys_encrypted extends \core\check\check {
    /**
     * Returns the short name of the check.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('checkkeys_encrypted', 'block_playerhud');
    }

    /**
     * Links to the plugin settings, where the site keys are saved again.
     *
     * @return \action_link|null
     */
    public function get_action_link(): ?\action_link {
        return new \action_link(
            new \moodle_url('/admin/settings.php', ['section' => 'blocksettingplayerhud']),
            get_string('settings', 'moodle')
        );
    }

    /**
     * Counts the stored keys by how they are stored.
     *
     * @return result
     */
    public function get_result(): result {
        $report = key_store::storage_report();
        $plain = $report[secret::STATE_PLAIN];
        $unreadable = $report[secret::STATE_UNREADABLE];

        if ($plain > 0 || $unreadable > 0) {
            return new result(
                result::WARNING,
                get_string('check_keys_warning', 'block_playerhud', (object) ['plain' => $plain, 'unreadable' => $unreadable]),
                get_string('check_keys_warning_details', 'block_playerhud')
            );
        }
        if ($report[secret::STATE_SEALED] === 0) {
            return new result(result::OK, get_string('check_keys_none', 'block_playerhud'));
        }

        return new result(result::OK, get_string('check_keys_ok', 'block_playerhud'));
    }
}
