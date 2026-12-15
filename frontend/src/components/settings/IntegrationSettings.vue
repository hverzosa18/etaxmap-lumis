<script setup lang="ts">
import { ref } from 'vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { errorMessage } from '@/lib/api'
import { createIntegrationKey, listIntegrationKeys, revokeIntegrationKey, type IntegrationKey } from '@/lib/businesses'
import { useToastStore } from '@/stores/toast'

/**
 * Integration keys (plan Day 69): a key for the LGU's business permit system (BPLS) to send its
 * businesses with (docs/integrations/bpls.md). A key is shown once and works for nothing else.
 */
const toast = useToastStore()
const queryClient = useQueryClient()
const keys = useQuery({ queryKey: ['integration-keys'], queryFn: listIntegrationKeys })

const name = ref('')
const days = ref(365)
const made = ref<string | null>(null)
const busy = ref(false)

async function make() {
  if (!name.value.trim()) return
  busy.value = true
  try {
    const k = await createIntegrationKey(name.value.trim(), days.value)
    made.value = k.key
    name.value = ''
    await queryClient.invalidateQueries({ queryKey: ['integration-keys'] })
  } catch (e) {
    toast.show(errorMessage(e, 'The key could not be made.'))
  } finally {
    busy.value = false
  }
}
async function copy() {
  if (!made.value) return
  await navigator.clipboard.writeText(made.value)
  toast.show('Key copied')
}
async function revoke(k: IntegrationKey) {
  if (!confirm(`Revoke "${k.name}"? The BPLS using it can no longer send businesses.`)) return
  try {
    await revokeIntegrationKey(k.id)
    toast.show('Key revoked')
    await queryClient.invalidateQueries({ queryKey: ['integration-keys'] })
  } catch (e) {
    toast.show(errorMessage(e, 'The key could not be revoked.'))
  }
}
const when = (d: string | null) => (d ? new Date(d).toLocaleDateString(undefined, { dateStyle: 'medium' }) : 'never')
</script>

<template>
  <div class="chead">
    <div>
      <h2>Integrations</h2>
      <div class="mute small">Keys for your business permit system (BPLS) to send its businesses to eTaxMap</div>
    </div>
  </div>
  <div class="body">
    <p class="small">
      Give the key to whoever runs your BPLS, with the integration guide (<span class="mono">docs/integrations/bpls.md</span>). The BPLS then sends businesses to
      <span class="mono">POST /api/integrations/bpls/businesses</span>; each is matched to its parcel by PIN or GPS position, and updated, not repeated, when sent again.
      A key works only for that, and stops when revoked, when it expires, or when the System Admin who made it is removed.
    </p>

    <div v-if="made" class="made" role="status">
      <b>Copy this key now: it is not shown again.</b>
      <code class="mono">{{ made }}</code>
      <div class="acts">
        <button class="btn sm" @click="copy">Copy</button>
        <button class="btn sm" @click="made = null">Done</button>
      </div>
    </div>

    <form class="new" @submit.prevent="make">
      <label class="f">Key name<input v-model="name" maxlength="100" placeholder="e.g. City BPLS server" required /></label>
      <label class="f">
        Expires after
        <select v-model.number="days">
          <option :value="90">90 days</option>
          <option :value="180">180 days</option>
          <option :value="365">1 year</option>
          <option :value="730">2 years</option>
        </select>
      </label>
      <button class="btn p" type="submit" :disabled="busy || !name.trim()">{{ busy ? 'Making…' : 'Make a key' }}</button>
    </form>

    <p v-if="keys.isPending.value" class="mute small">Loading keys…</p>
    <p v-else-if="!keys.data.value?.length" class="mute small">No keys yet.</p>
    <table v-else class="keys small">
      <thead><tr><th>Name</th><th>Made by</th><th>Made</th><th>Last used</th><th>Expires</th><th /></tr></thead>
      <tbody>
        <tr v-for="k in keys.data.value" :key="k.id">
          <td><b>{{ k.name }}</b></td>
          <td>{{ k.made_by ?? '—' }}</td>
          <td>{{ when(k.created_at) }}</td>
          <td>{{ when(k.last_used_at) }}</td>
          <td>{{ when(k.expires_at) }}</td>
          <td><button class="btn sm danger" @click="revoke(k)">Revoke</button></td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<style scoped>
.body { display: grid; gap: 14px; margin: 0 20px 16px; }
.body p { margin: 0; line-height: 1.45; }
.made { display: grid; gap: 8px; padding: 12px; border: 1px solid #ABEFC6; background: #ECFDF3; border-radius: 8px; }
.made code { word-break: break-all; padding: 8px; background: var(--card); border-radius: 6px; }
.new { display: flex; gap: 10px; align-items: end; flex-wrap: wrap; }
.f { display: grid; gap: 6px; font-size: 13px; font-weight: 600; }
.keys { width: 100%; border-collapse: collapse; }
.keys th, .keys td { text-align: left; padding: 6px 8px; border-bottom: 1px solid var(--line); }
.acts { display: flex; gap: 6px; }
.btn.sm { padding: 4px 10px; font-size: 12px; }
.danger { color: #B42318; border-color: #FDA29B; }
</style>
