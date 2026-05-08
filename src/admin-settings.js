import { createApp } from 'vue'
import { createPinia } from 'pinia'
import { translate, translatePlural } from '@nextcloud/l10n'

import App from './App.vue'

const pinia = createPinia()
const app = createApp(App)

app.config.globalProperties.t = translate
app.config.globalProperties.n = translatePlural

app.use(pinia)
app.mount('#nc_group_passwords-admin-mount')
