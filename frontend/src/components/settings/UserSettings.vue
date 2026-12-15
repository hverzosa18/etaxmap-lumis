<script setup lang="ts">
import { computed, ref } from 'vue'
import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import StatusBadge from '@/components/StatusBadge.vue'
import RoleMatrix from './RoleMatrix.vue'
import { createUser, errorMessages, fetchUsers, fieldErrors, resetUserPassword, updateUser, type ManagedUser } from '@/lib/api'
import { generatePassword } from '@/lib/password'
import { useSessionStore } from '@/stores/session'
import { useToastStore } from '@/stores/toast'

/* Plan Day 15: a System Admin creates users, assigns roles, deactivates them, resets passwords. */
const toast = useToastStore()
const session = useSessionStore()
const queryClient = useQueryClient()
const query = useQuery({ queryKey: ['users'], queryFn: fetchUsers })
const users = computed(() => query.data.value?.data ?? [])
const roles = computed(() => query.data.value?.roles ?? [])
const errors = ref<string[]>([])
/** Errors for the add-user form, shown under each field. */
const formErrors = ref<Record<string, string>>({})
const refresh = () => queryClient.invalidateQueries({ queryKey: ['users'] })

// --- Add user ---
const adding = ref(false)
const blank = () => ({ name: '', username: '', email: '', role: 'viewer', password: generatePassword() })
const form = ref(blank())
// The password is shown once, so the admin can hand it over; it is never shown again.
const handover = ref<{ username: string; password: string } | null>(null)

const create = useMutation({
  mutationFn: () => createUser({ ...form.value, username: form.value.username.trim().toLowerCase() }),
  onSuccess: (u) => {
    handover.value = { username: u.username, password: form.value.password }
    adding.value = false
    form.value = blank()
    errors.value = []
    formErrors.value = {}
    refresh()
  },
  onError: (e) => {
    formErrors.value = fieldErrors(e)
    // Anything that is not about one field (e.g. no permission) goes in the list above.
    errors.value = Object.keys(formErrors.value).length ? [] : errorMessages(e)
  },
})

// --- Changes to existing users ---
const change = useMutation({
  mutationFn: ({ user, changes }: { user: ManagedUser; changes: Parameters<typeof updateUser>[1] }) => updateUser(user.id, changes),
  onSuccess: (u) => {
    toast.show(`${u.name} updated`)
    errors.value = []
    refresh()
  },
  onError: (e) => {
    errors.value = errorMessages(e)
    refresh()
  },
})

function setRole(user: ManagedUser, role: string) {
  if (role === user.role) return
  const label = roles.value.find((r) => r.value === role)?.label ?? role
  if (window.confirm(`Change ${user.name}'s role to ${label}? Their access changes at once.`)) change.mutate({ user, changes: { role } })
  else refresh()
}

function toggleActive(user: ManagedUser) {
  const verb = user.is_active ? 'Deactivate' : 'Reactivate'
  const note = user.is_active ? ' They will be signed out and cannot sign in until reactivated.' : ''
  if (window.confirm(`${verb} ${user.name}?${note}`)) change.mutate({ user, changes: { is_active: !user.is_active } })
}

const reset = useMutation({
  mutationFn: ({ user, password }: { user: ManagedUser; password: string }) => resetUserPassword(user.id, password),
  onSuccess: (u, { password }) => {
    handover.value = { username: u.username, password }
    errors.value = []
  },
  onError: (e) => (errors.value = errorMessages(e)),
})

function resetPassword(user: ManagedUser) {
  if (window.confirm(`Set a new password for ${user.name}? They will be signed out of every device.`))
    reset.mutate({ user, password: generatePassword() })
}

async function copyHandover() {
  if (!handover.value) return
  await navigator.clipboard.writeText(handover.value.password)
  toast.show('Password copied')
}

const lastSeen = (iso: string | null) => (iso ? new Date(iso).toLocaleString('en-PH', { dateStyle: 'medium', timeStyle: 'short' }) : 'Never')
const isMe = (u: ManagedUser) => u.id === session.user?.id
</script>

<template>
  <div class="chead">
    <div>
      <h2>Users &amp; roles</h2>
      <div class="mute small">{{ users.filter((u) => u.is_active).length }} active of {{ users.length }} · role changes are written to the audit log</div>
    </div>
    <button v-if="!adding" class="btn p" @click="adding = true; handover = null">+ Add user</button>
  </div>

  <div v-if="errors.length" class="errs" role="alert"><b>Not saved:</b><ul><li v-for="e in errors" :key="e">{{ e }}</li></ul></div>

  <div v-if="handover" class="handover" role="status">
    <div>
      <b>Password for {{ handover.username }}:</b> <code class="mono">{{ handover.password }}</code>
      <div class="small">Give it to them in person or by a private message. It will not be shown again; ask them to keep it private.</div>
    </div>
    <div class="hbtns">
      <button class="btn" @click="copyHandover">Copy</button>
      <button class="btn" @click="handover = null">Done</button>
    </div>
  </div>

  <form v-if="adding" class="form addf" @submit.prevent="create.mutate()">
    <label class="f">Full name<input v-model="form.name" required maxlength="255" autocomplete="off" :aria-invalid="!!formErrors.name" />
      <small v-if="formErrors.name" class="err">{{ formErrors.name }}</small></label>
    <label class="f">Username<input v-model="form.username" required minlength="3" maxlength="40" pattern="[a-zA-Z0-9._\-]+" autocomplete="off" placeholder="e.g. msantos" :aria-invalid="!!formErrors.username" />
      <small v-if="formErrors.username" class="err">{{ formErrors.username }}</small></label>
    <label class="f">Email<input v-model="form.email" type="email" required maxlength="255" autocomplete="off" :aria-invalid="!!formErrors.email" />
      <small v-if="formErrors.email" class="err">{{ formErrors.email }}</small></label>
    <label class="f">Role
      <select v-model="form.role" :aria-invalid="!!formErrors.role"><option v-for="r in roles" :key="r.value" :value="r.value">{{ r.label }}</option></select>
      <small v-if="formErrors.role" class="err">{{ formErrors.role }}</small>
    </label>
    <label class="f wide">Initial password
      <span class="pw"><input v-model="form.password" required minlength="10" class="mono" autocomplete="new-password" :aria-invalid="!!formErrors.password" /><button type="button" class="btn" @click="form.password = generatePassword()">New</button></span>
      <small v-if="formErrors.password" class="err">{{ formErrors.password }}</small>
      <span v-else class="mute small">At least 10 characters with upper- and lower-case letters and a number. Shown once after saving.</span>
    </label>
    <div class="iact wide">
      <button type="button" class="btn" @click="adding = false; errors = []; formErrors = {}">Cancel</button>
      <button class="btn p" :disabled="create.isPending.value">{{ create.isPending.value ? 'Adding…' : 'Add user' }}</button>
    </div>
  </form>

  <div v-if="query.isLoading.value" class="empty">Loading users…</div>
  <div v-else class="scroll">
    <table>
      <thead><tr><th>Name</th><th>Username</th><th>Role</th><th>Status</th><th>Last sign-in</th><th /></tr></thead>
      <tbody>
        <tr v-for="u in users" :key="u.id" :class="{ off: !u.is_active }">
          <td><b>{{ u.name }}</b><span v-if="isMe(u)" class="mute small"> (you)</span><div class="mute small">{{ u.email }}</div></td>
          <td class="mono">{{ u.username }}</td>
          <td>
            <select :value="u.role ?? ''" :disabled="isMe(u) || !u.is_active || change.isPending.value" :aria-label="`Role for ${u.name}`" @change="(e) => setRole(u, (e.target as HTMLSelectElement).value)">
              <option v-if="!u.role" value="">No role</option>
              <option v-for="r in roles" :key="r.value" :value="r.value">{{ r.label }}</option>
            </select>
          </td>
          <td><StatusBadge :tone="u.is_active ? 'ok' : 'warn'">{{ u.is_active ? 'Active' : 'Deactivated' }}</StatusBadge></td>
          <td class="small">{{ lastSeen(u.last_login_at) }}</td>
          <td class="acts">
            <template v-if="!isMe(u)">
              <button class="btn sm" :disabled="!u.is_active || reset.isPending.value" @click="resetPassword(u)">Reset password</button>
              <button class="btn sm" :class="{ d: u.is_active }" :disabled="change.isPending.value" @click="toggleActive(u)">{{ u.is_active ? 'Deactivate' : 'Reactivate' }}</button>
            </template>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
  <RoleMatrix />
</template>

<style scoped>
.errs { margin: 0 20px 12px; padding: 10px 12px; border-radius: 6px; background: var(--redBg); color: var(--red); font-size: 13px; }
.errs ul { margin: 4px 0 0; padding-left: 18px; }
.handover { display: flex; gap: 12px; justify-content: space-between; align-items: center; margin: 0 20px 12px; padding: 12px; border-radius: 6px; background: var(--greenBg, #ECFDF3); border: 1px solid var(--line); }
.handover code { font-size: 15px; padding: 2px 6px; background: #fff; border-radius: 4px; user-select: all; }
.hbtns { display: flex; gap: 8px; }
.addf { border-bottom: 1px solid var(--line); margin-bottom: 8px; }
.wide { grid-column: 1 / -1; }
.pw { display: flex; gap: 8px; }
.pw input { flex: 1; }
.acts { display: flex; gap: 6px; justify-content: flex-end; }
.sm { padding: 4px 10px; min-height: 30px; }
tr.off td { color: var(--mute); }
</style>
