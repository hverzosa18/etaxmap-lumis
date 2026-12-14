// Load test of the tax map and parcel API (plan Day 52), run with k6 in a container: see README.md.
// Each virtual user is one fake Tax Mapper of the load test LGU (php artisan loadtest:prepare),
// doing what a mapper does: open the map (overview tiles), zoom in to street level (GeoJSON
// parcels), open a parcel, search, and pause between steps.
import http from 'k6/http'
import { check, group, sleep } from 'k6'
import exec from 'k6/execution'

const tokens = open('/data/tokens.txt').split('\n').filter((t) => t.trim() !== '')
const area = JSON.parse(open('/data/area.json'))
const BASE = __ENV.BASE_URL || 'http://web'
const PEAK = Number(__ENV.PEAK_VUS || 100)

export const options = {
  scenarios: {
    mappers: {
      executor: 'ramping-vus',
      startVUs: 0,
      stages: [
        { duration: '30s', target: Math.round(PEAK / 4) },
        { duration: '1m', target: Math.round(PEAK / 2) },
        { duration: '2m', target: PEAK },
        { duration: '30s', target: 0 },
      ],
      gracefulRampDown: '10s',
    },
  },
  // Targets: a street-level view under a second, tiles and lookups well under that.
  thresholds: {
    http_req_failed: ['rate<0.01'],
    'http_req_duration{kind:map}': ['p(95)<1000'],
    'http_req_duration{kind:tile}': ['p(95)<500'],
    'http_req_duration{kind:detail}': ['p(95)<300'],
    'http_req_duration{kind:search}': ['p(95)<500'],
  },
  summaryTrendStats: ['avg', 'med', 'p(90)', 'p(95)', 'max'],
}

const rand = (a, b) => a + Math.random() * (b - a)
const pick = (list) => list[Math.floor(Math.random() * list.length)]

function headers() {
  const token = tokens[(exec.vu.idInTest - 1) % tokens.length]
  return { Authorization: `Bearer ${token}`, Accept: 'application/json' }
}

/** The XYZ tile holding a point. */
function tileAt(lng, lat, z) {
  const n = 2 ** z
  const r = (lat * Math.PI) / 180
  return [Math.floor(((lng + 180) / 360) * n), Math.floor(((1 - Math.log(Math.tan(r) + 1 / Math.cos(r)) / Math.PI) / 2) * n)]
}

/** The box a 1600 × 900 px map shows at a zoom, plus the 10% margin the app loads. */
function viewAt(lng, lat, z) {
  const w = (1600 * 360) / (256 * 2 ** z)
  const h = w * (900 / 1600) * Math.cos((lat * Math.PI) / 180)
  const [mw, mh] = [w * 0.6, h * 0.6]
  return [lng - mw, lat - mh, lng + mw, lat + mh].map((v) => v.toFixed(6)).join(',')
}

export default function () {
  const h = headers()
  const [w, s, e, n] = area.bbox
  const lng = rand(w, e)
  const lat = rand(s, n)

  group('overview tiles (zoom 14)', () => {
    const [x, y] = tileAt(lng, lat, 14)
    const reqs = []
    for (let dx = -2; dx <= 2; dx++) for (let dy = -1; dy <= 1; dy++) reqs.push(['GET', `${BASE}/api/tiles/parcels/14/${x + dx}/${y + dy}.mvt`, null, { headers: h, tags: { kind: 'tile', name: 'tile z14' } }])
    const res = http.batch(reqs)
    check(res[7], { 'tile 200': (r) => r.status === 200 })
  })
  sleep(rand(1, 2))

  group('street level (zoom 17, then 18)', () => {
    for (const z of [17, 18]) {
      const r = http.get(`${BASE}/api/parcels/map?bbox=${viewAt(lng, lat, z)}&zoom=${z}`, { headers: h, tags: { kind: 'map', name: `map z${z}` } })
      check(r, { 'map 200': (x) => x.status === 200, 'map has parcels': (x) => x.body.length > 1000 })
      sleep(rand(1, 3))
    }
  })

  group('open a parcel', () => {
    const id = Math.floor(rand(area.ids[0], area.ids[1]))
    const r = http.get(`${BASE}/api/parcels/${id}`, { headers: h, tags: { kind: 'detail', name: 'parcel' } })
    check(r, { 'parcel 200': (x) => x.status === 200 })
  })
  sleep(rand(2, 4))

  group('search', () => {
    const q = Math.random() < 0.5 ? pick(area.pins) : pick(area.names)
    const r = http.get(`${BASE}/api/parcels?filter[q]=${encodeURIComponent(q)}&per_page=50`, { headers: h, tags: { kind: 'search', name: 'search' } })
    check(r, { 'search 200': (x) => x.status === 200 })
  })
  sleep(rand(2, 5))
}
