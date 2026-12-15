<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useQueryClient } from '@tanstack/vue-query'
import { errorMessage } from '@/lib/api'
import { IMPORT_COLUMNS, IMPORT_EXAMPLE, importMachinery, peso, type ImportResult } from '@/lib/machinery'
import { useToastStore } from '@/stores/toast'

/**
 * Machinery from a spreadsheet (plan Day 64): choose a file, see every row checked, then import
 * them all. Nothing is saved while any row is wrong.
 */
const open = defineModel<boolean>('open', { required: true })
const queryClient = useQueryClient()
const toast = useToastStore()

const dialog = ref<HTMLDialogElement | null>(null)
watch(open, (on) => (on ? dialog.value?.showModal() : dialog.value?.close()), { flush: 'post' })
watch(open, (on) => {
  if (!on) {
    file.value = null
    result.value = null
    error.value = ''
  }
})

const file = ref<File | null>(null)
const result = ref<ImportResult | null>(null)
const error = ref('')
const busy = ref<'' | 'checking' | 'saving'>('')
const ready = computed(() => !!result.value && result.value.errors.length === 0 && result.value.rows > 0)

async function check(f: File | null | undefined) {
  if (!f) return
  file.value = f
  result.value = null
  error.value = ''
  busy.value = 'checking'
  try {
    result.value = await importMachinery(f, false)
  } catch (e) {
    error.value = errorMessage(e, 'The file could not be read.')
  } finally {
    busy.value = ''
  }
}

async function save() {
  if (!file.value) return
  busy.value = 'saving'
  try {
    const r = await importMachinery(file.value, true)
    if (r.saved > 0) {
      toast.show(`${r.saved.toLocaleString()} ${r.saved === 1 ? 'machine' : 'machines'} imported`)
      await queryClient.invalidateQueries({ queryKey: ['machinery'] })
      open.value = false
    } else {
      result.value = r // something changed since the check
    }
  } catch (e) {
    error.value = errorMessage(e, 'The machinery could not be imported.')
  } finally {
    busy.value = ''
  }
}

/** A CSV with the columns the import reads, and one example row to replace. */
function template() {
  const cell = (v: string) => (/[",\n]/.test(v) ? `"${v.replace(/"/g, '""')}"` : v)
  const csv = [IMPORT_COLUMNS, IMPORT_EXAMPLE].map((r) => r.map(cell).join(',')).join('\r\n') + '\r\n'
  const a = document.createElement('a')
  a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv' }))
  a.download = 'machinery-template.csv'
  a.click()
  setTimeout(() => URL.revokeObjectURL(a.href), 1000)
}
</script>

<template>
  <dialog ref="dialog" class="dlg" aria-labelledby="mimport-title" @close="open = false">
    <div class="dh">
      <h2 id="mimport-title">Import machinery</h2>
      <button class="x" aria-label="Close" @click="open = false">✕</button>
    </div>
    <p class="mute small">
      One machine per row, under a header row, in a CSV, Excel (.xlsx) or OpenDocument (.ods) file of up to 5,000 rows. Each row needs the parcel's
      <b>PIN</b>, a <b>name</b> and the <b>acquisition cost</b>; the other columns are optional. A <b>building</b> is found by its name on that parcel.
      <button class="lk" type="button" @click="template">Download the template</button>
    </p>

    <label class="drop" :class="{ has: file }">
      <input type="file" accept=".csv,.xlsx,.ods" class="sr" @change="check(($event.target as HTMLInputElement).files?.[0])" />
      <b>{{ file ? file.name : 'Choose a file' }}</b>
      <span class="mute small">{{ busy === 'checking' ? 'Checking every row…' : file ? 'Click to choose another file' : 'Every row is checked before anything is saved' }}</span>
    </label>

    <p v-if="error" class="err small" role="alert">{{ error }}</p>

    <template v-if="result">
      <p v-if="result.unknown_columns.length" class="mute small">Not imported, not columns the import knows: {{ result.unknown_columns.join(', ') }}.</p>
      <template v-if="result.errors.length">
        <p class="err small">
          {{ new Set(result.errors.map((e) => e.row)).size.toLocaleString() }} of {{ result.rows.toLocaleString() }} rows need fixing. Correct them in the file and choose it again; nothing is saved until every row is right.
        </p>
        <ul class="errs small">
          <li v-for="(e, i) in result.errors" :key="i"><b>Row {{ e.row }}</b> {{ e.message }}</li>
          <li v-if="result.more_errors" class="mute">and {{ result.more_errors.toLocaleString() }} more</li>
        </ul>
      </template>
      <template v-else-if="result.rows">
        <p class="ok small">All {{ result.rows.toLocaleString() }} rows are ready to import.</p>
        <table class="prev small">
          <thead><tr><th>Row</th><th>PIN</th><th>Name</th><th>Acquisition cost</th></tr></thead>
          <tbody>
            <tr v-for="p in result.preview" :key="p.row"><td>{{ p.row }}</td><td class="mono">{{ p.pin }}</td><td>{{ p.name }}</td><td>{{ peso(p.acquisition_cost) }}</td></tr>
          </tbody>
        </table>
        <p v-if="result.rows > result.preview.length" class="mute small">and {{ (result.rows - result.preview.length).toLocaleString() }} more</p>
      </template>
    </template>

    <div class="acts">
      <button class="btn p" :disabled="!ready || !!busy" @click="save">{{ busy === 'saving' ? 'Importing…' : result?.rows ? `Import ${result.rows.toLocaleString()} ${result.rows === 1 ? 'machine' : 'machines'}` : 'Import' }}</button>
      <button class="btn" :disabled="busy === 'saving'" @click="open = false">Cancel</button>
    </div>
  </dialog>
</template>

<style scoped>
.dlg { margin: auto; width: min(600px, calc(100vw - 32px)); border: 1px solid var(--line); border-radius: 10px; padding: 20px 22px; background: var(--card); color: var(--ink); box-shadow: 0 12px 40px #0003; }
.dlg::backdrop { background: #0f172a66; }
.dlg p { margin: 10px 0; line-height: 1.45; }
.dh { display: flex; align-items: center; justify-content: space-between; }
.dh h2 { margin: 0; font-size: 18px; color: var(--head); }
.x { border: 0; background: none; font-size: 16px; cursor: pointer; color: var(--mute); padding: 6px; }
.lk { border: 0; background: none; padding: 0; color: var(--blue); cursor: pointer; font: inherit; text-decoration: underline; }
.drop { display: grid; gap: 2px; justify-items: center; padding: 18px; border: 1.5px dashed var(--line); border-radius: 8px; cursor: pointer; text-align: center; }
.drop.has { border-style: solid; border-color: var(--blue); background: var(--blueBg); }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
.errs { margin: 0; padding-left: 18px; max-height: 220px; overflow: auto; display: grid; gap: 3px; }
.err { color: var(--red); }
.ok { color: #067647; }
.prev { width: 100%; border-collapse: collapse; }
.prev th, .prev td { text-align: left; padding: 4px 6px; border-bottom: 1px solid var(--line); }
.acts { display: flex; gap: 12px; margin-top: 14px; }
</style>
