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

namespace block_playerhud\local;

use advanced_testcase;

/**
 * Tests for how the PlayerHUD stores, reads and migrates its AI keys.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\local\key_store
 */
final class key_store_test extends advanced_testcase {
    /**
     * Makes sure the test site has an encryption key: the PHPUnit data directory is emptied between tests.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        if (!\core\encryption::key_exists()) {
            \core\encryption::create_key();
        }
    }

    /**
     * Points the encryption key location at an empty directory, as on a site that never had one.
     */
    private function without_key(): void {
        global $CFG;

        $CFG->secretdataroot = make_request_directory();
    }

    /**
     * Reads a preference straight from the database, past every cache.
     *
     * @param int $userid The user.
     * @param string $name The preference.
     * @return string The stored value, '' when absent.
     */
    private function stored_preference(int $userid, string $name): string {
        global $DB;

        return (string) $DB->get_field('user_preferences', 'value', ['userid' => $userid, 'name' => $name]);
    }

    /**
     * A saved personal key is stored sealed and read back; saving an empty value deletes it.
     */
    public function test_save_and_read_personal(): void {
        $user = $this->getDataGenerator()->create_user();

        key_store::save_personal('groq', 'personal-groq', (int) $user->id);
        $stored = $this->stored_preference((int) $user->id, 'block_playerhud_groq_key');
        $this->assertStringStartsWith(secret::MARKER, $stored);
        $this->assertStringNotContainsString('personal-groq', $stored);
        $this->assertSame('personal-groq', key_store::get_personal('groq', (int) $user->id));
        $this->assertSame(secret::STATE_SEALED, key_store::personal_state('groq', (int) $user->id));

        key_store::save_personal('groq', '', (int) $user->id);
        $this->assertSame(secret::STATE_EMPTY, key_store::personal_state('groq', (int) $user->id));
    }

    /**
     * A personal key left in plain text is read, and sealed in place on the way.
     */
    public function test_legacy_personal_key_is_read_and_sealed(): void {
        $user = $this->getDataGenerator()->create_user();
        set_user_preference('block_playerhud_gemini_key', 'legacy-gemini', $user->id);

        $this->assertSame('legacy-gemini', key_store::get_personal('gemini', (int) $user->id));
        $this->assertSame('legacy-gemini', secret::open($this->stored_preference((int) $user->id, 'block_playerhud_gemini_key')));
        $this->assertStringStartsWith(secret::MARKER, $this->stored_preference((int) $user->id, 'block_playerhud_gemini_key'));
    }

    /**
     * On a command line with no encryption key, legacy keys are read and left as they are.
     */
    public function test_legacy_keys_without_an_encryption_key_are_left_alone(): void {
        $user = $this->getDataGenerator()->create_user();
        set_user_preference('block_playerhud_gemini_key', 'legacy-gemini', $user->id);
        set_config('apikey_groq', 'legacy-site', 'block_playerhud');
        $this->without_key();

        $this->assertSame('legacy-gemini', key_store::get_personal('gemini', (int) $user->id));
        $this->assertSame('legacy-site', key_store::get_site('groq'));
        $this->assertSame('legacy-gemini', $this->stored_preference((int) $user->id, 'block_playerhud_gemini_key'));
        $this->assertSame('legacy-site', get_config('block_playerhud', 'apikey_groq'));
    }

    /**
     * A key that cannot be decrypted is no key, is reported as unreadable, and is never deleted on its own.
     */
    public function test_unreadable_keys_count_as_none(): void {
        $user = $this->getDataGenerator()->create_user();
        $broken = secret::MARKER . 'sodium:broken';
        set_user_preference('block_playerhud_openai_key', $broken, $user->id);
        set_config('apikey_openai', $broken, 'block_playerhud');

        $this->assertSame('', key_store::get_personal('openai', (int) $user->id));
        $this->assertSame(secret::STATE_UNREADABLE, key_store::personal_state('openai', (int) $user->id));
        $this->assertSame('', key_store::get_site('openai'));
        $this->assertSame($broken, $this->stored_preference((int) $user->id, 'block_playerhud_openai_key'));
    }

    /**
     * A site key left in plain text is read, and sealed in place on the way.
     */
    public function test_legacy_site_key_is_read_and_sealed(): void {
        set_config('apikey_gemini', 'legacy-site-gemini', 'block_playerhud');

        $this->assertSame('legacy-site-gemini', key_store::get_site('gemini'));
        $this->assertStringStartsWith(secret::MARKER, get_config('block_playerhud', 'apikey_gemini'));
    }

    /**
     * The migration seals every plain key, site and personal, counts them and repeats as a no-op. The
     * endpoint, the model, other PlayerHUD preferences and the AI Hub's preferences are left alone.
     */
    public function test_migrate_legacy(): void {
        $user = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        set_config('apikey_gemini', 'site-gemini', 'block_playerhud');
        set_config('apikey_groq', '', 'block_playerhud');
        set_user_preference('block_playerhud_gemini_key', 'user-gemini', $user->id);
        set_user_preference('block_playerhud_openai_key', 'other-openai', $other->id);
        set_user_preference('block_playerhud_groq_key', secret::MARKER . 'sodium:broken', $other->id);
        set_user_preference('block_playerhud_openai_url', 'https://example.com/v1', $user->id);
        set_user_preference('block_playerhud_openai_model', 'model-x', $user->id);
        set_user_preference('block_playerhud_celebration', 'levelup', $user->id);
        set_user_preference('local_aihub_gemini_key', 'not-ours', $user->id);

        $this->assertSame(3, key_store::migrate_legacy());
        $this->assertSame(0, key_store::migrate_legacy());

        $this->assertSame('site-gemini', secret::open(get_config('block_playerhud', 'apikey_gemini')));
        $this->assertSame('', get_config('block_playerhud', 'apikey_groq'));
        $this->assertSame('user-gemini', secret::open($this->stored_preference((int) $user->id, 'block_playerhud_gemini_key')));
        $this->assertSame('other-openai', secret::open($this->stored_preference((int) $other->id, 'block_playerhud_openai_key')));
        $this->assertSame(secret::MARKER . 'sodium:broken', $this->stored_preference((int) $other->id, 'block_playerhud_groq_key'));
        $this->assertSame('https://example.com/v1', $this->stored_preference((int) $user->id, 'block_playerhud_openai_url'));
        $this->assertSame('model-x', $this->stored_preference((int) $user->id, 'block_playerhud_openai_model'));
        $this->assertSame('levelup', $this->stored_preference((int) $user->id, 'block_playerhud_celebration'));
        $this->assertSame('not-ours', $this->stored_preference((int) $user->id, 'local_aihub_gemini_key'));
    }

    /**
     * On a command line with no encryption key, the migration writes nothing.
     */
    public function test_migrate_legacy_without_an_encryption_key_writes_nothing(): void {
        $user = $this->getDataGenerator()->create_user();
        set_config('apikey_gemini', 'site-gemini', 'block_playerhud');
        set_user_preference('block_playerhud_gemini_key', 'user-gemini', $user->id);
        $this->without_key();

        $this->assertSame(0, key_store::migrate_legacy());
        $this->assertSame('site-gemini', get_config('block_playerhud', 'apikey_gemini'));
        $this->assertSame('user-gemini', $this->stored_preference((int) $user->id, 'block_playerhud_gemini_key'));
    }

    /**
     * The storage report counts site and personal keys by state, ignoring empty values and other preferences.
     */
    public function test_storage_report(): void {
        $user = $this->getDataGenerator()->create_user();
        set_config('apikey_gemini', 'plain-site', 'block_playerhud');
        set_config('apikey_groq', secret::seal('sealed-site'), 'block_playerhud');
        set_config('apikey_openai', '', 'block_playerhud');
        set_user_preference('block_playerhud_openai_key', secret::MARKER . 'sodium:broken', $user->id);
        set_user_preference('block_playerhud_gemini_key', secret::seal('sealed-personal'), $user->id);
        set_user_preference('block_playerhud_openai_url', 'https://example.com/v1', $user->id);

        $this->assertSame(
            [secret::STATE_PLAIN => 1, secret::STATE_SEALED => 2, secret::STATE_UNREADABLE => 1],
            key_store::storage_report()
        );
    }

    /**
     * Only visible ASCII characters, up to the length a sealed value still fits in, make a key.
     *
     * @dataProvider key_validity_provider
     * @param string $key The candidate key.
     * @param bool $valid Whether it is accepted.
     */
    public function test_is_valid_key(string $key, bool $valid): void {
        $this->assertSame($valid, key_store::is_valid_key($key));
    }

    /**
     * Candidate keys and whether each one is accepted.
     *
     * @return array
     */
    public static function key_validity_provider(): array {
        return [
            'a real-looking key' => ['gsk_Ab12-cd.34', true],
            'the longest accepted' => [str_repeat('a', key_store::MAX_KEY_LENGTH), true],
            'one character too long' => [str_repeat('a', key_store::MAX_KEY_LENGTH + 1), false],
            'empty' => ['', false],
            'a space inside' => ['gsk abc', false],
            'a line break' => ["gsk-abc\r\nX-Injected: 1", false],
            'a non-ASCII letter' => ['gsk-ação', false],
        ];
    }

    /**
     * The longest accepted key still fits in the preference column once sealed.
     */
    public function test_the_longest_key_fits_once_sealed(): void {
        $user = $this->getDataGenerator()->create_user();

        key_store::save_personal('openai', str_repeat('k', key_store::MAX_KEY_LENGTH), (int) $user->id);

        $this->assertSame(str_repeat('k', key_store::MAX_KEY_LENGTH), key_store::get_personal('openai', (int) $user->id));
    }

    /**
     * A stored value that is not a valid key, set by another route than the form, never reaches a request.
     */
    public function test_an_invalid_stored_key_is_not_used(): void {
        $user = $this->getDataGenerator()->create_user();
        set_user_preference('block_playerhud_groq_key', "gsk-abc\r\nX-Injected: 1", $user->id);
        set_config('apikey_gemini', 'has a space', 'block_playerhud');

        $this->assertSame('', key_store::get_personal('groq', (int) $user->id));
        $this->assertSame('', key_store::get_site('gemini'));
    }
}
