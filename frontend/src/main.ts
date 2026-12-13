import './assets/main.css'

import { createApp } from 'vue'
import { createPinia } from 'pinia'
import { VueQueryPlugin } from '@tanstack/vue-query'

import App from './App.vue'
import { api } from './lib/api'
import router from './router'
import { useSessionStore } from './stores/session'

const app = createApp(App)

app.use(createPinia())
app.use(router)
app.use(VueQueryPlugin)

// When the session ends (expired, signed out elsewhere, account deactivated), go back to sign-in.
// 419 is Laravel's "session token expired", which happens when a tab is left open for hours.
api.interceptors.response.use(undefined, (error) => {
  const url: string = error.config?.url ?? ''
  if ([401, 419].includes(error.response?.status) && !url.startsWith('/auth/')) {
    useSessionStore().clear()
    const current = router.currentRoute.value
    if (!current.meta.public) router.push({ name: 'login', query: { next: current.fullPath } })
  }
  return Promise.reject(error)
})

app.mount('#app')
