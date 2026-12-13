<script setup lang="ts">
import { computed } from 'vue'
import { useInfiniteQuery } from '@tanstack/vue-query'
import { errorMessage } from '@/lib/api'
import { fetchParcelHistory, type HistoryEntry } from '@/lib/parcels'

/** The History tab: who changed what and when, newest first (plan Day 26). */
const props = defineProps<{ parcelId: number }>()

const query = useInfiniteQuery({
  queryKey: computed(() => ['parcel', props.parcelId, 'history']),
  queryFn: ({ pageParam }) => fetchParcelHistory(props.parcelId, pageParam),
  initialPageParam: null as string | null,
  getNextPageParam: (last) => last.next_cursor,
  staleTime: 30_000,
})
const entries = computed(() => query.data.value?.pages.flatMap((p) => p.data) ?? [])

const WHAT: Record<HistoryEntry['event'], string> = {
  created: 'Parcel created',
  updated: 'Changed',
  deleted: 'Deleted',
  restored: 'Restored',
}
const when = (at: string) => new Date(at).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
</script>

<template>
  <div>
    <div v-if="query.isPending.value" class="mute pad" aria-busy="true">Loading history…</div>
    <div v-else-if="query.isError.value" class="pad">
      <span class="err">{{ errorMessage(query.error.value, 'The history could not be loaded.') }}</span>
      <button class="btn" @click="query.refetch()">Try again</button>
    </div>
    <p v-else-if="!entries.length" class="mute pad">No changes recorded yet.</p>
    <ol v-else class="tl">
      <li v-for="e in entries" :key="e.id">
        <div class="head">
          <b>{{ WHAT[e.event] }}</b>
          <span class="mute">{{ e.user?.name ?? 'System' }} · <time :datetime="e.at">{{ when(e.at) }}</time></span>
        </div>
        <ul v-if="e.changes.length" class="ch">
          <li v-for="c in e.changes" :key="c.field">
            <span class="lbl">{{ c.label }}</span>
            <template v-if="e.event === 'created'">{{ c.new ?? '—' }}</template>
            <template v-else>
              <del v-if="c.old !== null">{{ c.old }}</del>
              <span v-if="c.old !== null" aria-hidden="true"> → </span>
              <span v-if="c.old !== null" class="sr">changed to</span>
              <ins>{{ c.new ?? 'removed' }}</ins>
            </template>
          </li>
        </ul>
      </li>
    </ol>
    <button v-if="query.hasNextPage.value" class="btn more" :disabled="query.isFetchingNextPage.value" @click="query.fetchNextPage()">
      {{ query.isFetchingNextPage.value ? 'Loading…' : 'Show older changes' }}
    </button>
  </div>
</template>

<style scoped>
.pad { padding: 16px 0; display: grid; gap: 8px; }
.err { color: var(--red); }
.tl { list-style: none; margin: 0; padding: 8px 0 0; display: grid; gap: 14px; }
.tl > li { border-left: 2px solid var(--line); padding-left: 12px; }
.head { display: grid; gap: 2px; font-size: 13px; }
.ch { list-style: none; margin: 6px 0 0; padding: 0; display: grid; gap: 4px; font-size: 13px; }
.lbl { color: var(--mute); margin-right: 6px; }
.lbl::after { content: ':'; }
del { color: var(--mute); }
ins { text-decoration: none; font-weight: 600; }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
.more { width: 100%; margin-top: 14px; }
</style>
