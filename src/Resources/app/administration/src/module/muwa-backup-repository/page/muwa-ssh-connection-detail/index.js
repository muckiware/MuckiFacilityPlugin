import template from './muwa-ssh-connection-detail.html.twig';

const { Mixin } = Shopware;
const { createId } = Shopware.Utils;

const KEY_SOURCES = ['encrypted', 'env', 'file'];

function createEmptyConnection() {
    return {
        name: '',
        host: '',
        port: 22,
        username: '',
        privateKeySource: 'encrypted',
        hostKeyFingerprint: '',
    };
}

/**
 * Create and detail page of an SSH connection (`isNew` = route without id).
 *
 * The private key is never delivered by the API. It lives in its own data property, is sent only to
 * the action routes and stays empty on the detail page: saving it empty keeps the stored one.
 * A host key becomes part of the connection only after the user confirmed its fingerprint.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['repositoryFactory', 'feature', 'acl'],

    mixins: [
        Mixin.getByName('notification'),
    ],

    data() {
        return {
            V6_5_0_0: false,
            V6_6_0_0: false,
            V6_7_0_0: false,
            newId: createId(),
            connection: createEmptyConnection(),
            privateKey: '',
            scannedKeys: [],
            showHostKeyModal: false,
            confirmedHostKey: '',
            confirmedFingerprint: '',
            isLoading: false,
            isTesting: false,
            isScanning: false,
            processSuccess: false,
            httpClient: null,
            requestSave: '/_action/muwa/ssh-connection/save',
            requestScan: '/_action/muwa/ssh-connection/scan-host-key',
            requestTest: '/_action/muwa/ssh-connection/test',
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(),
        };
    },

    computed: {
        isV6500() {
            return this.V6_5_0_0;
        },

        isV6600() {
            return this.V6_6_0_0;
        },

        isV6700() {
            return this.V6_7_0_0;
        },

        isNew() {
            return !this.$route.params.id;
        },

        connectionId() {
            return this.isNew ? this.newId : this.$route.params.id;
        },

        canEdit() {
            return this.isNew
                ? this.acl.can('muwa_backup_repository.creator')
                : this.acl.can('muwa_backup_repository.editor');
        },

        /**
         * Both key sets on purpose: sw-select-field-deprecated (6.6) reads `id`/`name`,
         * mt-select (6.7) reads `value`/`label`.
         */
        keySourceOptions() {
            return KEY_SOURCES.map((source) => {
                const label = this.$t(`muwa-backup-repository.sshConnection.keySources.${source}`);

                return { id: source, name: label, value: source, label };
            });
        },

        isEncryptedSource() {
            return this.connection.privateKeySource === 'encrypted';
        },

        keyLabel() {
            return this.$t(`muwa-backup-repository.sshConnection.keyValueLabels.${this.connection.privateKeySource}`);
        },

        keyPlaceholder() {
            return this.isNew ? '' : this.$t('muwa-backup-repository.sshConnection.keyKeepPlaceholder');
        },

        hasConfirmedHostKey() {
            return this.confirmedHostKey !== '';
        },

        activeFingerprint() {
            return this.confirmedFingerprint || this.connection.hostKeyFingerprint;
        },

        canScan() {
            return String(this.connection.host).trim() !== '' && !this.isScanning;
        },
    },

    watch: {
        '$route.params.id'() {
            this.loadConnection();
        },

        // A typed key must never show up in the plain env/file reference field.
        'connection.privateKeySource'() {
            this.privateKey = '';
        },

        // A pending confirmation belongs to one target only.
        'connection.host'() {
            this.resetPendingHostKey();
        },

        'connection.port'() {
            this.resetPendingHostKey();
        },
    },

    created() {
        this.V6_6_0_0 = this.feature.isActive('V6_6_0_0');
        this.V6_5_0_0 = this.feature.isActive('V6_5_0_0') && !this.V6_6_0_0;
        this.V6_7_0_0 = this.feature.isActive('V6_7_0_0');
        this.httpClient = Shopware.Application.getContainer('init').httpClient;

        this.loadConnection();
    },

    methods: {
        resetPendingHostKey() {
            this.confirmedHostKey = '';
            this.confirmedFingerprint = '';
            this.scannedKeys = [];
        },

        loadConnection() {
            this.privateKey = '';
            this.resetPendingHostKey();

            if (this.isNew) {
                this.connection = createEmptyConnection();
                return;
            }

            this.isLoading = true;
            this.repositoryFactory.create('muwa_ssh_connection')
                .get(this.$route.params.id, Shopware.Context.api)
                .then((entity) => {
                    if (!entity) {
                        return;
                    }
                    // copy only the public fields; the private key is not part of the API response
                    this.connection = {
                        name: entity.name,
                        host: entity.host,
                        port: entity.port || 22,
                        username: entity.username,
                        privateKeySource: entity.privateKeySource || 'encrypted',
                        hostKeyFingerprint: entity.hostKeyFingerprint || '',
                    };
                    // the reset above ran before the watchers of the new host/port: do it once more
                    this.$nextTick(() => {
                        this.resetPendingHostKey();
                    });
                })
                .finally(() => {
                    this.isLoading = false;
                });
        },

        buildPayload() {
            const payload = {
                id: this.connectionId,
                name: this.connection.name,
                host: this.connection.host,
                port: this.connection.port,
                username: this.connection.username,
                privateKeySource: this.connection.privateKeySource,
                privateKey: this.privateKey,
            };
            if (this.hasConfirmedHostKey) {
                payload.hostKey = this.confirmedHostKey;
            }

            return payload;
        },

        onClickSave() {
            this.isLoading = true;
            this.processSuccess = false;

            this.httpClient.post(this.requestSave, this.buildPayload(), { headers: this.getApiHeader() }).then((response) => {
                this.processSuccess = true;
                this.createNotificationSuccess({
                    title: this.$t('global.default.success'),
                    message: this.$t('muwa-backup-repository.sshConnection.saveSuccess'),
                });

                if (this.isNew) {
                    this.$router.push({
                        name: 'muwa.backup.repository.sshConnectionDetail',
                        params: { id: response.data.id },
                    });
                    return;
                }
                this.loadConnection();
            }).catch((exception) => {
                this.createNotificationError({
                    title: this.$t('muwa-backup-repository.sshConnection.saveError'),
                    message: this.getErrorMessage(exception),
                });
            }).finally(() => {
                this.isLoading = false;
            });
        },

        onClickScanHostKey() {
            this.isScanning = true;
            const payload = { host: this.connection.host, port: this.connection.port };

            this.httpClient.post(this.requestScan, payload, { headers: this.getApiHeader() }).then((response) => {
                const keys = response.data?.keys || [];
                if (!response.data?.success || keys.length === 0) {
                    this.createNotificationError({
                        title: this.$t('muwa-backup-repository.sshConnection.hostKeyScanError'),
                        message: response.data?.message
                            || this.$t('muwa-backup-repository.sshConnection.hostKeyScanEmpty'),
                    });
                    return;
                }
                this.scannedKeys = keys;
                this.showHostKeyModal = true;
            }).catch((exception) => {
                this.createNotificationError({
                    title: this.$t('muwa-backup-repository.sshConnection.hostKeyScanError'),
                    message: this.getErrorMessage(exception),
                });
            }).finally(() => {
                this.isScanning = false;
            });
        },

        onConfirmHostKey() {
            this.confirmedHostKey = this.scannedKeys.map((key) => key.line).join('\n');
            this.confirmedFingerprint = this.scannedKeys.map((key) => key.fingerprint).join(', ');
            this.showHostKeyModal = false;
        },

        onCloseHostKeyModal() {
            this.showHostKeyModal = false;
        },

        onClickTestConnection() {
            this.isTesting = true;
            const payload = this.buildPayload();
            if (this.isNew) {
                delete payload.id;
            }

            this.httpClient.post(this.requestTest, payload, { headers: this.getApiHeader() }).then((response) => {
                if (response.data?.success) {
                    this.createNotificationSuccess({
                        title: this.$t('muwa-backup-repository.sshConnection.testSuccessTitle'),
                        message: this.$t('muwa-backup-repository.sshConnection.testSuccessMessage'),
                    });
                    return;
                }
                this.createNotificationError({
                    title: this.$t('muwa-backup-repository.sshConnection.testErrorTitle'),
                    message: response.data?.hostKeyMismatch
                        ? this.$t('muwa-backup-repository.sshConnection.testMismatchMessage')
                        : (response.data?.message || ''),
                });
            }).catch((exception) => {
                this.createNotificationError({
                    title: this.$t('muwa-backup-repository.sshConnection.testErrorTitle'),
                    message: this.getErrorMessage(exception),
                });
            }).finally(() => {
                this.isTesting = false;
            });
        },

        saveFinish() {
            this.processSuccess = false;
        },

        getErrorMessage(exception) {
            const detail = exception?.response?.data?.errors?.[0]?.detail;

            return detail || exception?.message || String(exception);
        },

        getApiHeader() {
            return {
                Accept: 'application/vnd.api+json',
                Authorization: `Bearer ${Shopware.Context.api.authToken.access}`,
                'Content-Type': 'application/json',
            };
        },
    },
};
