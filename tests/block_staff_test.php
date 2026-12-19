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

use block_playerhud\controller\export;

/**
 * Tests that a role given block/playerhud:manage only on the block counts as staff.
 *
 * The pages check the capability in the block context, so a non-editing teacher whose role is
 * allowed it there (a permission override on the block) manages the game. The rankings, the
 * reports and the export must leave that teacher out as they leave out a course teacher.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\game
 * @covers     \block_playerhud\controller\export
 */
final class block_staff_test extends \advanced_testcase {
    /**
     * A teacher allowed to manage only on the block is not ranked, reported or exported.
     *
     * @return void
     */
    public function test_block_override_counts_as_staff(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $instanceid = (int) $DB->insert_record('block_instances', (object) [
            'blockname' => 'playerhud',
            'parentcontextid' => \context_course::instance($course->id)->id,
            'showinsubcontexts' => 0,
            'pagetypepattern' => 'course-view-*',
            'subpagepattern' => null,
            'defaultregion' => 'side-pre',
            'defaultweight' => 0,
            'configdata' => base64_encode(serialize(new \stdClass())),
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $blockcontext = \context_block::instance($instanceid);

        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $monitor = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $teacherroleid = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        role_change_permission($teacherroleid, $blockcontext, 'block/playerhud:manage', CAP_ALLOW);
        $this->assertTrue(has_capability('block/playerhud:manage', $blockcontext, $monitor));

        $now = time();
        foreach ([$student->id => 50, $monitor->id => 100] as $userid => $xp) {
            $DB->insert_record('block_playerhud_user', (object) [
                'blockinstanceid' => $instanceid, 'userid' => $userid, 'currentxp' => $xp,
                'milestones' => game::MILESTONE_RANKING,
                'ranking_visibility' => 1, 'enable_gamification' => 1,
                'timecreated' => $now, 'timemodified' => $now,
            ]);
        }

        $this->assertContains((int) $monitor->id, game::manager_ids($instanceid));

        $ranking = game::get_leaderboard($instanceid, $student->id, false);
        $this->assertSame([(int) $student->id], array_map('intval', array_column($ranking['individual'], 'userid')));
        $this->assertSame(1, game::get_user_rank($instanceid, $student->id, 50));

        [$popsql, $popparams] = game::report_population_condition($instanceid, 'p');
        $reported = $DB->get_fieldset_sql(
            "SELECT p.userid FROM {block_playerhud_user} p WHERE p.blockinstanceid = :iid AND $popsql",
            ['iid' => $instanceid] + $popparams
        );
        $this->assertSame([(int) $student->id], array_map('intval', $reported));

        [, $rows] = (new export())->build_export($course->id, $instanceid);
        $this->assertCount(1, $rows);
    }
}
