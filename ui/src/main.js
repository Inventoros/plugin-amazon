// Runtime UI bundle of the Amazon plugin.
//
// Inventoros imports dist/plugin.js while the plugin is active and calls this
// default export with an SDK scoped to the plugin (see the core guide,
// docs/PLUGIN_DEVELOPMENT.md, "The runtime bundle").
import Overview from './pages/Overview.vue';
import Mappings from './pages/Mappings.vue';
import Fba from './pages/Fba.vue';
import Activity from './pages/Activity.vue';
import { installMessages } from './i18n.js';
import './styles.css';

export default function setup(plugin) {
    // Every locale the app ships (ui/src/locales/*.json), not only English.
    installMessages(plugin);

    // Supply the pages register_page() names in AmazonPlugin.php.
    plugin.registerPage('Overview', Overview);
    plugin.registerPage('Mappings', Mappings);
    plugin.registerPage('Fba', Fba);
    plugin.registerPage('Activity', Activity);
}
