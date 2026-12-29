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
 * Tests that the items tab escapes names exactly once.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\output\manage;

use block_playerhud\tests\escaping_testcase;
use moodle_url;

/**
 * Names shown by the items tab (list, all drops, distribute) are escaped once.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\output\manage\tab_items
 */
final class tab_items_escaping_test extends escaping_testcase {
    /** @var tab_items The tab under test. */
    private tab_items $tab;

    /**
     * Adds one drop of a canary item and one canary activity.
     */
    protected function setUp(): void {
        parent::setUp();
        global $DB;

        $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'name' => self::CANARY]);
        $itemid = $this->create_item();
        $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $this->blockid, 'itemid' => $itemid, 'name' => self::CANARY, 'maxusage' => 1,
            'value' => 0, 'respawntime' => 0, 'code' => 'ABC123',
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        $this->tab = new tab_items($this->blockid, (int) $this->course->id);
    }

    /**
     * Calls a protected render method of the tab.
     *
     * @param string $method Method name.
     * @return string The rendered HTML.
     */
    private function render(string $method): string {
        $reflection = new \ReflectionMethod($this->tab, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($this->tab, new moodle_url('/blocks/playerhud/manage.php'));
    }

    /**
     * The items list shows the item name, the delete confirmation and the drops label once-escaped.
     *
     * @dataProvider striptags_provider
     * @param int $striptags Value of formatstringstriptags.
     */
    public function test_items_list_escapes_names_once(int $striptags): void {
        set_config('formatstringstriptags', $striptags);

        $this->assert_escaped_once($this->render('render_list_view'));
    }

    /**
     * The delete confirmation is one complete sentence with the name inside it, not a generic
     * question with the name appended in code.
     *
     * @return void
     */
    public function test_items_list_delete_confirmation_is_a_single_sentence(): void {
        preg_match('/data-confirm-msg="([^"]*)"/', $this->render('render_list_view'), $matches);

        // The attribute holds HTML for Notification.confirm(), so it is escaped one level deeper.
        $this->assertSame(
            'Are you sure you want to delete the item "' . self::CANARY . '"?',
            html_entity_decode(html_entity_decode($matches[1]))
        );
    }

    /**
     * The preview button carries the name as students see it: string filters applied, markup removed.
     */
    public function test_items_list_preview_name_is_filtered(): void {
        filter_set_global_state('multilang', TEXTFILTER_ON);
        filter_set_applies_to_strings('multilang', true);
        \filter_manager::reset_caches();
        $this->create_item([
            'name' => '<span lang="en" class="multilang">Sword</span><span lang="pt_br" class="multilang">Espada</span>',
        ]);

        preg_match_all('/data-name="([^"]*)"/', $this->render('render_list_view'), $matches);

        $this->assertContains('Sword', $matches[1]);
        foreach ($matches[1] as $name) {
            $this->assertStringNotContainsString('multilang', html_entity_decode($name));
            $this->assertStringNotContainsString('Espada', $name);
        }
    }

    /**
     * The all-drops list shows the item and drop names once-escaped.
     *
     * @dataProvider striptags_provider
     * @param int $striptags Value of formatstringstriptags.
     */
    public function test_all_drops_escapes_names_once(int $striptags): void {
        set_config('formatstringstriptags', $striptags);

        $this->assert_escaped_once($this->render('render_all_drops_view'));
    }

    /**
     * The distribute view shows item, drop and activity names once-escaped.
     *
     * @dataProvider striptags_provider
     * @param int $striptags Value of formatstringstriptags.
     */
    public function test_distribute_escapes_names_once(int $striptags): void {
        set_config('formatstringstriptags', $striptags);

        $this->assert_escaped_once($this->render('render_distribute_view'));
    }

    /**
     * The distribute screen offers the news forum as a destination, without ever preselecting it:
     * the PlayerCoin and the Secret Item are placed there, and a drop the wizard left unplaced
     * must be able to follow.
     */
    public function test_distribute_view_offers_the_news_forum_without_preselecting_it(): void {
        $news = $this->getDataGenerator()->create_module('forum', ['course' => $this->course->id, 'type' => 'news']);
        $newscmid = (int) $news->cmid;

        $html = $this->render('render_distribute_view');

        $this->assertMatchesRegularExpression('/<option[^>]*value="' . $newscmid . '"/', $html);
        $this->assertDoesNotMatchRegularExpression('/<option[^>]*value="' . $newscmid . '"[^>]*selected/', $html);
    }

    /**
     * The distribute screen pages its drops: each row lists every eligible activity, so one page
     * holding every drop grows with drops x activities. The page links keep the view.
     */
    public function test_distribute_view_pages_the_drops(): void {
        global $DB;

        $itemid = $this->create_item();
        for ($i = 1; $i <= 30; $i++) {
            $DB->insert_record('block_playerhud_drops', (object) [
                'blockinstanceid' => $this->blockid, 'itemid' => $itemid, 'name' => "Extra drop $i", 'maxusage' => 1,
                'value' => 0, 'respawntime' => 0, 'code' => sprintf('PG%04d', $i),
                'timecreated' => time(), 'timemodified' => time(),
            ]);
        }

        try {
            $first = $this->render('render_distribute_view');
            $_GET['page'] = 1;
            $second = $this->render('render_distribute_view');
        } finally {
            unset($_GET['page']);
        }

        $this->assertSame(30, substr_count($first, '<tr class="ph-distribute-row'));
        $this->assertSame(1, substr_count($second, '<tr class="ph-distribute-row'));
        $this->assertMatchesRegularExpression('/href="[^"]*action=distribute[^"]*page=1/', $first);
    }

    /**
     * Provides both values of the site setting that changes what format_string() returns.
     *
     * @return array
     */
    public static function striptags_provider(): array {
        return ['strip tags on' => [1], 'strip tags off' => [0]];
    }

    /**
     * The checkbox that marks every row of the distribute table says so.
     */
    public function test_distribute_select_all_checkbox_is_named_after_what_it_does(): void {
        $this->assertSame(
            1,
            preg_match('/<input[^>]*id="ph-dist-select-all"[^>]*>/', $this->render('render_distribute_view'), $checkbox)
        );
        $this->assertStringContainsString('aria-label="' . get_string('selectall') . '"', $checkbox[0]);
    }

    /**
     * The quantity field of the AI modal shows the limit the web service applies.
     */
    public function test_ai_modal_quantity_field_shows_the_limit_of_the_service(): void {
        $this->assertSame(1, preg_match('/<input[^>]*id="ai-amount"[^>]*>/', $this->render('render_list_view'), $field));
        $this->assertStringContainsString(
            'max="' . \block_playerhud\external\generate_ai_content::MAX_AMOUNT . '"',
            $field[0]
        );
    }
}
