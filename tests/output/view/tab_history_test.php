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
 * Tests for the history tab (audit log listing with sort/filter headers).
 *
 * Had no test coverage of any kind before ITEM 3's type-hint sweep. Tests
 * export_for_template() directly rather than display(): display() reads the global
 * $OUTPUT, which in a bare PHPUnit run is still the bootstrap_renderer stand-in and
 * would fail the strict renderer_base type check — the same constraint documented
 * for the manage/ tabs, but here purely a test-harness concern (production view.php
 * always calls header() first). $output stays untyped in export_for_template()
 * itself because it is forwarded to get_audit_logs(), which requires the concrete
 * \core\output\core_renderer type — same case as header.php/tab_ranking.php.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\output\view;

use advanced_testcase;

/**
 * Tests for the history tab renderer.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\output\view\tab_history
 */
final class tab_history_test extends advanced_testcase {
    /** @var \stdClass Shared course. */
    protected $course;

    /** @var int Block instance ID. */
    protected int $instanceid;

    /** @var \stdClass Test user. */
    protected $user;

    /**
     * Create a fresh course, block instance and user for each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        $this->course = $this->getDataGenerator()->create_course();
        $this->instanceid = $this->create_block_instance();
        $this->user = $this->getDataGenerator()->create_user();
        $this->setUser($this->user);

        global $PAGE;
        $PAGE->set_url('/blocks/playerhud/view.php', ['id' => $this->course->id]);
        $PAGE->set_context(\context_course::instance($this->course->id));
    }

    /**
     * Creates a minimal block_instances row and returns its id.
     *
     * @return int The new block instance ID.
     */
    private function create_block_instance(): int {
        global $DB;
        $coursecontext = \context_course::instance($this->course->id);
        return $DB->insert_record('block_instances', (object) [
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
     * A player with no logged events still exports a well-formed empty state, with
     * all 5 sortable column headers present.
     */
    public function test_export_for_template_with_no_logs(): void {
        $_GET['id'] = $this->course->id;

        $config = new \stdClass();
        $player = (object) ['userid' => $this->user->id];
        $tab = new tab_history($config, $player, $this->instanceid);

        $data = $tab->export_for_template($this->createMock(\core\output\core_renderer::class));

        $this->assertFalse($data['has_logs']);
        $this->assertSame([], $data['logs']);
        $this->assertArrayHasKey('date', $data['headers']);
        $this->assertArrayHasKey('type', $data['headers']);
        $this->assertArrayHasKey('element', $data['headers']);
        $this->assertArrayHasKey('xp', $data['headers']);
        $this->assertArrayHasKey('details', $data['headers']);
        // The XP badges of the rows use this label; the {{#str}} helper is shadowed by "str".
        $this->assertSame(get_string('xp', 'block_playerhud'), $data['str']['xp']);
    }

    /**
     * Regression test for the security-audit finding: when inventory.source has no matching
     * report_src_<source> lang string, export_for_template() must hand the raw value to the
     * template as-is, in the detail_text key, and never pre-escape or wrap it in markup. The
     * tab_history.mustache template renders detail_text through double-mustache ({{detail_text}}),
     * which is the layer responsible for escaping — see
     * test_tab_history_template_escapes_detail_text_fallback() for proof the render step actually
     * does so.
     */
    public function test_export_for_template_passes_unknown_source_fallback_raw(): void {
        global $DB;

        $itemid = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid,
            'name'            => 'Test Item',
            'xp'              => 0,
            'enabled'         => 1,
            'tradable'        => 1,
            'secret'          => 0,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        // The inventory.source column is CHAR(20) — keep the payload within that limit.
        $payload = '<img src=x>';
        $DB->insert_record('block_playerhud_inventory', (object) [
            'userid'      => $this->user->id,
            'itemid'      => $itemid,
            'dropid'      => 0,
            'source'      => $payload,
            'timecreated' => time(),
            'xpawarded'   => 0,
        ]);

        $_GET['id'] = $this->course->id;

        $config = new \stdClass();
        $player = (object) ['userid' => $this->user->id];
        $tab = new tab_history($config, $player, $this->instanceid);

        $data = $tab->export_for_template($this->createMock(\core\output\core_renderer::class));

        $this->assertTrue($data['has_logs']);
        $this->assertSame($payload, $data['logs'][0]['detail_text']);
    }

    /**
     * The tab_history.mustache template must escape detail_text itself, since it is the only
     * layer standing between a future unescaped upstream value and the DOM. A stray '<'/'>' in
     * an unrecognised inventory.source value (e.g. a future third-party integrator's tag) must
     * never be interpreted as markup once rendered.
     */
    public function test_tab_history_template_escapes_detail_text_fallback(): void {
        global $OUTPUT;

        $payload = '<img src=x onerror=alert(1)>';
        $html = $OUTPUT->render_from_template('block_playerhud/tab_history', [
            'str' => [
                'desc' => 'Desc',
                'search_any' => 'Search',
                'btn_showall' => 'Show all',
                'btn_showpaged' => 'Show paged',
                'empty' => 'No logs.',
                'col_num' => '#',
            ],
            'showall' => false,
            'url_toggle_showall' => '#',
            'has_logs' => true,
            'headers' => [
                'date' => ['url' => '#', 'label' => 'Date', 'icon_class' => 'fa-sort'],
                'type' => ['url' => '#', 'label' => 'Type', 'icon_class' => 'fa-sort'],
                'element' => ['url' => '#', 'label' => 'Element', 'icon_class' => 'fa-sort'],
                'xp' => ['url' => '#', 'label' => 'XP', 'icon_class' => 'fa-sort'],
                'details' => ['url' => '#', 'label' => 'Details', 'icon_class' => 'fa-sort'],
            ],
            'logs' => [[
                'counter' => 1,
                'date' => '10 Jan 2026',
                'badge_class' => 'bg-primary',
                'badge_text' => 'Item',
                'is_image_icon' => false,
                'icon_url' => '',
                'icon_emoji' => '',
                'object_name' => 'Test',
                'qty' => 0,
                'qty_positive' => false,
                'qty_negative' => false,
                'xp_gained' => 0,
                'xp_positive' => false,
                'xp_negative' => false,
                'detail_text' => $payload,
                'has_trade_cost' => false,
                'trade_cost_text' => '',
            ]],
            'paging_bar' => '',
        ]);

        $this->assertStringNotContainsString($payload, $html);
        $this->assertStringContainsString('&lt;img', $html);
    }

    /**
     * Regression test for the security-audit finding on xp_badge/qty_badge: these used to be
     * HTML strings built in PHP and emitted via triple-mustache. tab_history.mustache must now
     * build the badge markup itself from xp_gained/qty plus the *_positive/*_negative flags, so
     * the sink is back under Mustache's auto-escape. Covers all three states (positive, negative,
     * zero/absent) for both badges in one render.
     */
    public function test_tab_history_template_renders_xp_and_qty_badges(): void {
        global $OUTPUT;

        $baserow = [
            'counter' => 1,
            'date' => '10 Jan 2026',
            'badge_class' => 'bg-primary',
            'badge_text' => 'Item',
            'is_image_icon' => false,
            'icon_url' => '',
            'icon_emoji' => '',
            'object_name' => 'Test',
            'detail_text' => '',
            'has_trade_cost' => false,
            'trade_cost_text' => '',
        ];

        $html = $OUTPUT->render_from_template('block_playerhud/tab_history', [
            'str' => [
                'desc' => 'Desc',
                'search_any' => 'Search',
                'btn_showall' => 'Show all',
                'btn_showpaged' => 'Show paged',
                'empty' => 'No logs.',
                'col_num' => '#',
                'xp' => 'XP',
            ],
            'showall' => false,
            'url_toggle_showall' => '#',
            'has_logs' => true,
            'headers' => [
                'date' => ['url' => '#', 'label' => 'Date', 'icon_class' => 'fa-sort'],
                'type' => ['url' => '#', 'label' => 'Type', 'icon_class' => 'fa-sort'],
                'element' => ['url' => '#', 'label' => 'Element', 'icon_class' => 'fa-sort'],
                'xp' => ['url' => '#', 'label' => 'XP', 'icon_class' => 'fa-sort'],
                'details' => ['url' => '#', 'label' => 'Details', 'icon_class' => 'fa-sort'],
            ],
            'logs' => [
                $baserow + [
                    'qty' => 3, 'qty_positive' => true, 'qty_negative' => false,
                    'xp_gained' => 50, 'xp_positive' => true, 'xp_negative' => false,
                ],
                $baserow + [
                    'qty' => -1, 'qty_positive' => false, 'qty_negative' => true,
                    'xp_gained' => -20, 'xp_positive' => false, 'xp_negative' => true,
                ],
                $baserow + [
                    'qty' => 0, 'qty_positive' => false, 'qty_negative' => false,
                    'xp_gained' => 0, 'xp_positive' => false, 'xp_negative' => false,
                ],
            ],
            'paging_bar' => '',
        ]);

        $this->assertStringContainsString(
            '<span class="badge bg-success text-white ph-text-xs ms-1">+3</span>',
            $html
        );
        $this->assertStringContainsString(
            '<span class="badge bg-danger text-white ph-text-xs ms-1">-1</span>',
            $html
        );
        $this->assertStringContainsString(
            '<span class="badge bg-success text-white ph-text-xs">+50 XP</span>',
            $html
        );
        $this->assertStringContainsString(
            '<span class="badge bg-danger text-white ph-text-xs">-20 XP</span>',
            $html
        );
        $this->assertStringContainsString('<span class="text-muted small">-</span>', $html);
    }
}
