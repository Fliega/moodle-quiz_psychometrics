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
 * The simulator: what is asked, what is shown, and what happens in an outage.
 *
 * @module     quiz_psychometrics/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {afterEach, beforeEach, mock, test} from 'node:test';
import {load, page, refusal, seen, send, server, settle, template, text} from './kit/moodle.mjs';

const SERVICE = 'quiz_psychometrics_simulate';
const side = (values = {}) => ({n: 40, k: 3, alpha: 0.543, sem: 24.34, mean: 50, passed: 5, ...values});
const answer = (after) => ({before: side(), after: side(after), up: 7, down: 2, same: 31, largest: -12.55});
const row = (entryid, slot, right) => ({
    entryid, slot, name: 'A & B <img src=x onerror=alert(1)>', level: 'green', levelname: 'No finding', facility: '50%', pbis: '0.40',
    hasoptions: true, options: ['Berlin', 'p<0.05', 'Bern'].map((label, number) => ({number, letter: 'ABC'[number], label, right: number === right})),
});

const open = async(result = answer({}), canapply = true) => {
    page(template('tab_simulator', {
        action: '/mod/quiz/report.php', fields: [], sesskey: 'x', canapply, pass: 50, rows: [row(101, 1, 0), row(102, 2, 1)],
        measures: ['k', 'alpha', 'sem', 'mean', 'passed'].map((name) => ({name, label: name})), log: [],
    }));
    server.answers({[SERVICE]: result});
    (await load('simulator')).init(9);
    await settle();
};
const box = (id) => document.getElementById(id);
const tick = (id, checked) => {
    box(id).checked = checked;
    send(box(id), 'change');
};
const pause = async(ms = 600) => {
    mock.timers.tick(ms);
    await settle();
};
const cell = (measure, which) => document.querySelector(`[data-measure="${measure}"] [data-side="${which}"]`).textContent;
const message = () => document.querySelector('[data-region="psym-shift"]').textContent;
const apply = () => document.querySelector('[data-region="psym-apply"]');
const busy = () => document.querySelector('[data-region="psym-simulator"]').classList.contains('psym-busy');

beforeEach(() => mock.timers.enable({apis: ['setTimeout', 'setInterval', 'Date']}));
afterEach(() => mock.timers.reset());

test('The page starts with the quiz as it is, and nothing can be applied', async() => {
    await open();
    assert.deepEqual(server.requests.map(({args}) => args), [{runid: 9, drop: [], rekey: [], pass: 50}]);
    assert.deepEqual([cell('alpha', 'before'), cell('sem', 'before'), cell('k', 'before')], ['0.54', '24.3', '3']);
    assert.ok(apply().disabled);
    assert.ok(!document.querySelector('img'));
});

test('Several clicks in a row are one question to the server', async() => {
    await open();
    tick('psym-drop-101', true);
    tick('psym-key-102-0', true);
    tick('psym-key-102-1', false);
    await pause();
    assert.equal(server.requests.length, 2);
    assert.deepEqual(server.requests[1].args, {runid: 9, drop: [101], rekey: [{entryid: 102, options: [0]}], pass: 50});
    assert.ok(!apply().disabled);
    assert.equal(message(), text('shift', undefined, {up: 7, down: 2, same: 31, largest: '-12.6'}));
});

test('A question that is left out needs no other key, and a question without any key is not sent', async() => {
    await open();
    tick('psym-drop-101', true);
    tick('psym-key-101-2', true);
    tick('psym-key-102-1', false);
    await pause();
    assert.deepEqual(server.requests.at(-1).args, {runid: 9, drop: [101], rekey: [], pass: 50});
});

test('Taking everything back asks again and blocks the button', async() => {
    await open();
    tick('psym-drop-101', true);
    await pause();
    tick('psym-drop-101', false);
    await pause();
    assert.deepEqual(server.requests.at(-1).args.drop, []);
    assert.ok(apply().disabled);
});

test('A slow older answer does not replace the newer one', async() => {
    const waiting = [];
    await open(() => new Promise((resolve) => waiting.push(resolve)));
    waiting.shift()(answer({}));
    await settle();
    tick('psym-drop-101', true);
    await pause();
    tick('psym-drop-102', true);
    await pause();
    waiting[1](answer({k: 1}));
    await settle();
    waiting[0](answer({k: 2}));
    await settle();
    assert.equal(cell('k', 'after'), '1');
    assert.ok(!busy());
});

test('Without a pass mark, nobody is counted', async() => {
    await open(answer({passed: null}));
    box('psym-pass').value = '';
    send(box('psym-pass'), 'change');
    await pause();
    assert.equal(server.requests.at(-1).args.pass, null);
    assert.equal(cell('passed', 'after'), '\u2013');
});

test('Somebody who may only look can still try', async() => {
    await open(answer({}), false);
    tick('psym-drop-101', true);
    await pause();
    assert.equal(server.requests.length, 2);
    assert.ok(!apply());
});

for (const state of ['refused', 'down', 'garbage', 'hanging']) {
    test(`An outage ("${state}") is said in plain words, the choice stays, and the next try works`, async() => {
        await open();
        server.state = state;
        tick('psym-drop-101', true);
        await pause();
        await pause(131000);
        assert.equal(message(), text('simulatorfailed'));
        assert.ok(!busy());
        assert.ok(box('psym-drop-101').checked);
        server.state = 'ok';
        tick('psym-drop-102', true);
        await pause();
        assert.notEqual(message(), text('simulatorfailed'));
    });
}

test('A refusal by Moodle is shown with its reason', async() => {
    await open(() => {
        throw refusal('simulatortoolarge', 'The quiz is too large for the simulator.');
    });
    assert.equal(message(), 'The quiz is too large for the simulator.');
    assert.deepEqual(seen.exceptions, []);
});
