import template from './muwa-backup-repository-create.html.twig';

const { Component, Context, Mixin } = Shopware;
const { Criteria } = Shopware.Data;
const { debounce, createId, object: { cloneDeep } } = Shopware.Utils;

Component.register('muwa-backup-repository-create', {

    template,

    inject: [
        'repositoryFactory',
        'feature',
        'acl'
    ],

    data() {
        return {
            V6_5_0_0: false,
            V6_6_0_0: false,
            V6_7_0_0: false,
            backupRepository: {},
            isLoading: false,
            isLoadingInit: false,
            type: [
                { value: 'noneDatabase', label: this.$tc('muwa-backup-repository.general.types.noneDatabase') },
                { value: 'completeDatabaseSingleFile', label: this.$tc('muwa-backup-repository.general.types.completeDatabaseSingleFile') },
                { value: 'completeDatabaseSeparateFiles', label: this.$tc('muwa-backup-repository.general.types.completeDatabaseSeparateFiles') }
            ],
            locations: [
                { value: 'local', label: this.$t('muwa-backup-repository.location.local') },
                { value: 'sftp', label: this.$t('muwa-backup-repository.location.sftp') },
                { value: 's3', label: this.$t('muwa-backup-repository.location.s3') }
            ],
            processSuccess: false,
            httpClient: null,
            requestInitRepository: '/_action/muwa/backup/repository/init'
        };
    },

    mixins: [
        Mixin.getByName('placeholder'),
        Mixin.getByName('notification')
    ],

    watch: {
        'backupRepository.locationType'(newValue, oldValue) {
            if (oldValue === undefined || oldValue === newValue) {
                return;
            }
            this.onLocationChange();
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

        this.createdComponent();
    },

    computed: {

        repository() {
            return this.repositoryFactory.create('muwa_backup_repository');
        },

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
         * Options for the database dump type select.
         *
         * Both key sets are supplied on purpose: up to 6.6 sw-select-field renders
         * sw-select-field-deprecated, which reads `id` and `name`, whereas from 6.7
         * on it renders mt-select, which reads `value` and `label`.
         */
        locationOptions() {
            return this.locations.map((option) => {
                return { id: option.value, name: option.label, value: option.value, label: option.label };
            });
        },

        isLocal() {
            return !this.backupRepository.locationType || this.backupRepository.locationType === 'local';
        },

        typeOptions() {
            return this.type.map((option) => {
                return {
                    id: option.value,
                    name: option.label,
                    value: option.value,
                    label: option.label,
                };
            });
        },
    },

    methods: {

        /**
         * Switching the location drops everything that belonged to the previous one: a remote path must
         * never end up as a local path and a connection id must not travel with the wrong type.
         */
        onLocationChange() {
            this.backupRepository.sshConnectionId = null;
            this.backupRepository.s3ConnectionId = null;
            this.backupRepository.s3Bucket = null;
            this.backupRepository.repositoryPath = '';
        },

        createdComponent() {

            this.isLoading = true;
            this.isBackupProcessInProgress = true;
            this.getBackupRepository();
        },

        getBackupRepository() {

            this.backupRepository = this.repository.create(Shopware.Context.api);

            // set default values
            this.backupRepository.id = createId();
            this.backupRepository.active = true;
            this.backupRepository.name = 'Backup';
            this.backupRepository.forgetDaily = 7;
            this.backupRepository.forgetWeekly = 5;
            this.backupRepository.forgetMonthly = 12;
            this.backupRepository.forgetYearly = 35;
            this.backupRepository.backupPaths= [];
            this.backupRepository.databaseConnectionId = null;
            this.backupRepository.locationType = 'local';
            this.backupRepository.sshConnectionId = null;
            this.backupRepository.s3ConnectionId = null;
            this.backupRepository.s3Bucket = null;
        },

        /**
         * Legt das Repository an.
         *
         * Der Datensatz wird vom Endpunkt selbst geschrieben, nicht mehr hier per
         * repository.save(): `repositoryPassword` und `passwordSource` sind WriteProtected auf
         * den System-Scope und liessen sich ueber die DAL gar nicht mehr setzen. Ausserdem
         * entsteht so kein Repository-Eintrag, wenn `restic init` fehlschlaegt — vorher lief
         * das Speichern auch im Fehlerfall, weil es hinter dem .catch() haengte.
         */
        onClickInit() {

            this.castValues();

            if (this.hasErrors()) {
                return;
            }

            this.isLoadingInit = true;

            this.httpClient.post(this.requestInitRepository, this.backupRepository, { headers: this.getApiHeader() }).then(() => {

                this.isLoadingInit = false;
                this.createNotificationSuccess({
                    title: this.$t('muwa-backup-repository.create.success-title'),
                    message: this.$t('muwa-backup-repository.create.success-message')
                });

                this.$router.push({ name: 'muwa.backup.repository.detail', params: { id: this.backupRepository.id } });

            }).catch((exception) => {

                console.error('Not possible to init the backup repository');
                console.error(exception);
                this.isLoadingInit = false;
                this.createNotificationError({
                    title: this.$t('muwa-backup-repository.create.error-message'),
                    message: this.getErrorMessage(exception)
                });
            });
        },

        /**
         * Holt die Detailmeldung aus einer API-Antwort. Bei Netzwerkfehlern gibt es keine
         * response, ein direkter Zugriff auf errors[0].detail wuerde dann selbst werfen und
         * die eigentliche Fehlermeldung verschlucken.
         */
        getErrorMessage(exception) {

            const error = exception?.response?.data?.errors?.[0];
            const key = `muwa-backup-repository.create.errors.${error?.code}`;
            if (error?.code && this.$te(key)) {
                return this.$t(key, error.meta ?? {});
            }

            return error?.detail || exception?.message || String(exception);
        },

        castValues() {
            this.backupRepository.active = Boolean(this.backupRepository.active);
        },

        hasErrors() {

            if (
                !this.backupRepository.repositoryPassword ||
                this.backupRepository.repositoryPassword === '' ||
                !this.backupRepository.repositoryRepeatPassword ||
                this.backupRepository.repositoryRepeatPassword === ''
            ) {
                this.createNotificationError({
                    title: this.$t('muwa-backup-repository.create.passwordRequiredTitle'),
                    message: this.$t('muwa-backup-repository.create.passwordRequiredMessage')
                });
                return true;
            }

            return this.hasLocationErrors();
        },

        hasLocationErrors() {
            const { locationType, sshConnectionId, s3ConnectionId, s3Bucket } = this.backupRepository;
            const missing = (locationType === 'sftp' && !sshConnectionId)
                || (locationType === 's3' && (!s3ConnectionId || !s3Bucket || String(s3Bucket).trim() === ''));

            if (missing) {
                this.createNotificationError({
                    title: this.$t('muwa-backup-repository.create.error-message'),
                    message: this.$t('muwa-backup-repository.create.errors.MUWA_INVALID_REPOSITORY_LOCATION')
                });
            }

            return missing;
        },

        getApiHeader() {

            return {
                Accept: 'application/vnd.api+json',
                Authorization: `Bearer ${ Shopware.Context.api.authToken.access }`,
                'Content-Type': 'application/json'
            }
        }
    }
});
