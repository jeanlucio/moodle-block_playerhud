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
 * Tests for the trades controller.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\controller;

use advanced_testcase;
use block_playerhud\quest;
use stdClass;

/**
 * Tests for the trades controller persistence logic.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\controller\trades
 */
final class trades_test extends advanced_testcase {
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
     * Creates an item for the block instance.
     *
     * @param int $instanceid Owning block instance ID.
     * @return int The new item ID.
     */
    protected function make_item(int $instanceid): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => 'Item',
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Inserts a trade directly for the block instance.
     *
     * @param int $instanceid Owning block instance ID.
     * @param string $name Trade name.
     * @return int The new trade ID.
     */
    protected function seed_trade(int $instanceid, string $name): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => $name,
            'timecreated'     => time(),
        ]);
    }

    /**
     * Inserts a quest of the given type.
     *
     * @param int $instanceid Block instance ID.
     * @param string $name Quest name.
     * @param int $type Quest type.
     * @param string $requirement Value of the requirement column.
     * @param int $reqitemid Value of the req_itemid column.
     * @param int $enabled Whether the quest starts enabled.
     * @return int The new quest ID.
     */
    protected function seed_quest(
        int $instanceid,
        string $name,
        int $type,
        string $requirement,
        int $reqitemid = 0,
        int $enabled = 1
    ): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid' => $instanceid, 'name' => $name, 'type' => $type, 'requirement' => $requirement,
            'req_itemid' => $reqitemid, 'enabled' => $enabled, 'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    /**
     * Deleting a trade switches off the quests that tracked it, tells the caller which ones, and
     * leaves quests of other trades, other types and other instances alone.
     */
    public function test_delete_trade_disables_the_quests_that_tracked_it(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $other = $this->make_instance();
        $doomed = $this->seed_trade($instanceid, 'Doomed');
        $kept = $this->seed_trade($instanceid, 'Kept');
        $tracking = $this->seed_quest($instanceid, 'Tracks doomed', quest::TYPE_SPECIFIC_TRADE, '3', $doomed);
        $siblings = $this->seed_quest($instanceid, 'Tracks kept', quest::TYPE_SPECIFIC_TRADE, '3', $kept);
        $sametid = $this->seed_quest($instanceid, 'Item quest same id', quest::TYPE_SPECIFIC_ITEM, '1', $doomed);
        $foreign = $this->seed_quest($other, 'Foreign', quest::TYPE_SPECIFIC_TRADE, '3', $doomed);

        $disabled = (new trades())->delete_trade($doomed, $instanceid);

        $this->assertSame(['Tracks doomed'], array_values(array_map(static fn($q) => $q->name, $disabled)));
        $this->assertEquals(0, $DB->get_field('block_playerhud_quests', 'enabled', ['id' => $tracking]));
        $this->assertEquals(1, $DB->get_field('block_playerhud_quests', 'enabled', ['id' => $siblings]));
        $this->assertEquals(1, $DB->get_field('block_playerhud_quests', 'enabled', ['id' => $sametid]));
        $this->assertEquals(1, $DB->get_field('block_playerhud_quests', 'enabled', ['id' => $foreign]));
    }

    /**
     * The bulk delete used by the wizard rollback disables the same quests.
     */
    public function test_bulk_delete_trades_disables_the_quests_that_tracked_them(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $a = $this->seed_trade($instanceid, 'A');
        $b = $this->seed_trade($instanceid, 'B');
        $qa = $this->seed_quest($instanceid, 'QA', quest::TYPE_SPECIFIC_TRADE, '1', $a);
        $qb = $this->seed_quest($instanceid, 'QB', quest::TYPE_SPECIFIC_TRADE, '1', $b);
        $keep = $this->seed_quest($instanceid, 'QK', quest::TYPE_SPECIFIC_TRADE, '1', $b + 1000);

        trades::bulk_delete_trades([$a, $b], $instanceid);

        $this->assertEquals(0, $DB->get_field('block_playerhud_quests', 'enabled', ['id' => $qa]));
        $this->assertEquals(0, $DB->get_field('block_playerhud_quests', 'enabled', ['id' => $qb]));
        $this->assertEquals(1, $DB->get_field('block_playerhud_quests', 'enabled', ['id' => $keep]));
    }

    /**
     * Builds submitted trade form data with the common defaults.
     *
     * @param array $overrides Field overrides merged over the defaults.
     * @return stdClass
     */
    protected function trade_data(array $overrides): stdClass {
        return (object) array_merge([
            'name'         => 'Deal',
            'centralized'  => 1,
            'onetime'      => 0,
            'groupid'      => 0,
            'tradeid'      => 0,
            'repeats_req'  => 3,
            'repeats_give' => 3,
        ], $overrides);
    }

    /**
     * A new trade is inserted together with its requirements and rewards.
     */
    public function test_save_trade_inserts_with_reqs_and_rewards(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $needitem = $this->make_item($instanceid);
        $giveitem = $this->make_item($instanceid);

        $data = $this->trade_data([
            'name'         => 'Sword for gold',
            'req_itemid_0' => $needitem,
            'req_qty_0'    => 2,
            'give_itemid_0' => $giveitem,
            'give_qty_0'   => 3,
        ]);

        $tradeid = (new trades())->save_trade($data, $instanceid);
        $trade = $DB->get_record('block_playerhud_trades', ['id' => $tradeid]);
        $this->assertSame(\block_playerhud\utils::legacy_trade_code((int) $tradeid, $trade->timecreated), $trade->code);

        $trade = $DB->get_record('block_playerhud_trades', ['id' => $tradeid], '*', MUST_EXIST);
        $this->assertSame($instanceid, (int) $trade->blockinstanceid);
        $this->assertSame('Sword for gold', $trade->name);

        $req = $DB->get_record('block_playerhud_trade_reqs', ['tradeid' => $tradeid], '*', MUST_EXIST);
        $this->assertSame($needitem, (int) $req->itemid);
        $this->assertSame(2, (int) $req->qty);

        $reward = $DB->get_record('block_playerhud_trade_rewards', ['tradeid' => $tradeid], '*', MUST_EXIST);
        $this->assertSame($giveitem, (int) $reward->itemid);
        $this->assertSame(3, (int) $reward->qty);
    }

    /**
     * Saving with a trade ID updates the trade and replaces its requirements.
     */
    public function test_save_trade_updates_and_replaces_reqs(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $olditem = $this->make_item($instanceid);
        $newitem = $this->make_item($instanceid);

        $tradeid = $this->seed_trade($instanceid, 'Old deal');
        $DB->insert_record('block_playerhud_trade_reqs', (object) [
            'tradeid' => $tradeid,
            'itemid'  => $olditem,
            'qty'     => 5,
        ]);

        $data = $this->trade_data([
            'name'         => 'New deal',
            'tradeid'      => $tradeid,
            'req_itemid_0' => $newitem,
            'req_qty_0'    => 1,
        ]);

        $returned = (new trades())->save_trade($data, $instanceid);

        $this->assertSame($tradeid, $returned);
        $trade = $DB->get_record('block_playerhud_trades', ['id' => $tradeid], '*', MUST_EXIST);
        $this->assertSame('New deal', $trade->name);

        $reqs = $DB->get_records('block_playerhud_trade_reqs', ['tradeid' => $tradeid]);
        $this->assertCount(1, $reqs);
        $req = reset($reqs);
        $this->assertSame($newitem, (int) $req->itemid);
    }

    /**
     * A trade belonging to another instance cannot be updated.
     */
    public function test_save_trade_rejects_foreign_instance(): void {
        $this->resetAfterTest();
        $instancea = $this->make_instance();
        $instanceb = $this->make_instance();
        $tradeid = $this->seed_trade($instancea, 'Owned by A');

        $data = $this->trade_data(['name' => 'Hijack', 'tradeid' => $tradeid]);

        $this->expectException(\dml_missing_record_exception::class);
        (new trades())->save_trade($data, $instanceb);
    }

    /**
     * Requirement items from another instance are rejected and not stored.
     */
    public function test_save_trade_skips_foreign_items(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $owneditem = $this->make_item($instanceid);
        $foreignitem = $this->make_item($this->make_instance());

        $data = $this->trade_data([
            'req_itemid_0' => $foreignitem,
            'req_qty_0'    => 1,
            'req_itemid_1' => $owneditem,
            'req_qty_1'    => 1,
        ]);

        $tradeid = (new trades())->save_trade($data, $instanceid);

        $reqs = $DB->get_records('block_playerhud_trade_reqs', ['tradeid' => $tradeid]);
        $this->assertCount(1, $reqs);
        $req = reset($reqs);
        $this->assertSame($owneditem, (int) $req->itemid);
    }

    /**
     * Deleting a trade removes it together with its requirements, rewards and log.
     */
    public function test_delete_trade_removes_trade_and_children(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $item = $this->make_item($instanceid);
        $tradeid = $this->seed_trade($instanceid, 'Disposable');
        $DB->insert_record('block_playerhud_trade_reqs', (object) [
            'tradeid' => $tradeid, 'itemid' => $item, 'qty' => 1,
        ]);
        $DB->insert_record('block_playerhud_trade_rewards', (object) [
            'tradeid' => $tradeid, 'itemid' => $item, 'qty' => 1,
        ]);
        $DB->insert_record('block_playerhud_trade_log', (object) [
            'tradeid' => $tradeid, 'userid' => 1, 'timecreated' => time(),
        ]);

        (new trades())->delete_trade($tradeid, $instanceid);

        $this->assertFalse($DB->record_exists('block_playerhud_trades', ['id' => $tradeid]));
        $this->assertSame(0, $DB->count_records('block_playerhud_trade_reqs', ['tradeid' => $tradeid]));
        $this->assertSame(0, $DB->count_records('block_playerhud_trade_rewards', ['tradeid' => $tradeid]));
        $this->assertSame(0, $DB->count_records('block_playerhud_trade_log', ['tradeid' => $tradeid]));
    }

    /**
     * A trade owned by another instance is left alone.
     */
    public function test_delete_trade_rejects_foreign_instance(): void {
        global $DB;
        $this->resetAfterTest();
        $instancea = $this->make_instance();
        $instanceb = $this->make_instance();
        $tradeid = $this->seed_trade($instancea, 'Owned by A');

        $this->assertSame([], (new trades())->delete_trade($tradeid, $instanceb));
        $this->assertTrue($DB->record_exists('block_playerhud_trades', ['id' => $tradeid]));
    }

    /**
     * Deleting a trade already deleted (a double click, or a second tab) does nothing and raises
     * no database error.
     */
    public function test_delete_trade_twice_does_nothing_the_second_time(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $tradeid = $this->seed_trade($instanceid, 'Doomed');

        (new trades())->delete_trade($tradeid, $instanceid);
        $this->assertSame([], (new trades())->delete_trade($tradeid, $instanceid));
        $this->assertFalse($DB->record_exists('block_playerhud_trades', ['id' => $tradeid]));
    }

    /**
     * Deleting a trade leaves sibling trades of the same instance untouched.
     */
    public function test_delete_trade_keeps_sibling_trades(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $target = $this->seed_trade($instanceid, 'Target');
        $sibling = $this->seed_trade($instanceid, 'Sibling');

        (new trades())->delete_trade($target, $instanceid);

        $this->assertFalse($DB->record_exists('block_playerhud_trades', ['id' => $target]));
        $this->assertTrue($DB->record_exists('block_playerhud_trades', ['id' => $sibling]));
    }

    /**
     * bulk_delete_trades removes every requested trade together with its requirements,
     * rewards and log, in one pass — used by the wizard's rollback instead of one
     * delete_trade() call per trade.
     */
    public function test_bulk_delete_trades_removes_trades_and_children(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $item = $this->make_item($instanceid);
        $tradea = $this->seed_trade($instanceid, 'A');
        $tradeb = $this->seed_trade($instanceid, 'B');
        foreach ([$tradea, $tradeb] as $tid) {
            $DB->insert_record('block_playerhud_trade_reqs', (object) [
                'tradeid' => $tid, 'itemid' => $item, 'qty' => 1,
            ]);
            $DB->insert_record('block_playerhud_trade_log', (object) [
                'tradeid' => $tid, 'userid' => 1, 'timecreated' => time(),
            ]);
        }

        $deleted = trades::bulk_delete_trades([$tradea, $tradeb], $instanceid);

        $this->assertSame(2, $deleted);
        $this->assertFalse($DB->record_exists('block_playerhud_trades', ['id' => $tradea]));
        $this->assertFalse($DB->record_exists('block_playerhud_trades', ['id' => $tradeb]));
        $this->assertSame(0, $DB->count_records('block_playerhud_trade_reqs', ['tradeid' => $tradea]));
        $this->assertSame(0, $DB->count_records('block_playerhud_trade_log', ['tradeid' => $tradeb]));
    }

    /**
     * A trade id belonging to another instance is filtered out of the bulk delete rather than
     * deleting it or throwing — the same ownership guard as delete_trade(), applied in bulk.
     */
    public function test_bulk_delete_trades_ignores_a_foreign_instance_trade(): void {
        global $DB;
        $this->resetAfterTest();
        $instancea = $this->make_instance();
        $instanceb = $this->make_instance();
        $owntrade = $this->seed_trade($instancea, 'Owned by A');
        $foreigntrade = $this->seed_trade($instanceb, 'Owned by B');

        $deleted = trades::bulk_delete_trades([$owntrade, $foreigntrade], $instancea);

        $this->assertSame(1, $deleted);
        $this->assertFalse($DB->record_exists('block_playerhud_trades', ['id' => $owntrade]));
        $this->assertTrue($DB->record_exists('block_playerhud_trades', ['id' => $foreigntrade]));
    }

    /**
     * An empty id list is a no-op, returning 0 without touching the database.
     */
    public function test_bulk_delete_trades_empty_returns_zero(): void {
        $this->resetAfterTest();
        $this->assertSame(0, trades::bulk_delete_trades([], $this->make_instance()));
    }

    /**
     * A new trade and its requirement and reward rows carry their creation time, and editing the
     * trade moves its timemodified while keeping timecreated.
     */
    public function test_save_trade_stamps_the_trade_and_its_rows(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $needitem = $this->make_item($instanceid);
        $giveitem = $this->make_item($instanceid);
        $items = ['req_itemid_0' => $needitem, 'req_qty_0' => 1, 'give_itemid_0' => $giveitem, 'give_qty_0' => 1];
        $before = time();

        $tradeid = (new trades())->save_trade($this->trade_data($items), $instanceid);

        $trade = $DB->get_record('block_playerhud_trades', ['id' => $tradeid], '*', MUST_EXIST);
        $this->assertGreaterThanOrEqual($before, (int) $trade->timecreated);
        $this->assertEquals($trade->timecreated, $trade->timemodified);
        foreach (['block_playerhud_trade_reqs', 'block_playerhud_trade_rewards'] as $table) {
            $row = $DB->get_record($table, ['tradeid' => $tradeid], '*', MUST_EXIST);
            $this->assertGreaterThanOrEqual($before, (int) $row->timecreated, $table);
            $this->assertEquals($row->timecreated, $row->timemodified, $table);
        }

        $DB->set_field('block_playerhud_trades', 'timecreated', 1000, ['id' => $tradeid]);
        $DB->set_field('block_playerhud_trades', 'timemodified', 1000, ['id' => $tradeid]);
        (new trades())->save_trade($this->trade_data($items + ['tradeid' => $tradeid, 'name' => 'Renamed']), $instanceid);

        $trade = $DB->get_record('block_playerhud_trades', ['id' => $tradeid], '*', MUST_EXIST);
        $this->assertEquals(1000, $trade->timecreated);
        $this->assertGreaterThanOrEqual($before, (int) $trade->timemodified);
    }
}
