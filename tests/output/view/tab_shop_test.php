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

namespace block_playerhud\output\view;

use advanced_testcase;

/**
 * Tests for the student shop tab (affordability, one-time completion).
 *
 * Had no test coverage of any kind before ITEM 3's type-hint sweep. Tests
 * export_for_template() directly rather than display(), for the same
 * bootstrap_renderer reason documented on the other view/ tab tests.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\output\view\tab_shop
 * @covers     \block_playerhud\trade_manager
 */
final class tab_shop_test extends advanced_testcase {
    /** @var \stdClass Shared course. */
    protected $course;

    /** @var int Block instance ID. */
    protected int $instanceid;

    /** @var \stdClass Test user. */
    protected $user;

    /**
     * Create a fresh course, block instance and user for each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        $this->course = $this->getDataGenerator()->create_course();
        $this->instanceid = $this->create_block_instance();
        $this->user = $this->getDataGenerator()->create_user();
        $this->setUser($this->user);

        global $PAGE;
        $PAGE->set_url('/blocks/playerhud/view.php', ['id' => $this->course->id]);
        $PAGE->set_context(\context_course::instance($this->course->id));
    }

    /**
     * Creates a minimal block_instances row and returns its id.
     *
     * @return int The new block instance ID.
     */
    private function create_block_instance(): int {
        global $DB;
        $coursecontext = \context_course::instance($this->course->id);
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
     * Creates an item and returns its id.
     *
     * @param string $name Item name.
     * @return int The new item ID.
     */
    private function create_item(string $name): int {
        global $DB;
        return $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid,
            'name'            => $name,
            'description'     => '',
            'xp'              => 0,
            'enabled'         => 1,
            'secret'          => 0,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Creates a centralized, available trade requiring $reqitemid x1 and rewarding
     * $rewitemid x1, and returns its id.
     *
     * @param string $name Trade name.
     * @param int $reqitemid Required item ID.
     * @param int $rewitemid Reward item ID.
     * @param bool $onetime Whether the trade can only be performed once per user.
     * @return int The new trade ID.
     */
    private function create_trade(string $name, int $reqitemid, int $rewitemid, bool $onetime = false): int {
        global $DB;
        $tradeid = $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $this->instanceid,
            'name'            => $name,
            'groupid'         => 0,
            'centralized'     => 1,
            'onetime'         => $onetime ? 1 : 0,
            'timecreated'     => time(),
        ]);
        $DB->insert_record('block_playerhud_trade_reqs', (object) [
            'tradeid' => $tradeid,
            'itemid'  => $reqitemid,
            'qty'     => 1,
        ]);
        $DB->insert_record('block_playerhud_trade_rewards', (object) [
            'tradeid' => $tradeid,
            'itemid'  => $rewitemid,
            'qty'     => 1,
        ]);
        return $tradeid;
    }

    /**
     * A player object with the fields tab_shop reads.
     *
     * @return \stdClass The player object.
     */
    private function make_player(): \stdClass {
        return (object) ['blockinstanceid' => $this->instanceid, 'userid' => $this->user->id];
    }

    /**
     * No trades at all renders the empty state instead of crashing.
     */
    public function test_export_for_template_with_no_trades(): void {
        $tab = new tab_shop(new \stdClass(), $this->make_player(), $this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->createMock(\renderer_base::class));

        $this->assertFalse($data['has_trades']);
        $this->assertSame([], $data['trades']);
    }

    /**
     * A student holding enough of the required item can afford the trade.
     */
    public function test_export_for_template_affordable_trade(): void {
        global $DB;

        $coinid = $this->create_item('Coin');
        $potionid = $this->create_item('Potion');
        $this->create_trade('Buy Potion', $coinid, $potionid);

        $DB->insert_record('block_playerhud_inventory', (object) [
            'userid' => $this->user->id, 'itemid' => $coinid, 'dropid' => 0,
            'source' => 'map', 'timecreated' => time(),
        ]);

        $tab = new tab_shop(new \stdClass(), $this->make_player(), $this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->createMock(\renderer_base::class));

        $this->assertCount(1, $data['trades']);
        $this->assertTrue($data['trades'][0]['can_afford']);
    }

    /**
     * A student with none of the required item cannot afford the trade.
     */
    public function test_export_for_template_unaffordable_trade(): void {
        $coinid = $this->create_item('Coin');
        $potionid = $this->create_item('Potion');
        $this->create_trade('Buy Potion', $coinid, $potionid);

        $tab = new tab_shop(new \stdClass(), $this->make_player(), $this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->createMock(\renderer_base::class));

        $this->assertCount(1, $data['trades']);
        $this->assertFalse($data['trades'][0]['can_afford']);
    }

    /**
     * A one-time trade the student already completed is marked as such, and its requirements no
     * longer show what the student owns (in red, the count read as missing items), in the full
     * card or in the compact grid and its popover.
     */
    public function test_export_for_template_marks_completed_onetime_trade(): void {
        global $DB;

        $coinid = $this->create_item('Coin');
        $hatid = $this->create_item('Hat');
        $tradeid = $this->create_trade('Trade Hat', $coinid, $hatid, true);

        $DB->insert_record('block_playerhud_trade_log', (object) [
            'tradeid' => $tradeid, 'userid' => $this->user->id, 'timecreated' => time(),
        ]);

        $tab = new tab_shop(new \stdClass(), $this->make_player(), $this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->createMock(\renderer_base::class));

        $this->assertCount(1, $data['trades']);
        $this->assertTrue($data['trades'][0]['is_completed']);
        $req = $data['trades'][0]['requirements'][0];
        $this->assertFalse($req['show_owned']);
        $this->assertSame('', $req['compact_qty_class']);
        $this->assertSame('', $req['popover_content']);
        $this->assertSame('1x Coin', $req['popover_label']);
    }

    /**
     * A trade still on offer keeps the owned count, coloured by whether the student can pay.
     */
    public function test_export_for_template_shows_the_owned_count_on_an_open_trade(): void {
        $coinid = $this->create_item('Coin');
        $hatid = $this->create_item('Hat');
        $this->create_trade('Trade Hat', $coinid, $hatid, true);

        $tab = new tab_shop(new \stdClass(), $this->make_player(), $this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->createMock(\renderer_base::class));

        $req = $data['trades'][0]['requirements'][0];
        $this->assertTrue($req['show_owned']);
        $this->assertSame('ph-shop-item-lack', $req['compact_qty_class']);
        $this->assertStringContainsString('text-danger', $req['popover_content']);
    }

    /**
     * Restrictions of a trade and whether a member of group A, which is in grouping A, can make it.
     *
     * @return array[]
     */
    public static function group_restriction_provider(): array {
        return [
            'open to everyone' => ['none', true],
            'own group' => ['group a', true],
            'another group' => ['group b', false],
            'own grouping' => ['grouping a', true],
            'another grouping' => ['grouping b', false],
            'group lost in a restore' => ['missing', false],
        ];
    }

    /**
     * The shop offers exactly the trades that the server accepts from this student.
     *
     * @dataProvider group_restriction_provider
     * @param string $restriction Group restriction of the trade.
     * @param bool $allowed Whether the student gets in.
     */
    public function test_shop_offers_only_trades_open_to_the_groups_of_the_student(string $restriction, bool $allowed): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $generator->enrol_user($this->user->id, $this->course->id, 'student');
        $ids = ['none' => 0, 'missing' => \block_playerhud\trade_manager::GROUP_MISSING];
        foreach (['a', 'b'] as $letter) {
            $groupid = (int) $generator->create_group(['courseid' => $this->course->id])->id;
            $groupingid = (int) $generator->create_grouping(['courseid' => $this->course->id])->id;
            $generator->create_grouping_group(['groupingid' => $groupingid, 'groupid' => $groupid]);
            $ids["group $letter"] = $groupid;
            $ids["grouping $letter"] = -$groupingid;
        }
        $generator->create_group_member(['groupid' => $ids['group a'], 'userid' => $this->user->id]);

        $wood = $this->create_item('Wood');
        $tradeid = $this->create_trade('Restricted', $wood, $this->create_item('Sword'));
        $DB->set_field('block_playerhud_trades', 'groupid', $ids[$restriction], ['id' => $tradeid]);
        \block_playerhud\local\external_items::grant($this->instanceid, $wood, (int) $this->user->id, 1, 'teacher', true);

        $tab = new tab_shop(new \stdClass(), $this->make_player(), $this->instanceid, (int) $this->course->id);
        $data = $tab->export_for_template($this->createMock(\renderer_base::class));
        $this->assertSame($allowed ? [$tradeid] : [], array_map('intval', array_column($data['trades'], 'id')));

        $accepted = true;
        try {
            \block_playerhud\trade_manager::execute_trade(
                $tradeid,
                (int) $this->user->id,
                $this->instanceid,
                (int) $this->course->id
            );
        } catch (\moodle_exception $e) {
            $accepted = false;
            // A lost group closes the trade with the same answer as any other group.
            $this->assertSame('error_trade_group', $e->errorcode);
        }
        $this->assertSame($allowed, $accepted);
    }

    /**
     * Checking the groups costs the same however many restricted trades the shop has.
     */
    public function test_group_check_does_not_query_per_trade(): void {
        global $DB;

        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $wood = $this->create_item('Wood');
        $sword = $this->create_item('Sword');
        $tab = new tab_shop(new \stdClass(), $this->make_player(), $this->instanceid, (int) $this->course->id);
        $output = $this->createMock(\renderer_base::class);

        $counts = [];
        foreach ([1, 5] as $number) {
            for ($i = 0; $i < $number; $i++) {
                $tradeid = $this->create_trade("Trade $number $i", $wood, $sword);
                $DB->set_field('block_playerhud_trades', 'groupid', $group->id, ['id' => $tradeid]);
            }
            $tab->export_for_template($output);
            $before = $DB->perf_get_reads();
            $tab->export_for_template($output);
            $counts[] = $DB->perf_get_reads() - $before;
        }

        $this->assertSame($counts[0], $counts[1]);
    }
}
