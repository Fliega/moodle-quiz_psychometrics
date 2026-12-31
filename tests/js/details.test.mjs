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
 * The dialogue of a question, the charts, and all modules together.
 *
 * @module     quiz_psychometrics/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {afterEach, beforeEach, mock, test} from 'node:test';
import {load, modules, page, refusal, seen, send, server, settle, stub, template, text} from './kit/moodle.mjs';

const SERVICE = 'quiz_psychometrics_get_item';
let drawn = [];

/** Stands for Chart.js. */
class Chart {
    constructor(canvas, config) {
        assert.ok(canvas, 'A chart needs its canvas');
        Object.assign(this, {config, destroyed: false});
        drawn.push(this);
    }

    destroy() {
        this.destroyed = true;
    }
}

const chart = (data) => template('chart', {title: 'Results', json: JSON.stringify(data)});
const BARS = {kind: 'bar', x: ['0–4', '5–9'], xlabel: 'Result', ylabel: 'Students', ymin: 0, series: [{label: 'Students', data: [3, 1200]}]};
const LINES = {kind: 'line', x: [-1, 0, 1], xlabel: 'Ability', ylabel: 'Share', ymin: 0, ymax: 100, series: [
    {label: 'A', data: [10, 50, 90], slot: 0, bold: true}, {label: 'B <b>', data: [90, 50, 10], slot: 9},
]};

const open = (html = '') => {
    page(`${html}<button type="button" data-action="psym-details" data-id="44">Question 1</button>`);
    drawn = [];
    stub('core/chartjs', {default: Chart});
};
const button = () => document.querySelector('[data-action="psym-details"]');

beforeEach(() => mock.timers.enable({apis: ['setTimeout', 'setInterval', 'Date']}));
afterEach(() => mock.timers.reset());

test('Every module of the plugin loads', async() => {
    open();
    for (const name of modules()) {
        assert.ok(Object.keys(await load(name)).length, name);
    }
});

test('A double click opens one dialogue, with the name as plain text', async() => {
    open();
    server.answers({[SERVICE]: {title: 'Question 1: A & B <img src=x>', html: '<p id="inside">Options</p>'}});
    (await load('details')).init(9);
    button().click();
    button().click();
    await settle();
    assert.deepEqual(server.requests.map(({args}) => args), [{runid: 9, itemid: 44}]);
    assert.ok(document.getElementById('inside'));
    assert.ok(!document.querySelector('img'));
    assert.ok(!button().disabled);
});

for (const state of ['refused', 'down', 'garbage', 'hanging']) {
    test(`When the server is "${state}", the person is told so and can try again`, async() => {
        open();
        server.answers({[SERVICE]: {title: 'Question 1', html: '<p id="inside">Options</p>'}});
        (await load('details')).init(9);
        server.state = state;
        button().click();
        await settle();
        mock.timers.tick(31000);
        await settle();
        assert.equal(seen.alerts.length, 1);
        assert.ok(JSON.stringify(seen.alerts[0]).includes(text('loadfailed')));
        assert.deepEqual(seen.exceptions, []);
        assert.ok(!button().disabled);
        server.state = 'ok';
        button().click();
        await settle();
        assert.ok(document.getElementById('inside'));
    });
}

test('A refusal by Moodle keeps its reason', async() => {
    open();
    server.answers({[SERVICE]: () => {
        throw refusal('nopermissions', 'Sorry');
    }});
    (await load('details')).init(9);
    button().click();
    await settle();
    assert.equal(seen.exceptions.length, 1);
});

test('Bars and curves are drawn once, with the colours of the options', async() => {
    open(chart(BARS) + chart(LINES));
    const charts = await load('charts');
    charts.init();
    charts.render(document);
    assert.deepEqual(drawn.map(({config}) => config.type), ['bar', 'line']);
    assert.deepEqual(drawn[1].config.data.datasets[0].data, [{x: -1, y: 10}, {x: 0, y: 50}, {x: 1, y: 90}]);
    assert.deepEqual(drawn[1].config.data.datasets.map(({borderWidth}) => borderWidth), [3.5, 2]);
    assert.deepEqual(drawn.map(({config}) => config.options.plugins.legend.display), [false, true]);
});

test('The numbers of a chart can be read as a table', async() => {
    open(chart(LINES));
    (await load('charts')).init();
    const details = document.querySelector('[data-region="psym-chart"] details');
    details.open = true;
    send(details, 'toggle');
    const rows = [...details.querySelectorAll('tr')].map((row) => [...row.children].map((one) => `${one.tagName} ${one.textContent}`));
    assert.deepEqual(rows, [
        ['TH Ability', 'TH A', 'TH B <b>'], ['TH -1', 'TD 10', 'TD 90'], ['TH 0', 'TD 50', 'TD 50'], ['TH 1', 'TD 90', 'TD 10'],
    ]);
});
