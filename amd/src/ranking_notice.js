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
 * The student's answer to the notice that classmates see them: in the class ranking and in the course profile,
 * or in the profile alone when the student is not in the ranking.
 *
 * The notice stays due until the student answers it, so "Got it" and "Leave the leaderboard" both record the
 * answer. Used by the mascot's overlay and by the block's own notice when the mascot is off.
 *
 * @module     block_playerhud/ranking_notice
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import {get_string as getString} from 'core/str';
import {add as addToast} from 'core/toast';

/**
 * Records the student's answer to the notice. Either way the notice is not due any more.
 *
 * @param {Number} instanceid Block instance ID.
 * @param {Boolean} leaveranking True when the student leaves the ranking with the answer.
 * @return {Promise<void>}
 */
export const answer = async(instanceid, leaveranking) => {
    try {
        await Ajax.call([{
            methodname: 'block_playerhud_answer_ranking_notice',
            args: {instanceid, leaveranking},
        }])[0];
        if (leaveranking) {
            addToast(await getString('ranking_notice_left', 'block_playerhud'));
        }
    } catch (error) {
        Notification.exception(error);
    }
};

/**
 * Answers the block's notice in place instead of following its links, which do the same on the Leaderboard tab.
 */
export const init = () => {
    document.querySelectorAll('.ph-ranking-notice[data-instanceid]').forEach((notice) => {
        notice.addEventListener('click', async(event) => {
            const link = event.target.closest('[data-action^="ranking-"]');
            if (!link) {
                return;
            }
            event.preventDefault();
            notice.querySelectorAll('[data-action^="ranking-"]').forEach((other) => {
                other.classList.add('disabled');
                other.setAttribute('aria-disabled', 'true');
            });
            await answer(parseInt(notice.dataset.instanceid, 10), link.dataset.action === 'ranking-leave');
            notice.remove();
        });
    });
};
