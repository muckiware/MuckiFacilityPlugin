import template from './muwa-backup-repository-list.html.twig';
import './muwa-backup-repository-list.scss';
import { getNextScheduledRun } from '../../helper/format-schedule-date';
import formatLocation from '../../helper/format-location';

const { Component, Mixin } = Shopware;
const { Criteria } = Shopware.Data;

const CHECK_STATUS_OK = 'no errors were found';
// Same prefix as PHP `Services\Backup::DUMP_INCOMPLETE_PREFIX` (without the trailing ": ").
const CHECK_STATUS_WARNING_PREFIX = 'database dump incomplete';
const RUN_POLL_ACTIVE_MS = 5000;
const RUN_POLL_IDLE_MS = 30000;
const ACTIVE_RUN_STATUSES = ['waiting', 'running'];
const RUN_VARIANTS = {
    waiting: 'neutral',
    running: 'info',
    succeeded: 'success',
    warning: 'warning',
    failed: 'danger',
    aborted: 'danger',
    skipped: 'warning'
};

Component.register('muwa-backup-repository-list', {

    template,

    inject: [
        'repositoryFactory',
        'acl'
    ],

    mixins: [
        Mixin.getByName('notification'),
        Mixin.getByName('listing')
    ],

    data() {

        return {
            backupRepository: null,
            isLoading: true,
            total: 0,
            limit: 25,
            showAddModal: false,
            showDeleteModal: false,
            runStatus: {},
            runPollTimer: null,
            httpClient: null,
            requestRunStatus: '/_action/muwa/backup/runs/status',
            requestUnlock: '/_action/muwa/repository/unlock/',
            unlockingRepositoryId: null
        };
    },

    metaInfo() {

        return {
            title: this.$createTitle()
        };
    },

    computed: {

        columns() {
            return this.getColumns();
        },

        repository() {
            return this.getRepository();
        },

        dateFilter() {
            return Shopware.Filter.getByName('date');
        },

        tab() {
            return this.$route.params.tab || 'repositoryList';
        },
    },

    methods: {

        locationLabel(item) {
            return formatLocation(item, this.$t.bind(this));
        },

        getColumns() {
            return [
                {
                    property: 'name',
                    dataIndex: 'name',
                    label: this.$t('muwa-backup-repository.list.column-internal-name'),
                    allowResize: true,
                    primary: true
                }, {
                    property: 'location',
                    label: this.$t('muwa-backup-repository.location.columnLabel'),
                    sortable: false,
                    allowResize: true
                }, {
                    property: 'active',
                    dataIndex: 'active',
                    label: this.$t('muwa-backup-repository.list.column-active'),
                    allowResize: true
                }, {
                    property: 'backupRunStatus',
                    label: this.$t('muwa-backup-repository.list.column-backup-run-status'),
                    sortable: false,
                    allowResize: true
                }, {
                    property: 'checkStatus',
                    dataIndex: 'checkStatus',
                    label: this.$t('muwa-backup-repository.list.column-check-status'),
                    allowResize: true,
                    sortable: false
                }, {
                    property: 'lastBackupAt',
                    dataIndex: 'lastBackupAt',
                    label: this.$t('muwa-backup-repository.list.column-last-backup-at'),
                    allowResize: true,
                    sortable: false
                }, {
                    property: 'nextScheduledBackup',
                    dataIndex: 'nextScheduledBackup',
                    label: this.$t('muwa-backup-repository.list.column-next-scheduled-backup'),
                    allowResize: true,
                    sortable: false
                }, {
                    property: 'createdAt',
                    dataIndex: 'createdAt',
                    label: this.$t('muwa-backup-repository.list.column-created-at'),
                    allowResize: true
                }, {
                    property: 'updatedAt',
                    dataIndex: 'updatedAt',
                    label: this.$t('muwa-backup-repository.list.column-updated-at'),
                    allowResize: true
                }];
        },

        getApiHeader() {
            return {
                Accept: 'application/vnd.api+json',
                Authorization: `Bearer ${ Shopware.Context.api.authToken.access }`,
                'Content-Type': 'application/json'
            };
        },

        hasActiveRun() {
            return Object.values(this.runStatus).some((run) => ACTIVE_RUN_STATUSES.includes(run?.status));
        },

        getRun(item) {
            return this.runStatus[item.id] ?? null;
        },

        getRunVariant(status) {
            return RUN_VARIANTS[status] ?? 'neutral';
        },

        isRunActive(run) {
            return ACTIVE_RUN_STATUSES.includes(run?.status);
        },

        formatRunStep(run) {
            if (!run.step) {
                return '';
            }
            if (run.step === 'files' && run.stepTotal) {
                return this.$t('muwa-backup-repository.run.step.files', {
                    current: run.stepCurrent ?? 0,
                    total: run.stepTotal
                });
            }
            return this.$t('muwa-backup-repository.run.step.' + run.step);
        },

        loadRunStatus() {
            return this.httpClient.get(this.requestRunStatus, { headers: this.getApiHeader() }).then((response) => {
                this.applyRunStatus(response?.data?.runs ?? {});
            }).catch((exception) => {
                // no notification on every tick
                console.warn('Could not load backup run status', exception);
            }).finally(() => {
                this.scheduleRunPoll();
            });
        },

        applyRunStatus(runs) {
            let finishedNow = false;

            Object.keys(runs).forEach((repositoryId) => {
                const before = this.runStatus[repositoryId];
                const wasActive = !!before && ACTIVE_RUN_STATUSES.includes(before.status);
                if (wasActive && !ACTIVE_RUN_STATUSES.includes(runs[repositoryId].status)) {
                    finishedNow = true;
                }
            });

            // replaces the whole map, so repositories without a run anymore disappear
            this.runStatus = { ...runs };

            if (finishedNow) {
                this.getList();
            }
        },

        scheduleRunPoll() {
            this.clearRunPollTimer();
            if (this.tab !== 'repositoryList' || document.hidden || this.runPollStopped) {
                return;
            }
            this.runPollTimer = setTimeout(() => {
                this.runPollTimer = null;
                this.loadRunStatus();
            }, this.hasActiveRun() ? RUN_POLL_ACTIVE_MS : RUN_POLL_IDLE_MS);
        },

        clearRunPollTimer() {
            if (this.runPollTimer !== null) {
                clearTimeout(this.runPollTimer);
                this.runPollTimer = null;
            }
        },

        startRunPoll() {
            this.runPollStopped = false;
            this.clearRunPollTimer();
            if (this.tab !== 'repositoryList' || document.hidden) {
                return;
            }
            this.loadRunStatus();
        },

        stopRunPoll() {
            this.runPollStopped = true;
            this.clearRunPollTimer();
        },

        onVisibilityChange() {
            if (document.hidden) {
                this.clearRunPollTimer();
                return;
            }
            this.startRunPoll();
        },

        getLatestCheck(item) {
            if (!item.backupRepositoryChecks || item.backupRepositoryChecks.length === 0) {
                return null;
            }

            return item.backupRepositoryChecks[0];
        },

        isCheckStatusOk(item) {
            const latestCheck = this.getLatestCheck(item);

            return latestCheck !== null && latestCheck.checkStatus === CHECK_STATUS_OK;
        },

        isCheckStatusWarning(item) {
            const latestCheck = this.getLatestCheck(item);

            if (latestCheck === null || typeof latestCheck.checkStatus !== 'string') {
                return false;
            }

            return latestCheck.checkStatus.trim().toLowerCase().startsWith(CHECK_STATUS_WARNING_PREFIX);
        },

        getLatestStats(item) {
            if (!item.backupRepositoryStats || item.backupRepositoryStats.length === 0) {
                return null;
            }

            return item.backupRepositoryStats[0];
        },

        formatNextScheduledBackup(item) {
            // an inactive repository never runs scheduled
            const nextRun = item.active ? getNextScheduledRun(item.schedule) : null;
            if (nextRun === null) {
                return this.$t('muwa-backup-repository.schedule.noActiveSchedule');
            }
            return this.dateFilter(nextRun, { hour: '2-digit', minute: '2-digit' });
        },

        getRepository() {
            return this.repositoryFactory.create('muwa_backup_repository');
        },

        getList() {
            this.isLoading = true;

            const criteria = new Criteria();
            // respects the listing state (column sorting, paging), the list reloads itself when a run ends
            criteria.setPage(this.page);
            criteria.setLimit(this.limit);
            criteria.addSorting(Criteria.sort(this.sortBy || 'createdAt', this.sortBy ? this.sortDirection : 'DESC'));
            criteria.setTerm(this.term);
            criteria.addAssociation('backupRepositoryChecks');
            criteria.addAssociation('schedule');
            criteria.addAssociation('sshConnection');
            criteria.getAssociation('backupRepositoryChecks').addSorting(Criteria.sort('createdAt', 'DESC'));
            criteria.getAssociation('backupRepositoryStats')
                .addSorting(Criteria.sort('createdAt', 'DESC'))
                .setLimit(1);

            this.repository.search(criteria, Shopware.Context.api).then((response) => {

                this.backupRepository = response;
                this.total = response.total;
                this.isLoading = false;
            });
        },
        updateTotal({ total }) {
            this.total = total;
        },

        onUnlock(item) {
            if (this.unlockingRepositoryId !== null) {
                return Promise.resolve();
            }
            this.unlockingRepositoryId = item.id;
            const name = item.name ?? '';

            return this.httpClient.post(this.requestUnlock + item.id, {}, { headers: this.getApiHeader() }).then(() => {
                this.createNotificationSuccess({
                    title: this.$t('global.default.success'),
                    message: this.$t('muwa-backup-repository.list.unlockSuccess', { name })
                });
            }).catch(() => {
                this.createNotificationError({
                    title: this.$t('global.default.error'),
                    message: this.$t('muwa-backup-repository.list.unlockError', { name })
                });
            }).finally(() => {
                this.unlockingRepositoryId = null;
            });
        },

        onDelete(id) {
            this.showDeleteModal = id;
        },

        onCloseDeleteModal() {
            this.showDeleteModal = false;
        },

        onConfirmDelete(item) {
            this.showDeleteModal = false;

            this.repository.delete(item.id, Shopware.Context.api).then(() => {
                this.getList();
            });
        }
    },

    watch: {
        tab(newTab) {
            if (newTab === 'repositoryList') {
                this.startRunPoll();
                return;
            }
            this.stopRunPoll();
        }
    },

    created() {

        this.httpClient = Shopware.Application.getContainer('init').httpClient;
        this.runPollStopped = false;
        document.addEventListener('visibilitychange', this.onVisibilityChange);
        this.startRunPoll();

        if(this.$route.params.tab === undefined) {
            this.$router.push({ name: 'muwa.backup.repository.index', params: { tab: 'repositoryList' } });
        }
    },

    beforeUnmount() {
        this.stopRunPoll();
        document.removeEventListener('visibilitychange', this.onVisibilityChange);
    }
});
