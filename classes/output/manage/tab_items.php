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
 * Items tab management for Block PlayerHUD.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\output\manage;

use renderable;
use moodle_url;
use block_playerhud\form\edit_item_form;
use block_playerhud\utils;

/**
 * Items tab management for Block PlayerHUD.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tab_items implements renderable {
    /** @var int Block Instance ID */
    protected $instanceid;
    /** @var int Course ID */
    protected $courseid;
    /** @var string Sort column */
    protected $sort;
    /** @var string Sort direction */
    protected $dir;

    /** @var edit_item_form|null Instantiated form (if there is an edit/add action) */
    protected $mform = null;

    /**
     * Constructor.
     *
     * @param int $instanceid The block instance ID.
     * @param int $courseid The course ID.
     * @param string $sort The column to sort by.
     * @param string $dir The sort direction.
     */
    public function __construct(int $instanceid, int $courseid, string $sort = 'xp', string $dir = 'ASC') {
        $this->instanceid = $instanceid;
        $this->courseid = $courseid;
        $this->sort = $sort ?: 'xp';
        $this->dir = (strtoupper($dir) === 'DESC') ? 'DESC' : 'ASC';
    }

    /**
     * Process form logic and redirects.
     *
     * @return void
     */
    public function process(): void {
        global $DB;

        $action = optional_param('action', '', PARAM_ALPHA);
        $editid = optional_param('itemid', 0, PARAM_INT);

        $baseurl = new moodle_url('/blocks/playerhud/manage.php', [
            'id' => $this->courseid,
            'instanceid' => $this->instanceid,
            'tab' => 'items',
        ]);

        if ($action === 'add' || ($action === 'edit' && $editid)) {
            $actionurl = new moodle_url($baseurl, [
                'action' => $editid ? 'edit' : 'add',
                'itemid' => $editid,
            ]);

            $lpactivities = [];
            if (class_exists('\local_latepenalty\recalculator')) {
                $lpactivities = $this->get_lp_activities();
            }
            $extensioncmid = $editid ? $this->get_extension_cmid((int) $editid) : 0;
            $stored = $editid ? $DB->get_record(
                'block_playerhud_items',
                ['id' => $editid, 'blockinstanceid' => $this->instanceid],
                'id, action_type, action_value'
            ) : false;
            $modinfo = get_fast_modinfo($this->courseid);
            $this->mform = new edit_item_form($actionurl->out(false), [
                'instanceid' => $this->instanceid,
                'lp_activities' => $lpactivities,
                'itemid' => $editid,
                'extension_cmid' => $extensioncmid,
                'action_type' => $stored ? (string) $stored->action_type : '',
                'extension_cmid_name' => isset($modinfo->cms[$extensioncmid])
                    ? format_string($modinfo->cms[$extensioncmid]->name)
                    : null,
            ]);

            if ($this->mform->is_cancelled()) {
                redirect($baseurl);
            } else if ($data = $this->mform->get_data()) {
                $itemid = isset($data->itemid) ? (int)$data->itemid : 0;

                $record = new \stdClass();
                $current = null;
                if ($itemid > 0) {
                    $current = $DB->get_record(
                        'block_playerhud_items',
                        ['id' => $itemid, 'blockinstanceid' => $this->instanceid],
                        'id, action_type, action_value, enabled',
                        MUST_EXIST
                    );
                    $record->id = $itemid;
                }
                $record->blockinstanceid = $this->instanceid;
                $record->name = $data->name;
                $record->image = $data->image;
                $record->xp = $data->xp;
                $record->enabled = $data->enabled;
                $record->secret = $data->secret;
                $record->description = \block_playerhud\utils::sanitize_rich_description($data->description['text']);
                $record->tradable = 1;
                $record->timemodified = time();

                if (!empty($data->required_class_id) && is_array($data->required_class_id)) {
                    $record->required_class_id = implode(',', $data->required_class_id);
                } else {
                    $record->required_class_id = '0';
                }

                $record->action_type = $data->action_type ?? '';
                $haslatepenalty = class_exists('\local_latepenalty\recalculator');
                $keptpower = $current && $record->action_type === (string) $current->action_type
                    && !in_array($record->action_type, ['', 'avatar_profile'], true)
                    && ($record->action_type !== 'deadline_extension' || !$haslatepenalty);
                if ($keptpower) {
                    // A power the form has no fields for keeps the value other paths stored with it.
                    $record->action_value = $current->action_value;
                } else if ($record->action_type === 'deadline_extension') {
                    $days = max(1, (int)($data->extension_days ?? 1));
                    $cmid = max(utils::ACTIVITY_MISSING, (int)($data->extension_cmid ?? 0));
                    $record->action_value = json_encode(['days' => $days, 'cmid' => $cmid]);
                } else {
                    $record->action_value = '';
                }

                if ($itemid > 0) {
                    $DB->update_record('block_playerhud_items', $record);
                    $newitemid = $itemid;
                } else {
                    $record->timecreated = time();
                    $newitemid = $DB->insert_record('block_playerhud_items', $record);
                }

                $context = \context_block::instance($this->instanceid);
                file_save_draft_area_files(
                    $data->image_file,
                    $context->id,
                    'block_playerhud',
                    'item_image',
                    $newitemid,
                    ['subdirs' => 0]
                );

                $notice = $this->get_disable_notice($current, (bool) $record->enabled);
                if ($notice !== '') {
                    $message = get_string('changessaved') . '<br>' . $notice;
                    redirect($baseurl, $message, null, \core\output\notification::NOTIFY_WARNING);
                }
                redirect($baseurl, get_string('changessaved'), null, \core\output\notification::NOTIFY_SUCCESS);
            }

            if ($editid && !$this->mform->is_submitted()) {
                $item = $DB->get_record('block_playerhud_items', ['id' => $editid, 'blockinstanceid' => $this->instanceid]);
                if ($item) {
                    $data = (array)$item;
                    $data['itemid'] = $item->id;
                    if (!empty($item->required_class_id) && $item->required_class_id !== '0') {
                        $data['required_class_id'] = array_map('intval', explode(',', $item->required_class_id));
                    } else {
                        $data['required_class_id'] = 0;
                    }
                    $data['description'] = ['text' => $item->description, 'format' => FORMAT_HTML];

                    $data['action_type'] = $item->action_type ?? '';
                    if ($item->action_type === 'deadline_extension' && !empty($item->action_value)) {
                        $av = json_decode($item->action_value, true);
                        $data['extension_days'] = $av['days'] ?? 1;
                        $data['extension_cmid'] = $av['cmid'] ?? 0;
                    }

                    $draftitemid = file_get_submitted_draft_itemid('image_file');
                    $context = \context_block::instance($this->instanceid);
                    file_prepare_draft_area($draftitemid, $context->id, 'block_playerhud', 'item_image', $item->id);
                    $data['image_file'] = $draftitemid;

                    $this->mform->set_data($data);
                }
            } else if (!$editid && !$this->mform->is_submitted()) {
                $draftitemid = file_get_unused_draft_itemid();
                $this->mform->set_data(['image_file' => $draftitemid, 'itemid' => 0]);
            }
        }
    }

    /**
     * Tells what depends on an item that the form has just disabled. The list button asks before it does the same.
     *
     * @param \stdClass|null $before The item as it was, with its id and enabled flag, or null for a new one.
     * @param bool $enabled Whether the item is enabled now.
     * @return string HTML, empty when the item was not disabled now or nothing depends on it.
     */
    protected function get_disable_notice(?\stdClass $before, bool $enabled): string {
        if (!$before || !$before->enabled || $enabled) {
            return '';
        }

        return item_disable_confirm::describe(
            \block_playerhud\controller\items::find_disable_impact($this->instanceid, (int) $before->id)
        );
    }

    /**
     * Display the tab content.
     *
     * @return string HTML content.
     */
    public function display(): string {
        $baseurl = new moodle_url('/blocks/playerhud/manage.php', [
            'id' => $this->courseid,
            'instanceid' => $this->instanceid,
            'tab' => 'items',
        ]);

        $action = optional_param('action', '', PARAM_ALPHA);

        if ($this->mform !== null) {
            return $this->render_form();
        }
        if ($action === 'distribute') {
            return $this->render_distribute_view($baseurl);
        }
        if ($action === 'alldrops') {
            return $this->render_all_drops_view($baseurl);
        }
        return $this->render_list_view($baseurl);
    }

    /**
     * Render the editing form.
     *
     * @return string HTML content.
     */
    protected function render_form(): string {
        global $OUTPUT;
        $editid = optional_param('itemid', 0, PARAM_INT);
        $title = $editid ? (get_string('edit') . ' ' . get_string('item', 'block_playerhud'))
            : get_string('item_new', 'block_playerhud');
        return $OUTPUT->heading($title) . $this->mform->render();
    }

    /**
     * Render the list of items.
     *
     * @param moodle_url $baseurl The base URL for the page.
     * @return string HTML content.
     */
    protected function render_list_view(moodle_url $baseurl): string {
        global $DB, $PAGE, $OUTPUT;

        // 1. Template Strings.
        $str = [
            'summary_stats' => get_string('summary_stats', 'block_playerhud'),
            'ai_create' => get_string('ai_btn_create', 'block_playerhud'),
            'add_item' => get_string('item_new', 'block_playerhud'),
            'select_all' => get_string('selectall'),
            'select' => get_string('select'),
            'col_image' => get_string('item_image', 'block_playerhud'),
            'col_name' => get_string('item_name', 'block_playerhud'),
            'col_xp' => get_string('item_xp', 'block_playerhud'),
            'col_enabled' => get_string('enabled', 'block_playerhud'),
            'col_drops' => get_string('drops', 'block_playerhud'),
            'actions' => get_string('actions'),
            'secret' => get_string('secret', 'block_playerhud'),
            'yes' => get_string('yes'),
            'no' => get_string('no'),
            'hide' => get_string('click_to_hide', 'block_playerhud'),
            'show' => get_string('click_to_show', 'block_playerhud'),
            'edit' => get_string('edit'),
            'delete' => get_string('delete'),
            'manage_drops' => get_string('manage_drops_title', 'block_playerhud', ''),
            'empty' => get_string('items_none', 'block_playerhud'),
            'delete_selected' => get_string('delete_selected', 'block_playerhud'),
            'infinite_drops' => get_string('infinite_drops', 'block_playerhud'),
        ];

        // 2. Statistics.
        $totalitems = $DB->count_records('block_playerhud_items', ['blockinstanceid' => $this->instanceid]);
        $sqldrops = "SELECT COUNT(d.id)
                       FROM {block_playerhud_drops} d
                       JOIN {block_playerhud_items} i ON d.itemid = i.id
                      WHERE i.blockinstanceid = ?";
        $totaldrops = $DB->count_records_sql($sqldrops, [$this->instanceid]);
        $summarytext = get_string('summary_stats', 'block_playerhud', ['items' => $totalitems, 'drops' => $totaldrops]);

        // 3. Pagination and Search.
        $page    = optional_param('page', 0, PARAM_INT);
        $perpage = 30;

        $allowedsorts = ['name', 'xp', 'enabled'];
        if (!in_array($this->sort, $allowedsorts)) {
            $this->sort = 'xp';
        }

        $items = $DB->get_records(
            'block_playerhud_items',
            ['blockinstanceid' => $this->instanceid],
            // The id breaks ties, or rows with the same value could show on two pages and on none.
            "{$this->sort} {$this->dir}, id {$this->dir}",
            '*',
            $page * $perpage,
            $perpage
        );

        // 4. Prepare Data for Template.
        $itemsdata = [];
        $context = \context_block::instance($this->instanceid);
        $counter = ($page * $perpage) + 1;
        $powerbadgelabels = [
            'avatar_profile'     => get_string('item_power_badge_avatar', 'block_playerhud'),
            'deadline_extension' => get_string('item_power_deadline', 'block_playerhud'),
        ];

        // Pre-load modinfo once — used for LP activity checks and badge details.
        $modinfo = get_fast_modinfo($this->courseid);

        // Check LP activities once before the loop to avoid N+1 queries.
        $lpisinstalled = class_exists('\local_latepenalty\recalculator');
        $lprulecmids = $lpisinstalled ? $this->get_lp_rule_cmids($modinfo) : [];

        if ($items) {
            $dropscounts = [];
            $dropstotals = [];
            $dropsinfinite = [];
            $itemids = array_keys($items);
            if (!empty($itemids)) {
                [$insql, $inparams] = $DB->get_in_or_equal($itemids);
                $sql = "SELECT itemid,
                               COUNT(id) AS count,
                               SUM(CASE WHEN maxusage > 0 THEN maxusage ELSE 0 END) AS totaluses,
                               MAX(CASE WHEN maxusage = 0 THEN 1 ELSE 0 END) AS hasinfinite
                          FROM {block_playerhud_drops}
                         WHERE itemid $insql
                      GROUP BY itemid";
                $dropsrows = $DB->get_records_sql($sql, $inparams);
                foreach ($dropsrows as $row) {
                    $dropscounts[$row->itemid] = (int)$row->count;
                    $dropstotals[$row->itemid] = (int)$row->totaluses;
                    $dropsinfinite[$row->itemid] = (bool)$row->hasinfinite;
                }
            }

            // Bulk load media.
            $allmedia = \block_playerhud\utils::get_items_display_data($items, $context);

            foreach ($items as $item) {
                $mediadata = $allmedia[$item->id];

                $dropscount = $dropscounts[$item->id] ?? 0;
                $dropstotaluses = $dropstotals[$item->id] ?? 0;
                $dropisinfinite = $dropsinfinite[$item->id] ?? false;

                $itemsdata[] = [
                    'id' => $item->id,
                    'counter' => $counter++,
                    'name' => utils::plain_string($item->name),
                    'xp' => $item->xp,
                    'enabled' => (bool)$item->enabled,
                    'secret' => (bool)$item->secret,

                    // Image.
                    'is_image' => $mediadata['is_image'],
                    'image_url' => $mediadata['is_image'] ? $mediadata['url'] : '',
                    'image_content' => $mediadata['is_image'] ? '' : strip_tags($mediadata['content']),

                    // Description (Safe HTML).
                    'description_html' => !empty($item->description) ? format_text($item->description, FORMAT_HTML) : "",

                    // Preview data-* attributes rendered individually via {{...}} in template.
                    // Same text as the visible name: the preview shows the item as students see it.
                    'preview_data_name' => utils::plain_string($item->name),
                    'preview_data_xp' => $item->xp . ' ' . get_string('xp', 'block_playerhud'),
                    'preview_data_image' => $mediadata['is_image']
                        ? $mediadata['url']
                        : strip_tags($mediadata['content']),
                    'preview_data_isimage' => $mediadata['is_image'] ? 1 : 0,

                    // Drops & Buttons.
                    'drops_count' => $dropscount,
                    'drops_total_uses' => $dropstotaluses,
                    'drops_has_infinite' => $dropisinfinite,
                    'drops_has_finite' => ($dropstotaluses > 0),
                    'btn_drops_class' => ($dropscount > 0) ? 'btn-info text-white' : 'btn-outline-secondary',
                    'confirm_msg' => s(
                        get_string('item_delete_confirm', 'block_playerhud', utils::plain_string($item->name))
                    ),

                    // URLs.
                    'url_toggle' => (new moodle_url($baseurl, [
                        'action' => 'toggle',
                        'itemid' => $item->id,
                        'sesskey' => sesskey(),
                        'sort' => $this->sort,
                        'dir' => $this->dir,
                        'page' => $page,
                    ]))->out(false),
                    'url_edit' => (new moodle_url($baseurl, ['action' => 'edit', 'itemid' => $item->id]))->out(false),
                    'url_delete' => (new moodle_url($baseurl, [
                        'action' => 'delete',
                        'itemid' => $item->id,
                        'sesskey' => sesskey(),
                        'sort' => $this->sort,
                        'dir' => $this->dir,
                    ]))->out(false),
                    'url_drops' => (new moodle_url('/blocks/playerhud/manage_drops.php', [
                        'instanceid' => $this->instanceid,
                        'itemid' => $item->id,
                        'id' => $this->courseid,
                    ]))->out(false),

                    // Power badge.
                    'has_power'          => !empty($item->action_type),
                    'power_badge'        => $powerbadgelabels[$item->action_type]
                        ?? edit_item_form::power_label((string) $item->action_type),
                    'power_badge_detail' => (static function () use ($item, $modinfo): string {
                        if ($item->action_type !== 'deadline_extension') {
                            return '';
                        }
                        $av   = !empty($item->action_value) ? json_decode($item->action_value, true) : [];
                        $days = (int)($av['days'] ?? 1);
                        $cmid = (int)($av['cmid'] ?? 0);
                        $daysstr = $days === 1
                            ? get_string('item_lp_day', 'block_playerhud')
                            : get_string('item_lp_days', 'block_playerhud', $days);
                        $actlabel = get_string('item_lp_any_activity', 'block_playerhud');
                        if ($cmid !== 0) {
                            $actlabel = isset($modinfo->cms[$cmid])
                                ? utils::plain_string($modinfo->cms[$cmid]->name)
                                : get_string('item_lp_missing_option', 'block_playerhud');
                        }
                        return $daysstr . ' · ' . $actlabel;
                    })(),
                    'lp_warning'  => ($item->action_type === 'deadline_extension')
                        && $lpisinstalled
                        && empty($lprulecmids),
                    'lp_activity_closed' => $lpisinstalled
                        && !empty($lprulecmids)
                        && $this->is_pinned_activity_closed($item, $modinfo, $lprulecmids),

                    // Item specific strings.
                    'str_manage_drops' => get_string('manage_drops_title', 'block_playerhud', utils::plain_string($item->name)),
                    'str_secret' => $str['secret'],
                    'str_yes' => $str['yes'],
                    'str_no' => $str['no'],
                    'str_hide' => $str['hide'],
                    'str_show' => $str['show'],
                    'str_edit' => $str['edit'],
                    'str_delete' => $str['delete'],
                    'str_select' => $str['select'],
                ];
            }
        }

        // 5. Sort Links (Returning Data, not HTML).
        $headers = [
            'name' => $this->get_sort_data('name', $str['col_name'], $baseurl),
            'xp' => $this->get_sort_data('xp', $str['col_xp'], $baseurl),
            'enabled' => $this->get_sort_data('enabled', $str['col_enabled'], $baseurl),
        ];

        // 6. Final Data for Mustache.
        $templatedata = [
            'base_url' => $baseurl->out(false),
            'sesskey' => sesskey(),
            'summary_text' => $summarytext,
            'summary_hint' => get_string('summary_stats_hint', 'block_playerhud'),
            'str_legend_title' => get_string('drops_legend_title', 'block_playerhud'),
            'str_legend_locations' => get_string('drops_legend_locations', 'block_playerhud'),
            'str_legend_uses' => get_string('drops_legend_uses', 'block_playerhud'),
            'str_legend_infinite' => get_string('drops_legend_infinite', 'block_playerhud'),
            'url_add' => (new moodle_url($baseurl, ['action' => 'add']))->out(false),
            'url_distribute' => (new moodle_url($baseurl, ['action' => 'distribute']))->out(false),
            'str_distribute' => get_string('distribute_btn', 'block_playerhud'),
            'url_all_drops' => (new moodle_url($baseurl, ['action' => 'alldrops']))->out(false),
            'str_all_drops_btn' => get_string('all_drops_btn', 'block_playerhud'),
            'str_all_drops_more' => get_string('all_drops_more', 'block_playerhud'),
            'items' => $itemsdata,
            // The page links keep the order, or the next page would come from another order.
            'paging_bar' => $OUTPUT->paging_bar(
                $totalitems,
                $page,
                $perpage,
                new moodle_url($baseurl, ['sort' => $this->sort, 'dir' => $this->dir]),
                'page'
            ),

            // Structured headers object.
            'headers' => $headers,

            // Global Strings.
            'str_ai_create' => $str['ai_create'],
            'str_add_item' => $str['add_item'],
            'str_select_all' => $str['select_all'],
            'str_col_image' => $str['col_image'],
            'str_col_drops' => $str['col_drops'],
            'str_infinite_drops' => $str['infinite_drops'],
            'str_actions' => $str['actions'],
            'str_empty' => $str['empty'],
            'str_delete_selected' => $str['delete_selected'],

            // PlayerCoin button.
            'str_playercoin_create' => get_string('playercoin_create', 'block_playerhud'),

            // Avatar pack button.
            'str_avatar_pack_create' => get_string('avatar_pack_create', 'block_playerhud'),

            // Modals.
            'modal_ai_html' => $OUTPUT->render_from_template('block_playerhud/modal_ai', [
                'max_amount' => \block_playerhud\external\generate_ai_content::MAX_AMOUNT,
                'tone_options' => [
                    ['value' => 'scifi', 'label' => get_string('ai_tone_scifi', 'block_playerhud')],
                    ['value' => 'fantasy', 'label' => get_string('ai_tone_fantasy', 'block_playerhud')],
                    ['value' => 'mystery', 'label' => get_string('ai_tone_mystery', 'block_playerhud')],
                    ['value' => 'academic', 'label' => get_string('ai_tone_academic', 'block_playerhud')],
                ],
            ]),
            'modal_preview_html' => $OUTPUT->render_from_template('block_playerhud/modal_item', []),
        ];

        // 7. JS Initialization — strings preloaded via strings_for_js to avoid the
        // 1024-char js_call_amd argument limit (triggered with longer locales like Spanish).
        $PAGE->requires->strings_for_js([
            'ai_validation_theme_item',
            'ai_success',
            'gen_copy',
            'great',
            'ai_creating',
            'no_description',
            'delete_selected',
            'delete_n_items',
            'delete_one_item',
            'confirm_bulk_delete',
            'ai_created_count',
            'playercoin_created',
            'playercoin_already_exists',
            'playercoin_drop_title',
            'playercoin_drop_confirm',
            'playercoin_drop_yes',
            'playercoin_drop_no',
        ], 'block_playerhud');
        $PAGE->requires->string_for_js('confirmation', 'admin');
        $PAGE->requires->strings_for_js(['yes', 'cancel', 'success'], 'moodle');

        $jsvars = [
            'courseid' => $this->courseid,
            'instanceid' => $this->instanceid,
        ];
        $PAGE->requires->js_call_amd('block_playerhud/manage_items', 'init', [$jsvars]);

        return $OUTPUT->render_from_template('block_playerhud/manage_items_table', $templatedata);
    }

    /**
     * Render the all-drops overview (flat list across all items).
     *
     * @param moodle_url $baseurl Base URL for the items tab.
     * @return string HTML content.
     */
    protected function render_all_drops_view(moodle_url $baseurl): string {
        global $DB, $OUTPUT;

        $page    = optional_param('page', 0, PARAM_INT);
        $perpage = 30;

        $sql = "SELECT d.id, d.name AS drop_name, d.code, d.maxusage, d.value, d.respawntime,
                       i.id AS itemid, i.name AS item_name
                  FROM {block_playerhud_drops} d
                  JOIN {block_playerhud_items} i ON i.id = d.itemid
                 WHERE i.blockinstanceid = :instanceid
              ORDER BY i.name ASC, d.name ASC, d.id ASC";
        $alldrops = array_values($DB->get_records_sql($sql, ['instanceid' => $this->instanceid]));

        // Assign a sequential number per unique item (same item → same number).
        $itemnumbers = [];
        $itemcounter = 0;
        foreach ($alldrops as $drop) {
            if (!isset($itemnumbers[$drop->itemid])) {
                $itemnumbers[$drop->itemid] = ++$itemcounter;
            }
        }

        $total       = count($alldrops);
        $pageslice   = array_slice($alldrops, $page * $perpage, $perpage);
        $dropsdata = [];
        foreach ($pageslice as $drop) {
            $dropsdata[] = [
                'item_number'     => $itemnumbers[$drop->itemid],
                'item_name'       => utils::plain_string($drop->item_name),
                'drop_name'       => utils::plain_string($drop->drop_name),
                'drop_name_plain' => utils::plain_string($drop->drop_name),
                'code'            => s($drop->code),
                'is_infinite'     => ($drop->maxusage == 0),
                'maxusage'        => $drop->maxusage,
                'value'           => $drop->value,
                'is_immediate'    => ($drop->respawntime == 0),
                'respawntime_fmt' => format_time($drop->respawntime),
                'url_edit'        => (new moodle_url('/blocks/playerhud/edit_drop.php', [
                    'instanceid' => $this->instanceid,
                    'courseid'   => $this->courseid,
                    'itemid'     => $drop->itemid,
                    'dropid'     => $drop->id,
                ]))->out(false),
            ];
        }

        $templatedata = [
            'url_back'        => $baseurl->out(false),
            'has_drops'       => !empty($dropsdata),
            'drops'           => $dropsdata,
            // The page links name the view, or the next page would open the item list instead of the drops.
            'paging_bar'      => $OUTPUT->paging_bar(
                $total,
                $page,
                $perpage,
                new moodle_url($baseurl, ['action' => 'alldrops']),
                'page'
            ),
            'has_paging'      => ($total > $perpage),
            'str_title'       => get_string('all_drops_title', 'block_playerhud'),
            'str_desc'        => get_string('all_drops_desc', 'block_playerhud'),
            'str_back'        => get_string('back', 'block_playerhud'),
            'str_col_num'     => '#',
            'str_col_item'    => get_string('item_name', 'block_playerhud'),
            'str_col_drop'    => get_string('drop_name_label', 'block_playerhud'),
            'str_col_code'    => get_string('drops_col_code', 'block_playerhud'),
            'str_col_usage'   => get_string('maxusage', 'block_playerhud'),
            'str_col_value'   => get_string('drop_value', 'block_playerhud'),
            'str_col_respawn' => get_string('respawntime', 'block_playerhud'),
            'str_col_actions' => get_string('actions'),
            'str_edit'        => get_string('edit'),
            'str_empty'       => get_string('all_drops_empty', 'block_playerhud'),
            'str_infinite'    => get_string('infinite_drops', 'block_playerhud'),
            'str_immediate'   => get_string('drops_immediate', 'block_playerhud'),
        ];

        return $OUTPUT->render_from_template('block_playerhud/all_drops_list', $templatedata);
    }

    /**
     * Render the drop distribution view.
     *
     * @param moodle_url $baseurl Base URL for the items tab.
     * @return string HTML content.
     */
    protected function render_distribute_view(moodle_url $baseurl): string {
        global $DB, $PAGE, $OUTPUT;

        // 1. Load one page of drops with their item info (including image). Each row carries a
        // select of every eligible activity, so the page grows with drops x activities: paged
        // like the all-drops view.
        $page    = optional_param('page', 0, PARAM_INT);
        $perpage = 30;
        $from = "FROM {block_playerhud_drops} d
                 JOIN {block_playerhud_items} i ON d.itemid = i.id
                WHERE i.blockinstanceid = :instanceid";
        $total = $DB->count_records_sql("SELECT COUNT(1) $from", ['instanceid' => $this->instanceid]);
        $sql = "SELECT d.id, d.code, d.name AS drop_name,
                       i.id AS item_id, i.name AS item_name, i.image AS item_image
                $from
              ORDER BY i.name ASC, d.name ASC, d.id ASC";
        $drops = $DB->get_records_sql($sql, ['instanceid' => $this->instanceid], $page * $perpage, $perpage);

        // 2. Load all course modules that have editable text fields, the news forum included:
        // the teacher chooses each destination here, and a drop the wizard left unplaced for the
        // PlayerCoin or the Secret Item belongs in that forum.
        $modules = \block_playerhud\local\drop_distribution::get_eligible_modules($this->courseid, true, true);
        $newsforumcmid = \block_playerhud\utils::find_news_forum_cmid($this->courseid);
        foreach ($modules as &$mod) {
            // Mustache-friendly int flags alongside the booleans, for this view only.
            $mod['supports_content_int'] = $mod['supports_content'] ? 1 : 0;
            $mod['is_label_int'] = $mod['is_label'] ? 1 : 0;
        }
        unset($mod);

        // 3. Pre-compute which cmids already contain each drop's shortcode.
        $codesbydropid = [];
        foreach ($drops as $drop) {
            $codesbydropid[$drop->id] = $drop->code;
        }
        $insertedmap = \block_playerhud\local\drop_distribution::find_inserted_cmids($codesbydropid, $modules);

        // 4. Bulk-load item images to avoid N+1.
        $context = \context_block::instance($this->instanceid);
        $itemsforimg = [];
        foreach ($drops as $drop) {
            if (!isset($itemsforimg[$drop->item_id])) {
                $fakeitem = new \stdClass();
                $fakeitem->id = $drop->item_id;
                $fakeitem->image = $drop->item_image;
                $itemsforimg[$drop->item_id] = $fakeitem;
            }
        }
        $allmedia = \block_playerhud\utils::get_items_display_data($itemsforimg, $context);

        // The forum is offered but never suggested: on a bare course it would be the only
        // candidate for every drop.
        $suggestable = array_values(array_filter(
            $modules,
            static fn(array $mod): bool => $newsforumcmid === null || (int) $mod['cmid'] !== (int) $newsforumcmid
        ));

        // 5. Build data for each drop row.
        $dropsdata = [];
        foreach ($drops as $drop) {
            $insertedinfo = $insertedmap[$drop->id] ?? ['cmids' => [], 'first_cmid' => null, 'first_field' => 'intro'];
            $insertedcmids = $insertedinfo['cmids'];
            $insertedanywhere = !empty($insertedcmids);

            // For inserted drops use the actual location; for pending use heuristic suggestion.
            if ($insertedanywhere) {
                $suggestedcmid = $insertedinfo['first_cmid'];
            } else {
                $suggested = \block_playerhud\local\drop_distribution::suggest_module(
                    $drop->drop_name . ' ' . $drop->item_name,
                    $suggestable
                );
                $suggestedcmid = $suggested ? $suggested['cmid'] : null;
            }

            // Build human-readable list of activities where this drop is already present.
            $insertednames = [];
            foreach ($modules as $mod) {
                if (in_array($mod['cmid'], $insertedcmids)) {
                    $insertednames[] = $mod['name'];
                }
            }

            $rowmodules = [];
            foreach ($modules as $mod) {
                $m = $mod;
                $m['selected'] = ($suggestedcmid && $mod['cmid'] === $suggestedcmid);
                $rowmodules[] = $m;
            }

            // Image data for the item.
            $mediadata = $allmedia[$drop->item_id] ?? ['is_image' => false, 'url' => '', 'content' => ''];

            $dropsdata[] = [
                'id'                  => $drop->id,
                'code'                => $drop->code,
                'drop_name'           => utils::plain_string($drop->drop_name),
                'item_name'           => utils::plain_string($drop->item_name),
                'is_image'            => (bool)$mediadata['is_image'],
                'image_url'           => $mediadata['is_image'] ? $mediadata['url'] : '',
                'image_content'       => $mediadata['is_image'] ? '' : strip_tags($mediadata['content']),
                'modules'             => $rowmodules,
                'inserted_cmids_json'  => json_encode($insertedcmids),
                'inserted_anywhere'     => $insertedanywhere,
                'inserted_anywhere_int' => $insertedanywhere ? 1 : 0,
                'inserted_field'      => $insertedinfo['first_field'],
                'inserted_field_label' => $insertedanywhere
                    ? get_string(
                        $insertedinfo['first_field'] === 'content'
                            ? 'distribute_field_content'
                            : 'distribute_field_intro',
                        'block_playerhud'
                    )
                    : '',
                'inserted_names'      => implode(', ', $insertednames),
            ];
        }

        // 4. Template data.
        $templatedata = [
            'instanceid'          => $this->instanceid,
            'courseid'            => $this->courseid,
            'url_back'            => $baseurl->out(false),
            'drops'               => $dropsdata,
            'has_drops'           => !empty($dropsdata),
            'has_modules'         => !empty($modules),
            // The page links name the view, or the next page would open the item list instead of the drops.
            'paging_bar'          => $OUTPUT->paging_bar(
                $total,
                $page,
                $perpage,
                new moodle_url($baseurl, ['action' => 'distribute']),
                'page'
            ),
            'has_paging'          => ($total > $perpage),
            'str_title'           => get_string('distribute_title', 'block_playerhud'),
            'str_desc'            => get_string('distribute_desc', 'block_playerhud'),
            'str_select_all'      => get_string('selectall'),
            'str_col_drop'        => get_string('distribute_col_drop', 'block_playerhud'),
            'str_col_activity'    => get_string('distribute_col_activity', 'block_playerhud'),
            'str_col_field'       => get_string('distribute_col_field', 'block_playerhud'),
            'str_col_position'    => get_string('distribute_col_position', 'block_playerhud'),
            'str_col_status'      => get_string('distribute_col_status', 'block_playerhud'),
            'str_no_drops'        => get_string('distribute_no_drops', 'block_playerhud'),
            'str_no_modules'      => get_string('distribute_err_no_modules', 'block_playerhud'),
            'str_back'            => get_string('back', 'block_playerhud'),
            'str_field_intro'     => get_string('distribute_field_intro', 'block_playerhud'),
            'str_field_content'   => get_string('distribute_field_content', 'block_playerhud'),
            'str_field_label'     => get_string('distribute_field_intro_label', 'block_playerhud'),
            'str_pos_top'         => get_string('distribute_pos_top', 'block_playerhud'),
            'str_pos_bottom'      => get_string('distribute_pos_bottom', 'block_playerhud'),
        ];

        // 5. JS initialisation.
        $jsvars = [
            'instanceid' => $this->instanceid,
            'courseid'   => $this->courseid,
            'strings'    => [
                'inserting'        => get_string('distribute_inserting', 'block_playerhud'),
                'inserted'         => get_string('distribute_inserted', 'block_playerhud'),
                'btn_insert'       => get_string('distribute_btn', 'block_playerhud'),
                'field_intro'      => get_string('distribute_field_intro', 'block_playerhud'),
                'field_content'    => get_string('distribute_field_content', 'block_playerhud'),
                'field_label'      => get_string('distribute_field_intro_label', 'block_playerhud'),
                'insert_selected'  => get_string('distribute_insert_selected', 'block_playerhud', '__N__'),
                'no_selection'     => get_string('distribute_no_selection', 'block_playerhud'),
                'remove'           => get_string('distribute_remove', 'block_playerhud'),
                'removing'         => get_string('distribute_removing', 'block_playerhud'),
                'remove_confirm'   => get_string('distribute_remove_confirm', 'block_playerhud'),
                'undo_selected'    => get_string('distribute_undo_selected', 'block_playerhud', '__N__'),
            ],
        ];
        $PAGE->requires->js_call_amd('block_playerhud/distribute_drops', 'init', [$jsvars]);

        return $OUTPUT->render_from_template('block_playerhud/distribute_drops', $templatedata);
    }

    /**
     * Helper to generate sort data (HTML-free).
     *
     * @param string $colname Column name.
     * @param string $label Column label.
     * @param moodle_url $baseurl Base URL.
     * @return array Sort data.
     */
    private function get_sort_data(string $colname, string $label, moodle_url $baseurl): array {
        // Default icon class.
        $icon = 'fa-sort text-muted opacity-25';
        $nextdir = 'ASC';
        $active = false;

        if ($this->sort == $colname) {
            $active = true;
            if ($this->dir == 'ASC') {
                $icon = 'fa-sort-asc text-primary';
                $nextdir = 'DESC';
            } else {
                $icon = 'fa-sort-desc text-primary';
                $nextdir = 'ASC';
            }
        }

        return [
            'url' => (new moodle_url($baseurl, ['sort' => $colname, 'dir' => $nextdir]))->out(false),
            'label' => $label,
            'icon_class' => $icon,
            'active' => $active,
        ];
    }

    /**
     * The activity a deadline item of this instance is pinned to.
     *
     * @param int $itemid Item ID.
     * @return int The course module id, 0 for any activity or utils::ACTIVITY_MISSING.
     */
    protected function get_extension_cmid(int $itemid): int {
        global $DB;

        $item = $DB->get_record(
            'block_playerhud_items',
            ['id' => $itemid, 'blockinstanceid' => $this->instanceid],
            'action_type, action_value'
        );
        if (!$item || $item->action_type !== 'deadline_extension') {
            return 0;
        }
        $actionvalue = json_decode((string) $item->action_value, true);

        return (int) ($actionvalue['cmid'] ?? 0);
    }

    /**
     * Return LP-eligible activities (those with an enabled late penalty rule) for this course.
     *
     * @return array cmid => activity name map.
     */
    protected function get_lp_activities(): array {
        $cms = get_fast_modinfo($this->courseid)->get_cms();

        $activities = [];
        foreach (\block_playerhud\local\latepenalty_bridge::get_enabled_rules(array_keys($cms)) as $rule) {
            if (!$cms[$rule->cmid]->deletioninprogress) {
                $activities[$rule->cmid] = format_string($cms[$rule->cmid]->name);
            }
        }
        return $activities;
    }

    /**
     * The activities of this course with an enabled late penalty rule.
     *
     * @param \course_modinfo $modinfo The course's modinfo.
     * @return int[] Course module IDs.
     */
    protected function get_lp_rule_cmids(\course_modinfo $modinfo): array {
        return array_keys(\block_playerhud\local\latepenalty_bridge::get_enabled_rules(array_keys($modinfo->get_cms())));
    }

    /**
     * Whether students cannot use a deadline item because the activity it is pinned to is hidden or has no
     * enabled late penalty rule.
     *
     * An activity that is no longer in the course is not reported here: the badge of the item already says so.
     *
     * @param \stdClass $item Item record.
     * @param \course_modinfo $modinfo The course's modinfo.
     * @param int[] $rulecmids Activities with an enabled rule, from get_lp_rule_cmids().
     * @return bool
     */
    protected function is_pinned_activity_closed(\stdClass $item, \course_modinfo $modinfo, array $rulecmids): bool {
        if ($item->action_type !== 'deadline_extension') {
            return false;
        }
        $action = !empty($item->action_value) ? json_decode($item->action_value, true) : [];
        $cmid = (int) ($action['cmid'] ?? 0);
        $cm = $modinfo->cms[$cmid] ?? null;

        return $cm !== null && (!$cm->visible || $cm->deletioninprogress || !in_array($cmid, $rulecmids, true));
    }
}
