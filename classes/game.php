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

use block_playerhud\local\analytics;

/**
 * Game logic class for PlayerHUD block.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class game {
    /** @var int Milestone bitmask: first PlayerCoin collected. */
    const MILESTONE_COIN = 1;

    /** @var int Milestone bitmask: first quest reward claimed. */
    const MILESTONE_FIRSTQUEST = 2;

    /** @var int Milestone bitmask: mascot introduction shown. */
    const MILESTONE_INTRO = 4;

    /**
     * @var int Milestone bitmask: the student answered the notice that classmates see them (their name and XP in
     * the ranking, their level, XP and items in the course profile). Until then classmates see neither.
     */
    const MILESTONE_RANKING = 8;

    /** @var int Lowest karma a player can have. */
    const KARMA_MIN = -999;

    /** @var int Highest karma a player can have. */
    const KARMA_MAX = 999;

    /** @var int XP per level when the block configuration sets none. */
    const DEFAULT_XP_PER_LEVEL = 100;

    /** @var int Number of levels when the block configuration sets none. */
    const DEFAULT_MAX_LEVELS = 20;

    /**
     * Bring a karma value (a player's, a choice's requirement or its change) inside the range a player can reach.
     *
     * @param int $value The raw value.
     * @return int The value limited to KARMA_MIN..KARMA_MAX.
     */
    public static function clamp_karma(int $value): int {
        return max(self::KARMA_MIN, min(self::KARMA_MAX, $value));
    }

    /**
     * A player's record, without creating one for a user who never played.
     *
     * For read-only consumers (filters, availability conditions), which must not turn every visitor
     * into a player the way get_player() does.
     *
     * @param int $blockinstanceid The block instance ID.
     * @param int $userid The user ID.
     * @return \stdClass|false The player record, or false if there is none.
     */
    public static function peek_player(int $blockinstanceid, int $userid): \stdClass|false {
        global $DB;
        return $DB->get_record('block_playerhud_user', ['blockinstanceid' => $blockinstanceid, 'userid' => $userid]);
    }

    /**
     * Names of the character classes of a block instance, keyed by id and sorted by name.
     *
     * The names are raw: the caller formats them for its own output.
     *
     * @param int $blockinstanceid The block instance ID.
     * @return array Class name keyed by class ID.
     */
    public static function get_class_names(int $blockinstanceid): array {
        global $DB;
        return $DB->get_records_menu('block_playerhud_classes', ['blockinstanceid' => $blockinstanceid], 'name ASC', 'id, name');
    }

    /**
     * XP per level and number of levels of a block configuration, with the defaults applied.
     *
     * @param \stdClass $config The block instance configuration.
     * @return int[] [XP per level, number of levels].
     */
    public static function level_settings(\stdClass $config): array {
        return [
            isset($config->xp_per_level) ? (int) $config->xp_per_level : self::DEFAULT_XP_PER_LEVEL,
            isset($config->max_levels) ? (int) $config->max_levels : self::DEFAULT_MAX_LEVELS,
        ];
    }

    /**
     * The level a given amount of XP reaches under a block configuration.
     *
     * @param \stdClass $config The block instance configuration.
     * @param int $xp Player XP.
     * @return int Level, between 1 and the configured number of levels.
     */
    public static function level_for_xp(\stdClass $config, int $xp): int {
        [$xpperlevel, $maxlevels] = self::level_settings($config);
        return self::xp_to_level($xp, $xpperlevel, $maxlevels);
    }

    /**
     * Get or create a player record.
     *
     * @param int $blockinstanceid The block instance ID.
     * @param int $userid The user ID.
     * @return \stdClass The player object.
     */
    public static function get_player(int $blockinstanceid, int $userid): \stdClass {
        global $DB;
        $player = $DB->get_record('block_playerhud_user', [
            'blockinstanceid' => $blockinstanceid,
            'userid' => $userid,
        ]);

        if (!$player) {
            $player = new \stdClass();
            $player->blockinstanceid = $blockinstanceid;
            $player->userid = $userid;
            $player->currentxp = 0;
            $player->enable_gamification = 1;
            $player->ranking_visibility = 1;
            $player->milestones = 0;
            $player->timecreated = time();
            $player->timemodified = time();
            $player->id = $DB->insert_record('block_playerhud_user', $player);
        }
        return $player;
    }

    /**
     * Enable or disable gamification for a user.
     *
     * @param int $blockinstanceid The block instance ID.
     * @param int $userid The user ID.
     * @param bool $status True to enable, false to disable.
     */
    public static function toggle_gamification(int $blockinstanceid, int $userid, bool $status): void {
        global $DB;
        $player = self::get_player($blockinstanceid, $userid);
        // Only the preference is written: the whole row would put back the XP it had when it was read.
        $DB->set_field('block_playerhud_user', 'enable_gamification', $status ? 1 : 0, ['id' => $player->id]);
    }

    /**
     * Get user inventory for this block instance.
     *
     * Unions two sources: block_playerhud_inventory (legacy, one row per unit, frozen) and
     * block_playerhud_stack (one synthetic row per item type currently held with qty > 0) —
     * every item granted through external_items::grant() from now on lives only in the
     * latter. The caller (block_playerhud.php's "recent items" widget) already deduplicates
     * by item id itself, so a single synthetic row per item type here is sufficient; the
     * legacy branch is left as one row per unit, unchanged. unique_inventory_id is negated
     * for stack-derived rows so it never collides with a real inventory row id.
     *
     * @param int $userid The user ID.
     * @param int $blockinstanceid The block instance ID.
     * @return array List of items.
     */
    public static function get_inventory(int $userid, int $blockinstanceid): array {
        global $DB;
        $sql = "SELECT inv.id AS unique_inventory_id, i.id, i.blockinstanceid, i.name, i.description,
                       i.image, i.xp, i.enabled, i.required_class_id, i.secret, i.tradable,
                       i.action_type, i.action_value, i.timecreated, i.timemodified,
                       inv.timecreated AS collecteddate
                  FROM {block_playerhud_items} i
                  JOIN {block_playerhud_inventory} inv ON inv.itemid = i.id
                 WHERE inv.userid = :userid1 AND i.blockinstanceid = :pid1
                       AND inv.source NOT IN ('revoked', 'consumed')
                UNION ALL
                SELECT -s.id AS unique_inventory_id, i.id, i.blockinstanceid, i.name, i.description,
                       i.image, i.xp, i.enabled, i.required_class_id, i.secret, i.tradable,
                       i.action_type, i.action_value, i.timecreated, i.timemodified,
                       s.timemodified AS collecteddate
                  FROM {block_playerhud_items} i
                  JOIN {block_playerhud_stack} s ON s.itemid = i.id
                 WHERE s.userid = :userid2 AND i.blockinstanceid = :pid2 AND s.qty > 0
              ORDER BY collecteddate DESC, unique_inventory_id DESC";
        return $DB->get_records_sql($sql, [
            'userid1' => $userid, 'pid1' => $blockinstanceid,
            'userid2' => $userid, 'pid2' => $blockinstanceid,
        ]);
    }

    /**
     * Check if user has a specific item.
     *
     * A convenience for callers outside the item engine (the tests use it to assert holdings);
     * the pages and web services read quantities from external_items directly.
     *
     * @param int $userid User ID.
     * @param int $itemid Item ID.
     * @return bool True if exists.
     */
    public static function has_item(int $userid, int $itemid): bool {
        global $DB;
        $blockinstanceid = (int) $DB->get_field('block_playerhud_items', 'blockinstanceid', ['id' => $itemid]);
        if ($blockinstanceid <= 0) {
            return false;
        }
        return \block_playerhud\local\external_items::get_available_quantity($blockinstanceid, $itemid, $userid) > 0;
    }

    /**
     * Reserves a player row for the current transaction and returns it as it is now.
     *
     * The write comes first on purpose: it changes nothing, but the database then holds the row until the
     * outermost transaction commits, so another request that changes the same player waits for that commit
     * and reads what it left. Must be called inside a transaction.
     *
     * @param \stdClass $player Player record (block_playerhud_user) with id and userid.
     * @return \stdClass The stored row.
     */
    private static function reserve_player(\stdClass $player): \stdClass {
        global $DB;

        $DB->set_field('block_playerhud_user', 'userid', (int) $player->userid, ['id' => (int) $player->id]);
        return $DB->get_record('block_playerhud_user', ['id' => (int) $player->id], '*', MUST_EXIST);
    }

    /**
     * Records that a one-time milestone was reached.
     *
     * Only the bitmask is written. timemodified is the ranking's tie-breaker and moves only with an XP gain, and
     * saving the whole row would overwrite what a concurrent request changed since $player was read.
     *
     * @param \stdClass $player Player record, whose milestones are updated in place.
     * @param int $milestone One of the MILESTONE_* bits.
     * @return void
     */
    public static function mark_milestone(\stdClass $player, int $milestone): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            $player->milestones = (int) self::reserve_player($player)->milestones | $milestone;
            $DB->set_field('block_playerhud_user', 'milestones', $player->milestones, ['id' => $player->id]);
            $transaction->allow_commit();
        } catch (\Exception $e) {
            $transaction->rollback($e);
            throw $e;
        }
    }

    /**
     * Applies a signed XP change to a player, persists it and fires xp_changed.
     *
     * Central point for every XP gain and loss so the event always fires. The
     * new total is floored at 0; the event carries the delta actually applied
     * (new - old), which differs from $delta only when the floor clamps a loss.
     *
     * Only a gain advances the player's timemodified, the tie-breaker of the ranking (the
     * earliest to reach an XP wins). A loss is a correction by the game master, so the player
     * keeps the date they reached their XP instead of falling behind everyone they tied with.
     *
     * The balance is read again once the row is reserved (see reserve_player()), so a stale $player never
     * overwrites an XP change made since it was loaded, even when the caller has a transaction of its
     * own open; on return $player carries the saved currentxp.
     *
     * @param \stdClass $player Player record (block_playerhud_user) with id, userid, currentxp.
     * @param int $delta Signed XP change (positive to award, negative to deduct).
     * @param int $instanceid Block instance ID (source of the event context and course).
     * @return int The XP actually applied (new - old); 0 when nothing changed.
     */
    public static function change_xp(\stdClass $player, int $delta, int $instanceid): int {
        global $DB;

        // Callers read the player row earlier, so adding the delta to that copy and saving the whole
        // row would overwrite an XP change made in between (and any other column changed since).
        // Only the XP columns are written, from the balance read after the row is reserved. A lock
        // would not do: it would be released before a transaction opened by the caller commits.
        $transaction = $DB->start_delegated_transaction();
        try {
            $old = (int) self::reserve_player($player)->currentxp;
            $new = max(0, $old + $delta);
            $applied = $new - $old;

            $player->currentxp = $new;
            if ($applied !== 0) {
                $update = (object) ['id' => (int) $player->id, 'currentxp' => $new];
                if ($applied > 0) {
                    $update->timemodified = time();
                    $player->timemodified = $update->timemodified;
                }
                $DB->update_record('block_playerhud_user', $update);
            }
            $transaction->allow_commit();
        } catch (\Exception $e) {
            $transaction->rollback($e);
            throw $e;
        }

        if ($applied === 0) {
            return 0;
        }

        $context = \context_block::instance($instanceid);
        $coursectx = $context->get_course_context(false);
        $courseid = $coursectx ? (int)$coursectx->instanceid : 0;

        event\xp_changed::create([
            'context'       => $context,
            'objectid'      => (int)$player->id,
            'relateduserid' => (int)$player->userid,
            'other'         => ['delta' => $applied, 'courseid' => $courseid, 'newxp' => $new],
        ])->trigger();

        return $applied;
    }

    /**
     * Builds the condition that restricts rows of a player to the students the teacher's reports talk about.
     *
     * The students table, the cards (total XP, leader, most collected item), the level and quest charts and the export
     * must describe the same people: players the core counts as actively enrolled in the course (status, method and the
     * start and end dates, the rule is_enrolled(..., true) applies) who do not hold block/playerhud:manage and are not
     * site administrators (they bypass the capability system, so get_users_by_capability() does not list them).
     *
     * @param int $courseid Course ID.
     * @param string $alias Alias, in the query, of the table whose userid column is checked.
     * @return array [string $sql, array $params] Condition to append with AND.
     */
    public static function report_population_condition(int $courseid, string $alias): array {
        global $DB;

        $coursecontext = \context_course::instance($courseid);
        [$esql, $params] = get_enrolled_sql($coursecontext, '', 0, true);
        $sql = "{$alias}.userid IN ($esql)";

        $managers = get_users_by_capability($coursecontext, 'block/playerhud:manage', 'u.id');
        $excludedids = array_unique(array_merge(array_keys($managers), array_keys(get_admins())));
        if (!empty($excludedids)) {
            [$insql, $inparams] = $DB->get_in_or_equal($excludedids, SQL_PARAMS_NAMED, 'popexm', false);
            $sql .= " AND {$alias}.userid $insql";
            $params += $inparams;
        }

        return [$sql, $params];
    }

    /**
     * Refuses a collection whose drop code does not match.
     *
     * Entry points serving a student (the web service and the page fallback) call it before process_collection(): the
     * id is sequential and can be guessed, the code is only in the content that holds the shortcode. A drop that does
     * not exist gets the same answer as a wrong code, so the answer does not tell which ids exist.
     *
     * @param int $instanceid Block instance ID.
     * @param int $dropid Drop ID.
     * @param string $code Code the request carries; empty from an older filter_playerhud.
     * @return void
     * @throws \moodle_exception When the code is missing or wrong.
     */
    public static function require_drop_code(int $instanceid, int $dropid, string $code): void {
        global $DB;

        if ($code === '' && !utils::shortcode_code_required()) {
            return;
        }
        $stored = $DB->get_field('block_playerhud_drops', 'code', ['id' => $dropid, 'blockinstanceid' => $instanceid]);
        if (!utils::shortcode_code_matches($stored === false ? null : $stored, $code)) {
            throw new \moodle_exception('error_drop_invalid', 'block_playerhud');
        }
    }

    /**
     * Process item collection logic. Single source of truth for the collection rules
     * (limit/cooldown, XP grant, response shape), called by both the AJAX web service
     * and the page-request fallback (controller\collect), so the two entry points
     * cannot drift out of sync. It does not check the drop code: a caller serving a
     * student's request checks it first with require_drop_code().
     *
     * @param int $instanceid Block instance ID.
     * @param int $dropid Drop location ID.
     * @param int $userid User ID.
     * @return array Result data and game stats.
     * @throws \moodle_exception
     */
    public static function process_collection(int $instanceid, int $dropid, int $userid): array {
        global $DB;

        utils::require_feature($instanceid, 'items');

        // 1. Validation.
        $drop = $DB->get_record('block_playerhud_drops', ['id' => $dropid, 'blockinstanceid' => $instanceid], '*', MUST_EXIST);
        $item = $DB->get_record('block_playerhud_items', ['id' => $drop->itemid], '*', MUST_EXIST);

        if (!$item->enabled) {
            throw new \moodle_exception('itemnotfound', 'block_playerhud');
        }

        // An item reserved for some characters is hidden from the others on the page and in the
        // filter, but hiding is not enforcement: the collection endpoint is reachable with any
        // drop id, so the restriction has to be applied here, as trade_manager does for rewards.
        if (!empty($item->required_class_id) && $item->required_class_id !== '0') {
            $classid = (int) $DB->get_field(
                'block_playerhud_rpg_progress',
                'classid',
                ['userid' => $userid, 'blockinstanceid' => $instanceid]
            );
            if (!utils::is_visible_for_class((string) $item->required_class_id, $classid)) {
                throw new \moodle_exception('itemnotfound', 'block_playerhud');
            }
        }

        // 2. Serialize concurrent collections of this drop by this user, mirroring the
        // lock trade_manager::execute_trade() uses to prevent two simultaneous requests
        // from both passing the maxusage/cooldown check before either one writes.
        $lockfactory = \core\lock\lock_config::get_lock_factory('block_playerhud');
        $lockkey = 'collect_usr_' . $userid . '_drop_' . $drop->id;
        $lock = $lockfactory->get_lock($lockkey, 10);

        if (!$lock) {
            throw new \moodle_exception('error_collect_lock', 'block_playerhud');
        }

        // 3. Check Limits & Cooldown (sums block_playerhud_inventory and
        // block_playerhud_stack_log — see drop_guard::get_pickup_count()).
        $qty = max(1, (int)$drop->value);
        // Infinite drops give 0 XP to prevent farming. A negative limit is unlimited for drop_guard
        // too (it only counts a limit above 0), so it is infinite here as well.
        $isinfinitedrop = ((int)$drop->maxusage <= 0);

        try {
            drop_guard::check_pickup_allowed($drop->id, $userid, (int)$drop->maxusage, (int)$drop->respawntime);
            $count = drop_guard::get_pickup_count($drop->id, $userid);

            // 4. Grant. external_items::grant() owns its own transaction/lock around the
            // balance+ledger write and applies the XP change once it commits.
            $logid = \block_playerhud\local\external_items::grant(
                $instanceid,
                $item->id,
                $userid,
                $qty,
                'map',
                $isinfinitedrop,
                $drop->id
            );
            if ($logid <= 0) {
                // Item enabled/ownership were already validated above, so a no-op here can only
                // mean grant()'s own internal lock could not be acquired.
                throw new \moodle_exception('error_collect_lock', 'block_playerhud');
            }

            $earnedxp = ($item->xp > 0 && !$isinfinitedrop) ? (int)$item->xp * $qty : 0;

            event\item_collected::create([
                'context' => \context_block::instance($instanceid),
                'objectid' => $logid,
                'relateduserid' => (int)$userid,
                'other' => ['itemid' => (int)$item->id, 'dropid' => (int)$drop->id, 'xp' => $earnedxp],
            ])->trigger();
        } finally {
            $lock->release();
        }

        // 5. Prepare Response Data.
        $msgparams = new \stdClass();
        $msgparams->name = format_string($item->name);
        $msgparams->xp = ($earnedxp > 0) ? ' (+' . $earnedxp . ' ' . get_string('xp', 'block_playerhud') . ')' : '';
        $message = get_string('collected_msg', 'block_playerhud', $msgparams);

        // Grant() already applied any XP change internally; fetch the player fresh for its
        // current currentxp regardless of whether XP was awarded this collection.
        $player = self::get_player($instanceid, $userid);

        $bi = $DB->get_record('block_instances', ['id' => $instanceid], '*', MUST_EXIST);
        $rawconfig = base64_decode($bi->configdata ?? '', true);
        $config = ($rawconfig !== false && $rawconfig !== '') ? unserialize_object($rawconfig) : new \stdClass();
        if (!is_object($config)) {
            $config = new \stdClass();
        }
        $stats = self::get_game_stats($config, $instanceid, $player->currentxp);

        // Detect a level boundary crossed by this collection. Compare the level before the
        // award (XP minus what was just earned) against the post-award level.
        $oldlevel = self::xp_to_level(
            (int)$player->currentxp - $earnedxp,
            (int)$stats['xp_per_level'],
            (int)$stats['max_levels']
        );
        $leveledup = ($earnedxp > 0 && (int)$stats['level'] > $oldlevel);

        // Detect crossing 100% of the game's total XP ("beating the game") with this
        // collection. Compared as a transition so it fires once per crossing.
        $gametotal = (int)$stats['total_game_xp'];
        $won = ($gametotal > 0
            && (int)$player->currentxp >= $gametotal
            && ((int)$player->currentxp - $earnedxp) < $gametotal);

        // One-time milestone: the very first PlayerCoin this user collects in this
        // instance. Stored as a bit in the player's milestones bitmask so it shows once.
        $milestone = '';
        $iscoin = (isset($item->action_type) && $item->action_type === 'playercoin');
        if ($iscoin && !((int)$player->milestones & self::MILESTONE_COIN)) {
            self::mark_milestone($player, self::MILESTONE_COIN);
            $milestone = 'coin';
        }

        // With the first XP classmates see the student (in the ranking and the course profile), so the mascot tells
        // them, until they answer it. A coin grants no XP, so the two never meet. With the mascot off the block
        // itself tells them on the next page.
        $huddyon = !isset($config->enable_huddy) || !empty($config->enable_huddy);
        $isstaff = has_capability('block/playerhud:manage', \context_block::instance($instanceid), $userid);
        if ($milestone === '' && $huddyon && !$isstaff) {
            $milestone = self::ranking_notice_due($config, $player);
        }

        // Prepare Item Data for Stash update.
        $context = \context_block::instance($instanceid);
        $media = \block_playerhud\utils::get_item_display_data($item, $context);

        // The event count includes this collection.
        $newcount = $count + 1;

        $itemdata = [
            'itemid' => (int)$item->id,
            // Units the player can spend now, by the rule trade_manager::execute_trade() applies, so
            // the trade cards on the page can refresh their owned count without a reload.
            'balance' => \block_playerhud\local\external_items::get_available_quantity($instanceid, (int)$item->id, $userid),
            'name' => utils::plain_string($item->name),
            'xp' => $earnedxp,
            'qty' => $qty,
            'image' => $media['is_image'] ? $media['url'] : strip_tags($media['content']),
            'isimage' => $media['is_image'] ? 1 : 0,
            'description' => !empty($item->description)
                ? format_text($item->description, FORMAT_HTML, ['context' => $context])
                : '',
            'date' => userdate(time(), get_string('strftimedatefullshort', 'langconfig')),
            'timestamp' => time(),
            'progress_text' => \block_playerhud\utils::format_drop_progress_count($newcount, (int)$drop->maxusage),
            'progress_badge_text' => \block_playerhud\utils::format_drop_progress_badge($newcount, (int)$drop->maxusage),
            'qty_text' => \block_playerhud\utils::format_drop_qty_per_collection($qty),
        ];

        // Cooldown Calculation.
        $cooldowndeadline = 0;
        $limitreached = false;

        if ($drop->maxusage > 0 && $newcount >= $drop->maxusage) {
            $limitreached = true;
        }
        if (!$limitreached && $drop->respawntime > 0) {
            $cooldowndeadline = time() + $drop->respawntime;
        }

        return [
            'success' => true,
            'message' => $message,
            'game_data' => [
                'currentxp' => (int)$player->currentxp,
                'level' => (int)$stats['level'],
                'max_levels' => (int)$stats['max_levels'],
                'xp_target' => (int)$stats['total_game_xp'],
                'progress' => (int)$stats['progress'],
                'total_game_xp' => (int)$stats['total_game_xp'],
                'level_class' => $stats['level_class'],
                'is_win' => ($player->currentxp >= $stats['total_game_xp'] && $stats['total_game_xp'] > 0),
                'leveled_up' => $leveledup,
                'won' => $won,
            ],
            'item_data' => $itemdata,
            'cooldown_deadline' => (int)$cooldowndeadline,
            'limit_reached' => (bool)$limitreached,
            'milestone' => $milestone,
        ];
    }

    /**
     * Convert an XP amount into a level number using the configured progression.
     *
     * Mirrors the level formula used in get_game_stats so callers can compare a
     * pre-award level against a post-award level without rebuilding the full stats.
     *
     * @param int $xp The XP amount to convert.
     * @param int $xpperlevel XP required per level.
     * @param int $maxlevels The level cap.
     * @return int The resulting level (clamped between 1 and $maxlevels).
     */
    public static function xp_to_level(int $xp, int $xpperlevel, int $maxlevels): int {
        if ($xpperlevel <= 0) {
            return 1;
        }
        $rawlevel = 1 + (int) floor($xp / $xpperlevel);
        if ($rawlevel > $maxlevels) {
            return $maxlevels;
        }
        return max(1, $rawlevel);
    }

    /**
     * Calculate game statistics based on block settings.
     *
     * @param \stdClass $config The block instance configuration.
     * @param int $blockinstanceid The block instance ID.
     * @param int $currentxp Current user XP.
     * @return array Stats array.
     */
    public static function get_game_stats(\stdClass $config, int $blockinstanceid, int $currentxp): array {
        [$xpperlevel, $maxlevels] = self::level_settings($config);

        $totalgamexp = analytics::total_game_xp($blockinstanceid);

        $level = self::xp_to_level((int)$currentxp, $xpperlevel, $maxlevels);

        $xpfornextlevel = 0;
        $ismaxlevel = ($level >= $maxlevels);

        if (!$ismaxlevel) {
            $xpfornextlevel = ($level * $xpperlevel) - $currentxp;
        }

        if ($maxlevels > 0) {
            $tier = ceil(($level / $maxlevels) * 5);
        } else {
            $tier = 1;
        }

        $tier = max(1, min(5, (int)$tier));
        $levelclass = 'ph-lvl-tier-' . $tier;

        $percentage = ($totalgamexp > 0) ? ($currentxp / $totalgamexp) * 100 : 0;
        $visualprogress = min(100, $percentage);

        return [
            'level' => $level,
            'max_levels' => $maxlevels,
            'xp_per_level' => $xpperlevel,
            'xp_next' => $xpfornextlevel,
            'is_max' => $ismaxlevel,
            'level_class' => $levelclass,
            'total_game_xp' => $totalgamexp,
            'progress' => (int)round($visualprogress),
        ];
    }

    /**
     * Which notice, if any, must tell a student that classmates see them.
     *
     * Classmates see a student in the ranking, and the PlayerHUD section of their course profile, only once the
     * student was told (MILESTONE_RANKING). The notice is due when the student plays and has XP and was not told:
     * 'ranking' when the teacher has the ranking on and the student did not leave it (classmates see them in the
     * ranking and in the profile), 'profile' otherwise (only the profile). Nothing is recorded here: the notice can
     * be drawn where the student does not see it (a closed block drawer), so it stays due until the student
     * answers it (mark_ranking_notice_seen()). The caller leaves teachers out.
     *
     * @param \stdClass $config Block configuration.
     * @param \stdClass $player Player record.
     * @return string 'ranking', 'profile', or '' when no notice is due.
     */
    public static function ranking_notice_due(\stdClass $config, \stdClass $player): string {
        $due = (int) $player->enable_gamification === 1
            && (int) $player->currentxp > 0
            && !((int) $player->milestones & self::MILESTONE_RANKING);
        if (!$due) {
            return '';
        }
        $inranking = utils::config_feature_enabled($config, 'ranking') && (int) $player->ranking_visibility === 1;

        return $inranking ? 'ranking' : 'profile';
    }

    /**
     * Records that the student answered the notice that classmates see them.
     *
     * @param \stdClass $player Player record, whose milestones are updated in place.
     * @return void
     */
    public static function mark_ranking_notice_seen(\stdClass $player): void {
        self::mark_milestone($player, self::MILESTONE_RANKING);
    }

    /**
     * Toggle user visibility in ranking.
     *
     * @param int $blockinstanceid The block instance ID.
     * @param int $userid The user ID.
     * @param bool $visible True or false.
     */
    public static function toggle_ranking_visibility(int $blockinstanceid, int $userid, bool $visible): void {
        global $DB;
        $player = self::get_player($blockinstanceid, $userid);
        // Only the preference is written: the whole row would put back the XP it had when it was read.
        $DB->set_field('block_playerhud_user', 'ranking_visibility', $visible ? 1 : 0, ['id' => $player->id]);
    }

    /**
     * The groups a user's ranking is limited to, decided in one place so that the rank shown in the block
     * and the Ranking tab always agree.
     *
     * The limit applies under SEPARATEGROUPS only. moodle/site:accessallgroups is the core capability for
     * bypassing it, same as core itself uses elsewhere (e.g. groups_get_activity_group()).
     *
     * A group whose members may not know who else is in it does not count: limiting the ranking to it would
     * tell the user exactly that.
     *
     * @param int $courseid Course of the block instance.
     * @param int $userid User whose ranking is shown.
     * @return int[]|null Group ids, empty for a user in no group; null when there is no limit.
     */
    private static function ranking_group_ids(int $courseid, int $userid): ?array {
        global $DB;

        if (groups_get_course_groupmode(get_course($courseid)) != SEPARATEGROUPS) {
            return null;
        }
        $context = \context_course::instance($courseid);
        if (has_capability('moodle/site:accessallgroups', $context, $userid)) {
            return null;
        }
        $groupids = array_map('intval', array_values(groups_get_user_groups($courseid, $userid)[0] ?? []));
        if (empty($groupids) || has_capability('moodle/course:viewhiddengroups', $context, $userid)) {
            return $groupids;
        }
        [$insql, $params] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED);
        $params += ['all' => GROUPS_VISIBILITY_ALL, 'members' => GROUPS_VISIBILITY_MEMBERS];
        $select = "id $insql AND visibility IN (:all, :members)";
        return array_map('intval', $DB->get_fieldset_select('groups', 'id', $select, $params));
    }

    /**
     * Get the rank of a specific user considering tie-breakers.
     * EXCLUDES users with 'manage' capability (Teachers/Admins) from the count.
     * When SEPARATEGROUPS is active, only counts users in the same group (see ranking_group_ids()).
     *
     * @param int $blockinstanceid Instance ID.
     * @param int $userid User ID.
     * @param int $currentxp Current XP.
     * @return int The rank.
     */
    public static function get_user_rank(int $blockinstanceid, int $userid, int $currentxp): int {
        global $DB;

        // The course that decides SEPARATEGROUPS is always the block instance's own course —
        // derived here rather than trusted from a caller-supplied id, so a mismatched courseid
        // from another page request can never make this look up the wrong course's group mode.
        $coursectx = \context_block::instance($blockinstanceid)->get_course_context(false);
        $courseid = $coursectx ? (int) $coursectx->instanceid : 0;

        // Search for 'timemodified' of current user for tie-breaking.
        $usertime = $DB->get_field('block_playerhud_user', 'timemodified', [
            'blockinstanceid' => $blockinstanceid,
            'userid' => $userid,
        ]);

        if (!$usertime) {
            $usertime = time(); // Fallback.
        }

        // Filtering Teachers.
        // We must fetch the context to identify managers.
        $bi = $DB->get_record('block_instances', ['id' => $blockinstanceid], 'parentcontextid', MUST_EXIST);
        $context = \context::instance_by_id($bi->parentcontextid);

        // Get IDs of users with capability 'block/playerhud:manage' (Teachers).
        // $doanything = true ensures site admins are included, matching has_capability() behaviour.
        $managers = get_users_by_capability(
            $context,
            'block/playerhud:manage',
            'u.id',
            '',
            '',
            '',
            '',
            '',
            true,
            false,
            false
        );

        $managerids = array_keys($managers);
        // Get_users_by_capability does not enumerate site admins (they bypass the capability
        // system via $CFG->siteadmins). Merge them explicitly so they are excluded from the count.
        $managerids = array_unique(array_merge($managerids, array_keys(get_admins())));

        // Build exclusion clause.
        $excludeclause = "";
        $params = [
            'pid' => $blockinstanceid,
            'xp' => $currentxp,
            'xp_tie' => $currentxp,
            'tm' => $usertime,
        ];

        if (!empty($managerids)) {
            [$insql, $inparams] = $DB->get_in_or_equal($managerids, SQL_PARAMS_NAMED, 'ex', false);
            // False = NOT IN.
            $excludeclause = "AND userid $insql";
            $params = array_merge($params, $inparams);
        }

        // SEPARATEGROUPS: restrict count to same-group members only.
        $groupclause = '';
        $usergroupids = $courseid > 0 ? self::ranking_group_ids($courseid, $userid) : null;
        if ($usergroupids === []) {
            return 1;
        }
        if ($usergroupids !== null) {
            [$sgsql, $sgparams] = $DB->get_in_or_equal($usergroupids, SQL_PARAMS_NAMED, 'grp');
            $groupclause = "AND userid IN "
                . "(SELECT DISTINCT gm.userid FROM {groups_members} gm WHERE gm.groupid $sgsql)";
            $params = array_merge($params, $sgparams);
        }

        // RANKING LOGIC:
        // Count users who:
        // 1. Have MORE XP than me.
        // 2. OR have the SAME XP, but arrived earlier.
        // 3. AND are NOT managers/teachers.
        // 4. AND are still actively enrolled in the course.
        $enrolledclause = '';
        if ($courseid > 0) {
            // The core's own definition of "enrolled and active": status, enrolment method and
            // the start and end dates, the same rule is_enrolled(..., true) applies.
            [$esql, $eparams] = get_enrolled_sql(\context_course::instance($courseid), '', 0, true);
            $enrolledclause = "AND userid IN ($esql)";
            $params = array_merge($params, $eparams);
        }

        // Only the students the others see are counted: with XP, and told that they are in the ranking.
        $params['told'] = self::MILESTONE_RANKING;
        $toldclause = $DB->sql_bitand('milestones', ':told') . ' <> 0';
        $sql = "SELECT COUNT(id)
                  FROM {block_playerhud_user}
                 WHERE blockinstanceid = :pid
                   AND enable_gamification = 1
                   AND ranking_visibility = 1
                   AND currentxp > 0
                   AND $toldclause
                   $excludeclause
                   $groupclause
                   $enrolledclause
                   AND (
                       currentxp > :xp
                       OR (currentxp = :xp_tie AND timemodified < :tm)
                   )";

        $betterplayers = $DB->count_records_sql($sql, $params);

        return $betterplayers + 1;
    }

    /**
     * Adds the display name and the last-score date to leaderboard entries.
     *
     * @param array $entries Entries from get_leaderboard(), modified in place.
     * @return array The same entries.
     */
    public static function add_display_fields(array $entries): array {
        $dateformat = get_string('strftimedatetimeshort', 'langconfig');
        foreach ($entries as $entry) {
            $entry->last_score_date = ($entry->currentxp > 0) ? userdate($entry->timemodified, $dateformat) : '-';
            $entry->fullname = fullname($entry);
        }
        return $entries;
    }

    /**
     * Fetch complete Leaderboard for block instance.
     *
     * @param int $blockinstanceid The instance ID.
     * @param int $currentuserid Current user ID.
     * @param bool $isteacher Is user teacher?
     * @param int $filtergroup Group ID to filter individual ranking (teacher only, 0 = no filter).
     * @param bool $withdisplay Whether to add each entry's display name and last-score date. A caller
     *        showing one page passes false and runs add_display_fields() on that page only: on a large
     *        course those two fields cost more than building the whole ranking.
     * @return array
     */
    public static function get_leaderboard(
        int $blockinstanceid,
        int $currentuserid,
        bool $isteacher,
        int $filtergroup = 0,
        bool $withdisplay = true
    ): array {
        global $DB;

        // The course this ranking is scoped to is always the block instance's own course —
        // derived here rather than trusted from a caller-supplied id, so a mismatched courseid
        // from another page request can never pull enrolments/groups from the wrong course.
        $coursectx = \context_block::instance($blockinstanceid)->get_course_context(false);
        $courseid = $coursectx ? (int) $coursectx->instanceid : 0;

        $coursecontext = \context_course::instance($courseid);

        // 1. Groups Map, with only the memberships the viewer may know about. The capability is checked here
        // because \core_group\visibility::can_view_all_groups() answers yes while its cache is empty.
        $usergroupsmap = [];
        $allgroupids = [];
        $viewhiddengroups = has_capability('moodle/course:viewhiddengroups', $coursecontext);
        [$visiblesql, $visibleparams] = $viewhiddengroups
            ? ['1 = 1', []]
            : \core_group\visibility::sql_member_visibility_where('g', 'gm', 'u');
        $sqlgroups = "SELECT gm.userid, g.id AS groupid, g.name
                        FROM {groups} g
                        JOIN {groups_members} gm ON g.id = gm.groupid
                        JOIN {user} u ON u.id = gm.userid
                       WHERE g.courseid = :courseid AND $visiblesql";

        $memberships = $DB->get_recordset_sql($sqlgroups, ['courseid' => $courseid] + $visibleparams);
        foreach ($memberships as $rec) {
            $groupid = (int) $rec->groupid;
            $usergroupsmap[$rec->userid][] = ['id' => $groupid, 'name' => utils::plain_string($rec->name)];
            $allgroupids[$groupid] = true;
        }
        $memberships->close();

        // PlayerGroup badges (soft dependency), single bulk query reused by both rankings.
        $groupbadges = [];
        $hasbadgeapi = method_exists('\mod_playergroup\api\group_info', 'get_badges_for_groups');
        if ($hasbadgeapi && !empty($allgroupids)) {
            $groupbadges = \mod_playergroup\api\group_info::get_badges_for_groups(array_keys($allgroupids));
        }

        // SEPARATEGROUPS: build the set of allowed user IDs for individual ranking, and the
        // group filter for the group ranking below — both driven by the same groupmode check,
        // so a student never sees another group's members OR another group's aggregate XP.
        $alloweduserids = null; // Null = no restriction.
        $groupfilteruserid = 0; // 0 = no restriction (groups_get_all_groups()'s own "all" value).
        $usergroupids = $isteacher ? null : self::ranking_group_ids($courseid, $currentuserid);
        if ($usergroupids !== null) {
            if (!empty($usergroupids)) {
                [$sgsql, $sgparams] = $DB->get_in_or_equal($usergroupids, SQL_PARAMS_NAMED, 'sgm');
                $membersql = "SELECT DISTINCT gm.userid FROM {groups_members} gm WHERE gm.groupid $sgsql";
                $memberids = $DB->get_fieldset_sql($membersql, $sgparams);
                $alloweduserids = array_flip($memberids);
            } else {
                // No groups: show only the current user.
                $alloweduserids = [$currentuserid => true];
            }
            $groupfilteruserid = $currentuserid;
        }

        // 2. Search Users.
        $userfieldsapi = \core_user\fields::for_userpic();
        $userfields = $userfieldsapi->get_sql('u', false, '', '', false)->selects;

        // SQL Modification:
        // Sort by XP (Descending) and then by DATE (Ascending - first comes first wins).
        // Only include users actively enrolled in the course.
        [$esql, $eparams] = get_enrolled_sql($coursecontext, '', 0, true);
        $sql = "SELECT $userfields, u.id as userid,
                       pu.currentxp, pu.ranking_visibility, pu.enable_gamification, pu.milestones, pu.timemodified
                  FROM {block_playerhud_user} pu
                  JOIN {user} u ON pu.userid = u.id
                  JOIN ($esql) je ON je.id = u.id
                 WHERE pu.blockinstanceid = :pid
              ORDER BY pu.currentxp DESC, pu.timemodified ASC, u.lastname ASC";

        $rawusers = $DB->get_records_sql($sql, ['pid' => $blockinstanceid] + $eparams);

        // Membership set for the teacher's group filter, built once from the map already
        // loaded above instead of a groups_is_member() DB call per ranked user.
        $filtergroupmemberids = [];
        if ($isteacher && $filtergroup > 0) {
            foreach ($usergroupsmap as $mapuserid => $mapgroups) {
                if (in_array($filtergroup, array_column($mapgroups, 'id'))) {
                    $filtergroupmemberids[$mapuserid] = true;
                }
            }
        }

        $individualranking = [];

        $managers = get_users_by_capability($coursecontext, 'block/playerhud:manage', 'u.id');
        $managerids = array_fill_keys(array_keys($managers), true);
        foreach (array_keys(get_admins()) as $adminid) {
            $managerids[$adminid] = true;
        }

        // Control variables for tie (Shared Rank).
        $rankcounter = 1;
        $lastxp = -1;
        $lasttime = -1;
        $currentdisplayrank = 1;

        foreach ($rawusers as $usr) {
            $isme = ($usr->userid == $currentuserid);

            if (isset($managerids[$usr->userid])) {
                continue;
            }

            // Teacher group filter: skip users outside the selected group.
            if ($isteacher && $filtergroup > 0 && !isset($filtergroupmemberids[$usr->userid])) {
                continue;
            }

            // SEPARATEGROUPS: skip users outside the current user's groups.
            if ($alloweduserids !== null && !isset($alloweduserids[$usr->userid])) {
                continue;
            }

            // Status.
            $ispaused = ($usr->enable_gamification == 0);
            $ishidden = ($usr->ranking_visibility == 0);
            // Classmates see a student only once they have XP and were told that they are in the ranking.
            $isunranked = ((int) $usr->currentxp <= 0 || !((int) $usr->milestones & self::MILESTONE_RANKING));
            $iscompetitor = (!$ispaused && !$ishidden && !$isunranked);

            $shoulddisplay = ($iscompetitor || $isteacher || $isme);

            if (!$shoulddisplay) {
                continue;
            }

            // TIE LOGIC:
            // If competitor, calculate rank. If not, dash.
            $usr->rank = '-';
            $usr->medal_emoji = null;

            if ($iscompetitor) {
                // If XP and Time are DIFFERENT from previous, update display rank.
                // Otherwise (exact tie), keep the previous display rank.
                // Absolute counter always increments.
                if ($usr->currentxp != $lastxp || $usr->timemodified != $lasttime) {
                    $currentdisplayrank = $rankcounter;
                }

                $usr->rank = $currentdisplayrank;

                // Medals based on shared rank.
                if ($usr->rank == 1) {
                    $usr->medal_emoji = '🥇';
                } else if ($usr->rank == 2) {
                    $usr->medal_emoji = '🥈';
                } else if ($usr->rank == 3) {
                    $usr->medal_emoji = '🥉';
                }

                // Update references for next iteration.
                $lastxp = $usr->currentxp;
                $lasttime = $usr->timemodified;
                $rankcounter++;
            }

            // Data Formatting.
            $mygroups = $usergroupsmap[$usr->userid] ?? [];
            $usr->groups = [];
            foreach ($mygroups as $grp) {
                $badge = $groupbadges[$grp['id']] ?? '';
                $usr->groups[] = [
                    'name'      => $grp['name'],
                    'badge'     => $badge,
                    'has_badge' => ($badge !== ''),
                ];
            }
            $usr->has_groups = !empty($usr->groups);
            $usr->group_name = empty($mygroups) ? '-' : implode(', ', array_column($mygroups, 'name'));

            $usr->is_me = $isme;
            $usr->is_paused = $ispaused;
            $usr->is_hidden_marker = ($ishidden && !$ispaused);
            $usr->is_unranked_marker = ($isunranked && !$ishidden && !$ispaused);

            $individualranking[] = $usr;
        }

        if ($withdisplay) {
            self::add_display_fields($individualranking);
        }

        // Groups logic (Optimized Zero N+1 query).
        $groupranking = [];
        $groups = groups_get_all_groups($courseid, $groupfilteruserid);

        // The viewer's own group IDs, from the map already loaded above instead of a groups_is_member() DB call per
        // course group.
        $mygroupids = array_column($usergroupsmap[$currentuserid] ?? [], 'id');

        // Core also lists a group where each member sees only their own membership: the member count and the average
        // of that group would speak of the others, so it stays out, as the one nobody may see does.
        if (!$viewhiddengroups) {
            $groups = array_filter($groups, static function (\stdClass $group) use ($mygroupids): bool {
                return match ((int) $group->visibility) {
                    GROUPS_VISIBILITY_ALL => true,
                    GROUPS_VISIBILITY_MEMBERS => in_array((int) $group->id, $mygroupids, true),
                    default => false,
                };
            });
        }

        if ($groups) {
            $groupids = array_keys($groups);
            [$gsql, $gparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'grp');
            [$mgrsql, $mgrparams] = $DB->get_in_or_equal(array_keys($managerids), SQL_PARAMS_NAMED, 'mgr', false);

            // The same students the individual ranking shows to classmates, for everyone who looks: in a group of one
            // the average is that student's own XP.
            $toldclause = $DB->sql_bitand('pu.milestones', ':told') . ' <> 0';
            $sqlgrp = "SELECT gm.groupid, SUM(pu.currentxp) as total, COUNT(pu.id) as qtd,
                                MAX(pu.timemodified) as last_xp_change
                         FROM {groups_members} gm
                         JOIN {block_playerhud_user} pu ON pu.userid = gm.userid
                         JOIN ($esql) je ON je.id = pu.userid
                        WHERE pu.blockinstanceid = :pid
                          AND pu.enable_gamification = 1
                          AND pu.ranking_visibility = 1
                          AND pu.currentxp > 0
                          AND $toldclause
                          AND pu.userid $mgrsql
                          AND gm.groupid $gsql
                     GROUP BY gm.groupid";

            $params = ['pid' => $blockinstanceid, 'told' => self::MILESTONE_RANKING] + $eparams + $mgrparams + $gparams;
            $allgroupstats = $DB->get_records_sql($sqlgrp, $params);

            foreach ($groups as $grp) {
                if (isset($allgroupstats[$grp->id]) && $allgroupstats[$grp->id]->qtd > 0) {
                    $stat = $allgroupstats[$grp->id];
                    $avg = floor($stat->total / $stat->qtd);

                    $gobj = new \stdClass();
                    $gobj->id = $grp->id;
                    $gobj->name = utils::plain_string($grp->name);
                    $gobj->average_xp = $avg;
                    $gobj->last_xp_change = (int)$stat->last_xp_change;
                    $gobj->member_count = $stat->qtd;
                    $gobj->is_my_group = in_array((int) $grp->id, $mygroupids, true);

                    $badge = $groupbadges[(int) $grp->id] ?? '';
                    $gobj->badge = $badge;
                    $gobj->has_badge = ($badge !== '');

                    $groupranking[] = $gobj;
                }
            }

            usort($groupranking, function ($a, $b) {
                if ($a->average_xp !== $b->average_xp) {
                    return $b->average_xp <=> $a->average_xp;
                }
                // Tiebreaker: group whose last XP event was earliest ranks higher.
                return $a->last_xp_change <=> $b->last_xp_change;
            });

            $grank = 1;
            $lastgavg = -1;
            $lastgtime = -1;
            $currentgdisplayrank = 1;
            foreach ($groupranking as &$g) {
                if ($g->average_xp !== $lastgavg || $g->last_xp_change !== $lastgtime) {
                    $currentgdisplayrank = $grank;
                }
                $g->rank = $currentgdisplayrank;
                $g->medal_emoji = ($g->rank == 1) ? '🏆' : null;
                $lastgavg = $g->average_xp;
                $lastgtime = $g->last_xp_change;
                $grank++;
            }
            unset($g);
        }

        return ['individual' => $individualranking, 'groups' => $groupranking];
    }

    /**
     * Get the RPG progress record for a user (includes classid, karma, chapter history).
     *
     * @param int $blockinstanceid The block instance ID.
     * @param int $userid The user ID.
     * @return \stdClass|false The rpg_progress record or false if not found.
     */
    public static function get_player_class(int $blockinstanceid, int $userid): \stdClass|false {
        global $DB;
        return $DB->get_record('block_playerhud_rpg_progress', [
            'blockinstanceid' => $blockinstanceid,
            'userid' => $userid,
        ]);
    }

    /**
     * Get the current karma value for a player.
     *
     * Returns 0 when no RPG progress record exists yet.
     *
     * @param int $blockinstanceid The block instance ID.
     * @param int $userid The user ID.
     * @return int The current karma value.
     */
    public static function get_player_karma(int $blockinstanceid, int $userid): int {
        global $DB;
        $karma = $DB->get_field('block_playerhud_rpg_progress', 'karma', [
            'blockinstanceid' => $blockinstanceid,
            'userid' => $userid,
        ]);
        return ($karma !== false) ? (int) $karma : 0;
    }

    /**
     * Adjust a player's karma by delta, clamped to [KARMA_MIN, KARMA_MAX].
     *
     * @param int $blockinstanceid The block instance ID.
     * @param int $userid The user ID.
     * @param int $delta Positive or negative karma change.
     * @return int The new karma value after adjustment, or 0 if no record exists.
     */
    public static function adjust_karma(int $blockinstanceid, int $userid, int $delta): int {
        global $DB;
        $progress = $DB->get_record('block_playerhud_rpg_progress', [
            'blockinstanceid' => $blockinstanceid,
            'userid' => $userid,
        ]);
        if (!$progress) {
            return 0;
        }
        $newkarma = self::clamp_karma((int) $progress->karma + $delta);
        $DB->update_record('block_playerhud_rpg_progress', (object) [
            'id' => $progress->id,
            'karma' => $newkarma,
            'timemodified' => time(),
        ]);
        return $newkarma;
    }

    /**
     * Get all trades with their requirements and rewards for a specific block instance.
     * Optimized to avoid N+1 query problems using single batch queries.
     *
     * @param int $blockinstanceid The block instance ID.
     * @return array Array of trade objects populated with requirements and rewards.
     */
    public static function get_full_trades(int $blockinstanceid): array {
        global $DB;

        // 1. Fetch all base trades for this instance.
        $trades = $DB->get_records('block_playerhud_trades', ['blockinstanceid' => $blockinstanceid], 'name ASC');

        if (!$trades) {
            return [];
        }

        // Prepare the IN clause for bulk fetching dependencies.
        $tradeids = array_keys($trades);
        [$insql, $inparams] = $DB->get_in_or_equal($tradeids, SQL_PARAMS_NAMED, 'trd');

        // Initialize empty arrays to prevent undefined property warnings.
        foreach ($trades as $trade) {
            $trade->requirements = [];
            $trade->rewards = [];
        }

        // 2. Fetch all requirements in a single optimized query.
        $sqlreq = "SELECT req.id, req.tradeid, req.itemid, req.qty,
                          i.name, i.image, i.required_class_id, i.enabled
                     FROM {block_playerhud_trade_reqs} req
                     JOIN {block_playerhud_items} i ON req.itemid = i.id
                    WHERE req.tradeid $insql
                 ORDER BY req.id ASC";

        $requirements = $DB->get_records_sql($sqlreq, $inparams);

        if ($requirements) {
            foreach ($requirements as $req) {
                if (isset($trades[$req->tradeid])) {
                    $trades[$req->tradeid]->requirements[] = $req;
                }
            }
        }

        // 3. Fetch all rewards in a single optimized query.
        $sqlrew = "SELECT rew.id, rew.tradeid, rew.itemid, rew.qty,
                          i.name, i.image, i.required_class_id, i.enabled
                     FROM {block_playerhud_trade_rewards} rew
                     JOIN {block_playerhud_items} i ON rew.itemid = i.id
                    WHERE rew.tradeid $insql
                 ORDER BY rew.id ASC";

        $rewards = $DB->get_records_sql($sqlrew, $inparams);

        if ($rewards) {
            foreach ($rewards as $rew) {
                if (isset($trades[$rew->tradeid])) {
                    $trades[$rew->tradeid]->rewards[] = $rew;
                }
            }
        }

        // 4. A trade is unavailable (cannot be traded, though still shown to teachers for
        // management) when any requirement or reward item is disabled, or when the group it was
        // restricted to did not come in a restore.
        foreach ($trades as $trade) {
            $trade->groupmissing = (int) $trade->groupid === trade_manager::GROUP_MISSING;
            $trade->unavailable = $trade->groupmissing;
            foreach (array_merge($trade->requirements, $trade->rewards) as $tradeitem) {
                if (!$tradeitem->enabled) {
                    $trade->unavailable = true;
                    break;
                }
            }
        }

        return $trades;
    }

    /**
     * Fetch the item equipped as an avatar, while it still is one and the user still has it.
     *
     * The equipped item is only a user preference, which no path that takes an item away (a trade, a story
     * choice, a game, a revocation) clears. Checking here covers all of them, and an item earned again is
     * shown as equipped again.
     *
     * @param int $instanceid Block instance ID.
     * @param int $itemid Item ID.
     * @param int $userid Owner of the avatar, 0 for the current user.
     * @return \stdClass|null Item record, or null if it is gone, disabled, no longer an avatar or not owned.
     */
    public static function get_avatar_item(int $instanceid, int $itemid, int $userid = 0): ?\stdClass {
        global $DB, $USER;

        $record = $DB->get_record('block_playerhud_items', [
            'id'              => $itemid,
            'blockinstanceid' => $instanceid,
            'enabled'         => 1,
            'action_type'     => 'avatar_profile',
        ]);
        if (!$record) {
            return null;
        }

        $owned = local\external_items::get_available_quantity($instanceid, $itemid, $userid ?: (int) $USER->id);
        return $owned > 0 ? $record : null;
    }

    /**
     * Bulk variant of get_avatar_item(): the avatar each of the users has equipped and still owns.
     *
     * @param int $instanceid Block instance ID.
     * @param int[] $userids User IDs.
     * @return \stdClass[] Item records keyed by user ID, without the users who show no avatar.
     */
    public static function get_equipped_avatars(int $instanceid, array $userids): array {
        global $DB;

        if (empty($userids)) {
            return [];
        }

        [$usersql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'pu');
        $equipped = array_filter(array_map('intval', $DB->get_records_select_menu(
            'user_preferences',
            "name = :prefname AND userid $usersql",
            $params + ['prefname' => 'block_playerhud_avatar_' . $instanceid],
            '',
            'userid, value'
        )));
        if (empty($equipped)) {
            return [];
        }

        [$itemsql, $params] = $DB->get_in_or_equal(array_values(array_unique($equipped)), SQL_PARAMS_NAMED, 'it');
        $items = $DB->get_records_select(
            'block_playerhud_items',
            "id $itemsql AND blockinstanceid = :iid AND enabled = 1 AND action_type = :power",
            $params + ['iid' => $instanceid, 'power' => 'avatar_profile']
        );

        $equipped = array_filter($equipped, static fn(int $itemid): bool => isset($items[$itemid]));
        return array_map(
            static fn(int $itemid): \stdClass => $items[$itemid],
            local\external_items::filter_owned($equipped)
        );
    }

    /**
     * Determine the state of the Suggest Trades button for a block instance.
     *
     * The button is enabled only when a PlayerCoin item exists AND at least one
     * avatar item exists AND not all avatar items are already covered by trades.
     *
     * "Covered" means the avatar appears as the sole reward in a trade, AND a
     * trade that bundles every avatar as a reward already exists.
     *
     * Returns an array with:
     *   - 'enabled' (bool) — whether the button should be clickable.
     *   - 'reason'  (string) — 'prereq' | 'all_covered' | '' (when enabled).
     *
     * @param int $instanceid Block instance ID.
     * @return array
     */
    public static function suggest_trades_state(int $instanceid): array {
        global $DB;

        $hascoin = $DB->record_exists('block_playerhud_items', [
            'blockinstanceid' => $instanceid,
            'action_type'     => 'playercoin',
        ]);
        $hasavatars = $DB->record_exists_select(
            'block_playerhud_items',
            "blockinstanceid = :id AND action_type = 'avatar_profile'",
            ['id' => $instanceid]
        );

        if (!$hascoin || !$hasavatars) {
            return ['enabled' => false, 'reason' => 'prereq'];
        }

        $avatarids = array_keys($DB->get_records_select(
            'block_playerhud_items',
            "blockinstanceid = :id AND action_type = 'avatar_profile'",
            ['id' => $instanceid],
            'id ASC',
            'id'
        ));

        if (empty($avatarids)) {
            return ['enabled' => false, 'reason' => 'prereq'];
        }

        [$avsql, $avparams] = $DB->get_in_or_equal($avatarids, SQL_PARAMS_NAMED, 'av');
        $coveredcnt = (int) $DB->count_records_sql(
            "SELECT COUNT(DISTINCT tr.itemid)
               FROM {block_playerhud_trade_rewards} tr
               JOIN {block_playerhud_trades} t ON t.id = tr.tradeid
              WHERE t.blockinstanceid = :iid
                AND tr.itemid $avsql
                AND (SELECT COUNT(*) FROM {block_playerhud_trade_rewards} tr2
                      WHERE tr2.tradeid = tr.tradeid) = 1",
            array_merge(['iid' => $instanceid], $avparams)
        );

        if ($coveredcnt < count($avatarids)) {
            return ['enabled' => true, 'reason' => ''];
        }

        [$bsql, $bparams] = $DB->get_in_or_equal($avatarids, SQL_PARAMS_NAMED, 'bv');
        $hasbundle = !empty($DB->get_records_sql(
            "SELECT tr.tradeid
               FROM {block_playerhud_trade_rewards} tr
               JOIN {block_playerhud_trades} t ON t.id = tr.tradeid
              WHERE t.blockinstanceid = :iid
                AND tr.itemid $bsql
           GROUP BY tr.tradeid
             HAVING COUNT(tr.itemid) >= :total",
            array_merge(['iid' => $instanceid, 'total' => count($avatarids)], $bparams)
        ));

        if ($hasbundle) {
            return ['enabled' => false, 'reason' => 'all_covered'];
        }

        return ['enabled' => true, 'reason' => ''];
    }

    /**
     * Build the heuristic trade suggestions for a block instance.
     *
     * One suggestion per avatar item that is not already the sole reward of an
     * existing trade, plus a single bundle (all avatars) when no bundle trade
     * exists yet. Requires a PlayerCoin item to exist.
     *
     * @param int $instanceid Block instance ID.
     * @return array List of suggestion descriptors (uid, cost_qty, cost_itemid, rewards, name, ...).
     */
    public static function build_trade_suggestions(int $instanceid): array {
        global $DB;

        $playercoin = $DB->get_record('block_playerhud_items', [
            'blockinstanceid' => $instanceid,
            'action_type'     => 'playercoin',
        ]);
        if (!$playercoin) {
            return [];
        }

        $avatars = $DB->get_records_select(
            'block_playerhud_items',
            "blockinstanceid = :id AND action_type = 'avatar_profile'",
            ['id' => $instanceid],
            'id ASC'
        );
        if (empty($avatars)) {
            return [];
        }

        $individualcoveredids = [];
        $avatarids = array_keys($avatars);
        [$avsql, $avparams] = $DB->get_in_or_equal($avatarids, SQL_PARAMS_NAMED, 'av');
        $soletrades = $DB->get_records_sql(
            "SELECT DISTINCT tr.itemid
               FROM {block_playerhud_trade_rewards} tr
               JOIN {block_playerhud_trades} t ON t.id = tr.tradeid
              WHERE t.blockinstanceid = :iid
                AND tr.itemid $avsql
                AND (SELECT COUNT(*) FROM {block_playerhud_trade_rewards} tr2
                      WHERE tr2.tradeid = tr.tradeid) = 1",
            array_merge(['iid' => $instanceid], $avparams)
        );
        foreach ($soletrades as $r) {
            $individualcoveredids[$r->itemid] = true;
        }
        [$bsql, $bparams] = $DB->get_in_or_equal($avatarids, SQL_PARAMS_NAMED, 'bv');
        $bundleexists = !empty($DB->get_records_sql(
            "SELECT tr.tradeid
               FROM {block_playerhud_trade_rewards} tr
               JOIN {block_playerhud_trades} t ON t.id = tr.tradeid
              WHERE t.blockinstanceid = :iid
                AND tr.itemid $bsql
           GROUP BY tr.tradeid
             HAVING COUNT(tr.itemid) >= :total",
            array_merge(['iid' => $instanceid, 'total' => count($avatarids)], $bparams)
        ));

        $suggestions = [];
        foreach ($avatars as $avatar) {
            if (isset($individualcoveredids[$avatar->id])) {
                continue;
            }
            $costqty = in_array($avatar->image, ['🤖', '👾'], true) ? 1 : 5;
            $suggestions[] = [
                'uid'          => 'ind_' . $avatar->id,
                'cost_qty'     => $costqty,
                'cost_itemid'  => $playercoin->id,
                'cost_emoji'   => '🪙',
                // Image can hold a raw teacher-typed emoji/URL, and this array ends up
                // interpolated into unescaped HTML by suggest_trades_form's static element —
                // never let it through unsanitised (see get_items_display_data(), which
                // callers must strip_tags() themselves for the same reason).
                'reward_emoji' => strip_tags($avatar->image),
                'reward_label' => utils::plain_string($avatar->name),
                'rewards'      => [['id' => $avatar->id, 'qty' => 1]],
                'name'         => utils::plain_string($avatar->name),
            ];
        }

        if (!$bundleexists) {
            $bundlerewards = array_map(fn($av) => ['id' => $av->id, 'qty' => 1], array_values($avatars));
            $suggestions[] = [
                'uid'          => 'bundle_all',
                'cost_qty'     => 50,
                'cost_itemid'  => $playercoin->id,
                'cost_emoji'   => '🪙',
                'reward_emoji' => '🎭',
                'reward_label' => get_string('avatar_pack_create', 'block_playerhud') .
                                  ' (' . count($avatars) . ')',
                'rewards'      => $bundlerewards,
                'name'         => get_string('avatar_pack_create', 'block_playerhud'),
            ];
        }

        return $suggestions;
    }

    /**
     * Persist a single trade from a suggestion descriptor.
     *
     * Creates a centralized one-time trade with one cost requirement and the
     * listed reward items. The caller is responsible for any surrounding
     * transaction.
     *
     * @param int $instanceid Block instance ID.
     * @param array $sug Suggestion descriptor from build_trade_suggestions().
     * @return array{tradeid: int, reqid: int, rewardids: int[]} The new trade's own ID and
     *         the IDs of the requirement and reward rows it created.
     */
    public static function create_trade_from_suggestion(int $instanceid, array $sug): array {
        global $DB;

        $now = time();
        $tradeid = $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => $sug['name'],
            'groupid'         => 0,
            'centralized'     => 1,
            'onetime'         => 1,
            'timecreated'     => $now,
            'timemodified'    => $now,
        ]);
        utils::assign_trade_code((int) $tradeid);
        $reqid = $DB->insert_record('block_playerhud_trade_reqs', (object) [
            'tradeid'      => $tradeid,
            'itemid'       => $sug['cost_itemid'],
            'qty'          => $sug['cost_qty'],
            'timecreated'  => $now,
            'timemodified' => $now,
        ]);
        $rewardids = [];
        foreach ($sug['rewards'] as $reward) {
            $rewardids[] = $DB->insert_record('block_playerhud_trade_rewards', (object) [
                'tradeid'      => $tradeid,
                'itemid'       => $reward['id'],
                'qty'          => $reward['qty'],
                'timecreated'  => $now,
                'timemodified' => $now,
            ]);
        }

        return ['tradeid' => $tradeid, 'reqid' => $reqid, 'rewardids' => $rewardids];
    }
}
