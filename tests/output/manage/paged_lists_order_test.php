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
 * Tests for the order of the paged lists.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\output\manage;

use advanced_testcase;
use block_playerhud\local\audit_log;
use moodle_url;

/**
 * Every paged list ends its order with a unique column. Rows that tie on the column the teacher sorts by (items with the
 * default XP, quests of one type, log rows of one second) have no defined order otherwise, and each page is a separate
 * query: the database may then show a row on two pages and another on none. A database does not reproduce that on
 * demand, so the tests read the query each list sends.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\output\manage\tab_items
 * @covers     \block_playerhud\output\manage\tab_quests
 * @covers     \block_playerhud\output\manage\tab_reports
 * @covers     \block_playerhud\local\audit_log
 */
final class paged_lists_order_test extends advanced_testcase {
    /** @var \stdClass Course with the block. */
    private \stdClass $course;

    /** @var int Block instance ID. */
    private int $instanceid;

    #[\Override]
    protected function setUp(): void {
        global $DB, $PAGE;

        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->course = $this->getDataGenerator()->create_course();
        $context = \context_course::instance($this->course->id);
        $this->instanceid = (int) $this->getDataGenerator()->create_block('playerhud', [
            'parentcontextid' => $context->id,
        ])->id;
        $DB->set_field('block_instances', 'configdata', base64_encode(serialize(new \stdClass())), ['id' => $this->instanceid]);
        $PAGE->set_url('/blocks/playerhud/manage.php', ['id' => $this->course->id, 'instanceid' => $this->instanceid]);
        $PAGE->set_context($context);
    }

    /**
     * Runs a callback and returns the SQL it sent with a row limit.
     *
     * @param callable $callback What renders the list.
     * @param string $table Table the paged query reads, without prefix.
     * @param bool $limited Whether the page is cut by the query (true) or from the whole list in PHP (false).
     * @return string[] The queries that read the table.
     */
    private function paged_queries(callable $callback, string $table, bool $limited = true): array {
        global $DB;

        ob_start();
        $DB->set_debug(true);
        try {
            $callback();
        } finally {
            $DB->set_debug(false);
            $log = ob_get_clean();
        }

        // Each query is printed with its parameters after it; keep the statements that read the table with a limit.
        $queries = array_filter(
            preg_split('/\n(?=SELECT )/', $log),
            fn(string $sql): bool => str_contains($sql, $table) && (!$limited || preg_match('/\bLIMIT\b/i', $sql))
        );
        $this->assertNotEmpty($queries, "No paged query read {$table}.");

        return array_values($queries);
    }

    /**
     * Asserts that each query ends its order with a unique column.
     *
     * @param string[] $queries Queries from paged_queries().
     * @param string $column The unique column, with its alias.
     * @param bool $limited Whether the queries carry the limit of the page.
     * @return void
     */
    private function assert_order_ends_with(array $queries, string $column, bool $limited = true): void {
        foreach ($queries as $sql) {
            $this->assertMatchesRegularExpression(
                '/ORDER BY[^\n]*' . preg_quote($column, '/') . ' (ASC|DESC)' . ($limited ? '\s+LIMIT' : '\s*$') . '/im',
                $sql
            );
        }
    }

    /**
     * Sort columns of the item list.
     *
     * @return array[]
     */
    public static function item_sort_provider(): array {
        return [['xp', 'ASC'], ['name', 'DESC'], ['enabled', 'ASC']];
    }

    /**
     * The item list breaks ties by the item id.
     *
     * @dataProvider item_sort_provider
     * @param string $sort Sort column.
     * @param string $dir Direction.
     */
    public function test_item_list_breaks_ties_by_id(string $sort, string $dir): void {
        $tab = new tab_items($this->instanceid, (int) $this->course->id, $sort, $dir);
        $queries = $this->paged_queries(fn() => $tab->display(), 'block_playerhud_items');

        $this->assert_order_ends_with($queries, ', id');
    }

    /**
     * The list of every drop, cut into pages from the whole list, breaks ties by the drop id: each page reads the list
     * again.
     */
    public function test_drop_list_breaks_ties_by_id(): void {
        $tab = new tab_items($this->instanceid, (int) $this->course->id);
        $method = new \ReflectionMethod($tab, 'render_all_drops_view');
        $method->setAccessible(true);
        $queries = $this->paged_queries(
            fn() => $method->invoke($tab, new moodle_url('/blocks/playerhud/manage.php')),
            'ORDER BY i.name',
            false
        );

        $this->assert_order_ends_with($queries, 'd.id', false);
    }

    /**
     * The quest list breaks ties by the quest id.
     */
    public function test_quest_list_breaks_ties_by_id(): void {
        foreach (['type', 'enabled', 'name'] as $sort) {
            $tab = new tab_quests($this->instanceid, (int) $this->course->id, $sort, 'ASC');
            $queries = $this->paged_queries(fn() => $tab->display(), 'block_playerhud_quests');
            $this->assert_order_ends_with($queries, 'q.id');
        }
    }

    /**
     * The student report breaks ties by the user id, in each of its orders.
     */
    public function test_student_report_breaks_ties_by_user(): void {
        global $PAGE;

        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        \block_playerhud\game::get_player($this->instanceid, (int) $student->id);
        $url = new moodle_url('/blocks/playerhud/manage.php');
        foreach (['student', 'xp', 'items'] as $sort) {
            $tab = new tab_reports($this->instanceid, (int) $this->course->id, $sort, 'ASC');
            $method = new \ReflectionMethod($tab, 'get_students_data');
            $method->setAccessible(true);
            $queries = $this->paged_queries(
                fn() => $method->invoke($tab, 100, 20, $PAGE->get_renderer('core'), $url),
                'block_playerhud_user'
            );
            $this->assert_order_ends_with($queries, 'u.id');
        }
    }

    /**
     * The AI log breaks ties by the log id.
     */
    public function test_ai_log_breaks_ties_by_id(): void {
        global $PAGE;

        $tab = new tab_reports($this->instanceid, (int) $this->course->id);
        $method = new \ReflectionMethod($tab, 'get_ai_logs');
        $method->setAccessible(true);
        $queries = $this->paged_queries(
            fn() => $method->invoke($tab, 0, 0, new moodle_url('/blocks/playerhud/manage.php'), $PAGE->get_renderer('core')),
            'block_playerhud_ai_logs'
        );

        $this->assert_order_ends_with($queries, ', id');
    }

    /**
     * The history of a student, shown to them and to the teacher, breaks ties by the unique id of each row.
     */
    public function test_history_breaks_ties_by_row(): void {
        global $PAGE, $USER;

        foreach (['timecreated', 'event_type', 'xp_gained'] as $sort) {
            $queries = $this->paged_queries(
                fn() => audit_log::get_logs(
                    $this->instanceid,
                    (int) $USER->id,
                    0,
                    $sort,
                    'DESC',
                    '',
                    '',
                    0,
                    new moodle_url('/blocks/playerhud/view.php'),
                    $PAGE->get_renderer('core')
                ),
                'block_playerhud_inventory'
            );
            $this->assert_order_ends_with($queries, 'uniqueid');
        }
    }
}
