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
 * Form for creating and editing RPG classes.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class edit_class_form extends \moodleform {
    /**
     * Form definition.
     */
    public function definition() {
        $mform = $this->_form;
        $classid = $this->_customdata['classid'];

        $headerlabel = $classid
            ? get_string('class_edit', 'block_playerhud')
            : get_string('class_new', 'block_playerhud');

        $mform->addElement('header', 'general', $headerlabel);

        // Class name.
        $mform->addElement('text', 'name', get_string('class_name', 'block_playerhud'));
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        // The column holds 100 characters; a longer name used to fail the insert with a database error.
        $mform->addRule('name', get_string('maximumchars', '', 100), 'maxlength', 100, 'client');

        // Description.
        $mform->addElement('textarea', 'description', get_string('class_desc', 'block_playerhud'), [
            'rows' => 4,
            'cols' => 60,
        ]);
        $mform->setType('description', PARAM_CLEANHTML);

        // Evolution images header.
        $mform->addElement('header', 'images_hdr', get_string('class_images_hdr', 'block_playerhud'));
        $mform->setExpanded('images_hdr');

        $imghelp = html_writer::tag(
            'p',
            get_string('class_img_help', 'block_playerhud'),
            ['class' => 'text-muted small']
        );
        $mform->addElement('static', 'img_help_intro', '', $imghelp);

        $tierlabels = [
            1 => get_string('tier_1', 'block_playerhud'),
            2 => get_string('tier_2', 'block_playerhud'),
            3 => get_string('tier_3', 'block_playerhud'),
            4 => get_string('tier_4', 'block_playerhud'),
            5 => get_string('tier_5', 'block_playerhud'),
        ];

        $fileoptions = [
            'subdirs'        => 0,
            'maxfiles'       => 1,
            'accepted_types' => ['.jpg', '.jpeg', '.png', '.gif', '.svg', '.webp'],
        ];

        for ($tier = 1; $tier <= 5; $tier++) {
            $mform->addElement('filemanager', 'image_tier' . $tier, $tierlabels[$tier], null, $fileoptions);
            $mform->addElement('text', 'emoji_tier' . $tier, get_string('class_emoji_tier', 'block_playerhud'));
            $mform->setType('emoji_tier' . $tier, PARAM_TEXT);
            $mform->addRule('emoji_tier' . $tier, get_string('maximumchars', '', 255), 'maxlength', 255, 'client');
            $mform->addHelpButton('emoji_tier' . $tier, 'class_emoji_tier', 'block_playerhud');
        }

        // Hidden fields.
        $mform->addElement('hidden', 'courseid');
        $mform->setType('courseid', PARAM_INT);

        $mform->addElement('hidden', 'instanceid');
        $mform->setType('instanceid', PARAM_INT);

        $mform->addElement('hidden', 'classid');
        $mform->setType('classid', PARAM_INT);

        $this->add_action_buttons();
    }

    /**
     * Server-side validation: a level whose picture is an address needs a valid one, as in the item form.
     *
     * @param array $data Form data.
     * @param array $files Uploaded files.
     * @return array Validation errors keyed by element name.
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);

        for ($tier = 1; $tier <= 5; $tier++) {
            $image = (string) ($data['emoji_tier' . $tier] ?? '');
            if (strpos($image, 'http') === 0 && clean_param($image, PARAM_URL) === '') {
                $errors['emoji_tier' . $tier] = get_string('itemimage_invalidurl', 'block_playerhud');
            }
        }

        return $errors;
    }
}
