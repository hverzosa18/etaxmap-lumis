<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { errorMessage } from '@/lib/api'
import { captionPhoto, deletePhoto, listPhotos, uploadPhoto, type ApiPhoto, type PhotoOwner } from '@/lib/photos'
import { useToastStore } from '@/stores/toast'

/**
 * The photos of a building or a parcel (plan Day 60): thumbnails, a larger view with the time
 * and place the camera recorded, and uploading several at once.
 */
const props = defineProps<{ of: PhotoOwner; ofId: number; canEdit: boolean; title?: string }>()
const emit = defineEmits<{ showOnMap: [location: { lat: number; lng: number }] }>()
const toast = useToastStore()
const queryClient = useQueryClient()

const key = computed(() => ['photos', props.of, props.ofId])
const query = useQuery({
  queryKey: key,
  queryFn: () => listPhotos(props.of, props.ofId),
  staleTime: 30_000,
  // New uploads are made into thumbnails in the background: look again until they are done.
  refetchInterval: (q) => ((q.state.data ?? []).some((p) => p.status === 'processing') ? 2000 : false),
})
const photos = computed(() => query.data.value ?? [])

async function refresh() {
  await queryClient.invalidateQueries({ queryKey: ['photos'] })
  // Building rows show their photo count.
  if (props.of === 'building') await queryClient.invalidateQueries({ queryKey: ['buildings'] })
}

// ------------------------------------------------------------ upload
const input = ref<HTMLInputElement | null>(null)
const uploading = ref(0)
const MAX_MB = 20
async function upload(files: FileList | null) {
  if (!files?.length) return
  const list = Array.from(files)
  uploading.value = list.length
  let failed = 0
  for (const file of list) {
    if (file.size > MAX_MB * 1024 * 1024) {
      toast.show(`${file.name} is larger than ${MAX_MB} MB`)
      failed++
    } else {
      try {
        await uploadPhoto(props.of, props.ofId, file)
      } catch (e) {
        toast.show(errorMessage(e, `${file.name} could not be uploaded.`))
        failed++
      }
    }
    uploading.value--
  }
  if (input.value) input.value.value = ''
  const done = list.length - failed
  if (done) toast.show(`${done} ${done === 1 ? 'photo' : 'photos'} uploaded`)
  await refresh()
}

// ------------------------------------------------------------ larger view
const openId = ref<number | null>(null)
const open = computed(() => photos.value.find((p) => p.id === openId.value) ?? null)
const caption = ref('')
watch(open, (p) => (caption.value = p?.caption ?? ''))
watch(() => props.ofId, () => (openId.value = null))
function step(by: number) {
  const ready = photos.value
  const i = ready.findIndex((p) => p.id === openId.value)
  if (i < 0 || !ready.length) return
  openId.value = ready[(i + by + ready.length) % ready.length]!.id
}
function onKey(e: KeyboardEvent) {
  if (openId.value === null || (e.target as HTMLElement)?.tagName === 'INPUT') return
  if (e.key === 'Escape') openId.value = null
  if (e.key === 'ArrowRight') step(1)
  if (e.key === 'ArrowLeft') step(-1)
}
window.addEventListener('keydown', onKey)
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))

const savingCaption = ref(false)
async function saveCaption(p: ApiPhoto) {
  const next = caption.value.trim() || null
  if (next === p.caption) return
  savingCaption.value = true
  try {
    await captionPhoto(p.id, next)
    await refresh()
  } catch (e) {
    toast.show(errorMessage(e, 'The caption could not be saved.'))
  } finally {
    savingCaption.value = false
  }
}
async function remove(p: ApiPhoto) {
  if (!confirm('Remove this photo? This cannot be undone.')) return
  try {
    await deletePhoto(p.id)
    openId.value = null
    toast.show('Photo removed')
    await refresh()
  } catch (e) {
    toast.show(errorMessage(e, 'The photo could not be removed.'))
  }
}

const when = (p: ApiPhoto) => {
  const t = p.taken_at ?? p.created_at
  if (!t) return ''
  const d = new Date(t).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
  return p.taken_at ? `Taken ${d}` : `Uploaded ${d}`
}
</script>

<template>
  <div class="gallery">
    <div class="head">
      <b class="small">{{ title ?? 'Photos' }}</b>
      <span v-if="photos.length" class="mute small">{{ photos.length }}</span>
      <template v-if="canEdit">
        <button class="btn sm" :disabled="uploading > 0" @click="input?.click()">{{ uploading ? `Uploading ${uploading}…` : 'Add photos' }}</button>
        <input ref="input" type="file" accept="image/jpeg,image/png,image/webp" multiple hidden @change="upload(($event.target as HTMLInputElement).files)" />
      </template>
    </div>
    <p v-if="query.isError.value" class="err small">The photos could not be loaded.</p>
    <p v-else-if="!query.isPending.value && !photos.length" class="mute small">No photos yet.</p>
    <div v-else class="thumbs">
      <button v-for="p in photos" :key="p.id" class="th" :title="p.caption ?? when(p)" @click="openId = p.id">
        <img v-if="p.status === 'ready'" :src="p.thumb_url" :alt="p.caption ?? 'Photo'" loading="lazy" />
        <span v-else-if="p.status === 'processing'" class="ph small mute">Processing…</span>
        <span v-else class="ph small err">Could not be read</span>
        <i v-if="p.location" class="pin" title="Has a GPS position" />
      </button>
    </div>

    <Teleport to="body">
      <div v-if="open" class="viewer" role="dialog" aria-modal="true" aria-label="Photo" @click.self="openId = null">
        <figure>
          <img v-if="open.status === 'ready'" :src="open.url" :alt="open.caption ?? 'Photo'" />
          <p v-else class="ph">{{ open.status === 'processing' ? 'Still processing…' : 'This file could not be read as a photo.' }}</p>
          <figcaption>
            <input v-if="canEdit" v-model="caption" class="cap" maxlength="200" placeholder="Add a caption" :disabled="savingCaption" @keydown.enter="saveCaption(open)" @blur="saveCaption(open)" />
            <b v-else-if="open.caption">{{ open.caption }}</b>
            <span class="small">
              {{ when(open) }}<template v-if="open.uploaded_by"> · by {{ open.uploaded_by }}</template>
              <template v-if="open.width"> · {{ open.width }}×{{ open.height }}</template>
            </span>
            <span class="acts">
              <button v-if="open.location" class="btn sm" @click="emit('showOnMap', open.location); openId = null">Show where taken</button>
              <button v-if="photos.length > 1" class="btn sm" aria-label="Previous photo" @click="step(-1)">‹</button>
              <button v-if="photos.length > 1" class="btn sm" aria-label="Next photo" @click="step(1)">›</button>
              <button v-if="canEdit" class="btn sm danger" @click="remove(open)">Remove</button>
              <button class="btn sm" @click="openId = null">Close</button>
            </span>
          </figcaption>
        </figure>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
.gallery { display: grid; gap: 6px; }
.gallery p { margin: 0; }
.head { display: flex; align-items: center; gap: 8px; }
.head .btn { margin-left: auto; }
.thumbs { display: grid; grid-template-columns: repeat(auto-fill, minmax(72px, 1fr)); gap: 6px; }
.th { position: relative; aspect-ratio: 1; padding: 0; border: 1px solid var(--line); border-radius: 6px; overflow: hidden; background: #F2F4F7; cursor: zoom-in; }
.th img { width: 100%; height: 100%; object-fit: cover; display: block; }
.ph { display: grid; place-items: center; height: 100%; padding: 4px; text-align: center; }
.pin { position: absolute; right: 4px; bottom: 4px; width: 8px; height: 8px; border-radius: 50%; background: #1F5FAD; box-shadow: 0 0 0 2px #fff; }
.btn.sm { padding: 4px 10px; font-size: 12px; }
.danger { color: #B42318; border-color: #FDA29B; }
.err { color: var(--red); }
.viewer { position: fixed; inset: 0; z-index: 2000; background: rgb(16 24 40 / 80%); display: grid; place-items: center; padding: 24px; }
.viewer figure { margin: 0; max-width: min(1100px, 100%); max-height: 100%; display: grid; grid-template-rows: minmax(0, 1fr) auto; background: var(--card); border-radius: 10px; overflow: hidden; }
.viewer img { max-width: 100%; max-height: calc(100vh - 160px); object-fit: contain; display: block; margin: 0 auto; background: #101828; }
.viewer .ph { min-width: 320px; min-height: 200px; }
.viewer figcaption { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; padding: 10px 14px; }
.cap { flex: 1 1 200px; font: inherit; }
.acts { display: flex; gap: 6px; margin-left: auto; }
</style>
