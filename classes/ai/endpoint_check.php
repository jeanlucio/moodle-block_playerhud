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
 * Checks an OpenAI-compatible endpoint outside any block instance.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\ai;

/**
 * Applies the request rule to an endpoint when it is saved, where there is no block instance to build a
 * generator for: the site settings.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class endpoint_check {
    use endpoint_rules;

    /**
     * Explains why an endpoint cannot be saved, or returns '' when it can.
     *
     * @param string $typed The endpoint as typed.
     * @return string The lang string key that explains the refusal; empty when the value is fine or empty.
     */
    public function problem(string $typed): string {
        $typed = trim($typed);
        if ($typed === '') {
            return '';
        }
        $url = clean_param($typed, PARAM_URL);
        if ($url === '') {
            return 'ai_keys_endpoint_unreadable';
        }

        return $this->is_safe_url($url) ? '' : 'ai_keys_endpoint_refused';
    }
}
