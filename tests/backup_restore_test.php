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

/**
 * Smoke test: backup a course with PlayerHUD RPG data and restore it,
 * verifying that classes, chapters and story nodes are preserved.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class backup_restore_test extends advanced_testcase {
    /**
     * Verify that the backup stepslib includes every RPG table as a source.
     *
     * This is a static code check — it does not require a database or file
     * system. It guards against accidental removal of RPG elements from the
     * backup step definition.
     */
    public function test_backup_stepslib_covers_rpg_tables(): void {
        global $CFG;

        $stepslibpath = $CFG->dirroot . '/blocks/playerhud/backup/moodle2/backup_playerhud_stepslib.php';
        $this->assertFileExists($stepslibpath);

        $source = file_get_contents($stepslibpath);

        $expectedtables = [
            'block_playerhud_classes',
            'block_playerhud_chapters',
            'block_playerhud_story_nodes',
            'block_playerhud_choices',
            'block_playerhud_rpg_progress',
            'block_playerhud_stack',
            'block_playerhud_stack_log',
        ];

        foreach ($expectedtables as $table) {
            $this->assertStringContainsString(
                $table,
                $source,
                "backup stepslib must reference table '{$table}'"
            );
        }
    }

    /**
     * Every column the item backup declares exists in the items table, and the other way round.
     *
     * A declared column that is not in the table is silently saved as empty, and a table column
     * missing from the list is silently lost on restore. A per-column assertion would not notice
     * either after a schema change, so the two sets are compared whole.
     */
    public function test_item_backup_attributes_match_the_items_table(): void {
        global $CFG, $DB;

        $source = file_get_contents($CFG->dirroot . '/blocks/playerhud/backup/moodle2/backup_playerhud_stepslib.php');
        $this->assertSame(1, preg_match("/new backup_nested_element\('item', \['id'\], \[(.*?)\]\);/s", $source, $match));
        preg_match_all("/'([a-z_]+)'/", $match[1], $found);

        $tablecolumns = array_diff(array_keys($DB->get_columns('block_playerhud_items')), ['id', 'blockinstanceid']);

        $declared = $found[1];
        sort($declared);
        sort($tablecolumns);
        $this->assertSame(array_values($tablecolumns), $declared);
    }

    /**
     * Verify that the restore stepslib includes every RPG table as a restore step.
     */
    public function test_restore_stepslib_covers_rpg_tables(): void {
        global $CFG;

        $stepslibpath = $CFG->dirroot . '/blocks/playerhud/backup/moodle2/restore_playerhud_stepslib.php';
        $this->assertFileExists($stepslibpath);

        $source = file_get_contents($stepslibpath);

        $expectedtables = [
            'block_playerhud_classes',
            'block_playerhud_chapters',
            'block_playerhud_story_nodes',
            'block_playerhud_choices',
            'block_playerhud_rpg_progress',
            'block_playerhud_stack',
            'block_playerhud_stack_log',
        ];

        foreach ($expectedtables as $table) {
            $this->assertStringContainsString(
                $table,
                $source,
                "restore stepslib must reference table '{$table}'"
            );
        }
    }

    /**
     * Full backup-then-restore smoke test.
     *
     * Creates a course with a PlayerHUD block and RPG data (class, chapter,
     * node), backs up the course, restores into a new course, then asserts
     * that each RPG record is present under the restored block instance.
     */
    public function test_backup_and_restore_preserves_rpg_data(): void {
        global $CFG, $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();

        // Load backup/restore libraries.
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $admin = get_admin();

        // 1. Create source course, a real activity (to exercise course_module remapping) and
        // the block instance.
        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Page One']);
        $sourcecmid = $page->cmid;
        // A second activity/item pair, so after_restore()'s batch-loaded $items map (keyed by
        // the NEW item id) is exercised with more than one entry — a regression check that the
        // batch lookup does not mix up which action_value belongs to which item.
        $page2 = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Page Two']);
        $sourcecmid2 = $page2->cmid;

        $bi = (object) [
            'blockname'         => 'playerhud',
            'parentcontextid'   => $coursecontext->id,
            'showinsubcontexts' => 0,
            'pagetypepattern'   => 'course-view-*',
            'subpagepattern'    => null,
            'defaultregion'     => 'side-pre',
            'defaultweight'     => 0,
            'configdata'        => base64_encode(serialize(new \stdClass())),
            'timecreated'       => time(),
            'timemodified'      => time(),
        ];
        $instanceid = $DB->insert_record('block_instances', $bi);

        // 2. Seed RPG data.
        $wizardclassid = $DB->insert_record('block_playerhud_classes', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => 'Wizard',
            'description'     => '',
            'base_hp'         => 80,
            'emoji_tier1'     => '🧙',
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        // The required_class_id column is a CSV of class IDs (security-audit finding: must be
        // remapped, not left pointing at a foreign/nonexistent class after restore).
        $scrollitemid = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid'    => $instanceid,
            'name'               => 'Scroll of Reprieve',
            'action_type'        => 'deadline_extension',
            'action_value'       => json_encode(['days' => 2, 'cmid' => $sourcecmid]),
            'required_class_id'  => (string) $wizardclassid,
            'timecreated'        => time(),
            'timemodified'       => time(),
        ]);

        $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => 'Scroll of Reprieve II',
            'action_type'     => 'deadline_extension',
            'action_value'    => json_encode(['days' => 5, 'cmid' => $sourcecmid2]),
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        $tradeid = $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => 'O Artesão',
            'timecreated'     => time(),
        ]);
        $tradecode = utils::assign_trade_code((int) $tradeid);

        // The groupid column is overloaded: positive references a group, negative references a
        // grouping (security-audit finding: both must be remapped, never left pointing at a
        // group/grouping that happens to share the old numeric ID in the target course).
        $restrictedgroup = $this->getDataGenerator()->create_group([
            'courseid' => $course->id, 'name' => 'Alpha Group',
        ]);
        $grouptradeid = $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => 'Group-Restricted Trade',
            'groupid'         => $restrictedgroup->id,
            'timecreated'     => time(),
        ]);

        $restrictedgrouping = $this->getDataGenerator()->create_grouping([
            'courseid' => $course->id, 'name' => 'Alpha Grouping',
        ]);
        $groupingtradeid = $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => 'Grouping-Restricted Trade',
            'groupid'         => -$restrictedgrouping->id,
            'timecreated'     => time(),
        ]);

        $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => 'Conquistar: Arquivo Mestre',
            'type'            => \block_playerhud\quest::TYPE_SPECIFIC_TRADE,
            'requirement'     => '1',
            'req_itemid'      => $tradeid,
            'reward_itemid'   => $scrollitemid,
            'reward_itemqty'  => 7,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid'   => $instanceid,
            'name'              => 'Ler a Página Sagrada',
            'type'              => \block_playerhud\quest::TYPE_ACTIVITY,
            'requirement'       => (string) $sourcecmid,
            'required_class_id' => (string) $wizardclassid,
            'timecreated'       => time(),
            'timemodified'      => time(),
        ]);

        $chapterid = $DB->insert_record('block_playerhud_chapters', (object) [
            'blockinstanceid' => $instanceid,
            'title'           => 'The Beginning',
            'intro_text'      => '',
            'unlock_date'     => 0,
            'required_level'  => 0,
            'sortorder'       => 1,
        ]);

        $nodeid = $DB->insert_record('block_playerhud_story_nodes', (object) [
            'chapterid' => $chapterid,
            'content'   => 'It was a dark and stormy night.',
            'is_start'  => 1,
        ]);

        // TYPE_CHAPTER stores a raw chapter ID directly in requirement (security-audit finding:
        // must be remapped, chapters are restored after quests in XML order).
        $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => 'Finish the Beginning',
            'type'            => \block_playerhud\quest::TYPE_CHAPTER,
            'requirement'     => (string) $chapterid,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        // 2b. Seed item quantity balance + ledger (new-engine storage) for an enrolled user,
        // exercising both the userid and dropid remap paths.
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        $coinid = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => 'PlayerCoin',
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        $coindropid = $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $instanceid,
            'itemid'          => $coinid,
            'code'            => \block_playerhud\utils::generate_drop_code($instanceid),
            'name'            => 'Treasure Vault',
            'maxusage'        => 1,
            'value'           => 1500,
            'respawntime'     => 0,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        $coinlogid = \block_playerhud\local\external_items::grant(
            $instanceid,
            $coinid,
            $student->id,
            1500,
            'map',
            true,
            $coindropid
        );
        $DB->set_field('block_playerhud_stack_log', 'timerevoked', 1700000000, ['id' => $coinlogid]);

        // Story progress holds chapter and scene IDs inside JSON; a chapter that is not part of the
        // course (99999) must be dropped instead of surviving as a dangling ID.
        $DB->insert_record('block_playerhud_rpg_progress', (object) [
            'blockinstanceid'    => $instanceid,
            'userid'             => $student->id,
            'classid'            => 0,
            'karma'              => 3,
            'current_nodes'      => json_encode([$chapterid => [$nodeid], 99999 => [88888]]),
            'completed_chapters' => json_encode([$chapterid, 99999]),
            'timecreated'        => time(),
            'timemodified'       => time(),
        ]);

        // 3. Backup.
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $admin->id
        );
        $bc->execute_plan();
        $results = $bc->get_results();
        $backupfile = $results['backup_destination'];
        $bc->destroy();

        // 4. Extract backup to a temp directory for restore.
        $newcourse = $this->getDataGenerator()->create_course();
        $tempdir = \restore_controller::get_tempdir_name($newcourse->id, $admin->id);
        $fp = get_file_packer('application/vnd.moodle.backup');
        $backupfile->extract_to_pathname($fp, make_backup_temp_directory($tempdir));

        // 5. Restore into the new course.
        $rc = new \restore_controller(
            $tempdir,
            $newcourse->id,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $admin->id,
            \backup::TARGET_EXISTING_ADDING
        );

        $rc->execute_precheck();
        $rc->execute_plan();
        $rc->destroy();

        // 6. Locate the restored block instance.
        $newcoursecontext = \context_course::instance($newcourse->id);
        $restoredblock = $DB->get_record(
            'block_instances',
            ['blockname' => 'playerhud', 'parentcontextid' => $newcoursecontext->id]
        );
        $this->assertNotFalse($restoredblock, 'Restored block instance must exist.');

        // 7. Assert RPG content was carried over.
        $this->assertTrue(
            $DB->record_exists(
                'block_playerhud_classes',
                ['blockinstanceid' => $restoredblock->id, 'name' => 'Wizard']
            ),
            'RPG class "Wizard" must exist in the restored block.'
        );

        $restoredchapter = $DB->get_record(
            'block_playerhud_chapters',
            ['blockinstanceid' => $restoredblock->id, 'title' => 'The Beginning']
        );
        $this->assertNotFalse($restoredchapter, 'Chapter "The Beginning" must be restored.');

        $this->assertTrue(
            $DB->record_exists(
                'block_playerhud_story_nodes',
                ['chapterid' => $restoredchapter->id, 'is_start' => 1]
            ),
            'Start story node must be restored under the correct chapter.'
        );

        $restoredclass = $DB->get_record(
            'block_playerhud_classes',
            ['blockinstanceid' => $restoredblock->id, 'name' => 'Wizard']
        );
        $this->assertSame('🧙', $restoredclass->emoji_tier1, 'Class emoji must be preserved.');

        // Both page modules must have been remapped to new cmids in the restored course.
        $restoredpages = get_fast_modinfo($newcourse->id)->get_instances_of('page');
        $this->assertCount(2, $restoredpages, 'Both page activities must be restored.');
        $restoredcmidsbyname = [];
        foreach ($restoredpages as $restoredpage) {
            $restoredcmidsbyname[$restoredpage->name] = (int) $restoredpage->id;
        }
        $restoredcmid = $restoredcmidsbyname['Page One'];
        $restoredcmid2 = $restoredcmidsbyname['Page Two'];
        $this->assertNotSame($sourcecmid, $restoredcmid, 'Restored course module must get a new id.');
        $this->assertNotSame($sourcecmid2, $restoredcmid2, 'Restored course module must get a new id.');

        $restoreditem = $DB->get_record(
            'block_playerhud_items',
            ['blockinstanceid' => $restoredblock->id, 'name' => 'Scroll of Reprieve']
        );
        $this->assertNotFalse($restoreditem, 'Item power must be restored.');
        $this->assertSame('deadline_extension', $restoreditem->action_type);
        $restoredaction = json_decode($restoreditem->action_value, true);
        $this->assertSame(2, $restoredaction['days'], 'Extension duration must be preserved.');
        $this->assertSame(
            $restoredcmid,
            $restoredaction['cmid'],
            'The pinned cmid must be remapped to the restored activity, not leak the old course id.'
        );

        // Regression check for the security-audit N+1 finding: after_restore() now batch-loads
        // every deferred item once instead of a get_record() per iteration. This second item
        // proves that batch lookup correctly keeps each item's own cmid separate — not mixed up
        // with the first item's, which a naive shared-variable refactor could easily get wrong.
        $restoreditem2 = $DB->get_record(
            'block_playerhud_items',
            ['blockinstanceid' => $restoredblock->id, 'name' => 'Scroll of Reprieve II']
        );
        $this->assertNotFalse($restoreditem2, 'Second item power must be restored.');
        $restoredaction2 = json_decode($restoreditem2->action_value, true);
        $this->assertSame(5, $restoredaction2['days'], 'Second item extension duration must be preserved.');
        $this->assertSame(
            $restoredcmid2,
            $restoredaction2['cmid'],
            'The second item must be remapped to its OWN restored activity, not the first item\'s.'
        );

        $restoredtrade = $DB->get_record(
            'block_playerhud_trades',
            ['blockinstanceid' => $restoredblock->id, 'name' => 'O Artesão']
        );
        $this->assertNotFalse($restoredtrade, 'Trade must be restored.');
        $this->assertSame($tradecode, $restoredtrade->code, 'The restore must keep the code the shortcodes use.');
        $this->assertNotSame(
            utils::legacy_trade_code((int) $restoredtrade->id, $restoredtrade->timecreated),
            $restoredtrade->code,
            'The code must not be derived again from the new id.'
        );

        $restoredscrollitem = $DB->get_record(
            'block_playerhud_items',
            ['blockinstanceid' => $restoredblock->id, 'name' => 'Scroll of Reprieve']
        );
        $this->assertNotFalse($restoredscrollitem, 'Scroll of Reprieve item must be restored.');

        $restoredquest = $DB->get_record(
            'block_playerhud_quests',
            ['blockinstanceid' => $restoredblock->id, 'name' => 'Conquistar: Arquivo Mestre']
        );
        $this->assertNotFalse($restoredquest, 'Specific-trade quest must be restored.');
        $this->assertSame(
            (int) $restoredtrade->id,
            (int) $restoredquest->req_itemid,
            'Specific-trade quest must point at the remapped trade, not the item mapping.'
        );
        $this->assertSame(
            (int) $restoredscrollitem->id,
            (int) $restoredquest->reward_itemid,
            'Quest reward_itemid must point at the remapped item.'
        );
        $this->assertSame(
            7,
            (int) $restoredquest->reward_itemqty,
            'Quest reward_itemqty must survive backup/restore, not reset to the DEFAULT of 1.'
        );

        $restoredactivityquest = $DB->get_record(
            'block_playerhud_quests',
            ['blockinstanceid' => $restoredblock->id, 'name' => 'Ler a Página Sagrada']
        );
        $this->assertNotFalse($restoredactivityquest, 'Activity quest must be restored.');
        $this->assertSame(
            $restoredcmid,
            (int) $restoredactivityquest->requirement,
            'Activity quest requirement must be remapped to the restored course module.'
        );

        // 8. Item quantity balance and ledger (new-engine storage) must be restored intact,
        // with itemid, userid and dropid all remapped to their restored counterparts.
        $restoredcoin = $DB->get_record(
            'block_playerhud_items',
            ['blockinstanceid' => $restoredblock->id, 'name' => 'PlayerCoin']
        );
        $this->assertNotFalse($restoredcoin, 'PlayerCoin item must be restored.');

        $restoreddrop = $DB->get_record(
            'block_playerhud_drops',
            ['blockinstanceid' => $restoredblock->id, 'itemid' => $restoredcoin->id]
        );
        $this->assertNotFalse($restoreddrop, 'Treasure Vault drop must be restored.');
        $this->assertSame(
            1500,
            (int) $restoreddrop->value,
            'Drop value must survive backup/restore, not reset to the DEFAULT of 1.'
        );

        $restoredstack = $DB->get_record('block_playerhud_stack', [
            'userid' => $student->id,
            'itemid' => $restoredcoin->id,
        ]);
        $this->assertNotFalse($restoredstack, 'Item quantity balance must be restored.');
        $this->assertSame(1500, (int) $restoredstack->qty, 'Restored balance must keep its exact quantity.');

        $restoredstacklog = $DB->get_record('block_playerhud_stack_log', [
            'userid' => $student->id,
            'itemid' => $restoredcoin->id,
        ]);
        $this->assertNotFalse($restoredstacklog, 'Item quantity ledger entry must be restored.');
        $this->assertSame(1500, (int) $restoredstacklog->delta, 'Ledger delta must be preserved.');
        $this->assertSame(
            1700000000,
            (int) $restoredstacklog->timerevoked,
            'A revoked grant must stay revoked after restore, or it could be revoked a second time.'
        );
        $this->assertSame(
            (int) $restoreddrop->id,
            (int) $restoredstacklog->dropid,
            'Ledger entry dropid must be remapped to the restored drop, not the old one.'
        );

        // 9. Security-audit finding: a trade's groupid/grouping restriction, an item/quest's
        // required_class_id and a TYPE_CHAPTER quest's requirement must all be remapped to
        // their restored counterparts, never left pointing at whatever old numeric ID happens
        // to exist in the target course.
        $restoredgroup = $DB->get_record('groups', ['courseid' => $newcourse->id, 'name' => 'Alpha Group']);
        $this->assertNotFalse($restoredgroup, 'Group must be restored.');
        $this->assertNotSame((int) $restrictedgroup->id, (int) $restoredgroup->id, 'Group must get a new id.');

        $restoredgrouptrade = $DB->get_record(
            'block_playerhud_trades',
            ['blockinstanceid' => $restoredblock->id, 'name' => 'Group-Restricted Trade']
        );
        $this->assertNotFalse($restoredgrouptrade, 'Group-restricted trade must be restored.');
        // Stored without a code, as in a backup made before codes were stored: its shortcodes carry
        // the code derived from the source id, so that is the code the restored trade must get.
        $this->assertSame(
            utils::legacy_trade_code((int) $grouptradeid, $restoredgrouptrade->timecreated),
            $restoredgrouptrade->code
        );
        $this->assertSame(
            (int) $restoredgroup->id,
            (int) $restoredgrouptrade->groupid,
            'Trade groupid must be remapped to the restored group, not the old site-wide id.'
        );

        $restoredgrouping = $DB->get_record(
            'groupings',
            ['courseid' => $newcourse->id, 'name' => 'Alpha Grouping']
        );
        $this->assertNotFalse($restoredgrouping, 'Grouping must be restored.');
        $this->assertNotSame(
            (int) $restrictedgrouping->id,
            (int) $restoredgrouping->id,
            'Grouping must get a new id.'
        );

        $restoredgroupingtrade = $DB->get_record(
            'block_playerhud_trades',
            ['blockinstanceid' => $restoredblock->id, 'name' => 'Grouping-Restricted Trade']
        );
        $this->assertNotFalse($restoredgroupingtrade, 'Grouping-restricted trade must be restored.');
        $this->assertSame(
            -(int) $restoredgrouping->id,
            (int) $restoredgroupingtrade->groupid,
            'Trade groupid must be remapped to the restored grouping, keeping the negative sign.'
        );

        $restoredwizardclass = $DB->get_record(
            'block_playerhud_classes',
            ['blockinstanceid' => $restoredblock->id, 'name' => 'Wizard']
        );
        $this->assertSame(
            (string) $restoredwizardclass->id,
            $restoredscrollitem->required_class_id,
            'Item required_class_id must be remapped to the restored class, not the old id.'
        );

        $restoredactivityclassquest = $DB->get_record(
            'block_playerhud_quests',
            ['blockinstanceid' => $restoredblock->id, 'name' => 'Ler a Página Sagrada']
        );
        $this->assertSame(
            (string) $restoredwizardclass->id,
            $restoredactivityclassquest->required_class_id,
            'Quest required_class_id must be remapped to the restored class, not the old id.'
        );

        $restoredchapterquest = $DB->get_record(
            'block_playerhud_quests',
            ['blockinstanceid' => $restoredblock->id, 'name' => 'Finish the Beginning']
        );
        $this->assertNotFalse($restoredchapterquest, 'TYPE_CHAPTER quest must be restored.');
        $this->assertSame(
            (int) $restoredchapter->id,
            (int) $restoredchapterquest->requirement,
            'TYPE_CHAPTER quest requirement must be remapped to the restored chapter, not the old id.'
        );

        $restorednode = $DB->get_record(
            'block_playerhud_story_nodes',
            ['chapterid' => $restoredchapter->id, 'is_start' => 1],
            '*',
            MUST_EXIST
        );
        $progress = $DB->get_record(
            'block_playerhud_rpg_progress',
            ['blockinstanceid' => $restoredblock->id, 'userid' => $student->id],
            '*',
            MUST_EXIST
        );
        $this->assertSame(3, (int) $progress->karma);
        $this->assertSame(
            [(int) $restoredchapter->id => [(int) $restorednode->id]],
            json_decode($progress->current_nodes, true),
            'Story path must follow the restored chapter and scene, and drop what was not restored.'
        );
        $this->assertSame(
            [(int) $restoredchapter->id],
            json_decode($progress->completed_chapters, true),
            'Completed chapters must follow the restored chapter.'
        );
    }

    /**
     * A backup that still carries the AI keys versions 1.0.0 to 1.1.1 kept in the block configuration
     * restores without them, keeping the other settings. The core restores configdata before the
     * plugin's own step, which removes the keys.
     */
    public function test_restore_drops_the_legacy_ai_keys_from_the_block_configuration(): void {
        global $CFG, $DB;

        $this->resetAfterTest(true);
        $this->setAdminUser();
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $admin = get_admin();

        $course = $this->getDataGenerator()->create_course();
        $DB->insert_record('block_instances', (object) [
            'blockname'         => 'playerhud',
            'parentcontextid'   => \context_course::instance($course->id)->id,
            'showinsubcontexts' => 0,
            'pagetypepattern'   => 'course-view-*',
            'defaultregion'     => 'side-pre',
            'defaultweight'     => 0,
            'configdata'        => base64_encode(serialize((object) [
                'enable_items' => 1,
                'apikey_gemini' => 'legacy-gemini',
                'apikey_groq' => 'legacy-groq',
            ])),
            'timecreated'       => time(),
            'timemodified'      => time(),
        ]);

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $admin->id
        );
        $bc->execute_plan();
        $backupfile = $bc->get_results()['backup_destination'];
        $bc->destroy();

        $newcourse = $this->getDataGenerator()->create_course();
        $tempdir = \restore_controller::get_tempdir_name($newcourse->id, $admin->id);
        $backupfile->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), make_backup_temp_directory($tempdir));
        $rc = new \restore_controller(
            $tempdir,
            $newcourse->id,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $admin->id,
            \backup::TARGET_EXISTING_ADDING
        );
        $rc->execute_precheck();
        $rc->execute_plan();
        $rc->destroy();

        $configdata = $DB->get_field(
            'block_instances',
            'configdata',
            ['blockname' => 'playerhud', 'parentcontextid' => \context_course::instance($newcourse->id)->id],
            MUST_EXIST
        );
        $this->assertSame(['enable_items' => 1], (array) unserialize_object(base64_decode($configdata)));
    }
}
