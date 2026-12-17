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

/**
 * Restoring or importing into a course that may already have a PlayerHUD block.
 *
 * The core adds no second block there, so the game in the backup has no block to belong to: it is ignored,
 * the game already in the course is left untouched and the rest of the content still arrives.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \restore_playerhud_block_structure_step
 */
final class restore_into_existing_block_test extends advanced_testcase {
    /** @var string[] Tables with the game and the progress of a block. */
    private const TABLES = [
        'block_playerhud_items',
        'block_playerhud_drops',
        'block_playerhud_chapters',
        'block_playerhud_user',
    ];

    /** @var \stdClass Student enrolled in both courses. */
    private \stdClass $student;

    #[\Override]
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $this->resetAfterTest();
        $this->setAdminUser();
        $this->student = $this->getDataGenerator()->create_user();
    }

    /**
     * Creates a course with the student enrolled and, optionally, a block and its game.
     *
     * @param string|null $prefix Prefix of the names in the game, null for a course without the block.
     * @param string[] $content What the game has: 'items' (with an image and a drop), 'story' and 'player'.
     * @return \stdClass
     */
    private function create_course(?string $prefix, array $content = []): \stdClass {
        global $DB;

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $generator->enrol_user($this->student->id, $course->id, 'student');
        if ($prefix === null) {
            return $course;
        }

        $instanceid = (int) $generator->create_block('playerhud', [
            'parentcontextid' => \context_course::instance($course->id)->id,
            'pagetypepattern' => 'course-view-*',
        ])->id;
        $common = ['blockinstanceid' => $instanceid, 'timecreated' => time(), 'timemodified' => time()];
        if (in_array('items', $content)) {
            $itemid = $DB->insert_record('block_playerhud_items', $common + ['name' => "$prefix coin", 'enabled' => 1]);
            get_file_storage()->create_file_from_string([
                'contextid' => \context_block::instance($instanceid)->id,
                'component' => 'block_playerhud',
                'filearea'  => 'item_image',
                'itemid'    => $itemid,
                'filepath'  => '/',
                'filename'  => "$prefix.png",
            ], $prefix);
            // Two courses may use the same drop code.
            $DB->insert_record('block_playerhud_drops', $common + ['itemid' => $itemid, 'name' => $prefix, 'code' => 'SAME']);
        }
        if (in_array('story', $content)) {
            $DB->insert_record('block_playerhud_chapters', $common + ['title' => "$prefix chapter"]);
        }
        if (in_array('player', $content)) {
            $DB->insert_record('block_playerhud_user', $common + [
                'userid' => $this->student->id, 'currentxp' => $prefix === 'Source' ? 70 : 30,
            ]);
        }

        return $course;
    }

    /**
     * Backs a course up and restores it into another one.
     *
     * @param \stdClass $source Course to back up.
     * @param \stdClass $target Existing course to restore into.
     * @param int $mode One of the backup::MODE_* constants.
     * @param int $how One of the backup::TARGET_* constants.
     * @return string Warnings written to the restore log.
     */
    private function restore(\stdClass $source, \stdClass $target, int $mode, int $how): string {
        global $CFG, $DB;

        $adminid = (int) get_admin()->id;
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $source->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            $mode,
            $adminid
        );
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        if ($mode !== \backup::MODE_IMPORT) {
            $bc->get_results()['backup_destination']->extract_to_pathname(
                get_file_packer('application/vnd.moodle.backup'),
                $CFG->tempdir . '/backup/' . $backupid
            );
        }
        $bc->destroy();

        $rc = new \restore_controller($backupid, $target->id, \backup::INTERACTIVE_NO, $mode, $adminid, $how);
        $restoreid = $rc->get_restoreid();
        $rc->execute_precheck();
        if ($how === \backup::TARGET_EXISTING_DELETING) {
            \restore_dbops::delete_course_content($target->id, [
                'keep_roles_and_enrolments' => 0, 'keep_groups_and_groupings' => 0,
            ]);
        }
        $rc->execute_plan();
        $rc->destroy();

        $messages = $DB->get_fieldset_select(
            'backup_logs',
            'message',
            'backupid = ? AND loglevel = ?',
            [$restoreid, \backup::LOG_WARNING]
        );
        return implode("\n", $messages);
    }

    /**
     * Everything the block of a course holds, and the number of blocks it has.
     *
     * @param \stdClass $course Course.
     * @return array
     */
    private function game(\stdClass $course): array {
        global $DB;

        $blocks = $DB->get_records(
            'block_instances',
            ['blockname' => 'playerhud', 'parentcontextid' => \context_course::instance($course->id)->id]
        );
        $this->assertCount(1, $blocks);
        $instanceid = (int) reset($blocks)->id;
        $game = ['instance' => $instanceid];
        foreach (self::TABLES as $table) {
            $game[$table] = $DB->get_records($table, ['blockinstanceid' => $instanceid], 'id');
        }
        $files = get_file_storage()->get_area_files(
            \context_block::instance($instanceid)->id,
            'block_playerhud',
            'item_image',
            false,
            'id',
            false
        );
        $game['files'] = array_values(array_map(fn($file) => $file->get_filename(), $files));

        return $game;
    }

    /**
     * Ways of bringing content into a course that keeps what it has, and games to bring and to find there.
     *
     * @return array
     */
    public static function merge_provider(): array {
        $all = ['items', 'story', 'player'];

        return [
            'Merge into a block with a game' => [false, $all, $all],
            'Merge into an empty block'      => [false, $all, []],
            'Merge a game without items'     => [false, ['story', 'player'], $all],
            'Import into a block with a game' => [true, $all, $all],
            'Import into an empty block'     => [true, $all, []],
            'Import a game without items'    => [true, ['story'], $all],
        ];
    }

    /**
     * The game in the backup is ignored, the one in the course is untouched and the activities arrive.
     *
     * @dataProvider merge_provider
     * @param bool $import True for a course import, false for a restore merged into the course.
     * @param array $incoming What the game in the backup has.
     * @param array $existing What the game in the target course has.
     */
    public function test_game_already_in_the_course_is_kept(bool $import, array $incoming, array $existing): void {
        global $DB;

        $source = $this->create_course('Source', $incoming);
        $this->getDataGenerator()->create_module('page', ['course' => $source->id, 'name' => 'Reading']);
        $target = $this->create_course('Target', $existing);
        $before = $this->game($target);

        $log = $this->restore(
            $source,
            $target,
            $import ? \backup::MODE_IMPORT : \backup::MODE_GENERAL,
            $import ? \backup::TARGET_CURRENT_ADDING : \backup::TARGET_EXISTING_ADDING
        );

        $this->assertEquals($before, $this->game($target));
        $this->assertTrue($DB->record_exists('page', ['course' => $target->id, 'name' => 'Reading']));
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $DB->count_records($table, ['blockinstanceid' => 0]), $table);
        }
        $this->assertStringContainsString('PlayerHUD game ignored', $log);
    }

    /**
     * Where the course has no block, or its contents are deleted first, the game arrives whole.
     *
     * @dataProvider arrival_provider
     * @param bool $hasblock Whether the target course has a block with a game.
     * @param bool $delete Whether the contents of the target course are deleted first.
     */
    public function test_game_arrives_where_no_block_is_left(bool $hasblock, bool $delete): void {
        $source = $this->create_course('Source', ['items', 'story', 'player']);
        $target = $this->create_course($hasblock ? 'Target' : null, ['items', 'story', 'player']);

        $log = $this->restore(
            $source,
            $target,
            \backup::MODE_GENERAL,
            $delete ? \backup::TARGET_EXISTING_DELETING : \backup::TARGET_EXISTING_ADDING
        );

        $game = $this->game($target);
        $this->assertSame(['Source coin'], array_column($game['block_playerhud_items'], 'name'));
        $this->assertSame(['SAME'], array_column($game['block_playerhud_drops'], 'code'));
        $this->assertSame(['Source chapter'], array_column($game['block_playerhud_chapters'], 'title'));
        $this->assertEquals([70], array_column($game['block_playerhud_user'], 'currentxp'));
        $this->assertSame(['Source.png'], $game['files']);
        $this->assertStringNotContainsString('PlayerHUD game ignored', $log);
    }

    /**
     * Targets that end up without a block of their own.
     *
     * @return array
     */
    public static function arrival_provider(): array {
        return [
            'Merge into a course without the block' => [false, false],
            'Delete the contents, then restore'     => [true, true],
        ];
    }
}
