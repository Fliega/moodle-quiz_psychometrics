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
 * Shows the effect of changes to the scoring while they are chosen.
 *
 * @module     quiz_psychometrics/simulator
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {call} from 'core/ajax';
import Pending from 'core/pending';
import {getString} from 'core/str';

/** Milliseconds without another click before the server is asked. */
const DELAY = 500;

/** Milliseconds until a request without an answer counts as failed. The server may calculate for two minutes. */
const TIMEOUT = 130000;

/** Decimals of each measure. */
const DECIMALS = {k: 0, alpha: 2, sem: 1, mean: 1, passed: 0};

/**
 * Number in the language of the page.
 *
 * @param {Number|null} value
 * @param {Number} decimals
 * @returns {String}
 */
const format = (value, decimals) => value === null ? '\u2013' : value.toLocaleString(
    document.documentElement.lang || 'en',
    {minimumFractionDigits: decimals, maximumFractionDigits: decimals}
);

/**
 * What is chosen in the form.
 *
 * @param {HTMLFormElement} form
 * @returns {Object}
 */
const scenario = (form) => {
    const drop = [...form.querySelectorAll('[data-action="psym-drop"]:checked')].map(box => Number(box.value));
    const rekey = [];
    form.querySelectorAll('tr[data-entry]').forEach(row => {
        const boxes = [...row.querySelectorAll('[data-action="psym-key"]')];
        const changed = boxes.some(box => box.checked !== box.defaultChecked);
        const options = boxes.filter(box => box.checked).map(box => Number(box.dataset.number));
        const entryid = Number(row.dataset.entry);
        row.classList.toggle('psym-changed', changed || drop.includes(entryid));
        if (changed && options.length && !drop.includes(entryid)) {
            rekey.push({entryid, options});
        }
    });
    return {drop, rekey};
};

/**
 * Writes the answer of the server into the table.
 *
 * @param {HTMLFormElement} form
 * @param {Object} result
 */
const show = async(form, result) => {
    Object.keys(DECIMALS).forEach(name => {
        const row = form.querySelector('[data-measure="' + name + '"]');
        ['before', 'after'].forEach(side => {
            row.querySelector('[data-side="' + side + '"]').textContent = format(result[side][name], DECIMALS[name]);
        });
    });
    const text = await getString('shift', 'quiz_psychometrics', {
        up: result.up,
        down: result.down,
        same: result.same,
        largest: format(result.largest, 1),
    });
    form.querySelector('[data-region="psym-shift"]').textContent = text;
};

/**
 * Starts the simulator.
 *
 * @param {Number} runid
 */
export const init = (runid) => {
    const form = document.querySelector('[data-region="psym-simulator"]');
    const status = form.querySelector('[data-region="psym-shift"]');
    const apply = form.querySelector('[data-region="psym-apply"]');
    let timer = 0;
    let latest = 0;

    const ask = async() => {
        const pending = new Pending('quiz_psychometrics/simulator');
        const number = ++latest;
        const chosen = scenario(form);
        if (apply) {
            apply.disabled = !chosen.drop.length && !chosen.rekey.length;
        }
        form.classList.add('psym-busy');
        try {
            const field = form.querySelector('[data-region="psym-pass"]');
            const pass = field.value === '' ? null : Number(field.value);
            const request = {methodname: 'quiz_psychometrics_simulate', args: {runid, ...chosen, pass}};
            const result = await call([request], true, true, false, TIMEOUT)[0];
            // Only the answer to the last question counts, a slow older one must not replace it.
            if (number === latest) {
                await show(form, result);
            }
        } catch (error) {
            if (number === latest) {
                // Without a code of Moodle it is an outage, and its message is for programmers.
                status.textContent = error.errorcode ? error.message : await getString('simulatorfailed', 'quiz_psychometrics');
            }
        } finally {
            if (number === latest) {
                form.classList.remove('psym-busy');
            }
            pending.resolve();
        }
    };
    const plan = () => {
        clearTimeout(timer);
        const pending = new Pending('quiz_psychometrics/simulator:wait');
        timer = setTimeout(() => {
            ask();
            pending.resolve();
        }, DELAY);
        window.setTimeout(() => pending.resolve(), DELAY + 50);
    };
    form.addEventListener('change', plan);
    // The boxes get their old state only after this event.
    form.addEventListener('reset', () => setTimeout(plan, 0));
    ask();
};
