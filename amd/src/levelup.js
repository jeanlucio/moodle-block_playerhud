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
 * Celebration overlay with the Huddy mascot (level-up and one-time milestones).
 *
 * @module     block_playerhud/levelup
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {get_string as getString} from 'core/str';
import {answer as answerRankingNotice} from 'block_playerhud/ranking_notice';

const OVERLAY_ID = 'ph-levelup-overlay';

/**
 * Per-type preset: which lang strings to use and whether the level number is
 * drawn over the shield in the artwork. A preset that asks for an answer (the notices
 * that classmates see the student) offers "Got it", and closing the overlay in any way
 * means the same; the ranking one also offers to leave the ranking.
 *
 * @type {Object<string, {titleKey: string, descKey: string, showNumber: boolean, answers: (boolean|undefined),
 *     leave: (boolean|undefined)}>}
 */
const PRESETS = {
    levelup: {titleKey: 'levelup_title', descKey: 'levelup_subtitle', showNumber: true},
    coin: {titleKey: 'coin_intro_title', descKey: 'coin_intro_desc', showNumber: false},
    win: {titleKey: 'win_title', descKey: 'win_desc', showNumber: false},
    firstquest: {titleKey: 'firstquest_title', descKey: 'firstquest_desc', showNumber: false},
    intro: {titleKey: 'intro_title', descKey: 'intro_desc', showNumber: false},
    ranking: {titleKey: 'ranking_notice_title', descKey: 'ranking_notice_desc', showNumber: false, answers: true, leave: true},
    profile: {titleKey: 'profile_notice_title', descKey: 'profile_notice_desc', showNumber: false, answers: true},
};

/**
 * Overlays waiting their turn: each one opens only once the previous one was closed, so a
 * milestone shown on the same page as another (a level-up and the ranking notice) is never lost.
 *
 * @type {Promise<void>}
 */
let queue = Promise.resolve();

/**
 * Removes the current overlay, if any, and detaches its listeners.
 *
 * @param {HTMLElement} overlay The overlay element to dismiss.
 */
const dismiss = (overlay) => {
    if (!overlay || !overlay.parentNode) {
        return;
    }
    document.removeEventListener('keydown', overlay.phKeyHandler);
    overlay.classList.add('ph-levelup-out');
    const previousFocus = overlay.phPreviousFocus;
    // Remove after the fade-out transition; fall back to immediate removal.
    window.setTimeout(() => {
        if (overlay.parentNode) {
            overlay.parentNode.removeChild(overlay);
        }
        // Return focus to whatever was focused before the overlay opened.
        if (previousFocus && typeof previousFocus.focus === 'function') {
            previousFocus.focus();
        }
        if (overlay.phClosed) {
            overlay.phClosed();
        }
    }, 300);
};

/**
 * Opens one overlay and resolves once the user has closed it.
 *
 * @param {Object} opts Celebration descriptor, see celebrate().
 * @return {Promise<void>}
 */
const show = async(opts) => {
    const preset = PRESETS[opts.type];
    if (!preset || !opts.image) {
        return;
    }

    const reachedLevel = parseInt(opts.level, 10);
    const showNumber = preset.showNumber && !isNaN(reachedLevel) && reachedLevel > 0;
    if (preset.showNumber && !showNumber) {
        return;
    }
    const instanceid = parseInt(opts.instanceid, 10);
    const withAnswer = Boolean(preset.answers) && !isNaN(instanceid) && instanceid > 0;
    const withLeave = withAnswer && Boolean(preset.leave);

    // Remember the focused element so it can be restored when the overlay closes.
    const previousFocus = document.activeElement;

    const descArg = preset.showNumber ? reachedLevel : undefined;
    const [title, subtitle, closeLabel, leaveLabel, okLabel] = await Promise.all([
        getString(preset.titleKey, 'block_playerhud'),
        getString(preset.descKey, 'block_playerhud', descArg),
        getString('closebuttontitle', 'moodle'),
        withLeave ? getString('ranking_notice_leave', 'block_playerhud') : '',
        withAnswer ? getString('ranking_notice_ok', 'block_playerhud') : '',
    ]);

    const titleId = `${OVERLAY_ID}-title`;
    const subtitleId = `${OVERLAY_ID}-subtitle`;

    const overlay = document.createElement('div');
    overlay.id = OVERLAY_ID;
    overlay.className = 'ph-levelup-overlay';
    overlay.phPreviousFocus = previousFocus;
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-labelledby', titleId);
    overlay.setAttribute('aria-describedby', subtitleId);

    const card = document.createElement('div');
    card.className = 'ph-levelup-card';

    const closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'ph-levelup-close';
    closeBtn.setAttribute('aria-label', closeLabel);
    closeBtn.innerHTML = '<span aria-hidden="true">&times;</span>';

    const titleEl = document.createElement('div');
    titleEl.id = titleId;
    titleEl.className = 'ph-levelup-title';
    titleEl.textContent = title;

    const figure = document.createElement('div');
    figure.className = 'ph-levelup-figure';

    const img = document.createElement('img');
    img.className = 'ph-levelup-img';
    img.src = opts.image;
    img.alt = '';

    figure.appendChild(img);

    // The level number sits over the (text-free) shield in the artwork.
    if (showNumber) {
        const number = document.createElement('span');
        number.className = 'ph-levelup-number';
        number.setAttribute('aria-hidden', 'true');
        number.textContent = `${reachedLevel}`;
        figure.appendChild(number);
    }

    const subtitleEl = document.createElement('div');
    subtitleEl.id = subtitleId;
    subtitleEl.className = 'ph-levelup-subtitle';
    subtitleEl.textContent = subtitle;

    card.appendChild(closeBtn);
    card.appendChild(titleEl);
    card.appendChild(figure);
    card.appendChild(subtitleEl);

    // The notice stays due until the student answers it, so closing it any other way also means "Got it".
    // Every other overlay just closes.
    let answered = false;
    const close = () => {
        if (withAnswer && !answered) {
            answered = true;
            answerRankingNotice(instanceid, false);
        }
        dismiss(overlay);
    };

    const focusables = [closeBtn];
    let initialFocus = closeBtn;
    if (withAnswer) {
        const actions = document.createElement('div');
        actions.className = 'ph-levelup-actions';
        if (withLeave) {
            const leaveBtn = document.createElement('button');
            leaveBtn.type = 'button';
            leaveBtn.className = 'btn btn-outline-secondary';
            leaveBtn.dataset.action = 'ranking-leave';
            leaveBtn.textContent = leaveLabel;
            leaveBtn.addEventListener('click', () => {
                leaveBtn.disabled = true;
                answered = true;
                dismiss(overlay);
                answerRankingNotice(instanceid, true);
            });
            actions.appendChild(leaveBtn);
            focusables.push(leaveBtn);
        }
        const okBtn = document.createElement('button');
        okBtn.type = 'button';
        okBtn.className = 'btn btn-primary';
        okBtn.dataset.action = 'ranking-ok';
        okBtn.textContent = okLabel;
        okBtn.addEventListener('click', () => close());
        actions.appendChild(okBtn);
        card.appendChild(actions);
        focusables.push(okBtn);
        initialFocus = okBtn;
    }

    overlay.appendChild(card);
    const closed = new Promise((resolve) => {
        overlay.phClosed = resolve;
    });
    document.body.appendChild(overlay);

    // Stays open until the user dismisses it: close button, a click on the
    // backdrop (outside the card) or the Escape key. Card clicks do not close.
    closeBtn.addEventListener('click', () => close());
    overlay.addEventListener('click', (ev) => {
        if (ev.target === overlay) {
            close();
        }
    });
    overlay.phKeyHandler = (ev) => {
        if (ev.key === 'Escape') {
            close();
        } else if (ev.key === 'Tab') {
            // Keep focus inside the card, cycling through its buttons.
            ev.preventDefault();
            const current = focusables.indexOf(document.activeElement);
            const step = ev.shiftKey ? -1 : 1;
            focusables[(current + step + focusables.length) % focusables.length].focus();
        }
    };
    document.addEventListener('keydown', overlay.phKeyHandler);

    // Trigger the entrance animation on the next frame so the transition runs,
    // then move focus into the card for keyboard users.
    window.requestAnimationFrame(() => {
        overlay.classList.add('ph-levelup-in');
        initialFocus.focus();
    });

    await closed;
};

/**
 * Shows a celebration overlay with the mascot.
 *
 * Safe to call from both an AJAX response (item collection) and a page-load
 * trigger (quest claim flash). An overlay already on screen is not replaced:
 * the new one waits until it is closed.
 *
 * @param {Object} options Celebration descriptor.
 * @param {String} options.type Preset key (e.g. 'levelup', 'coin', 'ranking').
 * @param {String} options.image Absolute URL of the mascot image.
 * @param {Number} [options.level] Reached level (required by the 'levelup' preset).
 * @param {Number} [options.instanceid] Block instance (the 'ranking' and 'profile' presets need it to record the answer).
 * @return {Promise<void>} Resolves once this overlay was closed.
 */
export const celebrate = (options) => {
    const opts = options || {};
    const previous = queue;
    queue = (async() => {
        await previous;
        try {
            await show(opts);
        } catch (error) {
            // An overlay that fails to open must not hold back the ones queued after it.
        }
    })();
    return queue;
};
