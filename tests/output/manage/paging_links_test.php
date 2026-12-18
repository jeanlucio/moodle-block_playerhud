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
     * Creates items, each with one drop, named so that the name order differs from the XP order.
     *
     * @param int $count How many.
     * @return void
     */
    private function create_items(int $count): void {
        global $DB;

        $now = time();
        for ($i = 1; $i <= $count; $i++) {
            $itemid = $DB->insert_record('block_playerhud_items', [
                'blockinstanceid' => $this->instanceid,
                'name' => sprintf('Item %02d', $i),
                'xp' => $count - $i,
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
            if (($params[$pagevar] ?? null) === '1' && str_contains($href, 'manage.php')) {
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
}
