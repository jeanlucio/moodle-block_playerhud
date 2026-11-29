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

namespace block_playerhud\local;

/**
 * The administrator's control over the personal AI keys teachers save in the PlayerHUD.
 *
 * Covers only the keys stored by this plugin (tier 1 of the generator's ladder). Keys saved in the
 * AI Hub are governed by the hub's own switch and capability: each plugin answers for its own keys.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class personal_keys {
    /**
     * The secret preferences, keyed by provider.
     *
     * @var string[]
     */
    public const KEYS = [
        'gemini' => 'block_playerhud_gemini_key',
        'groq' => 'block_playerhud_groq_key',
        'openai' => 'block_playerhud_openai_key',
    ];

    /**
     * The preferences that only make sense next to a personal key, deleted with the keys.
     *
     * @var string[]
     */
    public const COMPANIONS = [
        'block_playerhud_openai_url',
        'block_playerhud_openai_model',
    ];

    /**
     * Tells whether a user may use and save personal keys in a block instance.
     *
     * Needs the site switch and the capability. The switch counts as on until the site has a value
     * for it, which is what its default says.
     *
     * @param int $instanceid The block instance.
     * @param int|null $userid The user; the current one when null.
     * @return bool
     */
    public static function allowed(int $instanceid, ?int $userid = null): bool {
        $enabled = get_config('block_playerhud', 'enablepersonalkeys');
        if ($enabled !== false && empty($enabled)) {
            return false;
        }

        return has_capability('block/playerhud:usepersonalkey', \context_block::instance($instanceid), $userid);
    }

    /**
     * Counts the saved personal keys, per provider.
     *
     * @return int[] Count keyed by provider (see KEYS), zero for a provider nobody saved a key for.
     */
    public static function count_saved(): array {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal(array_values(self::KEYS), SQL_PARAMS_NAMED);
        // A removed key used to be kept as an empty value: it is not a saved key.
        $rows = $DB->get_records_sql_menu(
            "SELECT name, COUNT(1)
               FROM {user_preferences}
              WHERE name $insql AND value <> ''
           GROUP BY name",
            $params
        );

        $counts = [];
        foreach (self::KEYS as $provider => $name) {
            $counts[$provider] = (int) ($rows[$name] ?? 0);
        }

        return $counts;
    }

    /**
     * Deletes every saved personal key of the PlayerHUD, with the personal endpoint and model.
     *
     * Only the exact preference names are deleted, never a prefix: the same prefix also names the
     * avatar and celebration preferences. A new request reloads a user's preferences from the database,
     * but a request already running keeps them in memory and only rechecks after two minutes, against
     * the flag set here (check_user_preferences_loaded()); without the flag a long request of a teacher,
     * such as a generation under way, could keep using the deleted key.
     *
     * @return int The number of users whose personal keys were deleted.
     */
    public static function purge_all(): int {
        global $DB;

        $names = array_merge(array_values(self::KEYS), self::COMPANIONS);
        [$insql, $params] = $DB->get_in_or_equal($names, SQL_PARAMS_NAMED);
        $userids = $DB->get_fieldset_select('user_preferences', 'DISTINCT userid', "name $insql", $params);
        if (!$userids) {
            return 0;
        }

        $DB->delete_records_select('user_preferences', "name $insql", $params);
        // One cache flag per user: core has no bulk form of this call.
        foreach ($userids as $userid) {
            mark_user_preferences_changed((int) $userid);
        }

        \block_playerhud\event\personal_keys_purged::create([
            'context' => \context_system::instance(),
            'other' => ['users' => count($userids)],
        ])->trigger();

        return count($userids);
    }
}
