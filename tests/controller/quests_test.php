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
 * Tests for the quests controller.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\controller;

use advanced_testcase;
use block_playerhud\tests\racing_database;
use stdClass;

/**
 * Tests for the quests controller toggle/delete logic.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\controller\quests
 */
final class quests_test extends advanced_testcase {
    /**
     * Creates a course with a PlayerHUD block instance and returns its ID.
     *
     * @return int The new block instance ID.
     */
    protected function make_instance(): int {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);

        return (int) $DB->insert_record('block_instances', (object) [
            'blockname'         => 'playerhud',
            'parentcontextid'   => $coursecontext->id,
            'showinsubcontexts' => 0,
            'pagetypepattern'   => 'course-view-*',
            'subpagepattern'    => null,
            'defaultregion'     => 'side-pre',
            'defaultweight'     => 0,
            'configdata'        => base64_encode(serialize(new stdClass())),
            'timecreated'       => time(),
            'timemodified'      => time(),
        ]);
    }

    /**
     * Inserts a quest for the block instance.
     *
     * @param int $instanceid Owning block instance ID.
     * @param int $rewardxp Reward XP granted on completion.
     * @param int $enabled Enabled flag (1 or 0).
     * @return int The new quest ID.
     */
    protected function seed_quest(int $instanceid, int $rewardxp = 0, int $enabled = 1): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => 'Quest',
            'type'            => 1,
            'requirement'     => 'xp',
            'reward_xp'       => $rewardxp,
            'enabled'         => $enabled,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Seeds a player progress row with the given XP for the block instance.
     *
     * @param int $instanceid Block instance ID.
     * @param int $userid User ID.
     * @param int $xp Current XP.
     * @return void
     */
    protected function seed_player(int $instanceid, int $userid, int $xp): void {
        global $DB;

        $DB->insert_record('block_playerhud_user', (object) [
            'blockinstanceid' => $instanceid,
            'userid'          => $userid,
            'currentxp'       => $xp,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Logs one completion of a quest by a user.
     *
     * @param int $questid Quest ID.
     * @param int $userid User ID.
     * @param int $xpawarded XP actually paid out for this completion.
     * @return void
     */
    protected function seed_log(int $questid, int $userid, int $xpawarded = 0): void {
        global $DB;

        $DB->insert_record('block_playerhud_quest_log', (object) [
            'questid'     => $questid,
            'userid'      => $userid,
            'timecreated' => time(),
            'xpawarded'   => $xpawarded,
        ]);
    }

    /**
     * Toggling a quest flips its enabled flag and reports success.
     */
    public function test_toggle_quest_flips_enabled(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $questid = $this->seed_quest($instanceid, 0, 1);

        $result = quests::toggle_quest($questid, $instanceid);

        $this->assertTrue($result);
        $this->assertSame(0, (int) $DB->get_field('block_playerhud_quests', 'enabled', ['id' => $questid]));
    }

    /**
     * Toggling a quest of another instance changes nothing and reports failure.
     */
    public function test_toggle_quest_foreign_instance_is_noop(): void {
        global $DB;
        $this->resetAfterTest();
        $instancea = $this->make_instance();
        $instanceb = $this->make_instance();
        $questid = $this->seed_quest($instancea, 0, 1);

        $result = quests::toggle_quest($questid, $instanceb);

        $this->assertFalse($result);
        $this->assertSame(1, (int) $DB->get_field('block_playerhud_quests', 'enabled', ['id' => $questid]));
    }

    /**
     * Deleting a quest removes it, its log and reverts XP per completion.
     */
    public function test_delete_quest_removes_and_reverts_xp(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $questid = $this->seed_quest($instanceid, 40);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instanceid, (int) $user->id, 100);
        // Two completions => deduct 2 * 40.
        $this->seed_log($questid, (int) $user->id, 40);
        $this->seed_log($questid, (int) $user->id, 40);

        $result = quests::delete_quest($questid, $instanceid);

        $this->assertTrue($result);
        $this->assertFalse($DB->record_exists('block_playerhud_quests', ['id' => $questid]));
        $this->assertSame(0, $DB->count_records('block_playerhud_quest_log', ['questid' => $questid]));
        $this->assertSame(20, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]));
    }

    /**
     * Deleting a zero-XP quest removes it without touching player XP.
     */
    public function test_delete_quest_zero_reward_keeps_xp(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $questid = $this->seed_quest($instanceid, 0);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instanceid, (int) $user->id, 100);
        $this->seed_log($questid, (int) $user->id);

        quests::delete_quest($questid, $instanceid);

        $this->assertSame(100, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]));
    }

    /**
     * Deleting a quest reverts the XP actually recorded per completion, not the quest's
     * current reward_xp — so editing the reward afterwards never changes what a deletion
     * reverts.
     */
    public function test_delete_quest_reverts_recorded_xp_not_current_reward(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $questid = $this->seed_quest($instanceid, 200);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instanceid, (int) $user->id, 500);
        $this->seed_log($questid, (int) $user->id, 200);

        // Reward is edited after the claim: deletion must still deduct the original 200, not 50.
        $DB->set_field('block_playerhud_quests', 'reward_xp', 50, ['id' => $questid]);

        quests::delete_quest($questid, $instanceid);

        $this->assertSame(300, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]));
    }

    /**
     * A quest owned by another instance is not deleted.
     */
    public function test_delete_quest_foreign_instance_is_noop(): void {
        global $DB;
        $this->resetAfterTest();
        $instancea = $this->make_instance();
        $instanceb = $this->make_instance();
        $questid = $this->seed_quest($instancea, 40);

        $result = quests::delete_quest($questid, $instanceb);

        $this->assertFalse($result);
        $this->assertTrue($DB->record_exists('block_playerhud_quests', ['id' => $questid]));
    }

    /**
     * Bulk delete removes only owned quests, counts them and reverts their XP.
     */
    public function test_bulk_delete_quests_removes_only_owned_and_reverts_xp(): void {
        global $DB;
        $this->resetAfterTest();
        $instancea = $this->make_instance();
        $instanceb = $this->make_instance();
        $questa1 = $this->seed_quest($instancea, 30);
        $questa2 = $this->seed_quest($instancea, 50);
        $questb = $this->seed_quest($instanceb, 70);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instancea, (int) $user->id, 100);
        $this->seed_log($questa1, (int) $user->id, 30);
        $this->seed_log($questa2, (int) $user->id, 50);

        $count = quests::bulk_delete_quests([$questa1, $questa2, $questb], $instancea);

        $this->assertSame(2, $count);
        $this->assertFalse($DB->record_exists('block_playerhud_quests', ['id' => $questa1]));
        $this->assertFalse($DB->record_exists('block_playerhud_quests', ['id' => $questa2]));
        $this->assertTrue($DB->record_exists('block_playerhud_quests', ['id' => $questb]));
        // 100 - (30 + 50) = 20.
        $this->assertSame(20, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instancea,
            'userid'          => $user->id,
        ]));
    }

    /**
     * Bulk delete reverts the XP actually recorded per completion, not the quests' current
     * reward_xp.
     */
    public function test_bulk_delete_quests_reverts_recorded_xp_not_current_reward(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $questa = $this->seed_quest($instanceid, 200);
        $questb = $this->seed_quest($instanceid, 100);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instanceid, (int) $user->id, 500);
        $this->seed_log($questa, (int) $user->id, 200);
        $this->seed_log($questb, (int) $user->id, 100);

        // Both rewards are edited after the claims: must still deduct the original 300, not 20.
        $DB->set_field('block_playerhud_quests', 'reward_xp', 10, ['id' => $questa]);
        $DB->set_field('block_playerhud_quests', 'reward_xp', 10, ['id' => $questb]);

        quests::bulk_delete_quests([$questa, $questb], $instanceid);

        $this->assertSame(200, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]));
    }

    /**
     * Bulk delete with no ids deletes nothing and returns zero.
     */
    public function test_bulk_delete_quests_empty_returns_zero(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $questid = $this->seed_quest($instanceid, 30);

        $count = quests::bulk_delete_quests([], $instanceid);

        $this->assertSame(0, $count);
        $this->assertTrue($DB->record_exists('block_playerhud_quests', ['id' => $questid]));
    }

    /**
     * The XP impact aggregates only completions that actually earned XP, across all claimants
     * of any of the given quests.
     */
    public function test_find_xp_impact_aggregates_earned_completions_only(): void {
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $questa = $this->seed_quest($instanceid, 200);
        $questb = $this->seed_quest($instanceid, 0);
        $usera = $this->getDataGenerator()->create_user();
        $userb = $this->getDataGenerator()->create_user();

        $this->seed_log($questa, (int) $usera->id, 200);
        $this->seed_log($questb, (int) $usera->id, 0);
        $this->seed_log($questb, (int) $userb->id, 0);

        $impact = quests::find_xp_impact([$questa, $questb]);

        $this->assertSame(1, $impact->studentcount);
        $this->assertSame(200, $impact->totalxp);
    }

    /**
     * No matching completions produce a zero-impact summary.
     */
    public function test_find_xp_impact_empty_for_unclaimed_quest(): void {
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $questid = $this->seed_quest($instanceid, 200);

        $impact = quests::find_xp_impact([$questid]);

        $this->assertSame(0, $impact->studentcount);
        $this->assertSame(0, $impact->totalxp);
    }

    /**
     * An empty quest list is a no-op, not a DB error.
     */
    public function test_find_xp_impact_empty_ids_returns_zero(): void {
        $this->resetAfterTest();

        $impact = quests::find_xp_impact([]);

        $this->assertSame(0, $impact->studentcount);
        $this->assertSame(0, $impact->totalxp);
    }

    /**
     * The bulk-delete preview of the management panel works from client-supplied ids, so it
     * filters them through quests::filter_owned_ids() before asking what the deletion would take
     * back. A quest of another instance is dropped, and its students and XP are never counted,
     * which used to let a teacher learn them. The ids come back in the order they were given.
     */
    public function test_filter_owned_ids_drops_a_foreign_instance_quest_before_the_preview(): void {
        $this->resetAfterTest();
        $instancea = $this->make_instance();
        $instanceb = $this->make_instance();
        $questa = $this->seed_quest($instancea, 50);
        $questb = $this->seed_quest($instanceb, 999);
        $questa2 = $this->seed_quest($instancea, 10);
        $usera = $this->getDataGenerator()->create_user();
        $userb = $this->getDataGenerator()->create_user();
        $this->seed_log($questa, (int) $usera->id, 50);
        $this->seed_log($questb, (int) $userb->id, 999);

        $questids = quests::filter_owned_ids([$questb, $questa2, $questa, $questa], $instancea);

        $this->assertSame([$questa2, $questa], $questids);
        $impact = quests::find_xp_impact($questids);
        $this->assertSame(1, $impact->studentcount);
        $this->assertSame(50, $impact->totalxp, 'The foreign instance quest XP must never be counted.');
    }

    /**
     * Nothing to filter, or nothing owned, gives an empty list.
     */
    public function test_filter_owned_ids_returns_nothing_for_empty_or_foreign_input(): void {
        $this->resetAfterTest();
        $instancea = $this->make_instance();
        $instanceb = $this->make_instance();
        $foreign = $this->seed_quest($instanceb, 5);

        $this->assertSame([], quests::filter_owned_ids([], $instancea));
        $this->assertSame([], quests::filter_owned_ids([$foreign, 999999], $instancea));
    }

    /**
     * A deletion that stops halfway takes no XP back, so repeating it takes each student's XP once.
     */
    public function test_an_interrupted_deletion_takes_no_xp_back(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $instanceid = $this->make_instance();
        $questid = $this->seed_quest($instanceid, 100);
        foreach ([1, 2] as $ignored) {
            $userid = (int) $this->getDataGenerator()->create_user()->id;
            $this->seed_player($instanceid, $userid, 500);
            $this->seed_log($questid, $userid, 100);
        }

        try {
            racing_database::run(
                'block_playerhud_quest_log',
                static fn() => throw new \dml_write_exception('simulated failure'),
                static fn(): bool => quests::delete_quest($questid, $instanceid),
                ['delete_records', 'delete_records_select']
            );
            $this->fail('Expected the deletion to fail.');
        } catch (\dml_write_exception $e) {
            $this->assertStringContainsString('simulated failure', $e->getMessage());
        }

        $xp = static fn(): array => array_map('intval', array_values(
            $DB->get_fieldset_select('block_playerhud_user', 'currentxp', 'blockinstanceid = ?', [$instanceid])
        ));
        $this->assertSame([500, 500], $xp());
        $this->assertTrue($DB->record_exists('block_playerhud_quests', ['id' => $questid]));

        $this->assertTrue(quests::delete_quest($questid, $instanceid));
        $this->assertSame([400, 400], $xp());
    }

    /**
     * Two teachers deleting the same quest at once take the XP back once; a quest only one of them picked is still
     * deleted, with its own XP.
     */
    public function test_simultaneous_deletions_take_the_xp_back_once(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $shared = $this->seed_quest($instanceid, 100);
        $own = $this->seed_quest($instanceid, 30);
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        $this->seed_player($instanceid, $userid, 500);
        $this->seed_log($shared, $userid, 100);
        $this->seed_log($own, $userid, 30);

        $deleted = racing_database::run(
            'block_playerhud_quests',
            static function (\moodle_database $db) use ($shared, $userid): void {
                $db->set_field('block_playerhud_user', 'currentxp', 400, ['userid' => $userid]);
                $db->delete_records('block_playerhud_quest_log', ['questid' => $shared]);
                $db->delete_records('block_playerhud_quests', ['id' => $shared]);
            },
            static fn(): int => quests::bulk_delete_quests([$shared, $own], $instanceid)
        );

        $this->assertSame(1, $deleted);
        $this->assertSame(370, (int) $DB->get_field('block_playerhud_user', 'currentxp', ['userid' => $userid]));
        $this->assertFalse($DB->record_exists('block_playerhud_quests', ['blockinstanceid' => $instanceid]));
    }
}
