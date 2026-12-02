import L from 'leaflet'

// Fallback bounding box resmi Kota Surakarta sebelum GeoJSON selesai dimuat
const DEFAULT_SW = [-7.5952116, 110.7690994]
const DEFAULT_NE = [-7.5232191, 110.8689442]
const GEOJSON_URL = '/data/surakarta-boundary.geojson'

let cachedGeoJson = null
let geoJsonPromise = null

function loadBoundaryGeoJson() {
  if (cachedGeoJson) {
    return Promise.resolve(cachedGeoJson)
  }
  if (geoJsonPromise) {
    return geoJsonPromise
  }
  geoJsonPromise = fetch(GEOJSON_URL)
    .then((res) => {
      if (!res.ok) throw new Error('Gagal memuat batas Surakarta')
      return res.json()
    })
    .then((data) => {
      cachedGeoJson = data
      return data
    })
    .catch((err) => {
      console.warn('[SurakartaBounds]', err)
      geoJsonPromise = null
      return null
    })
  return geoJsonPromise
}

function extractOuterRingsLatLng(geometry) {
  const rings = []
  if (!geometry) return rings

  if (geometry.type === 'Polygon' && Array.isArray(geometry.coordinates) && geometry.coordinates.length) {
    rings.push(geometry.coordinates[0].map((pt) => [pt[1], pt[0]]))
  } else if (geometry.type === 'MultiPolygon' && Array.isArray(geometry.coordinates)) {
    geometry.coordinates.forEach((poly) => {
      if (Array.isArray(poly) && poly.length) {
        rings.push(poly[0].map((pt) => [pt[1], pt[0]]))
      }
    })
  }
  return rings
}

function ensurePanes(map) {
  if (!map.getPane('surakartaMaskPane')) {
    const maskPane = map.createPane('surakartaMaskPane')
    maskPane.style.zIndex = '250'
    maskPane.style.pointerEvents = 'none'
  }
  if (!map.getPane('surakartaBoundaryPane')) {
    const borderPane = map.createPane('surakartaBoundaryPane')
    borderPane.style.zIndex = '260'
    borderPane.style.pointerEvents = 'none'
  }
}

export function applySurakartaBounds(map, opts = {}) {
  if (!map) {
    return {
      resetView: () => {},
      isWithinBounds: () => true,
      getBounds: () => L.latLngBounds(DEFAULT_SW, DEFAULT_NE),
      destroy: () => {},
    }
  }

  const showMask = opts.mask !== false
  const fitInitial = opts.fitInitial === true
  const showKecamatan = opts.kecamatanBorders !== false
  const padRatio = typeof opts.padRatio === 'number' ? opts.padRatio : 0.03

  if (map.options.zoomSnap === 1) {
    map.options.zoomSnap = 0.25
    map.options.zoomDelta = 0.5
  }
  map.options.maxBoundsViscosity = 1.0
  map.options.bounceAtZoomLimits = false

  let destroyed = false
  let activeBounds = L.latLngBounds(DEFAULT_SW, DEFAULT_NE)
  let initialFitZoom = null
  let maskGroup = null
  let resizeTimer = null

  function syncZoomAndBounds(bounds, shouldFit) {
    if (destroyed || !map._container) return
    const padded = bounds.pad(padRatio)
    map.setMaxBounds(padded)

    const padPt = L.point(16, 16)
    const fitZoom = map.getBoundsZoom(bounds, false, padPt)
    if (Number.isFinite(fitZoom)) {
      map.setMinZoom(fitZoom)
      if (initialFitZoom === null) {
        initialFitZoom = fitZoom
      }
      if (shouldFit) {
        map.fitBounds(bounds, { animate: false, padding: [8, 8] })
      } else if (map.getZoom() < fitZoom) {
        map.setZoom(fitZoom, { animate: false })
      }
    }
  }

  // Terapkan batas awal segera (sebelum fetch GeoJSON selesai)
  syncZoomAndBounds(activeBounds, fitInitial)

  const handleResize = () => {
    clearTimeout(resizeTimer)
    resizeTimer = setTimeout(() => {
      syncZoomAndBounds(activeBounds, false)
    }, 120)
  }
  map.on('resize', handleResize)

  // Muat GeoJSON batas resmi Kota Surakarta untuk mask + batas presisi
  loadBoundaryGeoJson().then((geojson) => {
    if (destroyed || !geojson || !Array.isArray(geojson.features) || !map._container) return

    const cityFeatures = geojson.features.filter(
      (f) => f && f.properties && f.properties.level === 'kota',
    )
    const kecFeatures = geojson.features.filter(
      (f) => f && f.properties && f.properties.level === 'kecamatan',
    )

    const primaryFeatures = cityFeatures.length ? cityFeatures : geojson.features
    const cityLayer = L.geoJSON({ type: 'FeatureCollection', features: primaryFeatures })
    const cityBounds = cityLayer.getBounds()

    if (cityBounds && cityBounds.isValid()) {
      activeBounds = cityBounds
      const alreadyZoomedIn = initialFitZoom !== null && map.getZoom() > initialFitZoom + 0.5
      const keepCurrentView =
        !fitInitial || alreadyZoomedIn || (opts.isCustomViewActive && opts.isCustomViewActive())
      syncZoomAndBounds(activeBounds, !keepCurrentView)
    }

    if (!showMask) return

    ensurePanes(map)

    if (maskGroup) {
      map.removeLayer(maskGroup)
    }
    maskGroup = L.layerGroup().addTo(map)

    // Poligon luar dunia + lubang poligon Kota Surakarta
    const worldRing = [
      [-90, -180],
      [-90, 180],
      [90, 180],
      [90, -180],
    ]
    const holeRings = []
    primaryFeatures.forEach((f) => {
      extractOuterRingsLatLng(f.geometry).forEach((ring) => {
        holeRings.push(ring)
      })
    })

    if (holeRings.length) {
      L.polygon([worldRing].concat(holeRings), {
        pane: 'surakartaMaskPane',
        stroke: false,
        fillColor: '#0f172a',
        fillOpacity: 0.52,
        interactive: false,
      }).addTo(maskGroup)
    }

    // Garis batas kecamatan
    if (showKecamatan && kecFeatures.length) {
      L.geoJSON(
        { type: 'FeatureCollection', features: kecFeatures },
        {
          pane: 'surakartaBoundaryPane',
          interactive: false,
          style: {
            color: '#475569',
            weight: 1.2,
            dashArray: '5, 4',
            opacity: 0.7,
            fill: false,
          },
        },
      ).addTo(maskGroup)
    }

    // Garis batas luar Kota Surakarta
    L.geoJSON(
      { type: 'FeatureCollection', features: primaryFeatures },
      {
        pane: 'surakartaBoundaryPane',
        interactive: false,
        style: {
          color: '#B71C1C',
          weight: 2.5,
          opacity: 0.9,
          fill: false,
        },
      },
    ).addTo(maskGroup)
  })

  return {
    resetView: (animate = true) => {
      if (destroyed || !map._container) return
      map.fitBounds(activeBounds, { animate, padding: [8, 8] })
    },
    isWithinBounds: (lat, lng) => {
      if (!Number.isFinite(lat) || !Number.isFinite(lng)) return false
      return activeBounds.pad(padRatio).contains([lat, lng])
    },
    getBounds: () => activeBounds,
    destroy: () => {
      destroyed = true
      clearTimeout(resizeTimer)
      map.off('resize', handleResize)
      if (maskGroup && map) {
        map.removeLayer(maskGroup)
        maskGroup = null
      }
    },
  }
}
