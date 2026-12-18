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
 * Tests for the links of the paging bars.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\output\manage;

use advanced_testcase;

/**
 * The link to the next page keeps what the teacher is looking at: the view, the order and the list it belongs to. Each
 * test follows the link the page offers and reads what the next page shows.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\output\manage\tab_items
 * @covers     \block_playerhud\output\manage\tab_quests
 * @covers     \block_playerhud\output\manage\tab_reports
 * @covers     \block_playerhud\output\view\tab_history
 * @covers     \block_playerhud\local\audit_log
 */
final class paging_links_test extends advanced_testcase {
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

    #[\Override]
    protected function tearDown(): void {
        $_GET = [];
        parent::tearDown();
    }

    /**
     * Creates items, each with one drop. The XP grows with the number in the name, so the second page of the default
     * order (XP ascending) and that of the name in descending order hold different items.
     *
     * @param int $count How many.
     * @return int[] Item IDs, by number.
     */
    private function create_items(int $count): array {
        global $DB;

        $now = time();
        $itemids = [];
        for ($i = 1; $i <= $count; $i++) {
            $itemids[$i] = $itemid = $DB->insert_record('block_playerhud_items', [
                'blockinstanceid' => $this->instanceid,
                'name' => sprintf('Item %02d', $i),
                'xp' => $i,
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
            $DB->insert_record('block_playerhud_drops', [
                'blockinstanceid' => $this->instanceid,
                'itemid' => $itemid,
                'name' => sprintf('Drop %02d', $i),
                'code' => 'code' . $i,
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
        }
        return $itemids;
    }

    /**
     * Gives a student one of each item, the item with the highest number last.
     *
     * @param int[] $itemids Item IDs from create_items().
     * @return \stdClass The student.
     */
    private function create_collector(array $itemids): \stdClass {
        global $DB;

        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $now = time();
        foreach ($itemids as $i => $itemid) {
            $DB->insert_record('block_playerhud_inventory', [
                'userid' => $student->id,
                'itemid' => $itemid,
                'source' => 'map',
                'timecreated' => $now - 1000 + $i,
            ]);
        }
        return $student;
    }

    /**
     * Returns the parameters of the link to the second page.
     *
     * @param string $html Rendered page.
     * @param string $pagevar Parameter that carries the page.
     * @return array Parameters of the link, as the next request would receive them.
     */
    private function second_page_link(string $html, string $pagevar = 'page'): array {
        preg_match_all('/href="([^"]+)"/', $html, $matches);
        foreach ($matches[1] as $href) {
            $query = parse_url(html_entity_decode($href), PHP_URL_QUERY) ?? '';
            parse_str($query, $params);
            if (($params[$pagevar] ?? null) === '1' && str_contains($href, '/blocks/playerhud/')) {
                return $params;
            }
        }
        $this->fail("No link to the second page through {$pagevar}.");
    }

    /**
     * The second page of the list of all drops shows the drops after the first page, not the item list.
     */
    public function test_all_drops_link_stays_on_the_drops(): void {
        $this->create_items(31);
        $_GET = ['action' => 'alldrops'];
        $html = (new tab_items($this->instanceid, (int) $this->course->id))->display();

        $_GET = $this->second_page_link($html);
        $next = (new tab_items($this->instanceid, (int) $this->course->id))->display();

        $this->assertSame('alldrops', $_GET['action'] ?? '');
        $this->assertStringContainsString('Drop 31', $next);
        $this->assertStringNotContainsString('Drop 01', $next);
    }

    /**
     * The second page of the items sorted by name keeps that order.
     */
    public function test_item_list_link_keeps_the_order(): void {
        $this->create_items(31);
        $html = (new tab_items($this->instanceid, (int) $this->course->id, 'name', 'DESC'))->display();

        $_GET = $this->second_page_link($html);
        $next = (new tab_items($this->instanceid, (int) $this->course->id, $_GET['sort'] ?? '', $_GET['dir'] ?? ''))->display();

        $this->assertStringContainsString('Item 01', $next);
        $this->assertStringNotContainsString('Item 31', $next);
    }

    /**
     * The second page of the quests sorted by name in descending order keeps that order.
     */
    public function test_quest_list_link_keeps_the_order(): void {
        global $DB;

        $now = time();
        for ($i = 1; $i <= 31; $i++) {
            $DB->insert_record('block_playerhud_quests', [
                'blockinstanceid' => $this->instanceid,
                'name' => sprintf('Quest %02d', $i),
                'requirement' => '1',
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
        }
        $html = (new tab_quests($this->instanceid, (int) $this->course->id, 'name', 'DESC'))->display();

        $_GET = $this->second_page_link($html);
        $next = (new tab_quests($this->instanceid, (int) $this->course->id, $_GET['sort'] ?? '', $_GET['dir'] ?? ''))->display();

        $this->assertStringContainsString('Quest 01', $next);
        $this->assertStringNotContainsString('Quest 31', $next);
    }

    /**
     * The second page of a student's history in the teacher's report keeps the order the teacher chose.
     */
    public function test_student_history_link_keeps_the_order(): void {
        $student = $this->create_collector($this->create_items(31));
        $_GET = ['r_userid' => $student->id, 'audit_sort' => 'object_name', 'audit_dir' => 'ASC'];
        $html = (new tab_reports($this->instanceid, (int) $this->course->id))->display();

        $_GET = $this->second_page_link($html);
        $page = (new tab_reports($this->instanceid, (int) $this->course->id))->display();
        // The report also names items in its summary and in the item selector: read the history table alone.
        $this->assertSame(1, preg_match('#<table class="table table-hover table-striped bg-white.*?</table>#s', $page, $table));
        $next = $table[0];

        $this->assertStringContainsString('Item 31', $next);
        $this->assertStringNotContainsString('Item 01', $next);
    }

    /**
     * The second page of the student's own history keeps the order the student chose.
     */
    public function test_history_tab_link_keeps_the_order(): void {
        global $PAGE;

        $student = $this->create_collector($this->create_items(31));
        $this->setUser($student);
        $PAGE->set_url('/blocks/playerhud/view.php', ['id' => $this->course->id]);
        $output = $PAGE->get_renderer('core');
        $player = (object) ['userid' => $student->id];
        $tab = new \block_playerhud\output\view\tab_history(new \stdClass(), $player, $this->instanceid);

        $_GET = ['id' => $this->course->id, 'sort' => 'object_name', 'dir' => 'ASC'];
        $data = $tab->export_for_template($output);

        $_GET = $this->second_page_link($data['paging_bar']);
        $next = json_encode($tab->export_for_template($output)['logs']);

        $this->assertStringContainsString('Item 31', $next);
        $this->assertStringNotContainsString('Item 01', $next);
    }

    /**
     * The AI log pages through its own parameter and leaves the list above where the teacher left it.
     */
    public function test_ai_log_link_moves_the_ai_log_alone(): void {
        global $DB;

        $student = $this->create_collector($this->create_items(31));
        $now = time();
        for ($i = 1; $i <= 31; $i++) {
            $DB->insert_record('block_playerhud_ai_logs', [
                'blockinstanceid' => $this->instanceid,
                'userid' => get_admin()->id,
                'action_type' => 'item',
                'object_name' => sprintf('Generated %02d', $i),
                'ai_provider' => 'groq',
                'timecreated' => $now - $i,
            ]);
        }
        // The teacher is on the second page of a student's history sorted by name.
        $_GET = ['r_userid' => $student->id, 'audit_sort' => 'object_name', 'audit_dir' => 'ASC', 'page' => 1];
        $html = (new tab_reports($this->instanceid, (int) $this->course->id))->display();

        $_GET = $this->second_page_link($html, 'ai_page');
        $next = (new tab_reports($this->instanceid, (int) $this->course->id))->display();

        $this->assertStringContainsString('Generated 31', $next);
        $this->assertStringNotContainsString('Generated 01', $next);
        $this->assertSame(1, preg_match('#<table class="table table-hover table-striped bg-white.*?</table>#s', $next, $table));
        $this->assertStringContainsString('Item 31', $table[0]);
        $this->assertStringNotContainsString('Item 01', $table[0]);
    }
}
