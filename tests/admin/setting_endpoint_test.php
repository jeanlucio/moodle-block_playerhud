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

/**
 * Tests for the site's OpenAI-compatible endpoint setting.
 *
 * Addresses are IP literals so that no test depends on a real DNS lookup.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\admin\setting_endpoint
 * @covers     \block_playerhud\ai\endpoint_check
 */
final class setting_endpoint_test extends advanced_testcase {
    /**
     * Loads the admin settings library.
     */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        require_once($CFG->libdir . '/adminlib.php');
    }

    /**
     * An endpoint a request would refuse is refused when it is saved, with the reason; an empty value and a
     * public HTTPS address are accepted.
     *
     * @dataProvider endpoint_provider
     * @param string $typed What the administrator typed.
     * @param string $expected The lang key of the refusal, or '' when accepted.
     */
    public function test_validate(string $typed, string $expected): void {
        $setting = new setting_endpoint('block_playerhud/openai_baseurl', 'Endpoint', '');

        $result = $setting->validate($typed);

        $this->assertSame($expected === '' ? true : get_string($expected, 'block_playerhud'), $result);
    }

    /**
     * Typed endpoints and the reason each one is refused ('' when it is fine).
     *
     * @return array
     */
    public static function endpoint_provider(): array {
        return [
            'empty' => ['', ''],
            'a public address over https' => ['https://8.8.8.8/v1', ''],
            'plain http' => ['http://8.8.8.8/v1', 'ai_keys_endpoint_refused'],
            'a private network' => ['https://10.0.0.5/v1', 'ai_keys_endpoint_refused'],
            'localhost' => ['https://localhost/v1', 'ai_keys_endpoint_refused'],
            'loopback' => ['https://127.0.0.1/v1', 'ai_keys_endpoint_refused'],
        ];
    }

    /**
     * Saving through the admin page keeps a refused endpoint out of the configuration.
     */
    public function test_a_refused_endpoint_is_not_saved_from_the_admin_page(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('openai_baseurl', 'https://8.8.8.8/v1', 'block_playerhud');

        $changed = admin_write_settings((object) ['s_block_playerhud_openai_baseurl' => 'http://ollama.internal:11434/v1']);

        $this->assertSame(0, $changed);
        $this->assertSame('https://8.8.8.8/v1', get_config('block_playerhud', 'openai_baseurl'));
        $this->assertArrayHasKey('s_block_playerhud_openai_baseurl', admin_get_root()->errors);
    }
}
