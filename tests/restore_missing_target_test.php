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
use block_playerhud\external\use_item;
use block_playerhud\form\edit_item_form;
use block_playerhud\form\edit_trade_form;
use block_playerhud\output\manage\tab_items;
use block_playerhud\output\manage\tab_trades;
use block_playerhud\output\view\tab_collection;
use block_playerhud\output\view\tab_shop;

/**
 * What a restore does with a date and with a reference to something that did not come in it.
 *
 * A chapter's unlock date moves with the course start date. A deadline item pinned to an activity and a
 * trade restricted to a group stay closed, never open to any activity or to everyone, when that activity
 * or group was left out; and the screens say so and do not open them by accident.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \restore_playerhud_block_structure_step
 * @covers     \block_playerhud\trade_manager
 * @covers     \block_playerhud\game
 * @covers     \block_playerhud\external\use_item
 * @covers     \block_playerhud\form\edit_item_form
 * @covers     \block_playerhud\form\edit_trade_form
 * @covers     \block_playerhud\output\manage\tab_items
 * @covers     \block_playerhud\output\manage\tab_trades
 * @covers     \block_playerhud\output\view\tab_collection
 * @covers     \block_playerhud\output\view\tab_shop
 */
final class restore_missing_target_test extends advanced_testcase {
    /** @var \stdClass Source course. */
    private \stdClass $course;

    /** @var int Source block instance. */
    private int $instanceid;

    /** @var int Course module the deadline item is pinned to. */
    private int $cmid;

    /** @var int Group the first trade is restricted to. */
    private int $groupid;

    /** @var int Grouping the second trade is restricted to. */
    private int $groupingid;

    /** @var int Item that is both the price and the reward of the trades. */
    private int $coinid;

    #[\Override]
    protected function setUp(): void {
        global $CFG, $DB, $PAGE;

        parent::setUp();
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $this->resetAfterTest();
        $this->setAdminUser();

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['startdate' => strtotime('2026-02-01')]);
        $context = \context_course::instance($this->course->id);
        $PAGE->set_url('/blocks/playerhud/manage.php');
        $PAGE->set_context($context);

        $this->cmid = (int) $generator->create_module('page', ['course' => $this->course->id, 'name' => 'Essay'])->cmid;
        $this->groupid = (int) $generator->create_group(['courseid' => $this->course->id])->id;
        $this->groupingid = (int) $generator->create_grouping(['courseid' => $this->course->id])->id;
        $this->instanceid = (int) $generator->create_block('playerhud', ['parentcontextid' => $context->id])->id;

        $times = ['timecreated' => time(), 'timemodified' => time()];
        $common = ['blockinstanceid' => $this->instanceid] + $times;
        $DB->insert_record('block_playerhud_chapters', $common + [
            'title' => 'Week six', 'unlock_date' => strtotime('2026-03-15'),
        ]);
        $DB->insert_record('block_playerhud_chapters', $common + ['title' => 'Undated', 'unlock_date' => 0]);
        $DB->insert_record('block_playerhud_items', $common + [
            'name' => 'Extra time', 'enabled' => 1, 'action_type' => 'deadline_extension',
            'action_value' => json_encode(['days' => 2, 'cmid' => $this->cmid]),
        ]);
        $DB->insert_record('block_playerhud_quests', $common + [
            'name' => 'Read it', 'enabled' => 1, 'type' => quest::TYPE_ACTIVITY, 'requirement' => (string) $this->cmid,
        ]);
        $this->coinid = (int) $DB->insert_record('block_playerhud_items', $common + ['name' => 'Coin', 'enabled' => 1]);
        foreach (['For a group' => $this->groupid, 'For a grouping' => -$this->groupingid] as $name => $groupid) {
            $tradeid = $DB->insert_record('block_playerhud_trades', $common + ['name' => $name, 'groupid' => $groupid]);
            foreach (['block_playerhud_trade_reqs', 'block_playerhud_trade_rewards'] as $table) {
                $DB->insert_record($table, ['tradeid' => $tradeid, 'itemid' => $this->coinid, 'qty' => 1] + $times);
            }
        }
    }

    /**
     * Backs the source course up and restores it.
     *
     * @param int $targetid Course to restore into, 0 for a new one.
     * @param bool $complete False leaves the pinned activity and every group out.
     * @param int $startdate Start date given to the restored course, 0 to keep the original one.
     * @return array Target course id and the restored block instance id.
     */
    private function restore(int $targetid, bool $complete, int $startdate = 0): array {
        global $CFG, $DB;

        $adminid = (int) get_admin()->id;
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $this->course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $adminid
        );
        if (!$complete) {
            $bc->get_plan()->get_setting('groups')->set_value(false);
            $bc->get_plan()->get_setting('page_' . $this->cmid . '_included')->set_value(false);
        }
        $bc->execute_plan();
        $backupid = 'playerhudtarget';
        $bc->get_results()['backup_destination']->extract_to_pathname(
            get_file_packer('application/vnd.moodle.backup'),
            $CFG->tempdir . '/backup/' . $backupid
        );
        $bc->destroy();

        if ($targetid) {
            // The core adds no second block where one is already shown.
            blocks_delete_instance($DB->get_record('block_instances', ['id' => $this->instanceid], '*', MUST_EXIST));
        }
        $target = $targetid ? \backup::TARGET_EXISTING_ADDING : \backup::TARGET_NEW_COURSE;
        $targetid = $targetid ?: \restore_dbops::create_new_course('Restored', 'RESTORED', 1);
        $rc = new \restore_controller(
            $backupid,
            $targetid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $adminid,
            $target
        );
        if ($startdate) {
            $rc->get_plan()->get_setting('course_startdate')->set_value($startdate);
        }
        $rc->execute_precheck();
        $rc->execute_plan();
        $rc->destroy();

        $instanceid = (int) $DB->get_field_select(
            'block_instances',
            'MAX(id)',
            "blockname = 'playerhud' AND parentcontextid = ?",
            [\context_course::instance($targetid)->id]
        );
        $this->assertNotEquals($this->instanceid, $instanceid);

        return [$targetid, $instanceid];
    }

    /**
     * The activity the restored deadline item is pinned to.
     *
     * @param int $instanceid Block instance.
     * @return int
     */
    private function pinned_cmid(int $instanceid): int {
        global $DB;

        $value = $DB->get_field(
            'block_playerhud_items',
            'action_value',
            ['blockinstanceid' => $instanceid, 'name' => 'Extra time'],
            MUST_EXIST
        );
        $this->assertSame(2, json_decode($value, true)['days']);

        return json_decode($value, true)['cmid'];
    }

    /**
     * The activity the restored quest asks for.
     *
     * @param int $instanceid Block instance.
     * @return int
     */
    private function quest_cmid(int $instanceid): int {
        global $DB;

        return (int) $DB->get_field('block_playerhud_quests', 'requirement', ['blockinstanceid' => $instanceid], MUST_EXIST);
    }

    /**
     * The group restriction of each restored trade.
     *
     * @param int $instanceid Block instance.
     * @return array Trade name => groupid as int.
     */
    private function trade_groups(int $instanceid): array {
        global $DB;

        return array_map('intval', $DB->get_records_menu(
            'block_playerhud_trades',
            ['blockinstanceid' => $instanceid],
            'name',
            'name, groupid'
        ));
    }

    /**
     * Closes the item and the trades of the source instance, as a restore without their targets does.
     */
    private function close_targets(): void {
        global $DB;

        $DB->set_field(
            'block_playerhud_items',
            'action_value',
            json_encode(['days' => 2, 'cmid' => utils::ACTIVITY_MISSING]),
            ['blockinstanceid' => $this->instanceid, 'name' => 'Extra time']
        );
        $DB->set_field(
            'block_playerhud_trades',
            'groupid',
            trade_manager::GROUP_MISSING,
            ['blockinstanceid' => $this->instanceid]
        );
    }

    /**
     * Skips the test when the plugin the deadline item acts on is not installed.
     */
    private function require_late_penalty(): void {
        if (!class_exists('\local_latepenalty\recalculator')) {
            $this->markTestSkipped('Requires local_latepenalty.');
        }
    }

    /**
     * The unlock date moves with the course start date; a chapter without one stays without one.
     */
    public function test_chapter_unlock_date_moves_with_the_course_start_date(): void {
        global $DB;

        [, $instanceid] = $this->restore(0, true, strtotime('2027-02-01'));

        $dates = $DB->get_records_menu('block_playerhud_chapters', ['blockinstanceid' => $instanceid], '', 'title, unlock_date');
        $this->assertEquals(strtotime('2027-03-15'), $dates['Week six']);
        $this->assertEquals(0, $dates['Undated']);
    }

    /**
     * With the activity and the groups in the backup, the references follow the restored ones.
     */
    public function test_references_follow_what_was_restored(): void {
        global $DB;

        [$courseid, $instanceid] = $this->restore(0, true);

        $cm = $DB->get_record('course_modules', ['id' => $this->pinned_cmid($instanceid)], '*', MUST_EXIST);
        $this->assertEquals($courseid, $cm->course);
        $this->assertEquals($cm->id, $this->quest_cmid($instanceid));
        $this->assertSame([
            'For a group' => (int) $DB->get_field('groups', 'id', ['courseid' => $courseid], MUST_EXIST),
            'For a grouping' => -(int) $DB->get_field('groupings', 'id', ['courseid' => $courseid], MUST_EXIST),
        ], $this->trade_groups($instanceid));
    }

    /**
     * Without them, the item, the quest and the trades are closed instead of open to any activity and to
     * everyone, and the log of the restore names each one.
     */
    public function test_references_to_what_was_left_out_are_closed(): void {
        global $DB;

        [, $instanceid] = $this->restore(0, false);

        $this->assertSame(utils::ACTIVITY_MISSING, $this->pinned_cmid($instanceid));
        $this->assertSame(0, $this->quest_cmid($instanceid));
        $log = implode("\n", $DB->get_fieldset_select('backup_logs', 'message', 'loglevel = ?', [\backup::LOG_WARNING]));
        $this->assertStringContainsString("'Extra time' extends an activity that was not restored", $log);
        $this->assertStringContainsString("'Read it' asks for an activity that was not restored", $log);
        $this->assertSame([
            'For a group' => trade_manager::GROUP_MISSING,
            'For a grouping' => trade_manager::GROUP_MISSING,
        ], $this->trade_groups($instanceid));
    }

    /**
     * Restored into the course the backup came from, to bring back a block that was deleted, they keep
     * pointing at the activity and the groups that are still there.
     */
    public function test_restore_into_the_same_course_keeps_the_originals(): void {
        [, $instanceid] = $this->restore((int) $this->course->id, false);

        $this->assertSame($this->cmid, $this->pinned_cmid($instanceid));
        $this->assertSame($this->cmid, $this->quest_cmid($instanceid));
        $this->assertSame([
            'For a group' => $this->groupid,
            'For a grouping' => -$this->groupingid,
        ], $this->trade_groups($instanceid));
    }

    /**
     * A trade whose group is missing is refused, leaves the shop and is explained to the teacher.
     */
    public function test_trade_with_a_missing_group_is_closed(): void {
        global $DB, $PAGE;

        $this->close_targets();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $output = $PAGE->get_renderer('core');

        $trades = (new tab_trades($this->instanceid, (int) $this->course->id))->export_for_template($output)['trades'];
        $this->assertCount(2, $trades);
        foreach ($trades as $trade) {
            $this->assertTrue($trade['is_unavailable']);
            $this->assertSame(
                get_string('trade_group_missing_warning', 'block_playerhud'),
                $trade['unavailable_warning']
            );
        }

        $shop = new tab_shop(new \stdClass(), (object) ['userid' => $student->id], $this->instanceid, (int) $this->course->id);
        $this->assertEmpty($shop->export_for_template($output)['trades'] ?? []);

        $tradeid = (int) $DB->get_field('block_playerhud_trades', 'MIN(id)', ['blockinstanceid' => $this->instanceid]);
        $this->expectExceptionMessage(get_string('error_trade_group', 'block_playerhud'));
        trade_manager::execute_trade($tradeid, (int) $student->id, $this->instanceid, (int) $this->course->id);
    }

    /**
     * Saving the trade form for another reason keeps the trade closed: the missing group is an option of its
     * own, so the select does not fall back to "all participants". A deleted group is the same case.
     *
     * @dataProvider missing_group_provider
     * @param int $groupid Stored groupid with no group in the course.
     */
    public function test_trade_form_keeps_a_missing_group(int $groupid): void {
        $submitted = [
            'name' => 'Renamed', 'tradeid' => 0, 'courseid' => $this->course->id, 'instanceid' => $this->instanceid,
            'repeats_req' => 1, 'repeats_give' => 1, 'groupid' => $groupid,
            'req_itemid_0' => $this->coinid, 'req_qty_0' => 1, 'give_itemid_0' => $this->coinid, 'give_qty_0' => 1,
        ];
        $customdata = ['instanceid' => $this->instanceid, 'courseid' => $this->course->id];

        edit_trade_form::mock_submit($submitted);
        $form = new edit_trade_form(null, $customdata + ['groupid' => $groupid]);

        $this->assertSame($groupid, (int) $form->get_data()->groupid);
        $this->assertStringContainsString(get_string('trade_group_missing', 'block_playerhud'), $form->render());

        $form = new edit_trade_form(null, $customdata);
        $this->assertStringNotContainsString(get_string('trade_group_missing', 'block_playerhud'), $form->render());
    }

    /**
     * Stored values that match no group of the course.
     *
     * @return array
     */
    public static function missing_group_provider(): array {
        return [
            'left out of a restore' => [trade_manager::GROUP_MISSING],
            'deleted group' => [987654321],
            'deleted grouping' => [-987654321],
        ];
    }

    /**
     * The items tab names the missing activity instead of saying "any activity".
     */
    public function test_items_tab_names_the_missing_activity(): void {
        $this->close_targets();

        $html = (new tab_items($this->instanceid, (int) $this->course->id))->display();

        $this->assertStringContainsString(get_string('item_lp_missing_option', 'block_playerhud'), $html);
        $this->assertStringNotContainsString(get_string('item_lp_any_activity', 'block_playerhud'), $html);
    }

    /**
     * Using the item is refused even when the student names an activity, and no unit is spent.
     */
    public function test_item_with_a_missing_activity_cannot_be_used(): void {
        global $DB, $PAGE;

        $this->require_late_penalty();
        $this->close_targets();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $itemid = (int) $DB->get_field(
            'block_playerhud_items',
            'id',
            ['blockinstanceid' => $this->instanceid, 'name' => 'Extra time']
        );
        local\external_items::grant($this->instanceid, $itemid, (int) $student->id, 1, 'teacher', true);
        $this->setUser($student);

        $message = get_string('item_lp_activity_missing', 'block_playerhud');
        $player = (object) ['userid' => $student->id, 'currentxp' => 0];
        $output = $PAGE->get_renderer('core');
        $tab = new tab_collection(new \stdClass(), $player, $this->instanceid);
        $html = $output->render_from_template('block_playerhud/view_collection', $tab->export_for_template($output));
        $this->assertStringContainsString($message, $html);
        $this->assertStringNotContainsString('ph-item-use-btn', $html);

        $result = use_item::execute($this->instanceid, (int) $this->course->id, $itemid, $this->cmid);
        $this->assertFalse($result['success']);
        $this->assertSame($message, $result['message']);
        $this->assertSame(
            1,
            local\external_items::get_available_quantity($this->instanceid, $itemid, (int) $student->id)
        );
    }

    /**
     * Saving the item form for another reason keeps the pinned activity when it is not among the eligible
     * ones: missing after a restore, or in the course with its late penalty turned off.
     */
    public function test_item_form_keeps_an_activity_it_cannot_offer(): void {
        global $DB;

        $this->require_late_penalty();
        $DB->set_field('local_latepenalty_rules', 'enabled', 0, ['cmid' => $this->cmid]);
        $item = ['blockinstanceid' => $this->instanceid, 'name' => 'Extra time'];
        $itemid = (int) $DB->get_field('block_playerhud_items', 'id', $item);
        $_GET['action'] = 'edit';
        $_GET['itemid'] = $itemid;

        foreach ([utils::ACTIVITY_MISSING, $this->cmid] as $cmid) {
            $DB->set_field('block_playerhud_items', 'action_value', json_encode(['days' => 2, 'cmid' => $cmid]), $item);
            edit_item_form::mock_submit([
                'name' => 'Extra time', 'image' => '⏳', 'xp' => 0, 'enabled' => 1, 'secret' => 0,
                'description' => ['text' => '', 'format' => FORMAT_HTML], 'image_file' => 0,
                'action_type' => 'deadline_extension', 'extension_days' => 3, 'extension_cmid' => $cmid,
                'itemid' => $itemid,
            ]);
            try {
                (new tab_items($this->instanceid, (int) $this->course->id))->process();
                $this->fail('The form was not saved.');
            } catch (\moodle_exception $e) {
                $this->assertSame('redirecterrordetected', $e->errorcode);
            }

            $this->assertSame(
                ['days' => 3, 'cmid' => $cmid],
                json_decode($DB->get_field('block_playerhud_items', 'action_value', $item), true)
            );
        }
    }
}
