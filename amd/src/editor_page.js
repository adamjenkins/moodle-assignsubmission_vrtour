// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * The tour editor's page around VR room's editor: the next-step tip, "Hand in my tour" and the start card.
 *
 * The texts are in the page (assignsubmission_vrtour/editor_page), cleaned on the server; this module copies their
 * nodes and never parses HTML itself.
 *
 * @module     assignsubmission_vrtour/editor_page
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const SELECTORS = {
    tip: '[data-region="assignsubmission_vrtour-tip"]',
    tipText: '[data-region="assignsubmission_vrtour-tiptext"]',
    handin: '[data-action="assignsubmission_vrtour-handin"]',
    start: '[data-action="assignsubmission_vrtour-start"]',
    outline: '[data-region="vrroom-editor-outline"]',
    exit: '[data-region="vrroom-editor-exit"]',
    scene: '[data-action="vrroom-editor-scene"]',
    addPhoto: '[data-action="vrroom-editor-addphotoscene"]',
    addPoint: '[data-region="vrroom-editor-addbuttons"] [data-action="vrroom-editor-add"][data-kind="hotspot"]',
};

/** @var {string} The class of the amber ring on the one button the tip names. */
const CUE = 'assignsubmission_vrtour-cue';

/** @var {string} Stands for the number in the "add more points" tip. */
const NUMBER = '__N__';

/**
 * Which tip fits the tour now.
 *
 * @param {number} min Points of interest the assignment asks for.
 * @param {number} points Points of interest the tour has.
 * @returns {string} The tip's key: first, one, more or ready.
 */
const tipKey = (min, points) => {
    if (points < 1 && min > 0) {
        return 'first';
    }
    if (min - points === 1) {
        return 'one';
    }
    return min - points > 1 ? 'more' : 'ready';
};

/**
 * A copy of a tip's nodes, with its number filled in.
 *
 * @param {HTMLElement} box The tip's box, which holds the template elements.
 * @param {string} key The tip's key.
 * @param {number} missing How many points of interest are missing.
 * @returns {DocumentFragment}
 */
const tipContent = (box, key, missing) => {
    const holder = box.querySelector(`template[data-tip="${key}"]`);
    const content = document.importNode(holder.content, true);
    const walker = document.createTreeWalker(content, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
        walker.currentNode.data = walker.currentNode.data.replace(NUMBER, String(missing));
    }
    return content;
};

/**
 * Hand in: leave by the editor's own exit, which saves unsaved changes first (or asks), with a short-lived cookie that
 * sends the done page on to core's "Submit assignment" confirmation.
 *
 * @param {HTMLElement} wrap The element around the editor.
 * @param {Object} handin {cookie, cmid, path, url}
 */
const leaveToHandIn = (wrap, handin) => {
    document.cookie = `${handin.cookie}=${handin.cmid}; path=${handin.path}; max-age=120; SameSite=Lax`;
    const exit = wrap.querySelector(SELECTORS.exit);
    if (exit && !exit.classList.contains('d-none')) {
        exit.click();
    } else {
        window.location.href = handin.url;
    }
};

/**
 * Start the page.
 *
 * @param {Object} options
 * @param {string} options.wrapid Id of the element around the editor.
 * @param {number} options.min Points of interest the assignment asks for.
 * @param {number} options.points Points of interest the stored tour has.
 * @param {Object} options.handin {cookie, cmid, path, url} for "Hand in my tour".
 */
export const init = ({wrapid, min, points, handin}) => {
    const wrap = document.getElementById(wrapid);
    if (!wrap) {
        return;
    }
    const box = document.querySelector(SELECTORS.tip);
    const text = document.querySelector(SELECTORS.tipText);
    const handinButton = document.querySelector(SELECTORS.handin);
    let count = points;
    let shown = '';

    const showTip = () => {
        if (!box || !text) {
            return;
        }
        const key = tipKey(min, count);
        const missing = min - count;
        const ready = key === 'ready';
        const now = key === 'more' ? key + missing : key;
        if (now !== shown) {
            shown = now;
            text.replaceChildren(tipContent(box, key, missing));
            // A short fade and rise, so a new step is noticed (none with reduced motion: styles.css).
            box.classList.remove('is-new');
            void box.offsetWidth;
            box.classList.add('is-new');
        }
        box.classList.toggle('is-ready', ready);
        if (handinButton) {
            handinButton.classList.toggle('d-none', !ready);
        }
        const target = ready ? (handinButton || wrap.querySelector(SELECTORS.exit)) : wrap.querySelector(SELECTORS.addPoint);
        document.querySelectorAll(`.${CUE}`).forEach((el) => {
            if (el !== target) {
                el.classList.remove(CUE);
            }
        });
        if (target) {
            // No ring while the start card covers the editor.
            target.classList.toggle(CUE, !wrap.classList.contains('is-empty'));
        }
    };

    // The start card covers the editor until the editor lists a room, and comes back if every room is deleted.
    const showStartCard = () => {
        const empty = !wrap.querySelector(SELECTORS.scene);
        if (wrap.classList.contains('is-empty') !== empty) {
            wrap.classList.toggle('is-empty', empty);
            document.body.classList.toggle('assignsubmission-vrtour-empty', empty);
        }
    };

    if (handinButton) {
        handinButton.addEventListener('click', (e) => {
            e.preventDefault();
            leaveToHandIn(wrap, handin);
        });
    }
    // The start card's button opens the editor's own "New photo room".
    wrap.addEventListener('click', (e) => {
        if (e.target.closest(SELECTORS.start)) {
            e.preventDefault();
            wrap.querySelector(SELECTORS.addPhoto)?.click();
        }
    });
    // VR room's editor reports its live counts (from its 2026-11-26 prototype on).
    wrap.addEventListener('vrroom-editor:requirements', (e) => {
        (e.detail?.items || []).forEach((item) => {
            if (item.kind === 'pointsofinterest') {
                count = Number(item.count) || 0;
            }
        });
        showTip();
    });
    showTip();
    new MutationObserver(() => window.requestAnimationFrame(() => {
        showStartCard();
        showTip();
    })).observe(wrap.querySelector(SELECTORS.outline) || wrap, {childList: true, subtree: true});
};
