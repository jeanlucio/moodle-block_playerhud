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
 * Admin setting for the site's OpenAI-compatible endpoint.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\admin;

use block_playerhud\ai\endpoint_check;

/**
 * A URL setting that refuses what a request would later refuse.
 *
 * Plain http, localhost, private networks and hosts that do not resolve are refused at request time to
 * prevent SSRF. Accepting them here would say "saved" and then drop the value on every request, leaving every
 * AI feature of the site down with no hint of the cause.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setting_endpoint extends \admin_setting_configtext {
    /**
     * Creates the setting as a URL field with no default.
     *
     * @param string $name Unique setting name, with its plugin prefix.
     * @param string $visiblename Localised label.
     * @param string $description Localised help.
     */
    public function __construct($name, $visiblename, $description) {
        parent::__construct($name, $visiblename, $description, '', PARAM_URL);
    }

    #[\Override]
    public function validate($data) {
        $valid = parent::validate($data);
        if ($valid !== true) {
            return $valid;
        }
        $problem = $this->check()->problem((string) $data);

        return $problem === '' ? true : get_string($problem, 'block_playerhud');
    }

    /**
     * Builds the check the value is validated against. A method so a test can avoid real DNS lookups.
     *
     * @return endpoint_check
     */
    protected function check(): endpoint_check {
        return new endpoint_check();
    }
}
