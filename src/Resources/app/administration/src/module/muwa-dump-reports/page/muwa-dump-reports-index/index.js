import template from './muwa-dump-reports-index.html.twig';
import './muwa-dump-reports-index.scss';
import { summarizeReport } from '../../helper/summarize-report';
import { latestRunDiffers } from '../../helper/latest-run';

const { Component, Mixin } = Shopware;

const API_PATH = '/_action/muwa/backup/dump-reports';

/**
 * Read-only overview of the latest database dump report per backup repository. By default only
 * repositories with skipped objects (or without a report) are listed.
 */
Component.register('muwa-dump-reports-index', {

    template,

    compatConfig: Shopware.compatConfig,

    mixins: [
        Mixin.getByName('notification'),
    ],

    metaInfo() {
        return {
            title: this.$createTitle(),
        };
    },

    data() {
        return {
            reports: [],
            showAll: false,
            isLoading: false,
            httpClient: null,
        };
    },

    computed: {
        rows() {
            return this.reports.map((entry) => ({
                ...entry,
                id: entry.repositoryId,
                summary: summarizeReport(entry.report),
                latestRunDiffers: latestRunDiffers(entry),
            }));
        },

        visibleRows() {
            if (this.showAll) {
                return this.rows;
            }

            return this.rows.filter((row) => row.summary.state !== 'clean');
        },

        definerCheckUnavailable() {
            return this.rows.some((row) => row.summary.definerCheckUnavailable);
        },

        columns() {
            return [
                { property: 'repositoryName', label: 'muwa-dump-reports.columns.repository', primary: true },
                { property: 'status', label: 'muwa-dump-reports.columns.status' },
                { property: 'finishedAt', label: 'muwa-dump-reports.columns.finishedAt' },
                { property: 'skippedObjects', label: 'muwa-dump-reports.columns.skippedObjects', sortable: false },
                { property: 'companionFile', label: 'muwa-dump-reports.columns.companionFile', sortable: false },
            ];
        },
    },

    created() {
        this.httpClient = Shopware.Application.getContainer('init').httpClient;
        this.loadReports();
    },

    methods: {
        getApiHeader() {
            return {
                Accept: 'application/vnd.api+json',
                Authorization: `Bearer ${Shopware.Context.api.authToken.access}`,
                'Content-Type': 'application/json',
            };
        },

        formatDate(value) {
            if (!value) {
                return '—';
            }

            const date = new Date(value);
            if (Number.isNaN(date.getTime())) {
                return '—';
            }

            return new Intl.DateTimeFormat(this.$i18n?.locale || undefined, {
                dateStyle: 'medium',
                timeStyle: 'short',
            }).format(date);
        },

        async loadReports() {
            this.isLoading = true;
            try {
                const response = await this.httpClient.get(API_PATH, { headers: this.getApiHeader() });
                this.reports = response.data.reports ?? [];
            } catch (exception) {
                const detail = exception?.response?.data?.errors?.[0]?.detail || exception?.message || '';
                this.reports = [];
                this.createNotificationError({
                    title: this.$tc('global.default.error'),
                    message: `${this.$tc('muwa-dump-reports.notification.loadError')} ${detail}`,
                });
            } finally {
                this.isLoading = false;
            }
        },
    },
});
