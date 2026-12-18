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

namespace block_playerhud\output\view;

use renderable;
use templatable;
use renderer_base;
use moodle_url;

/**
 * Collection tab output renderer.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tab_collection implements renderable, templatable {
    /**
     * Max length for an activity name shown in the deadline-extension <option> label.
     *
     * A native <select> popup sizes itself to the widest option and renders outside the
     * normal page flow, so a long activity name overflows past neighbouring cards no matter
     * what CSS is applied to the select or its ancestors.
     */
    private const LP_ACTIVITY_NAME_MAXLEN = 45;

    /** @var \stdClass Block configuration. */
    protected $config;

    /** @var \stdClass Player object. */
    protected $player;

    /** @var int Block instance ID. */
    protected $instanceid;

    /** @var array|null Memoised result of get_lp_activities(), null until first computed. */
    protected ?array $lpactivitiescache = null;

    /**
     * Constructor.
     *
     * @param \stdClass $config Block configuration.
     * @param \stdClass $player Player object.
     * @param int $instanceid Block instance ID.
     */
    public function __construct(\stdClass $config, \stdClass $player, int $instanceid) {
        $this->config = $config;
        $this->player = $player;
        $this->instanceid = $instanceid;
    }

    /**
     * Export this data so it can be used as the context for a mustache template.
     *
     * @param renderer_base $output The renderer.
     * @return array Data for the template.
     */
    public function export_for_template(renderer_base $output): array {
        global $DB, $CFG, $PAGE;

        // 1. Capture sort parameter (Default: recent).
        $currentsort = optional_param('sort', 'recent', PARAM_ALPHANUMEXT);

        // 2. Fetch Inventory from DB, scoped to this block instance.
        $sql = "SELECT inv.*, d.maxusage as drop_maxusage
                  FROM {block_playerhud_inventory} inv
                  JOIN {block_playerhud_items} it ON it.id = inv.itemid
             LEFT JOIN {block_playerhud_drops} d ON inv.dropid = d.id
                 WHERE inv.userid = :userid
                   AND it.blockinstanceid = :instanceid
                   AND inv.source NOT IN ('revoked', 'consumed')";

        $rawinventory = $DB->get_records_sql($sql, [
            'userid' => $this->player->userid,
            'instanceid' => $this->instanceid,
        ]);

        $inventorybyitem = [];
        if ($rawinventory) {
            foreach ($rawinventory as $inv) {
                $inventorybyitem[$inv->itemid][] = $inv;
            }
        }

        // 2b. New-engine current balance per item (block_playerhud_stack), scoped to instance.
        $stacksql = "SELECT s.itemid, s.qty
                       FROM {block_playerhud_stack} s
                       JOIN {block_playerhud_items} it ON it.id = s.itemid
                      WHERE s.userid = :userid AND it.blockinstanceid = :instanceid AND s.qty > 0";
        $stackbalances = $DB->get_records_sql_menu($stacksql, [
            'userid' => $this->player->userid,
            'instanceid' => $this->instanceid,
        ]);

        // 2c. New-engine grant history (positive, non-revoked), to feed last-activity timestamp
        // and origin breakdown for items obtained only through the new engine — mirroring what
        // the legacy per-copy loop below derives from $usercopies.
        $stacklogsql = "SELECT sl.id, sl.itemid, sl.source, sl.delta, sl.timecreated
                           FROM {block_playerhud_stack_log} sl
                           JOIN {block_playerhud_items} it ON it.id = sl.itemid
                          WHERE sl.userid = :userid AND it.blockinstanceid = :instanceid
                                AND sl.delta > 0 AND sl.source <> 'revoked'";
        $stacklograws = $DB->get_records_sql($stacklogsql, [
            'userid' => $this->player->userid,
            'instanceid' => $this->instanceid,
        ]);
        $stacklogbyitem = [];
        foreach ($stacklograws as $lograw) {
            $stacklogbyitem[$lograw->itemid][] = $lograw;
        }

        // Fetch all items.
        $allitems = $DB->get_records('block_playerhud_items', ['blockinstanceid' => $this->instanceid], 'xp ASC');

        // Check player class for visibility.
        $myclassid = 0;
        $prog = $DB->get_record('block_playerhud_rpg_progress', [
            'userid' => $this->player->userid,
            'blockinstanceid' => $this->instanceid,
        ]);
        if ($prog) {
            $myclassid = $prog->classid;
        }
        $xpunit = get_string('xp', 'block_playerhud');

        // BULK FETCH: Check which items have infinite drops (Zero N+1 Optimization).
        $sqlinf = "SELECT DISTINCT itemid, 1 as is_inf
                     FROM {block_playerhud_drops}
                    WHERE blockinstanceid = :pid AND maxusage = 0";
        $infinitedrops = $DB->get_records_sql_menu($sqlinf, ['pid' => $this->instanceid]);

        $itemsdata = [];
        $context = \context_block::instance($this->instanceid);

        if ($allitems) {
            // Bulk load media for all collection items.
            $allmedia = \block_playerhud\utils::get_items_display_data($allitems, $context);

            foreach ($allitems as $item) {
                $usercopies = isset($inventorybyitem[$item->id]) ? $inventorybyitem[$item->id] : [];
                $stackentries = $stacklogbyitem[$item->id] ?? [];
                $newbalance = (int)($stackbalances[$item->id] ?? 0);
                $totalcount = count($usercopies) + $newbalance;

                // Visibility Rules (If item not owned).
                if ($totalcount == 0) {
                    if (!$item->enabled) {
                        continue;
                    }
                    if (!\block_playerhud\utils::is_visible_for_class($item->required_class_id, $myclassid)) {
                        continue;
                    }
                }

                $media = $allmedia[$item->id];

                // Use the pre-loaded bulk array.
                $isinfiniteconfig = isset($infinitedrops[$item->id]);
                $jspayload = $media['is_image'] ? $media['url'] : strip_tags($media['content']);

                // Separate count (Finite vs Infinite).
                $countinfinite = 0;
                $countfinite = 0;
                $lastts = 0;

                foreach ($usercopies as $copy) {
                    if ($copy->timecreated > $lastts) {
                        $lastts = $copy->timecreated;
                    }
                    if (!is_null($copy->drop_maxusage) && $copy->drop_maxusage == 0) {
                        $countinfinite++;
                    } else {
                        $countfinite++;
                    }
                }
                foreach ($stackentries as $entry) {
                    if ($entry->timecreated > $lastts) {
                        $lastts = $entry->timecreated;
                    }
                }

                // Format name for sorting.
                $visiblename = \block_playerhud\utils::plain_string($item->name);
                $sortname = $visiblename;

                // Uncollected Item Logic.
                if ($totalcount == 0) {
                    $itemobj = [
                        'card_class' => 'ph-missing',
                        'date_str' => '&nbsp;',
                    ];

                    if ($item->secret) {
                        $itemobj['name'] = get_string('secret_name', 'block_playerhud');
                        $sortname = 'zzzz_secret';
                        $itemobj['xp_text'] = "???";
                        $itemobj['description'] = get_string('secret_desc', 'block_playerhud');
                        $itemobj['is_image'] = false;
                        $itemobj['image_content'] = '❓';
                        $itemobj['data_image_payload'] = '❓';
                    } else {
                        $itemobj['name'] = $visiblename;
                        $itemobj['xp_text'] = (max(0, (int) $item->xp) . ' ' . $xpunit);
                        $itemobj['description'] = format_text($item->description, FORMAT_HTML, ['context' => $context]);
                        $itemobj['is_image'] = $media['is_image'];
                        $itemobj['image_url'] = $media['is_image'] ? $media['url'] : '';
                        $itemobj['image_content'] = $media['is_image'] ? '' : strip_tags($media['content']);
                        $itemobj['data_image_payload'] = $jspayload;
                    }
                } else {
                    // Collected Item Logic.
                    $itemobj = [
                        'card_class' => 'ph-owned',
                        'name' => $visiblename,
                        'xp_text' => (max(0, (int) $item->xp) . ' ' . $xpunit),
                        'description' => format_text($item->description, FORMAT_HTML, ['context' => $context]),
                        'is_image' => $media['is_image'],
                        'image_url' => $media['is_image'] ? $media['url'] : '',
                        'image_content' => $media['is_image'] ? '' : strip_tags($media['content']),
                        'data_image_payload' => $jspayload,
                    ];

                    // Origins.
                    $itemobj['origin_map'] = 0;
                    $itemobj['origin_shop'] = 0;
                    $itemobj['origin_quest'] = 0;
                    $itemobj['origin_teacher'] = 0;
                    $itemobj['origin_game'] = 0;
                    foreach ($usercopies as $copy) {
                        $src = $copy->source ?? '';
                        if ($src == 'map') {
                            $itemobj['origin_map']++;
                        } else if ($src == 'shop') {
                            $itemobj['origin_shop']++;
                        } else if ($src == 'quest') {
                            $itemobj['origin_quest']++;
                        } else if ($src == 'teacher') {
                            $itemobj['origin_teacher']++;
                        } else {
                            // Any source outside PlayerHUD's own 4 (map/shop/quest/teacher) is an
                            // external game plugin (e.g. mod_playerwords) granting the item.
                            $itemobj['origin_game']++;
                        }
                    }
                    foreach ($stackentries as $entry) {
                        $src = $entry->source ?? '';
                        $delta = (int)$entry->delta;
                        if ($src == 'map') {
                            $itemobj['origin_map'] += $delta;
                        } else if ($src == 'shop') {
                            $itemobj['origin_shop'] += $delta;
                        } else if ($src == 'quest') {
                            $itemobj['origin_quest'] += $delta;
                        } else if ($src == 'teacher') {
                            $itemobj['origin_teacher'] += $delta;
                        } else {
                            $itemobj['origin_game'] += $delta;
                        }
                    }
                    if (
                        $itemobj['origin_map'] ||
                        $itemobj['origin_shop'] ||
                        $itemobj['origin_quest'] ||
                        $itemobj['origin_teacher'] ||
                        $itemobj['origin_game']
                    ) {
                        $itemobj['has_origins'] = true;
                    }

                    // Compact display counterpart, mirroring count/count_display: a large
                    // origin count (e.g. a currency item bought many times) must not inflate
                    // the card the same way the main count badge already avoids it. The raw
                    // origin_* values stay untouched — the mustache section tags gating each
                    // badge ({{#origin_map}}...) key off them.
                    foreach (['origin_map', 'origin_shop', 'origin_quest', 'origin_teacher', 'origin_game'] as $originkey) {
                        $itemobj[$originkey . '_display'] = \block_playerhud\utils::format_compact_number(
                            $itemobj[$originkey]
                        );
                    }

                    // New Badge.
                    $lastview = $this->player->last_inventory_view ?? 0;
                    if ($lastts > $lastview) {
                        $itemobj['badge_new'] = true;
                    }

                    // Archived Badge.
                    if (!$item->enabled) {
                        $itemobj['badge_archived'] = true;
                        $itemobj['card_class'] .= ' ph-item-archived';
                    }

                    $itemobj['date_str'] = userdate($lastts, get_string('strftimedatefullshort', 'langconfig'));
                }

                // Power hint for unowned non-secret items.
                if ($totalcount == 0 && !$item->secret && !empty($item->action_type)) {
                    if ($item->action_type === 'avatar_profile') {
                        $itemobj['power_hint_avatar'] = true;
                    } else if (
                        $item->action_type === 'deadline_extension'
                        && class_exists('\local_latepenalty\recalculator')
                    ) {
                        $itemobj['power_hint_deadline'] = true;
                    }
                }

                // Common data for sorting.
                $itemobj['id'] = $item->id;
                $itemobj['sort_name'] = $sortname;
                if ($totalcount == 0 && $item->secret) {
                    $itemobj['raw_xp'] = -1;
                } else {
                    $itemobj['raw_xp'] = (int)$item->xp;
                }

                $itemobj['count'] = $totalcount;
                $itemobj['count_display'] = \block_playerhud\utils::format_compact_number($totalcount);
                $itemobj['timestamp'] = $lastts;

                // Power action data (only for owned items with a configured power this card
                // actually knows how to render — an action_type the template has no matching
                // block for, e.g. 'playercoin', must not open an empty bordered actions strip).
                $isavatar = ($item->action_type === 'avatar_profile');
                $isdeadline = (
                    $item->action_type === 'deadline_extension'
                    && class_exists('\local_latepenalty\recalculator')
                );

                if ($totalcount > 0 && !empty($item->action_type) && ($isavatar || $isdeadline)) {
                    $itemobj['has_power']   = true;
                    $itemobj['action_type'] = $item->action_type;
                    $itemobj['itemid']      = $item->id;

                    if ($isavatar) {
                        $itemobj['is_avatar']   = true;
                        $itemobj['is_deadline'] = false;
                        $equippedid = (int) get_user_preferences(
                            'block_playerhud_avatar_' . $this->instanceid,
                            0
                        );
                        $itemobj['is_equipped'] = ($equippedid == (int)$item->id);
                    } else {
                        $itemobj['is_avatar']   = false;
                        $itemobj['is_deadline'] = true;
                        $av   = !empty($item->action_value) ? json_decode($item->action_value, true) : [];
                        $cmid = (int)($av['cmid'] ?? 0);
                        $days = (int)($av['days'] ?? 1);
                        $daysstr = $days === 1
                            ? get_string('item_lp_day', 'block_playerhud')
                            : get_string('item_lp_days', 'block_playerhud', $days);
                        $itemobj['lp_days_str'] = $daysstr;
                        if ($cmid !== 0) {
                            $coursecontext = \context_block::instance($this->instanceid)->get_course_context();
                            $cm = get_fast_modinfo($coursecontext->instanceid)->cms[$cmid] ?? null;
                            $itemobj['lp_has_multiple'] = false;
                            // An activity that is gone (removed, or left out of a restore) closes the item: say
                            // so instead of offering a button that can only fail.
                            $itemobj['lp_activity_missing'] = $cm === null;
                            // The service also refuses an activity the student cannot see or with no active late
                            // penalty. Both get the same words: telling them apart would reveal a hidden activity.
                            $itemobj['lp_unavailable'] = $cm !== null && !isset($this->get_lp_activities()[$cmid]);
                            $itemobj['lp_warning'] = $itemobj['lp_activity_missing'] || $itemobj['lp_unavailable'];
                            $actname = $cm && $cm->uservisible ? \block_playerhud\utils::plain_string($cm->name) : '';
                            $itemobj['lp_activities'] = $actname
                                ? [['cmid' => $cmid, 'name' => $actname, 'days_str' => $daysstr]]
                                : [];
                        } else {
                            $lpacts = $this->get_lp_activities();
                            $itemobj['lp_activity_missing'] = false;
                            $itemobj['lp_has_multiple'] = count($lpacts) > 1;
                            $itemobj['lp_activities']   = array_map(
                                fn($c, $n) => [
                                    'cmid' => $c,
                                    // Shortened for the <option> label: a long activity name would
                                    // otherwise make the native select popup overflow past the card.
                                    'name' => shorten_text($n, self::LP_ACTIVITY_NAME_MAXLEN),
                                    'fullname' => $n,
                                    'days_str' => $daysstr,
                                ],
                                array_keys($lpacts),
                                array_values($lpacts)
                            );
                            $itemobj['lp_unavailable'] = empty($lpacts);
                            $itemobj['lp_warning'] = $itemobj['lp_unavailable'];
                        }
                    }
                }

                $itemobj['count_infinite'] = $countinfinite;
                $itemobj['count_finite'] = $countfinite;
                $itemobj['has_infinite_copies'] = ($countinfinite > 0);
                $itemobj['has_finite_copies'] = ($countfinite > 0);
                $itemobj['is_infinite_type'] = $isinfiniteconfig;

                $itemobj['is_image_bool'] = $media['is_image'] ? 1 : 0;
                $itemobj['tabindex'] = '0';

                $actiontype = $item->action_type ?? '';
                if ($totalcount == 0 && $item->secret) {
                    // The power filter would tell what a secret item does before the student finds it.
                    $itemobj['filter_type'] = 'none';
                } else if ($actiontype === 'avatar_profile') {
                    $itemobj['filter_type'] = 'avatar';
                } else if ($actiontype === 'deadline_extension') {
                    $itemobj['filter_type'] = 'deadline';
                } else {
                    $itemobj['filter_type'] = 'none';
                }

                $itemsdata[] = $itemobj;
            }
        }

        // 3. Robust Sorting with core_collator for locale-aware sorting.
        usort($itemsdata, function ($a, $b) use ($currentsort) {
            switch ($currentsort) {
                case 'name_asc':
                    return strnatcasecmp($a['sort_name'], $b['sort_name']);

                case 'name_desc':
                    return strnatcasecmp($b['sort_name'], $a['sort_name']);

                case 'count_desc':
                    if ($a['count'] == $b['count']) {
                        return strnatcasecmp($a['sort_name'], $b['sort_name']);
                    }
                    return $b['count'] <=> $a['count'];

                case 'count_asc':
                    if ($a['count'] == $b['count']) {
                        return strnatcasecmp($a['sort_name'], $b['sort_name']);
                    }
                    return $a['count'] <=> $b['count'];

                case 'acquired':
                    $hasa = ($a['count'] > 0) ? 1 : 0;
                    $hasb = ($b['count'] > 0) ? 1 : 0;
                    if ($hasa == $hasb) {
                        return strnatcasecmp($a['sort_name'], $b['sort_name']);
                    }
                    return $hasb <=> $hasa;

                case 'missing':
                    $hasa = ($a['count'] > 0) ? 1 : 0;
                    $hasb = ($b['count'] > 0) ? 1 : 0;
                    if ($hasa == $hasb) {
                        return strnatcasecmp($a['sort_name'], $b['sort_name']);
                    }
                    return $hasa <=> $hasb;

                case 'recent':
                default:
                    // Default: Recent.
                    return $b['timestamp'] <=> $a['timestamp'];
            }
        });

        // 4. Prepare Filter Dropdown Data (No XP options).
        $url = new moodle_url($PAGE->url);
        $url->param('tab', 'collection');

        $options = [
            'recent'     => get_string('sort_recent', 'block_playerhud'),
            'acquired'   => get_string('sort_acquired', 'block_playerhud'),
            'missing'    => get_string('sort_missing', 'block_playerhud'),
            'count_desc' => get_string('sort_count_desc', 'block_playerhud'),
            'count_asc'  => get_string('sort_count_asc', 'block_playerhud'),
            'name_asc'   => get_string('sort_name_asc', 'block_playerhud'),
            'name_desc'  => get_string('sort_name_desc', 'block_playerhud'),
        ];

        $sortoptions = [];
        foreach ($options as $val => $label) {
            $u = new moodle_url($url, ['sort' => $val]);
            $sortoptions[] = [
                'value' => $u->out(false),
                'label' => $label,
                'selected' => ($val === $currentsort),
            ];
        }

        return [
            'items'        => $itemsdata,
            'has_items'    => !empty($itemsdata),
            'sort_options' => $sortoptions,
            'show_filter'  => !empty($itemsdata),
            'instanceid'   => $this->instanceid,
        ];
    }

    /**
     * Return LP-eligible activities (local_latepenalty_rules.enabled = 1) for this block's course.
     *
     * Memoised: the result is identical on every call within a single render (it does not
     * depend on which item is being processed), so a caller inside a per-item loop does not
     * repeat the query once per eligible item.
     *
     * @return array cmid => activity name map.
     */
    protected function get_lp_activities(): array {
        if ($this->lpactivitiescache !== null) {
            return $this->lpactivitiescache;
        }

        global $DB;

        $coursecontext = \context_block::instance($this->instanceid)->get_course_context();
        $courseid      = $coursecontext->instanceid;
        $modinfo       = get_fast_modinfo($courseid);
        $coursecmids   = array_keys($modinfo->get_cms());

        $activities = [];
        if (!empty($coursecmids)) {
            [$insql, $inparams] = $DB->get_in_or_equal($coursecmids, SQL_PARAMS_NAMED);
            $rules = $DB->get_records_select('local_latepenalty_rules', "enabled = 1 AND cmid $insql", $inparams);

            foreach ($rules as $rule) {
                try {
                    $cm = $modinfo->get_cm($rule->cmid);
                    if (!$cm->uservisible) {
                        continue;
                    }
                    $activities[$rule->cmid] = \block_playerhud\utils::plain_string($cm->name);
                } catch (\moodle_exception $e) {
                    continue;
                }
            }
        }

        $this->lpactivitiescache = $activities;
        return $activities;
    }
}
