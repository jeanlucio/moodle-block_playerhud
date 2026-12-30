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
 * Controller for quest enable toggle and deletion.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\controller;

/**
 * Controller for the quest lifecycle: enable toggle and single/bulk deletion.
 *
 * Deleting a quest reverts the reward XP previously granted to every student
 * who completed it, so their progress stays consistent with the remaining
 * quests.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quests {
    /**
     * Flips the enabled flag of a quest belonging to the given instance.
     *
     * A foreign quest id is a no-op (returns false) so callers do not redirect
     * with a success message for something they did not change.
     *
     * @param int $questid The quest to toggle.
     * @param int $instanceid The owning block instance ID.
     * @return bool True when the quest was found and toggled, false otherwise.
     */
    public static function toggle_quest(int $questid, int $instanceid): bool {
        global $DB;

        $quest = $DB->get_record('block_playerhud_quests', ['id' => $questid, 'blockinstanceid' => $instanceid]);
        if (!$quest) {
            return false;
        }

        $DB->set_field('block_playerhud_quests', 'enabled', $quest->enabled ? 0 : 1, ['id' => $questid]);

        return true;
    }

    /**
     * Summarises the recorded XP impact of deleting the given quests.
     *
     * Aggregate only (student count and total XP), never a per-student breakdown, mirroring
     * items::find_xp_impact(). Only counts completions that actually earned XP
     * (xpawarded > 0).
     *
     * @param int[] $questids Quest IDs being deleted.
     * @return \stdClass {studentcount: int, totalxp: int}.
     */
    public static function find_xp_impact(array $questids): \stdClass {
        global $DB;

        $impact = (object) ['studentcount' => 0, 'totalxp' => 0];
        if (empty($questids)) {
            return $impact;
        }

        [$insql, $inparams] = $DB->get_in_or_equal($questids);
        $row = $DB->get_record_sql(
            "SELECT COUNT(DISTINCT userid) AS studentcount, COALESCE(SUM(xpawarded), 0) AS totalxp
               FROM {block_playerhud_quest_log}
              WHERE questid $insql AND xpawarded > 0",
            $inparams
        );

        $impact->studentcount = (int) $row->studentcount;
        $impact->totalxp = (int) $row->totalxp;

        return $impact;
    }

    /**
     * Deletes a quest, its completion log and the reward XP it had granted.
     *
     * @param int $questid The quest to delete.
     * @param int $instanceid The owning block instance ID.
     * @return bool True when the quest was found and deleted, false otherwise.
     */
    public static function delete_quest(int $questid, int $instanceid): bool {
        return self::bulk_delete_quests([$questid], $instanceid) === 1;
    }

    /**
     * Keeps only the quest IDs that belong to the given block instance.
     *
     * The management panel works from client-supplied IDs (a bulk selection), so every step that
     * reads or reports on them, including the preview of how much XP a deletion would take back,
     * must go through this first: without it a teacher could learn how many students completed,
     * and how much XP was paid by, quests of another instance.
     *
     * @param int[] $questids Candidate quest IDs.
     * @param int $instanceid The owning block instance ID.
     * @return int[] The IDs that belong to the instance, in the order they were given.
     */
    public static function filter_owned_ids(array $questids, int $instanceid): array {
        global $DB;

        $questids = array_values(array_unique(array_map('intval', $questids)));
        if (empty($questids)) {
            return [];
        }

        [$insql, $inparams] = $DB->get_in_or_equal($questids, SQL_PARAMS_NAMED);
        $inparams['instanceid'] = $instanceid;
        $owned = array_map('intval', $DB->get_fieldset_select(
            'block_playerhud_quests',
            'id',
            "id $insql AND blockinstanceid = :instanceid",
            $inparams
        ));

        return array_values(array_filter($questids, static fn(int $id): bool => in_array($id, $owned, true)));
    }

    /**
     * Bulk-deletes quests of the given instance, reverting their reward XP.
     *
     * Each candidate id is filtered by blockinstanceid, so foreign ids are
     * skipped. Returns the number of quests actually deleted. Everything happens in one
     * transaction: a deletion that stops halfway takes no XP back, so it can be repeated.
     *
     * @param int[] $questids Candidate quest IDs.
     * @param int $instanceid The owning block instance ID.
     * @return int The number of quests deleted.
     */
    public static function bulk_delete_quests(array $questids, int $instanceid): int {
        global $DB;

        $candidates = self::filter_owned_ids($questids, $instanceid);
        if (empty($candidates)) {
            return 0;
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            // The write changes nothing, but it holds the quests until the commit: another request deleting the
            // same ones waits here, and then finds them gone instead of taking the XP back a second time.
            [$insql, $inparams] = $DB->get_in_or_equal($candidates);
            $DB->set_field_select('block_playerhud_quests', 'blockinstanceid', $instanceid, "id $insql", $inparams);

            $validids = self::filter_owned_ids($candidates, $instanceid);
            if (!empty($validids)) {
                [$qinsql, $qinparams] = $DB->get_in_or_equal($validids);

                $holders = $DB->get_records_sql(
                    "SELECT userid, SUM(xpawarded) AS totalxp
                       FROM {block_playerhud_quest_log}
                      WHERE questid $qinsql
                   GROUP BY userid",
                    $qinparams
                );

                $deductions = [];
                foreach ($holders as $holder) {
                    $deductions[$holder->userid] = $holder->totalxp;
                }
                self::revert_xp($deductions, $instanceid);

                $DB->delete_records_select('block_playerhud_quest_log', "questid $qinsql", $qinparams);
                $DB->delete_records_select('block_playerhud_quests', "id $qinsql", $qinparams);
            }

            $transaction->allow_commit();
        } catch (\Exception $e) {
            $transaction->rollback($e);
            throw $e;
        }

        return count($validids);
    }

    /**
     * Subtracts the given XP amount from each affected player (never below 0).
     *
     * Players are loaded in a single query to avoid an N+1 pattern.
     *
     * @param array $deductions Map of userid to XP amount to remove.
     * @param int $instanceid The owning block instance ID.
     * @return void
     */
    private static function revert_xp(array $deductions, int $instanceid): void {
        global $DB;

        if (empty($deductions)) {
            return;
        }

        $userids = array_keys($deductions);
        [$usql, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'usr');
        $uparams['instanceid'] = $instanceid;

        $players = $DB->get_records_select(
            'block_playerhud_user',
            "blockinstanceid = :instanceid AND userid $usql",
            $uparams,
            '',
            'userid, id, currentxp, timemodified, enable_gamification'
        );

        foreach ($deductions as $userid => $xptoremove) {
            if (isset($players[$userid])) {
                $player = $players[$userid];
                \block_playerhud\game::change_xp($player, -(int)$xptoremove, $instanceid);
            }
        }
    }
}
