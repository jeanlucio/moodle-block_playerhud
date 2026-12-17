# 🏆 Group Ranking Behavior

When the group ranking is enabled, each group's average XP is calculated **only from members who are actively participating** — the same students classmates see in the individual ranking:

* **Gamification enabled** (`enable_gamification = 1`)
* **Ranking visible** (`ranking_visibility = 1`)
* **Already has XP and has answered the notice** saying that classmates see them in the ranking
* **Active enrolment** in the course, as a student (whoever manages the block is not counted)

Every other member is completely excluded from the group's sum and count, and a group where nobody meets these conditions is not listed. The rule is the same for students and teachers, so everyone sees the same average. The denominator used to calculate the average reflects only the number of active participants, not the total group size.

**Group visibility:** the ranking follows the visibility set in each Moodle group. A student does not see the name of a hidden group, nor who takes part in a group where each member sees only their own membership; neither kind appears in the group ranking for students, because the member count and the average would speak of the other members. Teachers, who may see hidden groups, still see them all.

**Practical implication:** a group with many opted-out members may show a higher average than expected, because the average is computed over a smaller subset. Teachers should be aware that a group's displayed average does not represent all enrolled members — only those actively participating in the ranking.

### Integration with PlayerGroup

The group ranking reads directly from Moodle's native group tables (`{groups}` / `{groups_members}`). It works with **any** Moodle group — whether created manually by a teacher or automatically via the **PlayerGroup** activity module.

When **PlayerGroup** (`mod_playergroup`) is installed alongside PlayerHUD, an additional integration activates **inside the HUD header** (not the ranking tab): the student's group badge, group name, member count, and capacity (e.g. `3/5`) are displayed at the top of the block. This information is fetched via PlayerGroup's public API (`\mod_playergroup\api\group_info`) and is only available for groups created through PlayerGroup activities — manually created Moodle groups are not shown there.

The two features are independent:

| Scenario | Group Ranking tab | HUD header group info |
|---|---|---|
| No PlayerGroup installed | ✅ Works with any Moodle group | — Not shown |
| PlayerGroup installed, student has a PlayerGroup group | ✅ Group appears in ranking | ✅ Badge + name + slots displayed |
| PlayerGroup installed, student is in a manual group only | ✅ Group appears in ranking | — Not shown (manual groups not in PlayerGroup API) |

### Student in more than one PlayerGroup group

A course can host multiple **PlayerGroup** activity instances, each with its own grouping.
Within a single instance a student can only belong to one group, but nothing stops them from
joining a group in each different instance within the same course.

When that happens, the HUD header shows the group the student **joined most recently** (the
highest `timeadded` in the `groups_members` table), not a "primary" group or one tied to a
specific instance. The Group Ranking tab has no such limitation — since it reads directly from
Moodle's native group tables, all of the student's groups appear normally.
