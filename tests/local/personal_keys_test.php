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
 * Tests for the administrator's control over the personal AI keys.
 *
 * Every user that must be allowed gets the capability the way a real teacher does, from a course
 * enrolment: a capability granted in the system context would hide a check made in the wrong context.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\local\personal_keys
 * @covers     \block_playerhud\event\personal_keys_purged
 */
final class personal_keys_test extends advanced_testcase {
    /** @var \stdClass The course holding the block. */
    private \stdClass $course;

    /** @var int The block instance. */
    private int $instanceid;

    /** @var \stdClass An editing teacher of the course. */
    private \stdClass $teacher;

    /** @var \stdClass A student of the course. */
    private \stdClass $student;

    /**
     * Creates a course with a PlayerHUD block, an editing teacher and a student.
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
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
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->student = $gen->create_and_enrol($this->course, 'student');
    }

    /**
     * An enrolled editing teacher may use personal keys; a student may not.
     */
    public function test_allowed_follows_the_course_role(): void {
        $this->assertTrue(personal_keys::allowed($this->instanceid, (int) $this->teacher->id));
        $this->assertFalse(personal_keys::allowed($this->instanceid, (int) $this->student->id));
    }

    /**
     * With no value saved for the switch, the default (on) applies.
     */
    public function test_allowed_when_the_switch_has_no_value_yet(): void {
        unset_config('enablepersonalkeys', 'block_playerhud');

        $this->assertTrue(personal_keys::allowed($this->instanceid, (int) $this->teacher->id));
    }

    /**
     * Turning the site switch off refuses everyone, the teacher included.
     */
    public function test_switch_off_refuses_the_teacher(): void {
        set_config('enablepersonalkeys', 0, 'block_playerhud');

        $this->assertFalse(personal_keys::allowed($this->instanceid, (int) $this->teacher->id));
    }

    /**
     * A prohibition in the course reaches the block: the administrator can refuse personal keys
     * per role and per course.
     */
    public function test_capability_override_in_the_course_refuses_the_teacher(): void {
        global $DB;

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability(
            'block/playerhud:usepersonalkey',
            CAP_PROHIBIT,
            $roleid,
            \context_course::instance($this->course->id)->id,
            true
        );

        $this->assertFalse(personal_keys::allowed($this->instanceid, (int) $this->teacher->id));
    }

    /**
     * The count goes per provider and ignores everything that is not a key.
     */
    public function test_count_saved_per_provider(): void {
        $other = $this->getDataGenerator()->create_user();
        set_user_preference('block_playerhud_gemini_key', 'k1', $this->teacher->id);
        set_user_preference('block_playerhud_gemini_key', 'k2', $other->id);
        set_user_preference('block_playerhud_groq_key', 'k3', $other->id);
        set_user_preference('block_playerhud_openai_url', 'https://example.com/v1', $other->id);

        $this->assertSame(['gemini' => 2, 'groq' => 1, 'openai' => 0], personal_keys::count_saved());
    }

    /**
     * Purging deletes the keys, the endpoint and the model of every user, and nothing else: the
     * avatar and celebration preferences share the prefix, and the hub keys belong to the hub.
     */
    public function test_purge_all_deletes_only_the_personal_key_preferences(): void {
        global $DB;

        $other = $this->getDataGenerator()->create_user();
        foreach ([$this->teacher->id, $other->id] as $userid) {
            set_user_preference('block_playerhud_gemini_key', 'key', $userid);
            set_user_preference('block_playerhud_openai_url', 'https://example.com/v1', $userid);
            set_user_preference('block_playerhud_openai_model', 'model', $userid);
        }
        set_user_preference('block_playerhud_groq_key', 'key', $other->id);
        set_user_preference('block_playerhud_avatar_' . $this->instanceid, '7', $this->teacher->id);
        set_user_preference('block_playerhud_celebration', 'levelup', $this->teacher->id);
        set_user_preference('local_aihub_gemini_key', 'hub-key', $this->teacher->id);

        $sink = $this->redirectEvents();
        $this->assertSame(2, personal_keys::purge_all());
        $events = $sink->get_events();
        $sink->close();

        $names = array_merge(array_values(personal_keys::KEYS), personal_keys::COMPANIONS);
        [$insql, $params] = $DB->get_in_or_equal($names);
        $this->assertSame(0, $DB->count_records_select('user_preferences', "name $insql", $params));
        $kept = ['block_playerhud_avatar_' . $this->instanceid, 'block_playerhud_celebration', 'local_aihub_gemini_key'];
        foreach ($kept as $name) {
            $this->assertTrue($DB->record_exists('user_preferences', ['name' => $name, 'userid' => $this->teacher->id]), $name);
        }

        $this->assertCount(1, $events);
        $this->assertInstanceOf(\block_playerhud\event\personal_keys_purged::class, $events[0]);
        $this->assertSame(2, $events[0]->other['users']);
    }

    /**
     * A request that already loaded the teacher's preferences stops seeing the key: its cache is told
     * to reload instead of serving the deleted value.
     *
     * Within one request core rechecks the preferences only once they are older than two minutes
     * (check_user_preferences_loaded()), and then only reloads when the changed flag is set. The test
     * sets the load time past that window, as in a long request.
     */
    public function test_purge_all_reaches_a_session_that_already_loaded_the_keys(): void {
        global $USER;

        set_user_preference('block_playerhud_gemini_key', 'key', $this->teacher->id);
        $this->setUser($this->teacher);
        $this->assertSame('key', get_user_preferences('block_playerhud_gemini_key'));
        // The session loaded its preferences a while ago, as a real one would have.
        $USER->preference['_lastloaded'] = time() - 200;

        personal_keys::purge_all();

        $this->assertNull(get_user_preferences('block_playerhud_gemini_key'));
    }

    /**
     * Nothing saved: nothing deleted, no event.
     */
    public function test_purge_all_with_nothing_saved(): void {
        $sink = $this->redirectEvents();
        $this->assertSame(0, personal_keys::purge_all());
        $this->assertCount(0, $sink->get_events());
        $sink->close();
    }

    /**
     * A key removed by an older version was kept as an empty value: it is not counted as saved.
     */
    public function test_count_saved_ignores_empty_values(): void {
        set_user_preference('block_playerhud_gemini_key', '', $this->teacher->id);
        set_user_preference('block_playerhud_groq_key', 'k', $this->teacher->id);

        $this->assertSame(['gemini' => 0, 'groq' => 1, 'openai' => 0], personal_keys::count_saved());
    }
}
