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
 * Tests for the item-deletion confirmation context builder.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\output\manage;

use advanced_testcase;

/**
 * Tests for the confirmation screen context.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_playerhud\output\manage\item_delete_confirm
 */
final class item_delete_confirm_test extends advanced_testcase {
    /**
     * Returns the standard URL map used by the builder.
     *
     * @param bool $withtoggle Whether to include a toggle (disable-instead) URL.
     * @return array
     */
    protected function urls(bool $withtoggle = false): array {
        $urls = [
            'form'   => 'https://example.com/manage.php',
            'cancel' => 'https://example.com/manage.php?tab=items',
            'edit'   => 'https://example.com/manage.php?tab=trades',
        ];
        if ($withtoggle) {
            $urls['toggle'] = 'https://example.com/manage.php?action=toggle&itemid=5';
        }
        return $urls;
    }

    /**
     * Zero-impact XP summary, for scenarios where XP is not under test.
     *
     * @return \stdClass
     */
    protected function noimpact(): \stdClass {
        return (object) ['studentcount' => 0, 'totalxp' => 0];
    }

    /**
     * A single deletion produces the delete_force action and a single item id.
     */
    public function test_build_context_single(): void {
        $this->resetAfterTest();
        $orphaned = [(object) ['name' => 'Keys for Scroll']];

        $ctx = item_delete_confirm::build_context(
            'Bronze Key',
            $orphaned,
            [],
            $this->noimpact(),
            false,
            [5],
            $this->urls(),
            'id',
            'DESC'
        );

        $this->assertSame('delete_force', $ctx['action']);
        $this->assertFalse($ctx['is_bulk']);
        $this->assertSame(5, $ctx['item_id']);
        $this->assertSame([], $ctx['bulk_ids']);
        $this->assertTrue($ctx['has_orphaned']);
        $this->assertSame([['name' => 'Keys for Scroll']], $ctx['orphaned_trades']);
        $this->assertFalse($ctx['has_surviving']);
        $this->assertTrue($ctx['has_trade_impact']);
        $this->assertSame('Bronze Key', $ctx['heading']);
        $this->assertSame('id', $ctx['sort']);
        $this->assertSame('DESC', $ctx['dir']);
    }

    /**
     * A bulk deletion produces the bulk_delete_force action and the id list.
     */
    public function test_build_context_bulk(): void {
        $this->resetAfterTest();
        $orphaned = [(object) ['name' => 'Trade A'], (object) ['name' => 'Trade B']];

        $ctx = item_delete_confirm::build_context(
            'Selected',
            $orphaned,
            [],
            $this->noimpact(),
            true,
            [3, 7, 9],
            $this->urls(),
            'name',
            'ASC'
        );

        $this->assertSame('bulk_delete_force', $ctx['action']);
        $this->assertTrue($ctx['is_bulk']);
        $this->assertSame(0, $ctx['item_id']);
        $this->assertSame([['id' => 3], ['id' => 7], ['id' => 9]], $ctx['bulk_ids']);
    }

    /**
     * Story choices that charge the item are listed, with the text escaped once, and the flag is
     * off when there are none.
     */
    public function test_build_context_lists_the_story_choices_that_charge_the_item(): void {
        $this->resetAfterTest();
        $build = fn(array $impact) => item_delete_confirm::build_context(
            'Gem',
            [],
            [],
            $this->noimpact(),
            false,
            [5],
            $this->urls(),
            'id',
            'DESC',
            $impact
        );

        $ctx = $build(['choices' => [(object) ['name' => 'Open the "sealed" door']]]);

        $this->assertTrue($ctx['has_choice_cost']);
        $this->assertSame([['name' => 'Open the "sealed" door']], $ctx['choice_cost_list']);
        $this->assertSame(get_string('item_delete_choice_cost', 'block_playerhud'), $ctx['choice_cost_warning']);
        $this->assertFalse($build([])['has_choice_cost']);
    }

    /**
     * Quests that use the item are listed by role, and alone they are enough to need the
     * confirmation (no trade impact flag, no XP impact).
     */
    public function test_build_context_lists_affected_quests(): void {
        $this->resetAfterTest();

        $ctx = item_delete_confirm::build_context(
            'Gem',
            [],
            [],
            $this->noimpact(),
            false,
            [5],
            $this->urls(),
            'id',
            'DESC',
            ['requirement' => [(object) ['name' => 'Collect gems']], 'reward' => [(object) ['name' => 'Big prize']]]
        );

        $this->assertTrue($ctx['has_quest_impact']);
        $this->assertTrue($ctx['has_quest_requirement']);
        $this->assertSame([['name' => 'Collect gems']], $ctx['quest_requirement_list']);
        $this->assertSame(get_string('item_delete_quest_requirement', 'block_playerhud'), $ctx['quest_requirement_warning']);
        $this->assertTrue($ctx['has_quest_reward']);
        $this->assertSame([['name' => 'Big prize']], $ctx['quest_reward_list']);
        $this->assertSame(get_string('item_delete_quest_reward', 'block_playerhud'), $ctx['quest_reward_warning']);
        $this->assertFalse($ctx['has_trade_impact']);
    }

    /**
     * Trade and quest names reach the template as plain text with the string filters applied
     * (escaped once by the template): "&" stays "&" and a multilang name shows one language.
     */
    public function test_build_context_names_are_filtered_plain_text(): void {
        $this->resetAfterTest();
        filter_set_global_state('multilang', TEXTFILTER_ON);
        filter_set_applies_to_strings('multilang', true);
        \filter_manager::reset_caches();
        $multilang = '<span lang="en" class="multilang">Key swap</span>'
            . '<span lang="pt_br" class="multilang">Troca de chave</span>';

        // The "strip all tags from strings" site setting changes how format_string() treats "&".
        foreach ([1, 0] as $striptags) {
            set_config('formatstringstriptags', $striptags);
            \core\di::reset_container();

            $ctx = item_delete_confirm::build_context(
                'Gem',
                [(object) ['name' => $multilang]],
                [(object) ['name' => 'Poção & Elixir']],
                $this->noimpact(),
                false,
                [5],
                $this->urls(),
                'id',
                'DESC',
                ['requirement' => [(object) ['name' => 'Tom & Jerry']], 'reward' => [(object) ['name' => $multilang]]]
            );

            $this->assertSame([['name' => 'Key swap']], $ctx['orphaned_trades']);
            $this->assertSame([['name' => 'Poção & Elixir']], $ctx['surviving_trades']);
            $this->assertSame([['name' => 'Tom & Jerry']], $ctx['quest_requirement_list']);
            $this->assertSame([['name' => 'Key swap']], $ctx['quest_reward_list']);
        }
    }

    /**
     * Without affected quests the quest blocks stay off.
     */
    public function test_build_context_without_quests_has_no_quest_impact(): void {
        $this->resetAfterTest();

        $ctx = item_delete_confirm::build_context(
            'X',
            [(object) ['name' => 'T']],
            [],
            $this->noimpact(),
            false,
            [1],
            $this->urls(),
            'id',
            'DESC'
        );

        $this->assertFalse($ctx['has_quest_impact']);
        $this->assertFalse($ctx['has_quest_requirement']);
        $this->assertFalse($ctx['has_quest_reward']);
    }

    /**
     * One orphaned trade selects the singular confirm label and warning.
     */
    public function test_build_context_singular_label(): void {
        $this->resetAfterTest();
        $orphaned = [(object) ['name' => 'Only one']];

        $ctx = item_delete_confirm::build_context(
            'X',
            $orphaned,
            [],
            $this->noimpact(),
            false,
            [1],
            $this->urls(),
            'id',
            'DESC'
        );

        $this->assertSame(get_string('item_delete_confirm_trade', 'block_playerhud'), $ctx['confirm_label']);
        $this->assertSame(get_string('item_delete_trade_impact_single', 'block_playerhud'), $ctx['orphaned_warning']);
    }

    /**
     * Several orphaned trades select the plural confirm label and warning.
     */
    public function test_build_context_plural_label(): void {
        $this->resetAfterTest();
        $orphaned = [(object) ['name' => 'A'], (object) ['name' => 'B'], (object) ['name' => 'C']];

        $ctx = item_delete_confirm::build_context(
            'X',
            $orphaned,
            [],
            $this->noimpact(),
            false,
            [1],
            $this->urls(),
            'id',
            'DESC'
        );

        $this->assertSame(get_string('item_delete_confirm_trades', 'block_playerhud', 3), $ctx['confirm_label']);
        $this->assertSame(get_string('item_delete_trade_impact', 'block_playerhud'), $ctx['orphaned_warning']);
    }

    /**
     * Surviving trades are listed and, with no orphaned trade, the simple
     * confirm label is used.
     */
    public function test_build_context_only_surviving(): void {
        $this->resetAfterTest();
        $surviving = [(object) ['name' => 'Avatar pack']];

        $ctx = item_delete_confirm::build_context(
            'Fada',
            [],
            $surviving,
            $this->noimpact(),
            false,
            [4],
            $this->urls(),
            'id',
            'DESC'
        );

        $this->assertFalse($ctx['has_orphaned']);
        $this->assertSame([], $ctx['orphaned_trades']);
        $this->assertTrue($ctx['has_surviving']);
        $this->assertSame([['name' => 'Avatar pack']], $ctx['surviving_trades']);
        $this->assertSame(get_string('item_delete_confirm_simple', 'block_playerhud'), $ctx['confirm_label']);
    }

    /**
     * Both sections are populated when a deletion orphans one trade and trims
     * another.
     */
    public function test_build_context_orphaned_and_surviving(): void {
        $this->resetAfterTest();
        $orphaned = [(object) ['name' => 'Fada']];
        $surviving = [(object) ['name' => 'Avatar pack']];

        $ctx = item_delete_confirm::build_context(
            'Fada',
            $orphaned,
            $surviving,
            $this->noimpact(),
            false,
            [4],
            $this->urls(),
            'id',
            'DESC'
        );

        $this->assertTrue($ctx['has_orphaned']);
        $this->assertTrue($ctx['has_surviving']);
        $this->assertSame([['name' => 'Fada']], $ctx['orphaned_trades']);
        $this->assertSame([['name' => 'Avatar pack']], $ctx['surviving_trades']);
        $this->assertSame(get_string('item_delete_confirm_trade', 'block_playerhud'), $ctx['confirm_label']);
    }

    /**
     * XP impact populates the warning and, for a single item, includes the disable-instead
     * link when a toggle URL was supplied.
     */
    public function test_build_context_xp_impact_single(): void {
        $this->resetAfterTest();
        $xpimpact = (object) ['studentcount' => 3, 'totalxp' => 300];

        $ctx = item_delete_confirm::build_context(
            'Relic',
            [],
            [],
            $xpimpact,
            false,
            [5],
            $this->urls(true),
            'id',
            'DESC'
        );

        $this->assertTrue($ctx['has_xp_impact']);
        $this->assertSame(
            get_string('item_delete_xp_impact', 'block_playerhud', (object) ['students' => 3, 'xp' => 300]),
            $ctx['xp_impact_warning']
        );
        $this->assertTrue($ctx['has_disable_link']);
        $this->assertSame($this->urls(true)['toggle'], $ctx['disable_url']);
        // No trades were passed in: the "edit trades instead" link must not be misleadingly
        // shown just because the screen appeared for an unrelated (XP) reason.
        $this->assertFalse($ctx['has_trade_impact']);
    }

    /**
     * A bulk deletion never shows the disable-instead link, even with XP impact and a toggle
     * URL supplied by mistake — there is no single item to disable.
     */
    public function test_build_context_xp_impact_bulk_has_no_disable_link(): void {
        $this->resetAfterTest();
        $xpimpact = (object) ['studentcount' => 2, 'totalxp' => 150];

        $ctx = item_delete_confirm::build_context(
            'Selected',
            [],
            [],
            $xpimpact,
            true,
            [3, 7],
            $this->urls(true),
            'id',
            'DESC'
        );

        $this->assertTrue($ctx['has_xp_impact']);
        $this->assertFalse($ctx['has_disable_link']);
    }

    /**
     * No XP impact omits the warning and the disable link entirely.
     */
    public function test_build_context_no_xp_impact(): void {
        $this->resetAfterTest();

        $ctx = item_delete_confirm::build_context(
            'Relic',
            [],
            [],
            $this->noimpact(),
            false,
            [5],
            $this->urls(true),
            'id',
            'DESC'
        );

        $this->assertFalse($ctx['has_xp_impact']);
        $this->assertSame('', $ctx['xp_impact_warning']);
        $this->assertFalse($ctx['has_disable_link']);
        $this->assertFalse($ctx['has_trade_impact']);
    }

    /**
     * The link flips the state, so a item that is already disabled gets neither the suggestion nor the link.
     */
    public function test_disabled_item_gets_no_suggestion_to_disable(): void {
        global $OUTPUT;

        $this->resetAfterTest();
        $xpimpact = (object) ['studentcount' => 3, 'totalxp' => 300];
        $template = 'block_playerhud/manage_item_delete_confirm';

        $active = item_delete_confirm::build_context(
            'Relic',
            [],
            [],
            $xpimpact,
            false,
            [5],
            $this->urls(true),
            'id',
            'DESC',
            [],
            true
        );
        $html = html_entity_decode($OUTPUT->render_from_template($template, $active), ENT_QUOTES);
        $this->assertStringContainsString($active['str_disable_suggestion'], $html);
        $this->assertStringContainsString($active['str_disable_instead'], $html);

        $disabled = item_delete_confirm::build_context(
            'Relic',
            [],
            [],
            $xpimpact,
            false,
            [5],
            $this->urls(true),
            'id',
            'DESC',
            [],
            false
        );
        $this->assertTrue($disabled['has_xp_impact']);
        $this->assertFalse($disabled['has_disable_link']);
        $html = html_entity_decode($OUTPUT->render_from_template($template, $disabled), ENT_QUOTES);
        $this->assertStringContainsString($disabled['xp_impact_warning'], $html);
        $this->assertStringNotContainsString($disabled['str_disable_suggestion'], $html);
        $this->assertStringNotContainsString($disabled['str_disable_instead'], $html);

        // Several at once: the text stays, there is no single state to change with a link.
        $bulk = item_delete_confirm::build_context(
            'Relic',
            [],
            [],
            $xpimpact,
            true,
            [5],
            $this->urls(true),
            'id',
            'DESC',
            [],
            true
        );
        $html = html_entity_decode($OUTPUT->render_from_template($template, $bulk), ENT_QUOTES);
        $this->assertStringContainsString($bulk['str_disable_suggestion'], $html);
        $this->assertStringNotContainsString($bulk['str_disable_instead'], $html);
    }
}
