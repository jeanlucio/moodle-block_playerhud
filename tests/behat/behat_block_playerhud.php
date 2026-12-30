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
 * Step definitions for block_playerhud Behat tests.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.RequireLogin.Missing

/**
 * Custom Behat step definitions for the PlayerHUD block.
 */
class behat_block_playerhud extends behat_base {
    /**
     * Asserts that the PlayerHUD XP progress bar is visible inside the block.
     *
     * The element .ph-progress-container is server-side rendered by
     * sidebar_view.mustache when the student has gamification enabled.
     *
     * @Then I should see the PlayerHUD XP bar
     */
    public function i_should_see_the_playerhud_xp_bar(): void {
        $this->execute('behat_general::should_exist_in_the', [
            '.ph-progress-container',
            'css_element',
            'PlayerHUD',
            'block',
        ]);
    }

    /**
     * Asserts that the PlayerHUD XP progress bar is NOT visible inside the block.
     *
     * @Then I should not see the PlayerHUD XP bar
     */
    public function i_should_not_see_the_playerhud_xp_bar(): void {
        $this->execute('behat_general::should_not_exist_in_the', [
            '.ph-progress-container',
            'css_element',
            'PlayerHUD',
            'block',
        ]);
    }

    /**
     * Asserts that the paused/rejoin state is visible inside the block.
     *
     * The element .ph-sidebar-rejoin is rendered by sidebar_rejoin.mustache
     * when the student has gamification disabled.
     *
     * @Then I should see the PlayerHUD paused state
     */
    public function i_should_see_the_playerhud_paused_state(): void {
        $this->execute('behat_general::should_exist_in_the', [
            '.ph-sidebar-rejoin',
            'css_element',
            'PlayerHUD',
            'block',
        ]);
    }

    /**
     * Asserts that the paused/rejoin state is NOT visible inside the block.
     *
     * @Then I should not see the PlayerHUD paused state
     */
    public function i_should_not_see_the_playerhud_paused_state(): void {
        $this->execute('behat_general::should_not_exist_in_the', [
            '.ph-sidebar-rejoin',
            'css_element',
            'PlayerHUD',
            'block',
        ]);
    }

    /**
     * Asserts that the management tab navigation is visible on the page.
     *
     * The element #ph-manage-tabs is rendered by manage_layout.mustache on
     * manage.php, which is a separate page from the course homepage block.
     *
     * @Then I should see the PlayerHUD management tabs
     */
    public function i_should_see_the_playerhud_management_tabs(): void {
        $this->execute('behat_general::should_exist', [
            '#ph-manage-tabs',
            'css_element',
        ]);
    }

    /**
     * Programmatically disables gamification for a user on a given course.
     *
     * Sets enable_gamification = 0 directly in the database so that
     * scenarios testing the paused/rejoin state do not need to run
     * the full disable flow (which requires @javascript) as a prerequisite.
     *
     * @param string $username  Moodle username.
     * @param string $shortname Course shortname.
     * @Given :username has disabled PlayerHUD on course :shortname
     */
    public function user_has_disabled_playerhud(string $username, string $shortname): void {
        global $DB;

        $user   = $DB->get_record('user', ['username' => $username], '*', MUST_EXIST);
        $course = $DB->get_record('course', ['shortname' => $shortname], '*', MUST_EXIST);

        $coursecontext = context_course::instance($course->id);
        $instance = $DB->get_record(
            'block_instances',
            ['blockname' => 'playerhud', 'parentcontextid' => $coursecontext->id],
            '*',
            MUST_EXIST
        );

        // Ensure the player record exists (get_player creates it with enable_gamification = 1).
        $player = $DB->get_record('block_playerhud_user', [
            'blockinstanceid' => $instance->id,
            'userid'          => $user->id,
        ]);

        if (!$player) {
            $DB->insert_record('block_playerhud_user', (object) [
                'blockinstanceid'     => $instance->id,
                'userid'              => $user->id,
                'currentxp'           => 0,
                'enable_gamification' => 0,
                'ranking_visibility'  => 1,
                'timecreated'         => time(),
                'timemodified'        => time(),
            ]);
        } else {
            $player->enable_gamification = 0;
            $player->timemodified        = time();
            $DB->update_record('block_playerhud_user', $player);
        }
    }

    // Step definitions for pagination and search tests (block_playerhud_pagination.feature).

    /**
     * Creates enrolled students with PlayerHUD player records, ranked by descending XP.
     *
     * The students are named "Ranked001 Player", "Ranked002 Player"... and Ranked001 holds the
     * most XP, so each one's ranking position equals its number. They were all told that they are
     * in the ranking, so their classmates see them.
     *
     * @param int $count Number of students to create.
     * @param string $shortname Course shortname.
     * @Given :count ranked PlayerHUD players exist in course :shortname
     */
    public function ranked_playerhud_players_exist(int $count, string $shortname): void {
        global $DB;

        $course = $DB->get_record('course', ['shortname' => $shortname], '*', MUST_EXIST);
        $instance = $this->get_playerhud_instance($shortname);
        $generator = testing_util::get_data_generator();
        $now = time();

        $players = [];
        for ($i = 1; $i <= $count; $i++) {
            $number = str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            $user = $generator->create_user([
                'username'  => 'ranked' . $number,
                'firstname' => 'Ranked' . $number,
                'lastname'  => 'Player',
            ]);
            $generator->enrol_user($user->id, $course->id, 'student');
            $players[] = [
                'blockinstanceid'     => $instance->id,
                'userid'              => $user->id,
                'currentxp'           => 10000 - $i,
                'enable_gamification' => 1,
                'ranking_visibility'  => 1,
                'milestones'          => \block_playerhud\game::MILESTONE_RANKING,
                'timecreated'         => $now,
                'timemodified'        => $now,
            ];
        }
        $DB->insert_records('block_playerhud_user', $players);
    }

    /**
     * Sets a user's PlayerHUD XP in a course, creating their player record if needed.
     *
     * The user was already told that they are in the ranking, so the notice does not cover what the
     * scenario clicks; the notice itself is tested with the step that leaves this out.
     *
     * @param string $username Moodle username.
     * @param int $xp XP to set.
     * @param string $shortname Course shortname.
     * @Given :username has :xp PlayerHUD XP in course :shortname
     */
    public function user_has_playerhud_xp(string $username, int $xp, string $shortname): void {
        $this->set_playerhud_xp($username, $xp, $shortname, true);
    }

    /**
     * Sets a user's PlayerHUD XP in a course without telling them that they are in the ranking.
     *
     * @param string $username Moodle username.
     * @param int $xp XP to set.
     * @param string $shortname Course shortname.
     * @Given :username has :xp PlayerHUD XP and was not told about the PlayerHUD ranking in course :shortname
     */
    public function user_has_playerhud_xp_not_told(string $username, int $xp, string $shortname): void {
        $this->set_playerhud_xp($username, $xp, $shortname, false);
    }

    /**
     * Sets a user's PlayerHUD XP in a course, creating their player record if needed.
     *
     * @param string $username Moodle username.
     * @param int $xp XP to set.
     * @param string $shortname Course shortname.
     * @param bool $told Whether the user was told that they are in the ranking.
     * @return void
     */
    private function set_playerhud_xp(string $username, int $xp, string $shortname, bool $told): void {
        global $DB;

        $user = $DB->get_record('user', ['username' => $username], '*', MUST_EXIST);
        $instance = $this->get_playerhud_instance($shortname);
        $player = $DB->get_record('block_playerhud_user', ['blockinstanceid' => $instance->id, 'userid' => $user->id]);
        $bit = \block_playerhud\game::MILESTONE_RANKING;

        if ($player) {
            $player->currentxp = $xp;
            $player->milestones = $told ? ((int) $player->milestones | $bit) : ((int) $player->milestones & ~$bit);
            $player->timemodified = time();
            $DB->update_record('block_playerhud_user', $player);
            return;
        }
        $DB->insert_record('block_playerhud_user', (object) [
            'blockinstanceid'     => $instance->id,
            'userid'              => $user->id,
            'currentxp'           => $xp,
            'enable_gamification' => 1,
            'ranking_visibility'  => 1,
            'milestones'          => $told ? $bit : 0,
            'timecreated'         => time(),
            'timemodified'        => time(),
        ]);
    }

    /**
     * Leaves player rows behind for a block instance that no longer exists, as sites that
     * removed the block before v1.7.0 still have.
     *
     * @param int $count Number of players left behind.
     * @Given a removed PlayerHUD block instance left :count players behind
     */
    public function removed_playerhud_instance_left_players(int $count): void {
        global $DB;

        $instanceid = (int) $DB->get_field_sql('SELECT MAX(id) FROM {block_instances}') + 1000;
        $generator = testing_util::get_data_generator();
        $now = time();

        $players = [];
        for ($i = 1; $i <= $count; $i++) {
            $players[] = [
                'blockinstanceid'     => $instanceid,
                'userid'              => $generator->create_user()->id,
                'currentxp'           => 10 * $i,
                'enable_gamification' => 1,
                'ranking_visibility'  => 1,
                'timecreated'         => $now,
                'timemodified'        => $now,
            ];
        }
        $DB->insert_records('block_playerhud_user', $players);
    }

    /**
     * Ticks the cleanup checkbox of the removed block instance on the diagnostics page. A removed
     * instance whose course cannot be found in the log starts unselected, so the administrator has
     * to choose it.
     *
     * The scenario runs without JavaScript, where the browser driver cannot click a checkbox, and
     * the checkbox is labelled through aria-label, which Moodle's field selector does not read. It
     * is therefore set through its field name; the scenario leaves a single removed instance, so
     * the name picks exactly that one.
     *
     * @Given I include the removed PlayerHUD block instance in the cleanup
     */
    public function i_include_removed_playerhud_instance_in_cleanup(): void {
        $this->execute('behat_forms::i_set_the_field_to', ['instances[]', '1']);
    }

    // Step definitions for modal behaviour tests (block_playerhud_modals.feature).

    /**
     * Creates a PlayerHUD item and associated drop with the given code in the given course.
     *
     * @param string $itemname Display name for the item.
     * @param string $dropcode Short alphanumeric code used in the [PLAYERHUD_DROP] shortcode.
     * @param string $shortname Course shortname.
     * @Given a PlayerHUD item :itemname with drop code :dropcode exists in course :shortname
     */
    public function playerhud_item_with_drop_exists(string $itemname, string $dropcode, string $shortname): void {
        $this->create_playerhud_item_with_drop($itemname, $dropcode, $shortname, '');
    }

    /**
     * Creates a PlayerHUD item (with an explicit description) and associated drop with the
     * given code in the given course.
     *
     * @param string $itemname Display name for the item.
     * @param string $dropcode Short alphanumeric code used in the [PLAYERHUD_DROP] shortcode.
     * @param string $description Raw item description, stored exactly as given (used to feed
     *                            fixtures such as an XSS payload straight into the database,
     *                            bypassing any form-level cleaning).
     * @param string $shortname Course shortname.
     * @Given a PlayerHUD item :itemname with drop code :dropcode and description :description exists in course :shortname
     */
    public function playerhud_item_with_drop_and_description_exists(
        string $itemname,
        string $dropcode,
        string $description,
        string $shortname
    ): void {
        $this->create_playerhud_item_with_drop($itemname, $dropcode, $shortname, $description);
    }

    /**
     * Creates a PlayerHUD item and associated drop with the given code and collection limit in
     * the given course. Distinct from the plain "drop code" step above, which always hardcodes
     * maxusage=1 — a scenario asserting on the collection-count badge needs a limit greater
     * than 1 for the badge to render at all (see render::render_drop()'s show_progress_badge).
     *
     * @param string $itemname Display name for the item.
     * @param string $dropcode Short alphanumeric code used in the [PLAYERHUD_DROP] shortcode.
     * @param int $maxusage Maximum number of collection events allowed for this drop.
     * @param string $shortname Course shortname.
     * @Given a PlayerHUD item :itemname with drop code :dropcode and collection limit :maxusage exists in course :shortname
     */
    public function playerhud_item_with_drop_and_limit_exists(
        string $itemname,
        string $dropcode,
        int $maxusage,
        string $shortname
    ): void {
        $this->create_playerhud_item_with_drop($itemname, $dropcode, $shortname, '', $maxusage);
    }

    /**
     * Shared insert logic for the "PlayerHUD item with drop" Given steps above.
     *
     * @param string $itemname Display name for the item.
     * @param string $dropcode Short alphanumeric code used in the [PLAYERHUD_DROP] shortcode.
     * @param string $shortname Course shortname.
     * @param string $description Raw item description.
     * @param int $maxusage Maximum number of collection events allowed for this drop.
     * @param int $respawntime Seconds a student waits before collecting the drop again.
     */
    private function create_playerhud_item_with_drop(
        string $itemname,
        string $dropcode,
        string $shortname,
        string $description,
        int $maxusage = 1,
        int $respawntime = 0
    ): void {
        global $DB;

        $course  = $DB->get_record('course', ['shortname' => $shortname], '*', MUST_EXIST);
        $context = context_course::instance($course->id);

        $instance = $DB->get_record(
            'block_instances',
            ['blockname' => 'playerhud', 'parentcontextid' => $context->id],
            '*',
            MUST_EXIST
        );

        $itemid = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $instance->id,
            'name'            => $itemname,
            'description'     => $description,
            'image'           => '🏆',
            'xp'              => 10,
            'secret'          => 0,
            'enabled'         => 1,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        $DB->insert_record('block_playerhud_drops', (object) [
            'blockinstanceid' => $instance->id,
            'itemid'          => $itemid,
            'code'            => strtoupper($dropcode),
            'maxusage'        => $maxusage,
            'respawntime'     => $respawntime,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Creates a PlayerHUD quest (a "reach level 2" quest rewarding 5 XP) in the given course.
     *
     * @param string $questname Display name for the quest.
     * @param string $shortname Course shortname.
     * @Given a PlayerHUD quest :questname exists in course :shortname
     */
    public function playerhud_quest_exists(string $questname, string $shortname): void {
        $this->playerhud_quest_with_reward_exists($questname, 5, $shortname);
    }

    /**
     * Creates a PlayerHUD quest (a "reach level 2" quest) with the given XP reward in the given course.
     *
     * @param string $questname Display name for the quest.
     * @param int $xp XP the quest rewards.
     * @param string $shortname Course shortname.
     * @Given a PlayerHUD quest :questname rewarding :xp XP exists in course :shortname
     */
    public function playerhud_quest_with_reward_exists(string $questname, int $xp, string $shortname): void {
        global $DB;

        $instance = $this->get_playerhud_instance($shortname);

        $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid' => $instance->id,
            'name'            => $questname,
            'description'     => '',
            'type'            => \block_playerhud\quest::TYPE_LEVEL,
            'requirement'     => '2',
            'req_itemid'      => 0,
            'reward_xp'       => $xp,
            'reward_itemid'   => 0,
            'reward_itemqty'  => 1,
            'required_class_id' => '0',
            'image_todo'      => '📋',
            'image_done'      => '🏅',
            'enabled'         => 1,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Creates a PlayerHUD character (RPG class) in the given course.
     *
     * @param string $classname Display name for the character.
     * @param string $shortname Course shortname.
     * @Given a PlayerHUD character :classname exists in course :shortname
     */
    public function playerhud_character_exists(string $classname, string $shortname): void {
        global $DB;

        $instance = $this->get_playerhud_instance($shortname);

        $DB->insert_record('block_playerhud_classes', (object) [
            'blockinstanceid' => $instance->id,
            'name'            => $classname,
            'base_hp'         => 10,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Creates a two-scene story chapter: a starting scene whose single choice leads to an ending
     * scene with no choices (which is what finishes a chapter). Also turns on the block's RPG mode
     * so the Story tab is offered to students.
     *
     * @param string $title Chapter title.
     * @param string $scene Text of the starting scene.
     * @param string $choice Text of the choice that leads to the ending.
     * @param string $ending Text of the ending scene.
     * @param string $shortname Course shortname.
     * @Given a PlayerHUD story chapter :title with scene :scene, choice :choice and ending :ending exists in course :shortname
     */
    public function playerhud_story_chapter_exists(
        string $title,
        string $scene,
        string $choice,
        string $ending,
        string $shortname
    ): void {
        global $DB;

        $instance = $this->get_playerhud_instance($shortname);
        $config = \block_playerhud\utils::get_block_config($instance);
        $config->enable_rpg = 1;
        $DB->set_field('block_instances', 'configdata', base64_encode(serialize($config)), ['id' => $instance->id]);

        $chapterid = $DB->insert_record('block_playerhud_chapters', (object) [
            'blockinstanceid' => $instance->id,
            'title'           => $title,
            'intro_text'      => '',
            'unlock_date'     => 0,
            'required_level'  => 0,
            'sortorder'       => 1,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
        $startid = $this->insert_story_scene($chapterid, $scene, true);
        $endingid = $this->insert_story_scene($chapterid, $ending, false);
        $DB->insert_record('block_playerhud_choices', (object) [
            'nodeid'        => $startid,
            'text'          => $choice,
            'next_nodeid'   => $endingid,
            'req_class_id'  => 0,
            'req_karma_min' => 0,
            'karma_delta'   => 0,
            'set_class_id'  => 0,
            'cost_itemid'   => 0,
            'cost_item_qty' => 0,
            'timecreated'   => time(),
            'timemodified'  => time(),
        ]);
    }

    /**
     * Creates a one-scene story chapter whose single choice is set to "End of chapter"
     * (next_nodeid 0) in the scene editor, and turns on the block's RPG mode.
     *
     * @param string $title Chapter title.
     * @param string $scene Text of the only scene.
     * @param string $choice Text of the choice that ends the chapter.
     * @param string $shortname Course shortname.
     * @Given a PlayerHUD story chapter :title with scene :scene and an end-of-chapter choice :choice exists in course :shortname
     */
    public function playerhud_story_chapter_with_end_choice_exists(
        string $title,
        string $scene,
        string $choice,
        string $shortname
    ): void {
        global $DB;

        $instance = $this->get_playerhud_instance($shortname);
        $config = \block_playerhud\utils::get_block_config($instance);
        $config->enable_rpg = 1;
        $DB->set_field('block_instances', 'configdata', base64_encode(serialize($config)), ['id' => $instance->id]);

        $chapterid = $DB->insert_record('block_playerhud_chapters', (object) [
            'blockinstanceid' => $instance->id,
            'title'           => $title,
            'intro_text'      => '',
            'unlock_date'     => 0,
            'required_level'  => 0,
            'sortorder'       => 1,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
        $DB->insert_record('block_playerhud_choices', (object) [
            'nodeid'        => $this->insert_story_scene($chapterid, $scene, true),
            'text'          => $choice,
            'next_nodeid'   => 0,
            'req_class_id'  => 0,
            'req_karma_min' => 0,
            'karma_delta'   => 0,
            'set_class_id'  => 0,
            'cost_itemid'   => 0,
            'cost_item_qty' => 0,
            'timecreated'   => time(),
            'timemodified'  => time(),
        ]);
    }

    /**
     * Inserts one story scene.
     *
     * @param int $chapterid Chapter the scene belongs to.
     * @param string $content Scene text.
     * @param bool $isstart Whether this is the chapter's starting scene.
     * @return int The scene id.
     */
    private function insert_story_scene(int $chapterid, string $content, bool $isstart): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_story_nodes', (object) [
            'chapterid'    => $chapterid,
            'content'      => $content,
            'is_start'     => $isstart ? 1 : 0,
            'timecreated'  => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Marks the mascot introduction as already shown to a student, so the overlay it opens on the
     * first visit to the PlayerHUD page does not cover what the scenario clicks.
     *
     * @param string $username Moodle username.
     * @param string $shortname Course shortname.
     * @Given :username has already met the PlayerHUD mascot in course :shortname
     */
    public function user_has_met_playerhud_mascot(string $username, string $shortname): void {
        global $DB;

        $instance = $this->get_playerhud_instance($shortname);
        $userid = $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $player = $DB->get_record('block_playerhud_user', ['blockinstanceid' => $instance->id, 'userid' => $userid]);
        if ($player) {
            $milestones = (int) $player->milestones | \block_playerhud\game::MILESTONE_INTRO;
            $DB->set_field('block_playerhud_user', 'milestones', $milestones, ['id' => $player->id]);
            return;
        }

        $DB->insert_record('block_playerhud_user', (object) [
            'blockinstanceid' => $instance->id,
            'userid'          => $userid,
            'currentxp'       => 0,
            'milestones'      => \block_playerhud\game::MILESTONE_INTRO,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Turns the Huddy mascot off in the PlayerHUD block of a course, so the block itself shows its notices.
     *
     * @param string $shortname Course shortname.
     * @Given the PlayerHUD mascot is turned off in course :shortname
     */
    public function playerhud_mascot_is_turned_off(string $shortname): void {
        global $DB;

        $instance = $this->get_playerhud_instance($shortname);
        $config = \block_playerhud\utils::get_block_config($instance);
        $config->enable_huddy = 0;
        $DB->set_field('block_instances', 'configdata', base64_encode(serialize($config)), ['id' => $instance->id]);
    }

    /**
     * Checks how many levels the PlayerHUD block of a course has.
     *
     * @param string $shortname Course shortname.
     * @param int $levels Expected number of levels.
     * @Then the PlayerHUD block in course :shortname has :levels levels
     */
    public function playerhud_block_has_levels(string $shortname, int $levels): void {
        $config = \block_playerhud\utils::get_block_config($this->get_playerhud_instance($shortname));
        $current = (int) ($config->max_levels ?? \block_playerhud\game::DEFAULT_MAX_LEVELS);
        if ($current !== $levels) {
            throw new \Behat\Mink\Exception\ExpectationException(
                "The block has {$current} levels, not {$levels}.",
                $this->getSession()
            );
        }
    }

    /**
     * Returns the PlayerHUD block instance placed in a course.
     *
     * @param string $shortname Course shortname.
     * @return \stdClass The block_instances record.
     */
    private function get_playerhud_instance(string $shortname): \stdClass {
        global $DB;

        $course = $DB->get_record('course', ['shortname' => $shortname], '*', MUST_EXIST);

        return $DB->get_record(
            'block_instances',
            ['blockname' => 'playerhud', 'parentcontextid' => context_course::instance($course->id)->id],
            '*',
            MUST_EXIST
        );
    }

    /**
     * Creates a PlayerHUD item with an unlimited drop that makes a student wait before collecting
     * it again, so the drop card shows a countdown after a collection.
     *
     * @param string $itemname Display name for the item.
     * @param string $dropcode Short alphanumeric code used in the [PLAYERHUD_DROP] shortcode.
     * @param int $minutes Minutes to wait between collections.
     * @param string $shortname Course shortname.
     * @Given a PlayerHUD item :itemname with drop code :dropcode and a cooldown of :minutes minutes exists in course :shortname
     */
    public function playerhud_item_with_cooldown_drop_exists(
        string $itemname,
        string $dropcode,
        int $minutes,
        string $shortname
    ): void {
        $this->create_playerhud_item_with_drop($itemname, $dropcode, $shortname, '', 0, $minutes * MINSECS);
    }

    /**
     * Creates a centralised PlayerHUD trade that costs one item and gives another, creating both
     * items.
     *
     * @param string $tradename Trade name.
     * @param string $costitem Name of the item the trade costs.
     * @param string $rewarditem Name of the item the trade gives.
     * @param string $shortname Course shortname.
     * @Given a PlayerHUD trade :tradename that costs :costitem and gives :rewarditem exists in course :shortname
     */
    public function playerhud_trade_exists(string $tradename, string $costitem, string $rewarditem, string $shortname): void {
        global $DB;

        $instance = $this->get_playerhud_instance($shortname);
        $tradeid = $DB->insert_record('block_playerhud_trades', (object) [
            'blockinstanceid' => $instance->id,
            'name'            => $tradename,
            'groupid'         => 0,
            'centralized'     => 1,
            'onetime'         => 0,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
        foreach (['block_playerhud_trade_reqs' => $costitem, 'block_playerhud_trade_rewards' => $rewarditem] as $table => $name) {
            $DB->insert_record($table, (object) [
                'tradeid'      => $tradeid,
                'itemid'       => $this->insert_playerhud_item($instance->id, $name, ''),
                'qty'          => 1,
                'timecreated'  => time(),
                'timemodified' => time(),
            ]);
        }
    }

    /**
     * Creates the PlayerCoin item and two avatar items, which is what the trade suggestions need.
     *
     * @param string $shortname Course shortname.
     * @Given a PlayerHUD PlayerCoin and two avatar items exist in course :shortname
     */
    public function playerhud_playercoin_and_avatars_exist(string $shortname): void {
        $instance = $this->get_playerhud_instance($shortname);
        $this->insert_playerhud_item($instance->id, 'PlayerCoin', 'playercoin');
        $this->insert_playerhud_item($instance->id, 'Knight avatar', 'avatar_profile');
        $this->insert_playerhud_item($instance->id, 'Wizard avatar', 'avatar_profile');
    }

    /**
     * Inserts an enabled PlayerHUD item.
     *
     * @param int $instanceid Block instance ID.
     * @param string $name Item name.
     * @param string $actiontype Item power ('' for none, 'playercoin', 'avatar_profile', ...).
     * @return int The item id.
     */
    private function insert_playerhud_item(int $instanceid, string $name, string $actiontype): int {
        global $DB;

        return (int) $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $instanceid,
            'name'            => $name,
            'description'     => '',
            'image'           => '🎁',
            'xp'              => 10,
            'secret'          => 0,
            'enabled'         => 1,
            'tradable'        => 1,
            'action_type'     => $actiontype,
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);
    }

    /**
     * Programmatically records a drop collection for a user.
     *
     * @param string $username  Moodle username.
     * @param string $dropcode  Drop code.
     * @param string $shortname Course shortname.
     * @Given :username has collected drop :dropcode in course :shortname
     */
    public function user_has_collected_drop(string $username, string $dropcode, string $shortname): void {
        global $DB;

        $user    = $DB->get_record('user', ['username' => $username], '*', MUST_EXIST);
        $course  = $DB->get_record('course', ['shortname' => $shortname], '*', MUST_EXIST);
        $context = context_course::instance($course->id);

        $instance = $DB->get_record(
            'block_instances',
            ['blockname' => 'playerhud', 'parentcontextid' => $context->id],
            '*',
            MUST_EXIST
        );

        $drop = $DB->get_record(
            'block_playerhud_drops',
            ['blockinstanceid' => $instance->id, 'code' => strtoupper($dropcode)],
            '*',
            MUST_EXIST
        );

        // Ensure player record exists with gamification enabled.
        $player = $DB->get_record('block_playerhud_user', [
            'blockinstanceid' => $instance->id,
            'userid'          => $user->id,
        ]);
        if (!$player) {
            $DB->insert_record('block_playerhud_user', (object) [
                'blockinstanceid'     => $instance->id,
                'userid'              => $user->id,
                'currentxp'           => 10,
                'enable_gamification' => 1,
                'ranking_visibility'  => 1,
                // Already told that they are in the ranking, so the notice does not cover the page.
                'milestones'          => \block_playerhud\game::MILESTONE_RANKING,
                'timecreated'         => time(),
                'timemodified'        => time(),
            ]);
        }

        $DB->insert_record('block_playerhud_inventory', (object) [
            'userid'      => $user->id,
            'itemid'      => $drop->itemid,
            'dropid'      => $drop->id,
            'source'      => 'map',
            'timecreated' => time(),
        ]);
    }

    /**
     * Gives a user several different collected items, enough for the stash to show a +N badge.
     *
     * @param string $username Moodle username to receive the items.
     * @param int $count Number of different items.
     * @param string $shortname Course shortname.
     * @Given :username has collected :count different PlayerHUD items in course :shortname
     */
    public function user_has_collected_different_items(string $username, int $count, string $shortname): void {
        for ($i = 1; $i <= $count; $i++) {
            $this->create_playerhud_item_with_drop("Stash item {$i}", "STASH{$i}", $shortname, '');
            $this->user_has_collected_drop($username, "STASH{$i}", $shortname);
        }
    }

    /**
     * Creates an avatar-power item and adds one unit of it to a user's inventory, so it
     * appears as equippable on the Collection tab.
     *
     * @param string $itemname Display name for the item.
     * @param string $username Moodle username to receive the item.
     * @param string $shortname Course shortname.
     * @Given an equippable PlayerHUD avatar item :itemname is in :username's inventory in course :shortname
     */
    public function equippable_avatar_item_in_inventory(string $itemname, string $username, string $shortname): void {
        global $DB;

        $user    = $DB->get_record('user', ['username' => $username], '*', MUST_EXIST);
        $course  = $DB->get_record('course', ['shortname' => $shortname], '*', MUST_EXIST);
        $context = context_course::instance($course->id);

        $instance = $DB->get_record(
            'block_instances',
            ['blockname' => 'playerhud', 'parentcontextid' => $context->id],
            '*',
            MUST_EXIST
        );

        $itemid = $DB->insert_record('block_playerhud_items', (object) [
            'blockinstanceid' => $instance->id,
            'name'            => $itemname,
            'description'     => '',
            'image'           => '🧙',
            'xp'              => 0,
            'secret'          => 0,
            'enabled'         => 1,
            'action_type'     => 'avatar_profile',
            'timecreated'     => time(),
            'timemodified'    => time(),
        ]);

        $DB->insert_record('block_playerhud_inventory', (object) [
            'userid'      => $user->id,
            'itemid'      => $itemid,
            'dropid'      => 0,
            'source'      => 'test',
            'timecreated' => time(),
        ]);
    }

    /**
     * Creates a Moodle label (mod_label) in the current course containing the given shortcode text.
     *
     * Used to embed a [PLAYERHUD_DROP] shortcode in course content without
     * going through the UI, so the filter renders the collect button.
     *
     * @param string $shortcode Raw shortcode string, e.g. [PLAYERHUD_DROP code=GEM01].
     * @Given a label with shortcode :shortcode exists in the course
     */
    public function label_with_shortcode_exists_in_course(string $shortcode): void {
        global $DB;

        $url     = $this->getSession()->getCurrentUrl();
        $matches = [];
        // Moodle course view URL format: course/view.php?id=NNN.
        preg_match('/[?&]id=(\d+)/', $url, $matches);
        if (empty($matches[1])) {
            throw new \Exception('Cannot determine course id from current URL: ' . $url);
        }
        $courseid = (int) $matches[1];
        $course   = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);

        // The PlayerHUD filter enables itself on install (see filter_playerhud/db/install.php),
        // so no explicit filter_set_global_state() call is needed here. Relying on that default
        // state, rather than forcing it, is what lets this scenario also prove the filter is
        // actually on out of the box.
        \testing_util::get_data_generator()->create_module('label', [
            'course'      => $course->id,
            'section'     => 0,
            'intro'       => $shortcode,
            'introformat' => FORMAT_HTML,
        ]);
    }

    /**
     * Chooses the field a drop's shortcode goes into on the distribute drops screen.
     *
     * The row's selects are labelled with aria-label only (a hidden <label> is shown again by Boost
     * inside .table-responsive), and Behat's field locator does not read aria-label, so the select
     * is reached by its id, which carries the drop id.
     *
     * @param string $dropcode Drop code.
     * @param string $value Visible text of the option to choose.
     * @When I set the PlayerHUD distribution field of drop :dropcode to :value
     */
    public function i_set_the_playerhud_distribution_field_of_drop(string $dropcode, string $value): void {
        global $DB;

        $dropid = $DB->get_field('block_playerhud_drops', 'id', ['code' => strtoupper($dropcode)], MUST_EXIST);
        $this->execute('behat_forms::i_set_the_field_to', ['ph-field-' . $dropid, $value]);
    }

    /**
     * Asserts that the given CSS element is visible on the page.
     *
     * @param string $selector CSS selector.
     * @Then the :selector element is visible
     */
    public function element_is_visible(string $selector): void {
        $node = $this->find('css', $selector);
        if (!$node->isVisible()) {
            throw new \Exception("Element '{$selector}' is expected to be visible but is not.");
        }
    }

    /**
     * Asserts that the given CSS element is not visible on the page.
     *
     * Matches the pattern used in block_playerhud_modals.feature:
     *   Then the ".ph-action-collect" element is not visible
     *
     * @param string $selector CSS selector.
     * @Then the :selector element is not visible
     */
    public function element_is_not_visible(string $selector): void {
        try {
            $node = $this->find('css', $selector);
            if ($node && $node->isVisible()) {
                throw new \Exception("Element '{$selector}' is visible but expected to be hidden.");
            }
        } catch (\Behat\Mink\Exception\ElementNotFoundException $e) {
            // Element absent from DOM — considered not visible, return normally.
            return;
        }
    }

    /**
     * Asserts that the given CSS element has the disabled attribute.
     *
     * Custom rather than relying on core's own "should be disabled" step: that step is not
     * defined on every Moodle version this plugin supports (confirmed missing on 4.5/5.0/5.2).
     *
     * @param string $selector CSS selector.
     * @Then the :selector element is disabled
     */
    public function element_is_disabled(string $selector): void {
        $node = $this->find('css', $selector);
        if (!$node->hasAttribute('disabled')) {
            throw new \Exception("Element '{$selector}' is expected to be disabled but is not.");
        }
    }

    /**
     * Clicks the first element matching a CSS selector on the page.
     *
     * @param string $selector CSS selector.
     * @When I click on the first :selector element
     */
    public function i_click_on_first_css_element(string $selector): void {
        $node = $this->find('css', $selector);
        $node->click();
    }

    /**
     * Starts counting the click and keydown listeners added to the document from now on.
     *
     * The card of the +N badge used to add a pair of them each time it opened, and its own badge closed it
     * without removing them.
     *
     * @When I start counting the document listeners of the PlayerHUD item cards
     */
    public function start_counting_document_listeners(): void {
        $this->getSession()->executeScript(<<<'JS'
            window.phAddedListeners = 0;
            const original = document.addEventListener;
            document.addEventListener = function(type, listener, options) {
                if (type === 'click' || type === 'keydown') {
                    window.phAddedListeners++;
                }
                return original.call(this, type, listener, options);
            };
            JS);
    }

    /**
     * Asserts that no click or keydown listener was added to the document since the count started.
     *
     * @Then the PlayerHUD item cards added no document listeners
     */
    public function no_document_listeners_added(): void {
        $added = (int) $this->getSession()->evaluateScript('return window.phAddedListeners;');
        if ($added !== 0) {
            throw new \Exception("The PlayerHUD item cards added {$added} document listeners.");
        }
    }

    /**
     * Asserts that the PlayerHUD item details modal is visible in the DOM.
     *
     * Checks for either the filter modal (#phItemModalFilter) or the
     * sidebar/view modal (#phItemModalView / #ph-item-modal-view).
     *
     * @Then the PlayerHUD item details modal is visible
     */
    public function playerhud_item_details_modal_is_visible(): void {
        $this->spin(function () {
            $candidates = ['#phItemModalFilter', '#phItemModalView', '#ph-item-modal-view'];
            foreach ($candidates as $sel) {
                try {
                    $node = $this->find('css', $sel);
                    if ($node && $node->isVisible()) {
                        return true;
                    }
                } catch (\Exception $e) {
                    // Not found, try next selector.
                    continue;
                }
            }
            return false;
        });
    }

    /**
     * Asserts that the PlayerHUD item details modal is NOT visible.
     *
     * @Then the PlayerHUD item details modal is not visible
     */
    public function playerhud_item_details_modal_is_not_visible(): void {
        $candidates = ['#phItemModalFilter', '#phItemModalView', '#ph-item-modal-view'];
        foreach ($candidates as $sel) {
            try {
                $node = $this->find('css', $sel);
                if ($node && $node->isVisible()) {
                    throw new \Exception("PlayerHUD modal {$sel} is still visible but should not be.");
                }
            } catch (\Behat\Mink\Exception\ElementNotFoundException $e) {
                // Element not found means it is not visible — expected state.
                continue;
            }
        }
    }

    /**
     * Asserts that the given text appears inside the visible PlayerHUD modal.
     *
     * @param string $text Text to search for.
     * @Then I should see :text in the PlayerHUD modal
     */
    public function i_should_see_text_in_playerhud_modal(string $text): void {
        $candidates = ['#phItemModalFilter', '#phItemModalView', '#ph-item-modal-view'];
        foreach ($candidates as $sel) {
            try {
                $node = $this->find('css', $sel);
                if ($node && $node->isVisible() && str_contains($node->getText(), $text)) {
                    return;
                }
            } catch (\Exception $e) {
                // Element not found, try next selector.
                continue;
            }
        }
        throw new \Exception("Text '{$text}' not found in any visible PlayerHUD modal.");
    }

    /**
     * Asserts that the given text does NOT appear inside the visible PlayerHUD modal.
     *
     * @param string $text Text that must be absent.
     * @Then I should not see :text in the PlayerHUD modal
     */
    public function i_should_not_see_text_in_playerhud_modal(string $text): void {
        $candidates = ['#phItemModalFilter', '#phItemModalView', '#ph-item-modal-view'];
        foreach ($candidates as $sel) {
            try {
                $node = $this->find('css', $sel);
                if ($node && $node->isVisible() && str_contains($node->getText(), $text)) {
                    throw new \Exception("Text '{$text}' was found in PlayerHUD modal {$sel} but should not be.");
                }
            } catch (\Behat\Mink\Exception\ElementNotFoundException $e) {
                // Element not found means text is absent — expected state.
                continue;
            }
        }
    }

    /**
     * Closes the currently visible PlayerHUD modal by clicking its dismiss button.
     *
     * @When I close the PlayerHUD modal
     */
    public function i_close_the_playerhud_modal(): void {
        $candidates = [
            '#phItemModalFilter [data-bs-dismiss="modal"]',
            '#phItemModalView [data-bs-dismiss="modal"]',
            '#ph-item-modal-view [data-bs-dismiss="modal"]',
        ];
        foreach ($candidates as $sel) {
            try {
                $node = $this->find('css', $sel);
                if ($node && $node->isVisible()) {
                    $node->click();
                    $this->getSession()->wait(500);
                    return;
                }
            } catch (\Exception $e) {
                // Element not found, try next selector.
                continue;
            }
        }
        throw new \Exception("No visible PlayerHUD modal dismiss button found.");
    }

    /**
     * Asserts that only one PlayerHUD item details modal element exists in the DOM.
     *
     * Catches the "modal opened multiple times" regression: each extra call to
     * appendTo('body') or insertAdjacentHTML duplicates the element.
     *
     * @Then there is only one PlayerHUD modal in the DOM
     */
    public function there_is_only_one_playerhud_modal_in_dom(): void {
        $js = "return document.querySelectorAll(
            '#phItemModalFilter, #phItemModalView, #ph-item-modal-view'
        ).length;";
        $count = $this->getSession()->evaluateScript($js);
        if ((int) $count > 1) {
            throw new \Exception("Expected 1 PlayerHUD modal in DOM but found {$count}. Modal is being duplicated.");
        }
    }

    /**
     * Asserts that exactly one dialog is open, so two handlers of one button did not each open their own.
     *
     * @Then exactly one PlayerHUD confirmation dialog is open
     */
    public function exactly_one_confirmation_dialog_is_open(): void {
        $count = (int) $this->getSession()->evaluateScript("return document.querySelectorAll('.modal.show').length;");
        if ($count !== 1) {
            throw new \Exception("Expected exactly one open dialog but found {$count}.");
        }
    }

    /**
     * Asserts how many items the stash of the block sidebar shows, its +N badge left out.
     *
     * @param int $count Expected number of items.
     * @Then the PlayerHUD sidebar stash shows :count items
     */
    public function sidebar_stash_shows_items(int $count): void {
        $selector = '.block_playerhud_sidebar .ph-sidebar-stash > .ph-mini-item:not(.ph-stash-more)';
        $shown = (int) $this->getSession()->evaluateScript("return document.querySelectorAll('{$selector}').length;");
        if ($shown !== $count) {
            throw new \Exception("Expected {$count} items in the PlayerHUD sidebar stash but found {$shown}.");
        }
    }

    /**
     * Asserts how many items the open card of the +N badge lists.
     *
     * @param int $count Expected number of items.
     * @Then the card of the PlayerHUD extra items lists :count items
     */
    public function overflow_card_lists_items(int $count): void {
        $listed = (int) $this->getSession()->evaluateScript(
            "return document.querySelectorAll('#ph-overflow-card .ph-overflow-thumb').length;"
        );
        if ($listed !== $count) {
            throw new \Exception("Expected {$count} items in the card of the extra items but found {$listed}.");
        }
    }

    /**
     * Stores the current page URL for later comparison.
     *
     * @When I remember the current page URL
     */
    public function i_remember_current_page_url(): void {
        $this->pageurl = $this->getSession()->getCurrentUrl();
    }

    /** @var string|null Remembered URL for redirect detection. */
    protected ?string $pageurl = null;

    /**
     * Asserts that the current URL has not changed since it was remembered.
     *
     * @Then the page URL has not changed
     */
    public function the_page_url_has_not_changed(): void {
        if ($this->pageurl === null) {
            throw new \Exception("No URL was remembered. Use 'I remember the current page URL' first.");
        }
        $current = $this->getSession()->getCurrentUrl();
        if ($current !== $this->pageurl) {
            throw new \Exception("Page was redirected. Expected: {$this->pageurl} — Got: {$current}");
        }
    }

    /**
     * Waits for a PlayerHUD AJAX collect response (success indicator in DOM).
     *
     * Waits until the collect button disappears or changes state (disabled / replaced).
     *
     * @When I wait for the PlayerHUD AJAX collect to complete
     */
    public function i_wait_for_playerhud_ajax_collect(): void {
        // Phase 1: wait for the button to enter loading state (click handler ran).
        $this->spin(function () {
            $js = "return document.querySelector('.ph-action-collect') === null
                || document.querySelector('.ph-action-collect.disabled') !== null
                || document.querySelector('.ph-action-collect[aria-disabled]') !== null;";
            return (bool) $this->getSession()->evaluateScript($js);
        }, false, 5);

        // Phase 2: wait until loading state ends, meaning AJAX completed and UI updated.
        $this->spin(function () {
            $js = "return document.querySelector('.ph-action-collect') === null
                || (document.querySelector('.ph-action-collect.disabled') === null
                    && document.querySelector('.ph-action-collect[aria-disabled]') === null);";
            return (bool) $this->getSession()->evaluateScript($js);
        }, false, 15);
    }

    /**
     * Navigates to the student PlayerHUD dashboard (view.php) for a course.
     *
     * The mascot introduction popup is fired on this page, so this step is
     * needed to reach it.
     *
     * @param string $shortname Course shortname.
     * @When I open the PlayerHUD dashboard for course :shortname
     */
    public function i_open_the_playerhud_dashboard(string $shortname): void {
        global $DB, $CFG;

        $course   = $DB->get_record('course', ['shortname' => $shortname], '*', MUST_EXIST);
        $context  = context_course::instance($course->id);
        $instance = $DB->get_record(
            'block_instances',
            ['blockname' => 'playerhud', 'parentcontextid' => $context->id],
            '*',
            MUST_EXIST
        );

        $url = $CFG->wwwroot . '/blocks/playerhud/view.php?id=' . $course->id
            . '&instanceid=' . $instance->id;
        $this->getSession()->visit($url);
    }

    /**
     * Creates an always-completable, unclaimed quest and enables quests on the block,
     * so a reward is waiting to be claimed (which triggers the first-quest popup).
     *
     * @param string $shortname Course shortname.
     * @Given a claimable PlayerHUD quest exists in course :shortname
     */
    public function claimable_playerhud_quest_exists(string $shortname): void {
        global $DB;

        $course   = $DB->get_record('course', ['shortname' => $shortname], '*', MUST_EXIST);
        $context  = context_course::instance($course->id);
        $instance = $DB->get_record(
            'block_instances',
            ['blockname' => 'playerhud', 'parentcontextid' => $context->id],
            '*',
            MUST_EXIST
        );

        // The block is added fresh in the background, so a minimal config enabling
        // quests is enough for the sidebar to compute the claimable state.
        $config = new \stdClass();
        $config->enable_quests = 1;
        $DB->set_field(
            'block_instances',
            'configdata',
            base64_encode(serialize($config)),
            ['id' => $instance->id]
        );

        // TYPE_LEVEL (1) with requirement "1" is met by every player (everyone is level 1+).
        $DB->insert_record('block_playerhud_quests', (object) [
            'blockinstanceid'   => $instance->id,
            'name'              => 'Welcome Quest',
            'description'       => '',
            'type'              => 1,
            'requirement'       => '1',
            'req_itemid'        => 0,
            'reward_xp'         => 10,
            'reward_itemid'     => 0,
            'required_class_id' => '0',
            'image_todo'        => '📋',
            'image_done'        => '🏅',
            'enabled'           => 1,
            'timecreated'       => time(),
            'timemodified'      => time(),
        ]);
    }

    // Step definitions for the gamification wizard (block_playerhud_wizard.feature).

    /**
     * Opens the gamification wizard modal from the management panel and waits for it to
     * finish its fade-in transition.
     *
     * Retries the click itself inside the spin loop rather than clicking once and only waiting
     * afterwards: right after the page loads, block_playerhud/wizard's AMD init() may not have
     * finished attaching its own click listener yet, so a single immediate click can silently do
     * nothing — the modal would then never appear and the wait alone would time out.
     *
     * @When I open the PlayerHUD wizard
     */
    public function i_open_the_playerhud_wizard(): void {
        $this->spin(function () {
            $modal = $this->find('css', '#ph-wizard-modal');
            if ($modal && $modal->isVisible()) {
                return true;
            }
            // Checked (not just clicked unconditionally) on every retry: once the modal is
            // open, this same button sits behind it, and clicking it again would throw an
            // element-click-intercepted error instead of the spin loop ever seeing it settle.
            $btn = $this->find('css', '#ph-wizard-open-btn');
            if ($btn && $btn->isVisible()) {
                $btn->click();
            }

            return false;
        });
    }

    /**
     * Waits for the wizard modal to finish its close transition and for the page reload that
     * follows it to actually happen.
     *
     * Clicking "Close"/"Cancel" after a successful run sets contentChanged and closes the modal,
     * but window.location.reload() only fires ~300ms after the modal's own 'show' class is
     * removed (see onModalHidden() in wizard.js) — proceeding immediately (e.g. reopening the
     * wizard to check server-rendered post-reload state) can otherwise still land on the stale,
     * pre-reload page.
     *
     * @Given I wait for the PlayerHUD wizard to close and reload the page
     */
    public function i_wait_for_playerhud_wizard_reload(): void {
        $this->spin(function () {
            $modal = $this->find('css', '#ph-wizard-modal');
            $class = $modal ? (string) $modal->getAttribute('class') : '';

            return strpos($class, 'show') === false;
        });
        $this->getSession()->wait(1000);
    }

    /**
     * Waits for the wizard's live progress bar to finish and its success report to appear.
     *
     * A generous timeout accounts for a run driving several deterministic steps in sequence
     * (each its own AJAX round-trip), still well short of the AI-backed steps this feature
     * deliberately never exercises.
     *
     * @Then I should see the PlayerHUD wizard success report
     */
    public function i_should_see_the_playerhud_wizard_success_report(): void {
        $this->spin(function () {
            $node = $this->find('css', '#ph-wizard-progress-report');
            return $node && $node->isVisible();
        }, false, 30);
    }

    /**
     * Asserts every bulk-selection checkbox in the drops listing is checked.
     *
     * The master checkbox drives these purely in JavaScript, so the resulting state exists
     * only in the browser — no server-side assertion can observe it.
     *
     * @Then all PlayerHUD bulk checkboxes are checked
     */
    public function all_playerhud_bulk_checkboxes_are_checked(): void {
        $this->assert_bulk_checkboxes_state(true);
    }

    /**
     * Asserts every bulk-selection checkbox in the drops listing is cleared.
     *
     * @Then all PlayerHUD bulk checkboxes are unchecked
     */
    public function all_playerhud_bulk_checkboxes_are_unchecked(): void {
        $this->assert_bulk_checkboxes_state(false);
    }

    /**
     * Asserts every checkbox of the trade suggestions form is ticked.
     *
     * The "select / deselect all" button changes them in JavaScript, which only the checkbox state
     * shows: a CSS ":checked" selector would read the unchanged HTML attribute instead.
     *
     * @Then all PlayerHUD trade suggestions are checked
     */
    public function all_playerhud_trade_suggestions_are_checked(): void {
        $this->assert_bulk_checkboxes_state(true, 'input[type="checkbox"][name^="sug_"]');
    }

    /**
     * Asserts every checkbox of the trade suggestions form is cleared.
     *
     * @Then all PlayerHUD trade suggestions are unchecked
     */
    public function all_playerhud_trade_suggestions_are_unchecked(): void {
        $this->assert_bulk_checkboxes_state(false, 'input[type="checkbox"][name^="sug_"]');
    }

    /**
     * Shared assertion for the bulk-selection checkboxes' expected state.
     *
     * @param bool $expected Whether every row checkbox should be checked.
     * @param string $selector CSS selector of the checkboxes to check.
     * @throws \Exception If no checkbox is present or any one is in the wrong state.
     */
    protected function assert_bulk_checkboxes_state(bool $expected, string $selector = 'input[name="bulk_ids[]"]'): void {
        $this->spin(function () use ($expected, $selector) {
            $boxes = $this->getSession()->getPage()->findAll('css', $selector);
            if (empty($boxes)) {
                return false;
            }
            foreach ($boxes as $box) {
                if ($box->isChecked() !== $expected) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * Asserts that an image in the story player was served by pluginfile.php and actually loaded.
     *
     * Checks the browser's own load result (naturalWidth), so a broken file-serving path fails the
     * step even though the img tag and its src are in place.
     *
     * @param string $alt Text alternative of the image.
     * @Then the PlayerHUD story image :alt has loaded
     */
    public function playerhud_story_image_has_loaded(string $alt): void {
        $script = '(function(alt) {'
            . ' const img = Array.from(document.querySelectorAll("#ph-story-content img")).find(i => i.alt === alt);'
            . ' return !!img && img.complete && img.naturalWidth > 0 && img.src.indexOf("/pluginfile.php/") !== -1;'
            . '})(' . json_encode($alt) . ')';
        $this->spin(function () use ($script) {
            return (bool) $this->evaluate_script($script);
        });
    }

    /**
     * Records that a user has accepted the AI usage policy of the site, so the dialogue does not get in the way.
     *
     * @param string $username The username.
     * @Given the user :username has accepted the AI usage policy
     */
    public function user_has_accepted_the_ai_usage_policy(string $username): void {
        global $DB;

        $userid = (int) $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        if (!\block_playerhud\local\ai_policy::agreed($userid)) {
            \core_ai\manager::user_policy_accepted($userid, \context_system::instance()->id);
        }
    }
}
