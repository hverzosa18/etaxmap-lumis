import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import type { ColorBy, Parcel } from '@/data/reference'

/**
 * Parcels of the open barangay. Empty until the parcel API (plan Day 18) and the
 * tax map import (plan Week 8) exist.
 */
export const useParcelStore = defineStore('parcels', () => {
  const parcels = ref<Parcel[]>([])
  const selectedId = ref<number | null>(null)
  const colorBy = ref<ColorBy>('cls')

  const selected = computed(() => parcels.value.find((p) => p.id === selectedId.value) ?? null)

  function select(id: number | null) {
    selectedId.value = id
  }

  /** Search by PIN, owner or lot number (case-insensitive). */
  function search(query: string): Parcel[] {
    const q = query.trim().toLowerCase()
    if (!q) return parcels.value
    return parcels.value.filter(
      (p) => (p.pin ?? '').includes(q) || p.owner.toLowerCase().includes(q) || p.lot.toLowerCase().includes(q),
    )
  }

  return { parcels, selectedId, selected, colorBy, select, search }
})
