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
 * Form for suggesting trades automatically based on PlayerCoin and Avatar items.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class suggest_trades_form extends \moodleform {
    /**
     * Definition of the form.
     */
    public function definition() {
        $mform = $this->_form;
        $suggestions = $this->_customdata['suggestions'];

        $mform->addElement('header', 'general', get_string('trade_suggestions', 'block_playerhud'));

        if (empty($suggestions)) {
            $mform->addElement('static', 'nosug', '', get_string('trade_no_suggestions', 'block_playerhud'));
        } else {
            $mform->addElement(
                'static',
                'info',
                '',
                '<div class="alert alert-info border shadow-sm"><i class="fa fa-lightbulb-o me-2" aria-hidden="true"></i>' .
                get_string('trade_sug_info', 'block_playerhud') . '</div>'
            );

            $mform->addElement(
                'static',
                'toggleall',
                '',
                '<button type="button" id="ph-trade-sug-toggle-all" class="btn btn-sm btn-outline-secondary mb-2">' .
                '<i class="fa fa-check-square-o me-1" aria-hidden="true"></i>' .
                get_string('trade_sug_toggle_all', 'block_playerhud') . '</button>'
            );

            foreach ($suggestions as $sug) {
                $rewardicon = !empty($sug['reward_image'])
                    ? html_writer::img($sug['reward_image'], '', ['class' => 'ph-sug-thumb rounded align-middle me-1'])
                    : '<span aria-hidden="true" class="fs-5 me-1">' . s($sug['reward_emoji']) . '</span>';
                $label = '<span aria-hidden="true" class="fs-5 me-2">' . s($sug['cost_emoji']) . '</span>' .
                         '<span class="text-muted me-1">' . $sug['cost_qty'] . 'x PlayerCoin</span>' .
                         '<span class="mx-1">→</span>' .
                         $rewardicon .
                         '<span class="fw-bold text-dark">' . s($sug['reward_label']) . '</span>';

                $mform->addElement('advcheckbox', 'sug_' . $sug['uid'], '', $label, null, [0, 1]);
                $mform->setDefault('sug_' . $sug['uid'], 1);
            }
        }

        $mform->addElement('hidden', 'instanceid');
        $mform->setType('instanceid', PARAM_INT);

        $mform->addElement('hidden', 'courseid');
        $mform->setType('courseid', PARAM_INT);

        $mform->addElement('hidden', 'action');
        $mform->setType('action', PARAM_ALPHAEXT);

        if (!empty($suggestions)) {
            $this->add_action_buttons(true, get_string('trade_sug_save', 'block_playerhud'));
        } else {
            $mform->addElement('cancel');
        }
    }
}
