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
 * Quests tab for the management interface.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\output\manage;

use renderable;
use moodle_url;
use block_playerhud\form\edit_quest_form;
use block_playerhud\quest;
use block_playerhud\utils;

/**
 * Quests management tab renderer.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tab_quests implements renderable {
    /** @var int Block instance ID. */
    protected $instanceid;

    /** @var int Course ID. */
    protected $courseid;

    /** @var edit_quest_form|null Active form instance (edit/add mode). */
    protected $mform = null;

    /** @var string Sort column. */
    protected $sort;

    /** @var string Sort direction. */
    protected $dir;

    /**
     * Constructor.
     *
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     * @param string $sort Sort column.
     * @param string $dir Sort direction.
     */
    public function __construct(int $instanceid, int $courseid, string $sort = 'name', string $dir = 'ASC') {
        $this->instanceid = $instanceid;
        $this->courseid   = $courseid;
        $this->sort       = $sort ?: 'name';
        $this->dir        = $dir ?: 'ASC';
    }

    /**
     * Handle form submission (add/edit quest).
     *
     * @return void
     */
    public function process(): void {
        global $DB;

        $action  = optional_param('action', '', PARAM_ALPHA);
        $questid = optional_param('questid', 0, PARAM_INT);

        $baseurl = new moodle_url('/blocks/playerhud/manage.php', [
            'id'         => $this->courseid,
            'instanceid' => $this->instanceid,
            'tab'        => 'quests',
        ]);

        if ($action !== 'add' && !($action === 'edit' && $questid > 0)) {
            return;
        }

        $actionurl = new moodle_url($baseurl, [
            'action'  => $questid ? 'edit' : 'add',
            'questid' => $questid,
        ]);

        // The activity the quest already points at, which the form keeps even when it is no longer offered.
        $activitycmid = $questid > 0 ? (int) $DB->get_field('block_playerhud_quests', 'requirement', [
            'id'              => $questid,
            'blockinstanceid' => $this->instanceid,
            'type'            => quest::TYPE_ACTIVITY,
        ]) : 0;

        $this->mform = new edit_quest_form($actionurl->out(false), [
            'instanceid'    => $this->instanceid,
            'courseid'      => $this->courseid,
            'questid'       => $questid,
            'activity_cmid' => $activitycmid,
        ]);

        if ($this->mform->is_cancelled()) {
            redirect($baseurl);
        }

        if ($data = $this->mform->get_data()) {
            $type = (int)$data->type;

            $validitemids = array_map('intval', $DB->get_fieldset_select(
                'block_playerhud_items',
                'id',
                'blockinstanceid = ?',
                [$this->instanceid]
            ));
            $validtradeids = array_map('intval', $DB->get_fieldset_select(
                'block_playerhud_trades',
                'id',
                'blockinstanceid = ?',
                [$this->instanceid]
            ));

            $rewarditemid = (int)$data->reward_itemid;

            $record                    = new \stdClass();
            $record->blockinstanceid   = $this->instanceid;
            $record->name              = $data->name;
            $record->description       = \block_playerhud\utils::sanitize_rich_description($data->description['text']);
            $record->type              = $type;
            $record->enabled           = (int)$data->enabled;
            $record->reward_xp         = max(0, (int)$data->reward_xp);
            $record->reward_itemid     = in_array($rewarditemid, $validitemids, true) ? $rewarditemid : 0;
            $record->reward_itemqty    = $record->reward_itemid > 0 ? max(1, (int)($data->reward_itemqty ?? 1)) : 1;
            $record->required_class_id = '0';
            $record->image_todo        = trim($data->image_todo ?? '');
            $record->image_done        = trim($data->image_done ?? '');
            $record->timemodified      = time();

            if ($type === quest::TYPE_ACTIVITY) {
                $record->requirement = (string)(int)$data->activity_cmid;
                $record->req_itemid  = 0;
            } else if ($type === quest::TYPE_CHAPTER) {
                $record->requirement = (string)(int)$data->chapter_id;
                $record->req_itemid  = 0;
            } else {
                $record->requirement = (string)(int)$data->target_value;
                if ($type === quest::TYPE_SPECIFIC_ITEM) {
                    $reqitemid = (int)$data->req_itemid;
                    $record->req_itemid = in_array($reqitemid, $validitemids, true) ? $reqitemid : 0;
                } else if ($type === quest::TYPE_SPECIFIC_TRADE) {
                    $reqtradeid = (int)$data->req_tradeid;
                    $record->req_itemid = in_array($reqtradeid, $validtradeids, true) ? $reqtradeid : 0;
                } else {
                    $record->req_itemid = 0;
                }
            }

            if ($questid > 0) {
                $DB->get_record(
                    'block_playerhud_quests',
                    ['id' => $questid, 'blockinstanceid' => $this->instanceid],
                    'id',
                    MUST_EXIST
                );
                $record->id = $questid;
                $DB->update_record('block_playerhud_quests', $record);
            } else {
                $record->timecreated = time();
                $DB->insert_record('block_playerhud_quests', $record);
            }

            redirect(
                $baseurl,
                get_string('changessaved', 'block_playerhud'),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }

        // Pre-fill form when editing.
        if ($questid > 0 && !$this->mform->is_submitted()) {
            $quest = $DB->get_record(
                'block_playerhud_quests',
                ['id' => $questid, 'blockinstanceid' => $this->instanceid]
            );
            if ($quest) {
                $formdata                 = (array)$quest;
                $formdata['questid']      = $quest->id;
                $formdata['instanceid']   = $this->instanceid;
                $formdata['courseid']     = $this->courseid;
                $formdata['description']  = ['text' => $quest->description, 'format' => FORMAT_HTML];

                if ($quest->type == quest::TYPE_ACTIVITY) {
                    $formdata['activity_cmid'] = (int)$quest->requirement;
                    $formdata['target_value']  = 1;
                    $formdata['chapter_id']    = 0;
                } else if ($quest->type == quest::TYPE_CHAPTER) {
                    $formdata['chapter_id']    = (int)$quest->requirement;
                    $formdata['target_value']  = 1;
                    $formdata['activity_cmid'] = 0;
                } else {
                    $formdata['target_value']  = (int)$quest->requirement;
                    $formdata['activity_cmid'] = 0;
                    $formdata['chapter_id']    = 0;
                }

                if ($quest->type == quest::TYPE_SPECIFIC_TRADE) {
                    $formdata['req_tradeid'] = $quest->req_itemid;
                }

                $this->mform->set_data($formdata);
            }
        } else if (!$questid && !$this->mform->is_submitted()) {
            $this->mform->set_data([
                'questid'    => 0,
                'instanceid' => $this->instanceid,
                'courseid'   => $this->courseid,
            ]);
        }
    }

    /**
     * Render the tab content.
     *
     * @return string HTML content.
     */
    public function display(): string {
        if ($this->mform !== null) {
            return $this->render_form();
        }
        return $this->render_list();
    }

    /**
     * Render the quest form.
     *
     * @return string HTML.
     */
    protected function render_form(): string {
        global $OUTPUT;
        $questid = optional_param('questid', 0, PARAM_INT);
        $title   = $questid
            ? get_string('quest_edit', 'block_playerhud')
            : get_string('quest_new', 'block_playerhud');
        return $OUTPUT->heading($title, 3) . $this->mform->render();
    }

    /**
     * Build sort link data for a column header.
     *
     * @param string $colname Column identifier.
     * @param string $label Display label.
     * @param moodle_url $baseurl Base URL.
     * @return array Sort data for the template.
     */
    protected function get_sort_data(string $colname, string $label, moodle_url $baseurl): array {
        $icon    = 'fa-sort text-muted opacity-25';
        $nextdir = 'ASC';

        if ($this->sort === $colname) {
            if ($this->dir === 'ASC') {
                $icon    = 'fa-sort-asc text-primary';
                $nextdir = 'DESC';
            } else {
                $icon    = 'fa-sort-desc text-primary';
                $nextdir = 'ASC';
            }
        }

        return [
            'url'        => (new moodle_url($baseurl, ['sort' => $colname, 'dir' => $nextdir]))->out(false),
            'label'      => $label,
            'icon_class' => $icon,
        ];
    }

    /**
     * Render the quest list table with pagination and bulk actions.
     *
     * @return string HTML.
     */
    protected function render_list(): string {
        global $DB, $OUTPUT, $PAGE;

        $baseurl = new moodle_url('/blocks/playerhud/manage.php', [
            'id'         => $this->courseid,
            'instanceid' => $this->instanceid,
            'tab'        => 'quests',
        ]);

        $allowedsorts = ['name', 'type', 'timecreated', 'reward_xp', 'claims', 'enabled'];
        if (!in_array($this->sort, $allowedsorts)) {
            $this->sort = 'name';
        }
        $this->dir = (strtoupper($this->dir) === 'DESC') ? 'DESC' : 'ASC';

        // Pagination logic.
        $page    = optional_param('page', 0, PARAM_INT);
        $perpage = 30;

        $countsql = "SELECT COUNT(1) FROM {block_playerhud_quests} WHERE blockinstanceid = :instanceid";
        $totalquests = $DB->count_records_sql($countsql, ['instanceid' => $this->instanceid]);

        $typelabels = [
            quest::TYPE_LEVEL          => get_string('quest_type_level', 'block_playerhud'),
            quest::TYPE_XP_TOTAL       => get_string('quest_type_xp_total', 'block_playerhud'),
            quest::TYPE_UNIQUE_ITEMS   => get_string('quest_type_unique_items', 'block_playerhud'),
            quest::TYPE_TOTAL_ITEMS    => get_string('quest_type_total_items', 'block_playerhud'),
            quest::TYPE_TRADES         => get_string('quest_type_trades', 'block_playerhud'),
            quest::TYPE_SPECIFIC_ITEM  => get_string('quest_type_specific_item', 'block_playerhud'),
            quest::TYPE_SPECIFIC_TRADE => get_string('quest_type_specific_trade', 'block_playerhud'),
            quest::TYPE_ACTIVITY       => get_string('quest_type_activity', 'block_playerhud'),
            quest::TYPE_CHAPTER        => get_string('quest_type_chapter', 'block_playerhud'),
        ];

        // The type column stores a number: sorting by it follows the order the types were added, not the labels the
        // teacher reads.
        $orderby = $this->sort;
        $orderparams = [];
        if ($this->sort === 'type') {
            [$orderby, $orderparams] = utils::sql_order_by_label('q.type', $typelabels, 'otype');
        }

        // Load quests for this block instance with claims count. The quest log has no instance
        // column, so the aggregate joins the quests table to count only this instance's claims;
        // the outer join condition is not pushed into a grouped derived table by the database.
        $sql = "SELECT q.*, COALESCE(ql.claims_count, 0) AS claims
                  FROM {block_playerhud_quests} q
             LEFT JOIN (SELECT l.questid, COUNT(l.id) AS claims_count
                          FROM {block_playerhud_quest_log} l
                          JOIN {block_playerhud_quests} lq ON lq.id = l.questid
                         WHERE lq.blockinstanceid = :loginstanceid
                      GROUP BY l.questid) ql ON ql.questid = q.id
                 WHERE q.blockinstanceid = :instanceid
              ORDER BY {$orderby} {$this->dir}, q.id {$this->dir}";

        $quests = $DB->get_records_sql(
            $sql,
            ['instanceid' => $this->instanceid, 'loginstanceid' => $this->instanceid] + $orderparams,
            $page * $perpage,
            $perpage
        );

        // The page links keep the order, or the next page would come from another order.
        $pagingurl = new moodle_url($baseurl, ['sort' => $this->sort, 'dir' => $this->dir]);
        $pagingbar = $OUTPUT->paging_bar($totalquests, $page, $perpage, $pagingurl, 'page');

        // Preload reward item names to avoid N+1 queries.
        $itemids = [];
        $tradeids = [];
        $chapterids = [];
        foreach ($quests as $q) {
            if ($q->reward_itemid > 0) {
                $itemids[$q->reward_itemid] = $q->reward_itemid;
            }
            if ($q->type == quest::TYPE_SPECIFIC_ITEM && $q->req_itemid > 0) {
                $itemids[$q->req_itemid] = $q->req_itemid;
            }
            if ($q->type == quest::TYPE_SPECIFIC_TRADE && $q->req_itemid > 0) {
                $tradeids[$q->req_itemid] = $q->req_itemid;
            }
            if ($q->type == quest::TYPE_CHAPTER && (int)$q->requirement > 0) {
                $chapterids[(int)$q->requirement] = (int)$q->requirement;
            }
        }

        $itemnames = [];
        if (!empty($itemids)) {
            [$insql, $inparams] = $DB->get_in_or_equal(array_values($itemids));
            $rows = $DB->get_records_select('block_playerhud_items', "id $insql", $inparams, '', 'id, name');
            foreach ($rows as $row) {
                $itemnames[$row->id] = utils::plain_string($row->name);
            }
        }

        $tradenames = [];
        if (!empty($tradeids)) {
            [$tsql, $tparams] = $DB->get_in_or_equal(array_values($tradeids));
            $trows = $DB->get_records_select('block_playerhud_trades', "id $tsql", $tparams, '', 'id, name');
            foreach ($trows as $row) {
                $tradenames[$row->id] = utils::plain_string($row->name);
            }
        }

        $chapternames = [];
        if (!empty($chapterids)) {
            [$csql, $cparams] = $DB->get_in_or_equal(array_values($chapterids));
            $crows = $DB->get_records_select('block_playerhud_chapters', "id $csql", $cparams, '', 'id, title');
            foreach ($crows as $row) {
                $chapternames[$row->id] = utils::plain_string($row->title);
            }
        }

        // Standardized neutral badges to avoid cognitive overload.
        $typebadges = [
            quest::TYPE_LEVEL          => 'bg-light text-dark border',
            quest::TYPE_XP_TOTAL       => 'bg-light text-dark border',
            quest::TYPE_ACTIVITY       => 'bg-light text-dark border',
            quest::TYPE_UNIQUE_ITEMS   => 'bg-light text-dark border',
            quest::TYPE_SPECIFIC_ITEM  => 'bg-light text-dark border',
            quest::TYPE_TOTAL_ITEMS    => 'bg-light text-dark border',
            quest::TYPE_TRADES         => 'bg-light text-dark border',
            quest::TYPE_SPECIFIC_TRADE => 'bg-light text-dark border',
            quest::TYPE_CHAPTER        => 'bg-light text-dark border',
        ];

        // Quests students cannot see because an item they depend on is disabled or gone.
        $hiddenreasons = quest::get_unavailable_reasons($quests);
        $hiddenlabels = [
            quest::UNAVAILABLE_REQUIREMENT => get_string('quest_hidden_item_requirement', 'block_playerhud'),
            quest::UNAVAILABLE_REWARD => get_string('quest_hidden_item_reward', 'block_playerhud'),
        ];

        $maxlevels = utils::get_max_levels($this->instanceid);

        $modinfo = get_fast_modinfo($this->courseid);
        $questsdata = [];
        $counter = ($page * $perpage) + 1;
        foreach ($quests as $q) {
            $rewardtext = '';
            if ($q->reward_xp > 0) {
                $rewardtext .= $q->reward_xp . ' ' . get_string('xp', 'block_playerhud');
            }
            if ($q->reward_itemid > 0 && isset($itemnames[$q->reward_itemid])) {
                $itemqty = max(1, (int)$q->reward_itemqty);
                $rewardtext .= ($rewardtext ? ' + ' : '') . $itemnames[$q->reward_itemid];
                if ($itemqty > 1) {
                    $rewardtext .= ' x' . $itemqty;
                }
            }

            $requirementtext = '';
            if ($q->type == quest::TYPE_SPECIFIC_ITEM && $q->req_itemid > 0) {
                $requirementtext = ($itemnames[$q->req_itemid] ?? '?') . ' x' . $q->requirement;
            } else if ($q->type == quest::TYPE_SPECIFIC_TRADE && $q->req_itemid > 0) {
                $requirementtext = ($tradenames[$q->req_itemid] ?? '?') . ' x' . $q->requirement;
            } else if ($q->type == quest::TYPE_CHAPTER) {
                $requirementtext = $chapternames[(int)$q->requirement] ?? '#' . $q->requirement;
            } else if ($q->type == quest::TYPE_ACTIVITY) {
                $cm = $modinfo->cms[(int)$q->requirement] ?? null;
                $requirementtext = $cm
                    ? utils::plain_string($cm->name)
                    : get_string('quest_status_removed', 'block_playerhud');
            } else {
                $requirementtext = $q->requirement;
            }

            $questsdata[] = [
                'id'               => $q->id,
                'counter'          => $counter++,
                'image_todo'       => !empty($q->image_todo) ? $q->image_todo : '📋',
                'name'             => utils::plain_string($q->name),
                'hidden_reason'    => $hiddenlabels[$hiddenreasons[$q->id] ?? ''] ?? '',
                'level_warning_text' => $this->level_warning_text($q, $maxlevels),
                'type_label'       => $typelabels[$q->type] ?? '-',
                'type_badge_class' => $typebadges[$q->type] ?? 'bg-secondary text-white',
                'requirement_text' => $requirementtext,
                'enabled'          => (bool)$q->enabled,
                'reward_text'      => $rewardtext ?: '—',
                'claims_count'     => $q->claims,
                'url_edit'         => (new moodle_url($baseurl, [
                    'action'  => 'edit',
                    'questid' => $q->id,
                ]))->out(false),
                'url_toggle'       => (new moodle_url($baseurl, [
                    'action'  => 'toggle_quest',
                    'questid' => $q->id,
                    'sesskey' => sesskey(),
                    'sort'    => $this->sort,
                    'dir'     => $this->dir,
                    'page'    => $page,
                ]))->out(false),
                'url_delete'       => (new moodle_url($baseurl, [
                    'action'  => 'delete_quest',
                    'questid' => $q->id,
                    'sesskey' => sesskey(),
                    'sort'    => $this->sort,
                    'dir'     => $this->dir,
                    'page'    => $page,
                ]))->out(false),
                'str_yes'            => get_string('yes'),
                'str_no'             => get_string('no'),
                'str_hide'           => get_string('click_to_hide', 'block_playerhud'),
                'str_show'           => get_string('click_to_show', 'block_playerhud'),
                'str_delete_confirm' => s(
                    get_string('quest_delete_confirm', 'block_playerhud', utils::plain_string($q->name))
                ),
            ];
        }

        $headers = [
            'name'    => $this->get_sort_data('name', get_string('quest_name', 'block_playerhud'), $baseurl),
            'type'    => $this->get_sort_data('type', get_string('quest_type', 'block_playerhud'), $baseurl),
            'reward'  => $this->get_sort_data('reward_xp', get_string('quest_rewards_hdr', 'block_playerhud'), $baseurl),
            'claims'  => $this->get_sort_data('claims', get_string('quest_col_claims', 'block_playerhud'), $baseurl),
            'enabled' => $this->get_sort_data('enabled', get_string('enabled', 'block_playerhud'), $baseurl),
        ];

        // JavaScript AMD parameters.
        $jsvars = [
            'strings' => [
                'confirm_title'   => get_string('confirmation', 'admin'),
                'yes'             => get_string('yes'),
                'cancel'          => get_string('cancel'),
                'delete_selected' => get_string('delete_selected', 'block_playerhud'),
                'delete_n_items'  => get_string('delete_n_items', 'block_playerhud'),
                'delete_one_item' => get_string('delete_one_item', 'block_playerhud'),
                'confirm_bulk'    => get_string('confirm_bulk_delete', 'block_playerhud'),
            ],
        ];
        $PAGE->requires->js_call_amd('block_playerhud/manage_quests', 'init', [$jsvars]);

        $blockinstance = $DB->get_record('block_instances', ['id' => $this->instanceid], 'id, configdata', MUST_EXIST);
        $config = utils::get_block_config($blockinstance);
        $questsuggestions = quest::get_heuristic_suggestions($this->instanceid, $this->courseid, $config);
        $urlsuggest = empty($questsuggestions)
            ? ''
            : (new moodle_url($baseurl, ['action' => 'suggest_quests']))->out(false);
        $suggestdisabled = empty($questsuggestions);
        $suggesttooltip  = $suggestdisabled
            ? get_string('quest_no_suggestions', 'block_playerhud')
            : '';

        $templatedata = [
            'base_url'         => $baseurl->out(false),
            'sesskey'          => sesskey(),
            'url_add'          => (new moodle_url($baseurl, ['action' => 'add']))->out(false),
            'url_suggest'      => $urlsuggest,
            'suggest_disabled' => $suggestdisabled,
            'suggest_tooltip'  => $suggesttooltip,
            'str_suggest'      => get_string('quest_sug_btn', 'block_playerhud'),
            'str_add_quest'  => get_string('quest_new', 'block_playerhud'),
            'str_actions'    => get_string('actions'),
            'str_edit'       => get_string('edit'),
            'str_delete'     => get_string('delete'),
            'str_empty'      => get_string('quests_none', 'block_playerhud'),
            'str_select_all' => get_string('selectall'),
            'str_select'     => get_string('select'),
            'str_delete_selected' => get_string('delete_selected', 'block_playerhud'),
            'headers'        => $headers,
            'quests'         => $questsdata,
            'has_quests'     => !empty($questsdata),
            'paging_bar'     => $pagingbar,
            'summary_text'   => get_string('quests_summary', 'block_playerhud', $totalquests),
            'summary_hint'   => get_string('quests_summary_hint', 'block_playerhud'),
        ];

        return $OUTPUT->render_from_template('block_playerhud/manage_quests', $templatedata);
    }

    /**
     * Explains why a level quest can never be completed, or gives an empty string when it can.
     *
     * The player level stops at the block's maximum, so a quest asking for more stays at its
     * progress bar forever; this also catches a maximum lowered after the quest was created.
     *
     * @param \stdClass $quest The quest row.
     * @param int $maxlevels The block's configured maximum level.
     * @return string The warning text, empty when the quest is reachable.
     */
    protected function level_warning_text(\stdClass $quest, int $maxlevels): string {
        if ((int) $quest->type !== quest::TYPE_LEVEL || (int) $quest->requirement <= $maxlevels) {
            return '';
        }

        return get_string('quest_level_warning', 'block_playerhud', (object) [
            'required' => (int) $quest->requirement,
            'max'      => $maxlevels,
        ]);
    }
}
