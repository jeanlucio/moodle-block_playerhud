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
 * Floating card with the thumbnails of the items hidden behind a +N badge.
 *
 * The sidebar block, the filter widget and the profile page share it.
 *
 * @module     block_playerhud/overflow_card
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const CARD_ID = 'ph-overflow-card';

/**
 * Removes the open card, if any.
 *
 * @param {Event} e The event that closes it.
 */
const close = (e) => {
    const card = document.getElementById(CARD_ID);
    // A click on the badge that opened the card is left to the badge, which toggles it.
    if (card && !(e.type === 'click' && card.phTrigger.contains(e.target))) {
        card.remove();
    }
};

// One pair of listeners for every card the page opens, added once when the module loads: adding a pair per
// card left one behind each time the card was closed by its own badge, which stops the click from bubbling.
document.addEventListener('click', close);
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        close(e);
    }
});

/**
 * Opens the card of a +N badge, or closes it when that badge's card is already open.
 *
 * @param {HTMLElement} trigger The badge, holding the items as JSON in data-overflow.
 */
export const toggle = (trigger) => {
    let items;
    try {
        items = JSON.parse(trigger.dataset.overflow);
    } catch (err) {
        return;
    }
    if (!items || !items.length) {
        return;
    }

    const existing = document.getElementById(CARD_ID);
    if (existing) {
        existing.remove();
        if (existing.phTrigger === trigger) {
            return;
        }
    }

    const card = document.createElement('div');
    card.id = CARD_ID;
    card.className = 'ph-overflow-card';
    card.phTrigger = trigger;

    const grid = document.createElement('div');
    grid.className = 'ph-overflow-grid';

    items.forEach(item => {
        const thumb = document.createElement('div');
        thumb.className = 'ph-overflow-thumb';
        thumb.title = item.n;

        if (item.i === 1) {
            const img = document.createElement('img');
            img.src = item.u;
            img.alt = '';
            img.className = 'ph-overflow-img';
            thumb.appendChild(img);
        } else {
            const span = document.createElement('span');
            span.className = 'ph-overflow-emoji';
            span.setAttribute('aria-hidden', 'true');
            span.textContent = item.u;
            thumb.appendChild(span);
        }
        grid.appendChild(thumb);
    });

    card.appendChild(grid);
    document.body.appendChild(card);

    const cr = card.getBoundingClientRect();
    const tr = trigger.getBoundingClientRect();
    let top = tr.top - cr.height - 8;
    let left = tr.left + (tr.width / 2) - (cr.width / 2);

    if (top < 8) {
        top = tr.bottom + 8;
    }
    if (left < 8) {
        left = 8;
    }
    if (left + cr.width > window.innerWidth - 8) {
        left = window.innerWidth - cr.width - 8;
    }

    card.style.top = `${top}px`;
    card.style.left = `${left}px`;
};
