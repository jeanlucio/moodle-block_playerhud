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
 * Controller for scene listing, creation, and editing.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scenes {
    /** @var int Upper bound for a client-supplied 'repeats' counter — see the two read points below. */
    const MAX_REPEATS = 50;

    /** @var int Length of the choice text column (block_playerhud_choices.text). */
    const CHOICE_TEXT_MAX = 255;

    /** @var string File area holding the images of a scene's content, with the scene ID as item ID. */
    const FILEAREA = 'scene_content';

    /**
     * Options for the scene content editor: images go to the scene's own file area in the
     * block context, so they are served by block_playerhud_pluginfile() and follow the block
     * through backup and restore.
     *
     * @param \context $context The block context.
     * @param int $maxbytes Largest file size allowed, usually the course limit.
     * @return array Editor options for the form element and the file API.
     */
    public static function editor_options(\context $context, int $maxbytes): array {
        global $CFG;

        // EDITOR_UNLIMITED_FILES lives in formslib.php, which a page only loads with its first
        // form; the options are built before the scene form exists.
        require_once($CFG->libdir . '/formslib.php');

        return [
            'maxfiles'       => EDITOR_UNLIMITED_FILES,
            'maxbytes'       => $maxbytes,
            'context'        => $context,
            'subdirs'        => 0,
            'noclean'        => false,
            'accepted_types' => ['web_image'],
            // Without it, an image taken out of the text stays stored, and is backed up, forever.
            'removeorphaneddrafts' => true,
        ];
    }

    /**
     * Deletes the images stored in the content of the given scenes.
     *
     * @param int $instanceid The block instance the scenes belong to.
     * @param int[] $sceneids The scenes whose images are removed.
     * @return void
     */
    public static function delete_scene_files(int $instanceid, array $sceneids): void {
        global $DB;

        if (!$sceneids) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($sceneids, SQL_PARAMS_NAMED, 'scenefile');
        get_file_storage()->delete_area_files_select(
            \block_playerhud\utils::get_block_context($instanceid)->id,
            'block_playerhud',
            self::FILEAREA,
            $insql,
            $params
        );
    }

    /**
     * Clamps a client-supplied 'repeats' counter so it can never drive an unbounded loop —
     * shared by both read points in this class, since a form re-render and a real submission
     * must cover the same range.
     *
     * @param int $requested The raw value read from the request.
     * @return int The clamped value, never exceeding MAX_REPEATS.
     */
    protected static function clamp_repeats(int $requested): int {
        return min(self::MAX_REPEATS, $requested);
    }

    /**
     * Builds the plain-text preview of a scene shown in the scene list.
     *
     * The result is plain text, not HTML: the template escapes it once. Entities that the
     * editor stored (&amp;, &nbsp;, &#039;) are decoded first so they do not show up literally,
     * and the cut counts characters, not bytes, so a multibyte letter is never split.
     *
     * @param string $content The stored scene HTML.
     * @return string Up to 100 characters of text.
     */
    public static function snippet(string $content): string {
        $text = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text));

        return \core_text::substr($text, 0, 100);
    }

    /**
     * Deletes a scene and leaves nothing pointing at it.
     *
     * Choices of other scenes that led to the deleted one now end the chapter (next_nodeid 0),
     * and any student whose saved path went through it loses that step, so the chapter resumes
     * from the previous scene instead of failing with "scene not found".
     *
     * @param int $nodeid The scene to delete.
     * @param int $chapterid The chapter the scene must belong to.
     * @param int $instanceid The owning block instance ID.
     * @return bool True when a scene was deleted.
     */
    public function delete_scene(int $nodeid, int $chapterid, int $instanceid): bool {
        global $DB;

        $chapter = $DB->get_record(
            'block_playerhud_chapters',
            ['id' => $chapterid, 'blockinstanceid' => $instanceid]
        );
        $node = $chapter ? $DB->get_record('block_playerhud_story_nodes', ['id' => $nodeid, 'chapterid' => $chapterid]) : false;
        if (!$node) {
            return false;
        }

        $transaction = $DB->start_delegated_transaction();

        $DB->delete_records('block_playerhud_choices', ['nodeid' => $nodeid]);
        // The timestamp goes first: once next_nodeid is zeroed these rows no longer match.
        $DB->set_field('block_playerhud_choices', 'timemodified', time(), ['next_nodeid' => $nodeid]);
        $DB->set_field('block_playerhud_choices', 'next_nodeid', 0, ['next_nodeid' => $nodeid]);
        $DB->delete_records('block_playerhud_story_nodes', ['id' => $nodeid]);
        self::delete_scene_files($instanceid, [$nodeid]);

        // The saved path is JSON, so a text match only narrows the rows and the exact check
        // happens on the decoded map.
        $candidates = $DB->get_records_select(
            'block_playerhud_rpg_progress',
            'blockinstanceid = :instanceid AND ' . $DB->sql_like('current_nodes', ':nodeid'),
            ['instanceid' => $instanceid, 'nodeid' => '%' . $nodeid . '%']
        );
        foreach ($candidates as $progress) {
            $map = json_decode((string) $progress->current_nodes, true);
            $path = is_array($map) ? ($map[$chapterid] ?? null) : null;
            $path = is_array($path) ? $path : (($path === null) ? [] : [$path]);
            if (!in_array($nodeid, array_map('intval', $path), true)) {
                continue;
            }

            $path = array_values(array_filter($path, static fn($id) => (int) $id !== $nodeid));
            if ($path) {
                $map[$chapterid] = $path;
            } else {
                unset($map[$chapterid]);
            }
            $DB->update_record('block_playerhud_rpg_progress', (object) [
                'id' => $progress->id,
                'current_nodes' => json_encode($map),
                'timemodified' => time(),
            ]);
        }

        $transaction->allow_commit();

        return true;
    }

    /**
     * Renders the scene management list for a chapter.
     *
     * @return string HTML output.
     */
    public function view_manage_page(): string {
        global $DB, $PAGE, $OUTPUT;

        $courseid   = required_param('courseid', PARAM_INT);
        $instanceid = required_param('instanceid', PARAM_INT);
        $chapterid  = required_param('chapterid', PARAM_INT);
        $action     = optional_param('action', '', PARAM_ALPHANUMEXT);
        $nodeid     = optional_param('nodeid', 0, PARAM_INT);

        $course  = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);

        require_login($course);
        $context = \block_playerhud\utils::get_block_context($instanceid);
        require_capability('block/playerhud:manage', $context);
        wizard::require_course_matches_instance($context, $courseid);

        // Read only after the access checks: a different error for a missing chapter would tell anyone which ids exist.
        $chapter = $DB->get_record(
            'block_playerhud_chapters',
            ['id' => $chapterid, 'blockinstanceid' => $instanceid],
            '*',
            MUST_EXIST
        );

        $baseurl = new moodle_url('/blocks/playerhud/manage_scenes.php', [
            'courseid'   => $courseid,
            'instanceid' => $instanceid,
            'chapterid'  => $chapterid,
        ]);

        $PAGE->set_url($baseurl);
        $PAGE->set_title(format_string($chapter->title));
        $PAGE->set_heading(format_string($course->fullname));
        $PAGE->set_context($context);
        $PAGE->set_pagelayout('incourse');

        if ($action === 'delete_scene' && $nodeid && confirm_sesskey()) {
            $this->delete_scene($nodeid, $chapterid, $instanceid);
            redirect(
                $baseurl,
                get_string('scene_deleted', 'block_playerhud'),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }

        $chaptersurl = new moodle_url('/blocks/playerhud/manage.php', [
            'id'         => $courseid,
            'instanceid' => $instanceid,
            'tab'        => 'chapters',
        ]);

        $newsceneurl = new moodle_url('/blocks/playerhud/edit_scene.php', [
            'courseid'   => $courseid,
            'instanceid' => $instanceid,
            'chapterid'  => $chapterid,
        ]);

        $scenes = $DB->get_records('block_playerhud_story_nodes', ['chapterid' => $chapterid], 'id ASC');

        $choicesbynode = [];
        if ($scenes) {
            $nodeids = array_keys($scenes);
            [$insql, $inparams] = $DB->get_in_or_equal($nodeids);
            $allchoices = $DB->get_records_select('block_playerhud_choices', "nodeid $insql", $inparams);
            foreach ($allchoices as $choice) {
                $choicesbynode[(int) $choice->nodeid][] = $choice;
            }
        }

        $itemnames  = $DB->get_records_menu('block_playerhud_items', ['blockinstanceid' => $instanceid], '', 'id, name');
        $classnames = $DB->get_records_menu('block_playerhud_classes', ['blockinstanceid' => $instanceid], '', 'id, name');

        $scenesdata = [];
        foreach ($scenes as $scene) {
            $choices    = $choicesbynode[$scene->id] ?? [];
            $flagbadges = $this->build_flag_badges($choices, $itemnames, $classnames);
            $editurl    = new moodle_url('/blocks/playerhud/edit_scene.php', [
                'courseid'   => $courseid,
                'instanceid' => $instanceid,
                'chapterid'  => $chapterid,
                'nodeid'     => $scene->id,
            ]);
            $deleteurl  = new moodle_url($baseurl, [
                'action'  => 'delete_scene',
                'nodeid'  => $scene->id,
                'sesskey' => sesskey(),
            ]);

            $scenesdata[] = [
                'id_label'        => get_string('scene_number', 'block_playerhud', (int) $scene->id),
                'is_start'        => (bool) $scene->is_start,
                'str_start_badge' => get_string('scene_start_badge', 'block_playerhud'),
                'snippet'         => self::snippet($scene->content),
                'choice_count'    => count($choices),
                'str_choices'     => get_string('choices_hdr', 'block_playerhud'),
                'flag_badges'     => $flagbadges,
                'has_any_flags'   => !empty($flagbadges),
                'url_edit'        => $editurl->out(false),
                'str_edit'        => get_string('edit'),
                'url_delete'      => $deleteurl->out(false),
                'str_delete'      => get_string('delete'),
                // Plain text: the template escapes it once and the script shows it with textContent.
                'confirm_msg'     => get_string('scene_delete_confirm', 'block_playerhud'),
            ];
        }

        $templatedata = [
            'back_url'                 => $chaptersurl->out(false),
            'str_back'                 => get_string('back_to_chapters', 'block_playerhud'),
            'str_scene_editor'         => get_string('scene_editor', 'block_playerhud'),
            'chapter_title'            => \block_playerhud\utils::plain_string($chapter->title),
            'new_scene_url'            => $newsceneurl->out(false),
            'str_new'                  => get_string('scene_new', 'block_playerhud'),
            'has_scenes'               => !empty($scenesdata),
            'scenes'                   => $scenesdata,
            'str_empty'                => get_string('scenes_empty', 'block_playerhud'),
            'str_confirm_delete_title' => get_string('confirm_delete', 'block_playerhud'),
            'str_cancel'               => get_string('cancel', 'block_playerhud'),
            'str_close'                => get_string('close', 'block_playerhud'),
            'str_delete'               => get_string('delete'),
        ];

        $PAGE->requires->js_call_amd('block_playerhud/manage_story', 'initSceneDelete');

        $output  = $OUTPUT->header();
        $output .= $OUTPUT->render_from_template('block_playerhud/manage_scenes', $templatedata);
        $output .= $OUTPUT->footer();
        return $output;
    }

    /**
     * Handles the create/edit form for a story scene (node) with its choices.
     *
     * @return string HTML output.
     */
    public function handle_edit_form(): string {
        global $DB, $PAGE, $OUTPUT;

        $courseid   = required_param('courseid', PARAM_INT);
        $instanceid = required_param('instanceid', PARAM_INT);
        $chapterid  = required_param('chapterid', PARAM_INT);
        $nodeid     = optional_param('nodeid', 0, PARAM_INT);

        $course  = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);

        require_login($course);
        $context = \block_playerhud\utils::get_block_context($instanceid);
        require_capability('block/playerhud:manage', $context);
        wizard::require_course_matches_instance($context, $courseid);

        // Read only after the access checks: a different error for a missing chapter would tell anyone which ids exist.
        $DB->get_record(
            'block_playerhud_chapters',
            ['id' => $chapterid, 'blockinstanceid' => $instanceid],
            '*',
            MUST_EXIST
        );

        $scenesurl = new moodle_url('/blocks/playerhud/manage_scenes.php', [
            'courseid'   => $courseid,
            'instanceid' => $instanceid,
            'chapterid'  => $chapterid,
        ]);

        $pageurl = new moodle_url('/blocks/playerhud/edit_scene.php', [
            'courseid'   => $courseid,
            'instanceid' => $instanceid,
            'chapterid'  => $chapterid,
        ]);
        if ($nodeid) {
            $pageurl->param('nodeid', $nodeid);
        }

        $PAGE->set_url($pageurl);
        $PAGE->set_title(get_string('scene_editor', 'block_playerhud'));
        $PAGE->set_heading(format_string($course->fullname));
        $PAGE->set_context($context);
        $PAGE->set_pagelayout('incourse');

        $existingchoices = [];
        if ($nodeid) {
            // Only load choices if the node actually belongs to the validated chapter.
            $nodebelongs = $DB->record_exists(
                'block_playerhud_story_nodes',
                ['id' => $nodeid, 'chapterid' => $chapterid]
            );
            if ($nodebelongs) {
                $existingchoices = array_values(
                    $DB->get_records('block_playerhud_choices', ['nodeid' => $nodeid], 'id ASC')
                );
            }
        }

        $currentdata = [];
        foreach ($existingchoices as $idx => $ch) {
            $currentdata["choice_text_$idx"]      = $ch->text;
            $currentdata["choice_next_$idx"]      = $ch->next_nodeid;
            $currentdata["choice_req_class_$idx"] = $ch->req_class_id ?? 0;
            $currentdata["choice_req_karma_$idx"] = $ch->req_karma_min ?? 0;
            $currentdata["choice_karma_$idx"]     = $ch->karma_delta;
            $currentdata["choice_set_class_$idx"] = $ch->set_class_id;
            $currentdata["choice_cost_$idx"]      = $ch->cost_itemid;
            $currentdata["choice_cost_qty_$idx"]  = max(1, (int) $ch->cost_item_qty);
        }

        // The choice slots are plain HTML, not form elements, so the form does not put back what was typed when it
        // shows itself again (one more slot asked for, or a field that did not pass validation): it is read here.
        $adding = optional_param('add_choice_btn', false, PARAM_BOOL);
        $postedrepeats = optional_param('repeats', $adding ? 3 : 0, PARAM_INT);
        if ($postedrepeats > 0) {
            // Clamped: 'repeats' is client-supplied and directly drives this loop's iteration
            // count, each pass reading 8 more optional_param() values into $currentdata —
            // reachable via a plain GET (no sesskey), before the form is ever submitted.
            $slots = self::clamp_repeats($postedrepeats) + ($adding ? 1 : 0);
            for ($k = 0; $k < $slots; $k++) {
                $currentdata["choice_text_$k"]      = optional_param("choice_text_$k", '', PARAM_TEXT);
                $currentdata["choice_next_$k"]      = optional_param("choice_next_$k", 0, PARAM_INT);
                $currentdata["choice_req_class_$k"] = optional_param("choice_req_class_$k", 0, PARAM_INT);
                $currentdata["choice_req_karma_$k"] = optional_param("choice_req_karma_$k", 0, PARAM_INT);
                $currentdata["choice_karma_$k"]     = optional_param("choice_karma_$k", 0, PARAM_INT);
                $currentdata["choice_set_class_$k"] = optional_param("choice_set_class_$k", 0, PARAM_INT);
                $currentdata["choice_cost_$k"]      = optional_param("choice_cost_$k", 0, PARAM_INT);
                $currentdata["choice_cost_qty_$k"]  = optional_param("choice_cost_qty_$k", 1, PARAM_INT);
            }
        }

        $editoroptions = self::editor_options($context, (int) $course->maxbytes);

        $mform = new \block_playerhud\form\edit_scene_form(null, [
            'chapterid'        => $chapterid,
            'instanceid'       => $instanceid,
            'nodeid'           => $nodeid,
            'db_choices_count' => count($existingchoices) + 1,
            'current_data'     => $currentdata,
            'editoroptions'    => $editoroptions,
        ]);

        if ($nodeid && !$mform->is_submitted()) {
            $node = $DB->get_record(
                'block_playerhud_story_nodes',
                ['id' => $nodeid, 'chapterid' => $chapterid],
                '*',
                MUST_EXIST
            );
            $node->contentformat = FORMAT_HTML;
            $node = file_prepare_standard_editor(
                $node,
                'content',
                $editoroptions,
                $context,
                'block_playerhud',
                self::FILEAREA,
                $nodeid
            );
            $formdata = array_merge($currentdata, [
                'courseid'       => $courseid,
                'instanceid'     => $instanceid,
                'chapterid'      => $chapterid,
                'nodeid'         => $nodeid,
                'content_editor' => $node->content_editor,
                'is_start'       => (int) $node->is_start,
            ]);
            $mform->set_data($formdata);
        } else if (!$mform->is_submitted()) {
            $blank = file_prepare_standard_editor(
                (object) ['content' => '', 'contentformat' => FORMAT_HTML],
                'content',
                $editoroptions,
                $context,
                'block_playerhud',
                self::FILEAREA,
                null
            );
            $mform->set_data([
                'courseid'       => $courseid,
                'instanceid'     => $instanceid,
                'chapterid'      => $chapterid,
                'nodeid'         => 0,
                'content_editor' => $blank->content_editor,
            ]);
        }

        if ($mform->is_cancelled()) {
            redirect($scenesurl);
        } else if ($data = $mform->get_data()) {
            // Cleaned while image sources are still draft-file URLs, before the file API turns
            // them into @@PLUGINFILE@@ links.
            $data->content_editor['text'] = \block_playerhud\utils::sanitize_scene_content(
                (string) $data->content_editor['text']
            );

            $record            = new \stdClass();
            $record->chapterid = $chapterid;
            $record->is_start  = (int) $data->is_start;
            $record->timemodified = time();

            // The scene, its starting flag and its choices are replaced together: a failure
            // half-way must not leave the scene without the choices it had.
            $transaction = $DB->start_delegated_transaction();
            try {
                if ($data->nodeid) {
                    // Verify the node belongs to the validated chapter before updating.
                    $DB->get_record(
                        'block_playerhud_story_nodes',
                        ['id' => $data->nodeid, 'chapterid' => $chapterid],
                        'id',
                        MUST_EXIST
                    );
                    $currentnodeid = (int) $data->nodeid;
                    $DB->delete_records('block_playerhud_choices', ['nodeid' => $currentnodeid]);
                } else {
                    $record->content     = '';
                    $record->timecreated = $record->timemodified;
                    $currentnodeid = (int) $DB->insert_record('block_playerhud_story_nodes', $record);
                }

                // The images are saved once the scene has its ID, which is the file area's item ID.
                $data = file_postupdate_standard_editor(
                    $data,
                    'content',
                    $editoroptions,
                    $context,
                    'block_playerhud',
                    self::FILEAREA,
                    $currentnodeid
                );
                $record->id      = $currentnodeid;
                $record->content = $data->content;
                $DB->update_record('block_playerhud_story_nodes', $record);

                // A chapter has one starting scene: marking this one as the start takes the mark
                // off the others, otherwise students begin at whichever the database returns first.
                // Only the scene that actually loses the mark changes, and the timestamp goes first:
                // once is_start is zeroed the row no longer matches.
                if ($record->is_start) {
                    $otherstart = 'chapterid = :chapterid AND id <> :nodeid AND is_start = 1';
                    $otherparams = ['chapterid' => $chapterid, 'nodeid' => $currentnodeid];
                    $DB->set_field_select('block_playerhud_story_nodes', 'timemodified', time(), $otherstart, $otherparams);
                    $DB->set_field_select('block_playerhud_story_nodes', 'is_start', 0, $otherstart, $otherparams);
                }

                // Clamped for the same reason as the add_choice_btn branch above — the sesskey
                // check inside get_data() guards against CSRF, not against an oversized value from
                // the form's own authenticated submitter.
                $repeatscount = self::clamp_repeats(optional_param('repeats', 0, PARAM_INT));

                $submittedchoices = [];
                for ($i = 0; $i < $repeatscount; $i++) {
                    $submittedchoices[] = [
                        'text'          => optional_param("choice_text_$i", '', PARAM_TEXT),
                        'next_nodeid'   => optional_param("choice_next_$i", 0, PARAM_INT),
                        'req_class_id'  => optional_param("choice_req_class_$i", 0, PARAM_INT),
                        'req_karma_min' => optional_param("choice_req_karma_$i", 0, PARAM_INT),
                        'karma_delta'   => optional_param("choice_karma_$i", 0, PARAM_INT),
                        'set_class_id'  => optional_param("choice_set_class_$i", 0, PARAM_INT),
                        'cost_itemid'   => optional_param("choice_cost_$i", 0, PARAM_INT),
                        'cost_item_qty' => optional_param("choice_cost_qty_$i", 1, PARAM_INT),
                    ];
                }

                $this->save_choices($currentnodeid, $chapterid, $instanceid, $submittedchoices);
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }

            redirect(
                $scenesurl,
                get_string('scene_saved', 'block_playerhud'),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }

        $output  = $OUTPUT->header();
        $output .= $OUTPUT->heading(get_string('scene_editor', 'block_playerhud'));
        $output .= $mform->render();
        $output .= $OUTPUT->footer();
        return $output;
    }

    /**
     * Persists the submitted choices for a story node.
     *
     * Each target id (next node, required/granted class, cost item) is validated
     * against the ids belonging to the chapter/instance, so an unknown id falls
     * back to zero. A next-node value of -1 creates a fresh follow-up node and -2
     * reuses the previously created one (or a fallback).
     *
     * @param int $nodeid The node the choices belong to.
     * @param int $chapterid The owning chapter, used to scope and create nodes.
     * @param int $instanceid The block instance, used to scope classes and items.
     * @param array $submittedchoices List of choice rows keyed by field name.
     * @return void
     */
    public function save_choices(int $nodeid, int $chapterid, int $instanceid, array $submittedchoices): void {
        global $DB;

        $validnodeids = array_map('intval', $DB->get_fieldset_select(
            'block_playerhud_story_nodes',
            'id',
            'chapterid = ?',
            [$chapterid]
        ));
        $validclassids = array_map('intval', $DB->get_fieldset_select(
            'block_playerhud_classes',
            'id',
            'blockinstanceid = ?',
            [$instanceid]
        ));
        $validitemids = array_map('intval', $DB->get_fieldset_select(
            'block_playerhud_items',
            'id',
            'blockinstanceid = ?',
            [$instanceid]
        ));

        $previousdestid = 0;

        foreach ($submittedchoices as $submitted) {
            // Cut to the column: the form limits the field too, but a request can bypass it, and
            // an oversized value would fail the insert after the old choices were deleted.
            $textval = \core_text::substr((string) ($submitted['text'] ?? ''), 0, self::CHOICE_TEXT_MAX);
            if (trim($textval) === '') {
                continue;
            }

            $ch               = new \stdClass();
            $ch->nodeid       = $nodeid;
            $ch->text         = $textval;
            $ch->timecreated  = time();
            $ch->timemodified = $ch->timecreated;

            $rawnextid = (int) ($submitted['next_nodeid'] ?? 0);
            if ($rawnextid === -1) {
                $content         = get_string('scene_auto_from', 'block_playerhud', $textval);
                $ch->next_nodeid = $this->create_followup_node($chapterid, $content);
                $previousdestid  = $ch->next_nodeid;
            } else if ($rawnextid === -2) {
                if ($previousdestid > 0) {
                    $ch->next_nodeid = $previousdestid;
                } else {
                    $content         = get_string('scene_auto_fallback', 'block_playerhud');
                    $ch->next_nodeid = $this->create_followup_node($chapterid, $content);
                    $previousdestid  = $ch->next_nodeid;
                }
            } else {
                $ch->next_nodeid = in_array($rawnextid, $validnodeids, true) ? $rawnextid : 0;
                $previousdestid  = $ch->next_nodeid;
            }

            $reqclassid        = (int) ($submitted['req_class_id'] ?? 0);
            $setclassid        = (int) ($submitted['set_class_id'] ?? 0);
            $costitemid        = (int) ($submitted['cost_itemid'] ?? 0);
            $ch->req_class_id  = in_array($reqclassid, $validclassids, true) ? $reqclassid : 0;
            // Karma stops at +-999, so a requirement beyond that could never be met.
            $ch->req_karma_min = \block_playerhud\game::clamp_karma((int) ($submitted['req_karma_min'] ?? 0));
            $ch->karma_delta   = \block_playerhud\game::clamp_karma((int) ($submitted['karma_delta'] ?? 0));
            $ch->set_class_id  = in_array($setclassid, $validclassids, true) ? $setclassid : 0;
            $ch->cost_itemid   = in_array($costitemid, $validitemids, true) ? $costitemid : 0;
            $ch->cost_item_qty = max(1, (int) ($submitted['cost_item_qty'] ?? 1));

            $DB->insert_record('block_playerhud_choices', $ch);
        }
    }

    /**
     * Creates an empty follow-up story node in the chapter.
     *
     * @param int $chapterid The owning chapter.
     * @param string $content The node content.
     * @return int The new node ID.
     */
    private function create_followup_node(int $chapterid, string $content): int {
        global $DB;

        $node            = new \stdClass();
        $node->chapterid = $chapterid;
        $node->content   = $content;
        $node->is_start  = 0;
        $node->timecreated  = time();
        $node->timemodified = $node->timecreated;

        return (int) $DB->insert_record('block_playerhud_story_nodes', $node);
    }

    /**
     * Builds the summary badges (with actual values) for a scene's choices.
     *
     * Purely in-memory: takes the choice records already fetched in bulk for
     * the whole chapter, so it does not issue any DB call itself.
     *
     * @param array $choices Raw choice records belonging to the scene.
     * @param array $itemnames Map of itemid => name for the block instance.
     * @param array $classnames Map of classid => name for the block instance.
     * @return array[] List of badges, each with css, icon and label keys.
     */
    private function build_flag_badges(array $choices, array $itemnames, array $classnames): array {
        $costvalues        = [];
        $reqclassvalues    = [];
        $reqkarmavalues    = [];
        $karmaimpactvalues = [];
        $setclassvalues    = [];

        foreach ($choices as $choice) {
            $costitemid = (int) $choice->cost_itemid;
            if ($costitemid > 0 && isset($itemnames[$costitemid])) {
                $qty = max(1, (int) $choice->cost_item_qty);
                $costvalues[$qty . 'x ' . \block_playerhud\utils::plain_string($itemnames[$costitemid])] = true;
            }

            $reqclassid = (int) $choice->req_class_id;
            if ($reqclassid > 0 && isset($classnames[$reqclassid])) {
                $reqclassvalues[\block_playerhud\utils::plain_string($classnames[$reqclassid])] = true;
            }

            $reqkarmamin = (int) $choice->req_karma_min;
            if ($reqkarmamin !== 0) {
                $reqkarmavalues[(string) $reqkarmamin] = true;
            }

            $karmadelta = (int) $choice->karma_delta;
            if ($karmadelta !== 0) {
                $karmaimpactvalues[sprintf('%+d', $karmadelta)] = true;
            }

            $setclassid = (int) $choice->set_class_id;
            if ($setclassid > 0 && isset($classnames[$setclassid])) {
                $setclassvalues[\block_playerhud\utils::plain_string($classnames[$setclassid])] = true;
            }
        }

        $badges = [];
        $this->append_type_badge($badges, $costvalues, 'bg-primary', 'fa-cube', 'scene_flag_cost_item');
        $this->append_type_badge($badges, $reqclassvalues, 'bg-info', 'fa-user-secret', 'scene_flag_req_class');
        $this->append_type_badge(
            $badges,
            $reqkarmavalues,
            'bg-warning ph-scene-flag-warning',
            'fa-balance-scale',
            'scene_flag_req_karma'
        );
        $this->append_type_badge($badges, $karmaimpactvalues, 'bg-dark', 'fa-balance-scale', 'scene_flag_karma_impact');
        $this->append_type_badge($badges, $setclassvalues, 'bg-success', 'fa-user-secret', 'scene_flag_set_class');

        return $badges;
    }

    /**
     * Appends one badge summarising all distinct values seen for a flag type.
     *
     * @param array $badges Badge list, passed by reference.
     * @param array $values Set of distinct value strings for this type, keyed by value.
     * @param string $css Bootstrap badge background class(es).
     * @param string $icon Font Awesome icon class suffix.
     * @param string $stringkey Lang string key, expecting a single {$a} placeholder.
     * @return void
     */
    private function append_type_badge(array &$badges, array $values, string $css, string $icon, string $stringkey): void {
        if (empty($values)) {
            return;
        }
        $label    = get_string($stringkey, 'block_playerhud', implode(', ', array_keys($values)));
        $badges[] = ['css' => $css, 'icon' => $icon, 'label' => $label];
    }
}
