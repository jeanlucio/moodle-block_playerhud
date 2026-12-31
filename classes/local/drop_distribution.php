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
 * Shared logic for mapping drops onto course activities.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\local;

use block_playerhud\utils;

/**
 * Finds course modules eligible to receive a drop shortcode and suggests the best match
 * by name, so the manual distribution screen and the wizard's auto-distribute step share
 * a single implementation.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class drop_distribution {
    /**
     * Lists the course modules that can receive a drop shortcode (their table has an
     * intro or content field), excluding modules pending deletion and the course's own news
     * forum (reserved for PlayerCoin and Secret Drops' dedicated, discreet placement — see
     * {@see \block_playerhud\external\wizard_generate::generate_playercoin()} and
     * {@see \block_playerhud\external\wizard_generate::generate_secret_drops()}). Without this
     * exclusion, a bare course with no other activities yet would have the news forum picked
     * as the "only eligible activity" for generic item distribution too, dumping unrelated
     * item cards right next to those two mechanics' own discreet shortcodes.
     *
     * Labels are eligible by default (the manual distribution screen lists them, flagged, so a
     * teacher can still pick one on purpose), but the wizard's automatic distribution passes
     * `$includelabels = false`: a label is usually an inline banner of images/video on the course
     * page, where an auto-planted drop card reads as visual clutter rather than a reward.
     *
     * The manual distribution screen passes `$includenewsforum = true`: there the teacher picks
     * every destination on purpose, so the news forum is offered too (it is where the PlayerCoin
     * and the Secret Item go when they are not placed by the wizard).
     *
     * @param int $courseid Course ID.
     * @param bool $includelabels Whether label modules count as eligible (default true).
     * @param bool $includenewsforum Whether the course's news forum counts as eligible (default false).
     * @return array<int, array{cmid: int, instance: int, name: string, modname: string,
     *     modname_translated: string, supports_content: bool, is_label: bool}>
     */
    public static function get_eligible_modules(
        int $courseid,
        bool $includelabels = true,
        bool $includenewsforum = false
    ): array {
        global $DB;

        $course = get_course($courseid);
        $modinfo = get_fast_modinfo($course);
        $newsforumcmid = \block_playerhud\utils::find_news_forum_cmid($courseid);

        $modules = [];
        foreach ($modinfo->get_cms() as $cm) {
            if (!empty($cm->deletioninprogress)) {
                continue;
            }
            if (!$includenewsforum && $newsforumcmid !== null && (int) $cm->id === $newsforumcmid) {
                continue;
            }
            if (!$includelabels && $cm->modname === 'label') {
                continue;
            }
            // A question bank (Moodle 5.0 and later) is never shown on the course page and its description is shown
            // nowhere, so nobody could collect a drop placed there. The feature is named by its value because the
            // FEATURE_CAN_DISPLAY constant does not exist in Moodle 4.5.
            if (!plugin_supports('mod', $cm->modname, 'candisplay', true)) {
                continue;
            }
            $columns = $DB->get_columns($cm->modname);
            if (!isset($columns['intro']) && !isset($columns['content'])) {
                continue;
            }
            $modules[] = [
                'cmid' => $cm->id,
                'instance' => $cm->instance,
                'name' => utils::plain_string($cm->name),
                'modname' => $cm->modname,
                'modname_translated' => get_string('modulename', 'mod_' . $cm->modname),
                'supports_content' => ($cm->modname === 'page'),
                'is_label' => ($cm->modname === 'label'),
            ];
        }

        return $modules;
    }

    /**
     * Splits a fixed total into one quota per eligible activity, always summing to exactly
     * that total regardless of how many activities the course has.
     *
     * Every activity gets the same base quota (`intdiv($target, $activitycount)`); activities
     * whose maxusage/respawntime cooldown gives students the most elapsed course time to reach
     * it get first pick of the remainder (`$target % $activitycount`), so the first activities
     * in course order — the ones students reach earliest — carry the extra unit.
     *
     * When there are more eligible activities than the target, the `$target` single-unit quotas
     * are spread evenly across the whole activity list (`intdiv($i * $activitycount, $target)`)
     * rather than piled onto the first `$target` activities — otherwise a course with more
     * activities than drops leaves every activity past the `$target`-th with nothing.
     *
     * @param int $target Total quantity to split across activities.
     * @param int $activitycount Number of eligible activities, in course order.
     * @return int[] Quota per activity, one entry per activity (0-indexed, same order as the
     *     caller's activity list). Always exactly $activitycount entries; some are 0 when
     *     $activitycount > $target.
     */
    public static function compute_activity_quotas(int $target, int $activitycount): array {
        if ($target <= 0 || $activitycount <= 0) {
            return [];
        }

        if ($activitycount === $target) {
            return array_fill(0, $target, 1);
        }

        if ($activitycount > $target) {
            $quotas = array_fill(0, $activitycount, 0);
            for ($i = 0; $i < $target; $i++) {
                $quotas[intdiv($i * $activitycount, $target)] = 1;
            }

            return $quotas;
        }

        $base = intdiv($target, $activitycount);
        $remainder = $target % $activitycount;

        $quotas = array_fill(0, $activitycount, $base);
        for ($i = 0; $i < $remainder; $i++) {
            $quotas[$i]++;
        }

        return $quotas;
    }

    /**
     * Suggests the course module whose name best matches the given text.
     *
     * @param string $haystack Text to match against module names (e.g. drop/item name).
     * @param array $modules Modules as returned by {@see self::get_eligible_modules()}.
     * @return array|null The best-matching module, or null if $modules is empty.
     */
    public static function suggest_module(string $haystack, array $modules): ?array {
        if (empty($modules)) {
            return null;
        }

        $best = null;
        $bestscore = -1;
        $haystack = strtolower($haystack);

        foreach ($modules as $mod) {
            similar_text($haystack, strtolower($mod['name']), $percent);
            if ($percent > $bestscore) {
                $bestscore = $percent;
                $best = $mod;
            }
        }

        return $best;
    }

    /**
     * Returns, for each given drop code, the course modules whose intro/content field
     * already contains that drop's shortcode. Batched per module type to avoid N+1 queries.
     *
     * @param string[] $codesbydropid Drop codes keyed by drop ID.
     * @param array $modules Modules as returned by {@see self::get_eligible_modules()}.
     * @return array<int, array{cmids: int[], first_cmid: ?int, first_field: string}> Keyed by drop ID.
     */
    public static function find_inserted_cmids(array $codesbydropid, array $modules): array {
        global $DB;

        if (empty($codesbydropid) || empty($modules)) {
            return [];
        }

        // Group modules by type: [modname => [instance_id => cmid]].
        $bytype = [];
        foreach ($modules as $mod) {
            $bytype[$mod['modname']][$mod['instance']] = $mod['cmid'];
        }

        // For each module type, load intro/content fields in one query.
        // Result: [cmid => ['intro' => text, 'content' => text]].
        $contentbycmid = [];
        foreach ($bytype as $modname => $instances) {
            $instanceids = array_keys($instances);
            [$insql, $inparams] = $DB->get_in_or_equal($instanceids);

            $columns = $DB->get_columns($modname);
            $fields = ['id'];
            if (isset($columns['intro'])) {
                $fields[] = 'intro';
            }
            if (isset($columns['content'])) {
                $fields[] = 'content';
            }

            $rows = $DB->get_records_select($modname, "id $insql", $inparams, '', implode(',', $fields));
            foreach ($rows as $row) {
                $cmid = $instances[$row->id];
                $contentbycmid[$cmid] = [];
                if (isset($row->intro)) {
                    $contentbycmid[$cmid]['intro'] = (string) $row->intro;
                }
                if (isset($row->content)) {
                    $contentbycmid[$cmid]['content'] = (string) $row->content;
                }
            }
        }

        // For each drop code, collect cmids and note the first field where it was found.
        $result = [];
        foreach ($codesbydropid as $dropid => $code) {
            $needle = 'code=' . $code;
            $insertedcmids = [];
            $firstcmid = null;
            $firstfield = 'intro';

            foreach ($contentbycmid as $cmid => $fields) {
                foreach ($fields as $fieldname => $text) {
                    if (strpos($text, $needle) !== false) {
                        if ($firstcmid === null) {
                            $firstcmid = $cmid;
                            $firstfield = $fieldname;
                        }
                        if (!in_array($cmid, $insertedcmids)) {
                            $insertedcmids[] = $cmid;
                        }
                        break; // One field match per cmid is enough.
                    }
                }
            }

            $result[$dropid] = [
                'cmids' => $insertedcmids,
                'first_cmid' => $firstcmid,
                'first_field' => $firstfield,
            ];
        }

        return $result;
    }

    /**
     * Bulk-loads every drop referenced by a shortcode batch in a single query, scoped to the
     * instance.
     *
     * @param int $instanceid Block instance ID.
     * @param int[] $dropids Drop IDs to load.
     * @return array Drop records (id, code, itemid) keyed by dropid.
     */
    public static function preload_drops(int $instanceid, array $dropids): array {
        global $DB;

        $dropids = array_unique(array_filter($dropids));
        if (empty($dropids)) {
            return [];
        }

        [$insql, $inparams] = $DB->get_in_or_equal($dropids, SQL_PARAMS_NAMED);
        $inparams['instanceid'] = $instanceid;

        return $DB->get_records_sql(
            "SELECT d.id, d.code, d.itemid
               FROM {block_playerhud_drops} d
               JOIN {block_playerhud_items} i ON d.itemid = i.id
              WHERE d.id $insql AND i.blockinstanceid = :instanceid",
            $inparams
        );
    }

    /**
     * Bulk-loads the current value of every course module field referenced by a batch, grouped
     * by module type and field so a batch spanning several activity types issues one query per
     * (modname, field) pair instead of one query per item. Shared by the insert and remove
     * shortcode batches.
     *
     * @param int $courseid Course ID.
     * @param array $items Batch items, each with at least 'cmid' and 'field'.
     * @return array Values keyed by [modname][field][course-module-instance id].
     */
    public static function preload_field_values(int $courseid, array $items): array {
        global $DB;

        $modinfo = get_fast_modinfo($courseid);
        $wanted = [];
        foreach ($items as $item) {
            $field = (string) $item['field'];
            if (!in_array($field, ['intro', 'content'], true)) {
                continue;
            }
            try {
                $cm = $modinfo->get_cm((int) $item['cmid']);
            } catch (\moodle_exception $e) {
                continue;
            }
            $wanted[$cm->modname][$field][] = $cm->instance;
        }

        $cache = [];
        foreach ($wanted as $modname => $byfield) {
            foreach ($byfield as $field => $instanceids) {
                $rows = $DB->get_records_list($modname, 'id', array_unique($instanceids), '', 'id, ' . $field);
                foreach ($rows as $row) {
                    $cache[$modname][$field][$row->id] = (string) ($row->$field ?? '');
                }
            }
        }

        return $cache;
    }
}
