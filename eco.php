
<?php
// =====================================================
// BACKEND (PHP and SQLITE)
// =====================================================

$db = new SQLite3('messages.db');
$db->busyTimeout(5000);

// Create messages table
$db->exec("
    CREATE TABLE IF NOT EXISTS messages (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        lat REAL NOT NULL,
        lon REAL NOT NULL,
        text TEXT NOT NULL,
        category TEXT DEFAULT 'homeless',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        is_cleared INTEGER DEFAULT 0
    )
");

// Create likes table
$db->exec("
    CREATE TABLE IF NOT EXISTS likes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        message_id INTEGER NOT NULL,
        type TEXT CHECK(type IN ('like','dislike')) NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )
");

// Create comments table
$db->exec("
    CREATE TABLE IF NOT EXISTS comments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        message_id INTEGER NOT NULL,
        text TEXT NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )
");

// DATABASE MIGRATIONS
$columns = [];
$columnResult = $db->query("PRAGMA table_info(messages)");

while ($column = $columnResult->fetchArray(SQLITE3_ASSOC)) {
    $columns[] = $column['name'];
}

if (!in_array('category', $columns)) {
    $db->exec("ALTER TABLE messages ADD COLUMN category TEXT DEFAULT 'homeless'");
}

if (!in_array('is_cleared', $columns)) {
    $db->exec("ALTER TABLE messages ADD COLUMN is_cleared INTEGER DEFAULT 0");
}


// =====================================================
// AJAX REQUESTS
// =====================================================

if (isset($_GET['action'])) {

    header('Content-Type: application/json; charset=utf-8');

    // -------------------------------------------------
    // SAVE MESSAGE
    // -------------------------------------------------

    if ($_GET['action'] === 'save') {

        $lat = isset($_POST['lat']) ? floatval($_POST['lat']) : null;
        $lon = isset($_POST['lon']) ? floatval($_POST['lon']) : null;
        $text = isset($_POST['text']) ? trim($_POST['text']) : '';
        $category = isset($_POST['category']) ? $_POST['category'] : '';

        if (
            $lat === null ||
            $lon === null ||
            !$text ||
            !is_finite($lat) ||
            !is_finite($lon) ||
            $lat < -90 ||
            $lat > 90 ||
            $lon < -180 ||
            $lon > 180 ||
            !in_array($category, ['bins', 'homeless', 'litter_zones'])
        ) {
            echo json_encode([
                "status" => "error",
                "msg" => "Invalid data"
            ]);
            exit;
        }

        $stmt = $db->prepare("
            INSERT INTO messages (lat, lon, text, category)
            VALUES (:lat, :lon, :text, :category)
        ");

        $stmt->bindValue(':lat', $lat, SQLITE3_FLOAT);
        $stmt->bindValue(':lon', $lon, SQLITE3_FLOAT);
        $stmt->bindValue(':text', $text, SQLITE3_TEXT);
        $stmt->bindValue(':category', $category, SQLITE3_TEXT);

        $stmt->execute();

        echo json_encode(["status" => "ok"]);
        exit;
    }


    // -------------------------------------------------
    // GET MESSAGES
    // -------------------------------------------------

    if ($_GET['action'] === 'get') {

        // Cleared litter zones are no longer displayed.
        // Other categories remain unaffected.

        $res = $db->query("
            SELECT *
            FROM messages
            WHERE category != 'litter_zones'
               OR is_cleared = 0
            ORDER BY id DESC
        ");

        $rows = [];

        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {

            $msgId = intval($row['id']);

            // Count likes and dislikes
            $stmt = $db->prepare("
                SELECT type, COUNT(*) AS count
                FROM likes
                WHERE message_id = :mid
                GROUP BY type
            ");

            $stmt->bindValue(':mid', $msgId, SQLITE3_INTEGER);

            $likesRes = $stmt->execute();

            $likes = [
                'like' => 0,
                'dislike' => 0
            ];

            while ($l = $likesRes->fetchArray(SQLITE3_ASSOC)) {
                $likes[$l['type']] = intval($l['count']);
            }

            // Fetch comments
            $stmt = $db->prepare("
                SELECT text, created_at
                FROM comments
                WHERE message_id = :mid
                ORDER BY id ASC
            ");

            $stmt->bindValue(':mid', $msgId, SQLITE3_INTEGER);

            $commentsRes = $stmt->execute();

            $comments = [];

            while ($c = $commentsRes->fetchArray(SQLITE3_ASSOC)) {
                $comments[] = $c;
            }

            $row['likes'] = $likes;
            $row['comments'] = $comments;

            $rows[] = $row;
        }

        echo json_encode($rows);
        exit;
    }


    // -------------------------------------------------
    // LIKE / DISLIKE
    // -------------------------------------------------

    if ($_GET['action'] === 'like' && isset($_POST['message_id'], $_POST['type'])) {

        $msgId = intval($_POST['message_id']);
        $type = $_POST['type'] === 'like' ? 'like' : 'dislike';

        $stmt = $db->prepare("
            INSERT INTO likes (message_id, type)
            VALUES (:mid, :type)
        ");

        $stmt->bindValue(':mid', $msgId, SQLITE3_INTEGER);
        $stmt->bindValue(':type', $type, SQLITE3_TEXT);

        $stmt->execute();

        echo json_encode(["status" => "ok"]);
        exit;
    }


    // -------------------------------------------------
    // ADD COMMENT
    // -------------------------------------------------

    if ($_GET['action'] === 'comment' && isset($_POST['message_id'], $_POST['text'])) {

        $msgId = intval($_POST['message_id']);
        $text = trim($_POST['text']);

        if ($text) {

            $stmt = $db->prepare("
                INSERT INTO comments (message_id, text)
                VALUES (:mid, :text)
            ");

            $stmt->bindValue(':mid', $msgId, SQLITE3_INTEGER);
            $stmt->bindValue(':text', $text, SQLITE3_TEXT);

            $stmt->execute();

            echo json_encode(["status" => "ok"]);
            exit;
        }

        echo json_encode([
            "status" => "error",
            "msg" => "Empty comment"
        ]);

        exit;
    }


    // -------------------------------------------------
    // MARK LITTER ZONE AS CLEAR
    // -------------------------------------------------

    if ($_GET['action'] === 'clear_zone' && isset($_POST['message_id'])) {

        $msgId = intval($_POST['message_id']);

        $stmt = $db->prepare("
            UPDATE messages
            SET is_cleared = 1
            WHERE id = :mid
            AND category = 'litter_zones'
            AND is_cleared = 0
        ");

        $stmt->bindValue(':mid', $msgId, SQLITE3_INTEGER);

        $stmt->execute();

        if ($db->changes() > 0) {

            echo json_encode(["status" => "ok"]);

        } else {

            echo json_encode([
                "status" => "error",
                "msg" => "Zone could not be cleared."
            ]);
        }

        exit;
    }


    // Unknown action
    echo json_encode([
        "status" => "error",
        "msg" => "Unknown action"
    ]);

    exit;
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<title>🌍RE:CYCLE</title>

<meta name="viewport" content="width=device-width, initial-scale=1">

<link rel="stylesheet"
href="https://unpkg.com/leaflet/dist/leaflet.css">

<style>

:root {
    --brand: #2563eb;
    --brand-dark: #1e40af;
    --bg: #f8fafc;
    --text: #0f172a;
    --muted: #64748b;
    --card: #ffffff;
}

body {
    margin: 0;
    font-family: system-ui,-apple-system,Segoe UI,Roboto,Ubuntu,Cantarell,"Helvetica Neue",Arial,sans-serif;
    background: var(--bg);
    color: var(--text);
}

header {
    position: sticky;
    top: 0;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    padding: 14px 18px;
    background: linear-gradient(180deg,var(--brand),var(--brand-dark));
    color: white;
    z-index: 1000;
}

header h1 {
    margin: 0;
    font-size: 18px;
    display: flex;
    align-items: center;
    gap: 8px;
}

.header-buttons {
    display: flex;
    gap: 8px;
    align-items: center;
}

.btn {
    appearance: none;
    border: 0;
    padding: 10px 14px;
    border-radius: 10px;
    background: white;
    color: var(--brand-dark);
    font-weight: 700;
    cursor: pointer;
    box-shadow: 0 2px 6px rgba(0,0,0,0.1);
    transition: all .2s ease;
}

.btn:hover {
    box-shadow: 0 6px 18px rgba(0,0,0,0.15);
    background: #f3f4f6;
}

#nearestBinBtn {
    color: #15803d;
}

#nearestBinBtn:disabled {
    opacity: 0.6;
    cursor: wait;
}

#map {
    height: calc(100vh - 66px);
    width: 100%;
}

.popup {
    font-size: 14px;
    min-width: 190px;
}

.popup .actions {
    margin-top: 8px;
    display: flex;
    gap: 12px;
}

.popup .action-btn {
    cursor: pointer;
    user-select: none;
}

.popup .comments {
    margin-top: 8px;
    font-size: 12px;
    color: var(--muted);
}

.popup .comment-item {
    margin-bottom: 5px;
}

.popup .comment-input {
    width: 100%;
    margin-top: 8px;
    padding: 8px;
    box-sizing: border-box;
    border: 1px solid #ddd;
    border-radius: 7px;
}

.popup .clear-zone-btn {
    width: 100%;
    margin-top: 9px;
    padding: 9px;
    border: 0;
    border-radius: 7px;
    background: #16a34a;
    color: white;
    font-weight: 700;
    cursor: pointer;
}

.popup .clear-zone-btn:hover {
    background: #15803d;
}

.popup .category-info {
    font-size: 11px;
    margin-top: 4px;
    color: #64748b;
}

/* CATEGORY RADIO BUTTONS */

.category-container {
    display: flex;
    gap: 8px;
    margin-top: 15px;
}

.category-option {
    flex: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
    padding: 12px 5px;
    border: 2px solid #e5e7eb;
    border-radius: 10px;
    cursor: pointer;
    font-weight: 700;
    transition: 0.2s;
    min-width: 0;
}

.category-option input {
    accent-color: var(--brand);
    width: 16px;
    height: 16px;
    flex-shrink: 0;
}

.category-option:has(input:checked) {
    border-color: var(--brand);
    background: #eff6ff;
}

.category-option.bins:has(input:checked) {
    border-color: #16a34a;
    background: #f0fdf4;
}

.category-option.homeless:has(input:checked) {
    border-color: #2563eb;
    background: #eff6ff;
}

.category-option.litter:has(input:checked) {
    border-color: #dc2626;
    background: #fef2f2;
}

.category-label {
    font-size: 13px;
}

/* RED LITTER ZONE ARROW */

.litter-arrow {
    background: transparent;
    border: none;
}

.litter-arrow svg {
    filter: drop-shadow(0 2px 3px rgba(0,0,0,0.3));
}

/* GREEN ROUTE */

.leaflet-routing-line {
    stroke-dasharray: 8, 10;
}

/* MOBILE HEADER */

@media(max-width: 480px) {

    header {
        padding: 12px 10px;
    }

    header h1 {
        font-size: 16px;
    }

    .btn {
        padding: 9px 10px;
        font-size: 12px;
    }

    .header-buttons {
        gap: 5px;
    }

}

</style>

</head>

<body>

<header>

    <h1>🌍 RE:CYCLE</h1>

    <div class="header-buttons">

        <button id="nearestBinBtn" class="btn">
            🟢 Nearest Bin
        </button>

        <button id="addMessageBtn" class="btn">
            ➕ Mark BIN/HOMELESS
        </button>

    </div>

</header>

<div id="map"></div>


<!-- ================================================= -->
<!-- MESSAGE MODAL -->
<!-- ================================================= -->

<div id="messageModal"
style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.5);z-index:10000;padding:20px;">

    <div style="max-width:420px;margin:8vh auto;background:var(--card);border-radius:14px;overflow:hidden;">

        <div style="padding:14px 16px;background:#f1f5f9;display:flex;justify-content:space-between;align-items:center;">

            <h2 style="font-size:18px;margin:0;">
                Leave a message (e.g. plastic only bin)
            </h2>

            <button id="closeModal" class="btn"
            style="background:transparent;color:var(--muted);font-size:22px;">
                &times;
            </button>

        </div>

        <div style="padding:16px;">

            <textarea id="userMessage"
                placeholder="Write your message..."
                style="width:100%;min-height:110px;padding:12px;border-radius:10px;border:1px solid #e5e7eb;box-sizing:border-box;">
            </textarea>

            <p style="font-weight:700;margin-bottom:8px;">
                Select a category:
            </p>

            <div class="category-container">

                <label class="category-option bins">

                    <input type="radio" name="category" value="bins">

                    <span class="category-label">🟢 Bins</span>

                </label>

                <label class="category-option homeless">

                    <input type="radio" name="category" value="homeless">

                    <span class="category-label">🔵 Homeless</span>

                </label>

                <label class="category-option litter">

                    <input type="radio" name="category" value="litter_zones">

                    <span class="category-label">🔴 Litter Zones</span>

                </label>

            </div>

        </div>

        <div style="padding:14px 16px;display:flex;justify-content:flex-end;gap:10px;background:#fafafa;">

            <button id="cancelBtn" class="btn">
                Cancel
            </button>

            <button id="submitMessage" class="btn"
            style="background:var(--brand);color:white;">
                Submit
            </button>

        </div>

    </div>

</div>


<script src="https://unpkg.com/leaflet/dist/leaflet.js"></script>

<script>

// =====================================================
// MAP SETUP
// =====================================================

const map = L.map('map').setView([0,0],2);

L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{
    maxZoom:19,
    attribution:'© OpenStreetMap contributors'
}).addTo(map);

const userLayer = L.layerGroup().addTo(map);

const messageLayer = L.layerGroup().addTo(map);

// Separate layer for the nearest-bin route
const routeLayer = L.layerGroup().addTo(map);

let userLat = null;
let userLon = null;

let messages = [];


// =====================================================
// HTML ESCAPING
// =====================================================

function escapeHTML(value) {

    return String(value).replace(/[&<>"']/g, function(char) {

        return {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        }[char];

    });

}


// =====================================================
// CUSTOM MARKER ICONS
// =====================================================

function createMarkerIcon(category) {

    // Litter zones use a red directional arrow
    if(category === 'litter_zones') {

        return L.divIcon({

            className: 'litter-arrow',

            html: `
                <svg width="38" height="46" viewBox="0 0 38 46"
                     xmlns="http://www.w3.org/2000/svg">

                    <path d="M19 1 L36 29 L25 25 L25 44 L13 44 L13 25 L2 29 Z"
                          fill="#dc2626"
                          stroke="white"
                          stroke-width="2"
                          stroke-linejoin="round"/>

                </svg>
            `,

            iconSize: [38,46],
            iconAnchor: [19,44],
            popupAnchor: [0,-42]

        });

    }

    // Green for bins, blue for homeless
    const markerColor = category === 'bins'
        ? '#16a34a'
        : '#2563eb';

    return L.divIcon({

        className: 'custom-marker',

        html: `
            <svg width="32" height="42" viewBox="0 0 32 42"
                 xmlns="http://www.w3.org/2000/svg">

                <path d="M16 1C7.7 1 1 7.7 1 16
                         C1 26 16 41 16 41
                         C16 41 31 26 31 16
                         C31 7.7 24.3 1 16 1Z"
                      fill="${markerColor}"
                      stroke="white"
                      stroke-width="1.5"/>

                <circle cx="16" cy="16" r="5.5" fill="white"/>

            </svg>
        `,

        iconSize: [32,42],
        iconAnchor: [16,42],
        popupAnchor: [0,-40]

    });

}


// =====================================================
// USER LOCATION
// =====================================================

function showUser(lat,lon,acc) {

    userLayer.clearLayers();

    L.circleMarker([lat,lon],{

        radius:7,
        weight:2,
        color:'#1e40af',
        fillColor:'#3b82f6',
        fillOpacity:0.9

    }).addTo(userLayer).bindPopup("You are here");

    if(acc) {

        L.circle([lat,lon],{

            radius:acc,
            weight:1,
            color:'#60a5fa',
            fillColor:'#93c5fd',
            fillOpacity:0.2

        }).addTo(userLayer);

    }

}


function centerOnUser(lat,lon) {

    map.setView([lat,lon],15,{animate:true});

}


// =====================================================
// GET USER LOCATION
// =====================================================

if(navigator.geolocation) {

    navigator.geolocation.getCurrentPosition(p=>{

        userLat = p.coords.latitude;
        userLon = p.coords.longitude;

        showUser(userLat,userLon,p.coords.accuracy);

        centerOnUser(userLat,userLon);

    },e=>{

        console.warn(e);

    },{

        enableHighAccuracy:true

    });


    navigator.geolocation.watchPosition(p=>{

        userLat = p.coords.latitude;
        userLon = p.coords.longitude;

        showUser(userLat,userLon,p.coords.accuracy);

    },e=>{

        console.warn('Location update failed:',e);

    },{

        enableHighAccuracy:true

    });

} else {

    alert('Geolocation not supported.');

}


// =====================================================
// LOAD MESSAGES
// =====================================================

async function loadMessages() {

    try {

        const res = await fetch('?action=get',{
            cache:'no-store'
        });

        if(!res.ok) {
            throw new Error('Could not load messages.');
        }

        const data = await res.json();

        messages = data;

        messageLayer.clearLayers();

        data.forEach(m=>{

            const category = m.category;

            const marker = L.marker(

                [Number(m.lat),Number(m.lon)],

                {
                    icon:createMarkerIcon(category)
                }

            ).addTo(messageLayer);


            // CATEGORY NAME

            let categoryName = '';

            if(category === 'bins') {
                categoryName = '🟢 Bins';
            }

            else if(category === 'homeless') {
                categoryName = '🔵 Homeless';
            }

            else if(category === 'litter_zones') {
                categoryName = '🔴 Litter Zone';
            }


            // POPUP HTML

            let html = `<div class="popup">`;

            html += `
                <div>${escapeHTML(m.text)}</div>

                <div class="category-info">
                    Category: ${categoryName}
                </div>
            `;


            // LIKES AND DISLIKES

            html += `
                <div class="actions">

                    <span class="action-btn like-btn" data-id="${m.id}">
                        👍 ${m.likes.like}
                    </span>

                    <span class="action-btn dislike-btn" data-id="${m.id}">
                        👎 ${m.likes.dislike}
                    </span>

                </div>
            `;


            // COMMENTS

            html += `<div class="comments">`;

            m.comments.forEach(c=>{

                html += `
                    <div class="comment-item">

                        ${escapeHTML(c.text)}

                        <br>

                        <small>
                            ${escapeHTML(new Date(c.created_at + ' UTC').toLocaleString())}
                        </small>

                    </div>
                `;

            });


            // ADD COMMENT INPUT

            html += `
                <input
                    class="comment-input"
                    placeholder="Add a comment..."
                    data-id="${m.id}"
                />
            `;


            // ZONE IS CLEAR BUTTON
            // Only appears for litter zones.

            if(category === 'litter_zones') {

                html += `
                    <button
                        class="clear-zone-btn"
                        data-id="${m.id}">

                        ✓ Zone is Clear

                    </button>
                `;

            }

            html += `</div></div>`;

            marker.bindPopup(html);

        });

    } catch(e) {

        console.error('Loading messages failed:',e);

    }

}

loadMessages();


// =====================================================
// MODAL CONTROLS
// =====================================================

const modal = document.getElementById('messageModal');

const openBtn = document.getElementById('addMessageBtn');

const closeBtn = document.getElementById('closeModal');

const cancelBtn = document.getElementById('cancelBtn');

const submitBtn = document.getElementById('submitMessage');

const textarea = document.getElementById('userMessage');


openBtn.addEventListener('click',()=>{

    modal.style.display = 'block';

    textarea.value = '';

    document.querySelectorAll('input[name="category"]').forEach(radio=>{

        radio.checked = false;

    });

    textarea.focus();

});


[closeBtn,cancelBtn].forEach(b=>{

    b.addEventListener('click',()=>{

        modal.style.display = 'none';

    });

});


window.addEventListener('keydown',e=>{

    if(e.key === 'Escape') {

        modal.style.display = 'none';

    }

});


// =====================================================
// SUBMIT MESSAGE
// =====================================================

submitBtn.addEventListener('click',async()=>{

    const text = textarea.value.trim();

    const selectedCategory = document.querySelector(
        'input[name="category"]:checked'
    );


    if(!text) {

        alert('Please type a message.');

        return;

    }


    if(!selectedCategory) {

        alert('Please select a category.');

        return;

    }


    if(userLat === null || userLon === null) {

        alert('No location yet. Please allow location access.');

        return;

    }


    const body = new URLSearchParams();

    body.set('lat',userLat);

    body.set('lon',userLon);

    body.set('text',text);

    body.set('category',selectedCategory.value);


    try {

        const res = await fetch('?action=save',{

            method:'POST',

            headers:{

                'Content-Type':'application/x-www-form-urlencoded'

            },

            body

        });


        const out = await res.json();


        if(out.status === 'ok') {

            modal.style.display = 'none';

            await loadMessages();

            showUser(userLat,userLon);

        } else {

            alert(out.msg || 'Could not save message.');

        }

    } catch(e) {

        console.error(e);

        alert('An error occurred while submitting your message.');

    }

});


// =====================================================
// HANDLE POPUP ACTIONS
// =====================================================

map.on('popupopen',function(e){

    const popupNode = e.popup.getElement();

    if(!popupNode) return;


    // -------------------------------------------------
    // LIKE / DISLIKE
    // -------------------------------------------------

    popupNode.querySelectorAll('.like-btn, .dislike-btn').forEach(button=>{

        button.addEventListener('click',async()=>{

            const msgId = button.dataset.id;

            const type = button.classList.contains('like-btn')
                ? 'like'
                : 'dislike';


            try {

                await fetch('?action=like',{

                    method:'POST',

                    headers:{

                        'Content-Type':'application/x-www-form-urlencoded'

                    },

                    body:new URLSearchParams({

                        message_id:msgId,
                        type:type

                    })

                });

                await loadMessages();

            } catch(err) {

                console.error(err);

            }

        });

    });


    // -------------------------------------------------
    // ADD COMMENTS
    // -------------------------------------------------

    popupNode.querySelectorAll('.comment-input').forEach(input=>{

        input.addEventListener('keypress',async e=>{

            if(e.key === 'Enter') {

                e.preventDefault();

                const text = input.value.trim();

                if(!text) return;

                const msgId = input.dataset.id;


                try {

                    const res = await fetch('?action=comment',{

                        method:'POST',

                        headers:{

                            'Content-Type':'application/x-www-form-urlencoded'

                        },

                        body:new URLSearchParams({

                            message_id:msgId,
                            text:text

                        })

                    });

                    const result = await res.json();

                    if(result.status === 'ok') {

                        await loadMessages();

                    }

                } catch(err) {

                    console.error(err);

                }

            }

        });

    });


    // -------------------------------------------------
    // CLEAR LITTER ZONE
    // -------------------------------------------------

    popupNode.querySelectorAll('.clear-zone-btn').forEach(button=>{

        button.addEventListener('click',async()=>{

            const msgId = button.dataset.id;

            const confirmed = confirm(
                'Are you sure this litter zone has been cleared?'
            );

            if(!confirmed) return;

            button.disabled = true;

            button.textContent = 'Clearing...';


            try {

                const res = await fetch('?action=clear_zone',{

                    method:'POST',

                    headers:{

                        'Content-Type':'application/x-www-form-urlencoded'

                    },

                    body:new URLSearchParams({

                        message_id:msgId

                    })

                });

                const result = await res.json();


                if(result.status === 'ok') {

                    map.closePopup();

                    await loadMessages();

                } else {

                    alert(result.msg || 'Could not clear zone.');

                    button.disabled = false;

                    button.textContent = '✓ Zone is Clear';

                }

            } catch(err) {

                console.error(err);

                button.disabled = false;

                button.textContent = '✓ Zone is Clear';

            }

        });

    });

});


// =====================================================
// NEAREST BIN FUNCTIONALITY
// =====================================================

// Calculate distance between two GPS coordinates.
// Returns distance in metres.

function calculateDistance(lat1,lon1,lat2,lon2) {

    const R = 6371000;

    const toRad = degrees => degrees * Math.PI / 180;

    const dLat = toRad(lat2-lat1);

    const dLon = toRad(lon2-lon1);

    const a =
        Math.sin(dLat/2) * Math.sin(dLat/2) +
        Math.cos(toRad(lat1)) *
        Math.cos(toRad(lat2)) *
        Math.sin(dLon/2) *
        Math.sin(dLon/2);

    const c = 2 * Math.atan2(
        Math.sqrt(a),
        Math.sqrt(1-a)
    );

    return R*c;

}


// Find closest bin from all reported bins.

function findNearestBin() {

    const bins = messages.filter(m=>
        m.category === 'bins'
    );

    if(bins.length === 0) {

        return null;

    }

    let nearestBin = null;

    let shortestDistance = Infinity;


    bins.forEach(bin=>{

        const distance = calculateDistance(

            userLat,
            userLon,

            Number(bin.lat),
            Number(bin.lon)

        );


        if(distance < shortestDistance) {

            shortestDistance = distance;

            nearestBin = bin;

        }

    });


    return {

        bin:nearestBin,

        distance:shortestDistance

    };

}


// =====================================================
// DRAW GREEN DOTTED ROUTE
// =====================================================

async function drawNearestBinRoute(bin) {

    routeLayer.clearLayers();

    const destinationLat = Number(bin.lat);

    const destinationLon = Number(bin.lon);


    // Try to obtain an actual walking route from OSRM.
    // OSRM's public demo service provides driving routes,
    // so the fallback below is a direct map line.

    try {

        const url =
            `https://router.project-osrm.org/route/v1/driving/` +
            `${userLon},${userLat};${destinationLon},${destinationLat}` +
            `?overview=full&geometries=geojson`;


        const response = await fetch(url);

        if(!response.ok) {

            throw new Error('Routing service unavailable.');

        }

        const data = await response.json();


        if(data.code !== 'Ok' || !data.routes || !data.routes.length) {

            throw new Error('No route found.');

        }


        const coordinates = data.routes[0].geometry.coordinates.map(point=>{

            return [point[1],point[0]];

        });


        // Green dotted route

        L.polyline(coordinates,{

            color:'#16a34a',
            weight:5,
            opacity:0.9,
            dashArray:'2, 10',
            lineCap:'round'

        }).addTo(routeLayer);


        // Route start

        L.circleMarker([userLat,userLon],{

            radius:6,
            color:'#15803d',
            fillColor:'#22c55e',
            fillOpacity:1,
            weight:2

        }).addTo(routeLayer).bindPopup('Your location');


        // Route destination

        L.circleMarker([destinationLat,destinationLon],{

            radius:9,
            color:'#15803d',
            fillColor:'#16a34a',
            fillOpacity:1,
            weight:3

        }).addTo(routeLayer).bindPopup('Nearest reported bin');


        // Fit map to route

        map.fitBounds(routeLayer.getBounds(),{

            padding:[60,60]

        });


        const distanceKm = (
            data.routes[0].distance / 1000
        ).toFixed(2);

        const durationMinutes = Math.ceil(
            data.routes[0].duration / 60
        );


        alert(
            `Nearest bin found!\n\n` +
            `Road distance: ${distanceKm} km\n` +
            `Estimated driving time: ${durationMinutes} minutes`
        );


    } catch(error) {

        console.warn('Routing failed. Using direct route:',error);


        // Fallback: Straight dotted line between user and bin.

        L.polyline(

            [

                [userLat,userLon],

                [destinationLat,destinationLon]

            ],

            {

                color:'#16a34a',
                weight:5,
                opacity:0.9,
                dashArray:'2, 10',
                lineCap:'round'

            }

        ).addTo(routeLayer);


        L.circleMarker([userLat,userLon],{

            radius:6,
            color:'#15803d',
            fillColor:'#22c55e',
            fillOpacity:1,
            weight:2

        }).addTo(routeLayer).bindPopup('Your location');


        L.circleMarker([destinationLat,destinationLon],{

            radius:9,
            color:'#15803d',
            fillColor:'#16a34a',
            fillOpacity:1,
            weight:3

        }).addTo(routeLayer).bindPopup('Nearest reported bin');


        map.fitBounds(routeLayer.getBounds(),{

            padding:[60,60]

        });


        const distance = calculateDistance(

            userLat,
            userLon,

            destinationLat,
            destinationLon

        );


        alert(

            `Nearest bin found!\n\n` +

            `Straight-line distance: ${Math.round(distance)} metres.\n\n` +

            `A road route could not be retrieved, so a direct dotted line is displayed.`

        );

    }

}


// =====================================================
// NEAREST BIN BUTTON
// =====================================================

const nearestBinBtn = document.getElementById('nearestBinBtn');


nearestBinBtn.addEventListener('click',async()=>{

    // Make sure location is available.

    if(userLat === null || userLon === null) {

        alert('Your location is not available yet. Please allow location access.');

        return;

    }


    nearestBinBtn.disabled = true;

    nearestBinBtn.textContent = 'Finding...';


    try {

        // Refresh data before finding the nearest bin.

        await loadMessages();


        const result = findNearestBin();


        if(!result) {

            routeLayer.clearLayers();

            alert(
                'No bins have been reported on the map yet.'
            );

            return;

        }


        await drawNearestBinRoute(result.bin);


    } catch(error) {

        console.error(error);

        alert('Could not find the nearest bin.');

    } finally {

        nearestBinBtn.disabled = false;

        nearestBinBtn.textContent = '🟢 Nearest Bin';

    }

});


// =====================================================
// OPTIONAL: REMOVE ROUTE WHEN USER CLICKS THE MAP
// =====================================================

map.on('click',function(e){

    // Clicking the map itself removes the previous route.
    // Clicking a marker popup does not trigger this handler.

    routeLayer.clearLayers();

});

</script>

</body>
</html>
