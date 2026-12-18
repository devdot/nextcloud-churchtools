import { createApp } from 'vue'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import App from './Components/SettingsAdmin.vue'

const app = createApp(App)
app.mixin({ methods: { t, n } })
app.mount('#churchtools_integration_settings')
