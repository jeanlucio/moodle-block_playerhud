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
 * Tests for the wizard_run_step web service.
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
 * Tests for the wizard_run_step web service — running one module at a time from a plan built by
 * wizard_start, no network involved (AI-backed steps like "items"/"next_chapter" are exercised
 * manually, same exclusion as wizard_generate_helpers_test.php).
 *
 * Declares both classes in the coverage annotation below: every step type dispatches straight
 * into a wizard_generate::generate_*() method (static cross-class call), so without also naming
 * wizard_generate there, php-code-coverage would attribute these genuinely-executed lines only to
 * the call site in this class, never to wizard_generate's own file — the same per-test
 * coverage-annotation filtering behind the class-level-annotation fix already applied to
 * mod_playerwords/format_smartcards, just crossing a class boundary instead of staying inside one.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\external\wizard_run_step
 * @covers     \block_playerhud\external\wizard_generate
 */
final class wizard_run_step_test extends external_base_testcase {
    /**
     * Starts a run with no modules selected (build_step_types() only cares about the flags,
     * not what actually runs afterwards) and returns its run ID, for tests that call
     * wizard_run_step directly against a single step type.
     *
     * @return int The new run ID.
     */
    private function start_empty_run(): int {
        return \block_playerhud\local\wizard::start_run($this->instanceid, 2, []);
    }

    /**
     * Running the "playercoin" step creates the item, reports it in counts.items, and records
     * it in the run's rollback manifest — same effect as calling generate_playercoin() directly,
     * just reached through the step-by-step entry point.
     */
    public function test_playercoin_step_creates_item_and_reports_counts(): void {
        global $DB;

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'playercoin', '');

        $cleaned = external_api::clean_returnvalue(wizard_run_step::execute_returns(), $result);
        $this->assertTrue($cleaned['success']);
        $this->assertSame(1, $cleaned['counts']['items']);
        $this->assertSame(0, $cleaned['counts']['quests']);

        $this->assertEquals(1, $DB->count_records('block_playerhud_items', [
            'blockinstanceid' => $this->instanceid,
            'action_type' => 'playercoin',
        ]));
        // The item and its unplaced drop (there is no news forum to insert it into).
        $manifest = $DB->get_records('block_playerhud_wizard_objects', ['runid' => $runid]);
        $this->assertCount(2, $manifest);
    }

    /**
     * The "playercoin" step's own "distribute" flag reaches generate_playercoin() the same way
     * it does through the single-call execute() — even with a news forum available, passing
     * distribute: false must still create the item and its drop, but leave the drop out of the
     * forum so it waits in "Distribute drops".
     */
    public function test_playercoin_step_respects_distribute_false(): void {
        global $DB;

        $forum = $this->getDataGenerator()->create_module('forum', [
            'course' => $this->course->id,
            'type'   => 'news',
            'intro'  => 'Welcome',
        ]);

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute(
            instanceid: $this->instanceid,
            courseid: $this->course->id,
            runid: $runid,
            steptype: 'playercoin',
            theme: '',
            distribute: false
        );

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['counts']['items']);

        $drop = $DB->get_record('block_playerhud_drops', [], '*', MUST_EXIST);
        $this->assertSame(0, (int) $drop->maxusage);
        $this->assertSame('Welcome', $DB->get_field('forum', 'intro', ['id' => $forum->id]));
        $this->assertSame(0, $DB->count_records('block_playerhud_wizard_shortcodes', ['runid' => $runid]));
        $this->assertTrue($DB->record_exists('block_playerhud_wizard_objects', [
            'runid' => $runid, 'objecttable' => 'block_playerhud_drops', 'objectid' => $drop->id,
        ]));
    }

    /**
     * With no news forum to insert it into, the PlayerCoin still gets its drop, waiting in
     * "Distribute drops" instead of being lost.
     */
    public function test_playercoin_step_keeps_a_pending_drop_without_a_news_forum(): void {
        global $DB;

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'playercoin', '');

        $this->assertTrue($result['success']);
        $this->assertEquals(1, $DB->count_records('block_playerhud_drops'));
        $this->assertSame(0, $DB->count_records('block_playerhud_wizard_shortcodes', ['runid' => $runid]));
    }

    /**
     * The "rpg" step separates class and chapter counts — Chapter 1 is fixed content, never
     * AI-generated, so this step is deterministic and safe to exercise here.
     */
    public function test_rpg_step_reports_classes_and_chapter_counts(): void {
        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $runid,
            'rpg',
            '',
            '',
            'fantasy'
        );

        $this->assertTrue($result['success']);
        $this->assertSame(3, $result['counts']['classes']);
        $this->assertSame(1, $result['counts']['chapters']);
        $this->assertSame(0, $result['counts']['items']);
    }

    /**
     * An unknown step type fails gracefully (success: false, a message) rather than throwing —
     * the browser-driven loop relies on this to show its retry/undo choice instead of crashing.
     */
    public function test_unknown_step_type_returns_failure_without_throwing(): void {
        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'not_a_real_step', '');

        $this->assertFalse($result['success']);
        $this->assertNotSame('', $result['message']);
    }

    /**
     * A failed step does not finish the run — even when it was meant to be the last one, the
     * run stays 'running' so a retry can still write into the same manifest.
     */
    public function test_failed_last_step_does_not_finish_the_run(): void {
        global $DB;

        $runid = $this->start_empty_run();
        wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $runid,
            'not_a_real_step',
            '',
            '',
            'fantasy',
            'short',
            [],
            [],
            [],
            true
        );

        $run = $DB->get_record('block_playerhud_wizard_runs', ['id' => $runid], '*', MUST_EXIST);
        $this->assertSame('running', $run->status);
    }

    /**
     * is_last_step finishes the run, and report_economy only then attaches a non-empty economy
     * summary — a non-last or non-reporting call leaves economy_message empty.
     */
    public function test_last_step_finishes_run_and_reports_economy_only_when_requested(): void {
        global $DB;

        $runid = $this->start_empty_run();
        $notlast = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $runid,
            'ranking',
            '',
            '',
            'fantasy',
            'short',
            [],
            [],
            [],
            false,
            true
        );
        $this->assertSame('', $notlast['economy_message']);
        $run = $DB->get_record('block_playerhud_wizard_runs', ['id' => $runid], '*', MUST_EXIST);
        $this->assertSame('running', $run->status);

        $last = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $runid,
            'ranking',
            '',
            '',
            'fantasy',
            'short',
            [],
            [],
            [],
            true,
            true
        );
        $this->assertNotSame('', $last['economy_message']);
        $run = $DB->get_record('block_playerhud_wizard_runs', ['id' => $runid], '*', MUST_EXIST);
        $this->assertSame('done', $run->status);
    }

    /**
     * The "auto_distribute" step forwards the drop IDs accumulated from earlier steps (passed
     * in by the browser) straight into distribute_drops() — with no eligible course activities
     * yet, that is a tolerated no-op that returns the "come back later" message.
     */
    public function test_auto_distribute_step_forwards_accumulated_drop_ids(): void {
        global $DB;

        $runid = $this->start_empty_run();
        $item = $this->create_item($this->instanceid, 'Coin');
        $now = time();
        $dropid = (int) $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $this->instanceid,
            'itemid' => $item->id,
            'name' => $item->name,
            'maxusage' => 1,
            'respawntime' => 0,
            'code' => \block_playerhud\utils::generate_drop_code($this->instanceid),
            'timecreated' => $now,
            'timemodified' => $now,
        ]);

        $result = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $runid,
            'auto_distribute',
            '',
            '',
            'fantasy',
            'short',
            [],
            [],
            [$dropid]
        );

        $this->assertTrue($result['success']);
        $this->assertNotSame('', $result['message']);
    }

    /**
     * The "story_outline" step is AI-backed and exercised manually with a real
     * key (like "items"/"next_chapter" in wizard_generate_test.php); this only proves that with
     * no key configured it fails gracefully (success: false, no exception) and writes nothing —
     * the internal 1x retry (see generate_with_retry()) still ends in failure when both attempts
     * have no key to call, rather than looping forever or throwing past the try/catch.
     */
    public function test_story_outline_step_fails_gracefully_without_an_ai_key(): void {
        global $DB;

        set_config('apikey_gemini', '', 'block_playerhud');
        set_config('apikey_groq', '', 'block_playerhud');
        set_config('apikey_openai', '', 'block_playerhud');

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'story_outline', 'A haunted forest');

        $this->assertFalse($result['success']);
        $this->assertSame([], $result['arc_beats']);
        $this->assertEquals(0, $DB->count_records('block_playerhud_chapters', ['blockinstanceid' => $this->instanceid]));
    }

    /**
     * Same as above for an individual "story_chapter_N" step — it must not create the progress
     * item nor any chapter/node/choice row when the AI call itself never succeeds.
     */
    public function test_story_chapter_step_fails_gracefully_without_an_ai_key(): void {
        global $DB;

        set_config('apikey_gemini', '', 'block_playerhud');
        set_config('apikey_groq', '', 'block_playerhud');
        set_config('apikey_openai', '', 'block_playerhud');

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $runid,
            'story_chapter_1',
            'A haunted forest',
            '',
            'fantasy',
            'short',
            [],
            [],
            [],
            false,
            false,
            ['Chapter 2: the descent begins.']
        );

        $this->assertFalse($result['success']);
        $this->assertEquals(0, $DB->count_records('block_playerhud_chapters', ['blockinstanceid' => $this->instanceid]));
    }

    /**
     * A student without block/playerhud:manage must be rejected.
     */
    public function test_wizard_run_step_requires_manage_capability(): void {
        $runid = $this->start_empty_run();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $this->setUser($student);

        $this->expectException(\required_capability_exception::class);
        wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'ranking', '');
    }

    /**
     * A runid that belongs to a different block instance must be rejected — the manifest must
     * never be written to on behalf of a run the caller does not own.
     */
    public function test_wizard_run_step_rejects_runid_from_other_instance(): void {
        $otherinstanceid = $this->create_block_instance();
        $foreignrunid = \block_playerhud\local\wizard::start_run($otherinstanceid, 2, []);

        $this->expectException(\dml_missing_record_exception::class);
        wizard_run_step::execute($this->instanceid, $this->course->id, $foreignrunid, 'ranking', '');
    }

    /**
     * A client retry of the "missions" step for a run that already succeeded must not create a
     * second batch of quests — same manifest-based guard as generate_items(), exercised here
     * through the real, AI-free "missions" step.
     */
    public function test_missions_step_retry_does_not_duplicate(): void {
        global $DB;

        $runid = $this->start_empty_run();
        $first = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'missions', '');
        $this->assertTrue($first['success']);
        $this->assertGreaterThan(0, $first['counts']['quests']);

        $second = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'missions', '');

        $this->assertTrue($second['success']);
        $this->assertSame($first['counts']['quests'], $second['counts']['quests']);
        $this->assertEquals(
            $first['counts']['quests'],
            $DB->count_records('block_playerhud_quests', ['blockinstanceid' => $this->instanceid]),
            'Retrying the same step must not create a second batch of quests.'
        );
    }

    /**
     * generate_items() must reuse a run's already-recorded items/drops instead of calling the AI
     * again — proven here with no AI key configured at all: if the guard did not short-circuit
     * before the AI call, this would fail or return an empty batch instead of the fixture's own
     * item.
     */
    public function test_generate_items_reuses_manifest_when_step_already_ran(): void {
        set_config('apikey_gemini', '', 'block_playerhud');
        set_config('apikey_groq', '', 'block_playerhud');
        set_config('apikey_openai', '', 'block_playerhud');

        $runid = $this->start_empty_run();
        $item = $this->create_item($this->instanceid, 'Already generated item');
        \block_playerhud\local\wizard::record_object($runid, 'block_playerhud_items', $item->id);

        $result = wizard_generate::generate_items($this->instanceid, new \stdClass(), '', '', 'short', [], $runid);

        $this->assertSame(['Already generated item'], $result['names']);
        $this->assertSame([], $result['drop_ids']);
    }

    /**
     * Requesting only the Missions module creates quests and a rollback manifest, without
     * touching the item/drop tables.
     */
    public function test_missions_step_creates_quests_and_manifest(): void {
        global $DB;

        $this->create_item($this->instanceid, 'Sword');
        $this->create_item($this->instanceid, 'Shield');

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'missions', '');

        $this->assertTrue($result['success']);
        $this->assertGreaterThan(0, $result['counts']['quests']);
        $this->assertSame(0, $result['counts']['items']);

        $quests = $DB->get_records('block_playerhud_quests', ['blockinstanceid' => $this->instanceid]);
        $this->assertCount($result['counts']['quests'], $quests);

        $manifest = $DB->get_records('block_playerhud_wizard_objects', ['runid' => $runid]);
        $this->assertCount(count($quests), $manifest);
        foreach ($manifest as $entry) {
            $this->assertSame('block_playerhud_quests', $entry->objecttable);
        }
    }

    /**
     * Requesting Missions also ensures the block's own enable_quests setting is on — a teacher
     * who had the Missions tab turned off still sees what the wizard just generated there.
     */
    public function test_missions_step_ensures_enable_quests_is_on(): void {
        \block_instance_by_id($this->instanceid)->instance_config_save((object) ['enable_quests' => 0]);

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'missions', '');

        $this->assertTrue($result['success']);
        $blockinstance = \block_instance_by_id($this->instanceid);
        $this->assertSame(1, (int) $blockinstance->config->enable_quests);
    }

    /**
     * Rolling back a Missions-only run removes the created quests.
     */
    public function test_missions_step_run_can_be_rolled_back(): void {
        global $DB;

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'missions', '');
        $this->assertTrue($result['success']);

        $deleted = \block_playerhud\local\wizard::rollback($runid, $this->instanceid, $this->course->id);

        $this->assertGreaterThan(0, $deleted);
        $this->assertEquals(0, $DB->count_records('block_playerhud_quests', ['blockinstanceid' => $this->instanceid]));
    }

    /**
     * More candidate missions than the journey's mission count are trimmed down to the limit,
     * drawing from more than one candidate type rather than exhausting the first.
     */
    public function test_missions_step_are_capped_by_journey_size_and_stay_mixed(): void {
        global $DB;

        for ($i = 1; $i <= 4; $i++) {
            $this->create_item($this->instanceid, "Item $i");
        }

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'missions', '');

        $this->assertTrue($result['success']);
        // Short size caps at 3 missions, even though level (5/10/15) and unique-item (2/4)
        // milestones together offer 5 candidates.
        $this->assertSame(3, $result['counts']['quests']);

        $quests = array_values($DB->get_records('block_playerhud_quests', ['blockinstanceid' => $this->instanceid]));
        $types = array_unique(array_map(static fn($q): int => (int) $q->type, $quests));
        $this->assertGreaterThan(1, count($types), 'Selection must not be entirely one candidate type.');
    }

    /**
     * Every selected mission's reward_xp is overridden to a deterministic share of the XP room
     * (instead of each type's own hardcoded formula: level*20, items*30...), and the shares
     * always sum to exactly the gap — the division's remainder lands as a +1 bonus on the first
     * selected missions rather than being quietly lost. The shares themselves are computed once
     * up front by wizard_start in production (compute_shared_xp_shares()); this test replicates
     * that single call before driving the step, the same way the browser would forward it.
     */
    public function test_missions_step_reward_xp_is_an_even_share_of_the_gap(): void {
        global $DB;

        for ($i = 1; $i <= 4; $i++) {
            $this->create_item($this->instanceid, "Item $i");
        }

        [, $missionxpshares] = wizard_generate::compute_shared_xp_shares($this->instanceid, new \stdClass(), [
            'include_items' => false,
            'include_missions' => true,
            'include_pill' => false,
            'include_latepenalty' => false,
            'size' => 'short',
        ]);

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute(
            instanceid: $this->instanceid,
            courseid: $this->course->id,
            runid: $runid,
            steptype: 'missions',
            theme: '',
            missionxpshares: $missionxpshares
        );

        $this->assertTrue($result['success']);
        $quests = $DB->get_records('block_playerhud_quests', ['blockinstanceid' => $this->instanceid], 'id ASC');
        $rewards = array_values(array_map(static fn($q): int => (int) $q->reward_xp, $quests));
        // Empty economy: ceiling 100 * 20 = 2000, 3 missions selected -> base 666, remainder 2,
        // so the first 2 missions get 667 and the last gets 666. Sum is exactly 2000.
        $this->assertSame([667, 667, 666], $rewards);
        $this->assertSame(2000, array_sum($rewards));
    }

    /**
     * A level-milestone mission's name is re-flavoured for the chosen tone, replacing the
     * generic "Reach Level N" wording.
     */
    public function test_missions_step_names_are_tone_flavoured(): void {
        global $DB;

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $runid,
            'missions',
            '',
            '',
            'scifi'
        );

        $this->assertTrue($result['success']);
        $names = array_map(
            static fn($q): string => $q->name,
            $DB->get_records('block_playerhud_quests', ['blockinstanceid' => $this->instanceid])
        );
        $this->assertContains('Reach access level 5', $names);
    }

    /**
     * Activity-completion suggestions, filtered out of the wizard before, are now included: a
     * completion-enabled activity produces a tone-flavoured "complete this activity" mission.
     */
    public function test_missions_step_include_activity_completion(): void {
        global $CFG, $DB;

        $CFG->enablecompletion = 1;
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'name' => 'Intro Reading',
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);

        $coursecontext = \context_course::instance($course->id);
        $instanceid = (int) $DB->insert_record('block_instances', (object) [
            'blockname' => 'playerhud',
            'parentcontextid' => $coursecontext->id,
            'showinsubcontexts' => 0,
            'pagetypepattern' => 'course-view-*',
            'defaultregion' => 'side-pre',
            'defaultweight' => 0,
            'configdata' => base64_encode(serialize((object) [])),
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $runid = \block_playerhud\local\wizard::start_run($instanceid, 2, []);
        $result = wizard_run_step::execute($instanceid, $course->id, $runid, 'missions', '');

        $this->assertTrue($result['success']);
        $names = array_map(
            static fn($q): string => $q->name,
            $DB->get_records('block_playerhud_quests', ['blockinstanceid' => $instanceid])
        );
        $this->assertContains('Complete the trial: Intro Reading', $names);
    }

    /**
     * PlayerCoin and Avatars are mechanical (no AI/network) and create items with a manifest —
     * driven here as the browser would, one step at a time against the same run.
     */
    public function test_playercoin_and_avatars_steps_create_items_and_manifest(): void {
        global $DB;

        $runid = $this->start_empty_run();
        $playercoinresult = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'playercoin', '');
        $avatarsresult = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'avatars', '');

        $this->assertTrue($playercoinresult['success']);
        $this->assertTrue($avatarsresult['success']);
        $totalitems = $playercoinresult['counts']['items'] + $avatarsresult['counts']['items'];
        $this->assertGreaterThan(1, $totalitems);

        $items = $DB->get_records('block_playerhud_items', ['blockinstanceid' => $this->instanceid]);
        $this->assertCount($totalitems, $items);
        $this->assertTrue($DB->record_exists('block_playerhud_items', [
            'blockinstanceid' => $this->instanceid,
            'action_type' => 'playercoin',
        ]));

        // The items, plus the PlayerCoin's drop: with no news forum it waits unplaced, but it is
        // part of the run and is recorded so that undoing the run removes it.
        $manifest = $DB->get_records('block_playerhud_wizard_objects', ['runid' => $runid]);
        $this->assertCount(count($items) + 1, $manifest);
        $tables = array_count_values(array_column($manifest, 'objecttable'));
        $this->assertSame(count($items), $tables['block_playerhud_items']);
        $this->assertSame(1, $tables['block_playerhud_drops']);
    }

    /**
     * Running the "playercoin" step twice, in two different runs, must not duplicate the item
     * nor record it into the second run's manifest, since nothing new was actually created.
     */
    public function test_playercoin_step_is_idempotent_across_runs(): void {
        global $DB;

        $firstrunid = $this->start_empty_run();
        $first = wizard_run_step::execute($this->instanceid, $this->course->id, $firstrunid, 'playercoin', '');
        $this->assertSame(1, $first['counts']['items']);

        $secondrunid = $this->start_empty_run();
        $second = wizard_run_step::execute($this->instanceid, $this->course->id, $secondrunid, 'playercoin', '');
        $this->assertSame(0, $second['counts']['items']);

        $this->assertEquals(1, $DB->count_records('block_playerhud_items', [
            'blockinstanceid' => $this->instanceid,
            'action_type' => 'playercoin',
        ]));

        $manifest = $DB->get_records('block_playerhud_wizard_objects', ['runid' => $secondrunid]);
        $this->assertCount(0, $manifest);
    }

    /**
     * Rolling back a PlayerCoin + Avatars run removes the created items.
     */
    public function test_playercoin_and_avatars_steps_run_can_be_rolled_back(): void {
        global $DB;

        $runid = $this->start_empty_run();
        wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'playercoin', '');
        wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'avatars', '');

        $deleted = \block_playerhud\local\wizard::rollback($runid, $this->instanceid, $this->course->id);

        $this->assertGreaterThan(0, $deleted);
        $this->assertEquals(0, $DB->count_records('block_playerhud_items', ['blockinstanceid' => $this->instanceid]));
    }

    /**
     * When the course has a news forum, the "playercoin" step auto-distributes its drop into it
     * and records both the drop and the shortcode for rollback — undoing the run must remove the
     * item, the drop and strip the shortcode back out of the forum intro.
     */
    public function test_playercoin_step_auto_distributes_drop_and_rolls_back_cleanly(): void {
        global $DB;

        $forum = $this->getDataGenerator()->create_module('forum', [
            'course' => $this->course->id,
            'type'   => 'news',
            'intro'  => '',
        ]);

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'playercoin', '');
        $this->assertSame(1, $result['counts']['items']);

        $item = $DB->get_record('block_playerhud_items', [
            'blockinstanceid' => $this->instanceid,
            'action_type'     => 'playercoin',
        ], '*', MUST_EXIST);
        $drop = $DB->get_record('block_playerhud_drops', ['itemid' => $item->id], '*', MUST_EXIST);

        $introafter = $DB->get_field('forum', 'intro', ['id' => $forum->id]);
        $this->assertStringContainsString('[PLAYERHUD_DROP code=' . $drop->code . ' mode=image]', $introafter);

        $manifesttables = $DB->get_records_menu(
            'block_playerhud_wizard_objects',
            ['runid' => $runid],
            '',
            'id, objecttable'
        );
        $this->assertContains('block_playerhud_drops', $manifesttables);
        $this->assertCount(1, $DB->get_records('block_playerhud_wizard_shortcodes', ['runid' => $runid]));

        \block_playerhud\local\wizard::rollback($runid, $this->instanceid, $this->course->id);

        $this->assertFalse($DB->record_exists('block_playerhud_drops', ['id' => $drop->id]));
        $introrolledback = $DB->get_field('forum', 'intro', ['id' => $forum->id]);
        $this->assertStringNotContainsString('PLAYERHUD_DROP', (string) $introrolledback);
    }

    /**
     * The "comercio" step wires PlayerCoin<->Avatar Pack trades from whatever already exists in
     * the instance (not just this run's own creations), and records the trade plus its
     * requirement and reward rows into the manifest.
     */
    public function test_comercio_step_wires_playercoin_and_avatars_with_manifest(): void {
        global $DB;

        $this->create_item($this->instanceid, 'PlayerCoin', ['action_type' => 'playercoin']);
        $avatar = $this->create_item($this->instanceid, 'Fox', ['action_type' => 'avatar_profile']);

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'comercio', '');

        $this->assertTrue($result['success']);
        // One avatar yields 2 suggestions: the individual trade for it, plus the "bundle all
        // avatars" trade — see game::build_trade_suggestions().
        $this->assertSame(2, $result['counts']['trades']);

        $trades = $DB->get_records('block_playerhud_trades', ['blockinstanceid' => $this->instanceid]);
        $this->assertCount(2, $trades);
        foreach ($trades as $trade) {
            $this->assertSame(1, (int) $trade->onetime);
            $req = $DB->get_record('block_playerhud_trade_reqs', ['tradeid' => $trade->id], '*', MUST_EXIST);
            $this->assertGreaterThan(0, (int) $req->qty);
            $reward = $DB->get_record(
                'block_playerhud_trade_rewards',
                ['tradeid' => $trade->id, 'itemid' => $avatar->id],
                '*',
                MUST_EXIST
            );
            $this->assertSame($avatar->id, (int) $reward->itemid);
        }

        $manifesttables = array_column(
            $DB->get_records('block_playerhud_wizard_objects', ['runid' => $runid]),
            'objecttable'
        );
        $this->assertContains('block_playerhud_trades', $manifesttables);
        $this->assertContains('block_playerhud_trade_reqs', $manifesttables);
        $this->assertContains('block_playerhud_trade_rewards', $manifesttables);
    }

    /**
     * Running the "comercio" step twice, in two different runs, must not duplicate a trade that
     * already covers the same avatar.
     */
    public function test_comercio_step_is_idempotent_across_runs(): void {
        $this->create_item($this->instanceid, 'PlayerCoin', ['action_type' => 'playercoin']);
        $this->create_item($this->instanceid, 'Fox', ['action_type' => 'avatar_profile']);

        $firstrunid = $this->start_empty_run();
        $first = wizard_run_step::execute($this->instanceid, $this->course->id, $firstrunid, 'comercio', '');
        $this->assertGreaterThan(0, $first['counts']['trades']);

        $secondrunid = $this->start_empty_run();
        $second = wizard_run_step::execute($this->instanceid, $this->course->id, $secondrunid, 'comercio', '');
        $this->assertSame(0, $second['counts']['trades']);
    }

    /**
     * Rolling back a "comercio" run removes the trade and its requirement/reward rows.
     */
    public function test_comercio_step_run_can_be_rolled_back(): void {
        global $DB;

        $this->create_item($this->instanceid, 'PlayerCoin', ['action_type' => 'playercoin']);
        $this->create_item($this->instanceid, 'Fox', ['action_type' => 'avatar_profile']);

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'comercio', '');
        $this->assertTrue($result['success']);

        \block_playerhud\local\wizard::rollback($runid, $this->instanceid, $this->course->id);

        $this->assertEquals(0, $DB->count_records('block_playerhud_trades', ['blockinstanceid' => $this->instanceid]));
        $this->assertEquals(0, $DB->count_records('block_playerhud_trade_reqs', []));
        $this->assertEquals(0, $DB->count_records('block_playerhud_trade_rewards', []));
    }

    /**
     * The "pill" step creates the tone-specific Pill and Book items and spreads Pill drops
     * across every eligible activity per drop_distribution::compute_activity_quotas() — records
     * everything into the run's manifest. Deliberately creates no "collect them all" quest (see
     * generate_pill()'s docblock for why that would be a trap once the Pill<->Book trade exists).
     *
     * Also the regression test for the Page-module visibility bug: a Page's intro is never
     * shown unless the teacher explicitly enables "Display page description", so the shortcode
     * must land in content (always shown on the page's own view) instead.
     */
    public function test_pill_step_creates_items_and_distributes_with_manifest(): void {
        global $DB;

        $pages = [];
        for ($i = 0; $i < 5; $i++) {
            $pages[] = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        }

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $runid,
            'pill',
            '',
            '',
            'academic',
            'short',
            [],
            [],
            [],
            false,
            false,
            [],
            150
        );

        $this->assertTrue($result['success']);
        $this->assertSame(2, $result['counts']['items']);
        $this->assertSame(1, $result['counts']['trades']);
        $this->assertSame(1, $result['counts']['quests']);

        $pill = $DB->get_record('block_playerhud_items', [
            'blockinstanceid' => $this->instanceid,
            'action_type' => 'knowledge_pill',
        ], '*', MUST_EXIST);
        $this->assertSame('💊', $pill->image);
        $this->assertSame(0, (int) $pill->xp);
        $this->assertSame(0, (int) $pill->tradable);

        $book = $DB->get_record('block_playerhud_items', [
            'blockinstanceid' => $this->instanceid,
            'action_type' => 'knowledge_book',
        ], '*', MUST_EXIST);
        $this->assertSame('📚', $book->image);

        $drops = $DB->get_records('block_playerhud_drops', ['blockinstanceid' => $this->instanceid, 'itemid' => $pill->id]);
        $this->assertCount(5, $drops);
        $this->assertSame(11, array_sum(array_column($drops, 'maxusage')));
        foreach ($drops as $drop) {
            $this->assertSame(3600, (int) $drop->respawntime);
        }

        $this->assertEquals(1, $DB->count_records('block_playerhud_quests', ['blockinstanceid' => $this->instanceid]));

        $manifesttables = array_column(
            $DB->get_records('block_playerhud_wizard_objects', ['runid' => $runid]),
            'objecttable'
        );
        $this->assertContains('block_playerhud_items', $manifesttables);
        $this->assertContains('block_playerhud_drops', $manifesttables);
        $this->assertContains('block_playerhud_trades', $manifesttables);
        $this->assertContains('block_playerhud_quests', $manifesttables);
        $shortcoderows = $DB->get_records('block_playerhud_wizard_shortcodes', ['runid' => $runid]);
        $this->assertCount(5, $shortcoderows);

        // Every eligible activity here is a Page, so every shortcode must have landed in
        // content (always visible) rather than intro (hidden unless the teacher opts in).
        foreach ($shortcoderows as $row) {
            $this->assertSame('content', $row->field);
        }
        foreach ($pages as $page) {
            $content = $DB->get_field('page', 'content', ['id' => $page->id]);
            $this->assertStringContainsString('[PLAYERHUD_DROP', (string) $content);
        }
    }

    /**
     * Unchecking Pill's own "distribute into activities" flag still creates both items and the
     * drops the quotas call for, but places none of them in the activities — proving distribute
     * gates only generate_pill()'s own placement, independent of every other module.
     */
    public function test_pill_step_distribute_false_creates_drops_without_placing_them(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id,
            'content' => 'Original body.',
        ]);

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute(
            instanceid: $this->instanceid,
            courseid: $this->course->id,
            runid: $runid,
            steptype: 'pill',
            theme: '',
            tonekey: 'academic',
            pillbonusxp: 150,
            distribute: false
        );

        $this->assertTrue($result['success']);
        $this->assertSame(2, $result['counts']['items']);

        // One eligible activity: one drop carrying the whole quota, not placed anywhere.
        $drops = $DB->get_records('block_playerhud_drops');
        $this->assertCount(1, $drops);
        $this->assertSame(11, (int) reset($drops)->maxusage);
        $this->assertSame('Original body.', $DB->get_field('page', 'content', ['id' => $page->id]));
        $this->assertSame(0, $DB->count_records('block_playerhud_wizard_shortcodes', ['runid' => $runid]));
    }

    /**
     * The progress item's icon fits its name in every tone: the Sci-Fi "Neural Capsule" used to be a syringe, which
     * does not look like a capsule.
     *
     * @dataProvider pill_icon_provider
     * @param string $tonekey The narrative tone.
     * @param string $emoji The icon the item is created with.
     */
    public function test_pill_item_icon_fits_its_name_in_every_tone(string $tonekey, string $emoji): void {
        global $DB;

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute(
            instanceid: $this->instanceid,
            courseid: $this->course->id,
            runid: $runid,
            steptype: 'pill',
            theme: '',
            tonekey: $tonekey,
            pillbonusxp: 150,
            distribute: false
        );

        $this->assertTrue($result['success']);
        $pill = $DB->get_record('block_playerhud_items', [
            'blockinstanceid' => $this->instanceid,
            'action_type' => 'knowledge_pill',
        ], '*', MUST_EXIST);
        $this->assertSame($emoji, $pill->image);
    }

    /**
     * Tone and the icon of its progress item.
     *
     * @return array[] Tone key and emoji.
     */
    public static function pill_icon_provider(): array {
        return [
            'fantasy, potion' => ['fantasy', '🧪'],
            'sci-fi, capsule' => ['scifi', '💊'],
            'mystery, clipping' => ['mystery', '📰'],
            'academic, pill' => ['academic', '💊'],
        ];
    }

    /**
     * A course with no activities yet still gets the Pill's drops, six of them summing to the
     * course total of eleven, whether or not distribute is on: there is nowhere to place them.
     *
     * @dataProvider distribute_flag_provider
     * @param bool $distribute Value of the Pill card's checkbox.
     */
    public function test_pill_step_without_activities_keeps_six_pending_drops(bool $distribute): void {
        global $DB;

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute(
            instanceid: $this->instanceid,
            courseid: $this->course->id,
            runid: $runid,
            steptype: 'pill',
            theme: '',
            tonekey: 'academic',
            pillbonusxp: 150,
            distribute: $distribute
        );

        $this->assertTrue($result['success']);
        $uses = array_map(static fn($drop) => (int) $drop->maxusage, $DB->get_records('block_playerhud_drops'));
        rsort($uses);
        $this->assertSame([2, 2, 2, 2, 2, 1], $uses);
        $this->assertSame(0, $DB->count_records('block_playerhud_wizard_shortcodes', ['runid' => $runid]));
    }

    /**
     * Both values of a card's distribute checkbox.
     *
     * @return array
     */
    public static function distribute_flag_provider(): array {
        return ['distribute on' => [true], 'distribute off' => [false]];
    }

    /**
     * Rolling back a "pill" run removes the items and drops, and strips every shortcode back out
     * of the activities it was inserted into — here specifically content, since the only
     * eligible activity is a Page.
     */
    public function test_pill_step_run_can_be_rolled_back(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id,
            'content' => 'Original body.',
        ]);

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $runid,
            'pill',
            '',
            '',
            'academic',
            'short',
            [],
            [],
            [],
            false,
            false,
            [],
            150
        );
        $this->assertTrue($result['success']);

        \block_playerhud\local\wizard::rollback($runid, $this->instanceid, $this->course->id);

        $this->assertEquals(0, $DB->count_records('block_playerhud_items', ['blockinstanceid' => $this->instanceid]));
        $this->assertEquals(0, $DB->count_records('block_playerhud_drops', ['blockinstanceid' => $this->instanceid]));
        $this->assertEquals(0, $DB->count_records('block_playerhud_quests', ['blockinstanceid' => $this->instanceid]));
        $this->assertEquals(0, $DB->count_records('block_playerhud_trades', ['blockinstanceid' => $this->instanceid]));
        $content = $DB->get_field('page', 'content', ['id' => $page->id]);
        $this->assertSame('Original body.', $content);
    }

    /**
     * The last step of a run says how many of the run's drops are still unplaced, because their
     * XP is not obtainable until they are: with the distribute flag off the PlayerCoin's drop
     * waits, and the report must say so. A run whose drops were all placed adds no such note.
     */
    public function test_last_step_reports_the_drops_that_are_still_unplaced(): void {
        $this->getDataGenerator()->create_module('forum', ['course' => $this->course->id, 'type' => 'news', 'intro' => '']);
        $result = wizard_run_step::execute(
            instanceid: $this->instanceid,
            courseid: $this->course->id,
            runid: $this->start_empty_run(),
            steptype: 'playercoin',
            theme: '',
            islaststep: true,
            distribute: false
        );

        $this->assertSame(get_string('wizard_pending_drops_note', 'block_playerhud', 1), $result['message']);
    }

    /**
     * When the drop was placed there is nothing left to say.
     */
    public function test_last_step_adds_no_note_when_every_drop_was_placed(): void {
        $this->getDataGenerator()->create_module('forum', ['course' => $this->course->id, 'type' => 'news', 'intro' => '']);

        $result = wizard_run_step::execute(
            instanceid: $this->instanceid,
            courseid: $this->course->id,
            runid: $this->start_empty_run(),
            steptype: 'playercoin',
            theme: '',
            islaststep: true,
            distribute: true
        );

        $this->assertSame('', $result['message']);
    }

    /**
     * Undoing a run whose drops were never placed removes them as well: they are in the run's
     * manifest although no shortcode points at them.
     */
    public function test_run_with_unplaced_drops_can_be_rolled_back(): void {
        global $DB;

        $runid = $this->start_empty_run();
        foreach (['pill' => 'academic', 'secret_drops' => 'academic', 'playercoin' => ''] as $step => $tone) {
            $result = wizard_run_step::execute(
                instanceid: $this->instanceid,
                courseid: $this->course->id,
                runid: $runid,
                steptype: $step,
                theme: '',
                tonekey: $tone,
                pillbonusxp: 150,
                distribute: false
            );
            $this->assertTrue($result['success'], $step);
        }
        $this->assertGreaterThan(6, $DB->count_records('block_playerhud_drops', ['blockinstanceid' => $this->instanceid]));

        \block_playerhud\local\wizard::rollback($runid, $this->instanceid, $this->course->id);

        $this->assertEquals(0, $DB->count_records('block_playerhud_items', ['blockinstanceid' => $this->instanceid]));
        $this->assertEquals(0, $DB->count_records('block_playerhud_drops', ['blockinstanceid' => $this->instanceid]));
    }

    /**
     * Running the "pill" step twice, in two different runs, must not duplicate the item pair or
     * its drops.
     */
    public function test_pill_step_is_idempotent_across_runs(): void {
        $firstrunid = $this->start_empty_run();
        $first = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $firstrunid,
            'pill',
            '',
            '',
            'academic',
            'short',
            [],
            [],
            [],
            false,
            false,
            [],
            150
        );
        $this->assertSame(2, $first['counts']['items']);

        $secondrunid = $this->start_empty_run();
        $second = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $secondrunid,
            'pill',
            '',
            '',
            'academic',
            'short',
            [],
            [],
            [],
            false,
            false,
            [],
            150
        );
        $this->assertSame(0, $second['counts']['items']);
        $this->assertSame(0, $second['counts']['quests']);
        $this->assertSame(0, $second['counts']['trades']);
    }

    /**
     * The "pill" step wires the intrinsic Pill<->Book trade and its completion quest —
     * independent of the separate "comercio" step being run at all.
     */
    public function test_pill_step_wires_book_trade_and_quest(): void {
        global $DB;

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $runid,
            'pill',
            '',
            '',
            'academic',
            'short',
            [],
            [],
            [],
            false,
            false,
            [],
            150
        );

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['counts']['trades']);
        $this->assertSame(1, $result['counts']['quests']);

        $pill = $DB->get_record('block_playerhud_items', [
            'blockinstanceid' => $this->instanceid,
            'action_type' => 'knowledge_pill',
        ], '*', MUST_EXIST);
        $book = $DB->get_record('block_playerhud_items', [
            'blockinstanceid' => $this->instanceid,
            'action_type' => 'knowledge_book',
        ], '*', MUST_EXIST);

        $trade = $DB->get_record('block_playerhud_trades', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $req = $DB->get_record('block_playerhud_trade_reqs', ['tradeid' => $trade->id], '*', MUST_EXIST);
        $this->assertSame((int) $pill->id, (int) $req->itemid);
        $this->assertSame(10, (int) $req->qty);
        $reward = $DB->get_record('block_playerhud_trade_rewards', ['tradeid' => $trade->id], '*', MUST_EXIST);
        $this->assertSame((int) $book->id, (int) $reward->itemid);

        $quest = $DB->get_record('block_playerhud_quests', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $this->assertEquals(\block_playerhud\quest::TYPE_SPECIFIC_TRADE, (int) $quest->type);
        $this->assertSame('1', $quest->requirement);
        $this->assertSame((int) $trade->id, (int) $quest->req_itemid);
        $this->assertSame(150, (int) $quest->reward_xp);
    }

    /**
     * In the news forum's description the secret emoji sits in line in front of the intro's own words and the
     * PlayerCoin is an image on a line below them, whichever step runs first.
     *
     * @dataProvider news_forum_step_order_provider
     * @param string[] $steps The wizard steps to run, in order.
     */
    public function test_news_forum_intro_has_the_emoji_before_the_text_and_the_coin_below(array $steps): void {
        global $DB;

        $forum = $this->getDataGenerator()->create_module('forum', [
            'course' => $this->course->id,
            'type'   => 'news',
            'intro'  => 'Welcome to the course!',
        ]);

        $runid = $this->start_empty_run();
        foreach ($steps as $step) {
            wizard_run_step::execute($this->instanceid, $this->course->id, $runid, $step, '');
        }

        $this->assertMatchesRegularExpression(
            '/^\[PLAYERHUD_DROP code=\w+ mode=text text="💻"\]\nWelcome to the course!<br>'
                . '\[PLAYERHUD_DROP code=\w+ mode=image\]$/u',
            $DB->get_field('forum', 'intro', ['id' => $forum->id])
        );

        \block_playerhud\local\wizard::rollback($runid, $this->instanceid, $this->course->id);

        $this->assertSame('Welcome to the course!', $DB->get_field('forum', 'intro', ['id' => $forum->id]));
    }

    /**
     * Both orders of the two steps that write the news forum's description.
     *
     * @return array[] The steps to run.
     */
    public static function news_forum_step_order_provider(): array {
        return [
            'coin then emoji' => [['playercoin', 'secret_drops']],
            'emoji then coin' => [['secret_drops', 'playercoin']],
        ];
    }

    /**
     * The "secret_drops" step creates a tone-specific item flagged secret=1, worth 0 XP and
     * non-tradable, and plants a single one-time drop for it in the course's news forum, in
     * mode=text with a generic emoji label so it blends into the forum's own intro instead of
     * showing up as an obvious card.
     */
    public function test_secret_drops_step_creates_item_and_plants_drop_in_news_forum(): void {
        global $DB;

        $forum = $this->getDataGenerator()->create_module('forum', [
            'course' => $this->course->id,
            'type'   => 'news',
            'intro'  => 'Welcome to the course!',
        ]);

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'secret_drops', '');

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['counts']['items']);

        $item = $DB->get_record('block_playerhud_items', [
            'blockinstanceid' => $this->instanceid,
            'name' => 'Lost Relic',
        ], '*', MUST_EXIST);
        $this->assertSame(1, (int) $item->secret);
        $this->assertSame(0, (int) $item->xp);
        $this->assertSame(0, (int) $item->tradable);

        $drop = $DB->get_record(
            'block_playerhud_drops',
            ['blockinstanceid' => $this->instanceid, 'itemid' => $item->id],
            '*',
            MUST_EXIST
        );
        $this->assertSame(1, (int) $drop->maxusage);

        $forumintro = $DB->get_field('forum', 'intro', ['id' => $forum->id]);
        $this->assertStringContainsString('[PLAYERHUD_DROP code=' . $drop->code . ' mode=text text="💻"]', $forumintro);
        $this->assertStringContainsString('Welcome to the course!', $forumintro);

        $manifesttables = array_column(
            $DB->get_records('block_playerhud_wizard_objects', ['runid' => $runid]),
            'objecttable'
        );
        $this->assertContains('block_playerhud_items', $manifesttables);
        $this->assertContains('block_playerhud_drops', $manifesttables);
        $shortcoderow = $DB->get_record('block_playerhud_wizard_shortcodes', ['runid' => $runid], '*', MUST_EXIST);
        $this->assertSame('intro', $shortcoderow->field);
    }

    /**
     * When the course has no news forum, the item is still created with its drop, which waits
     * in "Distribute drops" — same tolerance as generate_playercoin()'s own "no forum" case.
     */
    public function test_secret_drops_step_keeps_a_pending_drop_without_news_forum(): void {
        global $DB;

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'secret_drops', '');

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['counts']['items']);
        $this->assertEquals(1, $DB->count_records('block_playerhud_drops'));
        $this->assertSame(0, $DB->count_records('block_playerhud_wizard_shortcodes', ['runid' => $runid]));
    }

    /**
     * Unchecking Secret Drops' own "distribute into activities" flag still creates the item and
     * its drop, but does not plant the drop in the news forum.
     */
    public function test_secret_drops_step_distribute_false_keeps_the_drop_out_of_the_forum(): void {
        global $DB;

        $forum = $this->getDataGenerator()->create_module('forum', [
            'course' => $this->course->id,
            'type'   => 'news',
            'intro'  => 'Welcome',
        ]);

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute(
            instanceid: $this->instanceid,
            courseid: $this->course->id,
            runid: $runid,
            steptype: 'secret_drops',
            theme: '',
            distribute: false
        );

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['counts']['items']);
        $this->assertEquals(1, $DB->count_records('block_playerhud_drops'));
        $this->assertSame('Welcome', $DB->get_field('forum', 'intro', ['id' => $forum->id]));
        $this->assertSame(0, $DB->count_records('block_playerhud_wizard_shortcodes', ['runid' => $runid]));
    }

    /**
     * Running the "secret_drops" step twice, in two different runs, must not duplicate the item
     * or its drop.
     */
    public function test_secret_drops_step_is_idempotent_across_runs(): void {
        $firstrunid = $this->start_empty_run();
        $first = wizard_run_step::execute($this->instanceid, $this->course->id, $firstrunid, 'secret_drops', '');
        $this->assertSame(1, $first['counts']['items']);

        $secondrunid = $this->start_empty_run();
        $second = wizard_run_step::execute($this->instanceid, $this->course->id, $secondrunid, 'secret_drops', '');
        $this->assertSame(0, $second['counts']['items']);
    }

    /**
     * Rolling back a "secret_drops" run removes the item and drop, and strips the shortcode back
     * out of the news forum's intro.
     */
    public function test_secret_drops_step_run_can_be_rolled_back(): void {
        global $DB;

        $forum = $this->getDataGenerator()->create_module('forum', [
            'course' => $this->course->id,
            'type'   => 'news',
            'intro'  => 'Original intro.',
        ]);

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'secret_drops', '');
        $this->assertTrue($result['success']);

        \block_playerhud\local\wizard::rollback($runid, $this->instanceid, $this->course->id);

        $this->assertEquals(0, $DB->count_records('block_playerhud_items', ['blockinstanceid' => $this->instanceid]));
        $this->assertEquals(0, $DB->count_records('block_playerhud_drops', ['blockinstanceid' => $this->instanceid]));
        $introafter = $DB->get_field('forum', 'intro', ['id' => $forum->id]);
        $this->assertStringNotContainsString('PLAYERHUD_DROP', (string) $introafter);
    }

    /**
     * The "ranking" step turns the block's ranking setting on when it is off, merging into the
     * existing config object rather than replacing it (proven here with a pre-existing,
     * unrelated config value that must survive untouched).
     */
    public function test_ranking_step_turns_on_when_off(): void {
        $instanceid = $this->create_block_instance(['enable_ranking' => 0, 'enable_items' => 0]);

        $runid = \block_playerhud\local\wizard::start_run($instanceid, 2, []);
        $result = wizard_run_step::execute($instanceid, $this->course->id, $runid, 'ranking', '');

        $this->assertTrue($result['success']);
        $blockinstance = \block_instance_by_id($instanceid);
        $this->assertSame(1, (int) $blockinstance->config->enable_ranking);
        $this->assertSame(0, (int) $blockinstance->config->enable_items);
    }

    /**
     * Ranking already on is left untouched (no unnecessary config write).
     */
    public function test_ranking_step_noop_when_already_on(): void {
        $instanceid = $this->create_block_instance(['enable_ranking' => 1]);

        $runid = \block_playerhud\local\wizard::start_run($instanceid, 2, []);
        $result = wizard_run_step::execute($instanceid, $this->course->id, $runid, 'ranking', '');

        $this->assertTrue($result['success']);
        $blockinstance = \block_instance_by_id($instanceid);
        $this->assertSame(1, (int) $blockinstance->config->enable_ranking);
    }

    /**
     * The "latepenalty" step creates the Deadline Extension item and an early "reach level 2"
     * quest that rewards it, recording both into the run's manifest. Requires local_latepenalty.
     */
    public function test_latepenalty_step_creates_item_and_quest_with_manifest(): void {
        global $DB;
        if (!class_exists('\local_latepenalty\recalculator')) {
            $this->markTestSkipped('Requires local_latepenalty.');
        }

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $runid,
            'latepenalty',
            '',
            '',
            'fantasy',
            'short',
            [],
            [],
            [],
            false,
            false,
            [],
            0,
            40
        );

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['counts']['items']);
        $this->assertSame(1, $result['counts']['quests']);

        $item = $DB->get_record('block_playerhud_items', [
            'blockinstanceid' => $this->instanceid,
            'action_type' => 'deadline_extension',
        ], '*', MUST_EXIST);
        $this->assertSame(0, (int) $item->xp);
        $this->assertSame(0, (int) $item->tradable);
        $this->assertSame(['days' => 2, 'cmid' => 0], json_decode($item->action_value, true));

        $quest = $DB->get_record('block_playerhud_quests', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $this->assertEquals(\block_playerhud\quest::TYPE_LEVEL, (int) $quest->type);
        $this->assertSame('2', $quest->requirement);
        $this->assertSame((int) $item->id, (int) $quest->reward_itemid);
        $this->assertSame(40, (int) $quest->reward_xp);

        $manifesttables = array_column(
            $DB->get_records('block_playerhud_wizard_objects', ['runid' => $runid]),
            'objecttable'
        );
        $this->assertContains('block_playerhud_items', $manifesttables);
        $this->assertContains('block_playerhud_quests', $manifesttables);
    }

    /**
     * Running the "latepenalty" step twice, in two different runs, must not duplicate the item
     * or quest.
     */
    public function test_latepenalty_step_is_idempotent_across_runs(): void {
        if (!class_exists('\local_latepenalty\recalculator')) {
            $this->markTestSkipped('Requires local_latepenalty.');
        }

        $firstrunid = $this->start_empty_run();
        $first = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $firstrunid,
            'latepenalty',
            '',
            '',
            'fantasy',
            'short',
            [],
            [],
            [],
            false,
            false,
            [],
            0,
            40
        );
        $this->assertSame(1, $first['counts']['items']);

        $secondrunid = $this->start_empty_run();
        $second = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $secondrunid,
            'latepenalty',
            '',
            '',
            'fantasy',
            'short',
            [],
            [],
            [],
            false,
            false,
            [],
            0,
            40
        );
        $this->assertSame(0, $second['counts']['items']);
        $this->assertSame(0, $second['counts']['quests']);
    }

    /**
     * Rolling back a "latepenalty" run removes the item and quest.
     */
    public function test_latepenalty_step_run_can_be_rolled_back(): void {
        global $DB;
        if (!class_exists('\local_latepenalty\recalculator')) {
            $this->markTestSkipped('Requires local_latepenalty.');
        }

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $runid,
            'latepenalty',
            '',
            '',
            'fantasy',
            'short',
            [],
            [],
            [],
            false,
            false,
            [],
            0,
            40
        );
        $this->assertTrue($result['success']);

        \block_playerhud\local\wizard::rollback($runid, $this->instanceid, $this->course->id);

        $this->assertEquals(0, $DB->count_records('block_playerhud_items', ['blockinstanceid' => $this->instanceid]));
        $this->assertEquals(0, $DB->count_records('block_playerhud_quests', ['blockinstanceid' => $this->instanceid]));
    }

    /**
     * Without local_latepenalty installed, the step is a clean no-op — no item, no quest. Only
     * meaningful (and only runs) in an environment where the plugin is absent, the inverse of
     * every other Latepenalty test in this file.
     */
    public function test_latepenalty_step_noop_when_not_installed(): void {
        if (class_exists('\local_latepenalty\recalculator')) {
            $this->markTestSkipped('Only relevant when local_latepenalty is absent.');
        }

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'latepenalty', '');

        $this->assertTrue($result['success']);
        $this->assertSame(0, $result['counts']['items']);
        $this->assertSame(0, $result['counts']['quests']);
    }

    /**
     * The "latepenalty" step wires the PlayerCoin<->Deadline Extension trade as part of
     * generating the item, when PlayerCoin already exists — no separate "comercio" step
     * required. Requires local_latepenalty (for the item).
     */
    public function test_latepenalty_step_wires_playercoin_trade(): void {
        global $DB;
        if (!class_exists('\local_latepenalty\recalculator')) {
            $this->markTestSkipped('Requires local_latepenalty.');
        }

        $coin = $this->create_item($this->instanceid, 'PlayerCoin', ['action_type' => 'playercoin']);

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'latepenalty', '');

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['counts']['trades']);

        $item = $DB->get_record('block_playerhud_items', [
            'blockinstanceid' => $this->instanceid,
            'action_type' => 'deadline_extension',
        ], '*', MUST_EXIST);
        $trade = $DB->get_record('block_playerhud_trades', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $req = $DB->get_record('block_playerhud_trade_reqs', ['tradeid' => $trade->id], '*', MUST_EXIST);
        $this->assertSame((int) $coin->id, (int) $req->itemid);
        $this->assertSame(20, (int) $req->qty);
        $reward = $DB->get_record('block_playerhud_trade_rewards', ['tradeid' => $trade->id], '*', MUST_EXIST);
        $this->assertSame((int) $item->id, (int) $reward->itemid);
    }

    /**
     * RPG Classes is mechanical (no AI/network): creates 3 classes, a fixed Chapter 1 with 6
     * nodes and choices, and records everything into the run's manifest.
     */
    public function test_rpg_step_creates_classes_and_chapter_with_manifest(): void {
        global $DB;

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'rpg', '', '', 'fantasy');

        $this->assertTrue($result['success']);
        $this->assertSame(3, $result['counts']['classes']);
        $this->assertSame(1, $result['counts']['chapters']);

        $classes = $DB->get_records('block_playerhud_classes', ['blockinstanceid' => $this->instanceid]);
        $this->assertCount(3, $classes);

        $chapters = $DB->get_records('block_playerhud_chapters', ['blockinstanceid' => $this->instanceid]);
        $this->assertCount(1, $chapters);
        $chapter = reset($chapters);

        $nodes = $DB->get_records('block_playerhud_story_nodes', ['chapterid' => $chapter->id]);
        $this->assertCount(6, $nodes);

        $nodeids = array_keys($nodes);
        [$insql, $inparams] = $DB->get_in_or_equal($nodeids, SQL_PARAMS_NAMED);
        $choices = $DB->get_records_select('block_playerhud_choices', "nodeid $insql", $inparams);
        $this->assertCount(6, $choices, '1 (continue) + 2 (help/direct) + 3 (class picks) = 6.');

        $classchoices = array_filter($choices, static fn($choice): bool => (int) $choice->set_class_id > 0);
        $this->assertCount(3, $classchoices, 'Exactly the 3 archetype-selection choices set a class.');
        $assignedclassids = array_map(static fn($choice): int => (int) $choice->set_class_id, $classchoices);
        sort($assignedclassids);
        $expectedclassids = array_map('intval', array_keys($classes));
        sort($expectedclassids);
        $this->assertSame($expectedclassids, $assignedclassids, 'Each of the 3 classes is assignable.');

        $manifest = $DB->get_records('block_playerhud_wizard_objects', ['runid' => $runid]);
        $this->assertCount(3 + 1 + 6 + 6, $manifest, 'classes + chapter + nodes + choices.');
    }

    /**
     * Requesting RPG also ensures the block's own enable_rpg setting is on — a teacher who had
     * the Classes/Chapters tabs turned off still sees what the wizard just generated there.
     */
    public function test_rpg_step_ensures_enable_rpg_is_on(): void {
        \block_instance_by_id($this->instanceid)->instance_config_save((object) ['enable_rpg' => 0]);

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'rpg', '', '', 'fantasy');

        $this->assertTrue($result['success']);
        $blockinstance = \block_instance_by_id($this->instanceid);
        $this->assertSame(1, (int) $blockinstance->config->enable_rpg);
    }

    /**
     * Even on the idempotent skip path (Chapter 1 already exists for this tone, so nothing new
     * is created), checking the RPG box is still the teacher's intent to see those tabs — reached
     * directly since generate_rpg_classes() itself (not the step dispatch) owns this behavior.
     */
    public function test_rpg_ensures_enable_rpg_is_on_even_when_already_generated(): void {
        wizard_generate::generate_rpg_classes($this->instanceid, $this->course->id, 'fantasy', 0);
        \block_instance_by_id($this->instanceid)->instance_config_save((object) ['enable_rpg' => 0]);

        $result = wizard_generate::generate_rpg_classes($this->instanceid, $this->course->id, 'fantasy', 0);

        $this->assertSame('', $result['chapter_title'], 'Idempotent skip: nothing new created.');
        $blockinstance = \block_instance_by_id($this->instanceid);
        $this->assertSame(1, (int) $blockinstance->config->enable_rpg);
    }

    /**
     * Running the "rpg" step twice, in two different runs, with the same tone must not
     * duplicate anything.
     */
    public function test_rpg_step_is_idempotent_across_runs(): void {
        global $DB;

        $firstrunid = $this->start_empty_run();
        $first = wizard_run_step::execute($this->instanceid, $this->course->id, $firstrunid, 'rpg', '', '', 'fantasy');
        $this->assertSame(3, $first['counts']['classes']);
        $this->assertSame(1, $first['counts']['chapters']);

        $secondrunid = $this->start_empty_run();
        $second = wizard_run_step::execute($this->instanceid, $this->course->id, $secondrunid, 'rpg', '', '', 'fantasy');
        $this->assertSame(0, $second['counts']['classes']);
        $this->assertSame(0, $second['counts']['chapters']);

        $this->assertEquals(3, $DB->count_records('block_playerhud_classes', ['blockinstanceid' => $this->instanceid]));
        $this->assertEquals(1, $DB->count_records('block_playerhud_chapters', ['blockinstanceid' => $this->instanceid]));

        $manifest = $DB->get_records('block_playerhud_wizard_objects', ['runid' => $secondrunid]);
        $this->assertCount(0, $manifest);
    }

    /**
     * Rolling back an "rpg" run removes the classes, chapter, nodes and choices.
     */
    public function test_rpg_step_run_can_be_rolled_back(): void {
        global $DB;

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'rpg', '', '', 'fantasy');
        $this->assertTrue($result['success']);

        $deleted = \block_playerhud\local\wizard::rollback($runid, $this->instanceid, $this->course->id);

        $this->assertGreaterThan(0, $deleted);
        $this->assertEquals(0, $DB->count_records('block_playerhud_classes', ['blockinstanceid' => $this->instanceid]));
        $this->assertEquals(0, $DB->count_records('block_playerhud_chapters', ['blockinstanceid' => $this->instanceid]));
        $this->assertEquals(0, $DB->count_records('block_playerhud_story_nodes', []));
        $this->assertEquals(0, $DB->count_records('block_playerhud_choices', []));
    }

    /**
     * A different tone key produces a different chapter, coexisting with the first.
     */
    public function test_rpg_step_different_tone_produces_different_chapter(): void {
        global $DB;

        $firstrunid = $this->start_empty_run();
        wizard_run_step::execute($this->instanceid, $this->course->id, $firstrunid, 'rpg', '', '', 'fantasy');

        $secondrunid = $this->start_empty_run();
        $scifi = wizard_run_step::execute($this->instanceid, $this->course->id, $secondrunid, 'rpg', '', '', 'scifi');

        $this->assertSame(3, $scifi['counts']['classes'], 'Sci-Fi has different names, so nothing is skipped.');
        $this->assertSame(1, $scifi['counts']['chapters']);
        $this->assertEquals(2, $DB->count_records('block_playerhud_chapters', ['blockinstanceid' => $this->instanceid]));
        $this->assertEquals(6, $DB->count_records('block_playerhud_classes', ['blockinstanceid' => $this->instanceid]));
    }

    /**
     * The "progress_item" step is mechanical (no AI/network): creates a themed item with an
     * infinite, cooldown-based drop, independent of RPG Classes, with a manifest.
     */
    public function test_progress_item_step_creates_item_and_drop_with_manifest(): void {
        global $DB;

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'progress_item', '', '', 'fantasy');

        $this->assertTrue($result['success']);
        $expectedname = get_string('wizard_progress_item_name_fantasy', 'block_playerhud');
        $this->assertSame(1, $result['counts']['items']);

        $item = $DB->get_record('block_playerhud_items', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $this->assertSame($expectedname, $item->name);
        $this->assertEquals(0, $item->xp);
        $this->assertEquals(0, $item->tradable);

        $drop = $DB->get_record('block_playerhud_drops', ['itemid' => $item->id], '*', MUST_EXIST);
        $this->assertEquals(0, $drop->maxusage);
        $this->assertEquals(3600, $drop->respawntime);

        $manifest = $DB->get_records('block_playerhud_wizard_objects', ['runid' => $runid]);
        $this->assertCount(2, $manifest, 'item + drop.');
    }

    /**
     * Running the "progress_item" step twice, in two different runs, must not duplicate
     * anything.
     */
    public function test_progress_item_step_is_idempotent_across_runs(): void {
        global $DB;

        $firstrunid = $this->start_empty_run();
        $first = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $firstrunid,
            'progress_item',
            '',
            '',
            'fantasy'
        );
        $this->assertSame(1, $first['counts']['items']);

        $secondrunid = $this->start_empty_run();
        $second = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $secondrunid,
            'progress_item',
            '',
            '',
            'fantasy'
        );
        $this->assertSame(0, $second['counts']['items']);

        $this->assertEquals(1, $DB->count_records('block_playerhud_items', ['blockinstanceid' => $this->instanceid]));
    }

    /**
     * Rolling back a "progress_item" run removes the item and its drop.
     */
    public function test_progress_item_step_run_can_be_rolled_back(): void {
        global $DB;

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'progress_item', '', '', 'fantasy');
        $this->assertTrue($result['success']);

        $deleted = \block_playerhud\local\wizard::rollback($runid, $this->instanceid, $this->course->id);

        $this->assertGreaterThan(0, $deleted);
        $this->assertEquals(0, $DB->count_records('block_playerhud_items', ['blockinstanceid' => $this->instanceid]));
    }

    /**
     * Checking only the progress item (independent of RPG or Items & Trade) feeds its drop into
     * the same run's "auto_distribute" step, exactly as the browser forwards drop_ids between
     * steps.
     */
    public function test_progress_item_step_feeds_into_auto_distribute(): void {
        $runid = $this->start_empty_run();
        $progressresult = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $runid,
            'progress_item',
            '',
            '',
            'fantasy'
        );

        $distributeresult = wizard_run_step::execute(
            instanceid: $this->instanceid,
            courseid: $this->course->id,
            runid: $runid,
            steptype: 'auto_distribute',
            theme: '',
            tonekey: 'fantasy',
            dropids: $progressresult['drop_ids']
        );

        $this->assertTrue($distributeresult['success']);
        // The PHPUnit test course has no activities, so distribution is skipped with a message —
        // proving the progress item's drop actually reached the auto-distribute step.
        $this->assertSame(
            get_string('wizard_distribute_no_activities', 'block_playerhud'),
            $distributeresult['message']
        );
    }

    /**
     * Regression test for the Page-module visibility bug: a Page's intro is never shown unless
     * the teacher explicitly enables "Display page description", so distribute_drops() must
     * target content (always shown on the page's own view) instead when the best-matching
     * activity is a Page — same fix as generate_pill(), exercised here via the progress item
     * since it needs no AI key.
     */
    public function test_auto_distribute_step_targets_page_content_not_intro(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id,
            'name' => 'Crystals',
            'content' => 'Original body.',
        ]);

        $runid = $this->start_empty_run();
        $progressresult = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $runid,
            'progress_item',
            '',
            '',
            'fantasy'
        );
        $distributeresult = wizard_run_step::execute(
            instanceid: $this->instanceid,
            courseid: $this->course->id,
            runid: $runid,
            steptype: 'auto_distribute',
            theme: '',
            tonekey: 'fantasy',
            dropids: $progressresult['drop_ids']
        );

        $this->assertTrue($distributeresult['success']);
        $this->assertSame('', $distributeresult['message']);

        $content = $DB->get_field('page', 'content', ['id' => $page->id]);
        $this->assertStringContainsString('[PLAYERHUD_DROP', (string) $content);
        $this->assertStringContainsString('Original body.', (string) $content);

        $intro = $DB->get_field('page', 'intro', ['id' => $page->id]);
        $this->assertStringNotContainsString('PLAYERHUD_DROP', (string) $intro);

        $shortcoderow = $DB->get_record('block_playerhud_wizard_shortcodes', ['runid' => $runid], '*', MUST_EXIST);
        $this->assertSame('content', $shortcoderow->field);
    }

    /**
     * Auto-distributing a drop must rename it to the activity it actually landed in — otherwise
     * the drops management table's "Location / Name" column keeps showing the item's own name,
     * useless for finding where a drop physically is. Uses a page name deliberately different
     * from the item's own name so a pass can only mean a real rename, not a coincidence.
     */
    public function test_auto_distribute_step_renames_drop_to_its_activity(): void {
        global $DB;

        $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id,
            'name' => 'Reactor Room',
            'content' => 'Original body.',
        ]);

        $runid = $this->start_empty_run();
        $progressresult = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $runid,
            'progress_item',
            '',
            '',
            'scifi'
        );
        $distributeresult = wizard_run_step::execute(
            instanceid: $this->instanceid,
            courseid: $this->course->id,
            runid: $runid,
            steptype: 'auto_distribute',
            theme: '',
            tonekey: 'scifi',
            dropids: $progressresult['drop_ids']
        );

        $this->assertTrue($distributeresult['success']);
        $this->assertSame('', $distributeresult['message']);

        $itemname = get_string('wizard_progress_item_name_scifi', 'block_playerhud');
        $item = $DB->get_record(
            'block_playerhud_items',
            ['blockinstanceid' => $this->instanceid, 'name' => $itemname],
            '*',
            MUST_EXIST
        );
        $drop = $DB->get_record('block_playerhud_drops', ['itemid' => $item->id], '*', MUST_EXIST);

        $this->assertSame('Reactor Room', $drop->name);
        $this->assertNotSame($itemname, $drop->name);
    }

    /**
     * Regression test for the security-audit finding: execute() only checked
     * block/playerhud:manage on the instance's own block context, never that the block instance
     * actually belongs to the client-supplied courseid. A teacher who owns one instance could
     * swap courseid for an unrelated course and have steps like "missions" read that course's
     * own activity structure through get_fast_modinfo($courseid).
     */
    public function test_execute_rejects_a_foreign_courseid(): void {
        $othercourse = $this->getDataGenerator()->create_course();
        $runid = $this->start_empty_run();

        $this->expectException(\moodle_exception::class);
        wizard_run_step::execute($this->instanceid, $othercourse->id, $runid, 'playercoin', '');
    }

    /**
     * The character chapter the RPG step builds, with its scenes and choices, carries its
     * creation time.
     */
    public function test_rpg_stamps_the_chapter_scenes_and_choices_it_creates(): void {
        global $DB;
        $before = time();

        wizard_generate::generate_rpg_classes($this->instanceid, $this->course->id, 'fantasy', 0);

        $chapter = $DB->get_record('block_playerhud_chapters', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $nodes = $DB->get_records('block_playerhud_story_nodes', ['chapterid' => $chapter->id]);
        [$insql, $params] = $DB->get_in_or_equal(array_keys($nodes));
        $choices = $DB->get_records_select('block_playerhud_choices', "nodeid $insql", $params);
        $this->assertNotEmpty($nodes);
        $this->assertNotEmpty($choices);
        foreach (array_merge([$chapter], $nodes, $choices) as $row) {
            $this->assertGreaterThanOrEqual($before, (int) $row->timecreated);
            $this->assertEquals($row->timecreated, $row->timemodified);
        }
    }

    /**
     * Beats the AI wrote with markup go to the browser and come back without failing either validation.
     */
    public function test_story_outline_step_returns_beats_the_next_step_accepts(): void {
        $count = \block_playerhud\local\xp_budget::compute_chapter_count('short') - 1;
        $beats = array_fill(0, $count, 'The <strong>hero</strong> leaves.');
        $this->answer_next_ai_request(json_encode(['beats' => $beats]));

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'story_outline', 'I <3 history');
        $cleaned = external_api::clean_returnvalue(wizard_run_step::execute_returns(), $result);

        $this->assertTrue($cleaned['success'], $cleaned['message'] ?? '');
        $this->assertSame(array_fill(0, $count, 'The hero leaves.'), $cleaned['arc_beats']);
    }

    /**
     * A run that was undone must not be resumed: what it created from there on would be out of the history, with no way
     * to undo it.
     */
    public function test_wizard_run_step_rejects_a_run_that_was_undone(): void {
        global $DB;

        $runid = $this->start_empty_run();
        \block_playerhud\local\wizard::rollback($runid, $this->instanceid, (int) $this->course->id);

        try {
            wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'playercoin', '');
            $this->fail('The undone run was resumed.');
        } catch (\moodle_exception $e) {
            $this->assertSame('wizard_run_undone', $e->errorcode);
        }

        $this->assertSame(0, $DB->count_records('block_playerhud_items', ['blockinstanceid' => $this->instanceid]));
        $this->assertSame('rolledback', $DB->get_field('block_playerhud_wizard_runs', 'status', ['id' => $runid]));
    }

    /**
     * A chapter step asked for again, because the browser lost its answer, returns the same answer and
     * neither calls the AI nor writes a second chapter. Another chapter of the same run is still written.
     *
     * @param string $steptype The step that writes a chapter.
     * @param int $items Progress items the first run of the step reports.
     * @dataProvider chapter_step_provider
     */
    public function test_chapter_step_asked_for_again_does_not_write_a_second_chapter(string $steptype, int $items): void {
        global $DB;

        $story = '{"title":"The tower","nodes":[{"index":0,"content":"Start","is_start":true}]}';
        $where = ['blockinstanceid' => $this->instanceid];
        $runid = $this->start_empty_run();
        $run = fn(string $step): array => external_api::clean_returnvalue(
            wizard_run_step::execute_returns(),
            wizard_run_step::execute($this->instanceid, $this->course->id, $runid, $step, 'history', '', 'fantasy')
        );

        $this->answer_next_ai_request($story);
        $first = $run($steptype);
        $this->assertTrue($first['success'], $first['message'] ?? '');
        $this->assertSame(1, $first['counts']['chapters']);
        $this->assertSame($items, $first['counts']['items']);
        $this->assertSame(1, $DB->count_records('block_playerhud_chapters', $where));

        // Ready to answer: a second call to the AI would succeed and write another chapter.
        $this->answer_next_ai_request($story);
        $this->assertSame($first, $run($steptype));
        $this->assertSame(1, $DB->count_records('block_playerhud_chapters', $where));
        $this->assertSame(1, $DB->count_records('block_playerhud_ai_logs', $where));

        $this->assertTrue($run('story_chapter_2')['success']);
        $this->assertSame(2, $DB->count_records('block_playerhud_chapters', $where));

        // The answer of the earlier step is still kept after a later one.
        $this->assertSame($first, $run($steptype));
        $this->assertSame(2, $DB->count_records('block_playerhud_chapters', $where));
    }

    /**
     * The steps that write one AI chapter.
     *
     * @return array[]
     */
    public static function chapter_step_provider(): array {
        return [
            'chapter of the arc' => ['story_chapter_1', 0],
            'single next chapter' => ['next_chapter', 1],
        ];
    }

    /**
     * The progress item step asked for again still hands over its drop, so the distribution step places it.
     * A new run, which created nothing, hands over none.
     */
    public function test_progress_item_step_asked_for_again_returns_its_drop(): void {
        global $DB;

        $runid = $this->start_empty_run();
        $first = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'progress_item', '', '', 'fantasy');
        $this->assertCount(1, $first['drop_ids']);

        $again = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'progress_item', '', '', 'fantasy');
        $this->assertSame($first, $again);
        $this->assertSame(1, $DB->count_records('block_playerhud_drops', ['blockinstanceid' => $this->instanceid]));

        $other = $this->start_empty_run();
        $new = wizard_run_step::execute($this->instanceid, $this->course->id, $other, 'progress_item', '', '', 'fantasy');
        $this->assertSame([], $new['drop_ids']);
    }

    /**
     * A step that failed is not taken as done: asked for again, it runs.
     */
    public function test_failed_step_runs_again(): void {
        global $DB;

        foreach (['apikey_gemini', 'apikey_groq', 'apikey_openai'] as $key) {
            set_config($key, '', 'block_playerhud');
        }
        $runid = $this->start_empty_run();
        $failed = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'story_chapter_1', 'history');
        $this->assertFalse($failed['success']);

        $this->answer_next_ai_request('{"title":"The tower","nodes":[{"index":0,"content":"Start","is_start":true}]}');
        $second = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'story_chapter_1', 'history');
        $this->assertTrue($second['success'], $second['message'] ?? '');
        $this->assertSame(1, $DB->count_records('block_playerhud_chapters', ['blockinstanceid' => $this->instanceid]));
    }

    /**
     * The last step asked for again still closes the run.
     */
    public function test_last_step_asked_for_again_closes_the_run(): void {
        global $DB;

        $runid = $this->start_empty_run();
        wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'ranking', '');
        $this->assertSame('running', $DB->get_field('block_playerhud_wizard_runs', 'status', ['id' => $runid]));

        wizard_run_step::execute(
            instanceid: $this->instanceid,
            courseid: $this->course->id,
            runid: $runid,
            steptype: 'ranking',
            theme: '',
            islaststep: true
        );
        $this->assertSame('done', $DB->get_field('block_playerhud_wizard_runs', 'status', ['id' => $runid]));
    }

    /**
     * A step asked for again while the first request still works waits for it, and then finds it done or undone.
     */
    public function test_step_reads_the_run_only_after_getting_its_lock(): void {
        global $DB;

        $runid = $this->start_empty_run();
        $saved = [
            'counts' => ['items' => 0, 'quests' => 0, 'trades' => 0, 'chapters' => 1, 'classes' => 0],
            'drop_ids' => [], 'message' => '', 'arc_beats' => [],
        ];
        \block_playerhud\tests\recording_lock_factory::start(
            fn() => \block_playerhud\local\wizard::save_step_result($runid, 'story_chapter_1', $saved)
        );
        $this->answer_next_ai_request('{"title":"The tower","nodes":[{"index":0,"content":"Start","is_start":true}]}');

        $result = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'story_chapter_1', 'history');

        $this->assertTrue($result['success']);
        $this->assertSame(0, $DB->count_records('block_playerhud_chapters', ['blockinstanceid' => $this->instanceid]));

        \block_playerhud\tests\recording_lock_factory::start(
            fn() => \block_playerhud\local\wizard::rollback($runid, $this->instanceid, (int) $this->course->id)
        );
        $this->expectExceptionMessage(get_string('wizard_run_undone', 'block_playerhud'));
        wizard_run_step::execute($this->instanceid, $this->course->id, $runid, 'playercoin', '');
    }

    /** @var string[] Tables of what the wizard creates, all with the block instance in blockinstanceid. */
    private const CREATED_TABLES = [
        'block_playerhud_items',
        'block_playerhud_drops',
        'block_playerhud_quests',
        'block_playerhud_trades',
        'block_playerhud_chapters',
        'block_playerhud_classes',
    ];

    /**
     * Counts what an instance has and what a run recorded, table by table.
     *
     * @param int $instanceid Block instance ID.
     * @param int $runid Run ID.
     * @return array[] Rows of the instance and rows recorded by the run, keyed by table.
     */
    private function count_created(int $instanceid, int $runid): array {
        global $DB;

        $counts = [];
        foreach (self::CREATED_TABLES as $table) {
            $counts[$table] = [
                $DB->count_records($table, ['blockinstanceid' => $instanceid]),
                $DB->count_records('block_playerhud_wizard_objects', ['runid' => $runid, 'objecttable' => $table]),
            ];
        }
        return $counts;
    }

    /**
     * Provides steps and the write that fails the first time each one runs.
     *
     * @return array[] Step type, table of the failing write and its method.
     */
    public static function interrupted_step_provider(): array {
        return [
            'PlayerCoin without its drop' => ['playercoin', 'block_playerhud_drops', 'insert_record'],
            'Pill without its drops' => ['pill', 'block_playerhud_drops', 'insert_record'],
            'Pill trade without its mission' => ['pill', 'block_playerhud_quests', 'insert_record'],
            'secret item without its drop' => ['secret_drops', 'block_playerhud_drops', 'insert_record'],
            'progress item without its drop' => ['progress_item', 'block_playerhud_drops', 'insert_record'],
            'deadline item without its mission' => ['latepenalty', 'block_playerhud_quests', 'insert_record'],
            'avatars out of the run' => ['avatars', 'block_playerhud_wizard_objects', 'insert_records'],
            'missions out of the run' => ['missions', 'block_playerhud_wizard_objects', 'insert_records'],
            'classes out of the run' => ['rpg', 'block_playerhud_wizard_objects', 'insert_records'],
            'chapter without its scenes' => ['rpg', 'block_playerhud_story_nodes', 'insert_record'],
        ];
    }

    /**
     * A step that stopped halfway and is tried again ends with the same as one that never stopped, all of it recorded
     * in the run.
     *
     * @dataProvider interrupted_step_provider
     * @param string $steptype Step type.
     * @param string $table Table of the write that fails.
     * @param string $method Method of the write that fails.
     */
    public function test_step_tried_again_after_stopping_halfway_creates_everything(
        string $steptype,
        string $table,
        string $method
    ): void {
        if ($steptype === 'latepenalty' && !class_exists('\local_latepenalty\recalculator')) {
            $this->markTestSkipped('Requires local_latepenalty.');
        }
        // The step rolls its transaction back.
        $this->preventResetByRollback();

        $cleaninstanceid = $this->create_block_instance();
        $cleanrunid = \block_playerhud\local\wizard::start_run($cleaninstanceid, 2, []);
        $clean = wizard_run_step::execute($cleaninstanceid, $this->course->id, $cleanrunid, $steptype, '');
        $this->assertTrue($clean['success'], $clean['message']);

        $runid = $this->start_empty_run();
        $failed = \block_playerhud\tests\racing_database::run(
            $table,
            static fn() => throw new \moodle_exception('error'),
            fn(): array => wizard_run_step::execute($this->instanceid, $this->course->id, $runid, $steptype, ''),
            [$method]
        );
        $this->assertFalse($failed['success']);

        $retried = wizard_run_step::execute($this->instanceid, $this->course->id, $runid, $steptype, '');

        $this->assertTrue($retried['success'], $retried['message']);
        $created = $this->count_created($this->instanceid, $runid);
        $this->assertGreaterThan(0, array_sum(array_column($created, 0)));
        $this->assertSame($this->count_created($cleaninstanceid, $cleanrunid), $created);
        $this->assertSame(array_column($created, 0), array_column($created, 1));
    }

    /**
     * Provides the steps that create a drop and place it.
     *
     * @return array[] Step type.
     */
    public static function placing_step_provider(): array {
        return ['PlayerCoin' => ['playercoin'], 'Pill' => ['pill'], 'secret item' => ['secret_drops']];
    }

    /**
     * Someone who runs the game but may not edit activities still gets the drops, waiting to be placed, and is told so.
     *
     * @dataProvider placing_step_provider
     * @param string $steptype Step type.
     */
    public function test_drops_wait_when_the_user_may_not_edit_activities(string $steptype): void {
        global $DB;

        $this->getDataGenerator()->create_module('forum', ['course' => $this->course->id, 'type' => 'news', 'intro' => 'Hi']);
        $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $this->setUser($this->create_teacher_without_activity_editing());

        $runid = $this->start_empty_run();
        $result = wizard_run_step::execute(
            instanceid: $this->instanceid,
            courseid: $this->course->id,
            runid: $runid,
            steptype: $steptype,
            theme: '',
            islaststep: true
        );

        $this->assertTrue($result['success'], $result['message']);
        $drops = $DB->count_records('block_playerhud_drops', ['blockinstanceid' => $this->instanceid]);
        $this->assertGreaterThan(0, $drops);
        $this->assertSame(get_string('wizard_pending_drops_note', 'block_playerhud', $drops), $result['message']);
        $this->assertSame('Hi', $DB->get_field('forum', 'intro', ['course' => $this->course->id]));
    }

    /**
     * The distribution step explains the missing permission instead of failing.
     */
    public function test_auto_distribute_step_explains_the_missing_permission(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $this->setUser($this->create_teacher_without_activity_editing());
        $runid = $this->start_empty_run();
        $dropids = wizard_run_step::execute(
            $this->instanceid,
            $this->course->id,
            $runid,
            'progress_item',
            ''
        )['drop_ids'];

        $result = wizard_run_step::execute(
            instanceid: $this->instanceid,
            courseid: $this->course->id,
            runid: $runid,
            steptype: 'auto_distribute',
            theme: '',
            dropids: $dropids
        );

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(\block_playerhud\utils::activity_permission_failure()['message'], $result['message']);
        $this->assertStringNotContainsString('PLAYERHUD_DROP', $DB->get_field('page', 'content', ['id' => $page->id]));
    }

    /**
     * Creates a teacher who may manage the block but not the activities of the course.
     *
     * @return \stdClass The user record.
     */
    private function create_teacher_without_activity_editing(): \stdClass {
        global $DB;

        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        assign_capability(
            'moodle/course:manageactivities',
            CAP_PROHIBIT,
            $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST),
            \context_course::instance($this->course->id)->id,
            true
        );
        accesslib_clear_all_caches_for_unit_testing();

        return $teacher;
    }
}
