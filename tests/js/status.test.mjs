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
 * The page that waits for a calculation in the background.
 *
 * @module     quiz_psychometrics/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {afterEach, beforeEach, mock, test} from 'node:test';
import {load, page, seen, server, settle, template, text} from './kit/moodle.mjs';

let reloads = 0;

const wait = async(ready, answer) => {
    page(template('dashboard', {waiting: true, ready, filters: {fields: [], attempts: []}, notices: [], tabs: [], cards: [], refreshfields: []}));
    reloads = 0;
    window.location.reload = () => reloads++;
    server.answers({quiz_psychometrics_get_status: answer});
    (await load('status')).init(12);
};
const pass = async(seconds) => {
    for (let i = 0; i < seconds; i++) {
        mock.timers.tick(1000);
        await settle(2);
    }
};
const link = () => document.querySelector('[data-region="psym-wait-link"]');

beforeEach(() => mock.timers.enable({apis: ['setTimeout', 'setInterval', 'Date']}));
afterEach(() => mock.timers.reset());

test('An empty page shows the results as soon as they are ready', async() => {
    let ready = false;
    await wait(false, () => ({ready}));
    await pass(12);
    assert.equal(reloads, 0);
    assert.ok(server.requests.length >= 2);
    assert.deepEqual(server.requests[0].args, {runid: 12});
    ready = true;
    await pass(12);
    assert.equal(reloads, 1);
});

test('Somebody who reads the old results is not interrupted', async() => {
    await wait(true, {ready: true});
    assert.ok(link().hidden);
    await pass(5);
    assert.equal(reloads, 0);
    assert.ok(!link().hidden);
    assert.equal(document.querySelector('[data-region="psym-wait-text"]').textContent, text('newresults'));
    const asked = server.requests.length;
    await pass(60);
    assert.equal(server.requests.length, asked);
});

for (const state of ['refused', 'down', 'garbage', 'hanging', 'loggedout']) {
    test(`Waiting goes on after the server was "${state}", without a message and without the sign-in page`, async() => {
        await wait(false, {ready: true});
        server.state = state;
        await pass(40);
        assert.ok(server.requests.length > 1, 'It asks again');
        assert.deepEqual([seen.signin, seen.exceptions, seen.alerts, reloads], [[], [], [], 0]);
        server.state = 'ok';
        await pass(60);
        assert.equal(reloads, 1);
    });
}

test('A tab in the background does not ask', async() => {
    await wait(false, {ready: true});
    document.visibilityState = 'hidden';
    await pass(90);
    assert.equal(server.requests.length, 0);
    document.visibilityState = 'visible';
    await pass(31);
    assert.equal(reloads, 1);
});
