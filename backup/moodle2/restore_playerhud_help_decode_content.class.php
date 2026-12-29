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
 * Decodes the links of the custom help text, kept inside the serialised block configuration.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_playerhud_help_decode_content extends restore_decode_content {
    /** @var stdClass Configuration of the block being processed. */
    protected $config;

    #[\Override]
    protected function get_iterator() {
        global $DB;

        $sql = "SELECT t.id, t.configdata
                  FROM {block_instances} t
                  JOIN {backup_ids_temp} b ON b.newitemid = t.id
                 WHERE b.backupid = :restoreid
                       AND b.itemname = :mapping
                       AND t.blockname = :blockname";
        return $DB->get_recordset_sql($sql, [
            'restoreid' => $this->restoreid,
            'mapping'   => $this->mapping,
            'blockname' => 'playerhud',
        ]);
    }

    #[\Override]
    protected function preprocess_field($field) {
        $this->config = \block_playerhud\utils::get_block_config((object) ['configdata' => $field]);
        return \block_playerhud\utils::get_help_text($this->config);
    }

    #[\Override]
    protected function postprocess_field($field) {
        \block_playerhud\utils::set_help_text($this->config, $field);
        return base64_encode(serialize($this->config));
    }
}
