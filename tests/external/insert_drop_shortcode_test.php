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
 * Tests for the insert_drop_shortcode web service.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\external;

use block_playerhud\tests\external\external_base_testcase;

/**
 * Tests for the insert_drop_shortcode web service.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\external\insert_drop_shortcode
 */
final class insert_drop_shortcode_test extends external_base_testcase {
    /**
     * Insert a drop for an item and return [dropid, code].
     *
     * @param int $itemid Target item ID.
     * @return array{0:int,1:string} Drop ID and its code.
     */
    private function create_drop(int $itemid): array {
        global $DB;
        $code = substr(md5(uniqid('', true)), 0, 12);
        $dropid = (int) $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $this->instanceid,
            'itemid'          => $itemid,
            'name'            => 'Test drop',
            'maxusage'        => 5,
            'respawntime'     => 0,
            'code'            => $code,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
        return [$dropid, $code];
    }

    /**
     * Success path: the shortcode is prepended to the page content field.
     */
    public function test_insert_prepends_shortcode_to_content(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => 'Original body',
        ]);
        $item        = $this->create_item($this->instanceid, 'Gem');
        [$dropid, $code] = $this->create_drop($item->id);

        $result = insert_drop_shortcode::execute(
            $this->instanceid,
            $this->course->id,
            $dropid,
            $page->cmid,
            'content',
            'top'
        );

        $this->assertTrue($result['success']);
        $content = $DB->get_field('page', 'content', ['id' => $page->id]);
        $this->assertStringStartsWith('[PLAYERHUD_DROP code=' . $code . ']', $content);
        $this->assertStringContainsString('Original body', $content);
    }

    /**
     * A teacher who may manage the course's activities but is forbidden to edit one of them by a
     * role override on that activity cannot add a shortcode to it; the other activities still work.
     */
    public function test_insert_refuses_an_activity_the_user_may_not_edit(): void {
        global $DB;

        $locked = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'content' => 'Locked']);
        $open = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'content' => 'Open']);
        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid] = $this->create_drop($item->id);
        $this->setUser($this->create_teacher_forbidden_to_edit($locked->cmid));

        $result = insert_drop_shortcode::execute($this->instanceid, $this->course->id, $dropid, $locked->cmid, 'content', 'top');
        $this->assertFalse($result['success']);
        $this->assertSame('Locked', $DB->get_field('page', 'content', ['id' => $locked->id]));

        $result = insert_drop_shortcode::execute($this->instanceid, $this->course->id, $dropid, $open->cmid, 'content', 'top');
        $this->assertTrue($result['success']);
    }

    /**
     * Rewriting an activity's text announces the change to Moodle like any other edit of the
     * activity, so logs, observers and the search indexer hear about it. The text used to be
     * written straight to the table with no event.
     */
    public function test_insert_triggers_course_module_updated(): void {
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'content' => 'Body']);
        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid] = $this->create_drop($item->id);
        $sink = $this->redirectEvents();

        insert_drop_shortcode::execute($this->instanceid, $this->course->id, $dropid, $page->cmid, 'content', 'top');

        $events = array_filter(
            $sink->get_events(),
            static fn($event) => $event instanceof \core\event\course_module_updated
        );
        $this->assertCount(1, $events);
        $this->assertSame((int) $page->cmid, (int) reset($events)->objectid);
    }

    /**
     * Regression test for the N+1 performance finding: execute_batch() must insert
     * shortcodes for several drops in one call, each into its own target activity, with the
     * same per-item success/failure semantics as calling execute() once per drop.
     */
    public function test_execute_batch_inserts_shortcodes_for_several_drops(): void {
        global $DB;

        $page1 = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'content' => '']);
        $page2 = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'content' => '']);
        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid1, $code1] = $this->create_drop($item->id);
        [$dropid2, $code2] = $this->create_drop($item->id);

        $results = insert_drop_shortcode::execute_batch($this->instanceid, $this->course->id, [
            ['dropid' => $dropid1, 'cmid' => $page1->cmid, 'field' => 'content', 'position' => 'top'],
            ['dropid' => $dropid2, 'cmid' => $page2->cmid, 'field' => 'content', 'position' => 'top'],
        ]);

        $this->assertTrue($results[0]['success']);
        $this->assertTrue($results[1]['success']);

        $content1 = $DB->get_field('page', 'content', ['id' => $page1->id]);
        $content2 = $DB->get_field('page', 'content', ['id' => $page2->id]);
        $this->assertStringContainsString('code=' . $code1, $content1);
        $this->assertStringContainsString('code=' . $code2, $content2);

        // Same rename-to-activity-name side effect as execute().
        $drop1name = $DB->get_field('block_playerhud_drops', 'name', ['id' => $dropid1]);
        $this->assertEquals($page1->name, $drop1name);
    }

    /**
     * Two drops landing on the same activity and field in one batch must both survive: the
     * preloaded field-value cache is read once at the start of the batch, so without in-place
     * invalidation the second item would overwrite the first item's shortcode instead of
     * appending after it.
     */
    public function test_execute_batch_two_drops_into_the_same_activity_and_field_both_land(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'content' => '']);
        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid1, $code1] = $this->create_drop($item->id);
        [$dropid2, $code2] = $this->create_drop($item->id);

        $results = insert_drop_shortcode::execute_batch($this->instanceid, $this->course->id, [
            ['dropid' => $dropid1, 'cmid' => $page->cmid, 'field' => 'content', 'position' => 'top'],
            ['dropid' => $dropid2, 'cmid' => $page->cmid, 'field' => 'content', 'position' => 'bottom'],
        ]);

        $this->assertTrue($results[0]['success']);
        $this->assertTrue($results[1]['success']);

        $content = (string) $DB->get_field('page', 'content', ['id' => $page->id]);
        $this->assertStringContainsString('code=' . $code1, $content);
        $this->assertStringContainsString('code=' . $code2, $content);
    }

    /**
     * The preloaded drop and field-value caches keep the number of reads roughly constant as
     * the batch grows, instead of scaling linearly with the number of items — the actual
     * performance property the preload methods exist for.
     */
    public function test_execute_batch_read_count_does_not_scale_with_batch_size(): void {
        global $DB;

        $item = $this->create_item($this->instanceid, 'Gem');

        $smallitems = [];
        for ($i = 0; $i < 2; $i++) {
            $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'content' => '']);
            [$dropid] = $this->create_drop($item->id);
            $smallitems[] = ['dropid' => $dropid, 'cmid' => $page->cmid, 'field' => 'content', 'position' => 'top'];
        }

        $bigitems = [];
        for ($i = 0; $i < 8; $i++) {
            $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'content' => '']);
            [$dropid] = $this->create_drop($item->id);
            $bigitems[] = ['dropid' => $dropid, 'cmid' => $page->cmid, 'field' => 'content', 'position' => 'top'];
        }

        // The activity-updated events are redirected: their observers belong to other components
        // and read per event, which says nothing about this plugin's own query pattern.
        $this->redirectEvents();

        $readsbefore = $DB->perf_get_reads();
        insert_drop_shortcode::execute_batch($this->instanceid, $this->course->id, $smallitems);
        $smallreads = $DB->perf_get_reads() - $readsbefore;

        $readsbefore = $DB->perf_get_reads();
        insert_drop_shortcode::execute_batch($this->instanceid, $this->course->id, $bigitems);
        $bigreads = $DB->perf_get_reads() - $readsbefore;

        // A 4x larger batch (2 -> 8 items) must not come close to a 4x read count: with the old
        // one-query-per-item design bigreads would be ~4x smallreads; with preloading it stays
        // within a couple of extra reads regardless of batch size.
        $this->assertLessThan($smallreads + 3, $bigreads);
    }

    /**
     * A batch entry targeting an invalid field fails on its own without aborting the rest
     * of the batch.
     */
    public function test_execute_batch_one_failure_does_not_block_the_rest(): void {
        global $DB;

        $page1 = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'content' => '']);
        $page2 = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'content' => '']);
        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid1] = $this->create_drop($item->id);
        [$dropid2, $code2] = $this->create_drop($item->id);

        $results = insert_drop_shortcode::execute_batch($this->instanceid, $this->course->id, [
            ['dropid' => $dropid1, 'cmid' => $page1->cmid, 'field' => 'not_a_real_field', 'position' => 'top'],
            ['dropid' => $dropid2, 'cmid' => $page2->cmid, 'field' => 'content', 'position' => 'top'],
        ]);

        $this->assertFalse($results[0]['success']);
        $this->assertSame(get_string('distribute_err_field', 'block_playerhud'), $results[0]['message']);
        $this->assertTrue($results[1]['success']);
        $content2 = $DB->get_field('page', 'content', ['id' => $page2->id]);
        $this->assertStringContainsString('code=' . $code2, $content2);
    }

    /**
     * Inserting the same drop twice is rejected the second time.
     */
    public function test_insert_duplicate_is_rejected(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => '',
        ]);
        $item       = $this->create_item($this->instanceid, 'Gem');
        [$dropid]   = $this->create_drop($item->id);

        $first = insert_drop_shortcode::execute($this->instanceid, $this->course->id, $dropid, $page->cmid, 'content', 'top');
        $this->assertTrue($first['success']);
        $content = $DB->get_field('page', 'content', ['id' => $page->id]);
        $second = insert_drop_shortcode::execute(
            $this->instanceid,
            $this->course->id,
            $dropid,
            $page->cmid,
            'content',
            'top'
        );

        $this->assertFalse($second['success']);
        $this->assertSame(get_string('distribute_already_inserted', 'block_playerhud'), $second['message']);
        $this->assertSame($content, $DB->get_field('page', 'content', ['id' => $page->id]));
    }

    /**
     * A drop from another block instance cannot be inserted (not found).
     */
    public function test_insert_rejects_drop_from_other_instance(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => '',
        ]);
        $instanceb   = $this->create_block_instance();
        $foreignitem = $this->create_item($instanceb, 'Gem');
        [$dropid]    = $this->create_drop($foreignitem->id);

        // The drop belongs to $foreignitem but we query under $this->instanceid.
        $result = insert_drop_shortcode::execute(
            $this->instanceid,
            $this->course->id,
            $dropid,
            $page->cmid,
            'content',
            'top'
        );

        $this->assertFalse($result['success']);
        $this->assertSame(get_string('drop_not_found', 'block_playerhud'), $result['message']);
        $this->assertSame('', $DB->get_field('page', 'content', ['id' => $page->id]));
    }

    /**
     * A successful insert renames the drop to the activity it just landed in — this is what
     * makes the drops management table's "Location / Name" column useful for finding a drop
     * later, instead of just repeating the item's own name. Shared by both callers (the wizard's
     * auto-distribute step and this manual screen), so it only needs proving once, here.
     */
    public function test_insert_renames_drop_to_the_activity(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'name'    => 'Reactor Control Room',
            'content' => 'Original body',
        ]);
        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid] = $this->create_drop($item->id);

        $result = insert_drop_shortcode::execute(
            $this->instanceid,
            $this->course->id,
            $dropid,
            $page->cmid,
            'content',
            'top'
        );

        $this->assertTrue($result['success']);
        $drop = $DB->get_record('block_playerhud_drops', ['id' => $dropid], '*', MUST_EXIST);
        $this->assertSame('Reactor Control Room', $drop->name);
        $this->assertNotSame('Gem', $drop->name);
    }

    /**
     * The drop takes the activity name as Moodle stores it. Decoding it first turned entities the
     * teacher typed into tags: the drops screen then read them as markup, and saving the drop again
     * stripped them from the name.
     */
    public function test_insert_keeps_the_stored_activity_name_on_the_drop(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id, 'name' => 'Tags &lt;div&gt; e &lt;p&gt;', 'content' => '',
        ]);
        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid] = $this->create_drop($item->id);

        insert_drop_shortcode::execute($this->instanceid, $this->course->id, $dropid, $page->cmid, 'content', 'top');

        $this->assertSame('Tags &lt;div&gt; e &lt;p&gt;', $DB->get_field('block_playerhud_drops', 'name', ['id' => $dropid]));
    }

    /**
     * mode=text with a custom label builds a shortcode carrying both attributes, so the filter
     * renders the drop as a plain text link with that exact label instead of the default card.
     */
    public function test_insert_text_mode_with_custom_label(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => 'Original body',
        ]);
        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid, $code] = $this->create_drop($item->id);

        $result = insert_drop_shortcode::execute(
            $this->instanceid,
            $this->course->id,
            $dropid,
            $page->cmid,
            'content',
            'top',
            'text',
            '💻'
        );

        $this->assertTrue($result['success']);
        $content = $DB->get_field('page', 'content', ['id' => $page->id]);
        $this->assertStringContainsString('[PLAYERHUD_DROP code=' . $code . ' mode=text text="💻"]', $content);
    }

    /**
     * Brackets and quotes leave the custom label: the filter stops the shortcode at the first ']'
     * and the label at the first quote, which would leave part of the label as loose text. The
     * shortcode inserted then comes out whole again on removal.
     */
    public function test_insert_text_mode_strips_brackets_and_quotes_from_the_label(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => 'Original body',
        ]);
        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid, $code] = $this->create_drop($item->id);

        $result = insert_drop_shortcode::execute(
            $this->instanceid,
            $this->course->id,
            $dropid,
            $page->cmid,
            'content',
            'top',
            'text',
            'Level [1] "Gold"'
        );

        $this->assertTrue($result['success']);
        $content = $DB->get_field('page', 'content', ['id' => $page->id]);
        $this->assertStringContainsString('[PLAYERHUD_DROP code=' . $code . ' mode=text text="Level 1 Gold"]', $content);

        remove_drop_shortcode::execute($this->instanceid, $this->course->id, $dropid, $page->cmid, 'content');
        $this->assertSame('Original body', $DB->get_field('page', 'content', ['id' => $page->id]));
    }

    /**
     * An unrecognised mode value falls back to the default card form, ignoring any custom text.
     */
    public function test_insert_falls_back_to_card_mode_for_unknown_mode(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => '',
        ]);
        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid, $code] = $this->create_drop($item->id);

        $result = insert_drop_shortcode::execute(
            $this->instanceid,
            $this->course->id,
            $dropid,
            $page->cmid,
            'content',
            'top',
            'bogus',
            'ignored'
        );

        $this->assertTrue($result['success']);
        $content = $DB->get_field('page', 'content', ['id' => $page->id]);
        $this->assertStringContainsString('[PLAYERHUD_DROP code=' . $code . ']', $content);
    }

    /**
     * A student without manage capability is rejected.
     */
    public function test_insert_requires_manage_capability(): void {
        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => '',
        ]);
        $item     = $this->create_item($this->instanceid, 'Gem');
        [$dropid] = $this->create_drop($item->id);

        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $this->setUser($student);

        $this->expectException(\required_capability_exception::class);
        insert_drop_shortcode::execute($this->instanceid, $this->course->id, $dropid, $page->cmid, 'content', 'top');
    }

    /**
     * An activity that copies its description into a calendar event gets the event refreshed: the
     * event used to keep the old text, and the next ordinary edit of the activity then copied the
     * new text over it.
     */
    public function test_insert_refreshes_the_calendar_event_of_an_assignment(): void {
        global $DB;

        $assign = $this->getDataGenerator()->create_module('assign', [
            'course' => $this->course->id, 'intro' => 'Hand it in', 'duedate' => time() + DAYSECS,
            'alwaysshowdescription' => 1,
        ]);
        $conditions = ['modulename' => 'assign', 'instance' => $assign->id, 'eventtype' => 'due'];
        $before = $DB->get_field('event', 'description', $conditions, MUST_EXIST);
        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid] = $this->create_drop($item->id);

        $result = insert_drop_shortcode::execute($this->instanceid, $this->course->id, $dropid, $assign->cmid, 'intro', 'top');

        $this->assertTrue($result['success']);
        $this->assertNotSame($before, $DB->get_field('event', 'description', $conditions, MUST_EXIST));
    }

    /**
     * Cards are inline-flex boxes, so text that is not wrapped in a block element would flow onto
     * the cards' line. The shortcode is then separated from it with a <br>; next to a block
     * element, another shortcode or nothing at all, the plain newline is kept.
     *
     * @dataProvider separator_provider
     * @param string $position Where the shortcode goes: top or bottom.
     * @param string $original The activity text before the insertion.
     * @param string $expected The text after, with {code} standing for the drop's code.
     */
    public function test_insert_separates_cards_from_unwrapped_text(
        string $position,
        string $original,
        string $expected
    ): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => $original,
        ]);
        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid, $code] = $this->create_drop($item->id);

        $result = insert_drop_shortcode::execute(
            $this->instanceid,
            $this->course->id,
            $dropid,
            $page->cmid,
            'content',
            $position
        );

        $this->assertTrue($result['success']);
        $this->assertSame(
            str_replace('{code}', $code, $expected),
            $DB->get_field('page', 'content', ['id' => $page->id])
        );
    }

    /**
     * Cases for the separator choice: unwrapped text gets a <br>, block elements keep the newline.
     *
     * @return array[] Position, original text and expected text.
     */
    public static function separator_provider(): array {
        $sc = '[PLAYERHUD_DROP code={code}]';
        return [
            'top, unwrapped text' => ['top', 'Plain body', $sc . "<br>\n" . 'Plain body'],
            'top, inline element first' => ['top', '<b>Bold</b> body', $sc . "<br>\n" . '<b>Bold</b> body'],
            'top, paragraph' => ['top', '<p>Body</p>', $sc . "\n" . '<p>Body</p>'],
            'top, heading after whitespace' => ['top', "\n<h3>Title</h3>", $sc . "\n" . "\n<h3>Title</h3>"],
            'top, other shortcode first' => ['top', '[PLAYERHUD_DROP code=other]', $sc . "\n" . '[PLAYERHUD_DROP code=other]'],
            'top, empty' => ['top', '', $sc . "\n"],
            'bottom, unwrapped text' => ['bottom', 'Plain body', 'Plain body<br>' . $sc],
            'bottom, inline element last' => ['bottom', 'Body <i>end</i>', 'Body <i>end</i><br>' . $sc],
            'bottom, paragraph' => ['bottom', '<p>Body</p>', '<p>Body</p>' . "\n" . $sc],
            'bottom, list' => ['bottom', "<ul><li>a</li></ul>\n", '<ul><li>a</li></ul>' . "\n" . $sc],
            'bottom, other shortcode last' => [
                'bottom',
                'Text<br>[PLAYERHUD_DROP code=other]',
                'Text<br>[PLAYERHUD_DROP code=other]' . "\n" . $sc,
            ],
            'bottom, empty' => ['bottom', '', "\n" . $sc],
        ];
    }

    /**
     * A text-mode shortcode is a label that blends into the words around it, so unlike a card or an image it
     * keeps the plain newline, which is only a space in HTML, instead of a <br> that would put it on its own line.
     *
     * @dataProvider text_mode_provider
     * @param string $position Where the shortcode goes: top or bottom.
     * @param string $expected The text after, with {code} standing for the drop's code.
     */
    public function test_insert_text_mode_stays_in_line_with_unwrapped_text(string $position, string $expected): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => 'Plain body',
        ]);
        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid, $code] = $this->create_drop($item->id);

        insert_drop_shortcode::execute(
            $this->instanceid,
            $this->course->id,
            $dropid,
            $page->cmid,
            'content',
            $position,
            'text',
            '💻'
        );

        $this->assertSame(
            str_replace('{code}', $code, $expected),
            $DB->get_field('page', 'content', ['id' => $page->id])
        );
    }

    /**
     * Cases for the text-mode separator.
     *
     * @return array[] Position and expected text.
     */
    public static function text_mode_provider(): array {
        $sc = '[PLAYERHUD_DROP code={code} mode=text text="💻"]';
        return [
            'top' => ['top', $sc . "\n" . 'Plain body'],
            'bottom' => ['bottom', 'Plain body' . "\n" . $sc],
        ];
    }

    /**
     * An image-mode shortcode is a box like a card, so it gets the same line break from unwrapped text.
     */
    public function test_insert_image_mode_is_separated_from_unwrapped_text(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => 'Plain body',
        ]);
        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid, $code] = $this->create_drop($item->id);

        insert_drop_shortcode::execute($this->instanceid, $this->course->id, $dropid, $page->cmid, 'content', 'top', 'image');

        $this->assertSame(
            '[PLAYERHUD_DROP code=' . $code . " mode=image]<br>\nPlain body",
            $DB->get_field('page', 'content', ['id' => $page->id])
        );
    }

    /**
     * A second card inserted at the top of text that already has one stays on the cards' line, with
     * the <br> only once, after the last card.
     */
    public function test_insert_two_cards_at_the_top_of_unwrapped_text_share_one_break(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => 'Plain body',
        ]);
        $item = $this->create_item($this->instanceid, 'Gem');
        [$firstid, $firstcode] = $this->create_drop($item->id);
        [$secondid, $secondcode] = $this->create_drop($item->id);

        foreach ([$firstid, $secondid] as $dropid) {
            insert_drop_shortcode::execute($this->instanceid, $this->course->id, $dropid, $page->cmid, 'content', 'top');
        }

        $this->assertSame(
            '[PLAYERHUD_DROP code=' . $secondcode . "]\n[PLAYERHUD_DROP code=" . $firstcode . "]<br>\nPlain body",
            $DB->get_field('page', 'content', ['id' => $page->id])
        );
    }

    /**
     * Removing a shortcode that was inserted with a <br> brings the original text back untouched, so
     * undoing the wizard leaves no stray break behind.
     *
     * @dataProvider round_trip_provider
     * @param string $position Where the shortcode is inserted: top or bottom.
     * @param string $original The activity text before the insertion.
     */
    public function test_insert_then_remove_restores_the_original_text(string $position, string $original): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', [
            'course'  => $this->course->id,
            'content' => $original,
        ]);
        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid] = $this->create_drop($item->id);

        insert_drop_shortcode::execute($this->instanceid, $this->course->id, $dropid, $page->cmid, 'content', $position);
        $removed = remove_drop_shortcode::execute($this->instanceid, $this->course->id, $dropid, $page->cmid, 'content');

        $this->assertTrue($removed['success']);
        $this->assertSame($original, $DB->get_field('page', 'content', ['id' => $page->id]));
    }

    /**
     * Cases for the insert-then-remove round trip.
     *
     * @return array[] Position and original text.
     */
    public static function round_trip_provider(): array {
        return [
            'top, unwrapped text' => ['top', 'Plain body'],
            'top, paragraph' => ['top', '<p>Body</p>'],
            'bottom, unwrapped text' => ['bottom', 'Plain body'],
            'bottom, paragraph' => ['bottom', '<p>Body</p>'],
        ];
    }

    /**
     * An activity created by a script may keep NULL in its text: the drop goes in as in an empty text, at either
     * end and in every mode, and comes out again.
     *
     * @param string $position Where the drop goes.
     * @param string $mode How the drop is shown.
     * @dataProvider null_text_provider
     */
    public function test_insert_into_a_null_text(string $position, string $mode): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $DB->set_field('page', 'content', null, ['id' => $page->id]);
        $item = $this->create_item($this->instanceid, 'Gem');
        [$dropid, $code] = $this->create_drop($item->id);
        $args = [$this->instanceid, $this->course->id, $dropid, $page->cmid, 'content'];

        // Nothing to take out yet.
        $this->assertTrue(remove_drop_shortcode::execute(...$args)['success']);
        $this->assertNull($DB->get_field('page', 'content', ['id' => $page->id]));

        $this->assertTrue(insert_drop_shortcode::execute(...[...$args, $position, $mode])['success']);
        $this->assertStringContainsString('code=' . $code, $DB->get_field('page', 'content', ['id' => $page->id]));

        $this->assertTrue(remove_drop_shortcode::execute(...$args)['success']);
        $this->assertSame('', $DB->get_field('page', 'content', ['id' => $page->id]));
    }

    /**
     * Each end of the text, as a card and in line with the words.
     *
     * @return array[]
     */
    public static function null_text_provider(): array {
        return [
            'card on top' => ['top', 'card'],
            'card at the bottom' => ['bottom', 'card'],
            'text on top' => ['top', 'text'],
            'text at the bottom' => ['bottom', 'text'],
        ];
    }

    /**
     * An activity that is gone, or that waits for the cron to remove it, is refused with a message the teacher can act on.
     */
    public function test_insert_refuses_an_activity_that_was_deleted(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'content' => 'Text']);
        [$dropid] = $this->create_drop($this->create_item($this->instanceid, 'Gem')->id);
        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $page->cmid]);
        rebuild_course_cache($this->course->id, true);

        foreach ([$page->cmid, $page->cmid + 1000] as $cmid) {
            $result = insert_drop_shortcode::execute(
                $this->instanceid,
                $this->course->id,
                $dropid,
                $cmid,
                'content',
                'top'
            );
            $this->assertFalse($result['success']);
            $this->assertSame(get_string('distribute_err_activity_gone', 'block_playerhud'), $result['message']);
        }
        $this->assertSame('Text', $DB->get_field('page', 'content', ['id' => $page->id]));
    }
}
