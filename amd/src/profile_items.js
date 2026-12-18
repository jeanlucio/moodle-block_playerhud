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
 * Profile page item click handler for PlayerHUD.
 *
 * Opens the same item detail modal used in the student view, reusing
 * the existing modal_item template injected via AMD config.
 *
 * @module     block_playerhud/profile_items
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['jquery', 'block_playerhud/overflow_card'], ($, OverflowCard) => {

    let modalEl = null;
    let strings = {};

    /**
     * Show the Bootstrap modal.
     *
     * The Bootstrap module is required lazily (not as a top-level define
     * dependency) because eagerly loading it breaks module definition on
     * Moodle 4.5 (Bootstrap 4), which prevented the click handlers from
     * ever binding. This matches the proven pattern used in view.js.
     */
    const openModal = () => {
        if (!modalEl) {
            return;
        }
        document.body.appendChild(modalEl);
        require(['theme_boost/bootstrap/modal'], (BootstrapModal) => {
            const inst = (BootstrapModal.getInstance && BootstrapModal.getInstance(modalEl))
                || $(modalEl).data('bs.modal')
                || new BootstrapModal(modalEl);
            inst.show();
        });
    };

    /**
     * Populate and open the item modal for the given profile item element.
     *
     * @param {HTMLElement} el The clicked .ph-profile-item-clickable element.
     */
    const showItemModal = (el) => {
        const name = el.dataset.name || '';
        const isimage = el.dataset.isimage === '1';
        const imageurl = el.dataset.imageurl || '';
        const imagecontent = el.dataset.imagecontent || '';
        const description = $(el).find('.ph-item-desc-profile').html() || '';
        const timestamp = el.dataset.timestamp || '';
        const date = el.dataset.date || '';

        const $m = $(modalEl);
        $m.find('[data-region="ph-modal-name"]').text(name);
        $m.find('[data-region="ph-modal-desc"]').html(description);
        $m.find('[data-region="ph-modal-xp"]').hide().addClass('ph-display-none');
        $m.find('[data-region="ph-modal-count-badge"]').hide().addClass('ph-display-none');

        const imgCont = $m.find('[data-region="ph-modal-image-container"]');
        imgCont.empty();

        if (isimage && imageurl) {
            imgCont.append($('<img>', {
                src: imageurl,
                'class': 'ph-modal-img ph-img-contain-120',
                alt: ''
            }));
        } else if (imagecontent) {
            imgCont.append($('<span>', {
                'class': 'ph-modal-emoji ph-emoji-80',
                'aria-hidden': 'true',
                text: imagecontent
            }));
        }

        const dateEl = $m.find('[data-region="ph-modal-date"]');
        let formattedDate = '';

        if (timestamp && timestamp > 0) {
            let lang = $('html').attr('lang') || 'en';
            lang = lang.replace('_', '-');
            try {
                formattedDate = new Date(parseInt(timestamp) * 1000).toLocaleDateString(lang, {
                    day: '2-digit',
                    month: '2-digit',
                    year: '2-digit'
                });
            } catch (err) {
                formattedDate = date;
            }
        } else {
            formattedDate = date;
        }

        if (formattedDate) {
            const prefix = strings.last_collected ? `${strings.last_collected} ` : '';
            dateEl.find('span').text(prefix + formattedDate);
            dateEl.show().removeClass('ph-display-none');
        } else {
            dateEl.hide();
        }

        openModal();
    };

    /**
     * Initialize click and keyboard handlers on all profile items.
     *
     * The profile modal uses a dedicated id (ph-item-modal-profile) so it never
     * collides with the block's own #ph-item-modal-view when the block is also
     * rendered in the page sidebar. Looking it up by id (instead of scoping to
     * .ph-profile-wrap) is resilient to themes such as Moove that hoist .modal
     * elements out of their original container on page load.
     *
     * @param {Object} config Optional config object with strings.
     */
    const init = (config) => {
        if (config && config.strings) {
            strings = config.strings;
        }
        modalEl = document.getElementById('ph-item-modal-profile');
        if (!modalEl) {
            return;
        }

        document.querySelectorAll('.ph-profile-item-clickable').forEach((el) => {
            el.addEventListener('click', (e) => {
                e.stopPropagation();
                showItemModal(el);
            });
            el.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    showItemModal(el);
                }
            });
        });

        const moreEl = document.querySelector('.ph-profile-wrap .ph-profile-more[data-overflow]');
        if (moreEl) {
            const openOverflow = (e) => {
                e.stopPropagation();
                OverflowCard.toggle(moreEl);
            };

            moreEl.addEventListener('click', openOverflow);
            moreEl.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    openOverflow(e);
                }
            });
        }
    };

    return {init};
});
