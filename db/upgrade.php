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
 * Upgrade script for the PlayerHUD block.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade the block_playerhud.
 *
 * @param int $oldversion The version we are upgrading from.
 * @return bool Result.
 */
function xmldb_block_playerhud_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    // Past upgrade steps were merged into install.xml for the current baseline version.

    if ($oldversion < 2026052801) {
        // Remove guest default permission from block/playerhud:view.
        // The capability was never effective (guests are blocked earlier in get_content
        // and require_login), but the archetype declaration was misleading and prevented
        // the Permissions UI from working as expected when an admin restricted the role.
        $guestrole = $DB->get_record('role', ['shortname' => 'guest']);
        if ($guestrole) {
            unassign_capability('block/playerhud:view', $guestrole->id);
        }

        upgrade_block_savepoint(true, 2026052801, 'playerhud');
    }

    if ($oldversion < 2026052802) {
        // Add action_type and action_value columns to block_playerhud_items.
        // These columns support item powers: avatar_profile and deadline_extension.
        $table = new \xmldb_table('block_playerhud_items');

        $fieldtype = new \xmldb_field('action_type', XMLDB_TYPE_CHAR, '50', null, null, null, null);
        if (!$dbman->field_exists($table, $fieldtype)) {
            $dbman->add_field($table, $fieldtype);
        }

        $fieldvalue = new \xmldb_field('action_value', XMLDB_TYPE_TEXT, null, null, null, null, null);
        if (!$dbman->field_exists($table, $fieldvalue)) {
            $dbman->add_field($table, $fieldvalue);
        }

        upgrade_block_savepoint(true, 2026052802, 'playerhud');
    }

    if ($oldversion < 2026052903) {
        // Mark all existing PlayerCoin items with action_type = 'playercoin' so they can
        // be identified by field value rather than by the mutable display name.
        $DB->execute(
            "UPDATE {block_playerhud_items}
                SET action_type = 'playercoin'
              WHERE name = 'PlayerCoin'
                AND (action_type IS NULL OR action_type = '')"
        );

        upgrade_block_savepoint(true, 2026052903, 'playerhud');
    }

    if ($oldversion < 2026060101) {
        // Add emoji/URL fallback fields (one per tier) to block_playerhud_classes.
        // Mirrors the existing item->image field: accepts an emoji character or an absolute URL.
        $table = new \xmldb_table('block_playerhud_classes');

        for ($tier = 1; $tier <= 5; $tier++) {
            $field = new \xmldb_field(
                'emoji_tier' . $tier,
                XMLDB_TYPE_CHAR,
                '255',
                null,
                null,
                null,
                null
            );
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        upgrade_block_savepoint(true, 2026060101, 'playerhud');
    }

    if ($oldversion < 2026062303) {
        // Add the milestones bitmask to block_playerhud_user. Tracks one-time
        // celebration popups already shown (e.g. first PlayerCoin, first quest).
        $table = new \xmldb_table('block_playerhud_user');
        $field = new \xmldb_field(
            'milestones',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'last_shop_view'
        );

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_block_savepoint(true, 2026062303, 'playerhud');
    }

    if ($oldversion < 2026070101) {
        // The code-generation loop below is O(n) over every drop still missing a code, one
        // DB round-trip per row. A dev site with a handful of drops finishes instantly; a
        // production site with years of accumulated drops can take long enough to hit the
        // web server's max_execution_time mid-step, leaving this savepoint unreached. Extend
        // both the PHP time limit and the upgrade-page stall watchdog before starting.
        upgrade_set_timeout();

        // 1. Backfill any missing drop codes before enforcing NOTNULL + UNIQUE.
        // Sites installed before the code field existed may still hold NULL/empty values.
        $drops = $DB->get_records_select(
            'block_playerhud_drops',
            'code IS NULL OR code = :empty',
            ['empty' => '']
        );

        // Existing codes per blockinstanceid, loaded once so each collision check below is an
        // in-memory lookup instead of a record_exists() round-trip — a site with years of
        // accumulated drops previously paid at least 2 DB calls per row (more on any hash
        // collision) just to find a free code.
        $codesbyinstance = [];
        $existingcodes = $DB->get_records_sql(
            "SELECT id, blockinstanceid, code FROM {block_playerhud_drops} WHERE code IS NOT NULL AND code <> ''"
        );
        foreach ($existingcodes as $existing) {
            $codesbyinstance[$existing->blockinstanceid][$existing->code] = true;
        }

        foreach ($drops as $drop) {
            do {
                $code = strtoupper(random_string(6));
            } while (isset($codesbyinstance[$drop->blockinstanceid][$code]));

            $codesbyinstance[$drop->blockinstanceid][$code] = true;
            $DB->set_field('block_playerhud_drops', 'code', $code, ['id' => $drop->id]);
        }

        // Drops.code becomes mandatory and unique per block instance, so the shortcode
        // lookup in filter_playerhud can never be ambiguous. Both changes always land
        // together, so the index's presence alone guards the pair: a database (e.g.
        // PostgreSQL) refuses to alter a column's NOT NULL constraint while a unique index
        // still depends on it, which change_field_notnull() would hit if this step ever ran
        // again against a site whose schema already reached this state.
        $dropstable = new \xmldb_table('block_playerhud_drops');
        $codeindex = new \xmldb_index('blockinstance_code', XMLDB_INDEX_UNIQUE, ['blockinstanceid', 'code']);
        if (!$dbman->index_exists($dropstable, $codeindex)) {
            $codefield = new \xmldb_field('code', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
            $dbman->change_field_notnull($dropstable, $codefield);
            $dbman->add_index($dropstable, $codeindex);
        }

        // 2. Add the missing timecreated/timemodified audit fields.
        $tablenames = [
            'block_playerhud_rpg_progress',
            'block_playerhud_chapters',
            'block_playerhud_story_nodes',
            'block_playerhud_choices',
            'block_playerhud_trade_reqs',
            'block_playerhud_trade_rewards',
        ];
        foreach ($tablenames as $tablename) {
            $table = new \xmldb_table($tablename);
            foreach (['timecreated', 'timemodified'] as $fieldname) {
                $field = new \xmldb_field($fieldname, XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
                if (!$dbman->field_exists($table, $field)) {
                    $dbman->add_field($table, $field);
                    $DB->set_field_select($tablename, $fieldname, time(), '1=1');
                }
            }
        }

        // Trades already has timecreated; only timemodified is missing.
        $tradestable = new \xmldb_table('block_playerhud_trades');
        $timemodifiedfield = new \xmldb_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        if (!$dbman->field_exists($tradestable, $timemodifiedfield)) {
            $dbman->add_field($tradestable, $timemodifiedfield);
            $DB->set_field_select('block_playerhud_trades', 'timemodified', time(), '1=1');
        }

        // 3. Wizard rollback manifest: one row per generation run, one row per object it created.
        if (!$dbman->table_exists('block_playerhud_wizard_runs')) {
            $table = new \xmldb_table('block_playerhud_wizard_runs');
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
            $table->add_field('blockinstanceid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('modules', XMLDB_TYPE_TEXT, null, null, null, null, null);
            $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'running');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $dbman->create_table($table);
        }

        if (!$dbman->table_exists('block_playerhud_wizard_objects')) {
            $table = new \xmldb_table('block_playerhud_wizard_objects');
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
            $table->add_field('runid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('objecttable', XMLDB_TYPE_CHAR, '60', null, XMLDB_NOTNULL, null, null);
            $table->add_field('objectid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_index('runid', XMLDB_INDEX_NOTUNIQUE, ['runid']);
            $dbman->create_table($table);
        }

        upgrade_block_savepoint(true, 2026070101, 'playerhud');
    }

    if ($oldversion < 2026070201) {
        // Wizard shortcode manifest: lets rollback strip a drop shortcode back out of course
        // content (activity intro/content, or the news forum for PlayerCoin) instead of only
        // deleting the drop row and leaving the shortcode text orphaned.
        if (!$dbman->table_exists('block_playerhud_wizard_shortcodes')) {
            $table = new \xmldb_table('block_playerhud_wizard_shortcodes');
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
            $table->add_field('runid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('dropid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('field', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_index('runid', XMLDB_INDEX_NOTUNIQUE, ['runid']);
            $dbman->create_table($table);
        }

        upgrade_block_savepoint(true, 2026070201, 'playerhud');
    }

    if ($oldversion < 2026070901) {
        // Add xpawarded to block_playerhud_inventory: records the actual XP paid out for this
        // copy at grant time (0 for infinite drops, quest/trade item rewards, or a zero-XP
        // item), instead of always recomputing it later from the item's current (possibly
        // since-edited) xp value.
        $table = new \xmldb_table('block_playerhud_inventory');
        $field = new \xmldb_field(
            'xpawarded',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'timecreated'
        );

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Backfill rows that already existed when this column was added, using the same
        // formula the audit log used to recompute on the fly (current item xp, only when the
        // drop was finite or missing). This runs in the same atomic step as add_field(), before
        // any request can reach the new xpawarded-aware code, so every row seen here predates
        // the column and is safe to backfill unconditionally. This does not recover a row where
        // the item was edited after the historical grant — that number is unrecoverable without
        // forensic log reconstruction — but it preserves whatever accuracy already existed
        // instead of collapsing every pre-existing row to 0. A single correlated-subquery
        // UPDATE, same pattern as the quest_log backfill below (2026070903), instead of one
        // set_field() round-trip per matching row.
        $DB->execute(
            "UPDATE {block_playerhud_inventory}
                SET xpawarded = (
                    SELECT i.xp FROM {block_playerhud_items} i WHERE i.id = itemid
                )
              WHERE source IN ('map', 'teacher', 'revoked')
                AND itemid IN (SELECT id FROM {block_playerhud_items} WHERE xp > 0)
                AND COALESCE(
                    (SELECT d.maxusage FROM {block_playerhud_drops} d WHERE d.id = dropid), 1
                ) > 0"
        );

        upgrade_block_savepoint(true, 2026070901, 'playerhud');
    }

    if ($oldversion < 2026070902) {
        // Catch-up for sites that already passed 2026070901 before the backfill above existed
        // (this dev environment's own three containers). Unlike the block above, real requests
        // may already have written correct rows through the new xpawarded-aware code by the
        // time this runs — including legitimately-zero ones (an infinite drop, a zero-XP item).
        // Blindly reusing the "xpawarded = 0" condition here could overwrite those with a wrong
        // non-zero value if the item/drop was edited afterwards. So this step only touches rows
        // strictly older than the moment this site reached 2026070901, read from its own
        // upgrade_log — anything created at or after that moment was already written correctly
        // and must never be touched.
        $cutoff = $DB->get_field_sql(
            "SELECT MIN(timemodified) FROM {upgrade_log}
              WHERE plugin = 'block_playerhud' AND version = '2026070901'
                AND info = 'Upgrade savepoint reached'"
        );

        if ($cutoff) {
            // Single correlated-subquery UPDATE instead of one set_field() round-trip per
            // matching row, same pattern as the block above.
            $DB->execute(
                "UPDATE {block_playerhud_inventory}
                    SET xpawarded = (
                        SELECT i.xp FROM {block_playerhud_items} i WHERE i.id = itemid
                    )
                  WHERE source IN ('map', 'teacher', 'revoked')
                    AND xpawarded = 0
                    AND timecreated < :cutoff
                    AND itemid IN (SELECT id FROM {block_playerhud_items} WHERE xp > 0)
                    AND COALESCE(
                        (SELECT d.maxusage FROM {block_playerhud_drops} d WHERE d.id = dropid), 1
                    ) > 0",
                ['cutoff' => $cutoff]
            );
        }

        upgrade_block_savepoint(true, 2026070902, 'playerhud');
    }

    if ($oldversion < 2026070903) {
        // Add xpawarded to block_playerhud_quest_log: records the actual reward_xp paid out at
        // claim time, independent of the quest's current (possibly since-edited) reward_xp
        // value. Mirrors the same column already added to block_playerhud_inventory.
        $table = new \xmldb_table('block_playerhud_quest_log');
        $field = new \xmldb_field(
            'xpawarded',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'timecreated'
        );

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Backfill rows that already existed when this column was added, using the quest's
        // current reward_xp — the same value the audit log used to read on the fly. This runs
        // in the same atomic step as add_field(), before any request can reach the new
        // xpawarded-aware code, so (unlike the inventory backfill above) no site could already
        // hold a row written by that new code: this is the first time this column exists
        // anywhere, so every row seen here safely predates it.
        $DB->execute(
            "UPDATE {block_playerhud_quest_log}
                SET xpawarded = (
                    SELECT q.reward_xp FROM {block_playerhud_quests} q WHERE q.id = questid
                )
              WHERE questid IN (SELECT id FROM {block_playerhud_quests})"
        );

        upgrade_block_savepoint(true, 2026070903, 'playerhud');
    }

    if ($oldversion < 2026081800) {
        // Add value to block_playerhud_drops: quantity granted per collection, independent
        // of maxusage (how many times the drop can be collected). Default 1 preserves the
        // exact behaviour of every drop that already exists.
        $table = new \xmldb_table('block_playerhud_drops');
        $field = new \xmldb_field(
            'value',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '1',
            'maxusage'
        );

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Add reward_itemqty to block_playerhud_quests: quantity of reward_itemid granted on
        // claim. Default 1 preserves the exact behaviour of every quest that already exists.
        $table = new \xmldb_table('block_playerhud_quests');
        $field = new \xmldb_field(
            'reward_itemqty',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '1',
            'reward_itemid'
        );

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Create block_playerhud_stack: current owned quantity of an item per user, one row
        // per user+item. Alongside block_playerhud_stack_log below, this is the new storage
        // for every quantity granted/consumed from now on. block_playerhud_inventory is left
        // untouched — no data is migrated into these tables; existing quantity keeps being
        // read from it. See get_available_quantity() in classes/local/external_items.php.
        $table = new \xmldb_table('block_playerhud_stack');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('itemid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('qty', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('user_item', XMLDB_INDEX_UNIQUE, ['userid', 'itemid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Create block_playerhud_stack_log: append-only ledger, one row per grant/consume
        // action (not per unit) — feeds the audit history tab and, via dropid, the drop
        // pickup-limit/cooldown check (drop_guard::check_pickup_allowed()).
        $table = new \xmldb_table('block_playerhud_stack_log');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('itemid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('dropid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('delta', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('source', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('xpawarded', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('user_item_time', XMLDB_INDEX_NOTUNIQUE, ['userid', 'itemid', 'timecreated']);
        $table->add_index('drop_user', XMLDB_INDEX_NOTUNIQUE, ['dropid', 'userid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_block_savepoint(true, 2026081800, 'playerhud');
    }

    if ($oldversion < 2026092200) {
        // Flags a stack_log grant entry once a teacher revokes it, so the same grant can never
        // be revoked (and its XP deducted) a second time. Revocations recorded before this
        // step cannot be tied back to their grant reliably, so existing rows keep the default.
        $table = new \xmldb_table('block_playerhud_stack_log');
        $field = new \xmldb_field('timerevoked', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timecreated');

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_block_savepoint(true, 2026092200, 'playerhud');
    }

    if ($oldversion < 2026101400) {
        // Indexes for the columns the quest, shop, story and report pages filter on. The logs grow
        // with users x quests and users x trades across every course, and the content tables are
        // always read by blockinstanceid, so each page render used to scan them whole.
        $indexes = [
            'block_playerhud_items' => ['blockinstanceid' => ['blockinstanceid']],
            'block_playerhud_classes' => ['blockinstanceid' => ['blockinstanceid']],
            'block_playerhud_rpg_progress' => ['blockinstanceid_userid' => ['blockinstanceid', 'userid']],
            'block_playerhud_quests' => ['blockinstanceid' => ['blockinstanceid']],
            'block_playerhud_quest_log' => [
                'questid_userid' => ['questid', 'userid'],
                'userid' => ['userid'],
            ],
            'block_playerhud_chapters' => ['blockinstanceid' => ['blockinstanceid']],
            'block_playerhud_story_nodes' => ['chapterid' => ['chapterid']],
            'block_playerhud_choices' => ['nodeid' => ['nodeid']],
            'block_playerhud_trades' => ['blockinstanceid' => ['blockinstanceid']],
            'block_playerhud_trade_reqs' => ['tradeid' => ['tradeid']],
            'block_playerhud_trade_rewards' => ['tradeid' => ['tradeid']],
            'block_playerhud_trade_log' => [
                'userid_tradeid' => ['userid', 'tradeid'],
                'tradeid' => ['tradeid'],
            ],
            'block_playerhud_ai_logs' => ['blockinstanceid_timecreated' => ['blockinstanceid', 'timecreated']],
            'block_playerhud_wizard_runs' => ['blockinstanceid' => ['blockinstanceid']],
        ];

        foreach ($indexes as $tablename => $tableindexes) {
            $table = new \xmldb_table($tablename);
            foreach ($tableindexes as $name => $fields) {
                $index = new \xmldb_index($name, XMLDB_INDEX_NOTUNIQUE, $fields);
                if (!$dbman->index_exists($table, $index)) {
                    $dbman->add_index($table, $index);
                }
            }
        }

        upgrade_block_savepoint(true, 2026101400, 'playerhud');
    }

    if ($oldversion < 2026101500) {
        // Trades store their shortcode code: it used to be derived from the id, which a restore changes.
        $table = new \xmldb_table('block_playerhud_trades');
        $field = new \xmldb_field('code', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'onetime');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        block_playerhud_upgrade_backfill_trade_codes();
        $index = new \xmldb_index('blockinstance_code', XMLDB_INDEX_NOTUNIQUE, ['blockinstanceid', 'code']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        upgrade_block_savepoint(true, 2026101500, 'playerhud');
    }

    if ($oldversion < 2026112800) {
        // Versions 1.0.0 to 1.1.1 kept the AI keys in each instance's configdata. Nothing reads them since
        // 1.1.2, but they stayed in plain text and went into every course backup.
        block_playerhud_upgrade_strip_legacy_ai_keys();
        upgrade_block_savepoint(true, 2026112800, 'playerhud');
    }

    if ($oldversion < 2026112900) {
        // Seal the AI keys stored in plain text. Run from the command line on a site that has no encryption key
        // yet, this writes nothing (secret::can_encrypt()); the keys are then sealed the first time a page of the
        // site uses them.
        block_playerhud_upgrade_seal_ai_keys();
        upgrade_block_savepoint(true, 2026112900, 'playerhud');
    }

    if ($oldversion < 2026120500) {
        // The Privacy Provider finds a user's contexts by userid alone, and these tables only had indexes led by
        // blockinstanceid, so each request scanned them whole.
        $index = new \xmldb_index('userid', XMLDB_INDEX_NOTUNIQUE, ['userid']);
        $tables = [
            'block_playerhud_user', 'block_playerhud_rpg_progress', 'block_playerhud_ai_logs',
            'block_playerhud_wizard_runs',
        ];
        foreach ($tables as $tablename) {
            $table = new \xmldb_table($tablename);
            if (!$dbman->index_exists($table, $index)) {
                $dbman->add_index($table, $index);
            }
        }
        upgrade_block_savepoint(true, 2026120500, 'playerhud');
    }

    if ($oldversion < 2026121700) {
        // Editing or deleting an item reads and deletes the rows of these tables by itemid alone, and listing a game
        // joins them by itemid; their only indexes started with userid, dropid or blockinstanceid.
        $index = new \xmldb_index('itemid', XMLDB_INDEX_NOTUNIQUE, ['itemid']);
        $tables = [
            'block_playerhud_drops', 'block_playerhud_inventory', 'block_playerhud_stack', 'block_playerhud_stack_log',
            'block_playerhud_trade_reqs', 'block_playerhud_trade_rewards',
        ];
        foreach ($tables as $tablename) {
            $table = new \xmldb_table($tablename);
            if (!$dbman->index_exists($table, $index)) {
                $dbman->add_index($table, $index);
            }
        }
        upgrade_block_savepoint(true, 2026121700, 'playerhud');
    }

    if ($oldversion < 2026123100) {
        // The result of each finished wizard step, so asking for the same step again does not run it twice.
        $table = new \xmldb_table('block_playerhud_wizard_runs');
        $field = new \xmldb_field('stepresults', XMLDB_TYPE_TEXT, null, null, null, null, null, 'status');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_block_savepoint(true, 2026123100, 'playerhud');
    }

    return true;
}

// The functions below hold the work of single upgrade steps, frozen as it was in the version of that step. An
// upgrade step must not call the plugin's own classes: it runs against the schema of its version but with the
// newest code, so a later change to a class would silently change, or break, what an old step does on a site
// that skips versions. Change a step here only to fix it; give new behaviour a new step.

/**
 * Step 2026101500: gives every trade that has none the code its shortcodes already use.
 *
 * Each trade keeps the code an older filter_playerhud derived from its id. Two trades of one block that would
 * share it can only ever resolve to the lower id, so that one keeps it and the other gets a random one.
 *
 * @return int Number of trades given a code.
 */
function block_playerhud_upgrade_backfill_trade_codes(): int {
    global $DB;

    $used = [];
    $table = 'block_playerhud_trades';
    $hascode = 'code IS NOT NULL AND ' . $DB->sql_isnotempty($table, 'code', true, false);
    foreach ($DB->get_records_select($table, $hascode, null, '', 'id, blockinstanceid, code') as $trade) {
        $used[$trade->blockinstanceid][$trade->code] = true;
    }

    $count = 0;
    $nocode = '(code IS NULL OR ' . $DB->sql_isempty($table, 'code', true, false) . ')';
    $rs = $DB->get_recordset_select($table, $nocode, null, 'id', 'id, blockinstanceid, timecreated');
    foreach ($rs as $trade) {
        // The concatenation mirrors the old filter exactly, a null timecreated included.
        $code = strtoupper(substr(md5($trade->id . '_' . $trade->timecreated), 0, 6));
        while (isset($used[$trade->blockinstanceid][$code])) {
            $code = strtoupper(random_string(6));
        }
        $used[$trade->blockinstanceid][$code] = true;
        $DB->set_field($table, 'code', $code, ['id' => $trade->id]);
        $count++;
    }
    $rs->close();

    return $count;
}

/**
 * Step 2026112800: removes the AI keys versions 1.0.0 to 1.1.1 kept in each instance's configdata.
 *
 * The configuration is decoded and encoded the way block_base does, and only the instances that held a key are
 * written. The values are not moved anywhere: there is no telling whose key it was.
 *
 * @return int The number of instances that held a legacy key.
 */
function block_playerhud_upgrade_strip_legacy_ai_keys(): int {
    global $DB;

    $changed = 0;
    $instances = $DB->get_records('block_instances', ['blockname' => 'playerhud'], '', 'id, configdata');
    foreach ($instances as $instance) {
        if (empty($instance->configdata)) {
            continue;
        }
        $config = unserialize_object(base64_decode($instance->configdata));
        if (!is_object($config)) {
            continue;
        }
        $found = false;
        foreach (['apikey_gemini', 'apikey_groq'] as $field) {
            if (property_exists($config, $field)) {
                unset($config->$field);
                $found = true;
            }
        }
        if (!$found) {
            continue;
        }
        // One write per instance that held a key; the others are left alone.
        $DB->update_record('block_instances', (object) [
            'id' => $instance->id,
            'configdata' => base64_encode(serialize($config)),
            'timemodified' => time(),
        ]);
        $changed++;
    }

    return $changed;
}

/**
 * Step 2026112900: seals every AI key still stored in plain text, site keys and personal keys.
 *
 * Writes nothing when this process may not encrypt: a command line run as root on a site with no encryption key
 * yet would create a key file the web server cannot read. The keys are then sealed the first time a page uses
 * them. A value is only replaced once its sealed form decrypts back to it. The endpoint and model stay as they are.
 *
 * @return int How many values were sealed.
 */
function block_playerhud_upgrade_seal_ai_keys(): int {
    global $CFG, $DB;

    $count = 0;
    $cli = defined('CLI_SCRIPT') && CLI_SCRIPT;
    if (!\core\encryption::key_exists() && (!empty($CFG->nokeygeneration) || $cli)) {
        return $count;
    }

    foreach (['apikey_gemini', 'apikey_groq', 'apikey_openai'] as $setting) {
        $stored = (string) get_config('block_playerhud', $setting);
        $sealed = block_playerhud_upgrade_seal_v1($stored);
        if ($sealed !== $stored) {
            set_config($setting, $sealed, 'block_playerhud');
            $count++;
        }
    }

    $names = ['block_playerhud_gemini_key', 'block_playerhud_groq_key', 'block_playerhud_openai_key'];
    [$insql, $params] = $DB->get_in_or_equal($names, SQL_PARAMS_NAMED);
    $params['marker'] = $DB->sql_like_escape('enc:v1:') . '%';
    $rows = $DB->get_records_select(
        'user_preferences',
        "name $insql AND value <> '' AND " . $DB->sql_like('value', ':marker', true, true, true),
        $params,
        '',
        'id, userid, name, value'
    );
    // One write per value: each needs its own ciphertext, and set_user_preference() also tells the user's
    // sessions that their preferences changed.
    foreach ($rows as $row) {
        $sealed = block_playerhud_upgrade_seal_v1((string) $row->value);
        if ($sealed !== $row->value) {
            set_user_preference($row->name, $sealed, (int) $row->userid);
            $count++;
        }
    }

    return $count;
}

/**
 * Seals a value in the enc:v1: format, for the 2026112900 step.
 *
 * Returns the value unchanged when it is empty, already sealed, or cannot be sealed and decrypted back.
 *
 * @param string $value The stored value.
 * @return string The value to store.
 */
function block_playerhud_upgrade_seal_v1(string $value): string {
    if ($value === '' || str_starts_with($value, 'enc:v1:')) {
        return $value;
    }
    try {
        $encrypted = \core\encryption::encrypt($value);
        return \core\encryption::decrypt($encrypted) === $value ? 'enc:v1:' . $encrypted : $value;
    } catch (\Throwable $e) {
        return $value;
    }
}
