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
 * Shared base test case for PlayerHUD external web service tests.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\tests\external;

use advanced_testcase;

/**
 * Provides a course, a block instance and common fixture helpers for external tests.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class external_base_testcase extends advanced_testcase {
    /** @var \stdClass Shared course for all tests. */
    protected $course;

    /** @var int Primary block instance ID. */
    protected int $instanceid;

    /**
     * Create a fresh course and block instance for each test, running as admin.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        $this->setAdminUser();
        $this->course     = $this->getDataGenerator()->create_course();
        $this->instanceid = $this->create_block_instance();
    }

    /**
     * Records that the current user accepted the site's AI usage policy, which every AI request requires.
     *
     * @return void
     */
    protected function accept_ai_policy(): void {
        global $USER;

        if (!\block_playerhud\local\ai_policy::agreed((int) $USER->id)) {
            \core_ai\manager::user_policy_accepted((int) $USER->id, \context_system::instance()->id);
        }
    }

    /**
     * Insert a minimal block_instances row for the shared course and return its ID.
     *
     * @param array $config Optional block configuration stored in configdata.
     * @return int The new instance ID.
     */
    protected function create_block_instance(array $config = []): int {
        global $DB;
        $coursecontext = \context_course::instance($this->course->id);
        return (int) $DB->insert_record('block_instances', (object) [
            'blockname'         => 'playerhud',
            'parentcontextid'   => $coursecontext->id,
            'showinsubcontexts' => 0,
            'pagetypepattern'   => 'course-view-*',
            'defaultregion'     => 'side-pre',
            'defaultweight'     => 0,
            'configdata'        => base64_encode(serialize((object) $config)),
            'timecreated'       => time(),
            'timemodified'      => time(),
        ]);
    }

    /**
     * Insert an item record and return it with id set.
     *
     * @param int $instanceid Target block instance ID.
     * @param string $name Item name.
     * @param array $overrides Field overrides merged on top of sane defaults.
     * @return \stdClass The inserted record.
     */
    protected function create_item(int $instanceid, string $name, array $overrides = []): \stdClass {
        global $DB;
        $item = (object) array_merge([
            'blockinstanceid'   => $instanceid,
            'name'              => $name,
            'image'             => '🪙',
            'description'       => '',
            'xp'                => 0,
            'enabled'           => 1,
            'tradable'          => 1,
            'secret'            => 0,
            'required_class_id' => '0',
            'action_type'       => '',
            'action_value'      => '',
            'timecreated'       => time(),
            'timemodified'      => time(),
        ], $overrides);
        $item->id = $DB->insert_record('block_playerhud_items', $item);
        return $item;
    }

    /**
     * Add one unit of an item to a user's inventory and return the record ID.
     *
     * @param int $userid Target user ID.
     * @param int $itemid Item ID.
     * @param array $overrides Field overrides merged on top of sane defaults.
     * @return int Inventory record ID.
     */
    protected function give_item_to_user(int $userid, int $itemid, array $overrides = []): int {
        global $DB;
        return (int) $DB->insert_record('block_playerhud_inventory', (object) array_merge([
            'userid'      => $userid,
            'itemid'      => $itemid,
            'dropid'      => 0,
            'source'      => 'drop',
            'timecreated' => time(),
        ], $overrides));
    }

    /**
     * Create a student enrolled in the course but explicitly denied the view
     * capability on the block context.
     *
     * Enrolment lets the user pass require_login (so validate_context succeeds),
     * while the prohibited capability triggers a required_capability_exception
     * at the block's view check.
     *
     * @return \stdClass The created user record.
     */
    protected function create_student_without_view(): \stdClass {
        global $DB;
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $studentrole = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
        $blockcontext = \context_block::instance($this->instanceid);
        assign_capability('block/playerhud:view', CAP_PROHIBIT, $studentrole->id, $blockcontext->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        return $student;
    }

    /**
     * Create a student enrolled in the course but explicitly denied the interact
     * capability on the block context.
     *
     * Enrolment lets the user pass require_login (so validate_context succeeds),
     * while the prohibited capability triggers a required_capability_exception at
     * the write-path check shared by collect_item, use_item and make_choice.
     *
     * @return \stdClass The created user record.
     */
    protected function create_student_without_interact(): \stdClass {
        global $DB;
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $studentrole = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
        $blockcontext = \context_block::instance($this->instanceid);
        assign_capability('block/playerhud:interact', CAP_PROHIBIT, $studentrole->id, $blockcontext->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        return $student;
    }

    /**
     * Create a student enrolled in the course who has the plugin's own capabilities but whom the
     * teacher hid the block from, by prohibiting moodle/block:view for the student role on it.
     *
     * @return \stdClass The created user record.
     */
    protected function create_student_with_block_hidden(): \stdClass {
        global $DB;
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $studentrole = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
        $blockcontext = \context_block::instance($this->instanceid);
        assign_capability('moodle/block:view', CAP_PROHIBIT, $studentrole->id, $blockcontext->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        return $student;
    }

    /**
     * Create a teacher who may manage the block and the course's activities, except the given one,
     * where a role override prohibits moodle/course:manageactivities.
     *
     * @param int $cmid Course module the teacher is forbidden to edit.
     * @return \stdClass The created user record.
     */
    protected function create_teacher_forbidden_to_edit(int $cmid): \stdClass {
        global $DB;
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        $role = $DB->get_record('role', ['shortname' => 'editingteacher'], '*', MUST_EXIST);
        assign_capability(
            'moodle/course:manageactivities',
            CAP_PROHIBIT,
            $role->id,
            \context_module::instance($cmid)->id,
            true
        );
        accesslib_clear_all_caches_for_unit_testing();
        return $teacher;
    }

    /**
     * Insert a story chapter for the shared block instance.
     *
     * @param string $title Chapter title.
     * @return \stdClass The created chapter record.
     */
    protected function create_chapter(string $title): \stdClass {
        global $DB;
        $chapter = (object) [
            'blockinstanceid' => $this->instanceid,
            'title'           => $title,
            'intro_text'      => '',
            'unlock_date'     => 0,
            'required_level'  => 0,
            'sortorder'       => 1,
        ];
        $chapter->id = $DB->insert_record('block_playerhud_chapters', $chapter);
        return $chapter;
    }

    /**
     * Insert a story node.
     *
     * @param int $chapterid Chapter this node belongs to.
     * @param string $content Node text content.
     * @param bool $isstart Whether this is the starting node.
     * @return \stdClass The created node record.
     */
    protected function create_node(int $chapterid, string $content, bool $isstart = false): \stdClass {
        global $DB;
        $node = (object) [
            'chapterid' => $chapterid,
            'content'   => $content,
            'is_start'  => $isstart ? 1 : 0,
        ];
        $node->id = $DB->insert_record('block_playerhud_story_nodes', $node);
        return $node;
    }

    /**
     * Insert a choice linking two nodes.
     *
     * @param int $nodeid Source node ID.
     * @param string $text Choice label text.
     * @param int $nextnodeid Destination node ID (0 = terminal).
     * @return \stdClass The created choice record.
     */
    protected function create_choice(int $nodeid, string $text, int $nextnodeid = 0): \stdClass {
        global $DB;
        $choice = (object) [
            'nodeid'        => $nodeid,
            'text'          => $text,
            'next_nodeid'   => $nextnodeid,
            'req_class_id'  => 0,
            'req_karma_min' => 0,
            'karma_delta'   => 0,
            'set_class_id'  => 0,
            'cost_itemid'   => 0,
            'cost_item_qty' => 1,
        ];
        $choice->id = $DB->insert_record('block_playerhud_choices', $choice);
        return $choice;
    }

    /**
     * Makes the next AI request answer with the given text, without leaving the server.
     *
     * The address is an IP so that no name has to be resolved.
     *
     * @param string $content Text the AI answers with.
     * @return void
     */
    protected function answer_next_ai_request(string $content): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $this->accept_ai_policy();
        set_config('apikey_openai', 'test-key', 'block_playerhud');
        set_config('openai_baseurl', 'https://8.8.8.8/v1', 'block_playerhud');
        \curl::mock_response(json_encode([
            'choices' => [['message' => ['content' => $content], 'finish_reason' => 'stop']],
        ]));
    }

    /**
     * Makes the AI of the site fail with an error that carries the HTML page of a gateway, with no key configured.
     */
    protected function fail_core_ai_with_an_html_page(): void {
        $this->accept_ai_policy();
        foreach (['apikey_gemini', 'apikey_groq', 'apikey_openai'] as $name) {
            set_config($name, '', 'block_playerhud');
        }
        $methods = ['process_action'];
        // Moodle 4.5 finds the providers in a static method, out of reach of a mock: a configured one is given to it.
        $static = (new \ReflectionMethod(\core_ai\manager::class, 'get_providers_for_actions'))->isStatic();
        if ($static) {
            set_config('enabled', 1, 'aiprovider_openai');
            set_config('apikey', 'test-key', 'aiprovider_openai');
        } else {
            $methods[] = 'get_providers_for_actions';
        }
        $manager = $this->getMockBuilder(\core_ai\manager::class)
            ->disableOriginalConstructor()
            ->onlyMethods($methods)
            ->getMock();
        if (!$static) {
            $manager->method('get_providers_for_actions')->willReturnCallback(
                static fn(array $actions): array => array_fill_keys($actions, ['provider'])
            );
        }
        $manager->method('process_action')->willThrowException(
            new \RuntimeException('<html><h1>502 Bad Gateway</h1></html>')
        );
        \core\di::set(\core_ai\manager::class, $manager);
    }
}
