<script setup lang="ts">
import { computed, ref } from 'vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import StatusBadge from '@/components/StatusBadge.vue'
import { errorMessage } from '@/lib/api'
import { approvePinRequest, fetchPinRequests, rejectPinRequest, type PinRequest, type PinRequestStatus } from '@/lib/parcels'
import { useSessionStore } from '@/stores/session'
import { useToastStore } from '@/stores/toast'

/** PINs typed by hand, for an Assessor to approve or reject (plan Day 40). */
const session = useSessionStore()
const toast = useToastStore()
const queryClient = useQueryClient()
const isAssessor = computed(() => session.can('pins.override.approve'))

const status = ref<PinRequestStatus | 'all'>('pending')
const query = useQuery({ queryKey: computed(() => ['pins', 'requests', status.value]), queryFn: () => fetchPinRequests(status.value) })
const TONE = { pending: 'info', approved: 'ok', rejected: 'bad' } as const
const when = (iso: string | null) => (iso ? new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '')

const deciding = ref<number | null>(null)
const note = ref('')
const busy = ref(false)
async function decide(r: PinRequest, approve: boolean) {
  if (!approve && note.value.trim().length < 3) {
    toast.show('Say why it is rejected, so the requester can fix it')
    return
  }
  busy.value = true
  try {
    await (approve ? approvePinRequest(r.id, note.value.trim()) : rejectPinRequest(r.id, note.value.trim()))
    toast.show(approve ? `PIN ${r.pin} approved and set` : 'Request rejected')
    deciding.value = null
    note.value = ''
    await Promise.all([queryClient.invalidateQueries({ queryKey: ['pins'] }), queryClient.invalidateQueries({ queryKey: ['parcels'] })])
  } catch (e) {
    toast.show(errorMessage(e, 'The request could not be decided.'))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="chead">
    <div>
      <h2>PIN requests</h2>
      <div class="mute small">
        PINs typed by hand instead of the suggested one.
        {{ isAssessor ? 'Approving sets the PIN on the parcel.' : 'An Assessor approves or rejects them.' }}
      </div>
    </div>
    <select v-model="status" aria-label="Status">
      <option value="pending">Waiting</option><option value="approved">Approved</option><option value="rejected">Rejected</option><option value="all">All</option>
    </select>
  </div>
  <div v-if="query.isPending.value" class="empty" aria-busy="true">Loading…</div>
  <div v-else-if="query.isError.value" class="empty"><b class="ink">Requests could not be loaded</b><span>{{ errorMessage(query.error.value) }}</span></div>
  <div v-else-if="!query.data.value?.length" class="empty"><b class="ink">{{ status === 'pending' ? 'No request is waiting' : 'No requests' }}</b></div>
  <div v-else class="scroll">
    <table>
      <thead><tr><th>Parcel</th><th>Requested PIN</th><th>Suggested</th><th>Reason</th><th>Asked by</th><th>Status</th><th /></tr></thead>
      <tbody>
        <template v-for="r in query.data.value" :key="r.id">
          <tr>
            <td>
              {{ r.parcel?.barangay }} · section {{ r.parcel?.section ?? '—' }}<template v-if="r.parcel?.lot_no"> · lot {{ r.parcel.lot_no }}</template>
              <div v-if="r.parcel?.pin && r.status === 'pending'" class="mute small">Now <span class="mono">{{ r.parcel.pin }}</span></div>
            </td>
            <td class="mono">{{ r.pin }}</td>
            <td class="mono mute">{{ r.suggested_pin ?? '—' }}</td>
            <td>{{ r.reason }}</td>
            <td>{{ r.requested_by }}<div class="mute small">{{ when(r.requested_at) }}</div></td>
            <td>
              <StatusBadge :tone="TONE[r.status]">{{ r.status === 'pending' ? 'Waiting' : r.status[0]!.toUpperCase() + r.status.slice(1) }}</StatusBadge>
              <div v-if="r.decided_by" class="mute small">{{ r.decided_by }}<template v-if="r.decision_note">: {{ r.decision_note }}</template></div>
            </td>
            <td>
              <div v-if="isAssessor && r.status === 'pending'" class="acts">
                <button class="btn sm" @click="deciding = deciding === r.id ? null : r.id; note = ''">Decide…</button>
              </div>
            </td>
          </tr>
          <tr v-if="deciding === r.id" class="sub">
            <td colspan="7">
              <div class="inline">
                <label style="flex: 1; min-width: 260px">Note <input v-model="note" maxlength="500" placeholder="Needed to reject; optional to approve" /></label>
                <button class="btn p sm" :disabled="busy" @click="decide(r, true)">Approve and set PIN</button>
                <button class="btn d sm" :disabled="busy" @click="decide(r, false)">Reject</button>
              </div>
            </td>
          </tr>
        </template>
      </tbody>
    </table>
  </div>
</template>

<style scoped>
@import './pins.css';
.chead select { height: 40px; border: 1px solid var(--line); border-radius: 6px; padding: 0 12px; }
</style>
