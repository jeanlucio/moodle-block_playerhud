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
 * Web service to execute a game action proposed by the AI assistant.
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

/**
 * External API to execute a game action proposed by the AI after teacher confirmation.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class execute_chat_action extends external_api {
    /**
     * Parameters for execute_chat_action.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'instanceid'   => new external_value(PARAM_INT, 'Block instance ID'),
            'courseid'     => new external_value(PARAM_INT, 'Course ID'),
            'actiontype'   => new external_value(PARAM_ALPHANUMEXT, 'Action type identifier'),
            'actionparams' => new external_value(PARAM_RAW, 'JSON-encoded action parameters'),
        ]);
    }

    /**
     * Executes a game action proposed by the AI after teacher confirmation.
     *
     * Supported action types: create_item, create_quest, open_tab.
     * Each type is validated against an explicit allow-list before execution.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param string $actiontype Action type identifier.
     * @param string $actionparams JSON-encoded parameters for the action.
     * @return array {success, message, redirect_url}
     */
    public static function execute(
        int $instanceid,
        int $courseid,
        string $actiontype,
        string $actionparams
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'instanceid'   => $instanceid,
            'courseid'     => $courseid,
            'actiontype'   => $actiontype,
            'actionparams' => $actionparams,
        ]);

        $context = \block_playerhud\utils::get_block_context($params['instanceid']);
        self::validate_context($context);
        require_capability('block/playerhud:manage', $context);
        wizard::require_course_matches_instance($context, $params['courseid']);

        // Validate action type against explicit allow-list.
        $allowedtypes = ['create_item', 'create_quest', 'create_chapter', 'open_tab'];
        if (!in_array($params['actiontype'], $allowedtypes, true)) {
            return [
                'success'      => false,
                'message'      => get_string('assistant_error_unknown_action', 'block_playerhud'),
                'redirect_url' => '',
            ];
        }

        $aparams = json_decode($params['actionparams'], true);
        if (!is_array($aparams)) {
            return [
                'success'      => false,
                'message'      => get_string('assistant_error_bad_params', 'block_playerhud'),
                'redirect_url' => '',
            ];
        }

        try {
            if ($params['actiontype'] === 'create_item') {
                return self::action_create_item(
                    $params['instanceid'],
                    $params['courseid'],
                    $aparams
                );
            }

            if ($params['actiontype'] === 'create_quest') {
                return self::action_create_quest(
                    $params['instanceid'],
                    $params['courseid'],
                    $aparams
                );
            }

            if ($params['actiontype'] === 'create_chapter') {
                return self::action_create_chapter(
                    $params['instanceid'],
                    $params['courseid'],
                    $aparams
                );
            }

            if ($params['actiontype'] === 'open_tab') {
                return self::action_open_tab(
                    $params['instanceid'],
                    $params['courseid'],
                    $aparams
                );
            }
        } catch (\Exception $e) {
            return [
                'success'      => false,
                'message'      => $e->getMessage(),
                'redirect_url' => '',
            ];
        }

        return [
            'success'      => false,
            'message'      => get_string('assistant_error_unknown_action', 'block_playerhud'),
            'redirect_url' => '',
        ];
    }

    /**
     * Executes the create_item action.
     *
     * Reuses the existing generator to create an item with an optional drop.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param array $p Action parameters: name, theme, xp, create_drop.
     * @return array Result with success, message, redirect_url.
     */
    private static function action_create_item(int $instanceid, int $courseid, array $p): array {
        global $DB, $USER;

        $theme      = self::text_param($p, 'theme', PARAM_TEXT);
        $xp         = max(1, self::int_param($p, 'xp', 10));
        $createdrop = !empty($p['create_drop']);

        if ($theme === '') {
            return [
                'success'      => false,
                'message'      => get_string('assistant_error_bad_params', 'block_playerhud'),
                'redirect_url' => '',
            ];
        }

        $generator = new \block_playerhud\ai\generator($instanceid);
        $result = $generator->generate('item', $theme, $xp, $createdrop, [
            'name' => \block_playerhud\ai\chat::suggested_name($p, 'name'),
        ]);

        $itemname = $result['item_name'] ?? '';

        $log = new \stdClass();
        $log->blockinstanceid = $instanceid;
        $log->userid          = (int) $USER->id;
        $log->action_type     = 'item';
        $log->object_name     = \core_text::substr($itemname, 0, 255);
        $log->ai_provider     = \core_text::substr($result['provider'] ?? '', 0, 50);
        $log->timecreated     = time();
        $DB->insert_record('block_playerhud_ai_logs', $log, false);

        $msg = get_string('assistant_action_item_created', 'block_playerhud', $itemname);

        $redirecturl = (new \moodle_url('/blocks/playerhud/manage.php', [
            'id'         => $courseid,
            'instanceid' => $instanceid,
            'tab'        => 'items',
        ]))->out(false);

        return [
            'success'      => true,
            'message'      => $msg,
            'redirect_url' => $redirecturl,
        ];
    }

    /**
     * Executes the create_quest action.
     *
     * Validates and inserts a quest record with the AI-provided parameters.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param array $p Action parameters: name, description, type, target_value, reward_xp.
     * @return array Result with success, message, redirect_url.
     */
    private static function action_create_quest(int $instanceid, int $courseid, array $p): array {
        global $DB, $USER;

        $allowedtypes = [
            \block_playerhud\quest::TYPE_LEVEL,
            \block_playerhud\quest::TYPE_XP_TOTAL,
            \block_playerhud\quest::TYPE_UNIQUE_ITEMS,
            \block_playerhud\quest::TYPE_TRADES,
        ];

        $name        = self::text_param($p, 'name', PARAM_TEXT);
        $description = self::text_param($p, 'description', PARAM_TEXT);
        $type        = self::int_param($p, 'type', 0);
        $targetvalue = max(1, self::int_param($p, 'target_value', 1));
        if ($type === \block_playerhud\quest::TYPE_LEVEL) {
            // The player level stops at the block's maximum, so a higher target could never be reached.
            $targetvalue = min($targetvalue, \block_playerhud\utils::get_max_levels($instanceid));
        }
        $rewardxp    = max(0, self::int_param($p, 'reward_xp', 0));

        if ($name === '' || !in_array($type, $allowedtypes, true)) {
            return [
                'success'      => false,
                'message'      => get_string('assistant_error_bad_params', 'block_playerhud'),
                'redirect_url' => '',
            ];
        }

        $now = time();
        $quest = new \stdClass();
        $quest->blockinstanceid  = $instanceid;
        $quest->name             = \core_text::substr($name, 0, 255);
        $quest->description      = $description;
        $quest->type             = $type;
        $quest->requirement      = (string)$targetvalue;
        $quest->req_itemid       = 0;
        $quest->reward_xp        = $rewardxp;
        $quest->reward_itemid    = 0;
        $quest->required_class_id = '0';
        $quest->image_todo       = '';
        $quest->image_done       = '';
        $quest->enabled          = 1;
        $quest->timecreated      = $now;
        $quest->timemodified     = $now;
        $DB->insert_record('block_playerhud_quests', $quest);

        $log = new \stdClass();
        $log->blockinstanceid = $instanceid;
        $log->userid          = (int) $USER->id;
        $log->action_type     = 'quest';
        $log->object_name     = \core_text::substr($name, 0, 255);
        $log->ai_provider     = \block_playerhud\utils::PROVIDER_ASSISTANT;
        $log->timecreated     = time();
        $DB->insert_record('block_playerhud_ai_logs', $log, false);

        $msg = get_string('assistant_action_quest_created', 'block_playerhud', $name);

        $redirecturl = (new \moodle_url('/blocks/playerhud/manage.php', [
            'id'         => $courseid,
            'instanceid' => $instanceid,
            'tab'        => 'quests',
        ]))->out(false);

        return [
            'success'      => true,
            'message'      => $msg,
            'redirect_url' => $redirecturl,
        ];
    }

    /**
     * Executes the create_chapter action.
     *
     * Delegates to the existing generate_story generator, which creates the
     * chapter record, all story nodes, and branching choices in a single
     * DB transaction.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param array $p Action parameters: title, theme, karma_gain, karma_loss, item_id, item_qty.
     * @return array Result with success, message, redirect_url.
     */
    private static function action_create_chapter(int $instanceid, int $courseid, array $p): array {
        global $DB, $USER;

        $theme = self::text_param($p, 'theme', PARAM_TEXT);

        if ($theme === '') {
            return [
                'success'      => false,
                'message'      => get_string('assistant_error_bad_params', 'block_playerhud'),
                'redirect_url' => '',
            ];
        }

        $cost = \block_playerhud\ai\chat::chapter_cost($instanceid, $p);
        $options = [
            'title'      => \block_playerhud\ai\chat::suggested_name($p, 'title'),
            'karma_gain' => max(0, self::int_param($p, 'karma_gain', 0)),
            'karma_loss' => max(0, self::int_param($p, 'karma_loss', 0)),
            'item_id'    => $cost->id ?? 0,
            'item_qty'   => $cost->qty ?? 0,
        ];

        $generator = new \block_playerhud\ai\generator($instanceid);
        $result = $generator->generate_story($theme, $options);

        $chaptertitle = $result['chapter_title'] ?? '';

        $log = new \stdClass();
        $log->blockinstanceid = $instanceid;
        $log->userid          = (int) $USER->id;
        $log->action_type     = 'chapter';
        $log->object_name     = \core_text::substr($chaptertitle, 0, 255);
        $log->ai_provider     = \core_text::substr($result['provider'] ?? '', 0, 50);
        $log->timecreated     = time();
        $DB->insert_record('block_playerhud_ai_logs', $log, false);

        $msg = get_string('assistant_action_chapter_created', 'block_playerhud', $chaptertitle);

        $redirecturl = (new \moodle_url('/blocks/playerhud/manage.php', [
            'id'         => $courseid,
            'instanceid' => $instanceid,
            'tab'        => 'chapters',
        ]))->out(false);

        return [
            'success'      => true,
            'message'      => $msg,
            'redirect_url' => $redirecturl,
        ];
    }

    /**
     * Executes the open_tab action.
     *
     * Returns a redirect URL to the requested management tab.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param array $p Action parameters: tab.
     * @return array Result with success, message, redirect_url.
     */
    private static function action_open_tab(int $instanceid, int $courseid, array $p): array {
        $labels = \block_playerhud\ai\chat::tab_labels();
        $tab = self::text_param($p, 'tab', PARAM_ALPHA);

        if (!isset($labels[$tab])) {
            $tab = 'items';
        }

        $redirecturl = (new \moodle_url('/blocks/playerhud/manage.php', [
            'id'         => $courseid,
            'instanceid' => $instanceid,
            'tab'        => $tab,
        ]))->out(false);

        return [
            'success'      => true,
            'message'      => get_string('assistant_action_opening_tab', 'block_playerhud', $labels[$tab]),
            'redirect_url' => $redirecturl,
        ];
    }

    /**
     * Return structure for execute_chat_action.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'success'      => new external_value(PARAM_BOOL, 'Whether the action succeeded'),
            'message'      => new external_value(PARAM_RAW, 'Result or error message', VALUE_DEFAULT, ''),
            'redirect_url' => new external_value(PARAM_URL, 'URL to redirect to', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Reads a text parameter of an action, or an empty string when it is missing or is a list or an object.
     *
     * The parameters were written by the AI: clean_param() refuses a non-scalar with a developer error.
     *
     * @param array $p Action parameters.
     * @param string $name Parameter name.
     * @param string $type The PARAM_* type to clean it with.
     * @return string
     */
    private static function text_param(array $p, string $name, string $type): string {
        $value = $p[$name] ?? '';

        return is_scalar($value) ? (string) clean_param($value, $type) : '';
    }

    /**
     * Reads a whole number parameter of an action, or the default when it is missing or is a list or an object.
     *
     * @param array $p Action parameters.
     * @param string $name Parameter name.
     * @param int $default Value to use instead.
     * @return int
     */
    private static function int_param(array $p, string $name, int $default): int {
        $value = $p[$name] ?? $default;

        return is_scalar($value) ? (int) $value : $default;
    }
}
