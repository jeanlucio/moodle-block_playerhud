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
 * Reports tab management.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\output\manage;

use renderable;
use templatable;
use moodle_url;
use block_playerhud\utils;

/**
 * Class tab_reports
 *
 * @package block_playerhud
 */
class tab_reports implements renderable, templatable {
    /** @var int Rows per page in the students table. */
    public const PERPAGE = 50;

    /** @var int Largest player count for which the one-click student dropdown is still offered. */
    public const SELECTOR_MAX = 200;

    /** @var int The block instance ID. */
    protected $instanceid;

    /** @var int The course ID. */
    protected $courseid;

    /** @var int Selected user ID for audit. */
    protected $selecteduserid;

    /** @var string Sort column for main table. */
    protected $sort;

    /** @var string Sort direction for main table. */
    protected $dir;

    /** @var string Name search applied to the students table (empty = no filter). */
    protected $search;

    /**
     * Constructor.
     *
     * @param int $instanceid
     * @param int $courseid
     * @param string $sort
     * @param string $dir
     */
    public function __construct(int $instanceid, int $courseid, string $sort = 'xp', string $dir = 'DESC') {
        $this->instanceid = $instanceid;
        $this->courseid = $courseid;
        $this->selecteduserid = optional_param('r_userid', 0, PARAM_INT);
        $this->sort = empty($sort) ? 'xp' : $sort;
        $this->dir  = strtoupper($dir) === 'ASC' ? 'ASC' : 'DESC';
        $this->search = trim(optional_param('s_name', '', PARAM_TEXT));
    }

    /**
     * Export data for template.
     *
     * @param \core\output\core_renderer $output
     * @return array
     */
    public function export_for_template($output): array {
        global $DB, $PAGE;

        $baseurl = new moodle_url('/blocks/playerhud/manage.php', [
            'id'         => $this->courseid,
            'instanceid' => $this->instanceid,
            'tab'        => 'reports',
        ]);

        $bi = $DB->get_record('block_instances', ['id' => $this->instanceid], '*', MUST_EXIST);
        $config = \block_playerhud\utils::get_block_config($bi);
        $xpperlevel = $config->xp_per_level ?? 100;
        $maxlevels = $config->max_levels ?? 20;

        $contextdata = [
            'is_audit'      => ($this->selecteduserid > 0),
            'kpis'          => $this->get_kpi_data(),
            'charts'        => $this->get_charts_data($xpperlevel, $maxlevels),
            'quest_stats'   => $this->get_quest_stats_data(),
            'user_selector' => $this->get_user_selector_data(),
            'student_search' => [
                'value'      => $this->search,
                'has_value'  => ($this->search !== ''),
                'action_url' => (new moodle_url('/blocks/playerhud/manage.php'))->out(false),
                'courseid'   => $this->courseid,
                'instanceid' => $this->instanceid,
                'url_clear'  => (new moodle_url($baseurl))->out(false),
                'str_label'  => get_string('report_search_label', 'block_playerhud'),
                'str_button' => get_string('search'),
                'str_clear'  => get_string('clear'),
                'str_none'   => get_string('report_search_none', 'block_playerhud'),
            ],
        ];

        if ($this->selecteduserid > 0) {
            $page = optional_param('page', 0, PARAM_INT);
            $auditsort = optional_param('audit_sort', 'timecreated', PARAM_ALPHAEXT);
            $auditdir  = optional_param('audit_dir', 'DESC', PARAM_ALPHA);
            $filtertype = optional_param('f_type', '', PARAM_ALPHAEXT);
            $filtertext = optional_param('f_text', '', PARAM_TEXT);
            $showall = optional_param('showall', 0, PARAM_INT);

            $auditbaseurl = new moodle_url($baseurl, ['r_userid' => $this->selecteduserid]);

            if (!empty($filtertype)) {
                $auditbaseurl->param('f_type', $filtertype);
            }
            if (!empty($filtertext)) {
                $auditbaseurl->param('f_text', $filtertext);
            }
            if ($showall) {
                $auditbaseurl->param('showall', 1);
            }

            // The page links keep the order, or the next page would come from another order.
            $auditpagingurl = new moodle_url($auditbaseurl, ['audit_sort' => $auditsort, 'audit_dir' => $auditdir]);
            $listview = new moodle_url($auditpagingurl, ['page' => $page]);
            $logdata = $this->get_audit_logs(
                $this->selecteduserid,
                $page,
                $auditsort,
                $auditdir,
                $filtertype,
                $filtertext,
                $showall,
                $auditpagingurl,
                $output
            );

            $contextdata['url_back']       = $baseurl->out(false);
            $contextdata['str_back']       = get_string('back', 'block_playerhud');
            $contextdata['audit_logs']     = $logdata['logs'];
            $contextdata['has_audit_logs'] = !empty($logdata['logs']);
            $contextdata['paging_bar']     = $logdata['paging_bar'];

            $contextdata['r_userid'] = $this->selecteduserid;
            $contextdata['courseid'] = $this->courseid;
            $contextdata['instanceid'] = $this->instanceid;
            $contextdata['sesskey'] = sesskey();
            $contextdata['grant_action_url'] = (new moodle_url('/blocks/playerhud/manage.php'))->out(false);

            $allitems = $DB->get_records_menu(
                'block_playerhud_items',
                ['blockinstanceid' => $this->instanceid, 'enabled' => 1],
                'name ASC',
                'id, name'
            );

            $itemoptions = [];
            if ($allitems) {
                foreach ($allitems as $iid => $iname) {
                    $itemoptions[] = ['value' => $iid, 'label' => utils::plain_string($iname)];
                }
            }
            $contextdata['available_items'] = $itemoptions;
            $contextdata['has_available_items'] = !empty($itemoptions);

            $contextdata['audit_headers'] = [
                'date'    => $this->get_audit_sort_data(
                    'timecreated',
                    get_string('report_col_date', 'block_playerhud'),
                    $auditsort,
                    $auditdir,
                    $auditbaseurl
                ),
                'type'    => $this->get_audit_sort_data(
                    'event_type',
                    get_string('report_col_type', 'block_playerhud'),
                    $auditsort,
                    $auditdir,
                    $auditbaseurl
                ),
                'element' => $this->get_audit_sort_data(
                    'object_name',
                    get_string('report_col_desc', 'block_playerhud'),
                    $auditsort,
                    $auditdir,
                    $auditbaseurl
                ),
                'xp'      => $this->get_audit_sort_data(
                    'xp_gained',
                    get_string('xp', 'block_playerhud'),
                    $auditsort,
                    $auditdir,
                    $auditbaseurl
                ),
                'details' => $this->get_audit_sort_data(
                    'details',
                    get_string('report_col_details', 'block_playerhud'),
                    $auditsort,
                    $auditdir,
                    $auditbaseurl
                ),
            ];

            $contextdata['filters'] = [
                'types' => [
                    [
                        'value' => '',
                        'label' => get_string('all'),
                        'selected' => ($filtertype === ''),
                    ],
                    [
                        'value' => 'item',
                        'label' => get_string('items', 'block_playerhud'),
                        'selected' => ($filtertype === 'item'),
                    ],
                    [
                        'value' => 'trade',
                        'label' => get_string('tab_trades', 'block_playerhud'),
                        'selected' => ($filtertype === 'trade'),
                    ],
                    [
                        'value' => 'item_revoked',
                        'label' => get_string('report_type_revoked', 'block_playerhud'),
                        'selected' => ($filtertype === 'item_revoked'),
                    ],
                    [
                        'value' => 'quest',
                        'label' => get_string('tab_quests', 'block_playerhud'),
                        'selected' => ($filtertype === 'quest'),
                    ],
                ],
                'text' => $filtertext,
                'action_url' => (new moodle_url('/blocks/playerhud/manage.php'))->out(false),
            ];

            $toggleurl = new moodle_url($baseurl, [
                'r_userid' => $this->selecteduserid,
                'showall'  => $showall ? 0 : 1,
                'page'     => 0,
            ]);
            $contextdata['showall'] = $showall;
            $contextdata['url_toggle_showall'] = $toggleurl->out(false);
        } else {
            // Sort links and the paging bar both carry the active search, so neither drops it.
            $listurl = new moodle_url($baseurl);
            if ($this->search !== '') {
                $listurl->param('s_name', $this->search);
            }
            $contextdata['headers'] = [
                'student' => $this->get_sort_data('student', get_string('student', 'block_playerhud'), $listurl),
                'xp'      => $this->get_sort_data('xp', get_string('report_status_level', 'block_playerhud'), $listurl),
                'items'   => $this->get_sort_data('items', get_string('items', 'block_playerhud'), $listurl),
            ];
            $pagingurl = new moodle_url($listurl, ['sort' => $this->sort, 'dir' => $this->dir]);
            $studentsdata = $this->get_students_data($xpperlevel, $maxlevels, $output, $pagingurl);
            $listview = new moodle_url($pagingurl, ['page' => optional_param('page', 0, PARAM_INT)]);
            $contextdata['students']     = $studentsdata['rows'];
            $contextdata['paging_bar']   = $studentsdata['paging_bar'];
            $contextdata['has_students'] = !empty($contextdata['students']);
            $contextdata['is_searching'] = ($this->search !== '');

            $contextdata['url_export'] = (new moodle_url('/blocks/playerhud/export.php', [
                'id' => $this->courseid,
                'instanceid' => $this->instanceid,
            ]))->out(false);
        }

        $aipage = optional_param('ai_page', 0, PARAM_INT);
        $aishowall = optional_param('ai_showall', 0, PARAM_INT);

        // The AI log pages through its own parameter, and its links keep the list above as the teacher left it.
        $aibaseurl = new moodle_url($listview);

        $aitoggleurl = new moodle_url($aibaseurl, [
            'ai_showall' => $aishowall ? 0 : 1,
            'ai_page'    => 0,
        ]);

        $aidata = $this->get_ai_logs($aipage, $aishowall, $aibaseurl, $output);

        $contextdata['ai_logs']            = $aidata['logs'];
        $contextdata['has_ai_logs']        = !empty($aidata['logs']);
        $contextdata['ai_paging_bar']      = $aidata['paging_bar'];
        $contextdata['ai_showall']         = $aishowall;
        $contextdata['url_toggle_ai_showall'] = $aitoggleurl->out(false);

        $contextdata['str'] = [
            'leaderboard'       => get_string('leaderboard_title', 'block_playerhud'),
            'summary'           => get_string('summary', 'block_playerhud'),
            'level'             => get_string('level', 'block_playerhud'),
            'xp'                => get_string('xp', 'block_playerhud'),
            'action'            => get_string('report_action', 'block_playerhud'),
            'audit'             => get_string('report_audit', 'block_playerhud'),
            'no_logs'           => get_string('report_no_logs', 'block_playerhud'),
            'ai_title'          => get_string('report_ai_title', 'block_playerhud'),
            'ai_sub'            => get_string('report_ai_subtitle', 'block_playerhud'),
            'col_date'          => get_string('report_col_date', 'block_playerhud'),
            'last_action'       => get_string('report_last_action', 'block_playerhud'),
            'col_type'          => get_string('report_col_type', 'block_playerhud'),
            'col_desc'          => get_string('report_col_desc', 'block_playerhud'),
            'col_details'       => get_string('report_col_details', 'block_playerhud'),
            'col_object'        => get_string('report_col_object', 'block_playerhud'),
            'col_ai'            => get_string('report_col_ai', 'block_playerhud'),
            'grant_item_select' => get_string('grant_item_select', 'block_playerhud'),
            'qty'               => get_string('qty', 'block_playerhud'),
            'revoke_item'       => get_string('revoke_item', 'block_playerhud'),
            'confirm_revoke'    => get_string('confirm_revoke', 'block_playerhud'),
            'delete'            => get_string('delete'),
            'view'              => get_string('view'),
            'filter_btn'        => get_string('filter'),
            'filter_clr'        => get_string('clear'),
            'btn_showall'       => get_string('showall', 'moodle', isset($logdata) ? $logdata['total'] : 0),
            'btn_showpaged'     => get_string('showperpage', 'moodle', 30),
            'ai_btn_showall'    => get_string('showall', 'moodle', $aidata['total']),
            'search_any'        => get_string('search_any_term', 'block_playerhud'),
            'col_num'           => get_string('col_number', 'block_playerhud'),
            'export_csv'        => get_string('export_csv', 'block_playerhud'),
            'export_excel'      => get_string('export_excel', 'block_playerhud'),
            'trade_cost'        => get_string('trade_cost', 'block_playerhud'),
        ];

        $jsconfig = [
            'baseUrl'         => $baseurl->out(false),
            'strConfirmTitle' => get_string('confirmation', 'admin'),
            'strYes'          => get_string('yes'),
            'strCancel'       => get_string('cancel'),
        ];

        $PAGE->requires->js_call_amd('block_playerhud/manage_reports', 'init', [$jsconfig]);

        return $contextdata;
    }

    /**
     * Helper for sort links in general table.
     *
     * @param string $colname
     * @param string $label
     * @param moodle_url $baseurl
     * @return array
     */
    private function get_sort_data(string $colname, string $label, moodle_url $baseurl): array {
        $icon = 'fa-sort text-muted ph-opacity-low ms-1';
        $nextdir = 'ASC';
        if ($this->sort === $colname) {
            $nextdir = ($this->dir === 'ASC') ? 'DESC' : 'ASC';
            $icon = ($this->dir === 'ASC') ? 'fa-sort-asc text-primary ms-1' : 'fa-sort-desc text-primary ms-1';
        }
        $url = new moodle_url($baseurl, ['sort' => $colname, 'dir' => $nextdir]);
        return [
            'url'        => $url->out(false),
            'label'      => $label,
            'icon_class' => $icon,
        ];
    }

    /**
     * Helper for sort links in audit logs.
     *
     * @param string $colname
     * @param string $label
     * @param string $currentsort
     * @param string $currentdir
     * @param moodle_url $baseurl
     * @return array
     */
    private function get_audit_sort_data(
        string $colname,
        string $label,
        string $currentsort,
        string $currentdir,
        moodle_url $baseurl
    ): array {
        $icon = 'fa-sort text-muted ph-opacity-low ms-1';
        $nextdir = 'ASC';
        if ($currentsort === $colname) {
            $nextdir = ($currentdir === 'ASC') ? 'DESC' : 'ASC';
            $icon = ($currentdir === 'ASC') ? 'fa-sort-asc text-primary ms-1' : 'fa-sort-desc text-primary ms-1';
        }
        $url = new moodle_url($baseurl, ['audit_sort' => $colname, 'audit_dir' => $nextdir]);

        return [
            'url'        => $url->out(false),
            'label'      => $label,
            'icon_class' => $icon,
        ];
    }

    /**
     * Get KPI data.
     *
     * @return array
     */
    private function get_kpi_data(): array {
        global $DB;

        [$populationsql, $populationparams] = $this->student_population_condition('p');

        $totalxp = $DB->get_field_sql(
            "SELECT SUM(p.currentxp) FROM {block_playerhud_user} p WHERE p.blockinstanceid = :iid AND $populationsql",
            ['iid' => $this->instanceid] + $populationparams
        );

        $userfieldsapi = \core_user\fields::for_name();
        $userfields = $userfieldsapi->get_sql('u', false, '', '', false)->selects;

        $topstudent = $DB->get_record_sql(
            "SELECT u.id, $userfields, p.currentxp
               FROM {block_playerhud_user} p
               JOIN {user} u ON p.userid = u.id
              WHERE p.blockinstanceid = :iid AND $populationsql
           ORDER BY p.currentxp DESC, p.timemodified ASC, u.lastname ASC",
            ['iid' => $this->instanceid] + $populationparams,
            IGNORE_MULTIPLE
        );

        // The "most collected" stat is a cumulative, all-time count (every unit ever granted, whether
        // still held or since consumed/revoked) — the legacy side already reflects that by not
        // filtering source; the new-storage side sums only positive-delta (grant) ledger rows
        // for the same reason, since current block_playerhud_stack.qty would net out spending
        // and undercount how many times the item was actually collected.
        $legacycounts = $DB->get_records_sql(
            "SELECT i.id, i.name, COUNT(inv.id) as qtd
               FROM {block_playerhud_inventory} inv
               JOIN {block_playerhud_items} i ON inv.itemid = i.id
              WHERE i.blockinstanceid = ?
           GROUP BY i.id, i.name",
            [$this->instanceid]
        );
        $newcounts = $DB->get_records_sql(
            "SELECT i.id, i.name, SUM(sl.delta) as qtd
               FROM {block_playerhud_stack_log} sl
               JOIN {block_playerhud_items} i ON sl.itemid = i.id
              WHERE i.blockinstanceid = ? AND sl.delta > 0
           GROUP BY i.id, i.name",
            [$this->instanceid]
        );

        $itemtotals = [];
        foreach ($legacycounts as $row) {
            $itemtotals[(int) $row->id] = ['name' => $row->name, 'qtd' => (int) $row->qtd];
        }
        foreach ($newcounts as $row) {
            $id = (int) $row->id;
            if (isset($itemtotals[$id])) {
                $itemtotals[$id]['qtd'] += (int) $row->qtd;
            } else {
                $itemtotals[$id] = ['name' => $row->name, 'qtd' => (int) $row->qtd];
            }
        }

        $topitem = null;
        if (!empty($itemtotals)) {
            usort($itemtotals, static fn(array $a, array $b): int => $b['qtd'] <=> $a['qtd']);
            $topitem = (object) reset($itemtotals);
        }

        return [
            [
                'title'    => get_string('report_total_xp', 'block_playerhud'),
                'value'    => number_format(
                    (float) $totalxp,
                    0,
                    get_string('decsep', 'langconfig'),
                    get_string('thousandssep', 'langconfig')
                ) . ' ' . get_string('xp', 'block_playerhud'),
                'subtitle' => '',
                'bg_class' => 'ph-bg-gradient-primary',
            ],
            [
                'title'    => get_string('report_leader', 'block_playerhud'),
                'value'    => $topstudent ? fullname($topstudent) : '-',
                'subtitle' => $topstudent ? $topstudent->currentxp . ' ' . get_string('xp', 'block_playerhud') : '',
                'bg_class' => 'ph-bg-gradient-success',
            ],
            [
                'title'    => get_string('report_most_collected', 'block_playerhud'),
                'value'    => $topitem ? utils::plain_string($topitem->name) : '-',
                'subtitle' => $topitem ? get_string('report_collected_times', 'block_playerhud', $topitem->qtd) : '',
                'bg_class' => 'ph-bg-gradient-info',
            ],
        ];
    }

    /**
     * Get chart and graph data.
     *
     * @param int $xpperlevel
     * @param int $maxlevel
     * @return array
     */
    private function get_charts_data(int $xpperlevel, int $maxlevel): array {
        global $DB;

        [$populationsql, $populationparams] = $this->student_population_condition('p');
        $userxps = $DB->get_records_sql(
            "SELECT p.id, p.currentxp FROM {block_playerhud_user} p WHERE p.blockinstanceid = :iid AND $populationsql",
            ['iid' => $this->instanceid] + $populationparams
        );
        $xpvalues = array_map(static fn($u) => (int)$u->currentxp, $userxps);
        $levelsdata = \block_playerhud\local\analytics::level_distribution($xpvalues, $xpperlevel, $maxlevel);

        return [
            'str_levels'  => get_string('report_chart_title', 'block_playerhud'),
            'str_no_logs' => get_string('report_no_logs', 'block_playerhud'),
            'has_levels'  => !empty($levelsdata),
            'levels'      => $levelsdata,
        ];
    }

    /**
     * Get quest completion statistics for the report chart.
     *
     * Returns per-quest completion counts and aggregate summary totals.
     * Zero N+1: single LEFT JOIN query covers all data needed.
     *
     * @return array
     */
    private function get_quest_stats_data(): array {
        global $DB;

        $sql = "SELECT q.id, q.name, COUNT(ql.id) AS claims
                  FROM {block_playerhud_quests} q
             LEFT JOIN {block_playerhud_quest_log} ql ON ql.questid = q.id
                 WHERE q.blockinstanceid = :pid AND q.enabled = 1
              GROUP BY q.id, q.name
              ORDER BY claims DESC, q.name ASC";

        $rows = $DB->get_records_sql($sql, ['pid' => $this->instanceid]);

        $strnodata = get_string('report_no_logs', 'block_playerhud');

        if (empty($rows)) {
            return [
                'str_title'   => get_string('report_quest_chart_title', 'block_playerhud'),
                'str_no_data' => $strnodata,
                'has_quests'  => false,
            ];
        }

        $total = count($rows);
        $engaged = 0;
        $totalclaims = 0;
        $maxclaims = 0;

        foreach ($rows as $row) {
            if ($row->claims > 0) {
                $engaged++;
            }
            $totalclaims += (int)$row->claims;
            if ($row->claims > $maxclaims) {
                $maxclaims = (int)$row->claims;
            }
        }

        $questsdata = [];
        foreach ($rows as $row) {
            $questsdata[] = [
                'label'     => utils::plain_string($row->name),
                'total'     => (int)$row->claims,
                'percent'   => ($maxclaims > 0) ? round(($row->claims / $maxclaims) * 100) : 0,
                'no_claims' => ($row->claims == 0),
            ];
        }

        return [
            'str_title'      => get_string('report_quest_chart_title', 'block_playerhud'),
            'str_no_data'    => $strnodata,
            'str_total'      => get_string('report_quest_total', 'block_playerhud'),
            'str_engaged'    => get_string('report_quest_engaged', 'block_playerhud'),
            'str_no_claims'  => get_string('report_quest_no_claims', 'block_playerhud'),
            'has_quests'     => true,
            'total'          => $total,
            'engaged'        => $engaged,
            'no_claims'      => $total - $engaged,
            'total_claims'   => $totalclaims,
            'quests'         => $questsdata,
        ];
    }

    /**
     * Get user selector dropdown data.
     *
     * A dropdown listing every player stops being usable (and makes the page heavy) on large
     * courses, so above SELECTOR_MAX players it is withheld and the search box is the way in.
     *
     * @return array Keys: show (bool) and options (array).
     */
    private function get_user_selector_data(): array {
        global $DB;

        if ($DB->count_records('block_playerhud_user', ['blockinstanceid' => $this->instanceid]) > self::SELECTOR_MAX) {
            return ['show' => false, 'options' => []];
        }

        $coursecontext = \context_course::instance($this->courseid);
        $showemail = in_array('email', \core_user\fields::get_identity_fields($coursecontext), true);

        $userfieldsapi = \core_user\fields::for_name();
        $userfields = $userfieldsapi->get_sql('u', false, '', '', false)->selects;
        $emailfield = $showemail ? ', u.email' : '';

        $sql = "SELECT u.id, $userfields $emailfield
                  FROM {user} u
                  JOIN {block_playerhud_user} p ON p.userid = u.id
                 WHERE p.blockinstanceid = ?";

        $users = $DB->get_records_sql($sql, [$this->instanceid]);

        $useroptions = [];
        foreach ($users as $u) {
            $label = fullname($u);
            if ($showemail) {
                $label .= ' (' . $u->email . ')';
            }
            $useroptions[] = [
                'value'    => $u->id,
                'label'    => $label,
                'selected' => ($u->id == $this->selecteduserid),
            ];
        }

        // Sort by the visible label (which follows the site's fullname format), locale-aware so
        // accented names collate correctly — the SQL lastname/firstname order does not match what
        // the user actually reads in the list.
        \core_collator::asort_array_of_arrays_by_key($useroptions, 'label');

        $options = [[
            'value'    => 0,
            'label'    => get_string('report_select_user', 'block_playerhud'),
            'selected' => ($this->selecteduserid == 0),
        ]];
        array_push($options, ...array_values($useroptions));

        return ['show' => true, 'options' => $options];
    }

    /**
     * Builds the condition that restricts player rows to the students the report talks about.
     *
     * The students table, the leader and total-XP cards and the level chart must describe the
     * same people: players with an active enrolment in this course who do not hold
     * block/playerhud:manage and are not site administrators (they bypass the capability system,
     * so get_users_by_capability() does not list them).
     *
     * @param string $alias Alias of the block_playerhud_user table in the query.
     * @return array [string $sql, array $params] Condition to append with AND.
     */
    private function student_population_condition(string $alias): array {
        global $DB;

        $coursecontext = \context_course::instance($this->courseid);
        $managers = get_users_by_capability($coursecontext, 'block/playerhud:manage', 'u.id');
        $excludedids = array_unique(array_merge(array_keys($managers), array_keys(get_admins())));

        $sql = "EXISTS (SELECT 1
                          FROM {user_enrolments} popue
                          JOIN {enrol} pope ON pope.id = popue.enrolid
                         WHERE popue.userid = {$alias}.userid
                           AND popue.status = 0
                           AND pope.status = 0
                           AND pope.courseid = :popcourseid)";
        $params = ['popcourseid' => $this->courseid];

        if (!empty($excludedids)) {
            [$insql, $inparams] = $DB->get_in_or_equal($excludedids, SQL_PARAMS_NAMED, 'popexm', false);
            $sql .= " AND {$alias}.userid $insql";
            $params += $inparams;
        }

        return [$sql, $params];
    }

    /**
     * Get one page of the main students table.
     *
     * @param int $xpperlevel
     * @param int $maxlevels
     * @param \core\output\core_renderer|\core\output\bootstrap_renderer $output The renderer used to
     *        build the paging bar. May still be the bootstrap_renderer stand-in at this point, since
     *        manage.php builds tab content before calling $OUTPUT->header().
     * @param moodle_url $pagingurl Base URL of the paging bar (keeps sort and search).
     * @return array Keys: rows (array for the template) and paging_bar (string HTML).
     */
    private function get_students_data(
        int $xpperlevel,
        int $maxlevels,
        \core\output\core_renderer|\core\output\bootstrap_renderer $output,
        moodle_url $pagingurl
    ): array {
        global $DB;

        [$populationsql, $populationparams] = $this->student_population_condition('pu');

        $searchsql = '';
        $searchparams = [];
        if ($this->search !== '') {
            $like = '%' . $DB->sql_like_escape($this->search) . '%';
            $searchsql = ' AND (' . $DB->sql_like($DB->sql_fullname('u.firstname', 'u.lastname'), ':sname1', false, false)
                . ' OR ' . $DB->sql_like($DB->sql_concat_join("' '", ['u.lastname', 'u.firstname']), ':sname2', false, false)
                . ')';
            $searchparams = ['sname1' => $like, 'sname2' => $like];
        }

        $total = $DB->count_records_sql(
            "SELECT COUNT(1)
               FROM {user} u
               JOIN {block_playerhud_user} pu ON pu.userid = u.id
              WHERE pu.blockinstanceid = :p2
                AND $populationsql $searchsql",
            ['p2' => $this->instanceid] + $populationparams + $searchparams
        );

        $page = optional_param('page', 0, PARAM_INT);
        $lastpage = max(0, (int) ceil($total / self::PERPAGE) - 1);
        $page = min(max(0, $page), $lastpage);
        $offset = $page * self::PERPAGE;

        $userfieldsapi = \core_user\fields::for_name();
        $userfields = $userfieldsapi->get_sql('u', false, '', '', false)->selects;

        // Default sort mirrors the ranking tiebreaker: XP DESC, then earliest timemodified wins.
        // Every order ends with the user id, so a page never repeats or skips a student.
        $sortsql = "pu.currentxp DESC, pu.timemodified ASC, u.lastname ASC, u.id ASC";
        switch ($this->sort) {
            case 'student':
                $sortsql = "u.lastname {$this->dir}, u.firstname {$this->dir}, u.id {$this->dir}";
                break;
            case 'xp':
                $sortsql = "pu.currentxp {$this->dir}, pu.timemodified ASC, u.lastname ASC, u.id ASC";
                break;
            case 'items':
                $sortsql = "total_items {$this->dir}, u.id ASC";
                break;
        }

        // Total_items sums current active holdings across both storage generations — legacy
        // inventory rows not revoked/consumed, plus the new engine's current balance (never
        // negative, already nets out what was spent).
        $select = "SELECT u.id, $userfields, u.email,
                          pu.currentxp, pu.enable_gamification, pu.timemodified,
                          (SELECT COUNT(inv.id) FROM {block_playerhud_inventory} inv
                           JOIN {block_playerhud_items} it ON inv.itemid = it.id
                          WHERE inv.userid = u.id AND it.blockinstanceid = :p1
                                AND inv.source NOT IN ('revoked', 'consumed'))
                          +
                          (SELECT COALESCE(SUM(s.qty), 0) FROM {block_playerhud_stack} s
                           JOIN {block_playerhud_items} it2 ON s.itemid = it2.id
                          WHERE s.userid = u.id AND it2.blockinstanceid = :p3) as total_items
                     FROM {user} u
                     JOIN {block_playerhud_user} pu ON pu.userid = u.id
                    WHERE pu.blockinstanceid = :p2";
        $itemparams = ['p1' => $this->instanceid, 'p2' => $this->instanceid, 'p3' => $this->instanceid];

        if ($this->sort === 'items') {
            // Ordering by the item total needs it for every student, so it is computed in one go.
            $users = $DB->get_records_sql(
                "$select AND $populationsql $searchsql ORDER BY $sortsql",
                $itemparams + $populationparams + $searchparams,
                $offset,
                self::PERPAGE
            );
        } else {
            // Any other order picks the page's students first and only then computes their item
            // totals: with the totals in the paged query the database computes them for every row
            // skipped by the offset too (2,550 times for page 51 instead of 50).
            $pageids = array_keys($DB->get_records_sql(
                "SELECT u.id
                   FROM {user} u
                   JOIN {block_playerhud_user} pu ON pu.userid = u.id
                  WHERE pu.blockinstanceid = :p2
                    AND $populationsql $searchsql
               ORDER BY $sortsql",
                ['p2' => $this->instanceid] + $populationparams + $searchparams,
                $offset,
                self::PERPAGE
            ));
            $users = [];
            if (!empty($pageids)) {
                [$idsql, $idparams] = $DB->get_in_or_equal($pageids, SQL_PARAMS_NAMED, 'pg');
                $rows = $DB->get_records_sql("$select AND u.id $idsql", $itemparams + $idparams);
                foreach ($pageids as $id) {
                    $users[$id] = $rows[$id];
                }
            }
        }

        $results = [];
        $counter = $offset + 1;
        if ($users) {
            foreach ($users as $row) {
                $lastactiondate = userdate($row->timemodified, get_string('strftimedatetime', 'langconfig'));
                $isactive = ($row->enable_gamification == 1);

                $level = \block_playerhud\game::xp_to_level((int)$row->currentxp, $xpperlevel, $maxlevels);

                $urlaudit = new moodle_url('/blocks/playerhud/manage.php', [
                    'id'         => $this->courseid,
                    'instanceid' => $this->instanceid,
                    'tab'        => 'reports',
                    'r_userid'   => $row->id,
                ]);

                $results[] = [
                    'counter'     => $counter++,
                    'last_action' => $lastactiondate,
                    'id'          => $row->id,
                    'fullname'    => fullname($row),
                    'is_active'   => $isactive,
                    'row_class'   => $isactive ? '' : 'ph-row-inactive',
                    'name_class'  => $isactive ? 'fw-bold text-dark' : 'text-muted fst-italic',
                    'str_optout'  => get_string('status_off', 'block_playerhud'),
                    'level'       => $level,
                    'xp'          => $row->currentxp,
                    'total_items' => $row->total_items,
                    'url_audit'   => $urlaudit->out(false),
                ];
            }
        }

        return [
            'rows' => $results,
            'paging_bar' => (string) $output->paging_bar($total, $page, self::PERPAGE, $pagingurl),
        ];
    }

    /**
     * Get paginated user audit logs for teacher's view.
     *
     * @param int $userid
     * @param int $page
     * @param string $sort
     * @param string $dir
     * @param string $filtertype
     * @param string $filtertext
     * @param int $showall
     * @param moodle_url $baseurl
     * @param \core\output\core_renderer $output May still be the bootstrap_renderer stand-in
     *        at this point, since manage.php builds tab content before calling $OUTPUT->header().
     * @return array
     */
    private function get_audit_logs(
        int $userid,
        int $page,
        string $sort,
        string $dir,
        string $filtertype,
        string $filtertext,
        int $showall,
        moodle_url $baseurl,
        $output
    ): array {
        global $DB;

        $logdata = \block_playerhud\local\audit_log::get_logs(
            $this->instanceid,
            $userid,
            $page,
            $sort,
            $dir,
            $filtertype,
            $filtertext,
            $showall,
            $baseurl,
            $output
        );
        $logs = $logdata['logs'];
        $totalrecords = $logdata['total'];
        $pagingbar = $logdata['paging_bar'];
        $limitfrom = $logdata['limitfrom'];

        $results = [];
        if ($logs) {
            $fakeitems = [];
            $tradeids = [];

            foreach ($logs as $log) {
                if ($log->itemid > 0) {
                    $fakeitems[$log->itemid] = (object)['id' => $log->itemid, 'image' => $log->icon];
                }
                if ($log->event_type === 'trade' && $log->trade_id > 0) {
                    $tradeids[$log->trade_id] = $log->trade_id;
                }
            }

            $tradecosts = [];
            if (!empty($tradeids)) {
                [$tinsql, $tinparams] = $DB->get_in_or_equal($tradeids, SQL_PARAMS_NAMED, 'trd');
                $sqlreq = "SELECT req.id, req.tradeid, req.qty, i.name
                             FROM {block_playerhud_trade_reqs} req
                             JOIN {block_playerhud_items} i ON req.itemid = i.id
                            WHERE req.tradeid $tinsql";
                $reqs = $DB->get_records_sql($sqlreq, $tinparams);
                foreach ($reqs as $req) {
                    $tradecosts[$req->tradeid][] = $req->qty . 'x ' . utils::plain_string($req->name);
                }
            }

            $context = \context_block::instance($this->instanceid);
            $allmedia = \block_playerhud\utils::get_items_display_data($fakeitems, $context);
            $counter = $limitfrom + 1;

            foreach ($logs as $log) {
                $srckey = 'report_src_' . $log->details;
                $detailtext = get_string_manager()->string_exists($srckey, 'block_playerhud') ?
                    get_string($srckey, 'block_playerhud') : $log->details;
                $hastradecost = false;
                $tradecosttext = '';

                $badgeclass = 'bg-secondary text-white';
                $badgetext  = get_string('report_type_other', 'block_playerhud');
                $isimageicon = false;
                $iconurl = '';
                $iconemoji = $log->icon;

                if ($log->event_type === 'item') {
                    $badgeclass = 'bg-primary text-white';
                    $badgetext  = get_string('report_type_item', 'block_playerhud');
                    if (isset($allmedia[$log->itemid])) {
                        $media = $allmedia[$log->itemid];
                        $isimageicon = $media['is_image'];
                        $iconurl = $media['is_image'] ? $media['url'] : '';
                        $iconemoji = $media['is_image'] ? '' : strip_tags($media['content']);
                    }
                } else if ($log->event_type === 'item_revoked') {
                    $badgeclass = 'bg-danger text-white';
                    $badgetext  = get_string('report_type_revoked', 'block_playerhud');
                    if (isset($allmedia[$log->itemid])) {
                        $media = $allmedia[$log->itemid];
                        $isimageicon = $media['is_image'];
                        $iconurl = $media['is_image'] ? $media['url'] : '';
                        $iconemoji = $media['is_image'] ? '' : strip_tags($media['content']);
                    }
                    $log->inventory_id = 0;
                    $log->stack_log_id = 0;
                } else if ($log->event_type === 'item_consumed') {
                    $badgeclass = 'bg-warning text-dark';
                    $badgetext  = get_string('report_type_consumed', 'block_playerhud');
                    if (isset($allmedia[$log->itemid])) {
                        $media = $allmedia[$log->itemid];
                        $isimageicon = $media['is_image'];
                        $iconurl = $media['is_image'] ? $media['url'] : '';
                        $iconemoji = $media['is_image'] ? '' : strip_tags($media['content']);
                    }
                    $log->inventory_id = 0;
                    $log->stack_log_id = 0;
                } else if ($log->event_type === 'trade') {
                    $badgeclass = 'bg-success text-white';
                    $badgetext  = get_string('report_type_trade', 'block_playerhud');
                    $detailtext = get_string('report_status_transaction', 'block_playerhud');

                    if (isset($tradecosts[$log->trade_id])) {
                        $hastradecost = true;
                        $tradecosttext = implode(', ', $tradecosts[$log->trade_id]);
                    }
                } else if ($log->event_type === 'quest') {
                    $badgeclass = 'bg-warning text-dark';
                    $badgetext  = get_string('report_type_quest', 'block_playerhud');
                    $iconemoji  = !empty($log->icon) ? $log->icon : '🏅';
                    $detailtext = get_string('quest_status_completed', 'block_playerhud');
                }

                $qty = (int) $log->qty;

                // A grant a teacher already revoked stays listed as history, but can never be
                // revoked again.
                if ($log->timerevoked > 0) {
                    $log->stack_log_id = 0;
                }

                $urldelete = '';
                if ($log->inventory_id > 0 && property_exists($this, 'courseid')) {
                    $urldelete = new \moodle_url('/blocks/playerhud/manage.php', [
                        'id' => $this->courseid,
                        'instanceid' => $this->instanceid,
                        'action' => 'revoke_item',
                        'invid' => $log->inventory_id,
                        'r_userid' => $userid,
                        'sesskey' => sesskey(),
                    ]);
                } else if ($log->stack_log_id > 0 && property_exists($this, 'courseid')) {
                    $urldelete = new \moodle_url('/blocks/playerhud/manage.php', [
                        'id' => $this->courseid,
                        'instanceid' => $this->instanceid,
                        'action' => 'revoke_stack_entry',
                        'logid' => $log->stack_log_id,
                        'r_userid' => $userid,
                        'sesskey' => sesskey(),
                    ]);
                }

                $results[] = [
                    'counter'         => $counter++,
                    'date'            => userdate($log->timecreated, get_string('strftimedatetime', 'langconfig')),
                    'badge_class'     => $badgeclass,
                    'badge_text'      => $badgetext,
                    'is_image_icon'   => $isimageicon,
                    'icon_url'        => $iconurl,
                    'icon_emoji'      => $iconemoji,
                    'object_name'     => utils::plain_string($log->object_name),
                    'qty'             => $qty,
                    'qty_positive'    => $qty > 0,
                    'qty_negative'    => $qty < 0,
                    'xp_gained'       => (int) $log->xp_gained,
                    'xp_positive'     => $log->xp_gained > 0,
                    'xp_negative'     => $log->xp_gained < 0,
                    'detail_text'     => $detailtext,
                    'has_trade_cost'  => $hastradecost,
                    'trade_cost_text' => $tradecosttext,
                    'url_revoke'      => $urldelete ? $urldelete->out(false) : '',
                    'has_revoke'      => ($log->inventory_id > 0 || $log->stack_log_id > 0),
                ];
            }
        }
        return ['logs' => $results, 'paging_bar' => $pagingbar, 'total' => $totalrecords];
    }

    /**
     * Get AI audit logs, paginated the same way as the drops/items audit log above.
     *
     * @param int $page Current page (ignored when $showall is set).
     * @param int $showall Whether to return every record instead of paginating.
     * @param moodle_url $baseurl Base URL for the paging bar.
     * @param \core\output\core_renderer|\core\output\bootstrap_renderer $output The renderer used
     *        to build the paging bar. May still be the bootstrap_renderer stand-in when called
     *        from the teacher's Reports tab, since manage.php builds tab content before calling
     *        $OUTPUT->header().
     * @return array {logs: array, paging_bar: string, total: int}.
     */
    private function get_ai_logs(
        int $page,
        int $showall,
        moodle_url $baseurl,
        \core\output\core_renderer|\core\output\bootstrap_renderer $output
    ): array {
        global $DB;

        $totalrecords = $DB->count_records('block_playerhud_ai_logs', ['blockinstanceid' => $this->instanceid]);

        $perpage = 30;
        if ($showall) {
            $limitfrom = 0;
            $limitnum = 0;
            $perpage = ($totalrecords > 0) ? $totalrecords : 30;
        } else {
            $limitfrom = $page * $perpage;
            $limitnum = $perpage;
        }

        $logs = $DB->get_records(
            'block_playerhud_ai_logs',
            ['blockinstanceid' => $this->instanceid],
            'timecreated DESC, id DESC',
            '*',
            $limitfrom,
            $limitnum
        );

        $pagingbar = $output->paging_bar($totalrecords, $page, $perpage, $baseurl, 'ai_page');

        $results = [];
        if (!$logs) {
            return ['logs' => $results, 'paging_bar' => $pagingbar, 'total' => $totalrecords];
        }

        // Collect unique item names from item-type logs to bulk-load their icons.
        $itemnames = [];
        foreach ($logs as $log) {
            if ($log->action_type === 'item' && !empty($log->object_name)) {
                $itemnames[$log->object_name] = true;
            }
        }

        // Build a name → display data map without N+1 queries.
        $iconbyname = [];
        if (!empty($itemnames)) {
            [$namesql, $nameparams] = $DB->get_in_or_equal(array_keys($itemnames), SQL_PARAMS_NAMED, 'nm');
            $nameparams['blockinstanceid'] = $this->instanceid;
            $itemrows = $DB->get_records_select(
                'block_playerhud_items',
                "blockinstanceid = :blockinstanceid AND name $namesql",
                $nameparams,
                '',
                'id, name, image'
            );

            if (!empty($itemrows)) {
                $context = \context_block::instance($this->instanceid);
                $mediamap = \block_playerhud\utils::get_items_display_data($itemrows, $context);
                foreach ($itemrows as $item) {
                    if (isset($mediamap[$item->id])) {
                        $iconbyname[$item->name] = $mediamap[$item->id];
                    }
                }
            }
        }

        foreach ($logs as $log) {
            $logdate = userdate($log->timecreated, get_string('strftimedatetime', 'langconfig'));
            $aiclass = ($log->ai_provider === 'Gemini') ? 'bg-primary text-white' : 'bg-info text-white';

            $isimageicon = false;
            $iconurl = '';
            $iconemoji = '⚙️';

            if ($log->action_type === 'item' && isset($iconbyname[$log->object_name])) {
                $media = $iconbyname[$log->object_name];
                $isimageicon = $media['is_image'];
                $iconurl = $media['is_image'] ? $media['url'] : '';
                $iconemoji = $media['is_image'] ? '' : strip_tags($media['content']);
            } else if ($log->action_type === 'item') {
                $iconemoji = '🎁';
            }

            // Action types are internal keys; an unknown one falls back to "Other" instead of
            // showing the key. Keys used: report_ai_action_chapter, report_ai_action_chat,
            // report_ai_action_class, report_ai_action_item, report_ai_action_quest,
            // report_ai_action_story, report_ai_action_story_outline.
            $actionkey = 'report_ai_action_' . $log->action_type;
            $actionlabel = get_string_manager()->string_exists($actionkey, 'block_playerhud')
                ? get_string($actionkey, 'block_playerhud')
                : get_string('report_type_other', 'block_playerhud');

            $results[] = [
                'date'          => $logdate,
                'action_badge'  => $actionlabel,
                'is_image_icon' => $isimageicon,
                'icon_url'      => $iconurl,
                'icon_emoji'    => $iconemoji,
                'object_name'   => utils::plain_string($log->object_name),
                'ai_class'      => $aiclass,
                'ai_provider'   => \block_playerhud\utils::provider_label((string) $log->ai_provider),
            ];
        }
        return ['logs' => $results, 'paging_bar' => $pagingbar, 'total' => $totalrecords];
    }

    /**
     * Required by interface.
     *
     * @return string
     */
    public function display(): string {
        global $OUTPUT;
        return $OUTPUT->render_from_template('block_playerhud/tab_reports', $this->export_for_template($OUTPUT));
    }
}
