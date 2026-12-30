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
 * Tests for the reports tab renderer (KPIs, charts, quest stats, audit drill-down).
 *
 * Had no test coverage of any kind before ITEM 3's type-hint sweep.
 * export_for_template()'s $output parameter stays untyped on purpose — see the
 * bootstrap_renderer case log in moodle-lessons.md — which is precisely why
 * display() (unlike display() on files where $output IS typed renderer_base) can
 * be exercised directly here: with no native type hint to violate, passing the
 * still-bootstrap_renderer global $OUTPUT through does not throw a TypeError.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\output\manage;

use advanced_testcase;

/**
 * Tests for the reports tab renderer.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\output\manage\tab_reports
 * @covers     \block_playerhud\local\external_items
 */
final class tab_reports_test extends advanced_testcase {
    /** @var \stdClass Shared course. */
    protected $course;

    /** @var int Block instance ID. */
    protected int $instanceid;

    /**
     * Create a fresh course, block instance and logged-in teacher for each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        $this->course = $this->getDataGenerator()->create_course();
        $this->instanceid = $this->create_block_instance();
        $this->setUser($this->getDataGenerator()->create_user());

        global $PAGE;
        $PAGE->set_url('/blocks/playerhud/manage.php', ['id' => $this->course->id]);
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
     * A mocked core_renderer, satisfying both the outer renderer_base type check and
     * get_ai_logs()/get_audit_logs()'s own core_renderer|bootstrap_renderer union for
     * paging_bar().
     *
     * @return \core_renderer
     */
    private function mock_output(): \core_renderer {
        $output = $this->createMock(\core_renderer::class);
        $output->method('paging_bar')->willReturn('');
        return $output;
    }

    /**
     * Inserts an AI log row directly and returns its id.
     *
     * @param int $timecreated Creation timestamp, to control ordering.
     * @param string $actiontype Stored action type.
     * @return int The new log row id.
     */
    private function create_ai_log(int $timecreated, string $actiontype = 'item'): int {
        global $DB;
        return $DB->insert_record('block_playerhud_ai_logs', (object) [
            'blockinstanceid' => $this->instanceid,
            'userid'          => 2,
            'action_type'     => $actiontype,
            'object_name'     => 'Widget',
            'ai_provider'     => 'Gemini',
            'timecreated'     => $timecreated,
        ]);
    }

    /**
     * An instance with no players/items/quests still exports a well-formed summary
     * with the audit drill-down inactive, instead of crashing.
     */
    public function test_export_for_template_empty_instance(): void {
        $tab = new tab_reports($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->mock_output());

        $this->assertFalse($data['is_audit']);
        $this->assertArrayHasKey('kpis', $data);
        $this->assertArrayHasKey('charts', $data);
        $this->assertArrayHasKey('quest_stats', $data);
        $this->assertArrayHasKey('user_selector', $data);
    }

    /**
     * The audit user selector omits email from every option's label once the site removes
     * it from showuseridentity, mirroring what the participants list already does.
     */
    public function test_export_for_template_user_selector_omits_email_when_hidden_by_site_policy(): void {
        $this->setAdminUser();
        set_config('showuseridentity', 'idnumber');

        $student = $this->getDataGenerator()->create_user(['email' => 'ana@example.com']);
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        global $DB;
        $DB->insert_record('block_playerhud_user', (object) [
            'blockinstanceid' => $this->instanceid,
            'userid'          => $student->id,
            'currentxp'       => 10,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        $tab = new tab_reports($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->mock_output());

        $labels = array_column($data['user_selector']['options'], 'label');
        foreach ($labels as $label) {
            $this->assertStringNotContainsString('ana@example.com', $label);
        }
    }

    /**
     * The audit user selector lists the students the table lists: a player who left the course, one
     * whose enrolment is suspended and a teacher who played are not offered.
     */
    public function test_user_selector_lists_only_the_reported_students(): void {
        global $DB;

        [$active, $gone, $suspended] = $this->create_students([['Ana', 'Active'], ['Bia', 'Gone'], ['Caio', 'Suspended']]);
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->seed_player_xp((int) $teacher->id, 10);
        $enrol = enrol_get_plugin('manual');
        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $enrol->unenrol_user($instance, $gone->id);
        $enrol->update_user_enrol($instance, $suspended->id, ENROL_USER_SUSPENDED);

        $tab = new tab_reports($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->mock_output());

        $values = array_column(array_slice($data['user_selector']['options'], 1), 'value');
        $this->assertSame([(int) $active->id], array_map('intval', $values));
    }

    /**
     * The audit user selector lists students in the order they are actually read — collated by
     * the visible label — not by the SQL lastname/firstname order, which looks shuffled once the
     * label renders as "Firstname Lastname". The placeholder stays first.
     */
    public function test_export_for_template_user_selector_is_alphabetical_by_label(): void {
        global $DB;

        $names = [
            ['firstname' => 'Eve', 'lastname' => 'Adaga'],
            ['firstname' => 'Bob', 'lastname' => 'Arco'],
            ['firstname' => 'Alice', 'lastname' => 'Espada'],
            ['firstname' => 'Dave', 'lastname' => 'Escudo'],
        ];
        foreach ($names as $name) {
            $student = $this->getDataGenerator()->create_user($name);
            $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
            $DB->insert_record('block_playerhud_user', (object) [
                'blockinstanceid' => $this->instanceid,
                'userid'          => $student->id,
                'currentxp'       => 10,
                'timecreated'     => time(),
                'timemodified'    => time(),
            ]);
        }

        $tab = new tab_reports($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->mock_output());

        $options = $data['user_selector']['options'];
        $this->assertSame(0, $options[0]['value'], 'The placeholder option must stay first.');

        $studentlabels = array_column(array_slice($options, 1), 'label');
        $sorted = $studentlabels;
        \core_collator::asort($sorted);
        $this->assertSame(array_values($sorted), $studentlabels);
        $this->assertStringStartsWith('Alice Espada', reset($studentlabels));
    }

    /**
     * display() renders real HTML end to end, going through the global $OUTPUT, with the players
     * of the course in the student selector.
     */
    public function test_display_renders_html(): void {
        global $DB;

        $student = $this->getDataGenerator()->create_user(['firstname' => 'Alice', 'lastname' => 'Espada']);
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $DB->insert_record('block_playerhud_user', (object) [
            'blockinstanceid' => $this->instanceid,
            'userid'          => $student->id,
            'currentxp'       => 10,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        $tab = new tab_reports($this->instanceid, $this->course->id);
        $html = $tab->display();

        $this->assertMatchesRegularExpression('/<option value="' . $student->id . '"[^>]*>\s*Alice Espada/', $html);
    }

    /**
     * More than 30 AI log rows only export the first page (30) by default, newest first.
     */
    public function test_export_for_template_ai_logs_paginate_at_30(): void {
        $now = time();
        for ($i = 0; $i < 35; $i++) {
            $this->create_ai_log($now + $i);
        }

        $tab = new tab_reports($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->mock_output());

        $this->assertTrue($data['has_ai_logs']);
        $this->assertCount(30, $data['ai_logs']);
        $this->assertSame(0, $data['ai_showall']);
    }

    /**
     * ai_showall=1 returns every AI log row instead of the default 30-row page.
     */
    public function test_export_for_template_ai_logs_showall_returns_everything(): void {
        $now = time();
        for ($i = 0; $i < 35; $i++) {
            $this->create_ai_log($now + $i);
        }

        $_GET['ai_showall'] = 1;

        $tab = new tab_reports($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->mock_output());

        $this->assertSame(1, $data['ai_showall']);
        $this->assertCount(35, $data['ai_logs']);
    }

    /**
     * The AI log's action column shows a translated label for every action type the plugin
     * writes, and "Other" for an unknown one, never the internal key.
     */
    public function test_export_for_template_ai_logs_translate_action_type(): void {
        // Every action_type written to block_playerhud_ai_logs by the plugin, plus one it never writes.
        $types = ['chapter', 'chat', 'class', 'item', 'quest', 'story', 'story_outline', 'something_new'];
        $now = time();
        foreach ($types as $i => $type) {
            // Newest first in the report: give the first type the latest timestamp.
            $this->create_ai_log($now - $i, $type);
        }

        $tab = new tab_reports($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->mock_output());

        $badges = array_column($data['ai_logs'], 'action_badge');
        $expected = [];
        foreach ($types as $type) {
            $expected[] = $type === 'something_new'
                ? get_string('report_type_other', 'block_playerhud')
                : get_string('report_ai_action_' . $type, 'block_playerhud');
        }
        $this->assertSame($expected, $badges);
        $this->assertNotContains('story_outline', $badges);
        $this->assertNotContains('something_new', $badges);
    }

    /**
     * Regression test for the security-audit finding: when inventory.source has no matching
     * report_src_<source> lang string, export_for_template() must hand the raw value to the
     * template as-is, in the detail_text key, and never pre-escape or wrap it in markup. The
     * tab_reports.mustache template renders detail_text through double-mustache
     * ({{detail_text}}), which is the layer responsible for escaping — see
     * test_tab_reports_template_escapes_detail_text_fallback() for proof the render step
     * actually does so.
     */
    public function test_export_for_template_audit_drilldown_passes_unknown_source_fallback_raw(): void {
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
            'userid'      => 2,
            'itemid'      => $itemid,
            'dropid'      => 0,
            'source'      => $payload,
            'timecreated' => time(),
            'xpawarded'   => 0,
        ]);

        $_GET['r_userid'] = 2;

        $tab = new tab_reports($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->mock_output());

        $this->assertTrue($data['is_audit']);
        $this->assertNotEmpty($data['audit_logs']);
        $this->assertSame($payload, $data['audit_logs'][0]['detail_text']);
    }

    /**
     * The tab_reports.mustache template must escape detail_text itself, since it is the only
     * layer standing between a future unescaped upstream value and the DOM on the teacher's own
     * Reports tab. A stray '<'/'>' in an unrecognised inventory.source value (e.g. a future
     * third-party integrator's tag) must never be interpreted as markup once rendered.
     */
    public function test_tab_reports_template_escapes_detail_text_fallback(): void {
        global $OUTPUT;

        $payload = '<img src=x onerror=alert(1)>';
        $html = $OUTPUT->render_from_template('block_playerhud/tab_reports', [
            'is_audit' => true,
            'str' => [
                'audit' => 'Audit',
                'search_any' => 'Search',
                'btn_showall' => 'Show all',
                'btn_showpaged' => 'Show paged',
                'no_logs' => 'No logs',
                'col_num' => '#',
                'action' => 'Action',
            ],
            'str_back' => 'Back',
            'url_back' => '#',
            'showall' => false,
            'url_toggle_showall' => '#',
            'has_audit_logs' => true,
            'audit_headers' => [
                'date' => ['url' => '#', 'label' => 'Date', 'icon_class' => 'fa-sort'],
                'type' => ['url' => '#', 'label' => 'Type', 'icon_class' => 'fa-sort'],
                'element' => ['url' => '#', 'label' => 'Element', 'icon_class' => 'fa-sort'],
                'xp' => ['url' => '#', 'label' => 'XP', 'icon_class' => 'fa-sort'],
                'details' => ['url' => '#', 'label' => 'Details', 'icon_class' => 'fa-sort'],
            ],
            'audit_logs' => [[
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
                'has_revoke' => false,
            ]],
        ]);

        $this->assertStringNotContainsString($payload, $html);
        $this->assertStringContainsString('&lt;img', $html);
    }

    /**
     * Regression test for the security-audit finding on xp_badge/qty_badge: these used to be
     * HTML strings built in PHP and emitted via triple-mustache. tab_reports.mustache must now
     * build the badge markup itself from xp_gained/qty plus the *_positive/*_negative flags, so
     * the sink is back under Mustache's auto-escape. Covers all three states (positive, negative,
     * zero/absent) for both badges in one render.
     */
    public function test_tab_reports_template_renders_xp_and_qty_badges(): void {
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
            'has_revoke' => false,
        ];

        $html = $OUTPUT->render_from_template('block_playerhud/tab_reports', [
            'is_audit' => true,
            'str' => [
                'audit' => 'Audit',
                'search_any' => 'Search',
                'btn_showall' => 'Show all',
                'btn_showpaged' => 'Show paged',
                'no_logs' => 'No logs',
                'col_num' => '#',
                'action' => 'Action',
                'xp' => 'XP',
            ],
            'str_back' => 'Back',
            'url_back' => '#',
            'showall' => false,
            'url_toggle_showall' => '#',
            'has_audit_logs' => true,
            'audit_headers' => [
                'date' => ['url' => '#', 'label' => 'Date', 'icon_class' => 'fa-sort'],
                'type' => ['url' => '#', 'label' => 'Type', 'icon_class' => 'fa-sort'],
                'element' => ['url' => '#', 'label' => 'Element', 'icon_class' => 'fa-sort'],
                'xp' => ['url' => '#', 'label' => 'XP', 'icon_class' => 'fa-sort'],
                'details' => ['url' => '#', 'label' => 'Details', 'icon_class' => 'fa-sort'],
            ],
            'audit_logs' => [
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

    /**
     * The "most collected item" KPI sums how many times an item was ever granted across both
     * storage generations — legacy inventory rows and the new engine's ledger.
     */
    public function test_kpi_most_collected_item_sums_both_storage_generations(): void {
        global $DB;

        $itemid = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Diamante', 'xp' => 0,
            'enabled' => 1, 'tradable' => 1, 'secret' => 0,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        // 3 legacy rows.
        for ($i = 0; $i < 3; $i++) {
            $DB->insert_record('block_playerhud_inventory', (object) [
                'userid' => $student->id, 'itemid' => $itemid, 'dropid' => 0, 'source' => 'map',
                'timecreated' => time(), 'xpawarded' => 0,
            ]);
        }
        // 40 more via the new engine, in one grant.
        \block_playerhud\local\external_items::grant($this->instanceid, $itemid, $student->id, 40, 'teacher', true);

        $tab = new tab_reports($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->mock_output());

        $mostcollected = null;
        foreach ($data['kpis'] as $card) {
            if ($card['title'] === get_string('report_most_collected', 'block_playerhud')) {
                $mostcollected = $card;
            }
        }

        $this->assertNotNull($mostcollected);
        $this->assertSame('Diamante', $mostcollected['value']);
        $this->assertSame(
            get_string('report_collected_times', 'block_playerhud', 43),
            $mostcollected['subtitle']
        );
    }

    /**
     * Seeds a player row with the given XP.
     *
     * @param int $userid User ID.
     * @param int $xp Current XP.
     * @return void
     */
    private function seed_player_xp(int $userid, int $xp): void {
        global $DB;

        $DB->insert_record('block_playerhud_user', (object) [
            'blockinstanceid' => $this->instanceid, 'userid' => $userid, 'currentxp' => $xp,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    /**
     * Finds a KPI card by its title.
     *
     * @param array $data The template data.
     * @param string $stringkey Language string key of the card title.
     * @return array|null The card.
     */
    private function find_kpi(array $data, string $stringkey): ?array {
        foreach ($data['kpis'] as $card) {
            if ($card['title'] === get_string($stringkey, 'block_playerhud')) {
                return $card;
            }
        }

        return null;
    }

    /**
     * The "leader" and "total XP" cards, and the level chart, describe the same population as the
     * students table and the ranking: active students only. A teacher who tested the block, a
     * site admin, a student whose enrolment is suspended and someone no longer enrolled used to be
     * counted, so the card named a leader that the table right below did not list.
     */
    public function test_kpis_and_chart_count_only_active_students(): void {
        $gen = $this->getDataGenerator();
        $active = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Ativo', 'lastname' => 'Aluno']);
        $second = $gen->create_and_enrol($this->course, 'student');
        $teacher = $gen->create_and_enrol($this->course, 'editingteacher', ['firstname' => 'Prof', 'lastname' => 'Teste']);
        $suspended = $gen->create_user(['firstname' => 'Suspenso', 'lastname' => 'Aluno']);
        $gen->enrol_user($suspended->id, $this->course->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $gone = $gen->create_user(['firstname' => 'Saiu', 'lastname' => 'Aluno']);

        $this->seed_player_xp($active->id, 200);
        $this->seed_player_xp($second->id, 50);
        $this->seed_player_xp($teacher->id, 500);
        $this->seed_player_xp($suspended->id, 800);
        $this->seed_player_xp($gone->id, 900);
        $this->seed_player_xp(get_admin()->id, 1000);

        $data = (new tab_reports($this->instanceid, $this->course->id))->export_for_template($this->mock_output());

        $total = $this->find_kpi($data, 'report_total_xp');
        $leader = $this->find_kpi($data, 'report_leader');
        $this->assertStringContainsString('250', $total['value']);
        $this->assertStringContainsString('Ativo', $leader['value']);
        $this->assertSame('200 XP', $leader['subtitle']);

        $chartedstudents = array_sum(array_column($data['charts']['levels'], 'total'));
        $this->assertSame(2, $chartedstudents);
    }

    /**
     * Creates an enabled item of the instance.
     *
     * @param string $name Item name.
     * @return int The item ID.
     */
    private function create_item(string $name): int {
        global $DB;

        return $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => $name, 'xp' => 0,
            'enabled' => 1, 'tradable' => 1, 'secret' => 0,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    /**
     * Creates an enabled quest of the instance.
     *
     * @param string $name Quest name.
     * @return int The quest ID.
     */
    private function create_quest(string $name): int {
        global $DB;

        return $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => $name, 'description' => '',
            'type' => 1, 'requirement' => '1', 'req_itemid' => 0, 'reward_xp' => 10, 'reward_itemid' => 0,
            'required_class_id' => '0', 'image_todo' => '📋', 'image_done' => '🏅', 'enabled' => 1,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    /**
     * The "most collected item" card and the quest chart count the same people as the other cards: what a teacher
     * collects or completes while testing the game, and what a site admin, a suspended student or someone no longer
     * enrolled did, is left out, in both storage generations of the items.
     */
    public function test_most_collected_and_quest_chart_count_only_active_students(): void {
        global $DB;

        $gen = $this->getDataGenerator();
        $students = [$gen->create_and_enrol($this->course, 'student'), $gen->create_and_enrol($this->course, 'student')];
        $teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $suspended = $gen->create_user();
        $gen->enrol_user($suspended->id, $this->course->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $outsiders = [$teacher->id, $suspended->id, $gen->create_user()->id, get_admin()->id];

        $potion = $this->create_item('Poção');
        $key = $this->create_item('Chave dourada');
        foreach ($students as $student) {
            \block_playerhud\local\external_items::grant($this->instanceid, $potion, $student->id, 1, 'teacher', true);
        }
        foreach ($outsiders as $userid) {
            \block_playerhud\local\external_items::grant($this->instanceid, $key, $userid, 5, 'teacher', true);
            $DB->insert_record('block_playerhud_inventory', (object) [
                'userid' => $userid, 'itemid' => $key, 'dropid' => 0, 'source' => 'map',
                'timecreated' => time(), 'xpawarded' => 0,
            ]);
        }

        $done = $this->create_quest('Missão feita');
        $secret = $this->create_quest('Missão secreta');
        $DB->insert_record('block_playerhud_quest_log', (object) [
            'questid' => $done, 'userid' => $students[0]->id, 'timecreated' => time(), 'xpawarded' => 10,
        ]);
        foreach ($outsiders as $userid) {
            foreach ([$done, $secret] as $questid) {
                $DB->insert_record('block_playerhud_quest_log', (object) [
                    'questid' => $questid, 'userid' => $userid, 'timecreated' => time(), 'xpawarded' => 10,
                ]);
            }
        }

        $data = (new tab_reports($this->instanceid, $this->course->id))->export_for_template($this->mock_output());

        $mostcollected = $this->find_kpi($data, 'report_most_collected');
        $this->assertSame('Poção', $mostcollected['value']);
        $this->assertSame(get_string('report_collected_times', 'block_playerhud', 2), $mostcollected['subtitle']);

        $stats = $data['quest_stats'];
        $this->assertSame(2, $stats['total']);
        $this->assertSame(1, $stats['engaged']);
        $this->assertSame(1, $stats['total_claims']);
        $claims = array_combine(array_column($stats['quests'], 'label'), array_column($stats['quests'], 'total'));
        $this->assertSame(['Missão feita' => 1, 'Missão secreta' => 0], $claims);
    }

    /**
     * An enrolment that has ended, or that starts in the future, is not counted: the status columns stay 0 in both
     * cases, so the report looks at the dates too, as the ranking and the export do.
     */
    public function test_reports_leave_out_enrolments_outside_their_dates(): void {
        $gen = $this->getDataGenerator();
        $active = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Ativo', 'lastname' => 'Aluno']);
        $expired = $gen->create_user(['firstname' => 'Expirou', 'lastname' => 'Aluno']);
        $gen->enrol_user($expired->id, $this->course->id, 'student', 'manual', time() - (2 * DAYSECS), time() - DAYSECS);
        $future = $gen->create_user(['firstname' => 'Futuro', 'lastname' => 'Aluno']);
        $gen->enrol_user($future->id, $this->course->id, 'student', 'manual', time() + DAYSECS);
        $this->seed_player_xp($active->id, 200);
        $this->seed_player_xp($expired->id, 900);
        $this->seed_player_xp($future->id, 800);

        $data = (new tab_reports($this->instanceid, $this->course->id))->export_for_template($this->mock_output());

        $this->assertStringContainsString('200', $this->find_kpi($data, 'report_total_xp')['value']);
        $this->assertStringContainsString('Ativo', $this->find_kpi($data, 'report_leader')['value']);
        $this->assertSame(1, array_sum(array_column($data['charts']['levels'], 'total')));
        $this->assertSame([(int) $active->id], array_map('intval', array_column($data['students'], 'id')));
    }

    /**
     * The students table's total_items sums current active holdings across both storage
     * generations for an enrolled student.
     */
    public function test_students_table_total_items_sums_both_storage_generations(): void {
        global $DB;

        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');

        $legacyitem = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Iron Ore', 'xp' => 0,
            'enabled' => 1, 'tradable' => 1, 'secret' => 0,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $DB->insert_record('block_playerhud_inventory', (object) [
            'userid' => $student->id, 'itemid' => $legacyitem, 'dropid' => 0, 'source' => 'map',
            'timecreated' => time(), 'xpawarded' => 0,
        ]);
        $DB->insert_record('block_playerhud_inventory', (object) [
            'userid' => $student->id, 'itemid' => $legacyitem, 'dropid' => 0, 'source' => 'map',
            'timecreated' => time(), 'xpawarded' => 0,
        ]);

        $newitem = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Diamante', 'xp' => 0,
            'enabled' => 1, 'tradable' => 1, 'secret' => 0,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        \block_playerhud\local\external_items::grant($this->instanceid, $newitem, $student->id, 40, 'teacher', true);
        \block_playerhud\game::get_player($this->instanceid, $student->id);

        $tab = new tab_reports($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->mock_output());

        $row = null;
        foreach ($data['students'] as $studentrow) {
            if ((int) $studentrow['id'] === (int) $student->id) {
                $row = $studentrow;
            }
        }

        $this->assertNotNull($row, 'Enrolled student must appear in the students table.');
        $this->assertSame(42, (int) $row['total_items']);
    }

    /**
     * Once a new-engine grant has been revoked, its row stays in the audit drill-down as
     * history but no longer offers a revoke link — clicking it again used to strip units from
     * the student's other grants and deduct the same XP once more.
     */
    public function test_export_for_template_audit_drilldown_hides_revoke_on_revoked_grant(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $this->course->id, 'student');
        $itemid = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid,
            'name'            => 'Test Item',
            'xp'              => 10,
            'enabled'         => 1,
            'tradable'        => 1,
            'secret'          => 0,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
        $revokedid = \block_playerhud\local\external_items::grant(
            $this->instanceid,
            $itemid,
            (int) $user->id,
            1,
            'teacher',
            false
        );
        $keptid = \block_playerhud\local\external_items::grant($this->instanceid, $itemid, (int) $user->id, 2, 'map', false);
        \block_playerhud\controller\items::revoke_stack_log_entry($revokedid, $this->instanceid);

        $_GET['r_userid'] = $user->id;

        $tab = new tab_reports($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->mock_output());

        $grants = array_values(array_filter(
            $data['audit_logs'],
            static fn(array $log): bool => $log['badge_text'] === get_string('report_type_item', 'block_playerhud')
        ));
        $this->assertCount(2, $grants);
        $revokeurls = array_values(array_filter(array_column($grants, 'url_revoke')));
        $this->assertCount(1, $revokeurls, 'Only the grant still standing may offer a revoke link.');
        $this->assertStringContainsString('logid=' . $keptid, $revokeurls[0]);
    }

    /**
     * Creates enrolled students, each with a player row; XP descends with the index.
     *
     * @param array $names Optional [firstname, lastname] pairs; when empty, $count generic students.
     * @param int $count Number of students when no names are given.
     * @return array The created user objects, best XP first.
     */
    private function create_students(array $names = [], int $count = 0): array {
        global $DB;

        if (empty($names)) {
            for ($i = 1; $i <= $count; $i++) {
                $names[] = ['Student' . str_pad((string) $i, 3, '0', STR_PAD_LEFT), 'Tester'];
            }
        }

        $students = [];
        $now = time();
        foreach ($names as $i => [$first, $last]) {
            $student = $this->getDataGenerator()->create_user(['firstname' => $first, 'lastname' => $last]);
            $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
            $DB->insert_record('block_playerhud_user', (object) [
                'blockinstanceid' => $this->instanceid,
                'userid' => $student->id,
                'currentxp' => 10000 - $i,
                'ranking_visibility' => 1,
                'enable_gamification' => 1,
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
            $students[] = $student;
        }
        return $students;
    }

    /**
     * A renderer mock that records every paging_bar() call.
     *
     * @param array $calls Receives one [total, page, perpage, url] entry per call.
     * @return \core_renderer
     */
    private function recording_output(array &$calls): \core_renderer {
        $output = $this->createMock(\core_renderer::class);
        $output->method('paging_bar')->willReturnCallback(
            function ($total, $page, $perpage, $url) use (&$calls): string {
                $calls[] = [$total, $page, $perpage, $url];
                return '';
            }
        );
        return $output;
    }

    /**
     * The students table renders one page, numbers rows from the page offset and builds the
     * paging bar over the whole student count.
     */
    public function test_students_table_is_paged(): void {
        $this->create_students([], 120);
        $_GET['page'] = '1';

        $calls = [];
        $tab = new tab_reports($this->instanceid, $this->course->id, 'xp', 'DESC');
        $data = $tab->export_for_template($this->recording_output($calls));

        $this->assertCount(50, $data['students']);
        $this->assertSame(51, $data['students'][0]['counter']);
        $this->assertSame(100, $data['students'][49]['counter']);
        $this->assertSame('Student051 Tester', $data['students'][0]['fullname']);
        $this->assertContains([120, 1, tab_reports::PERPAGE], array_map(static fn($c) => array_slice($c, 0, 3), $calls));
    }

    /**
     * The last page holds the remainder, and a page past the end is clamped to it.
     */
    public function test_students_table_last_page_and_clamping(): void {
        $this->create_students([], 120);
        $_GET['page'] = '99';

        $calls = [];
        $tab = new tab_reports($this->instanceid, $this->course->id, 'xp', 'DESC');
        $data = $tab->export_for_template($this->recording_output($calls));

        $this->assertCount(20, $data['students']);
        $this->assertSame(101, $data['students'][0]['counter']);
        $this->assertSame(2, $calls[0][1]);
    }

    /**
     * Sorting by student name orders the whole list in SQL before paging.
     */
    public function test_students_table_sorting_applies_across_pages(): void {
        $this->create_students([], 60);

        $tab = new tab_reports($this->instanceid, $this->course->id, 'student', 'DESC');
        $data = $tab->export_for_template($this->mock_output());

        $this->assertSame('Student060 Tester', $data['students'][0]['fullname']);
        $this->assertCount(50, $data['students']);
    }

    /**
     * The name search matches in either name order, ignoring case, and reports an empty match.
     */
    public function test_students_search_filters_by_name(): void {
        $this->create_students([['Ana', 'Silva'], ['Bruno', 'Silva'], ['Carla', 'Souza']]);

        $_GET['s_name'] = 'silva';
        $tab = new tab_reports($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->mock_output());
        $this->assertCount(2, $data['students']);
        $this->assertTrue($data['is_searching']);

        $_GET['s_name'] = 'SOUZA carla';
        $tab = new tab_reports($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->mock_output());
        $this->assertCount(1, $data['students']);
        $this->assertSame('Carla Souza', $data['students'][0]['fullname']);

        $_GET['s_name'] = 'nobody';
        $tab = new tab_reports($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->mock_output());
        $this->assertSame([], $data['students']);
        $this->assertFalse($data['has_students']);
        $this->assertTrue($data['is_searching']);
    }

    /**
     * LIKE wildcards typed by the teacher are matched literally, not as patterns.
     */
    public function test_students_search_escapes_wildcards(): void {
        $this->create_students([['Ana', 'Silva'], ['Bruno', 'Souza']]);

        $_GET['s_name'] = '%';
        $tab = new tab_reports($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->mock_output());

        $this->assertSame([], $data['students']);
    }

    /**
     * The paging bar URL keeps the active search and sort, so changing page never drops them.
     */
    public function test_paging_url_keeps_search_and_sort(): void {
        $this->create_students([], 3);
        $_GET['s_name'] = 'Student';

        $calls = [];
        $tab = new tab_reports($this->instanceid, $this->course->id, 'student', 'ASC');
        $tab->export_for_template($this->recording_output($calls));

        $url = $calls[0][3];
        $this->assertSame('Student', $url->get_param('s_name'));
        $this->assertSame('student', $url->get_param('sort'));
        $this->assertSame('ASC', $url->get_param('dir'));
        $this->assertSame('reports', $url->get_param('tab'));
    }

    /**
     * The one-click student dropdown is offered on small courses and withheld above the cap,
     * where the search box takes over.
     */
    public function test_user_selector_is_withheld_above_the_cap(): void {
        $this->create_students([['Ana', 'Silva']]);
        $tab = new tab_reports($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->mock_output());
        $this->assertTrue($data['user_selector']['show']);
        $this->assertNotEmpty($data['user_selector']['options']);

        // The cap counts the students the table lists, so the extra players must be enrolled.
        $this->create_students([], tab_reports::SELECTOR_MAX);
        $tab = new tab_reports($this->instanceid, $this->course->id);
        $data = $tab->export_for_template($this->mock_output());
        $this->assertFalse($data['user_selector']['show']);
        $this->assertSame([], $data['user_selector']['options']);
    }

    /**
     * The real template always offers the search box, and drops the dropdown above the cap.
     */
    public function test_template_renders_search_and_hides_dropdown_on_large_courses(): void {
        global $PAGE;

        $this->create_students([['Ana', 'Silva']]);
        $renderer = $PAGE->get_renderer('core');

        $tab = new tab_reports($this->instanceid, $this->course->id);
        $html = $renderer->render_from_template('block_playerhud/tab_reports', $tab->export_for_template($this->mock_output()));
        $this->assertStringContainsString('name="s_name"', $html);
        $this->assertStringContainsString('id="r_userid"', $html);

        // The cap counts the students the table lists, so the extra players must be enrolled.
        $this->create_students([], tab_reports::SELECTOR_MAX);
        $tab = new tab_reports($this->instanceid, $this->course->id);
        $html = $renderer->render_from_template('block_playerhud/tab_reports', $tab->export_for_template($this->mock_output()));
        $this->assertStringContainsString('name="s_name"', $html);
        $this->assertStringNotContainsString('id="r_userid"', $html);
    }

    /**
     * Gives each student (i % 4) units of an item: inventory rows, plus one stacked unit for every
     * fourth student so both storage generations are summed.
     *
     * @param array $students Students in creation order.
     * @return array Expected item total keyed by full name.
     */
    private function give_items(array $students): array {
        global $DB;
        $itemid = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid, 'name' => 'Gem', 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $expected = [];
        $inventory = [];
        foreach ($students as $i => $student) {
            $units = ($i + 1) % 4;
            for ($u = 0; $u < $units; $u++) {
                $inventory[] = ['userid' => $student->id, 'itemid' => $itemid, 'source' => 'map', 'timecreated' => time()];
            }
            if (($i + 1) % 4 === 0) {
                $DB->insert_record('block_playerhud_stack', (object) [
                    'userid' => $student->id, 'itemid' => $itemid, 'qty' => 1, 'timemodified' => time(),
                ]);
                $units++;
            }
            $expected[fullname($student)] = $units;
        }
        $DB->insert_records('block_playerhud_inventory', $inventory);
        return $expected;
    }

    /**
     * On a later page the item totals belong to the students shown, whichever order is used:
     * by XP (page ids first, totals afterwards) and by items (totals computed in one query).
     */
    public function test_item_totals_on_a_later_page(): void {
        $expected = $this->give_items($this->create_students([], 60));
        $_GET['page'] = '1';

        $tab = new tab_reports($this->instanceid, $this->course->id, 'xp', 'DESC');
        $rows = $tab->export_for_template($this->mock_output())['students'];
        $this->assertCount(10, $rows);
        $this->assertSame('Student051 Tester', $rows[0]['fullname']);
        foreach ($rows as $row) {
            $this->assertEquals($expected[$row['fullname']], $row['total_items'], $row['fullname']);
        }

        $tab = new tab_reports($this->instanceid, $this->course->id, 'items', 'DESC');
        $rows = $tab->export_for_template($this->mock_output())['students'];
        $this->assertCount(10, $rows);
        $previous = PHP_INT_MAX;
        foreach ($rows as $row) {
            $this->assertEquals($expected[$row['fullname']], $row['total_items'], $row['fullname']);
            $this->assertLessThanOrEqual($previous, (int) $row['total_items']);
            $previous = (int) $row['total_items'];
        }
    }

    /**
     * A student who paused the game is shown as such where the level and the XP would be.
     */
    public function test_paused_student_is_labelled_in_the_students_table(): void {
        global $DB, $PAGE;

        $this->setAdminUser();
        foreach (['Active' => 1, 'Paused' => 0] as $lastname => $enabled) {
            $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['lastname' => $lastname]);
            $DB->insert_record('block_playerhud_user', (object) [
                'blockinstanceid'     => $this->instanceid,
                'userid'              => $student->id,
                'currentxp'           => 150,
                'enable_gamification' => $enabled,
                'timecreated'         => time(),
                'timemodified'        => time(),
            ]);
        }

        $output = $PAGE->get_renderer('core');
        $data = (new tab_reports($this->instanceid, $this->course->id))->export_for_template($output);
        $html = $output->render_from_template('block_playerhud/tab_reports', $data);

        $off = get_string('status_off', 'block_playerhud');
        $this->assertSame(1, preg_match('~<tr[^>]*>(?:(?!</tr>).)*Paused(?:(?!</tr>).)*</tr>~s', $html, $paused));
        $this->assertStringContainsString($off, strip_tags($paused[0]));
        $this->assertSame(1, preg_match('~<tr[^>]*>(?:(?!</tr>).)*Active(?:(?!</tr>).)*</tr>~s', $html, $active));
        $this->assertStringNotContainsString($off, strip_tags($active[0]));
        $this->assertStringContainsString('150', strip_tags($active[0]));
    }
}
