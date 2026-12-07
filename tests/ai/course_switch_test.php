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
 * Tests for the course's "Enable AI tools" switch in the AI generator and chat.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\ai;

use block_playerhud\tests\ai\hub_reporting_double;
use block_playerhud\tests\external\external_base_testcase;

/**
 * The switch holds for every rung of the ladder: the block's keys, the AI Hub's and core_ai.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\ai\generator
 * @covers     \block_playerhud\ai\chat
 */
final class course_switch_test extends external_base_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        if (!method_exists(\core_ai\manager::class, 'is_action_enabled_in_context')) {
            $this->markTestSkipped('This Moodle version has no course switch for the AI tools.');
        }
        $this->accept_ai_policy();
    }

    /**
     * The block's own keys are not used in a course with the AI tools turned off, and the switch of
     * one course does not reach another.
     *
     * Regression test: the switch was only checked on the core_ai rung, after every key.
     */
    public function test_generator_sends_nothing_where_the_course_turned_ai_off(): void {
        global $DB;
        $answer = ['success' => true, 'data' => '{}', 'provider' => 'Groq'];
        $generator = new hub_reporting_double($this->instanceid, ['', 'groq-key', '', '', '', 'own_site'], [$answer]);
        $this->assertTrue($generator->has_ai_source());

        $DB->set_field('course', 'enableaitools', 0, ['id' => $this->course->id]);
        $this->assertFalse($generator->has_ai_source());
        try {
            $generator->call_with_fallback_public(['system' => 's', 'user' => 'u'], 'test');
            $this->fail('A request was sent from a course with the AI tools turned off.');
        } catch (\moodle_exception $e) {
            $this->assertSame('ai_error_disabledincourse', $e->errorcode);
        }
        // The canned answer is still waiting once the switch is back on: no provider was asked.
        $DB->set_field('course', 'enableaitools', 1, ['id' => $this->course->id]);
        $this->assertSame($answer, $generator->call_with_fallback_public(['system' => 's', 'user' => 'u'], 'test'));

        $DB->set_field('course', 'enableaitools', 0, ['id' => $this->course->id]);
        $switchedoff = $this->course;
        $this->course = $this->getDataGenerator()->create_course();
        $otherblock = $this->create_block_instance();
        $this->course = $switchedoff;
        $this->assertTrue((new generator($otherblock))->enabled_in_context());
    }

    /**
     * The chat asks no provider in a course with the AI tools turned off.
     */
    public function test_chat_sends_nothing_where_the_course_turned_ai_off(): void {
        global $DB;
        set_config('apikey_groq', 'groq-key', 'block_playerhud');
        $chat = new class ($this->instanceid) extends chat {
            /** @var int Requests sent. */
            public int $requests = 0;

            #[\Override]
            protected function call_groq_chat(string $systemprompt, array $messages, string $key): array {
                $this->requests++;
                return ['success' => true, 'data' => '{"reply":"ok"}', 'provider' => 'Groq'];
            }
        };
        $DB->set_field('course', 'enableaitools', 0, ['id' => $this->course->id]);

        try {
            $chat->send('system', [['role' => 'user', 'content' => 'hi']]);
            $this->fail('A request was sent from a course with the AI tools turned off.');
        } catch (\moodle_exception $e) {
            $this->assertSame('ai_error_disabledincourse', $e->errorcode);
        }
        $this->assertSame(0, $chat->requests);
    }
}
