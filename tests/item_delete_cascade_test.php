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
use block_playerhud\controller\items;
use block_playerhud\local\external_items;
use block_playerhud\tests\racing_database;
use context_block;

/**
 * Tests for items controller: find_orphaned_trades, delete_item, bulk_delete_items.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\controller\items
 * @covers     \block_playerhud\local\external_items
 */
final class item_delete_cascade_test extends advanced_testcase {
    /** @var int Block instance ID. */
    protected int $instanceid;

    /** @var context_block Block context. */
    protected context_block $context;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        $this->instanceid = $this->create_block_instance();
        $this->context = context_block::instance($this->instanceid);
    }

    // Tests for find_orphaned_trades() — single item scenarios.

    /**
     * Item is the only requirement → trade is orphaned.
     */
    public function test_sole_req_item_orphans_trade(): void {
        $coin   = $this->make_item('Coin');
        $sword  = $this->make_item('Sword');
        $tradeid = $this->make_trade('Sword trade', req: [$coin->id], rew: [$sword->id]);

        $orphans = items::find_orphaned_trades($this->instanceid, [$coin->id]);

        $this->assertArrayHasKey($tradeid, $orphans);
        $this->assertCount(1, $orphans);
    }

    /**
     * Item is one of two requirements → trade survives (still has another req).
     */
    public function test_one_of_two_req_items_does_not_orphan_trade(): void {
        $coin1  = $this->make_item('Coin1');
        $coin2  = $this->make_item('Coin2');
        $sword  = $this->make_item('Sword');
        $this->make_trade('Dual req trade', req: [$coin1->id, $coin2->id], rew: [$sword->id]);

        $orphans = items::find_orphaned_trades($this->instanceid, [$coin1->id]);

        $this->assertCount(0, $orphans);
    }

    /**
     * Item is the only reward → trade is orphaned.
     */
    public function test_sole_reward_item_orphans_trade(): void {
        $coin  = $this->make_item('Coin');
        $sword = $this->make_item('Sword');
        $tradeid = $this->make_trade('Sword trade', req: [$coin->id], rew: [$sword->id]);

        $orphans = items::find_orphaned_trades($this->instanceid, [$sword->id]);

        $this->assertArrayHasKey($tradeid, $orphans);
        $this->assertCount(1, $orphans);
    }

    /**
     * Item is one of two rewards → trade survives (still has another reward).
     */
    public function test_one_of_two_reward_items_does_not_orphan_trade(): void {
        $coin   = $this->make_item('Coin');
        $sword  = $this->make_item('Sword');
        $shield = $this->make_item('Shield');
        $this->make_trade('Dual reward trade', req: [$coin->id], rew: [$sword->id, $shield->id]);

        $orphans = items::find_orphaned_trades($this->instanceid, [$sword->id]);

        $this->assertCount(0, $orphans);
    }

    /**
     * Item is both the sole req and the sole reward → trade appears exactly once.
     */
    public function test_item_as_sole_req_and_sole_reward_appears_once(): void {
        $coin    = $this->make_item('Coin');
        $tradeid = $this->make_trade('Self trade', req: [$coin->id], rew: [$coin->id]);

        $orphans = items::find_orphaned_trades($this->instanceid, [$coin->id]);

        $this->assertArrayHasKey($tradeid, $orphans);
        $this->assertCount(1, $orphans);
    }

    /**
     * No trades exist → returns empty array.
     */
    public function test_no_trades_returns_empty(): void {
        $coin = $this->make_item('Coin');

        $orphans = items::find_orphaned_trades($this->instanceid, [$coin->id]);

        $this->assertCount(0, $orphans);
    }

    /**
     * Empty item list → returns empty array without DB errors.
     */
    public function test_empty_item_list_returns_empty(): void {
        $orphans = items::find_orphaned_trades($this->instanceid, []);

        $this->assertCount(0, $orphans);
    }

    // Tests for find_orphaned_trades() — bulk and multi-item scenarios.

    /**
     * Two items together empty a trade's req side; neither alone would.
     */
    public function test_bulk_two_items_together_orphan_trade(): void {
        $coin1  = $this->make_item('Coin1');
        $coin2  = $this->make_item('Coin2');
        $sword  = $this->make_item('Sword');
        $tradeid = $this->make_trade('Dual req trade', req: [$coin1->id, $coin2->id], rew: [$sword->id]);

        $orphans = items::find_orphaned_trades($this->instanceid, [$coin1->id, $coin2->id]);

        $this->assertArrayHasKey($tradeid, $orphans);
    }

    /**
     * Deleting item A orphans trade 1; deleting item B orphans trade 2; bulk returns both.
     */
    public function test_bulk_each_item_orphans_separate_trade(): void {
        $coina   = $this->make_item('CoinA');
        $coinb   = $this->make_item('CoinB');
        $reward  = $this->make_item('Reward');
        $tradeid1 = $this->make_trade('Trade A', req: [$coina->id], rew: [$reward->id]);
        $tradeid2 = $this->make_trade('Trade B', req: [$coinb->id], rew: [$reward->id]);

        $orphans = items::find_orphaned_trades($this->instanceid, [$coina->id, $coinb->id]);

        $this->assertArrayHasKey($tradeid1, $orphans);
        $this->assertArrayHasKey($tradeid2, $orphans);
        $this->assertCount(2, $orphans);
    }

    /**
     * Trade belongs to a different instance → not returned.
     */
    public function test_cross_instance_trade_not_returned(): void {
        global $DB;

        $otherid = $this->create_block_instance();
        $coin = $this->make_item('Coin', instanceid: $otherid);
        $rew  = $this->make_item('Reward', instanceid: $otherid);
        $this->make_trade('Other trade', req: [$coin->id], rew: [$rew->id], instanceid: $otherid);

        $orphans = items::find_orphaned_trades($this->instanceid, [$coin->id]);

        $this->assertCount(0, $orphans);
    }

    // Tests for delete_item() — database state assertions.

    /**
     * Deleting an item with no affected trades removes the item record.
     */
    public function test_delete_item_removes_item_record(): void {
        global $DB;

        $coin  = $this->make_item('Coin');
        $sword = $this->make_item('Sword');
        $this->make_trade('Trade', req: [$coin->id, $sword->id], rew: [$sword->id]);

        items::delete_item($coin, $this->instanceid, $this->context);

        $this->assertFalse($DB->record_exists('block_playerhud_items', ['id' => $coin->id]));
    }

    /**
     * Cascading delete removes the orphaned trade record.
     */
    public function test_delete_item_cascades_orphaned_trade(): void {
        global $DB;

        $coin    = $this->make_item('Coin');
        $sword   = $this->make_item('Sword');
        $tradeid = $this->make_trade('Trade', req: [$coin->id], rew: [$sword->id]);

        items::delete_item($coin, $this->instanceid, $this->context, [$tradeid]);

        $this->assertFalse($DB->record_exists('block_playerhud_items', ['id' => $coin->id]));
        $this->assertFalse($DB->record_exists('block_playerhud_trades', ['id' => $tradeid]));
        $this->assertFalse($DB->record_exists('block_playerhud_trade_reqs', ['tradeid' => $tradeid]));
        $this->assertFalse($DB->record_exists('block_playerhud_trade_rewards', ['tradeid' => $tradeid]));
    }

    /**
     * Non-orphaned trade (has another req) survives the deletion.
     */
    public function test_delete_item_does_not_remove_non_orphaned_trade(): void {
        global $DB;

        $coin1   = $this->make_item('Coin1');
        $coin2   = $this->make_item('Coin2');
        $sword   = $this->make_item('Sword');
        $tradeid = $this->make_trade('Trade', req: [$coin1->id, $coin2->id], rew: [$sword->id]);

        items::delete_item($coin1, $this->instanceid, $this->context);

        $this->assertFalse($DB->record_exists('block_playerhud_items', ['id' => $coin1->id]));
        $this->assertTrue($DB->record_exists('block_playerhud_trades', ['id' => $tradeid]));
        $this->assertFalse(
            $DB->record_exists('block_playerhud_trade_reqs', ['tradeid' => $tradeid, 'itemid' => $coin1->id])
        );
        $this->assertTrue(
            $DB->record_exists('block_playerhud_trade_reqs', ['tradeid' => $tradeid, 'itemid' => $coin2->id])
        );
    }

    /**
     * Seeds a story choice that charges an item, in the given instance.
     *
     * @param int $instanceid Block instance owning the chapter.
     * @param int $itemid Item the choice charges.
     * @param string $text Choice text.
     * @return int The new choice ID.
     */
    private function make_costly_choice(int $instanceid, int $itemid, string $text): int {
        global $DB;

        $chapter = $DB->insert_record('block_playerhud_chapters', (object) [
            'blockinstanceid' => $instanceid, 'title' => 'Chapter', 'sortorder' => 1,
        ]);
        $node = $DB->insert_record('block_playerhud_story_nodes', (object) [
            'chapterid' => $chapter, 'content' => 'Scene', 'is_start' => 1,
        ]);

        return (int) $DB->insert_record('block_playerhud_choices', (object) [
            'nodeid' => $node, 'text' => $text, 'cost_itemid' => $itemid, 'cost_item_qty' => 3,
        ]);
    }

    /**
     * Deleting an item stops the story choices of its instance from charging it, instead of
     * leaving them blocked for every student; choices that charge other items, and choices of
     * other instances, are untouched.
     */
    public function test_delete_item_stops_story_choices_from_charging_it(): void {
        global $DB;

        $doomed = $this->make_item('Doomed');
        $kept = $this->make_item('Kept');
        $otherinstance = $this->create_block_instance();
        $charging = $this->make_costly_choice($this->instanceid, $doomed->id, 'Charges doomed');
        $other = $this->make_costly_choice($this->instanceid, $kept->id, 'Charges kept');
        $foreign = $this->make_costly_choice($otherinstance, $doomed->id, 'Foreign instance');

        items::delete_item($doomed, $this->instanceid, $this->context);

        $this->assertEquals(0, $DB->get_field('block_playerhud_choices', 'cost_itemid', ['id' => $charging]));
        $this->assertEquals(1, $DB->get_field('block_playerhud_choices', 'cost_item_qty', ['id' => $charging]));
        $this->assertEquals($kept->id, $DB->get_field('block_playerhud_choices', 'cost_itemid', ['id' => $other]));
        $this->assertEquals(3, $DB->get_field('block_playerhud_choices', 'cost_item_qty', ['id' => $other]));
        $this->assertEquals($doomed->id, $DB->get_field('block_playerhud_choices', 'cost_itemid', ['id' => $foreign]));
    }

    /**
     * The bulk delete does the same for every selected item, and the confirmation finder lists
     * the choices before anything is deleted.
     */
    public function test_bulk_delete_stops_story_choices_from_charging_the_items(): void {
        global $DB;

        $a = $this->make_item('A');
        $b = $this->make_item('B');
        $first = $this->make_costly_choice($this->instanceid, $a->id, 'Charges A');
        $second = $this->make_costly_choice($this->instanceid, $b->id, 'Charges B');

        $affected = items::find_affected_quests($this->instanceid, [$a->id, $b->id]);
        $this->assertEqualsCanonicalizing(['Charges A', 'Charges B'], array_column($affected['choices'], 'name'));

        items::bulk_delete_items([$a->id => $a, $b->id => $b], $this->instanceid, $this->context);

        $this->assertEquals(0, $DB->get_field('block_playerhud_choices', 'cost_itemid', ['id' => $first]));
        $this->assertEquals(0, $DB->get_field('block_playerhud_choices', 'cost_itemid', ['id' => $second]));
        $this->assertSame([], items::find_affected_quests($this->instanceid, [$a->id, $b->id])['choices']);
    }

    // Tests for bulk_delete_items() — database state assertions.

    /**
     * Bulk delete removes all selected item records.
     */
    public function test_bulk_delete_removes_all_items(): void {
        global $DB;

        $coin1 = $this->make_item('Coin1');
        $coin2 = $this->make_item('Coin2');
        $items = [$coin1->id => $coin1, $coin2->id => $coin2];

        items::bulk_delete_items($items, $this->instanceid, $this->context);

        $this->assertFalse($DB->record_exists('block_playerhud_items', ['id' => $coin1->id]));
        $this->assertFalse($DB->record_exists('block_playerhud_items', ['id' => $coin2->id]));
    }

    /**
     * Bulk delete with cascade removes the orphaned trade.
     */
    public function test_bulk_delete_cascades_orphaned_trade(): void {
        global $DB;

        $coin1   = $this->make_item('Coin1');
        $coin2   = $this->make_item('Coin2');
        $sword   = $this->make_item('Sword');
        $tradeid = $this->make_trade('Trade', req: [$coin1->id, $coin2->id], rew: [$sword->id]);

        $items = [$coin1->id => $coin1, $coin2->id => $coin2];
        items::bulk_delete_items($items, $this->instanceid, $this->context, [$tradeid]);

        $this->assertFalse($DB->record_exists('block_playerhud_trades', ['id' => $tradeid]));
    }

    // Tests for delete_item()/bulk_delete_items() — XP reversal uses recorded xpawarded.

    /**
     * A student holding one copy earned via a finite drop (xpawarded = 100) and one via an
     * infinite drop (xpawarded = 0) only loses the 100 they actually earned when the item is
     * deleted, not item->xp x 2 copies.
     */
    public function test_delete_item_mixed_finite_infinite_drops_reverts_only_earned_xp(): void {
        global $DB;

        $item = $this->make_item_with_xp('Relic', 100);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player((int) $user->id, 500);
        $this->grant_copy((int) $user->id, $item->id, 100);
        $this->grant_copy((int) $user->id, $item->id, 0);

        items::delete_item($item, $this->instanceid, $this->context);

        $this->assertSame(400, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $this->instanceid,
            'userid'          => $user->id,
        ]));
    }

    /**
     * Same scenario as above, through bulk_delete_items() with a second, unrelated item mixed
     * in — only the recorded xpawarded of the deleted items' copies is reverted.
     */
    public function test_bulk_delete_items_mixed_finite_infinite_reverts_only_earned_xp(): void {
        global $DB;

        $item = $this->make_item_with_xp('Relic', 100);
        $other = $this->make_item_with_xp('Trinket', 50);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player((int) $user->id, 500);
        $this->grant_copy((int) $user->id, $item->id, 100);
        $this->grant_copy((int) $user->id, $item->id, 0);

        $items = [$item->id => $item, $other->id => $other];
        items::bulk_delete_items($items, $this->instanceid, $this->context);

        $this->assertSame(400, (int) $DB->get_field('block_playerhud_user', 'currentxp', [
            'blockinstanceid' => $this->instanceid,
            'userid'          => $user->id,
        ]));
    }

    /**
     * Deleting an item also removes block_playerhud_stack/block_playerhud_stack_log rows —
     * the storage generation every grant now uses — and reverses the XP they recorded, not
     * just what is left in block_playerhud_inventory.
     */
    public function test_delete_item_removes_stack_rows_and_reverts_xp(): void {
        global $DB;

        $item = $this->make_item_with_xp('Diamante', 30);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player((int) $user->id, 500);
        external_items::grant($this->instanceid, $item->id, (int) $user->id, 2, 'teacher', false);

        $xpcolumn = ['blockinstanceid' => $this->instanceid, 'userid' => $user->id];
        // The grant itself already applied +60 (2 x 30xp) — confirmed here so the final
        // assertion below proves delete_item() actually reversed it, rather than coincidentally
        // landing back on the seed value because nothing happened on either side.
        $this->assertSame(560, (int) $DB->get_field('block_playerhud_user', 'currentxp', $xpcolumn));

        items::delete_item($item, $this->instanceid, $this->context);

        $this->assertSame(0, $DB->count_records('block_playerhud_stack', ['itemid' => $item->id]));
        $this->assertSame(0, $DB->count_records('block_playerhud_stack_log', ['itemid' => $item->id]));
        $this->assertSame(500, (int) $DB->get_field('block_playerhud_user', 'currentxp', $xpcolumn));
    }

    /**
     * Same as above through bulk_delete_items().
     */
    public function test_bulk_delete_removes_stack_rows_and_reverts_xp(): void {
        global $DB;

        $item = $this->make_item_with_xp('Diamante', 30);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player((int) $user->id, 500);
        external_items::grant($this->instanceid, $item->id, (int) $user->id, 2, 'teacher', false);

        $xpcolumn = ['blockinstanceid' => $this->instanceid, 'userid' => $user->id];
        $this->assertSame(560, (int) $DB->get_field('block_playerhud_user', 'currentxp', $xpcolumn));

        items::bulk_delete_items([$item->id => $item], $this->instanceid, $this->context);

        $this->assertSame(0, $DB->count_records('block_playerhud_stack', ['itemid' => $item->id]));
        $this->assertSame(0, $DB->count_records('block_playerhud_stack_log', ['itemid' => $item->id]));
        $this->assertSame(500, (int) $DB->get_field('block_playerhud_user', 'currentxp', $xpcolumn));
    }

    /**
     * Deleting an item after a teacher revoked one of its stack_log grants only reverses the
     * XP the student still holds from it. The revoke already took the revoked grant's XP back
     * once; its compensating 'revoked' row repeats that amount, and summing it as a positive
     * figure used to deduct it twice more on delete — out of XP earned somewhere else.
     */
    public function test_delete_item_after_stack_revoke_reverts_only_remaining_xp(): void {
        global $DB;

        $item = $this->make_item_with_xp('Diamante', 50);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player((int) $user->id, 100);
        $revoked = external_items::grant($this->instanceid, $item->id, (int) $user->id, 1, 'teacher', false);
        external_items::grant($this->instanceid, $item->id, (int) $user->id, 1, 'map', false);
        items::revoke_stack_log_entry($revoked, $this->instanceid);

        $xpcolumn = ['blockinstanceid' => $this->instanceid, 'userid' => $user->id];
        $this->assertSame(150, (int) $DB->get_field('block_playerhud_user', 'currentxp', $xpcolumn));
        $impact = items::find_xp_impact([$item->id]);
        $this->assertSame(1, $impact->studentcount);
        $this->assertSame(50, $impact->totalxp);

        items::delete_item($item, $this->instanceid, $this->context);

        $this->assertSame(100, (int) $DB->get_field('block_playerhud_user', 'currentxp', $xpcolumn));
    }

    /**
     * A legacy inventory copy revoked with revoke_item() keeps its xpawarded, so deleting the
     * item must leave it out of the sum rather than deduct that XP a second time. Also run
     * through bulk_delete_items(), which shares the same helper.
     */
    public function test_bulk_delete_after_legacy_revoke_reverts_only_remaining_xp(): void {
        global $DB;

        $item = $this->make_item_with_xp('Relic', 100);
        $user = $this->getDataGenerator()->create_user();
        // 500 = 200 from other sources + the 3 x 100 copies granted below.
        $this->seed_player((int) $user->id, 500);
        $invid = $this->grant_copy((int) $user->id, $item->id, 100);
        $this->grant_copy((int) $user->id, $item->id, 100);
        $this->grant_copy((int) $user->id, $item->id, 100);
        items::revoke_item($invid, $this->instanceid);

        $xpcolumn = ['blockinstanceid' => $this->instanceid, 'userid' => $user->id];
        $this->assertSame(400, (int) $DB->get_field('block_playerhud_user', 'currentxp', $xpcolumn));
        $this->assertSame(200, items::find_xp_impact([$item->id])->totalxp);

        items::bulk_delete_items([$item->id => $item], $this->instanceid, $this->context);

        $this->assertSame(200, (int) $DB->get_field('block_playerhud_user', 'currentxp', $xpcolumn));
    }

    /**
     * A student whose only grant of the item was revoked holds no XP from it any more, so the
     * delete confirmation must not list them as affected at all.
     */
    public function test_find_xp_impact_ignores_fully_revoked_holder(): void {
        $item = $this->make_item_with_xp('Diamante', 50);
        $user = $this->getDataGenerator()->create_user();
        $this->seed_player((int) $user->id, 0);
        $logid = external_items::grant($this->instanceid, $item->id, (int) $user->id, 2, 'teacher', false);
        items::revoke_stack_log_entry($logid, $this->instanceid);

        $impact = items::find_xp_impact([$item->id]);

        $this->assertSame(0, $impact->studentcount);
        $this->assertSame(0, $impact->totalxp);
    }

    // Helper methods.

    // Tests for quests that reference the item being deleted or disabled.

    /**
     * Inserts a quest and returns it with its id populated.
     *
     * @param string $name Quest name.
     * @param int $instanceid Owning instance.
     * @param int $reqitemid Required item (specific-item quest) or 0.
     * @param int $rewarditemid Reward item or 0.
     * @return \stdClass Inserted record.
     */
    private function make_quest(string $name, int $instanceid, int $reqitemid = 0, int $rewarditemid = 0): \stdClass {
        global $DB;
        $quest = (object) [
            'blockinstanceid'   => $instanceid,
            'name'              => $name,
            'description'       => '',
            'type'              => $reqitemid > 0 ? quest::TYPE_SPECIFIC_ITEM : quest::TYPE_XP_TOTAL,
            'requirement'       => '1',
            'req_itemid'        => $reqitemid,
            'reward_xp'         => 10,
            'reward_itemid'     => $rewarditemid,
            'reward_itemqty'    => $rewarditemid > 0 ? 3 : 1,
            'required_class_id' => '0',
            'image_todo'        => '',
            'image_done'        => '',
            'enabled'           => 1,
            'timecreated'       => time(),
            'timemodified'      => time(),
        ];
        $quest->id = $DB->insert_record('block_playerhud_quests', $quest);
        return $quest;
    }

    /**
     * Quests are split by how they use the item — requirement or reward — and quests of other
     * instances or about other items are never reported.
     */
    public function test_find_affected_quests_splits_requirement_and_reward(): void {
        $gem   = $this->make_item('Gem');
        $other = $this->make_item('Other');
        $needs = $this->make_quest('Needs gem', $this->instanceid, $gem->id);
        $gives = $this->make_quest('Gives gem', $this->instanceid, 0, $gem->id);
        $this->make_quest('Unrelated', $this->instanceid, $other->id);
        $foreign = $this->create_block_instance();
        $this->make_quest('Foreign', $foreign, $gem->id, $gem->id);

        $affected = items::find_affected_quests($this->instanceid, [$gem->id]);

        $this->assertSame([$needs->id], array_keys($affected['requirement']));
        $this->assertSame([$gives->id], array_keys($affected['reward']));
        $this->assertSame('Needs gem', $affected['requirement'][$needs->id]->name);
    }

    /**
     * Deleting an item that is only a quest reward turns that quest into an XP-only quest
     * instead of leaving a dangling reward id; quests of other instances stay untouched.
     */
    public function test_delete_item_turns_reward_quests_into_xp_only(): void {
        global $DB;

        $gem = $this->make_item('Gem');
        $gives = $this->make_quest('Gives gem', $this->instanceid, 0, $gem->id);
        $foreign = $this->create_block_instance();
        $foreignquest = $this->make_quest('Foreign', $foreign, 0, $gem->id);

        items::delete_item($gem, $this->instanceid, $this->context);

        $row = $DB->get_record('block_playerhud_quests', ['id' => $gives->id]);
        $this->assertSame(0, (int) $row->reward_itemid);
        $this->assertSame(1, (int) $row->reward_itemqty);
        $this->assertSame(10, (int) $row->reward_xp);
        $this->assertSame($gem->id, (int) $DB->get_field('block_playerhud_quests', 'reward_itemid', [
            'id' => $foreignquest->id,
        ]));
    }

    /**
     * The same clean-up applies to bulk deletion.
     */
    public function test_bulk_delete_items_turns_reward_quests_into_xp_only(): void {
        global $DB;

        $gem = $this->make_item('Gem');
        $ring = $this->make_item('Ring');
        $a = $this->make_quest('Gives gem', $this->instanceid, 0, $gem->id);
        $b = $this->make_quest('Gives ring', $this->instanceid, 0, $ring->id);

        items::bulk_delete_items([$gem->id => $gem, $ring->id => $ring], $this->instanceid, $this->context);

        $this->assertSame(0, (int) $DB->get_field('block_playerhud_quests', 'reward_itemid', ['id' => $a->id]));
        $this->assertSame(0, (int) $DB->get_field('block_playerhud_quests', 'reward_itemid', ['id' => $b->id]));
    }

    /**
     * Creates a minimal block_instances row and returns its ID.
     *
     * @return int New instance ID.
     */
    private function create_block_instance(): int {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);
        return $DB->insert_record('block_instances', (object) [
            'blockname'         => 'playerhud',
            'parentcontextid'   => $coursecontext->id,
            'showinsubcontexts' => 0,
            'pagetypepattern'   => 'course-view-*',
            'defaultregion'     => 'side-pre',
            'defaultweight'     => 0,
            'configdata'        => base64_encode(serialize(new \stdClass())),
            'timecreated'       => time(),
            'timemodified'      => time(),
        ]);
    }

    /**
     * Inserts a minimal item record and returns it with id populated.
     *
     * @param string $name Item name.
     * @param int|null $instanceid Defaults to $this->instanceid.
     * @return \stdClass Inserted record.
     */
    private function make_item(string $name, ?int $instanceid = null): \stdClass {
        global $DB;
        $item = (object) [
            'blockinstanceid'   => $instanceid ?? $this->instanceid,
            'name'              => $name,
            'image'             => '',
            'description'       => '',
            'xp'                => 0,
            'enabled'           => 1,
            'tradable'          => 1,
            'secret'            => 0,
            'required_class_id' => '0',
            'action_type'       => '',
            'action_value'      => '',
            'timecreated'       => time(),
            'timemodified'      => time(),
        ];
        $item->id = $DB->insert_record('block_playerhud_items', $item);
        return $item;
    }

    /**
     * Inserts a trade with given req and reward item IDs. Returns the trade ID.
     *
     * @param string $name Trade name.
     * @param int[] $req Requirement item IDs.
     * @param int[] $rew Reward item IDs.
     * @param int|null $instanceid Defaults to $this->instanceid.
     * @return int Trade ID.
     */
    private function make_trade(string $name, array $req, array $rew, ?int $instanceid = null): int {
        global $DB;
        $iid = $instanceid ?? $this->instanceid;
        $tradeid = $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $iid,
            'name'            => $name,
            'groupid'         => 0,
            'centralized'     => 1,
            'onetime'         => 0,
            'timecreated'     => time(),
        ]);
        foreach ($req as $itemid) {
            $DB->insert_record('block_playerhud_trade_reqs', (object) [
                'tradeid' => $tradeid,
                'itemid'  => $itemid,
                'qty'     => 1,
            ]);
        }
        foreach ($rew as $itemid) {
            $DB->insert_record('block_playerhud_trade_rewards', (object) [
                'tradeid' => $tradeid,
                'itemid'  => $itemid,
                'qty'     => 1,
            ]);
        }
        return $tradeid;
    }

    /**
     * Provides the two ways of deleting items.
     *
     * @return array[] Whether the item is deleted through the bulk action.
     */
    public static function deletion_provider(): array {
        return ['single' => [false], 'bulk' => [true]];
    }

    /**
     * Two teachers deleting the same item at once take its XP back once.
     *
     * @dataProvider deletion_provider
     * @param bool $bulk Whether the item is deleted through the bulk action.
     */
    public function test_simultaneous_deletions_take_the_xp_back_once(bool $bulk): void {
        global $DB;

        $item = $this->make_item_with_xp('Relic', 100);
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        $this->seed_player($userid, 500);
        $this->grant_copy($userid, (int) $item->id, 100);

        // The other request has taken the XP back (and the student lost another 10) and removed the item, but this one
        // listed it before.
        racing_database::run(
            'block_playerhud_items',
            static function (\moodle_database $db) use ($item, $userid): void {
                $db->set_field('block_playerhud_user', 'currentxp', 390, ['userid' => $userid]);
                $db->delete_records('block_playerhud_items', ['id' => $item->id]);
            },
            fn() => $bulk
                ? items::bulk_delete_items([$item->id => $item], $this->instanceid, $this->context)
                : items::delete_item($item, $this->instanceid, $this->context)
        );

        $this->assertSame(390, (int) $DB->get_field('block_playerhud_user', 'currentxp', ['userid' => $userid]));
    }

    /**
     * Inserts an item with a specific XP value (make_item() always uses 0).
     *
     * @param string $name Item name.
     * @param int $xp XP value.
     * @return \stdClass Inserted record.
     */
    private function make_item_with_xp(string $name, int $xp): \stdClass {
        global $DB;
        $item = (object) [
            'blockinstanceid'   => $this->instanceid,
            'name'              => $name,
            'image'             => '',
            'description'       => '',
            'xp'                => $xp,
            'enabled'           => 1,
            'tradable'          => 1,
            'secret'            => 0,
            'required_class_id' => '0',
            'action_type'       => '',
            'action_value'      => '',
            'timecreated'       => time(),
            'timemodified'      => time(),
        ];
        $item->id = $DB->insert_record('block_playerhud_items', $item);
        return $item;
    }

    /**
     * Seeds a player record with a starting XP balance.
     *
     * @param int $userid Player user ID.
     * @param int $xp Starting XP.
     * @return void
     */
    private function seed_player(int $userid, int $xp): void {
        global $DB;
        $DB->insert_record('block_playerhud_user', (object) [
            'blockinstanceid' => $this->instanceid,
            'userid'          => $userid,
            'currentxp'       => $xp,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Grants a copy of an item to a user with a specific recorded xpawarded.
     *
     * @param int $userid Holder user ID.
     * @param int $itemid Item held.
     * @param int $xpawarded XP actually paid out for this copy.
     * @return int The new inventory row ID.
     */
    private function grant_copy(int $userid, int $itemid, int $xpawarded): int {
        global $DB;
        return (int) $DB->insert_record('block_playerhud_inventory', (object) [
            'userid'      => $userid,
            'itemid'      => $itemid,
            'dropid'      => 0,
            'source'      => 'map',
            'timecreated' => time(),
            'xpawarded'   => $xpawarded,
        ]);
    }
}
