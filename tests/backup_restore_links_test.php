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

namespace block_playerhud;

use advanced_testcase;

/**
 * Links to the site written in the texts of the game must lead to the restored course.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \restore_playerhud_block_task
 * @covers     \restore_playerhud_help_decode_content
 * @covers     \restore_playerhud_block_structure_step
 * @covers     \backup_playerhud_block_structure_step
 * @covers     \block_playerhud\utils
 */
final class backup_restore_links_test extends advanced_testcase {
    /**
     * Ways the block configuration may hold the help text.
     *
     * @return array[]
     */
    public static function help_provider(): array {
        return [
            'editor value' => [true],
            'plain string' => [false],
        ];
    }

    /**
     * Every text with a link to an activity points at the restored activity after the restore.
     *
     * @dataProvider help_provider
     * @param bool $editor Whether the help text is an editor value.
     */
    public function test_links_point_at_the_restored_activity(bool $editor): void {
        global $CFG, $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $page = $generator->create_module('page', ['course' => $course->id]);
        $link = fn(int $cmid): string => '<p><a href="' . $CFG->wwwroot . '/mod/page/view.php?id=' . $cmid . '">Read</a></p>';
        $text = $link((int) $page->cmid);

        $config = (object) [
            'help_content' => $editor ? ['text' => $text, 'format' => FORMAT_HTML] : $text,
            'use_default_help' => 0,
            'max_levels' => 33,
        ];
        $instanceid = (int) $DB->insert_record('block_instances', (object) [
            'blockname' => 'playerhud',
            'parentcontextid' => \context_course::instance($course->id)->id,
            'showinsubcontexts' => 0,
            'pagetypepattern' => 'course-view-*',
            'defaultregion' => 'side-pre',
            'defaultweight' => 0,
            'configdata' => base64_encode(serialize($config)),
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $common = ['blockinstanceid' => $instanceid, 'timecreated' => time(), 'timemodified' => time()];
        $DB->insert_record('block_playerhud_items', $common + ['name' => 'Item', 'description' => $text]);
        $DB->insert_record('block_playerhud_quests', $common + [
            'name' => 'Quest', 'description' => $text, 'type' => quest::TYPE_LEVEL, 'requirement' => '1',
        ]);
        $DB->insert_record('block_playerhud_classes', $common + ['name' => 'Class', 'description' => $text]);
        $chapterid = $DB->insert_record('block_playerhud_chapters', $common + ['title' => 'Chapter', 'intro_text' => $text]);
        $DB->insert_record('block_playerhud_story_nodes', (object) [
            'chapterid' => $chapterid, 'content' => $text, 'is_start' => 1,
        ]);

        $newcourseid = $this->restore_into_new_course((int) $course->id);

        $cms = get_fast_modinfo($newcourseid)->get_instances_of('page');
        $expected = $link((int) reset($cms)->id);
        $this->assertNotSame($text, $expected);
        $block = $DB->get_record('block_instances', [
            'blockname' => 'playerhud',
            'parentcontextid' => \context_course::instance($newcourseid)->id,
        ], '*', MUST_EXIST);
        $keys = ['blockinstanceid' => $block->id];
        $this->assertSame($expected, $DB->get_field('block_playerhud_items', 'description', $keys));
        $this->assertSame($expected, $DB->get_field('block_playerhud_quests', 'description', $keys));
        $this->assertSame($expected, $DB->get_field('block_playerhud_classes', 'description', $keys));
        $chapter = $DB->get_record('block_playerhud_chapters', $keys, '*', MUST_EXIST);
        $this->assertSame($expected, $chapter->intro_text);
        $this->assertSame($expected, $DB->get_field('block_playerhud_story_nodes', 'content', ['chapterid' => $chapter->id]));

        // The help text follows the link and the rest of the configuration stays as it was.
        $config->help_content = $editor ? ['text' => $expected, 'format' => FORMAT_HTML] : $expected;
        $this->assertEquals($config, utils::get_block_config($block));

        // The original course is not touched.
        $original = utils::get_block_config($DB->get_record('block_instances', ['id' => $instanceid]));
        $this->assertSame($text, utils::get_help_text($original));
    }

    /**
     * Backs a course up and restores it as a new one.
     *
     * @param int $courseid Course to back up.
     * @return int Id of the new course.
     */
    private function restore_into_new_course(int $courseid): int {
        global $CFG;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $adminid = (int) get_admin()->id;
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $courseid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $adminid
        );
        $bc->execute_plan();
        $file = $bc->get_results()['backup_destination'];
        $bc->destroy();

        $newcourseid = (int) $this->getDataGenerator()->create_course()->id;
        $tempdir = \restore_controller::get_tempdir_name($newcourseid, $adminid);
        $file->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), make_backup_temp_directory($tempdir));
        $rc = new \restore_controller(
            $tempdir,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $adminid,
            \backup::TARGET_EXISTING_ADDING
        );
        $rc->execute_precheck();
        $rc->execute_plan();
        $rc->destroy();

        return $newcourseid;
    }
}
