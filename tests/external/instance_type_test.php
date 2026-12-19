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
 * Tests that the entry points refuse the id of a block that is not a PlayerHUD.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\external;

use block_playerhud\tests\external\external_base_testcase;
use block_playerhud\utils;

/**
 * Capabilities of the course reach every block of it, so the id of another block of the same course
 * passes the capability and course checks. Every entry point must refuse it before writing game data
 * under an id the plugin never cleans up.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\utils
 * @covers     \block_playerhud\external\collect_item
 * @covers     \block_playerhud\external\use_item
 * @covers     \block_playerhud\external\load_scene
 * @covers     \block_playerhud\external\answer_ranking_notice
 * @covers     \block_playerhud\external\wizard_list_runs
 */
final class instance_type_test extends external_base_testcase {
    /** @var int An HTML block in the same course. */
    private int $htmlid;

    /**
     * Adds an HTML block to the course of the PlayerHUD block.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->htmlid = (int) $this->getDataGenerator()->create_block('html', [
            'parentcontextid' => \context_course::instance($this->course->id)->id,
        ])->id;
    }

    /**
     * Asserts that a call fails on the lookup of a PlayerHUD block instance.
     *
     * @param callable $call The call.
     * @param string $name Name of the call, for the failure message.
     * @return void
     */
    private function assert_refused(callable $call, string $name): void {
        try {
            $call();
            $this->fail("$name accepted the id of an HTML block.");
        } catch (\dml_missing_record_exception $e) {
            $this->assertSame('block_instances', $e->tablename, $name);
        }
    }

    /**
     * The helper gives the context of a PlayerHUD block and refuses any other block.
     */
    public function test_get_block_context_refuses_another_block(): void {
        $this->assertSame($this->instanceid, (int) utils::get_block_context($this->instanceid)->instanceid);
        $this->assert_refused(fn() => utils::get_block_context($this->htmlid), 'get_block_context');
    }

    /**
     * The web services of a student refuse the id of another block of the course, and write nothing
     * under it.
     */
    public function test_student_web_services_refuse_another_block(): void {
        global $DB;

        $item = $this->create_item($this->instanceid, 'Gem', ['xp' => 10]);
        $courseid = (int) $this->course->id;
        $htmlid = $this->htmlid;
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));

        $this->assert_refused(fn() => collect_item::execute($htmlid, 1, $courseid), 'collect_item');
        $this->assert_refused(fn() => use_item::execute($htmlid, $courseid, (int) $item->id, 0), 'use_item');
        $this->assert_refused(fn() => load_scene::execute($htmlid, $courseid, 1), 'load_scene');
        $this->assert_refused(fn() => answer_ranking_notice::execute($htmlid), 'answer_ranking_notice');
        $this->assertSame(0, $DB->count_records('block_playerhud_user', ['blockinstanceid' => $htmlid]));
    }

    /**
     * The web services of a teacher refuse the id of another block of the course.
     */
    public function test_teacher_web_services_refuse_another_block(): void {
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher'));

        $this->assert_refused(
            fn() => wizard_list_runs::execute($this->htmlid, (int) $this->course->id),
            'wizard_list_runs'
        );
    }

    /**
     * No web service or controller builds the context of the received id without the type check,
     * and every page loads the instance filtered by the PlayerHUD block name.
     */
    public function test_entry_points_check_the_block_type(): void {
        global $CFG;

        $root = $CFG->dirroot . '/blocks/playerhud';
        $classes = array_merge(glob("$root/classes/external/*.php"), glob("$root/classes/controller/*.php"));
        $this->assertNotEmpty($classes);
        foreach ($classes as $file) {
            $this->assertStringNotContainsString(
                'context_block::instance(',
                file_get_contents($file),
                basename($file) . ' must use utils::get_block_context().'
            );
        }

        foreach (glob("$root/*.php") as $file) {
            $code = file_get_contents($file);
            preg_match_all("/get_record\('block_instances', \[([^\]]*)\]/", $code, $matches);
            foreach ($matches[1] as $conditions) {
                $this->assertStringContainsString(
                    "'blockname' => 'playerhud'",
                    $conditions,
                    basename($file) . ' must load only a PlayerHUD block instance.'
                );
            }
        }
    }
}
