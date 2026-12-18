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

use advanced_testcase;
use block_playerhud\local\external_items;
use block_playerhud\trade_manager;

/**
 * Tests for the trade and economy logic.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\trade_manager
 * @covers     \block_playerhud\event\trade_completed
 * @covers     \block_playerhud\local\external_items
 */
final class trade_test extends advanced_testcase {
    /** @var int Dummy block instance ID for testing. */
    protected $instanceid;

    /** @var \stdClass Dummy course. */
    protected $course;

    /**
     * Set up a block instance for the tests.
     */
    protected function setUp(): void {
        parent::setUp();

        global $DB;
        $this->resetAfterTest(true);
        $this->course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($this->course->id);

        $bi = new \stdClass();
        $bi->blockname = 'playerhud';
        $bi->parentcontextid = $coursecontext->id;
        $bi->showinsubcontexts = 0;
        $bi->pagetypepattern = 'course-view-*';
        $bi->defaultregion = 'side-pre';
        $bi->defaultweight = 0;
        $bi->configdata = base64_encode(serialize(new \stdClass()));
        $bi->timecreated = time();
        $bi->timemodified = time();
        $this->instanceid = $DB->insert_record('block_instances', $bi);
    }

    /**
     * Helper to create a dummy item.
     *
     * @param string $name Item name.
     * @return \stdClass The created item.
     */
    protected function create_dummy_item(string $name): \stdClass {
        global $DB;
        $item = new \stdClass();
        $item->blockinstanceid = $this->instanceid;
        $item->name = $name;
        $item->xp = 0;
        $item->image = '';
        $item->description = '';
        $item->enabled = 1;
        $item->secret = 0;
        $item->timecreated = time();
        $item->timemodified = time();
        $item->id = $DB->insert_record('block_playerhud_items', $item);
        return $item;
    }

    /**
     * Helper to inject items into user inventory.
     *
     * @param int $userid The user ID.
     * @param int $itemid The item ID.
     * @param int $qty The quantity to give.
     */
    protected function give_item_to_user(int $userid, int $itemid, int $qty): void {
        global $DB;
        $records = [];
        for ($i = 0; $i < $qty; $i++) {
            $records[] = (object)[
                'userid' => $userid,
                'itemid' => $itemid,
                'timecreated' => time(),
                'source' => 'test',
                'dropid' => 0,
            ];
        }
        $DB->insert_records('block_playerhud_inventory', $records);
    }

    /**
     * Test the zero N+1 assembly of trades, through the implementation the shop and the trades tab use.
     */
    public function test_get_full_trades_assembly(): void {
        global $DB;
        $herb = $this->create_dummy_item('Herb');
        $potion = $this->create_dummy_item('Health Potion');

        $trade = new \stdClass();
        $trade->blockinstanceid = $this->instanceid;
        $trade->name = 'Alchemist Trade';
        $trade->groupid = 0;
        $trade->centralized = 1;
        $trade->onetime = 1;
        $trade->timecreated = time();
        $tradeid = $DB->insert_record('block_playerhud_trades', $trade);

        $req = new \stdClass();
        $req->tradeid = $tradeid;
        $req->itemid = $herb->id;
        $req->qty = 3;
        $DB->insert_record('block_playerhud_trade_reqs', $req);

        $rew = new \stdClass();
        $rew->tradeid = $tradeid;
        $rew->itemid = $potion->id;
        $rew->qty = 1;
        $DB->insert_record('block_playerhud_trade_rewards', $rew);

        $trades = \block_playerhud\game::get_full_trades($this->instanceid);

        $this->assertCount(1, $trades);
        $fetchedtrade = $trades[$tradeid];

        $this->assertEquals('Alchemist Trade', $fetchedtrade->name);
        $this->assertCount(1, $fetchedtrade->requirements);
        $this->assertCount(1, $fetchedtrade->rewards);

        $this->assertEquals($herb->id, $fetchedtrade->requirements[0]->itemid);
        $this->assertEquals(3, $fetchedtrade->requirements[0]->qty);
        $this->assertEquals($potion->id, $fetchedtrade->rewards[0]->itemid);
        $this->assertEquals(1, $fetchedtrade->rewards[0]->qty);
    }

    /**
     * Test 1: Insufficient funds block.
     */
    public function test_trade_insufficient_funds(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $coin = $this->create_dummy_item('Coin');
        $potion = $this->create_dummy_item('Health Potion');

        $this->give_item_to_user($user->id, $coin->id, 3);

        $tradeid = $DB->insert_record('block_playerhud_trades', (object)[
            'blockinstanceid' => $this->instanceid,
            'name'            => 'Buy Potion',
            'groupid'         => 0,
            'onetime'         => 0,
            'timecreated'     => time(),
        ]);

        $DB->insert_record('block_playerhud_trade_reqs', (object)[
            'tradeid' => $tradeid,
            'itemid'  => $coin->id,
            'qty'     => 5,
        ]);

        $DB->insert_record('block_playerhud_trade_rewards', (object)[
            'tradeid' => $tradeid,
            'itemid'  => $potion->id,
            'qty'     => 1,
        ]);

        try {
            trade_manager::execute_trade($tradeid, $user->id, $this->instanceid, $this->course->id);
            $this->fail('Expected moodle_exception due to insufficient funds.');
        } catch (\moodle_exception $e) {
            $this->assertEquals('error_trade_insufficient', $e->errorcode);
            $this->assertStringContainsString('2x Coin', $e->getMessage());
        }
    }

    /**
     * The error raised when a balance changes between the check and the write names the item and
     * the units still missing; with no arguments the message showed its raw placeholders.
     */
    public function test_insufficient_items_exception_fills_in_its_placeholders(): void {
        $method = new \ReflectionMethod(trade_manager::class, 'insufficient_items_exception');
        $method->setAccessible(true);

        $known = $method->invoke(null, (object) ['name' => 'Coin'], 3);
        $this->assertStringContainsString('3x Coin', $known->getMessage());

        $unknown = $method->invoke(null, null, 2);
        $this->assertStringContainsString('2x ' . get_string('item', 'block_playerhud'), $unknown->getMessage());
        $this->assertStringNotContainsString('{$a', $unknown->getMessage());
    }

    /**
     * A trade referencing a disabled reward item is rejected outright, even with enough funds
     * — disabling an item must stop it from changing hands via trade too, not just via map
     * collection.
     */
    public function test_execute_trade_rejects_disabled_reward_item(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $coin = $this->create_dummy_item('Coin');
        $potion = $this->create_dummy_item('Health Potion');

        $this->give_item_to_user($user->id, $coin->id, 5);

        $tradeid = $DB->insert_record('block_playerhud_trades', (object)[
            'blockinstanceid' => $this->instanceid,
            'name'            => 'Buy Potion',
            'groupid'         => 0,
            'onetime'         => 0,
            'timecreated'     => time(),
        ]);
        $DB->insert_record('block_playerhud_trade_reqs', (object)[
            'tradeid' => $tradeid, 'itemid' => $coin->id, 'qty' => 5,
        ]);
        $DB->insert_record('block_playerhud_trade_rewards', (object)[
            'tradeid' => $tradeid, 'itemid' => $potion->id, 'qty' => 1,
        ]);

        $DB->set_field('block_playerhud_items', 'enabled', 0, ['id' => $potion->id]);

        try {
            trade_manager::execute_trade($tradeid, $user->id, $this->instanceid, $this->course->id);
            $this->fail('Expected moodle_exception due to a disabled reward item.');
        } catch (\moodle_exception $e) {
            $this->assertEquals('error_trade_invalid', $e->errorcode);
        }
    }

    /**
     * When the reward cannot be delivered mid-trade (stock lock held elsewhere past its
     * timeout), nothing is charged: the consumed cost and the trade log roll back with it,
     * instead of keeping the student's payment and recording a (possibly one-time) trade.
     */
    public function test_execute_trade_rolls_back_when_reward_grant_is_a_no_op(): void {
        global $CFG, $DB;
        // The code under test relies on a real transaction rollback, which the per-test outer
        // transaction would otherwise turn into a no-op.
        $this->preventResetByRollback();
        $user = $this->getDataGenerator()->create_user();
        $coin = $this->create_dummy_item('Coin');
        $potion = $this->create_dummy_item('Health Potion');
        $this->give_item_to_user($user->id, $coin->id, 5);

        $tradeid = $DB->insert_record('block_playerhud_trades', (object)[
            'blockinstanceid' => $this->instanceid,
            'name'            => 'Buy Potion',
            'groupid'         => 0,
            'onetime'         => 1,
            'timecreated'     => time(),
        ]);
        $DB->insert_record('block_playerhud_trade_reqs', (object)[
            'tradeid' => $tradeid, 'itemid' => $coin->id, 'qty' => 5,
        ]);
        $DB->insert_record('block_playerhud_trade_rewards', (object)[
            'tradeid' => $tradeid, 'itemid' => $potion->id, 'qty' => 1,
        ]);

        // The default pgsql advisory locks are re-entrant inside one session, so contention is
        // only observable with a lock type whose holders conflict within a single process.
        $CFG->lock_factory = '\core\lock\file_lock_factory';
        $factory = \core\lock\lock_config::get_lock_factory('block_playerhud');
        $held = $factory->get_lock(external_items::stack_lock_key($potion->id, $user->id), 1);
        $this->assertNotFalse($held);

        try {
            trade_manager::execute_trade($tradeid, $user->id, $this->instanceid, $this->course->id);
            $this->fail('Expected moodle_exception when the reward could not be granted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_reward_unavailable', $e->errorcode);
        } finally {
            $held->release();
        }

        $this->assertSame(0, $DB->count_records('block_playerhud_trade_log', ['tradeid' => $tradeid]));
        $this->assertSame(5, external_items::get_available_quantity($this->instanceid, $coin->id, $user->id));
    }

    /**
     * Test 2: Atomic transaction success.
     */
    public function test_trade_success_atomic(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $coin = $this->create_dummy_item('Coin');
        $potion = $this->create_dummy_item('Health Potion');

        $this->give_item_to_user($user->id, $coin->id, 5);

        $tradeid = $DB->insert_record('block_playerhud_trades', (object)[
            'blockinstanceid' => $this->instanceid,
            'name'            => 'Buy Potion',
            'groupid'         => 0,
            'onetime'         => 0,
            'timecreated'     => time(),
        ]);

        $DB->insert_record('block_playerhud_trade_reqs', (object)[
            'tradeid' => $tradeid,
            'itemid'  => $coin->id,
            'qty'     => 5,
        ]);

        $DB->insert_record('block_playerhud_trade_rewards', (object)[
            'tradeid' => $tradeid,
            'itemid'  => $potion->id,
            'qty'     => 1,
        ]);

        $result = trade_manager::execute_trade($tradeid, $user->id, $this->instanceid, $this->course->id);

        $this->assertStringContainsString('Health Potion', $result);

        // Consumed items are marked, not deleted — none should remain active.
        $activecoins = $DB->count_records_select(
            'block_playerhud_inventory',
            "userid = :uid AND itemid = :iid AND source NOT IN ('revoked', 'consumed')",
            ['uid' => $user->id, 'iid' => $coin->id]
        );
        $this->assertEquals(0, $activecoins, 'No active coins should remain after trade.');

        // Records are preserved with source=consumed for drop-limit tracking.
        $consumedcoins = $DB->count_records(
            'block_playerhud_inventory',
            ['userid' => $user->id, 'itemid' => $coin->id, 'source' => 'consumed']
        );
        $this->assertEquals(5, $consumedcoins, 'Spent coins must be retained as consumed.');

        $potionsowned = external_items::get_available_quantity($this->instanceid, $potion->id, $user->id);
        $this->assertEquals(1, $potionsowned, 'Potion should be awarded.');
    }

    /**
     * A trade costing and rewarding a high quantity settles in O(1) storage — one
     * block_playerhud_stack_log row on each side, never a row per unit — and never touches
     * block_playerhud_inventory.
     */
    public function test_trade_high_quantity_does_not_scale_inventory_rows(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $coin = $this->create_dummy_item('PlayerCoin');
        $diamante = $this->create_dummy_item('Diamante');

        external_items::grant($this->instanceid, $coin->id, $user->id, 500, 'playerwords', false);

        $tradeid = $DB->insert_record('block_playerhud_trades', (object)[
            'blockinstanceid' => $this->instanceid,
            'name'            => 'Buy Diamante',
            'groupid'         => 0,
            'onetime'         => 0,
            'timecreated'     => time(),
        ]);
        $DB->insert_record('block_playerhud_trade_reqs', (object)[
            'tradeid' => $tradeid, 'itemid' => $coin->id, 'qty' => 500,
        ]);
        $DB->insert_record('block_playerhud_trade_rewards', (object)[
            'tradeid' => $tradeid, 'itemid' => $diamante->id, 'qty' => 1000,
        ]);

        trade_manager::execute_trade($tradeid, $user->id, $this->instanceid, $this->course->id);

        $this->assertSame(0, external_items::get_available_quantity($this->instanceid, $coin->id, $user->id));
        $this->assertSame(1000, external_items::get_available_quantity($this->instanceid, $diamante->id, $user->id));
        $this->assertSame(0, $DB->count_records('block_playerhud_inventory', ['userid' => $user->id]));
        $this->assertSame(1, $DB->count_records('block_playerhud_stack_log', [
            'userid' => $user->id, 'itemid' => $diamante->id,
        ]));
    }

    /**
     * The delicate case flagged in the design: a trade cost split across both storage
     * generations must still succeed by spending everything available in
     * block_playerhud_stack before falling back to legacy inventory rows for the remainder.
     */
    public function test_trade_pays_cost_split_across_both_storage_generations(): void {
        $user = $this->getDataGenerator()->create_user();
        $coin = $this->create_dummy_item('PlayerCoin');
        $potion = $this->create_dummy_item('Health Potion');

        // 3 units already sitting in legacy inventory (pre-cutover), 2 more via the new engine.
        $this->give_item_to_user($user->id, $coin->id, 3);
        external_items::grant($this->instanceid, $coin->id, $user->id, 2, 'playerwords', false);

        global $DB;
        $tradeid = $DB->insert_record('block_playerhud_trades', (object)[
            'blockinstanceid' => $this->instanceid,
            'name'            => 'Buy Potion',
            'groupid'         => 0,
            'onetime'         => 0,
            'timecreated'     => time(),
        ]);
        $DB->insert_record('block_playerhud_trade_reqs', (object)[
            'tradeid' => $tradeid, 'itemid' => $coin->id, 'qty' => 5,
        ]);
        $DB->insert_record('block_playerhud_trade_rewards', (object)[
            'tradeid' => $tradeid, 'itemid' => $potion->id, 'qty' => 1,
        ]);

        $result = trade_manager::execute_trade($tradeid, $user->id, $this->instanceid, $this->course->id);

        $this->assertStringContainsString('Health Potion', $result);
        $this->assertSame(0, external_items::get_available_quantity($this->instanceid, $coin->id, $user->id));
        $this->assertSame(1, external_items::get_available_quantity($this->instanceid, $potion->id, $user->id));
    }

    /**
     * A successful trade fires trade_completed with the new trade_log row as objectid
     * and the tradeid in the other payload.
     */
    public function test_execute_trade_fires_trade_completed_event(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $coin = $this->create_dummy_item('Coin');
        $potion = $this->create_dummy_item('Health Potion');

        $this->give_item_to_user($user->id, $coin->id, 5);

        $tradeid = $DB->insert_record('block_playerhud_trades', (object)[
            'blockinstanceid' => $this->instanceid,
            'name'            => 'Buy Potion',
            'groupid'         => 0,
            'onetime'         => 0,
            'timecreated'     => time(),
        ]);

        $DB->insert_record('block_playerhud_trade_reqs', (object)[
            'tradeid' => $tradeid,
            'itemid'  => $coin->id,
            'qty'     => 5,
        ]);

        $DB->insert_record('block_playerhud_trade_rewards', (object)[
            'tradeid' => $tradeid,
            'itemid'  => $potion->id,
            'qty'     => 1,
        ]);

        $sink = $this->redirectEvents();
        trade_manager::execute_trade($tradeid, $user->id, $this->instanceid, $this->course->id);
        $events = array_values($sink->get_events());

        $this->assertCount(1, $events);
        $this->assertInstanceOf(\block_playerhud\event\trade_completed::class, $events[0]);
        $this->assertSame((int) $user->id, $events[0]->relateduserid);
        $this->assertSame((int) $tradeid, $events[0]->other['tradeid']);

        $logid = (int) $DB->get_field('block_playerhud_trade_log', 'id', ['tradeid' => $tradeid, 'userid' => $user->id]);
        $this->assertSame($logid, (int) $events[0]->objectid);
    }

    /**
     * Test 5: Consumed items cannot be reused in a subsequent trade.
     *
     * Regression test for the drop-limit reset bug: items spent in a trade
     * must not be counted as available inventory in future trades.
     */
    public function test_trade_consumed_items_not_reusable(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $pill = $this->create_dummy_item('Pill');
        $book = $this->create_dummy_item('Book');

        $this->give_item_to_user($user->id, $pill->id, 5);

        $tradeid = $DB->insert_record('block_playerhud_trades', (object)[
            'blockinstanceid' => $this->instanceid,
            'name'            => 'Buy Book',
            'groupid'         => 0,
            'onetime'         => 0,
            'timecreated'     => time(),
        ]);

        $DB->insert_record('block_playerhud_trade_reqs', (object)[
            'tradeid' => $tradeid,
            'itemid'  => $pill->id,
            'qty'     => 5,
        ]);

        $DB->insert_record('block_playerhud_trade_rewards', (object)[
            'tradeid' => $tradeid,
            'itemid'  => $book->id,
            'qty'     => 1,
        ]);

        // First trade consumes the 5 pills.
        trade_manager::execute_trade($tradeid, $user->id, $this->instanceid, $this->course->id);

        // Second attempt must fail: consumed records must not count as available.
        try {
            trade_manager::execute_trade($tradeid, $user->id, $this->instanceid, $this->course->id);
            $this->fail('Expected moodle_exception — consumed items must not be reusable.');
        } catch (\moodle_exception $e) {
            $this->assertEquals(
                'error_trade_insufficient',
                $e->errorcode,
                'Trade should fail with insufficient items, not pass with consumed ones.'
            );
        }
    }

    /**
     * Test 6: Drop pickup limit is preserved after items are consumed in a trade.
     *
     * A drop with maxusage=5 must stay exhausted after the student trades away
     * the collected items. The consumed inventory records are the only signal
     * that keeps the pickup counter from resetting.
     */
    public function test_drop_limit_preserved_after_trade(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $pill = $this->create_dummy_item('Pill');
        $book = $this->create_dummy_item('Book');

        // Simulate a drop with maxusage = 5.
        $dropid = $DB->insert_record('block_playerhud_drops', (object)[
            'blockinstanceid' => $this->instanceid,
            'itemid'          => $pill->id,
            'name'            => 'Forum drop',
            'maxusage'        => 5,
            'respawntime'     => 0,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        // Give the student 5 pills as if collected from that drop.
        $records = [];
        for ($i = 0; $i < 5; $i++) {
            $records[] = (object)[
                'userid'      => $user->id,
                'itemid'      => $pill->id,
                'dropid'      => $dropid,
                'source'      => 'map',
                'timecreated' => time(),
            ];
        }
        $DB->insert_records('block_playerhud_inventory', $records);

        // Execute trade: 5 pills → 1 book.
        $tradeid = $DB->insert_record('block_playerhud_trades', (object)[
            'blockinstanceid' => $this->instanceid,
            'name'            => 'Buy Book',
            'groupid'         => 0,
            'onetime'         => 0,
            'timecreated'     => time(),
        ]);

        $DB->insert_record('block_playerhud_trade_reqs', (object)[
            'tradeid' => $tradeid,
            'itemid'  => $pill->id,
            'qty'     => 5,
        ]);

        $DB->insert_record('block_playerhud_trade_rewards', (object)[
            'tradeid' => $tradeid,
            'itemid'  => $book->id,
            'qty'     => 1,
        ]);

        trade_manager::execute_trade($tradeid, $user->id, $this->instanceid, $this->course->id);

        // After trade, drop pickup counter must still read 5 (consumed records retained).
        $pickupcount = $DB->count_records('block_playerhud_inventory', [
            'userid' => $user->id,
            'dropid' => $dropid,
        ]);
        $this->assertEquals(
            5,
            $pickupcount,
            'Consumed records must be retained so the drop pickup limit is not reset.'
        );

        // Sanity: no active pills remain in inventory.
        $activepills = $DB->count_records_select(
            'block_playerhud_inventory',
            "userid = :uid AND itemid = :iid AND source NOT IN ('revoked', 'consumed')",
            ['uid' => $user->id, 'iid' => $pill->id]
        );
        $this->assertEquals(0, $activepills, 'No active pills should remain after trade.');
    }

    /**
     * Test 3: One-time limit enforcement.
     */
    public function test_trade_onetime_limit(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $coin = $this->create_dummy_item('Coin');
        $special = $this->create_dummy_item('Special Sword');

        $this->give_item_to_user($user->id, $coin->id, 10);

        $tradeid = $DB->insert_record('block_playerhud_trades', (object)[
            'blockinstanceid' => $this->instanceid,
            'name'            => 'Buy Sword',
            'groupid'         => 0,
            'onetime'         => 1,
            'timecreated'     => time(),
        ]);

        $DB->insert_record('block_playerhud_trade_reqs', (object)[
            'tradeid' => $tradeid,
            'itemid'  => $coin->id,
            'qty'     => 5,
        ]);

        $DB->insert_record('block_playerhud_trade_rewards', (object)[
            'tradeid' => $tradeid,
            'itemid'  => $special->id,
            'qty'     => 1,
        ]);

        trade_manager::execute_trade($tradeid, $user->id, $this->instanceid, $this->course->id);

        try {
            trade_manager::execute_trade($tradeid, $user->id, $this->instanceid, $this->course->id);
            $this->fail('Expected moodle_exception due to one-time restriction.');
        } catch (\moodle_exception $e) {
            $this->assertEquals('error_trade_onetime', $e->errorcode);
        }
    }

    /**
     * Test 4: Group restriction.
     */
    public function test_trade_group_restriction(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $coin = $this->create_dummy_item('Coin');
        $shield = $this->create_dummy_item('Shield');

        $this->give_item_to_user($user->id, $coin->id, 5);

        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);

        $tradeid = $DB->insert_record('block_playerhud_trades', (object)[
            'blockinstanceid' => $this->instanceid,
            'name'            => 'Group Trade',
            'groupid'         => $group->id,
            'onetime'         => 0,
            'timecreated'     => time(),
        ]);

        $DB->insert_record('block_playerhud_trade_reqs', (object)[
            'tradeid' => $tradeid,
            'itemid'  => $coin->id,
            'qty'     => 1,
        ]);

        $DB->insert_record('block_playerhud_trade_rewards', (object)[
            'tradeid' => $tradeid,
            'itemid'  => $shield->id,
            'qty'     => 1,
        ]);

        try {
            trade_manager::execute_trade($tradeid, $user->id, $this->instanceid, $this->course->id);
            $this->fail('Expected moodle_exception due to group restriction.');
        } catch (\moodle_exception $e) {
            $this->assertEquals('error_trade_group', $e->errorcode);
        }
    }

    /**
     * A trade cannot be made once the teacher turned Items off, even with a saved link to the
     * shop: nothing is charged and nothing is delivered.
     */
    public function test_execute_trade_is_refused_when_items_are_turned_off(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $coin = $this->create_dummy_item('Coin');
        $potion = $this->create_dummy_item('Health Potion');
        $this->give_item_to_user($user->id, $coin->id, 5);

        $tradeid = $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Buy Potion', 'groupid' => 0, 'onetime' => 0,
            'timecreated' => time(),
        ]);
        $DB->insert_record('block_playerhud_trade_reqs', (object) ['tradeid' => $tradeid, 'itemid' => $coin->id, 'qty' => 5]);
        $DB->insert_record('block_playerhud_trade_rewards', (object) ['tradeid' => $tradeid, 'itemid' => $potion->id, 'qty' => 1]);
        $DB->set_field(
            'block_instances',
            'configdata',
            base64_encode(serialize((object) ['enable_items' => 0])),
            ['id' => $this->instanceid]
        );

        try {
            trade_manager::execute_trade($tradeid, $user->id, $this->instanceid, $this->course->id);
            $this->fail('Expected error_feature_disabled.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_feature_disabled', $e->errorcode);
        }
        $this->assertTrue(game::has_item($user->id, $coin->id));
        $this->assertFalse(game::has_item($user->id, $potion->id));
    }

    /**
     * Trade requests as a shortcode may send them, for a trade left out of the shop.
     *
     * @return array[]
     */
    public static function trade_code_provider(): array {
        return [
            'shortcode trade with its link signature' => [0, 'signature', null, true],
            'shortcode trade without signature' => [0, '', null, false],
            'shortcode trade with a made-up signature' => [0, 'ZZZZZZ', null, false],
            'shortcode trade with its shortcode code, derived from its id' => [0, 'stored', null, false],
            'shortcode trade with the signature of another trade' => [0, 'other', null, false],
            'shortcode trade without signature, older filter' => [0, '', 2026120700, true],
            'shortcode trade with a made-up signature, older filter' => [0, 'ZZZZZZ', 2026120700, false],
            'shop trade without signature' => [1, '', null, true],
        ];
    }

    /**
     * A trade left out of the shop is made only with the signature of its link, except while the site runs an older
     * filter_playerhud, which sends none. A trade in the shop needs none.
     *
     * The code of the shortcode is not the signature: an older trade keeps the code derived from its id and creation
     * time, which a student can work back from a link, so neither that code nor the signature of a neighbouring trade
     * makes the trade.
     *
     * @dataProvider trade_code_provider
     * @param int $centralized Whether the trade is in the shop.
     * @param string $code What the request sends: "signature" for the trade's own, "stored" for its shortcode code,
     *                     "other" for the signature of another trade.
     * @param int|null $filterversion Installed filter_playerhud version, null for none.
     * @param bool $allowed Whether the trade goes through.
     */
    public function test_trade_needs_its_code_outside_the_shop(
        int $centralized,
        string $code,
        ?int $filterversion,
        bool $allowed
    ): void {
        global $DB;

        if ($filterversion === null) {
            unset_config('version', 'filter_playerhud');
        } else {
            set_config('version', $filterversion, 'filter_playerhud');
        }
        $user = $this->getDataGenerator()->create_user();
        $potion = $this->create_dummy_item('Health Potion');
        $tradeid = $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $this->instanceid,
            'name' => 'Free Potion',
            'groupid' => 0,
            'centralized' => $centralized,
            'onetime' => 0,
            'timecreated' => 1765000123,
        ]);
        $storedcode = \block_playerhud\utils::assign_trade_code((int) $tradeid);
        $this->assertSame(\block_playerhud\utils::legacy_trade_code((int) $tradeid, 1765000123), $storedcode);
        $DB->insert_record('block_playerhud_trade_rewards', (object) ['tradeid' => $tradeid, 'itemid' => $potion->id, 'qty' => 1]);
        $sent = [
            'signature' => \block_playerhud\utils::trade_link_token((int) $tradeid),
            'stored' => $storedcode,
            'other' => \block_playerhud\utils::trade_link_token((int) $tradeid + 1),
        ][$code] ?? $code;

        try {
            trade_manager::execute_trade($tradeid, $user->id, $this->instanceid, $this->course->id, $sent);
            $this->assertTrue($allowed, 'The trade went through.');
        } catch (\moodle_exception $e) {
            $this->assertFalse($allowed, 'The trade was refused: ' . $e->errorcode);
            $this->assertSame('error_trade_invalid', $e->errorcode);
        }

        $this->assertSame($allowed, \block_playerhud\game::has_item((int) $user->id, (int) $potion->id));
    }

    /**
     * The signature of a trade link comes from a secret of the site, created once: it stays the same between requests,
     * differs from trade to trade and changes when the secret does, so it cannot be worked out from the trade alone.
     */
    public function test_trade_link_signature_comes_from_a_secret_of_the_site(): void {
        unset_config('tradelinksecret', 'block_playerhud');

        $first = \block_playerhud\utils::trade_link_token(42);
        $secret = get_config('block_playerhud', 'tradelinksecret');
        $this->assertSame(32, strlen($secret));
        $this->assertMatchesRegularExpression('/^[0-9A-F]{16}$/', $first);
        $this->assertSame($first, \block_playerhud\utils::trade_link_token(42));
        $this->assertSame($secret, get_config('block_playerhud', 'tradelinksecret'));
        $this->assertNotSame($first, \block_playerhud\utils::trade_link_token(43));

        set_config('tradelinksecret', random_string(32), 'block_playerhud');
        $this->assertNotSame($first, \block_playerhud\utils::trade_link_token(42));
    }
}
