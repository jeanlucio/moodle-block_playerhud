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
 * Tests for the items tab's late penalty lookups.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\output\manage;

use advanced_testcase;

/**
 * The items tab asks which activities of its course have a late penalty rule. The rules table is
 * site-wide, so the lookup must be restricted to the course's own activities instead of reading
 * every rule of the site and discarding the ones from other courses afterwards.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\output\manage\tab_items
 */
final class tab_items_test extends advanced_testcase {
    /** @var \stdClass The course holding the tab. */
    private \stdClass $course;

    /** @var \stdClass A page in the course with an enabled rule. */
    private \stdClass $page;

    /**
     * Builds a course with one rule-bearing page, plus rules for another course and for a module
     * that no longer exists.
     */
    protected function setUp(): void {
        parent::setUp();
        global $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();
        if (!class_exists(\local_latepenalty\recalculator::class)) {
            $this->markTestSkipped('local_latepenalty is not installed.');
        }

        $this->course = $this->getDataGenerator()->create_course();
        $this->page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'name' => 'Essay']);
        $other = $this->getDataGenerator()->create_course();
        $otherpage = $this->getDataGenerator()->create_module('page', ['course' => $other->id]);

        foreach ([$this->page->cmid, $otherpage->cmid, 999999] as $cmid) {
            // The late penalty plugin may already have created a rule for a new module.
            $existing = $DB->get_record('local_latepenalty_rules', ['cmid' => $cmid]);
            if ($existing) {
                $DB->set_field('local_latepenalty_rules', 'enabled', 1, ['id' => $existing->id]);
                continue;
            }
            $DB->insert_record('local_latepenalty_rules', (object) [
                'cmid' => $cmid, 'enabled' => 1, 'daily_penalty' => 5, 'max_penalty' => 50,
                'recalc_on_deadline' => 1, 'recalc_on_rate' => 1, 'last_deadline' => 0, 'keepbest' => 0,
                'timeenabled' => 0,
            ]);
        }
    }

    /**
     * Builds the tab for the test course.
     *
     * @return tab_items
     */
    private function make_tab(): tab_items {
        $context = \context_course::instance($this->course->id);
        $blockid = (int) $this->getDataGenerator()->create_block('playerhud', [
            'parentcontextid' => $context->id,
        ])->id;

        return new tab_items($blockid, (int) $this->course->id);
    }

    /**
     * Calls a protected method of the tab.
     *
     * @param tab_items $tab The tab.
     * @param string $method Method name.
     * @param array $args Arguments.
     * @return mixed The method result.
     */
    private function call(tab_items $tab, string $method, array $args = []) {
        $reflection = new \ReflectionMethod($tab, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($tab, $args);
    }

    /**
     * Only the course's own activities with a rule are offered.
     */
    public function test_lp_activities_are_limited_to_the_course(): void {
        $activities = $this->call($this->make_tab(), 'get_lp_activities');

        $this->assertSame([(int) $this->page->cmid => 'Essay'], $activities);
    }

    /**
     * An activity being deleted is not offered for a deadline item.
     */
    public function test_lp_activities_leave_out_an_activity_being_deleted(): void {
        global $DB;

        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $this->page->cmid]);
        rebuild_course_cache($this->course->id, true);

        $this->assertSame([], $this->call($this->make_tab(), 'get_lp_activities'));
    }

    /**
     * The rules are looked up by the course's activity ids, not read for the whole site.
     */
    public function test_lp_rules_query_is_restricted_to_the_course_activities(): void {
        global $DB;

        $tab = $this->make_tab();
        ob_start();
        $DB->set_debug(true);
        $this->call($tab, 'get_lp_activities');
        $DB->set_debug(false);
        $sql = ob_get_clean();

        // A single activity makes the DML layer write "cmid = $1" instead of "cmid IN (...)".
        $this->assertMatchesRegularExpression('/local_latepenalty_rules\s+WHERE[^\n]*\bcmid\s*(=|IN\s*\()/i', $sql);
    }

    /**
     * The activities with an active rule are those of the course only.
     */
    public function test_lp_rule_cmids_looks_only_at_the_course(): void {
        global $DB;

        $tab = $this->make_tab();
        $modinfo = get_fast_modinfo($this->course->id);
        $this->assertSame([(int) $this->page->cmid], $this->call($tab, 'get_lp_rule_cmids', [$modinfo]));

        $DB->set_field('local_latepenalty_rules', 'enabled', 0, ['cmid' => $this->page->cmid]);
        $this->assertSame([], $this->call($tab, 'get_lp_rule_cmids', [$modinfo]));
    }

    /**
     * The list tells the teacher which deadline item students cannot use because the activity it is pinned to is
     * hidden, being deleted or has no active rule, even though another activity of the course has one.
     */
    public function test_the_list_warns_about_an_item_pinned_to_a_closed_activity(): void {
        global $DB, $PAGE;

        $generator = $this->getDataGenerator();
        $norule = $generator->create_module('page', ['course' => $this->course->id]);
        $DB->set_field('local_latepenalty_rules', 'enabled', 0, ['cmid' => $norule->cmid]);
        $hidden = $generator->create_module('page', ['course' => $this->course->id, 'visible' => 0]);
        $DB->set_field('local_latepenalty_rules', 'enabled', 1, ['cmid' => $hidden->cmid]);

        $deleted = $generator->create_module('page', ['course' => $this->course->id]);
        $DB->set_field('local_latepenalty_rules', 'enabled', 1, ['cmid' => $deleted->cmid]);
        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $deleted->cmid]);
        rebuild_course_cache($this->course->id, true);

        $context = \context_course::instance($this->course->id);
        $blockid = (int) $generator->create_block('playerhud', ['parentcontextid' => $context->id])->id;
        $PAGE->set_url('/blocks/playerhud/manage.php', ['id' => $this->course->id, 'instanceid' => $blockid]);
        $PAGE->set_context($context);

        $warning = get_string('item_lp_activity_closed', 'block_playerhud');
        $cases = [
            'norule' => [$norule->cmid, 1],
            'hidden' => [$hidden->cmid, 1],
            'being deleted' => [$deleted->cmid, 1],
            'open' => [$this->page->cmid, 0],
            'any' => [0, 0],
        ];
        foreach ($cases as $name => [$cmid, $expected]) {
            $DB->delete_records('block_playerhud_items', ['blockinstanceid' => $blockid]);
            $DB->insert_record('block_playerhud_items', (object) [
                'blockinstanceid' => $blockid, 'name' => 'Extra time', 'image' => '', 'description' => '', 'enabled' => 1,
                'action_type' => 'deadline_extension',
                'action_value' => json_encode(['days' => 1, 'cmid' => (int) $cmid]),
                'timecreated' => time(), 'timemodified' => time(),
            ]);
            $html = (new tab_items($blockid, (int) $this->course->id))->display();
            $this->assertStringContainsString('Extra time', $html);
            $this->assertSame($expected, substr_count($html, $warning), $name);
        }
    }

    /**
     * Disabling an item in its form tells what depended on it; saving it enabled, or already disabled, does not.
     */
    public function test_disable_notice_appears_only_when_the_item_was_disabled_now(): void {
        global $DB;

        $context = \context_course::instance($this->course->id);
        $blockid = (int) $this->getDataGenerator()->create_block('playerhud', ['parentcontextid' => $context->id])->id;
        $item = (object) ['blockinstanceid' => $blockid, 'name' => 'Key', 'timecreated' => 1, 'timemodified' => 1];
        $item->id = $DB->insert_record('block_playerhud_items', $item);
        $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid' => $blockid, 'name' => 'Big prize', 'type' => \block_playerhud\quest::TYPE_LEVEL,
            'requirement' => '1', 'reward_itemid' => $item->id, 'timecreated' => 1, 'timemodified' => 1,
        ]);
        $tab = new tab_items($blockid, (int) $this->course->id);
        $notice = fn(int $before, bool $now): string => $this->call(
            $tab,
            'get_disable_notice',
            [(object) ['id' => $item->id, 'enabled' => $before], $now]
        );

        $this->assertStringContainsString('Big prize', $notice(1, false));
        $this->assertSame('', $notice(1, true));
        $this->assertSame('', $notice(0, false));
        $this->assertSame('', $this->call($tab, 'get_disable_notice', [null, false]));
    }
}
