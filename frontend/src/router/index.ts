import { createRouter, createWebHistory } from 'vue-router'
import { useSessionStore } from '@/stores/session'
import { useToastStore } from '@/stores/toast'

declare module 'vue-router' {
  interface RouteMeta {
    title: string
    /** Shown in the module bar. */
    nav?: boolean
    public?: boolean
    /** Permission needed to open the page (see App\\Enums\\Permission). */
    permission?: string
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
      meta: { title: 'Tax Map', nav: true, permission: 'parcels.view' },
    },
    {
      path: '/parcels',
      name: 'parcels',
      component: () => import('@/views/ParcelsView.vue'),
      meta: { title: 'Parcels', nav: true, permission: 'parcels.view' },
    },
    {
      path: '/search',
      name: 'search',
      component: () => import('@/views/SearchView.vue'),
      meta: { title: 'Search', permission: 'parcels.view' },
    },
    {
      path: '/import',
      name: 'import',
      component: () => import('@/views/ImportView.vue'),
      meta: { title: 'Import Data', nav: true, permission: 'imports.run' },
    },
    {
      path: '/import/:id(\\d+)',
      name: 'import-detail',
      component: () => import('@/views/ImportDetailView.vue'),
      props: true,
      meta: { title: 'Import Data', permission: 'imports.run' },
    },
    {
      path: '/pin-assignment',
      name: 'pin-assignment',
      component: () => import('@/views/PinAssignmentView.vue'),
      meta: { title: 'PIN Assignment', nav: true, permission: 'pins.assign' },
    },
    {
      path: '/reports',
      name: 'reports',
      component: () => import('@/views/ReportsView.vue'),
      meta: { title: 'Reports', nav: true, permission: 'reports.view' },
    },
    {
      path: '/lgu-settings',
      name: 'lgu-settings',
      component: () => import('@/views/LguSettingsView.vue'),
      meta: { title: 'LGU Settings', nav: true, permission: 'lgu.settings.manage' },
    },
    { path: '/:pathMatch(.*)*', redirect: '/dashboard' },
  ],
  scrollBehavior: () => ({ top: 0 }),
})

router.beforeEach(async (to, from) => {
  const session = useSessionStore()
  await session.load()
  if (!to.meta.public && !session.isSignedIn) return { name: 'login', query: { next: to.fullPath } }
  if (to.name === 'login' && session.isSignedIn) return { name: 'dashboard' }
  if (to.meta.permission && !session.can(to.meta.permission)) {
    useToastStore().show(`Your role does not have access to ${to.meta.title}`)
    return from.name ? false : { name: 'dashboard' }
  }
})

router.afterEach((to) => {
  document.title = `${to.meta.title} · eTaxMap LUMIS`
})

export default router
