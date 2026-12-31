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
 * Web service to remove a drop shortcode from a course module field.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\external;

use block_playerhud\local\drop_distribution;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_value;
use core_external\external_single_structure;

/**
 * External API to remove a drop shortcode from a course module field.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class remove_drop_shortcode extends external_api {
    /**
     * Define parameters for remove_drop_shortcode.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'instanceid' => new external_value(PARAM_INT, 'Block instance ID'),
            'courseid'   => new external_value(PARAM_INT, 'Course ID'),
            'dropid'     => new external_value(PARAM_INT, 'Drop ID'),
            'cmid'       => new external_value(PARAM_INT, 'Course module ID'),
            'field'      => new external_value(PARAM_ALPHA, 'Field name (intro or content)'),
        ]);
    }

    /**
     * Remove a drop shortcode from a course module field.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param int $dropid Drop ID.
     * @param int $cmid Course module ID.
     * @param string $field Field name (intro or content).
     * @return array Result structure.
     */
    public static function execute(int $instanceid, int $courseid, int $dropid, int $cmid, string $field): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'instanceid' => $instanceid,
            'courseid'   => $courseid,
            'dropid'     => $dropid,
            'cmid'       => $cmid,
            'field'      => $field,
        ]);

        self::require_manage_and_course_match($params['instanceid'], $params['courseid']);

        $columnscache = [];
        return self::remove_one(
            $params['instanceid'],
            $params['courseid'],
            $params['dropid'],
            $params['cmid'],
            $params['field'],
            $columnscache,
            false
        );
    }

    /**
     * Remove shortcodes for several drops in one call.
     *
     * Same authorisation and per-drop logic as {@see execute()}, but checked once for the
     * whole batch, with the drops and field values preloaded in bulk and rebuild_course_cache()
     * — the dominant cost — run once at the end instead of once per drop. Mirrors
     * {@see insert_drop_shortcode::execute_batch()}; used by the wizard's rollback, which
     * removes every shortcode a run inserted.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param array $items Each entry: ['dropid', 'cmid', 'field'].
     * @return array Result structure per entry, keyed by the same index as $items.
     */
    public static function execute_batch(int $instanceid, int $courseid, array $items): array {
        self::require_manage_and_course_match($instanceid, $courseid);

        $columnscache = [];
        $dropscache = drop_distribution::preload_drops($instanceid, array_map(
            fn(array $item): int => (int) $item['dropid'],
            $items
        ));
        $fieldvaluescache = drop_distribution::preload_field_values($courseid, $items);
        // Each change below announces itself with an event that needs its activity's context:
        // load the course's contexts once instead of reading one per item.
        \context_helper::preload_course($courseid);

        $results = [];
        $anychanged = false;

        foreach ($items as $key => $item) {
            $results[$key] = self::remove_one(
                $instanceid,
                $courseid,
                (int) $item['dropid'],
                (int) $item['cmid'],
                (string) $item['field'],
                $columnscache,
                true,
                $dropscache,
                $fieldvaluescache,
                $anychanged
            );
        }

        if ($anychanged) {
            rebuild_course_cache($courseid, true);
        }

        return $results;
    }

    /**
     * Validates the caller can manage this block instance and edit activities in its course,
     * and that the instance genuinely belongs to that course. Shared by execute() and
     * execute_batch() so a batch call checks this once instead of once per drop.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @return void
     */
    protected static function require_manage_and_course_match(int $instanceid, int $courseid): void {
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
    }

    /**
     * Core single-drop removal logic, shared by execute() and execute_batch().
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param int $dropid Drop ID.
     * @param int $cmid Course module ID.
     * @param string $field Field name (intro or content).
     * @param array $columnscache Column list per modname, reused across calls in the same batch.
     * @param bool $deferrebuild When true, the caller is responsible for calling
     *                           rebuild_course_cache() itself once, after every drop is removed.
     * @param array|null $dropscache Drops preloaded by {@see drop_distribution::preload_drops()};
     *                               null (the execute() single-call path) always queries.
     * @param array|null $fieldvaluescache Field values preloaded by
     *                                     {@see drop_distribution::preload_field_values()},
     *                                     updated in place after each write so a later item in
     *                                     the same batch on the same field sees it; null always
     *                                     queries.
     * @param bool $changed Set to true when this call actually rewrote a field.
     * @return array Result structure.
     */
    protected static function remove_one(
        int $instanceid,
        int $courseid,
        int $dropid,
        int $cmid,
        string $field,
        array &$columnscache,
        bool $deferrebuild,
        ?array $dropscache = null,
        ?array &$fieldvaluescache = null,
        bool &$changed = false
    ): array {
        global $DB;

        // Validate field name.
        if (!in_array($field, ['intro', 'content'])) {
            return ['success' => false, 'message' => get_string('distribute_err_field', 'block_playerhud')];
        }

        // Load the drop and verify it belongs to this block instance.
        if ($dropscache !== null) {
            $drop = $dropscache[$dropid] ?? null;
        } else {
            $drop = $DB->get_record_sql(
                "SELECT d.id, d.code, d.itemid
                   FROM {block_playerhud_drops} d
                   JOIN {block_playerhud_items} i ON d.itemid = i.id
                  WHERE d.id = :dropid AND i.blockinstanceid = :instanceid",
                ['dropid' => $dropid, 'instanceid' => $instanceid]
            );
        }

        if (!$drop) {
            return ['success' => false, 'message' => get_string('drop_not_found', 'block_playerhud')];
        }

        // Load the course module.
        $modinfo = get_fast_modinfo($courseid);
        try {
            $cm = $modinfo->get_cm($cmid);
        } catch (\moodle_exception $e) {
            return ['success' => false, 'message' => get_string('distribute_err_activity_gone', 'block_playerhud')];
        }

        // The course-level capability was checked once for the call; the activity being rewritten
        // can still forbid editing through a role override of its own.
        if (!\block_playerhud\utils::can_edit_activity($cmid)) {
            return \block_playerhud\utils::activity_permission_failure();
        }

        $modname = $cm->modname;

        // Verify the field exists in the module table.
        if (!isset($columnscache[$modname])) {
            $columnscache[$modname] = $DB->get_columns($modname);
        }
        $columns = $columnscache[$modname];
        if (!isset($columns[$field])) {
            return ['success' => false, 'message' => get_string('distribute_err_field', 'block_playerhud')];
        }

        // Read current field value.
        if ($fieldvaluescache !== null && isset($fieldvaluescache[$modname][$field][$cm->instance])) {
            $currentval = $fieldvaluescache[$modname][$field][$cm->instance];
        } else {
            // Several modules accept NULL in these columns (an activity created by a script, for example).
            $currentval = (string) $DB->get_field($modname, $field, ['id' => $cm->instance]);
        }

        // Matches the shortcode regardless of any mode=/text= attributes it may carry
        // (insert_drop_shortcode's card form has none; its text/image forms do), not just the
        // bare code=X form.
        $shortcodepattern = '\[PLAYERHUD_DROP code=' . preg_quote($drop->code, '/') . '(?:\s[^\]]*)?\]';

        // Shortcode not present — nothing to remove.
        if (!preg_match('/' . $shortcodepattern . '/', $currentval)) {
            return ['success' => true, 'message' => ''];
        }

        // Remove the shortcode along with any immediately adjacent separator — a newline
        // for activity intro/content (insert_drop_shortcode's own convention) or a <br> for
        // the PlayerCoin/Secret Drops news forum placement (setup_playercoin_drop's and
        // generate_secret_drops' convention).
        $newval = preg_replace(
            [
                '/\n' . $shortcodepattern . '\n/',
                '/\n' . $shortcodepattern . '/',
                '/' . $shortcodepattern . '\n/',
                '/<br>' . $shortcodepattern . '<br>/',
                '/<br>' . $shortcodepattern . '/',
                '/' . $shortcodepattern . '<br>/',
                '/' . $shortcodepattern . '/',
            ],
            '',
            $currentval,
            1
        );
        $newval = trim($newval);

        // Direct write on purpose, like insert_drop_shortcode::insert_one(): see the comment there.
        $DB->set_field($modname, $field, $newval, ['id' => $cm->instance]);
        $changed = true;

        // Keep the preloaded cache in sync so a later item in the same batch removing another
        // shortcode from the same field works on this result, not the stale starting value.
        if ($fieldvaluescache !== null) {
            $fieldvaluescache[$modname][$field][$cm->instance] = $newval;
        }

        if (isset($columns['timemodified'])) {
            $DB->set_field($modname, 'timemodified', time(), ['id' => $cm->instance]);
        }

        if (!$deferrebuild) {
            rebuild_course_cache($courseid, true);
        }

        // An activity that copies its description into calendar events must refresh them too, or a
        // removed drop would stay in the event's description.
        \block_playerhud\utils::refresh_activity_events($modname, (int) $cm->id, $courseid);

        // The activity's text changed: tell Moodle, as editing it through the form would.
        \core\event\course_module_updated::create_from_cm($cm)->trigger();

        return ['success' => true, 'message' => ''];
    }

    /**
     * Define return structure for remove_drop_shortcode.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Success status'),
            'message' => new external_value(PARAM_RAW, 'Message', VALUE_DEFAULT, ''),
        ]);
    }
}
