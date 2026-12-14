/** Buildings on parcels (plan Days 56-58). */
import type { FeatureCollection, MultiPolygon, Point, Polygon } from 'geojson'
import { api } from '@/lib/api'

export type BuildingShape = Point | Polygon | MultiPolygon

export interface ApiBuilding {
  id: number
  parcel_id: number
  label: string | null
  kind: string
  floors: number | null
  floor_area_sqm: number | null
  year_built: number | null
  structure: string | null
  condition: string | null
  remarks: string | null
  footprint_area_sqm: number | null
  geometry: Point | MultiPolygon | null
  warnings: Array<{ code: string; message: string }>
  photos: number
  version: number
  updated_at: string | null
}

export type BuildingFields = Partial<Pick<ApiBuilding, 'label' | 'kind' | 'floors' | 'floor_area_sqm' | 'year_built' | 'structure' | 'condition' | 'remarks'>> & {
  geometry?: BuildingShape | null
}

export interface Option {
  value: string
  label: string
}

export interface BuildingOptions {
  kinds: Option[]
  structures: Option[]
  conditions: Option[]
}

export type BuildingMap = FeatureCollection<Point | MultiPolygon, { id: number; parcel_id: number; kind: string; label: string | null; floors: number | null }> & {
  truncated: boolean
}

/** Map colour for each building type. */
export const KIND_COLORS: Record<string, string> = {
  residential: '#8C6D46',
  commercial: '#C4320A',
  industrial: '#4E5BA6',
  institutional: '#107569',
  agricultural: '#3F621A',
  mixed_use: '#9E165F',
  accessory: '#667085',
  other: '#344054',
}
export const kindColor = (kind: string) => KIND_COLORS[kind] ?? KIND_COLORS.other!

/** Buildings are drawn from this zoom in: a city-wide view would be all dots. */
export const BUILDING_MIN_ZOOM = 16

export async function fetchBuildingOptions(): Promise<BuildingOptions> {
  return (await api.get<{ data: BuildingOptions }>('/buildings/options')).data.data
}

export async function listBuildings(parcelId: number): Promise<ApiBuilding[]> {
  return (await api.get<{ data: ApiBuilding[] }>(`/parcels/${parcelId}/buildings`)).data.data
}

export async function createBuilding(parcelId: number, fields: BuildingFields): Promise<ApiBuilding> {
  return (await api.post<{ data: ApiBuilding }>(`/parcels/${parcelId}/buildings`, fields)).data.data
}

export async function updateBuilding(id: number, version: number, fields: BuildingFields): Promise<ApiBuilding> {
  return (await api.patch<{ data: ApiBuilding }>(`/buildings/${id}`, { ...fields, version })).data.data
}

export async function deleteBuilding(id: number): Promise<void> {
  await api.delete(`/buildings/${id}`)
}

export async function fetchBuildingMap(bbox: [number, number, number, number]): Promise<BuildingMap> {
  return (await api.get<BuildingMap>('/buildings/map', { params: { bbox: bbox.map((v) => v.toFixed(6)).join(',') } })).data
}
