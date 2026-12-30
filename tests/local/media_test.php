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
 * Tests for the addresses of the images of the game and the rules to serve them.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\local;

use advanced_testcase;
use block_playerhud\utils;

/**
 * Tests for the media class.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_playerhud\local\media
 * @covers \block_playerhud\story_manager
 */
final class media_test extends advanced_testcase {
    /** @var int Block instance ID. */
    private int $instanceid;

    /** @var \context_block Block context. */
    private \context_block $context;

    /** @var \stdClass Student of the course. */
    private \stdClass $student;

    /** @var \stdClass Teacher of the course. */
    private \stdClass $teacher;

    /**
     * Creates a course with a block, a student and a teacher.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->instanceid = $this->create_block((int) $course->id);
        $this->context = \context_block::instance($this->instanceid);
        $this->student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
    }

    /**
     * Adds a PlayerHUD block to a course.
     *
     * @param int $courseid Course ID.
     * @return int Block instance ID.
     */
    private function create_block(int $courseid): int {
        global $DB;
        return (int) $DB->insert_record('block_instances', (object) [
            'blockname'         => 'playerhud',
            'parentcontextid'   => \context_course::instance($courseid)->id,
            'showinsubcontexts' => 0,
            'pagetypepattern'   => 'course-view-*',
            'defaultregion'     => 'side-pre',
            'defaultweight'     => 0,
            'configdata'        => '',
            'timecreated'       => time(),
            'timemodified'      => time(),
        ]);
    }

    /**
     * Stores an image in a file area of the block.
     *
     * @param string $filearea File area.
     * @param int $itemid Item, character or scene ID.
     * @param string $filename File name.
     * @return \stored_file
     */
    private function store(string $filearea, int $itemid, string $filename): \stored_file {
        return get_file_storage()->create_file_from_string([
            'contextid' => $this->context->id,
            'component' => 'block_playerhud',
            'filearea'  => $filearea,
            'itemid'    => $itemid,
            'filepath'  => '/',
            'filename'  => $filename,
        ], $filename);
    }

    /**
     * Creates a chapter with one scene that has an image called gate.png.
     *
     * @param array $chapter Fields of the chapter.
     * @param int|null $instanceid Block of the chapter, this one by default.
     * @return array [int $chapterid, int $sceneid]
     */
    private function create_scene(array $chapter = [], ?int $instanceid = null): array {
        global $DB;
        $chapterid = (int) $DB->insert_record('block_playerhud_chapters', (object) array_merge([
            'blockinstanceid' => $instanceid ?? $this->instanceid,
            'title'           => 'Chapter',
            'unlock_date'     => 0,
            'required_level'  => 0,
            'sortorder'       => 1,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ], $chapter));
        $sceneid = (int) $DB->insert_record('block_playerhud_story_nodes', (object) [
            'chapterid' => $chapterid,
            'content'   => 'Scene',
            'is_start'  => 1,
        ]);
        $this->store('scene_content', $sceneid, 'gate.png');
        return [$chapterid, $sceneid];
    }

    /**
     * The scene image a user gets.
     *
     * @param int $sceneid Scene ID.
     * @param \stdClass $user User who asks.
     * @return \stored_file|null
     */
    private function find_scene_image(int $sceneid, \stdClass $user): ?\stored_file {
        return media::find_file($this->context, 'scene_content', [(string) $sceneid, 'gate.png'], (int) $user->id);
    }

    /**
     * The path of an image address after the file area, as core gives it to the callback.
     *
     * @param string $url Image address.
     * @param string $filearea File area.
     * @return string[]
     */
    private function get_args(string $url, string $filearea): array {
        $prefix = "/pluginfile.php/{$this->context->id}/block_playerhud/{$filearea}/";
        $this->assertStringContainsString($prefix, $url);
        return array_map('rawurldecode', explode('/', explode($prefix, $url)[1]));
    }

    /**
     * The address the pages show serves the image; the same signature opens no other item, area or name.
     */
    public function test_item_image_needs_the_signature_of_its_own_address(): void {
        $shown = $this->store('item_image', 5, 'my sword.png');
        $this->store('item_image', 6, 'my sword.png');
        $this->store('class_image_1', 5, 'my sword.png');
        $userid = (int) $this->student->id;

        $media = utils::get_items_display_data([(object) ['id' => 5, 'image' => '']], $this->context);
        [$itemid, $token, $filename] = $this->get_args($media[5]['url'], 'item_image');
        $this->assertSame(['5', 'my sword.png'], [$itemid, $filename]);

        $found = media::find_file($this->context, 'item_image', [$itemid, $token, $filename], $userid);
        $this->assertSame($shown->get_pathnamehash(), $found->get_pathnamehash());

        $this->assertNull(media::find_file($this->context, 'item_image', ['6', $token, $filename], $userid));
        $this->assertNull(media::find_file($this->context, 'class_image_1', ['5', $token, $filename], $userid));
        $this->assertNull(media::find_file($this->context, 'item_image', ['5', $token, 'other.png'], $userid));
        $this->assertNull(media::find_file($this->context, 'item_image', ['5', $token], $userid));
        $this->assertNull(media::find_file($this->context, 'item_image', ['5', '', $filename], $userid));
        $this->assertNull(media::find_file($this->context, 'item_image', ['5', $filename], $userid));
        $this->assertNull(media::find_file($this->context, 'item_image', [], $userid));
    }

    /**
     * Each evolution of a character is served by the address its page shows.
     */
    public function test_character_images_are_served_by_their_address(): void {
        for ($tier = 1; $tier <= 5; $tier++) {
            $stored = $this->store('class_image_' . $tier, 7, "tier{$tier}.png");
            $url = utils::get_class_evolution_image_by_tier((object) ['id' => 7], $tier, $this->context);
            $args = $this->get_args($url, 'class_image_' . $tier);
            $found = media::find_file($this->context, 'class_image_' . $tier, $args, (int) $this->student->id);
            $this->assertSame($stored->get_pathnamehash(), $found->get_pathnamehash());
        }
    }

    /**
     * An area the plugin does not serve gives nothing, even with a file in it.
     */
    public function test_unknown_area_is_not_served(): void {
        $this->store('not_a_real_area', 1, 'a.png');
        $this->assertNull(media::find_file($this->context, 'not_a_real_area', ['1', 'a.png'], (int) $this->student->id));
    }

    /**
     * The images of an open chapter are served.
     */
    public function test_scene_image_of_an_open_chapter(): void {
        [, $sceneid] = $this->create_scene(['unlock_date' => time() - HOURSECS]);
        $this->assertNotNull($this->find_scene_image($sceneid, $this->student));
    }

    /**
     * Until its date or level comes, the images of a chapter are only for who manages the block or already finished it.
     *
     * @dataProvider locked_chapter_provider
     * @param array $chapter Fields that lock the chapter.
     */
    public function test_scene_image_of_a_locked_chapter(array $chapter): void {
        global $DB;

        [$chapterid, $sceneid] = $this->create_scene($chapter);
        $this->assertNull($this->find_scene_image($sceneid, $this->student));
        $this->assertNotNull($this->find_scene_image($sceneid, $this->teacher));

        $DB->insert_record('block_playerhud_rpg_progress', (object) [
            'blockinstanceid'    => $this->instanceid,
            'userid'             => $this->student->id,
            'classid'            => 0,
            'karma'              => 0,
            'current_nodes'      => '[]',
            'completed_chapters' => json_encode([$chapterid]),
            'timecreated'        => time(),
            'timemodified'       => time(),
        ]);
        $this->assertNotNull($this->find_scene_image($sceneid, $this->student));
    }

    /**
     * Fields that lock a chapter.
     *
     * @return array[]
     */
    public static function locked_chapter_provider(): array {
        return [
            'date still to come' => [['unlock_date' => time() + WEEKSECS]],
            'level not reached' => [['required_level' => 5]],
        ];
    }

    /**
     * With the story turned off, its images are not served to students.
     */
    public function test_scene_image_with_the_story_turned_off(): void {
        global $DB;

        [, $sceneid] = $this->create_scene();
        $config = base64_encode(serialize((object) ['enable_rpg' => 0]));
        $DB->set_field('block_instances', 'configdata', $config, ['id' => $this->instanceid]);
        $this->assertNull($this->find_scene_image($sceneid, $this->student));
    }

    /**
     * A scene of another block does not open the images stored here under its id.
     */
    public function test_scene_image_of_another_block(): void {
        $otherid = $this->create_block((int) $this->getDataGenerator()->create_course()->id);
        [, $sceneid] = $this->create_scene([], $otherid);
        $this->assertNull($this->find_scene_image($sceneid, $this->student));
    }
}
