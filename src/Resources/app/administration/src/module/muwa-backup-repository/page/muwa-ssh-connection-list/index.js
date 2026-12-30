import template from './muwa-ssh-connection-list.html.twig';

const { Mixin } = Shopware;
const { Criteria } = Shopware.Data;

/**
 * SSH connections, embedded as tab `sshConnectionList` in the backup repository list.
 * No listing mixin: it syncs with the route query, which the repository list already owns.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['repositoryFactory', 'acl'],

    mixins: [
        Mixin.getByName('notification'),
    ],

    data() {
        return {
            sshConnections: null,
            isLoading: false,
        };
    },

    computed: {
        repository() {
            return this.repositoryFactory.create('muwa_ssh_connection');
        },

        backupRepositoryRepository() {
            return this.repositoryFactory.create('muwa_backup_repository');
        },

        columns() {
            return [
                {
                    property: 'name',
                    dataIndex: 'name',
                    label: this.$t('muwa-backup-repository.sshConnection.nameLabel'),
                    allowResize: true,
                    primary: true,
                    routerLink: 'muwa.backup.repository.sshConnectionDetail',
                }, {
                    property: 'host',
                    dataIndex: 'host',
                    label: this.$t('muwa-backup-repository.sshConnection.hostLabel'),
                    allowResize: true,
                }, {
                    property: 'username',
                    dataIndex: 'username',
                    label: this.$t('muwa-backup-repository.sshConnection.usernameLabel'),
                    allowResize: true,
                },
            ];
        },
    },

    created() {
        this.getList();
    },

    methods: {
        getList() {
            this.isLoading = true;

            const criteria = new Criteria(1, 25);
            criteria.addSorting(Criteria.sort('name', 'ASC'));

            return this.repository.search(criteria, Shopware.Context.api).then((result) => {
                this.sshConnections = result;
            }).finally(() => {
                this.isLoading = false;
            });
        },

        /**
         * The FK is ON DELETE RESTRICT; checking first gives the user the names of the
         * backup configurations instead of a bare constraint error.
         */
        async onDelete(item) {
            const criteria = new Criteria(1, 100);
            criteria.addFilter(Criteria.equals('sshConnectionId', item.id));

            try {
                const usages = await this.backupRepositoryRepository.search(criteria, Shopware.Context.api);
                if (usages.total > 0) {
                    this.createNotificationError({
                        title: this.$t('global.default.error'),
                        message: this.$t('muwa-backup-repository.sshConnection.deleteInUse', {
                            names: Array.from(usages).map((usage) => usage.name).join(', '),
                        }),
                    });
                    return;
                }

                await this.repository.delete(item.id, Shopware.Context.api);
                this.createNotificationSuccess({
                    title: this.$t('global.default.success'),
                    message: this.$t('muwa-backup-repository.sshConnection.deleteSuccess'),
                });
            } catch (exception) {
                this.createNotificationError({
                    title: this.$t('global.default.error'),
                    message: exception?.response?.data?.errors?.[0]?.detail || exception?.message || String(exception),
                });
            }

            await this.getList();
        },
    },
};
