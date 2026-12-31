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
 * Tests for the controller entry points reached directly by a page request.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\controller;

use advanced_testcase;
use stdClass;

/**
 * Covers the HTTP-facing halves of the management controllers — the parts that read request
 * parameters, enforce sesskey/capability, mutate data and then redirect, plus the render path
 * that turns the result into a page.
 *
 * These methods run under the real request lifecycle rather than being handed clean arguments,
 * so they are exercised here by populating the superglobals the way a browser would. A
 * `redirect()` raises `redirecterrordetected` under CLI (which PHPUnit always is), so the
 * post-conditions are asserted after catching that exception — the mutation always happens
 * before the redirect in these controllers.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\controller\drops
 * @covers     \block_playerhud\controller\scenes
 * @covers     \block_playerhud\controller\collect
 * @covers     \block_playerhud\controller\classes
 * @covers     \block_playerhud\controller\trades
 * @covers     \block_playerhud\controller\chapters
 */
final class manage_entry_points_test extends advanced_testcase {
    /** @var stdClass The shared course. */
    private stdClass $course;

    /** @var int The shared block instance ID. */
    private int $instanceid;

    /**
     * Start every test from a clean request state with a course and block instance in place.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $_POST = [];
        $_GET  = [];

        $this->course     = $this->getDataGenerator()->create_course();
        $this->instanceid = $this->make_instance($this->course);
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
     * Creates a PlayerHUD block instance on the given course.
     *
     * @param stdClass $course The owning course.
     * @return int The new block instance ID.
     */
    private function make_instance(stdClass $course): int {
        global $DB;

        $coursecontext = \context_course::instance($course->id);

        return (int) $DB->insert_record('block_instances', (object) [
            'blockname'         => 'playerhud',
            'parentcontextid'   => $coursecontext->id,
            'showinsubcontexts' => 0,
            'pagetypepattern'   => 'course-view-*',
            'subpagepattern'    => null,
            'defaultregion'     => 'side-pre',
            'defaultweight'     => 0,
            'configdata'        => base64_encode(serialize(new stdClass())),
            'timecreated'       => time(),
            'timemodified'      => time(),
        ]);
    }

    /**
     * Creates an item owned by a block instance.
     *
     * @param int $instanceid Owning block instance ID.
     * @param string $name Item name.
     * @param int $xp XP the item is worth.
     * @return int The new item ID.
     */
    private function make_item(int $instanceid, string $name = 'Item', int $xp = 0): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => $name,
            'xp'              => $xp,
            'enabled'         => 1,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Returns the code of a drop, as its shortcode carries it.
     *
     * @param int $dropid Drop ID.
     * @return string
     */
    private function drop_code(int $dropid): string {
        global $DB;

        return (string) $DB->get_field('block_playerhud_drops', 'code', ['id' => $dropid]);
    }

    /**
     * Creates a drop for an item.
     *
     * @param int $instanceid Owning block instance ID.
     * @param int $itemid Item the drop belongs to.
     * @param string $name Drop name.
     * @param int $maxusage Collection limit (0 = infinite).
     * @return int The new drop ID.
     */
    private function make_drop(int $instanceid, int $itemid, string $name = 'Spot', int $maxusage = 1): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $instanceid,
            'itemid'          => $itemid,
            'name'            => $name,
            'maxusage'        => $maxusage,
            'respawntime'     => 0,
            'code'            => \block_playerhud\utils::generate_drop_code($instanceid),
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Creates a story chapter.
     *
     * @param int $instanceid Owning block instance ID.
     * @return int The new chapter ID.
     */
    private function make_chapter(int $instanceid): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_chapters', (object) [
            'blockinstanceid' => $instanceid,
            'title'           => 'Chapter',
            'intro_text'      => '',
            'unlock_date'     => 0,
            'required_level'  => 0,
            'sortorder'       => 1,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Creates a story node with one choice hanging off it.
     *
     * @param int $chapterid Owning chapter ID.
     * @param string $content Node text.
     * @return array{0: int, 1: int} The node ID and its choice ID.
     */
    private function make_node_with_choice(int $chapterid, string $content = 'A crossroads'): array {
        global $DB;

        $nodeid = (int) $DB->insert_record('block_playerhud_story_nodes', (object) [
            'chapterid'    => $chapterid,
            'content'      => $content,
            'is_start'     => 1,
            'timecreated'  => time(),
            'timemodified' => time(),
        ]);
        $choiceid = (int) $DB->insert_record('block_playerhud_choices', (object) [
            'nodeid'        => $nodeid,
            'text'          => 'Go left',
            'next_nodeid'   => 0,
            'req_class_id'  => 0,
            'req_karma_min' => 0,
            'karma_delta'   => 0,
            'set_class_id'  => 0,
            'cost_itemid'   => 0,
            'cost_item_qty' => 1,
            'timecreated'   => time(),
            'timemodified'  => time(),
        ]);

        return [$nodeid, $choiceid];
    }

    /**
     * Enrols a fresh student in the shared course and logs them in.
     *
     * @return stdClass The student user record.
     */
    private function login_as_student(): stdClass {
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $this->setUser($student);

        return $student;
    }

    /**
     * Asserts the user received nothing, in either storage generation of the item engine.
     *
     * Collection grants through the stack ledger (block_playerhud_stack and its log), and the
     * legacy inventory table is no longer written by it, so checking the inventory alone passes
     * whether or not the item was granted.
     *
     * @param int $userid The user.
     * @return void
     */
    private function assert_nothing_granted(int $userid): void {
        global $DB;

        $this->assertSame(0, $DB->count_records('block_playerhud_inventory', ['userid' => $userid]));
        $this->assertSame(0, $DB->count_records('block_playerhud_stack', ['userid' => $userid]));
        $this->assertSame(0, $DB->count_records('block_playerhud_stack_log', ['userid' => $userid]));
    }

    /**
     * Runs a controller callable that is expected to end in a redirect, and asserts it did.
     *
     * @param callable $action The controller call to run.
     */
    private function assert_redirects(callable $action): void {
        try {
            $action();
            $this->fail('Expected the controller to end in a redirect.');
        } catch (\moodle_exception $e) {
            $this->assertSame('redirecterrordetected', $e->errorcode);
        }
    }

    // Drops — delete and bulk-delete actions.

    /**
     * The delete action removes the drop before redirecting back to the listing.
     */
    public function test_drops_delete_action_removes_the_drop(): void {
        global $DB;

        $this->setAdminUser();
        $itemid = $this->make_item($this->instanceid);
        $dropid = $this->make_drop($this->instanceid, $itemid);

        $_POST = [
            'instanceid' => $this->instanceid,
            'id'         => $this->course->id,
            'itemid'     => $itemid,
            'action'     => 'delete',
            'dropid'     => $dropid,
            'sesskey'    => sesskey(),
        ];

        $this->assert_redirects(fn() => (new drops())->view_manage_page());

        $this->assertFalse($DB->record_exists('block_playerhud_drops', ['id' => $dropid]));
    }

    /**
     * A drop id belonging to another block instance is never deleted, even though the caller
     * holds the manage capability on their own instance — the id is filtered through its own
     * item's blockinstanceid, not trusted as given.
     */
    public function test_drops_delete_action_ignores_a_foreign_instance_drop(): void {
        global $DB;

        $this->setAdminUser();
        $othercourse   = $this->getDataGenerator()->create_course();
        $otherinstance = $this->make_instance($othercourse);
        $otheritem     = $this->make_item($otherinstance);
        $foreigndrop   = $this->make_drop($otherinstance, $otheritem);

        $ownitem = $this->make_item($this->instanceid);

        $_POST = [
            'instanceid' => $this->instanceid,
            'id'         => $this->course->id,
            'itemid'     => $ownitem,
            'action'     => 'delete',
            'dropid'     => $foreigndrop,
            'sesskey'    => sesskey(),
        ];

        $this->assert_redirects(fn() => (new drops())->view_manage_page());

        $this->assertTrue($DB->record_exists('block_playerhud_drops', ['id' => $foreigndrop]));
    }

    /**
     * The bulk-delete action removes every selected drop that belongs to the instance.
     */
    public function test_drops_bulk_delete_removes_the_selected_drops(): void {
        global $DB;

        $this->setAdminUser();
        $itemid = $this->make_item($this->instanceid);
        $first  = $this->make_drop($this->instanceid, $itemid, 'First');
        $second = $this->make_drop($this->instanceid, $itemid, 'Second');
        $kept   = $this->make_drop($this->instanceid, $itemid, 'Kept');

        $_POST = [
            'instanceid' => $this->instanceid,
            'id'         => $this->course->id,
            'itemid'     => $itemid,
            'action'     => 'bulk_delete',
            'bulk_ids'   => [$first, $second],
            'sesskey'    => sesskey(),
        ];

        $this->assert_redirects(fn() => (new drops())->view_manage_page());

        $this->assertFalse($DB->record_exists('block_playerhud_drops', ['id' => $first]));
        $this->assertFalse($DB->record_exists('block_playerhud_drops', ['id' => $second]));
        $this->assertTrue($DB->record_exists('block_playerhud_drops', ['id' => $kept]));
    }

    /**
     * A wrong sesskey leaves the drop alone: confirm_sesskey() gates the action branch, so the
     * request falls through to a plain listing render instead of deleting anything.
     */
    public function test_drops_delete_action_with_a_wrong_sesskey_deletes_nothing(): void {
        global $DB;

        $this->setAdminUser();
        $itemid = $this->make_item($this->instanceid);
        $dropid = $this->make_drop($this->instanceid, $itemid);

        $_POST = [
            'instanceid' => $this->instanceid,
            'id'         => $this->course->id,
            'itemid'     => $itemid,
            'action'     => 'delete',
            'dropid'     => $dropid,
            'sesskey'    => 'not-the-real-sesskey',
        ];

        (new drops())->view_manage_page();

        $this->assertTrue($DB->record_exists('block_playerhud_drops', ['id' => $dropid]));
    }

    /**
     * A student without block/playerhud:manage cannot reach the drops management page at all.
     */
    public function test_drops_page_requires_the_manage_capability(): void {
        $itemid = $this->make_item($this->instanceid);
        $this->login_as_student();

        $_POST = [
            'instanceid' => $this->instanceid,
            'id'         => $this->course->id,
            'itemid'     => $itemid,
        ];

        $this->expectException(\required_capability_exception::class);
        (new drops())->view_manage_page();
    }

    /**
     * The drops management page rejects an "id" that does not belong to this block instance's
     * own course, even for an otherwise-authorised manager — an unrelated course id must never
     * be accepted for format_text() filtering or any other course-scoped lookup on this page.
     */
    public function test_drops_page_rejects_a_mismatched_courseid(): void {
        $this->setAdminUser();
        $itemid = $this->make_item($this->instanceid);

        $othercourse = $this->getDataGenerator()->create_course();

        $_POST = [
            'instanceid' => $this->instanceid,
            'id'         => $othercourse->id,
            'itemid'     => $itemid,
        ];

        $this->expectException(\moodle_exception::class);
        (new drops())->view_manage_page();
    }

    // Drops — listing render.

    /**
     * The rendered listing shows the instance's own drops and never leaks another instance's.
     */
    public function test_drops_listing_renders_own_drops_only(): void {
        $this->setAdminUser();
        $itemid = $this->make_item($this->instanceid);
        $this->make_drop($this->instanceid, $itemid, 'Library Corner');

        $othercourse   = $this->getDataGenerator()->create_course();
        $otherinstance = $this->make_instance($othercourse);
        $otheritem     = $this->make_item($otherinstance);
        $this->make_drop($otherinstance, $otheritem, 'Foreign Vault');

        $_POST = [
            'instanceid' => $this->instanceid,
            'id'         => $this->course->id,
            'itemid'     => $itemid,
        ];

        $html = (new drops())->view_manage_page();

        $this->assertStringContainsString('Library Corner', $html);
        $this->assertStringNotContainsString('Foreign Vault', $html);
    }

    /**
     * An unknown sort column falls back to the default instead of reaching the query, so a
     * crafted `sort` parameter can never be interpolated into the ORDER BY clause.
     */
    public function test_drops_listing_rejects_an_unknown_sort_column(): void {
        $this->setAdminUser();
        $itemid = $this->make_item($this->instanceid);
        $this->make_drop($this->instanceid, $itemid, 'Sorted Spot');

        $_POST = [
            'instanceid' => $this->instanceid,
            'id'         => $this->course->id,
            'itemid'     => $itemid,
            'sort'       => 'evilcolumn',
            'dir'        => 'nonsense',
        ];

        $html = (new drops())->view_manage_page();

        $this->assertStringContainsString('Sorted Spot', $html);
    }

    // Scenes — delete action.

    /**
     * Deleting a scene removes the node and cascades to the choices hanging off it.
     */
    public function test_scenes_delete_removes_the_node_and_its_choices(): void {
        global $DB;

        $this->setAdminUser();
        $chapterid = $this->make_chapter($this->instanceid);
        [$nodeid, $choiceid] = $this->make_node_with_choice($chapterid);

        $_POST = [
            'courseid'   => $this->course->id,
            'instanceid' => $this->instanceid,
            'chapterid'  => $chapterid,
            'action'     => 'delete_scene',
            'nodeid'     => $nodeid,
            'sesskey'    => sesskey(),
        ];

        $this->assert_redirects(fn() => (new scenes())->view_manage_page());

        $this->assertFalse($DB->record_exists('block_playerhud_story_nodes', ['id' => $nodeid]));
        $this->assertFalse($DB->record_exists('block_playerhud_choices', ['id' => $choiceid]));
    }

    /**
     * A node id from a different chapter is left untouched — the lookup is scoped by chapterid,
     * so a crafted nodeid cannot delete a scene the page is not managing.
     */
    public function test_scenes_delete_ignores_a_node_from_another_chapter(): void {
        global $DB;

        $this->setAdminUser();
        $chapterid      = $this->make_chapter($this->instanceid);
        $otherchapterid = $this->make_chapter($this->instanceid);
        [$foreignnode]  = $this->make_node_with_choice($otherchapterid);

        $_POST = [
            'courseid'   => $this->course->id,
            'instanceid' => $this->instanceid,
            'chapterid'  => $chapterid,
            'action'     => 'delete_scene',
            'nodeid'     => $foreignnode,
            'sesskey'    => sesskey(),
        ];

        $this->assert_redirects(fn() => (new scenes())->view_manage_page());

        $this->assertTrue($DB->record_exists('block_playerhud_story_nodes', ['id' => $foreignnode]));
    }

    /**
     * A chapter belonging to another block instance is rejected outright, before any action.
     */
    public function test_scenes_page_rejects_a_chapter_from_another_instance(): void {
        $this->setAdminUser();
        $othercourse    = $this->getDataGenerator()->create_course();
        $otherinstance  = $this->make_instance($othercourse);
        $foreignchapter = $this->make_chapter($otherinstance);

        $_POST = [
            'courseid'   => $this->course->id,
            'instanceid' => $this->instanceid,
            'chapterid'  => $foreignchapter,
        ];

        $this->expectException(\dml_missing_record_exception::class);
        (new scenes())->view_manage_page();
    }

    /**
     * A student without block/playerhud:manage cannot reach the scenes management page.
     */
    public function test_scenes_page_requires_the_manage_capability(): void {
        $chapterid = $this->make_chapter($this->instanceid);
        $this->login_as_student();

        $_POST = [
            'courseid'   => $this->course->id,
            'instanceid' => $this->instanceid,
            'chapterid'  => $chapterid,
        ];

        $this->expectException(\required_capability_exception::class);
        (new scenes())->view_manage_page();
    }

    /**
     * Someone who may not manage the block gets the same answer for a chapter that does not exist as for one that
     * does: the chapter is looked up only after the access checks.
     *
     * @dataProvider scenes_page_provider
     * @param string $method Controller method behind the page.
     */
    public function test_scenes_pages_check_access_before_looking_up_the_chapter(string $method): void {
        $chapterid = $this->make_chapter($this->instanceid);
        $this->login_as_student();

        $_POST = [
            'courseid'   => $this->course->id,
            'instanceid' => $this->instanceid,
            'chapterid'  => $chapterid + 1000,
        ];

        $this->expectException(\required_capability_exception::class);
        (new scenes())->$method();
    }

    /**
     * The pages of the scenes controller.
     *
     * @return array[] Controller method behind each page.
     */
    public static function scenes_page_provider(): array {
        return [
            'list of scenes' => ['view_manage_page'],
            'scene editor'   => ['handle_edit_form'],
        ];
    }

    /**
     * A scene that does not pass validation comes back with every choice as it was typed, including the slots added
     * in the same visit, and changes nothing that was saved.
     */
    public function test_scenes_edit_form_keeps_the_typed_choices_when_validation_fails(): void {
        global $DB;

        $this->setAdminUser();
        $chapterid = $this->make_chapter($this->instanceid);
        [$nodeid] = $this->make_node_with_choice($chapterid);
        $before = $DB->get_records('block_playerhud_choices', ['nodeid' => $nodeid]);

        $formidentifier = str_replace('\\', '_', \block_playerhud\form\edit_scene_form::class);
        $_POST = [
            'courseid'                => $this->course->id,
            'instanceid'              => $this->instanceid,
            'chapterid'               => $chapterid,
            'nodeid'                  => $nodeid,
            'content_editor'          => ['text' => '', 'format' => FORMAT_HTML],
            'is_start'                => 1,
            'repeats'                 => 5,
            'choice_text_0'           => 'Typed over the saved one',
            'choice_text_4'           => 'Typed in an added slot',
            'choice_karma_4'          => 37,
            'sesskey'                 => sesskey(),
            '_qf__' . $formidentifier => 1,
        ];

        $html = (new scenes())->handle_edit_form();

        $this->assertStringContainsString('Typed over the saved one', $html);
        $this->assertStringContainsString('Typed in an added slot', $html);
        $this->assertMatchesRegularExpression('/name="choice_karma_4"[^>]*value="37"/s', $html);
        $this->assertSame(5, preg_match_all('/name="choice_text_\d+"/', $html));
        $this->assertEquals($before, $DB->get_records('block_playerhud_choices', ['nodeid' => $nodeid]));
    }

    /**
     * Regression test for the security-audit DoS finding: 'repeats' is client-supplied and
     * directly drove two unbounded loops (the add_choice_btn re-render branch, reachable via a
     * plain GET with no sesskey, and the real-submission branch) — each iteration reading 8
     * optional_param() values. clamp_repeats() must cap both at MAX_REPEATS regardless of how
     * large the request value is.
     */
    public function test_scenes_clamp_repeats_caps_an_oversized_value(): void {
        $method = new \ReflectionMethod(scenes::class, 'clamp_repeats');
        $method->setAccessible(true);

        $this->assertSame(scenes::MAX_REPEATS, $method->invoke(null, 99999999));
        $this->assertSame(5, $method->invoke(null, 5));
        $this->assertSame(scenes::MAX_REPEATS, $method->invoke(null, scenes::MAX_REPEATS));
    }

    // Scenes — edit form save path.

    /**
     * Regression test mirroring the item-description incident: pasting the visible text of an
     * already-open item modal into a scene's content editor drags along its DOM skeleton. The
     * stored node content must come out as only the real text, with the nested
     * <div class="modal">...</div> structure and its yui_* ids stripped by
     * utils::sanitize_rich_description() before scenes::handle_edit_form() persists it.
     */
    public function test_scenes_edit_form_sanitizes_pasted_modal_skeleton_in_content(): void {
        global $DB;

        $this->setAdminUser();
        $chapterid = $this->make_chapter($this->instanceid);

        $poisoned = '<div id="ph-item-modal-view" class="modal fade ph-modal-zindex ph-item-modal show">'
            . '<div id="yui_3_18_1_1_1786538342166_237" class="modal-content border-0 shadow-lg">'
            . '<div id="phModalDescView" class="text-muted text-break mb-3">'
            . '<p id="yui_3_18_1_1_1786538342166_242">Voce acorda em uma cela escura e umida.</p>'
            . '</div></div></div>';

        $formidentifier = str_replace('\\', '_', \block_playerhud\form\edit_scene_form::class);
        $_POST = [
            'courseid'                => $this->course->id,
            'instanceid'              => $this->instanceid,
            'chapterid'               => $chapterid,
            'nodeid'                  => 0,
            'content_editor'          => ['text' => $poisoned, 'format' => FORMAT_HTML],
            'is_start'                => 1,
            'sesskey'                 => sesskey(),
            '_qf__' . $formidentifier => 1,
        ];

        $this->assert_redirects(fn() => (new scenes())->handle_edit_form());

        $node = $DB->get_record('block_playerhud_story_nodes', ['chapterid' => $chapterid], '*', MUST_EXIST);
        $this->assertStringNotContainsString('<div', $node->content);
        $this->assertStringNotContainsString('modal', $node->content);
        $this->assertStringNotContainsString('yui_3_18_1_1', $node->content);
        $this->assertStringContainsString('Voce acorda em uma cela escura e umida.', $node->content);
    }

    /**
     * Ordinary WYSIWYG formatting must survive the save path unchanged.
     */
    public function test_scenes_edit_form_preserves_basic_formatting_in_content(): void {
        global $DB;

        $this->setAdminUser();
        $chapterid = $this->make_chapter($this->instanceid);
        $html = '<p>The door creaks open to reveal a <strong>hidden passage</strong>.</p>';

        $formidentifier = str_replace('\\', '_', \block_playerhud\form\edit_scene_form::class);
        $_POST = [
            'courseid'                => $this->course->id,
            'instanceid'              => $this->instanceid,
            'chapterid'               => $chapterid,
            'nodeid'                  => 0,
            'content_editor'          => ['text' => $html, 'format' => FORMAT_HTML],
            'is_start'                => 1,
            'sesskey'                 => sesskey(),
            '_qf__' . $formidentifier => 1,
        ];

        $this->assert_redirects(fn() => (new scenes())->handle_edit_form());

        $node = $DB->get_record('block_playerhud_story_nodes', ['chapterid' => $chapterid], '*', MUST_EXIST);
        $this->assertStringContainsString('<strong>hidden passage</strong>', $node->content);
    }

    /**
     * Saving a scene with an oversized choice text keeps it within the column instead of failing
     * the insert, and the scene is saved with the choice.
     */
    public function test_scenes_edit_form_cuts_an_oversized_choice_text(): void {
        global $DB;

        $this->setAdminUser();
        $chapterid = $this->make_chapter($this->instanceid);
        [$nodeid] = $this->make_node_with_choice($chapterid);

        $formidentifier = str_replace('\\', '_', \block_playerhud\form\edit_scene_form::class);
        $_POST = [
            'courseid'                => $this->course->id,
            'instanceid'              => $this->instanceid,
            'chapterid'               => $chapterid,
            'nodeid'                  => $nodeid,
            'content_editor'          => ['text' => '<p>Scene</p>', 'format' => FORMAT_HTML],
            'is_start'                => 1,
            'repeats'                 => 1,
            'choice_text_0'           => str_repeat('ê', 300),
            'sesskey'                 => sesskey(),
            '_qf__' . $formidentifier => 1,
        ];

        $this->assert_redirects(fn() => (new scenes())->handle_edit_form());

        $choices = $DB->get_records('block_playerhud_choices', ['nodeid' => $nodeid]);
        $this->assertCount(1, $choices);
        $this->assertSame(255, \core_text::strlen(reset($choices)->text));
    }

    /**
     * A failure while the new choices are written leaves the scene with the choices it had: the
     * old ones used to be deleted first, with nothing to bring them back.
     */
    public function test_scenes_edit_form_keeps_the_old_choices_when_saving_fails(): void {
        global $DB;
        $this->preventResetByRollback();

        $this->setAdminUser();
        $chapterid = $this->make_chapter($this->instanceid);
        [$nodeid, $choiceid] = $this->make_node_with_choice($chapterid);

        $formidentifier = str_replace('\\', '_', \block_playerhud\form\edit_scene_form::class);
        $_POST = [
            'courseid'                => $this->course->id,
            'instanceid'              => $this->instanceid,
            'chapterid'               => $chapterid,
            'nodeid'                  => $nodeid,
            'content_editor'          => ['text' => '<p>Changed</p>', 'format' => FORMAT_HTML],
            'is_start'                => 1,
            'repeats'                 => 1,
            'choice_text_0'           => 'New choice',
            'sesskey'                 => sesskey(),
            '_qf__' . $formidentifier => 1,
        ];

        // The old choices are deleted before save_choices() runs; making it fail stands in for
        // an insert that the database refuses.
        $failing = new class extends scenes {
            #[\Override]
            public function save_choices(int $nodeid, int $chapterid, int $instanceid, array $submittedchoices): void {
                throw new \dml_write_exception('simulated insert failure');
            }
        };

        try {
            $failing->handle_edit_form();
            $this->fail('Expected the save to fail.');
        } catch (\dml_write_exception $e) {
            $this->assertStringContainsString('simulated insert failure', $e->getMessage());
        }

        $this->assertTrue($DB->record_exists('block_playerhud_choices', ['id' => $choiceid]));
        $this->assertStringNotContainsString(
            'Changed',
            $DB->get_field('block_playerhud_story_nodes', 'content', ['id' => $nodeid])
        );
    }

    /**
     * Posts the scene form for a new scene of a chapter.
     *
     * @param int $chapterid The chapter.
     * @param int $start Value of the starting-scene field.
     */
    private function save_new_scene(int $chapterid, int $start): void {
        $formidentifier = str_replace('\\', '_', \block_playerhud\form\edit_scene_form::class);
        $_POST = [
            'courseid'                => $this->course->id,
            'instanceid'              => $this->instanceid,
            'chapterid'               => $chapterid,
            'nodeid'                  => 0,
            'content_editor'          => ['text' => '<p>New opening</p>', 'format' => FORMAT_HTML],
            'is_start'                => $start,
            'sesskey'                 => sesskey(),
            '_qf__' . $formidentifier => 1,
        ];

        $this->assert_redirects(fn() => (new scenes())->handle_edit_form());
    }

    /**
     * Marking a scene as the start takes the mark off the chapter's other scenes, so there is
     * one starting scene; other chapters keep theirs.
     */
    public function test_scenes_edit_form_keeps_a_single_starting_scene(): void {
        global $DB;

        $this->setAdminUser();
        $chapterid = $this->make_chapter($this->instanceid);
        [$oldstart] = $this->make_node_with_choice($chapterid);
        [$foreignstart] = $this->make_node_with_choice($this->make_chapter($this->instanceid));

        $this->save_new_scene($chapterid, 1);

        $starts = $DB->get_fieldset_select(
            'block_playerhud_story_nodes',
            'id',
            'chapterid = ? AND is_start = 1',
            [$chapterid]
        );
        $this->assertCount(1, $starts);
        $this->assertNotEquals($oldstart, $starts[0]);
        $this->assertEquals(1, $DB->get_field('block_playerhud_story_nodes', 'is_start', ['id' => $foreignstart]));
    }

    /**
     * Saving a scene that is not marked as the start leaves the chapter's starting scene alone.
     */
    public function test_scenes_edit_form_without_the_start_mark_keeps_the_existing_start(): void {
        global $DB;

        $this->setAdminUser();
        $chapterid = $this->make_chapter($this->instanceid);
        [$oldstart] = $this->make_node_with_choice($chapterid);

        $this->save_new_scene($chapterid, 0);

        $this->assertEquals(1, $DB->get_field('block_playerhud_story_nodes', 'is_start', ['id' => $oldstart]));
    }

    // Collect — the non-AJAX pickup path.

    /**
     * A student collecting a finite drop gets the item and its XP, then is redirected back to
     * the course.
     */
    public function test_collect_awards_the_item_and_its_xp(): void {
        $itemid = $this->make_item($this->instanceid, 'Rare Gem', 50);
        $dropid = $this->make_drop($this->instanceid, $itemid);
        $student = $this->login_as_student();

        $_POST = [
            'instanceid' => $this->instanceid,
            'dropid'     => $dropid,
            'code'       => $this->drop_code($dropid),
            'courseid'   => $this->course->id,
            'sesskey'    => sesskey(),
        ];

        $this->assert_redirects(fn() => (new collect())->execute());

        $this->assertTrue(\block_playerhud\game::has_item((int) $student->id, $itemid));
        $player = \block_playerhud\game::get_player($this->instanceid, (int) $student->id);
        $this->assertSame(50, (int) $player->currentxp);
    }

    /**
     * An infinite drop still hands over the item but pays no XP — the anti-farm rule, asserted
     * here through the real request path rather than against game::process_collection() directly.
     */
    public function test_collect_from_an_infinite_drop_pays_no_xp(): void {
        $itemid = $this->make_item($this->instanceid, 'Endless Berry', 30);
        $dropid = $this->make_drop($this->instanceid, $itemid, 'Bush', 0);
        $student = $this->login_as_student();

        $_POST = [
            'instanceid' => $this->instanceid,
            'dropid'     => $dropid,
            'code'       => $this->drop_code($dropid),
            'courseid'   => $this->course->id,
            'sesskey'    => sesskey(),
        ];

        $this->assert_redirects(fn() => (new collect())->execute());

        $this->assertTrue(\block_playerhud\game::has_item((int) $student->id, $itemid));
        $player = \block_playerhud\game::get_player($this->instanceid, (int) $student->id);
        $this->assertSame(0, (int) $player->currentxp);
    }

    /**
     * The page fallback refuses a drop asked for by its id alone: the code of the shortcode is what shows the student
     * reached the content that holds it.
     */
    public function test_collect_without_the_drop_code_grants_nothing(): void {
        unset_config('version', 'filter_playerhud');
        $itemid = $this->make_item($this->instanceid, 'Rare Gem', 50);
        $dropid = $this->make_drop($this->instanceid, $itemid);
        $student = $this->login_as_student();

        $_POST = [
            'instanceid' => $this->instanceid,
            'dropid'     => $dropid,
            'courseid'   => $this->course->id,
            'sesskey'    => sesskey(),
        ];

        $this->assert_redirects(fn() => (new collect())->execute());

        $this->assert_nothing_granted((int) $student->id);
    }

    /**
     * A drop id owned by a different block instance yields nothing: the failure is reported
     * through the same redirect path, and no inventory row is created.
     */
    public function test_collect_rejects_a_drop_from_another_instance(): void {
        global $DB;

        $othercourse   = $this->getDataGenerator()->create_course();
        $otherinstance = $this->make_instance($othercourse);
        $otheritem     = $this->make_item($otherinstance, 'Foreign Relic', 99);
        $foreigndrop   = $this->make_drop($otherinstance, $otheritem);

        $student = $this->login_as_student();

        $_POST = [
            'instanceid' => $this->instanceid,
            'dropid'     => $foreigndrop,
            'code'       => $this->drop_code($foreigndrop),
            'courseid'   => $this->course->id,
            'sesskey'    => sesskey(),
        ];

        $this->assert_redirects(fn() => (new collect())->execute());

        $this->assert_nothing_granted((int) $student->id);
    }

    /**
     * A courseid that does not belong to the block instance is rejected outright, even when
     * the student is legitimately enrolled in that other course — closing the gap where a
     * mismatched courseid could otherwise land the redirect on an unrelated course.
     */
    public function test_collect_rejects_a_mismatched_courseid(): void {
        $itemid = $this->make_item($this->instanceid, 'Rare Gem', 50);
        $dropid = $this->make_drop($this->instanceid, $itemid);
        $student = $this->login_as_student();

        $othercourse = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->enrol_user($student->id, $othercourse->id, 'student');

        $_POST = [
            'instanceid' => $this->instanceid,
            'dropid'     => $dropid,
            'courseid'   => $othercourse->id,
            'sesskey'    => sesskey(),
        ];

        // Under PHPUnit redirect() also throws a moodle_exception, so the error code is what
        // tells the courseid check apart from a collection that went ahead and then redirected.
        try {
            (new collect())->execute();
            $this->fail('Expected the mismatched courseid to be rejected.');
        } catch (\moodle_exception $e) {
            $this->assertSame('accessdenied', $e->errorcode);
        }

        $this->assert_nothing_granted((int) $student->id);
    }

    /**
     * A disabled item cannot be picked up even when its drop is otherwise valid.
     */
    public function test_collect_rejects_a_disabled_item(): void {
        global $DB;

        $itemid = $this->make_item($this->instanceid, 'Retired Coin', 10);
        $DB->set_field('block_playerhud_items', 'enabled', 0, ['id' => $itemid]);
        $dropid = $this->make_drop($this->instanceid, $itemid);
        $student = $this->login_as_student();

        $_POST = [
            'instanceid' => $this->instanceid,
            'dropid'     => $dropid,
            'code'       => $this->drop_code($dropid),
            'courseid'   => $this->course->id,
            'sesskey'    => sesskey(),
        ];

        $this->assert_redirects(fn() => (new collect())->execute());

        $this->assert_nothing_granted((int) $student->id);
    }

    // Class and trade edit forms — the guards reached before any submission.

    /**
     * Opening the class editor for a class owned by another block instance is rejected, so a
     * crafted classid cannot be loaded into (and then saved through) this instance's form.
     */
    public function test_class_editor_rejects_a_class_from_another_instance(): void {
        global $DB;

        $this->setAdminUser();
        $othercourse   = $this->getDataGenerator()->create_course();
        $otherinstance = $this->make_instance($othercourse);
        $foreignclass  = (int) $DB->insert_record('block_playerhud_classes', (object) [
            'blockinstanceid' => $otherinstance,
            'name'            => 'Foreign Archetype',
            'description'     => '',
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        $_POST = [
            'courseid'   => $this->course->id,
            'instanceid' => $this->instanceid,
            'classid'    => $foreignclass,
        ];

        $this->expectException(\dml_missing_record_exception::class);
        (new classes())->handle_edit_form();
    }

    /**
     * A student without block/playerhud:manage cannot open the class editor.
     */
    public function test_class_editor_requires_the_manage_capability(): void {
        $this->login_as_student();

        $_POST = [
            'courseid'   => $this->course->id,
            'instanceid' => $this->instanceid,
        ];

        $this->expectException(\required_capability_exception::class);
        (new classes())->handle_edit_form();
    }

    /**
     * Opening the trade editor for a trade owned by another block instance is rejected.
     */
    public function test_trade_editor_rejects_a_trade_from_another_instance(): void {
        global $DB;

        $this->setAdminUser();
        $othercourse   = $this->getDataGenerator()->create_course();
        $otherinstance = $this->make_instance($othercourse);
        $foreigntrade  = (int) $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $otherinstance,
            'name'            => 'Foreign Bargain',
            'groupid'         => 0,
            'centralized'     => 1,
            'onetime'         => 0,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        $_POST = [
            'courseid'   => $this->course->id,
            'instanceid' => $this->instanceid,
            'tradeid'    => $foreigntrade,
        ];

        $this->expectException(\dml_missing_record_exception::class);
        (new trades())->handle_edit_form();
    }

    /**
     * A genuinely submitted request (the moodleform "_qf__" marker present, as a real POST
     * carries it) for a trade owned by another block instance must still be rejected before
     * trade_reqs/trade_rewards are ever read for it — otherwise their row counts leak into the
     * re-rendered form's repeats_req/repeats_give sizing as an oracle for a foreign trade's
     * requirement/reward counts, since form validation failing (no 'name' etc. supplied) would
     * fall through to render instead of throwing.
     */
    public function test_trade_editor_rejects_a_submitted_trade_from_another_instance(): void {
        global $DB;

        $this->setAdminUser();
        $othercourse   = $this->getDataGenerator()->create_course();
        $otherinstance = $this->make_instance($othercourse);
        $foreigntrade  = (int) $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $otherinstance,
            'name'            => 'Foreign Bargain',
            'groupid'         => 0,
            'centralized'     => 1,
            'onetime'         => 0,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
        $DB->insert_record('block_playerhud_trade_reqs', (object) [
            'tradeid' => $foreigntrade, 'itemid' => $this->make_item($otherinstance), 'qty' => 1,
        ]);

        $formidentifier = str_replace('\\', '_', \block_playerhud\form\edit_trade_form::class);
        $_POST = [
            'courseid'                  => $this->course->id,
            'instanceid'                => $this->instanceid,
            'tradeid'                   => $foreigntrade,
            'sesskey'                   => sesskey(),
            '_qf__' . $formidentifier   => 1,
        ];

        $this->expectException(\dml_missing_record_exception::class);
        (new trades())->handle_edit_form();
    }

    /**
     * Regression test for the security-audit DoS finding: a plain GET (no submission, no
     * sesskey) with an oversized repeats_req/repeats_give must not make the form allocate an
     * unbounded number of MoodleQuickForm elements. Uses 200 (not the report's PoC value of
     * millions) so the pre-fix run stays fast enough to assert against directly.
     */
    public function test_trade_editor_clamps_an_oversized_repeats_counter(): void {
        $this->setAdminUser();

        $_GET = [
            'courseid'     => $this->course->id,
            'instanceid'   => $this->instanceid,
            'repeats_req'  => 200,
            'repeats_give' => 200,
        ];

        $html = (new trades())->handle_edit_form();

        $this->assertStringContainsString('req_itemid_49', $html, 'Up to the clamp must still render.');
        $this->assertStringNotContainsString('req_itemid_50', $html, 'Must not render past the clamp.');
        $this->assertStringContainsString('give_itemid_49', $html, 'Up to the clamp must still render.');
        $this->assertStringNotContainsString('give_itemid_50', $html, 'Must not render past the clamp.');
    }

    /**
     * The clamp is for the counter sent by the browser: a trade that already has more rows than it
     * (imported, or created before the limit) shows them all, because saving rewrites the trade with
     * the rows of the form. A disabled item among them keeps its picture in the preview data.
     */
    public function test_trade_editor_shows_every_row_the_trade_already_has(): void {
        global $DB;
        $this->setAdminUser();
        $itemid = (int) $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Key', 'image' => '🔑', 'enabled' => 0,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $tradeid = (int) $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Big swap', 'timecreated' => time(),
        ]);
        $rows = array_fill(0, 52, (object) ['tradeid' => $tradeid, 'itemid' => $itemid, 'qty' => 3]);
        $DB->insert_records('block_playerhud_trade_rewards', $rows);
        $DB->insert_records('block_playerhud_trade_reqs', array_slice($rows, 0, 51));

        $_GET = [
            'courseid' => $this->course->id, 'instanceid' => $this->instanceid, 'tradeid' => $tradeid,
            'repeats_req' => 200, 'repeats_give' => 200,
        ];
        $html = (new trades())->handle_edit_form();

        $this->assertStringContainsString('name="req_itemid_50"', $html);
        $this->assertStringNotContainsString('name="req_itemid_51"', $html);
        $this->assertStringContainsString('name="give_itemid_51"', $html);
        $this->assertStringNotContainsString('name="give_itemid_52"', $html);

        $this->assertSame(1, preg_match('~id="block-playerhud-items-data">(.*?)</script>~s', $html, $found));
        $this->assertSame([(string) $itemid => 'EMOJI:🔑'], json_decode($found[1], true));
    }

    /**
     * A student without block/playerhud:manage cannot open the trade editor.
     */
    public function test_trade_editor_requires_the_manage_capability(): void {
        $this->login_as_student();

        $_POST = [
            'courseid'   => $this->course->id,
            'instanceid' => $this->instanceid,
        ];

        $this->expectException(\required_capability_exception::class);
        (new trades())->handle_edit_form();
    }

    /**
     * Regression test for the security-audit finding: item names feeding the trade's
     * requirement/reward select must be escaped via format_string() before reaching the
     * moodleform, since the core select template renders option text with the unescaped
     * {{{text}}} triple-mustache.
     */
    public function test_trade_editor_escapes_a_malicious_item_name_in_the_item_select(): void {
        $this->setAdminUser();
        $this->make_item($this->instanceid, '<script>alert(document.cookie)</script>Malicious Item');

        $_GET = [
            'courseid'   => $this->course->id,
            'instanceid' => $this->instanceid,
        ];

        $html = (new trades())->handle_edit_form();

        $this->assertStringNotContainsString('<script>alert(document.cookie)', $html);
        $this->assertStringContainsString('Malicious Item', $html);
    }

    /**
     * Regression test for the security-audit finding: the item name interpolated into the drop
     * editor's header must be escaped via format_string(), since it is passed straight into a
     * get_string() placeholder that the moodleform header template renders unescaped.
     */
    public function test_drop_editor_escapes_a_malicious_item_name_in_the_header(): void {
        $this->setAdminUser();
        $itemid = $this->make_item($this->instanceid, '<script>alert(document.cookie)</script>Malicious Item');

        $_GET = [
            'instanceid' => $this->instanceid,
            'courseid'   => $this->course->id,
            'itemid'     => $itemid,
        ];

        $html = (new drops())->handle_edit_form();

        $this->assertStringNotContainsString('<script>alert(document.cookie)', $html);
        $this->assertStringContainsString('Malicious Item', $html);
    }

    // Chapter, class, trade and scene entry points — courseid/instanceid binding.

    /**
     * The chapter editor rejects an "id" that does not belong to this block instance's own
     * course, even for an otherwise-authorised manager — mirrors the same guard already
     * enforced on manage.php, export.php, help.php, process_trade.php and drops.php.
     */
    public function test_chapters_editor_rejects_a_mismatched_courseid(): void {
        $this->setAdminUser();
        $othercourse = $this->getDataGenerator()->create_course();

        $_POST = [
            'courseid'   => $othercourse->id,
            'instanceid' => $this->instanceid,
        ];

        $this->expectException(\moodle_exception::class);
        (new chapters())->handle_edit_form();
    }

    /**
     * The drop editor rejects a "courseid" that is not the course of the block, both to open the form and to save it: a
     * teacher suspended in the course of the block keeps the role there, and is only stopped by the login to that course.
     */
    public function test_drop_editor_rejects_a_mismatched_courseid(): void {
        global $DB;

        $teacher = $this->getDataGenerator()->create_and_enrol(
            $this->course,
            'editingteacher',
            null,
            'manual',
            0,
            0,
            ENROL_USER_SUSPENDED
        );
        $othercourse = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->enrol_user($teacher->id, $othercourse->id, 'student');
        $this->setUser($teacher);
        $itemid = $this->make_item($this->instanceid);
        $dropid = $this->make_drop($this->instanceid, $itemid, 'Untouched');
        $ids = [
            'instanceid' => $this->instanceid, 'courseid' => $othercourse->id, 'itemid' => $itemid, 'dropid' => $dropid,
        ];
        $formidentifier = str_replace('\\', '_', \block_playerhud\form\edit_drop_form::class);

        foreach (['open', 'save'] as $step) {
            $_GET = $ids;
            $_POST = $step === 'open' ? [] : $ids + [
                'id' => $dropid, 'name' => 'Changed', 'maxusage' => 5, 'value' => 9, 'respawntime' => ['number' => 0],
                'sesskey' => sesskey(), '_qf__' . $formidentifier => 1,
            ];
            try {
                (new drops())->handle_edit_form();
                $this->fail("The drop editor accepted another course ($step).");
            } catch (\moodle_exception $e) {
                $this->assertSame('accessdenied', $e->errorcode, $step);
            }
        }

        $this->assertSame('Untouched', $DB->get_field('block_playerhud_drops', 'name', ['id' => $dropid]));
    }

    /**
     * The class editor rejects an "id" that does not belong to this block instance's own
     * course, even for an otherwise-authorised manager.
     */
    public function test_class_editor_rejects_a_mismatched_courseid(): void {
        $this->setAdminUser();
        $othercourse = $this->getDataGenerator()->create_course();

        $_POST = [
            'courseid'   => $othercourse->id,
            'instanceid' => $this->instanceid,
        ];

        $this->expectException(\moodle_exception::class);
        (new classes())->handle_edit_form();
    }

    /**
     * The trade editor rejects an "id" that does not belong to this block instance's own
     * course, even for an otherwise-authorised manager — an unrelated course id must never be
     * accepted for the group/grouping selector populated from it in edit_trade_form.php.
     */
    public function test_trade_editor_rejects_a_mismatched_courseid(): void {
        $this->setAdminUser();
        $othercourse = $this->getDataGenerator()->create_course();

        $_POST = [
            'courseid'   => $othercourse->id,
            'instanceid' => $this->instanceid,
        ];

        $this->expectException(\moodle_exception::class);
        (new trades())->handle_edit_form();
    }

    /**
     * The scenes management page rejects an "id" that does not belong to this block instance's
     * own course, even for an otherwise-authorised manager.
     */
    public function test_scenes_page_rejects_a_mismatched_courseid(): void {
        $this->setAdminUser();
        $othercourse = $this->getDataGenerator()->create_course();
        $chapterid   = $this->make_chapter($this->instanceid);

        $_POST = [
            'courseid'   => $othercourse->id,
            'instanceid' => $this->instanceid,
            'chapterid'  => $chapterid,
        ];

        $this->expectException(\moodle_exception::class);
        (new scenes())->view_manage_page();
    }

    /**
     * The scene editor rejects an "id" that does not belong to this block instance's own
     * course, even for an otherwise-authorised manager.
     */
    public function test_scenes_edit_form_rejects_a_mismatched_courseid(): void {
        $this->setAdminUser();
        $othercourse = $this->getDataGenerator()->create_course();
        $chapterid   = $this->make_chapter($this->instanceid);

        $_POST = [
            'courseid'   => $othercourse->id,
            'instanceid' => $this->instanceid,
            'chapterid'  => $chapterid,
        ];

        $this->expectException(\moodle_exception::class);
        (new scenes())->handle_edit_form();
    }

    /**
     * Collecting without a valid sesskey is rejected before anything is written.
     */
    public function test_collect_requires_a_valid_sesskey(): void {
        global $DB;

        $itemid = $this->make_item($this->instanceid, 'Guarded Gem', 10);
        $dropid = $this->make_drop($this->instanceid, $itemid);
        $student = $this->login_as_student();

        $_POST = [
            'instanceid' => $this->instanceid,
            'dropid'     => $dropid,
            'courseid'   => $this->course->id,
            'sesskey'    => 'not-the-real-sesskey',
        ];

        try {
            (new collect())->execute();
            $this->fail('Expected the sesskey check to reject the request.');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidsesskey', $e->errorcode);
        }

        $this->assert_nothing_granted((int) $student->id);
    }

    /**
     * A scene saved through the form for the first time carries its creation time.
     */
    public function test_scenes_edit_form_stamps_a_new_scene(): void {
        global $DB;

        $this->setAdminUser();
        $chapterid = $this->make_chapter($this->instanceid);
        $before = time();

        $this->save_new_scene($chapterid, 1);

        $node = $DB->get_record('block_playerhud_story_nodes', ['chapterid' => $chapterid], '*', MUST_EXIST);
        $this->assertGreaterThanOrEqual($before, (int) $node->timecreated);
        $this->assertEquals($node->timecreated, $node->timemodified);
    }

    /**
     * Editing a scene moves its timemodified and keeps its timecreated; its rewritten choices are
     * new rows with their own creation time. Taking the start mark off the old starting scene
     * changes that scene too, while a scene that was not the start is left as it was.
     */
    public function test_scenes_edit_form_stamps_the_edited_scene_and_the_former_start(): void {
        global $DB;

        $this->setAdminUser();
        $chapterid = $this->make_chapter($this->instanceid);
        [$oldstart] = $this->make_node_with_choice($chapterid);
        [$edited] = $this->make_node_with_choice($chapterid);
        [$bystander] = $this->make_node_with_choice($chapterid);
        $DB->set_field_select('block_playerhud_story_nodes', 'is_start', 0, 'id <> ?', [$oldstart]);
        $DB->set_field('block_playerhud_story_nodes', 'timecreated', 1000, ['chapterid' => $chapterid]);
        $DB->set_field('block_playerhud_story_nodes', 'timemodified', 1000, ['chapterid' => $chapterid]);
        $before = time();

        $formidentifier = str_replace('\\', '_', \block_playerhud\form\edit_scene_form::class);
        $_POST = [
            'courseid'                => $this->course->id,
            'instanceid'              => $this->instanceid,
            'chapterid'               => $chapterid,
            'nodeid'                  => $edited,
            'content_editor'          => ['text' => '<p>Rewritten</p>', 'format' => FORMAT_HTML],
            'is_start'                => 1,
            'repeats'                 => 1,
            'choice_text_0'           => 'Go right',
            'sesskey'                 => sesskey(),
            '_qf__' . $formidentifier => 1,
        ];
        $this->assert_redirects(fn() => (new scenes())->handle_edit_form());

        $node = $DB->get_record('block_playerhud_story_nodes', ['id' => $edited], '*', MUST_EXIST);
        $this->assertEquals(1000, $node->timecreated);
        $this->assertGreaterThanOrEqual($before, (int) $node->timemodified);

        $choice = $DB->get_record('block_playerhud_choices', ['nodeid' => $edited], '*', MUST_EXIST);
        $this->assertGreaterThanOrEqual($before, (int) $choice->timecreated);

        $former = $DB->get_record('block_playerhud_story_nodes', ['id' => $oldstart], '*', MUST_EXIST);
        $this->assertEquals(0, $former->is_start);
        $this->assertGreaterThanOrEqual($before, (int) $former->timemodified);
        $this->assertEquals(1000, $DB->get_field('block_playerhud_story_nodes', 'timemodified', ['id' => $bystander]));
    }

    /**
     * Puts an image in a fresh draft area of the current user, as the editor does when an image
     * is uploaded or pasted, and returns the draft item ID with the image's draft URL.
     *
     * @param string $filename Image file name.
     * @return array{0: int, 1: string} The draft item ID and the image URL inside the draft.
     */
    private function draft_with_image(string $filename): array {
        global $USER;

        $draftid = file_get_unused_draft_itemid();
        $usercontext = \context_user::instance($USER->id);
        get_file_storage()->create_file_from_string([
            'contextid' => $usercontext->id,
            'component' => 'user',
            'filearea'  => 'draft',
            'itemid'    => $draftid,
            'filepath'  => '/',
            'filename'  => $filename,
        ], 'image bytes');
        $url = \moodle_url::make_draftfile_url($draftid, '/', $filename)->out(false);

        return [$draftid, $url];
    }

    /**
     * Posts the scene form with the given editor text and draft area.
     *
     * @param int $chapterid The chapter.
     * @param int $nodeid The scene being edited, or 0 for a new one.
     * @param string $text Editor HTML.
     * @param int $draftid Draft item ID of the editor.
     */
    private function post_scene_content(int $chapterid, int $nodeid, string $text, int $draftid): void {
        $formidentifier = str_replace('\\', '_', \block_playerhud\form\edit_scene_form::class);
        $_POST = [
            'courseid'                => $this->course->id,
            'instanceid'              => $this->instanceid,
            'chapterid'               => $chapterid,
            'nodeid'                  => $nodeid,
            'content_editor'          => ['text' => $text, 'format' => FORMAT_HTML, 'itemid' => $draftid],
            'is_start'                => 1,
            'sesskey'                 => sesskey(),
            '_qf__' . $formidentifier => 1,
        ];

        $this->assert_redirects(fn() => (new scenes())->handle_edit_form());
    }

    /**
     * An image added in the scene editor is kept: it moves from the editor's draft area to the
     * scene's own file area and the stored text points at it.
     */
    public function test_scenes_edit_form_keeps_an_image_in_the_scene_file_area(): void {
        global $DB;

        $this->setAdminUser();
        $chapterid = $this->make_chapter($this->instanceid);
        [$draftid, $url] = $this->draft_with_image('gate.png');

        $this->post_scene_content($chapterid, 0, '<p>The gate.</p><p><img src="' . $url . '" alt="An old gate"></p>', $draftid);

        $node = $DB->get_record('block_playerhud_story_nodes', ['chapterid' => $chapterid], '*', MUST_EXIST);
        $this->assertStringContainsString('src="@@PLUGINFILE@@/gate.png"', $node->content);
        $this->assertStringContainsString('alt="An old gate"', $node->content);
        $files = get_file_storage()->get_area_files(
            \context_block::instance($this->instanceid)->id,
            'block_playerhud',
            'scene_content',
            $node->id,
            'filename',
            false
        );
        $this->assertSame(['gate.png'], array_values(array_map(fn($f) => $f->get_filename(), $files)));
    }

    /**
     * Taking the image out of the scene text removes the stored file as well.
     */
    public function test_scenes_edit_form_removes_an_image_taken_out_of_the_text(): void {
        global $DB;

        $this->setAdminUser();
        $chapterid = $this->make_chapter($this->instanceid);
        [$nodeid] = $this->make_node_with_choice($chapterid, '<p><img src="@@PLUGINFILE@@/gate.png" alt="Gate"></p>');
        $contextid = \context_block::instance($this->instanceid)->id;
        get_file_storage()->create_file_from_string([
            'contextid' => $contextid,
            'component' => 'block_playerhud',
            'filearea'  => 'scene_content',
            'itemid'    => $nodeid,
            'filepath'  => '/',
            'filename'  => 'gate.png',
        ], 'image bytes');

        $editdraft = 0;
        file_prepare_draft_area($editdraft, $contextid, 'block_playerhud', 'scene_content', $nodeid);
        $this->post_scene_content($chapterid, $nodeid, '<p>Only text now.</p>', $editdraft);

        $this->assertTrue(get_file_storage()->is_area_empty($contextid, 'block_playerhud', 'scene_content', $nodeid));
        $this->assertStringNotContainsString('<img', $DB->get_field('block_playerhud_story_nodes', 'content', ['id' => $nodeid]));
    }
}
