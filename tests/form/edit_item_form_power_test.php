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
 * Tests for the power of an item in the item form.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\form;

use advanced_testcase;
use block_playerhud\output\manage\tab_items;

/**
 * Saving an item through the form keeps a power the form does not offer, such as the PlayerCoin.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\form\edit_item_form
 * @covers     \block_playerhud\output\manage\tab_items
 */
final class edit_item_form_power_test extends advanced_testcase {
    /** @var \stdClass Course with the block. */
    private \stdClass $course;

    /** @var int Block instance ID. */
    private int $instanceid;

    #[\Override]
    protected function setUp(): void {
        global $PAGE;

        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->course = $this->getDataGenerator()->create_course();
        $context = \context_course::instance($this->course->id);
        $this->instanceid = (int) $this->getDataGenerator()->create_block('playerhud', [
            'parentcontextid' => $context->id,
        ])->id;
        $PAGE->set_url('/blocks/playerhud/manage.php', ['id' => $this->course->id, 'instanceid' => $this->instanceid]);
        $PAGE->set_context($context);
    }

    /**
     * Creates an item with a power.
     *
     * @param string $power Value of action_type.
     * @param string $value Value of action_value.
     * @return int Item ID.
     */
    private function create_item(string $power, string $value = ''): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Coin', 'image' => '🪙', 'description' => '', 'xp' => 5,
            'enabled' => 1, 'secret' => 0, 'tradable' => 1, 'required_class_id' => '0', 'action_type' => $power,
            'action_value' => $value, 'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    /**
     * Saves the item through the items tab, as the browser sends the form.
     *
     * @param int $itemid Item ID.
     * @param string $power Power the teacher leaves selected.
     * @return void
     */
    private function save(int $itemid, string $power): void {
        $_GET['action'] = 'edit';
        $_GET['itemid'] = $itemid;
        edit_item_form::mock_submit([
            'name' => 'Golden coin', 'xp' => 7, 'enabled' => 1, 'secret' => 0, 'image' => '🪙',
            'description' => ['text' => '', 'format' => FORMAT_HTML], 'image_file' => file_get_unused_draft_itemid(),
            'action_type' => $power, 'itemid' => $itemid, 'blockinstanceid' => $this->instanceid,
        ]);
        try {
            (new tab_items($this->instanceid, (int) $this->course->id))->process();
            $this->fail('Saving redirects back to the list.');
        } catch (\moodle_exception $e) {
            $this->assertSame('redirecterrordetected', $e->errorcode);
        } finally {
            unset($_GET['action'], $_GET['itemid']);
        }
    }

    /**
     * Powers that other paths store and the form does not offer.
     *
     * @return array[]
     */
    public static function kept_power_provider(): array {
        return [
            'PlayerCoin' => ['playercoin', ''],
            'knowledge collectible' => ['knowledge_pill', ''],
            'knowledge collectible prize' => ['knowledge_book', ''],
            'power of a newer version' => ['future_power', '{"level":2}'],
        ];
    }

    /**
     * Editing the name and XP of the item keeps its power and the value stored with it, and the select shows the
     * power instead of "None".
     *
     * @dataProvider kept_power_provider
     * @param string $power Value of action_type.
     * @param string $value Value of action_value.
     */
    public function test_saving_keeps_a_power_the_form_does_not_offer(string $power, string $value): void {
        global $DB;

        $itemid = $this->create_item($power, $value);
        $form = new edit_item_form(null, ['instanceid' => $this->instanceid, 'itemid' => $itemid, 'action_type' => $power]);
        $form->set_data(['action_type' => $power]);
        $this->assertStringContainsString(
            'value="' . $power . '" selected',
            $form->render(),
            'The select shows the stored power.'
        );

        $this->save($itemid, $power);

        $item = $DB->get_record('block_playerhud_items', ['id' => $itemid]);
        $this->assertSame('Golden coin', $item->name);
        $this->assertSame($power, $item->action_type);
        $this->assertSame($value, (string) $item->action_value);
    }

    /**
     * The teacher can still take the power away on purpose.
     */
    public function test_the_teacher_can_still_remove_the_power(): void {
        global $DB;

        $itemid = $this->create_item('playercoin');
        $this->save($itemid, '');

        $this->assertSame('', $DB->get_field('block_playerhud_items', 'action_type', ['id' => $itemid]));
    }

    /**
     * The list names the power of a PlayerCoin instead of an empty badge.
     */
    public function test_the_list_names_the_power(): void {
        $this->create_item('playercoin');

        $html = (new tab_items($this->instanceid, (int) $this->course->id))->display();

        $this->assertStringContainsString(get_string('item_power_playercoin', 'block_playerhud'), $html);
    }
}
