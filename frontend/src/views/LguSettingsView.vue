<script setup lang="ts">
import { ref } from 'vue'
import StatusBadge from '@/components/StatusBadge.vue'
import { useBarangays } from '@/composables/useBarangays'
import { CLASSIFICATIONS } from '@/data/reference'
import { useSessionStore } from '@/stores/session'
import { useToastStore } from '@/stores/toast'

const toast = useToastStore()
const session = useSessionStore()

const SECTIONS = ['LGU profile', 'PIN format', 'Classification codes', 'Tax rates', 'Users & roles', 'Barangays'] as const
type Section = (typeof SECTIONS)[number]
const section = ref<Section>('LGU profile')

// Users are loaded from the API with user management (plan Day 15).
const users = ref<Array<{ name: string; role: string; active: boolean; lastSignIn: string }>>([])
const { barangays } = useBarangays()

function save() {
  // TODO(Days 11–12): PUT /api/lgu/config with JSON-schema validation, written to the audit log.
  toast.show(`${section.value} · saving is not connected yet`)
}
</script>

<template>
  <div class="page">
    <div class="ptitle">
      <div>
        <h1>LGU settings</h1>
        <div class="mute small">{{ session.lguName }} · changes apply to this LGU only and are written to the audit log</div>
      </div>
    </div>
    <div class="sgrid">
      <div class="card snav">
        <button v-for="s in SECTIONS" :key="s" :class="{ on: s === section }" @click="section = s">{{ s }}</button>
      </div>
      <div class="card">
        <template v-if="section === 'LGU profile'">
          <div class="chead"><h2>LGU profile</h2></div>
          <div class="form">
            <label class="f">LGU name<input :value="session.lgu.name ?? ''" placeholder="e.g. Municipality of …" /></label>
            <label class="f">Type<select :value="session.lgu.type ?? ''"><option value="">Choose…</option><option>Municipality</option><option>Component city</option><option>Highly urbanized city</option><option>Province</option></select></label>
            <label class="f">Province<input :value="session.lgu.province ?? ''" placeholder="None (Metro Manila)" /></label>
            <label class="f">Region<input :value="session.lgu.region ?? ''" /></label>
            <label class="f">PSGC code<input :value="session.lgu.psgc ?? ''" class="mono" inputmode="numeric" placeholder="9 digits" /></label>
            <label class="f">Logo<input type="file" accept="image/png,image/jpeg" /></label>
          </div>
        </template>

        <template v-else-if="section === 'PIN format'">
          <div class="chead"><div><h2>PIN format</h2><div class="mute small">Confirm the digit layout against one of your existing Tax Declarations</div></div></div>
          <div class="pinwrap">
            <div class="pinb">
              <div><small>PROVINCE · 3</small><span>PPP</span></div><em>-</em>
              <div><small>MUN. / CITY · 2</small><span>MM</span></div><em>-</em>
              <div><small>BARANGAY · 3</small><span>BBB</span></div><em>-</em>
              <div><small>SECTION · 2</small><span>SS</span></div><em>-</em>
              <div><small>PARCEL · 3</small><span>NNN</span></div>
            </div>
            <div class="note"><span>ⓘ</span><span>Building and machinery PINs add a 4-digit suffix to the land PIN. Changing the format affects new PINs only.</span></div>
          </div>
        </template>

        <template v-else-if="section === 'Classification codes'">
          <div class="chead"><div><h2>Classification codes</h2><div class="mute small">Assessment levels come from your SMV ordinance and are set with the tax rates</div></div></div>
          <div class="scroll">
            <table>
              <thead><tr><th>Code</th><th>Classification</th><th>Map colour</th></tr></thead>
              <tbody>
                <tr v-for="(v, k) in CLASSIFICATIONS" :key="k">
                  <td class="mono"><b>{{ k }}</b></td><td>{{ v.name }}</td>
                  <td><span class="swatch" :style="{ background: v.color }" /></td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>

        <template v-else-if="section === 'Tax rates'">
          <div class="chead"><div><h2>Tax rates</h2><div class="mute small">Applied to assessed value when computing real property tax</div></div></div>
          <div class="form">
            <label class="f">Basic real property tax (%)<input inputmode="decimal" placeholder="e.g. 1.00" /></label>
            <label class="f">Special Education Fund (%)<input inputmode="decimal" placeholder="e.g. 1.00" /></label>
            <label class="f">Active SMV schedule<select><option value="">No SMV schedule uploaded</option></select></label>
            <label class="f">Machinery depreciation per year (%)<input inputmode="decimal" /></label>
            <label class="f">Minimum residual value (%)<input inputmode="decimal" /></label>
          </div>
        </template>

        <template v-else-if="section === 'Users & roles'">
          <div class="chead"><h2>Users &amp; roles</h2><button class="btn p" @click="toast.show('Adding users is not connected yet')">+ Add user</button></div>
          <div v-if="!users.length" class="empty">No users listed yet.</div>
          <div v-else class="scroll">
            <table>
              <thead><tr><th>Name</th><th>Role</th><th>Status</th><th>Last sign-in</th></tr></thead>
              <tbody>
                <tr v-for="u in users" :key="u.name">
                  <td><b>{{ u.name }}</b></td><td>{{ u.role }}</td>
                  <td><StatusBadge :tone="u.active ? 'ok' : 'neutral'">{{ u.active ? 'Active' : 'Deactivated' }}</StatusBadge></td><td>{{ u.lastSignIn }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>

        <template v-else>
          <div class="chead"><div><h2>Barangays</h2><div class="mute small">{{ barangays.length }} barangays · upload boundaries as Shapefile or GeoJSON</div></div></div>
          <div v-if="!barangays.length" class="empty">No barangays yet.</div>
          <div v-else class="scroll">
            <table>
              <thead><tr><th>PSGC</th><th>Barangay</th><th>PIN code</th><th>Boundary</th></tr></thead>
              <tbody>
                <tr v-for="b in barangays" :key="b.psgc">
                  <td class="mono">{{ b.psgc }}</td><td><b>{{ b.name }}</b></td><td class="mono">{{ b.psgc.slice(-3) }}</td>
                  <td><StatusBadge :tone="b.hasBoundary ? 'ok' : 'warn'">{{ b.hasBoundary ? 'Uploaded' : 'Not uploaded' }}</StatusBadge></td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>

        <div class="iact">
          <button class="btn" @click="toast.show('Changes discarded')">Discard</button>
          <button class="btn p" @click="save">Save changes</button>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.sgrid { display: grid; grid-template-columns: 240px minmax(0, 1fr); gap: 20px; }
.snav { padding: 8px; display: grid; gap: 2px; align-self: start; }
.snav button { text-align: left; border: 0; background: none; padding: 10px 12px; border-radius: 6px; font-weight: 500; cursor: pointer; min-height: 42px; }
.snav button.on { background: var(--blueBg); color: var(--head); font-weight: 600; }
.pinwrap { padding: 0 20px 20px; display: grid; gap: 16px; }
.pinb { display: flex; gap: 8px; flex-wrap: wrap; align-items: flex-end; }
.pinb div { display: grid; gap: 4px; text-align: center; }
.pinb small { font-size: 11px; color: var(--mute); font-weight: 600; }
.pinb span { font: 500 22px var(--mono); padding: 10px 12px; border-radius: 6px; background: var(--soft); border: 1px solid var(--line); color: var(--head); }
.pinb em { font: 500 22px var(--mono); color: var(--mute); padding-bottom: 10px; font-style: normal; }
.swatch { display: inline-block; width: 28px; height: 14px; border-radius: 3px; border: 1px solid #7a6a45; vertical-align: middle; }
@media (max-width: 860px) { .sgrid { grid-template-columns: 1fr; } }
</style>
