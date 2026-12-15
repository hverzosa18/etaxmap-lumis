<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { errorMessage } from '@/lib/api'
import { DOCUMENT_TYPES, MAX_DOCUMENT_MB, deleteDocument, fileSize, listDocuments, updateDocument, uploadDocument, type ApiDocument } from '@/lib/documents'
import { useSessionStore } from '@/stores/session'
import { useToastStore } from '@/stores/toast'

/** A parcel's documents (plan Day 71): titles, tax declarations, deeds, plans. */
const props = defineProps<{ parcelId: number; retired: boolean }>()
const session = useSessionStore()
const toast = useToastStore()
const queryClient = useQueryClient()
const query = useQuery({ queryKey: computed(() => ['documents', props.parcelId]), queryFn: () => listDocuments(props.parcelId), staleTime: 30_000 })
const own = computed(() => (query.data.value?.data ?? []).filter((d) => !d.from_pin))
const inherited = computed(() => (query.data.value?.data ?? []).filter((d) => d.from_pin))
const kinds = computed(() => query.data.value?.meta.kinds ?? [])
const canEdit = computed(() => session.can('documents.manage') && !props.retired)

// ------------------------------------------------------------------ adding and editing
const form = ref<{ doc: ApiDocument | null } | null>(null)
const fields = reactive({ kind: 'title', title: '', reference_no: '', issued_on: '', remarks: '' })
const file = ref<File | null>(null)
const errors = ref<Record<string, string>>({})
const progress = ref<number | null>(null)
const today = new Date().toISOString().slice(0, 10)
watch(() => props.parcelId, () => (form.value = null))

function start(doc: ApiDocument | null) {
  Object.assign(fields, {
    kind: doc?.kind ?? 'title', title: doc?.title ?? '', reference_no: doc?.reference_no ?? '', issued_on: doc?.issued_on ?? '', remarks: doc?.remarks ?? '',
  })
  file.value = null
  errors.value = {}
  form.value = { doc }
}
function pick(f: File | null | undefined) {
  if (!f) return
  if (f.size > MAX_DOCUMENT_MB * 1024 * 1024) return toast.show(`${f.name} is larger than ${MAX_DOCUMENT_MB} MB.`)
  file.value = f
  if (!fields.title) fields.title = f.name.replace(/\.[^.]+$/, '').replace(/[_-]+/g, ' ')
}
async function save() {
  if (!form.value) return
  errors.value = {}
  const data = { ...fields, reference_no: fields.reference_no.trim() || null, issued_on: fields.issued_on || null, remarks: fields.remarks.trim() || null, title: fields.title.trim() }
  progress.value = 0
  try {
    if (form.value.doc) await updateDocument(form.value.doc.id, data)
    else if (file.value) await uploadDocument(props.parcelId, file.value, data, (p) => (progress.value = p))
    toast.show(form.value.doc ? 'Document saved' : 'Document added')
    form.value = null
    await queryClient.invalidateQueries({ queryKey: ['documents'] })
  } catch (e) {
    const data = (e as { response?: { data?: { errors?: Record<string, string[]> } } }).response?.data
    if (data?.errors) errors.value = Object.fromEntries(Object.entries(data.errors).map(([k, v]) => [k, v[0] ?? '']))
    else toast.show(errorMessage(e, 'The document could not be saved.'))
  } finally {
    progress.value = null
  }
}
async function remove(d: ApiDocument) {
  if (!confirm(`Remove “${d.title}”? Its file is deleted too.`)) return
  try {
    await deleteDocument(d.id)
    toast.show('Document removed')
    await queryClient.invalidateQueries({ queryKey: ['documents'] })
  } catch (e) {
    toast.show(errorMessage(e, 'The document could not be removed.'))
  }
}
const icon = (mime: string) => (mime === 'application/pdf' ? 'PDF' : mime.startsWith('image/') ? 'IMG' : /sheet|excel/.test(mime) ? 'XLS' : 'DOC')
</script>

<template>
  <form v-if="form" class="dform" @submit.prevent="save">
    <b>{{ form.doc ? 'Edit document' : 'Add a document' }}</b>
    <label v-if="!form.doc" class="drop" :class="{ has: file }">
      <input type="file" :accept="DOCUMENT_TYPES" class="sr" @change="pick(($event.target as HTMLInputElement).files?.[0])" />
      <b>{{ file ? file.name : 'Choose a file' }}</b>
      <span class="mute small">{{ file ? fileSize(file.size) : `PDF, picture, Word or Excel, up to ${MAX_DOCUMENT_MB} MB` }}</span>
    </label>
    <small v-if="errors.file" class="err">{{ errors.file }}</small>
    <label class="f">
      Kind
      <select v-model="fields.kind" :aria-invalid="!!errors.kind">
        <option v-for="k in kinds" :key="k.value" :value="k.value">{{ k.label }}</option>
      </select>
    </label>
    <label class="f">
      Title
      <input v-model="fields.title" maxlength="200" required placeholder="e.g. TCT No. T-12345" :aria-invalid="!!errors.title" />
      <small v-if="errors.title" class="err">{{ errors.title }}</small>
    </label>
    <div class="row">
      <label class="f">Reference no.<input v-model="fields.reference_no" maxlength="100" /></label>
      <label class="f">
        Date issued
        <input v-model="fields.issued_on" type="date" :max="today" :aria-invalid="!!errors.issued_on" />
        <small v-if="errors.issued_on" class="err">{{ errors.issued_on }}</small>
      </label>
    </div>
    <label class="f">Remarks<textarea v-model="fields.remarks" rows="2" maxlength="1000" /></label>
    <div v-if="progress !== null && !form.doc" class="bar" role="progressbar" :aria-valuenow="progress"><i :style="{ width: progress + '%' }" /></div>
    <div class="acts">
      <button class="btn p" type="submit" :disabled="progress !== null || (!form.doc && !file) || !fields.title.trim()">
        {{ progress !== null ? 'Saving…' : form.doc ? 'Save document' : 'Upload' }}
      </button>
      <button class="btn" type="button" :disabled="progress !== null" @click="form = null">Cancel</button>
    </div>
  </form>

  <div v-else class="dlist">
    <p v-if="query.isPending.value" class="mute small">Loading documents…</p>
    <p v-else-if="query.isError.value" class="err small">The documents could not be loaded.</p>
    <template v-else>
      <p v-if="!own.length" class="mute small">No documents on this parcel yet.</p>
      <article v-for="d in own" :key="d.id" class="doc">
        <span class="ic">{{ icon(d.mime) }}</span>
        <span class="nm">
          <a :href="d.url" target="_blank" rel="noopener"><b>{{ d.title }}</b></a>
          <span class="mute small">{{ [d.kind_label, d.reference_no, d.issued_on].filter(Boolean).join(' · ') }}</span>
          <span class="mute small">{{ fileSize(d.size) }} · added by {{ d.added_by ?? 'someone' }}<template v-if="d.created_at"> on {{ new Date(d.created_at).toLocaleDateString() }}</template></span>
          <span v-if="d.remarks" class="small rem">{{ d.remarks }}</span>
        </span>
        <span v-if="canEdit" class="acts">
          <button class="btn sm" @click="start(d)">Edit</button>
          <button class="btn sm danger" @click="remove(d)">Remove</button>
        </span>
      </article>
      <button v-if="canEdit" class="btn p add" @click="start(null)">Add document</button>
      <p v-else-if="retired" class="mute small">Retired parcels are read-only.</p>

      <template v-if="inherited.length">
        <h4 class="small">From the parcels this one came from</h4>
        <article v-for="d in inherited" :key="d.id" class="doc from">
          <span class="ic">{{ icon(d.mime) }}</span>
          <span class="nm">
            <a :href="d.url" target="_blank" rel="noopener"><b>{{ d.title }}</b></a>
            <span class="mute small">{{ [d.kind_label, d.reference_no, d.issued_on].filter(Boolean).join(' · ') }}</span>
            <span class="mute small">On parcel <span class="mono">{{ d.from_pin }}</span></span>
          </span>
        </article>
      </template>
    </template>
  </div>
</template>

<style scoped>
.dlist, .dform { display: grid; gap: 10px; padding: 10px 0; align-content: start; }
.dlist p, .dform p { margin: 0; }
.doc { display: flex; gap: 10px; align-items: flex-start; padding: 10px 12px; border: 1px solid var(--line); border-radius: 8px; background: var(--card); }
.doc.from { background: var(--soft); }
.ic { flex: none; width: 36px; height: 36px; border-radius: 6px; display: grid; place-items: center; font-size: 11px; font-weight: 700; background: var(--blueBg); color: var(--blue); }
.nm { display: grid; gap: 2px; flex: 1; min-width: 0; }
.nm a { color: inherit; overflow-wrap: anywhere; }
.rem { white-space: pre-line; }
.acts { display: flex; gap: 6px; }
.dform .acts .btn { flex: 1; }
.add { justify-self: start; }
h4 { margin: 8px 0 0; color: var(--mute); font-weight: 600; }
.row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.f { display: grid; gap: 6px; font-size: 13px; font-weight: 600; }
.f small { font-weight: 400; }
.f textarea { border: 1px solid var(--line); border-radius: 6px; padding: 10px 12px; background: var(--card); font: inherit; font-size: 16px; font-weight: 400; resize: vertical; }
.f :is(input, select)[aria-invalid='true'] { border-color: var(--red); }
.drop { display: grid; gap: 2px; justify-items: center; padding: 16px; border: 1.5px dashed var(--line); border-radius: 8px; cursor: pointer; text-align: center; }
.drop.has { border-style: solid; border-color: var(--blue); background: var(--blueBg); }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
.bar { height: 6px; background: var(--soft); border-radius: 3px; overflow: hidden; }
.bar i { display: block; height: 100%; background: var(--blue); }
.btn.sm { padding: 4px 10px; font-size: 12px; }
.danger { color: #B42318; border-color: #FDA29B; }
.err { color: var(--red); font-weight: 400; }
</style>
