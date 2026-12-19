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
 * Web service for a student to answer the notice that classmates see them.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\external;

use block_playerhud\game;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Records the calling student's answer to the notice that classmates see them.
 *
 * The notice tells a student that classmates see them in the ranking and in the course profile (or in the profile
 * alone, when they are not in the ranking), and stays due until they answer it. Answering lets classmates see them
 * there; the answer may also take them out of the ranking, without leaving the page.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class answer_ranking_notice extends external_api {
    /**
     * Parameters for answer_ranking_notice.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'instanceid' => new external_value(PARAM_INT, 'Block instance ID'),
            'leaveranking' => new external_value(PARAM_BOOL, 'Whether the student leaves the ranking', VALUE_DEFAULT, false),
        ]);
    }

    /**
     * Saves the calling student's answer.
     *
     * @param int $instanceid Block instance ID.
     * @param bool $leaveranking Whether the student leaves the ranking with the answer.
     * @return array
     */
    public static function execute(int $instanceid, bool $leaveranking = false): array {
        global $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'instanceid' => $instanceid,
            'leaveranking' => $leaveranking,
        ]);
        $instanceid = $params['instanceid'];

        $context = \block_playerhud\utils::get_block_context($instanceid);
        self::validate_context($context);
        \block_playerhud\utils::require_block_access($context, 'block/playerhud:interact');

        // Answering "Got it" never changes the ranking: a student who left it before keeps out of it.
        if ($params['leaveranking']) {
            \block_playerhud\utils::require_feature($instanceid, 'ranking');
            game::toggle_ranking_visibility($instanceid, (int) $USER->id, false);
        }
        game::mark_ranking_notice_seen(game::get_player($instanceid, (int) $USER->id));

        return ['success' => true];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Whether the answer was saved'),
        ]);
    }
}
