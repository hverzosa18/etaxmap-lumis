<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { useHealth } from '@/composables/useHealth'
import { useParcelStore } from '@/stores/parcels'
import { useSessionStore } from '@/stores/session'
import { useToastStore } from '@/stores/toast'
import { errorMessage } from '@/lib/api'
import { assessLabel, findParcels, type ApiParcel } from '@/lib/parcels'

const router = useRouter()
const session = useSessionStore()
const parcels = useParcelStore()
const toast = useToastStore()
const health = useHealth()

const navRoutes = computed(() =>
  router.getRoutes().filter((r) => r.meta.nav && (!r.meta.permission || session.can(r.meta.permission))),
)
const query = ref('')
const menuOpen = ref(false)
const menuEl = ref<HTMLElement | null>(null)

const apiStatus = computed(() => {
  if (health.isPending.value) return 'API …'
  if (health.isError.value) return 'API offline'
  return health.data.value?.status === 'ok' ? 'API ok' : 'API degraded'
})

// ---------------------------------------------------------------- parcel search (plan Day 24)
const results = ref<ApiParcel[] | null>(null)
const searching = ref(false)
const searchEl = ref<HTMLElement | null>(null)

/** Searches PIN, owner, lot no. and title no.; one match opens straight on the map. */
async function search() {
  const q = query.value.trim()
  if (!q || searching.value) return
  searching.value = true
  try {
    const found = await findParcels(q)
    if (!found.length) {
      results.value = null
      return toast.show(`No parcel matches “${q}”`)
    }
    if (found.length === 1) return openParcel(found[0]!)
    results.value = found
  } catch (e) {
    toast.show(errorMessage(e, 'Search failed. Try again.'))
  } finally {
    searching.value = false
  }
}

function openParcel(p: ApiParcel) {
  results.value = null
  parcels.focus(p.id)
  router.push({ name: 'tax-map' })
}

const queryClient = useQueryClient()

async function signOut() {
  menuOpen.value = false
  queryClient.clear()
  try {
    await session.signOut()
  } catch {
    toast.show('Signed out on this device; the server could not be reached')
  }
  router.push({ name: 'login' })
}

function closeMenu(e: MouseEvent) {
  if (menuEl.value && !menuEl.value.contains(e.target as Node)) menuOpen.value = false
  if (searchEl.value && !searchEl.value.contains(e.target as Node)) results.value = null
}
onMounted(() => document.addEventListener('click', closeMenu))
onBeforeUnmount(() => document.removeEventListener('click', closeMenu))
</script>

<template>
  <header>
    <div class="strip">
      <span class="flag" />
      <b>REPUBLIC OF THE PHILIPPINES<template v-if="session.lgu.province"> · PROVINCE OF {{ session.lgu.province.toUpperCase() }}</template></b>
      <span>Official government system · Authorized personnel only</span>
    </div>
    <div class="brand">
      <img v-if="session.lgu.logoUrl" class="seal logo" :src="session.lgu.logoUrl" :alt="`${session.lguName} seal`" />
      <div v-else class="seal">{{ session.lguInitials }}</div>
      <div class="t">
        <b>eTaxMap</b><i>LUMIS</i>
        <div>{{ session.lguName }}<template v-if="session.lgu.office"> · {{ session.lgu.office }}</template></div>
      </div>
      <div ref="searchEl" class="gwrap">
        <form class="gsearch" role="search" @submit.prevent="search">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
            <circle cx="11" cy="11" r="7" />
            <path d="m20 20-4-4" />
          </svg>
          <input
            v-model="query"
            type="search"
            placeholder="Search PIN, owner, lot or title no."
            aria-label="Search parcels"
            :aria-busy="searching"
            @keydown.esc="results = null"
          />
        </form>
        <div v-if="results" class="results" role="listbox" aria-label="Matching parcels">
          <div class="mute small rhead">{{ results.length === 10 ? 'First 10 matches' : `${results.length} matches` }} · choose one to open it on the map</div>
          <button v-for="p in results" :key="p.id" type="button" role="option" @click="openParcel(p)">
            <b class="mono">{{ p.pin ?? 'No PIN' }}</b>
            <span>{{ p.owner?.name ?? 'No declared owner' }}</span>
            <span class="mute small">{{ [p.barangay?.name, p.lot_no && `Lot ${p.lot_no}`, p.title_no, assessLabel(p.assessment_status)].filter(Boolean).join(' · ') }}</span>
          </button>
        </div>
      </div>
      <div ref="menuEl" class="user">
        <button aria-haspopup="true" :aria-expanded="menuOpen" @click="menuOpen = !menuOpen">
          <span class="av">{{ session.initials }}</span>
          <span>
            <b class="uname">{{ session.user?.name }}</b>
            <span class="mute urole">{{ session.user?.roleLabel ?? 'No role assigned' }}</span>
          </span>
        </button>
        <div v-if="menuOpen" class="menu">
          <div class="mute small">Signed in to {{ session.lguName }}</div>
          <RouterLink v-if="session.can('lgu.settings.manage')" to="/lgu-settings" @click="menuOpen = false">LGU settings</RouterLink>
          <a href="#" @click.prevent="signOut">Sign out</a>
        </div>
      </div>
    </div>
    <nav class="mods scroll">
      <RouterLink v-for="r in navRoutes" :key="r.path" :to="r.path" active-class="on">{{ r.meta.title }}</RouterLink>
      <span class="meta">
        FY {{ session.lgu.fiscalYear }} · {{ session.lgu.smv ?? 'No SMV schedule' }} ·
        <span :class="{ down: apiStatus !== 'API ok' }">{{ apiStatus }}</span>
      </span>
    </nav>
  </header>
</template>

<style scoped>
.strip {
  background: var(--navyD);
  color: #c9d5e5;
  font-size: 11px;
  display: flex;
  gap: 10px;
  align-items: center;
  padding: 6px 24px;
  flex-wrap: wrap;
}
.strip b { letter-spacing: 0.06em; }
.strip span:last-child { margin-left: auto; color: #9fb2cc; }
.flag {
  width: 18px;
  height: 12px;
  border-radius: 1px;
  background: linear-gradient(#0038a8 50%, #ce1126 50%);
  position: relative;
  overflow: hidden;
  flex: none;
}
.flag::after {
  content: '';
  position: absolute;
  left: 0;
  top: 0;
  border-left: 10px solid #fff;
  border-top: 6px solid transparent;
  border-bottom: 6px solid transparent;
}
.brand {
  display: flex;
  align-items: center;
  gap: 14px;
  padding: 12px 24px;
  background: var(--card);
  border-bottom: 1px solid var(--line);
  flex-wrap: wrap;
}
.t b { font-size: 19px; color: var(--head); }
.t i { font-style: normal; font-size: 11px; font-weight: 700; color: var(--gold); margin-left: 6px; letter-spacing: 0.08em; }
.t div { font-size: 12px; color: var(--mute); }
.gwrap { margin-left: auto; position: relative; width: min(380px, 100%); }
.results {
  position: absolute; top: 46px; left: 0; right: 0; z-index: 1100; background: var(--card);
  border: 1px solid var(--line); border-radius: 6px; box-shadow: 0 6px 18px #0002; display: grid; max-height: 420px; overflow: auto;
}
.results .rhead { padding: 8px 12px; }
.results button { display: grid; gap: 2px; text-align: left; border: 0; border-top: 1px solid var(--line); background: none; padding: 9px 12px; cursor: pointer; font-size: 13px; }
.results button:hover, .results button:focus-visible { background: var(--blueBg); }
.gsearch {
  display: flex;
  align-items: center;
  gap: 8px;
  border: 1px solid var(--line);
  background: var(--bg);
  border-radius: 6px;
  padding: 0 10px;
  height: 40px;
}
.gsearch input { border: 0; background: none; outline: none; flex: 1; font-size: 15px; }
.user { position: relative; }
.user > button {
  display: flex;
  align-items: center;
  gap: 10px;
  background: none;
  border: 0;
  cursor: pointer;
  padding: 4px;
  min-height: 44px;
  text-align: left;
}
.uname { font-size: 13px; display: block; }
.urole { font-size: 12px; }
.av {
  width: 36px;
  height: 36px;
  border-radius: 50%;
  background: var(--blueBg);
  color: var(--head);
  display: grid;
  place-items: center;
  font-weight: 700;
  font-size: 13px;
}
.menu {
  position: absolute;
  right: 0;
  top: 48px;
  background: var(--card);
  border: 1px solid var(--line);
  border-radius: 8px;
  box-shadow: 0 8px 24px #0002;
  padding: 6px;
  z-index: 1500;
  width: 220px;
}
.menu a,
.menu div { display: block; padding: 9px 12px; border-radius: 6px; color: var(--ink); text-decoration: none; font-size: 14px; }
.menu a:hover { background: var(--soft); }
img.logo { object-fit: cover; background: #fff; }
nav.mods { background: var(--navy); display: flex; align-items: stretch; padding: 0 12px; }
nav.mods a {
  flex: none;
  color: #c3d2e6;
  text-decoration: none;
  font-weight: 500;
  font-size: 14px;
  padding: 0 16px;
  display: flex;
  align-items: center;
  min-height: 46px;
  border-bottom: 3px solid transparent;
}
nav.mods a.on { background: var(--navy2); color: #fff; font-weight: 600; border-bottom-color: var(--gold); }
.meta { margin-left: auto; color: #9fb2cc; font-size: 12px; align-self: center; padding: 0 12px; white-space: nowrap; }
.meta .down { color: #f3c0ba; font-weight: 600; }
</style>
