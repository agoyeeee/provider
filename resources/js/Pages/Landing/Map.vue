<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import LandingLayout from '@/Layouts/LandingLayout.vue'
import { Button } from '@/Components/ui/button'
import { Input } from '@/Components/ui/input'
import { Badge } from '@/Components/ui/badge'
import { applySurakartaBounds } from '@/lib/surakartaBounds'
import {
  Navigation,
  Clock4,
  Search,
  Home,
  Globe2,
  X,
  RotateCcw,
  MapPinned,
  ZoomIn,
  ZoomOut,
  LocateFixed,
} from 'lucide-vue-next'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import 'leaflet.markercluster'
import 'leaflet.markercluster/dist/MarkerCluster.css'
import 'leaflet.markercluster/dist/MarkerCluster.Default.css'

const props = defineProps({
  wilayah: { type: Array, default: () => [] }, // [{kecamatan, kelurahan}]
  providerOptions: { type: Array, default: () => [] },
  jalanOptions: { type: Array, default: () => [] },
  appName: { type: String, default: 'Portal Provider' },
  canLogin: { type: Boolean, default: true },
  canRegister: { type: Boolean, default: false },
})

const emptyFilter = () => ({
  search: '',
  provider: 'all',
  kecamatan: 'all',
  kelurahan: 'all',
  jalan: 'all',
  status: 'all', // 'all' | 'aktif' | 'tidak_aktif'
})

// filter yang dipakai di peta (diisi saat TAMPILKAN) vs isian form
const applied = ref(emptyFilter())
const draft = ref(emptyFilter())
const activePanel = ref(typeof window !== 'undefined' && window.innerWidth >= 768 ? 'search' : null)
const baseKey = ref('osm')

const rawPoints = ref([]) // titik provider mentah dari server
const truncated = ref(false)
const loading = ref(false)

let map = null
let cluster = null
let activeBase = null
let surakartaCtl = null
const baseLayers = {}
const markerById = {}
let fetchTimer = null
let abortCtl = null
let skipNextMove = false
let popupOpen = false
let spider = null // { uid, layer } sebaran tiang dari titik yang diklik
let allDataLoaded = false
let loadedBounds = null
let loadedIdsKey = ''

// Cached custom marker icons (Hijau = Aktif/Berizin, Merah = Tidak Aktif)
const createPinIcon = (fillColor, ringColor, count = 1) =>
  L.divIcon({
    className: 'custom-tiang-pin',
    html: `<svg width="26" height="34" viewBox="0 0 26 34" fill="none" xmlns="http://www.w3.org/2000/svg" style="filter:drop-shadow(0 2px 4px rgba(15,23,42,0.35))">
      <path d="M13 1C6.925 1 2 5.925 2 12C2 20.25 13 32.5 13 32.5C13 32.5 24 20.25 24 12C24 5.925 19.075 1 13 1Z" fill="${fillColor}" stroke="#FFFFFF" stroke-width="2"/>
      ${count > 1
        ? `<circle cx="13" cy="12" r="7" fill="#FFFFFF"/><text x="13" y="15.8" text-anchor="middle" font-size="11" font-weight="700" fill="${ringColor}">${count}</text>`
        : `<circle cx="13" cy="12" r="4.5" fill="#FFFFFF"/><circle cx="13" cy="12" r="2.2" fill="${ringColor}"/>`}
    </svg>`,
    iconSize: [26, 34],
    iconAnchor: [13, 33],
    popupAnchor: [0, -30],
  })

const pinIcons = {}
function pinIcon(aktif, count = 1) {
  return (pinIcons[`${aktif}-${count}`] ??= aktif
    ? createPinIcon('#16a34a', '#15803d', count)
    : createPinIcon('#dc2626', '#b91c1c', count))
}

const kecamatanOptions = computed(() => [...new Set(props.wilayah.map((w) => w.kecamatan).filter(Boolean))])
const kelurahanOptions = computed(() => [
  ...new Set(
    props.wilayah
      .filter((w) => draft.value.kecamatan === 'all' || w.kecamatan === draft.value.kecamatan)
      .map((w) => w.kelurahan),
  ),
])

watch(() => draft.value.kecamatan, () => { draft.value.kelurahan = 'all' })

// Satu titik = satu pin, berisi semua tiang/provider di titik itu.
// shortcut: titik berbeda dengan koordinat persis sama akan bertumpuk; gabungkan jika data seperti itu muncul.
const points = computed(() => {
  const { provider, status } = applied.value

  return rawPoints.value
    .map((p) => {
      const tiang = p.tiang?.length
        ? p.tiang
        : [{ id: null, n_provider: p.name || 'Provider', odp: false, status_izin: null }]
      // warna dan status mengikuti provider yang difilter
      const cocok = provider === 'all' ? tiang : tiang.filter((t) => t.n_provider === provider)
      const statusIzin = titikIzin(cocok)
      return {
        ...p,
        uid: p.id,
        provider_id: p.id,
        name: tiang.map((t) => t.n_provider).join(', '),
        tiang,
        cocok,
        status_izin: statusIzin,
        is_aktif: statusIzin === 'berizin',
      }
    })
    .filter((p) => p.cocok.length && (status === 'all' || p.is_aktif === (status === 'aktif')))
})

// Berizin hanya jika semua tiang berizin; satu tidak berizin membuat titik tidak berizin
function titikIzin(tiang) {
  if (tiang.some((t) => t.status_izin === 'tidak_berizin')) return 'tidak_berizin'
  return tiang.every((t) => t.status_izin === 'berizin') ? 'berizin' : null
}

// daftar hasil di panel: client-side paging dari titik tiang yang sudah dimuat
const pageSize = 15
const mapPage = ref(1)
const mapTotalPages = computed(() => Math.max(1, Math.ceil(points.value.length / pageSize)))
const paginatedProviders = computed(() => points.value.slice((mapPage.value - 1) * pageSize, mapPage.value * pageSize))
const filteredProviders = points

const hasActiveFilter = computed(() => {
  const f = applied.value
  return Boolean(
    f.search.trim() ||
    f.provider !== 'all' ||
    f.kecamatan !== 'all' ||
    f.kelurahan !== 'all' ||
    f.jalan !== 'all' ||
    f.status !== 'all',
  )
})

function esc(v) {
  return String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]))
}

function getIzinText(statusIzin) {
  if (statusIzin === 'berizin') return 'Berizin'
  if (statusIzin === 'tidak_berizin') return 'Tidak Berizin'
  return 'Belum Diverifikasi'
}

function filterParams() {
  const f = applied.value
  const q = {}
  if (f.search.trim()) q.q = f.search.trim()
  if (f.provider !== 'all') q.provider = f.provider
  if (f.kecamatan !== 'all') q.kecamatan = f.kecamatan
  if (f.kelurahan !== 'all') q.kelurahan = f.kelurahan
  if (f.jalan !== 'all') q.jalan = f.jalan
  return q
}

// useBounds=false: ambil semua titik yang cocok filter; fit hanya untuk titik di dalam Surakarta
async function loadPoints(useBounds, { skipFit = false } = {}) {
  if (!map) return
  if (!useBounds) {
    allDataLoaded = false
    loadedBounds = null
  }
  const params = new URLSearchParams(filterParams())
  const reqBounds = useBounds ? map.getBounds() : null
  if (reqBounds) {
    params.set('west', reqBounds.getWest()); params.set('east', reqBounds.getEast())
    params.set('south', reqBounds.getSouth()); params.set('north', reqBounds.getNorth())
  }
  abortCtl?.abort()
  abortCtl = new AbortController()
  loading.value = true
  try {
    const res = await fetch(`${route('landing.map.points')}?${params}`, {
      headers: { Accept: 'application/json' },
      signal: abortCtl.signal,
    })
    if (!res.ok) throw new Error(res.status)
    const data = await res.json()
    const nextIdsKey = data.points.map((p) => p.id).join(',')
    const pointsChanged = nextIdsKey !== loadedIdsKey

    rawPoints.value = data.points
    truncated.value = data.truncated
    loadedIdsKey = nextIdsKey

    if (!data.truncated) {
      if (useBounds && reqBounds) loadedBounds = reqBounds
      else allDataLoaded = true
    } else if (useBounds) {
      loadedBounds = null
    }

    // filter baru bisa mengubah warna pin walau daftar titiknya sama
    if (pointsChanged || !useBounds) {
      mapPage.value = 1
      renderMarkers()
    }

    if (!useBounds && !skipFit && points.value.length) {
      const inSolo = surakartaCtl
        ? points.value.filter((p) => surakartaCtl.isWithinBounds(p.coordinates?.lat, p.coordinates?.lng))
        : points.value

      if (inSolo.length) {
        skipNextMove = true // fitBounds memicu moveend; data sudah lengkap
        const bounds = L.latLngBounds(inSolo.map((p) => [p.coordinates.lat, p.coordinates.lng]))
        map.fitBounds(bounds, { padding: [40, 40], maxZoom: 17, animate: false })
      }
    }
  } catch (e) {
    if (e.name !== 'AbortError') console.error('Gagal memuat titik peta', e)
  } finally {
    loading.value = false
  }
}

function onMoveEnd() {
  if (skipNextMove) { skipNextMove = false; return }
  refreshView()
}

function refreshView() {
  // Muat ulang menghapus semua marker, jadi popup / sebaran yang sedang terbuka ikut tertutup
  if (popupOpen || spider) return
  // Jangan reset cluster/spiderfy jika semua titik di area ini sudah dimuat atau sedang spiderfy aktif
  if (cluster?._spiderfied) return
  if (allDataLoaded) return
  if (!truncated.value && loadedBounds && map && loadedBounds.contains(map.getBounds())) return
  clearTimeout(fetchTimer)
  fetchTimer = setTimeout(() => loadPoints(true), 300)
}

function applyFilter() {
  const prevServerParams = JSON.stringify(filterParams())
  applied.value = { ...draft.value }
  const nextServerParams = JSON.stringify(filterParams())

  if (!hasActiveFilter.value) {
    skipNextMove = true
    surakartaCtl?.resetView(false)
    loadPoints(false, { skipFit: true })
    return
  }

  // Jika hanya filter status (client-side) yang berubah, cukup render ulang marker tanpa fetch ulang
  if (prevServerParams === nextServerParams && rawPoints.value.length) {
    mapPage.value = 1
    renderMarkers()
    return
  }

  loadPoints(false)
}

function resetFilter() {
  draft.value = emptyFilter()
  applyFilter()
}

function zoomInMap() {
  map?.zoomIn()
}

function zoomOutMap() {
  map?.zoomOut()
}

function resetToSurakarta() {
  surakartaCtl?.resetView(true)
}

function togglePanel(name) {
  activePanel.value = activePanel.value === name ? null : name
}

onMounted(() => {
  initMap()
  loadPoints(false, { skipFit: true })
})

onUnmounted(() => {
  abortCtl?.abort()
  surakartaCtl?.destroy()
  map?.remove()
  // setelah map.remove(): popup yang tertutup di sana bisa memasang timer lagi
  clearTimeout(fetchTimer)
})

function initMap() {
  map = L.map('provider-map', {
    center: [-7.559, 110.819],
    zoom: 13,
    zoomSnap: 0.25,
    zoomDelta: 0.5,
    zoomControl: false,
    scrollWheelZoom: true,
    doubleClickZoom: true,
    touchZoom: true,
    dragging: true,
    minZoom: 12,
    maxZoom: 22,
  })

  baseLayers.osm = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '© OpenStreetMap contributors',
    maxZoom: 22,
    maxNativeZoom: 19,
  })
  baseLayers.satellite = L.tileLayer('https://mt1.google.com/vt/lyrs=s&x={x}&y={y}&z={z}', {
    attribution: '© Google Satellite',
    maxZoom: 22,
    maxNativeZoom: 21,
  })
  baseLayers.hybrid = L.tileLayer('https://mt1.google.com/vt/lyrs=y&x={x}&y={y}&z={z}', {
    attribution: '© Google Hybrid',
    maxZoom: 22,
    maxNativeZoom: 21,
  })
  baseLayers.esri = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
    attribution: '© Esri World Imagery',
    maxZoom: 22,
    maxNativeZoom: 19,
  })
  activeBase = baseLayers.osm.addTo(map)

  // Kunci batas zoom out & geser hanya di wilayah Kota Surakarta + mask + batas kecamatan/kota
  surakartaCtl = applySurakartaBounds(map, {
    mask: true,
    kecamatanBorders: true,
    fitInitial: true,
  })

  // Klik cluster menyebar bertingkat (klik 1 -> pecah sub-cluster, klik lagi -> pecah lagi, dst sampai spiderfy)
  cluster = L.markerClusterGroup({
    chunkedLoading: true,
    maxClusterRadius: 42,
    disableClusteringAtZoom: 18,
    zoomToBoundsOnClick: false,
    spiderfyOnMaxZoom: false,
    spiderfyDistanceMultiplier: 1.6,
    showCoverageOnHover: false,
    animate: true,
  }).addTo(map)

  cluster.on('clusterclick', (e) => {
    const c = e.layer
    if (!c || !map) return

    const currentZoom = map.getZoom()
    const clusterBounds = c.getBounds()

    // Cari level zoom terdekat tempat cluster ini mulai terpecah (> 1 sub-cluster / marker)
    let bottom = c
    while (
      bottom._childClusters &&
      bottom._childClusters.length === 1 &&
      (!bottom._markers || bottom._markers.length === 0)
    ) {
      bottom = bottom._childClusters[0]
    }
    const minSplitZoom = (bottom._zoom ?? Math.floor(currentZoom)) + 1
    const ne = clusterBounds.getNorthEast()
    const sw = clusterBounds.getSouthWest()
    const isTightPoint = ne.distanceTo(sw) < 15

    // Jika titik menumpuk sangat rapat & berjumlah kecil, atau sudah di zoom dekat -> langsung mekar (spiderfy)
    if (
      currentZoom >= 17.5 ||
      (isTightPoint && (c.getChildCount() <= 10 || currentZoom >= 16)) ||
      minSplitZoom >= 18
    ) {
      if (minSplitZoom >= 18 && c.getChildCount() > 10 && currentZoom < 16.5) {
        map.setView(c.getLatLng(), Math.min(17, currentZoom + 1.75), { animate: true })
        return
      }
      c.spiderfy()
      return
    }

    // Naikkan zoom bertahap agar tiap klik memecah cluster menjadi cluster lebih kecil / titik individual
    const boundsZoom = map.getBoundsZoom(clusterBounds, false, L.point(60, 60))
    let nextZoom = Math.max(currentZoom + 1.5, minSplitZoom)
    if (boundsZoom > currentZoom + 1.5) {
      nextZoom = Math.min(nextZoom, Math.max(currentZoom + 1.75, minSplitZoom))
    }
    nextZoom = Math.min(17.5, nextZoom)

    if (nextZoom <= currentZoom + 0.1) {
      c.spiderfy()
      return
    }

    map.setView(c.getLatLng(), nextZoom, { animate: true })
  })

  map.on('moveend', onMoveEnd)
  map.on('click zoomstart', closeSpider)
  map.on('popupopen', () => { popupOpen = true; clearTimeout(fetchTimer) })
  map.on('popupclose', () => { popupOpen = false; refreshView() })
}

function switchBase(layerKey) {
  if (!map || !baseLayers[layerKey]) return
  if (activeBase) map.removeLayer(activeBase)
  activeBase = baseLayers[layerKey].addTo(map)
  baseKey.value = layerKey
}

function popupHtml(p, t) {
  const row = (label, html) =>
    `<div style="display:flex;gap:8px;padding:3px 0;border-bottom:1px solid #eef1ee;font-size:12px;">
      <span style="flex:0 0 78px;color:#64748b;">${label}</span>
      <span style="flex:1;color:#0f172a;font-weight:600;word-break:break-word;">${html || '-'}</span>
    </div>`

  const urutan = p.tiang.length > 1 ? ` · tiang ${p.tiang.indexOf(t) + 1} dari ${p.tiang.length}` : ''
  const safe = (u) => (/^https?:\/\//i.test(u || '') ? esc(u) : null)
  const sijali = safe(p.sijali_link)
  const maps = safe(p.maps_url)
  const link = (url, text, bg, color) =>
    `<a href="${url}" target="_blank" rel="noopener" style="display:block;margin-top:8px;padding:8px;border-radius:6px;background:${bg};color:${color};font-weight:700;font-size:13px;text-align:center;text-decoration:none;">${text}</a>`

  return `
    <div style="font-family:inherit">
      <div style="background:${t.status_izin === 'berizin' ? '#15803d' : '#b91c1c'};color:#fff;padding:10px 28px 10px 12px;">
        <div style="font-weight:700;font-size:14px;line-height:1.3;">${esc(t.n_provider)}</div>
        <div style="font-size:11px;margin-top:2px;">${esc(p.kelurahan) || '-'}, ${esc(p.kecamatan) || '-'}</div>
      </div>
      <div style="padding:8px 12px 12px;max-height:50vh;overflow-y:auto;">
        ${row('Titik', `#${esc(p.provider_id)}${urutan}`)}
        ${row('ODP', t.odp ? 'Ada' : 'Tidak Ada')}
        ${row('Izin', esc(getIzinText(t.status_izin)))}
        ${row('Kode Foto', esc(p.foto))}
        ${row('Utilitas', esc(p.utilitas))}
        ${row('Sijali', esc(p.sijali))}
        ${row('Tgl Survey', esc(p.surveyed_at))}
        ${sijali ? link(sijali, 'Buka Sijali', '#fef3c7', '#92400e') : ''}
        ${maps ? link(maps, 'Lihat lokasi', '#cfe8ff', '#0b4f8a') : ''}
      </div>
    </div>`
}

function popupOptions() {
  const maxWidth = Math.min(340, window.innerWidth - 48)
  return { minWidth: Math.min(280, maxWidth), maxWidth, className: 'titik-popup' }
}

function closeSpider() {
  if (!spider) return
  const { layer } = spider
  spider = null
  layer.remove()
  refreshView()
}

// Sebarkan tiang di satu titik melingkar (jarak piksel); pin titik tetap di koordinat asli
function openSpider(p, marker) {
  const uid = p.uid
  const wasOpen = spider?.uid === uid
  closeSpider()
  if (wasOpen) return

  clearTimeout(fetchTimer)
  const center = marker.getLatLng()
  const origin = map.latLngToLayerPoint(center)
  const radius = 44 + p.cocok.length * 4
  const layer = L.layerGroup()
  p.cocok.forEach((t, i) => {
    const angle = (2 * Math.PI * i) / p.cocok.length - Math.PI / 2
    const pos = map.layerPointToLatLng(origin.add([radius * Math.cos(angle), radius * Math.sin(angle)]))
    L.polyline([center, pos], { color: '#334155', weight: 1.5, opacity: 0.7, interactive: false }).addTo(layer)
    L.marker(pos, {
      icon: pinIcon(t.status_izin === 'berizin'),
      title: `${t.n_provider} (${getIzinText(t.status_izin)})`,
      zIndexOffset: 1000,
    }).bindPopup(() => popupHtml(p, t), popupOptions()).addTo(layer)
  })
  spider = { uid, layer: layer.addTo(map) }
}

function renderMarkers() {
  if (!cluster) return
  closeSpider()
  cluster.clearLayers()
  Object.keys(markerById).forEach((k) => delete markerById[k])
  const markers = points.value.map((p) => {
    const m = L.marker([p.coordinates.lat, p.coordinates.lng], {
      icon: pinIcon(p.is_aktif, p.cocok.length),
      title: `${p.cocok.map((t) => t.n_provider).join(', ')} (${getIzinText(p.status_izin)})`,
    })
    // satu tiang: langsung kartu; lebih dari satu: menyebar dulu
    if (p.cocok.length > 1) m.on('click', () => openSpider(p, m))
    else m.bindPopup(() => popupHtml(p, p.cocok[0]), popupOptions()).on('click', closeSpider)
    markerById[p.uid] = m
    return m
  })
  cluster.addLayers(markers)
}

function handleSelectProvider(p) {
  const m = markerById[p.uid]
  if (!map || !m) return
  cluster.zoomToShowLayer(m, () => {
    if (p.cocok.length === 1) m.openPopup()
    else if (spider?.uid !== p.uid) openSpider(p, m)
  })
}
</script>

<template>
  <LandingLayout :can-login="canLogin" :can-register="canRegister" :show-footer="false">

    <Head title="Peta Provider" />

    <section class="relative h-[calc(100vh-4rem)] lg:h-[calc(100vh-70px)] overflow-hidden bg-slate-100">
      <div class="absolute inset-0 z-0">
        <div id="provider-map" class="h-full w-full"></div>
      </div>

      <!-- Left Custom Zoom Controls -->
      <div class="fixed top-20 left-4 z-30 flex flex-col gap-2 sm:top-24">
        <button
          type="button"
          @click="zoomInMap"
          title="Perbesar (Zoom In)"
          class="flex h-10 w-10 items-center justify-center rounded-xl border border-slate-200/90 bg-white/95 text-slate-700 shadow-md backdrop-blur transition hover:scale-105 hover:bg-white hover:text-emerald-600 active:scale-95"
        >
          <ZoomIn class="h-4 w-4" />
        </button>
        <button
          type="button"
          @click="zoomOutMap"
          title="Perkecil (Zoom Out)"
          class="flex h-10 w-10 items-center justify-center rounded-xl border border-slate-200/90 bg-white/95 text-slate-700 shadow-md backdrop-blur transition hover:scale-105 hover:bg-white hover:text-emerald-600 active:scale-95"
        >
          <ZoomOut class="h-4 w-4" />
        </button>
        <button
          type="button"
          @click="resetToSurakarta"
          title="Fokus Wilayah Surakarta"
          class="flex h-10 w-10 items-center justify-center rounded-xl border border-slate-200/90 bg-white/95 text-slate-700 shadow-md backdrop-blur transition hover:scale-105 hover:bg-white hover:text-emerald-600 active:scale-95"
        >
          <LocateFixed class="h-4 w-4" />
        </button>
      </div>

      <!-- Bottom-Left Status Color Legend -->
      <div class="fixed bottom-4 left-4 z-30 rounded-xl border border-slate-200/90 bg-white/95 px-3.5 py-2.5 text-xs shadow-lg backdrop-blur">
        <p class="mb-1.5 font-bold uppercase tracking-wider text-[10px] text-slate-500">Status Tiang</p>
        <div class="flex flex-col gap-1.5">
          <div class="flex items-center gap-2 text-slate-700 font-medium">
            <span class="h-2.5 w-2.5 rounded-full bg-green-600 ring-2 ring-green-200"></span>
            <span>Aktif (Berizin)</span>
          </div>
          <div class="flex items-center gap-2 text-slate-700 font-medium">
            <span class="h-2.5 w-2.5 rounded-full bg-red-600 ring-2 ring-red-200"></span>
            <span>Tidak Aktif / Belum Diverifikasi</span>
          </div>
        </div>
      </div>

      <!-- Right Controls -->
      <div class="fixed top-20 right-4 z-40 flex w-[calc(100%-2rem)] flex-col items-end gap-3 sm:top-24 sm:w-80 pointer-events-none">
        <div class="flex gap-3 pointer-events-auto">
          <Button size="icon" class="h-11 w-11 rounded-full shadow-lg" as-child title="Beranda">
            <Link :href="route('landing')">
              <Home class="h-5 w-5" />
            </Link>
          </Button>
          <Button size="icon" class="h-11 w-11 rounded-full shadow-lg" @click="togglePanel('search')" title="Pencarian">
            <Search class="h-5 w-5" />
          </Button>
          <Button size="icon" class="h-11 w-11 rounded-full shadow-lg" @click="togglePanel('base')" title="Base Map">
            <Globe2 class="h-5 w-5" />
          </Button>
        </div>

        <!-- Base map -->
        <div v-if="activePanel === 'base'"
          class="pointer-events-auto w-full overflow-hidden rounded-xl bg-white shadow-xl">
          <div class="relative bg-primary px-4 py-2 text-center text-sm font-bold uppercase text-primary-foreground">
            Base Map
            <button class="absolute right-3 top-1/2 -translate-y-1/2" @click="activePanel = null" title="Tutup">
              <X class="h-4 w-4" />
            </button>
          </div>
          <div class="space-y-2 p-4 text-sm text-gray-800">
            <label v-for="opt in [['osm', 'OpenStreetMap (Default)'], ['satellite', 'Google Satellite'], ['hybrid', 'Google Hybrid'], ['esri', 'ESRI World Imagery']]"
              :key="opt[0]" class="flex cursor-pointer items-center gap-2">
              <input type="radio" name="basemap" :checked="baseKey === opt[0]" @change="switchBase(opt[0])" />
              {{ opt[1] }}
            </label>
          </div>
        </div>

        <!-- Pencarian -->
        <div v-if="activePanel === 'search'"
          class="pointer-events-auto w-full overflow-hidden rounded-xl bg-white shadow-xl">
          <div class="relative bg-primary px-4 py-2 text-center text-sm font-bold uppercase text-primary-foreground">
            Pencarian
            <button class="absolute right-3 top-1/2 -translate-y-1/2" @click="activePanel = null" title="Tutup">
              <X class="h-4 w-4" />
            </button>
          </div>
          <div class="max-h-[calc(100vh-14rem)] space-y-3 overflow-y-auto p-4 text-sm text-gray-800">
            <div v-for="f in [
              { label: 'Kecamatan', key: 'kecamatan', all: 'Pilih Kecamatan', opts: kecamatanOptions },
              { label: 'Kelurahan', key: 'kelurahan', all: 'Pilih Kelurahan', opts: kelurahanOptions },
              { label: 'Provider', key: 'provider', all: 'Pilih Provider', opts: providerOptions },
              { label: 'Nama Jalan (Sijali)', key: 'jalan', all: 'Pilih Jalan', opts: jalanOptions },
            ]" :key="f.key">
              <label class="mb-1 block font-semibold">{{ f.label }}</label>
              <select v-model="draft[f.key]"
                class="w-full rounded-md border border-gray-300 bg-white px-2 py-2">
                <option value="all">{{ f.all }}</option>
                <option v-for="o in f.opts" :key="o" :value="o">{{ o }}</option>
              </select>
            </div>
            <div>
              <label class="mb-1 block font-semibold">Status Tiang</label>
              <select v-model="draft.status"
                class="w-full rounded-md border border-gray-300 bg-white px-2 py-2">
                <option value="all">Semua Status</option>
                <option value="aktif">Aktif (Berizin)</option>
                <option value="tidak_aktif">Tidak Aktif / Belum Diverifikasi</option>
              </select>
            </div>
            <div>
              <label class="mb-1 block font-semibold">Kata Kunci</label>
              <Input v-model="draft.search" placeholder="Provider, ODP, Sijali..." @keydown.enter="applyFilter" />
            </div>
            <Button class="w-full" @click="applyFilter">
              <MapPinned class="mr-2 h-4 w-4" /> TAMPILKAN
            </Button>
            <Button variant="secondary" size="sm" class="w-full" @click="resetFilter">
              <RotateCcw class="mr-2 h-4 w-4" /> RESET
            </Button>

            <div class="-mx-4 bg-primary px-4 py-2 text-center text-sm font-bold uppercase text-primary-foreground">
              Hasil Pencarian
            </div>
            <div class="space-y-2">
              <div v-for="point in paginatedProviders" :key="point.uid"
                class="cursor-pointer rounded-xl border border-gray-100 bg-white p-3 shadow-sm transition hover:shadow-md"
                @click="handleSelectProvider(point)">
                <div class="flex items-start justify-between gap-2">
                  <div>
                    <div class="flex items-center gap-1.5">
                      <span
                        class="h-2.5 w-2.5 shrink-0 rounded-full"
                        :class="point.is_aktif ? 'bg-green-600' : 'bg-red-600'"
                      ></span>
                      <p class="text-sm font-semibold">{{ point.name || 'Provider' }}</p>
                    </div>
                    <p class="text-xs text-gray-500">{{ point.location || 'Lokasi tidak tersedia' }}</p>
                    <p class="text-xs text-amber-600">Sijali: {{ point.sijali || '-' }}</p>
                  </div>
                  <Badge
                    variant="secondary"
                    :class="point.is_aktif ? 'bg-green-100 text-green-700' : 'bg-red-100 text-red-700'"
                  >
                    {{ getIzinText(point.status_izin) }}
                  </Badge>
                </div>
                <div class="mt-1.5 flex flex-wrap items-center gap-3 text-[11px] text-gray-600">
                  <span>Jumlah Tiang: <b>{{ point.tiang.length }}</b></span>
                  <span class="inline-flex items-center gap-1">
                    <Navigation class="h-3 w-3" /> {{ point.coordinates?.lat ?? '-' }}, {{ point.coordinates?.lng ?? '-' }}
                  </span>
                  <span class="inline-flex items-center gap-1">
                    <Clock4 class="h-3 w-3" /> {{ point.surveyed_at || '-' }}
                  </span>
                </div>
              </div>
              <div v-if="!paginatedProviders.length" class="text-gray-500">
                Tidak ada hasil.
              </div>
            </div>
            <p v-if="truncated" class="text-xs text-amber-600">Titik dibatasi 3000 lokasi. Perbesar peta atau persempit filter.</p>
            <div class="flex items-center justify-between text-xs text-gray-600">
              <span>{{ filteredProviders.length }} titik - Hal {{ mapPage }} / {{ mapTotalPages }}</span>
              <div class="flex gap-2">
                <Button size="sm" variant="outline" :disabled="mapPage <= 1"
                  @click="mapPage = Math.max(1, mapPage - 1)">Prev</Button>
                <Button size="sm" variant="outline" :disabled="mapPage >= mapTotalPages"
                  @click="mapPage = Math.min(mapTotalPages, mapPage + 1)">Next</Button>
              </div>
            </div>
          </div>
        </div>
      </div>
    </section>
  </LandingLayout>
</template>

<style scoped>
#provider-map :global(.leaflet-container) {
  height: 100%;
  width: 100%;
}

#provider-map :global(.custom-tiang-pin) {
  background: transparent;
  border: none;
}

/* Smooth popup animation */
#provider-map :global(.leaflet-popup) {
  animation: popupFadeIn 0.2s ease-out;
}

@keyframes popupFadeIn {
  from {
    opacity: 0;
    transform: translateY(6px) scale(0.97);
  }
  to {
    opacity: 1;
    transform: translateY(0) scale(1);
  }
}

/* Pulse ring around selected marker */
#provider-map :global(.leaflet-marker-icon) {
  transition: filter 0.2s ease;
}
#provider-map :global(.leaflet-marker-icon:hover) {
  filter: drop-shadow(0 0 6px rgba(16, 185, 129, 0.8));
}

:global(.titik-popup .leaflet-popup-content-wrapper) {
  padding: 0;
  overflow: hidden;
}
:global(.titik-popup .leaflet-popup-content) {
  margin: 0;
}
:global(.titik-popup a.leaflet-popup-close-button) {
  color: #fff;
}
</style>
