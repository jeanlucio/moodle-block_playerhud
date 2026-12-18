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
 * Tests for the export controller.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\controller;

use advanced_testcase;
use stdClass;

/**
 * Tests for the export controller business logic.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\controller\export
 */
final class export_test extends advanced_testcase {
    /** @var stdClass Course holding the block instance under test. */
    protected stdClass $course;

    /** @var int Block instance ID shared across test methods. */
    protected int $instanceid;

    /**
     * Runs as admin, since build_export() only shows email when the current user holds
     * moodle/site:viewuseridentity — the default PHPUnit user has no role at all, which would
     * otherwise make every test here fail on that dimension regardless of showuseridentity.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        $this->setAdminUser();
    }

    /**
     * Creates a course and a block instance carrying the given level settings.
     *
     * @param int $xpperlevel XP required to advance one level.
     * @param int $maxlevels Level cap.
     * @return void
     */
    protected function make_instance(int $xpperlevel = 100, int $maxlevels = 20): void {
        global $DB;

        $this->course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($this->course->id);

        $config = (object) ['xp_per_level' => $xpperlevel, 'max_levels' => $maxlevels];

        $this->instanceid = $DB->insert_record('block_instances', (object) [
            'blockname'         => 'playerhud',
            'parentcontextid'   => $coursecontext->id,
            'showinsubcontexts' => 0,
            'pagetypepattern'   => 'course-view-*',
            'subpagepattern'    => null,
            'defaultregion'     => 'side-pre',
            'defaultweight'     => 0,
            'configdata'        => base64_encode(serialize($config)),
            'timecreated'       => time(),
            'timemodified'      => time(),
        ]);
    }

    /**
     * Seeds a player progress row with the given XP for the block instance.
     *
     * @param int $userid User ID.
     * @param int $xp Current XP.
     * @param int|null $timemodified Last-action timestamp (defaults to now).
     * @return void
     */
    protected function seed_player(int $userid, int $xp, ?int $timemodified = null): void {
        global $DB;

        $DB->insert_record('block_playerhud_user', (object) [
            'blockinstanceid' => $this->instanceid,
            'userid'          => $userid,
            'currentxp'       => $xp,
            'timecreated'     => time(),
            'timemodified'    => $timemodified ?? time(),
        ]);
    }

    /**
     * Creates an item belonging to the block instance.
     *
     * @return int The new item ID.
     */
    protected function make_item(): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $this->instanceid,
            'name'            => 'Sword',
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Grants an item to a user with the given source.
     *
     * @param int $userid User ID.
     * @param int $itemid Item ID.
     * @param string $source Inventory source (e.g. map, revoked, consumed).
     * @return void
     */
    protected function give_item(int $userid, int $itemid, string $source = 'map'): void {
        global $DB;

        $DB->insert_record('block_playerhud_inventory', (object) [
            'userid'      => $userid,
            'itemid'      => $itemid,
            'source'      => $source,
            'timecreated' => time(),
        ]);
    }

    /**
     * A student row carries the name, email, derived level, XP, live item count
     * and the formatted last-action date.
     */
    public function test_build_export_row_fields_and_level(): void {
        $this->make_instance(100, 20);

        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student', [
            'firstname' => 'Ana',
            'lastname'  => 'Silva',
            'email'     => 'ana@example.com',
        ]);
        $when = 1747000000;
        $this->seed_player($student->id, 250, $when);

        $itemid = $this->make_item();
        $this->give_item($student->id, $itemid);
        $this->give_item($student->id, $itemid);
        $this->give_item($student->id, $itemid, 'revoked');

        [, $rows] = (new export())->build_export($this->course->id, $this->instanceid);

        $this->assertCount(1, $rows);
        // Level = floor(250 / 100) + 1 = 3; revoked item is not counted.
        $expecteddate = userdate($when, get_string('strftimedatetime', 'langconfig'));
        $this->assertSame(
            ['Ana', 'Silva', 'ana@example.com', 3, 250, 2, $expecteddate],
            $rows[0]
        );
    }

    /**
     * When the site removes email from showuseridentity, the exported file omits the email
     * column entirely instead of leaking it regardless of that setting.
     */
    public function test_build_export_omits_email_when_hidden_by_site_policy(): void {
        $this->make_instance();
        set_config('showuseridentity', 'idnumber');

        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student', [
            'email' => 'ana@example.com',
        ]);
        $this->seed_player($student->id, 100);

        [$columns, $rows] = (new export())->build_export($this->course->id, $this->instanceid);

        $this->assertNotContains(get_string('email'), $columns);
        $this->assertNotContains('ana@example.com', $rows[0]);
    }

    /**
     * Rows are ordered by XP descending.
     */
    public function test_build_export_orders_by_xp_descending(): void {
        $this->make_instance();

        $low = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['email' => 'low@example.com']);
        $high = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['email' => 'high@example.com']);
        $this->seed_player($low->id, 100);
        $this->seed_player($high->id, 500);

        [, $rows] = (new export())->build_export($this->course->id, $this->instanceid);

        $this->assertCount(2, $rows);
        $this->assertSame('high@example.com', $rows[0][2]);
        $this->assertSame('low@example.com', $rows[1][2]);
    }

    /**
     * The derived level never exceeds the configured maximum.
     */
    public function test_build_export_caps_level_at_max(): void {
        $this->make_instance(100, 5);

        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->seed_player($student->id, 999999);

        [, $rows] = (new export())->build_export($this->course->id, $this->instanceid);

        $this->assertSame(5, $rows[0][3]);
    }

    /**
     * A non-positive "XP per level" saved by an older release (the form did not validate it)
     * must not crash the export with a division by zero, nor yield negative levels.
     *
     * @dataProvider invalid_xp_per_level_provider
     * @param int $xpperlevel The invalid stored value.
     */
    public function test_build_export_survives_non_positive_xp_per_level(int $xpperlevel): void {
        $this->make_instance($xpperlevel, 20);

        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->seed_player($student->id, 250);

        [, $rows] = (new export())->build_export($this->course->id, $this->instanceid);

        $this->assertCount(1, $rows);
        // Same fallback as game::xp_to_level(): progression is disabled, everyone stays at level 1.
        $this->assertSame(1, $rows[0][3]);
    }

    /**
     * Invalid "XP per level" values.
     *
     * @return array
     */
    public static function invalid_xp_per_level_provider(): array {
        return [
            'zero' => [0],
            'negative' => [-50],
        ];
    }

    /**
     * Teachers and managers are excluded from the export.
     */
    public function test_build_export_excludes_managers(): void {
        $this->make_instance();

        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['email' => 'student@example.com']);
        $this->seed_player($student->id, 100);

        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->seed_player($teacher->id, 999);

        [, $rows] = (new export())->build_export($this->course->id, $this->instanceid);

        $this->assertCount(1, $rows);
        $this->assertSame('student@example.com', $rows[0][2]);
    }

    /**
     * With no players the rows are empty and the localized columns are returned.
     */
    public function test_build_export_without_players_returns_localized_columns(): void {
        $this->make_instance();

        [$columns, $rows] = (new export())->build_export($this->course->id, $this->instanceid);

        $this->assertSame([], $rows);
        $this->assertCount(7, $columns);
        $this->assertSame(get_string('firstname'), $columns[0]);
        $this->assertSame(get_string('report_last_action', 'block_playerhud'), $columns[6]);
    }

    /**
     * Players who are no longer enrolled in the course are excluded.
     */
    public function test_build_export_excludes_unenrolled_players(): void {
        $this->make_instance();

        $enrolled = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['email' => 'in@example.com']);
        $this->seed_player($enrolled->id, 100);

        $gone = $this->getDataGenerator()->create_user();
        $this->seed_player($gone->id, 500);

        [, $rows] = (new export())->build_export($this->course->id, $this->instanceid);

        $this->assertCount(1, $rows);
        $this->assertSame('in@example.com', $rows[0][2]);
    }

    /**
     * An enrolment that has ended, or that starts in the future, does not count as enrolled: the
     * status column stays 0 in both cases, so the export has to look at the dates too.
     */
    public function test_build_export_excludes_expired_and_not_yet_started_enrolments(): void {
        $this->make_instance();
        $generator = $this->getDataGenerator();

        $active = $generator->create_user(['email' => 'active@example.com']);
        $generator->enrol_user($active->id, $this->course->id, 'student');
        $expired = $generator->create_user(['email' => 'expired@example.com']);
        $generator->enrol_user($expired->id, $this->course->id, 'student', 'manual', time() - (2 * DAYSECS), time() - DAYSECS);
        $future = $generator->create_user(['email' => 'future@example.com']);
        $generator->enrol_user($future->id, $this->course->id, 'student', 'manual', time() + DAYSECS);
        foreach ([$active, $expired, $future] as $user) {
            $this->seed_player($user->id, 100);
        }

        [, $rows] = (new export())->build_export($this->course->id, $this->instanceid);

        $this->assertSame(['active@example.com'], array_column($rows, 2));
    }

    /**
     * A site administrator enrolled as a student is left out, as the Reports tab leaves them out: the export is
     * generated from that tab and lists the same people.
     */
    public function test_build_export_excludes_site_admins(): void {
        $this->make_instance();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['email' => 'student@example.com']);
        $this->seed_player($student->id, 100);
        $this->getDataGenerator()->enrol_user(get_admin()->id, $this->course->id, 'student');
        $this->seed_player(get_admin()->id, 999);

        [, $rows] = (new export())->build_export($this->course->id, $this->instanceid);

        $this->assertSame(['student@example.com'], array_column($rows, 2));
    }

    /**
     * Players tied on XP are ordered by their last-action time, oldest first.
     */
    public function test_build_export_breaks_xp_ties_by_timemodified(): void {
        $this->make_instance();

        $recent = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['email' => 'recent@example.com']);
        $older = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['email' => 'older@example.com']);
        $this->seed_player($recent->id, 100, 2000);
        $this->seed_player($older->id, 100, 1000);

        [, $rows] = (new export())->build_export($this->course->id, $this->instanceid);

        $this->assertSame('older@example.com', $rows[0][2]);
        $this->assertSame('recent@example.com', $rows[1][2]);
    }

    /**
     * Only the spreadsheet formats reach the writer. The others enabled on the site fall back to CSV: the ones
     * that print the cells as markup (html, pdf) would turn a decoded name into a live tag.
     *
     * @dataProvider refused_formats_provider
     * @param string $format The requested format.
     */
    public function test_execute_falls_back_to_csv_for_other_formats(string $format): void {
        $this->make_instance();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['email' => 'one@example.com']);
        $this->seed_player($student->id, 100);

        ob_start();
        (new export())->execute($this->course->id, $this->instanceid, $format, $this->course->shortname);
        $output = ob_get_clean();

        $this->assertStringContainsString('one@example.com,', $output);
        $this->assertStringNotContainsString('<t', $output);
    }

    /**
     * Formats the export does not offer.
     *
     * @return array[] The requested format.
     */
    public static function refused_formats_provider(): array {
        return ['html' => ['html'], 'json' => ['json'], 'not installed' => ['nosuchformat']];
    }

    /**
     * No format the export accepts prints the cells as markup.
     */
    public function test_accepted_formats_do_not_print_markup(): void {
        foreach (export::FORMATS as $format) {
            $this->assertFalse(\core\dataformat::get_format_instance($format)->supports_html(), $format);
        }
    }
}
