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
 * Story manager - business logic for chapters, scenes and choices.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud;

/**
 * Manages story progression, scene loading and choice processing.
 *
 * @package    block_playerhud
 */
class story_manager {
    /**
     * Return true if there is at least one available chapter the student has not yet completed.
     *
     * A chapter is "available" when its unlock_date has passed (or is zero) and the player's
     * level meets the required_level. Only chapters with a start node are considered playable.
     *
     * @param int $instanceid Block instance ID.
     * @param int $userid User ID.
     * @param int $playerlevel Current player level (0 = skip level check).
     * @return bool True when an unread available chapter exists.
     */
    public static function has_unread_chapters(int $instanceid, int $userid, int $playerlevel = 0): bool {
        global $DB;

        $now    = time();
        $params = [$instanceid, $now];

        $levelsql = '';
        if ($playerlevel > 0) {
            $levelsql = 'AND (c.required_level = 0 OR c.required_level <= ?)';
            $params[] = $playerlevel;
        }

        $sql = "SELECT c.id
                  FROM {block_playerhud_chapters} c
            INNER JOIN {block_playerhud_story_nodes} n ON n.chapterid = c.id AND n.is_start = 1
                 WHERE c.blockinstanceid = ?
                   AND (c.unlock_date = 0 OR c.unlock_date <= ?)
                       $levelsql";
        $availableids = array_map('intval', $DB->get_fieldset_sql($sql, $params));

        if (empty($availableids)) {
            return false;
        }

        $progress = $DB->get_record(
            'block_playerhud_rpg_progress',
            ['blockinstanceid' => $instanceid, 'userid' => $userid]
        );

        $completedids = [];
        if ($progress && !empty($progress->completed_chapters)) {
            $completedids = array_map('intval', json_decode($progress->completed_chapters, true) ?: []);
        }

        foreach ($availableids as $chid) {
            if (!in_array($chid, $completedids)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Enforce that a chapter's unlock_date and required_level are satisfied, throwing a
     * moodle_exception otherwise.
     *
     * Mirrors the same availability rule has_unread_chapters() and the student-facing chapter
     * list already compute for display purposes — those only gate the UI (a locked card is
     * rendered non-clickable, but its ID is still present in the page/service response), so a
     * direct web service call could otherwise read and complete a chapter ahead of schedule.
     * This is the actual server-side enforcement. Preview mode (already restricted to
     * block/playerhud:manage) intentionally never calls this.
     *
     * @param int $instanceid Block instance ID.
     * @param int $userid User ID.
     * @param \stdClass $chapter Chapter record (needs unlock_date and required_level).
     * @return void
     */
    protected static function require_chapter_available(int $instanceid, int $userid, \stdClass $chapter): void {
        if (!self::is_chapter_available($instanceid, $userid, $chapter)) {
            throw new \moodle_exception('story_error_chapter_locked', 'block_playerhud');
        }
    }

    /**
     * Whether the unlock date and the required level of a chapter let the player in.
     *
     * @param int $instanceid Block instance ID.
     * @param int $userid User ID.
     * @param \stdClass $chapter Chapter record (needs unlock_date and required_level).
     * @return bool
     */
    private static function is_chapter_available(int $instanceid, int $userid, \stdClass $chapter): bool {
        global $DB;

        if ((int) $chapter->unlock_date > time()) {
            return false;
        }

        if ((int) $chapter->required_level > 0) {
            $player = game::get_player($instanceid, $userid);
            $config = utils::get_block_config($DB->get_record('block_instances', ['id' => $instanceid], '*', MUST_EXIST));
            $stats = game::get_game_stats($config, $instanceid, $player->currentxp);
            return (int) $stats['level'] >= (int) $chapter->required_level;
        }
        return true;
    }

    /**
     * Whether a player may read the chapter a scene belongs to, by the rules of load_scene() and load_recap().
     *
     * @param int $instanceid Block instance ID.
     * @param int $userid User ID.
     * @param int $nodeid Scene ID.
     * @return bool False also when the scene is not of this block or the story is turned off.
     */
    public static function is_scene_open(int $instanceid, int $userid, int $nodeid): bool {
        global $DB;

        if (!utils::is_feature_enabled($instanceid, 'rpg')) {
            return false;
        }
        $chapter = $DB->get_record_sql(
            "SELECT c.*
               FROM {block_playerhud_chapters} c
               JOIN {block_playerhud_story_nodes} n ON n.chapterid = c.id
              WHERE n.id = :nodeid AND c.blockinstanceid = :instanceid",
            ['nodeid' => $nodeid, 'instanceid' => $instanceid]
        );
        if (!$chapter) {
            return false;
        }

        // A finished chapter never locks again, see load_recap().
        $completed = $DB->get_field(
            'block_playerhud_rpg_progress',
            'completed_chapters',
            ['blockinstanceid' => $instanceid, 'userid' => $userid],
            IGNORE_MULTIPLE
        );
        $completedids = array_map('intval', json_decode((string) $completed, true) ?: []);
        return in_array((int) $chapter->id, $completedids, true) || self::is_chapter_available($instanceid, $userid, $chapter);
    }

    /**
     * Return the RPG progress record, creating one if it does not exist yet.
     *
     * @param int $instanceid Block instance ID.
     * @param int $userid User ID.
     * @return \stdClass Progress record.
     */
    public static function get_or_create_progress(int $instanceid, int $userid): \stdClass {
        global $DB;

        $progress = $DB->get_record(
            'block_playerhud_rpg_progress',
            ['blockinstanceid' => $instanceid, 'userid' => $userid]
        );

        if ($progress) {
            return $progress;
        }

        // Nothing in the table refuses a second row for the same user: two devices opening the story for the
        // first time together would each add one. The key differs from the one with_story_lock() already holds.
        $lockfactory = \core\lock\lock_config::get_lock_factory('block_playerhud');
        $lock = $lockfactory->get_lock('progress_usr_' . $userid . '_inst_' . $instanceid, 10);
        if (!$lock) {
            throw new \moodle_exception('error_story_lock', 'block_playerhud');
        }

        try {
            $progress = $DB->get_record(
                'block_playerhud_rpg_progress',
                ['blockinstanceid' => $instanceid, 'userid' => $userid]
            );
            if ($progress) {
                return $progress;
            }

            $now = time();
            $id = $DB->insert_record('block_playerhud_rpg_progress', (object) [
                'blockinstanceid'    => $instanceid,
                'userid'             => $userid,
                'classid'            => 0,
                'karma'              => 0,
                'current_nodes'      => json_encode([]),
                'completed_chapters' => json_encode([]),
                'timecreated'        => $now,
                'timemodified'       => $now,
            ]);
            return $DB->get_record('block_playerhud_rpg_progress', ['id' => $id], '*', MUST_EXIST);
        } finally {
            $lock->release();
        }
    }

    /**
     * Return the RPG progress record without creating one: an empty stand-in when the player has none.
     *
     * @param int $instanceid Block instance ID.
     * @param int $userid User ID.
     * @return \stdClass Progress record; its id is 0 when nothing is stored.
     */
    private static function read_progress(int $instanceid, int $userid): \stdClass {
        global $DB;

        return $DB->get_record(
            'block_playerhud_rpg_progress',
            ['blockinstanceid' => $instanceid, 'userid' => $userid]
        ) ?: (object) ['id' => 0, 'current_nodes' => '[]', 'completed_chapters' => '[]'];
    }

    /**
     * Load the current (or starting) scene for a chapter.
     *
     * Resumes from the last saved node, or begins at the start node. A scene without choices ends the
     * chapter, even when it is the first one: there is no choice left to finish it later.
     *
     * @param int $instanceid Block instance ID.
     * @param int $userid User ID.
     * @param int $chapterid Chapter ID.
     * @param bool $persist Whether opening the scene may be saved as the player's progress.
     *        False for a user who may view but not interact: the scene is shown, nothing is written.
     * @return array Response data for the web service.
     */
    public static function load_scene(int $instanceid, int $userid, int $chapterid, bool $persist = true): array {
        global $DB;

        utils::require_feature($instanceid, 'rpg');

        $chapter = $DB->get_record(
            'block_playerhud_chapters',
            ['id' => $chapterid, 'blockinstanceid' => $instanceid],
            '*',
            MUST_EXIST
        );
        self::require_chapter_available($instanceid, $userid, $chapter);

        if (!$persist) {
            return self::open_scene($instanceid, $userid, $chapterid, false);
        }

        // The whole path is rewritten when the start scene is saved: without the lock the choices take, a
        // choice made meanwhile in another chapter would be lost.
        return self::with_story_lock(
            $instanceid,
            $userid,
            fn(): array => self::open_scene($instanceid, $userid, $chapterid, true)
        );
    }

    /**
     * The actual scene loading, run while load_scene() holds the per-user lock when it may write.
     *
     * @param int $instanceid Block instance ID.
     * @param int $userid User ID.
     * @param int $chapterid Chapter ID, already checked against the instance.
     * @param bool $persist Whether opening the scene may be saved as the player's progress.
     * @return array Response data for the web service.
     */
    private static function open_scene(int $instanceid, int $userid, int $chapterid, bool $persist): array {
        global $DB;

        $progress = $persist
            ? self::get_or_create_progress($instanceid, $userid)
            : self::read_progress($instanceid, $userid);
        $savednodesmap = json_decode($progress->current_nodes, true) ?: [];

        $nodeidtoload = 0;
        if (isset($savednodesmap[$chapterid])) {
            $data = $savednodesmap[$chapterid];
            $nodeidtoload = is_array($data) ? (int) end($data) : (int) $data;
        }

        if ($nodeidtoload > 0) {
            $node = $DB->get_record('block_playerhud_story_nodes', ['id' => $nodeidtoload]);
        } else {
            $node = $DB->get_record(
                'block_playerhud_story_nodes',
                ['chapterid' => $chapterid, 'is_start' => 1]
            );

            if ($node && $persist) {
                $savednodesmap[$chapterid] = [(int) $node->id];
                $DB->update_record('block_playerhud_rpg_progress', (object) [
                    'id' => $progress->id,
                    'current_nodes' => json_encode($savednodesmap),
                    'timemodified' => time(),
                ]);
            }
        }

        if (!$node) {
            throw new \moodle_exception('story_error_node_not_found', 'block_playerhud');
        }

        $completedarr = array_map('intval', json_decode($progress->completed_chapters, true) ?: []);
        $result = [
            'node' => self::prepare_node_data($instanceid, $node, $userid, false),
        ];

        if (in_array($chapterid, $completedarr, true) || ($persist && empty($result['node']['choices']))) {
            $result = array_merge($result, self::finish_chapter($progress, $chapterid));
        }

        return $result;
    }

    /**
     * Process a player's choice and advance the story.
     *
     * Handles item costs, karma adjustments, class changes, and history recording.
     *
     * @param int $instanceid Block instance ID.
     * @param int $userid User ID.
     * @param int $choiceid Choice ID.
     * @return array Response data for the web service.
     */
    public static function make_choice(int $instanceid, int $userid, int $choiceid): array {
        utils::require_feature($instanceid, 'rpg');

        // Serialize concurrent choices for this user's story progress in this instance,
        // mirroring the lock trade_manager::execute_trade() uses to prevent two simultaneous
        // requests from both passing the item-cost/already-completed checks before either one
        // writes (a double-spend of the cost item, or the completion effects applied twice).
        return self::with_story_lock(
            $instanceid,
            $userid,
            fn(): array => self::make_choice_locked($instanceid, $userid, $choiceid)
        );
    }

    /**
     * The actual choice-processing logic, run while make_choice() holds the per-user lock.
     *
     * @param int $instanceid Block instance ID.
     * @param int $userid User ID.
     * @param int $choiceid Choice ID.
     * @return array Response data for the web service.
     */
    protected static function make_choice_locked(int $instanceid, int $userid, int $choiceid): array {
        global $DB;

        $choice = $DB->get_record_sql(
            "SELECT c.*
               FROM {block_playerhud_choices} c
               JOIN {block_playerhud_story_nodes} n ON n.id = c.nodeid
               JOIN {block_playerhud_chapters} ch ON ch.id = n.chapterid
              WHERE c.id = :choiceid AND ch.blockinstanceid = :instanceid",
            ['choiceid' => $choiceid, 'instanceid' => $instanceid],
            MUST_EXIST
        );
        $progress = self::get_or_create_progress($instanceid, $userid);
        $events = [];

        // Verify that the choice's parent node is the player's current position for its chapter.
        $choicenode = $DB->get_record(
            'block_playerhud_story_nodes',
            ['id' => $choice->nodeid],
            '*',
            MUST_EXIST
        );
        $chapterid = (int) $choicenode->chapterid;

        // The choice's own chapter must still be available — unlock_date/required_level are
        // otherwise only enforced client-side, letting a direct web service call advance a
        // chapter the player was never meant to reach yet.
        $chapter = $DB->get_record(
            'block_playerhud_chapters',
            ['id' => $chapterid, 'blockinstanceid' => $instanceid],
            '*',
            MUST_EXIST
        );
        self::require_chapter_available($instanceid, $userid, $chapter);

        // Reject choices from already-completed chapters to prevent reward re-farming.
        $completedarr = json_decode($progress->completed_chapters, true) ?: [];
        $completedarr = array_map('intval', $completedarr);
        if (in_array($chapterid, $completedarr)) {
            throw new \moodle_exception('story_error_invalid_choice', 'block_playerhud');
        }

        // Determine the node the player is currently at for this chapter.
        $savednodesmap = json_decode($progress->current_nodes, true) ?: [];
        $savedpath = isset($savednodesmap[$chapterid]) ? (array) $savednodesmap[$chapterid] : [];
        if ($savedpath) {
            $expectednodeid = (int) end($savedpath);
        } else {
            $startnode = $DB->get_record(
                'block_playerhud_story_nodes',
                ['chapterid' => $chapterid, 'is_start' => 1],
                'id',
                IGNORE_MISSING
            );
            $expectednodeid = $startnode ? (int) $startnode->id : 0;
        }

        if ((int) $choice->nodeid !== $expectednodeid) {
            throw new \moodle_exception('story_error_invalid_choice', 'block_playerhud');
        }

        // Server-side requirement validation (mirrors prepare_node_data).
        if ((int) $choice->req_class_id > 0 && (int) $choice->req_class_id !== (int) $progress->classid) {
            throw new \moodle_exception('story_error_class_required', 'block_playerhud');
        }
        if ((int) $choice->req_karma_min !== 0 && (int) $progress->karma < (int) $choice->req_karma_min) {
            throw new \moodle_exception('story_error_karma_required', 'block_playerhud');
        }

        // From here on everything is kept or undone together: paying the item, or changing the reputation, and then
        // failing to move the story would charge the player again on the next try.
        return utils::in_transaction(static function () use (
            $instanceid,
            $userid,
            $choice,
            $progress,
            $chapterid,
            $savednodesmap,
            $savedpath,
            $events
        ): array {
            global $DB;

            // Item cost: validate and consume through the shared engine — it spends from
            // block_playerhud_stack first, falling back to FIFO-marking legacy
            // block_playerhud_inventory rows as 'consumed' for any remainder, the same soft-consume
            // discipline this code always used (drop_guard::check_pickup_allowed() still counts a
            // consumed row against the origin drop, and its xpawarded survives for
            // items::delete_item()'s XP rollback), now also covering a balance held in the new
            // table — otherwise a copy already spent elsewhere or soft-revoked by a teacher could
            // be spent here a second time, or a balance granted through the new engine (quest/
            // trade/drop reward) would look unaffordable even when the player has enough.
            if ($choice->cost_itemid > 0) {
                $qtyneeded = max(1, (int) $choice->cost_item_qty);
                $available = \block_playerhud\local\external_items::get_available_quantity(
                    $instanceid,
                    $choice->cost_itemid,
                    $userid
                );

                if ($available < $qtyneeded) {
                    $itemname = $DB->get_field('block_playerhud_items', 'name', ['id' => $choice->cost_itemid]);
                    throw new \moodle_exception(
                        'story_error_need_item',
                        'block_playerhud',
                        '',
                        $qtyneeded . 'x ' . format_string((string) $itemname)
                    );
                }

                $consumed = \block_playerhud\local\external_items::consume(
                    $instanceid,
                    $choice->cost_itemid,
                    $userid,
                    $qtyneeded
                );
                if ($consumed !== true) {
                    // The pre-check above already verified the balance is enough; false/null here
                    // means it changed from under us between that check and this write (e.g. a
                    // concurrent trade consuming the same item) — mirrors the same guard already
                    // applied in trade_manager::execute_trade().
                    $itemname = $DB->get_field('block_playerhud_items', 'name', ['id' => $choice->cost_itemid]);
                    throw new \moodle_exception(
                        'story_error_need_item',
                        'block_playerhud',
                        '',
                        $qtyneeded . 'x ' . format_string((string) $itemname)
                    );
                }
                $itemname = $DB->get_field('block_playerhud_items', 'name', ['id' => $choice->cost_itemid]);
                $events[] = [
                    'type' => 'item_loss',
                    'msg'  => get_string('item_used', 'block_playerhud', format_string((string) $itemname)),
                ];
            }

            // Class assignment. This choice consequence is the only path a player is assigned an
            // RPG class — the character pick is driven entirely by the Story, never by a
            // standalone selection screen.
            if ($choice->set_class_id > 0) {
                $DB->update_record('block_playerhud_rpg_progress', (object) [
                    'id' => $progress->id,
                    'classid' => $choice->set_class_id,
                    'timemodified' => time(),
                ]);
                event\character_selected::create([
                    'context' => \context_block::instance($instanceid),
                    'objectid' => (int) $progress->id,
                    'relateduserid' => (int) $userid,
                    'other' => ['classid' => (int) $choice->set_class_id],
                ])->trigger();
                $classname = $DB->get_field('block_playerhud_classes', 'name', ['id' => $choice->set_class_id]);
                $events[] = [
                    'type' => 'class',
                    'msg'  => get_string('new_class', 'block_playerhud', format_string((string) $classname)),
                ];
            }

            // Karma adjustment.
            if ((int) $choice->karma_delta !== 0) {
                game::adjust_karma($instanceid, $userid, (int) $choice->karma_delta);
                $sign = ((int) $choice->karma_delta > 0) ? '+' : '';
                $events[] = [
                    'type' => 'karma',
                    'msg'  => get_string('karma_event', 'block_playerhud', $sign . (int) $choice->karma_delta),
                ];
            }

            $result = ['events' => $events];

            if ((int) $choice->next_nodeid > 0) {
                $path = $savedpath;
                $path[] = (int) $choice->next_nodeid;
                $savednodesmap[$chapterid] = $path;

                $DB->update_record('block_playerhud_rpg_progress', (object) [
                    'id' => $progress->id,
                    'current_nodes' => json_encode($savednodesmap),
                    'timemodified' => time(),
                ]);

                $nextnode = $DB->get_record(
                    'block_playerhud_story_nodes',
                    ['id' => $choice->next_nodeid],
                    '*',
                    MUST_EXIST
                );
                $result['node'] = self::prepare_node_data($instanceid, $nextnode, $userid, false);

                // Terminal node: no choices means this path has ended - mark chapter as finished.
                if (empty($result['node']['choices'])) {
                    $result = array_merge($result, self::finish_chapter($progress, $chapterid));
                }
            } else {
                // Next_nodeid = 0 is an explicit terminal choice - mark chapter complete.
                $result = array_merge($result, self::finish_chapter($progress, $chapterid));
            }

            return $result;
        });
    }

    /**
     * Record that the player reached the end of a chapter and build the closing part of the response.
     *
     * Must run while the player's story lock is held: the list of completed chapters is rewritten whole.
     *
     * @param \stdClass $progress The player's progress record, as read under the lock.
     * @param int $chapterid Chapter ID.
     * @return array The finished, chapterid and message keys of the web service response.
     */
    private static function finish_chapter(\stdClass $progress, int $chapterid): array {
        global $DB;

        $completed = array_map('intval', json_decode((string) $progress->completed_chapters, true) ?: []);
        if (!in_array($chapterid, $completed, true)) {
            $completed[] = $chapterid;
            $DB->update_record('block_playerhud_rpg_progress', (object) [
                'id' => $progress->id,
                'completed_chapters' => json_encode($completed),
                'timemodified' => time(),
            ]);
        }

        return [
            'finished'  => true,
            'chapterid' => $chapterid,
            'message'   => get_string('story_chapter_completed', 'block_playerhud'),
        ];
    }

    /**
     * Run a change to the player's story progress while holding the lock of that player.
     *
     * @param int $instanceid Block instance ID.
     * @param int $userid User ID.
     * @param callable $work The work to run; its result is returned.
     * @return array Response data for the web service.
     */
    private static function with_story_lock(int $instanceid, int $userid, callable $work): array {
        $lockfactory = \core\lock\lock_config::get_lock_factory('block_playerhud');
        $lock = $lockfactory->get_lock('story_usr_' . $userid . '_inst_' . $instanceid, 10);

        if (!$lock) {
            throw new \moodle_exception('error_story_lock', 'block_playerhud');
        }

        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    /**
     * Load the full story recap HTML for a completed chapter.
     *
     * @param int $instanceid Block instance ID.
     * @param int $userid User ID.
     * @param int $chapterid Chapter ID.
     * @return string Rendered HTML recap.
     */
    public static function load_recap(int $instanceid, int $userid, int $chapterid): string {
        global $DB;

        utils::require_feature($instanceid, 'rpg');

        // Only a reading: a user who may view but not interact must not get a progress row out of it.
        $progress = self::read_progress($instanceid, $userid);

        // Verify the chapter belongs to this block instance to prevent cross-instance data leakage.
        $chapter = $DB->get_record(
            'block_playerhud_chapters',
            ['id' => $chapterid, 'blockinstanceid' => $instanceid],
            '*',
            MUST_EXIST
        );

        // Only enforce unlock_date/required_level for a chapter the player has not finished
        // yet — re-reading the recap of an already-completed chapter must never re-lock, even
        // if a teacher later moves the unlock date forward or raises the required level.
        $completedarr = array_map('intval', json_decode($progress->completed_chapters, true) ?: []);
        if (!in_array($chapterid, $completedarr, true)) {
            self::require_chapter_available($instanceid, $userid, $chapter);
        }

        $savednodesmap = json_decode($progress->current_nodes, true) ?: [];

        if (!isset($savednodesmap[$chapterid]) || empty($savednodesmap[$chapterid])) {
            throw new \moodle_exception('story_error_no_history', 'block_playerhud');
        }

        $pathdata = (array) $savednodesmap[$chapterid];

        [$insql, $inparams] = $DB->get_in_or_equal($pathdata);
        $inparams[] = $chapterid;
        $sql = "SELECT * FROM {block_playerhud_story_nodes} WHERE id $insql AND chapterid = ?";
        $nodes = $DB->get_records_sql($sql, $inparams);

        global $OUTPUT;

        $context = \context_block::instance($instanceid);
        $scenesdata = [];
        foreach ($pathdata as $nid) {
            if (isset($nodes[$nid])) {
                $scenesdata[] = [
                    'content' => self::format_scene_content($nodes[$nid], $context),
                ];
            }
        }

        return $OUTPUT->render_from_template('block_playerhud/story_recap', [
            'scenes'  => $scenesdata,
            'str_end' => get_string('story_end', 'block_playerhud'),
        ]);
    }

    /**
     * Load the starting node of a chapter for preview (no progress saved).
     *
     * @param int $instanceid Block instance ID.
     * @param int $userid User ID for permission context.
     * @param int $chapterid Chapter ID.
     * @return array Response data for the web service.
     */
    public static function load_preview_start(int $instanceid, int $userid, int $chapterid): array {
        global $DB;

        $DB->get_record(
            'block_playerhud_chapters',
            ['id' => $chapterid, 'blockinstanceid' => $instanceid],
            '*',
            MUST_EXIST
        );

        $node = $DB->get_record('block_playerhud_story_nodes', ['chapterid' => $chapterid, 'is_start' => 1]);

        if (!$node) {
            $node = $DB->get_record_sql(
                'SELECT * FROM {block_playerhud_story_nodes} WHERE chapterid = ? ORDER BY id ASC',
                [$chapterid],
                IGNORE_MULTIPLE
            );
        }

        if (!$node) {
            throw new \moodle_exception('story_error_chapter_empty', 'block_playerhud');
        }

        $nodedata = self::prepare_node_data($instanceid, $node, $userid, true);
        if (empty($nodedata['choices'])) {
            return self::preview_end($nodedata);
        }

        return ['node' => $nodedata];
    }

    /**
     * Navigate to the next scene during a preview (no progress saved).
     *
     * @param int $instanceid Block instance ID.
     * @param int $userid User ID for permission context.
     * @param int $choiceid Choice ID.
     * @return array Response data for the web service.
     */
    public static function preview_nav(int $instanceid, int $userid, int $choiceid): array {
        global $DB;

        $choice = $DB->get_record_sql(
            "SELECT c.*
               FROM {block_playerhud_choices} c
               JOIN {block_playerhud_story_nodes} n ON n.id = c.nodeid
               JOIN {block_playerhud_chapters} ch ON ch.id = n.chapterid
              WHERE c.id = :choiceid AND ch.blockinstanceid = :instanceid",
            ['choiceid' => $choiceid, 'instanceid' => $instanceid],
            MUST_EXIST
        );

        if ((int) $choice->next_nodeid > 0) {
            $nextnode = $DB->get_record(
                'block_playerhud_story_nodes',
                ['id' => $choice->next_nodeid],
                '*',
                MUST_EXIST
            );
            $nodedata = self::prepare_node_data($instanceid, $nextnode, $userid, true);

            if (empty($nodedata['choices'])) {
                return self::preview_end($nodedata);
            }

            return ['node' => $nodedata];
        }

        // Next_nodeid = 0 is the editor's "End of chapter" choice: the student's reading
        // (make_choice()) finishes the chapter there, so the preview must too.
        return self::preview_end();
    }

    /**
     * Build the response of a preview that reached the end of the chapter.
     *
     * @param array|null $nodedata The last scene, or null when a choice ended the chapter without one.
     * @return array Response data for the web service.
     */
    private static function preview_end(?array $nodedata = null): array {
        return ($nodedata === null ? [] : ['node' => $nodedata]) + [
            'finished' => true,
            'message'  => get_string('story_test_finished', 'block_playerhud'),
        ];
    }

    /**
     * Renders a scene's stored content as HTML, with its images pointing at the scene's file area.
     *
     * @param \stdClass $node The scene record (id and content).
     * @param \context_block $context The block context.
     * @return string HTML ready to show to the player.
     */
    protected static function format_scene_content(\stdClass $node, \context_block $context): string {
        $content = file_rewrite_pluginfile_urls(
            $node->content,
            'pluginfile.php',
            $context->id,
            'block_playerhud',
            controller\scenes::FILEAREA,
            (int) $node->id
        );
        return format_text($content, FORMAT_HTML, ['context' => $context]);
    }

    /**
     * Prepare node data for a JSON web service response.
     *
     * Bulk-fetches all referenced classes and items to avoid N+1 queries.
     *
     * @param int $instanceid Block instance ID.
     * @param \stdClass $node The story node record.
     * @param int $userid User ID.
     * @param bool $ispreview True to show requirement labels without enforcing them.
     * @return array Node data with content HTML and choices array.
     */
    public static function prepare_node_data(
        int $instanceid,
        \stdClass $node,
        int $userid,
        bool $ispreview
    ): array {
        global $DB;

        $content = self::format_scene_content($node, \context_block::instance($instanceid));

        $choicesraw = $DB->get_records('block_playerhud_choices', ['nodeid' => $node->id], 'id ASC');

        if (empty($choicesraw)) {
            return ['content' => $content, 'choices' => []];
        }

        // Collect all referenced class and item IDs for bulk fetching.
        $classids = [];
        $itemids  = [];
        foreach ($choicesraw as $ch) {
            if ((int) $ch->req_class_id > 0) {
                $classids[(int) $ch->req_class_id] = (int) $ch->req_class_id;
            }
            if ((int) $ch->cost_itemid > 0) {
                $itemids[(int) $ch->cost_itemid] = (int) $ch->cost_itemid;
            }
        }

        $classes = !empty($classids)
            ? $DB->get_records_list('block_playerhud_classes', 'id', $classids)
            : [];

        // Scoped by blockinstanceid, not just the primary key: a cost_itemid stored before the
        // generate_story web service validated it (or any other stray foreign id) must render
        // as unknown ('?' below) rather than leak another instance's item name.
        $items = [];
        if (!empty($itemids)) {
            [$iteminsql, $itemparams] = $DB->get_in_or_equal(array_values($itemids), SQL_PARAMS_NAMED, 'itm');
            $itemparams['instanceid'] = $instanceid;
            $items = $DB->get_records_select(
                'block_playerhud_items',
                "id $iteminsql AND blockinstanceid = :instanceid",
                $itemparams
            );
        }

        // Bulk-fetch available quantities for cost items (two queries total, not N+1 — see
        // external_items::get_available_quantities_bulk()), summing both storage generations
        // so the affordability shown here agrees with what make_choice() actually accepts.
        $invcounts = [];
        if (!$ispreview && !empty($itemids)) {
            $invcounts = \block_playerhud\local\external_items::get_available_quantities_bulk(
                $instanceid,
                array_values($itemids),
                $userid
            );
        }

        // Player class and karma (one query, not per-choice).
        $myclass = 0;
        $mykarma = 0;
        if (!$ispreview) {
            $prog = $DB->get_record(
                'block_playerhud_rpg_progress',
                ['blockinstanceid' => $instanceid, 'userid' => $userid]
            );
            if ($prog) {
                $myclass = (int) $prog->classid;
                $mykarma = (int) $prog->karma;
            }
        }

        $choices = [];
        foreach ($choicesraw as $ch) {
            $btnclass    = 'btn-outline-primary';
            $disabled    = false;
            $reqclassname = '';
            $reqclassmet  = true;
            $reqkarmamin  = 0;
            $reqkarmamet  = true;
            $costitemname = '';
            $costitemqty  = 0;
            $costitemmet  = true;

            // Requirement: class.
            if ((int) $ch->req_class_id > 0) {
                $reqclassname = isset($classes[$ch->req_class_id])
                    ? utils::plain_string($classes[$ch->req_class_id]->name)
                    : '?';

                if (!$ispreview && (int) $ch->req_class_id !== $myclass) {
                    $reqclassmet = false;
                    $disabled    = true;
                    $btnclass    = 'btn-outline-secondary';
                }
            }

            // Requirement: karma minimum.
            if ((int) $ch->req_karma_min !== 0) {
                $reqkarmamin = (int) $ch->req_karma_min;
                if (!$ispreview && $mykarma < $reqkarmamin) {
                    $reqkarmamet = false;
                    $disabled    = true;
                    $btnclass    = 'btn-outline-secondary';
                }
            }

            // Cost: item.
            if ((int) $ch->cost_itemid > 0) {
                $costitemqty  = max(1, (int) $ch->cost_item_qty);
                $costitemname = isset($items[$ch->cost_itemid])
                    ? utils::plain_string($items[$ch->cost_itemid]->name)
                    : '?';

                if (!$ispreview) {
                    $invcount = $invcounts[(int) $ch->cost_itemid] ?? 0;
                    if ($invcount < $costitemqty) {
                        $costitemmet = false;
                        $disabled    = true;
                        $btnclass    = 'btn-outline-secondary';
                    }
                }
            }

            $choices[] = [
                'id'              => (int) $ch->id,
                'text'            => utils::plain_string($ch->text),
                'btnclass'        => $btnclass,
                'disabled'        => $disabled,
                'req_class_name'  => $reqclassname,
                'req_class_met'   => $reqclassmet,
                'req_karma_min'   => $reqkarmamin,
                'req_karma_met'   => $reqkarmamet,
                'cost_item_name'  => $costitemname,
                'cost_item_qty'   => $costitemqty,
                'cost_item_met'   => $costitemmet,
                'str_req_class'   => $reqclassname !== ''
                    ? get_string('req_class_label', 'block_playerhud', $reqclassname)
                    : '',
                'str_req_karma'   => $reqkarmamin !== 0
                    ? get_string('req_karma_label', 'block_playerhud', $reqkarmamin)
                    : '',
                'str_low_karma'   => get_string('low_karma', 'block_playerhud'),
                'str_cost_item'   => $costitemname !== ''
                    ? get_string('cost_item_label', 'block_playerhud', $costitemqty . 'x ' . $costitemname)
                    : '',
                'str_missing_item' => ($costitemname !== '' && !$costitemmet)
                    ? get_string('missing_item', 'block_playerhud', (object) [
                        'qty'  => $costitemqty,
                        'name' => $costitemname,
                    ])
                    : '',
                'is_preview'      => $ispreview,
            ];
        }

        return ['content' => $content, 'choices' => $choices];
    }
}
