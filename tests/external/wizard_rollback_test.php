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
 * Tests for the wizard_rollback web service.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\external;

use block_playerhud\tests\external\external_base_testcase;
use block_playerhud\local\wizard;
use core_external\external_api;

/**
 * Tests for the wizard_rollback web service — the WS entry point around
 * {@see \block_playerhud\local\wizard::rollback()}, whose own logic is already covered directly.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\external\wizard_rollback
 */
final class wizard_rollback_test extends external_base_testcase {
    /**
     * A finished run's generated item is deleted and the reported count matches the number
     * of objects the run recorded.
     */
    public function test_wizard_rollback_deletes_generated_objects(): void {
        global $DB, $USER;

        $itemid = $this->create_item($this->instanceid, 'Wizard Item')->id;
        $runid  = wizard::start_run($this->instanceid, (int) $USER->id, ['items']);
        wizard::record_objects($runid, 'block_playerhud_items', [$itemid]);
        wizard::finish_run($runid, 'done');

        $result = wizard_rollback::execute($this->instanceid, $this->course->id, $runid);

        $cleaned = external_api::clean_returnvalue(wizard_rollback::execute_returns(), $result);
        $this->assertTrue($cleaned['success']);
        $this->assertSame(1, $cleaned['deleted']);
        $this->assertFalse($DB->record_exists('block_playerhud_items', ['id' => $itemid]));
    }

    /**
     * A run that belongs to another existing block instance must never be rolled back through
     * this entry point, even by a user who manages the instance they pass: the run is looked up
     * by the instance the caller was authorised for, and the other instance's objects stay.
     */
    public function test_wizard_rollback_rejects_a_run_of_another_instance(): void {
        global $DB, $USER;

        $otherinstance = $this->create_block_instance();
        $otheritemid = $this->create_item($otherinstance, 'Foreign Wizard Item')->id;
        $foreignrunid = wizard::start_run($otherinstance, (int) $USER->id, ['items']);
        wizard::record_objects($foreignrunid, 'block_playerhud_items', [$otheritemid]);
        wizard::finish_run($foreignrunid, 'done');

        try {
            wizard_rollback::execute($this->instanceid, $this->course->id, $foreignrunid);
            $this->fail('Expected a dml_missing_record_exception for a run of another instance.');
        } catch (\dml_missing_record_exception $e) {
            $this->assertTrue($DB->record_exists('block_playerhud_items', ['id' => $otheritemid]));
            $this->assertSame(
                'done',
                $DB->get_field('block_playerhud_wizard_runs', 'status', ['id' => $foreignrunid])
            );
        }
    }

    /**
     * An instance id that does not exist is rejected as well, before anything else runs.
     */
    public function test_wizard_rollback_rejects_a_missing_instance(): void {
        global $USER;

        $runid = wizard::start_run($this->instanceid, (int) $USER->id, ['items']);

        $this->expectException(\dml_missing_record_exception::class);
        wizard_rollback::execute($this->instanceid + 999, $this->course->id, $runid);
    }

    /**
     * A course that is not the one of the block is refused before anything is deleted: the shortcodes of the run could
     * not be taken out of the activities, and the record of where they are would be lost with it.
     */
    public function test_wizard_rollback_rejects_a_mismatched_courseid(): void {
        global $DB, $USER;

        $itemid = $this->create_item($this->instanceid, 'Wizard Item')->id;
        $runid  = wizard::start_run($this->instanceid, (int) $USER->id, ['items']);
        wizard::record_objects($runid, 'block_playerhud_items', [$itemid]);
        wizard::finish_run($runid, 'done');
        $othercourse = $this->getDataGenerator()->create_course();

        try {
            wizard_rollback::execute($this->instanceid, (int) $othercourse->id, $runid);
            $this->fail('Expected an access error for a course that is not the one of the block.');
        } catch (\moodle_exception $e) {
            $this->assertSame('accessdenied', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('block_playerhud_items', ['id' => $itemid]));
        $this->assertSame('done', $DB->get_field('block_playerhud_wizard_runs', 'status', ['id' => $runid]));
    }

    /**
     * A student without block/playerhud:manage must be rejected.
     */
    public function test_wizard_rollback_requires_manage_capability(): void {
        global $USER;

        $runid = wizard::start_run($this->instanceid, (int) $USER->id, ['items']);

        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $this->setUser($student);

        $this->expectException(\required_capability_exception::class);
        wizard_rollback::execute($this->instanceid, $this->course->id, $runid);
    }

    /**
     * An undo waits for the step that is still running, and so deletes what it created in the meantime. The lock
     * is given back.
     */
    public function test_wizard_rollback_deletes_what_a_running_step_created_while_it_waited(): void {
        global $DB, $USER;

        $runid = wizard::start_run($this->instanceid, (int) $USER->id, ['items']);
        \block_playerhud\tests\recording_lock_factory::start(function () use ($runid): void {
            wizard::record_objects($runid, 'block_playerhud_items', [$this->create_item($this->instanceid, 'Late')->id]);
        });

        $result = wizard_rollback::execute($this->instanceid, $this->course->id, $runid);

        $this->assertSame(1, $result['deleted']);
        $this->assertSame(0, $DB->count_records('block_playerhud_items', ['blockinstanceid' => $this->instanceid]));

        // The file lock factory is not reentrant: the key is free only if it was released.
        $lock = \core\lock\lock_config::get_lock_factory('block_playerhud')
            ->get_lock('wizard_run_' . $runid . '_inst_' . $this->instanceid, 0);
        $this->assertNotFalse($lock);
        $lock->release();
    }
}
