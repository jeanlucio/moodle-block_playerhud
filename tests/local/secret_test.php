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
 * Tests for the format the API keys are stored in.
 *
 * PHPUnit runs as a command line, which is the case the key creation rule is about: with no site
 * encryption key, nothing may be encrypted, and no key file may appear. The tests that need no key
 * point $CFG->secretdataroot at an empty request directory; resetAfterTest() puts it back. The real
 * key file of a site is never touched.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\local\secret
 */
final class secret_test extends advanced_testcase {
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
     *
     * @return string The directory.
     */
    private function without_key(): string {
        global $CFG;

        $CFG->secretdataroot = make_request_directory();
        return $CFG->secretdataroot;
    }

    /**
     * A sealed value carries the marker, hides the key and opens back to it.
     */
    public function test_seal_and_open_round_trip(): void {
        $sealed = secret::seal('sk-abc123');

        $this->assertStringStartsWith(secret::MARKER, $sealed);
        $this->assertStringNotContainsString('sk-abc123', $sealed);
        $this->assertSame('sk-abc123', secret::open($sealed));
        $this->assertSame(secret::STATE_SEALED, secret::state($sealed));
    }

    /**
     * Empty stays empty both ways.
     */
    public function test_empty_value(): void {
        $this->assertSame('', secret::seal(''));
        $this->assertSame('', secret::open(''));
        $this->assertSame(secret::STATE_EMPTY, secret::state(''));
        $this->assertFalse(secret::is_plain(''));
    }

    /**
     * Sealing a sealed value changes nothing, and two seals of one value differ but both open.
     */
    public function test_seal_is_idempotent_and_random(): void {
        $first = secret::seal('same-key');
        $second = secret::seal('same-key');

        $this->assertSame($first, secret::seal($first));
        $this->assertNotSame($first, $second);
        $this->assertSame('same-key', secret::open($first));
        $this->assertSame('same-key', secret::open($second));
    }

    /**
     * A value stored before encryption is used as it is.
     */
    public function test_plain_text_passes_through(): void {
        $this->assertSame('legacy-key', secret::open('legacy-key'));
        $this->assertSame(secret::STATE_PLAIN, secret::state('legacy-key'));
        $this->assertTrue(secret::is_plain('legacy-key'));
    }

    /**
     * A damaged sealed value is no key at all, and is reported as unreadable.
     */
    public function test_damaged_value_is_unreadable(): void {
        $broken = secret::MARKER . 'sodium:not-a-real-ciphertext';

        $this->assertSame('', secret::open($broken));
        $this->assertSame(secret::STATE_UNREADABLE, secret::state($broken));
        $this->assertFalse(secret::is_plain($broken));
    }

    /**
     * A value sealed with another site key (a database restored elsewhere) is unreadable, not plain.
     */
    public function test_value_from_another_site_key_is_unreadable(): void {
        $sealed = secret::seal('site-a-key');
        $this->without_key();
        \core\encryption::create_key();

        $this->assertSame('', secret::open($sealed));
        $this->assertSame(secret::STATE_UNREADABLE, secret::state($sealed));
    }

    /**
     * On a command line with no encryption key, the value stays plain and no key file is created.
     */
    public function test_command_line_without_a_key_creates_nothing(): void {
        $dir = $this->without_key();

        $this->assertFalse(secret::can_encrypt());
        $this->assertSame('plain-key', secret::seal('plain-key'));
        $this->assertSame([], array_diff(scandir($dir), ['.', '..']));
    }

    /**
     * Opening a sealed value without a key file does not create one either: the core would on decrypt.
     */
    public function test_opening_without_a_key_creates_nothing(): void {
        $sealed = secret::seal('a-key');
        $dir = $this->without_key();

        $this->assertSame('', secret::open($sealed));
        $this->assertSame(secret::STATE_UNREADABLE, secret::state($sealed));
        $this->assertSame([], array_diff(scandir($dir), ['.', '..']));
    }

    /**
     * With key generation turned off and no key, nothing is encrypted.
     */
    public function test_no_key_generation_without_a_key(): void {
        global $CFG;

        $this->without_key();
        $CFG->nokeygeneration = true;

        $this->assertFalse(secret::can_encrypt());
        $this->assertSame('plain-key', secret::seal('plain-key'));
    }
}
