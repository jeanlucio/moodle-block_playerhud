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
 * Web service to equip an avatar item or consume a deadline extension item.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\external;

use block_playerhud\local\external_items;
use block_playerhud\local\latepenalty_bridge;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_value;
use core_external\external_single_structure;

/**
 * External API to equip/unequip an avatar item or consume a deadline extension item.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class use_item extends external_api {
    /**
     * Parameters for use_item.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'instanceid' => new external_value(PARAM_INT, 'Block instance ID'),
            'courseid'   => new external_value(PARAM_INT, 'Course ID'),
            'itemid'     => new external_value(PARAM_INT, 'Item ID'),
            'targetcmid' => new external_value(PARAM_INT, 'Target course module ID (deadline_extension only)', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Equip/unequip an avatar item or consume a deadline extension item.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param int $itemid Item ID.
     * @param int $targetcmid Target CM (for deadline_extension when cmid=0 on the item).
     * @return array
     */
    public static function execute(int $instanceid, int $courseid, int $itemid, int $targetcmid = 0): array {
        global $DB, $USER, $PAGE;

        $params = self::validate_parameters(self::execute_parameters(), [
            'instanceid' => $instanceid,
            'courseid'   => $courseid,
            'itemid'     => $itemid,
            'targetcmid' => $targetcmid,
        ]);
        $instanceid = $params['instanceid'];
        $courseid   = $params['courseid'];
        $itemid     = $params['itemid'];
        $targetcmid = $params['targetcmid'];

        $context = \block_playerhud\utils::get_block_context($instanceid);
        self::validate_context($context);
        \block_playerhud\utils::require_block_access($context, 'block/playerhud:interact');
        \block_playerhud\utils::require_feature($instanceid, 'items');

        // Verify the block instance actually belongs to the supplied course, so an item
        // bound to this block's economy cannot be spent against an unrelated course.
        $blockcoursectx = $context->get_course_context(false);
        if (!$blockcoursectx || (int) $blockcoursectx->instanceid !== $courseid) {
            throw new \moodle_exception('accessdenied', 'admin');
        }

        $item = $DB->get_record(
            'block_playerhud_items',
            ['id' => $itemid, 'blockinstanceid' => $instanceid, 'enabled' => 1],
            '*',
            MUST_EXIST
        );

        $hasitem = external_items::get_available_quantity($instanceid, $itemid, $USER->id) > 0;
        if (!$hasitem) {
            throw new \moodle_exception('itemnotfound', 'block_playerhud');
        }

        if ($item->action_type === 'avatar_profile') {
            $prefkey  = 'block_playerhud_avatar_' . $instanceid;
            $current  = (int) get_user_preferences($prefkey, 0);
            $equipped = ($current !== $itemid);
            $output   = $PAGE->get_renderer('core');

            if ($equipped) {
                set_user_preference($prefkey, $itemid);
                $avatarhtml = \block_playerhud\utils::get_avatar_html($item, $context, $output);
            } else {
                unset_user_preference($prefkey);
                $avatarhtml = $output->user_picture($USER, ['size' => 100, 'class' => 'rounded-circle shadow-sm']);
            }

            return [
                'action'      => 'avatar_profile',
                'equipped'    => $equipped,
                'avatar_html' => $avatarhtml,
                'success'     => true,
                'message'     => $equipped
                    ? get_string('item_use_success_avatar', 'block_playerhud')
                    : get_string('item_unequip_success', 'block_playerhud'),
                'new_deadline' => '',
            ];
        }

        if ($item->action_type === 'deadline_extension') {
            if (!class_exists('\local_latepenalty\recalculator')) {
                return [
                    'action'       => 'deadline_extension',
                    'equipped'     => false,
                    'avatar_html'  => '',
                    'success'      => false,
                    'message'      => get_string('item_lp_not_installed', 'block_playerhud'),
                    'new_deadline' => '',
                ];
            }

            $av   = !empty($item->action_value) ? json_decode($item->action_value, true) : [];
            $days = max(1, (int)($av['days'] ?? 1));

            if ((int)($av['cmid'] ?? 0) === \block_playerhud\utils::ACTIVITY_MISSING) {
                return [
                    'action'       => 'deadline_extension',
                    'equipped'     => false,
                    'avatar_html'  => '',
                    'success'      => false,
                    'message'      => get_string('item_lp_activity_missing', 'block_playerhud'),
                    'new_deadline' => '',
                ];
            }

            $cmid = !empty($av['cmid']) ? (int)$av['cmid'] : $targetcmid;

            if ($cmid <= 0) {
                return [
                    'action'       => 'deadline_extension',
                    'equipped'     => false,
                    'avatar_html'  => '',
                    'success'      => false,
                    'message'      => get_string('item_use_pick_activity', 'block_playerhud'),
                    'new_deadline' => '',
                ];
            }

            // Validate cmid belongs to this block's own course unconditionally, before it is
            // used for anything else — including the local_latepenalty_rules lookup right
            // below, whose two distinguishable outcomes (item_lp_warning vs this throw) would
            // otherwise let a cmid from outside the course be probed for whether an enabled
            // rule exists there. get_cm() throws moodle_exception when cmid is not part of
            // $courseid.
            $modinfo = get_fast_modinfo($courseid);
            $cm      = $modinfo->get_cm($cmid);

            // A hidden/not-yet-available activity is rejected with the exact same message as
            // "no rule configured" below — a distinct message here would let a student probe
            // targetcmid to discover which cmids in the course are currently hidden.
            $rule = $cm->uservisible
                ? $DB->get_record('local_latepenalty_rules', ['cmid' => $cmid, 'enabled' => 1])
                : false;
            if (!$rule) {
                return [
                    'action'       => 'deadline_extension',
                    'equipped'     => false,
                    'avatar_html'  => '',
                    'success'      => false,
                    // An activity the teacher pinned says nothing about the rest of the course.
                    'message'      => !empty($av['cmid'])
                        ? get_string('item_lp_unavailable', 'block_playerhud')
                        : get_string('item_lp_warning', 'block_playerhud'),
                    'new_deadline' => '',
                ];
            }

            // Two requests for the same student and activity must run one after the other: with
            // two units of the item, both would consume a unit, read the same override and
            // write the same deadline (one extension lost), or both insert and the second hits
            // the unique cmid/userid key after its unit was already spent. The lock covers
            // consuming the item and writing the override, and the transaction hands the unit
            // back if the write fails.
            $lockfactory = \core\lock\lock_config::get_lock_factory('block_playerhud');
            $lock = $lockfactory->get_lock('deadline_usr_' . $USER->id . '_cm_' . $cmid, 5);
            if (!$lock) {
                return [
                    'action'       => 'deadline_extension',
                    'equipped'     => false,
                    'avatar_html'  => '',
                    'success'      => false,
                    'message'      => get_string('error_use_lock', 'block_playerhud'),
                    'new_deadline' => '',
                ];
            }

            try {
                $transaction = $DB->start_delegated_transaction();

                $consumed = external_items::consume($instanceid, $itemid, $USER->id, 1);
                if ($consumed !== true) {
                    $transaction->allow_commit();
                    return [
                        'action'       => 'deadline_extension',
                        'equipped'     => false,
                        'avatar_html'  => '',
                        'success'      => false,
                        'message'      => get_string('itemnotfound', 'block_playerhud'),
                        'new_deadline' => '',
                    ];
                }

                $override = $DB->get_record('local_latepenalty_overrides', ['cmid' => $cmid, 'userid' => $USER->id]);
                if ($override && $override->deadline !== null) {
                    $base = (int)$override->deadline;
                } else {
                    $cmrec = $cm->get_course_module_record();
                    $cmrec->modname = $cm->modname;
                    $base  = latepenalty_bridge::get_deadline($cmrec, (int) $USER->id) ?? time();
                }

                $newdeadline = $base + ($days * DAYSECS);

                if ($override) {
                    $override->deadline      = $newdeadline;
                    $override->timemodified  = time();
                    $DB->update_record('local_latepenalty_overrides', $override);
                } else {
                    $DB->insert_record('local_latepenalty_overrides', (object)[
                        'cmid'          => $cmid,
                        'userid'        => $USER->id,
                        'deadline'      => $newdeadline,
                        'daily_penalty' => null,
                        'max_penalty'   => null,
                        'timecreated'   => time(),
                        'timemodified'  => time(),
                    ]);
                }

                $transaction->allow_commit();
            } finally {
                $lock->release();
            }

            \local_latepenalty\recalculator::recalculate_for_student(
                $cmid,
                $USER->id,
                (float)$rule->daily_penalty,
                (float)$rule->max_penalty
            );

            $formatted = userdate($newdeadline, get_string('strftimedatetime', 'langconfig'));
            $message = get_string('item_use_success_deadline', 'block_playerhud', $days);
            // The page reloads as soon as it gets the answer, so the message waits in the session for the next page.
            \core\notification::success($message);
            return [
                'action'       => 'deadline_extension',
                'equipped'     => false,
                'avatar_html'  => '',
                'success'      => true,
                'message'      => $message,
                'new_deadline' => $formatted,
            ];
        }

        throw new \moodle_exception('item_not_usable', 'block_playerhud');
    }

    /**
     * Return structure for use_item.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'action'       => new external_value(PARAM_ALPHANUMEXT, 'Action type performed'),
            'equipped'     => new external_value(PARAM_BOOL, 'Whether avatar is now equipped'),
            'avatar_html'  => new external_value(PARAM_RAW, 'Avatar HTML for DOM replacement'),
            'success'      => new external_value(PARAM_BOOL, 'Whether the action succeeded'),
            'message'      => new external_value(PARAM_RAW, 'Feedback message'),
            'new_deadline' => new external_value(PARAM_TEXT, 'Formatted new deadline (deadline_extension only)'),
        ]);
    }
}
