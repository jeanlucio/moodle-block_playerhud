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
 * Tests for the items controller.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\controller;

use advanced_testcase;
use block_playerhud\local\external_items;
use block_playerhud\tests\racing_database;
use stdClass;

/**
 * Tests for the items controller toggle/grant/revoke logic.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\controller\items
 * @covers     \block_playerhud\local\external_items
 */
final class items_test extends advanced_testcase {
    /** @var int Course ID created by the most recent make_instance() call. */
    protected int $lastcourseid = 0;

    /**
     * Creates a course with a PlayerHUD block instance and returns its ID.
     *
     * The owning course ID is exposed via $this->lastcourseid for tests that need to enrol a
     * user in it (e.g. grant_item()'s enrolment check).
     *
     * @return int The new block instance ID.
     */
    protected function make_instance(): int {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $this->lastcourseid = (int) $course->id;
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
     * Creates an item carrying the given XP and enabled flag.
     *
     * @param int $instanceid Owning block instance ID.
     * @param int $xp XP awarded by the item.
     * @param int $enabled Enabled flag (1 or 0).
     * @return int The new item ID.
     */
    protected function make_item(int $instanceid, int $xp = 0, int $enabled = 1): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => 'Gem',
            'xp'              => $xp,
            'enabled'         => $enabled,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Creates a drop with the given usage limit and returns its ID.
     *
     * @param int $instanceid Owning block instance ID.
     * @param int $itemid Item the drop belongs to.
     * @param int $maxusage Usage limit (0 = infinite).
     * @return int The new drop ID.
     */
    protected function make_drop(int $instanceid, int $itemid, int $maxusage): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $instanceid,
            'itemid'          => $itemid,
            'name'            => 'Spot',
            'maxusage'        => $maxusage,
            'respawntime'     => 0,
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
     * Seeds an inventory row and returns its ID.
     *
     * @param int $userid Holder user ID.
     * @param int $itemid Item held.
     * @param int $dropid Originating drop (0 = none).
     * @param string $source Inventory source tag.
     * @param int $xpawarded XP actually paid out for this copy.
     * @return int The new inventory row ID.
     */
    protected function seed_inventory(
        int $userid,
        int $itemid,
        int $dropid,
        string $source,
        int $xpawarded = 0
    ): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_inventory', (object) [
            'userid'      => $userid,
            'itemid'      => $itemid,
            'dropid'      => $dropid,
            'source'      => $source,
            'timecreated' => time(),
            'xpawarded'   => $xpawarded,
        ]);
    }

    /**
     * Seeds a trade with the given requirement and reward items.
     *
     * @param int $instanceid Owning block instance ID.
     * @param int[] $reqitemids Requirement item IDs.
     * @param int[] $rewarditemids Reward item IDs.
     * @return int The new trade ID.
     */
    protected function seed_trade_with(int $instanceid, array $reqitemids, array $rewarditemids): int {
        global $DB;

        $tradeid = (int) $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => 'Trade',
            'timecreated'     => time(),
        ]);
        foreach ($reqitemids as $iid) {
            $DB->insert_record('block_playerhud_trade_reqs', (object) ['tradeid' => $tradeid, 'itemid' => $iid, 'qty' => 1]);
        }
        foreach ($rewarditemids as $iid) {
            $DB->insert_record('block_playerhud_trade_rewards', (object) ['tradeid' => $tradeid, 'itemid' => $iid, 'qty' => 1]);
        }

        return $tradeid;
    }

    /**
     * Toggling an item flips its enabled flag and reports success.
     */
    public function test_toggle_item_flips_enabled(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 0, 1);

        $result = items::toggle_item($itemid, $instanceid);

        $this->assertTrue($result);
        $this->assertSame(0, (int) $DB->get_field('block_playerhud_items', 'enabled', ['id' => $itemid]));
    }

    /**
     * Toggling an item of another instance changes nothing and reports failure.
     */
    public function test_toggle_item_foreign_instance_is_noop(): void {
        global $DB;
        $this->resetAfterTest();
        $instancea = $this->make_instance();
        $instanceb = $this->make_instance();
        $itemid = $this->make_item($instancea, 0, 1);

        $result = items::toggle_item($itemid, $instanceb);

        $this->assertFalse($result);
        $this->assertSame(1, (int) $DB->get_field('block_playerhud_items', 'enabled', ['id' => $itemid]));
    }

    /**
     * Granting an item records a teacher-sourced ledger entry and awards its XP.
     */
    public function test_grant_item_adds_inventory_and_xp(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $courseid = $this->lastcourseid;
        $itemid = $this->make_item($instanceid, 30);
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $courseid);
        $this->seed_player($instanceid, (int) $user->id, 50);

        items::grant_item($itemid, (int) $user->id, $instanceid);

        $log = $DB->get_record('block_playerhud_stack_log', ['userid' => $user->id], '*', MUST_EXIST);
        $this->assertSame($itemid, (int) $log->itemid);
        $this->assertSame(0, (int) $log->dropid);
        $this->assertSame('teacher', $log->source);
        $this->assertSame(30, (int) $log->xpawarded);
        $this->assertSame(1, (int) $DB->get_field('block_playerhud_stack', 'qty', [
            'userid' => $user->id, 'itemid' => $itemid,
        ]));
        $this->assertSame(80, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]));
    }

    /**
     * Granting a zero-XP item records the ledger entry without changing player XP.
     */
    public function test_grant_item_zero_xp_keeps_xp(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $courseid = $this->lastcourseid;
        $itemid = $this->make_item($instanceid, 0);
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $courseid);
        $this->seed_player($instanceid, (int) $user->id, 50);

        items::grant_item($itemid, (int) $user->id, $instanceid);

        $this->assertSame(1, (int) $DB->get_field('block_playerhud_stack', 'qty', [
            'userid' => $user->id, 'itemid' => $itemid,
        ]));
        $this->assertSame(0, (int) $DB->get_field('block_playerhud_stack_log', 'xpawarded', ['userid' => $user->id]));
        $this->assertSame(50, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]));
    }

    /**
     * Granting a disabled item fails with its own message instead of reporting a grant that never
     * happened.
     */
    public function test_grant_item_rejects_a_disabled_item(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 30);
        $DB->set_field('block_playerhud_items', 'enabled', 0, ['id' => $itemid]);
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $this->lastcourseid);

        try {
            items::grant_item($itemid, (int) $user->id, $instanceid);
            $this->fail('Expected a moodle_exception for a disabled item.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_grant_item_disabled', $e->errorcode);
        }
        $this->assertSame(0, $DB->count_records('block_playerhud_stack_log', ['userid' => $user->id]));
    }

    /**
     * When the student's balance of the item is locked by another request, the grant fails
     * instead of reporting success with nothing granted.
     */
    public function test_grant_item_fails_when_the_balance_is_busy(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 30);
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $this->lastcourseid);

        // The default pgsql advisory locks are re-entrant inside one session, so contention is
        // only observable with a lock type whose holders conflict within a single process.
        $CFG->lock_factory = '\core\lock\file_lock_factory';
        $factory = \core\lock\lock_config::get_lock_factory('block_playerhud');
        $held = $factory->get_lock(\block_playerhud\local\external_items::stack_lock_key($itemid, (int) $user->id), 1);
        $this->assertNotFalse($held);

        try {
            items::grant_item($itemid, (int) $user->id, $instanceid);
            $this->fail('Expected a moodle_exception when the item could not be granted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_grant_failed', $e->errorcode);
        } finally {
            $held->release();
        }
        $this->assertSame(0, $DB->count_records('block_playerhud_stack_log', ['userid' => $user->id]));
    }

    /**
     * Granting an item deleted in another tab fails with its own message, not a database error.
     */
    public function test_grant_item_rejects_a_deleted_item(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 30);
        $DB->delete_records('block_playerhud_items', ['id' => $itemid]);
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $this->lastcourseid);

        try {
            items::grant_item($itemid, (int) $user->id, $instanceid);
            $this->fail('Expected a moodle_exception for a deleted item.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_grant_item_missing', $e->errorcode);
        }
        $this->assertSame(0, $DB->count_records('block_playerhud_stack_log', ['userid' => $user->id]));
    }

    /**
     * Granting an item of another instance is rejected before any side effect.
     */
    public function test_grant_item_rejects_foreign_instance(): void {
        global $DB;
        $this->resetAfterTest();
        $instancea = $this->make_instance();
        $instanceb = $this->make_instance();
        $courseb = $this->lastcourseid;
        $itemid = $this->make_item($instancea, 30);
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $courseb);

        try {
            items::grant_item($itemid, (int) $user->id, $instanceb);
            $this->fail('Expected a moodle_exception for a foreign item.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_grant_item_missing', $e->errorcode);
            $this->assertSame(0, $DB->count_records('block_playerhud_inventory', ['userid' => $user->id]));
            $this->assertSame(0, $DB->count_records('block_playerhud_stack', ['userid' => $user->id]));
            $this->assertSame(0, $DB->count_records('block_playerhud_stack_log', ['userid' => $user->id]));
        }
    }

    /**
     * Regression test for the security-audit finding: grant_item() must reject a userid that
     * is not enrolled in the block instance's own course, before any inventory/XP side effect.
     */
    public function test_grant_item_rejects_unenrolled_user(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $courseid = $this->lastcourseid;
        $itemid = $this->make_item($instanceid, 30);
        // Deliberately not enrolled in $courseid.
        $user = $this->getDataGenerator()->create_user();

        try {
            items::grant_item($itemid, (int) $user->id, $instanceid);
            $this->fail('Expected a moodle_exception for an unenrolled user.');
        } catch (\moodle_exception $e) {
            $this->assertSame('invaliduserid', $e->errorcode);
            $this->assertSame(0, $DB->count_records('block_playerhud_inventory', ['userid' => $user->id]));
            $this->assertSame(0, $DB->count_records('block_playerhud_stack', ['userid' => $user->id]));
            $this->assertSame(0, $DB->count_records('block_playerhud_stack_log', ['userid' => $user->id]));
            $this->assertSame(0, $DB->count_records('block_playerhud_user', ['userid' => $user->id]));
        }
    }

    /**
     * Revoking a finite-drop item marks it revoked and deducts its XP.
     */
    public function test_revoke_item_marks_revoked_and_deducts_xp(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 30);
        $dropid = $this->make_drop($instanceid, $itemid, 5);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instanceid, (int) $user->id, 100);
        $invid = $this->seed_inventory((int) $user->id, $itemid, $dropid, 'map', 30);

        $this->assertTrue(items::revoke_item($invid, $instanceid));

        $this->assertSame('revoked', $DB->get_field('block_playerhud_inventory', 'source', ['id' => $invid]));
        $this->assertSame(70, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]));
    }

    /**
     * Revoking a copy with xpawarded = 0 (e.g. an infinite drop) marks it revoked but keeps the
     * XP intact — revoke_item() no longer inspects the drop at all, it only reads what was
     * actually recorded for this copy.
     */
    public function test_revoke_item_infinite_drop_keeps_xp(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 30);
        $dropid = $this->make_drop($instanceid, $itemid, 0);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instanceid, (int) $user->id, 100);
        $invid = $this->seed_inventory((int) $user->id, $itemid, $dropid, 'map', 0);

        items::revoke_item($invid, $instanceid);

        $this->assertSame('revoked', $DB->get_field('block_playerhud_inventory', 'source', ['id' => $invid]));
        $this->assertSame(100, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]));
    }

    /**
     * Revoking a copy deducts what was actually recorded at grant time, not the item's
     * current xp — so editing the item afterwards never changes what a revoke deducts.
     */
    public function test_revoke_item_deducts_recorded_xp_not_current_item_xp(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 100);
        $dropid = $this->make_drop($instanceid, $itemid, 5);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instanceid, (int) $user->id, 150);
        $invid = $this->seed_inventory((int) $user->id, $itemid, $dropid, 'map', 100);

        // Item is edited after the grant: revoke must still deduct the original 100, not 30.
        $DB->set_field('block_playerhud_items', 'xp', 30, ['id' => $itemid]);

        items::revoke_item($invid, $instanceid);

        $this->assertSame(50, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]));
    }

    /**
     * Revoking the same legacy copy again (double click, second tab, replayed URL) is a no-op:
     * the copy is already 'revoked', so its XP must not be deducted a second time.
     */
    public function test_revoke_item_twice_deducts_xp_once(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 30);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instanceid, (int) $user->id, 100);
        $invid = $this->seed_inventory((int) $user->id, $itemid, 0, 'teacher', 30);

        $this->assertTrue(items::revoke_item($invid, $instanceid));
        $this->assertFalse(items::revoke_item($invid, $instanceid));
        $this->assertFalse(items::revoke_item($invid, $instanceid));

        $this->assertSame(70, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]));
    }

    /**
     * A legacy copy the student already spent (consumed) has nothing left to take back: the
     * revoke is refused, keeping both the XP and the 'consumed' state the audit log reads.
     */
    public function test_revoke_item_consumed_copy_is_noop(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 30);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instanceid, (int) $user->id, 100);
        $invid = $this->seed_inventory((int) $user->id, $itemid, 0, 'map', 30);
        external_items::consume($instanceid, $itemid, (int) $user->id, 1);
        $this->assertSame('consumed', $DB->get_field('block_playerhud_inventory', 'source', ['id' => $invid]));

        $this->assertFalse(items::revoke_item($invid, $instanceid));

        $this->assertSame('consumed', $DB->get_field('block_playerhud_inventory', 'source', ['id' => $invid]));
        $this->assertSame(100, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]));
    }

    /**
     * Revoking an inventory row of another instance changes nothing.
     */
    public function test_revoke_item_foreign_instance_is_noop(): void {
        global $DB;
        $this->resetAfterTest();
        $instancea = $this->make_instance();
        $instanceb = $this->make_instance();
        $itemid = $this->make_item($instancea, 30);
        $dropid = $this->make_drop($instancea, $itemid, 5);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instancea, (int) $user->id, 100);
        $invid = $this->seed_inventory((int) $user->id, $itemid, $dropid, 'map');

        $this->assertFalse(items::revoke_item($invid, $instanceb));

        $this->assertSame('map', $DB->get_field('block_playerhud_inventory', 'source', ['id' => $invid]));
        $this->assertSame(100, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instancea,
            'userid'          => $user->id,
        ]));
    }

    /**
     * grant_item() with $qty > 1 grants that many units in one ledger entry and awards XP
     * scaled by the same quantity.
     */
    public function test_grant_item_with_qty_grants_multiple_units(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $courseid = $this->lastcourseid;
        $itemid = $this->make_item($instanceid, 10);
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $courseid);
        $this->seed_player($instanceid, (int) $user->id, 0);

        items::grant_item($itemid, (int) $user->id, $instanceid, 5);

        $this->assertSame(5, external_items::get_available_quantity($instanceid, $itemid, (int) $user->id));
        $this->assertSame(50, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]));
    }

    /**
     * Revoking a block_playerhud_stack_log entry decrements the balance by its delta and
     * deducts its recorded xpawarded — the storage generation every grant_item()/quest
     * reward/trade reward/drop collection writes to from now on.
     */
    public function test_revoke_stack_log_entry_decrements_balance_and_deducts_xp(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 30);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instanceid, (int) $user->id, 100);
        $logid = external_items::grant($instanceid, $itemid, (int) $user->id, 2, 'teacher', false);

        $this->assertTrue(items::revoke_stack_log_entry($logid, $instanceid));

        $this->assertSame(0, external_items::get_available_quantity($instanceid, $itemid, (int) $user->id));
        // Net zero: the grant of 2x30xp added 60, the revoke deducts that same 60 back.
        $this->assertSame(100, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]));
        // Revoking is recorded as a new negative-delta row, never by deleting the original.
        $this->assertSame(2, $DB->count_records('block_playerhud_stack_log', [
            'userid' => $user->id, 'itemid' => $itemid,
        ]));
    }

    /**
     * Revoking a stack_log entry only removes what remains in the balance — an item already
     * partly spent since this grant is capped at the current balance rather than driving it
     * negative. The XP deducted still matches this entry's full recorded amount (the accepted
     * simplification: revoke does not reconstruct XP per remaining unit).
     */
    public function test_revoke_stack_log_entry_caps_removal_at_current_balance(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 30);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instanceid, (int) $user->id, 200);
        $logid = external_items::grant($instanceid, $itemid, (int) $user->id, 5, 'teacher', false);
        external_items::consume($instanceid, $itemid, (int) $user->id, 3);

        $this->assertTrue(items::revoke_stack_log_entry($logid, $instanceid));

        $this->assertSame(0, external_items::get_available_quantity($instanceid, $itemid, (int) $user->id));
        // Net zero: the grant of 5x30xp added 150, the revoke deducts that same full 150 back
        // even though only 2 of the 5 units were still in the balance to actually remove.
        $this->assertSame(200, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]));
    }

    /**
     * A negative-delta (consume) log row has nothing to give back and is a no-op.
     */
    public function test_revoke_stack_log_entry_noop_for_consume_row(): void {
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 30);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instanceid, (int) $user->id, 100);
        external_items::grant($instanceid, $itemid, (int) $user->id, 3, 'teacher', false);
        external_items::consume($instanceid, $itemid, (int) $user->id, 1);

        global $DB;
        $consumelogid = (int) $DB->get_field('block_playerhud_stack_log', 'id', [
            'userid' => $user->id, 'itemid' => $itemid, 'delta' => -1,
        ]);

        $this->assertFalse(items::revoke_stack_log_entry($consumelogid, $instanceid));

        $this->assertSame(2, external_items::get_available_quantity($instanceid, $itemid, (int) $user->id));
    }

    /**
     * Revoking the same grant entry twice is a safe no-op the second time — it must not remove
     * a second batch of units from an unrelated later grant, nor deduct XP twice. This is the
     * exact scenario a teacher can trigger by clicking an already-processed revoke link again
     * (a double click, a second tab or the browser history).
     */
    public function test_revoke_stack_log_entry_twice_is_idempotent_noop(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 30);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instanceid, (int) $user->id, 100);
        $logid = external_items::grant($instanceid, $itemid, (int) $user->id, 2, 'teacher', false);

        $this->assertTrue(items::revoke_stack_log_entry($logid, $instanceid));
        $this->assertFalse(items::revoke_stack_log_entry($logid, $instanceid));

        $this->assertSame(0, external_items::get_available_quantity($instanceid, $itemid, (int) $user->id));
        $this->assertSame(100, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]));
    }

    /**
     * Revoking a grant again while the balance still holds units from other, legitimate grants
     * is a no-op — the second call must not strip one of those units nor deduct the revoked
     * grant's XP a second time. Before the grant row carried timerevoked, only a balance that
     * had already dropped to zero stopped the repeat, so every extra click here cost the
     * student another unit and another full xpawarded.
     */
    public function test_revoke_stack_log_entry_twice_keeps_units_from_other_grants(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 50);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instanceid, (int) $user->id, 0);
        $logid = external_items::grant($instanceid, $itemid, (int) $user->id, 1, 'teacher', false);
        external_items::grant($instanceid, $itemid, (int) $user->id, 3, 'map', false);

        $this->assertTrue(items::revoke_stack_log_entry($logid, $instanceid));
        $this->assertFalse(items::revoke_stack_log_entry($logid, $instanceid));
        $this->assertFalse(items::revoke_stack_log_entry($logid, $instanceid));

        $this->assertSame(3, external_items::get_available_quantity($instanceid, $itemid, (int) $user->id));
        // Grants paid 50 + 150; only the revoked grant's 50 comes back off, exactly once.
        $this->assertSame(150, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]));
        $this->assertGreaterThan(0, (int) $DB->get_field('block_playerhud_stack_log', 'timerevoked', ['id' => $logid]));
        $this->assertSame(1, $DB->count_records('block_playerhud_stack_log', [
            'userid' => $user->id, 'itemid' => $itemid, 'source' => 'revoked',
        ]));
    }

    /**
     * A revoke that finds nothing left in the balance changes nothing, so the grant is not
     * stamped as revoked either — the flag only ever marks a revoke that actually happened.
     */
    public function test_revoke_stack_log_entry_on_spent_balance_leaves_grant_unflagged(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 30);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instanceid, (int) $user->id, 100);
        $logid = external_items::grant($instanceid, $itemid, (int) $user->id, 1, 'teacher', false);
        external_items::consume($instanceid, $itemid, (int) $user->id, 1);

        $this->assertFalse(items::revoke_stack_log_entry($logid, $instanceid));

        $this->assertSame(0, (int) $DB->get_field('block_playerhud_stack_log', 'timerevoked', ['id' => $logid]));
    }

    /**
     * Revoking a stack_log entry belonging to another instance changes nothing.
     */
    public function test_revoke_stack_log_entry_foreign_instance_is_noop(): void {
        $this->resetAfterTest();
        $instancea = $this->make_instance();
        $instanceb = $this->make_instance();
        $itemid = $this->make_item($instancea, 30);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instancea, (int) $user->id, 100);
        $logid = external_items::grant($instancea, $itemid, (int) $user->id, 1, 'teacher', false);

        $this->assertFalse(items::revoke_stack_log_entry($logid, $instanceb));

        $this->assertSame(1, external_items::get_available_quantity($instancea, $itemid, (int) $user->id));
    }

    /**
     * A legacy copy the student spends while the revoke waits stays spent, and its XP stays with the student.
     */
    public function test_revoke_item_leaves_a_copy_spent_meanwhile(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 30);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player($instanceid, (int) $user->id, 100);
        $invid = $this->seed_inventory((int) $user->id, $itemid, 0, 'map', 30);

        $revoked = racing_database::run(
            'block_playerhud_stack',
            static fn(\moodle_database $db) => $db->set_field('block_playerhud_inventory', 'source', 'consumed', ['id' => $invid]),
            static fn(): bool => items::revoke_item($invid, $instanceid)
        );

        $this->assertFalse($revoked);
        $this->assertSame('consumed', $DB->get_field('block_playerhud_inventory', 'source', ['id' => $invid]));
        $this->assertSame(100, (int) $DB->get_field('block_playerhud_user', 'currentxp', ['userid' => $user->id]));
    }

    /**
     * Units the student spends while the revoke of a grant waits are not given back by it.
     */
    public function test_revoke_stack_log_entry_keeps_a_concurrent_spend(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 0);
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        $first = external_items::grant($instanceid, $itemid, $userid, 2, 'teacher', true);
        external_items::grant($instanceid, $itemid, $userid, 5, 'teacher', true);

        $revoked = racing_database::run(
            'block_playerhud_stack',
            static fn(\moodle_database $db) => $db->set_field('block_playerhud_stack', 'qty', 3, ['itemid' => $itemid]),
            static fn(): bool => items::revoke_stack_log_entry($first, $instanceid)
        );

        $this->assertTrue($revoked);
        $this->assertSame(1, (int) $DB->get_field('block_playerhud_stack', 'qty', ['itemid' => $itemid]));
    }

    /**
     * A trade keeping other items after the removal is reported as surviving.
     */
    public function test_find_affected_surviving_trades_returns_trimmed_trade(): void {
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $deleted = $this->make_item($instanceid);
        $other = $this->make_item($instanceid);
        // Reward side has both items; removing $deleted still leaves $other.
        $tradeid = $this->seed_trade_with($instanceid, [$other], [$deleted, $other]);

        $surviving = items::find_affected_surviving_trades($instanceid, [$deleted]);

        $this->assertArrayHasKey($tradeid, $surviving);
    }

    /**
     * A trade that would be orphaned is excluded from the surviving list.
     */
    public function test_find_affected_surviving_trades_excludes_orphaned(): void {
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $deleted = $this->make_item($instanceid);
        $other = $this->make_item($instanceid);
        // Reward side has only the deleted item, so removing it empties that side.
        $tradeid = $this->seed_trade_with($instanceid, [$other], [$deleted]);

        $surviving = items::find_affected_surviving_trades($instanceid, [$deleted]);

        $this->assertArrayNotHasKey($tradeid, $surviving);
        // It is reported by the orphaned detector instead.
        $this->assertArrayHasKey($tradeid, items::find_orphaned_trades($instanceid, [$deleted]));
    }

    /**
     * A trade not referencing the deleted item is not reported as affected.
     */
    public function test_find_affected_surviving_trades_ignores_unrelated(): void {
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $deleted = $this->make_item($instanceid);
        $other = $this->make_item($instanceid);
        $this->seed_trade_with($instanceid, [$other], [$other]);

        $surviving = items::find_affected_surviving_trades($instanceid, [$deleted]);

        $this->assertEmpty($surviving);
    }

    /**
     * The XP impact aggregates only copies that actually earned XP, across all holders of
     * any of the given items — a copy from an infinite drop (xpawarded = 0) does not count.
     */
    public function test_find_xp_impact_aggregates_earned_copies_only(): void {
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itema = $this->make_item($instanceid, 100);
        $itemb = $this->make_item($instanceid, 50);
        $usera = $this->getDataGenerator()->create_user();
        $userb = $this->getDataGenerator()->create_user();

        $this->seed_inventory((int) $usera->id, $itema, 0, 'map', 100);
        $this->seed_inventory((int) $usera->id, $itemb, 0, 'map', 0);
        $this->seed_inventory((int) $userb->id, $itemb, 0, 'map', 50);

        $impact = items::find_xp_impact([$itema, $itemb]);

        $this->assertSame(2, $impact->studentcount);
        $this->assertSame(150, $impact->totalxp);
    }

    /**
     * No matching inventory rows produce a zero-impact summary.
     */
    public function test_find_xp_impact_empty_for_unheld_item(): void {
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 100);

        $impact = items::find_xp_impact([$itemid]);

        $this->assertSame(0, $impact->studentcount);
        $this->assertSame(0, $impact->totalxp);
    }

    /**
     * An empty item list is a no-op, not a DB error.
     */
    public function test_find_xp_impact_empty_ids_returns_zero(): void {
        $this->resetAfterTest();

        $impact = items::find_xp_impact([]);

        $this->assertSame(0, $impact->studentcount);
        $this->assertSame(0, $impact->totalxp);
    }

    /**
     * Deleting an item that orphans a trade removes the trade's log as well and switches off the
     * quests that tracked that trade; the log rows used to be left behind with no parent.
     */
    public function test_delete_item_cleans_the_orphaned_trade_log_and_its_quests(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid);
        $tradeid = $this->seed_trade_with($instanceid, [$itemid], []);
        $student = $this->getDataGenerator()->create_user();
        $DB->insert_record('block_playerhud_trade_log', (object) [
            'tradeid' => $tradeid, 'userid' => $student->id, 'timecreated' => time(),
        ]);
        $questid = (int) $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid' => $instanceid, 'name' => 'Tracks the trade',
            'type' => \block_playerhud\quest::TYPE_SPECIFIC_TRADE, 'requirement' => '1',
            'req_itemid' => $tradeid, 'enabled' => 1, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $item = $DB->get_record('block_playerhud_items', ['id' => $itemid], '*', MUST_EXIST);
        $context = \context_block::instance($instanceid);

        items::delete_item($item, $instanceid, $context, [$tradeid]);

        $this->assertFalse($DB->record_exists('block_playerhud_trades', ['id' => $tradeid]));
        $this->assertFalse($DB->record_exists('block_playerhud_trade_log', ['tradeid' => $tradeid]));
        $this->assertEquals(0, $DB->get_field('block_playerhud_quests', 'enabled', ['id' => $questid]));
    }

    /**
     * Deleting an item clears the cost of the story choices that charged it, and those choices
     * get a new timemodified; a choice charging another item keeps its own.
     */
    public function test_delete_item_stamps_the_choices_whose_cost_it_clears(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $doomed = $this->make_item($instanceid);
        $kept = $this->make_item($instanceid);
        $chapter = (int) $DB->insert_record('block_playerhud_chapters', (object) [
            'blockinstanceid' => $instanceid, 'title' => 'Chapter', 'sortorder' => 1,
        ]);
        $node = (int) $DB->insert_record('block_playerhud_story_nodes', (object) [
            'chapterid' => $chapter, 'content' => 'Scene', 'is_start' => 1,
        ]);
        $charged = (int) $DB->insert_record('block_playerhud_choices', (object) [
            'nodeid' => $node, 'text' => 'Pay', 'cost_itemid' => $doomed, 'cost_item_qty' => 3, 'timemodified' => 1000,
        ]);
        $other = (int) $DB->insert_record('block_playerhud_choices', (object) [
            'nodeid' => $node, 'text' => 'Pay other', 'cost_itemid' => $kept, 'cost_item_qty' => 2, 'timemodified' => 1000,
        ]);
        $item = $DB->get_record('block_playerhud_items', ['id' => $doomed], '*', MUST_EXIST);

        items::delete_item($item, $instanceid, \context_block::instance($instanceid));

        $choice = $DB->get_record('block_playerhud_choices', ['id' => $charged], '*', MUST_EXIST);
        $this->assertEquals(0, $choice->cost_itemid);
        $this->assertGreaterThan(1000, (int) $choice->timemodified);
        $this->assertEquals(1000, $DB->get_field('block_playerhud_choices', 'timemodified', ['id' => $other]));
    }

    /**
     * Disabling an item affects the story choices that charge it and the trades that use it; nothing is listed for an
     * item nobody uses.
     */
    public function test_find_disable_impact_lists_choices_and_trades(): void {
        global $DB;
        $this->resetAfterTest();

        $instanceid = $this->make_instance();
        $key = $this->make_item($instanceid);
        $unused = $this->make_item($instanceid);
        $tradeid = $this->seed_trade_with($instanceid, [$key], [$key]);
        $chapterid = $DB->insert_record('block_playerhud_chapters', (object) [
            'blockinstanceid' => $instanceid, 'title' => 'Chapter', 'intro_text' => '', 'unlock_date' => 0,
            'required_level' => 0, 'sortorder' => 1,
        ]);
        $nodeid = $DB->insert_record('block_playerhud_story_nodes', (object) [
            'chapterid' => $chapterid, 'content' => 'Gate', 'is_start' => 1,
        ]);
        $choiceid = $DB->insert_record('block_playerhud_choices', (object) [
            'nodeid' => $nodeid, 'text' => 'Open the gate', 'next_nodeid' => 0, 'cost_itemid' => $key, 'cost_item_qty' => 1,
        ]);

        $impact = items::find_disable_impact($instanceid, $key);

        $this->assertSame([(int) $choiceid], array_map('intval', array_keys($impact['choices'])));
        $this->assertSame([$tradeid], array_map('intval', array_keys($impact['trades'])));
        $this->assertSame([], array_filter(items::find_disable_impact($instanceid, $unused)));
    }
}
