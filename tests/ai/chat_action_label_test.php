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
 * Tests for the label of the assistant's confirmation card.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\ai;

use block_playerhud\tests\external\external_base_testcase;

/**
 * The card label comes from the language strings, not from the wording the AI chose.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\ai\chat
 * @covers     \block_playerhud\ai\context_builder
 */
final class chat_action_label_test extends external_base_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->accept_ai_policy();
        set_config('apikey_groq', 'groq-key', 'block_playerhud');
    }

    /**
     * Sends one message to a chat whose AI answers with the given action.
     *
     * @param array $action Action the AI proposes.
     * @return array|null Action returned to the browser.
     */
    private function action_from_ai(array $action): ?array {
        $reply = json_encode(['reply' => 'Ok.', 'action' => $action]);
        $chat = new class ($this->instanceid, $reply) extends chat {
            /** @var string Raw reply of the fake AI. */
            private string $reply;

            /**
             * Keeps the reply the fake AI gives.
             *
             * @param int $instanceid Block instance ID.
             * @param string $reply Raw reply of the fake AI.
             */
            public function __construct(int $instanceid, string $reply) {
                parent::__construct($instanceid);
                $this->reply = $reply;
            }

            #[\Override]
            protected function call_groq_chat(string $systemprompt, array $messages, string $key): array {
                return ['success' => true, 'data' => $this->reply, 'provider' => 'Groq'];
            }
        };
        return $chat->send('system', [['role' => 'user', 'content' => 'Crie uma missão']])['action'];
    }

    /**
     * Each action type gets the label of its own language string, whatever label the AI wrote.
     *
     * The AI copied the English examples of the prompt, so a Portuguese course showed
     * "Create quest: Experimento do Carrinho de Elástico" on the card.
     */
    public function test_the_label_comes_from_the_language_strings(): void {
        $name = 'Experimento do Carrinho de Elástico';
        $quest = $this->action_from_ai([
            'type' => 'create_quest',
            'label' => 'Create quest: Wrong',
            'params' => ['name' => $name, 'type' => 1, 'target_value' => 2],
        ]);
        $this->assertSame(get_string('assistant_label_create_quest', 'block_playerhud', $name), $quest['label']);
        $this->assertSame($name, $quest['params']['name']);

        $item = $this->action_from_ai([
            'type' => 'create_item',
            'label' => 'Create item: Wrong (1 XP)',
            'params' => ['name' => 'Chave de Bronze', 'theme' => 'bronze key', 'xp' => 25],
        ]);
        $itemname = (object) ['name' => 'Chave de Bronze', 'xp' => 25];
        $this->assertSame(get_string('assistant_label_create_item', 'block_playerhud', $itemname), $item['label']);

        $chapter = $this->action_from_ai([
            'type' => 'create_chapter',
            'label' => 'Create chapter: Wrong',
            'params' => ['title' => 'A Floresta', 'theme' => 'Uma floresta antiga'],
        ]);
        $this->assertSame(get_string('assistant_label_create_chapter', 'block_playerhud', 'A Floresta'), $chapter['label']);

        $tab = $this->action_from_ai(['type' => 'open_tab', 'label' => 'Go to quests tab', 'params' => ['tab' => 'quests']]);
        $tabname = get_string('tab_quests', 'block_playerhud');
        $this->assertSame(get_string('assistant_label_open_tab', 'block_playerhud', $tabname), $tab['label']);
    }

    /**
     * Without a suggested name the label falls back on what the action will really use, as the server does.
     */
    public function test_the_label_falls_back_on_the_values_the_server_uses(): void {
        $item = $this->action_from_ai(['type' => 'create_item', 'params' => ['theme' => 'Lanterna']]);
        $expected = get_string('assistant_label_create_item', 'block_playerhud', (object) ['name' => 'Lanterna', 'xp' => 10]);
        $this->assertSame($expected, $item['label']);

        $chapter = $this->action_from_ai(['type' => 'create_chapter', 'params' => ['theme' => 'O Rio']]);
        $this->assertSame(get_string('assistant_label_create_chapter', 'block_playerhud', 'O Rio'), $chapter['label']);

        $tab = $this->action_from_ai(['type' => 'open_tab', 'params' => ['tab' => 'nowhere']]);
        $tabname = get_string('tab_items', 'block_playerhud');
        $this->assertSame(get_string('assistant_label_open_tab', 'block_playerhud', $tabname), $tab['label']);
    }

    /**
     * Markup in a suggested name is removed from the label, and an unknown action keeps its own.
     */
    public function test_markup_is_removed_and_unknown_actions_are_left_alone(): void {
        $quest = $this->action_from_ai(['type' => 'create_quest', 'params' => ['name' => '<b>Missão</b>']]);
        $this->assertSame(get_string('assistant_label_create_quest', 'block_playerhud', 'Missão'), $quest['label']);

        $unknown = $this->action_from_ai(['type' => 'delete_everything', 'label' => 'Do it']);
        $this->assertSame('Do it', $unknown['label']);
    }

    /**
     * The prompt no longer shows the AI an English label to copy.
     */
    public function test_the_prompt_examples_carry_no_label(): void {
        $prompt = (new context_builder($this->instanceid, (int) $this->course->id))->build();

        $this->assertStringNotContainsString('"label"', $prompt);
        $this->assertStringContainsString('"create_quest"', $prompt);
        $this->assertStringContainsString('"params":{"name":"<name>","theme"', $prompt);
        $this->assertStringContainsString('"params":{"title":"<title>"', $prompt);
    }
}
