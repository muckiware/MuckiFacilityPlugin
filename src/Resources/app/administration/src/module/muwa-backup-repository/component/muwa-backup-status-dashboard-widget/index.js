import template from './muwa-backup-status-dashboard-widget.html.twig';
import './muwa-backup-status-dashboard-widget.scss';
import formatDuration from '../../helper/format-duration';
import formatBytes from '../../helper/format-bytes';
import formatLocation from '../../helper/format-location';
import { getNextScheduledRun } from '../../helper/format-schedule-date';

const { Component, Context } = Shopware;
const { Criteria } = Shopware.Data;

const CONFIG_DOMAIN = 'MuckiFacilityPlugin.config';
const CONFIG_KEY_SHOW_WIDGET = `${CONFIG_DOMAIN}.showDashboardWidget`;

// Last line of a successful `restic check`, see muckiware/restic integration tests.
// Same rule as PHP `Core\CheckStatus::isHealthy()`: case-insensitive "contains".
const CHECK_STATUS_SUCCESS = 'no errors were found';
// Same prefix as PHP `Services\Backup::DUMP_INCOMPLETE_PREFIX` (without the trailing ": ").
const CHECK_STATUS_WARNING_PREFIX = 'database dump incomplete';
const CHECK_STATUS_ERROR_PATTERN = /error|fatal|fail/i;
const CHECK_STATUS_LABELS = {
    success: 'muwa-backup-repository.dashboard.checkOk',
    warning: 'muwa-backup-repository.dashboard.checkWarning',
    danger: 'muwa-backup-repository.dashboard.checkError',
    info: 'muwa-backup-repository.dashboard.checkInfo'
};

/**
 * Dashboard card with the latest repository status (`muwa_backup_repository_stats`) of every
 * active backup repository — the same data the "Repository status" tab of the detail page shows.
 * The S3 mirror status has its own card, see `muwa-s3-mirror-status-dashboard-widget`.
 */
Component.register('muwa-backup-status-dashboard-widget', {

    template,

    compatConfig: Shopware.compatConfig,

    inject: [
        'repositoryFactory',
        'systemConfigApiService',
        'acl',
    ],

    data() {
        return {
            isEnabled: false,
            isLoading: false,
            backupRepositories: [],
        };
    },

    computed: {
        isVisible() {
            return this.isEnabled && this.acl.can('muwa_backup_repository.viewer');
        },

        backupRepositoryRepository() {
            return this.repositoryFactory.create('muwa_backup_repository');
        },

        backupRepositoryCriteria() {
            const criteria = new Criteria(1, 25);
            criteria.addFilter(Criteria.equals('active', true));
            criteria.addSorting(Criteria.sort('name', 'ASC'));
            criteria.addAssociation('schedule');
            criteria.addAssociation('sshConnection');
            criteria.getAssociation('backupRepositoryStats')
                .addSorting(Criteria.sort('createdAt', 'DESC'))
                .setLimit(1);

            return criteria;
        },

        statusItems() {
            return this.backupRepositories.map((backupRepository) => {
                const latestStats = backupRepository.backupRepositoryStats?.first?.() ?? null;

                return {
                    id: backupRepository.id,
                    name: backupRepository.name,
                    location: formatLocation(backupRepository, this.$t.bind(this)),
                    lastBackupAt: latestStats?.createdAt ?? null,
                    nextScheduledBackup: getNextScheduledRun(backupRepository.schedule),
                    totalSize: latestStats?.totalSize ?? null,
                    snapshotsCount: latestStats?.snapshotsCount ?? null,
                    checkStatus: latestStats?.checkStatus ?? null,
                    backupDuration: latestStats?.backupDuration ?? null,
                    hasStats: latestStats !== null,
                };
            });
        },

        statusColumns() {
            return [
                { property: 'name', label: 'muwa-backup-repository.dashboard.repositoryLabel', primary: true },
                { property: 'location', label: 'muwa-backup-repository.location.columnLabel' },
                { property: 'lastBackupAt', label: 'muwa-backup-repository.dashboard.lastBackupAtLabel' },
                { property: 'nextScheduledBackup', label: 'muwa-backup-repository.dashboard.nextScheduledBackupLabel' },
                { property: 'totalSize', label: 'muwa-backup-repository.list.totalFileRepositorySizeLabel' },
                { property: 'snapshotsCount', label: 'muwa-backup-repository.list.totalSnapshotsLabel' },
                { property: 'backupDuration', label: 'muwa-backup-repository.detail.statsBackupDurationLabel' },
                { property: 'checkStatus', label: 'muwa-backup-repository.list.CheckStatusLabel' },
            ];
        },

        dateFilter() {
            return Shopware.Filter.getByName('date');
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        async createdComponent() {
            if (!this.acl.can('muwa_backup_repository.viewer')) {
                return;
            }

            this.isEnabled = await this.loadIsEnabled();
            if (!this.isEnabled) {
                return;
            }

            await this.fetchBackupRepositories();
        },

        async loadIsEnabled() {
            try {
                const values = await this.systemConfigApiService.getValues(CONFIG_DOMAIN);
                // The admin config form stores a boolean, `bin/console system:config:set` without
                // `--json` stores the string "true" — accept both.
                const value = values?.[CONFIG_KEY_SHOW_WIDGET];
                return value === true || value === 'true';
            } catch {
                // Missing system_config:read privilege — treat the widget as switched off.
                return false;
            }
        },

        async fetchBackupRepositories() {
            this.isLoading = true;
            try {
                this.backupRepositories = await this.backupRepositoryRepository.search(
                    this.backupRepositoryCriteria,
                    Context.api,
                );
            } catch {
                this.backupRepositories = [];
            } finally {
                this.isLoading = false;
            }
        },


        isHealthyCheckStatus(checkStatus) {
            return typeof checkStatus === 'string'
                && checkStatus.toLowerCase().includes(CHECK_STATUS_SUCCESS);
        },

        checkStatusVariant(item) {
            if (!item.checkStatus) {
                return item.hasStats ? 'warning' : 'neutral';
            }
            if (this.isHealthyCheckStatus(item.checkStatus)) {
                return 'success';
            }
            if (item.checkStatus.trim().toLowerCase().startsWith(CHECK_STATUS_WARNING_PREFIX)) {
                return 'warning';
            }
            if (CHECK_STATUS_ERROR_PATTERN.test(item.checkStatus)) {
                return 'danger';
            }
            return 'info';
        },

        checkStatusLabel(item) {
            if (!item.hasStats) {
                return this.$t('muwa-backup-repository.dashboard.noStats');
            }
            if (!item.checkStatus) {
                return this.$t('muwa-backup-repository.dashboard.noCheck');
            }
            // only a short label in the grid cell, the full status text is shown in a modal
            return this.$t(CHECK_STATUS_LABELS[this.checkStatusVariant(item)] ?? CHECK_STATUS_LABELS.info);
        },

        hasCheckStatusDetails(item) {
            return typeof item.checkStatus === 'string'
                && item.checkStatus.trim() !== ''
                && !this.isHealthyCheckStatus(item.checkStatus);
        },

        formatBytes(value) {
            return formatBytes(value, this.$t.bind(this));
        },

        formatCount(value) {
            if (value === null || value === undefined) {
                return this.$t('muwa-backup-repository.detail.statsNoValue');
            }
            return value.toLocaleString();
        },

        formatNextScheduledBackup(item) {
            if (item.nextScheduledBackup === null) {
                return this.$t('muwa-backup-repository.schedule.noActiveSchedule');
            }
            return this.dateFilter(item.nextScheduledBackup, { hour: '2-digit', minute: '2-digit' });
        },

        formatDuration(seconds) {
            return formatDuration(seconds, this.$t.bind(this));
        },
    },
});
