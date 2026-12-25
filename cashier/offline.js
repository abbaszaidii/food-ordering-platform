/**
 * FoodFlow — Cashier Offline POS
 * Handles IndexedDB queue, temp order IDs, sync on reconnect
 */

const FF_DB_NAME    = 'foodflow_pos';
const FF_DB_VERSION = 1;
const FF_STORE      = 'offline_orders';

let ffDB = null;

// ── Open / Init IndexedDB ──────────────────────────────────
function ffOpenDB() {
  return new Promise((resolve, reject) => {
    if (ffDB) return resolve(ffDB);
    const req = indexedDB.open(FF_DB_NAME, FF_DB_VERSION);
    req.onupgradeneeded = e => {
      const db = e.target.result;
      if (!db.objectStoreNames.contains(FF_STORE)) {
        const store = db.createObjectStore(FF_STORE, { keyPath: 'temp_id', autoIncrement: true });
        store.createIndex('synced', 'synced', { unique: false });
      }
    };
    req.onsuccess = e => { ffDB = e.target.result; resolve(ffDB); };
    req.onerror   = e => reject(e.target.error);
  });
}

// ── Generate Temp Order ID ─────────────────────────────────
// Format: OFFLINE-YYYYMMDD-XXX (e.g. OFFLINE-20261021-001)
function ffTempOrderId() {
  const now   = new Date();
  const date  = now.toISOString().slice(0,10).replace(/-/g,'');
  const count = (parseInt(localStorage.getItem('ff_offline_counter') || '0') + 1);
  localStorage.setItem('ff_offline_counter', count);
  return `OFFLINE-${date}-${String(count).padStart(3,'0')}`;
}

// ── Save Order to Queue ────────────────────────────────────
async function ffQueueOrder(orderPayload) {
  const db     = await ffOpenDB();
  const tempId = ffTempOrderId();
  const record = {
    temp_id:    tempId,          // string key shown on receipt
    payload:    orderPayload,    // the full POST body we'd send to place_order.php
    queued_at:  new Date().toISOString(),
    synced:     0,               // 0 = pending, 1 = synced
    server_id:  null             // filled after sync
  };
  return new Promise((resolve, reject) => {
    const tx  = db.transaction(FF_STORE, 'readwrite');
    const req = tx.objectStore(FF_STORE).add(record);
    req.onsuccess = () => resolve({ temp_id: tempId, record });
    req.onerror   = e => reject(e.target.error);
  });
}

// ── Get All Unsynced Orders ────────────────────────────────
async function ffGetUnsynced() {
  const db = await ffOpenDB();
  return new Promise((resolve, reject) => {
    const tx      = db.transaction(FF_STORE, 'readonly');
    const store   = tx.objectStore(FF_STORE);
    const index   = store.index('synced');
    const req     = index.getAll(0);
    req.onsuccess = e => resolve(e.target.result);
    req.onerror   = e => reject(e.target.error);
  });
}

// ── Mark Order as Synced ───────────────────────────────────
async function ffMarkSynced(tempId, serverId) {
  const db = await ffOpenDB();
  return new Promise((resolve, reject) => {
    const tx    = db.transaction(FF_STORE, 'readwrite');
    const store = tx.objectStore(FF_STORE);
    const req   = store.get(tempId);
    req.onsuccess = e => {
      const record    = e.target.result;
      if (!record) return resolve();
      record.synced   = 1;
      record.server_id = serverId;
      store.put(record);
      resolve();
    };
    req.onerror = e => reject(e.target.error);
  });
}

// ── Remember why an order could not upload ────────────────
async function ffMarkProblem(tempId, message) {
  const db = await ffOpenDB();
  return new Promise((resolve, reject) => {
    const store = db.transaction(FF_STORE, 'readwrite').objectStore(FF_STORE);
    const req   = store.get(tempId);
    req.onsuccess = e => {
      const record = e.target.result;
      if (record) { record.problem = String(message).slice(0, 160); store.put(record); }
      resolve();
    };
    req.onerror = e => reject(e.target.error);
  });
}

// ── Count Unsynced ─────────────────────────────────────────
async function ffCountUnsynced() {
  const db = await ffOpenDB();
  return new Promise((resolve, reject) => {
    const tx    = db.transaction(FF_STORE, 'readonly');
    const index = tx.objectStore(FF_STORE).index('synced');
    const req   = index.count(0);
    req.onsuccess = e => resolve(e.target.result);
    req.onerror   = e => reject(e.target.error);
  });
}

// ── Update Banner ──────────────────────────────────────────
async function ffUpdateBanner() {
  const banner  = document.getElementById('ff-offline-banner');
  const counter = document.getElementById('ff-offline-count');
  if (!banner) return;

  const waiting  = await ffGetUnsynced().catch(() => []);
  const count    = waiting.length;
  const problems = waiting.filter(r => r.problem).length;
  const plural   = n => `${n} order${n > 1 ? 's' : ''}`;

  if (!navigator.onLine) {
    banner.className = 'ff-banner ff-banner--offline';
    banner.innerHTML = `<strong>No internet</strong> — orders are saved on this device and upload when it's back.
      ${count > 0 ? `<span id="ff-offline-count">${plural(count)} waiting</span>` : ''}`;
    banner.style.display = 'flex';
  } else if (problems > 0) {
    banner.className = 'ff-banner ff-banner--offline';
    banner.innerHTML = `<strong>${plural(problems)} could not upload</strong> — ${waiting.find(r => r.problem).problem} Tell the owner.`;
    banner.style.display = 'flex';
  } else if (count > 0) {
    banner.className = 'ff-banner ff-banner--syncing';
    banner.innerHTML = `<strong>Back online</strong> — uploading ${plural(count)}…`;
    banner.style.display = 'flex';
  } else {
    banner.className = 'ff-banner ff-banner--ok';
    banner.innerHTML = `<strong>Online</strong> — all orders uploaded.`;
    banner.style.display = 'flex';
    // Auto-hide after 4s
    setTimeout(() => { banner.style.display = 'none'; }, 4000);
  }
}

// ── Sync Queued Orders to Server ──────────────────────────
// Only one upload runs at a time (page load and the 'online' event can fire together)
let ffSyncing = false;
async function ffSync() {
  if (!navigator.onLine || ffSyncing) return;
  ffSyncing = true;
  try { await ffSyncOnce(); } finally { ffSyncing = false; }
}

async function ffSyncOnce() {

  let pending;
  try { pending = await ffGetUnsynced(); }
  catch(e) { return; }

  if (!pending.length) return;

  await ffUpdateBanner();

  for (const record of pending) {
    try {
      // The queued order is the same JSON the live screen sends, plus the time it was really taken.
      // Its client_ref makes a repeated upload return the first order instead of a second one.
      let order;
      try { order = JSON.parse(record.payload && record.payload.payload); }
      catch (e) { await ffMarkProblem(record.temp_id, 'Its details were damaged on this device.'); continue; }
      order.taken_at = record.queued_at;
      order.sent_at  = new Date().toISOString();   // lets the server cancel out a wrong tablet clock
      const fd = new FormData();
      fd.append('payload', JSON.stringify(order));

      const ctrl = window.AbortController ? new AbortController() : null;
      const timer = ctrl ? setTimeout(() => ctrl.abort(), FF_SEND_LIMIT_MS) : null;
      let resp;
      try { resp = await fetch('place_order.php', { method: 'POST', body: fd, signal: ctrl ? ctrl.signal : undefined }); }
      finally { if (timer) clearTimeout(timer); }
      if (!resp.ok) throw new Error(`HTTP ${resp.status}`);   // server busy or down: keep it and try again later
      const data = await resp.json();

      if (data.success) {
        await ffMarkSynced(record.temp_id, data.order_id);
      } else {
        // The server said no (for example an item was deleted): keep it, show it, try the rest
        await ffMarkProblem(record.temp_id, data.error || 'The server refused it.');
      }
    } catch (err) {
      console.warn(`[FF Offline] Network error syncing ${record.temp_id}:`, err);
      break; // Stop on network error, retry on next online event
    }
  }

  await ffUpdateBanner();
}

// ── Intercept Place Order ──────────────────────────────────
// Called from pos.php instead of directly posting to place_order.php.
// The order is kept on this till (and sent later) whenever the server can't answer properly: no internet, no answer
// within FF_SEND_LIMIT_MS, a server error (5xx), a blocked or rate-limited request, or a reply that isn't the till's
// JSON. Only a real "no" from the server (a 4xx with its own message, e.g. "open a shift") is shown to the cashier.
// Sending the same order twice is safe: its client_ref makes the server return the first one.
const FF_SEND_LIMIT_MS = 10000;
function ffServerBusy(resp) {
  return resp.status >= 500 || [403, 408, 425, 429].includes(resp.status);
}
async function ffPlaceOrder(formData, onSuccess, onError) {
  if (navigator.onLine) {
    const ctrl  = window.AbortController ? new AbortController() : null;
    const timer = ctrl ? setTimeout(() => ctrl.abort(), FF_SEND_LIMIT_MS) : null;
    let data = null;
    try {
      const resp = await fetch('place_order.php', { method: 'POST', body: formData, signal: ctrl ? ctrl.signal : undefined });
      if (!ffServerBusy(resp)) data = await resp.json();
    } catch (err) {
      data = null;   // no internet, too slow, or not the till's JSON
    } finally {
      if (timer) clearTimeout(timer);
    }
    if (!data) return ffPlaceOrderOffline(formData, onSuccess, onError);
    if (data.success) onSuccess({ order_id: data.order_id, temp_id: null, offline: false });
    else onError(data.error || 'Order failed.');
  } else {
    await ffPlaceOrderOffline(formData, onSuccess, onError);
  }
}

async function ffPlaceOrderOffline(formData, onSuccess, onError) {
  try {
    // Convert FormData to plain object for storage
    const payload = {};
    for (const [k, v] of formData.entries()) payload[k] = v;

    const result = await ffQueueOrder(payload);
    await ffUpdateBanner();
    onSuccess({ order_id: result.temp_id, temp_id: result.temp_id, offline: true });
  } catch (err) {
    onError('Failed to save order offline: ' + err.message);
  }
}

// ── Event Listeners ────────────────────────────────────────
window.addEventListener('online',  () => { ffUpdateBanner(); ffSync(); });
// A busy server doesn't fire 'online': try kept orders again every 30 seconds while any are waiting
setInterval(async () => {
  try { if (navigator.onLine && (await ffGetUnsynced()).length) await ffSync(); } catch (e) {}
}, 30000);
window.addEventListener('offline', () => { ffUpdateBanner(); });

// ── Init ───────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', async () => {
  try {
    await ffOpenDB();
    await ffUpdateBanner();
    // Attempt sync on page load if online + queue has items
    if (navigator.onLine) await ffSync();
  } catch(e) {
    console.warn('[FF Offline] Init failed:', e);
  }
});
