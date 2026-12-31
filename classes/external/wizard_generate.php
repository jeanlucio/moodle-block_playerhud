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
 * Static library backing the gamification wizard's generation logic.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\external;

/**
 * Static library of the gamification wizard's generation logic.
 *
 * Covers the Items & Trade module (AI generation), the Missions module (heuristic
 * suggestions derived from existing items/levels), the mechanical PlayerCoin/Avatars
 * modules, RPG Classes (3 pre-defined archetypes + a fixed Chapter 1 that assigns one to
 * the student — a class can never exist without the story that grants it, see
 * `local\rpg_archetypes`), and every other mechanic the wizard can generate. Each
 * `generate_*` method records its own objects into the run passed to it, for a single
 * combined rollback.
 *
 * This class has no web service entry point of its own — {@see \block_playerhud\external\wizard_start}
 * defines the canonical parameter shape and creates the run; {@see \block_playerhud\external\wizard_run_step}
 * drives these `generate_*` methods one at a time, live, from the browser.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class wizard_generate {
    /** @var int How many progress items a chapter's costed choices ask for, in total. */
    public const CHAPTER_ITEM_COST = 2;

    /** @var int Total positive karma_delta a chapter's virtuous choices add up to. */
    public const CHAPTER_KARMA_GAIN = 15;

    /** @var int Total negative karma_delta a chapter's questionable choices add up to. */
    public const CHAPTER_KARMA_LOSS = 10;

    /**
     * Builds the ordered list of step types selected by the `include_*` flags.
     *
     * Shared by {@see \block_playerhud\external\wizard_start} (which returns this same list as
     * the live-progress plan the browser drives one step at a time) and
     * {@see compute_shared_xp_shares()}.
     *
     * Invariant relied on by {@see already_recorded()}: "items" must always come before any other
     * step that writes to `block_playerhud_items` (playercoin, avatars, rpg, progress_item, pill,
     * latepenalty, secret_drops), and "missions" before any other step that writes to
     * `block_playerhud_quests` (pill, latepenalty). Reordering this method would let a legitimate
     * earlier step's manifest rows be mistaken for a retried "items"/"missions" step's own output.
     *
     * @param array $params Validated parameters (same shape as
     *     {@see \block_playerhud\external\wizard_start::execute_parameters()}).
     * @return string[] Ordered step type identifiers, e.g. ['items', 'missions', 'ranking'].
     */
    public static function build_step_types(array $params): array {
        $steptypes = [];
        if ($params['include_items']) {
            $steptypes[] = 'items';
        }
        if ($params['include_missions']) {
            $steptypes[] = 'missions';
        }
        if ($params['include_playercoin']) {
            $steptypes[] = 'playercoin';
        }
        if ($params['include_avatars']) {
            $steptypes[] = 'avatars';
        }
        if ($params['include_rpg']) {
            $steptypes[] = 'rpg';
        }
        if ($params['include_progress_item']) {
            $steptypes[] = 'progress_item';
        }
        if ($params['include_next_chapter']) {
            $steptypes[] = 'next_chapter';
        }
        if ($params['include_pill']) {
            $steptypes[] = 'pill';
        }
        if ($params['include_latepenalty']) {
            $steptypes[] = 'latepenalty';
        }
        if ($params['include_comercio']) {
            $steptypes[] = 'comercio';
        }
        if ($params['include_secret_drops']) {
            $steptypes[] = 'secret_drops';
        }
        if ($params['include_ranking']) {
            $steptypes[] = 'ranking';
        }
        // Only worth its own step when at least one earlier step will actually feed it a drop
        // to place — Items and the RPG item are the only two mechanics without their own
        // built-in distribution (PlayerCoin/Pill/Secret Drops each place their own drops
        // directly, gated by their own distribute_* flag instead).
        $hasdistributefeeder = ($params['include_items'] && $params['distribute_items'])
            || ($params['include_progress_item'] && $params['distribute_progress_item']);
        if ($hasdistributefeeder) {
            $steptypes[] = 'auto_distribute';
        }

        return $steptypes;
    }

    /**
     * Object IDs a run has already recorded in its manifest for the given table — used by
     * generate_items()/generate_missions() to detect a client retry of a step that already
     * succeeded server-side (e.g. its response was lost in transit after the server had already
     * written everything), so a second AI/DB batch is never created for the same run.
     *
     * Safe without tracking "which steps ran" anywhere: {@see build_step_types()} always orders
     * "items" before any other step writing to `block_playerhud_items`, and "missions" before any
     * other step writing to `block_playerhud_quests` — so any manifest rows found here for those
     * tables, at the point either step itself runs, can only be that step's own earlier attempt.
     *
     * @param int $runid Wizard run ID.
     * @param string $objecttable The table to check, e.g. 'block_playerhud_items'.
     * @return int[] Object IDs already recorded, empty when the step has not run yet for this run.
     */
    protected static function already_recorded(int $runid, string $objecttable): array {
        global $DB;

        return array_values($DB->get_fieldset_select(
            'block_playerhud_wizard_objects',
            'objectid',
            'runid = :runid AND objecttable = :objecttable',
            ['runid' => $runid, 'objecttable' => $objecttable]
        ));
    }

    /**
     * Computes the single shared XP distribution for Items, Missions, and the Pill-trade and
     * Latepenalty bonus quests — every mechanism that grants a fixed chunk of XP against the
     * same level ceiling.
     *
     * A single shared XP distribution, snapshotted once from the economy as it stands before any
     * of them runs, and split across every element this call will generate — so the batch's total
     * always lands on exactly the remaining gap (e.g. an "Epic Item"/"Final Mission" absorbing
     * the leftover), instead of each element getting a flat floor share that quietly leaves a
     * remainder unused. Computing this separately inside each module
     * (each calling economy_health() only when it runs) would also let whichever module runs
     * first silently consume the entire remaining gap for itself, leaving the others with a
     * shrunken or zeroed-out gap despite xp_budget's per-module math looking correct in
     * isolation. Items are sliced off the front of the distribution, then Missions, then the
     * Pill-trade bonus, then the Latepenalty bonus (the remainder bonus, if any, lands on the
     * first items) since students encounter items earlier and more continuously than
     * milestone-style missions or one-off bonus quests.
     *
     * Pill's trade-completion quest and Latepenalty's early-win quest only compete for a slice of
     * this shared room when Items and/or Missions are also part of the same run — with neither of
     * those selected there is no active budget context to reconcile against (e.g. running Pill
     * alone would otherwise hand its one quest the *entire* remaining ceiling), so each keeps its
     * own sane fixed default reward instead.
     *
     * @param int $instanceid Block instance ID.
     * @param \stdClass $config Block configuration.
     * @param array $params Validated parameters (same shape as execute_parameters()).
     * @return array{0: int[], 1: int[], 2: int, 3: int} [itemxpshares, missionxpshares,
     *     pillbonusxp, latepenaltybonusxp].
     */
    public static function compute_shared_xp_shares(int $instanceid, \stdClass $config, array $params): array {
        $hasbudgetcontext = $params['include_items'] || $params['include_missions'];
        $pilldefault = self::PILL_TRADE_DEFAULT_XP;
        $latepenaltydefault = self::LATEPENALTY_QUEST_LEVEL * 20;

        if (!$hasbudgetcontext) {
            return [
                [],
                [],
                $params['include_pill'] ? $pilldefault : 0,
                $params['include_latepenalty'] ? $latepenaltydefault : 0,
            ];
        }

        $itemcount = $params['include_items']
            ? \block_playerhud\local\xp_budget::compute_item_count($params['size'])
            : 0;
        $missioncount = $params['include_missions']
            ? \block_playerhud\local\xp_budget::compute_mission_count($params['size'])
            : 0;
        $pillcount = $params['include_pill'] ? 1 : 0;
        $latepenaltycount = $params['include_latepenalty'] ? 1 : 0;
        $elementcount = $itemcount + $missioncount + $pillcount + $latepenaltycount;

        [$xpperlevel, $maxlevels] = self::resolve_xp_settings($config);
        $health = \block_playerhud\local\analytics::economy_health($instanceid, $xpperlevel, $maxlevels);
        $gap = max(0, $health->xp_ceiling - $health->total_items_xp);

        $shares = \block_playerhud\local\xp_budget::distribute_share($gap, $elementcount);

        $itemshares = array_slice($shares, 0, $itemcount);
        $missionshares = array_slice($shares, $itemcount, $missioncount);
        $pillbonus = $pillcount ? $shares[$itemcount + $missioncount] : 0;
        $latepenaltybonus = $latepenaltycount ? $shares[$itemcount + $missioncount + $pillcount] : 0;

        return [$itemshares, $missionshares, $pillbonus, $latepenaltybonus];
    }

    /**
     * Generates the Items & Trade module (AI items with drops) and records them in the run.
     *
     * Also ensures the block's own `enable_items` setting is on (see
     * `wizard::ensure_config_flag()`), so a teacher who had the Collection/Shop tabs turned off
     * still sees what gets generated here instead of it landing in a hidden tab.
     *
     * @param int $instanceid Block instance ID.
     * @param \stdClass $config Block configuration.
     * @param string $theme Subject theme.
     * @param string $tone Narrative tone.
     * @param string $size Journey size: short, medium or long.
     * @param int[] $itemxpshares XP to assign to each item, one value per item in creation order
     *     — a shared, deterministic split of the XP room computed once by the caller across every
     *     module running this call (see execute()'s distribute_share() call), not recomputed here
     *     against a gap items would otherwise see entirely to themselves.
     * @param int $runid Wizard run ID.
     * @return array{names: string[], drop_ids: int[]} Created item names and drop IDs.
     */
    public static function generate_items(
        int $instanceid,
        \stdClass $config,
        string $theme,
        string $tone,
        string $size,
        array $itemxpshares,
        int $runid
    ): array {
        global $DB, $USER;

        \block_playerhud\local\wizard::ensure_config_flag($instanceid, 'enable_items');

        $existingitemids = self::already_recorded($runid, 'block_playerhud_items');
        if (!empty($existingitemids)) {
            // A retry of a step that already succeeded for this run (e.g. the client's response
            // was lost in transit after the server had already written everything) — reuse what
            // exists instead of generating a second AI batch. See already_recorded()'s docblock
            // for why this is safe.
            [$itemsql, $itemparams] = $DB->get_in_or_equal($existingitemids);
            return [
                'names' => array_values(
                    $DB->get_fieldset_select('block_playerhud_items', 'name', "id $itemsql", $itemparams)
                ),
                'drop_ids' => self::already_recorded($runid, 'block_playerhud_drops'),
            ];
        }

        [$xpperlevel, $maxlevels] = self::resolve_xp_settings($config);
        $amount = \block_playerhud\local\xp_budget::compute_item_count($size);

        // Only used for the AI prompt's narrative framing (easy/hard wording, from the gap's
        // sign) — the actual per-item XP is reassigned individually below from $itemxpshares.
        $balancecontext = \block_playerhud\local\analytics::balance_context(
            $instanceid,
            $xpperlevel,
            $maxlevels,
            $amount
        );

        $generator = new \block_playerhud\ai\generator($instanceid);
        $result = $generator->generate(
            'item',
            $theme,
            $itemxpshares[0] ?? 0,
            true,
            [
                'tone' => $tone,
                'balance_context' => $balancecontext,
                // A finite drop_max keeps the balanced XP meaningful: the Golden Rule in
                // game.php/collect.php forces XP to 0 on infinite (maxusage=0) drops, so an
                // unset drop_max here would silently make every wizard item worth nothing.
                'drop_max' => 1,
                'drop_time' => 0,
            ],
            $amount
        );

        // Generate() applies a single XP value identically to every item in the batch (the AI
        // itself never decides XP, only name/description/emoji), so the distributed shares are
        // reassigned individually here — this is the only way to give each item its own share of
        // the leftover bonus without one AI call per item.
        if (!empty($result['created_item_ids'])) {
            $itemidsbyshare = [];
            foreach ($result['created_item_ids'] as $index => $itemid) {
                if (isset($itemxpshares[$index])) {
                    $itemidsbyshare[$itemxpshares[$index]][] = $itemid;
                }
            }
            // Distribute_share() only ever produces at most 2 distinct values (a floor share and,
            // for the leftover remainder, floor+1) — grouping here keeps this to at most 2
            // UPDATEs no matter how many items were created, instead of one per item.
            foreach ($itemidsbyshare as $xpvalue => $ids) {
                [$idsql, $idparams] = $DB->get_in_or_equal($ids);
                $DB->set_field_select('block_playerhud_items', 'xp', $xpvalue, "id $idsql", $idparams);
            }
            \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_items', $result['created_item_ids']);
        }
        if (!empty($result['created_drop_ids'])) {
            \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_drops', $result['created_drop_ids']);
        }

        $createditems = $result['created_items'] ?? [];
        if (!empty($createditems)) {
            $logs = [];
            $now = time();
            foreach ($createditems as $itemname) {
                $log = new \stdClass();
                $log->blockinstanceid = $instanceid;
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
            'names' => $createditems,
            'drop_ids' => $result['created_drop_ids'] ?? [],
        ];
    }

    /**
     * Generates heuristic Mission suggestions and records them in the run.
     *
     * Level, collection and activity-completion milestones are the candidates. Unlike a manual
     * "Suggest Missions" run (which creates every candidate the teacher leaves ticked), the
     * wizard limits itself to a journey-sized subset, round-robining across the candidate types
     * so a course with many completion-enabled activities cannot crowd out level or collection
     * milestones. Each selected mission's name is re-flavoured for the chosen tone, and its
     * reward_xp is overridden to an even share of the XP room still left after any items this
     * run (or a previous one) already created — see `xp_budget`.
     *
     * Also ensures the block's own `enable_quests` setting is on (see
     * `wizard::ensure_config_flag()`), so the Missions tab is not hidden from what this creates.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param \stdClass $config Block configuration.
     * @param string $size Journey size: short, medium or long.
     * @param string $tonekey Narrative tone key.
     * @param int[] $missionxpshares XP to assign to each selected mission, one value per mission
     *     in selection order — a shared, deterministic split of the XP room computed once by the
     *     caller across every module running this call (see execute()'s distribute_share() call),
     *     not recomputed here against a gap missions would otherwise see entirely to themselves.
     * @param int $runid Wizard run ID.
     * @return string[] Names of the created quests.
     */
    public static function generate_missions(
        int $instanceid,
        int $courseid,
        \stdClass $config,
        string $size,
        string $tonekey,
        array $missionxpshares,
        int $runid
    ): array {
        global $DB;

        \block_playerhud\local\wizard::ensure_config_flag($instanceid, 'enable_quests');

        $existingquestids = self::already_recorded($runid, 'block_playerhud_quests');
        if (!empty($existingquestids)) {
            // Same retry-of-an-already-succeeded-step guard as generate_items() — see
            // already_recorded()'s docblock.
            [$questsql, $questparams] = $DB->get_in_or_equal($existingquestids);
            return array_values(
                $DB->get_fieldset_select('block_playerhud_quests', 'name', "id $questsql", $questparams)
            );
        }

        $allowedtypes = [
            \block_playerhud\quest::TYPE_LEVEL,
            \block_playerhud\quest::TYPE_UNIQUE_ITEMS,
            \block_playerhud\quest::TYPE_ACTIVITY,
        ];
        $suggestions = \block_playerhud\quest::get_heuristic_suggestions($instanceid, $courseid, $config);
        $suggestions = array_values(array_filter(
            $suggestions,
            static fn(array $suggestion): bool => in_array($suggestion['type'], $allowedtypes, true)
        ));

        $limit = \block_playerhud\local\xp_budget::compute_mission_count($size);
        $selected = \block_playerhud\local\xp_budget::select_balanced_missions($suggestions, $limit);

        $createdquests = [];
        $createdids = [];

        // Together: a retry finds the recorded missions and stops there, so a part of them must never be left behind.
        \block_playerhud\utils::in_transaction(function () use (
            $selected,
            $missionxpshares,
            $instanceid,
            $courseid,
            $tonekey,
            $runid,
            &$createdids,
            &$createdquests
        ): void {
            global $DB;

            foreach ($selected as $index => $suggestion) {
                $suggestion['name'] = self::resolve_mission_name($suggestion, $courseid, $tonekey);
                $missionxp = $missionxpshares[$index] ?? 0;
                $record = \block_playerhud\quest::build_record_from_suggestion($instanceid, $suggestion, $missionxp);
                $questid = (int) $DB->insert_record('block_playerhud_quests', $record);
                $createdids[] = $questid;
                $createdquests[] = $record->name;
            }

            if (!empty($createdids)) {
                \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_quests', $createdids);
            }
        });

        return $createdquests;
    }

    /**
     * Creates the PlayerCoin item, auto-distributes its drop into the course news forum
     * and records both in the run.
     *
     * The drop is only created together with the item — PlayerCoin already existing means a
     * previous run (or the manual Items tab) already decided whether to set up the forum drop,
     * so this never risks inserting a second one on a rerun. A missing news forum, or one the
     * user may not edit, is a tolerated no-op.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param int $runid Wizard run ID.
     * @param bool $distribute Whether to also insert the drop into the course news forum. The drop is
     *     created either way: without a news forum the user may edit, or when told not to place it, it
     *     waits in "Distribute drops".
     * @return string[] Names of the created items (empty if PlayerCoin already existed).
     */
    public static function generate_playercoin(int $instanceid, int $courseid, int $runid, bool $distribute = true): array {
        // Together: a retry finds the coin and stops there, so a coin must never be left behind without its drop.
        $drop = \block_playerhud\utils::in_transaction(static function () use ($instanceid, $courseid, $runid): ?array {
            $result = \block_playerhud\external\create_playercoin::execute($instanceid, $courseid);
            if (empty($result['created'])) {
                return null;
            }

            $drop = \block_playerhud\external\setup_playercoin_drop::create_drop($instanceid, $result['itemid']);
            \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_items', [$result['itemid']]);
            \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_drops', [$drop['dropid']]);

            return $drop;
        });
        if ($drop === null) {
            return [];
        }

        if ($distribute) {
            $cmid = \block_playerhud\external\setup_playercoin_drop::place_drop($courseid, $drop['code']);
            if ($cmid !== null) {
                \block_playerhud\local\wizard::record_shortcode($runid, $drop['dropid'], $cmid, 'intro');
            }
        }

        return ['PlayerCoin'];
    }

    /**
     * Creates the pre-defined avatar item pack and records the new items in the run.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param int $runid Wizard run ID.
     * @return string[] Names of the created avatar items.
     */
    public static function generate_avatars(int $instanceid, int $courseid, int $runid): array {
        $result = \block_playerhud\utils::in_transaction(static function () use ($instanceid, $runid): array {
            $result = \block_playerhud\external\create_avatar_pack::create_missing_avatars($instanceid);
            \block_playerhud\local\wizard::record_objects(
                $runid,
                'block_playerhud_items',
                $result['created_item_ids']
            );

            return $result;
        });

        return $result['created_item_names'] ?? [];
    }

    /**
     * Wires PlayerCoin<->Avatar Pack trades via the existing heuristic suggestion engine
     * (`game::build_trade_suggestions()`) and records each created trade, requirement and
     * reward row in the run.
     *
     * Works off whatever PlayerCoin and avatar items already exist in the instance, not just
     * ones created in this same run — same philosophy as the Missions module. A no-op when
     * either is missing, or when every suggestion is already covered by an existing trade.
     *
     * @param int $instanceid Block instance ID.
     * @param int $runid Wizard run ID.
     * @return string[] Names of the created trades.
     */
    public static function generate_comercio(int $instanceid, int $runid): array {
        $suggestions = \block_playerhud\game::build_trade_suggestions($instanceid);

        $createdtrades = [];
        foreach ($suggestions as $suggestion) {
            self::create_recorded_trade($instanceid, $suggestion, $runid);
            $createdtrades[] = $suggestion['name'];
        }

        return $createdtrades;
    }

    /**
     * Creates a trade and records it in the run, both or neither.
     *
     * @param int $instanceid Block instance ID.
     * @param array $suggestion Trade suggestion, as taken by `game::create_trade_from_suggestion()`.
     * @param int $runid Wizard run ID.
     * @return int The new trade's ID.
     */
    private static function create_recorded_trade(int $instanceid, array $suggestion, int $runid): int {
        return \block_playerhud\utils::in_transaction(static function () use ($instanceid, $suggestion, $runid): int {
            $result = \block_playerhud\game::create_trade_from_suggestion($instanceid, $suggestion);
            \block_playerhud\local\wizard::record_object($runid, 'block_playerhud_trades', $result['tradeid']);
            \block_playerhud\local\wizard::record_object($runid, 'block_playerhud_trade_reqs', $result['reqid']);
            \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_trade_rewards', $result['rewardids']);

            return (int) $result['tradeid'];
        });
    }

    /** @var int Knowledge Pill quantity the Book trade costs — always leaves exactly 1 spare. */
    private const PILL_TRADE_COST = 10;

    /**
     * @var int Trade-completion quest reward when Pill runs without a shared budget context (no
     *     Items/Missions in the same run) — see compute_shared_xp_shares().
     */
    private const PILL_TRADE_DEFAULT_XP = 150;

    /**
     * Wires the Pill<->Book trade (a fixed 1-item recipe, not a heuristic suggestion) once both
     * items exist, and creates the "earned the exclusive trade" quest.
     *
     * The quest uses TYPE_SPECIFIC_TRADE, which counts permanent `block_playerhud_trade_log`
     * entries rather than current item holdings — unlike the collector quest in generate_pill(),
     * it can never be lost by spending the reward afterwards. That asymmetry is exactly why the
     * Pill total (PILL_TARGET = 11) always leaves 1 spare after this trade's cost (10): the
     * collector quest DOES check current holdings, so trading away the last Pill before claiming
     * it would fail the re-verification in quest::claim_reward().
     *
     * Idempotent: skipped once any trade already rewards the Book item.
     *
     * @param int $instanceid Block instance ID.
     * @param int $runid Wizard run ID.
     * @param int $bonusxp Quest reward XP — the shared budget's slice for this run
     *     (compute_shared_xp_shares()) when Items/Missions are also present, or
     *     PILL_TRADE_DEFAULT_XP otherwise.
     * @return array{trade_name: string, quest_name: string} Empty strings when skipped (Pill or
     *     Book missing, or the trade already exists).
     */
    public static function generate_pill_trade(int $instanceid, int $runid, int $bonusxp = self::PILL_TRADE_DEFAULT_XP): array {
        global $DB;

        $pill = $DB->get_record('block_playerhud_items', [
            'blockinstanceid' => $instanceid,
            'action_type' => 'knowledge_pill',
        ]);
        $book = $DB->get_record('block_playerhud_items', [
            'blockinstanceid' => $instanceid,
            'action_type' => 'knowledge_book',
        ]);
        if (!$pill || !$book) {
            return ['trade_name' => '', 'quest_name' => ''];
        }

        $alreadywired = $DB->record_exists_sql(
            "SELECT 1
               FROM {block_playerhud_trade_rewards} tr
               JOIN {block_playerhud_trades} t ON t.id = tr.tradeid
              WHERE t.blockinstanceid = :iid AND tr.itemid = :bookid",
            ['iid' => $instanceid, 'bookid' => $book->id]
        );
        if ($alreadywired) {
            return ['trade_name' => '', 'quest_name' => ''];
        }

        $tradename = \block_playerhud\utils::plain_string($book->name);
        $suggestion = [
            'name' => $tradename,
            'cost_itemid' => $pill->id,
            'cost_qty' => self::PILL_TRADE_COST,
            'rewards' => [['id' => $book->id, 'qty' => 1]],
        ];
        // Together: a retry finds the trade and stops there, so it must never be left behind without its mission.
        $questname = \block_playerhud\utils::in_transaction(static function () use (
            $instanceid,
            $suggestion,
            $runid,
            $tradename,
            $bonusxp,
            $book
        ): string {
            global $DB;

            $tradeid = self::create_recorded_trade($instanceid, $suggestion, $runid);

            $questsuggestion = [
                'type' => \block_playerhud\quest::TYPE_SPECIFIC_TRADE,
                'requirement' => 1,
                'req_itemid' => $tradeid,
                'name' => get_string('wizard_book_quest_name', 'block_playerhud', $tradename),
                'reward_xp' => $bonusxp,
                'image_todo' => $book->image,
                'image_done' => $book->image,
            ];
            $questrecord = \block_playerhud\quest::build_record_from_suggestion($instanceid, $questsuggestion);
            $questid = (int) $DB->insert_record('block_playerhud_quests', $questrecord);
            \block_playerhud\local\wizard::record_object($runid, 'block_playerhud_quests', $questid);

            return $questrecord->name;
        });

        return ['trade_name' => $tradename, 'quest_name' => $questname];
    }

    /**
     * Creates the RPG class pack and, unless it already exists, the fixed opening chapter
     * that assigns one of the 3 archetypes to the student.
     *
     * A class can only ever be assigned through a story choice (`set_class_id`), so classes
     * and Chapter 1 are always created together — there is deliberately no way to end up
     * with a class the student cannot obtain. Chapter 1 itself is a fixed, tone-specific
     * skeleton (`local\rpg_archetypes`), never AI-generated: the class-selection moment is
     * too important to depend on AI output quality. Idempotent per tone: if a chapter with
     * this tone's title already exists for the instance, the whole module is skipped.
     *
     * Also ensures the block's own `enable_rpg` setting is on (see
     * `wizard::ensure_config_flag()`) before that idempotency check — even on the skip path,
     * checking this box is the teacher's intent to see the Classes/Chapters tabs.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID owning the block instance.
     * @param string $tonekey Narrative tone key.
     * @param int $runid Wizard run ID.
     * @return array{class_names: string[], chapter_title: string} Names of the created classes,
     *     and the chapter title, empty when Chapter 1 already existed for this tone.
     */
    public static function generate_rpg_classes(int $instanceid, int $courseid, string $tonekey, int $runid): array {
        global $DB;

        \block_playerhud\local\wizard::ensure_config_flag($instanceid, 'enable_rpg');

        $pack = \block_playerhud\local\rpg_archetypes::get_pack($tonekey);

        $classresult = \block_playerhud\utils::in_transaction(static function () use (
            $instanceid,
            $courseid,
            $tonekey,
            $runid
        ): array {
            $result = \block_playerhud\external\create_class_pack::execute($instanceid, $courseid, $tonekey);
            \block_playerhud\local\wizard::record_objects(
                $runid,
                'block_playerhud_classes',
                $result['created_class_ids']
            );

            return $result;
        });
        $classnames = $classresult['created_class_names'] ?? [];

        // Chapter 1 already exists for this tone (e.g. the module was run before): the class
        // pack call above is idempotent by name, so nothing more to do here.
        $chaptertitle = $pack['chapter_title'];
        $chapterconditions = ['blockinstanceid' => $instanceid, 'title' => $chaptertitle];
        if ($DB->record_exists('block_playerhud_chapters', $chapterconditions)) {
            return ['class_names' => $classnames, 'chapter_title' => ''];
        }

        // Resolve role => classid for every archetype in the pack, covering both classes
        // created just above and ones that already existed, so set_class_id always resolves.
        $namesbyrole = array_column($pack['classes'], 'name', 'role');
        [$insql, $inparams] = $DB->get_in_or_equal(array_values($namesbyrole), SQL_PARAMS_NAMED);
        $inparams['instanceid'] = $instanceid;
        $classidsbyname = $DB->get_records_select(
            'block_playerhud_classes',
            "blockinstanceid = :instanceid AND name $insql",
            $inparams,
            '',
            'name, id'
        );
        $classidsbyrole = [];
        foreach ($namesbyrole as $role => $name) {
            $classidsbyrole[$role] = isset($classidsbyname[$name]) ? (int) $classidsbyname[$name]->id : 0;
        }

        \block_playerhud\utils::in_transaction(static function () use (
            $instanceid,
            $chaptertitle,
            $pack,
            $classidsbyrole,
            $runid
        ): void {
            global $DB;

            $chapter = new \stdClass();
            $chapter->blockinstanceid = $instanceid;
            $chapter->title = $chaptertitle;
            $chapter->intro_text = '';
            $chapter->unlock_date = 0;
            $chapter->required_level = 0;
            $chapter->sortorder = \block_playerhud\controller\chapters::next_sortorder($instanceid);
            $chapter->timecreated = time();
            $chapter->timemodified = $chapter->timecreated;
            $chapterid = (int) $DB->insert_record('block_playerhud_chapters', $chapter);

            $nodeids = [];
            foreach ($pack['nodes'] as $index => $nodedata) {
                $node = new \stdClass();
                $node->chapterid = $chapterid;
                $node->content = $nodedata['content'];
                $node->is_start = $nodedata['is_start'] ? 1 : 0;
                $node->timecreated = $chapter->timecreated;
                $node->timemodified = $chapter->timecreated;
                $nodeids[$index] = (int) $DB->insert_record('block_playerhud_story_nodes', $node);
            }

            $choiceids = [];
            foreach ($pack['nodes'] as $index => $nodedata) {
                foreach ($nodedata['choices'] as $choicedata) {
                    $choice = new \stdClass();
                    $choice->nodeid = $nodeids[$index];
                    $choice->text = $choicedata['text'];
                    $choice->next_nodeid = $nodeids[$choicedata['target']];
                    $choice->req_class_id = 0;
                    $choice->req_karma_min = 0;
                    $choice->karma_delta = \block_playerhud\game::clamp_karma((int) ($choicedata['karma_delta'] ?? 0));
                    $choice->set_class_id = isset($choicedata['class_role'])
                        ? $classidsbyrole[$choicedata['class_role']]
                        : 0;
                    $choice->cost_itemid = 0;
                    $choice->cost_item_qty = 1;
                    $choice->timecreated = $chapter->timecreated;
                    $choice->timemodified = $chapter->timecreated;
                    $choiceids[] = (int) $DB->insert_record('block_playerhud_choices', $choice);
                }
            }

            \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_chapters', [$chapterid]);
            \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_story_nodes', array_values($nodeids));
            \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_choices', $choiceids);
        });

        return ['class_names' => $classnames, 'chapter_title' => $chaptertitle];
    }

    /**
     * Creates a themed progress item with an infinite, cooldown-based drop.
     *
     * A plain "item" like PlayerCoin, not tied to RPG Classes: it can be generated whether or
     * not the RPG module runs in the same call. Its intended use (as a `cost_itemid` in future
     * AI-generated story chapters, via the already-existing `story_manager.php` cost mechanic)
     * is not implemented yet — this only creates the item and its drop.
     *
     * `maxusage=0` (infinite) already forces XP to 0 on collection via the Golden Rule in
     * `game.php`/`collect.php`, but `xp` is set to 0 explicitly here too for clarity: this
     * item's value is progression, not experience points.
     *
     * @param int $instanceid Block instance ID.
     * @param string $tonekey Narrative tone key.
     * @param int $runid Wizard run ID.
     * @return array{names: string[], drop_ids: int[]} Empty when the item already existed.
     */
    public static function generate_progress_item(int $instanceid, string $tonekey, int $runid): array {
        global $DB;

        $emojibytone = [
            'fantasy' => "\u{1F48E}",
            'scifi' => "\u{1F50B}",
            'mystery' => "\u{1F9E9}",
            'academic' => "\u{1F4D1}",
        ];
        $emoji = $emojibytone[$tonekey] ?? $emojibytone['fantasy'];
        $name = self::resolve_progress_item_name($tonekey);

        if ($DB->record_exists('block_playerhud_items', ['blockinstanceid' => $instanceid, 'name' => $name])) {
            return ['names' => [], 'drop_ids' => []];
        }

        // Together: a retry finds the item and stops there, so it must never be left behind without its drop.
        $dropid = \block_playerhud\utils::in_transaction(static function () use ($instanceid, $name, $emoji, $runid): int {
            global $DB;

            $now = time();
            $itemid = (int) $DB->insert_record('block_playerhud_items', (object) [
                'blockinstanceid' => $instanceid,
                'name' => $name,
                'image' => $emoji,
                'description' => get_string('wizard_progress_item_desc_text', 'block_playerhud'),
                'xp' => 0,
                'enabled' => 1,
                'tradable' => 0,
                'secret' => 0,
                'required_class_id' => '0',
                'action_type' => '',
                'action_value' => '',
                'timecreated' => $now,
                'timemodified' => $now,
            ]);

            $dropid = (int) $DB->insert_record('block_playerhud_drops', (object) [
                'blockinstanceid' => $instanceid,
                'itemid' => $itemid,
                'name' => $name,
                'maxusage' => 0,
                'respawntime' => 3600,
                'code' => \block_playerhud\utils::generate_drop_code($instanceid),
                'timecreated' => $now,
                'timemodified' => $now,
            ]);

            \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_items', [$itemid]);
            \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_drops', [$dropid]);

            return $dropid;
        });

        return ['names' => [$name], 'drop_ids' => [$dropid]];
    }

    /**
     * Resolves the tone-specific progress item name, falling back to the Fantasy name for an
     * unrecognised tone key.
     *
     * @param string $tonekey Narrative tone key.
     * @return string The item name.
     */
    public static function resolve_progress_item_name(string $tonekey): string {
        $namestringkey = "wizard_progress_item_name_$tonekey";
        if (!get_string_manager()->string_exists($namestringkey, 'block_playerhud')) {
            $namestringkey = 'wizard_progress_item_name_fantasy';
        }

        return get_string($namestringkey, 'block_playerhud');
    }

    /** @var int Total Knowledge Pill quantity across the whole course, whatever its size. */
    private const PILL_TARGET = 11;

    /** @var int How many drops the Pill gets when the course has no activity to spread them over. */
    private const PILL_PENDING_SPOTS = 6;

    /**
     * Creates the Knowledge Pill and Book items (paired, tone-specific names/emoji) and spreads
     * the Pill's drops across course activities via
     * {@see \block_playerhud\local\drop_distribution::compute_activity_quotas()} — so the total
     * collectible across the whole course is always exactly PILL_TARGET regardless of how many
     * activities exist.
     *
     * Deliberately does not create a "collect all PILL_TARGET" quest: the Pill<->Book trade
     * (see generate_pill_trade()) spends 10 of the 11, and any quest requiring simultaneous
     * possession of all 11 would become permanently unwinnable the moment a student trades —
     * the total ever obtainable is capped at exactly 11, so once spent there is no way to hold
     * 11 again. The "earned the exclusive trade" quest (TYPE_SPECIFIC_TRADE, in
     * generate_pill_trade()) is the safe way to reward the Pill/Book loop, since it counts a
     * permanent trade_log entry rather than current holdings.
     *
     * Idempotent per tone: if a Pill with this tone's name already exists, the whole module is
     * skipped, mirroring the progress item's own idempotency check. A course with no eligible
     * activities yet still gets the items and PILL_PENDING_SPOTS unplaced drops, for the teacher
     * to place once the course has activities.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param string $tonekey Narrative tone key.
     * @param int $runid Wizard run ID.
     * @param bool $distribute Whether to also place the Pill's drops in the course activities. The drops
     *     are created either way and wait in "Distribute drops" when they are not placed.
     * @return string[] Names of the created items (empty when the module was skipped as
     *     already done).
     */
    public static function generate_pill(
        int $instanceid,
        int $courseid,
        string $tonekey,
        int $runid,
        bool $distribute = true
    ): array {
        global $DB;

        $pillname = self::resolve_pill_name($tonekey);
        if ($DB->record_exists('block_playerhud_items', ['blockinstanceid' => $instanceid, 'name' => $pillname])) {
            return [];
        }

        $bookname = self::resolve_book_name($tonekey);
        $pillemoji = self::pill_emoji($tonekey);
        $bookemoji = self::book_emoji($tonekey);
        $now = time();

        // The Pill's drops are created whether or not they are placed: one per eligible activity
        // with the quotas spread as before, or PILL_PENDING_SPOTS drops when the course has no
        // activities yet. Not placing them leaves them waiting in "Distribute drops".
        $modules = \block_playerhud\local\drop_distribution::get_eligible_modules($courseid, false);
        $quotas = \block_playerhud\local\drop_distribution::compute_activity_quotas(
            self::PILL_TARGET,
            $modules ? count($modules) : self::PILL_PENDING_SPOTS
        );

        // Placing needs a permission that creating does not: without it the drops wait too.
        $place = $distribute && $modules && \block_playerhud\utils::can_edit_course_activities($courseid);

        // Together, and before placing: a retry finds the Pill and stops there, so it must never be left behind
        // without its drops, nor the drops without their place in the run.
        $items = \block_playerhud\utils::in_transaction(static function () use (
            $instanceid,
            $pillname,
            $pillemoji,
            $bookname,
            $bookemoji,
            $now,
            $quotas,
            $modules,
            $place,
            $runid
        ): array {
            global $DB;

            $pillid = (int) $DB->insert_record('block_playerhud_items', (object) [
                'blockinstanceid' => $instanceid,
                'name' => $pillname,
                'image' => $pillemoji,
                'description' => get_string('wizard_pill_desc_text', 'block_playerhud'),
                'xp' => 0,
                'enabled' => 1,
                'tradable' => 0,
                'secret' => 0,
                'required_class_id' => '0',
                'action_type' => 'knowledge_pill',
                'action_value' => '',
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
            $bookid = (int) $DB->insert_record('block_playerhud_items', (object) [
                'blockinstanceid' => $instanceid,
                'name' => $bookname,
                'image' => $bookemoji,
                'description' => get_string('wizard_book_desc_text', 'block_playerhud'),
                'xp' => 0,
                'enabled' => 1,
                'tradable' => 0,
                'secret' => 0,
                'required_class_id' => '0',
                'action_type' => 'knowledge_book',
                'action_value' => '',
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
            \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_items', [$pillid, $bookid]);

            $dropids = [];
            $items = [];
            foreach ($quotas as $i => $quota) {
                if ($quota === 0) {
                    // More eligible activities than PILL_TARGET: the evenly-spread quotas leave
                    // some activities at 0 — skip them rather than plant a maxusage-0 drop.
                    continue;
                }
                $dropid = (int) $DB->insert_record('block_playerhud_drops', (object) [
                    'blockinstanceid' => $instanceid,
                    'itemid' => $pillid,
                    'name' => $pillname,
                    'maxusage' => $quota,
                    'respawntime' => 3600,
                    'code' => \block_playerhud\utils::generate_drop_code($instanceid),
                    'timecreated' => $now,
                    'timemodified' => $now,
                ]);
                $dropids[] = $dropid;

                if ($place) {
                    // Page modules never show their intro unless the teacher explicitly enabled
                    // "Display page description" — their content, in contrast, is always shown on
                    // the page's own view. Every other eligible module type shows its intro
                    // unconditionally on its own view page, regardless of the course-page "show
                    // description" setting.
                    $field = $modules[$i]['supports_content'] ? 'content' : 'intro';
                    $items[] = [
                        'dropid' => $dropid,
                        'cmid' => (int) $modules[$i]['cmid'],
                        'field' => $field,
                        'position' => 'top',
                    ];
                }
            }

            \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_drops', $dropids);

            return $items;
        });

        if ($items) {
            // One call for the whole batch instead of one insert_drop_shortcode::execute()
            // (and one rebuild_course_cache()) per drop.
            $results = \block_playerhud\external\insert_drop_shortcode::execute_batch($instanceid, $courseid, $items);
            foreach ($results as $key => $result) {
                if ($result['success']) {
                    \block_playerhud\local\wizard::record_shortcode(
                        $runid,
                        $items[$key]['dropid'],
                        $items[$key]['cmid'],
                        $items[$key]['field']
                    );
                }
            }
        }

        return [$pillname, $bookname];
    }

    /** @var string Emoji used as the secret drop's own visible label (mode=text), never its name. */
    private const SECRET_DROP_EMOJI = '💻';

    /**
     * Creates a tone-specific secret collectible (`secret = 1`) with a single one-time drop and,
     * if told to and the course has a news forum, plants that drop there, disguised as a plain emoji blended into
     * whatever the forum's own intro already says — rendered in mode=text (see
     * insert_drop_shortcode's `mode`/`customtext` params) instead of a card, since a card would
     * show a name and an icon and give the game away instantly. It goes at the top, in front of the intro's
     * own words, with the PlayerCoin placed after them (see setup_playercoin_drop).
     *
     * Deliberately just one instance, not several scattered across activities: once a student
     * finds the first one, hunting for more loses its charm — scarcity is the whole point of
     * this mechanic, not scale, so no journey-size scaling either.
     *
     * No quest or trade is attached: the reward here is the collection moment itself. While
     * uncollected, `tab_collection::export_for_template()` already renders any secret item as an
     * unrevealed "???" card (see its `$item->secret` branch) — this method only needs to create
     * the item and its drop; the mystery/reveal UI is a pre-existing engine behaviour, not
     * something new built for this module.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param string $tonekey Narrative tone key.
     * @param int $runid Wizard run ID.
     * @param bool $distribute Whether to also plant the collectible's drop in the news forum. The drop is
     *     created either way and waits in "Distribute drops" when it is not placed.
     * @return string[] Names of the created items (empty if the item already existed).
     */
    public static function generate_secret_drops(
        int $instanceid,
        int $courseid,
        string $tonekey,
        int $runid,
        bool $distribute = true
    ): array {
        global $DB;

        $itemname = self::resolve_secret_name($tonekey);
        if ($DB->record_exists('block_playerhud_items', ['blockinstanceid' => $instanceid, 'name' => $itemname])) {
            return [];
        }

        // Together: a retry finds the item and stops there, so it must never be left behind without its drop.
        $dropid = \block_playerhud\utils::in_transaction(static function () use ($instanceid, $itemname, $tonekey, $runid): int {
            global $DB;

            $now = time();
            $itemid = (int) $DB->insert_record('block_playerhud_items', (object) [
                'blockinstanceid' => $instanceid,
                'name' => $itemname,
                'image' => self::secret_emoji($tonekey),
                'description' => get_string('wizard_secret_desc_text', 'block_playerhud'),
                'xp' => 0,
                'enabled' => 1,
                'tradable' => 0,
                'secret' => 1,
                'required_class_id' => '0',
                'action_type' => '',
                'action_value' => '',
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
            \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_items', [$itemid]);

            // The drop is created either way: without a news forum, or when told not to place it,
            // it waits in "Distribute drops" for the teacher to put it somewhere.
            $dropid = (int) $DB->insert_record('block_playerhud_drops', (object) [
                'blockinstanceid' => $instanceid,
                'itemid' => $itemid,
                'name' => $itemname,
                'maxusage' => 1,
                'respawntime' => 0,
                'code' => \block_playerhud\utils::generate_drop_code($instanceid),
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
            \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_drops', [$dropid]);

            return $dropid;
        });

        $canplace = $distribute && \block_playerhud\utils::can_edit_course_activities($courseid);
        $forumcmid = $canplace ? \block_playerhud\utils::find_news_forum_cmid($courseid) : null;
        if ($forumcmid !== null) {
            $result = \block_playerhud\external\insert_drop_shortcode::execute(
                $instanceid,
                $courseid,
                $dropid,
                $forumcmid,
                'intro',
                'top',
                'text',
                self::SECRET_DROP_EMOJI
            );
            if ($result['success']) {
                \block_playerhud\local\wizard::record_shortcode($runid, $dropid, $forumcmid, 'intro');
            }
        }

        return [$itemname];
    }

    /**
     * Turns on the block's ranking setting, if it is not already on.
     *
     * A thin wrapper over `wizard::ensure_config_flag()` — see its docblock for the
     * one-directional reasoning shared with the same auto-enable done for Items, Missions and
     * RPG. Unlike every other module, this is a settings change, not a generated row, so it is
     * intentionally not recorded in the run's rollback manifest — undoing the run does not turn
     * ranking back off.
     *
     * @param int $instanceid Block instance ID.
     * @return void
     */
    public static function generate_ranking(int $instanceid): void {
        \block_playerhud\local\wizard::ensure_config_flag($instanceid, 'enable_ranking');
    }

    /**
     * Resolves the tone-specific Secret Drops item name, falling back to the Fantasy name for
     * an unrecognised tone key.
     *
     * @param string $tonekey Narrative tone key.
     * @return string The item name.
     */
    public static function resolve_secret_name(string $tonekey): string {
        $namestringkey = "wizard_secret_name_$tonekey";
        if (!get_string_manager()->string_exists($namestringkey, 'block_playerhud')) {
            $namestringkey = 'wizard_secret_name_fantasy';
        }

        return get_string($namestringkey, 'block_playerhud');
    }

    /**
     * Returns the Secret Drops emoji for a tone.
     *
     * @param string $tonekey The tone key.
     * @return string The emoji character.
     */
    protected static function secret_emoji(string $tonekey): string {
        $map = [
            'fantasy' => "\u{1F511}",
            'scifi' => "\u{1F6F8}",
            'mystery' => "\u{1F50D}",
            'academic' => "\u{1F4DC}",
        ];

        return $map[$tonekey] ?? $map['fantasy'];
    }

    /** @var int Days a Deadline Extension item pushes the target activity's deadline by. */
    private const LATEPENALTY_EXTENSION_DAYS = 2;

    /** @var int Level requirement for the Deadline Extension "early win" milestone quest. */
    private const LATEPENALTY_QUEST_LEVEL = 2;

    /**
     * Creates the Deadline Extension item (soft dependency on local_latepenalty, same
     * action_type='deadline_extension' the manual Items form already supports) and an "early
     * win" milestone quest that hands it out as a reward alongside XP.
     *
     * Not tone-specific — reuses the existing item_power_deadline string, since this is a
     * utility tool rather than narrative flavour. cmid is left at 0 so the student picks which
     * LP-eligible activity to extend when they use it, same as the manual form's "Any" option.
     *
     * A no-op when local_latepenalty is not installed (re-checked here even though the wizard
     * UI already hides this module's checkbox in that case — never trust the client alone for a
     * server-side decision). Tolerant when the course has no LP-eligible activity yet: the item
     * and quest are still created, simply unusable until the teacher configures an LP rule.
     *
     * @param int $instanceid Block instance ID.
     * @param int $runid Wizard run ID.
     * @param int $bonusxp Quest reward XP — the shared budget's slice for this run
     *     (compute_shared_xp_shares()) when Items/Missions are also present, or
     *     LATEPENALTY_QUEST_LEVEL * 20 otherwise.
     * @return array{items: string[], quest_name: string} Empty when LP isn't installed or the
     *     item already exists.
     */
    public static function generate_latepenalty(
        int $instanceid,
        int $runid,
        int $bonusxp = self::LATEPENALTY_QUEST_LEVEL * 20
    ): array {
        global $DB;

        if (!class_exists('\local_latepenalty\recalculator')) {
            return ['items' => [], 'quest_name' => ''];
        }

        $itemname = get_string('item_power_deadline', 'block_playerhud');
        if ($DB->record_exists('block_playerhud_items', ['blockinstanceid' => $instanceid, 'name' => $itemname])) {
            return ['items' => [], 'quest_name' => ''];
        }

        // Together: a retry finds the item and stops there, so it must never be left behind without its mission.
        $questname = \block_playerhud\utils::in_transaction(static function () use (
            $instanceid,
            $itemname,
            $bonusxp,
            $runid
        ): string {
            global $DB;

            $now = time();
            $itemid = (int) $DB->insert_record('block_playerhud_items', (object) [
                'blockinstanceid' => $instanceid,
                'name' => $itemname,
                'image' => "\u{23F3}",
                'description' => get_string('wizard_latepenalty_desc_text', 'block_playerhud'),
                'xp' => 0,
                'enabled' => 1,
                'tradable' => 0,
                'secret' => 0,
                'required_class_id' => '0',
                'action_type' => 'deadline_extension',
                'action_value' => json_encode(['days' => self::LATEPENALTY_EXTENSION_DAYS, 'cmid' => 0]),
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
            \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_items', [$itemid]);

            $questsuggestion = [
                'type' => \block_playerhud\quest::TYPE_LEVEL,
                'requirement' => self::LATEPENALTY_QUEST_LEVEL,
                'reward_itemid' => $itemid,
                'name' => get_string('wizard_latepenalty_quest_name', 'block_playerhud', self::LATEPENALTY_QUEST_LEVEL),
                'reward_xp' => $bonusxp,
                'image_todo' => "\u{1F4C8}",
                'image_done' => "\u{23F3}",
            ];
            $questrecord = \block_playerhud\quest::build_record_from_suggestion($instanceid, $questsuggestion);
            $questid = (int) $DB->insert_record('block_playerhud_quests', $questrecord);
            \block_playerhud\local\wizard::record_object($runid, 'block_playerhud_quests', $questid);

            return $questrecord->name;
        });

        return ['items' => [$itemname], 'quest_name' => $questname];
    }

    /** @var int PlayerCoin quantity the Deadline Extension trade costs. */
    private const LATEPENALTY_TRADE_COST = 20;

    /**
     * Wires the PlayerCoin<->Deadline Extension trade once both items exist.
     *
     * @param int $instanceid Block instance ID.
     * @param int $runid Wizard run ID.
     * @return string Name of the created trade, or an empty string when skipped (PlayerCoin or
     *     the Deadline Extension item missing, or the trade already exists).
     */
    public static function generate_latepenalty_trade(int $instanceid, int $runid): string {
        global $DB;

        $coin = $DB->get_record('block_playerhud_items', [
            'blockinstanceid' => $instanceid,
            'action_type' => 'playercoin',
        ]);
        $item = $DB->get_record('block_playerhud_items', [
            'blockinstanceid' => $instanceid,
            'action_type' => 'deadline_extension',
        ]);
        if (!$coin || !$item) {
            return '';
        }

        $alreadywired = $DB->record_exists_sql(
            "SELECT 1
               FROM {block_playerhud_trade_rewards} tr
               JOIN {block_playerhud_trades} t ON t.id = tr.tradeid
              WHERE t.blockinstanceid = :iid AND tr.itemid = :itemid",
            ['iid' => $instanceid, 'itemid' => $item->id]
        );
        if ($alreadywired) {
            return '';
        }

        $tradename = \block_playerhud\utils::plain_string($item->name);
        $suggestion = [
            'name' => $tradename,
            'cost_itemid' => $coin->id,
            'cost_qty' => self::LATEPENALTY_TRADE_COST,
            'rewards' => [['id' => $item->id, 'qty' => 1]],
        ];
        self::create_recorded_trade($instanceid, $suggestion, $runid);

        return $tradename;
    }

    /**
     * Resolves the block's XP-per-level and max-levels settings, falling back to the edit
     * form's own defaults (100 XP, 20 levels — see edit_form.php) when unset.
     *
     * @param \stdClass $config Block configuration.
     * @return array{0: int, 1: int} [xpperlevel, maxlevels].
     */
    public static function resolve_xp_settings(\stdClass $config): array {
        $xpperlevel = isset($config->xp_per_level) ? (int) $config->xp_per_level : 100;
        $maxlevels = isset($config->max_levels) ? (int) $config->max_levels : 20;

        return [$xpperlevel, $maxlevels];
    }

    /**
     * Builds a human-readable summary of how much of the level ceiling the instance's XP
     * economy covers, from an `analytics::economy_health()` result.
     *
     * @param \stdClass $health Result of analytics::economy_health().
     * @return string The localised summary message.
     */
    public static function build_economy_message(\stdClass $health): string {
        $ratio = (int) round($health->ratio);

        return match ($health->status) {
            'perfect' => get_string('wizard_economy_perfect', 'block_playerhud', $ratio),
            'easy' => get_string('wizard_economy_easy', 'block_playerhud', $ratio),
            'hard' => get_string('wizard_economy_hard', 'block_playerhud', $ratio),
            default => get_string('wizard_economy_empty', 'block_playerhud'),
        };
    }

    /**
     * Resolves a tone-flavoured name for a heuristic mission suggestion, falling back to the
     * Fantasy tone's phrasing for an unrecognised tone key, and to the suggestion's own
     * generic name for an unsupported quest type or a since-removed activity.
     *
     * @param array $suggestion A suggestion from quest::get_heuristic_suggestions().
     * @param int $courseid Course ID, to resolve an activity's display name for TYPE_ACTIVITY.
     * @param string $tonekey Narrative tone key.
     * @return string The tone-flavoured mission name.
     */
    protected static function resolve_mission_name(array $suggestion, int $courseid, string $tonekey): string {
        $typekey = match ((int) $suggestion['type']) {
            \block_playerhud\quest::TYPE_LEVEL => 'level',
            \block_playerhud\quest::TYPE_UNIQUE_ITEMS => 'unique',
            \block_playerhud\quest::TYPE_ACTIVITY => 'activity',
            default => '',
        };
        if ($typekey === '') {
            return $suggestion['name'];
        }

        $placeholder = $suggestion['requirement'];
        if ($typekey === 'activity') {
            $modinfo = get_fast_modinfo($courseid);
            $cmid = (int) $suggestion['requirement'];
            if (!isset($modinfo->cms[$cmid])) {
                return $suggestion['name'];
            }
            // Stored as Moodle stores the activity's name: the quest name is made plain text where it is shown.
            $placeholder = $modinfo->get_cm($cmid)->name;
        }

        $namestringkey = "wizard_mission_name_{$typekey}_{$tonekey}";
        if (!get_string_manager()->string_exists($namestringkey, 'block_playerhud')) {
            $namestringkey = "wizard_mission_name_{$typekey}_fantasy";
        }

        // The placeholder can be a long activity name, so the sentence around it may not fit.
        return \block_playerhud\utils::fit_name(get_string($namestringkey, 'block_playerhud', $placeholder));
    }

    /**
     * Resolves the tone-specific Knowledge Pill name, falling back to the Fantasy name for an
     * unrecognised tone key.
     *
     * @param string $tonekey Narrative tone key.
     * @return string The item name.
     */
    protected static function resolve_pill_name(string $tonekey): string {
        $namestringkey = "wizard_pill_name_$tonekey";
        if (!get_string_manager()->string_exists($namestringkey, 'block_playerhud')) {
            $namestringkey = 'wizard_pill_name_fantasy';
        }

        return get_string($namestringkey, 'block_playerhud');
    }

    /**
     * Resolves the tone-specific Book name, falling back to the Fantasy name for an
     * unrecognised tone key.
     *
     * @param string $tonekey Narrative tone key.
     * @return string The item name.
     */
    protected static function resolve_book_name(string $tonekey): string {
        $namestringkey = "wizard_book_name_$tonekey";
        if (!get_string_manager()->string_exists($namestringkey, 'block_playerhud')) {
            $namestringkey = 'wizard_book_name_fantasy';
        }

        return get_string($namestringkey, 'block_playerhud');
    }

    /**
     * Returns the Knowledge Pill emoji for a tone.
     *
     * @param string $tonekey The tone key.
     * @return string The emoji character.
     */
    protected static function pill_emoji(string $tonekey): string {
        $map = [
            'fantasy' => "\u{1F9EA}",
            'scifi' => "\u{1F48A}",
            'mystery' => "\u{1F4F0}",
            'academic' => "\u{1F48A}",
        ];

        return $map[$tonekey] ?? $map['fantasy'];
    }

    /**
     * Returns the Book emoji for a tone.
     *
     * @param string $tonekey The tone key.
     * @return string The emoji character.
     */
    protected static function book_emoji(string $tonekey): string {
        $map = [
            'fantasy' => "\u{1F4D6}",
            'scifi' => "\u{1F4BE}",
            'mystery' => "\u{1F5C2}\u{FE0F}",
            'academic' => "\u{1F4DA}",
        ];

        return $map[$tonekey] ?? $map['fantasy'];
    }

    /**
     * Ensures the tone's progress item exists (creating it if this is the first module in this
     * instance to need it) and returns its ID — a story chapter with no cost item defeats the
     * point of it. Shared by {@see generate_next_chapter()} and the story-arc chapter step.
     *
     * @param int $instanceid Block instance ID.
     * @param string $tonekey Narrative tone key.
     * @param int $runid Wizard run ID, used only if the item still needs creating.
     * @return int The progress item's ID.
     */
    public static function resolve_or_create_progress_item(int $instanceid, string $tonekey, int $runid): int {
        global $DB;

        $itemname = self::resolve_progress_item_name($tonekey);
        $item = $DB->get_record('block_playerhud_items', ['blockinstanceid' => $instanceid, 'name' => $itemname]);
        if ($item) {
            return (int) $item->id;
        }

        self::generate_progress_item($instanceid, $tonekey, $runid);
        $item = $DB->get_record(
            'block_playerhud_items',
            ['blockinstanceid' => $instanceid, 'name' => $itemname],
            '*',
            MUST_EXIST
        );

        return (int) $item->id;
    }

    /**
     * Builds a short recap of the instance's most recently created story chapter — its title,
     * one-line summary and opening scene text — for the story-arc chapter step to keep the
     * next AI chapter consistent with. Deliberately reads from the database rather than accepting
     * this from the caller: the previous chapter was just written by an earlier step in the same
     * run, so the server always has the real, final text, never a client-held draft.
     *
     * @param int $instanceid Block instance ID.
     * @return string The recap, or an empty string if the instance has no chapters yet.
     */
    public static function resolve_previous_chapter_context(int $instanceid): string {
        global $DB;

        $chapters = $DB->get_records(
            'block_playerhud_chapters',
            ['blockinstanceid' => $instanceid],
            'sortorder DESC, id DESC',
            '*',
            0,
            1
        );
        $chapter = reset($chapters);
        if (!$chapter) {
            return '';
        }

        $context = $chapter->title;
        if ($chapter->intro_text !== '') {
            $context .= ' — ' . $chapter->intro_text;
        }

        $startnode = $DB->get_record(
            'block_playerhud_story_nodes',
            ['chapterid' => $chapter->id, 'is_start' => 1]
        );
        if ($startnode) {
            // Plain text only: the scene's tags (and image links) mean nothing to the model.
            $context .= "\n" . trim(strip_tags($startnode->content));
        }

        return $context;
    }

    /**
     * Generates a new AI story chapter, costing the progress item on some of its choices.
     *
     * Ensures the progress item exists first (creating it if this is the first module in this
     * instance to need it) — a story chapter with no cost item defeats the point of it. Logs to
     * `block_playerhud_ai_logs` like every other AI generation entry point in this plugin.
     *
     * @param int $instanceid Block instance ID.
     * @param string $theme Subject theme.
     * @param string $tonekey Narrative tone key.
     * @param int $runid Wizard run ID.
     * @return array{created_items: string[], chapter_title: string} Progress item names created
     *     as a side effect (empty if it already existed) and the new chapter's title.
     */
    public static function generate_next_chapter(int $instanceid, string $theme, string $tonekey, int $runid): array {
        global $DB, $USER;

        $itemname = self::resolve_progress_item_name($tonekey);
        $alreadyexisted = $DB->record_exists(
            'block_playerhud_items',
            ['blockinstanceid' => $instanceid, 'name' => $itemname]
        );
        $itemid = self::resolve_or_create_progress_item($instanceid, $tonekey, $runid);
        $createditems = $alreadyexisted ? [] : [$itemname];

        $generator = new \block_playerhud\ai\generator($instanceid);
        $result = $generator->generate_story($theme, [
            'item_id' => $itemid,
            'item_qty' => self::CHAPTER_ITEM_COST,
        ]);

        $log = new \stdClass();
        $log->blockinstanceid = $instanceid;
        $log->userid          = $USER->id;
        $log->action_type     = 'story';
        $log->object_name     = $result['chapter_title'];
        $log->ai_provider     = $result['provider'] ?? \block_playerhud\utils::PROVIDER_UNKNOWN;
        $log->timecreated     = time();
        $DB->insert_record('block_playerhud_ai_logs', $log);

        \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_chapters', [$result['chapter_id']]);
        if (!empty($result['node_ids'])) {
            \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_story_nodes', $result['node_ids']);
        }
        if (!empty($result['choice_ids'])) {
            \block_playerhud\local\wizard::record_objects($runid, 'block_playerhud_choices', $result['choice_ids']);
        }

        return ['created_items' => $createditems, 'chapter_title' => $result['chapter_title']];
    }

    /**
     * Auto-distributes this run's newly created drops into the course's best-matching
     * activities, when the course already has any eligible for a shortcode.
     *
     * Deliberately scoped to only the drops this run just created — not a general "fix
     * every undistributed drop" sweep. If the course has no eligible activities yet, this
     * is a no-op that returns a message telling the teacher to come back later; the manual
     * distribution screen (`tab_items::render_distribute_view()`) always remains available.
     *
     * Each activity's fair share is capped up front via
     * {@see \block_playerhud\local\drop_distribution::compute_activity_quotas()} (the same
     * helper Pill uses) so a run with many drops and few activities spreads evenly instead of
     * every drop independently picking its own best name match — which, with only a couple of
     * eligible activities, could otherwise stack all of them onto the single best-scoring one.
     * Name-matching is still used to choose WHICH of the not-yet-full activities each drop
     * goes to, just no longer without a cap.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param int[] $dropids Drop IDs created earlier in this same run.
     * @param int $runid Wizard run ID, so each inserted shortcode can be recorded for rollback.
     * @return string Empty on success/no-op, or a message explaining why nothing was inserted.
     */
    public static function distribute_drops(int $instanceid, int $courseid, array $dropids, int $runid): string {
        global $DB;

        $modules = \block_playerhud\local\drop_distribution::get_eligible_modules($courseid, false);
        if (empty($modules)) {
            return get_string('wizard_distribute_no_activities', 'block_playerhud');
        }

        if (empty($dropids)) {
            return '';
        }

        // Without the permission to edit activities the drops wait in "Distribute drops", and the teacher is told why.
        if (!\block_playerhud\utils::can_edit_course_activities($courseid)) {
            return \block_playerhud\utils::activity_permission_failure()['message'];
        }

        // Drop ids come from the client (accumulated from earlier wizard steps) and are not
        // otherwise trusted — scope the lookup to this instance so a foreign drop id can never
        // feed its name into suggest_module() or inflate compute_activity_quotas()'s count.
        [$insql, $inparams] = $DB->get_in_or_equal($dropids, SQL_PARAMS_NAMED);
        $inparams['instanceid'] = $instanceid;
        $sql = "SELECT d.id, d.code, d.name AS drop_name, i.name AS item_name
                  FROM {block_playerhud_drops} d
                  JOIN {block_playerhud_items} i ON d.itemid = i.id
                 WHERE d.id $insql AND i.blockinstanceid = :instanceid";
        $drops = $DB->get_records_sql($sql, $inparams);

        $modules = array_values($modules);
        $quotas = \block_playerhud\local\drop_distribution::compute_activity_quotas(count($drops), count($modules));
        $remaining = [];
        foreach ($modules as $index => $mod) {
            $remaining[$mod['cmid']] = $quotas[$index] ?? 0;
        }

        // Decide which activity each drop goes to first — this stays a per-drop loop since
        // $remaining/$available depend on the previous drop's assignment — but defer the
        // actual DB writes to a single execute_batch() call below instead of one
        // insert_drop_shortcode::execute() (and one rebuild_course_cache()) per drop.
        $items = [];
        foreach ($drops as $drop) {
            $available = array_values(array_filter($modules, fn($mod) => $remaining[$mod['cmid']] > 0));
            if (empty($available)) {
                // Every activity's quota is already spent — quotas sum to count($drops), so
                // this only happens if a prior batch entry failed silently.
                continue;
            }
            $haystack = $drop->drop_name . ' ' . $drop->item_name;
            $suggested = \block_playerhud\local\drop_distribution::suggest_module($haystack, $available);
            if (!$suggested) {
                continue;
            }
            // Page modules never show their intro unless the teacher explicitly enabled
            // "Display page description" — their content, in contrast, is always shown on the
            // page's own view. Every other eligible module type shows its intro unconditionally
            // on its own view page, regardless of the course-page "show description" setting.
            $field = $suggested['supports_content'] ? 'content' : 'intro';
            $remaining[$suggested['cmid']]--;
            $items[] = [
                'dropid' => (int) $drop->id,
                'cmid' => (int) $suggested['cmid'],
                'field' => $field,
                'position' => 'top',
            ];
        }

        $results = \block_playerhud\external\insert_drop_shortcode::execute_batch($instanceid, $courseid, $items);
        foreach ($results as $key => $result) {
            if ($result['success']) {
                // The rename to the activity's name already happened inside
                // insert_drop_shortcode::execute_batch(), shared with the manual "Distribuir
                // Drops" screen, so it applies here too.
                \block_playerhud\local\wizard::record_shortcode(
                    $runid,
                    $items[$key]['dropid'],
                    $items[$key]['cmid'],
                    $items[$key]['field']
                );
            }
        }

        return '';
    }
}
