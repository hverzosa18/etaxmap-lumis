<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useQueryClient } from '@tanstack/vue-query'
import { errorMessage } from '@/lib/api'
import { BPLS_COLUMNS, BPLS_EXAMPLE, importBusinesses, type BplsImportResult } from '@/lib/businesses'
import { useToastStore } from '@/stores/toast'

/**
 * A BPLS export (plan Day 68): choose the file, see every row checked and matched to its parcel,
 * then import. Businesses already on record (same BPLS ID) are updated, not added again.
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
const result = ref<BplsImportResult | null>(null)
const error = ref('')
const busy = ref<'' | 'checking' | 'saving'>('')
const ready = computed(() => !!result.value && result.value.errors.length === 0 && result.value.created + result.value.updated > 0)
const n = (v: number) => v.toLocaleString()

async function check(f: File | null | undefined) {
  if (!f) return
  file.value = f
  result.value = null
  error.value = ''
  busy.value = 'checking'
  try {
    result.value = await importBusinesses(f, false)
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
    const r = await importBusinesses(file.value, true)
    if (r.saved) {
      toast.show(`${n(r.created)} added, ${n(r.updated)} updated`)
      await queryClient.invalidateQueries({ queryKey: ['businesses'] })
      await queryClient.invalidateQueries({ queryKey: ['business-options'] })
      open.value = false
    } else {
      result.value = r
    }
  } catch (e) {
    error.value = errorMessage(e, 'The businesses could not be imported.')
  } finally {
    busy.value = ''
  }
}

function template() {
  const cell = (v: string) => (/[",\n]/.test(v) ? `"${v.replace(/"/g, '""')}"` : v)
  const csv = [BPLS_COLUMNS, BPLS_EXAMPLE].map((r) => r.map(cell).join(',')).join('\r\n') + '\r\n'
  const a = document.createElement('a')
  a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv' }))
  a.download = 'bpls-businesses-template.csv'
  a.click()
  setTimeout(() => URL.revokeObjectURL(a.href), 1000)
}
</script>

<template>
  <dialog ref="dialog" class="dlg" aria-labelledby="bimport-title" @close="open = false">
    <div class="dh">
      <h2 id="bimport-title">Import businesses from the BPLS</h2>
      <button class="x" aria-label="Close" @click="open = false">✕</button>
    </div>
    <p class="mute small">
      An export of your business permit system: one business per row, in a CSV, Excel (.xlsx) or OpenDocument (.ods) file of up to 5,000 rows. Each row needs the
      <b>business ID</b> the BPLS gives it and the <b>business name</b>. The parcel is found by <b>PIN</b>, else by <b>latitude and longitude</b>. Importing the same
      businesses again updates them. <button class="lk" type="button" @click="template">Download the template</button>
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
        <p class="err small">Some rows need fixing. Correct them in the file and choose it again; nothing is saved until every row is right.</p>
        <ul class="errs small">
          <li v-for="(e, i) in result.errors" :key="i"><b>Row {{ e.row }}</b> {{ e.message }}</li>
          <li v-if="result.more_errors" class="mute">and {{ n(result.more_errors) }} more</li>
        </ul>
      </template>
      <template v-else>
        <dl class="sum small">
          <dt>New businesses</dt><dd>{{ n(result.created) }}</dd>
          <dt>Updated</dt><dd>{{ n(result.updated) }}</dd>
          <dt>Unchanged</dt><dd>{{ n(result.unchanged) }}</dd>
          <dt>On a parcel</dt><dd>{{ n(result.on_parcels) }}</dd>
          <dt>Parcel not found</dt><dd>{{ n(result.not_on_parcels) }}</dd>
        </dl>
        <template v-if="result.unlinked.length">
          <p class="small">
            These have no PIN or GPS position that finds a parcel. They are imported, and can be linked later from a parcel's <b>Businesses</b> tab (<b>Link from the BPLS</b>).
          </p>
          <ul class="errs small">
            <li v-for="u in result.unlinked" :key="u.row"><b>Row {{ u.row }}</b> {{ u.name }}<template v-if="u.address"> · {{ u.address }}</template></li>
            <li v-if="result.not_on_parcels > result.unlinked.length" class="mute">and {{ n(result.not_on_parcels - result.unlinked.length) }} more</li>
          </ul>
        </template>
      </template>
    </template>

    <div class="acts">
      <button class="btn p" :disabled="!ready || !!busy" @click="save">{{ busy === 'saving' ? 'Importing…' : 'Import' }}</button>
      <button class="btn" :disabled="busy === 'saving'" @click="open = false">Cancel</button>
    </div>
  </dialog>
</template>

<style scoped>
.dlg { margin: auto; width: min(620px, calc(100vw - 32px)); border: 1px solid var(--line); border-radius: 10px; padding: 20px 22px; background: var(--card); color: var(--ink); box-shadow: 0 12px 40px #0003; }
.dlg::backdrop { background: #0f172a66; }
.dlg p { margin: 10px 0; line-height: 1.45; }
.dh { display: flex; align-items: center; justify-content: space-between; }
.dh h2 { margin: 0; font-size: 18px; color: var(--head); }
.x { border: 0; background: none; font-size: 16px; cursor: pointer; color: var(--mute); padding: 6px; }
.lk { border: 0; background: none; padding: 0; color: var(--blue); cursor: pointer; font: inherit; text-decoration: underline; }
.drop { display: grid; gap: 2px; justify-items: center; padding: 18px; border: 1.5px dashed var(--line); border-radius: 8px; cursor: pointer; text-align: center; }
.drop.has { border-style: solid; border-color: var(--blue); background: var(--blueBg); }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
.errs { margin: 0; padding-left: 18px; max-height: 200px; overflow: auto; display: grid; gap: 3px; }
.err { color: var(--red); }
.sum { display: grid; grid-template-columns: max-content auto; gap: 4px 16px; margin: 12px 0; }
.sum dt { color: var(--mute); }
.sum dd { margin: 0; font-weight: 600; }
.acts { display: flex; gap: 12px; margin-top: 14px; }
</style>
