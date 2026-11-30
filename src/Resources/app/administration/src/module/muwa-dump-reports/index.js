import './page/muwa-dump-reports-index';

import deDE from './snippet/de-DE.json';
import enGB from './snippet/en-GB.json';

Shopware.Module.register('muwa-dump-reports', {

    type: 'plugin',
    name: 'muwaDumpReports',
    title: 'muwa-dump-reports.general.mainMenuLabel',
    description: 'muwa-dump-reports.general.description',
    color: '#c04d01',
    icon: 'regular-database',

    snippets: {
        'de-DE': deDE,
        'en-GB': enGB,
    },
    routes: {
        index: {
            component: 'muwa-dump-reports-index',
            path: 'index',
            meta: {
                parentPath: 'sw.settings.index.plugins',
                privilege: 'muwa_backup_repository.viewer',
            },
        },
    },
    settingsItem: [
        {
            name: 'muwa-dump-reports-index',
            to: 'muwa.dump.reports.index',
            group: 'plugins',
            icon: 'regular-database',
            backgroundEnabled: true,
            privilege: 'muwa_backup_repository.viewer',
            label: 'muwa-dump-reports.general.mainMenuLabel',
        },
    ],
});
