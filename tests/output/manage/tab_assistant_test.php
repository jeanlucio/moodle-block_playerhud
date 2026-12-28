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

namespace block_playerhud\output\manage;

use advanced_testcase;

/**
 * Tests for the Game Master assistant tab's "is there a key" answer.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\output\manage\tab_assistant
 */
final class tab_assistant_test extends advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var int The block instance. */
    private int $instanceid;

    /**
     * Creates a course with a PlayerHUD block and logs in an enrolled editing teacher whose only key
     * is a personal one saved in the PlayerHUD. The test site has no site key, no AI Hub key and no
     * core AI provider, so the answer depends on the PlayerHUD key alone.
     */
    protected function setUp(): void {
        global $DB, $PAGE;

        parent::setUp();
        $this->resetAfterTest();

        $this->course = $this->getDataGenerator()->create_course();
        $this->instanceid = (int) $DB->insert_record('block_instances', (object) [
            'blockname' => 'playerhud',
            'parentcontextid' => \context_course::instance($this->course->id)->id,
            'showinsubcontexts' => 0,
            'pagetypepattern' => 'course-view-*',
            'defaultregion' => 'side-pre',
            'defaultweight' => 0,
            'configdata' => base64_encode(serialize(new \stdClass())),
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        foreach (['apikey_gemini', 'apikey_groq', 'apikey_openai'] as $setting) {
            set_config($setting, '', 'block_playerhud');
        }
        $this->setUser($this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher'));
        set_user_preference('block_playerhud_gemini_key', 'teacher-personal');

        $PAGE->set_url('/blocks/playerhud/manage.php', ['id' => $this->course->id]);
        $PAGE->set_context(\context_course::instance($this->course->id));
    }

    /**
     * Control: with personal keys allowed, the saved personal key counts and the link to the settings
     * tab is offered when there is none.
     */
    public function test_personal_key_counts_while_allowed(): void {
        $data = (new tab_assistant($this->instanceid, $this->course->id))->export_for_template(null);

        $this->assertTrue($data['has_key']);
        $this->assertNotSame('', $data['no_key_config_url']);
    }

    /**
     * With personal keys off, the kept key does not count, the message names the reason, and there is
     * no link to a settings form that is not shown.
     */
    public function test_personal_key_does_not_count_once_turned_off(): void {
        set_config('enablepersonalkeys', 0, 'block_playerhud');

        $data = (new tab_assistant($this->instanceid, $this->course->id))->export_for_template(null);

        $this->assertFalse($data['has_key']);
        $this->assertSame(get_string('assistant_no_key_personal_disabled', 'block_playerhud'), $data['no_key_msg']);
        $this->assertSame('', $data['no_key_config_url']);
    }

    /**
     * A site key for an OpenAI-compatible provider without an address cannot be used, so the tab says that no key
     * is configured instead of opening a chat that always fails.
     */
    public function test_site_openai_key_counts_only_with_an_address(): void {
        unset_user_preference('block_playerhud_gemini_key');
        set_config('apikey_openai', 'site-key', 'block_playerhud');

        $data = (new tab_assistant($this->instanceid, $this->course->id))->export_for_template(null);
        $this->assertFalse($data['has_key']);

        // An IP address needs no DNS lookup.
        set_config('openai_baseurl', 'https://8.8.8.8/v1', 'block_playerhud');
        $data = (new tab_assistant($this->instanceid, $this->course->id))->export_for_template(null);
        $this->assertTrue($data['has_key']);
    }
}
