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

namespace block_playerhud\controller;

use context_block;

/**
 * Controller for item lifecycle: enable toggle, manual grant/revoke and
 * deletion (with cascade to orphaned trades).
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class items {
    /**
     * Flips the enabled flag of an item belonging to the given instance.
     *
     * A foreign item id is a no-op (returns false) so callers do not redirect
     * with a success message for something they did not change.
     *
     * @param int $itemid The item to toggle.
     * @param int $instanceid The owning block instance ID.
     * @return bool True when the item was found and toggled, false otherwise.
     */
    public static function toggle_item(int $itemid, int $instanceid): bool {
        global $DB;

        $item = $DB->get_record('block_playerhud_items', ['id' => $itemid, 'blockinstanceid' => $instanceid]);
        if (!$item) {
            return false;
        }

        $DB->set_field('block_playerhud_items', 'enabled', $item->enabled ? 0 : 1, ['id' => $itemid]);

        return true;
    }

    /**
     * Manually grants $qty units of an item to a player and awards its XP (multiplied by
     * $qty).
     *
     * The item must belong to the instance and the recipient must be enrolled in the
     * instance's own course — a teacher's grant capability is scoped to their course, not to
     * arbitrary userids elsewhere on the site.
     *
     * @param int $itemid The item to grant.
     * @param int $userid The recipient user ID.
     * @param int $instanceid The owning block instance ID.
     * @param int $qty Number of units to grant.
     * @return void
     * @throws \moodle_exception When the item is missing, disabled or could not be granted.
     */
    public static function grant_item(int $itemid, int $userid, int $instanceid, int $qty = 1): void {
        global $DB;

        // The enrolment check is scoped to the block instance's own course, derived here
        // rather than trusted from a caller-supplied courseid, so a mismatched id from another
        // page request can never make this look up enrolment in the wrong course.
        $coursecontext = \block_playerhud\utils::get_block_context($instanceid)->get_course_context(false);
        if (!$coursecontext || !is_enrolled($coursecontext, $userid, '', true)) {
            throw new \moodle_exception('invaliduserid');
        }

        // A teacher's deliberate "grant this item" action must never look like it succeeded
        // when it did not: external_items::grant() returns 0 without writing anything for a
        // foreign, disabled or busy item, so each of those cases fails loudly here.
        $item = $DB->get_record('block_playerhud_items', ['id' => $itemid, 'blockinstanceid' => $instanceid], 'id, enabled');
        if (!$item) {
            throw new \moodle_exception('error_grant_item_missing', 'block_playerhud');
        }
        if (empty($item->enabled)) {
            throw new \moodle_exception('error_grant_item_disabled', 'block_playerhud');
        }

        $logid = \block_playerhud\local\external_items::grant($instanceid, $itemid, $userid, max(1, $qty), 'teacher', false);
        if ($logid <= 0) {
            throw new \moodle_exception('error_grant_failed', 'block_playerhud');
        }
    }

    /**
     * Soft-revokes a granted item, marking the inventory row as 'revoked' and deducting the
     * XP actually recorded for that copy at grant time.
     *
     * Deducting the recorded xpawarded (rather than the item's current xp) means an infinite
     * drop's copy (xpawarded = 0) is naturally a no-op, with no separate drop lookup needed.
     *
     * Only a copy the student still holds can be revoked: a copy already revoked or consumed
     * has nothing left to give back. That state is re-read under the same per-user+item lock
     * consume() takes, so a double click, a second tab or a replayed URL can never deduct the
     * same copy's XP twice. A foreign inventory row is a no-op.
     *
     * @param int $invid The inventory row to revoke.
     * @param int $instanceid The owning block instance ID.
     * @return bool True if the copy was revoked, false if it was a no-op.
     */
    public static function revoke_item(int $invid, int $instanceid): bool {
        global $DB;

        $sql = "SELECT inv.*
                  FROM {block_playerhud_inventory} inv
                  JOIN {block_playerhud_items} i ON i.id = inv.itemid
                 WHERE inv.id = :invid AND i.blockinstanceid = :instanceid";
        $params = ['invid' => $invid, 'instanceid' => $instanceid];

        $inv = $DB->get_record_sql($sql, $params);
        if (!$inv || in_array($inv->source, ['revoked', 'consumed'], true)) {
            return false;
        }

        $lockfactory = \core\lock\lock_config::get_lock_factory('block_playerhud');
        $lock = $lockfactory->get_lock(
            \block_playerhud\local\external_items::stack_lock_key((int) $inv->itemid, (int) $inv->userid),
            5
        );
        if (!$lock) {
            throw new \moodle_exception('error_collect_lock', 'block_playerhud');
        }

        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                // A concurrent revoke or consume may have spent this copy before we got here.
                \block_playerhud\local\external_items::reserve_stack((int) $inv->itemid, (int) $inv->userid);
                $inv = $DB->get_record_sql($sql, $params);
                if (!$inv || in_array($inv->source, ['revoked', 'consumed'], true)) {
                    $transaction->allow_commit();
                    return false;
                }

                $player = $DB->get_record(
                    'block_playerhud_user',
                    ['blockinstanceid' => $instanceid, 'userid' => $inv->userid]
                );
                if ($player && (int) $inv->xpawarded > 0) {
                    \block_playerhud\game::change_xp($player, -(int) $inv->xpawarded, $instanceid);
                }

                // Soft revoke: mark the inventory record as revoked instead of deleting.
                $inv->source      = 'revoked';
                $inv->timecreated = time();
                $DB->update_record('block_playerhud_inventory', $inv);

                $transaction->allow_commit();
            } catch (\Exception $e) {
                $transaction->rollback($e);
                throw $e;
            }
        } finally {
            $lock->release();
        }

        return true;
    }

    /**
     * Soft-revokes a single block_playerhud_stack_log grant entry — the storage generation
     * every grant_item()/quest reward/trade reward/drop collection uses from now on.
     *
     * Only a positive-delta (grant) entry can be revoked, and only once: the grant row itself is
     * stamped with timerevoked, re-checked under the per-user+item lock, so a double click, a
     * second tab or a replayed URL can never deduct its XP (or units from a later grant) again.
     * A consume/revoked entry has nothing left to give back and is a no-op, same as a foreign
     * log row. The amount actually removed from the balance is capped at whatever remains there
     * — the item may have been partly or fully spent since this specific grant — but the XP
     * deducted is always this entry's full recorded xpawarded, not a proportional share; see the
     * design note on this simplification (revoke does not attempt to reconstruct XP per
     * remaining unit).
     *
     * Returns whether anything was actually reverted — false is a normal outcome (e.g. the
     * caller double-clicking an already-fully-spent-or-revoked entry), not an error, and lets
     * the UI show accurate feedback instead of a misleading generic success message.
     *
     * @param int $logid The block_playerhud_stack_log row to revoke.
     * @param int $instanceid The owning block instance ID.
     * @return bool True if a balance/XP change actually happened, false if it was a no-op.
     */
    public static function revoke_stack_log_entry(int $logid, int $instanceid): bool {
        global $DB;

        $log = $DB->get_record_sql(
            "SELECT sl.*
               FROM {block_playerhud_stack_log} sl
               JOIN {block_playerhud_items} i ON i.id = sl.itemid
              WHERE sl.id = :logid AND i.blockinstanceid = :instanceid",
            ['logid' => $logid, 'instanceid' => $instanceid]
        );
        if (!$log || (int) $log->delta <= 0 || (int) $log->timerevoked > 0) {
            return false;
        }

        $lockfactory = \core\lock\lock_config::get_lock_factory('block_playerhud');
        $lock = $lockfactory->get_lock(
            \block_playerhud\local\external_items::stack_lock_key((int) $log->itemid, (int) $log->userid),
            5
        );
        if (!$lock) {
            throw new \moodle_exception('error_collect_lock', 'block_playerhud');
        }

        try {
            $now = time();
            $transaction = $DB->start_delegated_transaction();
            try {
                $stack = \block_playerhud\local\external_items::reserve_stack((int) $log->itemid, (int) $log->userid);
                $currentqty = (int) $stack->qty;
                $toremove = min((int) $log->delta, $currentqty);
                // A concurrent request may have revoked this same entry before we got here.
                $timerevoked = (int) $DB->get_field('block_playerhud_stack_log', 'timerevoked', ['id' => $log->id]);
                if ($timerevoked > 0 || $toremove <= 0) {
                    $transaction->allow_commit();
                    return false;
                }

                $stack->qty = $currentqty - $toremove;
                $stack->timemodified = $now;
                $DB->update_record('block_playerhud_stack', $stack);

                // Xpawarded mirrors the amount change_xp() is about to deduct below (the
                // simplification already documented: the log entry's own recorded amount, not
                // a per-unit reconstruction) — so audit_log's UNION can show this action's real
                // XP impact the same way it already does for a legacy revoked inventory row.
                $DB->insert_record('block_playerhud_stack_log', (object) [
                    'userid'      => $log->userid,
                    'itemid'      => $log->itemid,
                    'dropid'      => 0,
                    'delta'       => -$toremove,
                    'source'      => 'revoked',
                    'xpawarded'   => (int) $log->xpawarded,
                    'timecreated' => $now,
                ]);
                $DB->set_field('block_playerhud_stack_log', 'timerevoked', $now, ['id' => $log->id]);

                $player = $DB->get_record(
                    'block_playerhud_user',
                    ['blockinstanceid' => $instanceid, 'userid' => $log->userid]
                );
                if ($player && (int) $log->xpawarded > 0) {
                    \block_playerhud\game::change_xp($player, -(int) $log->xpawarded, $instanceid);
                }

                $transaction->allow_commit();
            } catch (\Exception $e) {
                $transaction->rollback($e);
                throw $e;
            }
        } finally {
            $lock->release();
        }

        return true;
    }

    /**
     * Returns trades that would have 0 requirements OR 0 rewards after
     * all given item IDs are removed from the instance.
     *
     * A trade is "orphaned" when removing the items leaves it with no
     * requirements side OR no rewards side — making it impossible to execute.
     * Trades that still have other items on both sides are NOT returned.
     *
     * @param int $instanceid Block instance ID.
     * @param int[] $itemids Item IDs being deleted.
     * @return \stdClass[] Orphaned trade records (id, name) keyed by trade ID.
     */
    public static function find_orphaned_trades(int $instanceid, array $itemids): array {
        global $DB;

        if (empty($itemids)) {
            return [];
        }

        [$itsql, $itparams] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED, 'di');
        [$itnot, $itnotparams] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED, 'dn', false);

        $tradeswithzeroreqs = $DB->get_records_sql(
            "SELECT t.id, t.name
               FROM {block_playerhud_trades} t
              WHERE t.blockinstanceid = :iid
                AND EXISTS (
                    SELECT 1 FROM {block_playerhud_trade_reqs} r
                     WHERE r.tradeid = t.id AND r.itemid $itsql
                )
                AND NOT EXISTS (
                    SELECT 1 FROM {block_playerhud_trade_reqs} r2
                     WHERE r2.tradeid = t.id AND r2.itemid $itnot
                )",
            array_merge(['iid' => $instanceid], $itparams, $itnotparams)
        );

        [$itsql2, $itparams2] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED, 'di2');
        [$itnot2, $itnotparams2] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED, 'dn2', false);

        $tradeswithzerorew = $DB->get_records_sql(
            "SELECT t.id, t.name
               FROM {block_playerhud_trades} t
              WHERE t.blockinstanceid = :iid
                AND EXISTS (
                    SELECT 1 FROM {block_playerhud_trade_rewards} r
                     WHERE r.tradeid = t.id AND r.itemid $itsql2
                )
                AND NOT EXISTS (
                    SELECT 1 FROM {block_playerhud_trade_rewards} r2
                     WHERE r2.tradeid = t.id AND r2.itemid $itnot2
                )",
            array_merge(['iid' => $instanceid], $itparams2, $itnotparams2)
        );

        return $tradeswithzeroreqs + $tradeswithzerorew;
    }

    /**
     * Returns the quests that depend on the given items, split by how they use them.
     *
     * 'requirement' lists specific-item quests that need one of the items to be completed;
     * 'reward' lists quests that hand one of them out. Both are what a teacher must hear about
     * before deleting or disabling an item, since the quest then cannot be completed (or loses
     * its item reward) and is hidden from students. 'choices' lists the story choices that charge
     * one of the items: once it is deleted they stop charging it.
     *
     * @param int $instanceid Block instance ID.
     * @param int[] $itemids Item IDs being deleted or disabled.
     * @return array{requirement: \stdClass[], reward: \stdClass[], choices: \stdClass[]} Records
     *         (id, name) keyed by ID; for choices the name is the choice text.
     */
    public static function find_affected_quests(int $instanceid, array $itemids): array {
        global $DB;

        $result = ['requirement' => [], 'reward' => [], 'choices' => []];
        if (empty($itemids)) {
            return $result;
        }

        [$reqsql, $reqparams] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED, 'qr');
        $reqparams['iid'] = $instanceid;
        $reqparams['type'] = \block_playerhud\quest::TYPE_SPECIFIC_ITEM;
        $result['requirement'] = $DB->get_records_select(
            'block_playerhud_quests',
            "blockinstanceid = :iid AND type = :type AND req_itemid $reqsql",
            $reqparams,
            'name ASC',
            'id, name'
        );

        [$rewsql, $rewparams] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED, 'qw');
        $rewparams['iid'] = $instanceid;
        $result['reward'] = $DB->get_records_select(
            'block_playerhud_quests',
            "blockinstanceid = :iid AND reward_itemid $rewsql",
            $rewparams,
            'name ASC',
            'id, name'
        );

        [$chsql, $chparams] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED, 'qc');
        $chparams['iid'] = $instanceid;
        $result['choices'] = $DB->get_records_sql(
            "SELECT ch.id, ch.text AS name
               FROM {block_playerhud_choices} ch
               JOIN {block_playerhud_story_nodes} n ON n.id = ch.nodeid
               JOIN {block_playerhud_chapters} c ON c.id = n.chapterid
              WHERE c.blockinstanceid = :iid AND ch.cost_itemid $chsql
           ORDER BY ch.text ASC",
            $chparams
        );

        return $result;
    }

    /**
     * Lists what stops working for students while an item is disabled.
     *
     * @param int $instanceid Block instance ID.
     * @param int $itemid Item ID.
     * @return array The lists of find_affected_quests() plus 'trades', the trades that use the item; all of them empty
     *         when nothing depends on it.
     */
    public static function find_disable_impact(int $instanceid, int $itemid): array {
        $impact = self::find_affected_quests($instanceid, [$itemid]);
        $impact['trades'] = self::find_orphaned_trades($instanceid, [$itemid])
            + self::find_affected_surviving_trades($instanceid, [$itemid]);

        return $impact;
    }

    /**
     * Stops the story choices of the instance from charging items that are being deleted.
     *
     * A choice that still charged a deleted item could never be afforded (the balance of a
     * deleted item is always 0), so every student would be stuck behind it. It becomes free,
     * which is also what saving the scene again does with an item that no longer exists.
     *
     * @param int $instanceid Block instance ID.
     * @param int[] $itemids Item IDs being deleted.
     */
    private static function clear_story_choice_costs(int $instanceid, array $itemids): void {
        global $DB;

        if (empty($itemids)) {
            return;
        }

        [$insql, $inparams] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED, 'sc');
        $inparams['iid'] = $instanceid;
        $select = "nodeid IN (SELECT n.id
                                FROM {block_playerhud_story_nodes} n
                                JOIN {block_playerhud_chapters} c ON c.id = n.chapterid
                               WHERE c.blockinstanceid = :iid)
                   AND cost_itemid $insql";
        // The timestamp goes first: once cost_itemid is zeroed these rows no longer match.
        $DB->set_field_select('block_playerhud_choices', 'timemodified', time(), $select, $inparams);
        $DB->set_field_select('block_playerhud_choices', 'cost_item_qty', 1, $select, $inparams);
        $DB->set_field_select('block_playerhud_choices', 'cost_itemid', 0, $select, $inparams);
    }

    /**
     * Turns every quest that rewards one of the given items into an XP-only quest.
     *
     * Called when the items are deleted: a dangling reward id would otherwise stay behind,
     * silently paying nothing for the item part.
     *
     * @param int $instanceid Block instance ID.
     * @param int[] $itemids Item IDs being deleted.
     */
    private static function clear_quest_rewards(int $instanceid, array $itemids): void {
        global $DB;

        if (empty($itemids)) {
            return;
        }

        [$insql, $inparams] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED, 'cr');
        $inparams['iid'] = $instanceid;
        $select = "blockinstanceid = :iid AND reward_itemid $insql";

        // The reward_itemid update goes last, because the selection depends on that column.
        $DB->set_field_select('block_playerhud_quests', 'reward_itemqty', 1, $select, $inparams);
        $DB->set_field_select('block_playerhud_quests', 'timemodified', time(), $select, $inparams);
        $DB->set_field_select('block_playerhud_quests', 'reward_itemid', 0, $select, $inparams);
    }

    /**
     * Returns trades that reference the given items but would survive their
     * removal — i.e. the item is stripped from the trade, yet it keeps at least
     * one requirement and one reward, so it is NOT deleted.
     *
     * These are the trades shown as an informational notice (the item is
     * silently removed from them) as opposed to the orphaned ones that are
     * deleted outright. Orphaned trades are excluded from the result.
     *
     * @param int $instanceid Block instance ID.
     * @param int[] $itemids Item IDs being deleted.
     * @return \stdClass[] Surviving affected trade records (id, name) keyed by trade ID.
     */
    public static function find_affected_surviving_trades(int $instanceid, array $itemids): array {
        global $DB;

        if (empty($itemids)) {
            return [];
        }

        [$rsql, $rparams] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED, 'sr');
        [$wsql, $wparams] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED, 'sw');

        $affected = $DB->get_records_sql(
            "SELECT t.id, t.name
               FROM {block_playerhud_trades} t
              WHERE t.blockinstanceid = :iid
                AND (
                    EXISTS (
                        SELECT 1 FROM {block_playerhud_trade_reqs} r
                         WHERE r.tradeid = t.id AND r.itemid $rsql
                    )
                    OR EXISTS (
                        SELECT 1 FROM {block_playerhud_trade_rewards} w
                         WHERE w.tradeid = t.id AND w.itemid $wsql
                    )
                )",
            array_merge(['iid' => $instanceid], $rparams, $wparams)
        );

        // The orphaned trades are reported separately (they get deleted), so drop them here.
        foreach (self::find_orphaned_trades($instanceid, $itemids) as $id => $orphan) {
            unset($affected[$id]);
        }

        return $affected;
    }

    /**
     * Returns each holder's total recorded XP for the given items, summed across both
     * block_playerhud_inventory (legacy, frozen) and block_playerhud_stack_log (every grant
     * since) — deleting an item must reverse XP earned through either storage generation, not
     * just the one that happened to exist when this code was first written.
     *
     * The sum is the XP each holder still has from these items, net of any teacher revoke —
     * that XP was already deducted once, so it must not be deducted again here:
     * - a revoked legacy inventory copy keeps its original xpawarded, so it is left out;
     * - a stack_log 'revoked' row repeats its grant's xpawarded (for the audit log), so it
     *   counts negatively and cancels that grant out;
     * - a consume row always carries xpawarded = 0, and spending an item never gives XP back.
     *
     * @param int[] $itemids Item IDs.
     * @return \stdClass[] Records with userid and totalxp, keyed by userid.
     */
    private static function get_xp_holders(array $itemids): array {
        global $DB;

        if (empty($itemids)) {
            return [];
        }

        // Two separate get_in_or_equal() calls with distinct param prefixes — the pgsql native
        // driver requires one bound value per occurrence of a named placeholder in the SQL
        // text, not one per distinct name, so the same $insql/$inparams pair cannot be reused
        // for both UNION branches.
        [$insql1, $inparams1] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED, 'xh1');
        [$insql2, $inparams2] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED, 'xh2');
        $sql = "SELECT userid, SUM(xpawarded) AS totalxp
                  FROM (
                      SELECT userid, xpawarded
                        FROM {block_playerhud_inventory}
                       WHERE itemid $insql1 AND source <> 'revoked'
                       UNION ALL
                      SELECT userid,
                             CASE WHEN source = 'revoked' THEN -xpawarded ELSE xpawarded END AS xpawarded
                        FROM {block_playerhud_stack_log}
                       WHERE itemid $insql2
                  ) combined
              GROUP BY userid";

        return $DB->get_records_sql($sql, array_merge($inparams1, $inparams2));
    }

    /**
     * Summarises the recorded XP impact of deleting the given items.
     *
     * Aggregate only (student count and total XP), never a per-student breakdown, so the
     * confirmation screen stays short even on a large course. Only counts holders that actually
     * earned XP (totalxp > 0); a copy from an infinite drop or a zero-XP item never shows up
     * here, since deleting it never touches anyone's balance.
     *
     * @param int[] $itemids Item IDs being deleted.
     * @return \stdClass {studentcount: int, totalxp: int}.
     */
    public static function find_xp_impact(array $itemids): \stdClass {
        $impact = (object) ['studentcount' => 0, 'totalxp' => 0];

        foreach (self::get_xp_holders($itemids) as $holder) {
            if ((int) $holder->totalxp > 0) {
                $impact->studentcount++;
                $impact->totalxp += (int) $holder->totalxp;
            }
        }

        return $impact;
    }

    /**
     * Deletes an item record, its inventory/drop dependencies, and any orphaned
     * trades in a single delegated transaction.
     *
     * Caller is responsible for capability checks and for finding $tradeids
     * via find_orphaned_trades() before calling this method.
     *
     * @param \stdClass $item Item record (must include id).
     * @param int $instanceid Block instance ID.
     * @param context_block $context Block context (for file deletion).
     * @param int[] $tradeids Orphaned trade IDs to cascade-delete.
     */
    public static function delete_item(\stdClass $item, int $instanceid, context_block $context, array $tradeids = []): void {
        global $DB;

        $itemid = $item->id;
        $transaction = $DB->start_delegated_transaction();

        if (!self::reserve_items([$itemid], $instanceid)) {
            $transaction->allow_commit();
            return;
        }

        self::delete_orphaned_trades($tradeids, $instanceid);
        self::clear_quest_rewards($instanceid, [$itemid]);
        self::clear_story_choice_costs($instanceid, [$itemid]);

        // Remove each holder's recorded XP for this item (both storage generations).
        $holders = self::get_xp_holders([$itemid]);
        if ($holders) {
            self::remove_xp_from_holders($holders, $instanceid);
        }

        $DB->delete_records('block_playerhud_inventory', ['itemid' => $itemid]);
        $DB->delete_records('block_playerhud_stack', ['itemid' => $itemid]);
        $DB->delete_records('block_playerhud_stack_log', ['itemid' => $itemid]);
        $DB->delete_records('block_playerhud_drops', ['itemid' => $itemid]);
        $DB->delete_records('block_playerhud_trade_reqs', ['itemid' => $itemid]);
        $DB->delete_records('block_playerhud_trade_rewards', ['itemid' => $itemid]);

        $fs = get_file_storage();
        $fs->delete_area_files($context->id, 'block_playerhud', 'item_image', $itemid);
        $DB->delete_records('block_playerhud_items', ['id' => $itemid]);

        $transaction->allow_commit();
    }

    /**
     * Bulk-deletes items, their inventory/drop dependencies, and any orphaned
     * trades in a single delegated transaction.
     *
     * Caller is responsible for capability checks and for finding $tradeids
     * via find_orphaned_trades() before calling this method.
     *
     * @param \stdClass[] $items Validated item records keyed by ID.
     * @param int $instanceid Block instance ID.
     * @param context_block $context Block context (for file deletion).
     * @param int[] $tradeids Orphaned trade IDs to cascade-delete.
     */
    public static function bulk_delete_items(
        array $items,
        int $instanceid,
        context_block $context,
        array $tradeids = []
    ): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();

        $itemids = self::reserve_items(array_keys($items), $instanceid);
        if (!$itemids) {
            $transaction->allow_commit();
            return;
        }
        [$iteminsql, $iteminparams] = $DB->get_in_or_equal($itemids);

        self::delete_orphaned_trades($tradeids, $instanceid);
        self::clear_quest_rewards($instanceid, $itemids);
        self::clear_story_choice_costs($instanceid, $itemids);

        $holders = self::get_xp_holders($itemids);
        if ($holders) {
            self::remove_xp_from_holders($holders, $instanceid);
        }

        $DB->delete_records_select('block_playerhud_inventory', "itemid $iteminsql", $iteminparams);
        $DB->delete_records_select('block_playerhud_stack', "itemid $iteminsql", $iteminparams);
        $DB->delete_records_select('block_playerhud_stack_log', "itemid $iteminsql", $iteminparams);
        $DB->delete_records_select('block_playerhud_drops', "itemid $iteminsql", $iteminparams);
        $DB->delete_records_select('block_playerhud_trade_reqs', "itemid $iteminsql", $iteminparams);
        $DB->delete_records_select('block_playerhud_trade_rewards', "itemid $iteminsql", $iteminparams);

        $fs = get_file_storage();
        foreach ($itemids as $delid) {
            $fs->delete_area_files($context->id, 'block_playerhud', 'item_image', $delid);
        }
        $DB->delete_records_select('block_playerhud_items', "id $iteminsql", $iteminparams);

        $transaction->allow_commit();
    }

    /**
     * Reserves items for the current transaction and returns the IDs of those that still exist.
     *
     * The write changes nothing, but it holds the rows until the commit: another request deleting the same
     * items waits here, and then finds them gone instead of taking their XP back a second time. Must be
     * called inside a transaction, before the XP of the holders is read.
     *
     * @param int[] $itemids Item IDs.
     * @param int $instanceid Owning block instance ID.
     * @return int[] The IDs that still exist in the instance.
     */
    private static function reserve_items(array $itemids, int $instanceid): array {
        global $DB;

        if (empty($itemids)) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED);
        $params['instanceid'] = $instanceid;
        $select = "id $insql AND blockinstanceid = :instanceid";
        $DB->set_field_select('block_playerhud_items', 'blockinstanceid', $instanceid, $select, $params);

        return array_map('intval', $DB->get_fieldset_select('block_playerhud_items', 'id', $select, $params));
    }

    /**
     * Deletes orphaned trade records and all their req/reward/log rows, and switches off the
     * quests that tracked them.
     *
     * @param int[] $tradeids Trade IDs to delete.
     * @param int $instanceid Block instance ID.
     */
    private static function delete_orphaned_trades(array $tradeids, int $instanceid): void {
        global $DB;

        if (empty($tradeids)) {
            return;
        }

        [$tdsql, $tdparams] = $DB->get_in_or_equal($tradeids);
        $DB->delete_records_select('block_playerhud_trade_reqs', "tradeid $tdsql", $tdparams);
        $DB->delete_records_select('block_playerhud_trade_rewards', "tradeid $tdsql", $tdparams);
        $DB->delete_records_select('block_playerhud_trade_log', "tradeid $tdsql", $tdparams);
        $DB->delete_records_select('block_playerhud_trades', "id $tdsql", $tdparams);
        \block_playerhud\quest::disable_for_removed_targets(
            $instanceid,
            \block_playerhud\quest::TYPE_SPECIFIC_TRADE,
            $tradeids
        );
    }

    /**
     * Subtracts each player's recorded XP (SUM of xpawarded) for the deleted item(s).
     *
     * Deducting the recorded value instead of the item's current xp means a holder whose
     * copies came from a mix of finite and infinite drops only loses what they actually
     * earned. The two former call sites (single-item and bulk delete) collapsed into this one
     * helper once both started reading the same recorded total instead of recomputing it two
     * different (and differently buggy) ways.
     *
     * @param \stdClass[] $holders Records with userid and totalxp (SUM of xpawarded).
     * @param int $instanceid Block instance ID.
     */
    private static function remove_xp_from_holders(array $holders, int $instanceid): void {
        global $DB;

        $userids = array_keys($holders);
        [$usql, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'usr');
        $uparams['instanceid'] = $instanceid;

        $players = $DB->get_records_select(
            'block_playerhud_user',
            "blockinstanceid = :instanceid AND userid $usql",
            $uparams,
            '',
            'userid, id, currentxp, timemodified, enable_gamification'
        );

        foreach ($holders as $holder) {
            if (isset($players[$holder->userid]) && (int)$holder->totalxp > 0) {
                $player = $players[$holder->userid];
                \block_playerhud\game::change_xp($player, -(int)$holder->totalxp, $instanceid);
            }
        }
    }
}
