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
 * Scheduled task that deletes old AI log entries.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\task;

/**
 * Deletes the rows of block_playerhud_ai_logs older than the configured retention period.
 *
 * Only the AI report and the diagnostics page read this table, for history; no limit or quota counts its
 * rows, so deleting old ones changes no behaviour.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class purge_old_ai_logs extends \core\task\scheduled_task {
    /** @var int Days kept when the site has no value for the setting yet, its default. */
    private const DEFAULT_DAYS = 365;

    /**
     * Returns the task name shown in the scheduled tasks admin page.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_purge_old_ai_logs', 'block_playerhud');
    }

    /**
     * Deletes the rows older than the retention period; 0 keeps them forever.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        $setting = get_config('block_playerhud', 'ailogretentiondays');
        $days = $setting === false ? self::DEFAULT_DAYS : (int) $setting;
        if ($days <= 0) {
            return;
        }

        $DB->delete_records_select('block_playerhud_ai_logs', 'timecreated < :cutoff', ['cutoff' => time() - ($days * DAYSECS)]);
    }
}
