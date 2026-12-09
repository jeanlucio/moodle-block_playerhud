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

namespace block_playerhud\external;

use block_playerhud\game;
use core_external\external_api;

/**
 * Tests for the web service that records a student's answer to the notice that classmates see them.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\external\answer_ranking_notice
 */
final class answer_ranking_notice_test extends \advanced_testcase {
    /** @var \stdClass Course of the block. */
    private \stdClass $course;

    /** @var int Block instance ID. */
    private int $instanceid;

    #[\Override]
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();
        $this->course = $this->getDataGenerator()->create_course();
        $this->instanceid = (int) $DB->insert_record('block_instances', (object) [
            'blockname' => 'playerhud',
            'parentcontextid' => \context_course::instance($this->course->id)->id,
            'showinsubcontexts' => 0,
            'pagetypepattern' => 'course-view-*',
            'subpagepattern' => null,
            'defaultregion' => 'side-pre',
            'defaultweight' => 0,
            'configdata' => base64_encode(serialize(new \stdClass())),
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Calls the web service as the current user.
     *
     * @param bool $leaveranking Whether the student leaves the ranking with the answer.
     * @return array The cleaned response.
     */
    private function call(bool $leaveranking): array {
        $result = answer_ranking_notice::execute($this->instanceid, $leaveranking);

        return external_api::clean_returnvalue(answer_ranking_notice::execute_returns(), $result);
    }

    /**
     * Turns the ranking off in the block.
     *
     * @return void
     */
    private function turn_ranking_off(): void {
        global $DB;

        $DB->set_field(
            'block_instances',
            'configdata',
            base64_encode(serialize((object) ['enable_ranking' => 0])),
            ['id' => $this->instanceid]
        );
    }

    /**
     * "Got it" records the answer without touching the ranking: a student who left it before stays out of it.
     *
     * @return void
     */
    public function test_got_it_records_the_answer_and_keeps_the_ranking_choice(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        game::toggle_ranking_visibility($this->instanceid, (int) $student->id, false);

        $this->assertTrue($this->call(false)['success']);

        $player = game::get_player($this->instanceid, (int) $student->id);
        $this->assertSame(0, (int) $player->ranking_visibility, 'still out of the ranking');
        $this->assertSame(game::MILESTONE_RANKING, (int) $player->milestones & game::MILESTONE_RANKING);
    }

    /**
     * Leaving the ranking with the answer hides the calling student only, and records the answer.
     *
     * @return void
     */
    public function test_leaving_hides_only_the_calling_student(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);

        $this->call(true);

        $player = game::get_player($this->instanceid, (int) $student->id);
        $this->assertSame(0, (int) $player->ranking_visibility);
        $this->assertSame(game::MILESTONE_RANKING, (int) $player->milestones & game::MILESTONE_RANKING);
        $other = game::get_player($this->instanceid, (int) $other->id);
        $this->assertSame(1, (int) $other->ranking_visibility);
        $this->assertSame(0, (int) $other->milestones & game::MILESTONE_RANKING);
    }

    /**
     * Someone who is not in the course cannot use it.
     *
     * @return void
     */
    public function test_refuses_outsiders(): void {
        $this->setUser($this->getDataGenerator()->create_user());

        $this->expectException(\require_login_exception::class);
        $this->call(false);
    }

    /**
     * With the ranking off the notice speaks of the profile alone, so "Got it" is still accepted.
     *
     * @return void
     */
    public function test_got_it_works_with_the_ranking_off(): void {
        $this->turn_ranking_off();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);

        $this->assertTrue($this->call(false)['success']);
        $player = game::get_player($this->instanceid, (int) $student->id);
        $this->assertSame(game::MILESTONE_RANKING, (int) $player->milestones & game::MILESTONE_RANKING);
    }

    /**
     * Leaving the ranking is refused while the teacher has the ranking off.
     *
     * @return void
     */
    public function test_leaving_is_refused_with_the_ranking_off(): void {
        $this->turn_ranking_off();
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'student'));

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error_feature_disabled', 'block_playerhud'));
        $this->call(true);
    }
}
