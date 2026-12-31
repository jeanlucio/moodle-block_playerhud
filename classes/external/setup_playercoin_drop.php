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
 * Web service to create an infinite PlayerCoin drop in the course news forum.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_value;
use core_external\external_single_structure;

/**
 * External API to create an infinite drop for the PlayerCoin in the course news forum.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setup_playercoin_drop extends external_api {
    /**
     * Parameters for setup_playercoin_drop.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'instanceid' => new external_value(PARAM_INT, 'Block instance ID'),
            'courseid'   => new external_value(PARAM_INT, 'Course ID'),
            'itemid'     => new external_value(PARAM_INT, 'PlayerCoin item ID'),
        ]);
    }

    /**
     * Creates the PlayerCoin's infinite drop without placing it anywhere.
     *
     * Shared by execute(), which then writes its shortcode into the news forum, and by the
     * wizard, which creates the drop even when it is told not to place it, so the item always
     * has a drop waiting in "Distribute drops". Callers check permissions and ownership first.
     *
     * @param int $instanceid Block instance ID.
     * @param int $itemid PlayerCoin item ID, already verified to belong to the instance.
     * @return array{dropid: int, code: string} The new drop and its code.
     */
    public static function create_drop(int $instanceid, int $itemid): array {
        global $DB;

        $code = \block_playerhud\utils::generate_drop_code($instanceid);
        $dropid = (int) $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $instanceid,
            'itemid'          => $itemid,
            'name'            => get_string('playercoin_drop_name', 'block_playerhud'),
            'maxusage'        => 0,
            'respawntime'     => 3600,
            'code'            => $code,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        return ['dropid' => $dropid, 'code' => $code];
    }

    /**
     * Create an infinite drop for the PlayerCoin in the course news forum.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param int $itemid PlayerCoin item ID.
     * @return array
     */
    public static function execute(int $instanceid, int $courseid, int $itemid): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'instanceid' => $instanceid,
            'courseid'   => $courseid,
            'itemid'     => $itemid,
        ]);
        $instanceid = $params['instanceid'];
        $courseid   = $params['courseid'];
        $itemid     = $params['itemid'];

        $context = \block_playerhud\utils::get_block_context($instanceid);
        self::validate_context($context);
        require_capability('block/playerhud:manage', $context);

        $coursecontext = \context_course::instance($courseid);
        require_capability('moodle/course:manageactivities', $coursecontext);

        // Verify the block instance actually belongs to the supplied course.
        $blockcoursectx = $context->get_course_context(false);
        if (!$blockcoursectx || (int) $blockcoursectx->instanceid !== $courseid) {
            throw new \moodle_exception('accessdenied', 'admin');
        }

        $DB->get_record(
            'block_playerhud_items',
            ['id' => $itemid, 'blockinstanceid' => $instanceid],
            'id',
            MUST_EXIST
        );

        $failure = null;
        $forum = self::find_editable_news_forum($courseid, $failure);
        if (!$forum) {
            return $failure;
        }

        ['dropid' => $dropid, 'code' => $code] = self::create_drop($instanceid, $itemid);
        self::write_shortcode($courseid, $forum, $code);

        return [
            'success' => true,
            'message' => get_string('playercoin_drop_created', 'block_playerhud'),
            'dropid'  => (int) $dropid,
            'cmid'    => (int) $forum->cmid,
        ];
    }

    /**
     * Places a PlayerCoin drop that already exists in the course news forum.
     *
     * The caller must have checked that the user manages the block, and that the block and the drop belong to the course.
     *
     * @param int $courseid Course ID.
     * @param string $code The drop's code.
     * @return int|null The news forum's course module ID, or null when there is no news forum the user may edit.
     */
    public static function place_drop(int $courseid, string $code): ?int {
        $forum = self::find_editable_news_forum($courseid);
        if (!$forum) {
            return null;
        }

        self::write_shortcode($courseid, $forum, $code);

        return (int) $forum->cmid;
    }

    /**
     * Finds the course's news forum, if the user may edit it.
     *
     * @param int $courseid Course ID.
     * @param array|null $failure Set to the failure result of the web service when null is returned.
     * @return \stdClass|null The forum's id, intro and cmid.
     */
    private static function find_editable_news_forum(int $courseid, ?array &$failure = null): ?\stdClass {
        global $DB;

        $sql = "SELECT f.id, f.intro, cm.id AS cmid
                  FROM {forum} f
                  JOIN {course_modules} cm ON cm.instance = f.id
                  JOIN {modules} m ON m.id = cm.module
                 WHERE m.name = 'forum'
                   AND f.course = :courseid
                   AND f.type = 'news'";
        $forums = $DB->get_records_sql($sql, ['courseid' => $courseid], 0, 1);
        $forum = $forums ? reset($forums) : null;

        if (!$forum) {
            $failure = [
                'success' => false,
                'message' => get_string('playercoin_drop_noforum', 'block_playerhud'),
            ];
            return null;
        }

        // The news forum's description is about to be rewritten: the forum itself can forbid editing
        // through a role override even when the course allows it.
        if (!\block_playerhud\utils::can_edit_activity((int) $forum->cmid)) {
            $failure = \block_playerhud\utils::activity_permission_failure();
            return null;
        }

        return $forum;
    }

    /**
     * Writes the drop's shortcode at the end of the news forum's description.
     *
     * @param int $courseid Course ID.
     * @param \stdClass $forum The forum's id, intro and cmid.
     * @param string $code The drop's code.
     * @return void
     */
    private static function write_shortcode(int $courseid, \stdClass $forum, string $code): void {
        global $DB;

        // Image only: the coin is a single recognisable picture, a full card would crowd the forum's description.
        $shortcode = '[PLAYERHUD_DROP code=' . $code . ' mode=image]';
        // After the description, on a line of its own, so a label placed in front of the text (the secret
        // drop's emoji) stays next to those words whichever of the two is placed first.
        $currentintro = rtrim((string) $forum->intro);
        $newintro = $currentintro === ''
            ? $shortcode
            : $currentintro . insert_drop_shortcode::separator_after_text($currentintro) . $shortcode;
        // Direct write on purpose, like insert_drop_shortcode: see the comment there.
        $DB->set_field('forum', 'intro', $newintro, ['id' => $forum->id]);
        $DB->set_field('forum', 'timemodified', time(), ['id' => $forum->id]);

        // The description is shown on the course page from the course cache and copied into the calendar event
        // of the due date: update both, and tell Moodle the activity changed, as editing it through the form would.
        rebuild_course_cache($courseid, true);
        \block_playerhud\utils::refresh_activity_events('forum', (int) $forum->cmid, $courseid);
        \core\event\course_module_updated::create_from_cm(get_fast_modinfo($courseid)->get_cm($forum->cmid))->trigger();
    }

    /**
     * Return structure for setup_playercoin_drop.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether the drop was created'),
            'message' => new external_value(PARAM_RAW, 'Result or error message'),
            'dropid'  => new external_value(PARAM_INT, 'The new drop ID', VALUE_DEFAULT, 0),
            'cmid'    => new external_value(PARAM_INT, 'The news forum course module ID', VALUE_DEFAULT, 0),
        ]);
    }
}
