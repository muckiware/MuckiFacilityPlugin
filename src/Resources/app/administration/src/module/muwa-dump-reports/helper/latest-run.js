/**
 * Comparison of the reported run with the latest finished run of a repository. Pure ES module.
 */

/**
 * @param {?{status: ?string, finishedAt: ?string, latestStatus: ?string, latestFinishedAt: ?string}} entry
 * @returns {boolean} true if a later run (e.g. skipped, or failed before the dump) finished after the reported one
 */
export function latestRunDiffers(entry) {
    if (!entry || !entry.latestStatus) {
        return false;
    }

    return entry.latestStatus !== entry.status || (entry.latestFinishedAt ?? null) !== (entry.finishedAt ?? null);
}
