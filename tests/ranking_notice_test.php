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

/**
 * Tests that a student is shown to classmates in the ranking only once they have XP and were told so.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\game
 * @covers     \block_playerhud
 */
final class ranking_notice_test extends \advanced_testcase {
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
     * Saves the block configuration.
     *
     * @param array $config Settings.
     * @return void
     */
    private function configure(array $config): void {
        global $DB;

        $DB->set_field('block_instances', 'configdata', base64_encode(serialize((object) $config)), ['id' => $this->instanceid]);
    }

    /**
     * Enrols a user and gives them a player row.
     *
     * @param string $firstname First name.
     * @param int $xp Current XP.
     * @param bool $told Whether they were told about the ranking.
     * @param string $role Course role.
     * @return \stdClass The user.
     */
    private function make_player(string $firstname, int $xp, bool $told, string $role = 'student'): \stdClass {
        global $DB;

        $user = $this->getDataGenerator()->create_and_enrol($this->course, $role, ['firstname' => $firstname]);
        $DB->insert_record('block_playerhud_user', (object) [
            'blockinstanceid' => $this->instanceid,
            'userid' => $user->id,
            'currentxp' => $xp,
            'enable_gamification' => 1,
            'ranking_visibility' => 1,
            'milestones' => $told ? game::MILESTONE_RANKING : 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        return $user;
    }

    /**
     * Creates an item worth some XP and a drop for it.
     *
     * @param int $xp XP of the item.
     * @return int The drop ID.
     */
    private function make_drop(int $xp): int {
        global $DB;

        $itemid = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Herb', 'xp' => $xp, 'image' => '', 'description' => '',
            'enabled' => 1, 'secret' => 0, 'timecreated' => time(), 'timemodified' => time(),
        ]);

        return (int) $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $this->instanceid, 'itemid' => $itemid, 'name' => 'Spot', 'maxusage' => 5, 'value' => 1,
            'respawntime' => 0, 'code' => utils::generate_drop_code($this->instanceid),
            'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    /**
     * Names of the rows a user sees in the individual ranking.
     *
     * @param int $userid Viewer.
     * @param bool $isteacher Whether the viewer is a teacher.
     * @return array Rank keyed by first name.
     */
    private function ranking_seen_by(int $userid, bool $isteacher = false): array {
        $rows = game::get_leaderboard($this->instanceid, $userid, $isteacher)['individual'];

        return array_column(array_map(static fn($row): array => [$row->firstname, $row->rank], $rows), 1, 0);
    }

    /**
     * The notice is due once a playing student has XP and stays due until they answer it (asking records nothing):
     * the ranking variant when they are in the ranking, the profile variant when the ranking is off or they left it.
     *
     * @return void
     */
    public function test_ranking_notice_is_due_until_the_student_answers(): void {
        $student = $this->make_player('Ana', 0, false);
        $player = game::get_player($this->instanceid, (int) $student->id);
        $config = new \stdClass();

        $this->assertSame('', game::ranking_notice_due($config, $player), 'no XP yet');

        $player->currentxp = 10;
        $player->enable_gamification = 0;
        $this->assertSame('', game::ranking_notice_due($config, $player), 'not playing');
        $player->enable_gamification = 1;

        $this->assertSame('profile', game::ranking_notice_due((object) ['enable_ranking' => 0], $player), 'ranking off');
        $player->ranking_visibility = 0;
        $this->assertSame('profile', game::ranking_notice_due($config, $player), 'already left the ranking');
        $player->ranking_visibility = 1;

        $this->assertSame('ranking', game::ranking_notice_due($config, $player));
        $stored = game::get_player($this->instanceid, (int) $student->id);
        $this->assertSame(0, (int) $stored->milestones & game::MILESTONE_RANKING, 'asking records nothing');

        game::mark_ranking_notice_seen($player);
        $stored = game::get_player($this->instanceid, (int) $student->id);
        $this->assertSame(game::MILESTONE_RANKING, (int) $stored->milestones & game::MILESTONE_RANKING);
        $stored->currentxp = 10;
        $this->assertSame('', game::ranking_notice_due($config, $stored), 'answered');
    }

    /**
     * Classmates do not see a student with no XP or who was not told yet; the student and the teacher still see
     * them, without a position and with a marker, and the positions count only the students classmates see.
     *
     * @return void
     */
    public function test_leaderboard_leaves_out_students_not_told_or_without_xp(): void {
        $told = $this->make_player('Told', 50, true);
        $untold = $this->make_player('Untold', 80, false);
        $this->make_player('Zero', 0, true);
        $teacher = $this->make_player('Teacher', 0, false, 'editingteacher');

        $this->assertSame(['Told' => 1], $this->ranking_seen_by((int) $told->id));
        $this->assertSame(['Untold' => '-', 'Told' => 1], $this->ranking_seen_by((int) $untold->id));
        $this->assertSame(['Untold' => '-', 'Told' => 1, 'Zero' => '-'], $this->ranking_seen_by((int) $teacher->id, true));

        $rows = game::get_leaderboard($this->instanceid, (int) $untold->id, false)['individual'];
        $this->assertTrue($rows[0]->is_unranked_marker);
        $this->assertFalse($rows[1]->is_unranked_marker);

        // The block's own position counts only the students classmates see.
        $this->assertSame(1, game::get_user_rank($this->instanceid, (int) $told->id, 50));
        $this->assertSame(2, game::get_user_rank($this->instanceid, (int) $this->make_player('Low', 10, true)->id, 10));

        game::mark_ranking_notice_seen(game::get_player($this->instanceid, (int) $untold->id));
        $this->assertSame(['Untold' => 1, 'Told' => 2, 'Low' => 3], $this->ranking_seen_by((int) $told->id));
        $this->assertSame(2, game::get_user_rank($this->instanceid, (int) $told->id, 50));
    }

    /**
     * The collection that brings a student's first XP tells them that classmates see them while the mascot is on,
     * until they answer (the profile variant when the ranking is off); the staff, or a student whose mascot is off
     * (the block tells them instead), are not told here.
     *
     * @return void
     */
    public function test_the_first_xp_collected_signals_the_ranking_notice(): void {
        $dropid = $this->make_drop(10);
        $student = $this->make_player('Ana', 0, false);

        $first = game::process_collection($this->instanceid, $dropid, (int) $student->id);
        $this->assertSame('ranking', $first['milestone']);
        $second = game::process_collection($this->instanceid, $dropid, (int) $student->id);
        $this->assertSame('ranking', $second['milestone'], 'due until the student answers');
        game::mark_ranking_notice_seen(game::get_player($this->instanceid, (int) $student->id));
        $third = game::process_collection($this->instanceid, $dropid, (int) $student->id);
        $this->assertSame('', $third['milestone']);

        $teacher = $this->make_player('Teacher', 0, false, 'editingteacher');
        $this->assertSame('', game::process_collection($this->instanceid, $dropid, (int) $teacher->id)['milestone']);

        $this->configure(['enable_ranking' => 0]);
        $noranking = $this->make_player('Caio', 0, false);
        $result = game::process_collection($this->instanceid, $dropid, (int) $noranking->id);
        $this->assertSame('profile', $result['milestone']);

        $this->configure(['enable_huddy' => 0]);
        $quiet = $this->make_player('Bia', 0, false);
        $this->assertSame('', game::process_collection($this->instanceid, $dropid, (int) $quiet->id)['milestone']);
        $player = game::get_player($this->instanceid, (int) $quiet->id);
        $this->assertSame(0, (int) $player->milestones & game::MILESTONE_RANKING, 'left for the block to tell');
    }

    /**
     * Renders the block for a user.
     *
     * @param \stdClass $user Viewer.
     * @return string The block HTML.
     */
    private function render_block(\stdClass $user): string {
        global $DB, $COURSE, $PAGE;

        $this->setUser($user);
        $COURSE = $this->course;
        $PAGE = new \moodle_page();
        $PAGE->set_course($this->course);
        $PAGE->set_url(new \moodle_url('/course/view.php', ['id' => $this->course->id]));
        $record = $DB->get_record('block_instances', ['id' => $this->instanceid], '*', MUST_EXIST);

        return (string) block_instance('playerhud', $record, $PAGE)->get_content()->text;
    }

    /**
     * With the mascot off the block itself tells the student, with links that answer it, until they answer; with
     * the mascot on the block asks the mascot to tell them; nothing is recorded by showing it, and a teacher is
     * never told.
     *
     * @return void
     */
    public function test_the_block_tells_the_student_until_they_answer(): void {
        global $PAGE;

        $this->configure(['enable_huddy' => 0]);
        $student = $this->make_player('Ana', 10, false);

        $html = $this->render_block($student);
        $this->assertStringContainsString('ph-ranking-notice', $html);
        $this->assertStringContainsString(s(get_string('ranking_notice_desc', 'block_playerhud')), $html);
        $this->assertStringContainsString('action=answer_ranking_notice&amp;leaveranking=1', $html);
        $this->assertStringContainsString('action=answer_ranking_notice&amp;leaveranking=0', $html);
        $this->assertStringContainsString('ph-ranking-notice', $this->render_block($student), 'not answered yet');
        game::mark_ranking_notice_seen(game::get_player($this->instanceid, (int) $student->id));
        $this->assertStringNotContainsString('ph-ranking-notice', $this->render_block($student), 'answered');

        // Out of the ranking, the notice speaks of the profile alone and offers no way out of the ranking.
        $hidden = $this->make_player('Duda', 10, false);
        game::toggle_ranking_visibility($this->instanceid, (int) $hidden->id, false);
        $html = $this->render_block($hidden);
        $this->assertStringContainsString(s(get_string('profile_notice_desc', 'block_playerhud')), $html);
        $this->assertStringNotContainsString('leaveranking=1', $html);

        $this->configure([]);
        $other = $this->make_player('Bia', 10, false);
        $this->assertStringNotContainsString('ph-ranking-notice', $this->render_block($other));
        $this->assertStringContainsString('"type":"ranking"', $PAGE->requires->get_end_code(), 'the mascot tells');
        $player = game::get_player($this->instanceid, (int) $other->id);
        $this->assertSame(0, (int) $player->milestones & game::MILESTONE_RANKING, 'showing records nothing');

        $teacher = $this->make_player('Teacher', 10, false, 'editingteacher');
        $this->render_block($teacher);
        $this->assertStringNotContainsString('"type":"ranking"', $PAGE->requires->get_end_code());
        $player = game::get_player($this->instanceid, (int) $teacher->id);
        $this->assertSame(0, (int) $player->milestones & game::MILESTONE_RANKING);
    }

    /**
     * The group ranking averages the same students the individual one shows: a student not told yet, one hidden or
     * paused, a teacher and a student whose enrolment is suspended stay out of the average and of the member count,
     * for classmates and for the teacher alike. A group left with nobody is not listed, or a group of one would
     * show the XP of a student who does not know they are seen.
     *
     * @return void
     */
    public function test_group_ranking_counts_only_the_students_classmates_see(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $viewer = $this->make_player('Viewer', 100, true);
        $teacher = $this->make_player('Teacher', 900, true, 'editingteacher');
        $suspended = $this->make_player('Suspended', 900, true);
        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $suspended->id]);
        $hidden = $this->make_player('Hidden', 900, true);
        game::toggle_ranking_visibility($this->instanceid, (int) $hidden->id, false);
        $paused = $this->make_player('Paused', 900, true);
        game::toggle_gamification($this->instanceid, (int) $paused->id, false);

        $mixed = $generator->create_group(['courseid' => $this->course->id]);
        foreach ([$viewer, $teacher, $suspended, $hidden, $paused, $this->make_player('Untold', 900, false)] as $user) {
            groups_add_member($mixed->id, $user->id);
        }
        $alone = $generator->create_group(['courseid' => $this->course->id]);
        $untold = $this->make_player('Alone', 377, false);
        groups_add_member($alone->id, $untold->id);

        foreach ([[$viewer, false], [$teacher, true]] as [$user, $isteacher]) {
            $groups = game::get_leaderboard($this->instanceid, (int) $user->id, $isteacher)['groups'];

            $this->assertSame([(int) $mixed->id], array_map('intval', array_column($groups, 'id')));
            $this->assertSame(100, (int) $groups[0]->average_xp);
            $this->assertSame(1, (int) $groups[0]->member_count);
        }

        game::mark_ranking_notice_seen(game::get_player($this->instanceid, (int) $untold->id));
        $groups = game::get_leaderboard($this->instanceid, (int) $viewer->id, false)['groups'];
        $this->assertSame([377, 100], array_map('intval', array_column($groups, 'average_xp')), 'told and stayed');
    }

    /**
     * The block tells the student their first quest is ready without moving the date the ranking breaks ties by.
     *
     * @return void
     */
    public function test_the_first_quest_notice_keeps_the_tie_breaker(): void {
        global $DB;

        $student = $this->make_player('Ana', 10, true);
        $conditions = ['blockinstanceid' => $this->instanceid, 'userid' => $student->id];
        $DB->set_field('block_playerhud_user', 'timemodified', 1000, $conditions);
        $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Start', 'description' => '', 'type' => quest::TYPE_XP_TOTAL,
            'requirement' => '5', 'reward_xp' => 10, 'reward_itemid' => 0, 'enabled' => 1, 'image_todo' => '',
            'image_done' => '', 'timecreated' => time(), 'timemodified' => time(),
        ]);

        $this->render_block($student);

        $player = $DB->get_record('block_playerhud_user', $conditions, '*', MUST_EXIST);
        $this->assertSame(game::MILESTONE_FIRSTQUEST, (int) $player->milestones & game::MILESTONE_FIRSTQUEST);
        $this->assertSame(1000, (int) $player->timemodified);
    }
}
