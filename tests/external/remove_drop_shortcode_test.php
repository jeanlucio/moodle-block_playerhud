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
 * Tests for the remove_drop_shortcode web service.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\external;

use block_playerhud\tests\external\external_base_testcase;

/**
 * Tests for the remove_drop_shortcode web service.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\external\remove_drop_shortcode
 */
final class remove_drop_shortcode_test extends external_base_testcase {
    /**
     * Insert a drop for an item and return [dropid, code].
     *
     * @param int $itemid Target item ID.
     * @return array{0:int,1:string} Drop ID and its code.
     */
    private function create_drop(int $itemid): array {
        global $DB;
        $code = substr(md5(uniqid('', true)), 0, 12);
        $dropid = (int) $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $this->instanceid,
            'itemid'          => $itemid,
            'name'            => 'Test drop',
            'maxusage'        => 5,
            'respawntime'     => 0,
            'code'            => $code,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
        return [$dropid, $code];
    }

    /**
     * Success path: an existing shortcode is stripped from the content field.
     */
    public function test_remove_strips_existing_shortcode(): void {
        global $DB;

        $item        = $this->create_item($this->instanceid, 'Gem');
        [$dropid, $code] = $this->create_drop($item->id);

        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => '[PLAYERHUD_DROP code=' . $code . ']' . "\n" . 'Keep this body',
        ]);

        $result = remove_drop_shortcode::execute(
            $this->instanceid,
            $this->course->id,
            $dropid,
            $page->cmid,
            'content'
        );

        $this->assertTrue($result['success']);
        $content = $DB->get_field('page', 'content', ['id' => $page->id]);
        $this->assertStringNotContainsString('[PLAYERHUD_DROP code=' . $code . ']', $content);
        $this->assertStringContainsString('Keep this body', $content);
    }

    /**
     * Removing a shortcode from an activity the user is forbidden to edit (role override on the
     * activity) is refused and leaves the text untouched.
     */
    public function test_remove_refuses_an_activity_the_user_may_not_edit(): void {
        global $DB;

        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid, $code] = $this->create_drop($item->id);
        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => '[PLAYERHUD_DROP code=' . $code . ']',
        ]);
        $this->setUser($this->create_teacher_forbidden_to_edit($page->cmid));

        $result = remove_drop_shortcode::execute($this->instanceid, $this->course->id, $dropid, $page->cmid, 'content');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString($code, $DB->get_field('page', 'content', ['id' => $page->id]));
    }

    /**
     * Removing the shortcode announces the activity change too, like inserting it does.
     */
    public function test_remove_triggers_course_module_updated(): void {
        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid, $code] = $this->create_drop($item->id);
        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => '[PLAYERHUD_DROP code=' . $code . ']' . "\n" . 'Keep',
        ]);
        $sink = $this->redirectEvents();

        remove_drop_shortcode::execute($this->instanceid, $this->course->id, $dropid, $page->cmid, 'content');

        $events = array_filter(
            $sink->get_events(),
            static fn($event) => $event instanceof \core\event\course_module_updated
        );
        $this->assertCount(1, $events);
        $this->assertSame((int) $page->cmid, (int) reset($events)->objectid);
    }

    /**
     * The <br> separator used by setup_playercoin_drop for the news forum intro is stripped
     * cleanly too, not just the newline separator used by insert_drop_shortcode.
     */
    public function test_remove_strips_br_separated_shortcode(): void {
        global $DB;

        $item = $this->create_item($this->instanceid, 'PlayerCoin');
        [$dropid, $code] = $this->create_drop($item->id);

        $forum = $this->getDataGenerator()->create_module('forum', [
            'course' => $this->course->id,
            'type'   => 'news',
            'intro'  => '[PLAYERHUD_DROP code=' . $code . ']<br>Notícias e avisos',
        ]);

        $result = remove_drop_shortcode::execute(
            $this->instanceid,
            $this->course->id,
            $dropid,
            $forum->cmid,
            'intro'
        );

        $this->assertTrue($result['success']);
        $intro = $DB->get_field('forum', 'intro', ['id' => $forum->id]);
        $this->assertSame('Notícias e avisos', $intro);
    }

    /**
     * A shortcode carrying mode=/text= attributes (insert_drop_shortcode's text/image forms)
     * must still be recognised and stripped — matching by code alone, not the exact bare
     * code=X string insert_drop_shortcode's own default card form produces.
     */
    public function test_remove_strips_shortcode_with_mode_and_text_attributes(): void {
        global $DB;

        $item = $this->create_item($this->instanceid, 'Mystery item');
        [$dropid, $code] = $this->create_drop($item->id);

        $forum = $this->getDataGenerator()->create_module('forum', [
            'course' => $this->course->id,
            'type'   => 'news',
            'intro'  => '[PLAYERHUD_DROP code=' . $code . ' mode=text text="💻"]' . "\n" . 'Notícias e avisos',
        ]);

        $result = remove_drop_shortcode::execute(
            $this->instanceid,
            $this->course->id,
            $dropid,
            $forum->cmid,
            'intro'
        );

        $this->assertTrue($result['success']);
        $intro = $DB->get_field('forum', 'intro', ['id' => $forum->id]);
        $this->assertSame('Notícias e avisos', $intro);
    }

    /**
     * When the shortcode is absent the call still succeeds (idempotent no-op).
     */
    public function test_remove_absent_shortcode_is_noop_success(): void {
        $item        = $this->create_item($this->instanceid, 'Gem');
        [$dropid]    = $this->create_drop($item->id);

        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => 'Nothing here',
        ]);

        $result = remove_drop_shortcode::execute(
            $this->instanceid,
            $this->course->id,
            $dropid,
            $page->cmid,
            'content'
        );

        $this->assertTrue($result['success']);
    }

    /**
     * A student without manage capability is rejected.
     */
    public function test_remove_requires_manage_capability(): void {
        $item     = $this->create_item($this->instanceid, 'Gem');
        [$dropid] = $this->create_drop($item->id);
        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => '',
        ]);

        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $this->setUser($student);

        $this->expectException(\required_capability_exception::class);
        remove_drop_shortcode::execute($this->instanceid, $this->course->id, $dropid, $page->cmid, 'content');
    }

    /**
     * execute_batch() removes every listed shortcode — including two sitting in the same field,
     * where the second removal must work on the first one's result — reports a vanished activity
     * as a failed entry instead of aborting, and rebuilds the course cache once for the whole
     * batch instead of once per shortcode.
     */
    public function test_execute_batch_removes_all_and_rebuilds_cache_once(): void {
        global $DB;

        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropa, $codea] = $this->create_drop($item->id);
        [$dropb, $codeb] = $this->create_drop($item->id);
        [$dropc, $codec] = $this->create_drop($item->id);

        $pageone = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => "[PLAYERHUD_DROP code={$codea}]\nKeep one\n[PLAYERHUD_DROP code={$codeb} mode=text]",
        ]);
        $pagetwo = $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id,
            'intro'  => "[PLAYERHUD_DROP code={$codec}]\nKeep two",
        ]);

        // Pinned ahead of the clock, every rebuild_course_cache() call adds exactly 1.
        $DB->set_field('course', 'cacherev', time() + 1000, ['id' => $this->course->id]);
        $cacherev = (int) $DB->get_field('course', 'cacherev', ['id' => $this->course->id]);

        $results = remove_drop_shortcode::execute_batch($this->instanceid, $this->course->id, [
            ['dropid' => $dropa, 'cmid' => $pageone->cmid, 'field' => 'content'],
            ['dropid' => $dropb, 'cmid' => $pageone->cmid, 'field' => 'content'],
            ['dropid' => $dropc, 'cmid' => $pagetwo->cmid, 'field' => 'intro'],
            ['dropid' => $dropa, 'cmid' => 999999, 'field' => 'content'],
        ]);

        $this->assertSame([true, true, true, false], array_column($results, 'success'));
        $this->assertSame('Keep one', $DB->get_field('page', 'content', ['id' => $pageone->id]));
        $this->assertSame('Keep two', $DB->get_field('page', 'intro', ['id' => $pagetwo->id]));
        $this->assertSame($cacherev + 1, (int) $DB->get_field('course', 'cacherev', ['id' => $this->course->id]));
    }

    /**
     * execute_batch() applies the same authorisation as execute(), once for the whole batch.
     */
    public function test_execute_batch_requires_manage_capability(): void {
        $item     = $this->create_item($this->instanceid, 'Gem');
        [$dropid] = $this->create_drop($item->id);
        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => '',
        ]);

        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $this->setUser($student);

        $this->expectException(\required_capability_exception::class);
        remove_drop_shortcode::execute_batch($this->instanceid, $this->course->id, [
            ['dropid' => $dropid, 'cmid' => $page->cmid, 'field' => 'content'],
        ]);
    }

    /**
     * Removing a drop from an assignment also takes it out of the calendar event's description,
     * which used to keep the shortcode.
     */
    public function test_remove_refreshes_the_calendar_event_of_an_assignment(): void {
        global $DB;

        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid, $code] = $this->create_drop($item->id);
        $assign = $this->getDataGenerator()->create_module('assign', [
            'course' => $this->course->id, 'intro' => 'Hand it in', 'duedate' => time() + DAYSECS,
            'alwaysshowdescription' => 1,
        ]);
        $conditions = ['modulename' => 'assign', 'instance' => $assign->id, 'eventtype' => 'due'];
        $plain = $DB->get_field('event', 'description', $conditions, MUST_EXIST);
        $DB->set_field('assign', 'intro', "Hand it in\n[PLAYERHUD_DROP code=" . $code . ']', ['id' => $assign->id]);
        \block_playerhud\utils::refresh_activity_events('assign', (int) $assign->cmid, (int) $this->course->id);
        $this->assertNotSame($plain, $DB->get_field('event', 'description', $conditions, MUST_EXIST));

        $result = remove_drop_shortcode::execute($this->instanceid, $this->course->id, $dropid, $assign->cmid, 'intro');

        $this->assertTrue($result['success']);
        $this->assertSame($plain, $DB->get_field('event', 'description', $conditions, MUST_EXIST));
    }

    /**
     * A drop or an activity deleted in the meantime is named in the message, with no unfilled placeholder in it.
     */
    public function test_remove_tells_what_was_deleted(): void {
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        [$dropid] = $this->create_drop($this->create_item($this->instanceid, 'Gem')->id);
        $remove = fn(int $drop, int $cmid): array => remove_drop_shortcode::execute(
            $this->instanceid,
            $this->course->id,
            $drop,
            $cmid,
            'content'
        );

        $this->assertSame(
            get_string('drop_not_found', 'block_playerhud'),
            $remove($dropid + 1000, (int) $page->cmid)['message']
        );
        $this->assertSame(
            get_string('distribute_err_activity_gone', 'block_playerhud'),
            $remove($dropid, $page->cmid + 1000)['message']
        );
    }
}
