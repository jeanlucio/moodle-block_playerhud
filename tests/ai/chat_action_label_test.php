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

    /**
     * The card says what the choices of the chapter will cost, by the name the item really has.
     */
    public function test_the_chapter_card_shows_what_the_choices_cost(): void {
        $item = $this->create_item($this->instanceid, 'Ouro & "Prata"');

        $chapter = $this->action_from_ai([
            'type' => 'create_chapter',
            'params' => ['title' => 'Capítulo 2: A Feira', 'theme' => 'feira', 'item_id' => $item->id, 'item_qty' => 4],
        ]);

        $expected = (object) ['title' => 'A Feira', 'qty' => 4, 'item' => 'Ouro & "Prata"'];
        $this->assertSame(
            get_string('assistant_label_create_chapter_cost', 'block_playerhud', $expected),
            $chapter['label']
        );
    }

    /**
     * A cost the block cannot charge is not announced, and the action reads the same free chapter.
     */
    public function test_a_cost_that_cannot_be_charged_is_not_shown(): void {
        $own = $this->create_item($this->instanceid, 'Moeda');
        $disabled = $this->create_item($this->instanceid, 'Moeda velha', ['enabled' => 0]);
        $foreign = $this->create_item($this->create_block_instance(), 'Moeda alheia');
        $cases = [
            'no item' => ['item_qty' => 3],
            'unknown item' => ['item_id' => $foreign->id + 1000, 'item_qty' => 3],
            'item of another block' => ['item_id' => $foreign->id, 'item_qty' => 3],
            'disabled item' => ['item_id' => $disabled->id, 'item_qty' => 3],
            'list as item' => ['item_id' => [$own->id], 'item_qty' => 3],
            'no quantity' => ['item_id' => $own->id],
            'negative quantity' => ['item_id' => $own->id, 'item_qty' => -3],
        ];

        foreach ($cases as $case => $params) {
            $this->assertNull(chat::chapter_cost($this->instanceid, $params), $case);
            $chapter = $this->action_from_ai([
                'type' => 'create_chapter',
                'params' => ['title' => 'A Feira', 'theme' => 'feira'] + $params,
            ]);
            $free = get_string('assistant_label_create_chapter', 'block_playerhud', 'A Feira');
            $this->assertSame($free, $chapter['label'], $case);
        }
    }

    /**
     * The AI reads stored names as the teacher wrote them, with the id it needs to charge an item.
     */
    public function test_the_prompt_lists_plain_names_and_item_ids(): void {
        global $DB;

        $item = $this->create_item($this->instanceid, 'Ouro & "Prata"');
        $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid' => $this->instanceid,
            'name' => 'Água & "Fogo"',
            'description' => '',
            'type' => \block_playerhud\quest::TYPE_LEVEL,
            'requirement' => '2',
            'reward_xp' => 10,
            'reward_itemid' => 0,
            'required_class_id' => '0',
            'enabled' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $prompt = (new context_builder($this->instanceid, (int) $this->course->id))->build();

        $this->assertStringContainsString('Ouro & "Prata" (0 XP, item_id ' . $item->id . ')', $prompt);
        $this->assertStringContainsString('Água & "Fogo" (', $prompt);
        $this->assertStringNotContainsString('&amp;', $prompt);
        $this->assertStringNotContainsString('&quot;', $prompt);
        $this->assertStringContainsString('"item_id":<int>,"item_qty":<int>}}', $prompt);
    }

    /**
     * Chapters are proposed only when the block uses the story, and a cost only when it uses items.
     */
    public function test_the_prompt_offers_only_what_the_block_uses(): void {
        $build = function (array $config): string {
            return (new context_builder($this->create_block_instance($config), (int) $this->course->id))->build();
        };

        $this->assertStringNotContainsString('"create_chapter"', $build(['enable_rpg' => 0]));
        $this->assertStringContainsString('"create_chapter"', $build(['enable_rpg' => 1]));

        $noitems = $build(['enable_items' => 0]);
        $this->assertStringContainsString('"karma_loss":<int>}}', $noitems);
        $this->assertStringNotContainsString('item_qty', $noitems);
    }
}
