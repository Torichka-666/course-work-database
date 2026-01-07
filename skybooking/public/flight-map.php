<?php
require_once '../includes/config.php';
$page_title = 'Карта рейсів - SkyBooking';

$error_message = null;
$debug_info = [
    'initial_sql_rows' => 0,
    'initial_normalized' => 0,
    'initial_dropped' => 0,
    'initial_substituted' => [],
    'used_fallback' => false,
    'fallback_sql_rows' => 0,
    'fallback_normalized' => 0,
    'fallback_dropped' => 0,
    'fallback_substituted' => [],
];

try {
    // ----------------------------------------------------------------
    // NOTE: ми НЕ запитуємо dep.latitude/dep.longitude напряму — оскільки
    // у твоїй БД їх немає. Повертаємо NULL, а PHP підставить coords_map.
    // ----------------------------------------------------------------
    $sql = "
    SELECT 
        f.flight_id,
        f.flight_number,
        f.departure_time,
        f.arrival_time,
        al.name as airline_name,
        al.iata_code as airline_code,
        dep.city as dep_city,
        dep.iata_code as dep_code,
        dep.country as dep_country,
        NULL AS dep_lat,
        NULL AS dep_lon,
        arr.city as arr_city,
        arr.iata_code as arr_code,
        arr.country as arr_country,
        NULL AS arr_lat,
        NULL AS arr_lon,
        (SELECT COUNT(*) FROM tickets WHERE flight_id = f.flight_id) as booked_seats,
        COALESCE(f.available_seats,0) as available_seats
    FROM flights f
    JOIN airlines al ON f.airline_id = al.airline_id
    JOIN airports dep ON f.departure_airport_id = dep.airport_id
    JOIN airports arr ON f.arrival_airport_id = arr.airport_id
    WHERE f.departure_time >= DATE_SUB(NOW(), INTERVAL 1 DAY)
    ORDER BY f.departure_time
    LIMIT 500
    ";
    $stmt = $pdo->query($sql);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $debug_info['initial_sql_rows'] = count($rows);

    // Фолбек-мапа координат для IATA (додай сюди інші IATA, які в тебе є)
    $coords_map = [
        'KBP' => ['lat' => 50.3450, 'lon' => 30.8947],
        'CDG' => ['lat' => 49.0097, 'lon' => 2.5479],
        'LHR' => ['lat' => 51.4700, 'lon' => -0.4543],
        'MUC' => ['lat' => 48.3538, 'lon' => 11.7861],
        'AMS' => ['lat' => 52.3105, 'lon' => 4.7683],
        'VIE' => ['lat' => 48.1103, 'lon' => 16.5697],
        'WAW' => ['lat' => 52.1657, 'lon' => 20.9671],
        'PRG' => ['lat' => 50.1008, 'lon' => 14.2596],
        'IST' => ['lat' => 40.9769, 'lon' => 28.8146],
        'DXB' => ['lat' => 25.2532, 'lon' => 55.3657],
        // Додай сюди IATA, які бачиш у діагностиці dropped_samples
    ];

    // Нормалізація рядків та підстановка координат з мапи
    $process_rows = function($rows, $coords_map) {
        $normalized = [];
        $dropped = [];
        $substituted = [];
        foreach ($rows as $f) {
            $dep_code = isset($f['dep_code']) ? strtoupper($f['dep_code']) : '';
            $arr_code = isset($f['arr_code']) ? strtoupper($f['arr_code']) : '';

            $dep_lat = isset($f['dep_lat']) && $f['dep_lat'] !== null && $f['dep_lat'] !== '' ? (float)$f['dep_lat'] : null;
            $dep_lon = isset($f['dep_lon']) && $f['dep_lon'] !== null && $f['dep_lon'] !== '' ? (float)$f['dep_lon'] : null;
            $arr_lat = isset($f['arr_lat']) && $f['arr_lat'] !== null && $f['arr_lat'] !== '' ? (float)$f['arr_lat'] : null;
            $arr_lon = isset($f['arr_lon']) && $f['arr_lon'] !== null && $f['arr_lon'] !== '' ? (float)$f['arr_lon'] : null;

            // fallback по IATA
            if (($dep_lat === null || $dep_lon === null) && isset($coords_map[$dep_code])) {
                $dep_lat = $coords_map[$dep_code]['lat'];
                $dep_lon = $coords_map[$dep_code]['lon'];
                $substituted[$dep_code] = true;
            }
            if (($arr_lat === null || $arr_lon === null) && isset($coords_map[$arr_code])) {
                $arr_lat = $coords_map[$arr_code]['lat'];
                $arr_lon = $coords_map[$arr_code]['lon'];
                $substituted[$arr_code] = true;
            }

            if ($dep_lat === null || $dep_lon === null || $arr_lat === null || $arr_lon === null) {
                $dropped[] = [
                    'flight_number' => $f['flight_number'] ?? '',
                    'dep_code' => $dep_code,
                    'arr_code' => $arr_code,
                    'dep_lat' => $dep_lat,
                    'dep_lon' => $dep_lon,
                    'arr_lat' => $arr_lat,
                    'arr_lon' => $arr_lon,
                ];
                continue;
            }

            $booked = isset($f['booked_seats']) ? intval($f['booked_seats']) : 0;
            $avail = isset($f['available_seats']) ? intval($f['available_seats']) : 0;
            if ($avail < 0) $avail = 0;

            $normalized[] = [
                'flight_id' => (int)($f['flight_id'] ?? 0),
                'flight_number' => $f['flight_number'] ?? '',
                'departure_time' => $f['departure_time'] ?? '',
                'arrival_time' => $f['arrival_time'] ?? '',
                'airline_name' => $f['airline_name'] ?? '',
                'airline_code' => $f['airline_code'] ?? '',
                'dep_city' => $f['dep_city'] ?? '',
                'dep_code' => $dep_code,
                'dep_country' => $f['dep_country'] ?? '',
                'dep_lat' => $dep_lat,
                'dep_lon' => $dep_lon,
                'arr_city' => $f['arr_city'] ?? '',
                'arr_code' => $arr_code,
                'arr_country' => $f['arr_country'] ?? '',
                'arr_lat' => $arr_lat,
                'arr_lon' => $arr_lon,
                'booked_seats' => $booked,
                'available_seats' => $avail,
            ];
        }
        return [$normalized, $dropped, array_keys($substituted)];
    };

    list($normalized, $dropped, $substituted) = $process_rows($rows, $coords_map);
    $debug_info['initial_normalized'] = count($normalized);
    $debug_info['initial_dropped'] = count($dropped);
    $debug_info['initial_substituted'] = $substituted;

    // Якщо немає даних — спробуємо fallback (без фільтра дати)
    if (count($normalized) === 0) {
        $debug_info['used_fallback'] = true;
        $fallback_sql = "
            SELECT 
                f.flight_id,
                f.flight_number,
                f.departure_time,
                f.arrival_time,
                al.name as airline_name,
                al.iata_code as airline_code,
                dep.city as dep_city,
                dep.iata_code as dep_code,
                dep.country as dep_country,
                NULL AS dep_lat,
                NULL AS dep_lon,
                arr.city as arr_city,
                arr.iata_code as arr_code,
                arr.country as arr_country,
                NULL AS arr_lat,
                NULL AS arr_lon,
                (SELECT COUNT(*) FROM tickets WHERE flight_id = f.flight_id) as booked_seats,
                COALESCE(f.available_seats,0) as available_seats
            FROM flights f
            JOIN airlines al ON f.airline_id = al.airline_id
            JOIN airports dep ON f.departure_airport_id = dep.airport_id
            JOIN airports arr ON f.arrival_airport_id = arr.airport_id
            ORDER BY f.departure_time DESC
            LIMIT 1000
        ";
        $stmt2 = $pdo->query($fallback_sql);
        $rows2 = $stmt2->fetchAll(PDO::FETCH_ASSOC);
        $debug_info['fallback_sql_rows'] = count($rows2);
        list($normalized2, $dropped2, $substituted2) = $process_rows($rows2, $coords_map);
        $debug_info['fallback_normalized'] = count($normalized2);
        $debug_info['fallback_dropped'] = count($dropped2);
        $debug_info['fallback_substituted'] = $substituted2;

        if (count($normalized2) > 0) {
            $flights = $normalized2;
        } else {
            $flights = [];
        }
    } else {
        $flights = $normalized;
    }

} catch (PDOException $e) {
    error_log("Map flights query error: " . $e->getMessage());
    $error_message = $e->getMessage();
    $flights = [];
}
?>
<!doctype html>
<html lang="uk">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo htmlspecialchars($page_title); ?></title>
<style>
/* Твої стилі — не змінював */
body { margin:0; overflow:hidden; background:#0a0e27; color:#fff; font-family:Arial,Helvetica,sans-serif; }
.map-container { width:100vw; height:100vh; position:relative; background:radial-gradient(ellipse at bottom,#1b2735 0%,#090a0f 100%); overflow:hidden; }
#worldMap { width:100%; height:100%; }
.controls { position:absolute; top:20px; left:20px; z-index:1000; background:rgba(255,255,255,0.95); padding:1.5rem; border-radius:12px; box-shadow:0 8px 32px rgba(0,0,0,0.3); max-width:360px; }
.controls h2 { margin:0 0 1rem 0; font-size:1.2rem; color:#1e293b; display:flex; align-items:center; gap:0.5rem; }
.stats-grid { display:grid; grid-template-columns:1fr 1fr; gap:0.75rem; margin-bottom:0.75rem; }
.stat-item { background:linear-gradient(135deg,#667eea 0%,#764ba2 100%); color:white; padding:0.75rem; border-radius:8px; text-align:center; }
.stat-item .label { font-size:0.75rem; opacity:0.9; }
.stat-item .value { font-size:1.5rem; font-weight:bold; margin-top:0.25rem; }
.debug-box { margin-top:0.75rem; background:#f1f5f9; color:#0f172a; padding:0.75rem; border-radius:8px; font-size:0.85rem; max-height:220px; overflow:auto; }
.filter-group { margin-bottom:0.75rem; }
.filter-group label { display:block; font-size:0.9rem; color:#64748b; margin-bottom:0.5rem; font-weight:600; }
.filter-group select { width:100%; padding:0.5rem; border:2px solid #e2e8f0; border-radius:6px; font-size:0.9rem; background:white; cursor:pointer; }
.toggle-btn { width:100%; padding:0.75rem; background:linear-gradient(135deg,#667eea 0%,#764ba2 100%); color:white; border:none; border-radius:8px; font-weight:600; cursor:pointer; margin-top:0.5rem; transition:transform 0.2s; }
.toggle-btn:hover { transform:translateY(-2px); }
.legend { position:absolute; bottom:20px; right:20px; background:rgba(255,255,255,0.95); padding:1rem; border-radius:10px; box-shadow:0 4px 16px rgba(0,0,0,0.2); color:#0f172a; }
.loading { position:absolute; top:50%; left:50%; transform:translate(-50%,-50%); color:white; font-size:1.25rem; z-index:1001; }
.back-btn { position:absolute; top:20px; right:20px; padding:0.75rem 1.25rem; background:rgba(255,255,255,0.95); color:#1e293b; text-decoration:none; border-radius:8px; font-weight:600; box-shadow:0 4px 16px rgba(0,0,0,0.2); z-index:1000; }
.flight-info { position:absolute; background:rgba(255,255,255,0.98); padding:1rem; border-radius:10px; box-shadow:0 8px 32px rgba(0,0,0,0.3); pointer-events:none; opacity:0; transition:opacity 0.2s; z-index:999; max-width:300px; color:#0f172a; border-left:4px solid #667eea; }
.flight-info.show { opacity:1; }
</style>
</head>
<body>
<div class="map-container">
    <div class="loading" id="loading">✈️ Завантаження карти...</div>
    <a href="<?php echo BASE_URL; ?>/index.php" class="back-btn">← Назад</a>

    <div class="controls">
        <h2>🌍 Карта рейсів</h2>

        <div class="stats-grid">
            <div class="stat-item">
                <div class="label">Рейсів (server)</div>
                <div class="value" id="totalFlights"><?php echo count($flights); ?></div>
            </div>
            <div class="stat-item">
                <div class="label">Літають (client)</div>
                <div class="value" id="activeFlights">0</div>
            </div>
        </div>

        <div class="debug-box" id="debugBox">
            <strong>Діагностика (сервер):</strong><br>
            Primary SQL rows fetched: <?php echo intval($debug_info['initial_sql_rows']); ?><br>
            Primary normalized: <?php echo intval($debug_info['initial_normalized']); ?><br>
            Primary dropped (missing coords): <?php echo intval($debug_info['initial_dropped']); ?><br>
            Primary coords substituted: <?php echo htmlspecialchars(implode(', ', $debug_info['initial_substituted'] ?: [])); ?><br>
            <?php if ($debug_info['used_fallback']): ?>
                <hr>
                <strong>Fallback (без фільтру дати):</strong><br>
                Fallback SQL rows fetched: <?php echo intval($debug_info['fallback_sql_rows']); ?><br>
                Fallback normalized: <?php echo intval($debug_info['fallback_normalized']); ?><br>
                Fallback dropped: <?php echo intval($debug_info['fallback_dropped']); ?><br>
                Fallback coords substituted: <?php echo htmlspecialchars(implode(', ', $debug_info['fallback_substituted'] ?: [])); ?><br>
            <?php endif; ?>
            <?php if (!empty($error_message)): ?>
                <hr>
                <strong>SQL error:</strong><br>
                <?php echo htmlspecialchars($error_message); ?><br>
            <?php endif; ?>
            <hr>
            <small>Якщо normalized = 0 — скажи мені приклади IATA з dropped samples або дай `SHOW COLUMNS FROM airports;` і я додам потрібні поля/координати.</small>
        </div>

        <div style="margin-top:0.5rem;" class="filter-group">
            <label>🏢 Аеропорт відправлення</label>
            <select id="filterDeparture">
                <option value="">Всі аеропорти</option>
                <?php
                $airports = [];
                foreach ($flights as $f) {
                    $key = $f['dep_code'];
                    if ($key === '') continue;
                    if (!isset($airports[$key])) $airports[$key] = $f['dep_city'] . ' (' . $f['dep_code'] . ')';
                }
                asort($airports);
                foreach ($airports as $code => $name) {
                    echo "<option value='".htmlspecialchars($code)."'>".htmlspecialchars($name)."</option>";
                }
                ?>
            </select>
        </div>

        <div class="filter-group">
            <label>🛬 Аеропорт прибуття</label>
            <select id="filterArrival">
                <option value="">Всі аеропорти</option>
                <?php
                $airports2 = [];
                foreach ($flights as $f) {
                    $key = $f['arr_code'];
                    if ($key === '') continue;
                    if (!isset($airports2[$key])) $airports2[$key] = $f['arr_city'] . ' (' . $f['arr_code'] . ')';
                }
                asort($airports2);
                foreach ($airports2 as $code => $name) {
                    echo "<option value='".htmlspecialchars($code)."'>".htmlspecialchars($name)."</option>";
                }
                ?>
            </select>
        </div>

        <button class="toggle-btn" onclick="toggleAnimation(this)">⏸️ Пауза</button>
        <button class="toggle-btn" onclick="resetView()">🔄 Скинути вид</button>
    </div>

    <div class="legend">
        <div style="display:flex;gap:8px;align-items:center"><div style="width:14px;height:14px;background:#10b981;border-radius:50%"></div> Є місця (&gt;50%)</div>
        <div style="display:flex;gap:8px;align-items:center;margin-top:6px"><div style="width:14px;height:14px;background:#f59e0b;border-radius:50%"></div> Мало місць (20-50%)</div>
        <div style="display:flex;gap:8px;align-items:center;margin-top:6px"><div style="width:14px;height:14px;background:#ef4444;border-radius:50%"></div> Майже повний (&lt;20%)</div>
    </div>

    <div id="worldMap"></div>
    <div class="flight-info" id="flightInfo"></div>
</div>

<script src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.min.js"></script>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.min.css" />

<script>
const flightsData = <?php echo json_encode($flights, JSON_UNESCAPED_UNICODE); ?>;
const debugInfo = <?php echo json_encode($debug_info, JSON_UNESCAPED_UNICODE); ?>;
console.log('Debug info (server):', debugInfo);
console.log('Flights array length (client):', flightsData.length);
if (flightsData.length > 0) console.log('Sample flight:', flightsData[0]);

let map, animationRunning = true, planeMarkers = [], routeLines = [], rafId = null;
function initMap(){ map = L.map('worldMap',{center:[50,30],zoom:3,minZoom:2,maxZoom:8,worldCopyJump:true}); L.tileLayer('https://{s}.basemaps.cartocdn.com/dark_all/{z}/{x}/{y}{r}.png',{ attribution: '&copy; OpenStreetMap contributors &copy; CARTO', subdomains:'abcd', maxZoom:20 }).addTo(map); document.getElementById('loading').style.display='none'; renderFlights(); }

const planeIcons = {
    green: L.divIcon({ html:'<svg width="32" height="32" viewBox="0 0 24 24"><path fill="#10b981" d="M21,16v-2l-8-5V3.5C13,2.67,12.33,2,11.5,2S10,2.67,10,3.5V9l-8,5v2l8-2.5V19l-2,1.5V22l3.5-1l3.5,1v-1.5L13,19v-5.5L21,16z"/></svg>' , className:'', iconSize:[32,32], iconAnchor:[16,16] }),
    orange: L.divIcon({ html:'<svg width="32" height="32" viewBox="0 0 24 24"><path fill="#f59e0b" d="M21,16v-2l-8-5V3.5C13,2.67,12.33,2,11.5,2S10,2.67,10,3.5V9l-8,5v2l8-2.5V19l-2,1.5V22l3.5-1l3.5,1v-1.5L13,19v-5.5L21,16z"/></svg>' , className:'', iconSize:[32,32], iconAnchor:[16,16] }),
    red: L.divIcon({ html:'<svg width="32" height="32" viewBox="0 0 24 24"><path fill="#ef4444" d="M21,16v-2l-8-5V3.5C13,2.67,12.33,2,11.5,2S10,2.67,10,3.5V9l-8,5v2l8-2.5V19l-2,1.5V22l3.5-1l3.5,1v-1.5L13,19v-5.5L21,16z"/></svg>' , className:'', iconSize:[32,32], iconAnchor:[16,16] })
};

function createArcPoints(lat1, lon1, lat2, lon2, numPoints){ const points=[]; for(let i=0;i<=numPoints;i++){ const t=i/numPoints; const midLat=(lat1+lat2)/2, midLon=(lon1+lon2)/2; const distance=Math.sqrt(Math.pow(lat2-lat1,2)+Math.pow(lon2-lon1,2)); const arcHeight=distance*0.25; const dx=lat2-lat1, dy=lon2-lon1; const perpLat=-dy, perpLon=dx; const perpLength=Math.sqrt(perpLat*perpLat+perpLon*perpLon)||1; const controlLat=midLat+(perpLat/perpLength)*arcHeight; const controlLon=midLon+(perpLon/perpLength)*arcHeight; const lat=Math.pow(1-t,2)*lat1+2*(1-t)*t*controlLat+Math.pow(t,2)*lat2; const lon=Math.pow(1-t,2)*lon1+2*(1-t)*t*controlLon+Math.pow(t,2)*lon2; points.push([lat,lon]); } return points; }

function renderFlights(){
    planeMarkers.forEach(m=>map.removeLayer(m)); routeLines.forEach(l=>map.removeLayer(l));
    planeMarkers=[]; routeLines=[];
    if (rafId){ cancelAnimationFrame(rafId); rafId=null; }

    const depFilter = document.getElementById('filterDeparture').value;
    const arrFilter = document.getElementById('filterArrival').value;

    const filtered = flightsData.filter(f=>{ if (depFilter && f.dep_code !== depFilter) return false; if (arrFilter && f.arr_code !== arrFilter) return false; return true; });

    document.getElementById('totalFlights').textContent = filtered.length;

    filtered.forEach((flight)=>{
        const availSeats = Number(flight.available_seats) || 0;
        const bookedSeats = Number(flight.booked_seats) || 0;
        const availability = availSeats > 0 ? (availSeats - bookedSeats)/availSeats : 0;
        let color='#ef4444', icon=planeIcons.red;
        if (availability>0.5){ color='#10b981'; icon=planeIcons.green; }
        else if (availability>0.2){ color='#f59e0b'; icon=planeIcons.orange; }

        const arc = createArcPoints(parseFloat(flight.dep_lat), parseFloat(flight.dep_lon), parseFloat(flight.arr_lat), parseFloat(flight.arr_lon), 40);
        const line = L.polyline(arc,{color:color,weight:2,opacity:0.6}).addTo(map);
        routeLines.push(line);

        L.circleMarker([flight.dep_lat, flight.dep_lon],{radius:6,fillColor:'#667eea',color:'white',weight:2,fillOpacity:0.8}).addTo(map).bindPopup(`<strong>${flight.dep_city} (${flight.dep_code})</strong><br>${flight.dep_country}`);
        L.circleMarker([flight.arr_lat, flight.arr_lon],{radius:6,fillColor:'#764ba2',color:'white',weight:2,fillOpacity:0.8}).addTo(map).bindPopup(`<strong>${flight.arr_city} (${flight.arr_code})</strong><br>${flight.arr_country}`);

        const marker = L.marker([flight.dep_lat, flight.dep_lon],{icon:icon}).addTo(map);
        marker.flightData=flight;
        marker.arcPoints=arc;
        marker.progress=Math.random()*0.95;
        marker.speed=0.0008 + Math.random()*0.002;
        marker.on('mouseover', e=>showFlightInfo(e, flight));
        marker.on('mouseout', ()=>document.getElementById('flightInfo').classList.remove('show'));
        planeMarkers.push(marker);
    });

    if (planeMarkers.length>0){ const group = new L.featureGroup(planeMarkers.concat(routeLines)); try{ map.fitBounds(group.getBounds().pad(0.2)); }catch(e){} }

    if (animationRunning) animatePlanes(); else document.getElementById('activeFlights').textContent = planeMarkers.length;
}

function animatePlanes(){ if (!animationRunning) return; planeMarkers.forEach(marker=>{ if (!marker.arcPoints || marker.arcPoints.length===0) return; marker.progress += marker.speed || 0.0015; if (marker.progress>=1) marker.progress=0; const idx=Math.floor(marker.progress*(marker.arcPoints.length-1)); const nxtIdx = Math.min(idx+1, marker.arcPoints.length-1); const cur = marker.arcPoints[idx], nxt = marker.arcPoints[nxtIdx]; if (cur) marker.setLatLng(cur); if (cur && nxt){ const angle = Math.atan2(nxt[1]-cur[1], nxt[0]-cur[0]) * 180 / Math.PI; const el = marker.getElement(); if (el){ const svg = el.querySelector('svg'); if (svg) svg.style.transform = `rotate(${angle+90}deg)`; } } }); document.getElementById('activeFlights').textContent = planeMarkers.length; rafId = requestAnimationFrame(animatePlanes); }

function showFlightInfo(e, flight){ const info = document.getElementById('flightInfo'); const avail = Number(flight.available_seats) || 0; const booked = Number(flight.booked_seats) || 0; const free = Math.max(avail - booked, 0); const pct = avail > 0 ? Math.round((booked/avail)*100) : 0; info.innerHTML = `<div class="flight-number">${flight.airline_name} ${flight.flight_number}</div><div class="route">${flight.dep_city} (${flight.dep_code}) → ${flight.arr_city} (${flight.arr_code})</div><div class="detail">⏰ Відправлення: ${new Date(flight.departure_time).toLocaleString('uk-UA')}</div><div class="detail">🪑 Вільних місць: ${free} / ${avail}</div><div class="detail">📊 Зайнято: ${pct}%</div>`; const x = (e.originalEvent && e.originalEvent.pageX) ? e.originalEvent.pageX : 200; const y = (e.originalEvent && e.originalEvent.pageY) ? e.originalEvent.pageY : 200; info.style.left = (x+20)+'px'; info.style.top = (y+20)+'px'; info.classList.add('show'); }

function toggleAnimation(btn){ animationRunning = !animationRunning; btn.textContent = animationRunning ? '⏸️ Пауза' : '▶️ Продовжити'; if (animationRunning) animatePlanes(); }
function resetView(){ map.setView([50,30],3); }

document.addEventListener('DOMContentLoaded', ()=>{ const dep = document.getElementById('filterDeparture'), arr = document.getElementById('filterArrival'); if (dep) dep.addEventListener('change', renderFlights); if (arr) arr.addEventListener('change', renderFlights); });

initMap();
</script>

<?php require_once '../includes/footer.php'; ?>
