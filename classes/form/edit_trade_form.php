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

namespace block_playerhud\form;

use core\output\html_writer;

defined('MOODLE_INTERNAL') || die();
require_once($CFG->libdir . '/formslib.php');

/**
 * Form for editing or creating trades (shop offers).
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class edit_trade_form extends \moodleform {
    /** @var int Upper bound for the client-supplied repeats_req/repeats_give — see definition()'s clamp. */
    const MAX_REPEATS = 50;

    /**
     * Definition of the form.
     */
    public function definition() {
        $mform = $this->_form;
        $instanceid = $this->_customdata['instanceid'];
        $courseid = $this->_customdata['courseid'];

        // Dynamic counters.
        $repeatsreq = optional_param('repeats_req', 3, PARAM_INT);
        $repeatsgive = optional_param('repeats_give', 3, PARAM_INT);

        if (optional_param('add_req_btn', false, PARAM_BOOL)) {
            $repeatsreq++;
        }
        if (optional_param('add_give_btn', false, PARAM_BOOL)) {
            $repeatsgive++;
        }

        // Clamp: repeats_req/repeats_give are client-supplied and directly drive the loops
        // below, each iteration allocating several MoodleQuickForm elements — an unbounded
        // value (e.g. a plain GET with repeats_req=99999999) exhausts a PHP worker's memory or
        // execution time before the form is ever submitted. The rows the trade already has are
        // not client-supplied and are never cut: saving rewrites the trade with the rows of the
        // form, so one left out here would be deleted.
        $repeatsreq = max(
            min(self::MAX_REPEATS, max(1, $repeatsreq)),
            (int) ($this->_customdata['db_req_count'] ?? 0)
        );
        $repeatsgive = max(
            min(self::MAX_REPEATS, max(1, $repeatsgive)),
            (int) ($this->_customdata['db_give_count'] ?? 0)
        );

        $mform->addElement('hidden', 'repeats_req');
        $mform->setType('repeats_req', PARAM_INT);
        $mform->setConstant('repeats_req', $repeatsreq);

        $mform->addElement('hidden', 'repeats_give');
        $mform->setType('repeats_give', PARAM_INT);
        $mform->setConstant('repeats_give', $repeatsgive);

        // Fetch Items for Dropdown.
        $itemoptions = [0 => '--- ' . get_string('select') . ' ---']
            + \block_playerhud\utils::get_item_select_options((int) $instanceid);

        // Fetch Groups.
        $groups = groups_get_all_groups($courseid);
        $groupings = groups_get_all_groupings($courseid);

        $groupoptions = [0 => get_string('allparticipants')];
        if ($groups) {
            foreach ($groups as $g) {
                $groupoptions[$g->id] = get_string('group') . ': ' . format_string($g->name);
            }
        }
        if ($groupings) {
            foreach ($groupings as $gp) {
                $groupoptions[-$gp->id] = get_string('grouping', 'group') . ': ' . format_string($gp->name);
            }
        }

        // The group this trade is restricted to is gone (deleted, or left out of a restore). Without an
        // option of its own the select would fall back to "all participants" and saving the form for any
        // other reason would open the trade to everyone.
        $currentgroupid = (int) ($this->_customdata['groupid'] ?? 0);
        if (!isset($groupoptions[$currentgroupid])) {
            $groupoptions[$currentgroupid] = get_string('trade_group_missing', 'block_playerhud');
        }

        // Section: General Settings.
        $mform->addElement('header', 'general', get_string('trade_config_hdr', 'block_playerhud'));

        $mform->addElement('text', 'name', get_string('trade_name', 'block_playerhud'));
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');
        $mform->setDefault('name', get_string('trade_default_name', 'block_playerhud'));

        // Section: Student pays.
        $mform->addElement('header', 'req_header', get_string('trade_req_hdr', 'block_playerhud'));
        $mform->setExpanded('req_header', true);
        $mform->addElement(
            'static',
            'req_desc',
            '',
            html_writer::tag('small', get_string('trade_req_desc', 'block_playerhud'), ['class' => 'text-muted'])
        );

        for ($i = 0; $i < $repeatsreq; $i++) {
            $group = [];

            // Keep only original SCSS class.
            $previewhtml = '<div class="ph-item-preview me-2" id="preview_req_' . $i . '">' .
                           '<span class="text-muted ph-text-xs" aria-hidden="true">?</span></div>';
            $group[] = $mform->createElement('static', "prev_req_$i", '', $previewhtml);

            // Remove form-select and w-auto classes.
            $group[] = $mform->createElement(
                'select',
                "req_itemid_$i",
                get_string('trade_req_item_n', 'block_playerhud', $i + 1),
                $itemoptions,
                ['class' => 'ph-item-selector', 'data-target' => "preview_req_$i"]
            );

            // Apply fixed width class to prevent wrapping.
            $group[] = $mform->createElement(
                'text',
                "req_qty_$i",
                get_string('trade_req_qty_n', 'block_playerhud', $i + 1),
                ['inputmode' => 'numeric', 'class' => 'ph-input-qty']
            );
            // Kept as typed, so that validation() can refuse what is not a quantity.
            $mform->setType("req_qty_$i", PARAM_RAW_TRIMMED);

            $label = get_string('item_n', 'block_playerhud', $i + 1);

            // Adjust separators.
            $mform->addGroup($group, "req_group_$i", $label, [' ', '<span class="mx-2 text-muted fw-bold">x</span>'], false);
            $mform->setDefault("req_qty_$i", 1);
        }

        // Registered before the element is created: that is when the core lets the button skip the checks made in the
        // browser, so a row can be added while another field is still incomplete.
        $mform->registerNoSubmitButton('add_req_btn');
        $mform->addElement(
            'submit',
            'add_req_btn',
            get_string('add_cost_item', 'block_playerhud'),
            ['formnovalidate' => 'formnovalidate'],
            false
        );

        // Section: Student receives.
        $mform->addElement('header', 'give_header', get_string('trade_give_hdr', 'block_playerhud'));
        $mform->setExpanded('give_header', true);
        $mform->addElement(
            'static',
            'give_desc',
            '',
            html_writer::tag('small', get_string('trade_give_desc', 'block_playerhud'), ['class' => 'text-muted'])
        );

        for ($i = 0; $i < $repeatsgive; $i++) {
            $group = [];

            $previewhtml = '<div class="ph-item-preview me-2" id="preview_give_' . $i . '">' .
                           '<span class="text-muted ph-text-xs" aria-hidden="true">?</span></div>';
            $group[] = $mform->createElement('static', "prev_give_$i", '', $previewhtml);

            $group[] = $mform->createElement(
                'select',
                "give_itemid_$i",
                get_string('trade_give_item_n', 'block_playerhud', $i + 1),
                $itemoptions,
                ['class' => 'ph-item-selector', 'data-target' => "preview_give_$i"]
            );

            // Apply fixed width class to prevent wrapping.
            $group[] = $mform->createElement(
                'text',
                "give_qty_$i",
                get_string('trade_give_qty_n', 'block_playerhud', $i + 1),
                ['inputmode' => 'numeric', 'class' => 'ph-input-qty']
            );
            // Kept as typed, so that validation() can refuse what is not a quantity.
            $mform->setType("give_qty_$i", PARAM_RAW_TRIMMED);

            $label = get_string('item_n', 'block_playerhud', $i + 1);
            $mform->addGroup($group, "give_group_$i", $label, [' ', '<span class="mx-2 text-muted fw-bold">x</span>'], false);
            $mform->setDefault("give_qty_$i", 1);
        }

        // Registered before the element is created: that is when the core lets the button skip the checks made in the
        // browser, so a row can be added while another field is still incomplete.
        $mform->registerNoSubmitButton('add_give_btn');
        $mform->addElement(
            'submit',
            'add_give_btn',
            get_string('add_reward_item', 'block_playerhud'),
            ['formnovalidate' => 'formnovalidate'],
            false
        );

        // Rules.
        $mform->addElement('header', 'rules_header', get_string('visualrules', 'block_playerhud'));
        $mform->addElement('select', 'groupid', get_string('restrict_group', 'block_playerhud'), $groupoptions);

        $mform->addElement('selectyesno', 'centralized', get_string('show_in_shop', 'block_playerhud'));
        $mform->setDefault('centralized', 1);

        $mform->addElement('selectyesno', 'onetime', get_string('one_time_trade', 'block_playerhud'));
        $mform->setDefault('onetime', 0);

        // Hidden Fields.
        $mform->addElement('hidden', 'courseid');
        $mform->setType('courseid', PARAM_INT);
        $mform->addElement('hidden', 'instanceid');
        $mform->setType('instanceid', PARAM_INT);
        $mform->addElement('hidden', 'tradeid');
        $mform->setType('tradeid', PARAM_INT);

        $this->add_action_buttons(true, get_string('save_trade', 'block_playerhud'));
    }

    /**
     * Server-side validation: an item on each side, valid quantities, and no quest left impossible by a one-time trade.
     *
     * @param array $data Form data.
     * @param array $files Uploaded files.
     * @return array Validation errors keyed by element name.
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);

        $missing = [
            'req' => get_string('trade_req_missing', 'block_playerhud'),
            'give' => get_string('trade_give_missing', 'block_playerhud'),
        ];
        foreach ($missing as $side => $message) {
            $hasitem = false;
            for ($i = 0; $i < (int) ($data["repeats_$side"] ?? 0); $i++) {
                if (empty($data["{$side}_itemid_$i"])) {
                    continue;
                }
                $hasitem = true;
                // Saving would turn anything else into 1 without a word, and the trade would not cost or give what was typed.
                if (!preg_match('/^0*[1-9]\d{0,5}$/', trim((string) ($data["{$side}_qty_$i"] ?? '')))) {
                    $errors["{$side}_group_$i"] = get_string('trade_validate_qty', 'block_playerhud');
                }
            }
            if (!$hasitem) {
                $errors["{$side}_group_0"] = $message;
            }
        }

        $quest = !empty($data['onetime']) ? $this->find_quest_asking_for_more((int) ($data['tradeid'] ?? 0)) : null;
        if ($quest) {
            $name = s(\block_playerhud\utils::plain_string($quest->name));
            $errors['onetime'] = get_string('trade_onetime_quest', 'block_playerhud', $name);
        }

        return $errors;
    }

    /**
     * Finds a quest that asks for this trade more than once, which nobody could complete if the trade became one-time.
     *
     * @param int $tradeid The trade, or 0 for a new one.
     * @return \stdClass|null The quest, or null when there is none.
     */
    private function find_quest_asking_for_more(int $tradeid): ?\stdClass {
        global $DB;

        if ($tradeid <= 0) {
            return null;
        }
        $quests = $DB->get_records('block_playerhud_quests', [
            'blockinstanceid' => (int) $this->_customdata['instanceid'],
            'type' => \block_playerhud\quest::TYPE_SPECIFIC_TRADE,
            'req_itemid' => $tradeid,
        ], 'id ASC', 'id, name, requirement');
        foreach ($quests as $quest) {
            if ((int) $quest->requirement > 1) {
                return $quest;
            }
        }
        return null;
    }
}
