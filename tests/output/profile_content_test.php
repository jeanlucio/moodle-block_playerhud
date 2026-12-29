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
 * Tests for the profile PlayerHUD section renderable.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\output;

use advanced_testcase;
use stdClass;

/**
 * Regression coverage for the item image field, which is not routed through the file API for a
 * plain emoji/markup value — every sibling view of the same field (tab_collection, tab_items,
 * tab_shop, tab_trades, tab_history, tab_reports, utils::get_avatar_html) applies strip_tags(),
 * and this renderable had been left behind.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\output\profile_content
 */
final class profile_content_test extends advanced_testcase {
    /**
     * Regression test for the security-audit finding: the raw item image field must be
     * stripped of tags before reaching the template, matching every other view of the same
     * data.
     */
    public function test_export_for_template_strips_tags_from_image_content(): void {
        global $DB, $PAGE;

        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);
        $instanceid = (int) $DB->insert_record('block_instances', (object) [
            'blockname'         => 'playerhud',
            'parentcontextid'   => $coursecontext->id,
            'showinsubcontexts' => 0,
            'pagetypepattern'   => 'course-view-*',
            'defaultregion'     => 'side-pre',
            'defaultweight'     => 0,
            'configdata'        => base64_encode(serialize(new stdClass())),
            'timecreated'       => time(),
            'timemodified'      => time(),
        ]);

        $itemid = (int) $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => 'Marked Item',
            'image'           => '<b>Not an emoji</b>',
            'xp'              => 0,
            'enabled'         => 1,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        $user = $this->getDataGenerator()->create_user();
        $DB->insert_record('block_playerhud_user', (object) [
            'blockinstanceid' => $instanceid,
            'userid'          => $user->id,
            'currentxp'       => 0,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
        $DB->insert_record('block_playerhud_stack', (object) [
            'userid'       => $user->id,
            'itemid'       => $itemid,
            'qty'          => 1,
            'timemodified' => time(),
        ]);

        $renderable = new profile_content($instanceid, (int) $user->id);
        $context = $renderable->export_for_template($PAGE->get_renderer('core'));

        $this->assertNotEmpty($context->items);
        $this->assertStringNotContainsString('<b>', $context->items[0]['imagecontent']);
        $this->assertStringContainsString('Not an emoji', $context->items[0]['imagecontent']);
    }

    /**
     * A classmate sees a secret item as "???" until they collect it, on the page and in the overflow list; its owner
     * and whoever manages the block see it as it is.
     */
    public function test_secret_items_stay_hidden_from_classmates_who_did_not_find_them(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $now = time();
        $instanceid = (int) $DB->insert_record('block_instances', (object) [
            'blockname'         => 'playerhud',
            'parentcontextid'   => \context_course::instance($course->id)->id,
            'showinsubcontexts' => 0,
            'pagetypepattern'   => 'course-view-*',
            'defaultregion'     => 'side-pre',
            'defaultweight'     => 0,
            'configdata'        => base64_encode(serialize(new stdClass())),
            'timecreated'       => $now,
            'timemodified'      => $now,
        ]);
        $owner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $classmate = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $finder = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $DB->insert_record('block_playerhud_user', (object) [
            'blockinstanceid' => $instanceid,
            'userid'          => $owner->id,
            'currentxp'       => 0,
            'timecreated'     => $now,
            'timemodified'    => $now,
        ]);

        // The newest item is secret (first on the page) and so is the oldest one (in the overflow list).
        $limit = (new \ReflectionClassConstant(profile_content::class, 'ITEM_LIMIT'))->getValue();
        $names = array_merge(['Secret Crown'], array_fill(0, $limit, 'Common Stone'), ['Secret Ring']);
        foreach ($names as $position => $name) {
            $itemid = (int) $DB->insert_record('block_playerhud_items', (object) [
                'blockinstanceid' => $instanceid,
                'name'            => $name,
                'description'     => 'About ' . $name,
                'image'           => 'Picture of ' . $name,
                'xp'              => 0,
                'enabled'         => 1,
                'secret'          => (int) ($name !== 'Common Stone'),
                'timecreated'     => $now,
                'timemodified'    => $now,
            ]);
            $holders = $name === 'Common Stone' ? [$owner->id] : [$owner->id, $finder->id];
            foreach ($holders as $holderid) {
                $DB->insert_record('block_playerhud_stack', (object) [
                    'userid'       => $holderid,
                    'itemid'       => $itemid,
                    'qty'          => 1,
                    'timemodified' => $now - $position,
                ]);
            }
        }

        $export = function (stdClass $viewer) use ($instanceid, $owner): stdClass {
            global $PAGE;
            $this->setUser($viewer);
            $renderable = new profile_content($instanceid, (int) $owner->id);
            return $renderable->export_for_template($PAGE->get_renderer('core'));
        };

        $hidden = $export($classmate);
        $this->assertStringNotContainsString('Secret', json_encode($hidden));
        $this->assertSame(get_string('secret_name', 'block_playerhud'), $hidden->items[0]['name']);
        $this->assertSame('Common Stone', $hidden->items[1]['name']);
        $overflow = json_decode($hidden->overflowjson);
        $this->assertSame(get_string('secret_name', 'block_playerhud'), end($overflow)->n);

        foreach ([$owner, $finder, $teacher] as $viewer) {
            $shown = $export($viewer);
            $this->assertSame('Secret Crown', $shown->items[0]['name']);
            $this->assertStringContainsString('About Secret Crown', $shown->items[0]['description']);
            $overflow = json_decode($shown->overflowjson);
            $this->assertSame('Secret Ring', end($overflow)->n);
        }
    }
}
