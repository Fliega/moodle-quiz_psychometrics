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
 * Waits for the end of a calculation in the background.
 *
 * @module     quiz_psychometrics/status
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {call} from 'core/ajax';
import {getString} from 'core/str';

/** Milliseconds until a question without an answer counts as failed. */
const TIMEOUT = 20000;

/** Milliseconds between two questions to the server, growing up to the last value. */
const PAUSES = [4000, 6000, 10000, 15000, 30000];

/**
 * Shows the new results: at once on an empty page, on request when somebody is already reading the old ones.
 *
 * @param {HTMLElement} region
 */
const finish = async(region) => {
    if (!region.dataset.results) {
        window.location.reload();
        return;
    }
    const link = region.querySelector('[data-region="psym-wait-link"]');
    link.href = window.location.href;
    link.hidden = false;
    region.classList.add('psym-ready');
    region.querySelector('[data-region="psym-wait-text"]').textContent = await getString('newresults', 'quiz_psychometrics');
};

/**
 * Starts asking.
 *
 * @param {Number} runid
 */
export const init = (runid) => {
    const region = document.querySelector('[data-region="psym-wait"]');
    let round = 0;
    const ask = async() => {
        let ready = false;
        // Nobody looks at a tab in the background, so it does not ask.
        if (!document.hidden) {
            try {
                // With the login of the person, but without keeping it alive: after its end the request is refused, and nobody is
                // sent to the sign-in page while reading.
                const request = {methodname: 'quiz_psychometrics_get_status', args: {runid}};
                ready = (await call([request], true, true, true, TIMEOUT)[0]).ready;
            } catch (error) {
                // The next round may work again. After an ended session the page stays readable.
                ready = false;
            }
        }
        if (ready) {
            finish(region);
            return;
        }
        round = Math.min(round + 1, PAUSES.length - 1);
        setTimeout(ask, PAUSES[round]);
    };
    setTimeout(ask, PAUSES[0]);
};
