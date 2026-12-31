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

namespace block_playerhud\local;

use advanced_testcase;

/**
 * Tests for the local_latepenalty compatibility bridge.
 *
 * Both assertions hold on every local_latepenalty release the block supports, so the same test
 * exercises whichever deadline API the installed release ships.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\local\latepenalty_bridge
 */
final class latepenalty_bridge_test extends advanced_testcase {
    /**
     * Skip when local_latepenalty is not installed, as the other integration tests do.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);

        if (!class_exists('\local_latepenalty\recalculator')) {
            $this->markTestSkipped('Requires local_latepenalty.');
        }
    }

    /**
     * Course module record in the shape the bridge expects (modname set).
     *
     * @param \stdClass $module Module record returned by the data generator.
     * @return \stdClass
     */
    private function cm_record(\stdClass $module): \stdClass {
        $cm = get_fast_modinfo($module->course)->get_cm($module->cmid);
        $record = $cm->get_course_module_record();
        $record->modname = $cm->modname;
        return $record;
    }

    /**
     * An activity with a due date reports it as the student's deadline.
     */
    public function test_get_deadline_returns_the_activity_due_date(): void {
        $course  = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $duedate = time() + DAYSECS;
        $assign  = $this->getDataGenerator()->create_module('assign', [
            'course'  => $course->id,
            'duedate' => $duedate,
        ]);

        $this->assertSame($duedate, latepenalty_bridge::get_deadline($this->cm_record($assign), (int) $student->id));
    }

    /**
     * An activity with no due date has no deadline, instead of a zero timestamp.
     */
    public function test_get_deadline_returns_null_without_a_due_date(): void {
        $course  = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign  = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $this->assertNull(latepenalty_bridge::get_deadline($this->cm_record($assign), (int) $student->id));
    }

    /**
     * Only enabled rules of the activities asked for are returned, keyed by activity.
     */
    public function test_get_enabled_rules_ignores_disabled_and_other_activities(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $cmids = [];
        foreach (['enabled' => 1, 'disabled' => 0, 'other' => 1] as $name => $enabled) {
            $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
            $cmids[$name] = (int) $assign->cmid;
            $DB->set_field('local_latepenalty_rules', 'enabled', $enabled, ['cmid' => $assign->cmid]);
        }

        $rules = latepenalty_bridge::get_enabled_rules([$cmids['enabled'], $cmids['disabled']]);

        $this->assertSame([$cmids['enabled']], array_keys($rules));
        $this->assertSame([], latepenalty_bridge::get_enabled_rules([]));
    }

    /**
     * The first extension starts from the due date, the next one from the deadline already extended.
     */
    public function test_extend_deadline_adds_to_the_deadline_the_student_has(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $duedate = time() + DAYSECS;
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'duedate' => $duedate]);
        $cm = $this->cm_record($assign);

        $this->assertSame($duedate + (2 * DAYSECS), latepenalty_bridge::extend_deadline($cm, (int) $student->id, 2));
        $this->assertSame($duedate + (5 * DAYSECS), latepenalty_bridge::extend_deadline($cm, (int) $student->id, 3));

        $overrides = $DB->get_records('local_latepenalty_overrides', ['cmid' => $cm->id, 'userid' => $student->id]);
        $this->assertCount(1, $overrides);
        $this->assertSame($duedate + (5 * DAYSECS), (int) reset($overrides)->deadline);
    }
}
