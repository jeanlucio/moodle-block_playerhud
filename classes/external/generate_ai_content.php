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
 * Web service to generate game items via AI.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\external;

use block_playerhud\local\wizard;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_value;
use core_external\external_single_structure;
use core_external\external_multiple_structure;

/**
 * External API to generate game items via AI.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class generate_ai_content extends external_api {
    /** @var int Most items one request creates; the field of the modal shows the same limit. */
    public const MAX_AMOUNT = 10;

    /**
     * Define parameters for generate_ai_content.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'instanceid' => new external_value(PARAM_INT, 'Block instance ID'),
            'courseid' => new external_value(PARAM_INT, 'Course ID'),
            // Only the AI reads it. PARAM_TEXT would refuse the call for a "<3" typed in it.
            'theme' => new external_value(PARAM_RAW, 'Theme for generation'),
            'tone' => new external_value(PARAM_TEXT, 'Narrative tone hint', VALUE_DEFAULT, ''),
            'xp' => new external_value(PARAM_INT, 'XP value', VALUE_DEFAULT, -1),
            'amount' => new external_value(PARAM_INT, 'Amount of items, from 1 to 10', VALUE_DEFAULT, 1),
            'create_drop' => new external_value(PARAM_BOOL, 'Create drop location?', VALUE_DEFAULT, false),
            'drop_location' => new external_value(PARAM_RAW, 'Drop location name', VALUE_DEFAULT, ''),
            'drop_max' => new external_value(PARAM_INT, 'Max usage count', VALUE_DEFAULT, 0),
            'drop_value' => new external_value(PARAM_INT, 'Quantity granted per collection', VALUE_DEFAULT, 1),
            'drop_time' => new external_value(PARAM_INT, 'Respawn time in minutes', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Execute AI generation logic.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param string $theme Theme text.
     * @param string $tone Narrative tone hint.
     * @param int $xp XP value.
     * @param int $amount Amount of items.
     * @param bool $createdrop Create drop flag.
     * @param string $droplocation Drop location name.
     * @param int $dropmax Max usage.
     * @param int $dropvalue Quantity granted per collection.
     * @param int $droptime Respawn time.
     * @return array Result structure.
     */
    public static function execute(
        int $instanceid,
        int $courseid,
        string $theme,
        string $tone = '',
        int $xp = -1,
        int $amount = 1,
        bool $createdrop = false,
        string $droplocation = '',
        int $dropmax = 0,
        int $dropvalue = 1,
        int $droptime = 0
    ): array {
        global $DB, $USER;

        // 1. Validation.
        $params = self::validate_parameters(self::execute_parameters(), [
            'instanceid' => $instanceid,
            'courseid' => $courseid,
            'theme' => $theme,
            'tone' => $tone,
            'xp' => $xp,
            'amount' => $amount,
            'create_drop' => $createdrop,
            'drop_location' => $droplocation,
            'drop_max' => $dropmax,
            'drop_value' => $dropvalue,
            'drop_time' => $droptime,
        ]);
        // The browser does not apply the limits of the field: the button that sends it is outside a form.
        $params['amount'] = max(1, min(self::MAX_AMOUNT, $params['amount']));

        $context = \block_playerhud\utils::get_block_context($params['instanceid']);
        self::validate_context($context);
        require_capability('block/playerhud:manage', $context);
        wizard::require_course_matches_instance($context, $params['courseid']);

        // 2. Logic (Balance Context).
        $bi = $DB->get_record('block_instances', ['id' => $params['instanceid']], '*', MUST_EXIST);
        $config = \block_playerhud\utils::get_block_config($bi);

        $xpperlevel = isset($config->xp_per_level) ? (int)$config->xp_per_level : 100;
        $maxlevels = isset($config->max_levels) ? (int)$config->max_levels : 20;

        $balancecontext = \block_playerhud\local\analytics::balance_context(
            $params['instanceid'],
            $xpperlevel,
            $maxlevels,
            $params['amount']
        );

        $extraoptions = [
            'tone' => $params['tone'],
            // Cleaned here, as the drop form does, instead of refusing the call.
            'drop_location' => trim(clean_param($params['drop_location'], PARAM_TEXT)),
            'drop_max' => $params['drop_max'],
            'drop_value' => $params['drop_value'],
            'drop_time' => $params['drop_time'],
            'balance_context' => $balancecontext,
        ];

        // 3. Generation.
        $generator = new \block_playerhud\ai\generator($params['instanceid']);

        try {
            $result = $generator->generate(
                'item',
                $params['theme'],
                $params['xp'],
                $params['create_drop'],
                $extraoptions,
                $params['amount']
            );

            if (!empty($result['created_items'])) {
                $logs = [];
                $now = time();
                foreach ($result['created_items'] as $itemname) {
                    $log = new \stdClass();
                    $log->blockinstanceid = $params['instanceid'];
                    $log->userid          = $USER->id;
                    $log->action_type     = 'item';
                    $log->object_name     = $itemname;
                    $log->ai_provider     = $result['provider'] ?? \block_playerhud\utils::PROVIDER_UNKNOWN;
                    $log->timecreated     = $now;
                    $logs[] = $log;
                }
                $DB->insert_records('block_playerhud_ai_logs', $logs);
            }

            return [
                'success' => true,
                'message' => $result['message'] ?? '',
                'created_items' => $result['created_items'] ?? [],
                'item_name' => $result['item_name'] ?? '',
                'drop_code' => $result['drop_code'] ?? null,
                'warning_msg' => $result['warning_msg'] ?? null,
                'info_msg' => $result['info_msg'] ?? null,
                'provider' => \block_playerhud\utils::provider_label((string) ($result['provider'] ?? '')),
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                // An AI service can answer an error with an HTML page, which the PARAM_TEXT of the return would refuse.
                'message' => clean_param($e->getMessage(), PARAM_TEXT),
                'created_items' => [],
                'item_name' => '',
                'drop_code' => null,
                'warning_msg' => null,
                'info_msg' => null,
                'provider' => '',
            ];
        }
    }

    /**
     * Define return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Success status'),
            'message' => new external_value(PARAM_TEXT, 'Message or error', VALUE_OPTIONAL),
            'created_items' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'Item name'),
                'List of created items',
                VALUE_OPTIONAL
            ),
            'item_name' => new external_value(PARAM_TEXT, 'Name of first item', VALUE_OPTIONAL),
            'drop_code' => new external_value(PARAM_TEXT, 'Drop code if created', VALUE_OPTIONAL),
            'warning_msg' => new external_value(PARAM_RAW, 'Warning message', VALUE_OPTIONAL),
            'info_msg' => new external_value(PARAM_RAW, 'Info message', VALUE_OPTIONAL),
            'provider' => new external_value(PARAM_TEXT, 'AI Provider used', VALUE_OPTIONAL),
        ]);
    }
}
