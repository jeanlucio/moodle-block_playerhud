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

namespace block_playerhud\controller;

use block_playerhud\local\wizard;
use moodle_url;

/**
 * Controller for chapter creation and editing.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class chapters {
    /**
     * Handles the create/edit form for a story chapter.
     *
     * @return string HTML output.
     */
    public function handle_edit_form(): string {
        global $DB, $PAGE, $OUTPUT;

        $courseid   = required_param('courseid', PARAM_INT);
        $instanceid = required_param('instanceid', PARAM_INT);
        $chapterid  = optional_param('chapterid', 0, PARAM_INT);

        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);

        require_login($course);
        $context = \block_playerhud\utils::get_block_context($instanceid);
        require_capability('block/playerhud:manage', $context);
        wizard::require_course_matches_instance($context, $courseid);

        $returnurl = new moodle_url('/blocks/playerhud/manage.php', [
            'id'         => $courseid,
            'instanceid' => $instanceid,
            'tab'        => 'chapters',
        ]);

        $pageurl = new moodle_url('/blocks/playerhud/edit_chapter.php', [
            'courseid'   => $courseid,
            'instanceid' => $instanceid,
        ]);
        if ($chapterid) {
            $pageurl->param('chapterid', $chapterid);
        }

        $PAGE->set_url($pageurl);
        $PAGE->set_title(get_string('chapter_edit', 'block_playerhud'));
        $PAGE->set_heading(format_string($course->fullname));
        $PAGE->set_context($context);
        $PAGE->set_pagelayout('incourse');

        // A place in the list, not a sort order: save_chapter() renumbers the whole list.
        $nextposition = $DB->count_records('block_playerhud_chapters', ['blockinstanceid' => $instanceid]) + 1;
        $mform = new \block_playerhud\form\edit_chapter_form(null, [
            'chapterid'    => $chapterid,
            'instanceid'   => $instanceid,
            'nextposition' => $nextposition,
        ]);

        if ($chapterid && !$mform->is_submitted()) {
            $chap = $DB->get_record(
                'block_playerhud_chapters',
                ['id' => $chapterid, 'blockinstanceid' => $instanceid],
                '*',
                MUST_EXIST
            );
            $formdata               = (array) $chap;
            $formdata['courseid']   = $courseid;
            $formdata['instanceid'] = $instanceid;
            $formdata['chapterid']  = $chapterid;
            $mform->set_data($formdata);
        } else if (!$mform->is_submitted()) {
            $mform->set_data(['courseid' => $courseid, 'instanceid' => $instanceid]);
        }

        if ($mform->is_cancelled()) {
            redirect($returnurl);
        } else if ($data = $mform->get_data()) {
            $this->save_chapter($data, $instanceid);

            redirect(
                $returnurl,
                get_string('chapter_saved', 'block_playerhud'),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }

        $output  = $OUTPUT->header();
        $output .= $OUTPUT->heading(get_string('chapter_edit', 'block_playerhud'));
        $output .= $mform->render();
        $output .= $OUTPUT->footer();
        return $output;
    }

    /**
     * Persists a chapter from submitted form data.
     *
     * On update the chapter must belong to the given block instance, preventing
     * edits to another instance's chapter.
     *
     * @param \stdClass $data Submitted data (title, intro_text, unlock_date,
     *                        required_level, sortorder and optional chapterid).
     * @param int $instanceid The owning block instance ID.
     * @return int The created or updated chapter ID.
     */
    public function save_chapter(\stdClass $data, int $instanceid): int {
        global $DB;

        $record = new \stdClass();
        $record->blockinstanceid = $instanceid;
        $record->title           = $data->title;
        $record->intro_text      = $data->intro_text ?? '';
        $record->unlock_date     = $data->unlock_date ?? 0;
        $record->required_level  = $data->required_level ?? 0;
        $record->timemodified    = time();

        if (!empty($data->chapterid)) {
            $DB->get_record(
                'block_playerhud_chapters',
                ['id' => $data->chapterid, 'blockinstanceid' => $instanceid],
                'id',
                MUST_EXIST
            );
            $record->id = $data->chapterid;
            $DB->update_record('block_playerhud_chapters', $record);
            $chapterid = (int) $data->chapterid;
        } else {
            $record->sortorder   = 0;
            $record->timecreated = $record->timemodified;
            $chapterid = (int) $DB->insert_record('block_playerhud_chapters', $record);
        }

        // Place the chapter at the requested position; a non-positive value
        // (no field submitted) appends it to the end of the list.
        $position = (int) ($data->sortorder ?? 0);
        $this->set_chapter_position($chapterid, $instanceid, $position > 0 ? $position : PHP_INT_MAX);

        return $chapterid;
    }

    /**
     * The sort order that puts a new chapter after every other one of the block.
     *
     * Deleting chapters leaves gaps in the numbering, so counting them would place it in the middle.
     *
     * @param int $instanceid Block instance ID.
     * @return int
     */
    public static function next_sortorder(int $instanceid): int {
        global $DB;

        return 1 + (int) $DB->get_field_sql(
            'SELECT MAX(sortorder) FROM {block_playerhud_chapters} WHERE blockinstanceid = ?',
            [$instanceid]
        );
    }

    /**
     * Places a chapter at the given 1-based position and renumbers the list.
     *
     * A position beyond the list length moves the chapter to the end. Only
     * chapters of the given instance are touched, so a foreign id is a no-op.
     *
     * @param int $chapterid The chapter to position.
     * @param int $instanceid The owning block instance ID.
     * @param int $position The 1-based target position.
     * @return void
     */
    private function set_chapter_position(int $chapterid, int $instanceid, int $position): void {
        global $DB;

        $oldorder = $DB->get_records_sql_menu(
            "SELECT id, sortorder FROM {block_playerhud_chapters}
              WHERE blockinstanceid = ?
           ORDER BY sortorder ASC, id ASC",
            [$instanceid]
        );
        $ids = array_map('intval', array_keys($oldorder));
        if (!in_array($chapterid, $ids, true)) {
            return;
        }

        $ids = array_values(array_filter($ids, static fn($id) => $id !== $chapterid));
        $position = max(1, min($position, count($ids) + 1));
        array_splice($ids, $position - 1, 0, [$chapterid]);

        $transaction = $DB->start_delegated_transaction();
        try {
            foreach ($ids as $i => $id) {
                $newsortorder = $i + 1;
                // A move only ever swaps two chapters — skip rows whose position did not
                // actually change, so a reorder writes only the ones that moved instead of
                // rewriting every chapter of the instance on every call.
                if ((int) ($oldorder[$id] ?? -1) !== $newsortorder) {
                    $DB->update_record('block_playerhud_chapters', (object) [
                        'id' => $id,
                        'sortorder' => $newsortorder,
                        'timemodified' => time(),
                    ]);
                }
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
    }

    /**
     * Deletes a chapter together with its scenes and their choices.
     *
     * The chapter must belong to the given block instance. Quests that required finishing the
     * chapter are switched off, since nothing can complete them any more. A chapter that is not
     * there (deleted from another tab, or owned by another instance) is left alone.
     *
     * @param int $chapterid The chapter to delete.
     * @param int $instanceid The owning block instance ID.
     * @return \stdClass[] The quests that were switched off (id, name).
     */
    public function delete_chapter(int $chapterid, int $instanceid): array {
        global $DB;

        $chapter = $DB->get_record('block_playerhud_chapters', ['id' => $chapterid, 'blockinstanceid' => $instanceid]);
        if (!$chapter) {
            return [];
        }

        $sceneids = $DB->get_fieldset_select(
            'block_playerhud_story_nodes',
            'id',
            'chapterid = ?',
            [$chapter->id]
        );

        $transaction = $DB->start_delegated_transaction();
        if ($sceneids) {
            [$insql, $inparams] = $DB->get_in_or_equal($sceneids);
            $DB->delete_records_select('block_playerhud_choices', "nodeid $insql", $inparams);
            scenes::delete_scene_files($instanceid, $sceneids);
        }
        $DB->delete_records('block_playerhud_story_nodes', ['chapterid' => $chapter->id]);
        $DB->delete_records('block_playerhud_chapters', ['id' => $chapter->id, 'blockinstanceid' => $instanceid]);
        $disabled = \block_playerhud\quest::disable_for_removed_targets(
            $instanceid,
            \block_playerhud\quest::TYPE_CHAPTER,
            [(int) $chapter->id]
        );
        $transaction->allow_commit();

        return $disabled;
    }

    /**
     * Deletes several chapters together with their scenes and choices, in one query per child
     * table instead of one delete_chapter() call per chapter.
     *
     * Foreign-instance ids are silently filtered out first, matching delete_chapter()'s own
     * ownership check.
     *
     * @param int[] $chapterids The chapters to delete.
     * @param int $instanceid The owning block instance ID.
     * @return int The number of chapters actually deleted.
     */
    public static function bulk_delete_chapters(array $chapterids, int $instanceid): int {
        global $DB;

        if (empty($chapterids)) {
            return 0;
        }

        [$insql, $inparams] = $DB->get_in_or_equal($chapterids);
        $params = array_merge($inparams, [$instanceid]);
        $chapters = $DB->get_records_select('block_playerhud_chapters', "id $insql AND blockinstanceid = ?", $params);
        if (!$chapters) {
            return 0;
        }

        $validids = array_keys($chapters);
        [$cinsql, $cinparams] = $DB->get_in_or_equal($validids);

        $sceneids = $DB->get_fieldset_select('block_playerhud_story_nodes', 'id', "chapterid $cinsql", $cinparams);

        $transaction = $DB->start_delegated_transaction();
        if ($sceneids) {
            [$sinsql, $sinparams] = $DB->get_in_or_equal($sceneids);
            $DB->delete_records_select('block_playerhud_choices', "nodeid $sinsql", $sinparams);
            scenes::delete_scene_files($instanceid, $sceneids);
        }
        $DB->delete_records_select('block_playerhud_story_nodes', "chapterid $cinsql", $cinparams);
        $DB->delete_records_select('block_playerhud_chapters', "id $cinsql", $cinparams);
        \block_playerhud\quest::disable_for_removed_targets(
            $instanceid,
            \block_playerhud\quest::TYPE_CHAPTER,
            $validids
        );
        $transaction->allow_commit();

        return count($validids);
    }

    /**
     * Moves a chapter one position up or down within its block instance.
     *
     * Reorders against the full ordered list and renumbers every chapter
     * sequentially, so it works even when chapters share a sort order (legacy
     * data). The chapter must belong to the instance; moving past either end is
     * a no-op.
     *
     * @param int $chapterid The chapter to move.
     * @param int $instanceid The owning block instance ID.
     * @param string $direction Either 'up' or 'down'.
     * @return void
     */
    public function move_chapter(int $chapterid, int $instanceid, string $direction): void {
        global $DB;

        $ids = array_map('intval', $DB->get_fieldset_sql(
            "SELECT id FROM {block_playerhud_chapters}
              WHERE blockinstanceid = ?
           ORDER BY sortorder ASC, id ASC",
            [$instanceid]
        ));

        $index = array_search($chapterid, $ids, true);
        if ($index === false) {
            return;
        }

        // Position is 1-based (index + 1); up moves one slot earlier, down one later.
        $position = ($direction === 'up') ? $index : $index + 2;
        $this->set_chapter_position($chapterid, $instanceid, $position);
    }
}
