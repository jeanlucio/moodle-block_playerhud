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
 * Tests for the removal of the AI keys old versions kept in the block configuration.
 *
 * The configdata is written exactly as block_base does (base64 of a serialized stdClass), the shape
 * versions 1.0.0 to 1.1.1 left on real sites.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\local\legacy_ai_keys
 */
final class legacy_ai_keys_test extends advanced_testcase {
    /**
     * Inserts a block instance with the given configuration.
     *
     * @param array $config Configuration fields.
     * @param string $blockname The block name.
     * @return int The new instance ID.
     */
    private function create_instance(array $config, string $blockname = 'playerhud'): int {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        return (int) $DB->insert_record('block_instances', (object) [
            'blockname' => $blockname,
            'parentcontextid' => \context_course::instance($course->id)->id,
            'showinsubcontexts' => 0,
            'pagetypepattern' => 'course-view-*',
            'defaultregion' => 'side-pre',
            'defaultweight' => 0,
            'configdata' => base64_encode(serialize((object) $config)),
            'timecreated' => 1000,
            'timemodified' => 1000,
        ]);
    }

    /**
     * Reads back an instance's configuration.
     *
     * @param int $instanceid The block instance.
     * @return array The configuration fields.
     */
    private function config_of(int $instanceid): array {
        global $DB;

        $configdata = $DB->get_field('block_instances', 'configdata', ['id' => $instanceid]);
        return (array) unserialize_object(base64_decode($configdata));
    }

    /**
     * The legacy keys go, every other setting stays, and instances without a key are not written.
     */
    public function test_strip_all_removes_only_the_legacy_keys(): void {
        global $DB;
        $this->resetAfterTest();

        $legacy = $this->create_instance(['enable_items' => 1, 'apikey_gemini' => 'g', 'apikey_groq' => 'q']);
        $onlygroq = $this->create_instance(['apikey_groq' => 'q', 'max_levels' => 20]);
        $clean = $this->create_instance(['enable_items' => 1]);
        $otherblock = $this->create_instance(['apikey_gemini' => 'not ours'], 'html');

        $this->assertSame(2, legacy_ai_keys::strip_all());

        $this->assertSame(['enable_items' => 1], $this->config_of($legacy));
        $this->assertSame(['max_levels' => 20], $this->config_of($onlygroq));
        $this->assertSame(['enable_items' => 1], $this->config_of($clean));
        $this->assertEquals(1000, $DB->get_field('block_instances', 'timemodified', ['id' => $clean]));
        $this->assertSame(['apikey_gemini' => 'not ours'], $this->config_of($otherblock));
    }

    /**
     * Running it again changes nothing.
     */
    public function test_strip_all_is_idempotent(): void {
        $this->resetAfterTest();

        $legacy = $this->create_instance(['enable_items' => 1, 'apikey_gemini' => 'g']);
        legacy_ai_keys::strip_all();

        $this->assertSame(0, legacy_ai_keys::strip_all());
        $this->assertSame(['enable_items' => 1], $this->config_of($legacy));
    }

    /**
     * One instance can be cleaned on its own, leaving the others; an instance with empty configdata
     * is skipped.
     */
    public function test_strip_instance_touches_only_that_instance(): void {
        global $DB;
        $this->resetAfterTest();

        $target = $this->create_instance(['apikey_gemini' => 'g']);
        $other = $this->create_instance(['apikey_gemini' => 'g']);
        $empty = $this->create_instance([]);
        $DB->set_field('block_instances', 'configdata', '', ['id' => $empty]);

        $this->assertTrue(legacy_ai_keys::strip_instance($target));
        $this->assertFalse(legacy_ai_keys::strip_instance($target));
        $this->assertFalse(legacy_ai_keys::strip_instance($empty));

        $this->assertSame([], $this->config_of($target));
        $this->assertSame(['apikey_gemini' => 'g'], $this->config_of($other));
    }
}
