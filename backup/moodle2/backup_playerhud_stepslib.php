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
 * Define the complete structure for backup of playerhud block.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_playerhud_block_structure_step extends backup_block_structure_step {
    /**
     * Define the structure of the block.
     *
     * @return backup_nested_element
     */
    protected function define_structure() {
        global $DB;

        // 1. Root element.
        $playerhud = new backup_nested_element('playerhud', ['id'], null);

        // The custom help text lives in the block configuration, which the core copies without encoding its
        // links (it handles plain text only and this is an editor value). It travels here as well for that.
        $help = new backup_nested_element('help', ['id'], ['text']);

        // 2. Game Content Structure.
        $items = new backup_nested_element('items');
        $item = new backup_nested_element('item', ['id'], [
            'name', 'description', 'image', 'xp', 'enabled',
            'tradable', 'secret',
            'required_class_id', 'action_type', 'action_value',
            'timecreated', 'timemodified',
        ]);

        $drops = new backup_nested_element('drops');
        $drop = new backup_nested_element('drop', ['id'], [
            'itemid', 'code', 'name', 'maxusage', 'value', 'respawntime',
            'timecreated', 'timemodified',
        ]);

        // Quests Structure.
        $quests = new backup_nested_element('quests');
        $quest = new backup_nested_element('quest', ['id'], [
            'name', 'description', 'type', 'requirement', 'req_itemid',
            'reward_xp', 'reward_itemid', 'reward_itemqty', 'required_class_id',
            'image_todo', 'image_done', 'enabled', 'timecreated', 'timemodified',
        ]);

        $questlogs = new backup_nested_element('quest_logs');
        $questlog = new backup_nested_element(
            'quest_log',
            ['id'],
            ['userid', 'questid', 'timecreated', 'xpawarded']
        );

        // Trades Structure.
        $trades = new backup_nested_element('trades');
        $trade = new backup_nested_element('trade', ['id'], [
            'name', 'groupid', 'centralized', 'onetime', 'code', 'timecreated', 'timemodified',
        ]);

        $tradereqs = new backup_nested_element('trade_reqs');
        $tradereq = new backup_nested_element('trade_req', ['id'], [
            'tradeid', 'itemid', 'qty', 'timecreated', 'timemodified',
        ]);

        $traderewards = new backup_nested_element('trade_rewards');
        $tradereward = new backup_nested_element('trade_reward', ['id'], [
            'tradeid', 'itemid', 'qty', 'timecreated', 'timemodified',
        ]);

        // RPG Classes.
        $classes = new backup_nested_element('classes');
        $class = new backup_nested_element('class', ['id'], [
            'name', 'description', 'base_hp',
            'emoji_tier1', 'emoji_tier2', 'emoji_tier3', 'emoji_tier4', 'emoji_tier5',
            'timecreated', 'timemodified',
        ]);

        // Story Chapters with nested nodes and choices.
        $chapters = new backup_nested_element('chapters');
        $chapter = new backup_nested_element('chapter', ['id'], [
            'title', 'intro_text', 'unlock_date', 'required_level', 'sortorder',
            'timecreated', 'timemodified',
        ]);

        $storynodes = new backup_nested_element('story_nodes');
        $storynode = new backup_nested_element('story_node', ['id'], [
            'chapterid', 'content', 'is_start', 'timecreated', 'timemodified',
        ]);

        $choices = new backup_nested_element('choices');
        $choice = new backup_nested_element('choice', ['id'], [
            'nodeid', 'text', 'next_nodeid', 'req_class_id',
            'req_karma_min', 'karma_delta', 'set_class_id',
            'cost_itemid', 'cost_item_qty', 'timecreated', 'timemodified',
        ]);

        // 3. User Data Structure.
        $players = new backup_nested_element('players');
        $player = new backup_nested_element('player', ['id'], [
            'userid', 'currentxp', 'enable_gamification',
            'ranking_visibility', 'last_inventory_view',
            'last_shop_view', 'milestones', 'timecreated', 'timemodified',
        ]);

        $inventories = new backup_nested_element('inventories');
        $inventory = new backup_nested_element('inventory', ['id'], [
            'userid', 'itemid', 'dropid', 'source', 'timecreated', 'xpawarded',
        ]);

        $stacks = new backup_nested_element('stacks');
        $stack = new backup_nested_element('stack', ['id'], [
            'userid', 'itemid', 'qty', 'timemodified',
        ]);

        $stacklogs = new backup_nested_element('stack_logs');
        $stacklog = new backup_nested_element('stack_log', ['id'], [
            'userid', 'itemid', 'dropid', 'delta', 'source', 'xpawarded', 'timecreated', 'timerevoked',
        ]);

        $tradelogs = new backup_nested_element('trade_logs');
        $tradelog = new backup_nested_element('trade_log', ['id'], ['userid', 'tradeid', 'timecreated']);

        $rpgprogresses = new backup_nested_element('rpg_progresses');
        $rpgprogress = new backup_nested_element('rpg_progress', ['id'], [
            'userid', 'classid', 'karma', 'current_nodes', 'completed_chapters',
            'timecreated', 'timemodified',
        ]);

        // 4. Hierarchy.
        $playerhud->add_child($help);

        $playerhud->add_child($items);
        $items->add_child($item);

        $playerhud->add_child($drops);
        $drops->add_child($drop);

        $playerhud->add_child($quests);
        $quests->add_child($quest);
        $quest->add_child($questlogs);
        $questlogs->add_child($questlog);

        $playerhud->add_child($trades);
        $trades->add_child($trade);
        $trade->add_child($tradereqs);
        $tradereqs->add_child($tradereq);
        $trade->add_child($traderewards);
        $traderewards->add_child($tradereward);

        $playerhud->add_child($classes);
        $classes->add_child($class);

        $playerhud->add_child($chapters);
        $chapters->add_child($chapter);
        $chapter->add_child($storynodes);
        $storynodes->add_child($storynode);
        $storynode->add_child($choices);
        $choices->add_child($choice);

        $playerhud->add_child($players);
        $players->add_child($player);

        $playerhud->add_child($inventories);
        $inventories->add_child($inventory);

        $playerhud->add_child($stacks);
        $stacks->add_child($stack);

        $playerhud->add_child($stacklogs);
        $stacklogs->add_child($stacklog);

        $playerhud->add_child($tradelogs);
        $tradelogs->add_child($tradelog);

        $playerhud->add_child($rpgprogresses);
        $rpgprogresses->add_child($rpgprogress);

        // 5. Data Sources.
        $blockid = (int) $this->task->get_blockid();
        $blockinstance = $DB->get_record('block_instances', ['id' => $blockid], 'id, configdata', MUST_EXIST);
        $helptext = \block_playerhud\utils::get_help_text(\block_playerhud\utils::get_block_config($blockinstance));
        $help->set_source_array($helptext === '' ? [] : [['id' => $blockid, 'text' => $helptext]]);

        $item->set_source_table('block_playerhud_items', ['blockinstanceid' => backup::VAR_BLOCKID]);
        $drop->set_source_table('block_playerhud_drops', ['blockinstanceid' => backup::VAR_BLOCKID]);

        $quest->set_source_table('block_playerhud_quests', ['blockinstanceid' => backup::VAR_BLOCKID]);

        $trade->set_source_table('block_playerhud_trades', ['blockinstanceid' => backup::VAR_BLOCKID]);
        $tradereq->set_source_table('block_playerhud_trade_reqs', ['tradeid' => backup::VAR_PARENTID]);
        $tradereward->set_source_table('block_playerhud_trade_rewards', ['tradeid' => backup::VAR_PARENTID]);

        $class->set_source_table('block_playerhud_classes', ['blockinstanceid' => backup::VAR_BLOCKID]);

        $chapter->set_source_table(
            'block_playerhud_chapters',
            ['blockinstanceid' => backup::VAR_BLOCKID]
        );
        $storynode->set_source_table(
            'block_playerhud_story_nodes',
            ['chapterid' => backup::VAR_PARENTID]
        );
        $choice->set_source_table('block_playerhud_choices', ['nodeid' => backup::VAR_PARENTID]);

        if ($this->task->get_setting_value('users')) {
            $player->set_source_table('block_playerhud_user', ['blockinstanceid' => backup::VAR_BLOCKID]);

            $questlog->set_source_table('block_playerhud_quest_log', ['questid' => backup::VAR_PARENTID]);
            $questlog->annotate_ids('user', 'userid');

            $sqlinv = "SELECT inv.* FROM {block_playerhud_inventory} inv
                         JOIN {block_playerhud_items} i ON inv.itemid = i.id
                        WHERE i.blockinstanceid = :blockid";
            $inventory->set_source_sql($sqlinv, ['blockid' => backup::VAR_BLOCKID]);

            $sqlstack = "SELECT s.* FROM {block_playerhud_stack} s
                           JOIN {block_playerhud_items} i ON s.itemid = i.id
                          WHERE i.blockinstanceid = :blockid";
            $stack->set_source_sql($sqlstack, ['blockid' => backup::VAR_BLOCKID]);

            $sqlstacklog = "SELECT sl.* FROM {block_playerhud_stack_log} sl
                              JOIN {block_playerhud_items} i ON sl.itemid = i.id
                             WHERE i.blockinstanceid = :blockid";
            $stacklog->set_source_sql($sqlstacklog, ['blockid' => backup::VAR_BLOCKID]);

            $sqltradelog = "SELECT tl.* FROM {block_playerhud_trade_log} tl
                              JOIN {block_playerhud_trades} t ON tl.tradeid = t.id
                             WHERE t.blockinstanceid = :blockid";
            $tradelog->set_source_sql($sqltradelog, ['blockid' => backup::VAR_BLOCKID]);

            $rpgprogress->set_source_table(
                'block_playerhud_rpg_progress',
                ['blockinstanceid' => backup::VAR_BLOCKID]
            );
            $rpgprogress->annotate_ids('user', 'userid');

            // Annotate User IDs for core Moodle GDPR/Rollback systems.
            $player->annotate_ids('user', 'userid');
            $inventory->annotate_ids('user', 'userid');
            $tradelog->annotate_ids('user', 'userid');
            $stack->annotate_ids('user', 'userid');
            $stacklog->annotate_ids('user', 'userid');
        }

        // 6. File annotations.
        $item->annotate_files('block_playerhud', 'item_image', 'id');
        $storynode->annotate_files('block_playerhud', 'scene_content', 'id');
        for ($i = 1; $i <= 5; $i++) {
            $class->annotate_files('block_playerhud', 'class_image_' . $i, 'id');
        }

        return $this->prepare_block_structure($playerhud);
    }
}
