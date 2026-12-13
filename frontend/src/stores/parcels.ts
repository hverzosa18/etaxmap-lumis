import { defineStore } from 'pinia'
import { ref } from 'vue'
import type { ColorBy } from '@/data/reference'

/** What the tax map shows: the selected parcel, the colouring, and a parcel to zoom to. */
export const useParcelStore = defineStore('parcels', () => {
  const selectedId = ref<number | null>(null)
  const colorBy = ref<ColorBy>('cls')
  /** Set by search and the parcel list; the tax map zooms to it, then clears it. */
  const focusId = ref<number | null>(null)

  function select(id: number | null) {
    selectedId.value = id
  }

  /** Selects a parcel and asks the map to zoom to it. */
  function focus(id: number) {
    selectedId.value = id
    focusId.value = id
  }

  return { selectedId, colorBy, focusId, select, focus }
})
