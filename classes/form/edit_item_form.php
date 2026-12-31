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
 * Item editing form.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\form;

use core\output\html_writer;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Form for editing or creating items.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class edit_item_form extends \moodleform {
    /**
     * Definition of the form.
     */
    public function definition() {
        global $DB;
        $mform = $this->_form;

        // General Header.
        $mform->addElement('header', 'general', get_string('general', 'core'));

        // 1. Name.
        $mform->addElement('text', 'name', get_string('item_name', 'block_playerhud'));
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');

        // 2. XP.
        $mform->addElement('text', 'xp', get_string('xp', 'block_playerhud'));
        $mform->setType('xp', PARAM_INT);
        $mform->setDefault('xp', 100);
        $mform->addHelpButton('xp', 'xp', 'block_playerhud');

        $itemid = (int) ($this->_customdata['itemid'] ?? 0);
        if ($itemid > 0) {
            // Combines both storage generations, so a holder who only received this item
            // through the new engine (block_playerhud_stack) is not missed here.
            $holdercount = $DB->count_records_sql(
                'SELECT COUNT(DISTINCT userid) FROM (
                     SELECT userid FROM {block_playerhud_inventory} WHERE itemid = :itemid1
                     UNION
                     SELECT userid FROM {block_playerhud_stack} WHERE itemid = :itemid2
                 ) combined',
                ['itemid1' => $itemid, 'itemid2' => $itemid]
            );
            if ($holdercount > 0) {
                $xpeditwarning = html_writer::tag(
                    'div',
                    get_string('item_xp_edit_warning', 'block_playerhud', $holdercount),
                    ['class' => 'alert alert-info mb-0 mt-2']
                );
                $mform->addElement('static', 'xp_edit_warning', '', $xpeditwarning);
            }
        }

        // 3. Description.
        $mform->addElement('editor', 'description', get_string('item_desc', 'block_playerhud'));
        $mform->setType('description', PARAM_RAW);

        // 4. Emoji (Restored field).
        $mform->addElement('text', 'image', get_string('itemimage_emoji', 'block_playerhud'));
        $mform->setType('image', PARAM_TEXT);
        $mform->addRule('image', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');
        $mform->setDefault('image', '🎁');
        $mform->addHelpButton('image', 'itemimage_emoji', 'block_playerhud');

        // 5. File Upload.
        $fileoptions = [
            'subdirs' => 0,
            'maxbytes' => 0,
            'maxfiles' => 1,
            'accepted_types' => ['.png', '.jpg', '.gif', '.jpeg', '.svg', '.webp'],
        ];
        $mform->addElement(
            'filemanager',
            'image_file',
            get_string('uploadfile', 'block_playerhud'),
            null,
            $fileoptions
        );

        // Visual/Rules Header.
        $mform->addElement('header', 'visual', get_string('visualrules', 'block_playerhud'));

        // 6. Enabled.
        $mform->addElement('selectyesno', 'enabled', get_string('enabled', 'block_playerhud'));
        $mform->setDefault('enabled', 1);

        // 7. Class restriction.
        $instanceid = $this->_customdata['instanceid'] ?? 0;
        $classoptions = [];
        if ($instanceid) {
            $allclasses = $DB->get_records(
                'block_playerhud_classes',
                ['blockinstanceid' => $instanceid],
                'name ASC',
                'id, name'
            );
            foreach ($allclasses as $class) {
                $classoptions[$class->id] = format_string($class->name);
            }
        }
        if (!empty($classoptions)) {
            $mform->addElement(
                'autocomplete',
                'required_class_id',
                get_string('restrict_class', 'block_playerhud'),
                $classoptions,
                ['multiple' => true]
            );
            $mform->setType('required_class_id', PARAM_INT);
            $mform->setDefault('required_class_id', []);
            $mform->addHelpButton('required_class_id', 'restrict_class', 'block_playerhud');
        } else {
            $mform->addElement('hidden', 'required_class_id');
            $mform->setType('required_class_id', PARAM_INT);
            $mform->setDefault('required_class_id', 0);
        }

        // 8. Secret.
        $mform->addElement(
            'advcheckbox',
            'secret',
            get_string('secret', 'block_playerhud'),
            get_string('secretdesc', 'block_playerhud'),
            [],
            [0, 1]
        );
        $mform->setDefault('secret', 0);
        $mform->addHelpButton('secret', 'secret', 'block_playerhud');

        // Power Header.
        $mform->addElement('header', 'itempower', get_string('item_power', 'block_playerhud'));

        $poweroptions = ['' => get_string('item_power_none', 'block_playerhud')];
        $poweroptions['avatar_profile'] = get_string('item_power_avatar', 'block_playerhud');
        if (class_exists('\local_latepenalty\recalculator')) {
            $poweroptions['deadline_extension'] = get_string('item_power_deadline', 'block_playerhud');
        }
        // Other paths mark an item with a power this form does not offer (the PlayerCoin, the wizard's knowledge
        // collectible, a deadline item once the late penalty plugin is gone). Without an option of its own the
        // select would fall back to "None" and saving the item for any other reason would take the power away.
        $currentpower = (string) ($this->_customdata['action_type'] ?? '');
        if (!isset($poweroptions[$currentpower])) {
            $poweroptions[$currentpower] = self::power_label($currentpower);
        }
        $mform->addElement('select', 'action_type', get_string('item_power_type', 'block_playerhud'), $poweroptions);
        $mform->setDefault('action_type', '');

        // Avatar note — shown only when action_type = avatar_profile.
        $avatarnote = html_writer::tag(
            'div',
            get_string('item_power_avatar_note', 'block_playerhud'),
            ['class' => 'alert alert-info mb-0 py-2']
        );
        $mform->addElement('static', 'avatar_note', '', $avatarnote);
        $mform->hideIf('avatar_note', 'action_type', 'neq', 'avatar_profile');

        // Deadline fields — only rendered when LP is installed.
        if (class_exists('\local_latepenalty\recalculator')) {
            $mform->addElement('text', 'extension_days', get_string('item_power_extension_days', 'block_playerhud'));
            $mform->setType('extension_days', PARAM_INT);
            $mform->setDefault('extension_days', 1);
            $mform->hideIf('extension_days', 'action_type', 'neq', 'deadline_extension');

            $lpactivities = $this->_customdata['lp_activities'] ?? [];
            $cmidoptions = [0 => get_string('item_power_extension_cmid_any', 'block_playerhud')] + $lpactivities;
            // The stored activity is not among the eligible ones (removed, left out of a restore, or its
            // late penalty turned off). Without an option of its own the select would fall back to "any
            // activity" and saving the form for any other reason would widen the item.
            $currentcmid = (int) ($this->_customdata['extension_cmid'] ?? 0);
            if (!isset($cmidoptions[$currentcmid])) {
                $cmidoptions[$currentcmid] = (string) ($this->_customdata['extension_cmid_name']
                    ?? get_string('item_lp_missing_option', 'block_playerhud'));
            }
            $mform->addElement(
                'select',
                'extension_cmid',
                get_string('item_power_extension_cmid', 'block_playerhud'),
                $cmidoptions
            );
            $mform->setDefault('extension_cmid', 0);
            $mform->hideIf('extension_cmid', 'action_type', 'neq', 'deadline_extension');
        }

        $mform->addElement('hidden', 'itemid');
        $mform->setType('itemid', PARAM_INT);

        $mform->addElement('hidden', 'blockinstanceid');
        $mform->setType('blockinstanceid', PARAM_INT);

        // Buttons.
        $this->add_action_buttons(true, get_string('savechanges'));
    }

    /**
     * Validate incoming data.
     *
     * @param array $data Submitted data.
     * @param array $files Submitted files.
     * @return array Errors array.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (trim((string) $data['name']) === '') {
            $errors['name'] = get_string('required');
        }
        if (!is_numeric($data['xp'])) {
            $errors['xp'] = get_string('validate_number', 'block_playerhud');
        } else if ((float) $data['xp'] < 0) {
            // Collecting an item never takes XP away, so a negative value only misleads.
            $errors['xp'] = get_string('validate_xp_negative', 'block_playerhud');
        }
        // Defense in depth: the image field can hold a raw URL (rendered as an <img src>
        // client-side), so reject anything that does not survive PARAM_URL cleaning.
        $image = (string) ($data['image'] ?? '');
        if (strpos($image, 'http') === 0 && clean_param($image, PARAM_URL) === '') {
            $errors['image'] = get_string('itemimage_invalidurl', 'block_playerhud');
        }
        return $errors;
    }

    /**
     * The label of a power the form does not offer by itself.
     *
     * @param string $power Value of action_type.
     * @return string
     */
    public static function power_label(string $power): string {
        $keys = [
            'deadline_extension' => 'item_power_deadline',
            'knowledge_book' => 'item_power_knowledge_book',
            'knowledge_pill' => 'item_power_knowledge_pill',
            'playercoin' => 'item_power_playercoin',
        ];

        return get_string($keys[$power] ?? 'item_power_keep', 'block_playerhud');
    }
}
