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
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use block_playerhud\privacy\provider;

/**
 * Privacy API tests for the PlayerHUD block.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\privacy\provider
 */
final class privacy_provider_test extends advanced_testcase {
    /** @var int Dummy block instance ID. */
    protected $instanceid;

    /** @var \context_block Block context. */
    protected $context;

    /** @var int Shared item ID for the block instance. */
    protected $itemid;

    /** @var int Shared quest ID for the block instance. */
    protected $questid;

    /** @var int Shared trade ID for the block instance. */
    protected $tradeid;

    /**
     * Set up the environment.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);

        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);

        $bi = new \stdClass();
        $bi->blockname = 'playerhud';
        $bi->parentcontextid = $coursecontext->id;
        $bi->showinsubcontexts = 0;
        $bi->pagetypepattern = 'course-view-*';
        $bi->defaultregion = 'side-pre';
        $bi->defaultweight = 0;
        $bi->configdata = base64_encode(serialize(new \stdClass()));
        $bi->timecreated = time();
        $bi->timemodified = time();
        $this->instanceid = $DB->insert_record('block_instances', $bi);
        $this->context = \context_block::instance($this->instanceid);
    }

    /**
     * Create the shared content (item, quest, trade) for the block instance once.
     */
    protected function ensure_content(): void {
        global $DB;

        if (!empty($this->itemid)) {
            return;
        }

        $this->itemid = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid,
            'name' => 'Sword of Privacy',
            'xp' => 100,
            'enabled' => 1,
            'secret' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $this->questid = $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid' => $this->instanceid,
            'name' => 'Privacy Quest',
            'description' => '',
            'type' => 1,
            'requirement' => '1',
            'req_itemid' => 0,
            'reward_xp' => 10,
            'reward_itemid' => 0,
            'required_class_id' => '0',
            'image_todo' => '📋',
            'image_done' => '🏅',
            'enabled' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $this->tradeid = $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $this->instanceid,
            'name' => 'Privacy Trade',
            'groupid' => 0,
            'centralized' => 1,
            'onetime' => 0,
            'timecreated' => time(),
        ]);
    }

    /**
     * Creates a course and moves the seeded data to a block instance with the same number as that course.
     *
     * Course and block instance IDs come from different tables and do meet on a real site. Without the coincidence a
     * course context would find no data whether or not the provider checks the context level.
     *
     * @return \context_course The context of the course.
     */
    protected function course_context_sharing_the_instance_id(): \context_course {
        global $DB;

        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $tables = ['user', 'rpg_progress', 'ai_logs', 'wizard_runs', 'items', 'quests', 'trades'];
        foreach ($tables as $table) {
            $DB->set_field('block_playerhud_' . $table, 'blockinstanceid', $courseid, ['blockinstanceid' => $this->instanceid]);
        }

        return \context_course::instance($courseid);
    }

    /**
     * Seed a complete set of personal data for a user across every stored table.
     *
     * @param int $userid The user ID to seed data for.
     */
    protected function seed_user(int $userid): void {
        global $DB;

        $this->ensure_content();

        $DB->insert_record('block_playerhud_user', (object) [
            'blockinstanceid' => $this->instanceid,
            'userid' => $userid,
            'currentxp' => 5000,
            'enable_gamification' => 1,
            'ranking_visibility' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $DB->insert_record('block_playerhud_rpg_progress', (object) [
            'blockinstanceid' => $this->instanceid,
            'userid' => $userid,
            'classid' => 7,
            'karma' => 42,
            'current_nodes' => '{"ch1":"nodeA"}',
            'completed_chapters' => '["ch1"]',
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $DB->insert_record('block_playerhud_inventory', (object) [
            'userid' => $userid,
            'itemid' => $this->itemid,
            'dropid' => 0,
            'source' => 'test',
            'timecreated' => time(),
        ]);

        $DB->insert_record('block_playerhud_stack', (object) [
            'userid' => $userid,
            'itemid' => $this->itemid,
            'qty' => 3,
            'timemodified' => time(),
        ]);

        $DB->insert_record('block_playerhud_stack_log', (object) [
            'userid' => $userid,
            'itemid' => $this->itemid,
            'dropid' => 0,
            'delta' => 3,
            'source' => 'test',
            'xpawarded' => 0,
            'timecreated' => time(),
        ]);

        $DB->insert_record('block_playerhud_ai_logs', (object) [
            'blockinstanceid' => $this->instanceid,
            'userid' => $userid,
            'action_type' => 'generate_item',
            'object_name' => 'Sword',
            'ai_provider' => 'gemini',
            'timecreated' => time(),
        ]);

        $DB->insert_record('block_playerhud_wizard_runs', (object) [
            'blockinstanceid' => $this->instanceid,
            'userid' => $userid,
            'modules' => '["items","quests"]',
            'status' => 'done',
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $DB->insert_record('block_playerhud_quest_log', (object) [
            'questid' => $this->questid,
            'userid' => $userid,
            'xpawarded' => 10,
            'timecreated' => time(),
        ]);

        $DB->insert_record('block_playerhud_trade_log', (object) [
            'tradeid' => $this->tradeid,
            'userid' => $userid,
            'timecreated' => time(),
        ]);
    }

    /**
     * Count personal rows owned by a user across every stored table.
     *
     * @param int $userid The user ID.
     * @return int Total number of rows belonging to the user.
     */
    protected function total_user_rows(int $userid): int {
        global $DB;

        return $DB->count_records('block_playerhud_user', ['userid' => $userid])
            + $DB->count_records('block_playerhud_rpg_progress', ['userid' => $userid])
            + $DB->count_records('block_playerhud_inventory', ['userid' => $userid])
            + $DB->count_records('block_playerhud_stack', ['userid' => $userid])
            + $DB->count_records('block_playerhud_stack_log', ['userid' => $userid])
            + $DB->count_records('block_playerhud_ai_logs', ['userid' => $userid])
            + $DB->count_records('block_playerhud_wizard_runs', ['userid' => $userid])
            + $DB->count_records('block_playerhud_quest_log', ['userid' => $userid])
            + $DB->count_records('block_playerhud_trade_log', ['userid' => $userid]);
    }

    /**
     * Test deletion of user data.
     * Ensures GDPR compliance by removing profile, inventory, and AI logs.
     */
    public function test_delete_data_for_user(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();

        // 1. Give the user a Player Profile with XP.
        $player = new \stdClass();
        $player->blockinstanceid = $this->instanceid;
        $player->userid = $user->id;
        $player->currentxp = 5000;
        $player->enable_gamification = 1;
        $player->ranking_visibility = 1;
        $player->timecreated = time();
        $player->timemodified = time();
        $DB->insert_record('block_playerhud_user', $player);

        // 2. Create a dummy item.
        $item = new \stdClass();
        $item->blockinstanceid = $this->instanceid;
        $item->name = 'Sword of Privacy';
        $item->xp = 100;
        $item->enabled = 1;
        $item->secret = 0;
        $item->timecreated = time();
        $item->timemodified = time();
        $itemid = $DB->insert_record('block_playerhud_items', $item);

        // 3. Give the user an item in their inventory.
        $inv = new \stdClass();
        $inv->userid = $user->id;
        $inv->itemid = $itemid;
        $inv->dropid = 0;
        $inv->source = 'test';
        $inv->timecreated = time();
        $DB->insert_record('block_playerhud_inventory', $inv);

        // 4. Create a fake AI log for this user.
        $ailog = new \stdClass();
        $ailog->blockinstanceid = $this->instanceid;
        $ailog->userid = $user->id;
        $ailog->action_type = 'generate_item';
        $ailog->ai_provider = 'gemini';
        $ailog->timecreated = time();
        $DB->insert_record('block_playerhud_ai_logs', $ailog);

        // 4b. Create a fake gamification wizard run for this user.
        $wizardrun = new \stdClass();
        $wizardrun->blockinstanceid = $this->instanceid;
        $wizardrun->userid = $user->id;
        $wizardrun->modules = '["items"]';
        $wizardrun->status = 'done';
        $wizardrun->timecreated = time();
        $wizardrun->timemodified = time();
        $DB->insert_record('block_playerhud_wizard_runs', $wizardrun);

        // 5. Create a quest and a quest_log entry for this user.
        $questid = $DB->insert_record('block_playerhud_quests', (object)[
            'blockinstanceid'  => $this->instanceid,
            'name'             => 'Privacy Quest',
            'description'      => '',
            'type'             => 1,
            'requirement'      => '1',
            'req_itemid'       => 0,
            'reward_xp'        => 10,
            'reward_itemid'    => 0,
            'required_class_id' => '0',
            'image_todo'       => '📋',
            'image_done'       => '🏅',
            'enabled'          => 1,
            'timecreated'      => time(),
            'timemodified'     => time(),
        ]);
        $DB->insert_record('block_playerhud_quest_log', (object)[
            'questid'     => $questid,
            'userid'      => $user->id,
            'timecreated' => time(),
        ]);

        // Verify all data exists before deleting.
        $this->assertEquals(1, $DB->count_records('block_playerhud_user', ['userid' => $user->id]));
        $this->assertEquals(1, $DB->count_records('block_playerhud_inventory', ['userid' => $user->id]));
        $this->assertEquals(1, $DB->count_records('block_playerhud_ai_logs', ['userid' => $user->id]));
        $this->assertEquals(1, $DB->count_records('block_playerhud_wizard_runs', ['userid' => $user->id]));
        $this->assertEquals(
            1,
            $DB->count_records('block_playerhud_quest_log', ['userid' => $user->id]),
            'Quest log entry should exist before deletion.'
        );

        // 6. Build the approved context list to request deletion.
        $approvedcontextlist = new approved_contextlist($user, 'block_playerhud', [$this->context->id]);

        // 7. Execute the Privacy API deletion.
        provider::delete_data_for_user($approvedcontextlist);

        // 8. Verify all data is permanently gone from the database.
        $this->assertEquals(
            0,
            $DB->count_records('block_playerhud_user', ['userid' => $user->id]),
            'User profile should be deleted.'
        );

        $this->assertEquals(
            0,
            $DB->count_records('block_playerhud_inventory', ['userid' => $user->id]),
            'Inventory should be deleted.'
        );

        $this->assertEquals(
            0,
            $DB->count_records('block_playerhud_ai_logs', ['userid' => $user->id]),
            'AI logs should be deleted.'
        );

        $this->assertEquals(
            0,
            $DB->count_records('block_playerhud_wizard_runs', ['userid' => $user->id]),
            'Wizard runs should be deleted.'
        );

        $this->assertEquals(
            0,
            $DB->count_records('block_playerhud_quest_log', ['userid' => $user->id]),
            'Quest log entries should be deleted (GDPR compliance).'
        );
    }

    /**
     * Test that user preferences (API keys and equipped avatar) are exported correctly.
     */
    public function test_export_user_preferences(): void {
        $this->resetAfterTest(true);
        $user = $this->getDataGenerator()->create_user();
        $avatarkey = 'block_playerhud_avatar_' . $this->instanceid;

        set_user_preference('block_playerhud_gemini_key', 'AIza_test_key', $user->id);
        set_user_preference('block_playerhud_openai_url', 'https://api.example.com', $user->id);
        set_user_preference('block_playerhud_openai_model', 'gpt-test', $user->id);
        set_user_preference($avatarkey, '777', $user->id);

        provider::export_user_preferences($user->id);

        $writer = writer::with_context(\context_system::instance());
        $this->assertTrue($writer->has_any_data());

        $prefs = $writer->get_user_preferences('block_playerhud');
        // The key itself never leaves in the export: only that one is stored.
        $this->assertEquals(get_string('privacy:redacted', 'block_playerhud'), $prefs->block_playerhud_gemini_key->value);
        $this->assertStringNotContainsString('AIza_test_key', json_encode($prefs));
        $this->assertEquals('https://api.example.com', $prefs->block_playerhud_openai_url->value);
        $this->assertEquals('gpt-test', $prefs->block_playerhud_openai_model->value);
        $this->assertEquals('777', $prefs->{$avatarkey}->value);
    }

    /**
     * The one-time celebration flag set when a quest claim levels the user up is a stored user
     * preference, so it must be declared and exported like the others (core removes it with the account).
     */
    public function test_celebration_preference_is_declared_and_exported(): void {
        $this->resetAfterTest(true);
        $user = $this->getDataGenerator()->create_user();

        $names = array_map(
            static fn($item) => $item->get_name(),
            provider::get_metadata(new collection('block_playerhud'))->get_collection()
        );
        $this->assertContains('block_playerhud_celebration', $names);

        set_user_preference('block_playerhud_celebration', 'levelup:3', $user->id);
        provider::export_user_preferences($user->id);
        $prefs = writer::with_context(\context_system::instance())->get_user_preferences('block_playerhud');
        $this->assertEquals('levelup:3', $prefs->block_playerhud_celebration->value);
    }

    /**
     * Every user preference the plugin sets under a literal key must be declared in the privacy
     * metadata. A per-key assertion cannot notice a preference added later, so this reads the
     * plugin's own code for set_user_preference() calls instead (dynamic per-instance keys, like
     * the avatar one, are not literal and are covered by their own test).
     */
    public function test_every_literal_preference_key_is_declared(): void {
        global $CFG;

        $root = $CFG->dirroot . '/blocks/playerhud';
        $found = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            $root,
            \FilesystemIterator::SKIP_DOTS
        ));
        foreach ($iterator as $file) {
            $path = $file->getPathname();
            $inskipped = preg_match('#/(tests|amd|vendor|node_modules|\.plans|\.git|cli)/#', $path);
            if ($file->getExtension() !== 'php' || $inskipped) {
                continue;
            }
            $pattern = "/set_user_preference\(\s*'(block_playerhud_[a-z0-9_]+)'\s*,/";
            if (preg_match_all($pattern, file_get_contents($path), $matches)) {
                $found = array_merge($found, $matches[1]);
            }
        }
        $this->assertNotEmpty($found, 'The scan must find the preferences the plugin sets.');

        $declared = array_map(
            static fn($item) => $item->get_name(),
            provider::get_metadata(new collection('block_playerhud'))->get_collection()
        );
        foreach (array_unique($found) as $key) {
            $this->assertContains($key, $declared, "Preference $key is set but not declared.");
        }
    }

    /**
     * Test that the metadata declares every stored item, including the avatar preference.
     */
    public function test_get_metadata(): void {
        $collection = provider::get_metadata(new collection('block_playerhud'));
        $items = $collection->get_collection();
        $this->assertNotEmpty($items);

        $names = [];
        foreach ($items as $item) {
            $names[] = $item->get_name();
        }

        // User preferences (including the equipped avatar).
        $this->assertContains('block_playerhud_avatar', $names);
        $this->assertContains('block_playerhud_gemini_key', $names);

        // Stored database tables.
        $this->assertContains('block_playerhud_user', $names);
        $this->assertContains('block_playerhud_inventory', $names);

        // External API destinations.
        $this->assertContains('openai_compatible', $names);
    }

    /**
     * Test that every column of block_playerhud_user is declared in the privacy metadata.
     * Regression test for the security-audit finding: the declared fields had drifted out of
     * sync with the real schema (enable_gamification, last_inventory_view, last_shop_view,
     * milestones, timemodified were all missing). A per-key assertion would not catch a
     * column added later without a matching declaration, so this compares the declared
     * fields against the table's real columns instead.
     */
    public function test_get_metadata_declares_all_playerhud_user_columns(): void {
        global $DB;

        $collection = provider::get_metadata(new collection('block_playerhud'));

        $tableitem = null;
        foreach ($collection->get_collection() as $item) {
            if ($item->get_name() === 'block_playerhud_user') {
                $tableitem = $item;
                break;
            }
        }
        $this->assertNotNull($tableitem, 'block_playerhud_user must be declared in the privacy metadata.');

        $declaredfields = array_keys($tableitem->get_privacy_fields());
        $realcolumns = array_diff(array_keys($DB->get_columns('block_playerhud_user')), ['id']);

        sort($declaredfields);
        sort($realcolumns);
        $this->assertEquals(
            $realcolumns,
            $declaredfields,
            'Every column of block_playerhud_user, except id, must be declared in the privacy metadata.'
        );
    }

    /**
     * Test that every column of block_playerhud_inventory is declared in the privacy metadata.
     * Regression test for the security-audit finding: dropid, source, userid and xpawarded
     * were all missing from the declaration. A per-key assertion would not catch a column
     * added later without a matching declaration, so this compares the declared fields
     * against the table's real columns instead.
     */
    public function test_get_metadata_declares_all_inventory_columns(): void {
        global $DB;

        $collection = provider::get_metadata(new collection('block_playerhud'));

        $tableitem = null;
        foreach ($collection->get_collection() as $item) {
            if ($item->get_name() === 'block_playerhud_inventory') {
                $tableitem = $item;
                break;
            }
        }
        $this->assertNotNull($tableitem, 'block_playerhud_inventory must be declared in the privacy metadata.');

        $declaredfields = array_keys($tableitem->get_privacy_fields());
        $realcolumns = array_diff(array_keys($DB->get_columns('block_playerhud_inventory')), ['id']);

        sort($declaredfields);
        sort($realcolumns);
        $this->assertEquals(
            $realcolumns,
            $declaredfields,
            'Every column of block_playerhud_inventory, except id, must be declared in the privacy metadata.'
        );
    }

    /**
     * Test that every column of block_playerhud_stack is declared in the privacy metadata.
     * A per-key assertion would not catch a column added later without a matching declaration,
     * so this compares the declared fields against the table's real columns instead.
     */
    public function test_get_metadata_declares_all_stack_columns(): void {
        global $DB;

        $collection = provider::get_metadata(new collection('block_playerhud'));

        $tableitem = null;
        foreach ($collection->get_collection() as $item) {
            if ($item->get_name() === 'block_playerhud_stack') {
                $tableitem = $item;
                break;
            }
        }
        $this->assertNotNull($tableitem, 'block_playerhud_stack must be declared in the privacy metadata.');

        $declaredfields = array_keys($tableitem->get_privacy_fields());
        $realcolumns = array_diff(array_keys($DB->get_columns('block_playerhud_stack')), ['id']);

        sort($declaredfields);
        sort($realcolumns);
        $this->assertEquals(
            $realcolumns,
            $declaredfields,
            'Every column of block_playerhud_stack, except id, must be declared in the privacy metadata.'
        );
    }

    /**
     * Test that every column of block_playerhud_stack_log is declared in the privacy metadata.
     * A per-key assertion would not catch a column added later without a matching declaration,
     * so this compares the declared fields against the table's real columns instead.
     */
    public function test_get_metadata_declares_all_stack_log_columns(): void {
        global $DB;

        $collection = provider::get_metadata(new collection('block_playerhud'));

        $tableitem = null;
        foreach ($collection->get_collection() as $item) {
            if ($item->get_name() === 'block_playerhud_stack_log') {
                $tableitem = $item;
                break;
            }
        }
        $this->assertNotNull($tableitem, 'block_playerhud_stack_log must be declared in the privacy metadata.');

        $declaredfields = array_keys($tableitem->get_privacy_fields());
        $realcolumns = array_diff(array_keys($DB->get_columns('block_playerhud_stack_log')), ['id']);

        sort($declaredfields);
        sort($realcolumns);
        $this->assertEquals(
            $realcolumns,
            $declaredfields,
            'Every column of block_playerhud_stack_log, except id, must be declared in the privacy metadata.'
        );
    }

    /**
     * Test that every column of block_playerhud_ai_logs is declared in the privacy metadata.
     * A per-key assertion would not catch a column added later without a matching declaration,
     * so this compares the declared fields against the table's real columns instead.
     */
    public function test_get_metadata_declares_all_ai_logs_columns(): void {
        global $DB;

        $collection = provider::get_metadata(new collection('block_playerhud'));

        $tableitem = null;
        foreach ($collection->get_collection() as $item) {
            if ($item->get_name() === 'block_playerhud_ai_logs') {
                $tableitem = $item;
                break;
            }
        }
        $this->assertNotNull($tableitem, 'block_playerhud_ai_logs must be declared in the privacy metadata.');

        $declaredfields = array_keys($tableitem->get_privacy_fields());
        $realcolumns = array_diff(array_keys($DB->get_columns('block_playerhud_ai_logs')), ['id']);

        sort($declaredfields);
        sort($realcolumns);
        $this->assertEquals(
            $realcolumns,
            $declaredfields,
            'Every column of block_playerhud_ai_logs, except id, must be declared in the privacy metadata.'
        );
    }

    /**
     * Test that every column of block_playerhud_wizard_runs is declared in the privacy metadata.
     * A per-key assertion would not catch a column added later without a matching declaration,
     * so this compares the declared fields against the table's real columns instead.
     */
    public function test_get_metadata_declares_all_wizard_runs_columns(): void {
        global $DB;

        $collection = provider::get_metadata(new collection('block_playerhud'));

        $tableitem = null;
        foreach ($collection->get_collection() as $item) {
            if ($item->get_name() === 'block_playerhud_wizard_runs') {
                $tableitem = $item;
                break;
            }
        }
        $this->assertNotNull($tableitem, 'block_playerhud_wizard_runs must be declared in the privacy metadata.');

        $declaredfields = array_keys($tableitem->get_privacy_fields());
        $realcolumns = array_diff(array_keys($DB->get_columns('block_playerhud_wizard_runs')), ['id']);

        sort($declaredfields);
        sort($realcolumns);
        $this->assertEquals(
            $realcolumns,
            $declaredfields,
            'Every column of block_playerhud_wizard_runs, except id, must be declared in the privacy metadata.'
        );
    }

    /**
     * Test that every column of block_playerhud_rpg_progress is declared in the privacy
     * metadata. Regression test for the security-audit finding: blockinstanceid and userid
     * were missing from the declaration, and timecreated/timemodified were missing too even
     * though the audit report itself only flagged the first two. A per-key assertion would
     * not catch a column added later without a matching declaration, so this compares the
     * declared fields against the table's real columns instead.
     */
    public function test_get_metadata_declares_all_rpg_progress_columns(): void {
        global $DB;

        $collection = provider::get_metadata(new collection('block_playerhud'));

        $tableitem = null;
        foreach ($collection->get_collection() as $item) {
            if ($item->get_name() === 'block_playerhud_rpg_progress') {
                $tableitem = $item;
                break;
            }
        }
        $this->assertNotNull($tableitem, 'block_playerhud_rpg_progress must be declared in the privacy metadata.');

        $declaredfields = array_keys($tableitem->get_privacy_fields());
        $realcolumns = array_diff(array_keys($DB->get_columns('block_playerhud_rpg_progress')), ['id']);

        sort($declaredfields);
        sort($realcolumns);
        $this->assertEquals(
            $realcolumns,
            $declaredfields,
            'Every column of block_playerhud_rpg_progress, except id, must be declared in the privacy metadata.'
        );
    }

    /**
     * Test that every column of block_playerhud_quest_log is declared in the privacy metadata.
     * Regression test for the security-audit finding: userid and xpawarded were missing from
     * the declaration. A per-key assertion would not catch a column added later without a
     * matching declaration, so this compares the declared fields against the table's real
     * columns instead.
     */
    public function test_get_metadata_declares_all_quest_log_columns(): void {
        global $DB;

        $collection = provider::get_metadata(new collection('block_playerhud'));

        $tableitem = null;
        foreach ($collection->get_collection() as $item) {
            if ($item->get_name() === 'block_playerhud_quest_log') {
                $tableitem = $item;
                break;
            }
        }
        $this->assertNotNull($tableitem, 'block_playerhud_quest_log must be declared in the privacy metadata.');

        $declaredfields = array_keys($tableitem->get_privacy_fields());
        $realcolumns = array_diff(array_keys($DB->get_columns('block_playerhud_quest_log')), ['id']);

        sort($declaredfields);
        sort($realcolumns);
        $this->assertEquals(
            $realcolumns,
            $declaredfields,
            'Every column of block_playerhud_quest_log, except id, must be declared in the privacy metadata.'
        );
    }

    /**
     * Test that every column of block_playerhud_trade_log is declared in the privacy metadata.
     * Regression test for the security-audit finding: userid was missing from the declaration.
     * A per-key assertion would not catch a column added later without a matching declaration,
     * so this compares the declared fields against the table's real columns instead.
     */
    public function test_get_metadata_declares_all_trade_log_columns(): void {
        global $DB;

        $collection = provider::get_metadata(new collection('block_playerhud'));

        $tableitem = null;
        foreach ($collection->get_collection() as $item) {
            if ($item->get_name() === 'block_playerhud_trade_log') {
                $tableitem = $item;
                break;
            }
        }
        $this->assertNotNull($tableitem, 'block_playerhud_trade_log must be declared in the privacy metadata.');

        $declaredfields = array_keys($tableitem->get_privacy_fields());
        $realcolumns = array_diff(array_keys($DB->get_columns('block_playerhud_trade_log')), ['id']);

        sort($declaredfields);
        sort($realcolumns);
        $this->assertEquals(
            $realcolumns,
            $declaredfields,
            'Every column of block_playerhud_trade_log, except id, must be declared in the privacy metadata.'
        );
    }

    /**
     * Test that the context where a user stored data is discovered.
     */
    public function test_get_contexts_for_userid(): void {
        $user = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $this->seed_user($user->id);

        $contextlist = provider::get_contexts_for_userid($user->id);
        $contextids = $contextlist->get_contextids();
        $this->assertCount(1, $contextids);
        $this->assertContains((int) $this->context->id, array_map('intval', $contextids));

        // A user without any data discovers no contexts.
        $empty = provider::get_contexts_for_userid($other->id);
        $this->assertCount(0, $empty->get_contextids());
    }

    /**
     * A user whose only data lives in a single table — any one of the nine — must still be
     * discovered by both discovery methods. Discovery used to start from block_playerhud_user
     * alone (plus a few extra tables for the userlist), so a user with, say, only an item
     * balance was never offered for export or deletion.
     */
    public function test_discovery_finds_user_with_data_in_a_single_table(): void {
        global $DB;

        $tables = [
            'block_playerhud_user', 'block_playerhud_rpg_progress', 'block_playerhud_inventory',
            'block_playerhud_stack', 'block_playerhud_stack_log', 'block_playerhud_ai_logs',
            'block_playerhud_wizard_runs', 'block_playerhud_quest_log', 'block_playerhud_trade_log',
        ];

        foreach ($tables as $kept) {
            $user = $this->getDataGenerator()->create_user();
            $this->seed_user($user->id);
            foreach ($tables as $table) {
                if ($table !== $kept) {
                    $DB->delete_records($table, ['userid' => $user->id]);
                }
            }
            $this->assertSame(1, $this->total_user_rows($user->id), $kept);

            $contextids = array_map('intval', provider::get_contexts_for_userid($user->id)->get_contextids());
            $this->assertSame([(int) $this->context->id], $contextids, "Context not found from {$kept}.");

            $userlist = new userlist($this->context, 'block_playerhud');
            provider::get_users_in_context($userlist);
            $this->assertContains((int) $user->id, array_map('intval', $userlist->get_userids()), "User not found from {$kept}.");
        }
    }

    /**
     * Both discovery methods reach all nine sources in a single UNION query, so their cost
     * does not grow with the number of tables — one add_from_sql() per table cost 27 queries
     * for the contexts and 9 for the user list.
     */
    public function test_discovery_uses_one_query_for_all_sources(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $this->seed_user($user->id);

        $before = $DB->perf_get_queries();
        $contextids = provider::get_contexts_for_userid($user->id)->get_contextids();
        $this->assertLessThanOrEqual(3, $DB->perf_get_queries() - $before);
        $this->assertSame([(int) $this->context->id], array_map('intval', $contextids));

        $userlist = new userlist($this->context, 'block_playerhud');
        $before = $DB->perf_get_queries();
        provider::get_users_in_context($userlist);
        $this->assertLessThanOrEqual(1, $DB->perf_get_queries() - $before);
        $this->assertSame([(int) $user->id], array_map('intval', $userlist->get_userids()));
    }

    /**
     * An item granted without XP (another plugin passing $suppressxp, or a zero-XP item) never
     * creates a player row. A privacy request for that user must still export the balance and
     * ledger, and then delete them.
     */
    public function test_request_reaches_grant_without_player_row(): void {
        global $DB;

        $this->ensure_content();
        $user = $this->getDataGenerator()->create_user();
        \block_playerhud\local\external_items::grant($this->instanceid, $this->itemid, (int) $user->id, 2, 'playerwords', true);
        $this->assertFalse($DB->record_exists('block_playerhud_user', ['userid' => $user->id]));

        $contextlist = provider::get_contexts_for_userid($user->id);
        $approved = new approved_contextlist($user, 'block_playerhud', $contextlist->get_contextids());

        provider::export_user_data($approved);
        $writer = writer::with_context($this->context);
        $pluginname = get_string('pluginname', 'block_playerhud');
        $this->assertNotEmpty($writer->get_data([$pluginname, get_string('privacy_export_stack_balance', 'block_playerhud')]));
        $this->assertNotEmpty($writer->get_data([$pluginname, get_string('privacy_export_stack_log', 'block_playerhud')]));

        provider::delete_data_for_user($approved);
        $this->assertSame(0, $this->total_user_rows($user->id));
    }

    /**
     * Test that every user with data in the block context is discovered.
     */
    public function test_get_users_in_context(): void {
        global $DB;

        $withprofile = $this->getDataGenerator()->create_user();
        $withquestonly = $this->getDataGenerator()->create_user();
        $this->seed_user($withprofile->id);

        // Second user only owns a quest log entry (exercises the JOIN branch).
        $this->ensure_content();
        $DB->insert_record('block_playerhud_quest_log', (object) [
            'questid' => $this->questid,
            'userid' => $withquestonly->id,
            'timecreated' => time(),
        ]);

        $userlist = new userlist($this->context, 'block_playerhud');
        provider::get_users_in_context($userlist);
        $userids = $userlist->get_userids();

        $this->assertContains((int) $withprofile->id, array_map('intval', $userids));
        $this->assertContains((int) $withquestonly->id, array_map('intval', $userids));

        // A non-block context yields no users.
        $coursecontext = $this->course_context_sharing_the_instance_id();
        $emptylist = new userlist($coursecontext, 'block_playerhud');
        provider::get_users_in_context($emptylist);
        $this->assertCount(0, $emptylist->get_userids());
    }

    /**
     * Test that all stored personal data is exported under the correct subtrees.
     */
    public function test_export_user_data(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->seed_user($user->id);

        $approved = new approved_contextlist($user, 'block_playerhud', [$this->context->id]);
        provider::export_user_data($approved);

        $writer = writer::with_context($this->context);
        $this->assertTrue($writer->has_any_data());

        $pluginname = get_string('pluginname', 'block_playerhud');

        // A. General profile. ranking_visible/last_*_view/milestones/modified are asserted
        // here as a regression check: these fields are declared in get_metadata() but were
        // never actually populated by export_user_data() before the security-audit fix.
        $profile = $writer->get_data([$pluginname, get_string('profile')]);
        $this->assertEquals(5000, $profile->currentxp);
        $this->assertEquals(get_string('yes'), $profile->ranking_visible);
        $this->assertEquals('-', $profile->last_inventory_view);
        $this->assertEquals('-', $profile->last_shop_view);
        $this->assertEquals(0, $profile->milestones);
        $this->assertNotEmpty($profile->modified);

        // B. RPG progress. created/modified are a regression check: these columns were added
        // to get_metadata() by the security-audit fix but were never populated by
        // export_user_data() before this fix.
        $rpg = $writer->get_data([$pluginname, get_string('privacy_export_rpg', 'block_playerhud')]);
        $this->assertEquals(7, $rpg->class_id);
        $this->assertEquals(42, $rpg->karma);
        $this->assertNotEmpty($rpg->created);
        $this->assertNotEmpty($rpg->modified);

        // C. Inventory. drop_id/source/xp_awarded are the same kind of regression check as
        // the profile fields above.
        $inventory = $writer->get_data([$pluginname, get_string('tab_collection', 'block_playerhud')]);
        $this->assertCount(1, $inventory->items);
        $this->assertEquals($this->itemid, $inventory->items[0]['item_id']);
        $this->assertEquals(0, $inventory->items[0]['drop_id']);
        $this->assertEquals('test', $inventory->items[0]['source']);
        $this->assertEquals(0, $inventory->items[0]['xp_awarded']);

        // C2. Item quantity balance (new-engine storage).
        $balance = $writer->get_data([$pluginname, get_string('privacy_export_stack_balance', 'block_playerhud')]);
        $this->assertCount(1, $balance->balances);
        $this->assertEquals($this->itemid, $balance->balances[0]['item_id']);
        $this->assertEquals(3, $balance->balances[0]['quantity']);
        $this->assertNotEmpty($balance->balances[0]['last_updated']);

        // C3. Item quantity ledger (new-engine storage).
        $ledger = $writer->get_data([$pluginname, get_string('privacy_export_stack_log', 'block_playerhud')]);
        $this->assertCount(1, $ledger->entries);
        $this->assertEquals($this->itemid, $ledger->entries[0]['item_id']);
        $this->assertEquals(0, $ledger->entries[0]['drop_id']);
        $this->assertEquals(3, $ledger->entries[0]['delta']);
        $this->assertEquals('test', $ledger->entries[0]['source']);
        $this->assertEquals(0, $ledger->entries[0]['xp_awarded']);
        $this->assertNotEmpty($ledger->entries[0]['recorded_on']);

        // D. Quest logs. xp_gained is a regression check: this column was added to
        // get_metadata() by the security-audit fix but was never populated by
        // export_user_data() before this fix.
        $quests = $writer->get_data([$pluginname, get_string('privacy_export_quest_log', 'block_playerhud')]);
        $this->assertCount(1, $quests->quests);
        $this->assertEquals('Privacy Quest', $quests->quests[0]['quest_name']);
        $this->assertEquals(10, $quests->quests[0]['xp_gained']);

        // E. Trade logs.
        $trades = $writer->get_data([$pluginname, get_string('tab_shop', 'block_playerhud')]);
        $this->assertCount(1, $trades->transactions);
        $this->assertEquals('Privacy Trade', $trades->transactions[0]['trade_name']);

        // F. AI Oracle logs.
        $ailogs = $writer->get_data([$pluginname, get_string('privacy_export_ai_logs', 'block_playerhud')]);
        $this->assertCount(1, $ailogs->logs);
        $this->assertEquals('generate_item', $ailogs->logs[0]['action']);
        $this->assertEquals('Sword', $ailogs->logs[0]['object_name']);

        // G. Gamification wizard runs.
        $wizardruns = $writer->get_data([$pluginname, get_string('privacy_export_wizard_runs', 'block_playerhud')]);
        $this->assertCount(1, $wizardruns->runs);
        $this->assertEquals('done', $wizardruns->runs[0]['status']);
    }

    /**
     * Test that deleting a whole context removes every user's data within it.
     */
    public function test_delete_data_for_all_users_in_context(): void {
        $usera = $this->getDataGenerator()->create_user();
        $userb = $this->getDataGenerator()->create_user();
        $this->seed_user($usera->id);
        $this->seed_user($userb->id);

        $this->assertEquals(9, $this->total_user_rows($usera->id));
        $this->assertEquals(9, $this->total_user_rows($userb->id));

        provider::delete_data_for_all_users_in_context($this->context);

        $this->assertEquals(0, $this->total_user_rows($usera->id));
        $this->assertEquals(0, $this->total_user_rows($userb->id));
    }

    /**
     * Test that deleting a whole context also removes the wizard run's rollback manifest
     * (wizard_objects/wizard_shortcodes), not just the wizard_runs row itself. Regression test:
     * these child tables were left orphaned (dangling runid) by delete_data_for_all_users_in_
     * context(), unlike instance_cleanup.php's instance_delete() path, which already deleted
     * them in the correct child-before-parent order.
     */
    public function test_delete_data_for_all_users_in_context_removes_wizard_run_children(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $this->seed_user($user->id);

        $runid = $DB->get_field('block_playerhud_wizard_runs', 'id', [
            'blockinstanceid' => $this->instanceid,
            'userid' => $user->id,
        ], MUST_EXIST);
        $DB->insert_record('block_playerhud_wizard_objects', (object) [
            'runid' => $runid,
            'objecttable' => 'block_playerhud_items',
            'objectid' => $this->itemid,
            'timecreated' => time(),
        ]);
        $DB->insert_record('block_playerhud_wizard_shortcodes', (object) [
            'runid' => $runid,
            'dropid' => 1,
            'cmid' => 1,
            'field' => 'intro',
            'timecreated' => time(),
        ]);

        $this->assertEquals(1, $DB->count_records('block_playerhud_wizard_objects', ['runid' => $runid]));
        $this->assertEquals(1, $DB->count_records('block_playerhud_wizard_shortcodes', ['runid' => $runid]));

        provider::delete_data_for_all_users_in_context($this->context);

        $this->assertEquals(
            0,
            $DB->count_records('block_playerhud_wizard_objects', ['runid' => $runid]),
            'Wizard object manifest rows must not be left dangling with a deleted runid.'
        );
        $this->assertEquals(
            0,
            $DB->count_records('block_playerhud_wizard_shortcodes', ['runid' => $runid]),
            'Wizard shortcode manifest rows must not be left dangling with a deleted runid.'
        );
    }

    /**
     * Same regression as above, but for the per-user deletion path
     * (delete_data_for_user/delete_data_for_users), which shares the same underlying gap.
     */
    public function test_delete_data_for_user_removes_wizard_run_children(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $this->seed_user($user->id);

        $runid = $DB->get_field('block_playerhud_wizard_runs', 'id', [
            'blockinstanceid' => $this->instanceid,
            'userid' => $user->id,
        ], MUST_EXIST);
        $DB->insert_record('block_playerhud_wizard_objects', (object) [
            'runid' => $runid,
            'objecttable' => 'block_playerhud_items',
            'objectid' => $this->itemid,
            'timecreated' => time(),
        ]);

        $approved = new approved_contextlist($user, 'block_playerhud', [$this->context->id]);
        provider::delete_data_for_user($approved);

        $this->assertEquals(
            0,
            $DB->count_records('block_playerhud_wizard_objects', ['runid' => $runid]),
            'Wizard object manifest rows must not be left dangling after a per-user deletion.'
        );
    }

    /**
     * Test that deleting a subset of users leaves other users in the context untouched.
     */
    public function test_delete_data_for_users(): void {
        $usera = $this->getDataGenerator()->create_user();
        $userb = $this->getDataGenerator()->create_user();
        $survivor = $this->getDataGenerator()->create_user();
        $this->seed_user($usera->id);
        $this->seed_user($userb->id);
        $this->seed_user($survivor->id);

        $approved = new approved_userlist($this->context, 'block_playerhud', [$usera->id, $userb->id]);
        provider::delete_data_for_users($approved);

        $this->assertEquals(0, $this->total_user_rows($usera->id));
        $this->assertEquals(0, $this->total_user_rows($userb->id));
        $this->assertEquals(9, $this->total_user_rows($survivor->id), 'Untargeted user must keep all data.');
    }

    /**
     * The database finds the rows to delete by itself: listing their ids would exceed the parameters a query accepts
     * in a large class, and core marks the context as cleaned even when the deletion fails.
     */
    public function test_delete_data_for_users_does_not_read_the_rows_first(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $this->seed_user($user->id);
        $approved = new approved_userlist($this->context, 'block_playerhud', [$user->id]);

        // MySQL and MariaDB count the statements that open and close a transaction as reads.
        $before = $DB->perf_get_reads();
        $DB->start_delegated_transaction()->allow_commit();
        $transactionreads = $DB->perf_get_reads() - $before;

        $before = $DB->perf_get_reads();
        provider::delete_data_for_users($approved);

        $this->assertSame($transactionreads, $DB->perf_get_reads() - $before);
        $this->assertSame(0, $this->total_user_rows($user->id));
    }

    /**
     * A list of users longer than one batch is deleted to the end, and only from the block asked for.
     */
    public function test_delete_data_for_users_covers_every_batch_of_this_block_only(): void {
        global $DB;

        $first = $this->getDataGenerator()->create_user();
        $last = $this->getDataGenerator()->create_user();
        $survivor = $this->getDataGenerator()->create_user();
        foreach ([$first, $last, $survivor] as $user) {
            $this->seed_user($user->id);
        }

        // The same user has data, and a wizard manifest, in another block too.
        $target = $this->instanceid;
        $this->instanceid = $DB->insert_record('block_instances', (object) array_diff_key(
            (array) $DB->get_record('block_instances', ['id' => $target], '*', MUST_EXIST),
            ['id' => 0]
        ));
        $this->itemid = null;
        $this->seed_user($first->id);
        foreach ($DB->get_records('block_playerhud_wizard_runs') as $run) {
            $DB->insert_record('block_playerhud_wizard_objects', (object) [
                'runid' => $run->id, 'objecttable' => 'block_playerhud_items', 'objectid' => 1, 'timecreated' => time(),
            ]);
            $DB->insert_record('block_playerhud_wizard_shortcodes', (object) [
                'runid' => $run->id, 'dropid' => 1, 'cmid' => 1, 'field' => 'intro', 'timecreated' => time(),
            ]);
        }

        // Ids of no user in between push the last one into the third batch.
        $userids = array_merge([(int) $first->id], range(900000000, 900002100), [(int) $last->id]);
        provider::delete_data_for_users(new approved_userlist($this->context, 'block_playerhud', $userids));

        $this->assertSame(9, $this->total_user_rows($first->id), 'Only the rows of the other block are left.');
        $this->assertSame(1, $DB->count_records('block_playerhud_user', [
            'userid' => $first->id, 'blockinstanceid' => $this->instanceid,
        ]));
        $this->assertSame(1, $DB->count_records('block_playerhud_stack_log', [
            'userid' => $first->id, 'itemid' => $this->itemid,
        ]));
        $this->assertSame(0, $this->total_user_rows($last->id));
        $this->assertSame(9, $this->total_user_rows($survivor->id));

        // The manifests left are the ones of the runs left: the survivor's and the one of the other block.
        $runids = array_map('intval', $DB->get_fieldset_select('block_playerhud_wizard_runs', 'id', '1 = 1'));
        $this->assertCount(2, $runids);
        foreach (['block_playerhud_wizard_objects', 'block_playerhud_wizard_shortcodes'] as $table) {
            $left = array_map('intval', $DB->get_fieldset_select($table, 'runid', '1 = 1'));
            $this->assertEqualsCanonicalizing($runids, $left);
        }
    }

    /**
     * A failure half way undoes what was already deleted, instead of leaving part of the data behind.
     */
    public function test_delete_data_for_users_rolls_back_on_failure(): void {
        global $DB;

        $error = new \dml_write_exception('Simulated');
        $transaction = $this->createMock(\moodle_transaction::class);
        $transaction->expects($this->never())->method('allow_commit');
        $transaction->expects($this->once())->method('rollback')->with($error)->willThrowException($error);

        $realdb = $DB;
        $DB = $this->createMock(\moodle_database::class);
        $DB->method('start_delegated_transaction')->willReturn($transaction);
        $DB->method('get_in_or_equal')->willReturn(['= :u', ['u' => 1]]);
        $DB->method('delete_records_select')->willReturnCallback(static function (string $table) use ($error): bool {
            if ($table === 'block_playerhud_stack_log') {
                throw $error;
            }
            return true;
        });

        try {
            provider::delete_data_for_users(new approved_userlist($this->context, 'block_playerhud', [1]));
            $this->fail('The failure must reach the caller.');
        } catch (\dml_write_exception $e) {
            $this->assertSame($error, $e);
        } finally {
            $DB = $realdb;
        }
    }

    /**
     * Test that every entry point safely ignores non-block contexts without touching data.
     */
    public function test_guards_ignore_non_block_contexts(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->seed_user($user->id);

        $coursecontext = $this->course_context_sharing_the_instance_id();

        // Export against a course context hits the early return and writes nothing.
        $exportlist = new approved_contextlist($user, 'block_playerhud', [$coursecontext->id]);
        provider::export_user_data($exportlist);
        // The subcontext is needed: the test writer adds an empty root node that has_any_data() alone takes for data.
        $pluginname = get_string('pluginname', 'block_playerhud');
        $this->assertFalse(writer::with_context($coursecontext)->has_any_data([$pluginname]));

        // Context-wide and per-user deletions are no-ops on a non-block context.
        provider::delete_data_for_all_users_in_context($coursecontext);
        provider::delete_data_for_user($exportlist);
        provider::delete_data_for_users(new approved_userlist($coursecontext, 'block_playerhud', [$user->id]));

        $this->assertEquals(9, $this->total_user_rows($user->id), 'Non-block contexts must never delete data.');
    }

    /**
     * A deletion request that names no user deletes nothing and does not fail.
     */
    public function test_delete_data_for_users_with_an_empty_list(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->seed_user($user->id);

        provider::delete_data_for_users(new approved_userlist($this->context, 'block_playerhud', []));

        $this->assertEquals(9, $this->total_user_rows($user->id));
    }
}
