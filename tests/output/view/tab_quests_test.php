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
use block_playerhud\quest;

/**
 * Tests for the student quests tab (claimable/claimed states, type labels).
 *
 * Had no test coverage of any kind before ITEM 3's type-hint sweep — view.php never
 * gets a Behat scenario for this tab.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\output\view\tab_quests
 */
final class tab_quests_test extends advanced_testcase {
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
     * Creates a TYPE_XP_TOTAL quest with a target of 0 (always completed) and returns its id.
     *
     * @param string $name Quest name.
     * @return int The new quest ID.
     */
    private function create_always_completable_quest(string $name): int {
        global $DB;
        return $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid'   => $this->instanceid,
            'name'              => $name,
            'description'       => '',
            'type'              => quest::TYPE_XP_TOTAL,
            'requirement'       => '0',
            'req_itemid'        => 0,
            'reward_xp'         => 10,
            'reward_itemid'     => 0,
            'required_class_id' => '0',
            'image_todo'        => '📋',
            'image_done'        => '🏅',
            'enabled'           => 1,
            'timecreated'       => time(),
            'timemodified'      => time(),
        ]);
    }

    /**
     * A player object with the fields tab_quests reads.
     *
     * @param int $currentxp Current XP for the player.
     * @return \stdClass The player object.
     */
    private function make_player(int $currentxp = 0): \stdClass {
        return (object) [
            'blockinstanceid' => $this->instanceid,
            'userid'          => $this->user->id,
            'currentxp'       => $currentxp,
        ];
    }

    /**
     * No quests at all renders the empty notification instead of crashing.
     */
    public function test_display_with_no_quests(): void {
        $tab = new tab_quests(new \stdClass(), $this->make_player(), $this->instanceid, $this->course->id);

        $html = $tab->display();

        $this->assertStringContainsString(get_string('quests_none', 'block_playerhud'), $html);
    }

    /**
     * A completed, unclaimed quest is listed with a claim action.
     */
    public function test_display_lists_claimable_quest(): void {
        $questid = $this->create_always_completable_quest('Reach the Summit');
        $tab = new tab_quests(new \stdClass(), $this->make_player(), $this->instanceid, $this->course->id);

        $html = $tab->display();

        $this->assertStringContainsString('Reach the Summit', $html);
        // The claim link itself, not just the quest's name, is what makes it claimable.
        $this->assertStringContainsString('action=claim_quest', $html);
        $this->assertStringContainsString('questid=' . $questid, $html);
    }

    /**
     * A quest already claimed by this user shows its claimed date instead of a claim action.
     */
    public function test_display_marks_claimed_quest(): void {
        global $DB;

        $questid = $this->create_always_completable_quest('Old Victory');
        $DB->insert_record('block_playerhud_quest_log', (object) [
            'questid'     => $questid,
            'userid'      => $this->user->id,
            'timecreated' => time(),
        ]);

        $tab = new tab_quests(new \stdClass(), $this->make_player(), $this->instanceid, $this->course->id);
        $html = $tab->display();

        $this->assertStringContainsString('Old Victory', $html);
        // Claimed: shown as completed and offering no way to claim it again.
        $this->assertStringContainsString(get_string('quest_status_completed', 'block_playerhud'), $html);
        $this->assertStringNotContainsString('action=claim_quest', $html);
    }

    /**
     * A quest whose reward item the teacher disabled is hidden from students until claimed,
     * mirroring how the shop hides trades with a disabled item; a quest already claimed stays
     * visible as history.
     */
    public function test_display_hides_unclaimed_quest_with_disabled_reward_item(): void {
        global $DB;

        $itemid = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Sleeping Gem', 'xp' => 0, 'image' => '',
            'description' => '', 'enabled' => 0, 'secret' => 0, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $hiddenid = $this->create_always_completable_quest('Gem Hunt');
        $claimedid = $this->create_always_completable_quest('Archived Treasure');
        $DB->set_field('block_playerhud_quests', 'reward_itemid', $itemid, ['id' => $hiddenid]);
        $DB->set_field('block_playerhud_quests', 'reward_itemid', $itemid, ['id' => $claimedid]);
        $DB->insert_record('block_playerhud_quest_log', (object) [
            'questid' => $claimedid, 'userid' => $this->user->id, 'timecreated' => time(),
        ]);

        $tab = new tab_quests(new \stdClass(), $this->make_player(), $this->instanceid, $this->course->id);
        $html = $tab->display();

        $this->assertStringNotContainsString('Gem Hunt', $html);
        $this->assertStringContainsString('Archived Treasure', $html);
    }

    /**
     * The plain-text description in the info button title is escaped once by the template. It used
     * to be escaped before as well, so an "&" in a description showed as "&amp;" in the tooltip.
     */
    public function test_display_escapes_the_description_tooltip_only_once(): void {
        global $DB;

        $questid = $this->create_always_completable_quest('Tooltip');
        $DB->set_field('block_playerhud_quests', 'description', '<p>Tom &amp; Jerry</p>', ['id' => $questid]);

        $tab = new tab_quests(new \stdClass(), $this->make_player(), $this->instanceid, $this->course->id);
        $html = $tab->display();

        $this->assertStringContainsString('title="Tom &amp; Jerry"', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
    }

    /**
     * Quantities of the reward item and how the card shows them.
     *
     * @return array[]
     */
    public static function reward_quantity_provider(): array {
        return [
            'one unit' => [1, '10 XP + Coin"'],
            'many units' => [50, '10 XP + Coin x50"'],
        ];
    }

    /**
     * The card tells how many units of the reward item the student gets, claimed or not.
     *
     * @dataProvider reward_quantity_provider
     * @param int $quantity Units given by the quest.
     * @param string $expected End of the title of the reward badge.
     */
    public function test_display_shows_the_quantity_of_the_reward_item(int $quantity, string $expected): void {
        global $DB;

        $itemid = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Coin', 'xp' => 0, 'image' => '',
            'description' => '', 'enabled' => 1, 'secret' => 0, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $openid = $this->create_always_completable_quest('Open');
        $claimedid = $this->create_always_completable_quest('Claimed');
        foreach ([$openid, $claimedid] as $questid) {
            $DB->update_record('block_playerhud_quests', (object) [
                'id' => $questid, 'reward_itemid' => $itemid, 'reward_itemqty' => $quantity,
            ]);
        }
        $DB->insert_record('block_playerhud_quest_log', (object) [
            'questid' => $claimedid, 'userid' => $this->user->id, 'timecreated' => time(),
        ]);

        $tab = new tab_quests(new \stdClass(), $this->make_player(), $this->instanceid, $this->course->id);

        $this->assertSame(2, substr_count($tab->display(), $expected));
    }

    /**
     * Orders of the list and the quests in each of them.
     *
     * @return array[]
     */
    public static function sort_provider(): array {
        return [
            'default' => ['', ['Água', 'Banana', 'Nível 3', 'Nível 10', 'Zebra']],
            'name, descending' => ['name_desc', ['Zebra', 'Nível 10', 'Nível 3', 'Banana', 'Água']],
            'claimed first' => ['claimed_first', ['Banana', 'Água', 'Nível 3', 'Nível 10', 'Zebra']],
            'missing first' => ['missing', ['Água', 'Nível 3', 'Nível 10', 'Zebra', 'Banana']],
            'most XP first' => ['xp_desc', ['Zebra', 'Água', 'Banana', 'Nível 3', 'Nível 10']],
            'least XP first' => ['xp_asc', ['Água', 'Banana', 'Nível 3', 'Nível 10', 'Zebra']],
        ];
    }

    /**
     * Names follow the alphabet of the language, also when they only break a tie.
     *
     * @dataProvider sort_provider
     * @param string $sort Order asked for, empty for the default one.
     * @param string[] $expected Names in the expected order.
     */
    public function test_display_sorts_accented_names_in_their_place(string $sort, array $expected): void {
        global $DB;

        $ids = [];
        foreach (['Zebra', 'Nível 10', 'Banana', 'Água', 'Nível 3'] as $name) {
            $ids[$name] = $this->create_always_completable_quest($name);
        }
        $DB->set_field('block_playerhud_quests', 'reward_xp', 90, ['id' => $ids['Zebra']]);
        $DB->insert_record('block_playerhud_quest_log', (object) [
            'questid' => $ids['Banana'], 'userid' => $this->user->id, 'timecreated' => time(),
        ]);
        if ($sort !== '') {
            $_GET['sort'] = $sort;
        }

        $tab = new tab_quests(new \stdClass(), $this->make_player(), $this->instanceid, $this->course->id);
        $html = $tab->display();
        unset($_GET['sort']);

        preg_match_all('/ph-text-truncate-2lines-inner">(' . implode('|', array_keys($ids)) . ')</', $html, $found);
        $this->assertSame($expected, $found[1]);
    }
}
