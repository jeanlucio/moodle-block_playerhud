# Changelog — block_playerhud

All notable changes to this plugin are documented here.
Format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

---

## [v1.19.0] — 2026-12-31

### Changed
- A locked chapter tells the student why: the date it opens or the level that is missing. The card
  of every chapter shows the first lines of its introduction.
- A classmate who has not found a secret item sees it as unknown on the course profile.
- The address of an item or character image is signed, so changing the id in it no longer shows the
  image of another item, and the images of a scene follow the unlock date and level of its chapter.
  An image address copied into other content before this version stops working.
- The shop leaves out the trades restricted to groups the student is not in, and a quest shows how
  many units of the reward item it gives.
- The confirmation card of the AI Assistant matches what is saved: the name of the item, the title
  of the chapter and the item its choices cost. Chapters are offered only when the block uses the
  story.
- The gamification wizard applies the suggested levels when it generates, before the XP is
  calculated, and no longer when only the journey size is changed.
- The preview of a chapter shows its last scene, with the end notice next to the close button.
- The reports label the students who paused the game.
- Restoring a course updates the links to the site in items, quests, characters, chapters, scenes
  and the help text. In backups made before this version, the links of the help text are not
  updated.

### Fixed
- The drop editor checks that the block belongs to the course in the address, like the other
  screens. Before, a teacher suspended in the course could still change its drops.
- Deleting a quest that stopped halfway, or a quest or item deleted by two teachers at the same
  time, could take the XP back from the students twice.
- A quest linked to an activity that was hidden, or lost its completion, can be edited again
  without picking another activity.
- An activity with a very long name no longer prevents saving the suggested quests, or inserting a
  drop in it.
- A chapter whose first scene has no choices is completed when the student opens it. Before, it
  never ended and the quest that asked for it could not be finished.
- In the wizard, "Try again" after a slow AI answer no longer creates a second chapter for the same
  point of the story, nor leaves the drop of the progress item out of the activities. Undoing a
  generation waits for the step still running, so nothing it creates is left behind.
- "Try again" on a wizard step that stopped halfway creates what was missing. Before, the
  PlayerCoin could be left without a drop, and the Pill trade or the deadline item without its
  quest. A teacher who may not edit activities gets the drops waiting in "Distribute drops".
- Drops are no longer placed in question banks, whose description students never see.
- A drop can be inserted in an activity whose text was never filled in by a form.
- The cleanup of the diagnostics page deletes nothing when the copy of the data cannot be saved
  whole, for example on a full disk.
- The diagnostics page opens on sites that use SQL Server.
- A scene that cannot be saved, for example without its text, comes back with the choices as they were
  typed, including the ones just added.
- The buttons that add a row to a trade or a choice to a scene work while the name or the text is
  still empty.
- An activity being deleted is no longer offered in quests and deadline items, nor chosen to receive
  a drop. Before, the PlayerCoin drop could go to a news forum about to disappear.
- Distributing a drop that was deleted in the meantime, or in an activity that was, says so instead
  of showing a broken message.
- An error of the AI that comes as an HTML page is shown to the teacher as text.
- A quest cannot ask for a one-time trade more than once, which nobody could complete.
- Disabling an item that story choices charge asks for confirmation, and disabling it in its own form
  tells what depends on it.
- A quantity in a trade that is not a whole number from 1 up is refused. Before, it was saved as 1.
- The address of a character image is checked, like the one of an item.
- A story choice whose text is "0" is saved, and "0" works as a filter in the history and the reports.
- A story choice that fails midway no longer spends the item without moving the story on.
- The quest form shows the type of each activity in the language of the user.
- The PlayerCoin drop also updates the calendar event of a news forum with a due date.
- The two drop management screens have a page title.
- Editing a trade with more than 50 items to pay or receive no longer drops the ones past the
  50th, and a disabled item shows its picture in the trade editor.
- The suggested trades show the picture of an avatar instead of its address.
- The other pages of the teacher no longer wait while the AI answers.
- The AI Assistant and the generators accept text that looks like HTML, such as "<3". Before, one
  message like that made every later one fail.
- An OpenAI-compatible key without a usable address no longer hides the other keys or the AI of the
  site, and a personal key saved without an address or a model uses the ones the form shows.
- A malformed AI answer no longer creates items or chapters without a name, or scenes that lost
  their choices.
- The limit of 10 items per AI generation is applied by the server too.
- The wizard could offer to undo the previous generation when a new one failed to start, and could
  continue one that had been undone.
- The messages after creating the avatar pack and after extending a deadline were lost when the
  page reloaded.
- Closing the PlayerCoin drop question with the X or Escape left the page out of date.
- Deleting an item or a quest suggested disabling it even when it was already off, and the link
  turned it on again.
- A new chapter could be placed before existing ones after a deletion.
- A finished chapter moves to the read filter without reloading the page.
- A drop countdown no longer reloads the page over and over on a device whose clock runs fast. With
  filter_playerhud up to v1.11.0, the time shown still follows the clock of the device.
- Deleting the personal data of a course with a very large history no longer fails on PostgreSQL.
- Names are sorted by the rules of the language of the user, and an undiscovered secret item no
  longer shows a broken image.

## [v1.18.0] — 2026-12-19

**Update filter_playerhud to v1.11.0 together with this version.** The filter is what sends the
codes this version checks: until it is updated, collecting and trading work as before, without the
new protection.

### Changed
- Collecting a drop needs the code of its shortcode, and a trade left out of the shop needs a
  signed link, both of which only the content holding the shortcode shows. Students can no longer
  collect drops or make trades by trying ids.
- Restoring or importing a backup into a course that already has a PlayerHUD block keeps the game
  of the course and ignores the one in the backup, with a warning in the restore log. Before, the
  restore could stop halfway. The teacher manual has a new section on backup, restore and import.
- After a restore, chapter unlock dates move with the course start date. A deadline item or an
  activity quest whose activity was not restored, and a trade restricted to a group that was not
  restored, stay closed instead of opening to everyone; the teacher sees what is missing, and the
  restore log names it.
- The reports, their cards and charts, the export and the student selector of the audit count the
  same students: actively enrolled, without the people who manage the game. A role allowed to
  manage the game only on the block now counts as staff too.
- The group ranking counts only the students classmates can see, and group names follow the
  visibility set in each group.
- An equipped avatar shows only while the student still has its item.
- A deadline item offers its use only when it can be used; the teacher's item list warns about
  one that cannot.
- The "Distribute drops" screen shows 30 drops per page.
- The grade export offers CSV, Excel and ODS only.
- The search and the sorting of the history match the texts the page shows.

### Fixed
- XP or items could be lost, or spent twice, when two requests of the same student overlapped.
- The block and the Ranking tab could show a different rank under separate groups.
- Saving the PlayerCoin, the wizard's collectibles or a deadline item reset their power.
- Paged lists could show a row twice and skip another, lost the chosen order on the next page, and
  the AI log and the list of all drops did not move to their next page. Quests can be sorted by
  reward.
- Granting an item that is disabled, busy or deleted in another tab tells the teacher instead of
  reporting success, and deleting a chapter, character or trade twice no longer shows a database
  error.
- The +N badge of the sidebar disappeared after a collection, and with a drop on the same page its
  buttons reacted twice. Enter on an item of the player page opened it twice.
- A custom drop label with brackets or quotes left part of it as loose text in the activity.
- Drop names are shown as text on every screen, and names with "&" show correctly in the scene
  editor.
- A secret item not found yet no longer reveals its power through the collection filter.
- An AI-generated item whose emoji is an address gets the default emoji, and the errors of a custom
  AI endpoint use its translated name.
- The id of another block of the course is refused by every page and service.
- Opening and deleting an item is faster on large sites.

## [v1.17.0] — 2026-12-14

### Added
- The AI forms tell teachers that what they type is sent to an AI provider, and ask them not to
  include personal data of students: the item generator, the gamification wizard, the AI Assistant
  tab, and the generators of story chapters and classes. The fields point to the notice, so screen
  readers read it with them.

## [v1.16.0] — 2026-12-09

### Changed
- Classmates see a student in the leaderboard, and the PlayerHUD section of the course profile
  (level, XP and items), only once the student has XP and has been told so. With the first XP,
  Huddy tells the student, with a button to leave the leaderboard; with the mascot off, the block
  shows the same notice. When the leaderboard is off, or the student already left it, the notice
  speaks of the profile alone. The notice comes back until the student answers it; until then the
  student sees their own row marked "Not in the leaderboard yet", and the teacher sees every
  student as before. Students with no XP no longer appear to classmates.
- After the update no student has answered the notice yet, so classmates see nobody in the
  leaderboard or in the profile until each student answers it, on their next visit with XP.

### Fixed
- Two of Huddy's screens due on the same page (a level-up and the leaderboard notice, for example)
  no longer replace each other: the second one opens when the first is closed.
- The card of an action suggested by the assistant was in English in a course in another language
  ("Create quest: ..."), because the AI copied the English examples of its instructions. The card is
  now written in the interface language, with the name the AI suggests.

## [v1.15.0] — 2026-12-08

### Added
- A trade card that filter_playerhud shows in a page refreshes after the student collects one of
  its items in that page: the owned count and the trade button update without reloading. Needs
  filter_playerhud v1.10.0 or later.

### Changed
- Where a course or an activity turns off "Allow AI tools for this course" (Moodle 5.1 and later),
  the AI tools of the block are no longer offered, and the server refuses an AI request there before
  it reaches the AI Hub or Moodle's AI providers. Before, only Moodle's AI providers followed the
  setting.
- The help of an item's "Enabled" setting says what disabling it really does: students who already
  have the item keep it, marked as archived in their collection, and it still counts for the access
  restrictions that require it.

### Fixed
- The bars of "Students per level" and "Completions per quest" in the reports tab were empty, and
  the level label is wide enough for its text.
- A drop shown in content loaded after the page (a forum post, for example) could show string keys
  instead of its texts: the collect script never managed to load its strings.
- The initials shown in the sidebar for a student without a profile picture are as large as a
  picture.

## [v1.14.0] — 2026-12-05

### Added
- Every AI tool of the management page (assistant, item generator, story, character oracle and the
  setup wizard when it creates items or chapters) asks the user to accept Moodle's AI usage policy
  before the first request, as Moodle's own AI features do, and only when the site has an AI source.
  The server checks the answer again, so a request from a user who has not accepted the policy is
  refused.

### Changed
- The instructions the assistant sends to the AI provider no longer include the plugin author's name
  and profile address.
- The upgrade adds an index on the user to four tables (players, story progress, AI log and wizard
  runs), so privacy requests no longer read those tables whole.
- The XP unit shown next to numbers in the items library, history, reports, ranking and game balance
  tables can be translated.

### Fixed
- A one-time trade the student already made no longer shows "(Owned: 0)" in red in the shop, as if
  items were missing; in the compact layout the item borders stay neutral and the popover shows only
  the requirement.
- Collecting an item, or opening a story scene, whose name, choice or character contains characters
  such as `<` and `>` failed with an "invalid response" error.
- After a drop in text mode was collected, its link was rebuilt from the item name as HTML, so a name
  containing markup became live markup in the student's browser. Only users who can manage the block
  can name items.
- An item generated by AI with a negative collection limit created a drop without limit that paid
  its full XP at each collection. A limit of 0 or less is now an unlimited drop, which pays no XP, as
  in the manual drop form, and a negative respawn time counts as none. AI-generated item names are
  cleaned like the ones typed in the form.
- On the drop distribution screen, undoing a drop inserted in a page before reloading removes the
  shortcode from the page content, and an undo the server refuses is reported instead of reloading
  silently.
- The quests tab counted claims across the whole site on every load; it now counts only the block's
  own quests.
- The diagnostics page and the reports tab show translated names for AI providers and AI actions
  instead of internal keys; the item preview shows a multilingual name filtered, like the list.
- The delete confirmations of characters and scenes showed HTML entities when the translation
  contained an apostrophe, quotes or an ampersand.

## [v1.13.0] — 2026-11-30

### Added
- Administrators can turn personal AI keys off. A site setting (on by default) and the capability
  `block/playerhud:usepersonalkey` (editing teachers and managers) decide whether keys saved in the
  PlayerHUD are used; the capability can be refused per role, course or block. When off, a saved key
  is not used, the key form says why, and the teacher can still remove it.
- A page for administrators, linked from that setting, counts the saved personal AI keys per provider
  and deletes them all, with each teacher's endpoint and model.
- A security check (Site administration > Reports > Security checks) counts the AI keys still
  unencrypted or that cannot be read.
- The AI log is kept for a set time: a scheduled task deletes entries older than the setting (365
  days by default, 0 keeps everything).
- Failed requests to an AI provider are recorded in Moodle's standard log with the provider, the key
  tier, the time taken and the provider's message; never the prompt or the key.

### Changed
- AI keys, personal and site-wide, are stored encrypted with the site encryption key. The upgrade
  encrypts the existing ones; run from the command line on a site with no encryption key yet, it
  leaves them for the first page that uses them. A key saved under another site key, for example
  after a course backup with users is restored on another site, shows as "saved, but cannot be used"
  and is not used until saved again. Site keys can no longer be revealed on screen. When moving the
  site, take the encryption key along (`secret/key` in the data directory).
- The privacy export says that a personal AI key is stored instead of giving it.
- The key form and the AI site settings say where the keys are stored and where prompts go.
- Each request to an AI provider has a 90-second limit, and a provider that took that long to fail
  is not waited for again in the same wizard step.
- Story generation asks for longer answers, waits and tries again when the provider asks it to slow
  down, and refuses a chapter that students could not play to an end. Chapter titles no longer carry
  a chapter number.
- In the news forum, the wizard places the PlayerCoin as an image below the text.
- The Sci-Fi progress item uses a capsule icon.
- The generic AI provider names (Moodle AI, custom AI) and the Moodle AI error messages are shown in
  the site's language, in the assistant, the generators and the AI report.

### Fixed
- AI keys that versions 1.0.0 to 1.1.1 kept in the block configuration are removed on upgrade and
  when an old backup is restored. They were no longer used but stayed stored and went into every
  course backup.
- Removing a personal AI key deletes it instead of keeping an empty value.
- An API key with spaces, line breaks or more than 900 characters is refused with a message instead
  of being saved; such a key could break the request header, or fail to save once encrypted.
- A drop card inserted into an activity no longer sits on the same line as text that is not in a
  paragraph.
- The site's custom AI endpoint is checked when it is saved. An address that requests refuse (plain
  http, a local or private network) used to be saved and then ignored, leaving the site's AI features
  down with no hint of the cause.
- An AI answer that sends a list or an object where text was expected no longer saves the word
  "Array" as a character description or a story scene.
- On Moodle 4.5, headings, labels and figures meant to be bold or semibold are again.

---

## [v1.12.0] — 2026-11-20

### Added
- Story scenes can carry images. The scene editor accepts an image that is uploaded, pasted or
  linked; it is stored with the block, shown only to those who can see the block, fits the width
  of the story window, goes with course backups and is removed with its scene or chapter. Item,
  quest and character descriptions keep accepting text formatting only.
- Read-only helpers for other plugins that leave out disabled items:
  `external_items::get_enabled_names()` and `external_items::get_enabled_xp()`.

### Changed
- New block icon, drawn for the Player plugins.

### Fixed
- Chapters, scenes, choices, trades with their requirements and rewards, and each player's story
  progress record when they were created and last changed. Most were saved with no date, so a
  student's data export showed 1970 for the story progress. Rows saved before this version keep
  no date, since the real one is unknown.
- Item, character and group names with an ampersand show correctly in the sidebar tooltips and
  in the list of further items.
- An AI-generated item or assistant reply that is not text no longer shows up as the word
  "Array".

## [v1.11.0] — 2026-10-15

### Added
- Trades keep their shortcode code in a new column, so `[PLAYERHUD_TRADE]` shortcodes keep
  working after a course backup and restore. The upgrade stores on each existing trade the code
  its shortcodes already use. Needs filter_playerhud 1.8.0 to resolve them by the stored code.
- Read-only helpers for other plugins: `peek_player()` (reads a player without creating one),
  `get_class_names()`, `external_items::get_names()`, `level_settings()` and `level_for_xp()`.
- A scheduled task deletes the cleanup backups of removed blocks after 30 days; they are now
  declared in the privacy provider and removed on uninstall.
- The Config tab tells the teacher how much XP is promised by drops that are not placed yet,
  and Distribute Drops offers the course's news forum as a destination.
- Indexes on the columns the quest, shop, story and report pages filter on.

### Security
- The key fields no longer write the saved AI keys into the page; they are write-only, with a
  badge and a checkbox to remove a saved key.
- AI requests verify the TLS certificate, connect only to the addresses just judged public, do
  not follow redirects, and refuse more non-public ranges (carrier-grade NAT, documentation,
  IPv4-compatible and site-local IPv6). An endpoint that would be refused is rejected when it
  is typed, with the reason, and nothing is saved.
- `moodle/block:view` is honoured on the student pages and web services. The Items, Quests and
  RPG switches are enforced on the server, not only in the navigation. Rewriting another
  activity's text (drop shortcodes, PlayerCoin) also checks the capability in that activity.
- XP changes and deadline extensions run under a lock, so concurrent requests can no longer
  overwrite each other or spend an item twice. Collecting a drop applies the item's character
  restriction on the server.

### Changed
- The wizard's "distribute" option only decides placement: the PlayerCoin, the Knowledge Pill
  and the Secret Item always create their drops. Wizard runs abandoned mid-way can be undone.
- Hiding from the ranking no longer hides the student from the course profile.
- The ranking and the grade export count only students whose enrolment is active today.
- Numbers follow the separators of the page language, and the XP unit comes from a language
  string.

### Fixed
- Completed activity quests stay claimable after the activity closes, and claimed ones stay in
  the quest history.
- Deleting an item, trade, chapter, scene or character no longer leaves quests, restrictions or
  story choices pointing at something that no longer exists; the teacher is told what changed.
- Story progress survives a course restore, a chapter has a single starting scene, scene karma
  stays within the range a player can reach, and saving a scene is atomic.
- Texts longer than their column (names, choices, images, emojis, AI answers) are limited
  instead of failing as a database error, and level quests cannot ask for a level above the
  block maximum.
- A drop generated without a limit gives one collection per student, so its XP can be earned.
- Refusals a student reaches in normal use (an item that cannot be used, story refusals, the
  PlayerCoin drop) show a readable message instead of a raw error code or an error dialog.
- Flex rows get their gap spacing on Moodle 4.5, and the calendar events of an activity follow
  a drop shortcode edit.
- Diagnostics find an orphan's course through the enabled log reader.

---

## [v1.10.0] — 2026-10-11

### Added
- **Usage and diagnostics page for administrators** (Site administration > Reports >
  PlayerHUD usage and diagnostics). It shows how the block is used across the site: courses
  and features in use, players, opted-out players, XP held, and the items, quests, trades,
  AI requests and assistant runs of the last 90 days. Everything is counted on the site and
  nothing leaves it.
- **Cleanup of data left by removed blocks.** Sites that removed the block before v1.7.0
  still hold its rows. The page lists them in words, shows each removed instance's course
  when it is known, and deletes only what is ticked, after a confirmation, in one
  transaction. A JSON copy of every deleted row is saved first and can be downloaded or
  deleted from the same page.
- **The ranking and the reports' students table are paginated** (50 rows per page). A
  student whose row is outside the page still sees it, pinned below the page with the real
  rank. On courses with more than 200 players the reports' student dropdown gives way to a
  name search. With 5,000 players the ranking fell from 8 MB of HTML to a few hundred
  kilobytes, and the reports page from 1.5 seconds to about a quarter of a second.
- **Quests that depend on a disabled or deleted item are hidden from students** instead of
  showing an objective that can no longer be reached. Before an item is disabled or deleted,
  the teacher now gets a confirmation that lists the quests and trades it affects, and the
  quest list marks the hidden ones.
- Teacher manual: a section on what removing the block deletes, and how hiding it differs.
- Other plugins can ask for an item's name as plain text (`external_items::get_name_plain()`).

### Security
- Claiming a quest reward, pausing the gamification and changing the ranking preference now
  require the `block/playerhud:interact` capability, like the other write actions.
- AI answers are validated before they are saved: the item, scene and chapter data have to
  have the expected shape, there is exactly one starting scene, and titles are kept as plain
  text and cut by characters. The story generator shows the chapter title as text, never as
  markup.
- Reading a story as a user who cannot interact no longer saves reading progress.
- The personal-key level of the AI key ladder now asks the AI hub whether the user may use
  personal keys. A key saved before personal keys were turned off, or before the teacher lost
  the permission, is no longer used.
- The block is no longer offered on the Dashboard: every page of the plugin needs a course,
  so there it showed an empty block or links ending in "access denied". Instances left there
  by earlier releases can still be deleted, and the now useless `block/playerhud:myaddinstance`
  capability was removed (Moodle drops it and its role assignments on upgrade).

### Fixed
- **Names with an ampersand, quotes or other special characters no longer appear as
  `&amp;`** in the item and quest lists, the collection, the profile, the shop, the trades,
  the chapters, the scene editor, the reports, the history, the ranking groups, the drops
  page and the shortcode previews. Names that suggestions and the Wizard save are stored as
  typed, not as HTML.
- A quest or a trade can no longer announce a reward that was not delivered: a disabled item
  is refused, and a reward that could not be granted rolls the claim back. Quest progress
  stays correct when an item is deleted.
- Taking XP back from a player no longer moves the date that breaks ties in the ranking.
- The item form refuses a negative XP, and items already saved with one count as zero in the
  balance and on the collection card, instead of emptying the game's total. The block
  settings require an "XP per level" of at least 1, and the grades export no longer fails
  with values saved by earlier releases.
- The leader and total-XP cards and the level chart count the same players as the students
  table: active students who do not manage the block. Teachers who tested the block,
  administrators, suspended students and people who left the course are left out.
- The story preview ends on a choice set to "End of chapter", as the student's reading
  does, instead of reloading the same scene.
- Errors of the character oracle, the story generator and the item generator appear inside
  their window instead of in a second window on top of it. The generators ask for a theme in
  words that fit them.
- Delete confirmations of items and quests are one complete sentence with the name in it,
  and the bulk delete button says "Delete 1 item" for a single row.
- The course profile no longer repeats the ids of the item window.
- Accessibility: the item and quantity fields of the trade form have labels, and the
  shortcode generator's groups are named for screen readers.
- Restoring a course restores each item image once. The character oracle accepts answers
  wrapped by the model, and the AI log cuts long messages by characters.
- Undoing a Wizard run also deletes the portraits it created for characters.
- Writing a drop shortcode into an activity announces the change to Moodle, so logs and
  search see it.
- The items tab looks up Late Penalty rules only for the course's own activities.
- The block configuration is read safely when a block was created without one.
- The scene editor's "next scene" labels no longer cut a character in half, and the texts
  that were written straight into templates now come from language strings.

---

## [v1.9.5] — 2026-10-06

### Fixed
- Using a deadline-extension item raised a fatal error when Late Penalty 1.2.0 or later was
  installed and the student had no Late Penalty override for that activity yet. The block now
  works with any Late Penalty release, old or new.
- With Late Penalty 1.2.0 or later, the extension is counted from the deadline the student
  actually has, so group overrides, assignment extensions and quiz due dates are respected
  instead of only the activity's own date.

## [v1.9.4] — 2026-09-26

### Security
- The Collection tab's deadline-extension activity picker listed the name of a hidden or
  not-yet-available activity that had a late-penalty rule configured, and the server accepted
  a request targeting one even though the student could never see it in the UI. Both the
  picker and the server-side check now respect activity visibility.
- The audit report's Details column and its XP/quantity badges were built as raw HTML in PHP
  and inserted into the template without an escaping safety net. Every value they carried was
  already safe, so this is hardening only.
- The CLI demo-seed scripts' `--reset` matched account usernames with an unescaped SQL `LIKE`
  pattern, which could delete accounts the script never created. The scripts are
  development-only and excluded from the published package.

## [v1.9.3] — 2026-09-25

### Confirmed
- Tested and confirmed compatible with Moodle 5.3.

## [v1.9.2] — 2026-09-23

### Security
- Privacy data requests missed students whose only data in the block was an item balance or
  its history, such as items granted by another plugin without XP: their export left the
  block out and a deletion request completed while that data stayed in the database. Every
  table holding personal data is now included.
- Two template attributes (the drop distribution list and the Master Panel link) are now
  escaped. Neither carried unsafe values, so this is hardening only.

### Fixed
- Revoking an item from the Reports tab could be applied more than once — a double click, a
  second tab or reopening the link — each time removing further units the student had
  earned elsewhere and deducting the same XP again. An item grant can now be revoked only
  once, and its revoke button disappears afterwards. Grants revoked before this version are
  not marked and may still show the button.
- Deleting an item, or undoing the wizard run that created it, after one of its grants had
  been revoked took that grant's XP back a second time, and the delete confirmation
  overstated the XP impact.

### Changed
- Undoing a wizard run removes all of its drop shortcodes in a single pass instead of
  rebuilding the course cache once per shortcode.

## [v1.9.1] — 2026-09-17

### Security
- The unreachable standalone character-selection screen let a student assign their RPG
  class outside the intended Story gate by requesting its URL directly; the screen, its
  action handler and the dead code path have been removed. Class assignment now only
  happens through a story choice, which is also where the "character selected" event
  now fires from.

### Fixed
- The deadline-extension item's activity picker could visually overflow past its card
  when an eligible activity had a long name.

## [v1.9.0] — 2026-09-03

### Added
- **Item quantities.** Items can now be granted, spent and checked in any amount per
  action instead of one unit at a time: a drop grants a configurable "Quantity per
  collection", a quest reward grants a configurable number of units, and trades move
  stacks. Teachers set the amounts on the drop and quest forms; students see a quantity
  badge on each collection card and in the audit log. An append-only ledger records every
  grant and consumption.
- **New "Interact with gamification features" capability (`block/playerhud:interact`).**
  Collecting drops, spending/equipping items, making story choices and processing trades
  are now governed by their own write capability, split out of the read-only
  `block/playerhud:view`. Existing role assignments are copied across automatically on
  upgrade — no site in use changes behaviour.
- Reports and the audit log now attribute item grants and consumption to the PlayerGames
  activity that caused them (PlayerCross, PlayerWords).

### Security
- **Cross-instance data access (IDOR) closed across the block:** eight web services, every
  remaining management entry point, the chat assistant, the chapter/class/trade/scene
  editors, the leaderboard/ranking reads and the AI story cost item now all verify the ID
  they are handed belongs to the course's own block instance before acting on it.
- AI-generated content is sanitised before storage, and the AI provider's raw error text
  is sanitised before it reaches the browser.
- Item, trade and chapter names are escaped in quest, trade and drop form labels; the
  profile section's item image content is stripped of tags; the shop/trade popover title
  is no longer treated as HTML.
- The RPG class choice's permanence is enforced on the server, not only hidden in the UI.
- The SSRF guard now fails closed when a host does not resolve.
- A story choice can no longer be applied when the item consumption backing it fails.
- Trade `groupid`, `required_class_id` and chapter-type references are remapped correctly
  on course restore; drop quantity and quest reward quantity are carried through backup.
- `block/playerhud:manage` is now flagged with the data-loss risk it carries.

### Fixed
- The drop progress badge shows the per-collection value and refreshes immediately after a
  collection, with clearer wording and a compact form for narrow cards.
- The "Immediate" and respawn-cooldown badges are no longer hidden behind the
  unlimited-drop badge.
- Economy-health XP totals account for a drop's quantity value, not just its collection
  limit; the "collected N times" report label and the unlimited-drop help text are fixed.
- Group rankings honour the course's "Separate groups" setting.
- Student emails in Reports follow the site's user-identity policy; the audit student
  selector is sorted by the displayed name.
- The Gamification Wizard spreads auto-distributed drops evenly across all activities and
  no longer places them inside labels.
- Collection cards: partial third line bleeding past the rounded border, a stray empty
  actions divider, an origin-badge wrap, and the filter/sort toolbar overflowing
  off-screen on a phone.
- The trade-requirement availability check is no longer run once per trade.
- Fixed a JavaScript error on the drop-collection failure path.

## [v1.8.2] — 2026-08-12

### Security
- **Stored markup injection in item, quest and story-scene descriptions:**
  pasting the visible text of an already-open item modal into the
  description/content editor also carried along the modal's own DOM
  skeleton (nested `modal`/`modal-dialog`/`modal-content` markup and stray
  editor ids), which survived unsanitized and rendered as a modal nested
  inside the real modal for every viewer. Item, quest and scene rich-text
  fields are now restricted to a small allowlist of inline formatting tags
  and cleaned of unsafe attributes before being saved.

### Fixed
- A player's claimable-quest check could evaluate quests in an order the
  database was free to change between engines, occasionally paying for an
  aggregate query for a quest type that should have been skipped by an
  earlier, already-satisfied quest. Quest evaluation order is now
  deterministic.

## [v1.8.1] — 2026-08-10

### Added
- The AI Game Master Assistant and content generators now include the active
  Moodle interface language in the system prompt, so responses default to the
  teacher's own language instead of relying solely on detecting the language
  of their message.

### Security
- **Cross-instance data disclosure (IDOR) closed in five places:** a teacher
  with manage rights on their own block instance could reach data belonging
  to another instance by supplying a foreign ID — trade requirements/rewards
  (via a failed form re-render), a quest's XP-impact preview before bulk
  deletion, drop distribution targets, the Gamification Wizard's course
  structure reads, and item/class artwork served through the plugin's file
  area (which additionally never checked the block's own view capability at
  all).
- **Profile page bypassed the block's own access control:** the
  gamification section added to a user's Moodle profile page showed level,
  XP and collected items regardless of the block's view capability, whether
  the block instance was hidden, or whether the student had opted their
  ranking out of public visibility. All three are now enforced exactly as
  the block's own render path already does.
- **Story chapters could be played ahead of their schedule or level gate:**
  `unlock_date` and `required_level` were only enforced by hiding the
  chapter card in the UI; the underlying web services never re-checked
  either condition server-side. The student chapter list now also shows a
  required-level lock reason, previously shown only for a future
  `unlock_date`.
- **Reward duplication under concurrent requests:** closed races in story
  choices and in the deadline-extension item power, matching the per-user
  lock already used by drop collection, trades and quest claims.
- A story choice could be paid for twice with the same item unit: the
  validation and consumption checks did not exclude inventory rows already
  spent in a trade or revoked by a teacher.
- The page-based drop-collection fallback (used when JavaScript doesn't
  intercept the drop link) reimplemented its own limit/cooldown check
  instead of the shared, locked one, letting a client bypass the configured
  pickup limit by requesting the page URL directly.
- A deadline-extension item could target another course's activity when a
  scheduling override already existed for it; the course-membership check
  was previously skipped in that case.
- Stored XSS closed in four places: an item's image field in the student
  collection view, an avatar item's emoji reused on the teacher's Suggest
  Trades form, the drop management table's item preview, and an
  unrecognised inventory source value falling through to the audit log
  unescaped.
- Manually granting an item to a student no longer accepts an arbitrary
  site-wide user ID; the recipient must be enrolled in the block's course.
- `block/playerhud:manage` now carries `RISK_PERSONAL`, matching the other
  users' XP, inventory and RPG progress the management panel exposes.
- Declared several personal-data columns that were missing from the Privacy
  Provider across five tables and extended the GDPR export to match; wizard
  rollback rows orphaned by privacy deletion are now cleaned up in the
  correct order.

### Fixed
- Redirect notifications (success, error, warning) across the admin/teacher
  UI and the trade/quest flows always rendered as a plain info banner,
  regardless of the actual outcome.
- Equipping or unequipping an avatar item over AJAX showed a generic error
  dialog instead of working.
- Opening the Ranking tab on a course with ranking disabled in block
  settings threw an error, due to a missing language string.
- Header shortcut buttons (history/help) were glued to the "PlayerHUD"
  title text instead of sitting at the card's right edge.
- Several N+1 query patterns removed from the leaderboard, quest-claim
  checks, drop distribution and rollback in the Wizard, the schema upgrade's
  backfill steps, backup/restore, and the item-grant API other Player-family
  plugins use — most noticeable on courses with many students, items or
  drops.

### Tests
- The suite grew from 556 to 688 tests (63% overall line coverage, up from
  47%); every controller, view and management class now carries explicit
  parameter and return type hints, verified against its real call sites.

### Documentation
- Fixed several ecosystem documentation links that rendered as plain,
  unclickable text; the PlayerGames badge now points at the PlayerGames hub.
- Clarified that the Filter plugin is recommended, not required, and
  documented the optional AI Hub integration.

---

## [v1.8.0] — 2026-07-28

### Added
- **External Item API** (`local\external_items`): lets other Player-family plugins
  (e.g. `mod_playerwords`) safely grant, consume, and query PlayerHUD items without
  touching the plugin's own tables directly. Every operation validates that the
  item actually belongs to the caller's own block instance first, closing a gap
  where a copied activity (backup, restore or import) could silently keep
  operating on another course's item.
- Economy Health panel now discovers potential XP from other installed plugins via
  an optional `<frankenstyle>_playerhud_grant_potential()` callback, using the same
  discovery pattern already used for navigation callbacks. No plugin implements it
  yet.
- Deleting an item or quest that students already earned XP from now shows the
  aggregate impact (how many students, how much XP) before confirming, and
  suggests disabling instead — mirroring the existing trade-impact screen for
  items. Editing an item's or quest's XP value after students have already earned
  it now shows a non-blocking note that the change is not retroactive.
- Inventory items granted by an external plugin (not one of PlayerHUD's own four
  origins) now get their own "earned in games" badge and legend entry, instead of
  falling into an unexplained generic bucket.
- A help button next to a quest's item-reward field now clarifies that only the
  XP Reward field pays real XP — the item itself is handed over as a plain
  collectible.
- `aria-label` added to the collection origin badges, carrying both the count and
  the origin description for screen readers that don't reliably announce `title`.

### Changed
- Groq model updated to `openai/gpt-oss-120b`; the previous model
  (`llama-3.3-70b-versatile`) is being decommissioned by Groq on 2026-08-16.
- README restructured into a short overview plus a full documentation site
  (mirrors the pattern already used by `mod_playerwords`); every section from the
  previous README is preserved, now organised into individual pages in English
  and Portuguese, with an expanded Third-party Service disclosure covering cost
  and where to obtain provider keys.

### Fixed
- **XP audit log and item/quest deletion now use the XP actually paid out, not the
  item or quest's current configuration.** Previously the audit log (teacher
  Reports tab, student History tab) recomputed each past collection's XP from the
  item's *current* value, so editing an item retroactively rewrote history for
  every student who ever collected it — and deleting or revoking that item removed
  `xp × count`, which could take more XP than a student ever actually earned when
  some of their copies came from an infinite drop or never paid XP to begin with.
  The same problem existed for quest rewards. Items and quest claims now record
  the XP genuinely paid at the moment of collection/claim, and every reader (audit
  log, deletion, revocation) uses that recorded value instead of recomputing it.
- The "total achievable XP" shown in the Economy Health panel, the student's own
  progress bar, and the AI item generator's difficulty balancing could disagree,
  since the same calculation was implemented three times independently and had
  drifted. All three now share one calculation; items that contribute 0 XP no
  longer clutter the Economy Health breakdown table.
- Disabling an item no longer leaves it tradeable: a trade requiring or rewarding
  a disabled item is now hidden from the student shop and rejected outright if
  reached directly, while the teacher's own Trades tab still shows it, visibly
  muted with a warning naming the disabled item(s).
- The `core_ai` fallback now respects a course or activity's own "Enable AI tools"
  toggle, not just whether the site has a provider configured at all (skipped,
  never blocking, on Moodle 4.5, which does not have this per-course setting).
- The schema upgrade step that backfills drop codes now reports progress to avoid
  hitting the web server's execution time limit on a site with a large number of
  accumulated drops. Discovering other plugins' potential XP no longer takes down
  the Economy Health report if an unrelated plugin's own callback is broken.
- Declared the missing `blockinstanceid`, `userid`, `object_name` and
  `ai_provider` columns of the AI action log in the Privacy Provider, and included
  the last one in the user's own data export — previously a teacher could see
  their own AI chat prompt in the manage report but not in their GDPR export of
  the same data.
- A hub-borrowed AI key that failed on every provider in its tier was invisible in
  the AI Hub's usage report, since only a successful final attempt was ever
  reported. Every attempt is now reported with its real outcome.

### Security
- AI-generated emoji is now sanitised on write and escaped on every render path,
  closing the one view that still used it unescaped.
- A `deadline_extension` item's course scope is now verified before use, closing a
  gap that let an item bought in one course's economy extend a deadline on an
  unrelated course.

---

## [v1.7.1] — 2026-07-07

### Added
- The scene list now shows a summary badge for each type of requirement or
  consequence found among a scene's choices (required character, minimum
  reputation, reputation impact, granted character, cost item), with the
  actual values pulled from those choices — no need to open the scene editor
  just to check what a scene does.

### Fixed
- Security: closed a cross-instance IDOR in the drop management controller
  that let a teacher enumerate another course's item and drop configuration
  by iterating item IDs.
- Security: closed a check-then-act race in quest-reward claiming and item
  collection that allowed self-XP inflation via concurrent requests; both
  are now serialized behind a per-user lock.
- Security: added the missing view capability check to the `use_item` web
  service.
- The story choice lock message now shows which item and how many are
  needed, instead of a generic "you don't have the required item" message.

---

## [v1.7.0] — 2026-07-07

### Added
- **Gamification Wizard**: a step-by-step assistant that builds a course's
  entire gamified structure in one run. Eleven mechanics — Items, PlayerCoin,
  Avatar Pack, Trade, Ranking, Missions, Knowledge Collectible, Deadline
  Extension, Item RPG, RPG (classes + full story) and a hidden Secret Item —
  are grouped into Basic/Intermediate/Advanced tiers by sophistication, not
  by what they technically do. A shared XP budget keeps every generated
  mechanic inside the course's level ceiling; drops auto-distribute across
  existing activities (or land in the course's own news forum for
  PlayerCoin/Secret Item). A live Octalysis coverage octagon, faithful to
  Yu-Kai Chou's original 8 Core Drives, shows which motivational drives the
  current setup covers. Each mechanic is one-shot per course, with live
  step-by-step progress, retry-on-failure, and one-click undo (reverting XP,
  drops and generated content) from a run history list.
- Narrative tone selector for the individual AI item generator, matching
  the tone control already available in the wizard's bulk generation.
- New `xp_changed` event, emitted on every XP gain or loss (collection,
  quest reward, teacher grant/revoke), for sites that want to observe or
  log player progress externally.
- AI key resolution now reports hub-borrowed key usage back to
  `local_aihub`'s site usage log, keeping cross-plugin key-usage
  accounting consistent.

### Changed
- Remaining internal "karma"/"class" terminology replaced with the
  player-facing "reputation"/"character" throughout the UI and lang strings.

### Fixed
- **Backup and restore losing RPG/item configuration**: item powers
  (avatar, deadline extension), RPG class emoji tiers, and a "specific
  trade" quest's linked trade were never carried over by a course
  backup/restore — they silently reverted to empty on the restored course.
  A pinned target activity inside a deadline-extension power, and an
  activity-completion quest's target activity, are now correctly remapped
  to the restored course's own activities.
- **Deleting a block instance now cleans up all of its own data.**
  Previously only the block instance row itself was removed; the other 19
  tables the plugin owns (items, quests, trades, RPG classes, story
  chapters, inventories, logs…) were left behind as orphaned rows.
- Crash fixed when a backpack (inventory) item has no image set.
- `TypeError` fixed when a teacher opens a student's audit log in the
  Reports tab.
- `setup_playercoin_drop` now verifies the supplied course actually
  owns the given block instance before creating the PlayerCoin drop.
- AI-provided item name and description are now sanitized before being
  persisted.
- `remove_drop_shortcode` now also matches and strips shortcodes
  carrying `mode=`/`text=` attributes, not just the bare `code=X` form —
  previously these were silently left behind after manual removal.

---

## [v1.6.2] — 2026-06-30

### Added
- Teachers can now disable all Huddy mascot animations via the block's configuration
  form (new "Mascot" section, between Ranking and Help). When off, every celebration
  overlay is suppressed: level-up, game completion, first quest, first PlayerCoin and
  the first-visit introduction.
- AI provider chain now resolves keys from the `local_aihub` hub plugin (if
  installed): a teacher's personal hub key is tried before the site PlayerHUD key,
  and a site hub key is tried before Moodle `core_ai`. No PlayerHUD reconfiguration
  is needed if keys are already set in the hub.

---

## [v1.6.1] — 2026-06-25

### Added
- Story chapters now warn on their card when the required level is set above the
  block's maximum level, where the chapter could never become visible.
- The chapter order field now positions a chapter directly: typing a number drops
  it at that slot and renumbers the list, while new chapters are added to the end.

### Changed
- Story choice buttons were restyled for clarity and contrast: available choices
  use an outline style, and each requirement (class, karma, cost) is shown as a
  solid badge that stays legible on any button colour, with met requirements in
  green.
- Character portraits now gain one star per completed chapter (up to five),
  instead of jumping straight to two stars after the first chapter.

### Fixed
- Reordering chapters that shared the same order no longer silently does nothing;
  the move buttons always work and renumber the list, healing legacy data on first
  use.
- Quotes in the text of an auto-created follow-up scene are no longer shown as raw
  HTML entities.

## [v1.6.0] — 2026-06-24

### Added
- Celebration popups featuring the Huddy mascot for key milestones: levelling
  up, collecting the first PlayerCoin, completing the first quest, and beating
  the game.
- Huddy introduction popup that welcomes students on their first visit, with the
  mascot artwork served as WebP.

### Changed
- The grade export (CSV/Excel) now includes each student's last-action date and
  matches the on-screen ranking: only currently enrolled students are listed,
  using the same ordering.

### Fixed
- Critical: story choices no longer lose their configuration when a scene is
  saved. The granted class, required class, required item, item cost and
  next-scene link were silently reset to "none", which — among other effects —
  prevented characters from being assigned at the end of a story. Existing
  scenes need to be opened and saved once to restore their settings.
- The notification shown when a story grants a character now displays its text
  instead of a raw `[[new_class]]` placeholder.

## [v1.5.4] — 2026-06-23

### Added
- Student avatars now appear in the individual ranking: each student's equipped
  avatar (image or emoji) is shown, falling back to their Moodle profile picture
  when none is equipped.
- Group badges are shown in the ranking when the optional PlayerGroup integration
  is present — next to each student's group in the individual ranking and before
  the group name in the group ranking — using a default shield badge for groups
  with none configured. Requires `mod_playergroup` 1.2.4+ for the badge reads
  (the integration stays optional via a soft dependency check).

### Fixed
- The hub-personal AI tier now honours the teacher's personal OpenAI-compatible
  endpoint URL and model configured in the PlayerGames hub. Previously the
  personal key was paired with the hub's site-level endpoint, so a custom
  personal endpoint and model were ignored.

## [v1.5.3] — 2026-06-20

### Added
- GitHub Release workflow to automatically create a release from `CHANGES.md`
  when a version tag is pushed.

### Changed
- The Moodle `core_ai` manager is now retrieved through the dependency container
  (`\core\di::get(\core_ai\manager::class)`), the documented retrieval pattern,
  instead of a reflection-based constructor shim. Behaviour is unchanged.
- AI provider resolution now follows the shared ecosystem ladder, level-first:
  own personal key → PlayerGames hub personal key → own site key → hub site key
  → Moodle `core_ai`. `core_ai` moved to the bottom, so an explicitly configured
  personal or site key always wins over the institutional default (previously a
  site/`core_ai` default could win over a personal key stored in the hub).
- The hub's personal key is now read at the personal level (not as a bottom
  fallback), so a teacher's personal key set in `local_playergames` is honoured.
- The Game Master Assistant chat uses the same ladder, keeping resolution
  consistent across the plugin. Behaviour with personal keys is unchanged; the
  only difference is that a configured site key (or hub key) now wins over
  `core_ai` instead of the reverse. Requires `local_playergames` 0.1.1+ for the
  hub-level reads (the integration stays optional via `class_exists`).

### Fixed
- The plugin now removes its per-user preferences (personal AI keys and the
  chosen avatar) on uninstall. Moodle core drops the plugin's own tables and
  settings automatically, but never touches the core `user_preferences` table,
  so these rows were previously left behind. A `db/uninstall.php` hook now
  deletes every `block_playerhud_*` user preference.
- Economy health panel now shows the green "balanced" status only when available
  XP covers exactly 100% of the configured cap. Previously any coverage between
  80% and 100% was also shown as balanced, masking under-configured economies.
- Key resolution now evaluates each ladder tier as a whole: the first tier that
  holds any provider key (own personal → hub personal → own site → hub site) is
  used exclusively. Previously the own and hub stores were merged per provider, so
  a hub key for a higher-priority provider (e.g. Gemini) could win over a personal
  key the teacher had set for a lower-priority provider (e.g. a custom endpoint).

### Refactored
- Trade suggestion heuristic extracted from `manage.php` into reusable
  `game::build_trade_suggestions()` and `game::create_trade_from_suggestion()`.
- Quest suggestion persistence extracted from `manage.php` into reusable
  `quest::build_record_from_suggestion()`, which also accepts an optional XP
  reward override. UI behaviour is unchanged; these APIs let other plugins
  (e.g. `local_studiolms`) seed trades and quests programmatically.

### Documentation
- README documents the Economy Health Panel status levels and clarifies the
  tier-first AI key resolution ladder.

---

## [v1.5.2] — 2026-06-12

### Refactored
- The monolithic `classes/external.php` (15 web service functions in a single class)
  was split into one class per function under `classes/external/`, following the
  modern Moodle 4.x convention (`execute_parameters`/`execute`/`execute_returns`).
  Web service names are unchanged, so client behaviour is identical.
- `setup_playercoin_drop` now uses the canonical `utils::generate_drop_code()` instead
  of an ad-hoc `md5(uniqid())` generator, making all drop codes consistently 6-character
  base-36 uppercase with uniqueness retry.

### Fixed
- Profile item modal now opens correctly on themes that hoist modals to `<body>`
  (e.g. Moove), which broke ancestor-scoped selectors.
- Trade edit page no longer crashes on courses with many image items. The items
  map was previously passed as a `js_call_amd` argument, which Moodle caps at
  ~1024 characters; it is now embedded as an inert
  `<script type="application/json">` element and read from the DOM.

### Tests
- External web service tests were reorganised under `tests/external/` to mirror the
  new class structure, and coverage was extended to the story, drop-shortcode,
  item-collection and AI error paths.

### Documentation
- README documents the web service test suite and its structure.

---

## [v1.5.1] — 2026-06-10

### Fixed
- Deleting an item that was the sole requirement or sole reward of a trade no longer
  leaves blank/unexecutable trades in the shop. A confirmation page now lists all
  affected trades before deletion; confirmed deletion removes the item and the
  now-empty trades atomically.
- Trade form now validates server-side that at least one item is set in both the
  requirements section and the rewards section, preventing blank trades from being
  saved.

### Refactored
- Item deletion logic extracted from `manage.php` into `classes/controller/items.php`
  for testability and MVC compliance.

---

## [v1.5.0] — 2026-06-02

### Added
- **Item powers** (`action_type` / `action_value`): items now carry `avatar_profile` or
  `deadline_extension` powers. A student who uses an avatar item equips it as their
  profile picture; a deadline item extends the submission window for a specific activity.
- **PlayerCoin quick-create**: one-click button in the Items tab creates the PlayerCoin
  item. Shows a confirmation dialog if one already exists; reloads on successful creation.
- **PlayerCoin drop setup**: confirm modal lets teachers insert the PlayerCoin drop
  shortcode into the course News Forum intro, eliminating a manual navigation step.
- **Create Avatars button**: seeds 17 pre-defined avatar items in one click; disabled once
  all avatar slots are already covered or the PlayerCoin does not exist.
- **Suggest Trades button**: generates suggested trade offers for the active course.
- **Item type filter in collection tab**: students can filter their inventory by power
  type (avatar, deadline extension, or plain).
- **Compact icon grid in trades**: trades requiring more than 3 items show a compact icon
  grid in the teacher management view and in the student shop, with colored borders and
  on-hover popovers.
- **AI provider chain extended**: Moodle `core_ai` and the PlayerGames hub are now probed
  before Gemini, Groq, and OpenAI-compatible; no API key is needed in PlayerHUD when
  `core_ai` is configured at site level.
- **AI class oracle indicator**: an AI emoji badge appears on the oracle button; error
  messages shown when the call fails due to rate limit or quota exhaustion.
- **AI prompts as PHP constants**: system prompts and role strings moved to PHP constants,
  preventing `js_call_amd` argument-size overflow on Moodle 4.5.
- **Character tier portrait fallback**: if a class has no image URL, an emoji avatar is
  used before the generic placeholder.
- **Power hint badge in collection**: unowned, non-secret items with `avatar_profile`
  power show a hint badge in the student collection tab.

### Fixed
- **Quest form — required item not saved (TYPE_SPECIFIC_ITEM / TYPE_SPECIFIC_TRADE)**:
  `req_itemid` was always written as 0 on PostgreSQL because `get_fieldset_select()`
  returns integer columns as PHP strings; `in_array()` with strict comparison then
  silently rejected every valid ID. Fixed by wrapping the validation arrays with
  `array_map('intval', …)`. The same bug affected `reward_itemid` whenever a non-zero
  reward item was selected.
- **Quest cards cut off depending on installation**: fixed height (`260px`) and
  `overflow: hidden` silently clipped buttons and reward badges when font size,
  theme padding or title length caused content to exceed that value. Replaced with
  `min-height: 260px`; CSS Grid row alignment keeps cards uniform without clipping.
- **Quest description tooltip not working (all Moodle versions)**: the info button
  relied on `window.bootstrap` (not a global in Moodle) and `data-bs-title` /
  `data-bs-toggle` (Bootstrap 5 only), so the tooltip was never initialised.
  Replaced with `require(['theme_boost/bootstrap/tooltip'])` (same pattern as
  popovers) and a plain `title` attribute, which works on Bootstrap 4
  (Moodle 4.5) and Bootstrap 5 (Moodle 5.x).
- **Avatar rendering**: corrected oval distortion (`object-fit: cover`, `aspect-ratio`);
  fixed sizing in block sidebar and header; resolved a strict-comparison bug that
  prevented avatar display in the sidebar.
- **Trade edit losing items**: editing and saving an existing trade no longer discards all
  item rows.
- **Stash item modal on activity pages**: modal opens correctly when the block is
  displayed on an activity page without the standard sidebar.
- **AI provider key precedence**: personal API keys configured by a teacher now always
  override institution-level defaults regardless of provider order.
- **OpenAI-compatible endpoint normalization**: trailing slashes and path fragments are
  cleaned automatically before the request is sent.
- **PlayerCoin identified by `action_type`**: the PlayerCoin item is now located by the
  stable `action_type = 'playercoin'` flag instead of its mutable display name.
- **Badge contrast in economy breakdown**: item count badges use dark text; item type
  badges use white text on coloured backgrounds.

### Security
- `base64_decode` strict mode added before every `unserialize_object` call
  (`block_playerhud.php`, `manage.php`, `classes/game.php`) to prevent a crash on
  empty or corrupt `configdata`.
- One-time trade uniqueness check moved inside the advisory lock, eliminating a race
  condition where two simultaneous requests could both pass the check before either
  write landed.
- Chapter delete now validates that the chapter belongs to the current block instance
  before removing its scenes, closing a cross-instance scene deletion path.
- Chapter sort-order swaps wrapped in delegated transactions to prevent inconsistent
  state if one of the two UPDATE queries fails.
- Manager list pre-loaded with `get_users_by_capability()` before the leaderboard loop,
  replacing a per-user `has_capability()` call that caused N+1 DB queries.

### Tests
- **`use_item_test.php`** (5 new cases): item not owned throws; deadline item with no
  activity selected returns "pick activity" prompt; deadline item with no matching rule
  returns warning; deadline item creates a new calendar override and consumes the item;
  deadline item updates an existing override.
- **`game_test.php`** +2 cases: XP correctly awarded when collecting a finite-use drop;
  managers correctly excluded from the leaderboard.
- **`privacy_provider_test.php`** +2 cases: avatar preference included in user data
  export; metadata declaration covers all stored fields.
- **`quest_test.php`**: `TYPE_ACTIVITY` completion trigger replaced with a full
  integration test using real activity completion state.

---

## [v1.4.2] — 2026-05-27

### Fixed
- SCSS single-line blocks in `_assistant.scss` (`&:nth-child` selectors and
  `@keyframes ph-bounce`) expanded to multi-line to satisfy the Moodle Plugin
  Directory stylelint precheckers (`block-opening-brace-newline-after`,
  `block-closing-brace-newline-before`,
  `declaration-block-single-line-max-declarations`).

### CI
- Added `.stylelintrc.json` mirroring Moodle core stylelint rules
  (`postcss-scss` + `stylelint-csstree-validator@3`).
- Added dedicated Stylelint step to `ci.yml` so SCSS formatting errors are
  caught before reaching the Plugin Directory precheckers.

---

## [v1.4.1] — 2026-05-27

### Fixed
- Leader card showed an arbitrary student when multiple students shared the
  top XP score. The query was missing the tiebreaker (`timemodified ASC`,
  `lastname ASC`) used by the ranking table, so the database could return any
  tied student. Now the leader is always the same person shown as rank 1.
- Items consumed in a trade (`source = 'consumed'`) were still counted in the
  student collection, profile display, ranking item totals, and CSV/Excel
  exports. All six query sites now exclude `consumed` alongside `revoked`.
- `toggle_gamification` was updating `timemodified` on `block_playerhud_user`,
  corrupting the time-based ranking tiebreaker. Toggling visibility is not a
  scoring event; only XP gains (item collection, teacher grant, quest reward)
  should advance the tiebreaker timestamp.

---

## [v1.4.0] — 2026-05-15

### Added
- Game Master AI Assistant tab on the management page. Teachers can have
  a multi-turn conversation with Gemini, Groq, or OpenAI to get game design
  advice and trigger actions directly from the chat.
- AI actions with teacher confirmation: create item, create quest, and
  generate a full branching story chapter (using the existing chapter
  generator with nodes and choices).
- Action audit log entries now use the correct `action_type` ('item',
  'quest', 'chapter') and record the created object name instead of the
  raw chat message.
- Post-action link opens the relevant management tab in a new browser tab,
  preserving the chat history.

---

## [v1.3.19] — 2026-05-15

### Security
- Quest and trade forms now validate that submitted item and trade IDs belong
  to the current block instance before saving, preventing a teacher with
  manage rights from injecting cross-instance references via crafted POST data.

### Fixed
- `revoke_item` no longer deducts XP when the inventory entry originated from
  an infinite drop (maxusage = 0), which never granted XP at collection time.
- Chapter reorder queries no longer use a literal `LIMIT 1` clause; the
  redundant clause broke on MSSQL and Oracle installs.

### Added
- Automated release workflow: pushing a `v*` tag now publishes the version
  directly to the Moodle Plugin Directory.

---

## [v1.3.18] — 2026-05-14

### Security
- Cross-instance record tampering: item, quest, chapter and trade controllers
  now verify record ownership against the active block instance before every
  update, preventing a teacher with manage rights on instance A from
  overwriting content that belongs to instance B.
- Story choice references validated against the current chapter and instance:
  `next_nodeid`, `req_class_id`, `set_class_id` and `cost_itemid` are now
  filtered through allow-lists loaded from the database before being saved.
- `revoke_item` action now loads the inventory row via a JOIN on
  `block_playerhud_items`, ensuring it belongs to the managed instance.
- SSRF guard for the custom OpenAI endpoint now resolves A/AAAA DNS records
  and rejects any resolved IP in a private or reserved range, closing a
  DNS-rebinding gap.
- Gemini API key moved from the request URL to the `x-goog-api-key` header,
  reducing the risk of the key being captured in proxy or server logs.

### Fixed
- Sort direction parameter for the items management table now normalised to
  exactly `ASC` or `DESC`, preventing a potential SQL syntax error from a
  crafted `dir` value.
- `format_text()` calls in student-facing views now pass the block context,
  ensuring multilang filters and pluginfile URL rewriting work correctly.

### Tests
- 12 new PHPUnit tests covering cross-instance isolation for item, quest,
  chapter and trade update paths (Finding #1 from the MDL Shield review).
- 13 new PHPUnit tests covering create, update, delete and instance scoping
  for items, chapters and trades, which previously had no persistence tests.

---

## [v1.3.17] — 2026-05-13

### Added
- **Stash overflow badge:** the item stash in the block sidebar now shows at
  most 5 unique items; a +N badge with a dashed border appears when the
  inventory exceeds that limit, consistent with the existing profile-page style.
- **Behat acceptance test suite:** covers modal open/close, DOM duplication,
  page redirect and string placeholder regressions across Moodle 4.5 and 5.x.

### Fixed
- **Item order consistency:** items collected at the same Unix second now
  appear in the same order across the sidebar, profile page, and filter widget.
  A stable `inv.id DESC` tiebreaker was added to all inventory SQL queries.
- **Bootstrap 4/5 compatibility:** calendar icon changed to `fa-calendar` (FA6
  Free compatible); modal date container fix prevents DOM corruption; badge row
  uses `display:flex` instead of `.show()`; `ph-help-trigger` spacing applied
  via CSS instead of BS5-only utility classes.
- **Bootstrap 4 visually-hidden fallback:** `.visually-hidden` CSS rule added
  for Moodle 4.5, where Bootstrap 4 does not define this utility class.
- **Modal tripling:** `filter_collect.js` now uses namespaced events with
  `.off().on()` to prevent handler stacking on repeated `init()` calls.

---

## [v1.3.16] — 2026-05-11

### Fixed
- **AI story and class generation broken:** `build_prompt_story` and
  `build_prompt_class_oracle` were returning a plain `string` while all API
  call helpers (`call_gemini`, `call_groq`, `call_openai_compatible`) expected
  an `array ['system' => ..., 'user' => ...]` since v1.3.8. The mismatch
  caused a `TypeError` at runtime whenever story or class generation was
  triggered; item generation was unaffected because it called the API helpers
  directly with the correct array. Both builder functions now return the same
  structured array, and `call_with_fallback` signature updated accordingly.

### Changed
- Plugin icon updated.

---

## [v1.3.15] — 2026-05-07

### Fixed
- **Quest suggestions — max level deadlock:** the suggestion engine no longer proposes a
  "Reach level N" mission for the maximum configured level. The mission would create an
  unreachable state if its XP reward was the only remaining source to cross the threshold.
  Level milestones are now suggested at 25 %, 50 % and 75 % of `max_levels` only.
- **Quest suggestions — trade milestones capped to available trades:** trade milestone steps
  (1 / 5 / 10) are now filtered against the total number of trades configured. If all trades
  are single-use, steps exceeding that count are suppressed. If at least one trade is
  unlimited the full progression is kept, since the student can accumulate many executions.
- **Drop pickup limit reset after trade:** items spent in a trade were previously deleted
  from `block_playerhud_inventory`, which reset the per-drop pickup counter to zero and
  allowed students to re-collect items indefinitely after trading them away. Consumed items
  are now retained with `source = 'consumed'`; the pickup guard counts all records
  (including consumed) so the limit is preserved. The history views show consumed items with
  a distinct yellow badge ("Consumido / Consumed") and no delete button.

### Refactored
- Drop pickup rules (limit and cooldown) extracted from the collect controller into the new
  `\block_playerhud\drop_guard` class, making the logic unit-testable independently of the
  HTTP request lifecycle.

### Tests
- New `drop_guard_test` covers seven scenarios: below-limit allowed, blocked at limit,
  blocked when limit is reached via consumed records (trade regression), mixed
  active + consumed, unlimited drops, cooldown blocking, and cooldown elapsed.
- `trade_test` updated: `test_trade_success_atomic` now asserts `source = 'consumed'`
  retention; two new tests cover consumed-item reuse prevention and drop-limit preservation.

---

## [v1.3.14] — 2026-05-07

### Added
- **All-drops overview:** new `action=alldrops` view in the Items management tab shows a
  flat paginated table of every drop across all items (item number, item name, drop name,
  code, collection limit, cooldown).
- **Distribute split button:** the Distribute Drops button is converted to a split-button
  dropdown so teachers can reach both Distribute and All Drops from the same control.
- **Group filter in ranking (teacher):** a group selector dropdown appears above the
  individual leaderboard when the course has groups; selecting a group filters the
  individual tab to show only members of that group (group ranking tab is unaffected).
- **Per-user visibility toggle (teacher):** teachers can toggle any enrolled student's
  ranking visibility directly from the leaderboard table without impersonating the student;
  the action validates capability, sesskey, and course enrolment.

---

## [v1.3.13] — 2026-05-06

### Added
- **Group ranking toggle:** new `config_enable_group_ranking` option in block settings
  (visible only when ranking is enabled); when disabled, the Groups tab is hidden from
  the leaderboard.
- **Conditional help cards:** help page cards for Items, Shop/Timers, Quests, RPG, and
  Ranking are now shown only when the corresponding feature is enabled in block settings.
- **`use_default_help` setting:** new block config option replacing the previous reset
  checkbox; when enabled (default), the help content editor is pre-populated with the
  current default HTML when the field is empty.

### Fixed
- **Leaderboard — unenrolled users excluded:** individual ranking and rank-in-sidebar no
  longer include users who have been unenrolled from the course.
- **Reports — unenrolled students excluded:** teacher reports tab now filters out
  unenrolled students.
- **SEPARATEGROUPS support in ranking:** when a course uses Separate Groups mode,
  students see only members of their own group in the individual leaderboard tab;
  teachers see all.
- **Site admins excluded from ranking and reports:** `get_admins()` is now merged into
  the capability-based exclusion list; site admins bypass `has_capability` checks
  (they appear via `CFG->siteadmins`), causing them to previously appear in rankings
  and teacher reports.
- **Reports default sort matches ranking tiebreaker:** the N. column in the reports tab
  now sorts by `currentxp DESC, timemodified ASC, lastname ASC`, consistent with the
  position students see in the ranking tab.
- **`.btn-close` style no longer bleeds into Moodle's block-config modal:** the CSS rule
  was scoped to `.block_playerhud` only, preventing accidental override of the close
  button in the native block editing drawer on `path-blocks-playerhud` pages.

### Strings changed
- `help_reset_checkbox` replaced by `help_use_default` and `help_use_default_note`
  (en / pt_br).

---

## [v1.3.12] — 2026-05-06

### Fixed
- **Item modal not opening in forum posts (filter context):** `filter_collect.js`
  was searching for `#phItemModalFilter` in the DOM but the modal HTML was
  never added there. Fixed by having `text_filter.php` append the modal HTML
  to `$text` so it lands in the DOM, and updating `filter_collect.js` to read
  strings via `M.util.get_string()` (registered server-side with
  `strings_for_js`) instead of AMD arguments, removing the dependency on a
  large `config.modalsHtml` blob that exceeded Moodle 4.5's 1024-character
  `js_call_amd` argument limit. Also applies the Bootstrap `getInstance`
  reuse pattern to prevent duplicate modal instances on repeated clicks, and
  guards against a null `lang` attribute in `toLocaleDateString`.
- **Copy button in drops table broken on HTTP:** replaced the custom
  `execCommand`-based fallback in `manage_drops.js` with Moodle's
  `core/copy_to_clipboard`, which handles both HTTPS and plain HTTP. Removed
  orphan lang strings `gen_yours` and `err_clipboard`.
- **Natural sort for quest and collection names:** replaced `strcmp()` with
  `strnatcasecmp()` in the quest and collection tabs so entries like "Nível 3"
  and "Nível 10" sort in human-expected numeric order instead of lexicographic.
- **Leaderboard — last score date shown for users with zero XP:** `timemodified`
  is set on record creation, not only on XP gain, so every enrolled user
  previously showed a timestamp before earning anything. The column now displays
  `–` when `currentxp == 0`.

---

## [v1.3.11] — 2026-05-06

### Fixed
- **Item modal not opening intermittently in Moodle 4.5 (Bootstrap 4):** when
  `openItemModal()` was called a second time on the same element, Bootstrap 4
  detected the existing instance stored in `$(el).data('bs.modal')` and
  silently ignored the `show()` call. Fixed by reusing the existing instance
  (`getInstance` in BS5, `$(el).data` in BS4) before creating a new one.
  Same fix applied to the character (`ph-char-modal`) modal.
- **ESLint `promise/no-nesting` in `manage_drops.js`:** the clipboard error
  handler used `Str.get_strings().then()` nested inside a `.catch()`. Replaced
  with strings pre-loaded via PHP `config.strings`, eliminating the nesting.

---

## [v1.3.10] — 2026-05-05

### Fixed
- **Copy button broken on HTTP:** replaced `navigator.clipboard` (unavailable
  outside HTTPS) with `core/copy_to_clipboard`, the Moodle-approved API that
  falls back to `execCommand` and works on plain HTTP (Moodle 4.5).
- **Duplicate modal on item card click:** `$(document).on()` accumulated
  handlers each time `init()` was called. Fixed with namespaced jQuery events
  (`.off()` before `.on()`), preventing double-open when the block appears
  more than once on the page.

---

## [v1.3.9] — 2026-05-05

### Added
- **Drop usage indicator in items table:** the drop button now shows the number
  of locations (📍), the total finite max-uses across all locations (🔄), and an
  infinity symbol (∞) when at least one location has unlimited drops. A legend
  explaining each icon was added to the expandable help box.

### Fixed
- **Crash when editing an item without RPG classes configured:** passing an empty
  array to a hidden form field caused `htmlspecialchars()` to fail. Fixed by
  using scalar `0` instead of `[]` when no class restriction is set.

---

## [v1.3.8] — 2026-05-05

### Added
- **Balance breakdown accordion:** the Game Economy card on the Config tab now
  includes a collapsible table listing every item and quest reward with their
  individual XP contribution (XP each × max uses per drop). Makes it easy to
  diagnose unexpected economy totals without database access.

### Improved
- **AI item generation — system-level rules:** the AI prompt for item generation
  now sends the role and rules (including the 4-word title limit) as a `system`
  instruction instead of embedding them in the user message. This makes models
  (Groq, OpenAI-compatible, Gemini) treat the rules as hard constraints, improving
  compliance with the title length restriction.

---

## [v1.3.7] — 2026-05-04

### Security
- **Capability enforcement in `get_content()`:** the block now checks
  `block/playerhud:view` before rendering any content, making the capability
  effective when restricted via the Permissions UI (previously the block rendered
  regardless of the capability setting).
- **`db/access.php` clean-up:** removed `guest` from `block/playerhud:view`
  archetypes (guests are already blocked by `isguestuser()` checks; the
  declaration was misleading). Restricted `myaddinstance` to `editingteacher` and
  `manager` — students should not be able to add the block to their personal
  Dashboard.

---

## [v1.3.6] — 2026-05-04

### Fixed
- **Quests tab:** `get_records_select` on `block_playerhud_quest_log` was keyed by
  `questid`, triggering Moodle's *"Duplicate value found in column"* debugging notice
  when a user had more than one log entry for the same quest. The query now selects `id`
  (PK) as the first column; a PHP loop builds the `$claimedrows` lookup keyed by
  `questid`, keeping the earliest claim per quest.
- **Config tab / Moove theme:** corrected visual regressions on Moodle 4.5 with the
  Moove theme (Bootstrap 4 environment):
  - Numbered rank badges (`1°/2°/3°`) now render with white text (`color: #fff` on
    `badge.bg-dark`).
  - API key input groups restore correct border-radius via new `ph-key-input-group`
    CSS class, replacing the broken BS4 `input-group-prepend/append` wrappers.
  - Description text in the API settings card uses `card-text` instead of
    `text-muted` to maintain proper contrast.
  - Advanced-config toggle anchor and hint paragraph no longer inherit `text-muted`
    colour, restoring legibility.
  - Tab anchor underlines forced by Moove's high-specificity rule
    `body.pagelayout-incourse #region-main a:not(.btn)` are now suppressed via an
    elevated selector (`0,1,3,1`) scoped to `#ph-*-tabs .nav-item a.nav-link`.

---

## [v1.3.5] — 2026-05-03

### Fixed
- Bootstrap modal opening in `view.js`, `manage_items.js`, `manage_drops.js`, and
  `filter_collect.js` now uses `document.body.appendChild()` +
  `require(['theme_boost/bootstrap/modal'])` instead of the unreliable `bootstrap`
  global and `jQuery.fn.modal()` patterns, ensuring modals open correctly on both
  Bootstrap 4 (Moodle 4.5) and Bootstrap 5 (Moodle 5.x). Obsolete
  `/* global bootstrap */` declarations removed from affected modules.

### Added
- Show/hide toggle buttons on all three API key fields (`apikey_gemini`, `apikey_groq`,
  `apikey_openai`) in the plugin configuration tab (`tab_config`). Pressing the button
  switches the input between `type="password"` and `type="text"`, making it easier for
  teachers to verify keys without leaving the page. The toggle label is localised
  (`toggle_visibility` string, EN / PT-BR).

### Strings added
- `toggle_visibility` (en / pt_br): accessible label for the show/hide API key button.

---

## [v1.3.4] — 2026-04-30

### Security
- **Medium:** `story_manager::make_choice` now validates that the submitted choice
  belongs to the player's current node before applying any side effect (karma, class
  change, item cost). Previously, any authenticated student could submit an arbitrary
  `choiceid` from the same block instance to skip story progression, saturate karma,
  switch RPG class, or mark chapters complete and claim their quest rewards without
  playing through the narrative. The fix computes the expected node from
  `rpg_progress.current_nodes` (falling back to the chapter's `is_start` node for
  first-time visitors) and throws `story_error_invalid_choice` on mismatch. Choices
  in already-completed chapters are also rejected upfront, preventing repeat reward
  farming via terminal choices.
- **Medium:** Items management table no longer emits raw HTML attribute strings via
  Mustache triple-mustache (`{{{preview_attributes}}}`). The `data-name`, `data-xp`,
  `data-image`, and `data-isimage` attributes are now rendered individually through
  escaped double-mustache placeholders (`{{preview_data_*}}`), closing an attribute
  injection path that allowed a teacher to plant JavaScript event handlers (e.g.
  `onfocus`, `autofocus`) visible to any other teacher or admin who opened the items
  management tab.
- **Medium:** OpenAI-compatible provider URL (teacher user preference and admin config)
  is now validated by `generator::is_safe_url()` before any HTTP request is made.
  The check enforces `https://` scheme and blocks loopback addresses (`localhost`,
  `127.0.0.1`, `::1`) and RFC-1918 / link-local / reserved IP ranges, preventing a
  teacher-configured endpoint from being used to probe the Moodle server's internal
  network (SSRF). Invalid URLs are silently skipped, falling through to the next
  configured provider.
- **Medium:** `controller/drops.php` `save_drop()` INSERT path now verifies that the
  supplied `itemid` belongs to the current block instance before creating the drop
  record, matching the existing validation on the UPDATE path. This closes a
  cross-instance confusion window where a teacher could forge the hidden `itemid` form
  field to create a drop pointing to an item from a different instance.
- **Medium:** `external::insert_drop_shortcode` and `external::remove_drop_shortcode`
  now verify that the block instance (`instanceid`) belongs to the course (`courseid`)
  passed in the same call, by comparing `context_block::get_course_context()->instanceid`
  against the supplied `courseid`. Previously a teacher with `manage` on Block A and
  `manageactivities` on Course B could combine both to write or remove shortcodes in
  Course B's activities using drops from Block A.
- **Low:** AI-generated item and class names are no longer concatenated directly into
  HTML strings in `manage_items.js` and `ai_oracle.js`. The success modals now use
  jQuery's `.text()` and `.appendTo()` DOM methods for AI-sourced values, and `.val()`
  for the shortcode input, eliminating the self-XSS vector in teacher-only modals.

### Changed
- `block_playerhud_inventory` query in `tab_collection` now joins `block_playerhud_items`
  and filters by `blockinstanceid`, scoping the result set explicitly to the current
  block instance (was previously filtered only by userid, with the instance scope
  enforced post-query by iteration).
- `controller/drops.php` sort and direction parameters now go through the same
  allow-list pattern used by the other management tabs (`tab_items`, `tab_quests`,
  `tab_reports`): `$sort` is validated against `['id', 'mapcode', 'maxusage',
  'respawntime', 'timecreated']` and `$dir` is normalised to `ASC`/`DESC`.
- `tab_reports.php` constructor normalises `$dir` to `ASC` or `DESC` (defaulting to
  `DESC`) instead of accepting any alphabetic string, aligning with the pattern used
  by the audit-log query inside the same class and by other management tabs.
- `manage_drops.js` drop preview now uses jQuery DOM methods (`.text()`, `.appendTo()`,
  `document.createTextNode()`) for all user-typed values (`linkTxt`, `previewTxt`,
  `previewEmo`, `currentItem.name`) instead of template-literal HTML concatenation.
  Server-sourced image URLs and emoji content (sanitised server-side) retain their
  existing `innerHTML`/template-literal form.
- Exception handler in `block_playerhud::get_content()` broadened from `\Exception`
  to `\Throwable` and log level raised from `DEBUG_DEVELOPER` to `DEBUG_NORMAL`,
  so render errors are visible in production logs instead of disappearing silently.

### Removed
- Dead stub `block_playerhud_upgrade($oldversion, $block)` removed from `lib.php`.
  The real Moodle upgrade hook (`xmldb_block_playerhud_upgrade`) lives in
  `db/upgrade.php` and was never affected.

### Tests
- `story_manager_test`: replaced `test_make_choice_does_not_duplicate_completed_chapter`
  with three targeted tests — `test_make_choice_records_chapter_completion_once`,
  `test_make_choice_throws_for_completed_chapter`, and
  `test_make_choice_throws_for_out_of_sequence_choice` — covering the new
  path-validation and completed-chapter rejection behaviour.

### Strings added
- `story_error_invalid_choice` (en / pt_br): shown when a player submits a choice
  that is not reachable from their current story position.

---

## [v1.3.3] — 2026-04-29

### Added
- Behat acceptance tests covering block access control, student gamification controls,
  and teacher management panel navigation (13 scenarios, 136 steps). Tests run on all
  CI matrix combinations via `moodle-plugin-ci behat --profile chrome`.

### Security
- **High:** `make_choice` and `preview_nav` now load story choices via a JOIN through
  `story_nodes → chapters → blockinstanceid`, preventing any student from submitting
  arbitrary choice IDs from other block instances to manipulate karma, class assignment,
  or quest completion without playing the story.
- **High (server-side):** `req_class_id` and `req_karma_min` requirements are now
  re-validated server-side in `make_choice`, mirroring the UI enforcement in
  `prepare_node_data`. Previously only the item cost was enforced on the server.
- **Medium:** `load_recap` now verifies that the requested `chapterid` belongs to the
  supplied `instanceid` before reading saved node paths, closing the cross-instance
  narrative content disclosure that was possible after a `make_choice` exploit.
- **Medium:** Drop delete, bulk-delete, form load and update in `controller/drops.php`
  now scope every operation to the verified block instance via a JOIN on
  `block_playerhud_items.blockinstanceid`, preventing a teacher with `manage` rights
  on one instance from deleting or re-parenting drops belonging to another instance.
  The `save_drop` update path additionally preserves `blockinstanceid` and `itemid`
  from the existing DB record rather than re-deriving them from form input.
- **Medium:** `controller/scenes.php` node load and update now filter by
  `['id' => $nodeid, 'chapterid' => $chapterid]`; the choices pre-load is gated by a
  `record_exists` check. This prevents a teacher from loading or overwriting story nodes
  that belong to a chapter in a different block instance.
- **Low:** Replaced all 14 occurrences of bare `unserialize(base64_decode($…->configdata))`
  with Moodle's hardened `unserialize_object()`, aligning with core's defence-in-depth
  posture against PHP object injection.
- **Low:** Removed `'noclean' => true` from `tab_rules::export_for_template`; the help
  content is now sanitised by Moodle's standard HTML purifier via `format_text` with the
  correct block context.
- **Low:** AI API keys (`apikey_gemini`, `apikey_groq`, `apikey_openai`) in admin
  settings changed from `admin_setting_configtext` to `admin_setting_configpasswordunmask`,
  masking the values by default in the administration interface.
- **Low:** CLI seed scripts (`cli/seed.php`, `cli/seed_pt_br.php`) now require an explicit
  `--password=<value>` flag (no default) and abort if `$CFG->wwwroot` does not match a
  known development pattern (`localhost`, `127.0.0.1`, `.local`, `.test`), preventing
  accidental creation of known-credential accounts on non-development sites.

### Fixed
- Chapter and scene delete modals now move themselves to `<body>` via
  `document.body.appendChild` before opening, preventing the Moodle block drawer from
  collapsing when the confirmation dialog appears.
- Chapter delete confirmation message was showing literal `&quot;{$a}&quot;` due to
  double HTML-encoding (`s()` + Mustache `{{...}}`). Replaced with a plain
  `get_string(…, $chap->title)` call so the chapter name interpolates correctly.
- Chapters without a starting scene (`is_start = 1`) are now hidden from the student
  story tab, preventing a raw `story_error_node_not_found` exception when the student
  clicked such a chapter. The management tab shows a warning badge on affected chapters.

### Added
- Lang string `chapter_no_start_warning` (EN/PT-BR): shown as a warning badge on
  chapters that have no starting scene in the teacher management view.
- Lang strings `story_error_class_required` and `story_error_karma_required` (EN/PT-BR):
  server-side enforcement messages for character and reputation gating on story choices.

### Changed
- Help text strings `help_teacher_section_classes` and `help_teacher_section_story`
  updated in both locales to replace the internal term "karma" with the player-facing
  term "reputation" / "reputação", consistent with the rest of the UI.

---

## [v1.3.2] — 2026-04-28

### Added
- Player group widget in HUD block and sidebar (soft dependency on `mod_playergroup`).

### Fixed
- XP label appended to total XP value in report KPI card.
- Tier labels updated to chapter-based progression (`tier_1` … `tier_5`).
- AI item generation no longer copies placeholder emoji into new items.
- Filter widget enforces a 6-item stash limit during session.

---

## [v1.3.1] — 2026-04-23

### Fixed
- Bootstrap 4 compatibility: accordion polyfill, replaced `gap-2` with `me-2` in templates.
- Character card modal now opens regardless of whether a description is set.
- Modal close button CSS lint issues resolved.
- HTML validation error (`div` inside `button`) in sidebar.

---

## [v1.3.0] — 2026-04-22

### Added
- Per-feature toggles for Items, Quests, RPG (characters/story), and Ranking modules.
- PHPDoc CI check added to the test pipeline.

### Changed
- Merged `feature/rpg` branch into main, shipping the full RPG system (characters,
  story engine, reputation) as part of the stable release.
- Teacher role label standardised to "Game Master" / "Mestre do Jogo".
- "Class" renamed to "Character" throughout the UI and lang strings.

---

## [v1.2.2] — 2026-04-22

### Added
- Interactive branching story engine with chapters, scenes, choices, karma/reputation
  effects, character assignment, and item costs.
- AI story generation (Gemini, Groq, OpenAI-compatible) for chapters and scenes.
- Story summary (recap) modal with chapter filter (All / Read / Unread).
- Character lore modal; character selection moved into the story flow.
- Star rating and reputation colour styles for character cards.
- English seed script (`cli/seed.php`); PT-BR seed renamed to `cli/seed_pt_br.php`.

### Fixed
- `assign_class` not updating `classid` on re-assignment.

---

## [v1.1.x] — 2026-03 / 2026-04

### Added
- Export to CSV and XLSX in the reports tab.
- AI API keys moved to per-user preferences to prevent backup leakage.
- Privacy API: `delete_data_for_user`, `export_user_data`, and user-preference provider.
- CI matrix extended: Moodle 5.0, 5.1, 5.2 (Early bird).

### Fixed
- Various coding-style fixes (PHPCS/Moodle standard compliance).
- PostgreSQL 16 service in CI for Moodle 5.2 compatibility.

---

## [v1.0.5] — 2026-02-27

### Added
- Initial stable public release on the Moodle Plugin Directory.
- XP/level system, drop collection, quest engine, leaderboard with privacy controls.
- Trading/shop system with one-time and group-restricted offers, lock-protected
  transactions.
- Full backup/restore with namespaced ID mapping and deferred resolution.
- Mobile web service support.
- Privacy API provider with `delete_data_for_user_list_in_context`.
- AMD modules for all interactive features; no inline `<script>` tags.
