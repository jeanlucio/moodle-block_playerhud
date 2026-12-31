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
 * Tests for the quests tab management save path.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\output\manage;

use advanced_testcase;
use block_playerhud\quest;
use stdClass;

/**
 * Regression coverage for the description-sanitization fix in tab_quests::process(): the raw
 * HTML submitted through the quest editing form must be sanitized before it reaches the database,
 * the same way item descriptions are (see utils_test.php for the pure sanitize_rich_description()
 * coverage). These tests exercise the real save path — a simulated form POST — rather than the
 * helper function in isolation, to prove the two are actually wired together.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\output\manage\tab_quests
 */
final class tab_quests_test extends advanced_testcase {
    /** @var stdClass The shared course. */
    private stdClass $course;

    /** @var int Block instance ID. */
    private int $instanceid;

    /**
     * Create a fresh course, block instance and a clean request state for each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $_POST = [];
        $_GET  = [];

        $this->course     = $this->getDataGenerator()->create_course();
        $this->instanceid = $this->make_instance();
        $this->setAdminUser();

        global $PAGE;
        $PAGE->set_url('/blocks/playerhud/manage.php', ['id' => $this->course->id]);
        $PAGE->set_context(\context_course::instance($this->course->id));
    }

    /**
     * Leave no request state behind for the next test.
     */
    protected function tearDown(): void {
        $_POST = [];
        $_GET  = [];
        parent::tearDown();
    }

    /**
     * Creates a PlayerHUD block instance on the shared course.
     *
     * @return int The new block instance ID.
     */
    private function make_instance(): int {
        global $DB;

        $coursecontext = \context_course::instance($this->course->id);

        return (int) $DB->insert_record('block_instances', (object) [
            'blockname'         => 'playerhud',
            'parentcontextid'   => $coursecontext->id,
            'showinsubcontexts' => 0,
            'pagetypepattern'   => 'course-view-*',
            'defaultregion'     => 'side-pre',
            'defaultweight'     => 0,
            'configdata'        => base64_encode(serialize(new stdClass())),
            'timecreated'       => time(),
            'timemodified'      => time(),
        ]);
    }

    /**
     * The teacher's list keeps every quest but tells which ones students cannot see, and why.
     */
    public function test_display_marks_quests_hidden_from_students(): void {
        global $DB;

        $disabled = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Sleeping Gem', 'xp' => 0, 'image' => '',
            'description' => '', 'enabled' => 0, 'secret' => 0, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $base = [
            'blockinstanceid' => $this->instanceid, 'description' => '', 'requirement' => '1', 'reward_xp' => 5,
            'reward_itemqty' => 1, 'required_class_id' => '0', 'image_todo' => '', 'image_done' => '', 'enabled' => 1,
            'timecreated' => time(), 'timemodified' => time(),
        ];
        $DB->insert_record('block_playerhud_quests', (object) ($base + [
            'name' => 'Needs gem', 'type' => \block_playerhud\quest::TYPE_SPECIFIC_ITEM,
            'req_itemid' => $disabled, 'reward_itemid' => 0,
        ]));
        $DB->insert_record('block_playerhud_quests', (object) ($base + [
            'name' => 'Gives gem', 'type' => \block_playerhud\quest::TYPE_XP_TOTAL,
            'req_itemid' => 0, 'reward_itemid' => $disabled,
        ]));
        $DB->insert_record('block_playerhud_quests', (object) ($base + [
            'name' => 'Plain', 'type' => \block_playerhud\quest::TYPE_XP_TOTAL,
            'req_itemid' => 0, 'reward_itemid' => 0,
        ]));

        $html = (new tab_quests($this->instanceid, $this->course->id))->display();

        $this->assertStringContainsString('Needs gem', $html);
        $this->assertStringContainsString('Gives gem', $html);
        $this->assertStringContainsString('Plain', $html);
        $this->assertSame(1, substr_count($html, get_string('quest_hidden_item_requirement', 'block_playerhud')));
        $this->assertSame(1, substr_count($html, get_string('quest_hidden_item_reward', 'block_playerhud')));
    }

    /**
     * Sorting by type follows the type names the teacher reads, not the numbers stored for them.
     */
    public function test_display_sorts_by_the_name_of_the_type(): void {
        global $DB;

        $base = [
            'blockinstanceid' => $this->instanceid, 'description' => '', 'requirement' => '1', 'reward_xp' => 5,
            'reward_itemid' => 0, 'req_itemid' => 0, 'reward_itemqty' => 1, 'required_class_id' => '0',
            'image_todo' => '', 'image_done' => '', 'enabled' => 1, 'timecreated' => time(), 'timemodified' => time(),
        ];
        $quests = [
            'Quest of a level' => quest::TYPE_LEVEL,
            'Quest of the XP' => quest::TYPE_XP_TOTAL,
            'Quest of the shop' => quest::TYPE_TRADES,
        ];
        foreach ($quests as $name => $type) {
            $DB->insert_record('block_playerhud_quests', (object) ($base + ['name' => $name, 'type' => $type]));
        }

        $html = (new tab_quests($this->instanceid, $this->course->id, 'type', 'ASC'))->display();

        // Accumulate Total XP, Merchant (Shop Trades), Reach Level.
        $positions = array_map(
            static fn(string $name): int => (int) strpos($html, $name),
            ['Quest of the XP', 'Quest of the shop', 'Quest of a level']
        );
        $sorted = $positions;
        sort($sorted);
        $this->assertGreaterThan(0, $positions[0]);
        $this->assertSame($sorted, $positions, 'Sorted by the name of the type.');
    }

    /**
     * The claims column counts each quest's own completions, ignores another instance's quest log,
     * and sorting by it orders the quests by that count.
     */
    public function test_display_counts_claims_per_quest_of_this_instance(): void {
        global $DB;

        $base = [
            'description' => '', 'type' => quest::TYPE_XP_TOTAL, 'requirement' => '100', 'reward_xp' => 5,
            'reward_itemid' => 0, 'req_itemid' => 0, 'reward_itemqty' => 1, 'required_class_id' => '0',
            'image_todo' => '', 'image_done' => '', 'enabled' => 1, 'timecreated' => time(), 'timemodified' => time(),
        ];
        $claims = ['Quest one claim' => 1, 'Quest three claims' => 3, 'Quest no claims' => 0];
        $otherinstance = $this->make_instance();
        $claims += ['Quest elsewhere' => 5];
        foreach ($claims as $name => $count) {
            $instanceid = $name === 'Quest elsewhere' ? $otherinstance : $this->instanceid;
            $questid = $DB->insert_record('block_playerhud_quests', (object) ($base + [
                'blockinstanceid' => $instanceid, 'name' => $name,
            ]));
            for ($userid = 1; $userid <= $count; $userid++) {
                $DB->insert_record('block_playerhud_quest_log', (object) [
                    'questid' => $questid, 'userid' => 100 + $userid, 'timecreated' => time(), 'xpawarded' => 5,
                ]);
            }
        }

        $html = (new tab_quests($this->instanceid, $this->course->id, 'claims', 'DESC'))->display();

        $this->assertStringNotContainsString('Quest elsewhere', $html);
        $positions = array_map(
            static fn(string $name): int => (int) strpos($html, $name),
            ['Quest three claims', 'Quest one claim', 'Quest no claims']
        );
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'Sorted by claims, most first.');
        preg_match_all('/text-center">\s*<span class="badge bg-light text-dark border">(\d+)<\/span>/', $html, $matches);
        $this->assertSame(['3', '1', '0'], $matches[1]);
    }

    /**
     * Builds a minimal valid POST payload for creating a level-type quest (no type-specific
     * required fields), with the given description HTML.
     *
     * @param string $descriptionhtml Raw HTML for the description editor field.
     * @return array The $_POST payload.
     */
    private function quest_post(string $descriptionhtml): array {
        $formidentifier = str_replace('\\', '_', \block_playerhud\form\edit_quest_form::class);

        return [
            'name'                      => 'Sanitization Quest',
            'description'               => ['text' => $descriptionhtml, 'format' => FORMAT_HTML],
            'type'                      => (string) \block_playerhud\quest::TYPE_LEVEL,
            'target_value'              => 1,
            'req_itemid'                => 0,
            'req_tradeid'               => 0,
            'activity_cmid'             => 0,
            'chapter_id'                => 0,
            'reward_xp'                 => 0,
            'reward_itemid'             => 0,
            'image_todo'                => '🎯',
            'image_done'                => '🏅',
            'enabled'                   => 1,
            'required_class_id'         => '0',
            'questid'                   => 0,
            'instanceid'                => $this->instanceid,
            'courseid'                  => $this->course->id,
            'sesskey'                   => sesskey(),
            '_qf__' . $formidentifier   => 1,
        ];
    }

    /**
     * Runs process() and asserts it ends in the expected post-save redirect.
     */
    private function submit_and_expect_redirect(): void {
        $tab = new tab_quests($this->instanceid, $this->course->id);
        try {
            $tab->process();
            $this->fail('Expected the save to end in a redirect.');
        } catch (\moodle_exception $e) {
            $this->assertSame('redirecterrordetected', $e->errorcode);
        }
    }

    /**
     * Regression test for the production incident that also affected items: pasting the visible
     * text of an already-open modal into the quest description field drags along its DOM
     * skeleton. The stored description must come out with only the real text, no nested
     * <div class="modal">...</div> structure and no leftover yui_* ids.
     */
    public function test_process_sanitizes_pasted_modal_skeleton_in_description(): void {
        global $DB;

        $poisoned = '<div id="ph-item-modal-view" class="modal fade ph-modal-zindex ph-item-modal show">'
            . '<div id="yui_3_18_1_1_1786538342166_237" class="modal-content border-0 shadow-lg">'
            . '<div id="phModalDescView" class="text-muted text-break mb-3">'
            . '<p id="yui_3_18_1_1_1786538342166_242">Reune tres pergaminhos perdidos na masmorra.</p>'
            . '</div></div></div>';

        $_GET  = ['action' => 'add'];
        $_POST = $this->quest_post($poisoned);

        $this->submit_and_expect_redirect();

        $quest = $DB->get_record('block_playerhud_quests', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $this->assertStringNotContainsString('<div', $quest->description);
        $this->assertStringNotContainsString('modal', $quest->description);
        $this->assertStringNotContainsString('yui_3_18_1_1', $quest->description);
        $this->assertStringContainsString('Reune tres pergaminhos perdidos na masmorra.', $quest->description);
    }

    /**
     * Ordinary WYSIWYG formatting must survive the save path unchanged — the sanitizer must not
     * regress legitimate quest descriptions.
     */
    public function test_process_preserves_basic_formatting_in_description(): void {
        global $DB;

        $html = '<p>Defeat the <strong>dungeon boss</strong> to earn <em>bonus XP</em>.</p>';

        $_GET  = ['action' => 'add'];
        $_POST = $this->quest_post($html);

        $this->submit_and_expect_redirect();

        $quest = $DB->get_record('block_playerhud_quests', ['blockinstanceid' => $this->instanceid], '*', MUST_EXIST);
        $this->assertStringContainsString('<strong>dungeon boss</strong>', $quest->description);
        $this->assertStringContainsString('<em>bonus XP</em>', $quest->description);
    }

    /**
     * Regression test for the security-audit finding: item names feeding the reward-item select
     * must be escaped via format_string() before reaching the moodleform, since the core select
     * template renders option text with the unescaped {{{text}}} triple-mustache.
     */
    public function test_render_form_escapes_a_malicious_item_name_in_the_reward_select(): void {
        global $DB;

        $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid,
            'name'            => '<script>alert(document.cookie)</script>Malicious Item',
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        $_GET = ['action' => 'add'];

        $tab = new tab_quests($this->instanceid, $this->course->id);
        $tab->process();
        $html = $tab->display();

        $this->assertStringNotContainsString('<script>alert(document.cookie)', $html);
        $this->assertStringContainsString('Malicious Item', $html);
    }

    /**
     * A level quest above the block's maximum level is flagged in the teacher's list, because nobody
     * can complete it; one at or below the maximum, and quests of other types, are not.
     */
    public function test_display_warns_about_a_level_quest_that_can_never_be_completed(): void {
        global $DB;

        $DB->set_field('block_instances', 'configdata', base64_encode(serialize((object) ['max_levels' => 10])), [
            'id' => $this->instanceid,
        ]);
        $base = [
            'blockinstanceid' => $this->instanceid, 'description' => '', 'reward_xp' => 5, 'reward_itemid' => 0,
            'req_itemid' => 0, 'reward_itemqty' => 1, 'required_class_id' => '0', 'image_todo' => '',
            'image_done' => '', 'enabled' => 1, 'timecreated' => time(), 'timemodified' => time(),
        ];
        $cases = [
            ['Too high', quest::TYPE_LEVEL, '25'],
            ['At the cap', quest::TYPE_LEVEL, '10'],
            ['Big xp', quest::TYPE_XP_TOTAL, '25'],
        ];
        foreach ($cases as [$name, $type, $requirement]) {
            $DB->insert_record('block_playerhud_quests', (object) ($base + [
                'name' => $name, 'type' => $type, 'requirement' => $requirement,
            ]));
        }

        $html = (new tab_quests($this->instanceid, $this->course->id))->display();

        $warning = get_string('quest_level_warning', 'block_playerhud', (object) ['required' => 25, 'max' => 10]);
        $this->assertSame(1, substr_count($html, $warning));
    }
    /**
     * An activity quest shows the name of its activity, or that it was removed, never the internal number.
     */
    public function test_display_names_the_activity_of_a_quest(): void {
        global $DB;

        $cmid = (int) $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id, 'name' => 'Read & think',
        ])->cmid;
        foreach (['With activity' => $cmid, 'Without activity' => 0] as $name => $requirement) {
            $DB->insert_record('block_playerhud_quests', (object) [
                'blockinstanceid' => $this->instanceid, 'name' => $name, 'description' => '', 'enabled' => 1,
                'type' => quest::TYPE_ACTIVITY, 'requirement' => (string) $requirement,
                'timecreated' => time(), 'timemodified' => time(),
            ]);
        }

        $html = (new tab_quests($this->instanceid, (int) $this->course->id))->display();

        $label = get_string('quest_type_activity', 'block_playerhud') . ' = ';
        $this->assertStringContainsString($label . 'Read &amp; think<', $html);
        $this->assertStringContainsString($label . get_string('quest_status_removed', 'block_playerhud') . '<', $html);
        $this->assertStringNotContainsString($label . $cmid, $html);
    }

    /**
     * What can happen to the activity of a saved quest, and whether the quest can still be saved with it.
     *
     * @return array[] The change, and whether the form keeps the activity.
     */
    public static function activity_change_provider(): array {
        return [
            'hidden' => ['hide', true],
            'completion turned off' => ['nocompletion', true],
            'deleted' => ['delete', false],
        ];
    }

    /**
     * A quest whose activity is no longer offered opens with it selected and can be saved for another reason. Only an
     * activity that is gone must be replaced, since nobody could complete the quest.
     *
     * @dataProvider activity_change_provider
     * @param string $change What happened to the activity.
     * @param bool $kept Whether the form keeps the activity.
     */
    public function test_editing_a_quest_keeps_an_activity_no_longer_offered(string $change, bool $kept): void {
        global $CFG, $DB;

        $CFG->enablecompletion = 1;
        $DB->set_field('course', 'enablecompletion', 1, ['id' => $this->course->id]);
        $cmid = (int) $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id, 'name' => 'Week one', 'completion' => COMPLETION_TRACKING_MANUAL,
        ])->cmid;
        $questid = (int) $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Old name', 'description' => '', 'enabled' => 1,
            'type' => quest::TYPE_ACTIVITY, 'requirement' => (string) $cmid, 'image_todo' => '', 'image_done' => '',
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        if ($change === 'delete') {
            // The global function is deprecated since Moodle 5.2, and its replacement does not exist before.
            $actions = \core_courseformat\formatactions::cm($this->course->id);
            method_exists($actions, 'delete') ? $actions->delete($cmid) : course_delete_module($cmid);
        } else {
            $DB->set_field('course_modules', $change === 'hide' ? 'visible' : 'completion', 0, ['id' => $cmid]);
        }
        rebuild_course_cache($this->course->id, true);

        $_GET = ['action' => 'edit', 'questid' => $questid];
        $tab = new tab_quests($this->instanceid, (int) $this->course->id);
        $tab->process();
        $html = $tab->display();

        $label = 'Week one (' . get_string('modulename', 'mod_page') . ')';
        $option = get_string('quest_activity_unavailable', 'block_playerhud', $label);
        $pattern = '~<option value="' . $cmid . '"\s+selected[^>]*>\s*' . preg_quote($option, '~') . '~';
        $this->assertSame($kept ? 1 : 0, preg_match($pattern, $html));

        $_POST = array_merge($this->quest_post(''), [
            'name' => 'New name', 'type' => (string) quest::TYPE_ACTIVITY, 'activity_cmid' => $cmid, 'questid' => $questid,
        ]);
        if ($kept) {
            $this->submit_and_expect_redirect();
        } else {
            (new tab_quests($this->instanceid, (int) $this->course->id))->process();
        }

        $saved = $DB->get_record('block_playerhud_quests', ['id' => $questid]);
        $this->assertSame($kept ? 'New name' : 'Old name', $saved->name);
        $this->assertSame((string) $cmid, $saved->requirement);
    }

    /**
     * An activity that is no longer offered is not listed in the form of another quest.
     */
    public function test_a_new_quest_does_not_offer_a_hidden_activity(): void {
        global $CFG, $DB;

        $CFG->enablecompletion = 1;
        $DB->set_field('course', 'enablecompletion', 1, ['id' => $this->course->id]);
        $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id, 'name' => 'Week one', 'visible' => 0,
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);

        $_GET = ['action' => 'add'];
        $tab = new tab_quests($this->instanceid, (int) $this->course->id);
        $tab->process();

        $this->assertStringNotContainsString('Week one', $tab->display());
    }

    /**
     * A block created by a script or another plugin may have no configuration at all, not even an empty one.
     */
    public function test_display_accepts_a_block_with_null_configuration(): void {
        global $DB;

        $DB->set_field('block_instances', 'configdata', null, ['id' => $this->instanceid]);

        $warnings = [];
        set_error_handler(function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        try {
            (new tab_quests($this->instanceid, (int) $this->course->id))->display();
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
    }
}
