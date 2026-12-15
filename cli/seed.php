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
 * Seed script for manual testing of block_playerhud.
 *
 * Creates a demo course in English with users, items, drops, quests, classes, story and trades.
 * Run with --reset to wipe and recreate everything.
 *
 * Usage:
 *   php blocks/playerhud/cli/seed.php --password=YourDevPassword
 *   php blocks/playerhud/cli/seed.php --password=YourDevPassword --reset
 *   php blocks/playerhud/cli/seed.php --password=YourDevPassword --force
 *
 * The --password flag is required and sets the login password for all demo
 * users created by this script (e.g. seed_en_teacher, seed_en_alice, …).
 * Use it to log in to the Moodle instance as one of those test accounts.
 * The script refuses to run on non-development sites unless --force is passed.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/lib/enrollib.php');
require_once($CFG->dirroot . '/user/lib.php');

// Suppress email sending in dev/test environments (no sendmail in Docker).
$CFG->noemailever = true;

[$options, $unrecognised] = cli_get_params(
    ['reset' => false, 'help' => false, 'password' => '', 'force' => false],
    ['h' => 'help', 'r' => 'reset', 'p' => 'password', 'f' => 'force']
);

if ($options['help']) {
    cli_writeln("Seed script for block_playerhud manual testing.\n");
    cli_writeln("Options:");
    cli_writeln("  --password=<pass>  Required. Password for all seed users.");
    cli_writeln("  --reset            Wipe the demo course and recreate everything from scratch.");
    cli_writeln("  --force            Skip the development-site guard (use on custom dev domains).");
    cli_writeln("  --help             Show this message.");
    exit(0);
}

// Refuse to run without an explicit password to avoid known-credential accounts in production.
if (empty($options['password'])) {
    cli_error("ERROR: --password=<pass> is required. Aborting to prevent known-credential accounts.");
}

// Guard: refuse to run if this looks like a production environment.
// Use --force to bypass when running on a custom development domain.
if (
    !$options['force'] && !empty($CFG->wwwroot)
    && !preg_match('/localhost|127\.0\.0\.1|\.local(:|\/|$)|\.test(:|\/|$)/i', $CFG->wwwroot)
) {
    cli_error(
        "ERROR: This script must not be run on a non-development site ({$CFG->wwwroot}).\n" .
        "If this is intentional, re-run with --force."
    );
}

/** @var string Shortname of the demo course created by this seed script. */
const SEED_COURSE_SHORTNAME = 'playerhud-demo';

/** @var string Username prefix for every account this script creates. */
const SEED_USER_PREFIX = 'seed_en_';

/** @var string Password for all seed users, supplied via --password flag. */
define('SEED_PASSWORD', $options['password']);

cli_writeln("=== block_playerhud seed ===\n");

// 1. Reset.
if ($options['reset']) {
    $existing = $DB->get_record('course', ['shortname' => SEED_COURSE_SHORTNAME]);
    if ($existing) {
        // Deleting the course cascades into every block's own instance_delete(), and some
        // third-party blocks (e.g. block_stash) call require_capability() from there —
        // that fails with no current user set, which is the CLI default.
        \core\session\manager::set_user(get_admin());
        cli_writeln("Removing existing demo course (id={$existing->id})...");
        delete_course($existing, false);
        cli_writeln("Course removed.\n");
    }
    // Remove seed users. Scoped to this script's own prefix — the Portuguese seed script
    // uses a different one, so running --reset here never touches its accounts.
    $seedusers = $DB->get_records_select(
        'user',
        $DB->sql_like('username', ':prefix') . ' AND deleted = 0',
        ['prefix' => $DB->sql_like_escape(SEED_USER_PREFIX) . '%']
    );
    foreach ($seedusers as $u) {
        delete_user($u);
    }
    cli_writeln("Seed users removed.\n");
}

// 2. Course.
$course = $DB->get_record('course', ['shortname' => SEED_COURSE_SHORTNAME]);
if ($course) {
    cli_writeln("Demo course already exists (id={$course->id}). Use --reset to recreate.\n");
} else {
    $coursedata = (object) [
        'fullname'    => 'PlayerHUD Demo',
        'shortname'   => SEED_COURSE_SHORTNAME,
        'summary'     => 'Course created automatically by the PlayerHUD seed script for manual testing.',
        'format'      => 'topics',
        'numsections' => 3,
        'visible'     => 1,
        'category'    => 1,
    ];
    $course = create_course($coursedata);
    cli_writeln("Course created: id={$course->id}");
}

$coursecontext = context_course::instance($course->id);

// 3. Users.

/**
 * Creates a user if it does not already exist.
 *
 * @param string $username Username.
 * @param string $firstname First name.
 * @param string $lastname Last name.
 * @param string $password Plaintext password.
 * @param array|null $existingusers Preloaded existing seed users keyed by username (from
 *        SELECT * WHERE username LIKE '<prefix>%'); avoids a get_record() per call when
 *        creating several users in a loop. Null falls back to a direct lookup.
 * @return stdClass User record.
 */
function seed_create_user(
    string $username,
    string $firstname,
    string $lastname,
    string $password,
    ?array $existingusers = null
): stdClass {
    global $DB, $CFG;

    $existing = $existingusers !== null
        ? ($existingusers[$username] ?? null)
        : $DB->get_record('user', ['username' => $username, 'deleted' => 0]);
    if ($existing) {
        return $existing;
    }

    $user = (object) [
        'auth'         => 'manual',
        'confirmed'    => 1,
        'policyagreed' => 1,
        'deleted'      => 0,
        'mnethostid'   => $CFG->mnet_localhost_id,
        'username'     => $username,
        'password'     => hash_internal_user_password($password),
        'firstname'    => $firstname,
        'lastname'     => $lastname,
        'email'        => $username . '@playerhud.test',
        'lang'         => 'en',
        'timezone'     => '99',
        'picture'      => 0,
        'timecreated'  => time(),
        'timemodified' => time(),
    ];

    $user->id = $DB->insert_record('user', $user);
    return $user;
}

/**
 * Generates a simple colour+initial PNG avatar and sets it as the user's profile picture, via
 * the same process_new_icon() API Moodle's own profile picture upload uses.
 *
 * Purely cosmetic: without this, every seed account renders as a plain grey initials circle in
 * screenshots, which is harder to tell apart at a glance in the training material.
 *
 * @param int $userid User ID.
 * @param string $initial Single letter to draw (only the first character is used).
 * @param string $hexcolor Background colour, e.g. '#e57373'.
 * @return void
 */
function seed_set_avatar(int $userid, string $initial, string $hexcolor): void {
    global $DB, $CFG;

    require_once($CFG->libdir . '/gdlib.php');

    $size = 256;
    $image = imagecreatetruecolor($size, $size);

    [$red, $green, $blue] = sscanf($hexcolor, '#%02x%02x%02x');
    $bg = imagecolorallocate($image, $red, $green, $blue);
    imagefill($image, 0, 0, $bg);

    $white = imagecolorallocate($image, 255, 255, 255);
    $font = $CFG->libdir . '/default.ttf';
    $fontsize = 120;
    $letter = strtoupper(substr($initial, 0, 1));

    $bbox = imagettfbbox($fontsize, 0, $font, $letter);
    $textwidth = abs($bbox[4] - $bbox[0]);
    $textheight = abs($bbox[5] - $bbox[1]);
    $x = (int) (($size - $textwidth) / 2);
    $y = (int) (($size + $textheight) / 2);
    imagettftext($image, $fontsize, 0, $x, $y, $white, $font, $letter);

    $tmpfile = $CFG->tempdir . '/seed_avatar_' . $userid . '.png';
    imagepng($image, $tmpfile);
    imagedestroy($image);

    $newpicture = (int) process_new_icon(context_user::instance($userid), 'user', 'icon', 0, $tmpfile);
    $DB->set_field('user', 'picture', $newpicture, ['id' => $userid]);

    unlink($tmpfile);
}

// Preloaded once so seed_create_user() below never re-queries per account.
$existingseedusers = [];
$preloadedseedusers = $DB->get_records_select(
    'user',
    $DB->sql_like('username', ':prefix') . ' AND deleted = 0',
    ['prefix' => $DB->sql_like_escape(SEED_USER_PREFIX) . '%']
);
foreach ($preloadedseedusers as $u) {
    $existingseedusers[$u->username] = $u;
}

$teacher = seed_create_user(SEED_USER_PREFIX . 'teacher', 'Dungeon', 'Master', SEED_PASSWORD, $existingseedusers);
$students = [];
$studentnames = [
    [SEED_USER_PREFIX . 'alice', 'Alice', 'Sword', '#e57373'],
    [SEED_USER_PREFIX . 'bob', 'Bob', 'Bow', '#64b5f6'],
    [SEED_USER_PREFIX . 'carol', 'Carol', 'Staff', '#ba68c8'],
    [SEED_USER_PREFIX . 'dave', 'Dave', 'Shield', '#81c784'],
    [SEED_USER_PREFIX . 'eve', 'Eve', 'Dagger', '#ffb74d'],
];
foreach ($studentnames as [$uname, $fname, $lname, $avatarcolor]) {
    $student = seed_create_user($uname, $fname, $lname, SEED_PASSWORD, $existingseedusers);
    if ((int) $student->picture === 0) {
        seed_set_avatar($student->id, $fname, $avatarcolor);
    }
    $students[] = $student;
}
if ((int) $teacher->picture === 0) {
    seed_set_avatar($teacher->id, $teacher->firstname, '#546e7a');
}
cli_writeln("Users created/found: 1 teacher + " . count($students) . " students.");

// 4. Enrolment.
$enrol = enrol_get_plugin('manual');
$instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual']);
if (!$instance) {
    $instanceid = $enrol->add_default_instance($course);
    $instance = $DB->get_record('enrol', ['id' => $instanceid]);
}

$teacherrole = $DB->get_record('role', ['shortname' => 'editingteacher'], '*', MUST_EXIST);
$studentrole = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);

$enrol->enrol_user($instance, $teacher->id, $teacherrole->id);
foreach ($students as $student) {
    $enrol->enrol_user($instance, $student->id, $studentrole->id);
}
cli_writeln("Enrolments completed.");

// 5. Block instance.
$blockinstance = $DB->get_record('block_instances', [
    'blockname'       => 'playerhud',
    'parentcontextid' => $coursecontext->id,
]);

if (!$blockinstance) {
    $config = (object) [
        'xp_per_level'         => 100,
        'max_levels'           => 10,
        'enable_rpg'           => 1,
        'enable_ranking'       => 1,
        'enable_items'         => 1,
        'enable_quests'        => 1,
        'enable_group_ranking' => 1,
        'help_content'         => ['text' => '', 'format' => FORMAT_HTML],
    ];

    $bi = (object) [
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
    ];

    $bi->id = $DB->insert_record('block_instances', $bi);
    context_block::instance($bi->id);
    $blockinstance = $bi;
    cli_writeln("PlayerHUD block created: id={$bi->id}");
} else {
    cli_writeln("PlayerHUD block already exists: id={$blockinstance->id}");
}

$instanceid = $blockinstance->id;

// 6. RPG Classes.
$now = time();

/**
 * Returns existing class or creates a new one.
 *
 * @param int $instanceid Block instance ID.
 * @param string $name Class name.
 * @param string $description Class description.
 * @param int $basehp Base HP value.
 * @param string[] $tiers Five evolution-stage emoji, from Tier 1 (no chapters completed) to
 *        Tier 5 (highest reputation evolution).
 * @return stdClass Class record.
 */
function seed_upsert_class(int $instanceid, string $name, string $description, int $basehp, array $tiers): stdClass {
    global $DB, $now;

    $existing = $DB->get_record('block_playerhud_classes', [
        'blockinstanceid' => $instanceid,
        'name'            => $name,
    ]);
    if ($existing) {
        return $existing;
    }

    $record = (object) [
        'blockinstanceid' => $instanceid,
        'name'            => $name,
        'description'     => $description,
        'base_hp'         => $basehp,
        'emoji_tier1'     => $tiers[0],
        'emoji_tier2'     => $tiers[1],
        'emoji_tier3'     => $tiers[2],
        'emoji_tier4'     => $tiers[3],
        'emoji_tier5'     => $tiers[4],
        'timecreated'     => $now,
        'timemodified'    => $now,
    ];
    $record->id = $DB->insert_record('block_playerhud_classes', $record);
    return $record;
}

$classwarrior = seed_upsert_class(
    $instanceid,
    'Warrior',
    'A specialist in close-range combat.',
    150,
    ['🥾', '⚔️', '🛡️', '🐉', '👑']
);
$classmage = seed_upsert_class(
    $instanceid,
    'Mage',
    'Master of the arcane arts.',
    80,
    ['✨', '📖', '🔮', '🌟', '🧙']
);
$classrogue = seed_upsert_class(
    $instanceid,
    'Rogue',
    'Swift and stealthy.',
    100,
    ['🗝️', '🏹', '🥷', '🌙', '🃏']
);
cli_writeln("RPG classes ready: Warrior, Mage, Rogue (with evolving portraits).");

// 7. Items.

/**
 * Returns existing item or creates a new one.
 *
 * @param int $instanceid Block instance ID.
 * @param string $name Item name.
 * @param int $xp XP value.
 * @param string $description Item description.
 * @param int $secret Whether item is secret.
 * @param string $image Emoji or image reference.
 * @return stdClass Item record.
 */
function seed_upsert_item(
    int $instanceid,
    string $name,
    int $xp,
    string $description = '',
    int $secret = 0,
    string $image = ''
): stdClass {
    global $DB, $now;

    $existing = $DB->get_record('block_playerhud_items', [
        'blockinstanceid' => $instanceid,
        'name'            => $name,
    ]);
    if ($existing) {
        return $existing;
    }

    $record = (object) [
        'blockinstanceid'   => $instanceid,
        'name'              => $name,
        'description'       => $description,
        'image'             => $image,
        'xp'                => $xp,
        'enabled'           => 1,
        'required_class_id' => '0',
        'secret'            => $secret,
        'tradable'          => 1,
        'timecreated'       => $now,
        'timemodified'      => $now,
    ];
    $record->id = $DB->insert_record('block_playerhud_items', $record);
    return $record;
}

$itemsword     = seed_upsert_item($instanceid, 'Wooden Sword', 30, 'A simple sword for beginners.', 0, '⚔️');
$itempotionhp  = seed_upsert_item($instanceid, 'Health Potion', 20, 'Restores vitality.', 0, '🧪');
$itemscroll    = seed_upsert_item($instanceid, 'Arcane Scroll', 50, 'Increases magical power.', 0, '📜');
$itemkey       = seed_upsert_item($instanceid, 'Bronze Key', 10, 'Opens common chests.', 0, '🗝️');
$itemgem       = seed_upsert_item($instanceid, 'Secret Gem', 100, 'A very rare item.', 1, '💎');
$itemnames = implode(', ', ['Wooden Sword', 'Health Potion', 'Arcane Scroll', 'Bronze Key', 'Secret Gem']);
cli_writeln("Items ready: " . $itemnames);

// 8. Drops.

/**
 * Creates a drop if none exists for the given item and location name.
 *
 * @param int $instanceid Block instance ID.
 * @param int $itemid Item ID.
 * @param string $location Location name.
 * @param int $maxusage Max collections (0 = infinite).
 * @param int $respawntime Cooldown in seconds.
 * @return stdClass Drop record.
 */
function seed_upsert_drop(
    int $instanceid,
    int $itemid,
    string $location,
    int $maxusage = 1,
    int $respawntime = 0
): stdClass {
    global $DB, $now;

    $existing = $DB->get_record('block_playerhud_drops', [
        'blockinstanceid' => $instanceid,
        'itemid'          => $itemid,
        'name'            => $location,
    ]);
    if ($existing) {
        return $existing;
    }

    $record = (object) [
        'blockinstanceid' => $instanceid,
        'itemid'          => $itemid,
        'name'            => $location,
        'maxusage'        => $maxusage,
        'respawntime'     => $respawntime,
        'code'            => \block_playerhud\utils::generate_drop_code($instanceid),
        'timecreated'     => $now,
        'timemodified'    => $now,
    ];
    $record->id = $DB->insert_record('block_playerhud_drops', $record);
    return $record;
}

$dropforest  = seed_upsert_drop($instanceid, $itemsword->id, 'Dark Forest', 5, 900);       // 15 min.
$droptavern  = seed_upsert_drop($instanceid, $itempotionhp->id, 'Harbor Tavern', 0, 3600); // 1 h.
$droplibrary = seed_upsert_drop($instanceid, $itemscroll->id, 'Royal Library', 3, 1800);   // 30 min.
$dropcave    = seed_upsert_drop($instanceid, $itemkey->id, 'Dwarf Cave', 10, 600);         // 10 min.
$dropsecret  = seed_upsert_drop($instanceid, $itemgem->id, "Dragon's Vault", 1, 0);        // Single collection.
cli_writeln("Drops ready: Dark Forest, Harbor Tavern, Royal Library, Dwarf Cave, Dragon's Vault.");

// 9. Quests.

/**
 * Creates a quest if one with the same name does not exist.
 *
 * @param int $instanceid Block instance ID.
 * @param string $name Quest name.
 * @param string $description Quest description.
 * @param int $type Quest type (1=level, 2=XP total, 3=unique items, 4=specific item, 7=trades).
 * @param string $requirement Requirement value.
 * @param int $reqitemid Required item ID.
 * @param int $rewardxp XP reward.
 * @param int $rewarditemid Item reward ID.
 * @return stdClass Quest record.
 */
function seed_upsert_quest(
    int $instanceid,
    string $name,
    string $description,
    int $type,
    string $requirement,
    int $reqitemid,
    int $rewardxp,
    int $rewarditemid = 0
): stdClass {
    global $DB, $now;

    $existing = $DB->get_record('block_playerhud_quests', [
        'blockinstanceid' => $instanceid,
        'name'            => $name,
    ]);
    if ($existing) {
        return $existing;
    }

    $record = (object) [
        'blockinstanceid'   => $instanceid,
        'name'              => $name,
        'description'       => $description,
        'type'              => $type,
        'requirement'       => $requirement,
        'req_itemid'        => $reqitemid,
        'reward_xp'         => $rewardxp,
        'reward_itemid'     => $rewarditemid,
        'required_class_id' => '0',
        'image_todo'        => '📋',
        'image_done'        => '🏅',
        'enabled'           => 1,
        'timecreated'       => $now,
        'timemodified'      => $now,
    ];
    $record->id = $DB->insert_record('block_playerhud_quests', $record);
    return $record;
}

// TYPE_UNIQUE_ITEMS=3: collected at least 1 distinct item.
seed_upsert_quest($instanceid, 'First Step', 'Collect any item for the first time.', 3, '1', 0, 25);
// TYPE_SPECIFIC_ITEM=4: collected 3 Health Potions.
seed_upsert_quest($instanceid, 'Potion Hunter', 'Collect 3 Health Potions.', 4, '3', $itempotionhp->id, 50);
// TYPE_SPECIFIC_ITEM=4: collected 1 Arcane Scroll; reward=Bronze Key.
seed_upsert_quest($instanceid, 'Scholar', 'Collect the Arcane Scroll.', 4, '1', $itemscroll->id, 75, $itemkey->id);
// TYPE_LEVEL=1: reached level 3.
seed_upsert_quest($instanceid, 'Level 3', 'Reach level 3.', 1, '3', 0, 30);
// TYPE_LEVEL=1: reached level 5.
seed_upsert_quest($instanceid, 'Level 5', 'Reach level 5.', 1, '5', 0, 60);
// TYPE_LEVEL=1: reached level 7.
seed_upsert_quest($instanceid, 'Level 7', 'Reach level 7.', 1, '7', 0, 100);
// TYPE_LEVEL=1: reached maximum level. Reward reduced from 160 to 80 to make room in the XP
// budget for the 2 new quests below, keeping the Economy Health panel at exactly 100%.
seed_upsert_quest($instanceid, 'Level 10', 'Reach the maximum level.', 1, '10', 0, 80);
// TYPE_XP_TOTAL=2: accumulated 150 XP in total.
seed_upsert_quest($instanceid, 'XP Collector', 'Accumulate 150 XP in total.', 2, '150', 0, 40);
// TYPE_TRADES=7: completed at least 1 trade at the NPC Shop.
seed_upsert_quest($instanceid, 'Trader', 'Complete at least 1 trade at the NPC Shop.', 7, '1', 0, 40);
cli_writeln("Quests ready: 9 quests created.");

// 10. Story (chapters, nodes, choices).

/**
 * Creates or returns an existing chapter.
 *
 * @param int $instanceid Block instance ID.
 * @param string $title Chapter title.
 * @param string $intro Intro text.
 * @param int $sortorder Sort order.
 * @return stdClass Chapter record.
 */
function seed_upsert_chapter(int $instanceid, string $title, string $intro, int $sortorder): stdClass {
    global $DB, $now;

    $existing = $DB->get_record('block_playerhud_chapters', [
        'blockinstanceid' => $instanceid,
        'title'           => $title,
    ]);
    if ($existing) {
        return $existing;
    }

    $record = (object) [
        'blockinstanceid' => $instanceid,
        'title'           => $title,
        'intro_text'      => $intro,
        'unlock_date'     => 0,
        'required_level'  => 0,
        'sortorder'       => $sortorder,
        'timecreated'     => $now,
        'timemodified'    => $now,
    ];
    $record->id = $DB->insert_record('block_playerhud_chapters', $record);
    return $record;
}

/**
 * Creates a story node.
 *
 * @param int $chapterid Chapter ID.
 * @param string $content Node content (HTML).
 * @param int $isstart Whether this is the starting node.
 * @return stdClass Node record.
 */
function seed_create_node(int $chapterid, string $content, int $isstart = 0): stdClass {
    global $DB, $now;

    $record = (object) [
        'chapterid' => $chapterid,
        'content'   => $content,
        'is_start'  => $isstart,
        'timecreated'  => $now,
        'timemodified' => $now,
    ];
    $record->id = $DB->insert_record('block_playerhud_story_nodes', $record);
    return $record;
}

/**
 * Creates a choice between nodes.
 *
 * @param int $nodeid Source node ID.
 * @param string $text Choice label.
 * @param int $nextnodeid Target node ID (0 = end).
 * @param int $karmadelta Karma change when selected.
 * @return stdClass Choice record.
 */
function seed_create_choice(int $nodeid, string $text, int $nextnodeid, int $karmadelta = 0): stdClass {
    global $DB, $now;

    $record = (object) [
        'nodeid'        => $nodeid,
        'text'          => $text,
        'next_nodeid'   => $nextnodeid,
        'req_class_id'  => 0,
        'req_karma_min' => 0,
        'karma_delta'   => $karmadelta,
        'set_class_id'  => 0,
        'cost_itemid'   => 0,
        'cost_item_qty' => 1,
        'timecreated'   => $now,
        'timemodified'  => $now,
    ];
    $record->id = $DB->insert_record('block_playerhud_choices', $record);
    return $record;
}

$chapterexists = $DB->record_exists('block_playerhud_chapters', [
    'blockinstanceid' => $instanceid,
    'title'           => 'The Arrival',
]);

if (!$chapterexists) {
    // Chapter 1.
    $ch1 = seed_upsert_chapter($instanceid, 'The Arrival', 'It all began on a stormy night.', 1);
    $n1a = seed_create_node($ch1->id, '<p>You wake up in an unfamiliar inn. Rain hammers against the window.</p>', 1);
    $n1b = seed_create_node($ch1->id, '<p>The innkeeper smiles as he sees you awake. "Good morning, adventurer!"</p>');
    $n1c = seed_create_node($ch1->id, '<p>You slip out quietly without settling your bill.</p>');
    seed_create_choice($n1a->id, 'Greet the innkeeper', $n1b->id, 5);
    seed_create_choice($n1a->id, 'Leave without paying', $n1c->id, -10);
    seed_create_choice($n1b->id, 'Head out on an adventure', 0, 0);
    seed_create_choice($n1c->id, 'Vanish into the shadows', 0, -5);

    // Chapter 2.
    $ch2 = seed_upsert_chapter($instanceid, 'The Dark Forest', 'A forest full of dangers and secrets.', 2);
    $n2a = seed_create_node($ch2->id, '<p>You enter the forest. The silence is unsettling.</p>', 1);
    $n2b = seed_create_node($ch2->id, '<p>You find a wounded wolf lying on the path.</p>');
    $n2c = seed_create_node($ch2->id, '<p>The wolf barks gratefully and disappears into the darkness.</p>');
    $n2d = seed_create_node($ch2->id, '<p>You ignore the wolf and press on.</p>');
    seed_create_choice($n2a->id, 'Investigate the noise', $n2b->id, 0);
    seed_create_choice($n2a->id, 'Ignore it and keep moving', $n2d->id, 0);
    seed_create_choice($n2b->id, 'Help the wolf', $n2c->id, 15);
    seed_create_choice($n2b->id, 'Step over it', $n2d->id, -15);
    seed_create_choice($n2c->id, 'Continue your journey', 0, 0);
    seed_create_choice($n2d->id, 'Continue your journey', 0, 0);

    cli_writeln("Story created: 2 chapters with nodes and choices.");
} else {
    cli_writeln("Story already exists, skipping.");
}

// 11. Trades.

/**
 * Creates a trade offer if it does not exist.
 *
 * @param int $instanceid Block instance ID.
 * @param string $name Trade name.
 * @param array $reqs Array of ['itemid' => int, 'qty' => int].
 * @param array $rewards Array of ['itemid' => int, 'qty' => int].
 * @return stdClass Trade record.
 */
function seed_upsert_trade(int $instanceid, string $name, array $reqs, array $rewards): stdClass {
    global $DB, $now;

    $existing = $DB->get_record('block_playerhud_trades', [
        'blockinstanceid' => $instanceid,
        'name'            => $name,
    ]);
    if ($existing) {
        return $existing;
    }

    $trade = (object) [
        'blockinstanceid' => $instanceid,
        'name'            => $name,
        'groupid'         => 0,
        'centralized'     => 1,
        'onetime'         => 0,
        'timecreated'     => $now,
        'timemodified'    => $now,
    ];
    $trade->id = $DB->insert_record('block_playerhud_trades', $trade);
    \block_playerhud\utils::assign_trade_code((int) $trade->id);

    foreach ($reqs as $req) {
        $DB->insert_record('block_playerhud_trade_reqs', (object) [
            'tradeid' => $trade->id,
            'itemid'  => $req['itemid'],
            'qty'     => $req['qty'],
        ]);
    }

    foreach ($rewards as $reward) {
        $DB->insert_record('block_playerhud_trade_rewards', (object) [
            'tradeid' => $trade->id,
            'itemid'  => $reward['itemid'],
            'qty'     => $reward['qty'],
        ]);
    }

    return $trade;
}

seed_upsert_trade(
    $instanceid,
    'Trade: Keys for Scroll',
    [['itemid' => $itemkey->id, 'qty' => 2]],
    [['itemid' => $itemscroll->id, 'qty' => 1]]
);
seed_upsert_trade(
    $instanceid,
    'Trade: Potions for Sword',
    [['itemid' => $itempotionhp->id, 'qty' => 3]],
    [['itemid' => $itemsword->id, 'qty' => 1]]
);
cli_writeln("Trades ready: 2 trades created.");

// 12. User game records.

/**
 * Creates a user XP record if one does not exist.
 *
 * @param int $instanceid Block instance ID.
 * @param int $userid User ID.
 * @param int $xp Current XP.
 * @param array|null $existinguserids Preloaded userids (as array keys) that already have a
 *        row, from a single get_fieldset_select() before the loop. Null falls back to a
 *        direct lookup.
 * @return void
 */
function seed_upsert_user_xp(int $instanceid, int $userid, int $xp, ?array $existinguserids = null): void {
    global $DB, $now;

    $exists = $existinguserids !== null
        ? isset($existinguserids[$userid])
        : $DB->record_exists('block_playerhud_user', ['blockinstanceid' => $instanceid, 'userid' => $userid]);
    if ($exists) {
        return;
    }

    $DB->insert_record('block_playerhud_user', (object) [
        'blockinstanceid'     => $instanceid,
        'userid'              => $userid,
        'currentxp'           => $xp,
        'enable_gamification' => 1,
        'ranking_visibility'  => 1,
        // Already told that classmates see them, so the ranking has people in it from the start.
        'milestones'          => \block_playerhud\game::MILESTONE_RANKING,
        'last_inventory_view' => 0,
        'last_shop_view'      => 0,
        'timecreated'         => $now,
        'timemodified'        => $now,
    ]);
}

/**
 * Creates RPG progress for a user if one does not exist.
 *
 * @param int $instanceid Block instance ID.
 * @param int $userid User ID.
 * @param int $classid RPG class ID.
 * @param int $karma Karma value.
 * @param array|null $existinguserids Preloaded userids (as array keys) that already have a
 *        row, from a single get_fieldset_select() before the loop. Null falls back to a
 *        direct lookup.
 * @return void
 */
function seed_upsert_rpg_progress(int $instanceid, int $userid, int $classid, int $karma, ?array $existinguserids = null): void {
    global $DB, $now;

    $exists = $existinguserids !== null
        ? isset($existinguserids[$userid])
        : $DB->record_exists('block_playerhud_rpg_progress', ['blockinstanceid' => $instanceid, 'userid' => $userid]);
    if ($exists) {
        return;
    }

    $DB->insert_record('block_playerhud_rpg_progress', (object) [
        'blockinstanceid'    => $instanceid,
        'userid'             => $userid,
        'classid'            => $classid,
        'karma'              => $karma,
        'current_nodes'      => null,
        'completed_chapters' => null,
        'timecreated'        => $now,
        'timemodified'       => $now,
    ]);
}

$classids = [
    $classwarrior->id,
    $classmage->id,
    $classrogue->id,
    $classwarrior->id,
    $classmage->id,
];
$karmas = [10, -5, 20, 0, -20];

// Preloaded once so the two upserts below never re-query per student.
$studentids = array_map(static fn(stdClass $s): int => (int) $s->id, $students);
[$sidinsql, $sidinparams] = $DB->get_in_or_equal($studentids, SQL_PARAMS_NAMED);
$sidinparams['instanceid'] = $instanceid;
$existingxpuserids = array_flip($DB->get_fieldset_select(
    'block_playerhud_user',
    'userid',
    "blockinstanceid = :instanceid AND userid $sidinsql",
    $sidinparams
));
$existingrpguserids = array_flip($DB->get_fieldset_select(
    'block_playerhud_rpg_progress',
    'userid',
    "blockinstanceid = :instanceid AND userid $sidinsql",
    $sidinparams
));

foreach ($students as $idx => $student) {
    // XP starts at 0 and is recalculated from real events after inventory/quests.
    seed_upsert_user_xp($instanceid, $student->id, 0, $existingxpuserids);
    seed_upsert_rpg_progress($instanceid, $student->id, $classids[$idx], $karmas[$idx], $existingrpguserids);
}
cli_writeln("Base user records created.");

// 13. Inventory.

/**
 * Adds an item to a user's inventory if not already present.
 *
 * @param int $userid User ID.
 * @param int $itemid Item ID.
 * @param int $dropid Drop source ID (0 for quest rewards).
 * @param string $source Source type: 'map' or 'quest'.
 * @return void
 */
function seed_give_item(int $userid, int $itemid, int $dropid, string $source = 'map'): void {
    global $DB, $now;

    if ($DB->record_exists('block_playerhud_inventory', ['userid' => $userid, 'itemid' => $itemid])) {
        return;
    }

    // A quest's item reward never pays the item's own XP (only reward_xp does); a map drop
    // pays it unless the drop is infinite (maxusage = 0).
    $xpawarded = 0;
    if ($source === 'map') {
        $item = $DB->get_record('block_playerhud_items', ['id' => $itemid], 'xp');
        $drop = $dropid > 0 ? $DB->get_record('block_playerhud_drops', ['id' => $dropid], 'maxusage') : null;
        if ($item && (!$drop || (int) $drop->maxusage > 0)) {
            $xpawarded = (int) $item->xp;
        }
    }

    // Set timecreated 2 hours in the past so no pre-seeded item starts in cooldown.
    $DB->insert_record('block_playerhud_inventory', (object) [
        'userid'      => $userid,
        'itemid'      => $itemid,
        'dropid'      => $dropid,
        'source'      => $source,
        'timecreated' => $now - 7200,
        'xpawarded'   => $xpawarded,
    ]);
}

// Alice: sword (30 XP, finite) + potion (0 XP, infinite drop) + key (10 XP, finite).
seed_give_item($students[0]->id, $itemsword->id, $dropforest->id);
seed_give_item($students[0]->id, $itempotionhp->id, $droptavern->id);
seed_give_item($students[0]->id, $itemkey->id, $dropcave->id);

// Bob: scroll (50 XP, finite).
seed_give_item($students[1]->id, $itemscroll->id, $droplibrary->id);

// Carol: sword (30 XP) + secret gem (100 XP), both finite.
seed_give_item($students[2]->id, $itemsword->id, $dropforest->id);
seed_give_item($students[2]->id, $itemgem->id, $dropsecret->id);

// Dave: potion (0 XP, infinite drop) + key (10 XP, finite).
seed_give_item($students[3]->id, $itempotionhp->id, $droptavern->id);
seed_give_item($students[3]->id, $itemkey->id, $dropcave->id);

// Eve: key (10 XP, finite).
seed_give_item($students[4]->id, $itemkey->id, $dropcave->id);

cli_writeln("Inventories created for all students.");

// 13b. Trade execution (demo for the TYPE_TRADES quest).

/**
 * Grants an extra copy of an item, bypassing seed_give_item()'s per-item dedupe guard.
 * Needed to stock up multiple copies of the same item (e.g. 2 keys for a trade cost).
 *
 * @param int $userid User ID.
 * @param int $itemid Item ID.
 * @param int $dropid Drop source ID.
 * @return void
 */
function seed_give_extra_item(int $userid, int $itemid, int $dropid): void {
    global $DB, $now;

    $xp = (int) $DB->get_field('block_playerhud_items', 'xp', ['id' => $itemid]);
    $DB->insert_record('block_playerhud_inventory', (object) [
        'userid'      => $userid,
        'itemid'      => $itemid,
        'dropid'      => $dropid,
        'source'      => 'map',
        'timecreated' => $now - 7200,
        'xpawarded'   => $xp,
    ]);
}

/**
 * Replicates trade_manager::execute_trade() (classes/trade_manager.php) without going through
 * its locking/transaction machinery, which is unnecessary for a single-threaded seed script.
 * Consumes the required items FIFO, grants the reward items (dropid=0, source='shop', no XP —
 * trade rewards never pay XP, mirroring the real implementation) and logs the transaction.
 *
 * @param int $userid User ID.
 * @param stdClass $trade Trade record.
 * @param array $reqs Array of ['itemid' => int, 'qty' => int], same shape passed to
 *        seed_upsert_trade().
 * @param array $rewards Array of ['itemid' => int, 'qty' => int].
 * @return void
 */
function seed_execute_trade(int $userid, stdClass $trade, array $reqs, array $rewards): void {
    global $DB, $now;

    if ($DB->record_exists('block_playerhud_trade_log', ['tradeid' => $trade->id, 'userid' => $userid])) {
        return;
    }

    if (!empty($reqs)) {
        // Load every requirement's owned copies in one query, grouped by itemid, instead of
        // one get_records() per requirement.
        $itemids = array_column($reqs, 'itemid');
        [$insql, $inparams] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED);
        $inparams['userid'] = $userid;
        $owned = $DB->get_records_select(
            'block_playerhud_inventory',
            "userid = :userid AND itemid $insql",
            $inparams,
            'timecreated ASC',
            'id, itemid'
        );

        $ownedbyitem = [];
        foreach ($owned as $row) {
            $ownedbyitem[$row->itemid][] = $row->id;
        }

        $idstoconsume = [];
        foreach ($reqs as $req) {
            $pool = $ownedbyitem[$req['itemid']] ?? [];
            $idstoconsume = array_merge($idstoconsume, array_slice($pool, 0, $req['qty']));
            $ownedbyitem[$req['itemid']] = array_slice($pool, $req['qty']);
        }

        if (!empty($idstoconsume)) {
            [$csql, $cparams] = $DB->get_in_or_equal($idstoconsume, SQL_PARAMS_NAMED, 'tc');
            $DB->set_field_select('block_playerhud_inventory', 'source', 'consumed', "id $csql", $cparams);
        }
    }

    foreach ($rewards as $reward) {
        for ($i = 0; $i < $reward['qty']; $i++) {
            $DB->insert_record('block_playerhud_inventory', (object) [
                'userid'      => $userid,
                'itemid'      => $reward['itemid'],
                'dropid'      => 0,
                'source'      => 'shop',
                'timecreated' => $now,
                'xpawarded'   => 0,
            ]);
        }
    }

    $DB->insert_record('block_playerhud_trade_log', (object) [
        'tradeid'     => $trade->id,
        'userid'      => $userid,
        'timecreated' => $now,
    ]);
}

// Dave needs a 2nd key to pay for the "Keys for Scroll" trade (cost: 2 keys).
seed_give_extra_item($students[3]->id, $itemkey->id, $dropcave->id);
$tradekeys = $DB->get_record('block_playerhud_trades', [
    'blockinstanceid' => $instanceid,
    'name'            => 'Trade: Keys for Scroll',
]);
if ($tradekeys) {
    seed_execute_trade(
        $students[3]->id,
        $tradekeys,
        [['itemid' => $itemkey->id, 'qty' => 2]],
        [['itemid' => $itemscroll->id, 'qty' => 1]]
    );
    cli_writeln("Dave completed the 'Keys for Scroll' trade.");
}

// 14. Quest completions.

/**
 * Logs a quest as claimed and adds the reward item to inventory if applicable.
 * Does not update currentxp directly — seed_recalc_xp_for_students handles that in bulk.
 *
 * @param int $instanceid Block instance ID.
 * @param stdClass $quest Quest record.
 * @param int $userid User ID.
 * @return void
 */
function seed_claim_quest(int $instanceid, stdClass $quest, int $userid): void {
    global $DB, $now;

    if ($DB->record_exists('block_playerhud_quest_log', ['questid' => $quest->id, 'userid' => $userid])) {
        return;
    }

    $DB->insert_record('block_playerhud_quest_log', (object) [
        'questid'     => $quest->id,
        'userid'      => $userid,
        'timecreated' => $now,
    ]);

    if ((int) $quest->reward_itemid > 0) {
        seed_give_item($userid, (int) $quest->reward_itemid, 0, 'quest');
    }
}

$questfirst   = $DB->get_record('block_playerhud_quests', [
    'blockinstanceid' => $instanceid,
    'name'            => 'First Step',
]);
$questscholar = $DB->get_record('block_playerhud_quests', [
    'blockinstanceid' => $instanceid,
    'name'            => 'Scholar',
]);
$questxptotal = $DB->get_record('block_playerhud_quests', [
    'blockinstanceid' => $instanceid,
    'name'            => 'XP Collector',
]);
$questtrades  = $DB->get_record('block_playerhud_quests', [
    'blockinstanceid' => $instanceid,
    'name'            => 'Trader',
]);

// Alice: First Step (+25 XP). Items(40) + quest(25) = 65 XP.
if ($questfirst) {
    seed_claim_quest($instanceid, $questfirst, $students[0]->id);
}

// Bob: First Step (+25) + Scholar (+75, reward=key). scroll(50)+q1(25)+q2(75) = 150 XP.
// Already meets the "XP Collector" target (150) but is left unclaimed on purpose, to show the
// "ready to claim" state on the quests screen.
if ($questfirst) {
    seed_claim_quest($instanceid, $questfirst, $students[1]->id);
}
if ($questscholar) {
    seed_claim_quest($instanceid, $questscholar, $students[1]->id);
}

// Carol: First Step (+25) + XP Collector (+40, already had 155 XP accumulated).
// sword(30)+gem(100)+quest(25)+quest(40) = 195 XP.
if ($questfirst) {
    seed_claim_quest($instanceid, $questfirst, $students[2]->id);
}
if ($questxptotal) {
    seed_claim_quest($instanceid, $questxptotal, $students[2]->id);
}

// Dave: Trader (+40, after trading keys for a scroll). key×2(20)+quest(40) = 60 XP.
if ($questtrades) {
    seed_claim_quest($instanceid, $questtrades, $students[3]->id);
}

// Eve: no quests. Eve=10 XP.

cli_writeln("Completed quests recorded.");

// 15. Recalculate XP from real events.

/**
 * Calculates total XP (finite-drop inventory plus claimed quest rewards) for several students
 * at once. Mirrors the rules in game::process_collection and quest::claim_reward.
 *
 * @param int $instanceid Block instance ID.
 * @param int[] $userids Student user IDs.
 * @return array XP total keyed by userid (0 for a student with no XP-earning activity yet).
 */
function seed_recalc_xp_for_students(int $instanceid, array $userids): array {
    global $DB;

    $totals = array_fill_keys($userids, 0);
    if (empty($userids)) {
        return $totals;
    }

    [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
    $inparams['instanceid'] = $instanceid;

    $itemrows = $DB->get_records_sql(
        "SELECT inv.userid, COALESCE(SUM(i.xp), 0) AS xp
           FROM {block_playerhud_inventory} inv
           JOIN {block_playerhud_items} i ON i.id = inv.itemid
           JOIN {block_playerhud_drops} d ON d.id = inv.dropid
          WHERE inv.userid $insql
            AND i.blockinstanceid = :instanceid
            AND d.maxusage > 0
       GROUP BY inv.userid",
        $inparams
    );
    foreach ($itemrows as $row) {
        $totals[(int) $row->userid] += (int) $row->xp;
    }

    $questrows = $DB->get_records_sql(
        "SELECT ql.userid, COALESCE(SUM(q.reward_xp), 0) AS xp
           FROM {block_playerhud_quest_log} ql
           JOIN {block_playerhud_quests} q ON q.id = ql.questid
          WHERE ql.userid $insql
            AND q.blockinstanceid = :instanceid
       GROUP BY ql.userid",
        $inparams
    );
    foreach ($questrows as $row) {
        $totals[(int) $row->userid] += (int) $row->xp;
    }

    return $totals;
}

$finalxp = seed_recalc_xp_for_students($instanceid, array_map(fn(stdClass $s): int => (int) $s->id, $students));
foreach ($students as $student) {
    $DB->set_field('block_playerhud_user', 'currentxp', $finalxp[$student->id], [
        'blockinstanceid' => $instanceid,
        'userid'          => $student->id,
    ]);
}

// Spread timemodified so the ranking shows a realistic history.
// Lower timemodified = higher rank on XP tie (ORDER BY currentxp DESC, timemodified ASC).
$timeoffsets = [
    $students[0]->id => 3 * DAYSECS, // Alice: 3 days ago.
    $students[1]->id => 4 * DAYSECS, // Bob: 4 days ago.
    $students[2]->id => 5 * DAYSECS, // Carol: 5 days ago.
    $students[3]->id => 2 * DAYSECS, // Dave: 2 days ago (ranks above Eve on tie).
    $students[4]->id => 1 * DAYSECS, // Eve: 1 day ago.
];
foreach ($timeoffsets as $userid => $offset) {
    $DB->set_field('block_playerhud_user', 'timemodified', time() - $offset, [
        'blockinstanceid' => $instanceid,
        'userid'          => $userid,
    ]);
}
cli_writeln("XP recalculated from real events.");

// 16. Activities (page + assignment with simulated completion).

require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->libdir . '/completionlib.php');

$DB->set_field('course', 'enablecompletion', 1, ['id' => $course->id]);
$course->enablecompletion = 1;

// The add_moduleinfo API requires a logged-in user context.
$origuser = $USER;
\core\session\manager::set_user(get_admin());

/**
 * Creates a course module if one with the same name does not already exist.
 *
 * @param stdClass $course Course record.
 * @param string $modulename Module type (e.g., 'page', 'assign').
 * @param array $extra Fields merged into the moduleinfo object.
 * @return stdClass|null Course module record, or null if unavailable.
 */
function seed_create_module(stdClass $course, string $modulename, array $extra): ?stdClass {
    global $DB;

    $moduleid = $DB->get_field('modules', 'id', ['name' => $modulename]);
    if (!$moduleid) {
        return null;
    }

    $existingcm = $DB->get_record_sql(
        "SELECT cm.* FROM {course_modules} cm
           JOIN {{$modulename}} m ON m.id = cm.instance
          WHERE cm.course = :course AND m.name = :name",
        ['course' => $course->id, 'name' => $extra['name']],
        IGNORE_MULTIPLE
    );
    if ($existingcm) {
        $cm = get_coursemodule_from_id($modulename, $existingcm->id);
        return $cm ?: null;
    }

    $moduleinfo = (object) array_merge([
        'modulename'         => $modulename,
        'module'             => $moduleid,
        'course'             => $course->id,
        'section'            => 1,
        'visible'            => 1,
        'intro'              => '',
        'introformat'        => FORMAT_HTML,
        'cmidnumber'         => '',
        'completion'         => COMPLETION_TRACKING_MANUAL,
        'completionview'     => 0,
        'completionexpected' => 0,
    ], $extra);

    $moduleinfo = add_moduleinfo($moduleinfo, $course, null);
    return get_coursemodule_from_id($modulename, $moduleinfo->coursemodule);
}

// Section 1 — Card (default): full interactive card with button.
$cmpage = seed_create_module($course, 'page', [
    'name'          => 'Reading: The Kingdom\'s History',
    'intro'         => 'Collect your reward for reading this page.',
    'content'       => '<p>Once upon a time there was a kingdom where adventurers earned XP'
        . ' by exploring the world.</p>'
        . '[PLAYERHUD_DROP code=' . $droplibrary->code . ']',
    'contentformat' => FORMAT_HTML,
    'section'       => 1,
    'display'       => 5,
]);

// Section 1 — Image: floating clickable icon only.
$cmpageforest = seed_create_module($course, 'page', [
    'name'          => 'Exploration: The Dark Forest',
    'intro'         => 'A hidden reward awaits inside the forest.',
    'content'       => '<p>The forest hides ancient secrets. Those brave enough to enter'
        . ' may find something useful.</p>'
        . '[PLAYERHUD_DROP code=' . $dropforest->code . ' mode=image]',
    'contentformat' => FORMAT_HTML,
    'section'       => 1,
    'display'       => 5,
]);

// Section 2 — Text: inline text link, minimal footprint.
$cmpagetavern = seed_create_module($course, 'page', [
    'name'          => 'Rest: The Harbor Tavern',
    'intro'         => 'Rest and recover — something awaits you here.',
    'content'       => '<p>A warm fire, a cold drink, and a friendly innkeeper.'
        . ' Rest here to recover your strength.</p>'
        . '[PLAYERHUD_DROP code=' . $droptavern->code . ' mode=text]',
    'contentformat' => FORMAT_HTML,
    'section'       => 2,
    'display'       => 5,
]);

// Section 2 — Card: full interactive card with button.
$cmassign = seed_create_module($course, 'assign', [
    'name'                                => 'Assignment: Adventure Report',
    'intro'                               => '[PLAYERHUD_DROP code=' . $dropcave->code . ']',
    'section'                             => 2,
    'assignsubmission_onlinetext_enabled' => 1,
    'assignsubmission_file_enabled'       => 0,
    'assignfeedback_comments_enabled'     => 1,
    'submissiondrafts'                    => 0,
    'requiresubmissionstatement'          => 0,
    'sendnotifications'                   => 0,
    'sendlatenotifications'               => 0,
    'duedate'                             => 0,
    'cutoffdate'                          => 0,
    'gradingduedate'                      => 0,
    'allowsubmissionsfromdate'            => 0,
    'grade'                               => 100,
    'teamsubmission'                      => 0,
    'requireallteammemberssubmit'         => 0,
    'blindmarking'                        => 0,
    'attemptreopenmethod'                 => 'none',
    'maxattempts'                         => -1,
    'markingworkflow'                     => 0,
    'markingallocation'                   => 0,
]);

// Section 3 — Card: secret item renders as mystery until collected.
$cmassignsecret = seed_create_module($course, 'assign', [
    'name'                                => 'Challenge: Dragon\'s Vault',
    'intro'                               => '[PLAYERHUD_DROP code=' . $dropsecret->code . ']',
    'section'                             => 3,
    'assignsubmission_onlinetext_enabled' => 1,
    'assignsubmission_file_enabled'       => 0,
    'assignfeedback_comments_enabled'     => 1,
    'submissiondrafts'                    => 0,
    'requiresubmissionstatement'          => 0,
    'sendnotifications'                   => 0,
    'sendlatenotifications'               => 0,
    'duedate'                             => 0,
    'cutoffdate'                          => 0,
    'gradingduedate'                      => 0,
    'allowsubmissionsfromdate'            => 0,
    'grade'                               => 100,
    'teamsubmission'                      => 0,
    'requireallteammemberssubmit'         => 0,
    'blindmarking'                        => 0,
    'attemptreopenmethod'                 => 'none',
    'maxattempts'                         => -1,
    'markingworkflow'                     => 0,
    'markingallocation'                   => 0,
]);

\core\session\manager::set_user($origuser);

$completion = new completion_info($course);

if ($cmpage) {
    // Alice, Bob, Carol completed the reading.
    foreach ([$students[0], $students[1], $students[2]] as $s) {
        $completion->update_state($cmpage, COMPLETION_COMPLETE, $s->id);
    }
    cli_writeln("Activity 'Reading' created — Alice, Bob, Carol marked as complete.");
} else {
    cli_writeln("Module 'page' unavailable — reading activity skipped.");
}

if ($cmpageforest) {
    // Carol and Dave explored the forest.
    foreach ([$students[2], $students[3]] as $s) {
        $completion->update_state($cmpageforest, COMPLETION_COMPLETE, $s->id);
    }
    cli_writeln("Activity 'Dark Forest' created — Carol and Dave marked as complete.");
} else {
    cli_writeln("Module 'page' unavailable — forest activity skipped.");
}

if ($cmpagetavern) {
    // Alice, Dave and Eve rested at the tavern.
    foreach ([$students[0], $students[3], $students[4]] as $s) {
        $completion->update_state($cmpagetavern, COMPLETION_COMPLETE, $s->id);
    }
    cli_writeln("Activity 'Harbor Tavern' created — Alice, Dave and Eve marked as complete.");
} else {
    cli_writeln("Module 'page' unavailable — tavern activity skipped.");
}

if ($cmassign) {
    // Bob and Carol completed the assignment.
    foreach ([$students[1], $students[2]] as $s) {
        $completion->update_state($cmassign, COMPLETION_COMPLETE, $s->id);
    }
    cli_writeln("Activity 'Adventure Report' created — Bob and Carol marked as complete.");
} else {
    cli_writeln("Module 'assign' unavailable — assignment activity skipped.");
}

if ($cmassignsecret) {
    // Carol completed the secret challenge.
    $completion->update_state($cmassignsecret, COMPLETION_COMPLETE, $students[2]->id);
    cli_writeln("Activity 'Dragon\'s Vault' created — Carol marked as complete.");
} else {
    cli_writeln("Module 'assign' unavailable — secret challenge activity skipped.");
}

// 16b. Late Penalty integration (demo for the "Deadline Extension" item power).
//
// Only the "before" state is seeded here: Eve's real late submission, graded, with a real
// penalty applied by local_latepenalty's own event observer. Redeeming the item to waive the
// penalty happens live, as Eve, during the actual screenshot session — that shows a genuine
// before/after grade change instead of a pre-baked one.
if ($cmassign && class_exists('\local_latepenalty\recalculator')) {
    $eve = $students[4];
    $duedate = time() - (3 * DAYSECS);

    $DB->set_field('assign', 'duedate', $duedate, ['id' => $cmassign->instance]);

    // Upsert, never skip-if-exists: a stale rule can already sit here for this cmid, left behind
    // by an unrelated course module deleted in the past — local_latepenalty does not clean up
    // local_latepenalty_rules on course/module deletion, and course_modules.id is a site-wide
    // sequence, so an old disabled rule can silently "occupy" a freshly created cmid.
    $rulerecord = (object) [
        'cmid'               => $cmassign->id,
        'enabled'            => 1,
        'daily_penalty'      => 5.00,
        'max_penalty'        => 30.00,
        'recalc_on_deadline' => 1,
        'recalc_on_rate'     => 1,
        'last_deadline'      => $duedate,
    ];
    $existingrule = $DB->get_record('local_latepenalty_rules', ['cmid' => $cmassign->id]);
    if ($existingrule) {
        $rulerecord->id = $existingrule->id;
        $DB->update_record('local_latepenalty_rules', $rulerecord);
    } else {
        $DB->insert_record('local_latepenalty_rules', $rulerecord);
    }

    if (!$DB->record_exists('assign_submission', ['assignment' => $cmassign->instance, 'userid' => $eve->id])) {
        // Submitted 2 days after the due date.
        $DB->insert_record('assign_submission', (object) [
            'assignment'    => $cmassign->instance,
            'userid'        => $eve->id,
            'timecreated'   => $duedate + (2 * DAYSECS),
            'timemodified'  => $duedate + (2 * DAYSECS),
            'status'        => 'submitted',
            'groupid'       => 0,
            'attemptnumber' => 0,
            'latest'        => 1,
        ]);
    }

    require_once($CFG->libdir . '/gradelib.php');
    // Full marks before grading — local_latepenalty's own observer applies the real percentage
    // penalty in reaction to this grade_update() call, exactly like a teacher grading the
    // submission through the normal assign UI would trigger it. Safe to call on every run
    // (idempotent): it always (re)writes the same rawgrade to the gradebook's own grade_grades,
    // which is not the same table as mod_assign's assign_grades.
    grade_update(
        'mod/assign',
        $course->id,
        'mod',
        'assign',
        $cmassign->instance,
        0,
        (object) ['userid' => $eve->id, 'rawgrade' => 100]
    );

    $itemextension = seed_upsert_item(
        $instanceid,
        'Deadline Extension',
        0,
        'Postpones the deadline of the Adventure Report assignment and waives the late penalty.',
        0,
        '⏳'
    );
    $DB->set_field('block_playerhud_items', 'action_type', 'deadline_extension', ['id' => $itemextension->id]);
    $DB->set_field(
        'block_playerhud_items',
        'action_value',
        json_encode(['days' => 2, 'cmid' => $cmassign->id]),
        ['id' => $itemextension->id]
    );

    $dropextension = seed_upsert_drop($instanceid, $itemextension->id, "Headmaster's Reward", 1, 0);
    seed_give_item($eve->id, $itemextension->id, $dropextension->id);

    cli_writeln("Late Penalty configured — Eve submitted the 'Adventure Report' late and received");
    cli_writeln("the 'Deadline Extension' item to redeem during the screenshot session.");
} else if ($cmassign) {
    cli_writeln("local_latepenalty is not installed — Deadline Extension integration skipped.");
}

// 16c. PlayerGroup integration (demo for group ranking + HUD header group badge).
if (class_exists('\mod_playergroup\api\group_info')) {
    require_once($CFG->dirroot . '/group/lib.php');

    \core\session\manager::set_user(get_admin());
    $cmplayergroup = seed_create_module($course, 'playergroup', [
        'name'               => 'Squad Formation',
        'intro'              => 'Form your squad to show up on the group ranking.',
        'section'            => 1,
        'groupingmode'       => 'new',
        'groupingname'       => 'Squads',
        'minmembers'         => 2,
        'maxmembers'         => 5,
        'canleave'           => 1,
        'deleteemptygroups'  => 1,
        'deletegroups'       => 0,
        'grade'              => 0,
    ]);
    \core\session\manager::set_user($origuser);

    if ($cmplayergroup && !$DB->record_exists('groups', ['courseid' => $course->id, 'name' => 'Squad Alpha'])) {
        $squadmembers = [$students[0], $students[1], $students[2]]; // Alice, Bob, Carol.

        $groupid = groups_create_group((object) [
            'courseid'    => $course->id,
            'name'        => 'Squad Alpha',
            'description' => '',
        ]);

        $playergroupinstance = $DB->get_record('playergroup', ['id' => $cmplayergroup->instance], '*', MUST_EXIST);
        if (!empty($playergroupinstance->groupingid)) {
            groups_assign_grouping($playergroupinstance->groupingid, $groupid);
        }

        foreach ($squadmembers as $member) {
            groups_add_member($groupid, $member->id);
        }

        $DB->insert_record('playergroup_meta', (object) [
            'groupid'       => $groupid,
            'playergroupid' => $cmplayergroup->instance,
            'creatorid'     => $squadmembers[0]->id,
            'badge'         => '🛡️',
            'privacy'       => 0,
            'password'      => '',
            'timecreated'   => $now,
            'timemodified'  => $now,
        ]);

        cli_writeln("Squad Alpha created — Alice, Bob and Carol grouped (Dave and Eve stay ungrouped).");
    }
} else {
    cli_writeln("mod_playergroup is not installed — group ranking integration skipped.");
}

// 16d. PlayerWords, PlayerCross and PlayerPuzzle integrations (demo for the External Item API).
//
// All three activities are optional integrations that spend and grant PlayerHUD items. Every item
// created here is worth 0 XP on purpose: the Economy Health panel also adds the XP that external
// activities can grant (through their playerhud_grant_potential callback), so an item with XP
// would move the demo away from the 100% the ranking table in the docs is built on. Only the
// starter stock is seeded; the rounds, matches and win grants happen live during the session, so
// the audit log shows genuine consumption and grants attributed to each activity.
/**
 * Grants the starter stock of an item through the block's own External Item API, once.
 *
 * The ledger row tagged 'seed' marks an item as already stocked, so running the script
 * again never refills what the students have spent in the meantime.
 *
 * @param int $instanceid Block instance ID.
 * @param stdClass $item Item record.
 * @param stdClass[] $students Students to stock.
 * @param int $qty Units granted to each student.
 * @return void
 */
function seed_stock_item(int $instanceid, stdClass $item, array $students, int $qty): void {
    global $DB;

    if ($DB->record_exists('block_playerhud_stack_log', ['itemid' => $item->id, 'source' => 'seed'])) {
        return;
    }
    foreach ($students as $student) {
        \block_playerhud\local\external_items::grant(
            $instanceid,
            (int) $item->id,
            (int) $student->id,
            $qty,
            'seed',
            true
        );
    }
}

$wordsinstalled = $DB->record_exists('modules', ['name' => 'playerwords']);
$crossinstalled = $DB->record_exists('modules', ['name' => 'playercross']);
$puzzleinstalled = $DB->record_exists('modules', ['name' => 'playerpuzzle']);

if ($wordsinstalled || $crossinstalled || $puzzleinstalled) {
    \core\session\manager::set_user(get_admin());

    if ($wordsinstalled || $crossinstalled) {
        $itemwordkey = seed_upsert_item($instanceid, 'Word Key', 0, 'Spent to start a round.', 0, '🔑');
        $itemwordhint = seed_upsert_item($instanceid, 'Extra Hint', 0, 'Reveals a word\'s hidden hint.', 0, '💡');
        $itemwordmedal = seed_upsert_item($instanceid, 'Words Medal', 0, 'Awarded to whoever wins a round.', 0, '🏅');
        seed_stock_item($instanceid, $itemwordkey, $students, 6);
        seed_stock_item($instanceid, $itemwordhint, $students, 4);
        cli_writeln("Items ready: Word Key, Extra Hint, Words Medal (0 XP, starter stock granted).");
    }

    if ($wordsinstalled) {
        require_once($CFG->dirroot . '/mod/playerwords/lib.php');

        $cmwords = seed_create_module($course, 'playerwords', [
            'name'                => 'Word Quest',
            'intro'               => 'Spend a Word Key to play and earn medals.',
            'section'             => 2,
            'completion'          => COMPLETION_TRACKING_NONE,
            'source_manual'       => 1,
            'source_glossary'     => 0,
            'glossaryid'          => 0,
            'wordmode'            => PLAYERWORDS_WORDMODE_RANDOM,
            'max_attempts'        => 6,
            'min_length'          => 4,
            'max_length'          => 6,
            'timer_minutes'       => 0,
            'show_ranking'        => 1,
            'rankingscoringmode'  => PLAYERWORDS_SCORING_BINARY,
            'max_rounds'          => 4,
            'cooldown_amount'     => 1,
            'cooldown_unit'       => 'hours',
            'hud_round_cost_item' => $itemwordkey->id,
            'hud_round_cost_qty'  => 1,
            'hud_hint_cost_item'  => $itemwordhint->id,
            'hud_hint_cost_qty'   => 1,
            'hud_win_grant_item'  => $itemwordmedal->id,
            'hud_win_grant_qty'   => 1,
            'grade'               => 100,
            'grademethod'         => PLAYERWORDS_GRADE_FIRST,
            'gradescoringmode'    => PLAYERWORDS_SCORING_BINARY,
        ]);

        if ($cmwords && !$DB->record_exists('playerwords_words', ['playerwordsid' => $cmwords->instance])) {
            $wordlist = [
                ['Sword', 'A weapon with a long blade.'],
                ['Armor', 'Protective gear worn in battle.'],
                ['Quest', 'A mission with a reward.'],
                ['Dragon', 'Legendary creature that breathes fire.'],
                ['Magic', 'A supernatural force.'],
                ['Wizard', 'A spellcaster with a pointed hat.'],
                ['Potion', 'A drink with magical effects.'],
                ['Castle', 'A fortified home of a king.'],
            ];
            foreach ($wordlist as [$word, $clue]) {
                \mod_playerwords\local\words_repository::add_manual_word(
                    (int) $cmwords->instance,
                    (int) $teacher->id,
                    $word,
                    $clue
                );
            }
            cli_writeln(
                "Activity 'Word Quest' created: " . count($wordlist)
                . " words, round cost, hint cost and win grant."
            );
        }
    } else {
        cli_writeln("mod_playerwords is not installed — word activity skipped.");
    }

    if ($crossinstalled) {
        require_once($CFG->dirroot . '/mod/playercross/lib.php');

        $cmcross = seed_create_module($course, 'playercross', [
            'name'                     => 'Dungeon Crossword',
            'intro'                    => 'Solve the terms to reveal the mystery phrase.',
            'section'                  => 3,
            'completion'               => COMPLETION_TRACKING_NONE,
            'source_manual'            => 1,
            'source_glossary'          => 0,
            'glossaryid'               => 0,
            'min_length'               => 3,
            'max_length'               => 15,
            'theme_min_length'         => 6,
            'theme_max_length'         => 0,
            'num_terms'                => 5,
            'reveal_uncovered_slots'   => 1,
            'win_condition'            => PLAYERCROSS_WINCONDITION_BOTH,
            'max_attempts_per_term'    => 3,
            'max_attempts_final_guess' => 3,
            'timer_minutes'            => 0,
            'show_ranking'             => 1,
            'wordmode'                 => PLAYERCROSS_WORDMODE_RANDOM,
            'max_rounds'               => 3,
            'hints_enabled'            => 1,
            'max_hints_per_round'      => 0,
            'cooldown_amount'          => 1,
            'cooldown_unit'            => 'hours',
            'grade'                    => 100,
            'grademethod'              => PLAYERCROSS_GRADE_HIGHEST,
            'gradescoringmode'         => PLAYERCROSS_SCORING_BINARY,
            'rankingscoringmode'       => PLAYERCROSS_SCORING_BINARY,
            'hud_round_cost_item'      => $itemwordkey->id,
            'hud_round_cost_qty'       => 1,
            'hud_hint_cost_item'       => $itemwordhint->id,
            'hud_hint_cost_qty'        => 1,
            'hud_win_reward_item'      => $itemwordmedal->id,
            'hud_win_reward_qty'       => 1,
        ]);

        if ($cmcross && !$DB->record_exists('playercross_words', ['playercrossid' => $cmcross->instance])) {
            // Each clue doubles as the mystery phrase when its word is drawn as the round's theme.
            $crosslist = [
                ['Dragon', 'The fire-breathing guardian of the vault'],
                ['Knight', 'A mounted warrior sworn to protect the realm'],
                ['Castle', 'The fortress where the king holds court'],
                ['Shield', 'Raised to block the incoming blow'],
                ['Potion', 'A brewed drink that restores vitality'],
                ['Wizard', 'Master of spells and ancient scrolls'],
                ['Dungeon', 'The dark cellar beneath the tower'],
                ['Treasure', 'Gold and gems hidden away for the brave'],
                ['Banner', 'A flag carried high at the head of the army'],
            ];
            foreach ($crosslist as [$word, $clue]) {
                \mod_playercross\local\words_repository::add_manual_word(
                    (int) $cmcross->instance,
                    (int) $teacher->id,
                    $word,
                    $clue
                );
            }
            cli_writeln(
                "Activity 'Dungeon Crossword' created: " . count($crosslist)
                . " words, round cost, hint cost and win reward."
            );
        }
    } else {
        cli_writeln("mod_playercross is not installed — crossword activity skipped.");
    }

    if ($puzzleinstalled) {
        // The PlayerCoin item is what a student converts into PuzzleCoin; reuse the one the
        // block's own "create PlayerCoin" action would have made, if the course already has it.
        $itemcoin = $DB->get_record('block_playerhud_items', [
            'blockinstanceid' => $instanceid,
            'action_type'     => 'playercoin',
        ]);
        if (!$itemcoin) {
            $itemcoin = seed_upsert_item(
                $instanceid,
                'PlayerCoin',
                0,
                'PlayerCoin is the official game currency. Collect them and use them to purchase items in the Shop.',
                0,
                '🪙'
            );
            $DB->set_field('block_playerhud_items', 'action_type', 'playercoin', ['id' => $itemcoin->id]);
        }
        $itemretry = seed_upsert_item(
            $instanceid,
            'Retry Token',
            0,
            'Spent to try the arena again after a defeat.',
            0,
            '🎟️'
        );
        $itemtrophy = seed_upsert_item($instanceid, 'Victory Trophy', 0, 'Awarded for every victory in the arena.', 0, '🏆');
        seed_stock_item($instanceid, $itemcoin, $students, 30);
        seed_stock_item($instanceid, $itemretry, $students, 3);
        cli_writeln("Items ready: PlayerCoin, Retry Token, Victory Trophy (0 XP, starter stock granted).");

        // The question bank is not seeded, so the minimum-questions rule is switched off: the
        // match is playable straight away and the item costs can be tried out.
        seed_create_module($course, 'playerpuzzle', [
            'name'                => 'Puzzle Arena',
            'intro'               => 'Swap pieces to fight the boss. Convert PlayerCoins to PuzzleCoin.',
            'section'             => 3,
            'completion'          => COMPLETION_TRACKING_NONE,
            'gamemode'            => 'campaign',
            'maxlevels'           => 3,
            'basestudenthp'       => 100,
            'basebosshp'          => 100,
            'bossdamage'          => 10,
            'coingain'            => 15,
            'maxattempts'         => 5,
            'maxcampaigns'        => 0,
            'minquestions'        => 0,
            'considererrors'      => 0,
            'show_ranking'        => 1,
            'hints_enabled'       => 1,
            'grade'               => 100,
            'hud_coin_item'       => $itemcoin->id,
            'hud_retry_cost_item' => $itemretry->id,
            'hud_retry_cost_qty'  => 1,
            'hud_win_grant_item'  => $itemtrophy->id,
            'hud_win_grant_qty'   => 1,
        ]);
        cli_writeln("Activity 'Puzzle Arena' created: PlayerCoin conversion, retry cost and win grant.");
    } else {
        cli_writeln("mod_playerpuzzle is not installed — match-3 activity skipped.");
    }

    \core\session\manager::set_user($origuser);
}

// 17. Summary.

$wwwroot   = $CFG->wwwroot;
$courseurl = "{$wwwroot}/course/view.php?id={$course->id}";

cli_writeln("\n" . str_repeat('=', 60));
cli_writeln("SEED COMPLETE");
cli_writeln(str_repeat('=', 60));
cli_writeln("Course:   {$courseurl}");
cli_writeln("Block ID: {$instanceid}");
cli_writeln("");
cli_writeln("USERS (password: " . SEED_PASSWORD . ")");
cli_writeln(str_pad("Username", 20) . str_pad("Name", 20) . "XP");
cli_writeln(str_repeat('-', 55));
cli_writeln(str_pad($teacher->username, 20) . str_pad($teacher->firstname . ' ' . $teacher->lastname, 20) . "Teacher");
foreach ($students as $s) {
    $xp = $finalxp[$s->id];
    cli_writeln(str_pad($s->username, 20) . str_pad($s->firstname . ' ' . $s->lastname, 20) . "{$xp} XP");
}
cli_writeln(str_repeat('=', 60));
cli_writeln("To recreate from scratch: php blocks/playerhud/cli/seed.php --reset");
