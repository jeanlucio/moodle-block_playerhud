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

namespace block_playerhud\output\manage;

use advanced_testcase;

/**
 * Tests for the config tab renderer (economy health summary + AI key fields).
 *
 * This class had no test coverage at all before ITEM 3's type-hint sweep. It is
 * dispatched by manage.php's generic tab controller before $OUTPUT->header() runs,
 * so export_for_template()'s $output parameter must stay untyped — see the
 * bootstrap_renderer case log in moodle-lessons.md.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\output\manage\tab_config
 */
final class tab_config_test extends advanced_testcase {
    /** @var \stdClass Shared course. */
    protected $course;

    /** @var int Block instance ID. */
    protected int $instanceid;

    /**
     * Create a fresh course, block instance and logged-in teacher for each test.
     *
     * The teacher is enrolled with the editing teacher role: the personal key form is only for users
     * holding block/playerhud:usepersonalkey in the block.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        $this->course = $this->getDataGenerator()->create_course();
        $this->instanceid = $this->create_block_instance();
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher'));

        global $PAGE;
        $PAGE->set_url('/blocks/playerhud/manage.php', ['id' => $this->course->id]);
        $PAGE->set_context(\context_course::instance($this->course->id));
    }

    /**
     * Creates a minimal block_instances row and returns its id.
     *
     * @return int The new block instance ID.
     */
    private function create_block_instance(): int {
        global $DB;
        $coursecontext = \context_course::instance($this->course->id);
        return $DB->insert_record('block_instances', (object) [
            'blockname'         => 'playerhud',
            'parentcontextid'   => $coursecontext->id,
            'showinsubcontexts' => 0,
            'pagetypepattern'   => 'course-view-*',
            'defaultregion'     => 'side-pre',
            'defaultweight'     => 0,
            'configdata'        => base64_encode(serialize(new \stdClass())),
            'timecreated'       => time(),
            'timemodified'      => time(),
        ]);
    }

    /**
     * The saved keys never reach the page: the markup carries no trace of them, the status badge
     * says which ones are saved, and the remove checkbox exists only for those.
     */
    public function test_saved_keys_are_never_rendered(): void {
        global $USER, $OUTPUT;

        set_user_preference('block_playerhud_gemini_key', 'AIzaSECRET-gemini-key', $USER->id);
        set_user_preference('block_playerhud_openai_key', 'sk-SECRET-openai-key', $USER->id);

        $data = (new tab_config($this->instanceid, $this->course->id))
            ->export_for_template($this->createMock(\renderer_base::class));
        $html = $OUTPUT->render_from_template('block_playerhud/tab_config', $data);

        $this->assertStringNotContainsString('SECRET', $html);
        $this->assertTrue($data['gemini_set']);
        $this->assertFalse($data['groq_set']);
        $this->assertTrue($data['openai_set']);
        $this->assertStringContainsString('name="remove_gemini"', $html);
        $this->assertStringNotContainsString('name="remove_groq"', $html);
        $this->assertStringContainsString('name="remove_openai"', $html);
        $this->assertSame(2, substr_count($html, get_string('api_key_saved', 'block_playerhud')));
        $this->assertSame(1, substr_count($html, '>' . get_string('api_key_not_set', 'block_playerhud') . '<'));
    }

    /**
     * An instance with no items or quests still exports a well-formed empty summary,
     * instead of crashing on the economy_health() call.
     */
    public function test_export_for_template_empty_instance(): void {
        $tab = new tab_config($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->createMock(\renderer_base::class));

        $this->assertSame(0, $data['total_items_xp']);
        $this->assertSame([], $data['breakdown_rows']);
        $this->assertSame(0, $data['breakdown_count']);
        $this->assertNotEmpty($data['balance_message']);
        $this->assertStringContainsString('manage.php', $data['action_url']);
    }

    /**
     * A drop found in no activity makes the panel say how much of the XP is not obtainable yet and
     * link to the Distribute Drops screen; once the drop is in a page the notice disappears.
     */
    public function test_panel_warns_about_unplaced_drops_until_they_are_placed(): void {
        global $DB;

        $itemid = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Gem', 'xp' => 25, 'image' => '', 'description' => '',
            'enabled' => 1, 'secret' => 0, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $this->instanceid, 'itemid' => $itemid, 'name' => 'Loc', 'maxusage' => 2,
            'value' => 1, 'respawntime' => 0, 'code' => 'GEMDROP', 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $tab = new tab_config($this->instanceid, $this->course->id);
        $renderer = $this->createMock(\renderer_base::class);

        $data = $tab->export_for_template($renderer);
        $this->assertTrue($data['has_unplaced_drops']);
        $this->assertSame(
            get_string('bal_unplaced_xp', 'block_playerhud', (object) ['drops' => 1, 'xp' => 50]),
            $data['unplaced_message']
        );
        $this->assertStringContainsString('action=distribute', $data['unplaced_distribute_url']);

        $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id, 'content' => '[PLAYERHUD_DROP code=GEMDROP]',
        ]);

        $this->assertFalse($tab->export_for_template($renderer)['has_unplaced_drops']);
    }

    /**
     * Item names in the balance breakdown reach the template as plain text, which the template
     * escapes exactly once. They used to be escaped here as well, so "Poção & Elixir" showed as
     * "Poção &amp; Elixir" on the page.
     */
    public function test_breakdown_names_are_escaped_only_once(): void {
        global $DB, $OUTPUT;

        $itemid = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Poção & Elixir', 'description' => '', 'xp' => 50,
            'enabled' => 1, 'secret' => 0, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $this->instanceid, 'itemid' => $itemid, 'name' => 'Spot', 'maxusage' => 1,
            'respawntime' => 0, 'code' => \block_playerhud\utils::generate_drop_code($this->instanceid),
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        // The "strip all tags from strings" site setting changes how format_string() treats "&",
        // so the page must be right with it on and off.
        foreach ([1, 0] as $striptags) {
            set_config('formatstringstriptags', $striptags);
            \core\di::reset_container();

            $data = (new tab_config($this->instanceid, $this->course->id))
                ->export_for_template($this->createMock(\renderer_base::class));
            $html = $OUTPUT->render_from_template('block_playerhud/tab_config', $data);

            $this->assertSame('Poção & Elixir', $data['breakdown_rows'][0]['name'], "striptags=$striptags");
            $this->assertStringContainsString('Poção &amp; Elixir', $html, "striptags=$striptags");
            $this->assertStringNotContainsString('&amp;amp;', $html, "striptags=$striptags");
        }
    }

    /**
     * With the multilang filter on, the breakdown shows the name for the current language rather
     * than the raw tags.
     */
    public function test_breakdown_names_go_through_the_string_filters(): void {
        global $DB;

        filter_set_global_state('multilang', TEXTFILTER_ON);
        filter_set_applies_to_strings('multilang', true);
        \filter_manager::reset_caches();

        $name = '<span lang="en" class="multilang">Key</span><span lang="pt_br" class="multilang">Chave</span>';
        $itemid = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => $name, 'description' => '', 'xp' => 50,
            'enabled' => 1, 'secret' => 0, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $this->instanceid, 'itemid' => $itemid, 'name' => 'Spot', 'maxusage' => 1,
            'respawntime' => 0, 'code' => \block_playerhud\utils::generate_drop_code($this->instanceid),
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        $data = (new tab_config($this->instanceid, $this->course->id))
            ->export_for_template($this->createMock(\renderer_base::class));

        $this->assertSame('Key', $data['breakdown_rows'][0]['name']);
    }

    /**
     * An item with XP contributes to the breakdown and the achievable total.
     */
    public function test_export_for_template_includes_item_breakdown(): void {
        global $DB;

        $itemid = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid,
            'name'            => 'Gem',
            'description'     => '',
            'xp'              => 50,
            'enabled'         => 1,
            'secret'          => 0,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
        $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $this->instanceid,
            'itemid'          => $itemid,
            'name'            => 'Spot',
            'maxusage'        => 1,
            'respawntime'     => 0,
            'code'            => \block_playerhud\utils::generate_drop_code($this->instanceid),
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        $tab = new tab_config($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->createMock(\renderer_base::class));

        $this->assertSame(50, $data['total_items_xp']);
        $this->assertCount(1, $data['breakdown_rows']);
        $this->assertSame(1, $data['breakdown_count']);
    }

    /**
     * With personal keys turned off, the key form is replaced by the notice, and a teacher who has a
     * key saved gets the button that removes it; the saved key still never reaches the page.
     */
    public function test_switch_off_replaces_the_form_with_the_notice_and_the_remove_button(): void {
        global $USER, $OUTPUT;

        set_config('enablepersonalkeys', 0, 'block_playerhud');
        set_user_preference('block_playerhud_gemini_key', 'AIzaSECRET-gemini-key', $USER->id);

        $data = (new tab_config($this->instanceid, $this->course->id))
            ->export_for_template($this->createMock(\renderer_base::class));
        $html = $OUTPUT->render_from_template('block_playerhud/tab_config', $data);

        $this->assertFalse($data['personal_allowed']);
        $this->assertStringNotContainsString('SECRET', $html);
        $this->assertStringNotContainsString('name="gemini_key"', $html);
        $this->assertStringContainsString(get_string('personalkeys_disabled_notice', 'block_playerhud'), $html);
        $this->assertStringContainsString('action=remove_keys', html_entity_decode($html));
        $this->assertStringContainsString(get_string('personalkeys_remove_mine', 'block_playerhud'), $html);
    }

    /**
     * With personal keys off and nothing saved, only the notice is shown.
     */
    public function test_switch_off_without_saved_keys_shows_only_the_notice(): void {
        global $OUTPUT;

        set_config('enablepersonalkeys', 0, 'block_playerhud');

        $data = (new tab_config($this->instanceid, $this->course->id))
            ->export_for_template($this->createMock(\renderer_base::class));
        $html = $OUTPUT->render_from_template('block_playerhud/tab_config', $data);

        $this->assertFalse($data['has_saved_keys']);
        $this->assertStringContainsString(get_string('personalkeys_disabled_notice', 'block_playerhud'), $html);
        $this->assertStringNotContainsString(get_string('personalkeys_remove_mine', 'block_playerhud'), $html);
    }

    /**
     * A key that cannot be decrypted shows the third state and can still be removed; the notice about where
     * the keys go is shown above the form.
     */
    public function test_unreadable_key_shows_its_state_and_can_be_removed(): void {
        global $USER, $OUTPUT;

        set_user_preference('block_playerhud_groq_key', \block_playerhud\local\secret::MARKER . 'sodium:broken', $USER->id);

        $data = (new tab_config($this->instanceid, $this->course->id))
            ->export_for_template($this->createMock(\renderer_base::class));
        $html = $OUTPUT->render_from_template('block_playerhud/tab_config', $data);

        $this->assertTrue($data['groq_unreadable']);
        $this->assertFalse($data['groq_set']);
        $this->assertTrue($data['has_saved_keys']);
        $this->assertStringContainsString(get_string('api_key_unreadable', 'block_playerhud'), $html);
        $this->assertStringContainsString('name="remove_groq"', $html);
        $this->assertStringNotContainsString('sodium:broken', $html);
        $this->assertStringContainsString(
            get_string('api_keys_notice', 'block_playerhud'),
            html_entity_decode($html, ENT_QUOTES)
        );
    }

    /**
     * A key that is saved but cannot be used shows the warning, not "Saved", and can be removed.
     */
    public function test_an_unusable_key_shows_the_warning(): void {
        global $USER, $OUTPUT;

        set_user_preference('block_playerhud_groq_key', 'gsk-ação', $USER->id);

        $data = (new tab_config($this->instanceid, $this->course->id))
            ->export_for_template($this->createMock(\renderer_base::class));
        $html = $OUTPUT->render_from_template('block_playerhud/tab_config', $data);

        $this->assertTrue($data['groq_unreadable']);
        $this->assertFalse($data['groq_set']);
        $this->assertStringContainsString(get_string('api_key_unreadable', 'block_playerhud'), $html);
        $this->assertStringContainsString('name="remove_groq"', $html);
    }
}
