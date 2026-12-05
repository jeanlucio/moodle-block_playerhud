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

namespace block_playerhud\ai;

use advanced_testcase;

/**
 * Guards the documented promise that the plugin never adds student data to a prompt.
 *
 * The course has students with distinctive names, e-mail, username, XP and items. Every prompt the
 * plugin can build, the Game Master assistant's and each generator mode's, is captured before it would
 * leave for a provider, and none may contain anything that identifies them. If a future change feeds
 * player data into a prompt, this test fails before the documentation becomes false.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\ai\context_builder
 * @covers     \block_playerhud\ai\generator
 */
final class student_data_in_prompts_test extends advanced_testcase {
    /** @var string[] Text that identifies the students and must never reach a prompt. */
    private const MARKERS = ['Zzyzxfirst', 'Zzyzxlast', 'zzyzx.student@example.invalid', 'zzyzxuser', 'ZZ-ID-77', '987654'];

    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var int The block instance. */
    private int $instanceid;

    /**
     * Creates a course with a PlayerHUD block, an item, and two students with XP and the item.
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['fullname' => 'History course']);
        $this->instanceid = (int) $DB->insert_record('block_instances', (object) [
            'blockname' => 'playerhud',
            'parentcontextid' => \context_course::instance($this->course->id)->id,
            'showinsubcontexts' => 0,
            'pagetypepattern' => 'course-view-*',
            'defaultregion' => 'side-pre',
            'defaultweight' => 0,
            'configdata' => base64_encode(serialize(new \stdClass())),
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $itemid = (int) $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid,
            'name' => 'Sword of Trials',
            'xp' => 10,
            'enabled' => 1,
            'secret' => 0,
            'tradable' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        foreach (['', '2'] as $suffix) {
            $student = $gen->create_and_enrol($this->course, 'student', [
                'firstname' => 'Zzyzxfirst' . $suffix,
                'lastname' => 'Zzyzxlast',
                'email' => 'zzyzx.student' . $suffix . '@example.invalid',
                'username' => 'zzyzxuser' . $suffix,
                'idnumber' => 'ZZ-ID-77' . $suffix,
            ]);
            $DB->insert_record('block_playerhud_user', (object) [
                'blockinstanceid' => $this->instanceid,
                'userid' => $student->id,
                'currentxp' => 987654,
                'enable_gamification' => 1,
                'ranking_visibility' => 1,
                'timecreated' => time(),
                'timemodified' => time(),
            ]);
            $DB->insert_record('block_playerhud_inventory', (object) [
                'userid' => $student->id,
                'itemid' => $itemid,
                'dropid' => 0,
                'source' => 'map',
                'timecreated' => time(),
            ]);
        }
    }

    /**
     * Fails when a prompt contains anything that identifies a student.
     *
     * @param string $prompt The prompt.
     * @param string $where Which prompt, for the failure message.
     */
    private function assert_no_student_data(string $prompt, string $where): void {
        $this->assertNotSame('', trim($prompt), "$where: no prompt was captured");
        foreach (self::MARKERS as $marker) {
            $this->assertStringNotContainsString($marker, $prompt, "$where carries student data ($marker)");
        }
    }

    /**
     * The Game Master assistant's system prompt holds the game, not the players.
     */
    public function test_assistant_prompt_has_no_student_data(): void {
        $prompt = (new context_builder($this->instanceid, (int) $this->course->id))->build();

        // The snapshot is really there: the course and its item are described.
        $this->assertStringContainsString('History course', $prompt);
        $this->assertStringContainsString('Sword of Trials', $prompt);
        $this->assert_no_student_data($prompt, 'assistant');
    }

    /**
     * The assistant's role text names the plugin and its ecosystem but no person: the author's name
     * and profile URL went to the AI provider with every chat message, with no use for the request.
     */
    public function test_assistant_prompt_names_no_person(): void {
        $prompt = (new context_builder($this->instanceid, (int) $this->course->id))->build();

        $this->assertStringContainsString('PlayerGames ecosystem', $prompt);
        $this->assertStringNotContainsString('github.com', $prompt);
        $this->assertStringNotContainsString('created by', $prompt);
    }

    /**
     * Every generator mode builds its prompt without student data.
     */
    public function test_generator_prompts_have_no_student_data(): void {
        $generator = new class ($this->instanceid) extends generator {
            /** @var array[] Prompt parts of every call, in order. */
            public array $prompts = [];

            #[\Override]
            protected function call_with_fallback(array $parts, string $description = ''): array {
                $this->prompts[] = $parts;
                // An answer with nothing usable: the generation stops at parsing, after the prompt was built.
                return ['success' => true, 'data' => '{}', 'provider' => 'Test'];
            }
        };

        $calls = [
            'items' => fn() => $generator->generate('item', 'history', 10, true, [], 2),
            'class' => fn() => $generator->generate_class('history'),
            'story outline' => fn() => $generator->generate_story_outline('history', 2),
            'story' => fn() => $generator->generate_story('history'),
        ];
        foreach ($calls as $mode => $call) {
            $before = count($generator->prompts);
            try {
                $call();
            } catch (\Throwable $e) {
                // The empty answer ends the generation; only the prompt matters here.
                unset($e);
            }
            $this->assertGreaterThan($before, count($generator->prompts), "$mode: no prompt was built");
            $parts = end($generator->prompts);
            $this->assert_no_student_data($parts['system'] . "\n" . $parts['user'], $mode);
        }
    }
}
