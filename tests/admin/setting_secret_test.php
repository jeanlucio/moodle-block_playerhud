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

namespace block_playerhud\admin;

use advanced_testcase;
use block_playerhud\local\secret;

/**
 * Tests for the encrypted site key setting.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\admin\setting_secret
 */
final class setting_secret_test extends advanced_testcase {
    /**
     * Loads the admin settings library and makes sure the site has an encryption key.
     */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->libdir . '/adminlib.php');
        if (!\core\encryption::key_exists()) {
            \core\encryption::create_key();
        }
    }

    /**
     * Builds the setting for the Gemini site key.
     *
     * @return setting_secret
     */
    private function setting(): setting_secret {
        return new setting_secret('block_playerhud/apikey_gemini', 'Gemini', '');
    }

    /**
     * Saving stores the key sealed, trimmed, and get_setting() returns the stored value.
     */
    public function test_write_setting_seals(): void {
        $this->assertSame('', $this->setting()->write_setting('  site-gemini  '));

        $stored = get_config('block_playerhud', 'apikey_gemini');
        $this->assertStringStartsWith(secret::MARKER, $stored);
        $this->assertSame('site-gemini', secret::open($stored));
        $this->assertSame($stored, $this->setting()->get_setting());
    }

    /**
     * Saving an empty value deletes the key.
     */
    public function test_empty_value_deletes(): void {
        $this->setting()->write_setting('site-gemini');
        $this->setting()->write_setting('');

        $this->assertSame('', get_config('block_playerhud', 'apikey_gemini'));
    }

    /**
     * Saving through the admin page never logs the key, neither the new value nor an old one still
     * stored in plain text from before the upgrade.
     */
    public function test_config_log_is_masked_when_saved_from_the_admin_page(): void {
        global $DB;

        $this->setAdminUser();
        set_config('apikey_gemini', 'legacy-plain-key', 'block_playerhud');

        admin_write_settings((object) ['s_block_playerhud_apikey_gemini' => 'new-key']);

        $this->assertSame('new-key', secret::open(get_config('block_playerhud', 'apikey_gemini')));
        // The test site's install logged the setting's default before; the save is the latest row.
        $logs = $DB->get_records('config_log', ['plugin' => 'block_playerhud', 'name' => 'apikey_gemini'], 'id DESC');
        $latest = reset($logs);
        $this->assertSame('********', $latest->value);
        $this->assertSame('********', $latest->oldvalue);
        foreach ($logs as $log) {
            $this->assertStringNotContainsString('key', (string) $log->value . (string) $log->oldvalue);
        }
    }

    /**
     * A value that is not a valid key is refused with a message, and the saved key stays as it was.
     */
    public function test_invalid_key_is_refused(): void {
        $this->setting()->write_setting('site-gemini');
        $before = get_config('block_playerhud', 'apikey_gemini');

        $error = $this->setting()->write_setting("bad key\r\nX-Injected: 1");

        $expected = get_string('api_key_invalid', 'block_playerhud', \block_playerhud\local\key_store::MAX_KEY_LENGTH);
        $this->assertSame($expected, $error);
        $this->assertSame($before, get_config('block_playerhud', 'apikey_gemini'));
    }
}
