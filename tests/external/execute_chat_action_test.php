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
 * Tests for the execute_chat_action web service (deterministic branches).
 *
 * The action allow-list and parameter validation run before any AI call, and
 * the open_tab action never touches the network, so these branches are fully
 * deterministic.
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
 * Tests for the execute_chat_action web service.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\external\execute_chat_action
 */
final class execute_chat_action_test extends external_base_testcase {
    /**
     * The open_tab action returns a redirect URL to the requested tab without
     * calling the AI backend.
     */
    public function test_open_tab_returns_redirect_url(): void {
        $result = execute_chat_action::execute(
            $this->instanceid,
            $this->course->id,
            'open_tab',
            json_encode(['tab' => 'quests'])
        );

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('manage.php', $result['redirect_url']);
        $this->assertStringContainsString('tab=quests', $result['redirect_url']);

        $cleaned = external_api::clean_returnvalue(execute_chat_action::execute_returns(), $result);
        $this->assertTrue($cleaned['success']);
    }

    /**
     * The message names the tab the way the management screen labels it, not by its internal
     * identifier ("config" is the Settings tab, "classes" the Characters tab).
     */
    public function test_open_tab_message_uses_the_tab_label(): void {
        foreach (['config' => 'tab_config', 'classes' => 'tab_classes', 'quests' => 'tab_quests'] as $tab => $key) {
            $result = execute_chat_action::execute(
                $this->instanceid,
                $this->course->id,
                'open_tab',
                json_encode(['tab' => $tab])
            );

            $label = get_string($key, 'block_playerhud');
            $this->assertSame(get_string('assistant_action_opening_tab', 'block_playerhud', $label), $result['message']);
            $this->assertNotSame($tab, $label);
        }
    }

    /**
     * An action type outside the allow-list is rejected with success=false.
     */
    public function test_unknown_action_type_returns_failure(): void {
        $result = execute_chat_action::execute(
            $this->instanceid,
            $this->course->id,
            'delete_everything',
            json_encode([])
        );

        $this->assertFalse($result['success']);
        $this->assertSame(get_string('assistant_error_unknown_action', 'block_playerhud'), $result['message']);
        $this->assertEmpty($result['redirect_url']);
    }

    /**
     * Malformed JSON parameters are rejected with success=false.
     */
    public function test_bad_params_returns_failure(): void {
        $result = execute_chat_action::execute(
            $this->instanceid,
            $this->course->id,
            'create_item',
            'this is not json'
        );

        $this->assertFalse($result['success']);
        $this->assertSame(get_string('assistant_error_bad_params', 'block_playerhud'), $result['message']);
    }

    /**
     * Actions whose text parameter is a list or an object, as an AI answer can carry.
     *
     * @return array[] Action type and parameters.
     */
    public static function structured_params_provider(): array {
        return [
            'item theme' => ['create_item', ['theme' => ['pirates']]],
            'quest name' => ['create_quest', ['name' => ['a' => 'b'], 'type' => \block_playerhud\quest::TYPE_LEVEL]],
            'quest type' => ['create_quest', ['name' => 'Quest', 'type' => [\block_playerhud\quest::TYPE_LEVEL]]],
            'chapter theme' => ['create_chapter', ['theme' => ['pirates']]],
        ];
    }

    /**
     * A list where text was expected is a bad parameter, not a developer error shown to the teacher.
     *
     * @dataProvider structured_params_provider
     * @param string $action Action type.
     * @param array $params Action parameters.
     */
    public function test_a_parameter_that_is_not_text_returns_failure(string $action, array $params): void {
        $result = execute_chat_action::execute($this->instanceid, $this->course->id, $action, json_encode($params));

        $this->assertFalse($result['success']);
        $this->assertSame(get_string('assistant_error_bad_params', 'block_playerhud'), $result['message']);
    }

    /**
     * Optional parameters that are lists fall back to their defaults, and an unreadable tab opens the items tab.
     */
    public function test_optional_parameters_that_are_lists_use_the_defaults(): void {
        global $DB;

        $result = execute_chat_action::execute($this->instanceid, $this->course->id, 'open_tab', '{"tab":["quests"]}');
        $this->assertTrue($result['success']);
        $this->assertStringContainsString('tab=items', $result['redirect_url']);

        $result = execute_chat_action::execute($this->instanceid, $this->course->id, 'create_quest', json_encode([
            'name' => 'Quest', 'type' => \block_playerhud\quest::TYPE_XP_TOTAL,
            'description' => ['x'], 'target_value' => [50, 60], 'reward_xp' => ['a' => 1],
        ]));
        $this->assertTrue($result['success']);
        $quest = $DB->get_record('block_playerhud_quests', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $this->assertSame('', $quest->description);
        $this->assertSame(0, (int) $quest->reward_xp);
        $this->assertSame('1', $quest->requirement);
    }

    /**
     * A student without block/playerhud:manage must be rejected.
     */
    public function test_execute_chat_action_requires_manage_capability(): void {
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $this->setUser($student);

        $this->expectException(\required_capability_exception::class);
        execute_chat_action::execute(
            $this->instanceid,
            $this->course->id,
            'open_tab',
            json_encode(['tab' => 'items'])
        );
    }

    /**
     * A courseid belonging to another course is rejected before the action runs.
     */
    public function test_execute_chat_action_rejects_a_mismatched_courseid(): void {
        $othercourse = $this->getDataGenerator()->create_course();

        try {
            execute_chat_action::execute(
                $this->instanceid,
                $othercourse->id,
                'open_tab',
                json_encode(['tab' => 'quests'])
            );
            $this->fail('Expected an accessdenied moodle_exception.');
        } catch (\moodle_exception $e) {
            $this->assertSame('accessdenied', $e->errorcode);
        }
    }

    /**
     * The audit log keeps at most 255 characters of the quest name. Cutting at 255 BYTES instead
     * split a multibyte character in two, which PostgreSQL (and strict MySQL) reject as invalid
     * UTF-8 — the quest was created but the action ended in an exception.
     */
    public function test_create_quest_logs_a_long_multibyte_name_without_splitting_a_character(): void {
        global $DB;

        // 130 characters, 260 bytes: byte 255 falls in the middle of the 128th character.
        $name = str_repeat('ç', 130);

        $result = execute_chat_action::execute(
            $this->instanceid,
            $this->course->id,
            'create_quest',
            json_encode(['name' => $name, 'type' => \block_playerhud\quest::TYPE_LEVEL, 'target_value' => 2])
        );

        $this->assertTrue($result['success']);
        $logged = $DB->get_field('block_playerhud_ai_logs', 'object_name', [
            'blockinstanceid' => $this->instanceid,
            'action_type'     => 'quest',
        ], MUST_EXIST);
        $this->assertSame($name, $logged);
        $this->assertSame(1, preg_match('//u', $logged), 'The logged name must be valid UTF-8.');
    }

    /**
     * A quest name longer than its column, as an AI answer can carry, is cut instead of failing the
     * insert and leaving the teacher with an error page.
     */
    public function test_create_quest_cuts_a_name_longer_than_the_column(): void {
        global $DB;

        $result = execute_chat_action::execute(
            $this->instanceid,
            $this->course->id,
            'create_quest',
            json_encode([
                'name' => str_repeat('ç', 300), 'type' => \block_playerhud\quest::TYPE_LEVEL, 'target_value' => 2,
            ])
        );

        $this->assertTrue($result['success']);
        $stored = $DB->get_field('block_playerhud_quests', 'name', ['blockinstanceid' => $this->instanceid], MUST_EXIST);
        $this->assertSame(255, \core_text::strlen($stored));
    }

    /**
     * A level quest the assistant asks for above the block's maximum level is brought down to it,
     * because the player level stops there and a higher target could never be reached.
     */
    public function test_create_quest_caps_a_level_target_at_the_block_maximum(): void {
        global $DB;

        $DB->set_field('block_instances', 'configdata', base64_encode(serialize((object) ['max_levels' => 5])), [
            'id' => $this->instanceid,
        ]);

        $result = execute_chat_action::execute(
            $this->instanceid,
            $this->course->id,
            'create_quest',
            json_encode(['name' => 'Climb', 'type' => \block_playerhud\quest::TYPE_LEVEL, 'target_value' => 25])
        );

        $this->assertTrue($result['success']);
        $stored = $DB->get_field('block_playerhud_quests', 'requirement', ['blockinstanceid' => $this->instanceid], MUST_EXIST);
        $this->assertSame('5', $stored);
    }

    /**
     * Makes the next AI request answer with the given text, without leaving the server.
     *
     * The address is an IP so that no name has to be resolved.
     *
     * @param string $content Text the AI answers with.
     * @return void
     */
    private function answer_next_ai_request(string $content): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $this->accept_ai_policy();
        set_config('apikey_openai', 'test-key', 'block_playerhud');
        set_config('openai_baseurl', 'https://8.8.8.8/v1', 'block_playerhud');
        \curl::mock_response(json_encode([
            'choices' => [['message' => ['content' => $content], 'finish_reason' => 'stop']],
        ]));
    }

    /**
     * The item is saved with the name of the card the teacher confirmed.
     */
    public function test_create_item_saves_the_confirmed_name(): void {
        global $DB;

        $this->answer_next_ai_request('{"name":"Other","description":"d","emoji":"🔑"}');
        $result = execute_chat_action::execute(
            $this->instanceid,
            $this->course->id,
            'create_item',
            json_encode(['name' => 'Key & "Lock"', 'theme' => 'keys', 'xp' => 10])
        );

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(
            'Key & "Lock"',
            $DB->get_field('block_playerhud_items', 'name', ['blockinstanceid' => $this->instanceid], MUST_EXIST)
        );
    }

    /**
     * What the assistant proposes as payment and what the choice ends up charging.
     *
     * @return array[] Item used ('own', 'foreign' or 'none') and whether it is charged.
     */
    public static function chapter_cost_provider(): array {
        return [
            'item of the block' => ['own', true],
            'item of another block' => ['foreign', false],
            'no item' => ['none', false],
        ];
    }

    /**
     * The chapter keeps the confirmed title and charges the confirmed item, only when the block has it.
     *
     * @dataProvider chapter_cost_provider
     * @param string $which Item the action names.
     * @param bool $charged Whether the choice must cost it.
     */
    public function test_create_chapter_saves_the_confirmed_title_and_cost(string $which, bool $charged): void {
        global $DB;

        $items = [
            'own' => (int) $this->create_item($this->instanceid, 'Coin')->id,
            'foreign' => (int) $this->create_item($this->create_block_instance(), 'Foreign coin')->id,
            'none' => 0,
        ];
        $this->answer_next_ai_request('{"title":"Other","nodes":['
            . '{"index":0,"content":"Start","is_start":true,"choices":[{"text":"Pay","target_index":1,"cost_item_qty":2}]},'
            . '{"index":1,"content":"End"}]}');

        $result = execute_chat_action::execute(
            $this->instanceid,
            $this->course->id,
            'create_chapter',
            json_encode(['title' => 'The Fair', 'theme' => 'fair', 'item_id' => $items[$which], 'item_qty' => 2])
        );

        $this->assertTrue($result['success'], $result['message']);
        $chapter = $DB->get_record('block_playerhud_chapters', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $this->assertSame('The Fair', $chapter->title);
        $nodeid = $DB->get_field('block_playerhud_story_nodes', 'id', ['chapterid' => $chapter->id, 'is_start' => 1], MUST_EXIST);
        $choice = $DB->get_record('block_playerhud_choices', ['nodeid' => $nodeid], '*', MUST_EXIST);
        $this->assertSame($charged ? $items['own'] : 0, (int) $choice->cost_itemid);
        if ($charged) {
            $this->assertSame(2, (int) $choice->cost_item_qty);
        }
    }
}
