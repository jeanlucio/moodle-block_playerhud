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
 * Tests for the wizard_start web service.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\external;

use block_playerhud\tests\external\external_base_testcase;
use core_external\external_api;

/**
 * Tests for the wizard_start web service — the live-progress step plan, no network involved
 * (this only builds the plan and creates the run row, it never runs a step).
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\external\wizard_start
 */
final class wizard_start_test extends external_base_testcase {
    /**
     * The plan has one step per selected module, in the same order execute() runs them, and
     * `total` matches the plan's length.
     */
    public function test_plan_has_one_step_per_selected_module(): void {
        global $DB;

        $result = wizard_start::execute(
            $this->instanceid,
            $this->course->id,
            '',
            '',
            'short',
            false,
            true,
            true,
            false
        );

        $cleaned = external_api::clean_returnvalue(wizard_start::execute_returns(), $result);
        $this->assertSame(2, $cleaned['total']);
        $this->assertSame(['missions', 'playercoin'], array_column($cleaned['steps'], 'type'));
        $this->assertNotSame('', $cleaned['steps'][0]['label']);

        $run = $DB->get_record('block_playerhud_wizard_runs', ['id' => $cleaned['runid']], '*', MUST_EXIST);
        $this->assertSame('running', $run->status);
        $this->assertSame(['missions', 'playercoin'], json_decode($run->modules, true));
    }

    /**
     * has_slow_step is true only when the AI story chapter module is selected — the browser
     * uses this to decide whether to show the "this can take a few minutes" warning.
     */
    public function test_has_slow_step_reflects_next_chapter_selection(): void {
        $without = wizard_start::execute($this->instanceid, $this->course->id, '', '', 'short', false, true);
        $this->assertFalse($without['has_slow_step']);

        $with = wizard_start::execute(
            $this->instanceid,
            $this->course->id,
            '',
            '',
            'short',
            false,
            false,
            false,
            false,
            false,
            'fantasy',
            false,
            false,
            true
        );
        $this->assertTrue($with['has_slow_step']);
    }

    /**
     * Selecting only Missions returns a non-empty mission_xp_shares array sized to the journey,
     * and an empty item_xp_shares array — the same shared-budget split execute() computes,
     * just handed back to the browser instead of consumed server-side in one call.
     */
    public function test_xp_shares_split_matches_selected_modules(): void {
        $result = wizard_start::execute($this->instanceid, $this->course->id, '', '', 'short', false, true);

        $this->assertSame([], $result['item_xp_shares']);
        $this->assertCount(
            \block_playerhud\local\xp_budget::compute_mission_count('short'),
            $result['mission_xp_shares']
        );
    }

    /**
     * Pill's bonus XP is returned even when it runs alone (its own fixed default, since there is
     * no Items/Missions budget context to share) — the browser always gets a usable value to
     * round-trip into the "pill" step, whichever case applies.
     */
    public function test_pill_bonus_xp_present_when_pill_selected_alone(): void {
        $result = wizard_start::execute(
            $this->instanceid,
            $this->course->id,
            '',
            '',
            'short',
            false,
            false,
            false,
            false,
            false,
            'fantasy',
            false,
            false,
            false,
            false,
            true
        );

        $this->assertSame(150, $result['pill_bonus_xp']);
        $this->assertSame(0, $result['latepenalty_bonus_xp']);
    }

    /**
     * Selecting the story arc module expands into one "story_outline" step
     * followed by one "story_chapter_N" step per AI-generated chapter — chapter count minus 1
     * (Chapter 1 is the fixed RPG chapter, never part of this expansion) — sized to the journey.
     * This is pure plan-building: wizard_start never calls the AI generator itself.
     */
    public function test_story_arc_module_expands_into_outline_and_chapter_steps(): void {
        $result = wizard_start::execute(
            $this->instanceid,
            $this->course->id,
            '',
            '',
            'short',
            false,
            false,
            false,
            false,
            false,
            'fantasy',
            false,
            false,
            true
        );

        $this->assertSame(
            ['story_outline', 'story_chapter_1', 'story_chapter_2', 'story_chapter_3', 'story_chapter_4'],
            array_column($result['steps'], 'type')
        );
        $this->assertNotSame('', $result['steps'][0]['label']);
        $this->assertNotSame('', $result['steps'][1]['label']);
    }

    /**
     * The expansion is sized to the journey — a "long" run has more AI chapters than "short".
     */
    public function test_story_arc_step_count_grows_with_journey_size(): void {
        $result = wizard_start::execute(
            $this->instanceid,
            $this->course->id,
            '',
            '',
            'long',
            false,
            false,
            false,
            false,
            false,
            'fantasy',
            false,
            false,
            true
        );

        $this->assertCount(7, $result['steps']);
    }

    /**
     * The run's manifest keeps the logical module name ("next_chapter"), not the expanded
     * per-chapter step list — a human reading the run history should see one entry, not 5.
     */
    public function test_story_arc_manifest_keeps_the_logical_module_name(): void {
        global $DB;

        $result = wizard_start::execute(
            $this->instanceid,
            $this->course->id,
            '',
            '',
            'short',
            false,
            false,
            false,
            false,
            false,
            'fantasy',
            false,
            false,
            true
        );

        $run = $DB->get_record('block_playerhud_wizard_runs', ['id' => $result['runid']], '*', MUST_EXIST);
        $this->assertSame(['next_chapter'], json_decode($run->modules, true));
    }

    /**
     * A run with no module selected is refused before anything is recorded.
     */
    public function test_wizard_start_refuses_a_run_without_modules(): void {
        global $DB;

        try {
            wizard_start::execute($this->instanceid, $this->course->id, '', '', 'short', false);
            $this->fail('A run without modules was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_wizard_no_module', $e->errorcode);
        }

        $this->assertSame(0, $DB->count_records('block_playerhud_wizard_runs'));
    }

    /**
     * A student without block/playerhud:manage must be rejected.
     */
    public function test_wizard_start_requires_manage_capability(): void {
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $this->setUser($student);

        $this->expectException(\required_capability_exception::class);
        wizard_start::execute($this->instanceid, $this->course->id, '', '', 'short', false, true);
    }

    /**
     * Regression test for the security-audit finding: execute() only checked
     * block/playerhud:manage on the instance's own block context, never that the block instance
     * actually belongs to the client-supplied courseid, symmetric to the same fix in
     * wizard_run_step::execute().
     */
    public function test_wizard_start_rejects_a_foreign_courseid(): void {
        $othercourse = $this->getDataGenerator()->create_course();

        $this->expectException(\moodle_exception::class);
        wizard_start::execute($this->instanceid, $othercourse->id, '');
    }

    /**
     * A theme typed with "<3" is not refused when the run starts.
     */
    public function test_a_theme_that_looks_like_markup_is_not_refused(): void {
        $result = wizard_start::execute($this->instanceid, $this->course->id, 'I <3 history', '', 'short', false, true);

        $this->assertSame(['missions'], array_column($result['steps'], 'type'));
    }

    /**
     * With the levels box ticked the run sets the levels of the journey size, keeps the other settings and shares
     * the XP over the new ceiling.
     *
     * @dataProvider levels_provider
     * @param string $size Journey size.
     * @param int $levels Levels it suggests.
     */
    public function test_apply_levels_sets_the_levels_before_sharing_the_xp(string $size, int $levels): void {
        $instanceid = $this->create_block_instance(['xp_per_level' => 50, 'max_levels' => 30, 'enable_ranking' => 0]);
        $reference = $this->create_block_instance(['xp_per_level' => 100, 'max_levels' => $levels]);

        $result = $this->start_with_levels($instanceid, $size, true);
        $expected = $this->start_with_levels($reference, $size, false);

        $config = \block_instance_by_id($instanceid)->config;
        $this->assertSame(100, (int) $config->xp_per_level);
        $this->assertSame($levels, (int) $config->max_levels);
        $this->assertSame(0, (int) $config->enable_ranking);
        $this->assertNotEmpty($result['item_xp_shares']);
        $this->assertSame(array_sum($expected['item_xp_shares']), array_sum($result['item_xp_shares']));
    }

    /**
     * Journey sizes and the levels they suggest.
     *
     * @return array
     */
    public static function levels_provider(): array {
        return ['short' => ['short', 10], 'medium' => ['medium', 15], 'long' => ['long', 20]];
    }

    /**
     * With the box empty, or when the run is refused, the levels stay as they were.
     */
    public function test_levels_stay_without_the_box_or_when_the_run_is_refused(): void {
        $instanceid = $this->create_block_instance(['xp_per_level' => 100, 'max_levels' => 30]);

        $this->start_with_levels($instanceid, 'short', false);
        $this->assertSame(30, (int) \block_instance_by_id($instanceid)->config->max_levels);

        try {
            $this->start_with_levels($instanceid, 'short', true, false);
            $this->fail('A run without modules was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_wizard_no_module', $e->errorcode);
        }
        $this->assertSame(30, (int) \block_instance_by_id($instanceid)->config->max_levels);
    }

    /**
     * Starts a run that has only the items module, or none.
     *
     * @param int $instanceid Block instance ID.
     * @param string $size Journey size.
     * @param bool $applylevels Value of the levels box.
     * @param bool $includeitems Whether the items module is selected.
     * @return array The answer of the service.
     */
    private function start_with_levels(int $instanceid, string $size, bool $applylevels, bool $includeitems = true): array {
        // By position, as the external API calls it: the levels box is the last parameter.
        $args = [$instanceid, (int) $this->course->id, '', '', $size, $includeitems, false, false, false, false, 'fantasy',
            true, false, false, false, false, false, false, false, true, true, true, true, $applylevels];

        return wizard_start::execute(...$args);
    }
}
