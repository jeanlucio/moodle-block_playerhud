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

/**
 * Reads, stores and migrates the AI provider keys of the PlayerHUD.
 *
 * Every key goes through here: the teachers' personal keys (user preferences) and the site keys (plugin
 * settings). They are stored sealed by secret, and a key still in plain text is sealed in place the first
 * time it is read by a process that can do it. The personal endpoint and model, and the site endpoint and
 * model, are not secrets and stay in plain text.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class key_store {
    /**
     * The site key settings, keyed by provider.
     *
     * @var string[]
     */
    public const SITE = [
        'gemini' => 'apikey_gemini',
        'groq' => 'apikey_groq',
        'openai' => 'apikey_openai',
    ];

    /**
     * @var int Longest API key accepted.
     *
     * A key is stored sealed, which makes it about a third longer, in user_preferences.value (1333 characters): above
     * 947 characters the sealed value no longer fits and the write fails. 900 leaves a margin and still takes long tokens.
     */
    public const MAX_KEY_LENGTH = 900;

    /**
     * Tells whether a value can be an API key.
     *
     * A key goes into an HTTP header line as it is, so it may only hold visible ASCII characters: a space, a line
     * break or another control character could break the header or add one. Provider keys never need anything else.
     *
     * @param string $key The key.
     * @return bool
     */
    public static function is_valid_key(string $key): bool {
        return (bool) preg_match('/^[\x21-\x7E]{1,' . self::MAX_KEY_LENGTH . '}$/', $key);
    }

    /**
     * Returns a teacher's personal key, or '' when there is none or it cannot be read.
     *
     * @param string $provider One of the keys of personal_keys::KEYS.
     * @param int|null $userid The user; the current one when null.
     * @return string
     */
    public static function get_personal(string $provider, ?int $userid = null): string {
        global $USER;

        $userid = $userid ?? (int) $USER->id;
        $name = personal_keys::KEYS[$provider];
        $stored = (string) get_user_preferences($name, '', $userid);
        if (secret::is_plain($stored)) {
            $sealed = secret::seal($stored);
            if ($sealed !== $stored) {
                set_user_preference($name, $sealed, $userid);
            }
        }

        // A value that is not a valid key never reaches a request, whatever route stored it.
        $key = secret::open($stored);
        return $key === '' || self::is_valid_key($key) ? $key : '';
    }

    /**
     * Says how a teacher's personal key is stored, without changing anything.
     *
     * @param string $provider One of the keys of personal_keys::KEYS.
     * @param int|null $userid The user; the current one when null.
     * @return string One of the secret::STATE_* constants.
     */
    public static function personal_state(string $provider, ?int $userid = null): string {
        global $USER;

        $userid = $userid ?? (int) $USER->id;
        return secret::state((string) get_user_preferences(personal_keys::KEYS[$provider], '', $userid));
    }

    /**
     * Stores a teacher's personal key sealed; an empty value deletes it.
     *
     * @param string $provider One of the keys of personal_keys::KEYS.
     * @param string $key The key.
     * @param int $userid The user.
     * @return void
     */
    public static function save_personal(string $provider, string $key, int $userid): void {
        $name = personal_keys::KEYS[$provider];
        if ($key === '') {
            unset_user_preference($name, $userid);
        } else {
            set_user_preference($name, secret::seal($key), $userid);
        }
    }

    /**
     * Returns a site key, or '' when there is none or it cannot be read.
     *
     * @param string $provider One of the keys of SITE.
     * @return string
     */
    public static function get_site(string $provider): string {
        $setting = self::SITE[$provider];
        $stored = (string) get_config('block_playerhud', $setting);
        if (secret::is_plain($stored)) {
            $sealed = secret::seal($stored);
            if ($sealed !== $stored) {
                set_config($setting, $sealed, 'block_playerhud');
            }
        }

        // A value that is not a valid key (one set with admin/cli/cfg.php, say) never reaches a request.
        $key = secret::open($stored);
        return $key === '' || self::is_valid_key($key) ? $key : '';
    }

    /**
     * Seals every key still stored in plain text: the site keys and every teacher's personal keys.
     *
     * Never destructive: a value is only replaced once secret::seal() has checked that it decrypts back to
     * the original, and nothing is written when this process cannot encrypt (a command line on a site with
     * no encryption key yet).
     *
     * @return int How many values were sealed.
     */
    public static function migrate_legacy(): int {
        global $DB;

        $count = 0;
        if (!secret::can_encrypt()) {
            return $count;
        }

        foreach (self::SITE as $setting) {
            $stored = (string) get_config('block_playerhud', $setting);
            if (secret::is_plain($stored)) {
                $sealed = secret::seal($stored);
                if ($sealed !== $stored) {
                    set_config($setting, $sealed, 'block_playerhud');
                    $count++;
                }
            }
        }

        [$insql, $params] = $DB->get_in_or_equal(array_values(personal_keys::KEYS), SQL_PARAMS_NAMED);
        $params['marker'] = $DB->sql_like_escape(secret::MARKER) . '%';
        $rows = $DB->get_records_select(
            'user_preferences',
            "name $insql AND value <> '' AND " . $DB->sql_like('value', ':marker', true, true, true),
            $params,
            '',
            'id, userid, name, value'
        );
        // One write per value: each needs its own ciphertext, and set_user_preference() also tells the
        // user's sessions that their preferences changed.
        foreach ($rows as $row) {
            $sealed = secret::seal((string) $row->value);
            if ($sealed !== $row->value) {
                set_user_preference($row->name, $sealed, (int) $row->userid);
                $count++;
            }
        }

        return $count;
    }

    /**
     * Counts the stored keys by how they are stored, for the security check.
     *
     * @return int[] Counts keyed by 'plain', 'sealed' and 'unreadable'. Empty values are not counted.
     */
    public static function storage_report(): array {
        global $DB;

        $values = [];
        foreach (self::SITE as $setting) {
            $values[] = (string) get_config('block_playerhud', $setting);
        }
        [$insql, $params] = $DB->get_in_or_equal(array_values(personal_keys::KEYS));
        $values = array_merge($values, $DB->get_fieldset_select('user_preferences', 'value', "name $insql", $params));

        $report = [secret::STATE_PLAIN => 0, secret::STATE_SEALED => 0, secret::STATE_UNREADABLE => 0];
        foreach ($values as $value) {
            $state = secret::state((string) $value);
            if (isset($report[$state])) {
                $report[$state]++;
            }
        }

        return $report;
    }
}
