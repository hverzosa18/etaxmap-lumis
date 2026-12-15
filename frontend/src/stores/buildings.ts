import { defineStore } from 'pinia'
import { ref } from 'vue'
import type { ApiBuilding } from '@/lib/buildings'

/**
 * Buildings between the parcel panel and the map (plan Days 57-58): the building whose shape is
 * being drawn on the map, and the parcel whose Buildings tab a map click opens.
 */
export const useBuildingStore = defineStore('buildings', () => {
  const shapeEdit = ref<{ building: ApiBuilding; kind: 'footprint' | 'point' } | null>(null)
  /** The parcel panel opens on Buildings, not Info, for this parcel. */
  const openTabFor = ref<number | null>(null)
  /** The building the Buildings tab scrolls to and marks. */
  const highlightId = ref<number | null>(null)

  /** Counts map clicks on buildings, so a second click on the same parcel still opens the tab. */
  const opened = ref(0)

  /** Which tab a map click opens: a building's or a business's. */
  const openTab = ref<'Buildings' | 'Businesses'>('Buildings')

  /** A building or business clicked on the map: its parcel's panel shows its tab, with it marked. */
  function open(parcelId: number, id: number, tab: 'Buildings' | 'Businesses' = 'Buildings') {
    openTabFor.value = parcelId
    highlightId.value = id
    openTab.value = tab
    opened.value++
  }

  /** A photo's GPS position to show on the map. */
  const photoAt = ref<{ lat: number; lng: number } | null>(null)

  function drawShape(building: ApiBuilding, kind: 'footprint' | 'point') {
    shapeEdit.value = { building, kind }
  }

  return { shapeEdit, openTabFor, highlightId, openTab, opened, open, drawShape, photoAt }
})
