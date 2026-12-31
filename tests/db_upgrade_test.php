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

use advanced_testcase;
use block_playerhud\local\secret;

/**
 * Unit tests for the block_playerhud upgrade steps that carry real data-migration logic,
 * as opposed to plain schema DDL (which install.xml already exercises on every test run).
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers ::xmldb_block_playerhud_upgrade
 * @covers ::block_playerhud_upgrade_backfill_trade_codes
 * @covers ::block_playerhud_upgrade_strip_legacy_ai_keys
 * @covers ::block_playerhud_upgrade_seal_ai_keys
 * @covers ::block_playerhud_upgrade_seal_v1
 */
final class db_upgrade_test extends advanced_testcase {
    /** @var int Block instance ID. */
    protected int $instanceid;

    /**
     * Resets the test environment and pulls in the upgrade function for direct calls.
     */
    protected function setUp(): void {
        global $CFG, $DB;

        parent::setUp();
        $this->resetAfterTest();
        // The savepoint helper lives in upgradelib.php, only autoloaded by the real upgrade
        // runner — calling the upgrade function directly in a test needs it pulled in by hand.
        require_once($CFG->libdir . '/upgradelib.php');
        require_once(__DIR__ . '/../db/upgrade.php');

        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);
        $this->instanceid = (int) $DB->insert_record('block_instances', (object) [
            'blockname'         => 'playerhud',
            'parentcontextid'   => $coursecontext->id,
            'showinsubcontexts' => 0,
            'pagetypepattern'   => 'course-view-*',
            'defaultregion'     => 'side-pre',
            'defaultweight'     => 0,
            'configdata'        => base64_encode(serialize(new \stdClass())),
            'timecreated'       => time(),
            'timemodified'      => time(),
        ]);
    }

    /**
     * Inserts a minimal item record and returns its ID.
     *
     * @param string $name Item name.
     * @param array $overrides Field overrides merged on top of sane defaults.
     * @return int The new item ID.
     */
    private function create_item(string $name, array $overrides = []): int {
        global $DB;
        return (int) $DB->insert_record('block_playerhud_items', (object) array_merge([
            'blockinstanceid' => $this->instanceid,
            'name'            => $name,
            'xp'              => 0,
            'enabled'         => 1,
            'secret'          => 0,
            'tradable'        => 1,
            'action_type'     => '',
            'timecreated'     => time(),
            'timemodified'    => time(),
        ], $overrides));
    }

    /**
     * Lowers the plugin's own recorded version, exactly as it would be on a real site
     * partway through an upgrade, so the call below is a genuine step forward instead of a
     * no-op "downgrade" — upgrade_plugin_savepoint() refuses anything else.
     *
     * @param int $version Version to record as the plugin's current one.
     */
    private function set_current_version(int $version): void {
        set_config('version', $version, 'block_playerhud');
    }

    /**
     * A pre-existing item literally named 'PlayerCoin' with no action_type yet is tagged
     * 'playercoin', so it can be identified by field value rather than by its mutable name.
     */
    public function test_upgrade_tags_existing_playercoin_items(): void {
        global $DB;

        $itemid = $this->create_item('PlayerCoin');

        $this->set_current_version(2026052802);
        xmldb_block_playerhud_upgrade(2026052802);

        $this->assertSame('playercoin', $DB->get_field('block_playerhud_items', 'action_type', ['id' => $itemid]));
    }

    /**
     * An item that merely happens to share the name but already has some other action_type
     * (or any other item name entirely) is left untouched by the PlayerCoin backfill.
     */
    public function test_upgrade_does_not_tag_unrelated_items(): void {
        global $DB;

        $regularitem = $this->create_item('Wooden Sword');
        $alreadytagged = $this->create_item('PlayerCoin', ['action_type' => 'avatar_profile']);

        $this->set_current_version(2026052802);
        xmldb_block_playerhud_upgrade(2026052802);

        $this->assertSame('', $DB->get_field('block_playerhud_items', 'action_type', ['id' => $regularitem]));
        $this->assertSame(
            'avatar_profile',
            $DB->get_field('block_playerhud_items', 'action_type', ['id' => $alreadytagged])
        );
    }

    /**
     * A pre-existing inventory row from a source that pays real XP (map/teacher/revoked),
     * for an item worth XP and with no drop attached, is backfilled with the item's current
     * XP — the same formula the audit log used to recompute on the fly.
     */
    public function test_upgrade_backfills_inventory_xpawarded_for_a_paid_source(): void {
        global $DB;

        $itemid = $this->create_item('Rare Sword', ['xp' => 50]);
        $inventoryid = $DB->insert_record('block_playerhud_inventory', (object) [
            'userid' => 2, 'itemid' => $itemid, 'dropid' => 0,
            'source' => 'map', 'timecreated' => time(),
        ]);

        $this->set_current_version(2026070802);
        xmldb_block_playerhud_upgrade(2026070802);

        $this->assertEquals(50, $DB->get_field('block_playerhud_inventory', 'xpawarded', ['id' => $inventoryid]));
    }

    /**
     * A row from the 'drop' source (a normal collectible pickup, where xpawarded is already
     * written correctly at grant time) is never touched by this backfill — only the sources
     * that predate xpawarded's own introduction are.
     */
    public function test_upgrade_does_not_backfill_a_drop_sourced_row(): void {
        global $DB;

        $itemid = $this->create_item('Common Gem', ['xp' => 20]);
        $inventoryid = $DB->insert_record('block_playerhud_inventory', (object) [
            'userid' => 2, 'itemid' => $itemid, 'dropid' => 0,
            'source' => 'drop', 'timecreated' => time(),
        ]);

        $this->set_current_version(2026070802);
        xmldb_block_playerhud_upgrade(2026070802);

        $this->assertEquals(0, $DB->get_field('block_playerhud_inventory', 'xpawarded', ['id' => $inventoryid]));
    }

    /**
     * A row collected from an infinite drop (maxusage = 0) legitimately paid zero XP at grant
     * time (the game's anti-farm rule), so the backfill must not overwrite it with the item's
     * current XP value.
     */
    public function test_upgrade_does_not_backfill_a_row_from_an_infinite_drop(): void {
        global $DB;

        $itemid = $this->create_item('Daily Potion', ['xp' => 10]);
        $dropid = $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $this->instanceid, 'itemid' => $itemid, 'name' => 'Infinite Drop',
            'maxusage' => 0, 'respawntime' => 0, 'code' => 'ABCDEF',
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $inventoryid = $DB->insert_record('block_playerhud_inventory', (object) [
            'userid' => 2, 'itemid' => $itemid, 'dropid' => $dropid,
            'source' => 'map', 'timecreated' => time(),
        ]);

        $this->set_current_version(2026070802);
        xmldb_block_playerhud_upgrade(2026070802);

        $this->assertEquals(0, $DB->get_field('block_playerhud_inventory', 'xpawarded', ['id' => $inventoryid]));
    }

    /**
     * A pre-existing quest_log claim is backfilled with the quest's reward_xp at the moment
     * this step runs — the only value available for a claim that predates xpawarded.
     */
    public function test_upgrade_backfills_quest_log_xpawarded(): void {
        global $DB;

        $questid = $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Quest', 'description' => '',
            'type' => 1, 'requirement' => '1', 'req_itemid' => 0, 'reward_xp' => 25,
            'reward_itemid' => 0, 'required_class_id' => '0', 'image_todo' => '📋',
            'image_done' => '🏅', 'enabled' => 1, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $logid = $DB->insert_record('block_playerhud_quest_log', (object) [
            'questid' => $questid, 'userid' => 2, 'timecreated' => time(),
        ]);

        $this->set_current_version(2026070902);
        xmldb_block_playerhud_upgrade(2026070902);

        $this->assertEquals(25, $DB->get_field('block_playerhud_quest_log', 'xpawarded', ['id' => $logid]));
    }

    /**
     * Regression test for the N+1 performance finding: the code-backfill step must still
     * assign a unique, non-empty code to a drop that lacks one, and that code must not
     * collide with a code the instance already holds — the schema's own unique index
     * (blockinstanceid, code) means a second pre-existing empty-code row cannot even be
     * inserted as a fixture here to test collision between two backfilled codes directly, but
     * the code path is identical for both cases (checked against the same in-memory set).
     */
    public function test_upgrade_backfills_a_unique_drop_code(): void {
        global $DB;

        $itemid = $this->create_item('Chest');
        $existingcode = 'AAAAAA';
        $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $this->instanceid, 'itemid' => $itemid, 'name' => 'Has code',
            'maxusage' => 1, 'respawntime' => 0, 'code' => $existingcode,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $needscodeid = $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $this->instanceid, 'itemid' => $itemid, 'name' => 'Needs code',
            'maxusage' => 1, 'respawntime' => 0, 'code' => '',
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        $this->set_current_version(2026062303);
        xmldb_block_playerhud_upgrade(2026062303);

        $code = $DB->get_field('block_playerhud_drops', 'code', ['id' => $needscodeid]);

        $this->assertNotEmpty($code);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{6}$/', $code);
        $this->assertNotEquals($existingcode, $code, 'A backfilled code must not collide with a pre-existing one.');
    }

    /**
     * Trades get the code their shortcodes already use; a code already taken in the block is not reused.
     */
    public function test_upgrade_backfills_trade_codes(): void {
        global $DB;

        $trade = fn(array $f) => (int) $DB->insert_record('block_playerhud_trades', (object) ($f + [
            'blockinstanceid' => $this->instanceid, 'name' => 'Trade', 'groupid' => 0, 'centralized' => 1,
            'onetime' => 0, 'timecreated' => 1700000000,
        ]));
        $plain = $trade([]);
        $clash = $trade([]);
        // A trade already holding the code $clash would derive keeps it: its shortcodes win.
        $owner = $trade(['code' => utils::legacy_trade_code($clash, 1700000000)]);

        $this->set_current_version(2026101400);
        xmldb_block_playerhud_upgrade(2026101400);

        $codeof = fn(int $id) => $DB->get_field('block_playerhud_trades', 'code', ['id' => $id]);
        $this->assertSame(utils::legacy_trade_code($plain, 1700000000), $codeof($plain));
        $this->assertSame(utils::legacy_trade_code($clash, 1700000000), $codeof($owner));
        $clashcode = $codeof($clash);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{6}$/', $clashcode);
        $this->assertNotSame(utils::legacy_trade_code($clash, 1700000000), $clashcode);

        $this->assertSame(0, block_playerhud_upgrade_backfill_trade_codes(), 'A second run must find nothing to fill.');
    }

    /**
     * This step carries no migration logic (unlike every other step in this file) — it is
     * plain schema DDL, covered thoroughly by moodle-check-schema against a real database.
     * The PHPUnit test environment always installs from the current install.xml, so the
     * columns/tables this step adds already exist before the upgrade function is even
     * called — asserting their presence alone would pass just as well with a broken or
     * missing upgrade step. The pre-upgrade state is forced here by dropping them first, so
     * the assertions below can only pass if xmldb_block_playerhud_upgrade()'s own
     * add_field()/create_table() calls actually ran.
     */
    public function test_upgrade_adds_quantity_schema(): void {
        global $DB;

        $dbman = $DB->get_manager();
        $dbman->drop_table(new \xmldb_table('block_playerhud_stack_log'));
        $dbman->drop_table(new \xmldb_table('block_playerhud_stack'));
        $dbman->drop_field(new \xmldb_table('block_playerhud_quests'), new \xmldb_field('reward_itemqty'));
        $dbman->drop_field(new \xmldb_table('block_playerhud_drops'), new \xmldb_field('value'));

        $this->set_current_version(2026070903);
        xmldb_block_playerhud_upgrade(2026070903);

        $this->assertTrue($dbman->table_exists('block_playerhud_stack'));
        $this->assertTrue($dbman->table_exists('block_playerhud_stack_log'));
        $this->assertTrue($dbman->field_exists(
            new \xmldb_table('block_playerhud_drops'),
            new \xmldb_field('value')
        ));
        $this->assertTrue($dbman->field_exists(
            new \xmldb_table('block_playerhud_quests'),
            new \xmldb_field('reward_itemqty')
        ));
    }

    /**
     * The 2026092200 step adds stack_log.timerevoked. As in the test above, the column is
     * dropped first so the assertion can only pass if the upgrade step itself added it back,
     * and an existing ledger row must come out with the "never revoked" default.
     */
    public function test_upgrade_adds_stack_log_timerevoked(): void {
        global $DB;

        $dbman = $DB->get_manager();
        $table = new \xmldb_table('block_playerhud_stack_log');
        $field = new \xmldb_field('timerevoked');
        $dbman->drop_field($table, $field);
        $logid = $DB->insert_record('block_playerhud_stack_log', (object) [
            'userid'      => 2,
            'itemid'      => $this->create_item('Gem'),
            'dropid'      => 0,
            'delta'       => 1,
            'source'      => 'teacher',
            'xpawarded'   => 10,
            'timecreated' => time(),
        ]);

        $this->set_current_version(2026091700);
        xmldb_block_playerhud_upgrade(2026091700);

        $this->assertTrue($dbman->field_exists($table, $field));
        $this->assertSame(0, (int) $DB->get_field('block_playerhud_stack_log', 'timerevoked', ['id' => $logid]));
    }

    /**
     * Every index the install declares exists on a fresh install, and the upgrade step creates the
     * ones a site installed before them is missing, without failing when run again.
     */
    public function test_upgrade_adds_the_indexes_of_the_filtered_columns(): void {
        global $DB;

        $dbman = $DB->get_manager();
        $declared = $this->declared_indexes();
        $this->assertNotEmpty($declared);
        foreach ($declared as [$tablename, $name, $fields]) {
            $this->assertTrue(
                $dbman->index_exists(new \xmldb_table($tablename), new \xmldb_index($name, XMLDB_INDEX_NOTUNIQUE, $fields)),
                "{$tablename}.{$name} is missing after install."
            );
        }

        // A site from before the step: drop the indexes the step adds, then run it.
        $added = array_filter($declared, fn(array $i): bool => !in_array($i[0], [
            'block_playerhud_user', 'block_playerhud_drops', 'block_playerhud_inventory', 'block_playerhud_stack',
            'block_playerhud_stack_log', 'block_playerhud_wizard_objects', 'block_playerhud_wizard_shortcodes',
        ], true));
        foreach ($added as [$tablename, $name, $fields]) {
            $dbman->drop_index(new \xmldb_table($tablename), new \xmldb_index($name, XMLDB_INDEX_NOTUNIQUE, $fields));
        }

        $this->set_current_version(2026101200);
        xmldb_block_playerhud_upgrade(2026101200);

        foreach ($added as [$tablename, $name, $fields]) {
            $this->assertTrue(
                $dbman->index_exists(new \xmldb_table($tablename), new \xmldb_index($name, XMLDB_INDEX_NOTUNIQUE, $fields)),
                "{$tablename}.{$name} was not recreated by the upgrade."
            );
        }

        $this->set_current_version(2026101200);
        xmldb_block_playerhud_upgrade(2026101200);
    }

    /**
     * The tables the Privacy Provider reads by user alone get an index led by userid on install, and
     * the 2026120500 step adds it to a site installed before, without failing when run again: their
     * only indexes started with blockinstanceid, so get_contexts_for_userid() scanned each table.
     */
    public function test_upgrade_adds_the_userid_indexes_the_privacy_provider_needs(): void {
        global $DB;

        $dbman = $DB->get_manager();
        $tables = [
            'block_playerhud_user', 'block_playerhud_rpg_progress', 'block_playerhud_ai_logs',
            'block_playerhud_wizard_runs',
        ];
        $index = new \xmldb_index('userid', XMLDB_INDEX_NOTUNIQUE, ['userid']);
        foreach ($tables as $tablename) {
            $this->assertTrue($dbman->index_exists(new \xmldb_table($tablename), $index), "{$tablename} after install.");
            $dbman->drop_index(new \xmldb_table($tablename), $index);
        }

        $this->set_current_version(2026113000);
        xmldb_block_playerhud_upgrade(2026113000);

        foreach ($tables as $tablename) {
            $this->assertTrue($dbman->index_exists(new \xmldb_table($tablename), $index), "{$tablename} after upgrade.");
        }

        $this->set_current_version(2026113000);
        xmldb_block_playerhud_upgrade(2026113000);
    }

    /**
     * The tables read and deleted by item alone get an index on itemid on install, and the 2026121700 step adds it
     * to a site installed before, without failing when run again.
     */
    public function test_upgrade_adds_the_itemid_indexes(): void {
        global $DB;

        $dbman = $DB->get_manager();
        $tables = [
            'block_playerhud_drops', 'block_playerhud_inventory', 'block_playerhud_stack', 'block_playerhud_stack_log',
            'block_playerhud_trade_reqs', 'block_playerhud_trade_rewards',
        ];
        $index = new \xmldb_index('itemid', XMLDB_INDEX_NOTUNIQUE, ['itemid']);
        foreach ($tables as $tablename) {
            $this->assertTrue($dbman->index_exists(new \xmldb_table($tablename), $index), "{$tablename} after install.");
            $dbman->drop_index(new \xmldb_table($tablename), $index);
        }

        $this->set_current_version(2026121000);
        xmldb_block_playerhud_upgrade(2026121000);

        foreach ($tables as $tablename) {
            $this->assertTrue($dbman->index_exists(new \xmldb_table($tablename), $index), "{$tablename} after upgrade.");
        }

        $this->set_current_version(2026121000);
        xmldb_block_playerhud_upgrade(2026121000);
    }

    /**
     * The non-unique indexes install.xml declares.
     *
     * @return array[] Table name, index name and fields of each.
     */
    private function declared_indexes(): array {
        $xml = simplexml_load_file(__DIR__ . '/../db/install.xml');
        $declared = [];
        foreach ($xml->TABLES->TABLE as $table) {
            foreach ($table->INDEXES->INDEX ?? [] as $index) {
                if ((string) $index['UNIQUE'] === 'false') {
                    $declared[] = [
                        (string) $table['NAME'], (string) $index['NAME'],
                        array_map('trim', explode(',', (string) $index['FIELDS'])),
                    ];
                }
            }
        }
        return $declared;
    }

    /**
     * The 2026112800 step clears the AI keys that versions 1.0.0 to 1.1.1 kept in the block
     * configuration, through the real upgrade function, and keeps every other setting.
     */
    public function test_upgrade_clears_the_legacy_ai_keys_from_the_block_configuration(): void {
        global $DB;

        $DB->set_field('block_instances', 'configdata', base64_encode(serialize((object) [
            'enable_items' => 1,
            'apikey_gemini' => 'legacy-gemini',
            'apikey_groq' => 'legacy-groq',
        ])), ['id' => $this->instanceid]);

        $this->set_current_version(2026111900);
        xmldb_block_playerhud_upgrade(2026111900);

        $configdata = $DB->get_field('block_instances', 'configdata', ['id' => $this->instanceid]);
        $this->assertSame(['enable_items' => 1], (array) unserialize_object(base64_decode($configdata)));
    }

    /**
     * The 2026112900 step seals the site and personal AI keys stored in plain text, through the real upgrade
     * function, and running it again changes nothing.
     */
    public function test_upgrade_seals_the_stored_ai_keys(): void {
        global $DB;

        if (!\core\encryption::key_exists()) {
            \core\encryption::create_key();
        }
        $user = $this->getDataGenerator()->create_user();
        set_config('apikey_gemini', 'site-gemini', 'block_playerhud');
        set_user_preference('block_playerhud_groq_key', 'user-groq', $user->id);

        $this->set_current_version(2026112801);
        xmldb_block_playerhud_upgrade(2026112801);

        $site = get_config('block_playerhud', 'apikey_gemini');
        $personal = $DB->get_field('user_preferences', 'value', ['userid' => $user->id, 'name' => 'block_playerhud_groq_key']);
        $this->assertStringStartsWith(secret::MARKER, $site);
        $this->assertSame('site-gemini', secret::open($site));
        $this->assertSame('user-groq', secret::open($personal));

        $this->set_current_version(2026112801);
        xmldb_block_playerhud_upgrade(2026112801);
        $this->assertSame($site, get_config('block_playerhud', 'apikey_gemini'));
    }

    /**
     * Run from the command line on a site with no encryption key, the step writes nothing and creates no key
     * file: the keys wait for the first use on a page of the site.
     */
    public function test_upgrade_without_an_encryption_key_writes_nothing(): void {
        global $CFG;

        $CFG->secretdataroot = make_request_directory();
        set_config('apikey_gemini', 'site-gemini', 'block_playerhud');

        $this->set_current_version(2026112801);
        xmldb_block_playerhud_upgrade(2026112801);

        $this->assertSame('site-gemini', get_config('block_playerhud', 'apikey_gemini'));
        $this->assertSame([], array_diff(scandir($CFG->secretdataroot), ['.', '..']));
    }

    /**
     * Inserts a block instance with the given configuration, as versions 1.0.0 to 1.1.1 left it.
     *
     * @param array $config Configuration fields.
     * @param string $blockname The block name.
     * @return int The new instance ID.
     */
    private function legacy_instance(array $config, string $blockname = 'playerhud'): int {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        return (int) $DB->insert_record('block_instances', (object) [
            'blockname' => $blockname,
            'parentcontextid' => \context_course::instance($course->id)->id,
            'showinsubcontexts' => 0,
            'pagetypepattern' => 'course-view-*',
            'defaultregion' => 'side-pre',
            'defaultweight' => 0,
            'configdata' => base64_encode(serialize((object) $config)),
            'timecreated' => 1000,
            'timemodified' => 1000,
        ]);
    }

    /**
     * Reads back an instance's configuration.
     *
     * @param int $instanceid The block instance.
     * @return array The configuration fields.
     */
    private function legacy_config_of(int $instanceid): array {
        global $DB;

        $configdata = $DB->get_field('block_instances', 'configdata', ['id' => $instanceid]);
        return (array) unserialize_object(base64_decode($configdata));
    }

    /**
     * Reads a preference straight from the database, past every cache.
     *
     * @param int $userid The user.
     * @param string $name The preference.
     * @return string The stored value, '' when absent.
     */
    private function stored_preference(int $userid, string $name): string {
        global $DB;

        return (string) $DB->get_field('user_preferences', 'value', ['userid' => $userid, 'name' => $name]);
    }

    /**
     * The legacy keys go, every other setting stays, and instances without a key are not written.
     */
    public function test_strip_legacy_ai_keys_removes_only_the_legacy_keys(): void {
        global $DB;

        $legacy = $this->legacy_instance(['enable_items' => 1, 'apikey_gemini' => 'g', 'apikey_groq' => 'q']);
        $onlygroq = $this->legacy_instance(['apikey_groq' => 'q', 'max_levels' => 20]);
        $clean = $this->legacy_instance(['enable_items' => 1]);
        $otherblock = $this->legacy_instance(['apikey_gemini' => 'not ours'], 'html');

        $this->assertSame(2, block_playerhud_upgrade_strip_legacy_ai_keys());

        $this->assertSame(['enable_items' => 1], $this->legacy_config_of($legacy));
        $this->assertSame(['max_levels' => 20], $this->legacy_config_of($onlygroq));
        $this->assertSame(['enable_items' => 1], $this->legacy_config_of($clean));
        $this->assertEquals(1000, $DB->get_field('block_instances', 'timemodified', ['id' => $clean]));
        $this->assertSame(['apikey_gemini' => 'not ours'], $this->legacy_config_of($otherblock));
    }

    /**
     * Running it again changes nothing.
     */
    public function test_strip_legacy_ai_keys_is_idempotent(): void {

        $legacy = $this->legacy_instance(['enable_items' => 1, 'apikey_gemini' => 'g']);
        block_playerhud_upgrade_strip_legacy_ai_keys();

        $this->assertSame(0, block_playerhud_upgrade_strip_legacy_ai_keys());
        $this->assertSame(['enable_items' => 1], $this->legacy_config_of($legacy));
    }

    /**
     * The migration seals every plain key, site and personal, counts them and repeats as a no-op. The
     * endpoint, the model, other PlayerHUD preferences and the AI Hub's preferences are left alone.
     */
    public function test_seal_ai_keys(): void {
        if (!\core\encryption::key_exists()) {
            \core\encryption::create_key();
        }
        $user = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        set_config('apikey_gemini', 'site-gemini', 'block_playerhud');
        set_config('apikey_groq', '', 'block_playerhud');
        set_user_preference('block_playerhud_gemini_key', 'user-gemini', $user->id);
        set_user_preference('block_playerhud_openai_key', 'other-openai', $other->id);
        set_user_preference('block_playerhud_groq_key', secret::MARKER . 'sodium:broken', $other->id);
        set_user_preference('block_playerhud_openai_url', 'https://example.com/v1', $user->id);
        set_user_preference('block_playerhud_openai_model', 'model-x', $user->id);
        set_user_preference('block_playerhud_celebration', 'levelup', $user->id);
        set_user_preference('local_aihub_gemini_key', 'not-ours', $user->id);

        $this->assertSame(3, block_playerhud_upgrade_seal_ai_keys());
        $this->assertSame(0, block_playerhud_upgrade_seal_ai_keys());

        $this->assertSame('site-gemini', secret::open(get_config('block_playerhud', 'apikey_gemini')));
        $this->assertSame('', get_config('block_playerhud', 'apikey_groq'));
        $this->assertSame('user-gemini', secret::open($this->stored_preference((int) $user->id, 'block_playerhud_gemini_key')));
        $this->assertSame('other-openai', secret::open($this->stored_preference((int) $other->id, 'block_playerhud_openai_key')));
        $this->assertSame(secret::MARKER . 'sodium:broken', $this->stored_preference((int) $other->id, 'block_playerhud_groq_key'));
        $this->assertSame('https://example.com/v1', $this->stored_preference((int) $user->id, 'block_playerhud_openai_url'));
        $this->assertSame('model-x', $this->stored_preference((int) $user->id, 'block_playerhud_openai_model'));
        $this->assertSame('levelup', $this->stored_preference((int) $user->id, 'block_playerhud_celebration'));
        $this->assertSame('not-ours', $this->stored_preference((int) $user->id, 'local_aihub_gemini_key'));
    }

    /**
     * On a command line with no encryption key, the migration writes nothing.
     */
    public function test_seal_ai_keys_without_an_encryption_key_writes_nothing(): void {
        global $CFG;

        $user = $this->getDataGenerator()->create_user();
        set_config('apikey_gemini', 'site-gemini', 'block_playerhud');
        set_user_preference('block_playerhud_gemini_key', 'user-gemini', $user->id);
        $CFG->secretdataroot = make_request_directory();

        $this->assertSame(0, block_playerhud_upgrade_seal_ai_keys());
        $this->assertSame('site-gemini', get_config('block_playerhud', 'apikey_gemini'));
        $this->assertSame('user-gemini', $this->stored_preference((int) $user->id, 'block_playerhud_gemini_key'));
    }

    /**
     * A site from before the 2026123100 step gets the column with the results of the wizard steps, and its runs
     * stay as they were. Running the step again does not fail.
     */
    public function test_upgrade_adds_the_step_results_of_the_wizard_runs(): void {
        global $DB;

        $dbman = $DB->get_manager();
        $table = new \xmldb_table('block_playerhud_wizard_runs');
        $dbman->drop_field($table, new \xmldb_field('stepresults'));
        $runid = \block_playerhud\local\wizard::start_run(1, 2, ['items']);

        for ($i = 0; $i < 2; $i++) {
            $this->set_current_version(2026123003);
            xmldb_block_playerhud_upgrade(2026123003);
            $this->assertTrue($dbman->field_exists($table, new \xmldb_field('stepresults')));
        }
        $this->assertNull(\block_playerhud\local\wizard::get_step_result($runid, 'items'));
        $this->assertSame('running', $DB->get_field('block_playerhud_wizard_runs', 'status', ['id' => $runid]));
    }
}
