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
 * Tests for the external_items API.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\local;

use advanced_testcase;
use block_playerhud\tests\racing_database;
use stdClass;

/**
 * Tests for external_items — requires database.
 *
 * grant() writes only to block_playerhud_stack/block_playerhud_stack_log from now on;
 * block_playerhud_inventory is never written here again — it only ever holds quantity
 * granted before this mechanism existed. Several tests below insert directly into
 * block_playerhud_inventory (bypassing grant()) specifically to simulate that pre-existing
 * "legacy" state, since nothing in this plugin migrates it forward on its own.
 *
 * @package block_playerhud
 * @covers     \block_playerhud\local\external_items
 */
final class external_items_test extends advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Creates a course with a PlayerHUD block instance and returns its ID.
     *
     * @return int The new block instance ID.
     */
    private function make_instance(): int {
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
     * Creates an item belonging to the given block instance.
     *
     * @param int $instanceid Owning block instance ID.
     * @param int $enabled Enabled flag (1 or 0).
     * @return int The new item ID.
     */
    private function make_item(int $instanceid, int $enabled = 1): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => 'Gold Key',
            'xp'              => 0,
            'enabled'         => $enabled,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Creates an item with a given XP value, belonging to the given block instance.
     *
     * @param int $instanceid Owning block instance ID.
     * @param int $xp XP awarded per unit.
     * @param int $enabled Enabled flag (1 or 0).
     * @return int The new item ID.
     */
    private function make_item_with_xp(int $instanceid, int $xp, int $enabled = 1): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => 'Gold Key',
            'xp'              => $xp,
            'enabled'         => $enabled,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Inserts $qty legacy block_playerhud_inventory rows directly, bypassing grant(), to
     * simulate quantity a user already held before block_playerhud_stack existed.
     *
     * @param int $userid User ID.
     * @param int $itemid Item ID.
     * @param int $qty Number of rows to insert.
     * @param int $offset Seconds to subtract from time() on every row, so callers can control
     *        FIFO order relative to other rows inserted separately.
     * @return void
     */
    private function make_legacy_inventory(int $userid, int $itemid, int $qty, int $offset = 0): void {
        global $DB;

        for ($i = 0; $i < $qty; $i++) {
            $DB->insert_record('block_playerhud_inventory', (object) [
                'userid'      => $userid,
                'itemid'      => $itemid,
                'dropid'      => 0,
                'source'      => 'map',
                'timecreated' => time() - $offset,
                'xpawarded'   => 0,
            ]);
        }
    }

    /**
     * An item belonging to the given block instance is recognised as such.
     *
     * @return void
     */
    public function test_belongs_to_instance_true_for_own_item(): void {
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid);

        $this->assertTrue(external_items::belongs_to_instance($itemid, $instanceid));
    }

    /**
     * A disabled item still belongs to its instance — belongs_to_instance() only checks
     * ownership, not the enabled flag (callers that care about enabled, e.g. grant(), check
     * that separately).
     *
     * @return void
     */
    public function test_belongs_to_instance_true_for_disabled_item(): void {
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid, 0);

        $this->assertTrue(external_items::belongs_to_instance($itemid, $instanceid));
    }

    /**
     * An item belonging to a different block instance is rejected — the exact cross-course
     * leak scenario this class exists to prevent.
     *
     * @return void
     */
    public function test_belongs_to_instance_false_for_other_instance_item(): void {
        $instanceid = $this->make_instance();
        $otherinstanceid = $this->make_instance();
        $itemid = $this->make_item($otherinstanceid);

        $this->assertFalse(external_items::belongs_to_instance($itemid, $instanceid));
    }

    /**
     * A nonexistent item ID is rejected.
     *
     * @return void
     */
    public function test_belongs_to_instance_false_for_nonexistent_item(): void {
        $instanceid = $this->make_instance();

        $this->assertFalse(external_items::belongs_to_instance(999999, $instanceid));
    }

    /**
     * Zero or negative IDs are rejected without querying the database.
     *
     * @return void
     */
    public function test_belongs_to_instance_false_for_zero_ids(): void {
        $this->assertFalse(external_items::belongs_to_instance(0, 0));
        $this->assertFalse(external_items::belongs_to_instance(-1, -1));
    }

    /**
     * Granting a valid, enabled item increments block_playerhud_stack.qty, appends one
     * block_playerhud_stack_log row carrying the total xpawarded for this action, credits the
     * total XP once, and never touches block_playerhud_inventory.
     *
     * @return void
     */
    public function test_grant_updates_stack_and_awards_xp_for_own_enabled_item(): void {
        global $DB;

        $instanceid = $this->make_instance();
        $itemid = $this->make_item_with_xp($instanceid, 30);
        $user = $this->getDataGenerator()->create_user();

        $logid = external_items::grant($instanceid, $itemid, $user->id, 2, 'playerwords', false);

        $this->assertGreaterThan(0, $logid);
        $this->assertSame(2, (int) $DB->get_field('block_playerhud_stack', 'qty', [
            'userid' => $user->id, 'itemid' => $itemid,
        ]));

        $log = $DB->get_record('block_playerhud_stack_log', ['id' => $logid], '*', MUST_EXIST);
        $this->assertSame(2, (int) $log->delta);
        $this->assertSame('playerwords', $log->source);
        $this->assertSame(60, (int) $log->xpawarded);

        $this->assertSame(0, $DB->count_records('block_playerhud_inventory', ['userid' => $user->id]));

        $currentxp = $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]);
        $this->assertSame(60, (int) $currentxp);
    }

    /**
     * A grant carrying a dropid records it on the ledger row, so drop_guard can enforce a
     * drop's own pickup limit/cooldown regardless of storage generation.
     *
     * @return void
     */
    public function test_grant_records_dropid_on_log_row(): void {
        global $DB;

        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid);
        $user = $this->getDataGenerator()->create_user();

        $logid = external_items::grant($instanceid, $itemid, $user->id, 1, 'map', false, 42);

        $this->assertSame(42, (int) $DB->get_field('block_playerhud_stack_log', 'dropid', ['id' => $logid]));
    }

    /**
     * Regression guard: granting a larger quantity must not cost more queries — the balance
     * upsert and the single ledger row are the same shape regardless of $qty.
     *
     * @return void
     */
    public function test_grant_does_not_scale_queries_with_quantity(): void {
        global $DB;

        $instanceid = $this->make_instance();
        $itemid = $this->make_item_with_xp($instanceid, 5);
        $usersmall = $this->getDataGenerator()->create_user();
        $userlarge = $this->getDataGenerator()->create_user();

        // Warm up caches (capability checks, config, context) shared by every call below, so
        // the two measurements that follow are not skewed by first-call-only overhead — that
        // asymmetry is exactly what made this comparison flaky before this warmup was added.
        $warmupuser = $this->getDataGenerator()->create_user();
        external_items::grant($instanceid, $itemid, $warmupuser->id, 1, 'playerwords', false);

        $before = $DB->perf_get_queries();
        external_items::grant($instanceid, $itemid, $usersmall->id, 2, 'playerwords', false);
        $smallqty = $DB->perf_get_queries() - $before;

        $before = $DB->perf_get_queries();
        external_items::grant($instanceid, $itemid, $userlarge->id, 2000, 'playerwords', false);
        $largeqty = $DB->perf_get_queries() - $before;

        $this->assertSame(2000, (int) $DB->get_field('block_playerhud_stack', 'qty', [
            'userid' => $userlarge->id, 'itemid' => $itemid,
        ]));
        $this->assertSame(
            $smallqty,
            $largeqty,
            'Granting 1000x more units must not cost more queries.'
        );
    }

    /**
     * Granting with $suppressxp still updates the balance, but withholds XP — the
     * anti-farming rule an external plugin applies for its own unbounded sources.
     *
     * @return void
     */
    public function test_grant_withholds_xp_when_suppressxp(): void {
        global $DB;

        $instanceid = $this->make_instance();
        $itemid = $this->make_item_with_xp($instanceid, 30);
        $user = $this->getDataGenerator()->create_user();

        $logid = external_items::grant($instanceid, $itemid, $user->id, 1, 'playerwords', true);

        $this->assertGreaterThan(0, $logid);
        $this->assertSame(0, (int) $DB->get_field('block_playerhud_stack_log', 'xpawarded', ['id' => $logid]));
        $currentxp = $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
        ]);
        $this->assertFalse($currentxp);
    }

    /**
     * Granting an item belonging to a different block instance is a no-op — the exact
     * cross-course leak this class exists to prevent.
     *
     * @return void
     */
    public function test_grant_noop_for_other_instance_item(): void {
        global $DB;

        $instanceid = $this->make_instance();
        $otherinstanceid = $this->make_instance();
        $itemid = $this->make_item_with_xp($otherinstanceid, 30);
        $user = $this->getDataGenerator()->create_user();

        $result = external_items::grant($instanceid, $itemid, $user->id, 1, 'playerwords', false);

        $this->assertSame(0, $result);
        $this->assertSame(0, $DB->count_records('block_playerhud_stack', ['userid' => $user->id]));
    }

    /**
     * Granting a disabled item is a no-op — disabling stops new acquisition through every
     * channel, including external grants.
     *
     * @return void
     */
    public function test_grant_noop_for_disabled_item(): void {
        global $DB;

        $instanceid = $this->make_instance();
        $itemid = $this->make_item_with_xp($instanceid, 30, 0);
        $user = $this->getDataGenerator()->create_user();

        $result = external_items::grant($instanceid, $itemid, $user->id, 1, 'playerwords', false);

        $this->assertSame(0, $result);
        $this->assertSame(0, $DB->count_records('block_playerhud_stack', ['userid' => $user->id]));
    }

    /**
     * Consuming with enough balance in block_playerhud_stack alone spends from it, appends a
     * negative-delta ledger row, and never touches block_playerhud_inventory.
     *
     * @return void
     */
    public function test_consume_spends_from_stack_first(): void {
        global $DB;

        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid);
        $user = $this->getDataGenerator()->create_user();
        external_items::grant($instanceid, $itemid, $user->id, 2, 'playerwords', false);

        $result = external_items::consume($instanceid, $itemid, $user->id, 1);

        $this->assertTrue($result);
        $this->assertSame(1, (int) $DB->get_field('block_playerhud_stack', 'qty', [
            'userid' => $user->id, 'itemid' => $itemid,
        ]));
        $this->assertSame(0, $DB->count_records('block_playerhud_inventory', ['userid' => $user->id]));
        $this->assertSame(1, external_items::get_available_quantity($instanceid, $itemid, $user->id));
    }

    /**
     * A user whose entire balance sits in the legacy inventory table (nothing migrates it
     * forward automatically) can still spend it — consume() falls back to the same FIFO
     * mark-as-consumed mechanism it always used once block_playerhud_stack has nothing to
     * offer.
     *
     * @return void
     */
    public function test_consume_falls_back_to_legacy_inventory_when_stack_is_empty(): void {
        global $DB;

        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid);
        $user = $this->getDataGenerator()->create_user();
        $this->make_legacy_inventory($user->id, $itemid, 3);

        $result = external_items::consume($instanceid, $itemid, $user->id, 2);

        $this->assertTrue($result);
        // The balance row that stands for the copies while they are spent holds no units.
        $this->assertSame('0', $DB->get_field('block_playerhud_stack', 'qty', ['userid' => $user->id], MUST_EXIST));
        $this->assertSame(2, $DB->count_records_select(
            'block_playerhud_inventory',
            "userid = :uid AND itemid = :iid AND source = 'consumed'",
            ['uid' => $user->id, 'iid' => $itemid]
        ));
        $this->assertSame(1, external_items::get_available_quantity($instanceid, $itemid, $user->id));
    }

    /**
     * The delicate case flagged in the design: a balance split across both tables must spend
     * everything available in block_playerhud_stack before falling back to legacy rows for the
     * remainder — never insufficient just because one source alone would not cover it.
     *
     * @return void
     */
    public function test_consume_spends_across_both_sources_when_split(): void {
        global $DB;

        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid);
        $user = $this->getDataGenerator()->create_user();
        $this->make_legacy_inventory($user->id, $itemid, 2);
        external_items::grant($instanceid, $itemid, $user->id, 1, 'playerwords', false);

        // Total available is 3 (2 legacy + 1 new); consume 3 to force both sources to empty.
        $result = external_items::consume($instanceid, $itemid, $user->id, 3);

        $this->assertTrue($result);
        $this->assertSame(0, (int) $DB->get_field('block_playerhud_stack', 'qty', [
            'userid' => $user->id, 'itemid' => $itemid,
        ]));
        $this->assertSame(2, $DB->count_records_select(
            'block_playerhud_inventory',
            "userid = :uid AND itemid = :iid AND source = 'consumed'",
            ['uid' => $user->id, 'iid' => $itemid]
        ));
        $this->assertSame(0, external_items::get_available_quantity($instanceid, $itemid, $user->id));
    }

    /**
     * Consuming more than the combined balance across both sources returns false and leaves
     * both tables untouched.
     *
     * @return void
     */
    public function test_consume_returns_false_when_insufficient_across_both_sources(): void {
        global $DB;

        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid);
        $user = $this->getDataGenerator()->create_user();
        $this->make_legacy_inventory($user->id, $itemid, 1);
        external_items::grant($instanceid, $itemid, $user->id, 1, 'playerwords', false);

        $result = external_items::consume($instanceid, $itemid, $user->id, 3);

        $this->assertFalse($result);
        $this->assertSame(2, external_items::get_available_quantity($instanceid, $itemid, $user->id));
        $this->assertSame(0, $DB->count_records_select(
            'block_playerhud_inventory',
            "userid = :uid AND itemid = :iid AND source = 'consumed'",
            ['uid' => $user->id, 'iid' => $itemid]
        ));
    }

    /**
     * Units another request spends while this one waits for the balance row are not spent again.
     *
     * @return void
     */
    public function test_consume_refuses_units_spent_by_a_concurrent_request(): void {
        global $DB;
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid);
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        external_items::grant($instanceid, $itemid, $userid, 5, 'test', true);
        $conditions = ['userid' => $userid, 'itemid' => $itemid];

        $consumed = racing_database::run(
            'block_playerhud_stack',
            static fn(\moodle_database $db) => $db->set_field('block_playerhud_stack', 'qty', 2, $conditions),
            static fn(): ?bool => external_items::consume($instanceid, $itemid, $userid, 5)
        );

        $this->assertFalse($consumed);
        $this->assertSame(2, external_items::get_available_quantity($instanceid, $itemid, $userid));
        $this->assertSame(1, $DB->count_records('block_playerhud_stack_log', $conditions));
    }

    /**
     * Legacy copies another request spends while this one waits for the balance row are not spent again,
     * even for a user who never had a balance row for the item.
     *
     * @return void
     */
    public function test_consume_refuses_legacy_copies_spent_by_a_concurrent_request(): void {
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid);
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        $this->make_legacy_inventory($userid, $itemid, 2);

        $consumed = racing_database::run(
            'block_playerhud_stack',
            static fn(\moodle_database $db) => $db->set_field(
                'block_playerhud_inventory',
                'source',
                'consumed',
                ['userid' => $userid, 'itemid' => $itemid]
            ),
            static fn(): ?bool => external_items::consume($instanceid, $itemid, $userid, 2)
        );

        $this->assertFalse($consumed);
        $this->assertSame(0, external_items::get_available_quantity($instanceid, $itemid, $userid));
    }

    /**
     * Units another request receives or spends while this one waits for the balance row are kept by a grant.
     *
     * @return void
     */
    public function test_grant_keeps_a_concurrent_balance_change(): void {
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid);
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        external_items::grant($instanceid, $itemid, $userid, 5, 'test', true);

        racing_database::run(
            'block_playerhud_stack',
            static fn(\moodle_database $db) => $db->set_field(
                'block_playerhud_stack',
                'qty',
                1,
                ['userid' => $userid, 'itemid' => $itemid]
            ),
            static fn(): int => external_items::grant($instanceid, $itemid, $userid, 3, 'test', true)
        );

        $this->assertSame(4, external_items::get_available_quantity($instanceid, $itemid, $userid));
    }

    /**
     * A refused spend inside a transaction of the caller leaves that transaction usable.
     *
     * @return void
     */
    public function test_consume_refusal_keeps_the_transaction_of_the_caller(): void {
        global $DB;
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid);
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        external_items::grant($instanceid, $itemid, $userid, 5, 'test', true);

        $transaction = $DB->start_delegated_transaction();
        $consumed = racing_database::run(
            'block_playerhud_stack',
            static fn(\moodle_database $db) => $db->set_field('block_playerhud_stack', 'qty', 0, ['itemid' => $itemid]),
            static fn(): ?bool => external_items::consume($instanceid, $itemid, $userid, 5)
        );
        $DB->set_field('block_playerhud_items', 'name', 'Saved by the caller', ['id' => $itemid]);
        $transaction->allow_commit();

        $this->assertFalse($consumed);
        $this->assertSame('Saved by the caller', external_items::get_name_plain($instanceid, $itemid));
    }

    /**
     * Consuming an item that does not belong to the given instance returns null, distinctly
     * from false — the caller waives the cost instead of blocking the user forever on an item
     * that can never be restocked.
     *
     * @return void
     */
    public function test_consume_returns_null_for_other_instance_item(): void {
        $instanceid = $this->make_instance();
        $otherinstanceid = $this->make_instance();
        $itemid = $this->make_item($otherinstanceid);
        $user = $this->getDataGenerator()->create_user();

        $result = external_items::consume($instanceid, $itemid, $user->id, 1);

        $this->assertNull($result);
    }

    /**
     * get_name() returns the formatted name for an item belonging to the given instance.
     *
     * @return void
     */
    public function test_get_name_returns_name_for_own_item(): void {
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid);

        $this->assertSame('Gold Key', external_items::get_name($instanceid, $itemid));
    }

    /**
     * get_name() returns an empty string for an item belonging to a different instance.
     *
     * @return void
     */
    public function test_get_name_returns_empty_for_other_instance_item(): void {
        $instanceid = $this->make_instance();
        $otherinstanceid = $this->make_instance();
        $itemid = $this->make_item($otherinstanceid);

        $this->assertSame('', external_items::get_name($instanceid, $itemid));
    }

    /**
     * Provides both values of the site setting that changes what format_string() returns.
     *
     * @return array
     */
    public static function striptags_provider(): array {
        return ['strip tags on' => [1], 'strip tags off' => [0]];
    }

    /**
     * get_name_plain() returns the name as typed, where get_name() returns it escaped for HTML.
     *
     * @dataProvider striptags_provider
     * @param int $striptags Value of formatstringstriptags.
     * @return void
     */
    public function test_get_name_plain_returns_unescaped_name(int $striptags): void {
        global $DB;

        set_config('formatstringstriptags', $striptags);
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid);
        $DB->set_field('block_playerhud_items', 'name', 'Cafe & "Co"', ['id' => $itemid]);

        $this->assertSame('Cafe & "Co"', external_items::get_name_plain($instanceid, $itemid));
        $this->assertSame('Cafe &amp; "Co"', external_items::get_name($instanceid, $itemid));
    }

    /**
     * get_name_plain() returns an empty string for an item belonging to a different instance.
     *
     * @return void
     */
    public function test_get_name_plain_returns_empty_for_other_instance_item(): void {
        $instanceid = $this->make_instance();
        $otherinstanceid = $this->make_instance();
        $itemid = $this->make_item($otherinstanceid);

        $this->assertSame('', external_items::get_name_plain($instanceid, $itemid));
    }

    /**
     * get_xp() returns the item's own XP value for an item belonging to the given instance.
     *
     * @return void
     */
    public function test_get_xp_returns_value_for_own_item(): void {
        $instanceid = $this->make_instance();
        $itemid = $this->make_item_with_xp($instanceid, 30);

        $this->assertSame(30, external_items::get_xp($instanceid, $itemid));
    }

    /**
     * get_xp() returns zero for an item belonging to a different instance.
     *
     * @return void
     */
    public function test_get_xp_returns_zero_for_other_instance_item(): void {
        $instanceid = $this->make_instance();
        $otherinstanceid = $this->make_instance();
        $itemid = $this->make_item_with_xp($otherinstanceid, 30);

        $this->assertSame(0, external_items::get_xp($instanceid, $itemid));
    }

    /**
     * get_available_quantity() sums block_playerhud_inventory (legacy, excluding
     * revoked/consumed) and block_playerhud_stack.qty, for an item belonging to the given
     * instance.
     *
     * @return void
     */
    public function test_get_available_quantity_sums_both_sources(): void {
        $instanceid = $this->make_instance();
        $itemid = $this->make_item($instanceid);
        $user = $this->getDataGenerator()->create_user();
        $this->make_legacy_inventory($user->id, $itemid, 2);
        external_items::grant($instanceid, $itemid, $user->id, 3, 'playerwords', false);
        external_items::consume($instanceid, $itemid, $user->id, 1);

        // 2 legacy + 3 granted - 1 consumed (from the new balance first) = 4.
        $this->assertSame(4, external_items::get_available_quantity($instanceid, $itemid, $user->id));
    }

    /**
     * get_available_quantity() returns zero for an item belonging to a different instance,
     * even if the user happens to hold units of it.
     *
     * @return void
     */
    public function test_get_available_quantity_zero_for_other_instance_item(): void {
        $instanceid = $this->make_instance();
        $otherinstanceid = $this->make_instance();
        $itemid = $this->make_item($otherinstanceid);
        $user = $this->getDataGenerator()->create_user();
        external_items::grant($otherinstanceid, $itemid, $user->id, 1, 'playerwords', false);

        $this->assertSame(0, external_items::get_available_quantity($instanceid, $itemid, $user->id));
    }

    /**
     * get_available_quantities_bulk() returns the same figure get_available_quantity() would
     * for each item, keyed by item ID, and silently omits an item belonging to another
     * instance rather than throwing or returning a bogus zero-keyed entry for it.
     *
     * @return void
     */
    public function test_get_available_quantities_bulk_matches_individual_lookups(): void {
        $instanceid = $this->make_instance();
        $otherinstanceid = $this->make_instance();
        $itema = $this->make_item($instanceid);
        $itemb = $this->make_item($instanceid);
        $foreignitem = $this->make_item($otherinstanceid);
        $user = $this->getDataGenerator()->create_user();

        $this->make_legacy_inventory($user->id, $itema, 2);
        external_items::grant($instanceid, $itemb, $user->id, 5, 'playerwords', false);
        external_items::grant($otherinstanceid, $foreignitem, $user->id, 9, 'playerwords', false);

        $result = external_items::get_available_quantities_bulk(
            $instanceid,
            [$itema, $itemb, $foreignitem],
            $user->id
        );

        $this->assertSame(2, $result[$itema]);
        $this->assertSame(5, $result[$itemb]);
        $this->assertArrayNotHasKey($foreignitem, $result);
    }

    /**
     * Checking N items' availability in bulk costs the same number of queries regardless of N
     * — the fix for trade_manager::execute_trade()'s requirement check, which used to call
     * get_available_quantity() once per distinct requirement item (a real, measured N+1: 3
     * queries per item in a loop, confirmed via perf_get_reads() before this fix).
     *
     * @return void
     */
    public function test_get_available_quantities_bulk_does_not_scale_queries_with_item_count(): void {
        global $DB;

        $instanceid = $this->make_instance();
        $user = $this->getDataGenerator()->create_user();

        $fewitems = [];
        for ($i = 0; $i < 2; $i++) {
            $itemid = $this->make_item($instanceid);
            external_items::grant($instanceid, $itemid, $user->id, 1, 'playerwords', false);
            $fewitems[] = $itemid;
        }

        $manyitems = [];
        for ($i = 0; $i < 20; $i++) {
            $itemid = $this->make_item($instanceid);
            external_items::grant($instanceid, $itemid, $user->id, 1, 'playerwords', false);
            $manyitems[] = $itemid;
        }

        // Warm up caches shared by every call below, so the comparison is not skewed by
        // first-call-only overhead.
        external_items::get_available_quantities_bulk($instanceid, $fewitems, $user->id);

        $before = $DB->perf_get_queries();
        external_items::get_available_quantities_bulk($instanceid, $fewitems, $user->id);
        $few = $DB->perf_get_queries() - $before;

        $before = $DB->perf_get_queries();
        external_items::get_available_quantities_bulk($instanceid, $manyitems, $user->id);
        $many = $DB->perf_get_queries() - $before;

        $this->assertSame($few, $many, 'Checking 10x more items must not cost more queries.');
    }

    /**
     * get_names() lists only the instance's own items, raw and sorted by name.
     */
    public function test_get_names_scoped_raw_and_sorted(): void {
        global $DB;
        $item = fn(int $bid, string $name) => (int) $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $bid, 'name' => $name, 'xp' => 0, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $instanceid = $this->make_instance();
        $potion = $item($instanceid, 'Potion & Elixir');
        $axe = $item($instanceid, 'Axe');
        $item($this->make_instance(), 'Foreign');

        $this->assertSame([$axe => 'Axe', $potion => 'Potion & Elixir'], external_items::get_names($instanceid));
    }

    /**
     * get_enabled_names() lists only the instance's own enabled items, raw and sorted by name.
     */
    public function test_get_enabled_names_leaves_out_disabled_and_foreign_items(): void {
        global $DB;
        $item = fn(int $bid, string $name, int $enabled) => (int) $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $bid, 'name' => $name, 'xp' => 0, 'enabled' => $enabled,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $instanceid = $this->make_instance();
        $potion = $item($instanceid, 'Potion & Elixir', 1);
        $axe = $item($instanceid, 'Axe', 1);
        $item($instanceid, 'Broken shield', 0);
        $item($this->make_instance(), 'Foreign', 1);

        $this->assertSame([$axe => 'Axe', $potion => 'Potion & Elixir'], external_items::get_enabled_names($instanceid));
    }

    /**
     * get_enabled_xp() returns the XP of the instance's own enabled items in one query, leaving out a disabled item,
     * another instance's and an unknown id.
     */
    public function test_get_enabled_xp_maps_own_enabled_items_in_one_query(): void {
        global $DB;
        $instanceid = $this->make_instance();
        $sword = $this->make_item_with_xp($instanceid, 40);
        $gem = $this->make_item_with_xp($instanceid, 15);
        $disabled = $this->make_item_with_xp($instanceid, 99, 0);
        $foreign = $this->make_item_with_xp($this->make_instance(), 70);

        $before = $DB->perf_get_queries();
        $xps = external_items::get_enabled_xp($instanceid, [$sword, $gem, $gem, $disabled, $foreign, 999999]);
        $this->assertSame(1, $DB->perf_get_queries() - $before);

        ksort($xps);
        $expected = [$sword => 40, $gem => 15];
        ksort($expected);
        $this->assertSame($expected, $xps);
        $this->assertSame([], external_items::get_enabled_xp($instanceid, []));
    }
}
