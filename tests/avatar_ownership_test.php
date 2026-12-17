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
use block_playerhud\external\use_item;
use block_playerhud\local\external_items;
use block_playerhud\output\view\header;
use block_playerhud\output\view\tab_ranking;

/**
 * An equipped avatar is shown only while the item is an avatar and the student still has it.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\game
 * @covers     \block_playerhud\local\external_items
 * @covers     \block_playerhud\output\view\header
 * @covers     \block_playerhud\output\view\tab_ranking
 * @covers     \block_playerhud
 */
final class avatar_ownership_test extends advanced_testcase {
    /** @var \stdClass Course with the block. */
    private \stdClass $course;

    /** @var int Block instance ID. */
    private int $instanceid;

    /** @var \stdClass Student with the avatar equipped. */
    private \stdClass $student;

    /** @var int Avatar item ID. */
    private int $foxid;

    #[\Override]
    protected function setUp(): void {
        global $PAGE;

        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $context = \context_course::instance($this->course->id);
        $this->instanceid = (int) $generator->create_block('playerhud', ['parentcontextid' => $context->id])->id;
        $this->foxid = $this->create_item('Fox', '🦊', 'avatar_profile');

        $PAGE->set_url('/blocks/playerhud/view.php', ['id' => $this->course->id]);
        $PAGE->set_context($context);

        $this->student = $this->create_player();
        $this->setUser($this->student);
    }

    /**
     * Creates an item of the block.
     *
     * @param string $name Item name.
     * @param string $image Emoji.
     * @param string $power Item power.
     * @return int Item ID.
     */
    private function create_item(string $name, string $image, string $power = ''): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_items', [
            'blockinstanceid' => $this->instanceid, 'name' => $name, 'image' => $image, 'enabled' => 1,
            'action_type' => $power, 'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    /**
     * Creates a student listed in the ranking.
     *
     * @return \stdClass
     */
    private function create_player(): \stdClass {
        global $DB;

        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $DB->insert_record('block_playerhud_user', [
            'blockinstanceid' => $this->instanceid, 'userid' => $student->id, 'currentxp' => 10,
            'ranking_visibility' => 1, 'enable_gamification' => 1, 'milestones' => game::MILESTONE_RANKING,
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        return $student;
    }

    /**
     * Gives the avatar to the current student, who equips it.
     *
     * @return int Ledger row of the grant.
     */
    private function grant_and_equip(): int {
        $logid = external_items::grant($this->instanceid, $this->foxid, (int) $this->student->id, 1, 'test', true);
        $this->assertTrue(use_item::execute($this->instanceid, (int) $this->course->id, $this->foxid)['equipped']);

        return $logid;
    }

    /**
     * Where the avatar of the current student is being shown.
     *
     * @return bool[] Block on the course page, header of the game area and ranking.
     */
    private function shown(): array {
        global $DB;

        $output = $this->createMock(\core_renderer::class);
        $output->method('user_picture')->willReturn('<img alt="picture">');
        $player = $DB->get_record('block_playerhud_user', ['userid' => $this->student->id], '*', MUST_EXIST);

        $header = (new header(new \stdClass(), $player, $this->student, (int) $this->course->id))->export_for_template($output);
        $ranking = (new tab_ranking(
            (object) ['enable_ranking' => 1],
            $player,
            $this->instanceid,
            (int) $this->course->id,
            false
        ))->export_for_template($output);
        $rows = array_column($ranking['individual'], 'userpicture', 'userid');

        return [
            'block'   => str_contains($this->block_html(), 'ph-avatar-emoji'),
            'header'  => str_contains($header['userpicture'], '🦊'),
            'ranking' => str_contains($rows[$this->student->id], '🦊'),
        ];
    }

    /**
     * The block as the current student sees it on the course page.
     *
     * @return string
     */
    private function block_html(): string {
        global $DB;

        $page = new \moodle_page();
        $page->set_course($this->course);
        $page->set_context(\context_course::instance($this->course->id));
        $page->set_url('/course/view.php', ['id' => $this->course->id]);
        $record = $DB->get_record('block_instances', ['id' => $this->instanceid], '*', MUST_EXIST);

        return (string) block_instance('playerhud', $record, $page)->get_content()->text;
    }

    /**
     * Ways in which an equipped avatar stops being the student's.
     *
     * @return array
     */
    public static function loss_provider(): array {
        return [
            'Spent as the price of a trade' => ['trade'],
            'Revoked by the teacher' => ['revoke'],
            'Old copy revoked by the teacher' => ['revoke_legacy'],
            'Item is no longer an avatar' => ['power'],
        ];
    }

    /**
     * The profile picture comes back everywhere once the avatar is lost.
     *
     * @dataProvider loss_provider
     * @param string $how How the avatar is lost.
     */
    public function test_lost_avatar_is_not_shown(string $how): void {
        global $DB;

        if ($how === 'revoke_legacy') {
            $copyid = (int) $DB->insert_record('block_playerhud_inventory', [
                'userid' => $this->student->id, 'itemid' => $this->foxid, 'dropid' => 0, 'source' => 'teacher',
                'timecreated' => time(),
            ]);
            use_item::execute($this->instanceid, (int) $this->course->id, $this->foxid);
        } else {
            $logid = $this->grant_and_equip();
        }
        $this->assertSame(['block' => true, 'header' => true, 'ranking' => true], $this->shown());

        switch ($how) {
            case 'trade':
                $times = ['timecreated' => time(), 'timemodified' => time()];
                $tradeid = (int) $DB->insert_record(
                    'block_playerhud_trades',
                    ['blockinstanceid' => $this->instanceid, 'name' => 'Sell the fox'] + $times
                );
                $coinid = $this->create_item('Coin', '🪙');
                $DB->insert_record(
                    'block_playerhud_trade_reqs',
                    ['tradeid' => $tradeid, 'itemid' => $this->foxid, 'qty' => 1] + $times
                );
                $DB->insert_record(
                    'block_playerhud_trade_rewards',
                    ['tradeid' => $tradeid, 'itemid' => $coinid, 'qty' => 1] + $times
                );
                trade_manager::execute_trade(
                    $tradeid,
                    (int) $this->student->id,
                    $this->instanceid,
                    (int) $this->course->id
                );
                break;
            case 'revoke':
                $this->assertTrue(items::revoke_stack_log_entry($logid, $this->instanceid));
                break;
            case 'revoke_legacy':
                $this->assertTrue(items::revoke_item($copyid, $this->instanceid));
                break;
            default:
                $DB->set_field('block_playerhud_items', 'action_type', '', ['id' => $this->foxid]);
        }

        $this->assertSame(['block' => false, 'header' => false, 'ranking' => false], $this->shown());
    }

    /**
     * A student who still has one of two copies keeps the avatar, and one earned again comes back equipped
     * and can be unequipped.
     */
    public function test_avatar_follows_the_balance(): void {
        $userid = (int) $this->student->id;
        $this->grant_and_equip();
        external_items::grant($this->instanceid, $this->foxid, $userid, 1, 'test', true);

        external_items::consume($this->instanceid, $this->foxid, $userid, 1, 'test');
        $this->assertTrue($this->shown()['header']);

        external_items::consume($this->instanceid, $this->foxid, $userid, 1, 'test');
        $this->assertFalse($this->shown()['header']);

        external_items::grant($this->instanceid, $this->foxid, $userid, 1, 'test', true);
        $this->assertSame(['block' => true, 'header' => true, 'ranking' => true], $this->shown());

        $result = use_item::execute($this->instanceid, (int) $this->course->id, $this->foxid);
        $this->assertFalse($result['equipped']);
        $this->assertSame(['block' => false, 'header' => false, 'ranking' => false], $this->shown());
    }

    /**
     * In a list, each student is checked against the item that student equipped, not against items of others.
     */
    public function test_equipped_avatars_of_several_students(): void {
        $owner = $this->create_player();
        $spender = $this->create_player();
        $plain = $this->create_player();
        $owlid = $this->create_item('Owl', '🦉', 'avatar_profile');
        $key = 'block_playerhud_avatar_' . $this->instanceid;

        external_items::grant($this->instanceid, $this->foxid, (int) $owner->id, 1, 'test', true);
        set_user_preference($key, $this->foxid, $owner);
        // Equipped the fox, lost it and has only the owl.
        external_items::grant($this->instanceid, $owlid, (int) $spender->id, 1, 'test', true);
        set_user_preference($key, $this->foxid, $spender);
        $this->grant_and_equip();

        $userids = [$owner->id, $spender->id, $plain->id, $this->student->id];
        $avatars = game::get_equipped_avatars($this->instanceid, $userids);

        $this->assertEqualsCanonicalizing([(int) $owner->id, (int) $this->student->id], array_keys($avatars));
        $this->assertEquals($this->foxid, $avatars[$owner->id]->id);
        $this->assertSame([], game::get_equipped_avatars($this->instanceid, []));
        $this->assertSame([], game::get_equipped_avatars($this->instanceid, [$plain->id]));
    }
}
