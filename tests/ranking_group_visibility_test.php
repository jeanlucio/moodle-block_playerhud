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
 * Tests for the group visibility setting in the ranking.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud;

use advanced_testcase;

/**
 * The ranking tells a student about a group only what the visibility of that group lets them know.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\game
 */
final class ranking_group_visibility_test extends advanced_testcase {
    /** @var \stdClass Course with the block. */
    private \stdClass $course;

    /** @var int Block instance ID. */
    private int $instanceid;

    /** @var \stdClass Student who looks at the ranking. */
    private \stdClass $viewer;

    /** @var \stdClass Classmate ahead of the viewer. */
    private \stdClass $mate;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $context = \context_course::instance($this->course->id);
        $this->instanceid = (int) $generator->create_block('playerhud', ['parentcontextid' => $context->id])->id;
        $this->viewer = $this->create_player(10);
        $this->mate = $this->create_player(50);
        $this->setUser($this->viewer);
    }

    /**
     * Creates a student listed in the ranking.
     *
     * @param int $xp Current XP.
     * @return \stdClass
     */
    private function create_player(int $xp): \stdClass {
        global $DB;

        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $DB->insert_record('block_playerhud_user', [
            'blockinstanceid' => $this->instanceid, 'userid' => $student->id, 'currentxp' => $xp,
            'ranking_visibility' => 1, 'enable_gamification' => 1, 'milestones' => game::MILESTONE_RANKING,
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        return $student;
    }

    /**
     * Creates a group of the course.
     *
     * @param string $name Group name.
     * @param int $visibility One of the GROUPS_VISIBILITY_* constants.
     * @param \stdClass[] $members Members.
     * @return void
     */
    private function create_group(string $name, int $visibility, array $members): void {
        $generator = $this->getDataGenerator();
        $group = $generator->create_group([
            'courseid' => $this->course->id, 'name' => $name, 'visibility' => $visibility,
            'participation' => (int) in_array($visibility, [GROUPS_VISIBILITY_ALL, GROUPS_VISIBILITY_MEMBERS]),
        ]);
        foreach ($members as $member) {
            $generator->create_group_member(['groupid' => $group->id, 'userid' => $member->id]);
        }
    }

    /**
     * Creates one group of each visibility with both students, and a members-only group without the viewer.
     *
     * @return void
     */
    private function create_all_groups(): void {
        $both = [$this->viewer, $this->mate];
        $this->create_group('All', GROUPS_VISIBILITY_ALL, $both);
        $this->create_group('Members', GROUPS_VISIBILITY_MEMBERS, $both);
        $this->create_group('Own', GROUPS_VISIBILITY_OWN, $both);
        $this->create_group('Hidden', GROUPS_VISIBILITY_NONE, $both);
        $this->create_group('Outsiders', GROUPS_VISIBILITY_MEMBERS, [$this->mate]);
    }

    /**
     * Group names by student and the names in the group ranking, as someone sees them.
     *
     * @param \stdClass $user Who looks.
     * @param bool $isteacher Whether they manage the block.
     * @return array
     */
    private function ranking_for(\stdClass $user, bool $isteacher = false): array {
        $this->setUser($user);
        $board = game::get_leaderboard($this->instanceid, (int) $user->id, $isteacher);
        $names = [];
        foreach ($board['individual'] as $entry) {
            $groups = array_column($entry->groups, 'name');
            $this->assertSame($groups === [] ? '-' : implode(', ', $groups), $entry->group_name);
            sort($groups);
            $names[(int) $entry->userid] = $groups;
        }
        $ranked = array_column($board['groups'], 'name');
        sort($ranked);

        return [$names, $ranked];
    }

    /**
     * A student sees a classmate's group only when the group lets them, and nobody's hidden group, their own
     * included. The teacher sees them all.
     *
     * @return void
     */
    public function test_group_names_follow_the_visibility_of_the_group(): void {
        $this->create_all_groups();

        [$names] = $this->ranking_for($this->viewer);
        $this->assertSame(['All', 'Members', 'Own'], $names[$this->viewer->id]);
        $this->assertSame(['All', 'Members'], $names[$this->mate->id]);

        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        [$names] = $this->ranking_for($teacher, true);
        $this->assertSame(['All', 'Hidden', 'Members', 'Own'], $names[$this->viewer->id]);
        $this->assertSame(['All', 'Hidden', 'Members', 'Outsiders', 'Own'], $names[$this->mate->id]);
    }

    /**
     * The group ranking leaves out the groups whose members the student may not know: the member count and the
     * average would speak of them.
     *
     * @return void
     */
    public function test_group_ranking_leaves_out_groups_with_private_membership(): void {
        $this->create_all_groups();

        [, $ranked] = $this->ranking_for($this->viewer);
        $this->assertSame(['All', 'Members'], $ranked);

        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        [, $ranked] = $this->ranking_for($teacher, true);
        $this->assertSame(['All', 'Hidden', 'Members', 'Outsiders', 'Own'], $ranked);
    }

    /**
     * Group in common under separate groups, and whether it brings the classmate into the ranking.
     *
     * @return array[]
     */
    public static function common_group_provider(): array {
        return [
            'visible to all' => [GROUPS_VISIBILITY_ALL, true],
            'visible to members' => [GROUPS_VISIBILITY_MEMBERS, true],
            'each sees only their own membership' => [GROUPS_VISIBILITY_OWN, false],
            'hidden' => [GROUPS_VISIBILITY_NONE, false],
        ];
    }

    /**
     * Under separate groups, a classmate met only in a group with private membership is not listed and does not
     * count in the position shown in the block: either would reveal who is in the group.
     *
     * @dataProvider common_group_provider
     * @param int $visibility Visibility of the group in common.
     * @param bool $listed Whether the classmate is listed.
     * @return void
     */
    public function test_separate_groups_do_not_reveal_a_private_membership(int $visibility, bool $listed): void {
        global $DB;

        $DB->set_field('course', 'groupmode', SEPARATEGROUPS, ['id' => $this->course->id]);
        rebuild_course_cache($this->course->id, true);
        $this->create_group('Common', $visibility, [$this->viewer, $this->mate]);

        [$names] = $this->ranking_for($this->viewer);
        $this->assertArrayHasKey($this->viewer->id, $names);
        $this->assertSame($listed, isset($names[$this->mate->id]));
        $this->assertSame($listed ? 2 : 1, game::get_user_rank($this->instanceid, (int) $this->viewer->id, 10));
    }
}
