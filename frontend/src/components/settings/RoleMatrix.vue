<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { fetchRoles } from '@/lib/reports'

/** What each role may do (plan Day 74 role review), from the server's own rules. */
const query = useQuery({ queryKey: ['roles'], queryFn: fetchRoles, staleTime: Infinity })
</script>

<template>
  <details class="matrix">
    <summary><b>What each role can do</b> <span class="mute small">· the same rules the server enforces</span></summary>
    <p v-if="query.isPending.value" class="mute small">Loading…</p>
    <template v-else-if="query.data.value">
      <dl class="roles small">
        <template v-for="r in query.data.value.roles" :key="r.value"><dt>{{ r.label }}</dt><dd>{{ r.description }}</dd></template>
      </dl>
      <div class="scroll">
        <table class="small">
          <thead>
            <tr><th>Can …</th><th v-for="r in query.data.value.roles" :key="r.value" class="c">{{ r.label }}</th></tr>
          </thead>
          <tbody>
            <tr v-for="p in query.data.value.permissions" :key="p.value">
              <td>{{ p.label }}</td>
              <td v-for="r in query.data.value.roles" :key="r.value" class="c">
                <span v-if="p.roles.includes(r.value)" aria-label="yes">✓</span><span v-else class="sr">no</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>
  </details>
</template>

<style scoped>
.matrix { margin: 8px 20px 20px; border: 1px solid var(--line); border-radius: 8px; padding: 12px 14px; }
summary { cursor: pointer; }
.roles { display: grid; grid-template-columns: max-content 1fr; gap: 4px 14px; margin: 12px 0; }
.roles dt { font-weight: 600; }
.roles dd { margin: 0; color: var(--mute); }
.c { text-align: center; }
td.c span[aria-label] { color: var(--green); font-weight: 700; }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
</style>
