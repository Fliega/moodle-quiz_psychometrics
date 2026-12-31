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
 * Opens the dialogue of a question.
 *
 * @module     quiz_psychometrics/details
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {call} from 'core/ajax';
import Modal from 'core/modal';
import Notification from 'core/notification';
import Pending from 'core/pending';
import {getString} from 'core/str';
import {render} from 'quiz_psychometrics/charts';

/** Milliseconds until a request without an answer counts as failed. */
const TIMEOUT = 30000;

/**
 * Loads a question and shows it.
 *
 * @param {Number} runid
 * @param {HTMLElement} button
 */
const open = async(runid, button) => {
    const pending = new Pending('quiz_psychometrics/details');
    button.disabled = true;
    try {
        const args = {runid, itemid: Number(button.dataset.id)};
        const answer = await call([{methodname: 'quiz_psychometrics_get_item', args}], true, true, false, TIMEOUT)[0];
        const title = document.createElement('span');
        title.textContent = answer.title;
        const modal = await Modal.create({
            title: title.innerHTML,
            body: answer.html,
            large: true,
            show: true,
            removeOnClose: true,
            returnElement: button,
        });
        await modal.getBodyPromise();
        // A chart needs the final width of its place, so it waits until the dialogue is visible.
        requestAnimationFrame(() => render(modal.getRoot()[0]));
    } catch (error) {
        if (error.errorcode) {
            Notification.exception(error);
        } else {
            Notification.alert(await getString('error', 'core'), await getString('loadfailed', 'quiz_psychometrics'));
        }
    } finally {
        button.disabled = false;
        pending.resolve();
    }
};

/**
 * Listens to the buttons of the table.
 *
 * @param {Number} runid
 */
export const init = (runid) => {
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-action="psym-details"]');
        if (button) {
            open(runid, button);
        }
    });
};
