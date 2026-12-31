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
 * Draws the charts of the report. The numbers and labels come from the element itself.
 *
 * @module     quiz_psychometrics/charts
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import ChartJS from 'core/chartjs';
import Pending from 'core/pending';

/** Number of colours in styles.css. */
const COLOURS = 8;

/**
 * Colour of a style sheet variable, so that charts follow light and dark mode.
 *
 * @param {HTMLElement} element
 * @param {String} name
 * @returns {String}
 */
const colour = (element, name) => getComputedStyle(element).getPropertyValue('--psym-' + name).trim();

/**
 * Description of a series for Chart.js.
 *
 * @param {HTMLElement} figure
 * @param {Object} data
 * @returns {Object[]}
 */
const datasets = (figure, data) => data.series.map((series, index) => {
    const own = colour(figure, 'c' + ((series.slot ?? index) % COLOURS + 1));
    if (data.kind === 'bar') {
        return {
            label: series.label,
            data: series.data,
            backgroundColor: own,
            borderRadius: 4,
            categoryPercentage: 0.94,
            barPercentage: 0.94,
        };
    }
    return {
        label: series.label,
        data: series.data.map((y, i) => ({x: data.x[i], y})),
        borderColor: own,
        backgroundColor: own,
        borderWidth: series.bold ? 3.5 : 2,
        pointRadius: 0,
        pointHoverRadius: 5,
        tension: 0,
    };
});

/**
 * Options of an axis.
 *
 * @param {String} title
 * @param {String} ink
 * @param {String} grid
 * @param {Object} extra
 * @returns {Object}
 */
const axis = (title, ink, grid, extra) => ({
    title: {display: true, text: title, color: ink},
    ticks: {color: ink, maxRotation: 0, autoSkip: true},
    grid: {color: grid},
    ...extra,
});

/**
 * Writes the numbers of a chart into its table.
 *
 * @param {HTMLElement} target
 * @param {Object} data
 */
const fillTable = (target, data) => {
    const table = document.createElement('table');
    table.className = 'psym-table';
    const addRow = (parent, cells, heading) => {
        const row = parent.insertRow();
        cells.forEach((text, index) => {
            const cell = document.createElement(heading || index === 0 ? 'th' : 'td');
            cell.scope = heading ? 'col' : 'row';
            if (cell.tagName === 'TD') {
                cell.removeAttribute('scope');
            }
            cell.textContent = text;
            row.append(cell);
        });
    };
    addRow(table.createTHead(), [data.xlabel, ...data.series.map(series => series.label)], true);
    const body = table.createTBody();
    const format = value => typeof value === 'number' ? value.toLocaleString(document.documentElement.lang || 'en') : value;
    data.x.forEach((x, i) => addRow(body, [format(x), ...data.series.map(series => format(series.data[i]))], false));
    target.replaceChildren(table);
};

/**
 * Draws one chart.
 *
 * @param {HTMLElement} figure
 */
const draw = (figure) => {
    const data = JSON.parse(figure.dataset.chart);
    const ink = colour(figure, 'ink');
    const grid = colour(figure, 'grid');
    const line = data.kind !== 'bar';
    const x = line ? {type: 'linear', min: data.x[0], max: data.x[data.x.length - 1]} : {grid: {display: false}};
    const chart = new ChartJS(figure.querySelector('canvas'), {
        type: line ? 'line' : 'bar',
        data: {labels: line ? undefined : data.x, datasets: datasets(figure, data)},
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            interaction: {mode: 'index', intersect: false},
            plugins: {
                legend: {display: data.series.length > 1, position: 'bottom', labels: {color: ink, boxWidth: 14, boxHeight: 3}},
            },
            scales: {
                x: axis(data.xlabel, ink, grid, x),
                y: axis(data.ylabel, ink, grid, {min: data.ymin, max: data.ymax}),
            },
        },
    });
    figure.psymChart = chart;
    const details = figure.querySelector('details');
    details.addEventListener('toggle', () => {
        if (details.open) {
            fillTable(details.querySelector('[data-region="psym-table"]'), data);
        }
    });
};

/**
 * Draws all charts inside of an element that are not drawn yet.
 *
 * @param {HTMLElement} root
 */
export const render = (root) => {
    const pending = new Pending('quiz_psychometrics/charts');
    root.querySelectorAll('[data-region="psym-chart"]').forEach(figure => {
        if (!figure.psymChart) {
            draw(figure);
        }
    });
    pending.resolve();
};

/**
 * Draws the charts of the page, and again when somebody switches between light and dark.
 */
export const init = () => {
    render(document);
    new MutationObserver(() => {
        document.querySelectorAll('[data-region="psym-chart"]').forEach(figure => {
            figure.psymChart?.destroy();
            draw(figure);
        });
    }).observe(document.documentElement, {attributes: true, attributeFilter: ['data-bs-theme']});
};
