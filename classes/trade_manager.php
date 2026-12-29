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

namespace block_playerhud;

/**
 * Trade manager class for PlayerHUD block.
 * Handles shop, economy, and atomic transactions.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class trade_manager {
    /**
     * @var int Value of groupid when the group or grouping a trade was restricted to did not come in the restore.
     *      Nobody belongs to it, so the trade stays closed until the teacher picks another group. The column holds
     *      groups as positive ids and groupings as negative ones, so the marker is a number no grouping reaches.
     */
    public const GROUP_MISSING = -9999999999;

    /**
     * Tells whether the group restriction of a trade lets a user in.
     *
     * Shared by the shop, which leaves out what the user cannot trade, and by execute_trade().
     *
     * @param int $groupid The trade's groupid column: a group, a grouping as a negative id, or 0 for everyone.
     * @param array $usergroups What groups_get_user_groups() returns for the user in the course of the block.
     * @return bool
     */
    public static function is_open_to_groups(int $groupid, array $usergroups): bool {
        if ($groupid === 0) {
            return true;
        }
        if ($groupid > 0) {
            return in_array($groupid, array_map('intval', $usergroups[0] ?? []), true);
        }
        return $groupid !== self::GROUP_MISSING && !empty($usergroups[abs($groupid)]);
    }

    /**
     * Executes a trade transaction securely, checking balances, limits, and enforcing atomic operations.
     *
     * @param int $tradeid The trade ID.
     * @param int $userid The user ID.
     * @param int $instanceid The block instance ID.
     * @param int $courseid The course ID (required for group checks).
     * @param string $code Signature of the trade link (utils::trade_link_token()); a trade shown in the shop needs none.
     * @return string A comma-separated string of the received items.
     * @throws \moodle_exception If any business rule is violated.
     */
    public static function execute_trade(int $tradeid, int $userid, int $instanceid, int $courseid, string $code = ''): string {
        global $DB;

        \block_playerhud\utils::require_feature($instanceid, 'items');

        $trade = $DB->get_record('block_playerhud_trades', ['id' => $tradeid, 'blockinstanceid' => $instanceid]);
        if (!$trade) {
            throw new \moodle_exception('error_trade_invalid', 'block_playerhud');
        }
        // A trade left out of the shop is reached only through its shortcode: without the signature of its link, a
        // student could make it by its id from content they cannot see. The answer is the one a missing trade gets.
        if ((int) $trade->centralized !== 1 && !\block_playerhud\utils::trade_link_matches((int) $trade->id, $code)) {
            throw new \moodle_exception('error_trade_invalid', 'block_playerhud');
        }

        if (!self::is_open_to_groups((int) $trade->groupid, groups_get_user_groups($courseid, $userid))) {
            throw new \moodle_exception('error_trade_group', 'block_playerhud');
        }

        $requirements = $DB->get_records('block_playerhud_trade_reqs', ['tradeid' => $trade->id]);
        $rewards = $DB->get_records('block_playerhud_trade_rewards', ['tradeid' => $trade->id]);

        $allitemids = [];
        if ($requirements) {
            foreach ($requirements as $req) {
                $allitemids[$req->itemid] = $req->itemid;
            }
        }
        if ($rewards) {
            foreach ($rewards as $rew) {
                $allitemids[$rew->itemid] = $rew->itemid;
            }
        }

        $itemsmap = [];
        if (!empty($allitemids)) {
            [$itminsql, $itminparams] = $DB->get_in_or_equal($allitemids, SQL_PARAMS_NAMED, 'itm');
            $itemsmap = $DB->get_records_select('block_playerhud_items', "id $itminsql", $itminparams);
        }

        // A trade with any disabled requirement/reward item is unavailable, even if reached
        // directly (not just hidden from the shop listing) — mirrors game::get_full_trades().
        foreach ($itemsmap as $tradeitem) {
            if (!$tradeitem->enabled) {
                throw new \moodle_exception('error_trade_invalid', 'block_playerhud');
            }
        }

        $myclassid = 0;
        $rpgprog = $DB->get_record('block_playerhud_rpg_progress', [
            'userid' => $userid,
            'blockinstanceid' => $instanceid,
        ]);
        if ($rpgprog) {
            $myclassid = $rpgprog->classid;
        }

        if ($rewards) {
            foreach ($rewards as $rew) {
                if (isset($itemsmap[$rew->itemid]) && !empty($itemsmap[$rew->itemid]->required_class_id)) {
                    $reqclass = $itemsmap[$rew->itemid]->required_class_id;
                    if (!\block_playerhud\utils::is_visible_for_class($reqclass, $myclassid)) {
                        throw new \moodle_exception('error_trade_class', 'block_playerhud');
                    }
                }
            }
        }

        $lockfactory = \core\lock\lock_config::get_lock_factory('block_playerhud');
        $lockkey = 'trade_usr_' . $userid . '_inst_' . $instanceid;
        $lock = $lockfactory->get_lock($lockkey, 10);

        if (!$lock) {
            throw new \moodle_exception('error_trade_lock', 'block_playerhud');
        }

        $transaction = null;

        try {
            // Check inside the lock to prevent a race condition where two simultaneous requests
            // both pass the check before either one writes to the trade log.
            if ($trade->onetime == 1) {
                $alreadytraded = $DB->record_exists(
                    'block_playerhud_trade_log',
                    ['tradeid' => $trade->id, 'userid' => $userid]
                );
                if ($alreadytraded) {
                    throw new \moodle_exception('error_trade_onetime', 'block_playerhud');
                }
            }

            // Sum requirement quantities per item first — a trade could in principle carry two
            // separate requirement rows for the same item, and checking each row's own qty
            // against the same fresh get_available_quantity() call independently (instead of
            // against what earlier rows in the same trade already claim) would let both pass
            // even when the combined need exceeds the user's balance.
            $neededbyitem = [];
            if ($requirements) {
                foreach ($requirements as $req) {
                    $neededbyitem[$req->itemid] = ($neededbyitem[$req->itemid] ?? 0) + (int) $req->qty;
                }
            }

            $availablemap = \block_playerhud\local\external_items::get_available_quantities_bulk(
                $instanceid,
                array_keys($neededbyitem),
                $userid
            );

            foreach ($neededbyitem as $reqitemid => $needed) {
                $available = $availablemap[$reqitemid] ?? 0;

                if ($available < $needed) {
                    throw self::insufficient_items_exception($itemsmap[$reqitemid] ?? null, $needed - $available);
                }
            }

            $transaction = $DB->start_delegated_transaction();

            if ($requirements) {
                foreach ($requirements as $req) {
                    $consumed = \block_playerhud\local\external_items::consume(
                        $instanceid,
                        $req->itemid,
                        $userid,
                        (int) $req->qty
                    );
                    if ($consumed !== true) {
                        // The aggregate check above already verified the combined balance is
                        // enough; a false/null here means it changed from under us between that
                        // check and this write (e.g. a concurrent external grant/consume on the
                        // same item) — treat it as insufficient rather than silently short the
                        // requirement and still hand over the reward.
                        $balance = \block_playerhud\local\external_items::get_available_quantities_bulk(
                            $instanceid,
                            [(int) $req->itemid],
                            $userid
                        );
                        $missing = max(1, (int) $req->qty - (int) ($balance[$req->itemid] ?? 0));
                        throw self::insufficient_items_exception($itemsmap[$req->itemid] ?? null, $missing);
                    }
                }
            }

            $rewardsnames = [];

            if ($rewards) {
                foreach ($rewards as $rew) {
                    if (!isset($itemsmap[$rew->itemid])) {
                        continue;
                    }

                    $rewarditem = $itemsmap[$rew->itemid];

                    // Trade rewards never award the item's own XP — a shop purchase is a spend,
                    // not an earn, the same as this code has always behaved.
                    $granted = \block_playerhud\local\external_items::grant(
                        $instanceid,
                        $rew->itemid,
                        $userid,
                        (int) $rew->qty,
                        'shop',
                        true
                    );
                    // A no-op grant (stock lock timeout) must roll back the consumed cost and
                    // the trade log instead of charging the student for nothing.
                    if ($granted <= 0) {
                        throw new \moodle_exception('error_reward_unavailable', 'block_playerhud');
                    }
                    $rewardsnames[] = "{$rew->qty}x " . format_string($rewarditem->name);
                }
            }

            $log = new \stdClass();
            $log->tradeid = $trade->id;
            $log->userid = $userid;
            $log->timecreated = time();
            $log->id = $DB->insert_record('block_playerhud_trade_log', $log);

            event\trade_completed::create([
                'context' => \context_block::instance($instanceid),
                'objectid' => (int)$log->id,
                'relateduserid' => $userid,
                'other' => ['tradeid' => (int)$trade->id],
            ])->trigger();

            $transaction->allow_commit();

            return implode(', ', $rewardsnames);
        } catch (\Exception $e) {
            if ($transaction !== null) {
                $transaction->rollback($e);
            }
            throw $e;
        } finally {
            $lock->release();
        }
    }

    /**
     * Builds the error for a requirement the student cannot cover, with the item and the amount
     * that is missing filled in, so the message never shows its raw placeholders.
     *
     * @param \stdClass|null $item The required item, or null when it is no longer known.
     * @param int $missing How many units the student is short.
     * @return \moodle_exception
     */
    private static function insufficient_items_exception(?\stdClass $item, int $missing): \moodle_exception {
        $a = new \stdClass();
        $a->missing = $missing;
        $a->name = $item ? format_string($item->name) : get_string('item', 'block_playerhud');

        return new \moodle_exception('error_trade_insufficient', 'block_playerhud', '', $a);
    }
}
