<script setup lang="ts">
import { ref, watch } from 'vue'
import { errorMessage } from '@/lib/api'
import { createOwner, searchOwners, type ApiOwner, type OwnerKind } from '@/lib/parcels'
import { useToastStore } from '@/stores/toast'

/**
 * Picks the declared owner: type part of a name (typos are fine, the search is fuzzy), choose
 * from the matches, or add a new owner. Matches are shown first so duplicates are avoided.
 */
const model = defineModel<{ id: number; name: string } | null>({ required: true })
defineProps<{ error?: string }>()
const toast = useToastStore()

const text = ref('')
const open = ref(false)
const matches = ref<ApiOwner[]>([])
const searching = ref(false)
const kind = ref<OwnerKind>('individual')
const adding = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined
let latest = 0

watch(text, (q) => {
  clearTimeout(timer)
  if (q.trim().length < 2) {
    matches.value = []
    return
  }
  timer = setTimeout(async () => {
    const mine = ++latest
    searching.value = true
    try {
      const found = await searchOwners(q.trim())
      if (mine === latest) matches.value = found
    } catch (e) {
      toast.show(errorMessage(e, 'Owners could not be searched'))
    } finally {
      if (mine === latest) searching.value = false
    }
  }, 250)
})

function choose(o: { id: number; name: string }) {
  model.value = { id: o.id, name: o.name }
  text.value = ''
  open.value = false
}

async function addNew() {
  adding.value = true
  try {
    const { data, meta } = await createOwner({ kind: kind.value, name: text.value.trim() })
    choose(data)
    if (meta.possible_duplicates.length)
      toast.show(`Added. Check for a duplicate: ${meta.possible_duplicates.map((d) => d.name).join(', ')}`)
  } catch (e) {
    toast.show(errorMessage(e, 'The owner could not be added'))
  } finally {
    adding.value = false
  }
}
</script>

<template>
  <div class="op">
    <div v-if="model && !open" class="chosen">
      <b>{{ model.name }}</b>
      <button type="button" class="link" @click="open = true">Change</button>
      <button type="button" class="link" @click="model = null">Remove</button>
    </div>
    <template v-else>
      <input
        v-model="text"
        type="search"
        placeholder="Type an owner's name"
        aria-label="Search owners"
        :aria-invalid="!!error"
        autocomplete="off"
        @focus="open = true"
      />
      <div v-if="text.trim().length >= 2" class="list" role="listbox" aria-label="Matching owners">
        <button v-for="o in matches" :key="o.id" type="button" role="option" class="opt" @click="choose(o)">
          <b>{{ o.name }}</b>
          <span class="mute">{{ [o.tin, o.address].filter(Boolean).join(' · ') || o.kind }}</span>
        </button>
        <div v-if="searching" class="mute pad">Searching…</div>
        <div v-else-if="!matches.length" class="mute pad">No owner with a similar name.</div>
        <div class="add">
          <select v-model="kind" aria-label="New owner type">
            <option value="individual">Individual</option>
            <option value="company">Company</option>
            <option value="government">Government</option>
            <option value="other">Other</option>
          </select>
          <button type="button" class="btn" :disabled="adding" @click="addNew">Add “{{ text.trim() }}” as new owner</button>
        </div>
      </div>
      <button v-if="model" type="button" class="link" @click="open = false">Keep {{ model.name }}</button>
    </template>
  </div>
</template>

<style scoped>
.op { display: grid; gap: 6px; font-weight: 400; }
.op input { height: 42px; border: 1px solid var(--line); border-radius: 6px; padding: 0 12px; background: var(--card); font-size: 16px; }
.op input[aria-invalid='true'] { border-color: var(--red); }
.chosen { display: flex; gap: 12px; align-items: center; min-height: 42px; }
.chosen b { margin-right: auto; }
.list { border: 1px solid var(--line); border-radius: 6px; display: grid; max-height: 280px; overflow: auto; }
.opt { display: grid; gap: 2px; text-align: left; border: 0; border-bottom: 1px solid var(--line); background: var(--card); padding: 9px 12px; cursor: pointer; font-size: 13px; }
.opt:hover, .opt:focus-visible { background: var(--blueBg); }
.pad { padding: 9px 12px; font-size: 13px; }
.add { display: flex; gap: 8px; padding: 8px; background: var(--soft); flex-wrap: wrap; }
.add select { height: 40px; border: 1px solid var(--line); border-radius: 6px; padding: 0 8px; background: var(--card); }
.add .btn { flex: 1; white-space: normal; }
.link { border: 0; background: none; color: var(--blue); font-weight: 600; cursor: pointer; padding: 4px 0; justify-self: start; }
</style>
