/**
 * Summary of a database dump report for the overview grid. Pure ES module.
 */

/**
 * @typedef {{type: string, name: string, table: ?string, errorCode: (number|string), reason: string}} SkippedObject
 * @typedef {{definerCheckAvailable: boolean, companionFile: ?string, skippedObjects: SkippedObject[]}} DumpReport
 */

/**
 * @param {SkippedObject} object
 * @returns {string} e.g. "view frontend (1356)" or "trigger trg on orders (1449)"
 */
function formatLabel(object) {
    if (object.type === 'trigger' && object.table) {
        return `trigger ${object.name} on ${object.table} (${object.errorCode})`;
    }

    return `${object.type} ${object.name} (${object.errorCode})`;
}

/**
 * @param {?DumpReport} report null when the repository has no report yet
 * @returns {{state: ('clean'|'warning'|'unknown'), skippedCount: number, labels: string[], definerCheckUnavailable: boolean}}
 */
export function summarizeReport(report) {
    const definerCheckUnavailable = report?.definerCheckAvailable === false;
    if (report === null || report === undefined) {
        return { state: 'unknown', skippedCount: 0, labels: [], definerCheckUnavailable };
    }
    const skipped = report.skippedObjects ?? [];

    return {
        state: skipped.length === 0 ? 'clean' : 'warning',
        skippedCount: skipped.length,
        labels: skipped.map(formatLabel),
        definerCheckUnavailable,
    };
}
