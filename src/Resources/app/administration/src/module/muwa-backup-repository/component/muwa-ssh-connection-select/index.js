import template from './muwa-ssh-connection-select.html.twig';

const { Criteria } = Shopware.Data;

/**
 * Select for the SSH connection of a backup configuration.
 * Usage: <muwa-ssh-connection-select v-model="backupRepository.sshConnectionId" />
 * Emits `update:modelValue` with the connection id (or null while nothing is selected).
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['repositoryFactory', 'feature'],

    emits: ['update:modelValue'],

    props: {
        modelValue: {
            type: [String, null],
            required: false,
            default: null,
        },
        disabled: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    data() {
        return {
            V6_6_0_0: false,
            V6_7_0_0: false,
            connections: [],
        };
    },

    computed: {
        isV6600() {
            return this.V6_6_0_0;
        },

        isV6700() {
            return this.V6_7_0_0;
        },

        /**
         * Both key sets on purpose: sw-select-field-deprecated (6.6) reads `id`/`name`,
         * mt-select (6.7) reads `value`/`label`.
         */
        connectionOptions() {
            return this.connections.map((connection) => {
                const label = `${connection.name} (${connection.username}@${connection.host})`;

                return { id: connection.id, name: label, value: connection.id, label };
            });
        },

        selectedValue: {
            get() {
                return this.modelValue ?? null;
            },
            set(newValue) {
                this.$emit('update:modelValue', newValue || null);
            },
        },
    },

    created() {
        this.V6_6_0_0 = this.feature.isActive('V6_6_0_0');
        this.V6_7_0_0 = this.feature.isActive('V6_7_0_0');

        this.loadConnections();
    },

    methods: {
        loadConnections() {
            const criteria = new Criteria(1, 500);
            criteria.addSorting(Criteria.sort('name', 'ASC'));

            this.repositoryFactory.create('muwa_ssh_connection')
                .search(criteria, Shopware.Context.api)
                .then((result) => {
                    this.connections = Array.from(result);
                })
                .catch(() => {
                    // without read access nothing can be selected
                    this.connections = [];
                });
        },
    },
};
