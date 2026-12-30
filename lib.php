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
 * Library of functions for the PlayerHUD block.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Serves module files (images for items, classes, etc).
 *
 * @param stdClass $course The course object.
 * @param stdClass $birecord The block instance record.
 * @param context $context The block context.
 * @param string $filearea The file area (e.g., 'item_image').
 * @param array $args Extra arguments (usually item ID).
 * @param bool $forcedownload Whether to force download.
 * @param array $options Additional options.
 * @return bool|void False if file not found, otherwise serves file.
 */
function block_playerhud_pluginfile($course, $birecord, $context, $filearea, $args, $forcedownload, array $options = []) {
    // 1. Context Check: Ensure we are in a block context.
    if ($context->contextlevel != CONTEXT_BLOCK) {
        return false;
    }

    // 2. Permission Check: User must be logged in to the course to see assets.
    require_login($course);

    // 2b. The viewer must actually be allowed to see this block instance — capability-denied
    // or hidden blocks must not leak item/class art through the file-serving path, mirroring
    // the same pair of checks block_playerhud_myprofile_navigation() already applies.
    require_capability('block/playerhud:view', $context);
    require_capability('moodle/block:view', $context);

    // 3. Scene images are served by name, since one scene can hold several of them; the other
    // areas keep a single image per item ID.
    if ($filearea === \block_playerhud\controller\scenes::FILEAREA) {
        $itemid = (int) array_shift($args);
        $filename = array_pop($args);
        $filepath = $args ? '/' . implode('/', $args) . '/' : '/';
        $file = get_file_storage()->get_file($context->id, 'block_playerhud', $filearea, $itemid, $filepath, $filename);
        if (!$file || $file->is_directory()) {
            return false;
        }
        send_stored_file($file, null, 0, $forcedownload, $options);
    }

    // 4. Validate File Areas.
    $validareas = ['item_image'];
    for ($i = 1; $i <= 5; $i++) {
        $validareas[] = 'class_image_' . $i;
    }

    if (!in_array($filearea, $validareas)) {
        return false;
    }

    // 5. Retrieve File.
    $itemid = (int)array_shift($args);

    $fs = get_file_storage();

    $files = $fs->get_area_files(
        $context->id,
        'block_playerhud',
        $filearea,
        $itemid,
        'sortorder DESC, id DESC',
        false // Exclude directories.
    );

    $filetoserve = null;
    foreach ($files as $f) {
        $filetoserve = $f;
        break;
    }

    if (!$filetoserve) {
        return false;
    }

    // 6. Serve the file.
    send_stored_file($filetoserve, 0, 0, true, $options);
}

/**
 * Adds a PlayerHUD section to the user profile page.
 *
 * Only shown when viewing a profile within a course that has a PlayerHUD block
 * and the student has gamification enabled; classmates see it once the student
 * answered the notice that they do.
 *
 * @param \core_user\output\myprofile\tree $tree The profile navigation tree.
 * @param stdClass $user The user being viewed.
 * @param bool $iscurrentuser True if the viewer is viewing their own profile.
 * @param stdClass|null $course The current course, or null outside course context.
 */
function block_playerhud_myprofile_navigation(
    \core_user\output\myprofile\tree $tree,
    stdClass $user,
    bool $iscurrentuser,
    ?stdClass $course
): void {
    global $DB, $OUTPUT, $PAGE;

    if (empty($course) || (int)$course->id === (int)SITEID) {
        return;
    }

    $coursecontext = \context_course::instance($course->id);
    $instances = $DB->get_records(
        'block_instances',
        ['blockname' => 'playerhud', 'parentcontextid' => $coursecontext->id],
        'id DESC',
        'id',
        0,
        1
    );

    if (empty($instances)) {
        return;
    }

    $instance = reset($instances);
    $blockcontext = \context_block::instance($instance->id);

    // The viewer must actually be allowed to see this block instance — capability-denied or
    // hidden blocks must not leak gamification data through the profile page, a surface that
    // bypasses the block's own visibility entirely otherwise.
    if (!has_capability('block/playerhud:view', $blockcontext) || !has_capability('moodle/block:view', $blockcontext)) {
        return;
    }

    $player = $DB->get_record('block_playerhud_user', [
        'blockinstanceid' => $instance->id,
        'userid' => $user->id,
    ]);

    if (!$player || !$player->enable_gamification) {
        return;
    }

    // Classmates see the section only once the student answered the notice that they do
    // (MILESTONE_RANKING); the student and the Game Master always see it. The profile does not
    // depend on the leaderboard otherwise: neither the teacher turning the ranking off
    // (enable_ranking) nor a student hiding from it (ranking_visibility) changes who sees it. The
    // one opt-out that removes a student from it is enable_gamification, checked above, which takes
    // them out of the profile and the leaderboard alike.
    $told = (int)$player->milestones & \block_playerhud\game::MILESTONE_RANKING;
    if (!$iscurrentuser && !$told && !has_capability('block/playerhud:manage', $blockcontext)) {
        return;
    }

    $content = new \block_playerhud\output\profile_content((int)$instance->id, (int)$user->id);
    $data = $content->export_for_template($OUTPUT);
    $html = $OUTPUT->render_from_template('block_playerhud/profile_content', $data);

    if (trim($html) === '') {
        return;
    }

    if (!empty($data->hasitems)) {
        $PAGE->requires->js_call_amd('block_playerhud/profile_items', 'init', [[
            'strings' => [
                'last_collected' => get_string('last_collected', 'block_playerhud'),
            ],
        ]]);
    }

    $category = new \core_user\output\myprofile\category(
        'playerhud',
        get_string('pluginname', 'block_playerhud'),
        null
    );
    $tree->add_category($category);

    $node = new \core_user\output\myprofile\node('playerhud', 'playerhud', '', null, null, $html);
    $tree->add_node($node);
}

/**
 * Fetches Drop details using the hash CODE and instance ID.
 *
 * @param string $code The alphanumeric code (e.g. 3C815F).
 * @param int $blockinstanceid The block instance ID to ensure uniqueness.
 * @return stdClass|false The detailed drop object or false.
 */
function block_playerhud_get_drop_details_by_code($code, $blockinstanceid) {
    global $DB;

    // We add AND d.blockinstanceid = :bi to avoid collision with restored backups.
    $sql = "SELECT d.id as dropid, d.maxusage, d.value, d.respawntime, d.blockinstanceid,
                   i.id as itemid, i.name as itemname, i.image, i.xp, i.description,
                   i.secret, i.required_class_id
              FROM {block_playerhud_drops} d
              JOIN {block_playerhud_items} i ON d.itemid = i.id
             WHERE d.code = :code
               AND d.blockinstanceid = :bi
               AND i.enabled = 1";

    return $DB->get_record_sql($sql, ['code' => $code, 'bi' => $blockinstanceid]);
}

/**
 * Checks if content (item or quest) is visible for the user's class.
 *
 * @param string $requiredclassids IDs of allowed classes (e.g. "1,2" or "0").
 * @param int $userclassid Current user class ID.
 * @return bool True if visible.
 */
function block_playerhud_is_visible_for_class($requiredclassids, $userclassid) {
    return \block_playerhud\utils::is_visible_for_class((string) $requiredclassids, (int) $userclassid);
}

/**
 * Adds the PlayerHUD's checks to Site administration > Reports > Security checks.
 *
 * @return \core\check\check[]
 */
function block_playerhud_security_checks(): array {
    return [new \block_playerhud\check\keys_encrypted()];
}
