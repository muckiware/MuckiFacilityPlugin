import test from 'node:test';
import assert from 'node:assert/strict';
import { summarizeReport } from '../../src/Resources/app/administration/src/module/muwa-dump-reports/helper/summarize-report.js';
import { latestRunDiffers } from '../../src/Resources/app/administration/src/module/muwa-dump-reports/helper/latest-run.js';

const report = (skippedObjects, extra = {}) => ({
    version: 1,
    databaseName: 'shop',
    definerCheckAvailable: true,
    companionFile: 'skipped.json',
    skippedObjects,
    ...extra,
});

test('null report is unknown', () => {
    assert.deepEqual(summarizeReport(null), {
        state: 'unknown',
        skippedCount: 0,
        labels: [],
        definerCheckUnavailable: false,
    });
});

test('report without skipped objects is clean', () => {
    const summary = summarizeReport(report([]));
    assert.equal(summary.state, 'clean');
    assert.equal(summary.skippedCount, 0);
    assert.deepEqual(summary.labels, []);
});

test('one skipped view is a warning with a label', () => {
    const summary = summarizeReport(report([
        { type: 'view', name: 'frontend', table: null, errorCode: 1356, reason: 'invalid' },
    ]));
    assert.equal(summary.state, 'warning');
    assert.equal(summary.skippedCount, 1);
    assert.deepEqual(summary.labels, ['view frontend (1356)']);
});

test('triggers name their table', () => {
    const summary = summarizeReport(report([
        { type: 'trigger', name: 'trg_a', table: 'orders', errorCode: 1449, reason: 'definer' },
    ]));
    assert.deepEqual(summary.labels, ['trigger trg_a on orders (1449)']);
});

test('unavailable definer check is flagged', () => {
    assert.equal(summarizeReport(report([], { definerCheckAvailable: false })).definerCheckUnavailable, true);
    assert.equal(summarizeReport(report([])).definerCheckUnavailable, false);
});

test('latest run differs only when status or finish time differ from the reported run', () => {
    const entry = { status: 'warning', finishedAt: '2026-11-29T02:10:00+00:00' };
    assert.equal(latestRunDiffers({ ...entry, latestStatus: 'warning', latestFinishedAt: entry.finishedAt }), false);
    assert.equal(latestRunDiffers({ ...entry, latestStatus: 'skipped', latestFinishedAt: '2026-11-30T02:10:00+00:00' }), true);
    assert.equal(latestRunDiffers({ ...entry, latestStatus: 'warning', latestFinishedAt: '2026-11-30T02:10:00+00:00' }), true);
    assert.equal(latestRunDiffers({ ...entry }), false);
    assert.equal(latestRunDiffers(null), false);
});
