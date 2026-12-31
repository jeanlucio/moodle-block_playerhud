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
 * Tests for the generate_ai_content web service (validation and error paths).
 *
 * These tests never hit the network: with no API key configured the generator
 * fails fast and the web service reports success=false.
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
 * Tests for the generate_ai_content web service.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\external\generate_ai_content
 */
final class generate_ai_content_test extends external_base_testcase {
    /**
     * With no API key the call returns success=false instead of throwing, and
     * the failure response still validates against the return structure.
     */
    public function test_generate_ai_content_without_key_returns_failure(): void {
        set_config('apikey_gemini', '', 'block_playerhud');
        set_config('apikey_groq', '', 'block_playerhud');
        set_config('apikey_openai', '', 'block_playerhud');

        $result = generate_ai_content::execute($this->instanceid, $this->course->id, 'A magic sword');

        $this->assertFalse($result['success']);
        $cleaned = external_api::clean_returnvalue(generate_ai_content::execute_returns(), $result);
        $this->assertFalse($cleaned['success']);
    }

    /**
     * The 'message' field is declared PARAM_TEXT, so a value still carrying markup fails the
     * response validation instead of ever reaching the client — the defense-in-depth layer for
     * a compromised or malicious AI provider echoing HTML in its own error response, which
     * would otherwise land in the teacher's Notification.alert() modal (rendered via .html()).
     */
    public function test_generate_ai_content_message_field_rejects_unclean_html(): void {
        $malicious = ['success' => false, 'message' => '<img src=x onerror=alert(1)>'];

        $this->expectException(\core\exception\invalid_response_exception::class);
        external_api::clean_returnvalue(generate_ai_content::execute_returns(), $malicious);
    }

    /**
     * A student without block/playerhud:manage must be rejected.
     */
    public function test_generate_ai_content_requires_manage_capability(): void {
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $this->setUser($student);

        $this->expectException(\required_capability_exception::class);
        generate_ai_content::execute($this->instanceid, $this->course->id, 'A magic sword');
    }

    /**
     * A courseid belonging to another course is rejected before any AI call is attempted.
     */
    public function test_generate_ai_content_rejects_a_mismatched_courseid(): void {
        $othercourse = $this->getDataGenerator()->create_course();

        try {
            generate_ai_content::execute($this->instanceid, $othercourse->id, 'A magic sword');
            $this->fail('Expected an accessdenied moodle_exception.');
        } catch (\moodle_exception $e) {
            $this->assertSame('accessdenied', $e->errorcode);
        }
    }

    /**
     * A theme and a place typed with "<3" are not refused, and the stored place has no markup.
     */
    public function test_text_that_looks_like_markup_is_not_refused(): void {
        global $DB;

        $this->answer_next_ai_request('{"name":"Heart","description":"d","location_name":"Other"}');
        $result = generate_ai_content::execute(
            $this->instanceid,
            $this->course->id,
            'I <3 history',
            '',
            10,
            1,
            true,
            '<b>Library</b>'
        );

        $this->assertTrue($result['success'], $result['message'] ?? '');
        external_api::clean_returnvalue(generate_ai_content::execute_returns(), $result);
        $this->assertSame(
            'Library',
            $DB->get_field('block_playerhud_drops', 'name', ['blockinstanceid' => $this->instanceid], MUST_EXIST)
        );
    }

    /**
     * A quantity outside the limits of the field is brought back to them, instead of spending an AI call to create
     * nothing or creating everything the AI answers.
     *
     * @dataProvider amount_provider
     * @param int $amount Quantity sent.
     * @param int $expected Items created.
     */
    public function test_amount_is_kept_within_the_limits_of_the_field(int $amount, int $expected): void {
        global $DB;

        $items = array_map(static fn(int $n): array => ['name' => 'Item ' . $n, 'description' => 'd'], range(1, 15));
        $this->answer_next_ai_request(json_encode(['items' => $items]));

        $result = generate_ai_content::execute($this->instanceid, $this->course->id, 'Forest', '', 10, $amount);

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertCount($expected, $result['created_items']);
        $this->assertSame('Item 1', $result['item_name']);
        $this->assertSame($expected, $DB->count_records('block_playerhud_items', ['blockinstanceid' => $this->instanceid]));
    }

    /**
     * Quantities and how many items each one creates.
     *
     * @return array
     */
    public static function amount_provider(): array {
        return [
            'negative' => [-3, 1],
            'zero' => [0, 1],
            'within the limits' => [4, 4],
            'the limit' => [10, 10],
            'above the limit' => [200, 10],
        ];
    }

    /**
     * An AI error that carries an HTML page reaches the teacher as text, instead of being refused by the return.
     */
    public function test_an_html_page_in_the_ai_error_is_shown_as_text(): void {
        $this->fail_core_ai_with_an_html_page();

        $result = generate_ai_content::execute($this->instanceid, $this->course->id, 'History');
        $result = external_api::clean_returnvalue(generate_ai_content::execute_returns(), $result);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('502 Bad Gateway', $result['message']);
        $this->assertStringNotContainsString('<', $result['message']);
    }
}
