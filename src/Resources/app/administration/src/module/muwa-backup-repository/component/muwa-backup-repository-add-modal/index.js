import template from './muwa-backup-repository-add-modal.html.twig';
import './muwa-backup-repository-add-modal.scss';

const { Mixin } = Shopware;

/**
 * Modal behind the "create repository" button: choose between a new, empty repository
 * (existing create page) and taking over an existing local restic repository.
 *
 * The password is only kept in component data. The component is destroyed via v-if of
 * the parent on close, so nothing has to be reset. It must never be logged.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['feature'],

    emits: ['modal-close'],

    mixins: [
        Mixin.getByName('notification')
    ],

    data() {
        return {
            V6_5_0_0: false,
            V6_6_0_0: false,
            V6_7_0_0: false,
            step: 'choice',
            locationType: 'local',
            sshConnectionId: null,
            s3ConnectionId: null,
            s3Bucket: '',
            repositoryPath: '',
            repositoryPassword: '',
            restorePath: '',
            isLoading: false,
            errorMessage: null,
            httpClient: null,
            requestTakeover: '/_action/muwa/backup/repository/takeover'
        };
    },

    computed: {

        isV6600() {
            return this.V6_6_0_0;
        },
        isV6500() {
            return this.V6_5_0_0;
        },
        isV6700() {
            return this.V6_7_0_0;
        },

        /**
         * Both key sets on purpose: sw-select-field-deprecated (6.6) reads `id`/`name`,
         * mt-select (6.7) reads `value`/`label`.
         */
        locationOptions() {
            return ['local', 'sftp', 's3'].map((value) => {
                const label = this.$t(`muwa-backup-repository.location.${value}`);

                return { id: value, name: label, value, label };
            });
        },

        isLocal() {
            return this.locationType === 'local';
        },

        isLocationIncomplete() {
            if (this.locationType === 'local') {
                return this.repositoryPath.trim() === '';
            }
            if (this.locationType === 'sftp') {
                return !this.sshConnectionId || this.repositoryPath.trim() === '';
            }

            return !this.s3ConnectionId || this.s3Bucket.trim() === '';
        },

        isSubmitDisabled() {
            return this.isLocationIncomplete
                || this.repositoryPassword === ''
                || this.restorePath.trim() === '';
        }
    },

    watch: {
        // a remote path must never be sent as a local one, a connection id never with the wrong type
        locationType() {
            this.sshConnectionId = null;
            this.s3ConnectionId = null;
            this.s3Bucket = '';
            this.repositoryPath = '';
        }
    },

    created() {

        if (this.feature.isActive('V6_6_0_0')) {
            this.V6_6_0_0 = true;
        }

        if (this.feature.isActive('V6_5_0_0') && !this.feature.isActive('V6_6_0_0')) {
            this.V6_5_0_0 = true;
        }

        if (this.feature.isActive('V6_7_0_0')) {
            this.V6_7_0_0 = true;
        }

        this.httpClient = Shopware.Application.getContainer('init').httpClient;
    },

    methods: {

        onClose() {
            if (this.isLoading) {
                return;
            }
            this.$emit('modal-close');
        },

        onChooseNew() {
            this.navigateAway({ name: 'muwa.backup.repository.create' });
        },

        /**
         * Navigates without emitting modal-close: the route change unmounts the list together
         * with this modal. Closing it first (v-if of the parent) while the route changes makes
         * Vue fail with "insertBefore ... not a child", and the list stays rendered although
         * the URL already points to the target route.
         */
        async navigateAway(route) {
            await this.$router.push(route);
        },

        onChooseTakeover() {
            this.step = 'takeover';
        },

        onBack() {
            this.errorMessage = null;
            this.step = 'choice';
        },

        async onSubmit() {
            if (this.isLoading || this.isSubmitDisabled) {
                return;
            }

            this.isLoading = true;
            this.errorMessage = null;

            let response;
            try {
                response = await this.httpClient.post(
                    this.requestTakeover,
                    {
                        id: Shopware.Utils.createId(),
                        locationType: this.locationType,
                        sshConnectionId: this.sshConnectionId,
                        s3ConnectionId: this.s3ConnectionId,
                        s3Bucket: this.s3Bucket,
                        repositoryPath: this.repositoryPath,
                        repositoryPassword: this.repositoryPassword,
                        restorePath: this.restorePath
                    },
                    { headers: this.getApiHeader() }
                );

                this.createNotificationSuccess({
                    title: this.$t('muwa-backup-repository.takeover.successTitle'),
                    message: this.$t('muwa-backup-repository.takeover.successMessage', { count: response.data.snapshotsCount })
                });
                this.isLoading = false;
            } catch (exception) {
                this.isLoading = false;
                this.errorMessage = this.getErrorMessage(exception);
                return;
            }

            await this.navigateAway({
                name: 'muwa.backup.repository.detail',
                params: { id: response.data.id, tab: 'backupRepositoryConfig' }
            });
        },

        /**
         * Maps the API error code to a snippet (meta values as placeholders); falls back to
         * the server detail, and to a generic text when there is no response at all.
         */
        getErrorMessage(exception) {
            const error = exception?.response?.data?.errors?.[0];

            if (!error) {
                return this.$t('muwa-backup-repository.takeover.errors.unknown');
            }

            const key = `muwa-backup-repository.takeover.errors.${error.code}`;
            if (error.code && this.$te(key)) {
                return this.$t(key, error.meta ?? {});
            }

            return error.detail || this.$t('muwa-backup-repository.takeover.errors.unknown');
        },

        getApiHeader() {
            return {
                Accept: 'application/vnd.api+json',
                Authorization: `Bearer ${ Shopware.Context.api.authToken.access }`,
                'Content-Type': 'application/json'
            };
        }
    }
};
