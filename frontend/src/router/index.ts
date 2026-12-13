import { createRouter, createWebHistory } from 'vue-router'
import { useSessionStore } from '@/stores/session'

declare module 'vue-router' {
  interface RouteMeta {
    title: string
    /** Shown in the module bar. */
    nav?: boolean
    public?: boolean
  }
}

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    { path: '/', redirect: '/dashboard' },
    {
      path: '/login',
      name: 'login',
      component: () => import('@/views/LoginView.vue'),
      meta: { title: 'Sign in', public: true },
    },
    {
      path: '/dashboard',
      name: 'dashboard',
      component: () => import('@/views/DashboardView.vue'),
      meta: { title: 'Dashboard', nav: true },
    },
    {
      path: '/tax-map',
      name: 'tax-map',
      component: () => import('@/views/TaxMapView.vue'),
      meta: { title: 'Tax Map', nav: true },
    },
    {
      path: '/parcels',
      name: 'parcels',
      component: () => import('@/views/ParcelsView.vue'),
      meta: { title: 'Parcels', nav: true },
    },
    {
      path: '/import',
      name: 'import',
      component: () => import('@/views/ImportView.vue'),
      meta: { title: 'Import Data', nav: true },
    },
    {
      path: '/pin-assignment',
      name: 'pin-assignment',
      component: () => import('@/views/PinAssignmentView.vue'),
      meta: { title: 'PIN Assignment', nav: true },
    },
    {
      path: '/reports',
      name: 'reports',
      component: () => import('@/views/ReportsView.vue'),
      meta: { title: 'Reports', nav: true },
    },
    {
      path: '/lgu-settings',
      name: 'lgu-settings',
      component: () => import('@/views/LguSettingsView.vue'),
      meta: { title: 'LGU Settings', nav: true },
    },
    { path: '/:pathMatch(.*)*', redirect: '/dashboard' },
  ],
  scrollBehavior: () => ({ top: 0 }),
})

router.beforeEach(async (to) => {
  const session = useSessionStore()
  await session.load()
  if (!to.meta.public && !session.isSignedIn) return { name: 'login', query: { next: to.fullPath } }
  if (to.name === 'login' && session.isSignedIn) return { name: 'dashboard' }
})

router.afterEach((to) => {
  document.title = `${to.meta.title} · eTaxMap LUMIS`
})

export default router
