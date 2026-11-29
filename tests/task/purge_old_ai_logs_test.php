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

namespace block_playerhud\task;

use advanced_testcase;

/**
 * Tests for the scheduled task that deletes old AI log entries.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\task\purge_old_ai_logs
 */
final class purge_old_ai_logs_test extends advanced_testcase {
    /**
     * Inserts an AI log row of the given age and returns its id.
     *
     * @param int $days How many days ago it was written.
     * @return int
     */
    private function log_row(int $days): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_ai_logs', (object) [
            'blockinstanceid' => 1,
            'userid' => 2,
            'action_type' => 'item',
            'object_name' => 'Sword',
            'ai_provider' => 'groq',
            'timecreated' => time() - ($days * DAYSECS),
        ]);
    }

    /**
     * Rows older than the retention go, the others stay.
     */
    public function test_deletes_only_rows_older_than_the_retention(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('ailogretentiondays', 30, 'block_playerhud');
        $old = $this->log_row(31);
        $recent = $this->log_row(29);

        (new purge_old_ai_logs())->execute();

        $this->assertFalse($DB->record_exists('block_playerhud_ai_logs', ['id' => $old]));
        $this->assertTrue($DB->record_exists('block_playerhud_ai_logs', ['id' => $recent]));
    }

    /**
     * 0 keeps everything.
     */
    public function test_zero_keeps_everything(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('ailogretentiondays', 0, 'block_playerhud');
        $old = $this->log_row(5000);

        (new purge_old_ai_logs())->execute();

        $this->assertTrue($DB->record_exists('block_playerhud_ai_logs', ['id' => $old]));
    }

    /**
     * With no value for the setting yet, the default of 365 days applies.
     */
    public function test_default_retention_without_a_value(): void {
        global $DB;
        $this->resetAfterTest();
        unset_config('ailogretentiondays', 'block_playerhud');
        $old = $this->log_row(366);
        $recent = $this->log_row(364);

        (new purge_old_ai_logs())->execute();

        $this->assertFalse($DB->record_exists('block_playerhud_ai_logs', ['id' => $old]));
        $this->assertTrue($DB->record_exists('block_playerhud_ai_logs', ['id' => $recent]));
    }

    /**
     * The task is registered and named.
     */
    public function test_task_is_registered(): void {
        $task = \core\task\manager::get_scheduled_task(purge_old_ai_logs::class);

        $this->assertNotNull($task);
        $this->assertSame(get_string('task_purge_old_ai_logs', 'block_playerhud'), $task->get_name());
    }
}
