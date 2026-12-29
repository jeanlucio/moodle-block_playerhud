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
 * Tests for the chapters controller.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\controller;

use advanced_testcase;
use block_playerhud\quest;
use stdClass;

/**
 * Tests for the chapters controller persistence logic.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\controller\chapters
 */
final class chapters_test extends advanced_testcase {
    /**
     * Creates a course with a PlayerHUD block instance and returns its ID.
     *
     * @return int The new block instance ID.
     */
    protected function make_instance(): int {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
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
     * Inserts a chapter directly for the given block instance.
     *
     * @param int $instanceid Owning block instance ID.
     * @param string $title Chapter title.
     * @param int $sortorder Sort order position.
     * @return int The new chapter ID.
     */
    protected function seed_chapter(int $instanceid, string $title, int $sortorder = 1): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_chapters', (object) [
            'blockinstanceid' => $instanceid,
            'title'           => $title,
            'sortorder'       => $sortorder,
        ]);
    }

    /**
     * Inserts a story node with one choice for the chapter and returns both IDs.
     *
     * @param int $chapterid Owning chapter ID.
     * @return array [int $nodeid, int $choiceid]
     */
    protected function seed_node_with_choice(int $chapterid): array {
        global $DB;

        $nodeid = (int) $DB->insert_record('block_playerhud_story_nodes', (object) [
            'chapterid' => $chapterid,
            'content'   => 'Node',
            'is_start'  => 1,
        ]);
        $choiceid = (int) $DB->insert_record('block_playerhud_choices', (object) [
            'nodeid' => $nodeid,
            'text'   => 'Go',
        ]);
        return [$nodeid, $choiceid];
    }

    /**
     * A new chapter is inserted with its fields bound to the block instance.
     */
    public function test_save_chapter_inserts_new_record(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();

        $data = (object) [
            'title'          => 'Intro',
            'intro_text'     => 'Welcome',
            'unlock_date'    => 0,
            'required_level' => 2,
            'chapterid'      => 0,
        ];

        $id = (new chapters())->save_chapter($data, $instanceid);

        $this->assertGreaterThan(0, $id);
        $record = $DB->get_record('block_playerhud_chapters', ['id' => $id], '*', MUST_EXIST);
        $this->assertSame($instanceid, (int) $record->blockinstanceid);
        $this->assertSame('Intro', $record->title);
        $this->assertSame('Welcome', $record->intro_text);
        $this->assertSame(2, (int) $record->required_level);
        // The first chapter is appended at position one.
        $this->assertSame(1, (int) $record->sortorder);
    }

    /**
     * New chapters are appended to the end of the instance's order.
     */
    public function test_save_chapter_appends_to_end(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();

        $first = (new chapters())->save_chapter((object) ['title' => 'First', 'chapterid' => 0], $instanceid);
        $second = (new chapters())->save_chapter((object) ['title' => 'Second', 'chapterid' => 0], $instanceid);

        $this->assertSame(1, (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $first]));
        $this->assertSame(2, (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $second]));
    }

    /**
     * Saving with a chapterid updates that chapter in place.
     */
    public function test_save_chapter_updates_existing_record(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $chapterid = $this->seed_chapter($instanceid, 'Old title');

        $data = (object) [
            'title'     => 'New title',
            'chapterid' => $chapterid,
        ];

        $returned = (new chapters())->save_chapter($data, $instanceid);

        $this->assertSame($chapterid, $returned);
        $this->assertSame(1, $DB->count_records('block_playerhud_chapters', ['blockinstanceid' => $instanceid]));
        $record = $DB->get_record('block_playerhud_chapters', ['id' => $chapterid], '*', MUST_EXIST);
        $this->assertSame('New title', $record->title);
    }

    /**
     * Optional fields fall back to their defaults when absent.
     */
    public function test_save_chapter_applies_defaults(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();

        $data = (object) ['title' => 'Bare', 'chapterid' => 0];

        $id = (new chapters())->save_chapter($data, $instanceid);

        $record = $DB->get_record('block_playerhud_chapters', ['id' => $id], '*', MUST_EXIST);
        $this->assertSame('', $record->intro_text);
        $this->assertSame(0, (int) $record->unlock_date);
        $this->assertSame(0, (int) $record->required_level);
        $this->assertSame(1, (int) $record->sortorder);
    }

    /**
     * A chapter belonging to another instance cannot be updated.
     */
    public function test_save_chapter_rejects_foreign_instance(): void {
        $this->resetAfterTest();
        $instancea = $this->make_instance();
        $instanceb = $this->make_instance();
        $chapterid = $this->seed_chapter($instancea, 'Owned by A');

        $data = (object) ['title' => 'Hijack', 'chapterid' => $chapterid];

        $this->expectException(\dml_missing_record_exception::class);
        (new chapters())->save_chapter($data, $instanceb);
    }

    /**
     * Deleting a chapter removes it along with its scenes and choices.
     */
    public function test_delete_chapter_removes_chapter_scenes_and_choices(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $chapterid = $this->seed_chapter($instanceid, 'Doomed');
        [$nodeid, $choiceid] = $this->seed_node_with_choice($chapterid);

        (new chapters())->delete_chapter($chapterid, $instanceid);

        $this->assertFalse($DB->record_exists('block_playerhud_chapters', ['id' => $chapterid]));
        $this->assertFalse($DB->record_exists('block_playerhud_story_nodes', ['id' => $nodeid]));
        $this->assertFalse($DB->record_exists('block_playerhud_choices', ['id' => $choiceid]));
    }

    /**
     * Inserts a quest of the given type.
     *
     * @param int $instanceid Block instance ID.
     * @param string $name Quest name.
     * @param int $type Quest type.
     * @param string $requirement Value of the requirement column.
     * @param int $reqitemid Value of the req_itemid column.
     * @param int $enabled Whether the quest starts enabled.
     * @return int The new quest ID.
     */
    protected function seed_quest(
        int $instanceid,
        string $name,
        int $type,
        string $requirement,
        int $reqitemid = 0,
        int $enabled = 1
    ): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid' => $instanceid, 'name' => $name, 'type' => $type, 'requirement' => $requirement,
            'req_itemid' => $reqitemid, 'enabled' => $enabled, 'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    /**
     * Deleting a chapter switches off the quests that required it. The chapter id sits in a
     * character column, so this also proves the comparison works on every database.
     */
    public function test_delete_chapter_disables_the_quests_that_required_it(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $other = $this->make_instance();
        $doomed = $this->seed_chapter($instanceid, 'Doomed');
        $kept = $this->seed_chapter($instanceid, 'Kept', 2);
        $tracking = $this->seed_quest($instanceid, 'Needs doomed', quest::TYPE_CHAPTER, (string) $doomed);
        $sibling = $this->seed_quest($instanceid, 'Needs kept', quest::TYPE_CHAPTER, (string) $kept);
        $level = $this->seed_quest($instanceid, 'Level, same number', quest::TYPE_LEVEL, (string) $doomed);
        $foreign = $this->seed_quest($other, 'Foreign', quest::TYPE_CHAPTER, (string) $doomed);

        $disabled = (new chapters())->delete_chapter($doomed, $instanceid);

        $this->assertSame(['Needs doomed'], array_values(array_map(static fn($q) => $q->name, $disabled)));
        $this->assertEquals(0, $DB->get_field('block_playerhud_quests', 'enabled', ['id' => $tracking]));
        $this->assertEquals(1, $DB->get_field('block_playerhud_quests', 'enabled', ['id' => $sibling]));
        $this->assertEquals(1, $DB->get_field('block_playerhud_quests', 'enabled', ['id' => $level]));
        $this->assertEquals(1, $DB->get_field('block_playerhud_quests', 'enabled', ['id' => $foreign]));
    }

    /**
     * The bulk delete used by the wizard rollback disables the same quests.
     */
    public function test_bulk_delete_chapters_disables_the_quests_that_required_them(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $a = $this->seed_chapter($instanceid, 'A');
        $b = $this->seed_chapter($instanceid, 'B', 2);
        $qa = $this->seed_quest($instanceid, 'QA', quest::TYPE_CHAPTER, (string) $a);
        $qb = $this->seed_quest($instanceid, 'QB', quest::TYPE_CHAPTER, (string) $b);

        chapters::bulk_delete_chapters([$a, $b], $instanceid);

        $this->assertEquals(0, $DB->get_field('block_playerhud_quests', 'enabled', ['id' => $qa]));
        $this->assertEquals(0, $DB->get_field('block_playerhud_quests', 'enabled', ['id' => $qb]));
    }

    /**
     * A chapter from another instance is left alone.
     */
    public function test_delete_chapter_rejects_foreign_instance(): void {
        global $DB;
        $this->resetAfterTest();
        $instancea = $this->make_instance();
        $chapterid = $this->seed_chapter($instancea, 'Owned by A');

        $this->assertSame([], (new chapters())->delete_chapter($chapterid, $this->make_instance()));
        $this->assertTrue($DB->record_exists('block_playerhud_chapters', ['id' => $chapterid]));
    }

    /**
     * Deleting a chapter already deleted (a double click, or a second tab) does nothing and
     * raises no database error.
     */
    public function test_delete_chapter_twice_does_nothing_the_second_time(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $chapterid = $this->seed_chapter($instanceid, 'Doomed');

        (new chapters())->delete_chapter($chapterid, $instanceid);
        $this->assertSame([], (new chapters())->delete_chapter($chapterid, $instanceid));
        $this->assertFalse($DB->record_exists('block_playerhud_chapters', ['id' => $chapterid]));
    }

    /**
     * bulk_delete_chapters removes every requested chapter together with its scenes and
     * choices, in one pass — used by the wizard's rollback instead of one delete_chapter()
     * call per chapter.
     */
    public function test_bulk_delete_chapters_removes_chapters_scenes_and_choices(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $chaptera = $this->seed_chapter($instanceid, 'A');
        $chapterb = $this->seed_chapter($instanceid, 'B');
        [$nodea, $choicea] = $this->seed_node_with_choice($chaptera);
        [$nodeb, $choiceb] = $this->seed_node_with_choice($chapterb);

        $deleted = chapters::bulk_delete_chapters([$chaptera, $chapterb], $instanceid);

        $this->assertSame(2, $deleted);
        $this->assertFalse($DB->record_exists('block_playerhud_chapters', ['id' => $chaptera]));
        $this->assertFalse($DB->record_exists('block_playerhud_chapters', ['id' => $chapterb]));
        $this->assertFalse($DB->record_exists('block_playerhud_story_nodes', ['id' => $nodea]));
        $this->assertFalse($DB->record_exists('block_playerhud_story_nodes', ['id' => $nodeb]));
        $this->assertFalse($DB->record_exists('block_playerhud_choices', ['id' => $choicea]));
        $this->assertFalse($DB->record_exists('block_playerhud_choices', ['id' => $choiceb]));
    }

    /**
     * A chapter id belonging to another instance is filtered out of the bulk delete rather than
     * deleting it or throwing — the same ownership guard as delete_chapter(), applied in bulk.
     */
    public function test_bulk_delete_chapters_ignores_a_foreign_instance_chapter(): void {
        global $DB;
        $this->resetAfterTest();
        $instancea = $this->make_instance();
        $instanceb = $this->make_instance();
        $ownchapter = $this->seed_chapter($instancea, 'Owned by A');
        $foreignchapter = $this->seed_chapter($instanceb, 'Owned by B');

        $deleted = chapters::bulk_delete_chapters([$ownchapter, $foreignchapter], $instancea);

        $this->assertSame(1, $deleted);
        $this->assertFalse($DB->record_exists('block_playerhud_chapters', ['id' => $ownchapter]));
        $this->assertTrue($DB->record_exists('block_playerhud_chapters', ['id' => $foreignchapter]));
    }

    /**
     * An empty id list is a no-op, returning 0 without touching the database.
     */
    public function test_bulk_delete_chapters_empty_returns_zero(): void {
        $this->resetAfterTest();
        $this->assertSame(0, chapters::bulk_delete_chapters([], $this->make_instance()));
    }

    /**
     * Moving a chapter up swaps its sort order with the previous one.
     */
    public function test_move_chapter_up_swaps_with_previous(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $first = $this->seed_chapter($instanceid, 'First', 1);
        $second = $this->seed_chapter($instanceid, 'Second', 2);

        (new chapters())->move_chapter($second, $instanceid, 'up');

        $this->assertSame(2, (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $first]));
        $this->assertSame(1, (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $second]));
    }

    /**
     * Moving a chapter down swaps its sort order with the next one.
     */
    public function test_move_chapter_down_swaps_with_next(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $first = $this->seed_chapter($instanceid, 'First', 1);
        $second = $this->seed_chapter($instanceid, 'Second', 2);

        (new chapters())->move_chapter($first, $instanceid, 'down');

        $this->assertSame(2, (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $first]));
        $this->assertSame(1, (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $second]));
    }

    /**
     * Moving the first chapter up is a no-op (it has no previous neighbour).
     */
    public function test_move_chapter_at_edge_is_noop(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $first = $this->seed_chapter($instanceid, 'First', 1);
        $second = $this->seed_chapter($instanceid, 'Second', 2);

        (new chapters())->move_chapter($first, $instanceid, 'up');

        $this->assertSame(1, (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $first]));
        $this->assertSame(2, (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $second]));
    }

    /**
     * The move works even when chapters share a sort order (legacy data),
     * renumbering them into a distinct sequence.
     */
    public function test_move_chapter_reorders_equal_sortorders(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $first = $this->seed_chapter($instanceid, 'First', 1);
        $second = $this->seed_chapter($instanceid, 'Second', 1);

        (new chapters())->move_chapter($first, $instanceid, 'down');

        $this->assertSame(2, (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $first]));
        $this->assertSame(1, (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $second]));
    }

    /**
     * Regression test for the security-audit performance finding: moving a chapter only ever
     * swaps two neighbours, so the query cost of a move must not grow with how many other
     * chapters the instance has — before the fix, set_chapter_position() rewrote every
     * chapter's sortorder unconditionally, one $DB->set_field() per row.
     */
    public function test_move_chapter_does_not_scale_writes_with_chapter_count(): void {
        global $DB;
        $this->resetAfterTest();

        $fewinstance = $this->make_instance();
        $fewchapters = [];
        for ($i = 1; $i <= 5; $i++) {
            $fewchapters[] = $this->seed_chapter($fewinstance, "Chapter $i", $i);
        }

        $manyinstance = $this->make_instance();
        $manychapters = [];
        for ($i = 1; $i <= 20; $i++) {
            $manychapters[] = $this->seed_chapter($manyinstance, "Chapter $i", $i);
        }

        // Warm up caches shared by every call below, so the comparison is not skewed by
        // first-call-only overhead.
        (new chapters())->move_chapter($fewchapters[0], $fewinstance, 'down');

        $before = $DB->perf_get_queries();
        (new chapters())->move_chapter($fewchapters[1], $fewinstance, 'down');
        $few = $DB->perf_get_queries() - $before;

        $before = $DB->perf_get_queries();
        (new chapters())->move_chapter($manychapters[1], $manyinstance, 'down');
        $many = $DB->perf_get_queries() - $before;

        $this->assertSame($few, $many, 'Moving a chapter among 20 must not cost more queries than among 5.');
    }

    /**
     * A new chapter can be inserted at a requested position, shifting the rest.
     */
    public function test_save_chapter_inserts_at_requested_position(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $a = $this->seed_chapter($instanceid, 'A', 1);
        $b = $this->seed_chapter($instanceid, 'B', 2);
        $c = $this->seed_chapter($instanceid, 'C', 3);

        $new = (new chapters())->save_chapter(
            (object) ['title' => 'New', 'chapterid' => 0, 'sortorder' => 2],
            $instanceid
        );

        $this->assertSame(1, (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $a]));
        $this->assertSame(2, (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $new]));
        $this->assertSame(3, (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $b]));
        $this->assertSame(4, (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $c]));
    }

    /**
     * Editing a chapter with a new position moves it and renumbers the list.
     */
    public function test_save_chapter_update_repositions(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $a = $this->seed_chapter($instanceid, 'A', 1);
        $b = $this->seed_chapter($instanceid, 'B', 2);
        $c = $this->seed_chapter($instanceid, 'C', 3);

        (new chapters())->save_chapter(
            (object) ['title' => 'C', 'chapterid' => $c, 'sortorder' => 1],
            $instanceid
        );

        $this->assertSame(1, (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $c]));
        $this->assertSame(2, (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $a]));
        $this->assertSame(3, (int) $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $b]));
    }

    /**
     * A new chapter carries its creation time, and editing it moves timemodified while keeping
     * timecreated.
     */
    public function test_save_chapter_stamps_the_chapter(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $before = time();

        $id = (new chapters())->save_chapter((object) ['title' => 'Intro', 'chapterid' => 0], $instanceid);

        $chapter = $DB->get_record('block_playerhud_chapters', ['id' => $id], '*', MUST_EXIST);
        $this->assertGreaterThanOrEqual($before, (int) $chapter->timecreated);
        // Placing the new chapter in the list is a second write, which may fall in the next second.
        $this->assertGreaterThanOrEqual((int) $chapter->timecreated, (int) $chapter->timemodified);

        $DB->set_field('block_playerhud_chapters', 'timecreated', 1000, ['id' => $id]);
        $DB->set_field('block_playerhud_chapters', 'timemodified', 1000, ['id' => $id]);
        (new chapters())->save_chapter((object) ['title' => 'Renamed', 'chapterid' => $id], $instanceid);

        $chapter = $DB->get_record('block_playerhud_chapters', ['id' => $id], '*', MUST_EXIST);
        $this->assertEquals(1000, $chapter->timecreated);
        $this->assertGreaterThanOrEqual($before, (int) $chapter->timemodified);
    }

    /**
     * Moving a chapter renumbers the chapters it passes, which get a new timemodified; chapters
     * whose position does not change keep theirs.
     */
    public function test_save_chapter_stamps_only_the_chapters_that_move(): void {
        global $DB;
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $first = $this->seed_chapter($instanceid, 'A', 1);
        $second = $this->seed_chapter($instanceid, 'B', 2);
        $third = $this->seed_chapter($instanceid, 'C', 3);
        $fourth = $this->seed_chapter($instanceid, 'D', 4);
        $DB->set_field('block_playerhud_chapters', 'timemodified', 1000, ['blockinstanceid' => $instanceid]);

        (new chapters())->save_chapter((object) ['title' => 'C', 'chapterid' => $third, 'sortorder' => 2], $instanceid);

        $this->assertEquals(2, $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $third]));
        $this->assertEquals(3, $DB->get_field('block_playerhud_chapters', 'sortorder', ['id' => $second]));
        $this->assertGreaterThan(1000, (int) $DB->get_field('block_playerhud_chapters', 'timemodified', ['id' => $second]));
        $this->assertEquals(1000, $DB->get_field('block_playerhud_chapters', 'timemodified', ['id' => $first]));
        $this->assertEquals(1000, $DB->get_field('block_playerhud_chapters', 'timemodified', ['id' => $fourth]));
    }

    /**
     * Stores an image in a scene's file area.
     *
     * @param int $instanceid Block instance the scene belongs to.
     * @param int $nodeid Scene ID.
     */
    protected function store_scene_image(int $instanceid, int $nodeid): void {
        get_file_storage()->create_file_from_string([
            'contextid' => \context_block::instance($instanceid)->id,
            'component' => 'block_playerhud',
            'filearea'  => scenes::FILEAREA,
            'itemid'    => $nodeid,
            'filepath'  => '/',
            'filename'  => 'gate.png',
        ], 'image bytes');
    }

    /**
     * Deleting a chapter, alone or with others, removes the images of its scenes; a chapter that
     * stays keeps its scenes' images.
     */
    public function test_deleting_chapters_removes_their_scene_images(): void {
        $this->resetAfterTest();
        $instanceid = $this->make_instance();
        $contextid = \context_block::instance($instanceid)->id;
        $scenes = [];
        foreach (['single', 'bulk', 'kept'] as $key) {
            $chapterid = $this->seed_chapter($instanceid, $key);
            [$nodeid] = $this->seed_node_with_choice($chapterid);
            $this->store_scene_image($instanceid, $nodeid);
            $scenes[$key] = [$chapterid, $nodeid];
        }

        (new chapters())->delete_chapter($scenes['single'][0], $instanceid);
        chapters::bulk_delete_chapters([$scenes['bulk'][0]], $instanceid);

        $fs = get_file_storage();
        $this->assertTrue($fs->is_area_empty($contextid, 'block_playerhud', scenes::FILEAREA, $scenes['single'][1]));
        $this->assertTrue($fs->is_area_empty($contextid, 'block_playerhud', scenes::FILEAREA, $scenes['bulk'][1]));
        $this->assertFalse($fs->is_area_empty($contextid, 'block_playerhud', scenes::FILEAREA, $scenes['kept'][1]));
    }
}
