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
use block_playerhud\utils;

/**
 * Tests for the utils helper class.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\utils
 */
final class utils_test extends advanced_testcase {
    /** @var int Block instance ID. */
    protected int $instanceid;

    /**
     * Create a fresh block instance for each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        $this->instanceid = $this->create_block_instance();
    }

    /**
     * An emoji item (no HTTP URL, no file) produces a <div class="ph-avatar-emoji">
     * wrapping an aria-hidden span with the emoji content.
     */
    public function test_get_avatar_html_emoji_generates_div_with_span(): void {
        $item = $this->create_item('🧛');
        $context = \context_block::instance($this->instanceid);

        $html = utils::get_avatar_html($item, $context, $this->createMock(\renderer_base::class));

        $this->assertStringContainsString('ph-avatar-emoji', $html);
        $this->assertStringContainsString('rounded-circle', $html);
        $this->assertStringContainsString('aria-hidden="true"', $html);
        $this->assertStringContainsString('🧛', $html);
        $this->assertStringNotContainsString('<img', $html);
    }

    /**
     * What strip_tags() leaves of the image field is escaped before it goes into the avatar HTML.
     */
    public function test_get_avatar_html_escapes_the_emoji(): void {
        $item = $this->create_item('<b>1</b> < 2 & 3');
        $context = \context_block::instance($this->instanceid);

        $html = utils::get_avatar_html($item, $context, $this->createMock(\renderer_base::class));

        $this->assertStringContainsString('<span aria-hidden="true">1 &lt; 2 &amp; 3</span>', $html);
    }

    /**
     * An item whose image field is an HTTP URL produces an <img> tag with
     * aria-hidden and the URL as src.
     */
    public function test_get_avatar_html_http_url_generates_img_tag(): void {
        $url = 'https://example.com/avatar.png';
        $item = $this->create_item($url);
        $context = \context_block::instance($this->instanceid);

        $html = utils::get_avatar_html($item, $context, $this->createMock(\renderer_base::class));

        $this->assertStringContainsString('<img', $html);
        $this->assertStringContainsString('ph-avatar-img', $html);
        $this->assertStringContainsString('rounded-circle', $html);
        $this->assertStringContainsString('aria-hidden="true"', $html);
        $this->assertStringContainsString($url, $html);
        $this->assertStringNotContainsString('ph-avatar-emoji', $html);
    }

    /**
     * An item with a null image (no file uploaded, no emoji/URL set) must not
     * crash get_items_display_data() with a TypeError/deprecation on strpos().
     */
    public function test_get_items_display_data_with_null_image_does_not_throw(): void {
        $item = $this->create_item_with_null_image();
        $context = \context_block::instance($this->instanceid);

        $result = utils::get_items_display_data([$item], $context);

        $this->assertFalse($result[$item->id]['is_image']);
        $this->assertNull($result[$item->id]['url']);
        $this->assertSame('', $result[$item->id]['content']);
    }

    /**
     * The same null-image item must also survive get_avatar_html(), which
     * calls strip_tags() on the returned content.
     */
    public function test_get_avatar_html_with_null_image_does_not_throw(): void {
        $item = $this->create_item_with_null_image();
        $context = \context_block::instance($this->instanceid);

        $html = utils::get_avatar_html($item, $context, $this->createMock(\renderer_base::class));

        $this->assertStringContainsString('ph-avatar-emoji', $html);
        $this->assertStringNotContainsString('<img', $html);
    }

    /**
     * generate_drop_code() returns a 6-character uppercase alphanumeric code — the format the
     * collect shortcode ([PLAYERHUD_DROP code=...]) expects.
     */
    public function test_generate_drop_code_returns_a_six_character_uppercase_code(): void {
        $code = utils::generate_drop_code($this->instanceid);

        $this->assertMatchesRegularExpression('/^[A-Z0-9]{6}$/', $code);
    }

    /**
     * Regression coverage for the security-audit finding: cli/seed_pt_br.php was generating
     * drop codes with md5(uniqid()) — a weaker, more predictable source than this function's
     * own random_string() — and has since been switched to call this function directly instead
     * of duplicating its own generator. Forcing an actual collision isn't practical to assert
     * directly (random_string(6) draws from a ~2.17 billion-value space, so a fixed code is
     * never realistically hit), so this instead proves the property that matters for the seed
     * script's real usage pattern: generating and persisting several codes in a row for the
     * same instance — exactly what happens when seed_upsert_drop() runs once per location —
     * never produces a duplicate.
     */
    public function test_generate_drop_code_never_repeats_within_the_same_instance(): void {
        global $DB;

        $itemid = $this->create_item('🗝️')->id;
        $codes = [];
        for ($i = 0; $i < 20; $i++) {
            $code = utils::generate_drop_code($this->instanceid);
            $DB->insert_record('block_playerhud_drops', (object) [
                'blockinstanceid' => $this->instanceid,
                'itemid'          => $itemid,
                'name'            => 'Drop ' . $i,
                'maxusage'        => 1,
                'respawntime'     => 0,
                'code'            => $code,
                'timecreated'     => time(),
                'timemodified'    => time(),
            ]);
            $codes[] = $code;
        }

        $this->assertCount(20, array_unique($codes));
    }

    /**
     * Regression test for a production incident: an editingteacher copied the visible text
     * out of an already-open item modal and pasted it into another item's description field.
     * The browser selection carried along the modal's own DOM skeleton (nested
     * <div class="modal">...<div class="modal-content"> plus stray yui_* ids), which then
     * rendered as a modal nested inside the real modal when the item was opened. The div
     * skeleton and its ids must not survive sanitization, but the actual description text
     * must be preserved.
     */
    public function test_sanitize_rich_description_strips_pasted_modal_skeleton(): void {
        $poisoned = '<div id="ph-item-modal-view" class="modal fade ph-modal-zindex ph-item-modal show">'
            . '<div id="yui_3_18_1_1_1786538342166_238" class="modal-dialog modal-dialog-centered">'
            . '<div id="yui_3_18_1_1_1786538342166_237" class="modal-content border-0 shadow-lg">'
            . '<div id="yui_3_18_1_1_1786538342166_236" class="modal-body pt-0">'
            . '<div id="phModalDescView" class="text-muted text-break mb-3">'
            . '<p id="yui_3_18_1_1_1786538342166_242">Aparelho quântico que une as mentes da tripulação.</p>'
            . '</div></div></div></div></div>';

        $clean = utils::sanitize_rich_description($poisoned);

        $this->assertStringNotContainsString('<div', $clean);
        $this->assertStringNotContainsString('modal', $clean);
        $this->assertStringNotContainsString('yui_3_18_1_1', $clean);
        $this->assertStringContainsString('Aparelho quântico que une as mentes da tripulação.', $clean);
    }

    /**
     * Ordinary formatting an editingteacher applies through the WYSIWYG toolbar (bold,
     * italic, list, paragraph) must survive sanitization unchanged.
     */
    public function test_sanitize_rich_description_preserves_basic_formatting(): void {
        $html = '<p>A <strong>rare</strong> item that grants <em>bonus XP</em>.</p><ul><li>Effect one</li></ul>';

        $clean = utils::sanitize_rich_description($html);

        $this->assertStringContainsString('<strong>rare</strong>', $clean);
        $this->assertStringContainsString('<em>bonus XP</em>', $clean);
        $this->assertStringContainsString('<li>Effect one</li>', $clean);
    }

    /**
     * A <script> tag pasted or typed into the editor's HTML source view must not survive —
     * neither as an executable tag nor implicitly re-created by the cleanup step.
     */
    public function test_sanitize_rich_description_strips_script_tag(): void {
        $html = '<p>Item text</p><script>alert(document.cookie)</script>';

        $clean = utils::sanitize_rich_description($html);

        $this->assertStringNotContainsString('<script', $clean);
    }

    /**
     * A javascript: URI on an otherwise-allowed <a> tag must be neutralized by the
     * clean_param(PARAM_CLEANHTML) pass, not merely left in place because <a> is allowed.
     */
    public function test_sanitize_rich_description_neutralizes_javascript_uri(): void {
        $html = '<a href="javascript:alert(1)">click</a>';

        $clean = utils::sanitize_rich_description($html);

        $this->assertStringNotContainsString('javascript:', $clean);
    }

    /**
     * Values under a thousand are shown as plain integers, unchanged.
     */
    public function test_format_compact_number_below_thousand_is_unchanged(): void {
        $this->assertSame('0', utils::format_compact_number(0));
        $this->assertSame('999', utils::format_compact_number(999));
    }

    /**
     * Thousands compact to "k", dropping a trailing ".0" when the value is exact.
     */
    public function test_format_compact_number_thousands_use_k_suffix(): void {
        $this->assertSame('1k', utils::format_compact_number(1000));
        $this->assertSame('1.5k', utils::format_compact_number(1500));
        $this->assertSame('999.9k', utils::format_compact_number(999900));
    }

    /**
     * Millions compact to "M", same trailing-zero trimming rule as thousands.
     */
    public function test_format_compact_number_millions_use_m_suffix(): void {
        $this->assertSame('1M', utils::format_compact_number(1000000));
        $this->assertSame('1.2M', utils::format_compact_number(1200000));
    }

    /**
     * The decimal separator follows the user's language: a language that writes 1,5 gets 1,5k.
     */
    public function test_format_compact_number_uses_the_language_decimal_separator(): void {
        global $CFG;
        $this->resetAfterTest();

        // A throwaway language pack whose only difference from English is the separators.
        $langdir = $CFG->dataroot . '/lang/zz';
        make_writable_directory($langdir);
        file_put_contents(
            $langdir . '/langconfig.php',
            "<?php\n\$string['decsep'] = ',';\n\$string['thousandssep'] = '.';\n"
            . "\$string['parentlanguage'] = 'en';\n\$string['thislanguage'] = 'Test';\n"
        );
        get_string_manager()->reset_caches();
        $this->setUser($this->getDataGenerator()->create_user(['lang' => 'zz']));

        $this->assertSame('1,5k', utils::format_compact_number(1500));
        $this->assertSame('1,2M', utils::format_compact_number(1200000));

        remove_dir($langdir);
        get_string_manager()->reset_caches();
    }

    /**
     * A negative value keeps its sign in front of the compacted magnitude.
     */
    public function test_format_compact_number_preserves_negative_sign(): void {
        $this->assertSame('-1k', utils::format_compact_number(-1000));
    }

    /**
     * A finite drop reports the collection event count against maxusage.
     */
    public function test_format_drop_progress_count_finite(): void {
        $expected = get_string('drop_progress_count', 'block_playerhud', (object) [
            'count' => 1,
            'maxusage' => 2,
        ]);
        $this->assertSame($expected, utils::format_drop_progress_count(1, 2));
    }

    /**
     * An unlimited drop (maxusage = 0) still reports the real collection count, against an
     * infinity symbol instead of a numeric denominator.
     */
    public function test_format_drop_progress_count_unlimited(): void {
        $expected = get_string('drop_progress_count_infinite', 'block_playerhud', 7);
        $this->assertSame($expected, utils::format_drop_progress_count(7, 0));
    }

    /**
     * The compact badge text carries the same figures as format_drop_progress_count(), just
     * without the leading "Collection" word — meant for a corner badge with little room.
     */
    public function test_format_drop_progress_badge_finite(): void {
        $expected = get_string('drop_progress_badge', 'block_playerhud', (object) [
            'count' => 1,
            'maxusage' => 2,
        ]);
        $this->assertSame($expected, utils::format_drop_progress_badge(1, 2));
    }

    /**
     * An unlimited drop's compact badge text also drops the leading word, keeping the real
     * collection count against the infinity symbol.
     */
    public function test_format_drop_progress_badge_unlimited(): void {
        $expected = get_string('drop_progress_badge_infinite', 'block_playerhud', 7);
        $this->assertSame($expected, utils::format_drop_progress_badge(7, 0));
    }

    /**
     * The per-collection quantity is the drop's own configured value — never a running total
     * of what the student accumulated from it. That "how much do I own in total" question
     * belongs to the inventory/backpack view, which does sum across every source; this
     * describes the collection point itself.
     */
    public function test_format_drop_qty_per_collection(): void {
        $expected = get_string('drop_qty_per_collection', 'block_playerhud', 2);
        $this->assertSame($expected, utils::format_drop_qty_per_collection(2));
    }

    /**
     * Insert a minimal block_instances row and return its ID.
     *
     * @return int The new instance ID.
     */
    private function create_block_instance(): int {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);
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
     * Insert a minimal item with the given image value and return it with id set.
     *
     * @param string $image Emoji character or HTTP URL.
     * @return \stdClass The inserted item record.
     */
    private function create_item(string $image): \stdClass {
        global $DB;
        $item = (object) [
            'blockinstanceid' => $this->instanceid,
            'name'            => 'Test Avatar',
            'image'           => $image,
            'description'     => '',
            'xp'              => 0,
            'enabled'         => 1,
            'secret'          => 0,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ];
        $item->id = $DB->insert_record('block_playerhud_items', $item);
        return $item;
    }

    /**
     * Insert a minimal item with a null image field, mirroring a real
     * NOTNULL="false" column value, and return it with id set.
     *
     * @return \stdClass The inserted item record.
     */
    private function create_item_with_null_image(): \stdClass {
        global $DB;
        $item = (object) [
            'blockinstanceid' => $this->instanceid,
            'name'            => 'Test No Image',
            'image'           => null,
            'description'     => '',
            'xp'              => 0,
            'enabled'         => 1,
            'secret'          => 0,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ];
        $item->id = $DB->insert_record('block_playerhud_items', $item);
        return $item;
    }

    /**
     * Applies the "strip all tags from strings" site setting and refreshes the cached formatter.
     *
     * @param int $value 1 to strip tags (the default), 0 to run strings through the HTML cleaner.
     */
    private function set_strip_tags(int $value): void {
        set_config('formatstringstriptags', $value);
        \core\di::reset_container();
    }

    /**
     * Taking a class out of an allowed list keeps the others, turns an emptied list into the
     * public marker, and leaves a list that is already public alone.
     */
    public function test_remove_class_from_list(): void {
        $this->assertSame('3,9', utils::remove_class_from_list('3,7,9', 7));
        $this->assertSame('3', utils::remove_class_from_list('3, 7', 7));
        $this->assertSame('0', utils::remove_class_from_list('7', 7));
        $this->assertSame('3', utils::remove_class_from_list('3', 7));
        $this->assertSame('0', utils::remove_class_from_list('0', 7));
        $this->assertSame('0,7', utils::remove_class_from_list('0,7', 7));
        $this->assertSame('17', utils::remove_class_from_list('17', 7), 'Ids are compared whole, not by prefix.');
    }

    /**
     * The notice that follows a deletion names the quests that were switched off, escaped once,
     * and is empty when no quest was affected.
     */
    public function test_disabled_quests_notice_lists_the_names_once_escaped(): void {
        $this->assertSame('', utils::disabled_quests_notice([], 'quests_disabled_trade'));

        $quests = [(object) ['name' => 'Cafe & Co'], (object) ['name' => 'Second']];
        $notice = utils::disabled_quests_notice($quests, 'quests_disabled_trade');

        $this->assertStringStartsWith(' ', $notice);
        $this->assertStringContainsString('Cafe &amp; Co, Second', $notice);
        $this->assertStringNotContainsString('&amp;amp;', $notice);
    }

    /**
     * A name for a double-mustache template is plain text, whichever way the site formats strings:
     * with the setting off, format_string() runs the text through the HTML cleaner and returns
     * "&amp;" even when asked not to escape, which the template then escaped a second time.
     */
    public function test_plain_string_returns_unescaped_text_for_any_site_setting(): void {
        foreach ([1, 0] as $striptags) {
            $this->set_strip_tags($striptags);

            $this->assertSame('Poção & Elixir', utils::plain_string('Poção & Elixir'), "striptags=$striptags");
            $this->assertSame("O'Neil \"x\" < 3", utils::plain_string("O'Neil \"x\" < 3"), "striptags=$striptags");
        }
    }

    /**
     * String filters still apply (a multilang name resolves to one language) and any markup they
     * or the stored value carry is removed, so only text is left.
     */
    public function test_plain_string_applies_filters_and_strips_markup(): void {
        filter_set_global_state('multilang', TEXTFILTER_ON);
        filter_set_applies_to_strings('multilang', true);
        \filter_manager::reset_caches();
        $multilang = '<span lang="en" class="multilang">Key</span><span lang="pt_br" class="multilang">Chave</span>';

        foreach ([1, 0] as $striptags) {
            $this->set_strip_tags($striptags);

            $this->assertSame('Key', utils::plain_string($multilang), "striptags=$striptags");
            $this->assertSame('bold', utils::plain_string('<b>bold</b>'), "striptags=$striptags");
        }
    }

    /**
     * Empty and null values give an empty string.
     */
    public function test_plain_string_handles_empty_values(): void {
        $this->assertSame('', utils::plain_string(null));
        $this->assertSame('', utils::plain_string(''));
    }

    /**
     * Every state configdata can be in gives a configuration object: NULL (data generator),
     * empty (added but never configured), invalid, and a real configuration.
     */
    public function test_get_block_config(): void {
        $this->assertEquals(new \stdClass(), utils::get_block_config((object) ['configdata' => null]));
        $this->assertEquals(new \stdClass(), utils::get_block_config((object) ['configdata' => '']));
        $this->assertEquals(new \stdClass(), utils::get_block_config((object) []));
        $this->assertEquals(new \stdClass(), utils::get_block_config((object) ['configdata' => 'not base64 !!']));

        $config = utils::get_block_config((object) [
            'configdata' => base64_encode(serialize((object) ['enable_ranking' => 0, 'xp_per_level' => 150])),
        ]);
        $this->assertSame(0, $config->enable_ranking);
        $this->assertSame(150, $config->xp_per_level);
    }

    /**
     * Provides the requested tab, the block settings and the tab that must be shown.
     *
     * @return array[] Requested tab, settings, expected tab.
     */
    public static function student_tab_provider(): array {
        return [
            'default with everything on' => ['', [], 'collection'],
            'default with items off' => ['', ['enable_items' => 0], 'quests'],
            'default with items and quests off' => ['', ['enable_items' => 0, 'enable_quests' => 0], 'chapters'],
            'default with all three off' => [
                '', ['enable_items' => 0, 'enable_quests' => 0, 'enable_rpg' => 0], 'ranking',
            ],
            'default with everything off' => [
                '', ['enable_items' => 0, 'enable_quests' => 0, 'enable_rpg' => 0, 'enable_ranking' => 0], 'history',
            ],
            'shop with items off' => ['shop', ['enable_items' => 0], 'quests'],
            'quests with quests off' => ['quests', ['enable_quests' => 0], 'collection'],
            'chapters with rpg off' => ['chapters', ['enable_rpg' => 0], 'collection'],
            'ranking with ranking off' => ['ranking', ['enable_ranking' => 0], 'collection'],
            'a tab that is on is kept' => ['shop', ['enable_quests' => 0], 'shop'],
            'tabs of no feature are kept' => ['rules', ['enable_items' => 0], 'rules'],
            'the privacy toggle passes through' => ['toggle_ranking_pref', ['enable_ranking' => 0], 'toggle_ranking_pref'],
        ];
    }

    /**
     * The student area never lands on, or shows, the tab of a feature the teacher turned off.
     *
     * @dataProvider student_tab_provider
     * @param string $requested The tab asked for.
     * @param array $settings Block settings.
     * @param string $expected The tab that must be shown.
     */
    public function test_resolve_student_tab(string $requested, array $settings, string $expected): void {
        $this->assertSame($expected, utils::resolve_student_tab($requested, (object) $settings));
    }

    /**
     * A setting that was never saved counts as on; 0 and the string 0 turn it off.
     */
    public function test_config_feature_enabled(): void {
        $this->assertTrue(utils::config_feature_enabled(new \stdClass(), 'items'));
        $this->assertTrue(utils::config_feature_enabled((object) ['enable_items' => 1], 'items'));
        $this->assertFalse(utils::config_feature_enabled((object) ['enable_items' => 0], 'items'));
        $this->assertFalse(utils::config_feature_enabled((object) ['enable_quests' => '0'], 'quests'));
        $this->assertTrue(utils::config_feature_enabled((object) ['enable_items' => 0], 'quests'));
    }

    /**
     * The instance-level check reads the saved block settings.
     */
    public function test_require_feature_reads_the_block_instance(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $instanceid = (int) $DB->insert_record('block_instances', (object) [
            'blockname' => 'playerhud', 'parentcontextid' => \context_course::instance($course->id)->id,
            'showinsubcontexts' => 0, 'pagetypepattern' => 'course-view-*', 'defaultregion' => 'side-pre',
            'defaultweight' => 0, 'configdata' => base64_encode(serialize((object) ['enable_rpg' => 0])),
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        utils::require_feature($instanceid, 'items');
        $this->assertFalse(utils::is_feature_enabled($instanceid, 'rpg'));
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('error_feature_disabled', 'block_playerhud'));
        utils::require_feature($instanceid, 'rpg');
    }

    /**
     * A scene keeps an illustration: the image tag survives with its source, text alternative
     * and size.
     */
    public function test_sanitize_scene_content_keeps_an_image(): void {
        $html = '<p>The gate.</p><p><img src="https://example.com/draftfile.php/5/user/draft/9/gate.png" '
            . 'alt="An old gate" width="300" height="200"></p>';

        $clean = utils::sanitize_scene_content($html);

        $this->assertStringContainsString('src="https://example.com/draftfile.php/5/user/draft/9/gate.png"', $clean);
        $this->assertStringContainsString('alt="An old gate"', $clean);
        $this->assertStringContainsString('width="300"', $clean);
        $this->assertStringContainsString('height="200"', $clean);
    }

    /**
     * An image cannot carry script: event handlers and javascript: sources are removed, and an
     * image inlined as data: is dropped instead of being stored inside the scene text.
     */
    public function test_sanitize_scene_content_removes_unsafe_images(): void {
        $clean = utils::sanitize_scene_content(
            '<img src="https://example.com/a.png" alt="a" onerror="alert(1)">'
            . '<img src="javascript:alert(2)" alt="b">'
            . '<img src="data:image/png;base64,iVBORw0KGgo=" alt="c">'
        );

        $this->assertStringNotContainsString('onerror', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringNotContainsString('data:', $clean);
        $this->assertStringContainsString('alt="a"', $clean);
    }

    /**
     * Allowing images does not reopen the pasted modal skeleton: scenes still lose div and class.
     */
    public function test_sanitize_scene_content_strips_pasted_modal_skeleton(): void {
        $clean = utils::sanitize_scene_content(
            '<div class="modal fade show"><div class="modal-content"><p>Scene text</p></div></div>'
        );

        $this->assertStringNotContainsString('<div', $clean);
        $this->assertStringNotContainsString('modal', $clean);
        $this->assertStringContainsString('Scene text', $clean);
    }

    /**
     * Images stay a scene-only feature: item, quest and class descriptions keep dropping them.
     */
    public function test_sanitize_rich_description_still_drops_images(): void {
        $clean = utils::sanitize_rich_description('<p>Item</p><img src="https://example.com/a.png" alt="a">');

        $this->assertStringNotContainsString('<img', $clean);
        $this->assertStringContainsString('Item', $clean);
    }

    /**
     * The generic provider labels are translated, including the ones older log rows hold; a brand name is
     * shown as it is.
     */
    public function test_provider_label(): void {
        $this->assertSame(get_string('ai_provider_coreai', 'block_playerhud'), utils::provider_label('Moodle AI'));
        $this->assertSame(get_string('ai_provider_custom', 'block_playerhud'), utils::provider_label('Custom AI'));
        $this->assertSame(get_string('ai_provider_unknown', 'block_playerhud'), utils::provider_label('Unknown'));
        $this->assertSame(get_string('ai_provider_unknown', 'block_playerhud'), utils::provider_label(''));
        $this->assertSame(get_string('ai_provider_assistant', 'block_playerhud'), utils::provider_label('assistant'));
        $this->assertSame('Gemini', utils::provider_label('Gemini'));
        $this->assertSame('Groq', utils::provider_label('Groq'));
    }

    /**
     * A name that fits its column is kept as stored; a longer one is cut as plain text, never through a multilang tag.
     */
    public function test_fit_name_keeps_names_within_the_column(): void {
        $fits = '<b>' . str_repeat('é', 248) . '</b>';
        $this->assertSame(255, \core_text::strlen($fits));
        $this->assertSame($fits, utils::fit_name($fits));

        $this->assertSame(str_repeat('é', 255), utils::fit_name(str_repeat('é', 256)));
        $this->assertSame(str_repeat('é', 250), utils::fit_name('<b>' . str_repeat('é', 250) . '</b>'));
    }
}
