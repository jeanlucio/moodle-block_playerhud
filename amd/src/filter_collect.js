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
 * Collect items via Filter Shortcodes.
 *
 * @module     block_playerhud/filter_collect
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import $ from 'jquery';
import Notification from 'core/notification';
import Ajax from 'core/ajax';
import Config from 'core/config';
import {getString, getStrings} from 'core/str';
import {toggle as toggleOverflowCard} from 'block_playerhud/overflow_card';

/**
 * Globals to hold config strings.
 */
let appStrings = {};

/**
 * Get modal elements ensuring reusability.
 *
 * @return {Object} jQuery objects for modal elements.
 */
const getModalElements = () => {
    // Look for both the camelCase id (older) and the dash-separated id (modal_item.mustache).
    let root = $('#phItemModalView, #ph-item-modal-view').first();
    let suffix = 'View';

    if (!root.length) {
        root = $('#phItemModalFilter');
        suffix = 'F';
    }

    return {
        root: root,
        title: $(`#phModalTitle${suffix}`),
        name: $(`#phModalName${suffix}`),
        desc: $(`#phModalDesc${suffix}`),
        imgContainer: $(`#phModalImageContainer${suffix}`),
        xp: $(`#phModalXP${suffix}`),
        countBadge: $(`#phModalCountBadge${suffix}`),
        date: $(`#phModalDate${suffix}`),
        dateContainer: $(`#phModalDateContainer${suffix}`),
        dropStats: $(`#phModalDropStats${suffix}`),
        dropProgress: $(`#phModalDropProgress${suffix}`),
        dropQty: $(`#phModalDropQty${suffix}`),
        dropCooldown: $(`#phModalDropCooldown${suffix}`)
    };
};

/**
 * Whether the block sidebar is on the page.
 *
 * Its module (view.js) is then loaded too and handles every item trigger, +N badge and leave button of the page, the
 * widget's included; this module leaves them alone so that each element has one handler.
 *
 * @return {Boolean}
 */
const sidebarOwnsTriggers = () => document.querySelector('.block_playerhud_sidebar') !== null;

/** @var {Number} Items a stash shows, as block_playerhud.php and the filter widget draw it. */
const STASH_LIMIT = 5;

/** @var {Number} Items the card of the +N badge lists at most, as the server draws it. */
const OVERFLOW_LIMIT = 20;

/**
 * Turns an item of the stash into an entry of the +N card, in the shape the server writes in data-overflow.
 *
 * @param {jQuery} item A .ph-mini-item of the stash.
 * @return {Object}
 */
const overflowEntry = (item) => {
    const img = item.find('img.ph-mini-item-img');
    return img.length ?
        {n: item.attr('data-name'), i: 1, u: img.attr('src')} :
        {n: item.attr('data-name'), i: 0, u: item.find('.ph-emoji').text()};
};

/**
 * Keeps a stash as the server would draw it after a collection: the 5 most recent items, then a +N badge counting the
 * items held but not shown, whose card lists them.
 *
 * @param {jQuery} stash The stash, with the collected item already first.
 * @param {Object} itemData The collected item.
 * @param {Number} shownbefore Items the stash showed before the collection.
 * @param {Boolean|null} isnew Whether the user held none of the item before, null when the answer does not say.
 * @param {Boolean} wasshown Whether the stash showed the item before the collection.
 */
const settleStash = (stash, itemData, shownbefore, isnew, wasshown) => {
    let badge = stash.children('.ph-stash-more');
    let overflow = [];
    if (badge.length) {
        try {
            overflow = JSON.parse(badge.attr('data-overflow') || '[]');
        } catch (err) {
            overflow = [];
        }
    }
    const hiddenbefore = badge.length ? (parseInt(badge.text().replace(/\D/g, ''), 10) || 0) : 0;

    // The collected item is now among the recent ones; the items it pushes out go first in the card.
    const listed = overflow.length;
    overflow = overflow.filter(entry => entry.n !== itemData.name);
    const added = isnew ?? (!wasshown && overflow.length === listed);
    const total = shownbefore + hiddenbefore + (added ? 1 : 0);
    const hidden = Math.max(0, total - STASH_LIMIT);
    const pushedout = stash.children('.ph-mini-item').not('.ph-stash-more').slice(STASH_LIMIT);
    overflow = pushedout.toArray().map(el => overflowEntry($(el))).concat(overflow).slice(0, OVERFLOW_LIMIT);
    pushedout.remove();

    if (hidden === 0) {
        badge.remove();
        return;
    }
    if (!badge.length) {
        badge = $('<div>', {'class': 'ph-mini-item ph-stash-more', 'role': 'button', 'tabindex': '0'});
    }
    badge.text(`+${hidden}`).attr({'aria-label': `+${hidden}`, 'data-overflow': JSON.stringify(overflow)}).appendTo(stash);
};

/**
 * Updates the stash (recent items) in the sidebar.
 *
 * @param {Object} itemData
 */
const updateStash = (itemData) => {
    const stashes = $('.ph-sidebar-stash, .ph-widget-stash');
    // The balance after the collection equals what it granted only when the user held none of the item before.
    const isnew = itemData.balance !== undefined && itemData.qty !== undefined ?
        Number(itemData.balance) <= Number(itemData.qty) : null;

    stashes.each(function() {
        const stash = $(this);
        stash.closest('.ph-stash-wrapper').removeClass('d-none').show();
        stash.find('.text-muted, span.small').remove();
        const shownbefore = stash.children('.ph-mini-item').not('.ph-stash-more').length;

        // Check for duplicate items by name and remove them.
        const duplicates = stash.children().filter((i, el) => $(el).attr('data-name') === itemData.name);
        const wasshown = duplicates.length > 0;
        duplicates.remove();

        const isImage = String(itemData.isimage) === '1';

        // Built via DOM methods (never string concatenation) so a stored item.image value can
        // never be interpreted as markup, regardless of what it contains.
        const content = isImage ?
            $('<img>', {src: itemData.image, alt: '', 'class': 'ph-mini-item-img rounded-0'}) :
            $('<span>', {'class': 'ph-emoji', 'aria-hidden': 'true'}).text(itemData.image);

        const newItem = $('<div>', {
            'class': 'ph-mini-item ph-item-trigger',
            'role': 'button',
            'tabindex': '0',
            'data-name': itemData.name,
            'data-xp': `${itemData.xp} ${appStrings.xp}`,
            'data-image': itemData.image,
            'data-isimage': itemData.isimage,
            'data-date': itemData.date,
            'data-timestamp': itemData.timestamp || 0,
            'title': itemData.name,
            'aria-label': itemData.name
        });

        newItem.append(`<div class="d-none ph-item-description-content">${itemData.description || ''}</div>`);
        newItem.append(content);

        newItem.hide().prependTo(stash).fadeIn();
        settleStash(stash, itemData, shownbefore, isnew, wasshown);
    });
};

/**
 * Updates the Player HUD sidebar with new stats.
 *
 * @param {Object} data Game data from server.
 * @param {Object|null} itemData Collected item data.
 */
const updateHud = (data, itemData) => {
    const containers = $('.playerhud-widget-container, .block_playerhud_sidebar');

    containers.each(function() {
        const container = $(this);

        // Update Level Classes.
        const tierRegex = /(^|\s)ph-lvl-tier-\S+/g;
        const removeTierClasses = (idx, className) => (className.match(tierRegex) || []).join(' ');

        if (container.hasClass('playerhud-widget-container')) {
            container.removeClass(removeTierClasses).addClass(data.level_class);
        }

        container.find('.ph-sidebar-grid, .progress-bar, .badge').each(function() {
            $(this).removeClass(removeTierClasses).addClass(data.level_class);
        });

        // Update Progress Bar.
        const progressBar = container.find('.progress-bar');
        progressBar.css('width', `${data.progress}%`).attr('aria-valuenow', data.progress);
        progressBar.find('.ph-progress-text').text(`${data.progress}%`);

        // Update Level Badge
        const levelBadge = container.find('.badge').filter(function() {
            const cls = $(this).attr('class') || '';
            return cls.match(/ph-lvl-tier-/) && cls.indexOf('rounded-pill') === -1 && cls.indexOf('ph-badge-ghost') === -1;
        });
        if (levelBadge.length) {
            const labelText = appStrings.level || 'Level';
            let lvlString = `${data.level}`;
            if (data.max_levels > 0) {
                lvlString += `/${data.max_levels}`;
            }
            levelBadge.text(`${labelText} ${lvlString}`);
        }

        // Update XP Text
        const xpBadge = container.find('.badge.rounded-pill').filter(function() {
            const cls = $(this).attr('class') || '';
            return cls.match(/ph-lvl-tier-/);
        });
        if (xpBadge.length) {
            let xpString = `${data.currentxp}`;
            if (data.xp_target > 0) {
                xpString += ` / ${data.xp_target}`;
            }
            xpString += ` ${appStrings.xp}`;
            if (data.is_win) {
                xpString += ' 🏆';
            }
            xpBadge.text(xpString);
        }
    });

    if (itemData) {
        updateStash(itemData);
    }
};

/**
 * Handles the collection button loading state.
 *
 * @param {Object} trigger jQuery element.
 * @param {Boolean} isLoading
 * @param {String} originalHtml
 */
const toggleLoading = (trigger, isLoading, originalHtml = '') => {
    const mode = trigger.attr('data-mode') || 'card';

    if (isLoading) {
        trigger.addClass('disabled').attr('aria-disabled', 'true');
        if (mode === 'card') {
            trigger.css('width', `${trigger.outerWidth()}px`);
            trigger.html('<i class="fa fa-spinner fa-spin" aria-hidden="true"></i>');
        } else {
            trigger.addClass('ph-opacity-50').css('pointer-events', 'none');
        }
    } else {
        trigger.removeClass('disabled').removeAttr('aria-disabled');
        if (mode === 'card') {
            trigger.css('width', '');
            trigger.html(originalHtml);
        } else {
            trigger.removeClass('ph-opacity-50').css('pointer-events', 'auto');
        }
    }
};

/**
 * Updates UI for Text or Image mode.
 *
 * @param {Object} trigger The jQuery element.
 * @param {String} mode 'text' or 'image'.
 * @param {Boolean} hasTimer If has cooldown.
 * @param {Boolean} isLimit If limit reached.
 * @param {Object} resp Response data.
 */
const updateTextOrImageUi = (trigger, mode, hasTimer, isLimit, resp) => {
    trigger.removeClass('disabled ph-opacity-50').removeAttr('aria-disabled').css('pointer-events', 'auto');

    if (hasTimer || isLimit) {
        if (mode === 'text') {
            trigger.removeAttr('href').removeClass('ph-action-collect').addClass('ph-item-details-trigger');
            trigger.css({'cursor': 'pointer', 'pointer-events': 'auto', 'opacity': '1'});

            // The label is text: text() returns it without entities, so it goes back in as a text
            // node. Putting it in an HTML string would turn an item name such as "<img ...>" into markup.
            const label = trigger.text().trim();
            if (isLimit) {
                trigger.addClass('text-success fw-bold').empty().append(
                    $('<i>', {'class': 'fa fa-check', 'aria-hidden': 'true'}),
                    document.createTextNode(` ${label}`)
                );
            } else {
                trigger.addClass('ph-text-dimmed').empty().append(
                    $('<span>', {'aria-hidden': 'true'}).text('⏳'),
                    document.createTextNode(` ${label} `),
                    $('<small>', {'class': 'ph-timer', 'data-deadline': resp.cooldown_deadline}).text('...')
                );
            }
        } else {
            const container = trigger.closest('.ph-drop-image-container');
            const imgWrapper = container.find('> div').first();
            trigger.remove();

            container.addClass('ph-item-details-trigger ph-cursor-pointer')
                     .attr({'tabindex': '0', 'role': 'button'});

            if (isLimit) {
                imgWrapper.addClass('ph-state-grayscale');
                container.append('<span class="badge bg-success rounded-circle ph-badge-bottom-right">' +
                    '<i class="fa fa-check" aria-hidden="true"></i></span>');
            } else {
                imgWrapper.addClass('ph-state-dimmed');
                container.append(`<div class="ph-timer badge bg-light text-dark border shadow-sm ph-badge-bottom-center"
                    data-deadline="${resp.cooldown_deadline}" data-no-label="1">...</div>`);
            }
        }
    } else if (mode === 'text') {
        const oldColor = trigger.css('color');
        trigger.css('color', '#198754');
        setTimeout(() => trigger.css('color', oldColor), 1000);
    }
};

/**
 * Updates UI for Card mode.
 *
 * @param {Object} trigger The jQuery element.
 * @param {Boolean} hasTimer If has cooldown.
 * @param {Boolean} isLimit If limit reached.
 * @param {Object} resp Response data.
 * @param {String} originalHtml Original button HTML.
 */
const updateCardUi = (trigger, hasTimer, isLimit, resp, originalHtml) => {
    if (hasTimer) {
        trigger.removeClass('btn-primary ph-action-collect').removeAttr('href');
        const tHtml = `⏳ <span class="ph-timer" data-deadline="${resp.cooldown_deadline}">...</span>`;
        const tBtn = $(`<div class="btn btn-light btn-sm w-100 ph-text-dimmed" tabindex="0">${tHtml}</div>`);
        trigger.replaceWith(tBtn);
        tBtn.focus();
    } else if (isLimit) {
        const collectedText = appStrings.collected || 'Collected';
        trigger.removeClass('btn-primary ph-action-collect')
            .addClass('btn-light text-success disabled border-success')
            .css('cursor', 'default').removeAttr('href')
            .html(`<i class="fa fa-check" aria-hidden="true"></i> ${collectedText}`);
        trigger.closest('.playerhud-item-card').find('.ph-item-details-trigger').focus();
    } else {
        const collectedText = appStrings.collected || 'Collected';
        trigger.removeClass('btn-primary disabled').addClass('btn-success')
            .html(`<i class="fa fa-check" aria-hidden="true"></i> ${collectedText}`).css('width', '');

        setTimeout(() => {
            trigger.removeClass('btn-success').addClass('btn-primary').html(originalHtml);
            trigger.removeAttr('aria-disabled');
            trigger.focus();
        }, 1500);
    }
};

/**
 * Refreshes the trade cards on the page that ask for the item just collected.
 *
 * The balance comes from the server (collect_item, by the rule the trade itself applies), so this
 * only redraws the owned count and swaps the trade button: process_trade.php still checks the
 * balance, the group and the one-time rule when the trade is performed.
 *
 * @param {Number} itemId Collected item ID.
 * @param {Number} balance Units of the item the user can spend now.
 */
const updateTradeCards = async(itemId, balance) => {
    const selector = `.ph-trade-widget-card[data-ph-trade-open] [data-ph-req-itemid="${Number(itemId)}"]`;
    const rows = document.querySelectorAll(selector);
    if (!rows.length) {
        return;
    }

    let ownedText;
    try {
        ownedText = await getString('trade_you_have', 'block_playerhud', balance);
    } catch (ex) {
        Notification.exception(ex);
        return;
    }
    const cards = new Set();

    rows.forEach(row => {
        row.dataset.phReqHave = String(balance);
        const enough = balance >= Number(row.dataset.phReqQty);
        const owned = row.querySelector('.ph-trade-owned');
        if (owned) {
            owned.textContent = ownedText;
            owned.classList.toggle('text-success', enough);
            owned.classList.toggle('text-danger', !enough);
        }
        cards.add(row.closest('.ph-trade-widget-card'));
    });

    cards.forEach(card => {
        const canAfford = Array.from(card.querySelectorAll('[data-ph-req-itemid]'))
            .every(row => Number(row.dataset.phReqHave) >= Number(row.dataset.phReqQty));
        const perform = card.querySelector('[data-ph-trade-action="perform"]');
        const locked = card.querySelector('[data-ph-trade-action="locked"]');
        if (perform && locked) {
            perform.hidden = !canAfford;
            locked.hidden = canAfford;
        }
    });
};

/**
 * Fires at most one celebration overlay for a collection, by priority:
 * beating the game (100%) > level-up > first PlayerCoin. The coin milestone is
 * independent of XP (coins grant none), so it never coincides with the others.
 * The notice that the first XP put the student in the ranking comes after it: the server
 * recorded it as shown, so it must not be dropped, and the overlay waits for the previous one.
 *
 * @param {Object} resp The ajax response.
 * @param {Number} instanceid Block instance the item was collected for.
 */
const triggerCelebration = (resp, instanceid) => {
    const filterCfg = window.block_playerhud_filter || {};
    const gameData = resp.game_data || {};
    const celebrations = [];

    if (gameData.won && filterCfg.winImg) {
        celebrations.push({type: 'win', image: filterCfg.winImg});
    } else if (gameData.leveled_up && filterCfg.levelupImg) {
        celebrations.push({type: 'levelup', level: gameData.level, image: filterCfg.levelupImg});
    } else if (resp.milestone === 'coin' && filterCfg.coinImg) {
        celebrations.push({type: 'coin', image: filterCfg.coinImg});
    }
    // The notice that classmates see the student: in the ranking and the profile, or in the profile alone.
    if (resp.milestone === 'ranking' || resp.milestone === 'profile') {
        celebrations.push({
            type: resp.milestone,
            image: `${Config.wwwroot}/blocks/playerhud/pix/huddy/hello.webp`,
            instanceid,
        });
    }

    if (celebrations.length && window.block_playerhud_huddy_enabled !== false) {
        require(['block_playerhud/levelup'], (Levelup) => {
            celebrations.forEach((celebration) => Levelup.celebrate(celebration));
        });
    }
};

/**
 * Process the collection result UI updates (Orchestrator).
 *
 * @param {Object} trigger The jQuery element.
 * @param {Object} resp The ajax response.
 * @param {String} originalHtml The original HTML.
 * @param {Object} strings Localized strings.
 * @param {Number} instanceid Block instance the item was collected for.
 */
const handleCollectionSuccess = (trigger, resp, originalHtml, strings, instanceid) => {
    const mode = trigger.attr('data-mode') || 'card';
    const hasTimer = (resp.cooldown_deadline && resp.cooldown_deadline > 0);
    const isLimit = resp.limit_reached;

    if (resp.item_data) {
        let container = trigger.closest('.playerhud-item-card, .ph-drop-image-container, .ph-mini-item');
        if (!container.length) {
            container = trigger;
        }

        // Refresh the modal's progress/quantity text (server-computed — see collect_item.php).
        if (resp.item_data.progress_text !== undefined) {
            container.attr('data-progress-text', resp.item_data.progress_text);
        }
        if (resp.item_data.qty_text !== undefined) {
            container.attr('data-qty-text', resp.item_data.qty_text);
        }

        // The card/image mode's own visible progress badge (server-rendered on page load) is a
        // separate element from the data-progress-text attribute above, which only feeds the
        // modal on its next open. Without this, the badge kept showing the pre-collection count
        // until the page was reloaded, even though the collection itself succeeded.
        if (resp.item_data.progress_badge_text !== undefined) {
            container.find('.ph-badge-progress').text(resp.item_data.progress_badge_text);
            container.find('.ph-badge-progress-sr').text(resp.item_data.progress_text);
        }
        const card = trigger.closest('.playerhud-item-card');
        if (card.length) {
            card.attr('data-date', resp.item_data.date);
            card.attr('data-timestamp', resp.item_data.timestamp);

            // Update XP attribute in DOM so modal reads the new value.
            card.attr('data-xp', `${resp.item_data.xp} ${appStrings.xp}`);
        }

        if (mode === 'image') {
            trigger.closest('.ph-drop-image-container').attr({
                'data-date': resp.item_data.date,
                'data-timestamp': resp.item_data.timestamp,
                'data-xp': `${resp.item_data.xp} ${appStrings.xp}`
            });
        }
    }

    if (mode === 'text' || mode === 'image') {
        updateTextOrImageUi(trigger, mode, hasTimer, isLimit, resp);
    } else {
        updateCardUi(trigger, hasTimer, isLimit, resp, originalHtml, strings);
    }

    if (resp.game_data) {
        updateHud(resp.game_data, resp.item_data);
    }

    // Cards rendered by an older filter carry no data-ph-req-* attributes and keep their page-load state.
    if (resp.item_data && resp.item_data.itemid && resp.item_data.balance !== undefined) {
        updateTradeCards(resp.item_data.itemid, resp.item_data.balance);
    }

    triggerCelebration(resp, instanceid);
};

/**
 * Helper to safely decode Base64 UTF-8 strings.
 *
 * @param {String} str Base64 string
 * @return {String} Decoded string
 */
const safeB64Decode = (str) => {
    try {
        const binString = window.atob(str);
        const bytes = Uint8Array.from(binString, (m) => m.codePointAt(0));
        return new TextDecoder().decode(bytes);
    } catch (e) {
        return '';
    }
};

/**
 * Initialize.
 */
export const init = () => {
    // Initialize synchronously from strings_for_js cache (populated by text_filter.php).
    // M.util.get_string() never throws — returns "[[key,component]]" on cache miss.
    // Handlers are registered synchronously below, so this must never throw.
    appStrings = {
        collected: M.util.get_string('collected', 'block_playerhud'),
        cooldownBadge: M.util.get_string('drop_cooldown_badge', 'block_playerhud'),
        immediate: M.util.get_string('drops_immediate', 'block_playerhud'),
        singleCollection: M.util.get_string('single_collection', 'block_playerhud'),
        error: M.util.get_string('error_connection', 'block_playerhud'),
        lastCollected: M.util.get_string('last_collected', 'block_playerhud'),
        level: M.util.get_string('level', 'block_playerhud'),
        xp: M.util.get_string('xp', 'block_playerhud'),
        noDescription: M.util.get_string('no_description', 'block_playerhud'),
        confirmTitle: M.util.get_string('confirmation', 'admin'),
        yes: M.util.get_string('yes', 'moodle'),
        cancel: M.util.get_string('cancel', 'moodle'),
        errorTitle: M.util.get_string('error', 'moodle'),
        ok: M.util.get_string('ok', 'moodle'),
    };

    // Async update via core/str for AJAX-fragment contexts (e.g. forum posts with
    // shortcodes) where strings_for_js may not yet have been processed. core/str has only
    // named exports, so a default import of it is undefined. If the request fails, the
    // synchronous M.util values above are used as-is.
    (async() => {
        try {
            const [collected, cooldownBadge, immediate, singleCollection,
                strError, lastCollected, level, xp, noDescription,
                confirmTitle, yes, cancel, errorTitle, ok] = await getStrings([
                {key: 'collected', component: 'block_playerhud'},
                {key: 'drop_cooldown_badge', component: 'block_playerhud'},
                {key: 'drops_immediate', component: 'block_playerhud'},
                {key: 'single_collection', component: 'block_playerhud'},
                {key: 'error_connection', component: 'block_playerhud'},
                {key: 'last_collected', component: 'block_playerhud'},
                {key: 'level', component: 'block_playerhud'},
                {key: 'xp', component: 'block_playerhud'},
                {key: 'no_description', component: 'block_playerhud'},
                {key: 'confirmation', component: 'admin'},
                {key: 'yes', component: 'moodle'},
                {key: 'cancel', component: 'moodle'},
                {key: 'error', component: 'moodle'},
                {key: 'ok', component: 'moodle'},
            ]);
            appStrings.collected = collected;
            appStrings.cooldownBadge = cooldownBadge;
            appStrings.immediate = immediate;
            appStrings.singleCollection = singleCollection;
            appStrings.error = strError;
            appStrings.lastCollected = lastCollected;
            appStrings.level = level;
            appStrings.xp = xp;
            appStrings.noDescription = noDescription;
            appStrings.confirmTitle = confirmTitle;
            appStrings.yes = yes;
            appStrings.cancel = cancel;
            appStrings.errorTitle = errorTitle;
            appStrings.ok = ok;
        } catch (e) {
            // The strings request failed; the M.util fallbacks remain active.
        }
    })();

    // Modal HTML is delivered via $PAGE->requires->data_for_js (no AMD arg size limit).
    // Injecting from JS into <body> bypasses HTML Purifier and ensures the modal is
    // present before AJAX-loaded forum posts render their drop shortcodes.
    const filterData = window.block_playerhud_filter || {};
    if (filterData.modalsHtml
            && !document.getElementById('phItemModalFilter')
            && !document.getElementById('ph-item-modal-view')
            && !document.getElementById('phItemModalView')) {
        document.body.insertAdjacentHTML('beforeend', filterData.modalsHtml);
    }

    const $filterModal = $('#phItemModalFilter');
    if ($filterModal.length) {
        $filterModal.appendTo('body');
    }

    $('body').off('click.phcollect').on('click.phcollect', '.js-disable-hud', function(e) {
        if (sidebarOwnsTriggers()) {
            return;
        }
        e.preventDefault();
        const url = $(this).attr('href');
        const msg = $(this).attr('data-confirm-msg');

        Notification.confirm(
            appStrings.confirmTitle,
            msg,
            appStrings.yes,
            appStrings.cancel,
            () => {
                window.location.href = url;
            }
        );
    });

    // Item Details Modal.
    // Also handles .ph-mini-item.ph-item-trigger (widget stash items) when view.js is not
    // loaded — i.e., when the block sidebar is absent on activity pages.
    /* eslint-disable complexity */
    $('body').off('click.phdetails keydown.phdetails')
        .on('click.phdetails keydown.phdetails',
            '.ph-item-details-trigger, .ph-mini-item.ph-item-trigger', function(e) {
        if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') {
            return;
        }
        e.preventDefault();

        // When the block sidebar is present, view.js is loaded and handles .ph-item-trigger.
        if ($(this).hasClass('ph-item-trigger') && sidebarOwnsTriggers()) {
            return;
        }

        const trigger = $(this);
        let container = trigger.closest('.playerhud-item-card, .ph-drop-image-container, .ph-mini-item');
        if (!container.length) {
            container = trigger;
        }

        const data = {
            name: container.attr('data-name'),
            descB64: container.attr('data-desc-b64'),
            descDirect: container.find('.ph-item-description-content').html(),
            img: container.attr('data-image'),
            isImg: container.attr('data-isimage'),
            xp: container.attr('data-xp'),
            date: container.attr('data-date'),
            timestamp: container.attr('data-timestamp'),
            progressText: container.attr('data-progress-text'),
            qtyText: container.attr('data-qty-text'),
            maxusage: container.attr('data-maxusage'),
            respawntimeStr: container.attr('data-respawntime-str')
        };

        const modalEls = getModalElements();
        if (!modalEls.root.length) {
            return;
        }

        modalEls.name.text(data.name);

        if (data.xp && data.xp !== '0' && String(data.xp).trim() !== `0 ${appStrings.xp}`) {
            const xpStr = String(data.xp);
            if (xpStr.indexOf('???') === -1) {
                const isNum = !isNaN(parseFloat(data.xp)) && isFinite(data.xp);
                // Ensure the text carries the XP unit if it is just a number.
                const xpText = isNum ? `${data.xp} ${appStrings.xp}` : data.xp;

                modalEls.xp.text(xpText).removeClass('d-none').show();

                // Force blue color (bg-primary) in filter modal, removing old styles.
                modalEls.xp.removeClass('ph-bg-teal bg-info text-dark').addClass('bg-primary text-white');
            } else {
                modalEls.xp.hide();
            }
        } else {
            modalEls.xp.hide();
        }

        if (modalEls.countBadge.length) {
            modalEls.countBadge.hide();
        }

        let descHtml = '';
        if (data.descDirect && data.descDirect.trim() !== '') {
            descHtml = data.descDirect;
        } else if (data.descB64 && data.descB64.trim() !== '') {
            descHtml = safeB64Decode(data.descB64);
        }

        if (!descHtml || descHtml.trim() === '') {
            const fallbackText = appStrings.noDescription || '- no description -';
            modalEls.desc.empty().append(
                $('<i>', {
                    'class': 'text-muted',
                    text: fallbackText
                })
            );
        } else {
            modalEls.desc.html(descHtml);
        }

        // Show stats if max usage or respawn time exists.
        let showStats = false;

        // Only display Drop stats if it is actually a Drop (Shortcode in text).
        if (data.maxusage !== undefined) {
            const maxUsage = parseInt(data.maxusage, 10);

            // 1. Progress Badge — collection count against maxUsage, or against ∞ for an
            // unlimited drop. Server-computed (utils::format_drop_progress_count()); picking
            // the right denominator is entirely server-side, so this is a plain text badge
            // either way.
            if (!isNaN(maxUsage) && data.progressText) {
                modalEls.dropProgress.text(data.progressText).show();
                showStats = true;
            } else {
                modalEls.dropProgress.hide();
            }

            // 2. Quantity Badge — the drop's own configured value-per-collection, never a
            // running total of what the student accumulated from it (see
            // utils::format_drop_qty_per_collection()). Its own dedicated slot, so it never
            // competes with the cooldown badge below regardless of maxUsage.
            if (data.qtyText) {
                modalEls.dropQty.text(data.qtyText).show();
                showStats = true;
            } else {
                modalEls.dropQty.hide();
            }

            // 3. Cooldown Badge (Single, Timer, or Immediate) — unrelated to the item-quantity
            // engine, unchanged from before it existed.
            if (maxUsage === 1) {
                const textStr = appStrings.singleCollection || 'Single collection';
                const iconHtml = '<i class="fa fa-lock me-1" aria-hidden="true"></i>';
                modalEls.dropCooldown.html(`${iconHtml}${textStr}`).show();
                showStats = true;
            } else if (data.respawntimeStr && data.respawntimeStr.trim() !== '') {
                const textStr = appStrings.cooldownBadge || 'Cooldown';
                const iconHtml = '<i class="fa fa-clock-o me-1" aria-hidden="true"></i>';
                modalEls.dropCooldown.empty()
                    .append($(iconHtml), document.createTextNode(`${textStr}: ${data.respawntimeStr}`)).show();
                showStats = true;
            } else if (maxUsage > 1 || maxUsage === 0) {
                const textStr = appStrings.immediate || 'Immediate';
                const iconHtml = '<i class="fa fa-bolt text-warning me-1" aria-hidden="true"></i>';
                modalEls.dropCooldown.html(`${iconHtml}${textStr}`).show();
                showStats = true;
            } else {
                modalEls.dropCooldown.hide();
            }
        }

        if (showStats) {
            modalEls.dropStats.removeClass('ph-display-none d-none').css('display', 'flex');
        } else {
            modalEls.dropStats.hide();
        }

        let formattedDate = data.date;
        if (data.timestamp && data.timestamp > 0) {
            const lang = ($('html').attr('lang') || 'en').replace('_', '-');
            try {
                formattedDate = new Date(parseInt(data.timestamp) * 1000).toLocaleDateString(lang, {
                    day: '2-digit', month: '2-digit', year: '2-digit'
                });
            } catch (err) { /* Ignore */ }
        }

        if (formattedDate) {
            const prefix = appStrings.lastCollected ? `${appStrings.lastCollected} ` : '';
            if (modalEls.dateContainer.length) {
                modalEls.date.text(prefix + formattedDate);
                modalEls.dateContainer.removeClass('d-none');
            } else {
                modalEls.date.find('span').text(prefix + formattedDate);
                modalEls.date.show();
            }
        } else {
            if (modalEls.dateContainer.length) {
                modalEls.dateContainer.addClass('d-none');
            } else {
                modalEls.date.hide();
            }
        }

        modalEls.imgContainer.empty();
        if (String(data.isImg) === '1') {
            modalEls.imgContainer.append($('<img>', {src: data.img, 'class': 'ph-modal-img', alt: ''}));
        } else {
            modalEls.imgContainer.append($('<span>', {
                'class': 'ph-modal-emoji',
                'aria-hidden': 'true',
                text: data.img
            }));
        }

        const modalEl = modalEls.root[0];
        document.body.appendChild(modalEl);
        require(['theme_boost/bootstrap/modal'], (BootstrapModal) => {
            const inst = (BootstrapModal.getInstance && BootstrapModal.getInstance(modalEl))
                || $(modalEl).data('bs.modal')
                || new BootstrapModal(modalEl);
            inst.show();
        });
    });
    /* eslint-enable complexity */

    // Overflow popover: clicking the +N stash badge shows hidden item thumbnails.
    $('body').off('click.phstashmore').on('click.phstashmore', '.ph-stash-more[data-overflow]', function(e) {
        if (sidebarOwnsTriggers()) {
            return;
        }
        e.stopPropagation();
        toggleOverflowCard(this);
    });
    $('body').off('keydown.phstashmore').on('keydown.phstashmore', '.ph-stash-more[data-overflow]', function(e) {
        if (sidebarOwnsTriggers()) {
            return;
        }
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            toggleOverflowCard(this);
        }
    });

    // ACTION: COLLECT ITEM.
    $('body').off('click.phaction').on('click.phaction', '.ph-action-collect', async function(e) {
        e.preventDefault();
        const trigger = $(this);

        if (trigger.hasClass('disabled') || trigger.attr('aria-disabled')) {
            return;
        }

        const originalHtml = trigger.html();
        toggleLoading(trigger, true);

        const href = trigger.attr('href');
        if (!href) {
            toggleLoading(trigger, false, originalHtml);
            return;
        }

        const urlObj = new URL(href, window.location.href);
        const params = {
            instanceid: parseInt(urlObj.searchParams.get('instanceid')),
            dropid: parseInt(urlObj.searchParams.get('dropid')),
            courseid: parseInt(urlObj.searchParams.get('courseid')),
            // Empty from an older filter_playerhud, which the server still accepts while the site runs it.
            code: urlObj.searchParams.get('code') ?? ''
        };

        if (isNaN(params.instanceid) || isNaN(params.dropid) || isNaN(params.courseid)) {
            toggleLoading(trigger, false, originalHtml);
            return;
        }

        try {
            const resp = await Ajax.call([{
                methodname: 'block_playerhud_collect_item',
                args: params
            }])[0];
            if (resp.success) {
                handleCollectionSuccess(trigger, resp, originalHtml, appStrings, params.instanceid);
                return;
            }

            toggleLoading(trigger, false, originalHtml);
            // Uses appStrings (already loaded synchronously via M.util.get_string() in init(),
            // see the "error" business rule this responds to) instead of a fresh getStrings()
            // call — a moodle_exception thrown by a business rule the student can legitimately
            // hit (e.g. the collection limit) reaches this branch as resp.success === false, and
            // must never be able to fail itself just to report that outcome.
            await Notification.alert(appStrings.errorTitle, resp.message, appStrings.ok);
        } catch (ex) {
            toggleLoading(trigger, false, originalHtml);
            Notification.exception(ex);
        }
    });
};
