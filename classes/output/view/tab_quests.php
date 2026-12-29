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
 * Student quests tab renderer.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\output\view;

use renderable;
use moodle_url;
use block_playerhud\quest;
use block_playerhud\game;
use block_playerhud\utils;

/**
 * Student quests tab renderer.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tab_quests implements renderable {
    /** @var \stdClass Block configuration. */
    protected $config;

    /** @var \stdClass Player object. */
    protected $player;

    /** @var int Block instance ID. */
    protected $instanceid;

    /** @var int Course ID. */
    protected $courseid;

    /**
     * Constructor.
     *
     * @param \stdClass $config Block configuration.
     * @param \stdClass $player Player record.
     * @param int $instanceid Block instance ID.
     * @param int $courseid Course ID.
     */
    public function __construct(\stdClass $config, \stdClass $player, int $instanceid, int $courseid) {
        $this->config     = $config;
        $this->player     = $player;
        $this->instanceid = $instanceid;
        $this->courseid   = $courseid;
    }

    /**
     * Render the quests tab content.
     *
     * @return string HTML content.
     */
    public function display(): string {
        global $DB, $OUTPUT, $USER;

        $currentsort = optional_param('sort', 'name_asc', PARAM_ALPHANUMEXT);

        // Load all quests for this block instance (disabled ones may still show as archived).
        $quests = $DB->get_records(
            'block_playerhud_quests',
            ['blockinstanceid' => $this->instanceid],
            'timecreated ASC'
        );

        if (empty($quests)) {
            return $OUTPUT->notification(
                get_string('quests_none', 'block_playerhud'),
                'info'
            );
        }

        // Preload claimed quests for the current user (avoid N+1).
        $questids = array_keys($quests);
        [$qinsql, $qinparams] = $DB->get_in_or_equal($questids);
        $logrows = $DB->get_records_select(
            'block_playerhud_quest_log',
            "userid = ? AND questid $qinsql",
            array_merge([$USER->id], $qinparams),
            'timecreated ASC',
            'id, questid, timecreated'
        );

        // Build a lookup keyed by questid (one entry per quest; keeps the earliest claim).
        $claimedrows = [];
        foreach ($logrows as $row) {
            if (!isset($claimedrows[$row->questid])) {
                $claimedrows[$row->questid] = $row;
            }
        }

        // Preload reward item names (avoid N+1).
        $rewarditemids = [];
        foreach ($quests as $q) {
            if ($q->reward_itemid > 0) {
                $rewarditemids[$q->reward_itemid] = $q->reward_itemid;
            }
        }
        $rewarditems = [];
        if (!empty($rewarditemids)) {
            [$rinsql, $rinparams] = $DB->get_in_or_equal(array_values($rewarditemids));
            $rows = $DB->get_records_select(
                'block_playerhud_items',
                "id $rinsql",
                $rinparams,
                '',
                'id, name'
            );
            foreach ($rows as $row) {
                $rewarditems[$row->id] = utils::plain_string($row->name);
            }
        }

        // Calculate player level (used by TYPE_LEVEL quest checks).
        $stats       = game::get_game_stats($this->config, $this->instanceid, $this->player->currentxp);
        $playerlevel = $stats['level'];

        // Precompute the aggregates check_status() needs once for the whole list (avoid N+1).
        $totals = quest::preload_totals($USER->id, $this->instanceid, $quests);

        // Base URL for claim actions.
        $viewurl = new moodle_url('/blocks/playerhud/view.php', [
            'id'         => $this->courseid,
            'instanceid' => $this->instanceid,
            'tab'        => 'quests',
        ]);

        // Quests depending on a disabled/deleted item are hidden until claimed, like the shop does.
        $unavailable = quest::get_unavailable_reasons($quests);

        $questsdata = [];
        foreach ($quests as $q) {
            $isclaimed = isset($claimedrows[$q->id]);

            if (!$isclaimed && isset($unavailable[$q->id])) {
                continue;
            }

            // Disabled quest: only show if already claimed (archived state); otherwise hide.
            if (!$q->enabled && !$isclaimed) {
                continue;
            }

            $isarchived = !$q->enabled && $isclaimed;
            $claimeddate = '';

            if ($isclaimed) {
                $claimeddate = userdate($claimedrows[$q->id]->timecreated, get_string('strftimedatefullshort', 'langconfig'));
            }

            // Delegate status check to the quest service class.
            $status = quest::check_status(
                $q,
                $USER->id,
                $this->courseid,
                $this->player->currentxp,
                $playerlevel,
                $totals
            );

            // Skip quests whose linked activity is not visible to this user, but never one already
            // claimed: it is part of the student's history even if the activity has since closed.
            if ($status->hidden && !$isclaimed) {
                continue;
            }

            $canclaim = $status->completed && !$isclaimed && !$isarchived;

            // Build reward text.
            $rewardparts = [];
            if ($q->reward_xp > 0) {
                $rewardparts[] = $q->reward_xp . ' ' . get_string('xp', 'block_playerhud');
            }
            if ($q->reward_itemid > 0 && isset($rewarditems[$q->reward_itemid])) {
                $itemqty = max(1, (int) $q->reward_itemqty);
                $rewardparts[] = $rewarditems[$q->reward_itemid] . ($itemqty > 1 ? ' x' . $itemqty : '');
            }
            $rewardcombined = implode(' + ', $rewardparts);

            $progresspct = $isclaimed ? 100 : $status->progress;

            $questsdata[] = [
                'id'               => $q->id,
                'name'             => utils::plain_string($q->name),
                // Plain text for a title attribute: entities decoded, left unescaped for the template.
                'description_plain' => !empty($q->description)
                    ? trim(html_to_text(format_text($q->description, FORMAT_HTML, ['filter' => false]), 0, false))
                    : '',
                'image_todo'       => !empty($q->image_todo) ? $q->image_todo : '📋',
                'image_done'       => !empty($q->image_done) ? $q->image_done : '🏅',
                'progress_pct'     => $progresspct,
                'progress_label'   => $isclaimed
                    ? get_string('quest_status_completed', 'block_playerhud')
                    : $status->label,
                'reward_combined'  => $rewardcombined,
                'has_reward'       => !empty($rewardparts),
                'is_archived'      => $isarchived,
                'is_claimed'       => $isclaimed,
                'claimed_date'     => $claimeddate,
                'can_claim'        => $canclaim,
                'url_claim'        => $canclaim
                    ? (new moodle_url($viewurl, [
                        'action'  => 'claim_quest',
                        'questid' => $q->id,
                        'sesskey' => sesskey(),
                    ]))->out(false)
                    : '',
                'activity_url'     => $status->action_url ? $status->action_url->out(false) : '',
                'str_claim'        => get_string('quest_claim', 'block_playerhud'),
                'str_claimed'      => get_string('quest_status_completed', 'block_playerhud'),
                'str_go_activity'  => get_string('quest_go_activity', 'block_playerhud'),
                'sort_name'        => utils::plain_string($q->name),
                'reward_xp_val'    => (int)$q->reward_xp,
            ];
        }

        $questsdata = $this->sort_quests($questsdata, $currentsort);

        // Build sort options dropdown.
        $sortbaseurl = new moodle_url('/blocks/playerhud/view.php', [
            'id'         => $this->courseid,
            'instanceid' => $this->instanceid,
            'tab'        => 'quests',
        ]);
        $sortoptionkeys = [
            'name_asc'      => get_string('sort_name_asc', 'block_playerhud'),
            'name_desc'     => get_string('sort_name_desc', 'block_playerhud'),
            'claimed_first' => get_string('sort_claimed_first', 'block_playerhud'),
            'missing'       => get_string('sort_missing', 'block_playerhud'),
            'xp_desc'       => get_string('sort_xp_desc', 'block_playerhud'),
            'xp_asc'        => get_string('sort_xp_asc', 'block_playerhud'),
        ];
        $sortoptions = [];
        foreach ($sortoptionkeys as $val => $label) {
            $u = new moodle_url($sortbaseurl, ['sort' => $val]);
            $sortoptions[] = [
                'value'    => $u->out(false),
                'label'    => $label,
                'selected' => ($val === $currentsort),
            ];
        }

        $templatedata = [
            'quests'             => $questsdata,
            'sort_options'       => $sortoptions,
            'show_filter'        => !empty($questsdata),
            'str_description'    => get_string('description', 'moodle'),
        ];

        return $OUTPUT->render_from_template('block_playerhud/view_quests', $templatedata);
    }

    /**
     * Puts the quests in the order chosen by the student.
     *
     * Every order starts from the names, which the stable usort() keeps on ties.
     *
     * @param array[] $quests Quest cards.
     * @param string $sort Chosen order; an unknown one means by name.
     * @return array[] The sorted cards.
     */
    private function sort_quests(array $quests, string $sort): array {
        $criteria = [
            'claimed_first' => fn(array $a, array $b): int => $b['is_claimed'] <=> $a['is_claimed'],
            'missing'       => fn(array $a, array $b): int => $a['is_claimed'] <=> $b['is_claimed'],
            'xp_desc'       => fn(array $a, array $b): int => $b['reward_xp_val'] <=> $a['reward_xp_val'],
            'xp_asc'        => fn(array $a, array $b): int => $a['reward_xp_val'] <=> $b['reward_xp_val'],
        ];
        $quests = utils::sort_by_name($quests, 'sort_name');
        if ($sort === 'name_desc') {
            return array_reverse($quests);
        }
        if (isset($criteria[$sort])) {
            usort($quests, $criteria[$sort]);
        }
        return $quests;
    }
}
