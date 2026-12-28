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
 * Tests for the collect_item web service.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\external;

use block_playerhud\tests\external\external_base_testcase;
use core_external\external_api;

/**
 * Tests for the collect_item web service.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\external\collect_item
 */
final class collect_item_test extends external_base_testcase {
    /**
     * Returns the code of a drop, as its shortcode carries it.
     *
     * @param int $dropid Drop ID.
     * @return string
     */
    private function drop_code(int $dropid): string {
        global $DB;

        return (string) $DB->get_field('block_playerhud_drops', 'code', ['id' => $dropid]);
    }

    /**
     * Insert a finite drop for an item and return its ID.
     *
     * @param int $itemid Target item ID.
     * @param int $maxusage Pickup limit (0 = infinite).
     * @return int The new drop ID.
     */
    private function create_drop(int $itemid, int $maxusage = 5): int {
        global $DB;
        return (int) $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $this->instanceid,
            'itemid'          => $itemid,
            'name'            => 'Test drop',
            'maxusage'        => $maxusage,
            'respawntime'     => 0,
            'code'            => substr(md5(uniqid('', true)), 0, 12),
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Success path: the item is granted to the user and the return structure matches the
     * declared external definition.
     */
    public function test_collect_item_success(): void {
        global $USER;

        $item   = $this->create_item($this->instanceid, 'Gem', ['xp' => 10]);
        $dropid = $this->create_drop($item->id, 5);

        $result = collect_item::execute($this->instanceid, $dropid, $this->course->id, $this->drop_code($dropid));

        $this->assertTrue($result['success']);
        $this->assertTrue(
            \block_playerhud\game::has_item((int) $USER->id, $item->id),
            'The item must be granted on a successful collection.'
        );

        // The response must validate against the declared return structure.
        $cleaned = external_api::clean_returnvalue(collect_item::execute_returns(), $result);
        $this->assertTrue($cleaned['success']);
    }

    /**
     * The response names the collected item and the units of it the user can spend now, counted by
     * the rule the trade applies (a consumed unit no longer counts), so the trade cards on the page
     * can refresh without a reload.
     */
    public function test_collect_item_response_reports_the_spendable_balance(): void {
        global $USER;

        $item   = $this->create_item($this->instanceid, 'Token', ['xp' => 0]);
        $dropid = $this->create_drop($item->id, 5);

        $result = collect_item::execute($this->instanceid, $dropid, $this->course->id, $this->drop_code($dropid));
        $cleaned = external_api::clean_returnvalue(collect_item::execute_returns(), $result);
        $this->assertSame((int) $item->id, $cleaned['item_data']['itemid']);
        $this->assertSame(1, $cleaned['item_data']['balance']);

        $this->assertTrue(
            \block_playerhud\local\external_items::consume($this->instanceid, (int) $item->id, (int) $USER->id, 1)
        );
        collect_item::execute($this->instanceid, $dropid, $this->course->id, $this->drop_code($dropid));
        $result = collect_item::execute($this->instanceid, $dropid, $this->course->id, $this->drop_code($dropid));
        $cleaned = external_api::clean_returnvalue(collect_item::execute_returns(), $result);
        $this->assertSame(2, $cleaned['item_data']['balance'], 'Three collected, one spent.');
    }

    /**
     * An item name typed as entities reaches the response as the literal, tag-like text the
     * student sees, and the response still validates: a PARAM_TEXT declaration made the web
     * service fail with "invalidresponse", so collecting such an item broke the drop.
     */
    public function test_collect_item_response_keeps_a_tag_like_item_name(): void {
        $item   = $this->create_item($this->instanceid, '&lt;b&gt;Key&lt;/b&gt;', ['xp' => 10]);
        $dropid = $this->create_drop($item->id, 5);

        $result = collect_item::execute($this->instanceid, $dropid, $this->course->id, $this->drop_code($dropid));
        $cleaned = external_api::clean_returnvalue(collect_item::execute_returns(), $result);

        $this->assertTrue($cleaned['success']);
        $this->assertSame('<b>Key</b>', $cleaned['item_data']['name']);
    }

    /**
     * A non-existent drop is caught and reported as success=false rather than
     * bubbling up an exception.
     */
    public function test_collect_item_invalid_drop_returns_failure(): void {
        $result = collect_item::execute($this->instanceid, 0, $this->course->id);

        $this->assertFalse($result['success']);
        $this->assertNotEmpty($result['message']);
    }

    /**
     * Reaching the drop limit blocks further collection (reported as failure).
     */
    public function test_collect_item_limit_reached_returns_failure(): void {
        global $DB, $USER;

        $item   = $this->create_item($this->instanceid, 'Gem', ['xp' => 10]);
        $dropid = $this->create_drop($item->id, 1);

        // Seed one prior pickup so the limit (1) is already reached.
        $this->give_item_to_user((int) $USER->id, $item->id, ['dropid' => $dropid, 'source' => 'map']);

        $result = collect_item::execute($this->instanceid, $dropid, $this->course->id, $this->drop_code($dropid));

        $this->assertFalse($result['success']);
        $this->assertSame(get_string('limitreached', 'block_playerhud'), $result['message']);
        // Collection writes to the stack and its log; the inventory only holds the seeded pickup.
        $this->assertSame(0, $DB->count_records('block_playerhud_stack', ['userid' => $USER->id]));
        $this->assertSame(0, $DB->count_records('block_playerhud_stack_log', ['userid' => $USER->id]));
        $this->assertSame(
            1,
            \block_playerhud\local\external_items::get_available_quantity($this->instanceid, (int) $item->id, (int) $USER->id)
        );
    }

    /**
     * A user without block/playerhud:interact must not be able to collect.
     */
    public function test_collect_item_requires_interact_capability(): void {
        $item   = $this->create_item($this->instanceid, 'Gem', ['xp' => 10]);
        $dropid = $this->create_drop($item->id, 5);

        // Enrolled student whose interact capability is prohibited on the block context.
        $student = $this->create_student_without_interact();
        $this->setUser($student);

        $this->expectException(\required_capability_exception::class);
        collect_item::execute($this->instanceid, $dropid, $this->course->id, $this->drop_code($dropid));
    }

    /**
     * A courseid belonging to another course is rejected before any collection is processed.
     */
    public function test_collect_item_rejects_a_mismatched_courseid(): void {
        $item        = $this->create_item($this->instanceid, 'Gem', ['xp' => 10]);
        $dropid      = $this->create_drop($item->id, 5);
        $othercourse = $this->getDataGenerator()->create_course();

        try {
            collect_item::execute($this->instanceid, $dropid, $othercourse->id);
            $this->fail('Expected an accessdenied moodle_exception.');
        } catch (\moodle_exception $e) {
            $this->assertSame('accessdenied', $e->errorcode);
        }
    }

    /**
     * Collection requests as a student may send them.
     *
     * @return array[]
     */
    public static function drop_code_provider(): array {
        return [
            'its code' => ['right', null, true],
            'its code in lower case' => ['lower', null, true],
            'no code' => ['', null, false],
            'another code' => ['ZZZZZZ', null, false],
            'its code, filter that sends codes' => ['right', \block_playerhud\utils::FILTER_SENDS_CODES, true],
            'no code, filter that sends codes' => ['', \block_playerhud\utils::FILTER_SENDS_CODES, false],
            'no code, older filter' => ['', 2026120700, true],
            'another code, older filter' => ['ZZZZZZ', 2026120700, false],
        ];
    }

    /**
     * A drop is collected only with the code of its shortcode, except while the site runs an older filter_playerhud,
     * which sends none. A code sent is always checked.
     *
     * @dataProvider drop_code_provider
     * @param string $code Code the request sends; "right" and "lower" stand for the drop's own code.
     * @param int|null $filterversion Installed filter_playerhud version, null for none.
     * @param bool $allowed Whether the item is collected.
     */
    public function test_collect_needs_the_drop_code(string $code, ?int $filterversion, bool $allowed): void {
        global $DB, $USER;

        if ($filterversion === null) {
            unset_config('version', 'filter_playerhud');
        } else {
            set_config('version', $filterversion, 'filter_playerhud');
        }
        $item = $this->create_item($this->instanceid, 'Gem', ['xp' => 10]);
        $dropid = $this->create_drop($item->id, 5);
        $DB->set_field('block_playerhud_drops', 'code', 'K7Q2ZB', ['id' => $dropid]);
        $sent = ['right' => 'K7Q2ZB', 'lower' => 'k7q2zb'][$code] ?? $code;

        $result = collect_item::execute($this->instanceid, $dropid, $this->course->id, $sent);

        $this->assertSame($allowed, $result['success'], $result['message']);
        $this->assertSame($allowed, \block_playerhud\game::has_item((int) $USER->id, (int) $item->id));
        if (!$allowed) {
            $this->assertSame(get_string('error_drop_invalid', 'block_playerhud'), $result['message']);
        }
    }

    /**
     * A drop id that does not exist gets the answer a wrong code gets, so the answers do not tell which ids exist.
     */
    public function test_collect_answers_a_missing_drop_as_a_wrong_code(): void {
        global $DB;

        unset_config('version', 'filter_playerhud');
        $item = $this->create_item($this->instanceid, 'Gem', ['xp' => 10]);
        $dropid = $this->create_drop($item->id, 5);
        $missing = (int) $DB->get_field_sql('SELECT MAX(id) FROM {block_playerhud_drops}') + 1;

        $wrong = collect_item::execute($this->instanceid, $dropid, $this->course->id, 'ZZZZZZ');
        $gone = collect_item::execute($this->instanceid, $missing, $this->course->id, 'ZZZZZZ');

        $this->assertFalse($gone['success']);
        $this->assertSame($wrong['message'], $gone['message']);
    }
}
