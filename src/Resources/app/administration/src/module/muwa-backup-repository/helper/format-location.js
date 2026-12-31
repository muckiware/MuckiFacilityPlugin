/**
 * Short label of where a repository lives: "Lokal", "SSH · <host>" or "S3 · <bucket>".
 * Shared by the repository list and the dashboard widget (the SSH connection / bucket come from the
 * `sshConnection` association and the `s3Bucket` field).
 *
 * @param {object} repository muwa_backup_repository entity (sshConnection association loaded)
 * @param {Function} translate the component's `$t`
 * @returns {string}
 */
export default function formatLocation(repository, translate) {
    const type = repository?.locationType ?? 'local';

    if (type === 'sftp') {
        return translate('muwa-backup-repository.location.listSsh', { host: repository.sshConnection?.host ?? '?' });
    }

    if (type === 's3') {
        return translate('muwa-backup-repository.location.listS3', { bucket: repository.s3Bucket ?? '?' });
    }

    return translate('muwa-backup-repository.location.listLocal');
}
