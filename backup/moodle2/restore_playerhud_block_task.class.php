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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/blocks/playerhud/backup/moodle2/restore_playerhud_stepslib.php');
require_once($CFG->dirroot . '/blocks/playerhud/backup/moodle2/restore_playerhud_help_decode_content.class.php');

/**
 * Restore task for the PlayerHUD block.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_playerhud_block_task extends restore_block_task {
    /**
     * Define the settings for this restore task.
     */
    protected function define_my_settings() {
        // No special settings.
    }

    /**
     * Define the steps for this restore task.
     */
    protected function define_my_steps() {
        // Add the step that reads the XML and writes to the DB.
        $this->add_step(new restore_playerhud_block_structure_step('playerhud_structure', 'playerhud.xml'));
    }

    /**
     * Get the file areas handled generically.
     *
     * None: every image area here is keyed by the id of the item or class it belongs to, so the
     * generic step (which cannot remap item ids) would restore each file a second time under its
     * old id. They are annotated and restored by the structure steps instead, with the mapping.
     *
     * @return array An empty array.
     */
    public function get_fileareas() {
        return [];
    }

    /**
     * Define the configdata attributes that need processing.
     *
     * @return array
     */
    public function get_configdata_encoded_attributes() {
        return [];
    }

    /**
     * Define the decode contents: every text the backup may have written with encoded links to this site.
     *
     * @return array
     */
    public static function define_decode_contents() {
        return [
            new restore_decode_content('block_playerhud_items', ['description'], 'playerhud_item'),
            new restore_decode_content('block_playerhud_quests', ['description'], 'playerhud_quest'),
            new restore_decode_content('block_playerhud_classes', ['description'], 'playerhud_class'),
            new restore_decode_content('block_playerhud_chapters', ['intro_text'], 'playerhud_chapter'),
            new restore_decode_content('block_playerhud_story_nodes', ['content'], 'playerhud_node'),
            new restore_playerhud_help_decode_content('block_instances', 'configdata', 'block_instance'),
        ];
    }

    /**
     * Define the decode rules.
     *
     * @return array
     */
    public static function define_decode_rules() {
        return [];
    }
}
