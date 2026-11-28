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
 * Administrator's page to review and delete the personal AI keys saved in the PlayerHUD.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use block_playerhud\local\personal_keys;
use core\output\notification;

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

// Checks login and moodle/site:config, the capability the page is registered with.
admin_externalpage_setup('block_playerhud_personalkeys');

$pageurl = new moodle_url('/blocks/playerhud/admin/personalkeys.php');

if (optional_param('action', '', PARAM_ALPHA) === 'purge') {
    require_sesskey();
    if (!optional_param('confirm', 0, PARAM_BOOL)) {
        redirect($pageurl, get_string('personalkeys_noconfirm', 'block_playerhud'), null, notification::NOTIFY_WARNING);
    }
    $users = personal_keys::purge_all();
    redirect($pageurl, get_string('personalkeys_purged', 'block_playerhud', $users), null, notification::NOTIFY_SUCCESS);
}

$labels = [
    'gemini' => get_string('gemini_apikey', 'block_playerhud'),
    'groq' => get_string('groq_apikey', 'block_playerhud'),
    'openai' => get_string('custom_ai_apikey', 'block_playerhud'),
];
$rows = [];
$total = 0;
foreach (personal_keys::count_saved() as $provider => $count) {
    $rows[] = ['provider' => $labels[$provider], 'count' => $count];
    $total += $count;
}

$enabled = get_config('block_playerhud', 'enablepersonalkeys');

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('personalkeys_title', 'block_playerhud'));
echo $OUTPUT->render_from_template('block_playerhud/admin_personalkeys', [
    'rows' => $rows,
    'has_keys' => $total > 0,
    // Same reading as personal_keys::allowed(): no value yet means the default, on.
    'enabled' => $enabled === false || !empty($enabled),
    'action_url' => $pageurl->out(false),
    'settings_url' => (new moodle_url('/admin/settings.php', ['section' => 'blocksettingplayerhud']))->out(false),
    'sesskey' => sesskey(),
]);
echo $OUTPUT->footer();
