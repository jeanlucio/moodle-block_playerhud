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
 * Tests for the AI content generator's DB-writing helpers and its anti-SSRF URL guard
 * (no call to an actual AI provider involved).
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\ai;

use block_playerhud\tests\external\external_base_testcase;

/**
 * Tests for generator::save_item() and generator::is_safe_url(), both reached via reflection
 * since they are protected/private and neither one calls the AI itself — save_item() only
 * persists an already-parsed data array, and is_safe_url() only resolves/inspects a host.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\ai\generator
 */
final class generator_test extends external_base_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->accept_ai_policy();
    }

    /**
     * Calls the protected save_item() method via reflection.
     *
     * @param generator $generator The generator instance.
     * @param array $data Item data, as if parsed from the AI's JSON response.
     * @return array The method's return value.
     */
    private function call_save_item(generator $generator, array $data): array {
        $method = new \ReflectionMethod($generator, 'save_item');
        $method->setAccessible(true);

        return $method->invoke($generator, $data, 10, false, 'Test');
    }

    /**
     * A name longer than the block_playerhud_items.name column (char(255)) must be clamped
     * instead of failing the insert — AI output is untrusted input, per the project's own rule.
     */
    public function test_save_item_clamps_an_overlong_ai_name(): void {
        global $DB;

        $generator = new generator($this->instanceid);
        $overlongname = str_repeat('A', 300);

        $this->call_save_item($generator, [
            'name' => $overlongname,
            'description' => 'A short description.',
            'emoji' => '🪙',
        ]);

        $item = $DB->get_record('block_playerhud_items', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $this->assertSame(255, strlen($item->name));
        $this->assertSame(str_repeat('A', 255), $item->name);
    }

    /**
     * A name with markup is cleaned like the form cleans a typed one (PARAM_TEXT), as the class
     * and chapter paths already do: stored raw, it came back from generate_ai_content as an
     * item_name that its PARAM_TEXT return declaration rejected with "invalidresponse".
     */
    public function test_save_item_strips_markup_from_an_ai_name(): void {
        global $DB;

        $generator = new generator($this->instanceid);

        $result = $this->call_save_item($generator, [
            'name' => '<b>Potion</b>',
            'description' => 'A short description.',
            'emoji' => '🧪',
        ]);

        $item = $DB->get_record('block_playerhud_items', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $this->assertSame('Potion', $item->name);
        $this->assertSame('Potion', $result['item_name']);
    }

    /**
     * Regression test for the security-audit finding: an AI-generated description must go
     * through the same sanitize_rich_description() the professor-authored path applies
     * (tab_items.php) — a modal skeleton embedded in the response must not survive intact, since
     * the plugin's own format_text() rendering keeps structural HTML (div/class) alive.
     */
    public function test_save_item_sanitizes_a_malicious_description(): void {
        global $DB;

        $generator = new generator($this->instanceid);
        $poisoned = '<script>alert(document.cookie)</script>'
            . '<div class="modal show d-block"><div class="modal-content">A real potion.</div></div>';

        $this->call_save_item($generator, [
            'name' => 'Poison',
            'description' => $poisoned,
            'emoji' => '🧪',
        ]);

        $item = $DB->get_record('block_playerhud_items', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $this->assertStringNotContainsString('<script>', $item->description);
        $this->assertStringNotContainsString('<div', $item->description);
        $this->assertStringNotContainsString('modal', $item->description);
        $this->assertStringContainsString('A real potion.', $item->description);
    }

    /**
     * A malformed AI response (non-string name/description) must not crash the insert — coerced
     * to string defensively instead of trusting the JSON's declared shape.
     */
    public function test_save_item_coerces_non_string_fields(): void {
        global $DB;

        $generator = new generator($this->instanceid);

        $this->call_save_item($generator, [
            'name' => 12345,
            'description' => null,
            'emoji' => '🪙',
        ]);

        $item = $DB->get_record('block_playerhud_items', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $this->assertSame('12345', $item->name);
        $this->assertSame('', $item->description);
    }

    /**
     * Builds a generator whose AI call is replaced by a canned response, so the parsing that
     * follows the call can be exercised without any provider.
     *
     * @param string $json The raw text the "AI" answers with.
     * @return generator
     */
    private function make_generator_answering(string $json): generator {
        return new class ($this->instanceid, $json) extends generator {
            /** @var string Canned AI answer. */
            private string $canned;

            /**
             * Stores the canned answer.
             *
             * @param int $instanceid Block instance ID.
             * @param string $canned The raw text the "AI" answers with.
             */
            public function __construct(int $instanceid, string $canned) {
                parent::__construct($instanceid);
                $this->canned = $canned;
            }

            #[\Override]
            protected function call_with_fallback(array $parts, string $description = ''): array {
                return ['success' => true, 'data' => $this->canned, 'provider' => 'Test'];
            }
        };
    }

    /**
     * Some models wrap the class in an array or in a "classes" list, which the code documents
     * and means to accept. The check for a top-level name used to run first and reject both.
     *
     * @dataProvider wrapped_class_response_provider
     * @param string $json Raw AI answer.
     */
    public function test_generate_class_accepts_a_wrapped_response(string $json): void {
        global $DB;

        $result = $this->make_generator_answering($json)->generate_class('wizards');

        $this->assertTrue($result['success']);
        $class = $DB->get_record('block_playerhud_classes', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $this->assertSame('Mago', $class->name);
        $this->assertSame(80, (int) $class->base_hp);
    }

    /**
     * Wrapped shapes a model may answer with.
     *
     * @return array
     */
    public static function wrapped_class_response_provider(): array {
        $class = '{"name":"Mago","description":"Arcano","hp":80,"emoji":"🧙"}';
        return [
            'array of classes' => ['[' . $class . ']'],
            'classes key' => ['{"classes":[' . $class . ']}'],
            'plain object' => [$class],
        ];
    }

    /**
     * A response with no usable class at all is still rejected as a parsing error.
     */
    public function test_generate_class_rejects_a_response_without_a_name(): void {
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('ai_error_parsing', 'block_playerhud'));

        $this->make_generator_answering('{"classes":[{"description":"no name"}]}')->generate_class('wizards');
    }

    /**
     * Item answers that do not have the asked-for shape: only well-formed items are saved, and a
     * response with none at all is a parsing error. A bare string used to raise a TypeError (not
     * caught by the web services) after earlier items were already saved.
     */
    public function test_generate_items_saves_only_well_formed_items(): void {
        global $DB;

        $json = '{"items":[{"name":"Espada","description":"Afiada","emoji":"⚔️"},"Escudo",'
            . '{"description":"sem nome","emoji":"🛡️"}]}';

        $result = $this->make_generator_answering($json)->generate('item', 'armas', 10, false, [], 3);

        $this->assertSame(['Espada'], $result['created_items']);
        $this->assertSame(1, $DB->count_records('block_playerhud_items', ['blockinstanceid' => $this->instanceid]));
    }

    /**
     * Nothing usable in the answer: parsing error, nothing saved.
     */
    public function test_generate_items_rejects_an_answer_without_a_usable_item(): void {
        global $DB;

        try {
            $this->make_generator_answering('{"items":["Espada","Escudo"]}')->generate('item', 'armas', 10, false, [], 2);
            $this->fail('Expected a parsing error.');
        } catch (\moodle_exception $e) {
            $this->assertSame('ai_error_parsing', $e->errorcode);
        }
        $this->assertSame(0, $DB->count_records('block_playerhud_items', ['blockinstanceid' => $this->instanceid]));
    }

    /**
     * A single item wrapped in an "item" key is accepted instead of being saved with no name.
     */
    public function test_generate_items_accepts_a_single_item_wrapper(): void {
        global $DB;

        $json = '{"item":{"name":"Espada","description":"Afiada","emoji":"⚔️"}}';

        $result = $this->make_generator_answering($json)->generate('item', 'armas', 10, false);

        $this->assertSame(['Espada'], $result['created_items']);
        $this->assertSame(
            'Espada',
            $DB->get_field('block_playerhud_items', 'name', ['blockinstanceid' => $this->instanceid], MUST_EXIST)
        );
    }

    /**
     * The chapter title returned (and so logged and shown) is the sanitised one that was saved,
     * not the raw text the model answered with.
     */
    public function test_generate_story_returns_the_saved_title(): void {
        global $DB;

        $json = '{"title":"<b>A Torre</b> Perdida","nodes":[{"index":0,"content":"Início","is_start":true}]}';

        $result = $this->make_generator_answering($json)->generate_story('torre');

        $saved = $DB->get_field('block_playerhud_chapters', 'title', ['id' => $result['chapter_id']], MUST_EXIST);
        $this->assertSame('A Torre Perdida', $saved);
        $this->assertSame($saved, $result['chapter_title']);
    }

    /**
     * Titles as the model answers them, and the name that is saved.
     *
     * @return array
     */
    public static function numbered_title_provider(): array {
        return [
            'Portuguese with a colon' => ['Capítulo 2: Sombra de Poluição', 'Sombra de Poluição'],
            'upper case without the accent' => ['CAPITULO 3 - A Fuga', 'A Fuga'],
            'English with a long dash' => ['Chapter 4 — The Escape', 'The Escape'],
            'Spanish with a full stop' => ['Capítulo 5. El regreso', 'El regreso'],
            'Roman number' => ['Capítulo IV: O Retorno', 'O Retorno'],
            'abbreviation' => ['Cap. 2: A Torre', 'A Torre'],
            'number alone is kept' => ['Capítulo 2', 'Capítulo 2'],
            'nothing after the separator is kept' => ['Chapter 2:', 'Chapter 2:'],
            'no separator is kept' => ['Chapter 11 Bankruptcy', 'Chapter 11 Bankruptcy'],
            'a word made of Roman letters is kept' => ['Capítulo Civil: as leis', 'Capítulo Civil: as leis'],
            'a number that opens a name is kept' => ['Apollo 11: the landing', 'Apollo 11: the landing'],
            'chapter in the middle is kept' => ['O Capítulo 2: perdido', 'O Capítulo 2: perdido'],
        ];
    }

    /**
     * The model does not know which chapter it is writing, so a number it puts in the title repeats or skips
     * one: the chapter is saved with its name only.
     *
     * @dataProvider numbered_title_provider
     * @param string $answered The title in the answer.
     * @param string $expected The title saved.
     */
    public function test_generate_story_saves_the_title_without_a_chapter_number(string $answered, string $expected): void {
        $json = json_encode(['title' => $answered, 'nodes' => [['index' => 0, 'content' => 'Início', 'is_start' => true]]]);

        $result = $this->make_generator_answering($json)->generate_story('torre');

        $this->assertSame($expected, $result['chapter_title']);
    }

    /**
     * The request no longer calls a later chapter "chapter 2", which made the model repeat that number.
     */
    public function test_the_story_request_does_not_give_a_chapter_number(): void {
        $method = new \ReflectionMethod(generator::class, 'build_prompt_story');
        $method->setAccessible(true);

        $prompt = $method->invoke(new generator($this->instanceid), 'torre', ['previous_context' => 'A porta abriu.']);

        $this->assertStringContainsString('never number it', $prompt['user']);
        $this->assertDoesNotMatchRegularExpression('/chapter\s+\d/i', $prompt['user']);
    }

    /**
     * A choice longer than its 255-character column is cut instead of making the insert throw, which
     * used to roll the whole generated chapter back. The cut is by characters, so a multibyte text is
     * never split in the middle of one.
     */
    public function test_generate_story_cuts_a_choice_longer_than_its_column(): void {
        global $DB;

        $long = str_repeat('ç', 300);
        $json = '{"title":"Longa","nodes":['
            . '{"index":0,"content":"Início","is_start":true,"choices":[{"text":"' . $long . '","target_index":1}]},'
            . '{"index":1,"content":"Fim"}]}';

        $result = $this->make_generator_answering($json)->generate_story('longa');

        $this->assertCount(1, $result['choice_ids']);
        $stored = $DB->get_field('block_playerhud_choices', 'text', ['id' => $result['choice_ids'][0]], MUST_EXIST);
        $this->assertSame(255, \core_text::strlen($stored));
        $this->assertSame(1, preg_match('//u', $stored), 'The stored text must be valid UTF-8.');
    }

    /**
     * The model decides each choice's karma change, so an absurd value is stored inside what a
     * player's karma can reach instead of as typed.
     */
    public function test_generate_story_keeps_the_karma_change_inside_the_karma_range(): void {
        global $DB;

        $json = '{"title":"Karma","nodes":['
            . '{"index":0,"content":"Início","is_start":true,"choices":['
            . '{"text":"Alto","target_index":1,"karma_delta":50000},'
            . '{"text":"Baixo","target_index":1,"karma_delta":-50000}]},'
            . '{"index":1,"content":"Fim"}]}';

        $result = $this->make_generator_answering($json)->generate_story('karma');

        $deltas = array_map(
            fn($id) => (int) $DB->get_field('block_playerhud_choices', 'karma_delta', ['id' => $id], MUST_EXIST),
            $result['choice_ids']
        );
        sort($deltas);
        $this->assertSame([-999, 999], $deltas);
    }

    /**
     * A negative collection limit or respawn time (a typed value, or a direct web service call) is
     * stored as an infinite drop with no cooldown, as the manual drop form stores it, and the item
     * then pays no XP: kept negative, it was a drop without limit that paid the full XP each time.
     */
    public function test_generate_item_with_a_negative_drop_limit_makes_an_infinite_drop(): void {
        global $DB;

        $json = '{"name":"Moeda Pirata","description":"Brilha.","emoji":"🪙","location_name":"Baú"}';

        $result = $this->make_generator_answering($json)->generate(
            'item',
            'pirata',
            100,
            true,
            ['drop_max' => -1, 'drop_time' => -5]
        );

        $drop = $DB->get_record('block_playerhud_drops', ['id' => $result['created_drop_ids'][0]], '*', MUST_EXIST);
        $this->assertSame(0, (int) $drop->maxusage);
        $this->assertSame(0, (int) $drop->respawntime);
        $this->assertSame(0, (int) $DB->get_field('block_playerhud_items', 'xp', ['id' => $drop->itemid]));
    }

    /**
     * An item generated with a drop and no collection limit (the Game Master chat asks for it that
     * way) gets a drop that pays its XP once per student, not an infinite one, which pays nothing.
     */
    public function test_generate_item_with_a_drop_and_no_limit_pays_its_xp(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $json = '{"name":"Moeda Pirata","description":"Brilha.","emoji":"🪙","location_name":"Baú"}';

        $result = $this->make_generator_answering($json)->generate('item', 'pirata', 50, true);

        $drop = $DB->get_record('block_playerhud_drops', ['id' => $result['created_drop_ids'][0]], '*', MUST_EXIST);
        $this->assertSame(1, (int) $drop->maxusage);

        $collected = \block_playerhud\game::process_collection($this->instanceid, (int) $drop->id, (int) $user->id);
        $this->assertTrue($collected['success']);
        $this->assertSame(50, (int) \block_playerhud\game::get_player($this->instanceid, (int) $user->id)->currentxp);
    }

    /**
     * Without any scene flagged as the start the chapter would never show up for students, so the
     * first scene becomes the start; and only one scene keeps the flag.
     */
    public function test_generate_story_guarantees_a_single_start_scene(): void {
        global $DB;

        $json = '{"title":"Sem início","nodes":[{"index":0,"content":"Primeira"},{"index":1,"content":"Segunda"}]}';
        $result = $this->make_generator_answering($json)->generate_story('x');
        $starts = $DB->get_records('block_playerhud_story_nodes', ['chapterid' => $result['chapter_id'], 'is_start' => 1]);
        $this->assertCount(1, $starts);
        $this->assertSame('Primeira', reset($starts)->content);

        $json = '{"title":"Dois inícios","nodes":[{"index":0,"content":"A","is_start":true},'
            . '{"index":1,"content":"B","is_start":true}]}';
        $result = $this->make_generator_answering($json)->generate_story('y');
        $this->assertCount(
            1,
            $DB->get_records('block_playerhud_story_nodes', ['chapterid' => $result['chapter_id'], 'is_start' => 1])
        );
    }

    /**
     * Scenes without text, and choices that are not objects or have no text, are skipped; a
     * response with no usable scene is a parsing error and no chapter is created.
     */
    public function test_generate_story_skips_malformed_scenes_and_choices(): void {
        global $DB;

        $json = '{"title":"Mista","nodes":['
            . '{"index":0,"content":"Boa","is_start":true,"choices":["texto solto",{"target_index":1},'
            . '{"text":"Seguir","target_index":1}]},'
            . '{"index":1,"content":"Fim"},'
            . '{"index":2}]}';

        $result = $this->make_generator_answering($json)->generate_story('z');

        $this->assertCount(2, $result['node_ids']);
        $this->assertCount(1, $result['choice_ids']);

        $before = $DB->count_records('block_playerhud_chapters', ['blockinstanceid' => $this->instanceid]);
        try {
            $this->make_generator_answering('{"title":"Vazia","nodes":[{"index":0},"x"]}')->generate_story('w');
            $this->fail('Expected a parsing error.');
        } catch (\moodle_exception $e) {
            $this->assertSame('ai_error_parsing', $e->errorcode);
        }
        $this->assertSame($before, $DB->count_records('block_playerhud_chapters', ['blockinstanceid' => $this->instanceid]));
    }

    /**
     * Answers whose choices a student could not follow to an ending.
     *
     * @return array[] The nodes of the story, as JSON.
     */
    public static function broken_story_provider(): array {
        return [
            'a choice leading to a missing scene' => [
                '[{"index":0,"content":"A","is_start":true,"choices":[{"text":"Um","target_index":1},'
                    . '{"text":"Dois","target_index":9}]},{"index":1,"content":"Fim"}]',
            ],
            'cut short, every target missing' => [
                '[{"index":0,"content":"A","is_start":true,"choices":[{"text":"Um","target_index":1},'
                    . '{"text":"Dois","target_index":2}]}]',
            ],
            'a loop with no way out' => [
                '[{"index":0,"content":"A","is_start":true,"choices":[{"text":"Ir","target_index":1}]},'
                    . '{"index":1,"content":"B","choices":[{"text":"Voltar","target_index":0}]}]',
            ],
            'one path that ends and one trapped in a loop' => [
                '[{"index":0,"content":"A","is_start":true,"choices":[{"text":"Fim","target_index":1},'
                    . '{"text":"Armadilha","target_index":2}]},{"index":1,"content":"Fim"},'
                    . '{"index":2,"content":"C","choices":[{"text":"Ir","target_index":3}]},'
                    . '{"index":3,"content":"D","choices":[{"text":"Voltar","target_index":2}]}]',
            ],
            'two scenes with the same index' => [
                '[{"index":0,"content":"A","is_start":true,"choices":[{"text":"Ir","target_index":1}]},'
                    . '{"index":1,"content":"B"},{"index":1,"content":"C"}]',
            ],
            'a place in the list that repeats an index' => [
                '[{"index":1,"content":"A","is_start":true,"choices":[{"text":"Ir","target_index":1}]},{"content":"Fim"}]',
            ],
            'a choice leading to a scene without text' => [
                '[{"content":"A","is_start":true,"choices":[{"text":"Ir","target_index":1}]},{"content":""},{"content":"Fim"}]',
            ],
            'a target that is not a number' => [
                '[{"index":0,"content":"A","is_start":true,"choices":[{"text":"Ir","target_index":"fim"}]},'
                    . '{"index":1,"content":"Fim"}]',
            ],
            'a target that is a list' => [
                '[{"index":0,"content":"A","is_start":true,"choices":[{"text":"Ir","target_index":[1]}]},'
                    . '{"index":1,"content":"Fim"}]',
            ],
        ];
    }

    /**
     * A story a student could not finish is refused before anything is saved. It used to be stored, with the choices
     * that led nowhere silently dropped and their scenes turned into false endings.
     *
     * @dataProvider broken_story_provider
     * @param string $nodes The nodes of the answer.
     */
    public function test_generate_story_refuses_a_story_that_cannot_be_played(string $nodes): void {
        global $DB;

        $generator = $this->make_generator_answering('{"title":"Quebrada","nodes":' . $nodes . '}');
        $before = $DB->count_records('block_playerhud_chapters', ['blockinstanceid' => $this->instanceid]);

        try {
            $generator->generate_story('x');
            $this->fail('A story that cannot be played must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('ai_error_story_broken', $e->errorcode);
        }

        $this->assertSame($before, $DB->count_records('block_playerhud_chapters', ['blockinstanceid' => $this->instanceid]));
    }

    /**
     * Stories with an unusual shape that a student can still play to an end.
     *
     * @return array[] The nodes of the story, as JSON.
     */
    public static function playable_story_provider(): array {
        return [
            'a loop with a way out' => [
                '[{"index":0,"content":"A","is_start":true,"choices":[{"text":"Ir","target_index":1}]},'
                    . '{"index":1,"content":"B","choices":[{"text":"Voltar","target_index":0},'
                    . '{"text":"Sair","target_index":2}]},{"index":2,"content":"Fim"}]',
            ],
            'a scene nothing leads to' => [
                '[{"index":0,"content":"A","is_start":true,"choices":[{"text":"Ir","target_index":1}]},'
                    . '{"index":1,"content":"Fim"},{"index":2,"content":"Solta","choices":[{"text":"Ir","target_index":1}]}]',
            ],
            'indexes out of order' => [
                '[{"index":5,"content":"A","is_start":true,"choices":[{"text":"Ir","target_index":2}]},'
                    . '{"index":2,"content":"Fim"}]',
            ],
        ];
    }

    /**
     * The check only refuses what a student would feel: these stories are saved.
     *
     * @dataProvider playable_story_provider
     * @param string $nodes The nodes of the answer.
     */
    public function test_generate_story_accepts_a_story_that_can_be_played(string $nodes): void {
        $generator = $this->make_generator_answering('{"title":"Boa","nodes":' . $nodes . '}');

        $result = $generator->generate_story('x');

        $this->assertTrue($result['success']);
        $this->assertNotEmpty($result['node_ids']);
    }

    /**
     * Stories whose scenes are known by their place in the answer, and the scene the start's choice leads to.
     *
     * @return array[] The nodes of the story, as JSON.
     */
    public static function unnumbered_story_provider(): array {
        return [
            'no scene has an index' => [
                '[{"content":"A","is_start":true,"choices":[{"text":"Ir","target_index":1}]},{"content":"Fim"}]',
            ],
            'indexes that are not numbers' => [
                '[{"index":"a","content":"A","is_start":true,"choices":[{"text":"Ir","target_index":1}]},'
                    . '{"index":[1],"content":"Fim"}]',
            ],
            'a scene without text in between' => [
                '[{"content":"A","is_start":true,"choices":[{"text":"Ir","target_index":2}]},{"content":""},{"content":"Fim"}]',
            ],
            'an object of scenes' => [
                '{"x":{"content":"A","is_start":true,"choices":[{"text":"Ir","target_index":1}]},"y":{"content":"Fim"}}',
            ],
        ];
    }

    /**
     * Scenes without an index keep their choices, each leading to the scene at that place in the answer. The choices
     * used to be dropped while the story was reported as created.
     *
     * @dataProvider unnumbered_story_provider
     * @param string $nodes The nodes of the answer.
     */
    public function test_generate_story_numbers_scenes_by_their_place(string $nodes): void {
        global $DB;

        $result = $this->make_generator_answering('{"title":"Boa","nodes":' . $nodes . '}')->generate_story('x');

        $this->assertCount(2, $result['node_ids']);
        $this->assertCount(1, $result['choice_ids']);
        $choice = $DB->get_record('block_playerhud_choices', ['id' => $result['choice_ids'][0]], '*', MUST_EXIST);
        $contents = $DB->get_records_menu('block_playerhud_story_nodes', ['chapterid' => $result['chapter_id']], '', 'id, content');
        $this->assertSame('A', $contents[$choice->nodeid]);
        $this->assertSame('Fim', $contents[$choice->next_nodeid]);
    }

    /**
     * Groq is asked for more output room than its default, which its reasoning used up before the story was written.
     * The reasoning itself is left as the provider sets it: lowering it made the stories shorter.
     */
    public function test_groq_is_asked_for_room_to_reason_and_answer(): void {
        $generator = $this->make_generator_with_groq_answers([['success' => true, 'data' => '{}', 'provider' => 'Groq']]);
        $method = new \ReflectionMethod($generator, 'call_groq');
        $method->setAccessible(true);

        $method->invoke($generator, ['system' => 's', 'user' => 'u'], 'key');

        $payload = json_decode($generator->payloads[0], true);
        $this->assertSame(6000, $payload['max_completion_tokens']);
        $this->assertArrayNotHasKey('reasoning_effort', $payload);
    }

    /**
     * Answers from Groq and how the request is waited for and tried again.
     *
     * @return array[] The answers in order, the waits expected, the number of requests expected and whether it ends well.
     */
    public static function rate_limit_provider(): array {
        $refused = static fn(int $wait): array => [
            'success' => false, 'message' => 'Rate limit', 'provider' => 'Groq', 'retryafter' => $wait];
        $answer = ['success' => true, 'data' => '{}', 'provider' => 'Groq'];
        $error = ['success' => false, 'message' => 'Invalid JSON', 'provider' => 'Groq'];
        return [
            'a short wait is honoured' => [[$refused(3), $answer], [3], 2, true],
            'a whole minute is honoured' => [[$refused(60), $answer], [60], 2, true],
            'refused again after a short wait' => [[$refused(5), $refused(17), $answer], [5, 17], 3, true],
            'no third retry' => [[$refused(5), $refused(5), $refused(5), $answer], [5, 5], 3, false],
            'the waits together stay within a minute' => [[$refused(40), $refused(30), $answer], [40], 2, false],
            'a daily quota is not waited for' => [[$refused(3600), $answer], [], 1, false],
            'no wait was given' => [[$refused(0), $answer], [], 1, false],
            'another error' => [[$error, $answer], [], 1, false],
            'an answer' => [[$answer], [], 1, true],
        ];
    }

    /**
     * A "too many requests" answer that says to wait some seconds is waited for and tried again, so chapters in a row
     * do not fail on the per-minute limit of the free tier, without waiting longer than a minute in all.
     *
     * @dataProvider rate_limit_provider
     * @param array[] $answers The answers, in order.
     * @param int[] $waits The waits expected.
     * @param int $requests The number of requests expected.
     * @param bool $success Whether the call ends with an answer.
     */
    public function test_groq_waits_when_told_to_and_tries_again(
        array $answers,
        array $waits,
        int $requests,
        bool $success
    ): void {
        $generator = $this->make_generator_with_groq_answers($answers);
        $method = new \ReflectionMethod($generator, 'call_groq');
        $method->setAccessible(true);

        $result = $method->invoke($generator, ['system' => 's', 'user' => 'u'], 'key');

        $this->assertSame($waits, $generator->waits);
        $this->assertCount($requests, $generator->payloads);
        $this->assertSame($success, $result['success']);
    }

    /**
     * No provider is asked for a user who has not accepted the site's AI usage policy.
     *
     * Regression test: only the page asked for the policy, so a direct call to a web service reached the provider.
     */
    public function test_no_provider_is_asked_before_the_policy_is_accepted(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        set_config('apikey_groq', 'groq-key', 'block_playerhud');
        $generator = $this->make_generator_with_groq_answers([['success' => true, 'data' => '{}', 'provider' => 'Groq']]);
        $method = new \ReflectionMethod($generator, 'call_with_fallback');
        $method->setAccessible(true);

        try {
            $method->invoke($generator, ['system' => 's', 'user' => 'u'], 'story');
            $this->fail('A user who has not accepted the policy must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_aipolicy', $e->errorcode);
        }
        $this->assertCount(0, $generator->payloads);
    }

    /**
     * The refused attempts stay on record even though a later one answered.
     */
    public function test_the_attempt_refused_before_a_wait_is_logged(): void {
        set_config('apikey_groq', 'groq-key', 'block_playerhud');
        $generator = $this->make_generator_with_groq_answers([
            ['success' => false, 'message' => 'Rate limit reached', 'provider' => 'Groq', 'retryafter' => 2],
            ['success' => false, 'message' => 'Rate limit again', 'provider' => 'Groq', 'retryafter' => 3],
            ['success' => true, 'data' => '{}', 'provider' => 'Groq'],
        ]);
        $sink = $this->redirectEvents();
        $method = new \ReflectionMethod($generator, 'call_with_fallback');
        $method->setAccessible(true);

        $result = $method->invoke($generator, ['system' => 's', 'user' => 'u'], 'story');

        $this->assertTrue($result['success']);
        $events = array_values(array_filter(
            $sink->get_events(),
            static fn($event) => $event instanceof \block_playerhud\event\ai_attempt_failed
        ));
        $this->assertSame(
            ['Rate limit reached', 'Rate limit again'],
            array_map(static fn($event) => $event->other['message'], $events)
        );
    }

    /**
     * Sends one request to a local server that gives the raw HTTP response, and returns what the generator makes of it.
     *
     * @param string $response The raw HTTP response.
     * @return array The result of curl_request().
     */
    private function result_of_a_local_response(string $response): array {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);

        $serverscript = '$s = stream_socket_server("tcp://127.0.0.1:" . $argv[1]);'
            . '$k = @stream_socket_accept($s, 10);'
            . 'if ($k) { fread($k, 8192); fwrite($k, $argv[2]); fclose($k); }';
        $process = proc_open(
            [PHP_BINARY, '-r', $serverscript, (string) $port, $response],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        usleep(500000);

        try {
            $generator = new generator($this->instanceid);
            $method = new \ReflectionMethod($generator, 'curl_request');
            $method->setAccessible(true);
            return $method->invoke($generator, 'http://127.0.0.1:' . $port . '/v1', '{}', [], 'Groq');
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    /**
     * The wait is read from the Retry-After header of the real answer, rounded up to whole seconds.
     */
    public function test_curl_request_reads_how_long_a_429_asks_to_wait(): void {
        $result = $this->result_of_a_local_response(
            "HTTP/1.1 429 Too Many Requests\r\nRetry-After: 2.2\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}"
        );

        $this->assertFalse($result['success']);
        $this->assertSame(3, $result['retryafter']);
    }

    /**
     * Bodies of a refused request, and the detail the teacher reads after the status code.
     *
     * @return array[] Raw response body and expected detail.
     */
    public static function refused_body_provider(): array {
        return [
            'text' => ['{"error":{"message":"Bad <b>key</b>"}}', ': Bad key'],
            'a list' => ['{"error":{"message":["Bad key"]}}', ''],
            'an object' => ['{"error":{"message":{"en":"Bad key"}}}', ''],
            'no message' => ['{"error":"Bad key"}', ''],
        ];
    }

    /**
     * An error message that is not text is left out, and the failure is still reported so the next provider is tried.
     * It used to stop the whole chain with a developer error.
     *
     * @dataProvider refused_body_provider
     * @param string $body Raw response body.
     * @param string $detail Expected detail.
     */
    public function test_curl_request_reports_an_error_message_only_when_it_is_text(string $body, string $detail): void {
        $result = $this->result_of_a_local_response(
            "HTTP/1.1 401 Unauthorized\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body
        );

        $this->assertFalse($result['success']);
        $this->assertSame(
            get_string('error_service_code', 'block_playerhud', ['service' => 'Groq', 'code' => '401' . $detail]),
            $result['message']
        );
    }

    /**
     * Builds a generator whose requests are answered from a list, recording what was sent and waited.
     *
     * @param array[] $answers curl_request()-shaped results, one per request.
     * @return generator
     */
    private function make_generator_with_groq_answers(array $answers): generator {
        return new class ($this->instanceid, $answers) extends generator {
            /** @var string[] Payloads sent, one per request. */
            public array $payloads = [];

            /** @var int[] Seconds waited. */
            public array $waits = [];

            /** @var array[] Answers still to give. */
            private array $answers;

            /**
             * Stores the answers.
             *
             * @param int $instanceid Block instance ID.
             * @param array[] $answers The answers, in order.
             */
            public function __construct(int $instanceid, array $answers) {
                parent::__construct($instanceid);
                $this->answers = $answers;
            }

            #[\Override]
            protected function curl_request(string $url, string $payload, array $headers, string $source): array {
                $this->payloads[] = $payload;
                return array_shift($this->answers);
            }

            #[\Override]
            protected function pause(int $seconds): void {
                $this->waits[] = $seconds;
            }
        };
    }

    /**
     * Runs the protected key ladder for the current user.
     *
     * @return array The ladder's result: [geminikey, groqkey, openaikey, openaiurl, openaimodel, keysource].
     */
    private function load_api_keys_for_current_user(): array {
        $generator = new generator($this->instanceid);
        $method = new \ReflectionMethod($generator, 'load_api_keys');
        $method->setAccessible(true);

        return $method->invoke($generator);
    }

    /**
     * Builds a generator that resolves every host to a public address without asking the DNS.
     *
     * @return generator
     */
    private function make_generator_without_dns(): generator {
        return new class ($this->instanceid) extends generator {
            #[\Override]
            protected function resolve_host_ips(string $host): array {
                return ['93.184.216.34'];
            }

            #[\Override]
            protected function has_core_ai_provider(): bool {
                return false;
            }

            /**
             * Gives the result of the key ladder.
             *
             * @return array
             */
            public function ladder(): array {
                return $this->load_api_keys();
            }
        };
    }

    /**
     * A personal OpenAI-compatible key saved without an address or a model uses what the settings form shows in
     * the empty fields: the site's values, or the plugin's defaults.
     */
    public function test_personal_openai_key_without_an_address_uses_the_one_shown_in_the_form(): void {
        $this->setAdminUser();
        set_user_preference('block_playerhud_openai_key', 'sk-personal');
        $generator = $this->make_generator_without_dns();

        $this->assertSame(
            ['', '', 'sk-personal', 'https://api.openai.com/v1/chat/completions', 'gpt-4o-mini', 'own_personal'],
            $generator->ladder()
        );

        set_config('openai_baseurl', 'https://ai.example.com/v1', 'block_playerhud');
        set_config('openai_model', 'site-model', 'block_playerhud');
        $this->assertSame(
            ['', '', 'sk-personal', 'https://ai.example.com/v1/chat/completions', 'site-model', 'own_personal'],
            $generator->ladder()
        );

        set_user_preference('block_playerhud_openai_url', 'https://own.example.com/v1');
        set_user_preference('block_playerhud_openai_model', 'own-model');
        $this->assertSame(
            ['', '', 'sk-personal', 'https://own.example.com/v1/chat/completions', 'own-model', 'own_personal'],
            $generator->ladder()
        );
    }

    /**
     * A personal key whose address is refused counts as no key, so the site's key is used instead of being hidden.
     */
    public function test_openai_key_with_a_refused_address_does_not_hide_the_next_tier(): void {
        $this->setAdminUser();
        set_user_preference('block_playerhud_openai_key', 'sk-personal');
        set_user_preference('block_playerhud_openai_url', 'https://127.0.0.1/v1');
        set_config('apikey_groq', 'gsk-site', 'block_playerhud');

        $this->assertSame(['', 'gsk-site', '', '', '', 'own_site'], array_replace(
            $this->make_generator_without_dns()->ladder(),
            [4 => '']
        ));
    }

    /**
     * A refused address takes only the OpenAI-compatible key out of its tier: the other keys of the tier stay.
     */
    public function test_openai_key_with_a_refused_address_keeps_the_other_keys_of_the_tier(): void {
        $this->setAdminUser();
        set_user_preference('block_playerhud_gemini_key', 'AIza-personal');
        set_user_preference('block_playerhud_openai_key', 'sk-personal');
        set_user_preference('block_playerhud_openai_url', 'https://127.0.0.1/v1');

        [$gemini, , $openai, $url, , $source] = $this->make_generator_without_dns()->ladder();

        $this->assertSame(['AIza-personal', '', '', 'own_personal'], [$gemini, $openai, $url, $source]);
    }

    /**
     * A site key without an address cannot be used, so it is not a source: the pages say that no key is configured
     * instead of offering a request that always fails.
     */
    public function test_site_openai_key_without_an_address_is_not_a_source(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        set_config('apikey_openai', 'sk-site', 'block_playerhud');
        $generator = $this->make_generator_without_dns();

        $this->assertFalse($generator->has_configured_source());
        $this->assertFalse($generator->has_ai_source());

        set_config('openai_baseurl', 'https://ai.example.com/v1', 'block_playerhud');
        $this->assertTrue($generator->has_configured_source());
        $this->assertTrue($generator->has_ai_source());
    }

    /**
     * Skips the hub-dependent tests where local_aihub is not installed (the plugin does not
     * require it).
     */
    private function require_hub(): void {
        if (!class_exists(\local_aihub\local\keys::class)) {
            $this->markTestSkipped('local_aihub is not installed.');
        }
    }

    /**
     * Control: with personal keys allowed, the hub's personal key is used (tier 2).
     */
    public function test_hub_personal_key_is_used_when_personal_keys_are_allowed(): void {
        $this->require_hub();
        set_config('enablepersonalkeys', 1, 'local_aihub');
        $this->setAdminUser();
        set_user_preference('local_aihub_gemini_key', 'AIza-hub-personal');

        [$gemini, , , , , $source] = $this->load_api_keys_for_current_user();

        $this->assertSame('hub_personal', $source);
        $this->assertSame('AIza-hub-personal', $gemini);
    }

    /**
     * The real-world case: a teacher whose role comes from a course enrolment, never from a system
     * role. The hub accepts the capability in a course, so that teacher keeps the personal tier,
     * and a student of the same course, who does not hold it, stays out.
     */
    public function test_hub_personal_key_follows_the_course_role_of_the_user(): void {
        $this->require_hub();
        set_config('enablepersonalkeys', 1, 'local_aihub');
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        $this->setUser($teacher);
        set_user_preference('local_aihub_gemini_key', 'AIza-teacher-personal');
        [$gemini, , , , , $source] = $this->load_api_keys_for_current_user();
        $this->assertSame('hub_personal', $source);
        $this->assertSame('AIza-teacher-personal', $gemini);

        $this->setUser($student);
        set_user_preference('local_aihub_gemini_key', 'AIza-student-personal');
        [$gemini, , , , , $source] = $this->load_api_keys_for_current_user();
        $this->assertNotSame('hub_personal', $source);
        $this->assertSame('', $gemini);
    }

    /**
     * When the administrator turns personal keys off, a key the user stored earlier must not be
     * used: the hub itself only reads it behind that switch, and this ladder skipped the check.
     */
    public function test_hub_personal_key_is_ignored_when_the_admin_disables_personal_keys(): void {
        $this->require_hub();
        set_config('enablepersonalkeys', 0, 'local_aihub');
        $this->setAdminUser();
        set_user_preference('local_aihub_gemini_key', 'AIza-hub-personal');
        set_user_preference('local_aihub_openai_url', 'https://hub-personal.example.com/v1');
        set_user_preference('local_aihub_openai_model', 'hub-personal-model');

        [$gemini, $groq, $openai, $url, $model, $source] = $this->load_api_keys_for_current_user();

        $this->assertNotSame('hub_personal', $source);
        $this->assertSame('', $gemini);
        $this->assertNotSame('https://hub-personal.example.com/v1', $url);
        $this->assertNotSame('hub-personal-model', $model);
    }

    /**
     * Same when the switch is on but the user has lost the capability to use personal keys.
     */
    public function test_hub_personal_key_is_ignored_without_the_capability(): void {
        $this->require_hub();
        set_config('enablepersonalkeys', 1, 'local_aihub');
        $this->setUser($this->getDataGenerator()->create_user());
        set_user_preference('local_aihub_groq_key', 'gsk-hub-personal');

        [, $groq, , , , $source] = $this->load_api_keys_for_current_user();

        $this->assertNotSame('hub_personal', $source);
        $this->assertSame('', $groq);
    }

    /**
     * Calls the private is_safe_url() method via reflection.
     *
     * @param string $url The URL to check.
     * @return bool
     */
    private function call_is_safe_url(string $url): bool {
        $generator = new generator($this->instanceid);
        $method = new \ReflectionMethod($generator, 'is_safe_url');
        $method->setAccessible(true);

        return $method->invoke($generator, $url);
    }

    /**
     * Regression test for the security-audit SSRF finding: a host that does not resolve to any
     * A/AAAA record must be rejected, not silently treated as safe. Uses a .invalid TLD
     * (RFC 2606 — guaranteed to never resolve), the same failure shape a typo, a stale DNS
     * record or a transient resolver failure would produce.
     */
    public function test_is_safe_url_rejects_a_host_that_does_not_resolve(): void {
        $this->assertFalse($this->call_is_safe_url('https://nonexistent-host-xyz.invalid/v1'));
    }

    /**
     * Regression test for the security-audit SSRF finding: '127.000.000.1' is rejected by
     * filter_var(FILTER_VALIDATE_IP) for its leading zeros (PHP avoids octal ambiguity), so it
     * falls into the hostname branch — where it also fails to resolve via DNS, since it isn't a
     * real hostname either. curl's own resolver still connects it to 127.0.0.1, so the fail-open
     * fallback previously let this bypass the loopback/private-range check entirely.
     */
    public function test_is_safe_url_rejects_a_non_canonical_ip_literal(): void {
        $this->assertFalse($this->call_is_safe_url('https://127.000.000.1/v1'));
    }

    /**
     * The class name column holds 100 characters: a longer answer is cut instead of failing the
     * insert on PostgreSQL, and an array where the emoji belongs is dropped instead of raising a
     * TypeError.
     */
    public function test_generate_class_fits_the_columns_and_ignores_a_non_text_emoji(): void {
        global $DB;

        $json = json_encode(['name' => str_repeat('ê', 150), 'description' => 'x', 'emoji' => ['🧙']]);

        $result = $this->make_generator_answering($json)->generate_class('wizards');

        $this->assertTrue($result['success']);
        $class = $DB->get_record('block_playerhud_classes', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $this->assertSame(100, \core_text::strlen($class->name));
        $this->assertEmpty($class->emoji_tier1);
    }

    /**
     * The item emoji and the drop location come from the AI: an oversized emoji is cut to the
     * column, and a location that is not text falls back to the default drop name.
     */
    public function test_generate_items_fits_the_columns_and_defaults_a_non_text_location(): void {
        global $DB;

        $json = json_encode(['name' => 'Espada', 'emoji' => str_repeat('a', 400), 'location_name' => ['Forja']]);

        $this->make_generator_answering($json)->generate('item', 'armas', 10, true, ['drop_max' => 1]);

        $item = $DB->get_record('block_playerhud_items', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $this->assertSame(255, \core_text::strlen($item->image));
        $drop = $DB->get_record('block_playerhud_drops', ['itemid' => $item->id], '*', MUST_EXIST);
        $this->assertSame(get_string('default_drop_name', 'block_playerhud'), $drop->name);
    }

    /**
     * The story outline: "beats" must be a list of text. A string used to fail inside count(),
     * and entries that are not text would have been passed on as prompt material.
     */
    public function test_generate_story_outline_accepts_only_a_list_of_text(): void {
        $outline = $this->make_generator_answering('{"beats":["Um",["x"],"Dois","  ","Tres"]}')
            ->generate_story_outline('guerra', 3);
        $this->assertSame(['Um', 'Dois', 'Tres'], $outline['beats']);

        foreach (['{"beats":"Um"}', '{"beats":["Um",{"a":1}]}'] as $json) {
            try {
                $this->make_generator_answering($json)->generate_story_outline('guerra', 2);
                $this->fail('Expected a parsing error for ' . $json);
            } catch (\moodle_exception $e) {
                $this->assertSame('ai_error_parsing', $e->errorcode);
            }
        }
    }

    /**
     * Addresses outside the public internet that the PHP filter flags may miss (carrier-grade NAT,
     * benchmarking and documentation networks, IPv6 forms that carry an IPv4 address) are refused,
     * while an ordinary public address is accepted.
     *
     * @dataProvider special_purpose_url_provider
     * @param string $url The URL to check.
     * @param bool $expected Whether it is considered safe.
     */
    public function test_is_safe_url_covers_special_purpose_ranges(string $url, bool $expected): void {
        $this->assertSame($expected, $this->call_is_safe_url($url));
    }

    /**
     * URLs with literal addresses, so the check needs no DNS.
     *
     * @return array
     */
    public static function special_purpose_url_provider(): array {
        return [
            'carrier-grade NAT' => ['https://100.64.0.10/v1', false],
            'benchmarking' => ['https://198.18.0.1/v1', false],
            'documentation' => ['https://203.0.113.9/v1', false],
            'IPv4-mapped loopback' => ['https://[::ffff:127.0.0.1]/v1', false],
            'IPv6 unique local' => ['https://[fd00::1]/v1', false],
            'IPv4-compatible loopback' => ['https://[::7f00:1]/v1', false],
            'IPv4-compatible metadata address' => ['https://[::a9fe:a9fe]/v1', false],
            'deprecated site-local' => ['https://[fec0::1]/v1', false],
            'public address' => ['https://8.8.8.8/v1', true],
            'public IPv6 address' => ['https://[2606:4700:4700::1111]/v1', true],
        ];
    }

    /**
     * Builds a generator whose DNS answer is fixed, so address pinning can be checked offline.
     *
     * @param string[] $ips The addresses every host name resolves to.
     * @return generator
     */
    private function make_generator_resolving(array $ips): generator {
        return new class ($this->instanceid, $ips) extends generator {
            /** @var string[] Addresses returned for every host. */
            private array $ips;

            /**
             * Stores the fixed answer.
             *
             * @param int $instanceid Block instance ID.
             * @param string[] $ips The addresses every host name resolves to.
             */
            public function __construct(int $instanceid, array $ips) {
                parent::__construct($instanceid);
                $this->ips = $ips;
            }

            #[\Override]
            protected function resolve_host_ips(string $host): array {
                return $this->ips;
            }

            /**
             * Exposes the protected pinning helper to the test.
             *
             * @param string $url The request URL.
             * @return array|null
             */
            public function pin(string $url): ?array {
                return $this->pinned_resolve_entries($url);
            }
        };
    }

    /**
     * The host is pinned to the public addresses it has now, so curl cannot resolve it again to
     * something else; a non-public answer is dropped, and when nothing public is left the request
     * must not go out (empty array). An IP address in the URL needs no pinning.
     */
    public function test_requests_are_pinned_to_the_public_addresses_just_resolved(): void {
        $mixed = $this->make_generator_resolving(['93.184.216.34', '10.0.0.5', '2606:4700:4700::1111']);
        $this->assertSame(
            ['api.example.com:443:93.184.216.34,2606:4700:4700::1111'],
            $mixed->pin('https://api.example.com/v1/chat')
        );
        $this->assertSame(
            ['api.example.com:8443:93.184.216.34,2606:4700:4700::1111'],
            $mixed->pin('https://api.example.com:8443/v1')
        );

        $this->assertSame([], $this->make_generator_resolving(['127.0.0.1', '10.0.0.5'])->pin('https://evil.example/v1'));
        // A name whose AAAA record is an IPv4-compatible internal address must not be pinned either.
        $this->assertSame(
            ['evil.example:443:93.184.216.34'],
            $this->make_generator_resolving(['93.184.216.34', '::7f00:1', '::a9fe:a9fe'])->pin('https://evil.example/v1')
        );
        $this->assertSame([], $this->make_generator_resolving(['::7f00:1'])->pin('https://evil.example/v1'));
        $this->assertSame([], $this->make_generator_resolving([])->pin('https://unresolvable.example/v1'));
        $this->assertNull($mixed->pin('https://8.8.8.8/v1'));
    }

    /**
     * Regression test for the security-audit TLS finding: the request that carries the provider
     * API key must refuse a server whose certificate is not trusted. Moodle's curl class turns
     * peer verification off by default, so without the explicit options a self-signed server
     * would answer 200 and receive the key.
     */
    public function test_curl_request_refuses_an_untrusted_certificate(): void {
        // The certificate names the IP address the request goes to, so a client that skipped the
        // verification would accept it: only the missing trust can make the request fail.
        $confpath = make_request_directory() . '/openssl.cnf';
        file_put_contents(
            $confpath,
            "[req]\ndistinguished_name = dn\n[dn]\n[v3]\nsubjectAltName = IP:127.0.0.1\n"
        );
        $conf = ['config' => $confpath, 'x509_extensions' => 'v3'];
        $privatekey = openssl_pkey_new(['private_key_bits' => 2048, 'config' => $confpath]);
        $csr = $privatekey ? openssl_csr_new(['commonName' => '127.0.0.1'], $privatekey, $conf) : false;
        $x509 = $csr ? openssl_csr_sign($csr, null, $privatekey, 1, $conf) : false;
        if (!$x509) {
            $this->markTestSkipped('A self-signed certificate could not be generated here.');
        }
        openssl_x509_export($x509, $certpem);
        openssl_pkey_export($privatekey, $keypem, null, ['config' => $confpath]);
        $pemfile = make_request_directory() . '/server.pem';
        file_put_contents($pemfile, $certpem . $keypem);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);

        // A throwaway TLS server that gives a good answer to whoever completes the handshake, so a client
        // that skipped the verification would report a success.
        $answer = '{"choices":[{"message":{"content":"ok"},"finish_reason":"stop"}]}';
        $serverscript = '$c = stream_context_create(["ssl" => ["local_cert" => $argv[1], "verify_peer" => false]]);'
            . '$s = stream_socket_server("ssl://127.0.0.1:" . $argv[2], $e, $m, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $c);'
            . 'while ($k = @stream_socket_accept($s, 10)) {'
            . '  fread($k, 8192);'
            . '  fwrite($k, "HTTP/1.1 200 OK\\r\\nContent-Length: " . strlen($argv[3])'
            . '    . "\\r\\nConnection: close\\r\\n\\r\\n" . $argv[3]);'
            . '  fclose($k);'
            . '}';
        $process = proc_open(
            [PHP_BINARY, '-r', $serverscript, $pemfile, (string) $port, $answer],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        usleep(500000);

        try {
            $generator = new generator($this->instanceid);
            $method = new \ReflectionMethod($generator, 'curl_request');
            $method->setAccessible(true);
            $result = $method->invoke(
                $generator,
                'https://127.0.0.1:' . $port . '/v1',
                '{}',
                ['Authorization: Bearer secret'],
                'test'
            );
        } finally {
            proc_terminate($process);
            proc_close($process);
        }

        $this->assertFalse($result['success']);
        // Any other failure (the server not starting, an empty answer) would prove nothing about the certificate.
        $this->assertStringContainsStringIgnoringCase('certificate', $result['message']);
    }

    /**
     * A provider that accepts the connection and never answers (an overloaded Gemini does) must
     * fail the request once the timeout runs out, so the next provider in the ladder is tried.
     * Without a limit the request waited for as long as PHP allowed, minutes per wizard step.
     */
    public function test_curl_request_gives_up_on_a_provider_that_never_answers(): void {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);

        // A throwaway server that takes the request and then stays silent for longer than the test waits.
        $serverscript = '$s = stream_socket_server("tcp://127.0.0.1:" . $argv[1]);'
            . '$k = @stream_socket_accept($s, 10);'
            . 'if ($k) { fread($k, 8192); sleep(8); }';
        $process = proc_open(
            [PHP_BINARY, '-r', $serverscript, (string) $port],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        usleep(500000);

        try {
            $generator = new class ($this->instanceid) extends generator {
                /**
                 * Shortens the limit so the test does not wait for the real one.
                 *
                 * @return int
                 */
                protected function http_timeout(): int {
                    return 1;
                }
            };
            $method = new \ReflectionMethod($generator, 'curl_request');
            $method->setAccessible(true);
            $started = microtime(true);
            $result = $method->invoke($generator, 'http://127.0.0.1:' . $port . '/v1', '{}', [], 'Gemini');
            $elapsed = microtime(true) - $started;
        } finally {
            proc_terminate($process);
            proc_close($process);
        }

        $this->assertFalse($result['success']);
        $this->assertSame('Gemini', $result['provider']);
        $this->assertStringContainsString('timed out', $result['message']);
        $this->assertLessThan(6, $elapsed);
    }

    /**
     * The real limit is bounded: long enough for a model to write a story chapter, short enough that a
     * provider that hangs does not hold a wizard step for long.
     */
    public function test_the_default_provider_timeout_is_bounded(): void {
        $generator = new generator($this->instanceid);
        $method = new \ReflectionMethod($generator, 'http_timeout');
        $method->setAccessible(true);

        $timeout = $method->invoke($generator);

        $this->assertGreaterThanOrEqual(30, $timeout);
        $this->assertLessThanOrEqual(120, $timeout);
    }

    /**
     * Builds a generator with the three site keys, whose providers give the scripted answers in order and record
     * each time one of them is asked.
     *
     * @param array $answers Provider name => list of curl_request()-shaped results.
     * @return generator
     */
    private function make_generator_with_a_scripted_ladder(array $answers): generator {
        set_config('apikey_gemini', 'gemini-key', 'block_playerhud');
        set_config('apikey_groq', 'groq-key', 'block_playerhud');
        set_config('apikey_openai', 'custom-key', 'block_playerhud');
        set_config('openai_baseurl', 'https://api.example.com/v1/chat', 'block_playerhud');
        set_config('openai_model', 'some-model', 'block_playerhud');

        return new class ($this->instanceid, $answers) extends generator {
            /** @var array Answers still to give, by provider name. */
            private array $answers;

            /** @var string[] Providers asked, in order. */
            public array $asked = [];

            /**
             * Constructor.
             *
             * @param int $instanceid The block instance ID.
             * @param array $answers Provider name => list of results.
             */
            public function __construct(int $instanceid, array $answers) {
                parent::__construct($instanceid);
                $this->answers = $answers;
            }

            /**
             * Gives the next scripted answer of a provider.
             *
             * @param string $name Provider name.
             * @return array The result.
             */
            private function answer(string $name): array {
                $this->asked[] = $name;
                return array_shift($this->answers[$name]) + ['provider' => $name];
            }

            #[\Override]
            protected function resolve_host_ips(string $host): array {
                return ['93.184.216.34'];
            }

            #[\Override]
            protected function call_gemini(array $parts, string $key): array {
                return $this->answer('Gemini');
            }

            #[\Override]
            protected function call_groq(array $parts, string $key): array {
                return $this->answer('Groq');
            }

            #[\Override]
            protected function call_openai_compatible(array $parts, string $key, string $baseurl, string $model): array {
                return $this->answer('Custom AI');
            }
        };
    }

    /**
     * Asks the ladder once.
     *
     * @param generator $generator The generator.
     * @return array The answer.
     */
    private function ask_the_ladder(generator $generator): array {
        $method = new \ReflectionMethod($generator, 'call_with_fallback');
        $method->setAccessible(true);

        return $method->invoke($generator, ['system' => 's', 'user' => 'u'], 'story');
    }

    /**
     * How long the first Gemini failure took, and whether the automatic retry asks Gemini again.
     *
     * @return array
     */
    public static function failure_duration_provider(): array {
        return [
            'refused at once' => [0.8, true],
            'just under the limit' => [29.9, true],
            'at the limit' => [30.0, false],
            'timed out' => [90.0, false],
        ];
    }

    /**
     * The retry of a wizard step asks again the providers that refused quickly, but does not wait a second time for
     * one that took long to fail.
     *
     * @dataProvider failure_duration_provider
     * @param float $seconds How long the first failure took.
     * @param bool $askedagain Whether the retry asks that provider again.
     */
    public function test_the_retry_does_not_wait_again_for_a_slow_failure(float $seconds, bool $askedagain): void {
        $failure = ['success' => false, 'message' => 'down', 'seconds' => 0.5];
        $generator = $this->make_generator_with_a_scripted_ladder([
            'Gemini' => [['success' => false, 'message' => 'down', 'seconds' => $seconds], $failure],
            'Groq' => [$failure, ['success' => true, 'data' => '{}', 'seconds' => 2.0]],
            'Custom AI' => [$failure],
        ]);
        $retry = new \ReflectionMethod(\block_playerhud\external\wizard_run_step::class, 'generate_with_retry');
        $retry->setAccessible(true);

        $result = $retry->invoke(null, fn(): array => $this->ask_the_ladder($generator));

        $this->assertSame('Groq', $result['provider']);
        $second = $askedagain ? ['Gemini', 'Groq'] : ['Groq'];
        $this->assertSame(array_merge(['Gemini', 'Groq', 'Custom AI'], $second), $generator->asked);
    }

    /**
     * With every provider skipped, the retry ends at once with the error of the last one, as the first run did, and
     * logs nothing new.
     */
    public function test_a_retry_with_every_provider_skipped_keeps_the_error(): void {
        $generator = $this->make_generator_with_a_scripted_ladder([
            'Gemini' => [['success' => false, 'message' => 'gemini hung', 'seconds' => 90.0]],
            'Groq' => [['success' => false, 'message' => 'groq hung', 'seconds' => 45.0]],
            'Custom AI' => [['success' => false, 'message' => 'custom hung', 'seconds' => 90.0]],
        ]);
        $sink = $this->redirectEvents();
        $errors = [];

        for ($run = 0; $run < 2; $run++) {
            try {
                $this->ask_the_ladder($generator);
            } catch (\moodle_exception $e) {
                $errors[] = [$e->errorcode, $e->a];
            }
        }

        $this->assertSame([['ai_error_offline', 'custom hung'], ['ai_error_offline', 'custom hung']], $errors);
        $this->assertSame(['Gemini', 'Groq', 'Custom AI'], $generator->asked);
        $this->assertCount(3, array_filter(
            $sink->get_events(),
            static fn($event) => $event instanceof \block_playerhud\event\ai_attempt_failed
        ));
    }

    /**
     * When the retry does ask a provider, its error is the one reported, not the old one of a provider skipped after it.
     */
    public function test_a_retry_reports_the_error_of_the_provider_it_asked(): void {
        $generator = $this->make_generator_with_a_scripted_ladder([
            'Gemini' => [['success' => false, 'message' => 'gemini hung', 'seconds' => 90.0]],
            'Groq' => [
                ['success' => false, 'message' => 'groq first', 'seconds' => 1.0],
                ['success' => false, 'message' => 'groq second', 'seconds' => 1.0],
            ],
            'Custom AI' => [['success' => false, 'message' => 'custom hung', 'seconds' => 90.0]],
        ]);
        $errors = [];

        for ($run = 0; $run < 2; $run++) {
            try {
                $this->ask_the_ladder($generator);
            } catch (\moodle_exception $e) {
                $errors[] = $e->a;
            }
        }

        $this->assertSame(['custom hung', 'groq second'], $errors);
    }

    /**
     * The memory of slow failures belongs to one run of the step: the teacher's own "try again" asks everyone.
     */
    public function test_a_new_generator_asks_a_slow_provider_again(): void {
        $answers = [
            'Gemini' => [['success' => false, 'message' => 'down', 'seconds' => 90.0]],
            'Groq' => [['success' => true, 'data' => '{}', 'seconds' => 2.0]],
        ];

        $first = $this->make_generator_with_a_scripted_ladder($answers);
        $this->ask_the_ladder($first);
        $second = $this->make_generator_with_a_scripted_ladder($answers);
        $this->ask_the_ladder($second);

        $this->assertSame(['Gemini', 'Groq'], $second->asked);
    }

    /**
     * Builds a generator whose Groq attempt fails and whose Custom attempt answers, with the keys of
     * the site configured so the ladder runs both.
     *
     * @return generator
     */
    private function make_generator_with_a_failing_groq(): generator {
        set_config('apikey_groq', 'groq-key', 'block_playerhud');
        set_config('apikey_openai', 'custom-key', 'block_playerhud');
        set_config('openai_baseurl', 'https://api.example.com/v1/chat', 'block_playerhud');
        set_config('openai_model', 'some-model', 'block_playerhud');

        return new class ($this->instanceid) extends generator {
            #[\Override]
            protected function resolve_host_ips(string $host): array {
                return ['93.184.216.34'];
            }

            #[\Override]
            protected function call_groq(array $parts, string $key): array {
                return ['success' => false, 'message' => str_repeat('x', 300), 'provider' => 'Groq', 'seconds' => 1.5];
            }

            #[\Override]
            protected function call_openai_compatible(array $parts, string $key, string $baseurl, string $model): array {
                return ['success' => true, 'data' => '{}', 'provider' => 'Custom AI', 'seconds' => 0.4];
            }
        };
    }

    /**
     * An attempt that failed is logged, whatever tier the key came from: before, only hub-borrowed keys left a trace,
     * so a slow or failing step with the plugin's own key could not be explained afterwards. The attempt that answered
     * is not.
     */
    public function test_a_failed_attempt_is_logged_with_provider_tier_and_seconds(): void {
        $generator = $this->make_generator_with_a_failing_groq();
        $sink = $this->redirectEvents();

        $method = new \ReflectionMethod($generator, 'call_with_fallback');
        $method->setAccessible(true);
        $result = $method->invoke($generator, ['system' => 's', 'user' => 'u'], 'story');

        $this->assertSame('Custom AI', $result['provider']);
        $events = array_values(array_filter(
            $sink->get_events(),
            static fn($event) => $event instanceof \block_playerhud\event\ai_attempt_failed
        ));
        $this->assertCount(1, $events);
        $this->assertSame('Groq', $events[0]->other['provider']);
        $this->assertSame('own_site', $events[0]->other['tier']);
        $this->assertSame(1.5, $events[0]->other['seconds']);
        $this->assertSame('story', $events[0]->other['description']);
        $this->assertSame(255, \core_text::strlen($events[0]->other['message']), 'The provider message is cut short.');
    }

    /**
     * Each request is timed, so the log can tell a provider that refused at once from one that made the step wait.
     */
    public function test_curl_request_reports_how_long_the_provider_took(): void {
        $generator = new generator($this->instanceid);
        $method = new \ReflectionMethod($generator, 'curl_request');
        $method->setAccessible(true);

        // A blocked address fails before any network traffic, which is all this needs.
        $result = $method->invoke($generator, 'https://127.0.0.1:1/v1', '{}', [], 'Gemini');

        $this->assertArrayHasKey('seconds', $result);
        $this->assertGreaterThanOrEqual(0, $result['seconds']);
    }

    /**
     * Provides provider responses and whether they carry an answer.
     *
     * @return array[] Provider, raw response body, whether it is a success, text expected in the message.
     */
    public static function provider_response_provider(): array {
        return [
            'Gemini with text' => ['Gemini', '{"candidates":[{"content":{"parts":[{"text":"ok"}]}}]}', true, ''],
            'OpenAI-compatible with text' => ['Custom', '{"choices":[{"message":{"content":"ok"}}]}', true, ''],
            'Gemini blocked prompt' => ['Gemini', '{"promptFeedback":{"blockReason":"SAFETY"}}', false, 'SAFETY'],
            'Gemini stopped without text' => [
                'Gemini', '{"candidates":[{"finishReason":"MAX_TOKENS","content":{"parts":[{}]}}]}', false, 'MAX_TOKENS'],
            'compatible, filtered' => [
                'Custom', '{"choices":[{"message":{"content":""},"finish_reason":"content_filter"}]}', false, 'content_filter'],
            'compatible, only spaces' => ['Custom', '{"choices":[{"message":{"content":"  \n"}}]}', false, ''],
            'gateway error page' => ['Custom', '<html>502</html>', false, ''],
            'error object' => ['Custom', '{"error":{"message":"overloaded"}}', false, 'overloaded'],
            'compatible, finished normally' => [
                'Groq', '{"choices":[{"message":{"content":"ok"},"finish_reason":"stop"}]}', true, ''],
        ];
    }

    /**
     * An answer with no text is a failure that names the provider, so the chain goes on to the next
     * one; it used to be an empty success that stopped the chain.
     *
     * @dataProvider provider_response_provider
     * @param string $source Provider name.
     * @param string $body Raw response body.
     * @param bool $success Whether it carries an answer.
     * @param string $reason Text the failure message must contain.
     */
    public function test_an_answer_with_no_text_is_a_failure(
        string $source,
        string $body,
        bool $success,
        string $reason
    ): void {
        $generator = new generator($this->instanceid);
        $method = new \ReflectionMethod($generator, 'answer_from_response');

        $result = $method->invoke($generator, $body, $source);

        $this->assertSame($success, $result['success']);
        $this->assertSame($source, $result['provider']);
        if ($success) {
            $this->assertSame('ok', $result['data']);
            return;
        }
        $this->assertStringContainsString(get_string('ai_error_empty_answer', 'block_playerhud', $source), $result['message']);
        $this->assertStringContainsString($reason, $result['message']);
    }

    /**
     * Successful responses whose text is a list or an object.
     *
     * @return array[] Provider and raw response body.
     */
    public static function structured_response_provider(): array {
        return [
            'Gemini' => ['Gemini', '{"candidates":[{"content":{"parts":[{"text":{"a":1}}]}}]}'],
            'Groq' => ['Groq', '{"choices":[{"message":{"content":[{"type":"text","text":"ok"}]}}]}'],
            'custom' => ['Custom AI', '{"choices":[{"message":{"content":{"a":1}}}]}'],
        ];
    }

    /**
     * A list or an object where the text should be is an empty answer, so the next provider is tried. It used to be a
     * success that carried the list on to the code that reads the text.
     *
     * @dataProvider structured_response_provider
     * @param string $source Provider name.
     * @param string $body Raw response body.
     */
    public function test_an_answer_that_is_not_text_is_a_failure(string $source, string $body): void {
        $method = new \ReflectionMethod(generator::class, 'answer_from_response');
        $method->setAccessible(true);

        $result = $method->invoke(new generator($this->instanceid), $body, $source);

        $this->assertFalse($result['success']);
        $this->assertSame($source, $result['provider']);
        $this->assertStringContainsString(get_string('ai_error_empty_answer', 'block_playerhud', $source), $result['message']);
    }

    /**
     * Answers that stopped at the output limit, with text that still reads as JSON.
     *
     * @return array[] Provider and raw response body.
     */
    public static function cut_response_provider(): array {
        return [
            'Gemini' => ['Gemini', '{"candidates":[{"finishReason":"MAX_TOKENS","content":{"parts":[{"text":"{\\"a\\":1}"}]}}]}'],
            'Groq' => ['Groq', '{"choices":[{"message":{"content":"{\\"a\\":1}"},"finish_reason":"length"}]}'],
        ];
    }

    /**
     * An answer cut by the output limit is a failure even though it carries text, so the next provider is tried instead
     * of half a story being saved.
     *
     * @dataProvider cut_response_provider
     * @param string $source Provider name.
     * @param string $body Raw response body.
     */
    public function test_an_answer_cut_at_the_output_limit_is_a_failure(string $source, string $body): void {
        $generator = new generator($this->instanceid);
        $method = new \ReflectionMethod($generator, 'answer_from_response');
        $method->setAccessible(true);

        $result = $method->invoke($generator, $body, $source);

        $this->assertFalse($result['success']);
        $this->assertSame($source, $result['provider']);
        $this->assertSame(get_string('ai_error_truncated', 'block_playerhud', $source), $result['message']);
    }

    /**
     * A name or description that is a list or an object is empty text, not the word Array.
     *
     * Regression test: a (string) cast of a list raised a notice and saved the item as Array.
     */
    public function test_save_item_does_not_write_the_word_array(): void {
        global $DB;

        $generator = new generator($this->instanceid);

        $this->call_save_item($generator, [
            'name' => ['Potion'],
            'description' => ['a' => 'b'],
            'emoji' => '🪙',
        ]);

        $item = $DB->get_record('block_playerhud_items', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $this->assertSame('', $item->name);
        $this->assertStringNotContainsString('Array', $item->name . $item->description);
    }

    /**
     * An entry whose name is a list is dropped by the answer filter, so no nameless item is created.
     */
    public function test_generate_items_drops_entries_whose_name_is_not_text(): void {
        global $DB;

        $json = json_encode(['items' => [
            ['name' => ['Potion'], 'description' => 'x'],
            ['name' => 'Real potion', 'description' => 'y'],
        ]]);

        $this->make_generator_answering($json)->generate('item', 'armas', 10, false, [], 2);

        $names = array_values($DB->get_fieldset_select(
            'block_playerhud_items',
            'name',
            'blockinstanceid = ?',
            [$this->instanceid]
        ));
        $this->assertSame(['Real potion'], $names);
    }

    /**
     * The chapter, scenes and choices of a generated story carry their creation time.
     */
    public function test_generate_story_stamps_every_row_it_creates(): void {
        global $DB;

        $json = '{"title":"Datas","nodes":['
            . '{"index":0,"content":"Início","is_start":true,"choices":[{"text":"Seguir","target_index":1}]},'
            . '{"index":1,"content":"Fim"}]}';
        $before = time();

        $result = $this->make_generator_answering($json)->generate_story('datas');

        $rows = [['block_playerhud_chapters', 'id', $result['chapter_id']]];
        foreach ($result['choice_ids'] as $choiceid) {
            $rows[] = ['block_playerhud_choices', 'id', $choiceid];
        }
        $rows[] = ['block_playerhud_story_nodes', 'chapterid', $result['chapter_id']];
        foreach ($rows as [$table, $field, $value]) {
            foreach ($DB->get_records($table, [$field => $value]) as $row) {
                $this->assertGreaterThanOrEqual($before, (int) $row->timecreated, $table);
                $this->assertEquals($row->timecreated, $row->timemodified, $table);
            }
        }
        $this->assertSame(2, $DB->count_records('block_playerhud_story_nodes', ['chapterid' => $result['chapter_id']]));
    }

    /**
     * Tier 1 (keys saved in the PlayerHUD) is used for an enrolled editing teacher while personal
     * keys are allowed, and skipped once the site switch is off or the capability is prohibited in
     * the course: the ladder then falls to the site key as if the teacher had none.
     */
    public function test_own_personal_key_follows_the_switch_and_the_capability(): void {
        global $DB;

        set_config('apikey_groq', 'site-groq', 'block_playerhud');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($teacher);
        set_user_preference('block_playerhud_gemini_key', 'teacher-personal');

        [$gemini, , , , , $source] = $this->load_api_keys_for_current_user();
        $this->assertSame('own_personal', $source);
        $this->assertSame('teacher-personal', $gemini);

        set_config('enablepersonalkeys', 0, 'block_playerhud');
        [$gemini, $groq, , , , $source] = $this->load_api_keys_for_current_user();
        $this->assertNotSame('own_personal', $source);
        $this->assertSame('', $gemini);
        $this->assertSame('site-groq', $groq);

        set_config('enablepersonalkeys', 1, 'block_playerhud');
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability(
            'block/playerhud:usepersonalkey',
            CAP_PROHIBIT,
            $roleid,
            \context_course::instance($this->course->id)->id,
            true
        );
        [$gemini, , , , , $source] = $this->load_api_keys_for_current_user();
        $this->assertNotSame('own_personal', $source);
        $this->assertSame('', $gemini);
    }

    /**
     * A student never reaches tier 1, even with a key saved in the preferences.
     */
    public function test_own_personal_key_is_ignored_for_a_student(): void {
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($student);
        set_user_preference('block_playerhud_gemini_key', 'student-personal');

        [$gemini, , , , , $source] = $this->load_api_keys_for_current_user();
        $this->assertNotSame('own_personal', $source);
        $this->assertSame('', $gemini);
    }

    /**
     * A personal key that cannot be decrypted is skipped: the ladder falls to the site key.
     */
    public function test_unreadable_personal_key_falls_back_to_the_site_key(): void {
        set_config('apikey_groq', 'site-groq', 'block_playerhud');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($teacher);
        set_user_preference('block_playerhud_gemini_key', \block_playerhud\local\secret::MARKER . 'sodium:broken');

        [$gemini, $groq, , , , $source] = $this->load_api_keys_for_current_user();

        $this->assertNotSame('own_personal', $source);
        $this->assertSame('', $gemini);
        $this->assertSame('site-groq', $groq);
    }

    /**
     * A class description the AI sends as a list is not saved as the word Array.
     */
    public function test_generate_class_ignores_a_description_that_is_not_text(): void {
        global $DB;

        $json = '{"name":"Guerreiro","description":["forte","corajoso"],"hp":90,"emoji":"⚔️"}';
        $this->make_generator_answering($json)->generate_class('history');

        $class = $DB->get_record('block_playerhud_classes', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $this->assertSame('', $class->description);
    }

    /**
     * Scene content and choice text the AI sends as an object or a list do not reach the story: such a scene is
     * left out, such a choice is ignored, and the intro is not saved as the word Array.
     */
    public function test_generate_story_ignores_scene_and_choice_text_that_is_not_text(): void {
        global $DB;

        $json = json_encode([
            'title' => 'The Cave',
            'intro' => ['not', 'text'],
            'nodes' => [
                ['index' => 0, 'is_start' => true, 'content' => 'You enter the cave.', 'choices' => [
                    ['text' => ['Go on'], 'target_index' => 1],
                    ['text' => 'Go back', 'target_index' => 1],
                ]],
                ['index' => 1, 'content' => 'The end.', 'choices' => []],
                ['index' => 2, 'content' => ['text' => 'Hidden'], 'choices' => []],
            ],
        ]);
        $this->make_generator_answering($json)->generate_story('caves');

        $chapter = $DB->get_record('block_playerhud_chapters', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $this->assertSame('', $chapter->intro_text);
        $contents = $DB->get_fieldset_select('block_playerhud_story_nodes', 'content', 'chapterid = ?', [$chapter->id]);
        $this->assertCount(2, $contents);
        $this->assertNotContains('Array', array_map('strip_tags', $contents));
        $texts = $DB->get_fieldset_sql(
            "SELECT c.text FROM {block_playerhud_choices} c
               JOIN {block_playerhud_story_nodes} n ON n.id = c.nodeid
              WHERE n.chapterid = ?",
            [$chapter->id]
        );
        $this->assertSame(['Go back'], array_values($texts));
    }

    /**
     * Emoji fields as the AI may answer them.
     *
     * @return array[]
     */
    public static function ai_emoji_provider(): array {
        return [
            'an image address' => ['https://example.com/sword.png', '🎁'],
            'an address without TLS and with a space' => [' http://exa mple', '🎁'],
            'an emoji' => ['⚔️', '⚔️'],
        ];
    }

    /**
     * An address the AI puts in the emoji field is not shown as an image fetched from a host nobody chose: the item gets
     * the default emoji, as a generated class does.
     *
     * @dataProvider ai_emoji_provider
     * @param string $emoji Emoji field of the answer.
     * @param string $expected Image saved on the item.
     */
    public function test_save_item_does_not_take_an_address_from_the_ai(string $emoji, string $expected): void {
        global $DB;

        $result = $this->call_save_item(new generator($this->instanceid), [
            'name' => 'Sword', 'description' => 'Sharp.', 'emoji' => $emoji,
        ]);

        $this->assertSame($expected, $DB->get_field('block_playerhud_items', 'image', ['id' => $result['item_id']]));
    }

    /**
     * The messages the teacher reads name the custom endpoint as translated, while the result keeps the stored name.
     */
    public function test_ai_error_messages_name_the_provider_as_translated(): void {
        global $CFG;

        // A local override stands for a translation: in English the stored name and its label are the same text.
        $dir = $CFG->langlocalroot . '/en_local';
        $file = $dir . '/block_playerhud.php';
        check_dir_exists($dir);
        file_put_contents($file, "<?php\n\$string['ai_provider_custom'] = 'Own endpoint';\n");
        get_string_manager()->reset_caches(true);

        try {
            $generator = new generator($this->instanceid);
            $method = new \ReflectionMethod($generator, 'answer_from_response');
            $method->setAccessible(true);
            $custom = \block_playerhud\utils::PROVIDER_CUSTOM;

            $empty = $method->invoke($generator, json_encode(['choices' => [['message' => ['content' => '']]]]), $custom);
            $cut = $method->invoke($generator, json_encode([
                'choices' => [['message' => ['content' => '{"a":1}'], 'finish_reason' => 'length']],
            ]), $custom);
        } finally {
            unlink($file);
            get_string_manager()->reset_caches(true);
        }

        $this->assertSame(get_string('ai_error_empty_answer', 'block_playerhud', 'Own endpoint'), $empty['message']);
        $this->assertSame(get_string('ai_error_truncated', 'block_playerhud', 'Own endpoint'), $cut['message']);
        $this->assertSame($custom, $empty['provider']);
        $this->assertSame($custom, $cut['provider']);
    }

    /**
     * A name the teacher confirmed is the one saved, whatever the AI answered, even without a name.
     */
    public function test_a_confirmed_item_name_is_the_one_saved(): void {
        global $DB;

        $answers = ['{"name":"Outro","description":"d"}', '{"items":[{"name":"Outro"}]}', '{"description":"d"}'];
        foreach ($answers as $answer) {
            $result = $this->make_generator_answering($answer)
                ->generate('item', 'chave', 10, false, ['name' => 'Chave & "Bronze"']);

            $this->assertSame('Chave & "Bronze"', $result['item_name']);
            $this->assertSame(
                1,
                $DB->count_records('block_playerhud_items', ['blockinstanceid' => $this->instanceid, 'name' => 'Chave & "Bronze"'])
            );
            $DB->delete_records('block_playerhud_items', ['blockinstanceid' => $this->instanceid]);
        }
    }

    /**
     * One confirmed name is not repeated over a list of items.
     */
    public function test_a_confirmed_name_is_ignored_for_several_items(): void {
        global $DB;

        $this->make_generator_answering('{"items":[{"name":"Um"},{"name":"Dois"}]}')
            ->generate('item', 'chave', 10, false, ['name' => 'Chave'], 2);

        $names = $DB->get_fieldset_select('block_playerhud_items', 'name', 'blockinstanceid = ?', [$this->instanceid]);
        $this->assertEqualsCanonicalizing(['Um', 'Dois'], $names);
    }

    /**
     * A title the teacher confirmed is the one saved, whatever the AI answered.
     */
    public function test_a_confirmed_chapter_title_is_the_one_saved(): void {
        global $DB;

        $json = '{"title":"Outro","nodes":[{"index":0,"content":"Início","is_start":true}]}';
        $result = $this->make_generator_answering($json)->generate_story('feira', ['title' => 'A Feira & o "Rio"']);

        $saved = $DB->get_field('block_playerhud_chapters', 'title', ['id' => $result['chapter_id']], MUST_EXIST);
        $this->assertSame('A Feira & o "Rio"', $saved);
    }

    /**
     * The AI is told the confirmed names, and a price only when there is an item to pay with.
     */
    public function test_the_requests_carry_the_confirmed_name_and_a_payable_cost(): void {
        $generator = new generator($this->instanceid);
        $story = new \ReflectionMethod(generator::class, 'build_prompt_story');
        $story->setAccessible(true);
        $item = new \ReflectionMethod(generator::class, 'build_prompt');
        $item->setAccessible(true);

        $free = $story->invoke($generator, 'feira', ['title' => 'A Feira', 'item_id' => 0, 'item_qty' => 4]);
        $this->assertStringContainsString('use exactly this one: A Feira', $free['user']);
        $this->assertStringNotContainsString('cost_item_qty', $free['user']);

        $paid = $story->invoke($generator, 'feira', ['item_id' => 7, 'item_qty' => 4]);
        $this->assertStringContainsString('cost_item_qty', $paid['user']);
        $this->assertStringNotContainsString('already decided', $paid['user']);

        $named = $item->invoke($generator, 'item', 'chave', 10, null, 1, '', 'Chave de Bronze');
        $this->assertStringContainsString("use exactly this one: 'Chave de Bronze'", implode("\n", $named));
    }

    /**
     * After chapters in the middle are deleted, a new one still goes to the end of the story.
     */
    public function test_a_new_chapter_goes_to_the_end_after_deletions(): void {
        global $DB;

        foreach ([1, 4, 5] as $position) {
            $chapter = $this->create_chapter("Chapter at $position");
            $DB->set_field('block_playerhud_chapters', 'sortorder', $position, ['id' => $chapter->id]);
        }

        $json = '{"title":"Fim","nodes":[{"index":0,"content":"Início","is_start":true}]}';
        $result = $this->make_generator_answering($json)->generate_story('fim');

        $this->assertSame(
            6,
            (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $result['chapter_id']], MUST_EXIST)
        );
    }

    /**
     * Drop settings and whether the generated item takes the game over its XP target.
     *
     * @return array[] Limit of collections, units per collection and whether the teacher is warned.
     */
    public static function drop_balance_provider(): array {
        return [
            'one unit fits' => [2, 1, false],
            'several units do not' => [2, 5, true],
            'invalid quantity counts as one' => [2, 0, false],
            'infinite drop pays nothing' => [0, 5, false],
        ];
    }

    /**
     * The balance message counts every unit a collection gives, as the collection pays them.
     *
     * @dataProvider drop_balance_provider
     * @param int $max Limit of collections.
     * @param int $value Units per collection.
     * @param bool $warned Whether the excess warning is expected.
     */
    public function test_the_balance_message_counts_the_units_of_each_collection(int $max, int $value, bool $warned): void {
        $result = $this->make_generator_answering('{"name":"Espada"}')->generate('item', 'espada', 100, true, [
            'drop_max' => $max,
            'drop_value' => $value,
            'balance_context' => ['gap' => 500, 'current_xp' => 1500, 'target_xp' => 2000],
        ]);

        $this->assertSame($warned, isset($result['warning_msg']));
        if ($warned) {
            $this->assertSame(get_string('ai_warn_overflow', 'block_playerhud', 25), $result['warning_msg']);
        }
    }

    /**
     * Names that look filled in the answer and have no text left once cleaned.
     *
     * @return array[] The name as JSON.
     */
    public static function empty_name_provider(): array {
        return [
            'object' => ['{"pt":"Guerreiro"}'],
            'only tags' => ['"<b></b>"'],
            'only spaces' => ['"   "'],
            'spaces inside tags' => ['"<b> </b>"'],
        ];
    }

    /**
     * An item, class or chapter whose name is empty once cleaned is refused, and nothing is saved.
     *
     * @dataProvider empty_name_provider
     * @param string $name The name as JSON.
     */
    public function test_a_name_with_no_text_is_refused(string $name): void {
        global $DB;

        $calls = [
            'block_playerhud_items' => fn() => $this->make_generator_answering('{"name":' . $name . '}')
                ->generate('item', 'tema', 10, false),
            'block_playerhud_classes' => fn() => $this->make_generator_answering('{"name":' . $name . '}')
                ->generate_class('tema'),
            'block_playerhud_chapters' => fn() => $this->make_generator_answering(
                '{"title":' . $name . ',"nodes":[{"index":0,"content":"Início","is_start":true}]}'
            )->generate_story('tema'),
        ];
        foreach ($calls as $table => $call) {
            $error = '';
            try {
                $call();
            } catch (\moodle_exception $e) {
                $error = $e->errorcode;
            }
            $this->assertSame('ai_error_parsing', $error, $table);
            $this->assertSame(0, $DB->count_records($table, ['blockinstanceid' => $this->instanceid]), $table);
        }
    }

    /**
     * Scenes and choices made only of tags are left out, as the ones with no text already were.
     */
    public function test_scenes_and_choices_made_only_of_tags_are_left_out(): void {
        global $DB;

        $json = '{"title":"Torre","nodes":['
            . '{"index":0,"content":"Início","is_start":true,"choices":['
            . '{"text":"<b></b>","target_index":1},{"text":" <i>Subir</i> ","target_index":1}]},'
            . '{"index":1,"content":"Fim"},{"index":2,"content":"<p></p>"}]}';

        $result = $this->make_generator_answering($json)->generate_story('torre');

        $this->assertCount(2, $result['node_ids']);
        $this->assertCount(1, $result['choice_ids']);
        $this->assertSame('Subir', $DB->get_field('block_playerhud_choices', 'text', ['id' => $result['choice_ids'][0]]));
    }

    /**
     * The session is released before the first provider is asked, so the other pages of the user do not wait.
     */
    public function test_the_session_is_released_before_the_first_request(): void {
        set_config('apikey_groq', 'groq-key', 'block_playerhud');
        $generator = new class ($this->instanceid) extends generator {
            /** @var string[] What happened, in order. */
            public array $steps = [];

            #[\Override]
            protected function release_session(): void {
                parent::release_session();
                $this->steps[] = 'release';
            }

            #[\Override]
            protected function call_groq(array $parts, string $key): array {
                $this->steps[] = 'request';
                return ['success' => true, 'data' => '{"name":"Mago"}', 'provider' => 'Groq'];
            }
        };

        $generator->generate_class('magia');

        $this->assertSame(['release', 'request'], $generator->steps);
    }
}
