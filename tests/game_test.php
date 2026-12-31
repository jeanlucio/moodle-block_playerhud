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
use block_playerhud\game;
use block_playerhud\local\external_items;
use block_playerhud\tests\racing_database;
use block_playerhud\utils;

/**
 * Tests for the game logic class.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\game
 * @covers     \block_playerhud\event\xp_changed
 * @covers     \block_playerhud\event\item_collected
 * @covers     \block_playerhud\utils
 * @covers     \block_playerhud\local\external_items
 */
final class game_test extends advanced_testcase {
    /** @var int Dummy block instance ID for testing. */
    protected $instanceid;

    /**
     * Creates a real block instance in the database to satisfy context_block.
     */
    protected function setup_block_instance(): void {
        global $DB;

        // Create a real course and get its context.
        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);

        // Insert a real block instance.
        $bi = new \stdClass();
        $bi->blockname = 'playerhud';
        $bi->parentcontextid = $coursecontext->id;
        $bi->showinsubcontexts = 0;
        $bi->pagetypepattern = 'course-view-*';
        $bi->subpagepattern = null;
        $bi->defaultregion = 'side-pre';
        $bi->defaultweight = 0;

        // Provide empty config to avoid base64/unserialize warnings.
        $config = new \stdClass();
        $bi->configdata = base64_encode(serialize($config));

        $bi->timecreated = time();
        $bi->timemodified = time();

        $this->instanceid = $DB->insert_record('block_instances', $bi);
    }

    /**
     * Helper to create a dummy item for tests.
     *
     * @param string $name Item name.
     * @param int $xp XP value.
     * @return \stdClass The created item.
     */
    protected function create_dummy_item(string $name, int $xp): \stdClass {
        global $DB;
        $item = new \stdClass();
        $item->blockinstanceid = $this->instanceid;
        $item->name = $name;
        $item->xp = $xp;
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
     * Helper to create a dummy drop for tests.
     *
     * @param int $itemid The item ID.
     * @param int $maxusage Maximum collections allowed (0 for infinite).
     * @param int $respawntime Cooldown in seconds.
     * @param int $value Quantity granted per collection.
     * @return \stdClass The created drop.
     */
    protected function create_dummy_drop(int $itemid, int $maxusage, int $respawntime = 0, int $value = 1): \stdClass {
        global $DB;
        $drop = new \stdClass();
        $drop->blockinstanceid = $this->instanceid;
        $drop->itemid = $itemid;
        $drop->name = 'Test Location';
        $drop->maxusage = $maxusage;
        $drop->value = $value;
        $drop->respawntime = $respawntime;
        $drop->code = utils::generate_drop_code($this->instanceid);
        $drop->timecreated = time();
        $drop->timemodified = time();
        $drop->id = $DB->insert_record('block_playerhud_drops', $drop);
        return $drop;
    }

    /**
     * Test game statistics math (Levels, Max Levels, and Total XP).
     */
    public function test_get_game_stats(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        // 1. Setup config.
        $config = new \stdClass();
        $config->xp_per_level = 100;
        $config->max_levels = 10;

        // 2. Setup economy (Total Game XP).
        $item = $this->create_dummy_item('Test Item', 50);
        // A drop that can be collected 3 times. Total game XP should be 150.
        $this->create_dummy_drop($item->id, 3);

        // 3. Test Level 1 (50 XP).
        $stats = game::get_game_stats($config, $this->instanceid, 50);
        $this->assertEquals(1, $stats['level']);
        $this->assertEquals(150, $stats['total_game_xp']);
        $this->assertEquals(50, $stats['xp_next']); // Needs 50 more to reach 100.
        $this->assertFalse($stats['is_max']);

        // 4. Test Level 2 (150 XP).
        $stats = game::get_game_stats($config, $this->instanceid, 150);
        $this->assertEquals(2, $stats['level']);

        // 5. Test Max Level Cap (2000 XP - should cap at level 10).
        $stats = game::get_game_stats($config, $this->instanceid, 2000);
        $this->assertEquals(10, $stats['level']);
        $this->assertTrue($stats['is_max']);
    }

    /**
     * Test that enabled quest reward_xp is included in total_game_xp.
     */
    public function test_get_game_stats_includes_quest_xp(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $config = new \stdClass();
        $config->xp_per_level = 100;
        $config->max_levels   = 10;

        // 150 XP from a finite drop (item 50 XP × 3 collections).
        $item = $this->create_dummy_item('Iron Ore', 50);
        $this->create_dummy_drop($item->id, 3);

        // 50 XP available from an enabled quest reward.
        $DB->insert_record('block_playerhud_quests', (object)[
            'blockinstanceid'  => $this->instanceid,
            'name'             => 'Test Quest',
            'description'      => '',
            'type'             => 1,
            'requirement'      => '1',
            'req_itemid'       => 0,
            'reward_xp'        => 50,
            'reward_itemid'    => 0,
            'required_class_id' => '0',
            'image_todo'       => '📋',
            'image_done'       => '🏅',
            'enabled'          => 1,
            'timecreated'      => time(),
            'timemodified'     => time(),
        ]);

        $stats = game::get_game_stats($config, $this->instanceid, 0);

        $this->assertEquals(200, $stats['total_game_xp'], 'Quest reward_xp must be added to drop XP total.');
    }

    /**
     * Test that disabled quests do not contribute to total_game_xp.
     */
    public function test_get_game_stats_disabled_quest_excluded(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $config = new \stdClass();
        $config->xp_per_level = 100;
        $config->max_levels   = 10;

        $item = $this->create_dummy_item('Herb', 50);
        $this->create_dummy_drop($item->id, 3);

        // Disabled quest must NOT add to the total.
        $DB->insert_record('block_playerhud_quests', (object)[
            'blockinstanceid'  => $this->instanceid,
            'name'             => 'Disabled Quest',
            'description'      => '',
            'type'             => 1,
            'requirement'      => '1',
            'req_itemid'       => 0,
            'reward_xp'        => 500,
            'reward_itemid'    => 0,
            'required_class_id' => '0',
            'image_todo'       => '📋',
            'image_done'       => '🏅',
            'enabled'          => 0,
            'timecreated'      => time(),
            'timemodified'     => time(),
        ]);

        $stats = game::get_game_stats($config, $this->instanceid, 0);

        $this->assertEquals(150, $stats['total_game_xp'], 'Disabled quest must not count toward total_game_xp.');
    }

    /**
     * The XP total depends only on the block instance, and one page asks for it several times (the header, the tab,
     * the block itself): it is read from the database once per request and once per instance.
     */
    public function test_get_game_stats_reads_the_total_once_per_request(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $config = (object) ['xp_per_level' => 100, 'max_levels' => 10];
        $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Quest', 'description' => '', 'type' => 1, 'requirement' => '1',
            'reward_xp' => 70, 'enabled' => 1, 'timecreated' => time(), 'timemodified' => time(),
        ]);

        $first = game::get_game_stats($config, $this->instanceid, 10);
        $reads = $DB->perf_get_reads();
        $second = game::get_game_stats($config, $this->instanceid, 20);

        $this->assertSame(0, $DB->perf_get_reads() - $reads);
        $this->assertSame(70, $first['total_game_xp']);
        $this->assertSame(70, $second['total_game_xp']);
        $this->assertSame(0, game::get_game_stats($config, $this->instanceid + 1, 0)['total_game_xp']);
    }

    /**
     * get_game_stats()'s total_game_xp must always match economy_health()'s total_items_xp
     * for the same instance, since both are now backed by the same shared calculation
     * (analytics::game_xp_totals()) instead of two independent implementations.
     */
    public function test_get_game_stats_matches_economy_health_total(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $config = new \stdClass();
        $config->xp_per_level = 100;
        $config->max_levels   = 10;

        // Finite drop (counts), infinite drop (marked but adds 0), drop-less item (adds 0).
        $finite = $this->create_dummy_item('Gem', 50);
        $this->create_dummy_drop($finite->id, 3);
        $infinite = $this->create_dummy_item('Spring', 40);
        $this->create_dummy_drop($infinite->id, 0);
        $this->create_dummy_item('Loose', 999);

        $DB->insert_record('block_playerhud_quests', (object)[
            'blockinstanceid'  => $this->instanceid,
            'name'             => 'Bonus',
            'description'      => '',
            'type'             => 1,
            'requirement'      => '1',
            'req_itemid'       => 0,
            'reward_xp'        => 25,
            'reward_itemid'    => 0,
            'required_class_id' => '0',
            'image_todo'       => '📋',
            'image_done'       => '🏅',
            'enabled'          => 1,
            'timecreated'      => time(),
            'timemodified'     => time(),
        ]);

        $stats = game::get_game_stats($config, $this->instanceid, 0);
        $health = \block_playerhud\local\analytics::economy_health($this->instanceid, 100, 10);

        $this->assertEquals($health->total_items_xp, $stats['total_game_xp']);
        $this->assertEquals(175, $stats['total_game_xp']);
    }

    /**
     * Test the Anti-Farm rule: Infinite drops (maxusage = 0) must yield 0 XP.
     */
    public function test_process_collection_infinite_drop_anti_farm(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();

        // Create an item worth 100 XP, but on an infinite drop.
        $item = $this->create_dummy_item('Infinite Berry', 100);
        $drop = $this->create_dummy_drop($item->id, 0);

        // Process collection.
        $result = game::process_collection($this->instanceid, $drop->id, $user->id);

        $this->assertTrue($result['success']);

        // Assert the user got the item in inventory...
        $this->assertTrue(game::has_item($user->id, $item->id));

        // ...but assert the Anti-Farm rule worked: XP must be 0!
        $player = game::get_player($this->instanceid, $user->id);
        $this->assertEquals(0, $player->currentxp);
    }

    /**
     * A drop stored with a negative limit (an older AI-generated drop, or a restored one) is
     * unlimited for drop_guard, so it must also follow the anti-farm rule and pay no XP.
     */
    public function test_process_collection_negative_limit_drop_pays_no_xp(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();
        $item = $this->create_dummy_item('Endless Berry', 100);
        $drop = $this->create_dummy_drop($item->id, -1);

        $this->assertTrue(game::process_collection($this->instanceid, $drop->id, $user->id)['success']);
        $this->assertTrue(game::process_collection($this->instanceid, $drop->id, $user->id)['success']);

        $this->assertEquals(0, game::get_player($this->instanceid, $user->id)->currentxp);
    }

    /**
     * An item reserved for a character cannot be collected by a player of another character (or of
     * none), even when the drop id is sent directly; a player of the right character collects it.
     */
    public function test_process_collection_enforces_the_required_class(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $wizard = $DB->insert_record('block_playerhud_classes', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Wizard', 'description' => '', 'base_hp' => 80,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $item = $this->create_dummy_item('Wizard Staff', 10);
        $DB->set_field('block_playerhud_items', 'required_class_id', (string) $wizard, ['id' => $item->id]);
        $drop = $this->create_dummy_drop($item->id, 5);

        $outsider = $this->getDataGenerator()->create_user();
        try {
            game::process_collection($this->instanceid, $drop->id, $outsider->id);
            $this->fail('A player without the character must not collect the item.');
        } catch (\moodle_exception $e) {
            $this->assertSame('itemnotfound', $e->errorcode);
        }
        $this->assertFalse(game::has_item($outsider->id, $item->id));

        $member = $this->getDataGenerator()->create_user();
        $DB->insert_record('block_playerhud_rpg_progress', (object) [
            'blockinstanceid' => $this->instanceid, 'userid' => $member->id, 'classid' => $wizard, 'karma' => 0,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $this->assertTrue(game::process_collection($this->instanceid, $drop->id, $member->id)['success']);
        $this->assertTrue(game::has_item($member->id, $item->id));
    }

    /**
     * The first-PlayerCoin milestone sets its bit without touching timemodified, which is the
     * ranking's tie-breaker and moves only with an XP gain.
     */
    public function test_first_playercoin_milestone_keeps_the_ranking_tiebreaker(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();
        $player = game::get_player($this->instanceid, $user->id);
        $DB->set_field('block_playerhud_user', 'timemodified', 1700000000, ['id' => $player->id]);

        $coin = $this->create_dummy_item('PlayerCoin', 0);
        $DB->set_field('block_playerhud_items', 'action_type', 'playercoin', ['id' => $coin->id]);
        $drop = $this->create_dummy_drop($coin->id, 0);

        $result = game::process_collection($this->instanceid, $drop->id, $user->id);

        $this->assertSame('coin', $result['milestone']);
        $stored = $DB->get_record('block_playerhud_user', ['id' => $player->id], '*', MUST_EXIST);
        $this->assertSame(game::MILESTONE_COIN, (int) $stored->milestones & game::MILESTONE_COIN);
        $this->assertSame(1700000000, (int) $stored->timemodified);
    }

    /**
     * Test strict limit enforcement (maxusage).
     */
    public function test_process_collection_maxusage_limit(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();

        // Create a rare item that can only be collected ONCE.
        $item = $this->create_dummy_item('Rare Sword', 200);
        $drop = $this->create_dummy_drop($item->id, 1);

        // First collection should succeed.
        $result = game::process_collection($this->instanceid, $drop->id, $user->id);
        $this->assertTrue($result['success']);

        // The system MUST throw an exception on the second attempt.
        try {
            game::process_collection($this->instanceid, $drop->id, $user->id);
            $this->fail('Expected moodle_exception with errorcode limitreached');
        } catch (\moodle_exception $e) {
            $this->assertEquals('limitreached', $e->errorcode);
        }
    }

    /**
     * Test cooldown enforcement (respawntime).
     */
    public function test_process_collection_cooldown(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();

        // Create an item that can be collected 5 times, but requires waiting 1 hour.
        $item = $this->create_dummy_item('Daily Potion', 50);
        $drop = $this->create_dummy_drop($item->id, 5, 3600);

        // First collection should succeed.
        game::process_collection($this->instanceid, $drop->id, $user->id);

        // Trying again immediately MUST trigger the waitmore exception.
        try {
            game::process_collection($this->instanceid, $drop->id, $user->id);
            $this->fail('Expected moodle_exception with errorcode waitmore');
        } catch (\moodle_exception $e) {
            $this->assertEquals('waitmore', $e->errorcode);
        }
    }

    /**
     * A single collection of a drop configured with value > 1 grants that many units at once
     * (one balance update, one ledger row) and awards XP scaled by the same quantity.
     */
    public function test_process_collection_value_grants_multiple_units_at_once(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();
        $item = $this->create_dummy_item('Diamante', 10);
        $drop = $this->create_dummy_drop($item->id, 5, 0, 1000);

        $result = game::process_collection($this->instanceid, $drop->id, $user->id);

        $this->assertTrue($result['success']);
        $this->assertTrue(game::has_item($user->id, $item->id));
        $this->assertSame(1000, external_items::get_available_quantity($this->instanceid, $item->id, $user->id));
        $this->assertSame(1, $DB->count_records('block_playerhud_stack_log', ['userid' => $user->id, 'itemid' => $item->id]));
        $this->assertSame(0, $DB->count_records('block_playerhud_inventory', ['userid' => $user->id]));

        // XP is the item's per-unit value multiplied by the quantity granted this collection.
        $player = game::get_player($this->instanceid, $user->id);
        $this->assertSame(10000, (int) $player->currentxp);
    }

    /**
     * maxusage and value are independent axes that multiply: maxusage limits how many
     * collection EVENTS are allowed, value defines how much each event grants. A drop with
     * maxusage=3 and value=2 lets the student collect 3 times, 2 units each, 6 total — the
     * 4th attempt is blocked by maxusage regardless of value.
     */
    public function test_process_collection_maxusage_and_value_multiply_independently(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();
        $item = $this->create_dummy_item('Gema', 0);
        $drop = $this->create_dummy_drop($item->id, 3, 0, 2);

        game::process_collection($this->instanceid, $drop->id, $user->id);
        game::process_collection($this->instanceid, $drop->id, $user->id);
        game::process_collection($this->instanceid, $drop->id, $user->id);

        $this->assertSame(6, external_items::get_available_quantity($this->instanceid, $item->id, $user->id));

        try {
            game::process_collection($this->instanceid, $drop->id, $user->id);
            $this->fail('Expected moodle_exception with errorcode limitreached');
        } catch (\moodle_exception $e) {
            $this->assertEquals('limitreached', $e->errorcode);
        }
        // Still 6 — the blocked 4th attempt must not have granted anything.
        $this->assertSame(6, external_items::get_available_quantity($this->instanceid, $item->id, $user->id));
    }

    /**
     * item_data.qty, item_data.progress_text, item_data.progress_badge_text and
     * item_data.qty_text let a caller (the collect_item web service, consumed by
     * filter_playerhud's modal and drop card) refresh its UI after a successful collection
     * without re-deriving the drop's per-collection value or re-fetching totals itself.
     */
    public function test_process_collection_item_data_reports_qty_and_progress_text(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();
        $item = $this->create_dummy_item('Gema', 0);
        $drop = $this->create_dummy_drop($item->id, 3, 0, 2);

        game::process_collection($this->instanceid, $drop->id, $user->id);
        $result = game::process_collection($this->instanceid, $drop->id, $user->id);

        $this->assertSame(2, $result['item_data']['qty']);
        $this->assertFalse($result['limit_reached']);
        $this->assertSame(
            utils::format_drop_progress_count(2, 3),
            $result['item_data']['progress_text']
        );
        $this->assertSame(
            utils::format_drop_progress_badge(2, 3),
            $result['item_data']['progress_badge_text']
        );
        $this->assertSame(
            utils::format_drop_qty_per_collection(2),
            $result['item_data']['qty_text']
        );
    }

    /**
     * get_avatar_item returns the record when the item is an enabled avatar of the instance that the user owns.
     */
    public function test_get_avatar_item_returns_record_for_enabled_item(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $item = $this->create_power_item('Vampire', 'avatar_profile', '🧛');
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        external_items::grant($this->instanceid, (int) $item->id, $userid, 1, 'test', true);

        $result = game::get_avatar_item($this->instanceid, (int) $item->id, $userid);

        $this->assertNotNull($result);
        $this->assertEquals($item->id, (int) $result->id);
        $this->assertEquals('Vampire', $result->name);
    }

    /**
     * get_avatar_item returns null when the item is disabled (enabled = 0).
     */
    public function test_get_avatar_item_returns_null_for_disabled_item(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $item = $this->create_power_item('Disabled Avatar', 'avatar_profile', '🧛');
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        external_items::grant($this->instanceid, (int) $item->id, $userid, 1, 'test', true);
        $DB->set_field('block_playerhud_items', 'enabled', 0, ['id' => $item->id]);

        $result = game::get_avatar_item($this->instanceid, (int) $item->id, $userid);

        $this->assertNull($result);
    }

    /**
     * get_avatar_item returns null when the item belongs to a different block instance.
     */
    public function test_get_avatar_item_returns_null_for_foreign_instance(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $course = $this->getDataGenerator()->create_course();
        $instanceb = $DB->insert_record('block_instances', (object) [
            'blockname'         => 'playerhud',
            'parentcontextid'   => \context_course::instance($course->id)->id,
            'showinsubcontexts' => 0,
            'pagetypepattern'   => 'course-view-*',
            'defaultregion'     => 'side-pre',
            'defaultweight'     => 0,
            'configdata'        => base64_encode(serialize(new \stdClass())),
            'timecreated'       => time(),
            'timemodified'      => time(),
        ]);

        $foreignitemid = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $instanceb,
            'name'            => 'Foreign Avatar',
            'image'           => '🧛',
            'action_type'     => 'avatar_profile',
            'description'     => '',
            'xp'              => 0,
            'enabled'         => 1,
            'secret'          => 0,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        $userid = (int) $this->getDataGenerator()->create_user()->id;
        external_items::grant($instanceb, $foreignitemid, $userid, 1, 'test', true);

        $result = game::get_avatar_item($this->instanceid, $foreignitemid, $userid);

        $this->assertNull($result);
    }

    /**
     * get_avatar_item returns null when no item with the given ID exists.
     */
    public function test_get_avatar_item_returns_null_for_nonexistent_id(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $result = game::get_avatar_item($this->instanceid, 999999);

        $this->assertNull($result);
    }

    /**
     * Test that collecting a finite drop with XP > 0 awards the correct XP to the player.
     */
    public function test_process_collection_awards_xp_on_finite_drop(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();
        $item = $this->create_dummy_item('Golden Shield', 150);
        $drop = $this->create_dummy_drop($item->id, 2);

        $result = game::process_collection($this->instanceid, $drop->id, $user->id);

        $this->assertTrue($result['success']);
        $this->assertTrue(game::has_item($user->id, $item->id));

        $player = game::get_player($this->instanceid, $user->id);
        $this->assertEquals(150, $player->currentxp, 'Collecting a finite drop must award the full item XP.');

        global $DB;
        $this->assertSame(150, (int) $DB->get_field('block_playerhud_stack_log', 'xpawarded', ['userid' => $user->id]));
    }

    /**
     * An item configured with 0 XP is still collected but naturally awards nothing —
     * distinct from the infinite-drop anti-farm rule, which forces XP to 0 regardless
     * of the item's own value.
     */
    public function test_process_collection_zero_xp_item_awards_nothing(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();
        $item = $this->create_dummy_item('Plain Pebble', 0);
        $drop = $this->create_dummy_drop($item->id, 5);

        $result = game::process_collection($this->instanceid, $drop->id, $user->id);

        $this->assertTrue($result['success']);
        $this->assertTrue(game::has_item($user->id, $item->id));
        $this->assertSame(0, (int) game::get_player($this->instanceid, $user->id)->currentxp);

        global $DB;
        $this->assertSame(0, (int) $DB->get_field('block_playerhud_stack_log', 'xpawarded', ['userid' => $user->id]));
    }

    /**
     * process_collection fires item_collected with the new block_playerhud_stack_log row as
     * objectid and the item/drop/xp actually awarded in the other payload.
     */
    public function test_process_collection_fires_item_collected_event(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();
        $item = $this->create_dummy_item('Silver Coin', 40);
        $drop = $this->create_dummy_drop($item->id, 3);

        $sink = $this->redirectEvents();
        game::process_collection($this->instanceid, $drop->id, $user->id);
        $events = $sink->get_events();

        $itemevents = array_values(array_filter(
            $events,
            static fn($event) => $event instanceof \block_playerhud\event\item_collected
        ));
        $this->assertCount(1, $itemevents);

        $event = $itemevents[0];
        $this->assertSame((int) $user->id, $event->relateduserid);
        $this->assertSame((int) $item->id, $event->other['itemid']);
        $this->assertSame((int) $drop->id, $event->other['dropid']);
        $this->assertSame(40, $event->other['xp']);

        global $DB;
        $logid = (int) $DB->get_field('block_playerhud_stack_log', 'id', ['userid' => $user->id]);
        $this->assertSame($logid, (int) $event->objectid);
        // The declared table must be the one the object id belongs to.
        $this->assertSame('block_playerhud_stack_log', $event->objecttable);
    }

    /**
     * change_xp awards a positive delta and fires xp_changed with that delta.
     */
    public function test_change_xp_awards_and_fires_event(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();
        $player = game::get_player($this->instanceid, $user->id);

        $sink = $this->redirectEvents();
        $applied = game::change_xp($player, 120, $this->instanceid);

        $this->assertSame(120, $applied);
        $this->assertSame(120, (int) game::get_player($this->instanceid, $user->id)->currentxp);

        $events = $sink->get_events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(\block_playerhud\event\xp_changed::class, $events[0]);
        $this->assertSame(120, $events[0]->other['delta']);
        $this->assertSame((int) $user->id, $events[0]->relateduserid);
    }

    /**
     * change_xp deducts a negative delta and floors the total at zero; the event
     * carries the delta actually applied (clamped), not the requested one.
     */
    public function test_change_xp_deducts_and_floors_at_zero(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();
        $player = game::get_player($this->instanceid, $user->id);
        game::change_xp($player, 50, $this->instanceid);

        $sink = $this->redirectEvents();
        // Deduct more than the current total: floored to 0, applied delta is -50.
        $applied = game::change_xp($player, -200, $this->instanceid);

        $this->assertSame(-50, $applied);
        $this->assertSame(0, (int) game::get_player($this->instanceid, $user->id)->currentxp);

        $events = $sink->get_events();
        $this->assertCount(1, $events);
        $this->assertSame(-50, $events[0]->other['delta']);
    }

    /**
     * change_xp is a no-op (no write, no event) when the applied delta is zero.
     */
    public function test_change_xp_noop_fires_nothing(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();
        $player = game::get_player($this->instanceid, $user->id);

        $sink = $this->redirectEvents();
        // Already at 0; a deduction cannot go below 0, so nothing changes.
        $applied = game::change_xp($player, -10, $this->instanceid);

        $this->assertSame(0, $applied);
        $this->assertCount(0, $sink->get_events());
    }

    /**
     * change_xp works from the balance stored now, not from the copy of the player the caller
     * loaded earlier: an XP change made in between is kept, and so is a column changed since.
     */
    public function test_change_xp_does_not_overwrite_changes_made_since_the_player_was_loaded(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();
        $stale = game::get_player($this->instanceid, $user->id);

        // Another request awards 100 XP and the student hides from the ranking after $stale was read.
        $DB->update_record('block_playerhud_user', (object) [
            'id' => $stale->id, 'currentxp' => 100, 'ranking_visibility' => 0,
        ]);

        $applied = game::change_xp($stale, 30, $this->instanceid);

        $this->assertSame(30, $applied);
        $stored = $DB->get_record('block_playerhud_user', ['id' => $stale->id], '*', MUST_EXIST);
        $this->assertSame(130, (int) $stored->currentxp);
        $this->assertSame(0, (int) $stored->ranking_visibility);
        $this->assertSame(130, (int) $stale->currentxp);
    }

    /**
     * What changes one column of a player while another request awards them XP.
     *
     * @return array
     */
    public static function player_writes_provider(): array {
        return [
            'An XP change' => [
                static fn(\stdClass $player): int => game::change_xp($player, 10, (int) $player->blockinstanceid),
                160,
            ],
            'Turning the game off' => [
                static fn(\stdClass $player) => game::toggle_gamification(
                    (int) $player->blockinstanceid,
                    (int) $player->userid,
                    false
                ),
                150,
            ],
            'Hiding from the ranking' => [
                static fn(\stdClass $player) => game::toggle_ranking_visibility(
                    (int) $player->blockinstanceid,
                    (int) $player->userid,
                    false
                ),
                150,
            ],
            'Reaching a milestone' => [
                static fn(\stdClass $player) => game::mark_milestone($player, game::MILESTONE_INTRO),
                150,
            ],
        ];
    }

    /**
     * XP awarded by another request while this one waits for the player row is never overwritten.
     *
     * @dataProvider player_writes_provider
     * @param \Closure $write The change under test; receives the player.
     * @param int $expected XP expected at the end, from 100 and the 50 the other request awards.
     */
    public function test_player_writes_keep_concurrent_xp(\Closure $write, int $expected): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $player = game::get_player($this->instanceid, (int) $this->getDataGenerator()->create_user()->id);
        game::change_xp($player, 100, $this->instanceid);

        racing_database::run(
            'block_playerhud_user',
            static fn(\moodle_database $db) => $db->set_field('block_playerhud_user', 'currentxp', 150, ['id' => $player->id]),
            static fn() => $write($player)
        );

        $this->assertSame($expected, (int) $DB->get_field('block_playerhud_user', 'currentxp', ['id' => $player->id]));
    }

    /**
     * A milestone keeps the ones recorded since the player was read, and the date the ranking breaks ties by.
     */
    public function test_mark_milestone_keeps_other_milestones_and_the_tie_breaker(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $stale = game::get_player($this->instanceid, (int) $this->getDataGenerator()->create_user()->id);
        $DB->update_record('block_playerhud_user', (object) [
            'id' => $stale->id, 'milestones' => game::MILESTONE_RANKING, 'timemodified' => 1000,
        ]);

        game::mark_milestone($stale, game::MILESTONE_INTRO);

        $stored = $DB->get_record('block_playerhud_user', ['id' => $stale->id], '*', MUST_EXIST);
        $this->assertSame(game::MILESTONE_RANKING | game::MILESTONE_INTRO, (int) $stored->milestones);
        $this->assertSame((int) $stored->milestones, (int) $stale->milestones);
        $this->assertSame(1000, (int) $stored->timemodified);
    }

    /**
     * Test that get_leaderboard excludes users with the block/playerhud:manage capability.
     */
    public function test_get_leaderboard_excludes_managers(): void {
        global $DB;
        $this->resetAfterTest(true);

        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);

        $bi = new \stdClass();
        $bi->blockname = 'playerhud';
        $bi->parentcontextid = $coursecontext->id;
        $bi->showinsubcontexts = 0;
        $bi->pagetypepattern = 'course-view-*';
        $bi->subpagepattern = null;
        $bi->defaultregion = 'side-pre';
        $bi->defaultweight = 0;
        $bi->configdata = base64_encode(serialize(new \stdClass()));
        $bi->timecreated = time();
        $bi->timemodified = time();
        $instanceid = $DB->insert_record('block_instances', $bi);

        $student1 = $this->getDataGenerator()->create_user();
        $student2 = $this->getDataGenerator()->create_user();
        $teacher  = $this->getDataGenerator()->create_user();

        $this->getDataGenerator()->enrol_user($student1->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($student2->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');

        $now = time();
        foreach ([$student1->id, $student2->id, $teacher->id] as $uid) {
            $DB->insert_record('block_playerhud_user', (object) [
                'blockinstanceid'    => $instanceid,
                'userid'             => $uid,
                'currentxp'          => 100,
                'milestones' => game::MILESTONE_RANKING,
                'ranking_visibility' => 1,
                'enable_gamification' => 1,
                'timecreated'        => $now,
                'timemodified'       => $now,
            ]);
        }

        $result = game::get_leaderboard($instanceid, $student1->id, false);
        $rankeduserids = array_map('intval', array_column($result['individual'], 'userid'));

        $this->assertContains((int) $student1->id, $rankeduserids, 'Student 1 must appear in the ranking.');
        $this->assertContains((int) $student2->id, $rankeduserids, 'Student 2 must appear in the ranking.');
        $this->assertNotContains((int) $teacher->id, $rankeduserids, 'Teacher with manage capability must be excluded.');
    }

    /**
     * Regression test for the group ranking's is_my_group flag, refactored from a per-group
     * groups_is_member() DB call to a lookup against the already-loaded membership map
     * (performance finding from the security audit). Must still correctly flag only the
     * group(s) the viewing user actually belongs to.
     */
    public function test_get_leaderboard_group_ranking_flags_my_group_correctly(): void {
        global $DB;
        $this->resetAfterTest(true);

        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);
        $instanceid = $DB->insert_record('block_instances', (object) [
            'blockname' => 'playerhud', 'parentcontextid' => $coursecontext->id,
            'showinsubcontexts' => 0, 'pagetypepattern' => 'course-view-*', 'subpagepattern' => null,
            'defaultregion' => 'side-pre', 'defaultweight' => 0,
            'configdata' => base64_encode(serialize(new \stdClass())),
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        $student = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($other->id, $course->id, 'student');

        $mygroup = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $othergroup = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $mygroup->id, 'userid' => $student->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $othergroup->id, 'userid' => $other->id]);

        $now = time();
        foreach ([$student->id, $other->id] as $uid) {
            $DB->insert_record('block_playerhud_user', (object) [
                'blockinstanceid' => $instanceid, 'userid' => $uid, 'currentxp' => 100,
                'milestones' => game::MILESTONE_RANKING,
                'ranking_visibility' => 1, 'enable_gamification' => 1,
                'timecreated' => $now, 'timemodified' => $now,
            ]);
        }

        $result = game::get_leaderboard($instanceid, $student->id, false);
        $groupsbyid = [];
        foreach ($result['groups'] as $g) {
            $groupsbyid[$g->id] = $g;
        }

        $this->assertTrue($groupsbyid[$mygroup->id]->is_my_group, 'The viewing user\'s own group must be flagged.');
        $this->assertFalse(
            $groupsbyid[$othergroup->id]->is_my_group,
            'A group the viewing user does not belong to must not be flagged.'
        );
    }

    /**
     * The ranking counts only actively enrolled players: one whose enrolment has ended still has
     * status 0, but must neither be listed nor push the others down.
     */
    public function test_ranking_ignores_expired_enrolments(): void {
        global $DB;
        $this->resetAfterTest(true);

        $course = $this->getDataGenerator()->create_course();
        $instanceid = $DB->insert_record('block_instances', (object) [
            'blockname' => 'playerhud', 'parentcontextid' => \context_course::instance($course->id)->id,
            'showinsubcontexts' => 0, 'pagetypepattern' => 'course-view-*', 'subpagepattern' => null,
            'defaultregion' => 'side-pre', 'defaultweight' => 0,
            'configdata' => base64_encode(serialize(new \stdClass())),
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $generator = $this->getDataGenerator();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $expired = $generator->create_user();
        $generator->enrol_user($expired->id, $course->id, 'student', 'manual', time() - (2 * DAYSECS), time() - DAYSECS);
        $now = time();
        foreach ([$student->id => 100, $expired->id => 500] as $uid => $xp) {
            $DB->insert_record('block_playerhud_user', (object) [
                'blockinstanceid' => $instanceid, 'userid' => $uid, 'currentxp' => $xp,
                'milestones' => game::MILESTONE_RANKING,
                'ranking_visibility' => 1, 'enable_gamification' => 1,
                'timecreated' => $now, 'timemodified' => $now,
            ]);
        }

        $result = game::get_leaderboard($instanceid, $student->id, false);
        $listed = array_map('intval', array_column($result['individual'], 'userid'));

        $this->assertSame([(int) $student->id], $listed);
        $this->assertSame(1, game::get_user_rank($instanceid, $student->id, 100));
    }

    /**
     * Regression test for the security-audit finding: the group ranking must honor
     * SEPARATEGROUPS the same way the individual ranking already does — a student must not see
     * another group's name, member count or aggregate XP.
     */
    public function test_get_leaderboard_group_ranking_honors_separategroups(): void {
        global $DB;
        $this->resetAfterTest(true);

        $course = $this->getDataGenerator()->create_course([
            'groupmode' => SEPARATEGROUPS,
            'groupmodeforce' => 1,
        ]);
        $coursecontext = \context_course::instance($course->id);
        $instanceid = $DB->insert_record('block_instances', (object) [
            'blockname' => 'playerhud', 'parentcontextid' => $coursecontext->id,
            'showinsubcontexts' => 0, 'pagetypepattern' => 'course-view-*', 'subpagepattern' => null,
            'defaultregion' => 'side-pre', 'defaultweight' => 0,
            'configdata' => base64_encode(serialize(new \stdClass())),
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        $student = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($other->id, $course->id, 'student');

        $mygroup = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $othergroup = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $mygroup->id, 'userid' => $student->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $othergroup->id, 'userid' => $other->id]);

        $now = time();
        foreach ([$student->id, $other->id] as $uid) {
            $DB->insert_record('block_playerhud_user', (object) [
                'blockinstanceid' => $instanceid, 'userid' => $uid, 'currentxp' => 100,
                'milestones' => game::MILESTONE_RANKING,
                'ranking_visibility' => 1, 'enable_gamification' => 1,
                'timecreated' => $now, 'timemodified' => $now,
            ]);
        }

        $result = game::get_leaderboard($instanceid, $student->id, false);
        $groupids = array_column($result['groups'], 'id');

        $this->assertContains($mygroup->id, $groupids, 'The viewing user\'s own group must still appear.');
        $this->assertNotContains(
            $othergroup->id,
            $groupids,
            'SEPARATEGROUPS must hide another group\'s aggregate XP from the group ranking.'
        );
    }

    /**
     * A teacher (or anyone with moodle/site:accessallgroups) must still see every group's
     * ranking under SEPARATEGROUPS — the restriction is per-student, not global.
     */
    public function test_get_leaderboard_group_ranking_teacher_sees_all_groups_under_separategroups(): void {
        global $DB;
        $this->resetAfterTest(true);

        $course = $this->getDataGenerator()->create_course([
            'groupmode' => SEPARATEGROUPS,
            'groupmodeforce' => 1,
        ]);
        $coursecontext = \context_course::instance($course->id);
        $instanceid = $DB->insert_record('block_instances', (object) [
            'blockname' => 'playerhud', 'parentcontextid' => $coursecontext->id,
            'showinsubcontexts' => 0, 'pagetypepattern' => 'course-view-*', 'subpagepattern' => null,
            'defaultregion' => 'side-pre', 'defaultweight' => 0,
            'configdata' => base64_encode(serialize(new \stdClass())),
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        $teacher = $this->getDataGenerator()->create_user();
        $studenta = $this->getDataGenerator()->create_user();
        $studentb = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->getDataGenerator()->enrol_user($studenta->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($studentb->id, $course->id, 'student');

        $groupa = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $groupb = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupa->id, 'userid' => $studenta->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $groupb->id, 'userid' => $studentb->id]);

        $now = time();
        foreach ([$studenta->id, $studentb->id] as $uid) {
            $DB->insert_record('block_playerhud_user', (object) [
                'blockinstanceid' => $instanceid, 'userid' => $uid, 'currentxp' => 100,
                'milestones' => game::MILESTONE_RANKING,
                'ranking_visibility' => 1, 'enable_gamification' => 1,
                'timecreated' => $now, 'timemodified' => $now,
            ]);
        }

        $result = game::get_leaderboard($instanceid, $teacher->id, true);
        $groupids = array_column($result['groups'], 'id');

        $this->assertContains($groupa->id, $groupids);
        $this->assertContains($groupb->id, $groupids);
    }

    /**
     * A student holding moodle/site:accessallgroups — the core capability for bypassing
     * SEPARATEGROUPS — must see every group's ranking, matching core convention even though
     * $isteacher is false for this call.
     */
    public function test_get_leaderboard_group_ranking_honors_accessallgroups(): void {
        global $DB;
        $this->resetAfterTest(true);

        $course = $this->getDataGenerator()->create_course([
            'groupmode' => SEPARATEGROUPS,
            'groupmodeforce' => 1,
        ]);
        $coursecontext = \context_course::instance($course->id);
        $instanceid = $DB->insert_record('block_instances', (object) [
            'blockname' => 'playerhud', 'parentcontextid' => $coursecontext->id,
            'showinsubcontexts' => 0, 'pagetypepattern' => 'course-view-*', 'subpagepattern' => null,
            'defaultregion' => 'side-pre', 'defaultweight' => 0,
            'configdata' => base64_encode(serialize(new \stdClass())),
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        $viewer = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($viewer->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($other->id, $course->id, 'student');

        $mygroup = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $othergroup = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $mygroup->id, 'userid' => $viewer->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $othergroup->id, 'userid' => $other->id]);

        $studentrole = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
        assign_capability('moodle/site:accessallgroups', CAP_ALLOW, $studentrole->id, $coursecontext->id, true);
        accesslib_clear_all_caches_for_unit_testing();

        $now = time();
        foreach ([$viewer->id, $other->id] as $uid) {
            $DB->insert_record('block_playerhud_user', (object) [
                'blockinstanceid' => $instanceid, 'userid' => $uid, 'currentxp' => 100,
                'milestones' => game::MILESTONE_RANKING,
                'ranking_visibility' => 1, 'enable_gamification' => 1,
                'timecreated' => $now, 'timemodified' => $now,
            ]);
        }

        $result = game::get_leaderboard($instanceid, $viewer->id, false);
        $groupids = array_column($result['groups'], 'id');

        $this->assertContains($mygroup->id, $groupids);
        $this->assertContains($othergroup->id, $groupids);
    }

    /**
     * Who reads the ranking in a course with separate groups, and the place they must get.
     *
     * @return array
     */
    public static function separate_groups_rank_provider(): array {
        return [
            'In no group, with access to all groups' => [true, false, 4],
            'In a group, with access to all groups' => [true, true, 4],
            'In no group' => [false, false, 1],
            'In a group' => [false, true, 2],
        ];
    }

    /**
     * Under SEPARATEGROUPS, the rank shown in the block is the same the Ranking tab shows, for a non-editing
     * teacher who plays: among everyone with moodle/site:accessallgroups, among their own groups without it.
     *
     * @dataProvider separate_groups_rank_provider
     * @param bool $accessall Whether the viewer holds moodle/site:accessallgroups.
     * @param bool $ingroup Whether the viewer belongs to a group.
     * @param int $expected Rank expected in both places.
     */
    public function test_get_user_rank_agrees_with_leaderboard_under_separategroups(
        bool $accessall,
        bool $ingroup,
        int $expected
    ): void {
        global $DB;
        $this->resetAfterTest(true);
        $generator = $this->getDataGenerator();

        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $coursecontext = \context_course::instance($course->id);
        $instanceid = $DB->insert_record('block_instances', (object) [
            'blockname' => 'playerhud', 'parentcontextid' => $coursecontext->id,
            'showinsubcontexts' => 0, 'pagetypepattern' => 'course-view-*', 'subpagepattern' => null,
            'defaultregion' => 'side-pre', 'defaultweight' => 0,
            'configdata' => base64_encode(serialize(new \stdClass())),
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        $viewer = $generator->create_and_enrol($course, 'teacher');
        $viewergroup = $generator->create_group(['courseid' => $course->id]);
        $othergroup = $generator->create_group(['courseid' => $course->id]);
        $xpbyuser = [$viewer->id => 100];
        // One student in the viewer's group and two in the other one, all ahead of the viewer.
        foreach ([$viewergroup->id, $othergroup->id, $othergroup->id] as $groupid) {
            $student = $generator->create_and_enrol($course, 'student');
            $generator->create_group_member(['groupid' => $groupid, 'userid' => $student->id]);
            $xpbyuser[$student->id] = 500;
        }
        if ($ingroup) {
            $generator->create_group_member(['groupid' => $viewergroup->id, 'userid' => $viewer->id]);
        }
        if ($accessall) {
            $roleid = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
            assign_capability('moodle/site:accessallgroups', CAP_ALLOW, $roleid, $coursecontext->id, true);
        }

        $now = time();
        foreach ($xpbyuser as $userid => $xp) {
            $DB->insert_record('block_playerhud_user', (object) [
                'blockinstanceid' => $instanceid, 'userid' => $userid, 'currentxp' => $xp,
                'milestones' => game::MILESTONE_RANKING,
                'ranking_visibility' => 1, 'enable_gamification' => 1,
                'timecreated' => $now, 'timemodified' => $now,
            ]);
        }

        $entries = game::get_leaderboard($instanceid, (int) $viewer->id, false)['individual'];
        $mine = array_values(array_filter(
            $entries,
            static fn($entry): bool => (int) $entry->userid === (int) $viewer->id
        ));
        $this->assertCount(1, $mine);
        $this->assertSame($expected, (int) $mine[0]->rank);
        $this->assertSame($expected, game::get_user_rank($instanceid, (int) $viewer->id, 100));
    }

    /**
     * Regression test for the teacher group filter, refactored from a per-user
     * groups_is_member() DB call to a lookup against the already-loaded membership map
     * (performance finding from the security audit). Must still correctly restrict the
     * individual ranking to members of the filtered group only.
     */
    public function test_get_leaderboard_teacher_filtergroup_restricts_to_members(): void {
        global $DB;
        $this->resetAfterTest(true);

        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);
        $instanceid = $DB->insert_record('block_instances', (object) [
            'blockname' => 'playerhud', 'parentcontextid' => $coursecontext->id,
            'showinsubcontexts' => 0, 'pagetypepattern' => 'course-view-*', 'subpagepattern' => null,
            'defaultregion' => 'side-pre', 'defaultweight' => 0,
            'configdata' => base64_encode(serialize(new \stdClass())),
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        $teacher = $this->getDataGenerator()->create_user();
        $inmember = $this->getDataGenerator()->create_user();
        $outmember = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->getDataGenerator()->enrol_user($inmember->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($outmember->id, $course->id, 'student');

        $targetgroup = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $targetgroup->id, 'userid' => $inmember->id]);

        $now = time();
        foreach ([$inmember->id, $outmember->id] as $uid) {
            $DB->insert_record('block_playerhud_user', (object) [
                'blockinstanceid' => $instanceid, 'userid' => $uid, 'currentxp' => 100,
                'milestones' => game::MILESTONE_RANKING,
                'ranking_visibility' => 1, 'enable_gamification' => 1,
                'timecreated' => $now, 'timemodified' => $now,
            ]);
        }

        $result = game::get_leaderboard($instanceid, $teacher->id, true, (int) $targetgroup->id);
        $rankeduserids = array_map('intval', array_column($result['individual'], 'userid'));

        $this->assertContains((int) $inmember->id, $rankeduserids, 'Member of the filtered group must appear.');
        $this->assertNotContains((int) $outmember->id, $rankeduserids, 'Non-member of the filtered group must not appear.');
    }

    /**
     * xp_to_level maps XP to the configured level, clamped to the cap.
     */
    public function test_xp_to_level(): void {
        $this->assertEquals(1, game::xp_to_level(0, 100, 10));
        $this->assertEquals(1, game::xp_to_level(99, 100, 10));
        $this->assertEquals(2, game::xp_to_level(100, 100, 10));
        $this->assertEquals(3, game::xp_to_level(250, 100, 10));
        $this->assertEquals(10, game::xp_to_level(99999, 100, 10), 'Level must be capped at max_levels.');
        $this->assertEquals(1, game::xp_to_level(500, 0, 10), 'A zero xp-per-level must not divide by zero.');
    }

    /**
     * process_collection flags leveled_up only on the collection that crosses a level.
     */
    public function test_process_collection_leveled_up(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();
        // Default config: 100 XP per level. A 50 XP item needs two collections to level up.
        $item = $this->create_dummy_item('Herb', 50);
        $drop = $this->create_dummy_drop($item->id, 5);

        $first = game::process_collection($this->instanceid, $drop->id, $user->id);
        $this->assertFalse($first['game_data']['leveled_up'], 'First 50 XP collection stays on level 1.');

        $second = game::process_collection($this->instanceid, $drop->id, $user->id);
        $this->assertTrue($second['game_data']['leveled_up'], 'Reaching 100 XP must flag a level-up.');
    }

    /**
     * process_collection flags won only on the collection that reaches 100% of the game XP.
     */
    public function test_process_collection_won_transition(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();
        // Total game XP = 100 * 2 = 200. The second collection reaches 100%.
        $item = $this->create_dummy_item('Relic', 100);
        $drop = $this->create_dummy_drop($item->id, 2);

        $first = game::process_collection($this->instanceid, $drop->id, $user->id);
        $this->assertFalse($first['game_data']['won'], 'Halfway through the game is not a win.');

        $second = game::process_collection($this->instanceid, $drop->id, $user->id);
        $this->assertTrue($second['game_data']['won'], 'Reaching 100% of the game XP must flag a win.');
    }

    /**
     * The first PlayerCoin collection signals the coin milestone exactly once.
     */
    public function test_process_collection_first_coin_milestone(): void {
        global $DB;

        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();
        $item = $this->create_dummy_item('PlayerCoin', 0);
        $DB->set_field('block_playerhud_items', 'action_type', 'playercoin', ['id' => $item->id]);
        $drop = $this->create_dummy_drop($item->id, 3);

        $first = game::process_collection($this->instanceid, $drop->id, $user->id);
        $this->assertEquals('coin', $first['milestone'], 'First PlayerCoin must signal the coin milestone.');

        $player = game::get_player($this->instanceid, $user->id);
        $this->assertEquals(
            game::MILESTONE_COIN,
            (int) $player->milestones & game::MILESTONE_COIN,
            'The coin milestone bit must be persisted.'
        );

        $second = game::process_collection($this->instanceid, $drop->id, $user->id);
        $this->assertEquals('', $second['milestone'], 'A subsequent PlayerCoin must not signal again.');
    }

    /**
     * Create an item carrying a power type and emoji image.
     *
     * @param string $name Item name.
     * @param string $actiontype The action_type value (e.g. playercoin, avatar_profile).
     * @param string $image Emoji image.
     * @return \stdClass The created item.
     */
    protected function create_power_item(string $name, string $actiontype, string $image = ''): \stdClass {
        global $DB;
        $item = $this->create_dummy_item($name, 0);
        $DB->set_field('block_playerhud_items', 'action_type', $actiontype, ['id' => $item->id]);
        $DB->set_field('block_playerhud_items', 'image', $image, ['id' => $item->id]);
        $item->action_type = $actiontype;
        $item->image = $image;
        return $item;
    }

    /**
     * get_player auto-creates a default profile when none exists and reuses it afterwards.
     */
    public function test_get_player_creates_default_record(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setup_block_instance();
        $user = $this->getDataGenerator()->create_user();

        $this->assertEquals(0, $DB->count_records('block_playerhud_user', ['userid' => $user->id]));

        $player = game::get_player($this->instanceid, $user->id);
        $this->assertEquals(0, (int) $player->currentxp);
        $this->assertEquals(1, (int) $player->enable_gamification);
        $this->assertEquals(1, (int) $player->ranking_visibility);
        $this->assertNotEmpty($player->id);
        $this->assertEquals(1, $DB->count_records('block_playerhud_user', ['userid' => $user->id]));

        // A second call reuses the same record instead of inserting another.
        $again = game::get_player($this->instanceid, $user->id);
        $this->assertEquals($player->id, $again->id);
        $this->assertEquals(1, $DB->count_records('block_playerhud_user', ['userid' => $user->id]));
    }

    /**
     * toggle_gamification flips the enable_gamification flag both ways.
     */
    public function test_toggle_gamification(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();
        $user = $this->getDataGenerator()->create_user();

        game::toggle_gamification($this->instanceid, $user->id, false);
        $this->assertEquals(0, (int) game::get_player($this->instanceid, $user->id)->enable_gamification);

        game::toggle_gamification($this->instanceid, $user->id, true);
        $this->assertEquals(1, (int) game::get_player($this->instanceid, $user->id)->enable_gamification);
    }

    /**
     * toggle_ranking_visibility flips the ranking_visibility flag both ways.
     */
    public function test_toggle_ranking_visibility(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();
        $user = $this->getDataGenerator()->create_user();

        game::toggle_ranking_visibility($this->instanceid, $user->id, false);
        $this->assertEquals(0, (int) game::get_player($this->instanceid, $user->id)->ranking_visibility);

        game::toggle_ranking_visibility($this->instanceid, $user->id, true);
        $this->assertEquals(1, (int) game::get_player($this->instanceid, $user->id)->ranking_visibility);
    }

    /**
     * get_inventory returns owned items and hides revoked or consumed entries.
     */
    public function test_get_inventory_excludes_revoked_and_consumed(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setup_block_instance();
        $user = $this->getDataGenerator()->create_user();

        $kept = $this->create_dummy_item('Kept', 10);
        $revoked = $this->create_dummy_item('Revoked', 10);
        $consumed = $this->create_dummy_item('Consumed', 10);

        $now = time();
        $DB->insert_records('block_playerhud_inventory', [
            (object) ['userid' => $user->id, 'itemid' => $kept->id, 'dropid' => 0, 'source' => 'map', 'timecreated' => $now],
            (object) ['userid' => $user->id, 'itemid' => $revoked->id,
                'dropid' => 0, 'source' => 'revoked', 'timecreated' => $now],
            (object) ['userid' => $user->id, 'itemid' => $consumed->id,
                'dropid' => 0, 'source' => 'consumed', 'timecreated' => $now],
        ]);

        $inventory = game::get_inventory($user->id, $this->instanceid);
        $itemids = array_map(static fn($row) => (int) $row->id, $inventory);

        $this->assertContains((int) $kept->id, $itemids);
        $this->assertNotContains((int) $revoked->id, $itemids);
        $this->assertNotContains((int) $consumed->id, $itemids);
    }

    /**
     * has_item reflects whether the user owns a given item.
     */
    public function test_has_item(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setup_block_instance();
        $user = $this->getDataGenerator()->create_user();
        $item = $this->create_dummy_item('Owned', 10);

        $this->assertFalse(game::has_item($user->id, $item->id));

        $DB->insert_record('block_playerhud_inventory', (object) [
            'userid' => $user->id, 'itemid' => $item->id, 'dropid' => 0, 'source' => 'map', 'timecreated' => time(),
        ]);

        $this->assertTrue(game::has_item($user->id, $item->id));
    }

    /**
     * get_user_rank orders by XP, breaks ties by earlier arrival and excludes managers.
     */
    public function test_get_user_rank_tiebreak_and_manager_exclusion(): void {
        global $DB;
        $this->resetAfterTest(true);

        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);
        $bi = (object) [
            'blockname' => 'playerhud', 'parentcontextid' => $coursecontext->id, 'showinsubcontexts' => 0,
            'pagetypepattern' => 'course-view-*', 'subpagepattern' => null, 'defaultregion' => 'side-pre',
            'defaultweight' => 0, 'configdata' => base64_encode(serialize(new \stdClass())),
            'timecreated' => time(), 'timemodified' => time(),
        ];
        $instanceid = $DB->insert_record('block_instances', $bi);

        $leader = $this->getDataGenerator()->create_user();
        $earlytie = $this->getDataGenerator()->create_user();
        $latetie = $this->getDataGenerator()->create_user();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($leader->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($earlytie->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($latetie->id, $course->id, 'student');
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');

        $now = time();
        // Leader leads on XP; the two tied players share XP but arrived at different times.
        $rows = [
            [$leader->id, 300, $now],
            [$earlytie->id, 200, $now - 100],
            [$latetie->id, 200, $now],
            [$teacher->id, 999, $now - 500],
        ];
        foreach ($rows as [$uid, $xp, $tm]) {
            $DB->insert_record('block_playerhud_user', (object) [
                'blockinstanceid' => $instanceid, 'userid' => $uid, 'currentxp' => $xp,
                'milestones' => game::MILESTONE_RANKING,
                'enable_gamification' => 1, 'ranking_visibility' => 1, 'timecreated' => $tm, 'timemodified' => $tm,
            ]);
        }

        // Manager is excluded despite the highest XP, so the leader is rank 1.
        $this->assertEquals(1, game::get_user_rank($instanceid, $leader->id, 300));
        // Earlier arrival wins the tie.
        $this->assertEquals(2, game::get_user_rank($instanceid, $earlytie->id, 200));
        $this->assertEquals(3, game::get_user_rank($instanceid, $latetie->id, 200));
    }

    /**
     * get_user_rank only counts users still enrolled in the course.
     */
    public function test_get_user_rank_respects_enrolment(): void {
        global $DB;
        $this->resetAfterTest(true);

        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);
        $bi = (object) [
            'blockname' => 'playerhud', 'parentcontextid' => $coursecontext->id, 'showinsubcontexts' => 0,
            'pagetypepattern' => 'course-view-*', 'subpagepattern' => null, 'defaultregion' => 'side-pre',
            'defaultweight' => 0, 'configdata' => base64_encode(serialize(new \stdClass())),
            'timecreated' => time(), 'timemodified' => time(),
        ];
        $instanceid = $DB->insert_record('block_instances', $bi);

        $enrolled = $this->getDataGenerator()->create_user();
        $ghost = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($enrolled->id, $course->id, 'student');

        $now = time();
        foreach ([[$enrolled->id, 100], [$ghost->id, 500]] as [$uid, $xp]) {
            $DB->insert_record('block_playerhud_user', (object) [
                'blockinstanceid' => $instanceid, 'userid' => $uid, 'currentxp' => $xp,
                'milestones' => game::MILESTONE_RANKING,
                'enable_gamification' => 1, 'ranking_visibility' => 1, 'timecreated' => $now, 'timemodified' => $now,
            ]);
        }

        // The higher-XP ghost is not enrolled, so the enrolled student still ranks 1.
        $this->assertEquals(1, game::get_user_rank($instanceid, $enrolled->id, 100));
    }

    /**
     * get_full_trades populates each trade with its requirement and reward items.
     */
    public function test_get_full_trades_populates_requirements_and_rewards(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $cost = $this->create_dummy_item('Coin', 0);
        $prize = $this->create_dummy_item('Trophy', 0);
        $tradeid = $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Trophy Trade',
            'groupid' => 0, 'centralized' => 1, 'onetime' => 0, 'timecreated' => time(),
        ]);
        $DB->insert_record('block_playerhud_trade_reqs', (object) ['tradeid' => $tradeid, 'itemid' => $cost->id, 'qty' => 3]);
        $DB->insert_record('block_playerhud_trade_rewards', (object) ['tradeid' => $tradeid, 'itemid' => $prize->id, 'qty' => 1]);

        $trades = game::get_full_trades($this->instanceid);
        $this->assertArrayHasKey($tradeid, $trades);
        $trade = $trades[$tradeid];
        $this->assertCount(1, $trade->requirements);
        $this->assertCount(1, $trade->rewards);
        $this->assertEquals($cost->id, reset($trade->requirements)->itemid);
        $this->assertEquals(3, (int) reset($trade->requirements)->qty);
        $this->assertEquals($prize->id, reset($trade->rewards)->itemid);
    }

    /**
     * get_full_trades returns an empty array when the instance has no trades.
     */
    public function test_get_full_trades_empty(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();
        $this->assertSame([], game::get_full_trades($this->instanceid));
    }

    /**
     * A trade with all enabled requirement/reward items is not flagged unavailable.
     */
    public function test_get_full_trades_available_when_all_items_enabled(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $cost = $this->create_dummy_item('Coin', 0);
        $prize = $this->create_dummy_item('Trophy', 0);
        $tradeid = $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Trophy Trade',
            'groupid' => 0, 'centralized' => 1, 'onetime' => 0, 'timecreated' => time(),
        ]);
        $DB->insert_record('block_playerhud_trade_reqs', (object) ['tradeid' => $tradeid, 'itemid' => $cost->id, 'qty' => 3]);
        $DB->insert_record('block_playerhud_trade_rewards', (object) ['tradeid' => $tradeid, 'itemid' => $prize->id, 'qty' => 1]);

        $trades = game::get_full_trades($this->instanceid);

        $this->assertFalse($trades[$tradeid]->unavailable);
    }

    /**
     * A trade with a disabled requirement item is flagged unavailable, even though the reward
     * item is enabled.
     */
    public function test_get_full_trades_unavailable_when_requirement_item_disabled(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $cost = $this->create_dummy_item('Coin', 0);
        $prize = $this->create_dummy_item('Trophy', 0);
        $tradeid = $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Trophy Trade',
            'groupid' => 0, 'centralized' => 1, 'onetime' => 0, 'timecreated' => time(),
        ]);
        $DB->insert_record('block_playerhud_trade_reqs', (object) ['tradeid' => $tradeid, 'itemid' => $cost->id, 'qty' => 3]);
        $DB->insert_record('block_playerhud_trade_rewards', (object) ['tradeid' => $tradeid, 'itemid' => $prize->id, 'qty' => 1]);
        $DB->set_field('block_playerhud_items', 'enabled', 0, ['id' => $cost->id]);

        $trades = game::get_full_trades($this->instanceid);

        $this->assertTrue($trades[$tradeid]->unavailable);
    }

    /**
     * A trade with a disabled reward item is flagged unavailable too, not just requirements.
     */
    public function test_get_full_trades_unavailable_when_reward_item_disabled(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $cost = $this->create_dummy_item('Coin', 0);
        $prize = $this->create_dummy_item('Trophy', 0);
        $tradeid = $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Trophy Trade',
            'groupid' => 0, 'centralized' => 1, 'onetime' => 0, 'timecreated' => time(),
        ]);
        $DB->insert_record('block_playerhud_trade_reqs', (object) ['tradeid' => $tradeid, 'itemid' => $cost->id, 'qty' => 3]);
        $DB->insert_record('block_playerhud_trade_rewards', (object) ['tradeid' => $tradeid, 'itemid' => $prize->id, 'qty' => 1]);
        $DB->set_field('block_playerhud_items', 'enabled', 0, ['id' => $prize->id]);

        $trades = game::get_full_trades($this->instanceid);

        $this->assertTrue($trades[$tradeid]->unavailable);
    }

    /**
     * build_trade_suggestions yields one suggestion per uncovered avatar plus a bundle,
     * with discounted cost for robot/alien avatars.
     */
    public function test_build_trade_suggestions(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $coin = $this->create_power_item('PlayerCoin', 'playercoin', '🪙');
        $robot = $this->create_power_item('Robot', 'avatar_profile', '🤖');
        $fox = $this->create_power_item('Fox', 'avatar_profile', '🦊');

        $suggestions = game::build_trade_suggestions($this->instanceid);

        $byuid = [];
        foreach ($suggestions as $sug) {
            $byuid[$sug['uid']] = $sug;
        }

        $this->assertArrayHasKey('ind_' . $robot->id, $byuid);
        $this->assertArrayHasKey('ind_' . $fox->id, $byuid);
        $this->assertArrayHasKey('bundle_all', $byuid);

        // Robot/alien avatars are discounted to 1 coin; ordinary avatars cost 5.
        $this->assertEquals(1, $byuid['ind_' . $robot->id]['cost_qty']);
        $this->assertEquals(5, $byuid['ind_' . $fox->id]['cost_qty']);
        $this->assertEquals(50, $byuid['bundle_all']['cost_qty']);
        $this->assertEquals($coin->id, $byuid['ind_' . $robot->id]['cost_itemid']);
        $this->assertCount(2, $byuid['bundle_all']['rewards']);
    }

    /**
     * Regression test for the security-audit finding: an avatar's raw image field must never
     * reach the trade-suggestion array unsanitised: the form escapes reward_emoji, but the
     * markup itself has no place in an emoji.
     */
    public function test_build_trade_suggestions_strips_tags_from_avatar_image(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $this->create_power_item('PlayerCoin', 'playercoin', '🪙');
        $payload = '<img src=x onerror="fetch(\'https://attacker.tld/c\')">';
        $avatar = $this->create_power_item('Evil Avatar', 'avatar_profile', $payload);

        $suggestions = game::build_trade_suggestions($this->instanceid);

        $byuid = [];
        foreach ($suggestions as $sug) {
            $byuid[$sug['uid']] = $sug;
        }

        $this->assertStringNotContainsString('<img', $byuid['ind_' . $avatar->id]['reward_emoji']);
        $this->assertStringNotContainsString('onerror', $byuid['ind_' . $avatar->id]['reward_emoji']);
    }

    /**
     * build_trade_suggestions skips an avatar that is already the sole reward of a trade.
     */
    public function test_build_trade_suggestions_skips_covered_avatar(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $this->create_power_item('PlayerCoin', 'playercoin', '🪙');
        $covered = $this->create_power_item('Fox', 'avatar_profile', '🦊');

        // An existing trade already grants the Fox as its sole reward.
        $tradeid = $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Fox Trade',
            'groupid' => 0, 'centralized' => 1, 'onetime' => 1, 'timecreated' => time(),
        ]);
        $DB->insert_record('block_playerhud_trade_rewards', (object) ['tradeid' => $tradeid, 'itemid' => $covered->id, 'qty' => 1]);

        $uids = array_column(game::build_trade_suggestions($this->instanceid), 'uid');
        $this->assertNotContains('ind_' . $covered->id, $uids, 'Already-covered avatar must not be suggested individually.');
    }

    /**
     * build_trade_suggestions returns nothing without a PlayerCoin or avatars.
     */
    public function test_build_trade_suggestions_requires_prerequisites(): void {
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        // No PlayerCoin yet.
        $this->create_power_item('Fox', 'avatar_profile', '🦊');
        $this->assertSame([], game::build_trade_suggestions($this->instanceid));
    }

    /**
     * create_trade_from_suggestion persists a one-time trade with its cost and rewards.
     */
    public function test_create_trade_from_suggestion(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $coin = $this->create_power_item('PlayerCoin', 'playercoin', '🪙');
        $avatar = $this->create_power_item('Fox', 'avatar_profile', '🦊');

        $sug = [
            'name' => 'Fox Avatar', 'cost_itemid' => $coin->id, 'cost_qty' => 5,
            'rewards' => [['id' => $avatar->id, 'qty' => 1]],
        ];
        $result = game::create_trade_from_suggestion($this->instanceid, $sug);
        $tradeid = $result['tradeid'];

        $trade = $DB->get_record('block_playerhud_trades', ['id' => $tradeid], '*', MUST_EXIST);
        $this->assertEquals('Fox Avatar', $trade->name);
        $this->assertEquals(1, (int) $trade->onetime);
        $this->assertEquals(1, (int) $trade->centralized);

        $req = $DB->get_record('block_playerhud_trade_reqs', ['id' => $result['reqid']], '*', MUST_EXIST);
        $this->assertEquals($tradeid, (int) $req->tradeid);
        $this->assertEquals($coin->id, (int) $req->itemid);
        $this->assertEquals(5, (int) $req->qty);

        $this->assertCount(1, $result['rewardids']);
        $reward = $DB->get_record('block_playerhud_trade_rewards', ['id' => $result['rewardids'][0]], '*', MUST_EXIST);
        $this->assertEquals($tradeid, (int) $reward->tradeid);
        $this->assertEquals($avatar->id, (int) $reward->itemid);
    }

    /**
     * Without display fields the leaderboard skips the name and date formatting (the costly
     * part on a large course), and add_display_fields() adds them for the entries shown.
     */
    public function test_get_leaderboard_display_fields_on_demand(): void {
        global $DB;
        $this->resetAfterTest(true);

        $course = $this->getDataGenerator()->create_course();
        $instanceid = $DB->insert_record('block_instances', (object) [
            'blockname' => 'playerhud',
            'parentcontextid' => \context_course::instance($course->id)->id,
            'showinsubcontexts' => 0,
            'pagetypepattern' => 'course-view-*',
            'defaultregion' => 'side-pre',
            'defaultweight' => 0,
            'configdata' => '',
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $lastgain = time() - 3600;
        $DB->insert_record('block_playerhud_user', (object) [
            'blockinstanceid' => $instanceid, 'userid' => $student->id, 'currentxp' => 40,
            'milestones' => game::MILESTONE_RANKING,
            'ranking_visibility' => 1, 'enable_gamification' => 1, 'timecreated' => $lastgain, 'timemodified' => $lastgain,
        ]);

        $raw = game::get_leaderboard($instanceid, $student->id, false, 0, false);
        $entry = $raw['individual'][0];
        $this->assertSame(1, $entry->rank);
        $this->assertObjectNotHasProperty('fullname', $entry);
        $this->assertObjectNotHasProperty('last_score_date', $entry);

        game::add_display_fields($raw['individual']);
        $this->assertSame(fullname($student), $entry->fullname);
        $this->assertSame(userdate($lastgain, get_string('strftimedatetimeshort', 'langconfig')), $entry->last_score_date);

        $full = game::get_leaderboard($instanceid, $student->id, false);
        $this->assertSame(fullname($student), $full['individual'][0]->fullname);
    }

    /**
     * Karma values are limited to the range a player can reach, and values inside it are untouched.
     */
    public function test_clamp_karma_limits_to_the_range_a_player_can_reach(): void {
        $this->assertSame(999, game::clamp_karma(1000));
        $this->assertSame(-999, game::clamp_karma(-1000));
        $this->assertSame(999, game::clamp_karma(999));
        $this->assertSame(-999, game::clamp_karma(-999));
        $this->assertSame(0, game::clamp_karma(0));
        $this->assertSame(-42, game::clamp_karma(-42));
    }

    /**
     * A drop cannot be collected once the teacher turned Items off: hiding the tabs is not enough,
     * the collection endpoint is reachable with any drop id.
     */
    public function test_process_collection_is_refused_when_items_are_turned_off(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setup_block_instance();

        $user = $this->getDataGenerator()->create_user();
        $item = $this->create_dummy_item('Berry', 10);
        $drop = $this->create_dummy_drop($item->id, 1);
        $DB->set_field(
            'block_instances',
            'configdata',
            base64_encode(serialize((object) ['enable_items' => 0])),
            ['id' => $this->instanceid]
        );

        try {
            game::process_collection($this->instanceid, $drop->id, $user->id);
            $this->fail('Expected error_feature_disabled.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_feature_disabled', $e->errorcode);
        }
        $this->assertFalse(game::has_item($user->id, $item->id));
    }

    /**
     * peek_player() returns the record when it exists and never creates one.
     */
    public function test_peek_player_reads_without_creating(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setup_block_instance();
        $user = $this->getDataGenerator()->create_user();

        $this->assertFalse(game::peek_player($this->instanceid, $user->id));
        $this->assertFalse($DB->record_exists('block_playerhud_user', ['userid' => $user->id]));

        $created = game::get_player($this->instanceid, $user->id);
        $this->assertEquals($created->id, game::peek_player($this->instanceid, $user->id)->id);
    }

    /**
     * get_class_names() lists only the instance's own classes, raw and sorted by name.
     */
    public function test_get_class_names_scoped_raw_and_sorted(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setup_block_instance();
        $own = $this->instanceid;
        $this->setup_block_instance();
        $other = $this->instanceid;

        $class = fn(int $bid, string $name) => (int) $DB->insert_record('block_playerhud_classes', (object) [
            'blockinstanceid' => $bid, 'name' => $name, 'description' => '', 'base_hp' => 100,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $mage = $class($own, 'Mage & Co');
        $archer = $class($own, 'Archer');
        $class($other, 'Other');

        $this->assertSame([$archer => 'Archer', $mage => 'Mage & Co'], game::get_class_names($own));
    }

    /**
     * level_for_xp() uses the configured level size and count, or the defaults when unset.
     */
    public function test_level_for_xp_with_and_without_settings(): void {
        $this->assertSame([game::DEFAULT_XP_PER_LEVEL, game::DEFAULT_MAX_LEVELS], game::level_settings(new \stdClass()));
        $this->assertSame(3, game::level_for_xp(new \stdClass(), 250));

        $config = (object) ['xp_per_level' => 50, 'max_levels' => 4];
        $this->assertSame(3, game::level_for_xp($config, 100));
        $this->assertSame(4, game::level_for_xp($config, 1000));
    }

    /**
     * The trade create_trade_from_suggestion() writes and its requirement and reward rows carry
     * their creation time.
     */
    public function test_create_trade_from_suggestion_stamps_the_trade_and_its_rows(): void {
        global $DB;
        $this->resetAfterTest(true);
        $this->setup_block_instance();
        $coin = $this->create_power_item('PlayerCoin', 'playercoin', '🪙');
        $avatar = $this->create_power_item('Fox', 'avatar_profile', '🦊');
        $before = time();

        $result = game::create_trade_from_suggestion($this->instanceid, [
            'name' => 'Fox Avatar', 'cost_itemid' => $coin->id, 'cost_qty' => 5,
            'rewards' => [['id' => $avatar->id, 'qty' => 1]],
        ]);

        $rows = [
            'block_playerhud_trades' => $result['tradeid'],
            'block_playerhud_trade_reqs' => $result['reqid'],
            'block_playerhud_trade_rewards' => $result['rewardids'][0],
        ];
        foreach ($rows as $table => $id) {
            $row = $DB->get_record($table, ['id' => $id], '*', MUST_EXIST);
            $this->assertGreaterThanOrEqual($before, (int) $row->timecreated, $table);
            $this->assertEquals($row->timecreated, $row->timemodified, $table);
        }
    }
}
