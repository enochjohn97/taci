// public/sw.js - Service Worker for PWA

const CACHE_VERSION = "app-v3";
const STATIC_CACHE = `${CACHE_VERSION}-static`;
const DYNAMIC_CACHE = `${CACHE_VERSION}-dynamic`;

// Only public, non-authenticated assets are precached.
// HTML pages are never precached: they are per-session and must not be
// replayed from cache to a different user or after a logout.
const STATIC_ASSETS = [
  "/offline.html",
  "/images/tacilogo.png",
  "/js/pwa-init.js",
  "/js/table-export.js",
];

// Requests that must always go to the network, never the cache.
const NETWORK_ONLY = [
  "/api/",
  "/pos/api/",
  "/webhook",
  "/login",
  "/logout",
  "/fuel/pnl",
  "/reports/",
  "/sync",
];

// Install event - cache static assets
self.addEventListener("install", (event) => {
  console.log("[Service Worker] Installing...");
  event.waitUntil(
    caches
      .open(STATIC_CACHE)
      .then((cache) => {
        console.log("[Service Worker] Caching static assets");
        return cache.addAll(STATIC_ASSETS);
      })
      .then(() => self.skipWaiting()),
  );
});

// Activate event - cleanup old caches
self.addEventListener("activate", (event) => {
  console.log("[Service Worker] Activating...");
  event.waitUntil(
    caches
      .keys()
      .then((cacheNames) => {
        return Promise.all(
          cacheNames.map((cacheName) => {
            if (
              cacheName !== STATIC_CACHE &&
              cacheName !== DYNAMIC_CACHE &&
              cacheName.startsWith(CACHE_VERSION)
            ) {
              console.log("[Service Worker] Deleting old cache:", cacheName);
              return caches.delete(cacheName);
            }
          }),
        );
      })
      .then(() => self.clients.claim()),
  );
});

// Fetch event.
// - Non-GET requests are never intercepted (POS sales, PDF saves, voids).
// - Authenticated HTML, API and PDF traffic is network-only so a stale or
//   foreign-user page can never be served while online.
// - Navigations fall back to /offline.html only when the network fails.
// - Same-origin static assets use stale-while-revalidate.
self.addEventListener("fetch", (event) => {
  const { request } = event;
  const url = new URL(request.url);

  if (url.origin !== location.origin) {
    return;
  }

  if (request.method !== "GET") {
    return;
  }

  const networkOnly = NETWORK_ONLY.some((prefix) => url.pathname.startsWith(prefix));

  if (request.mode === "navigate") {
    event.respondWith(
      fetch(request).catch(() =>
        caches.match("/offline.html").then(
          (cached) =>
            cached ||
            new Response("You are offline.", {
              status: 503,
              headers: { "Content-Type": "text/plain; charset=utf-8" },
            }),
        ),
      ),
    );
    return;
  }

  if (networkOnly) {
    return;
  }

  // Static assets: stale-while-revalidate.
  event.respondWith(
    caches.match(request).then((cached) => {
      const network = fetch(request)
        .then((response) => {
          if (response && response.ok && response.type === "basic") {
            const clone = response.clone();
            caches.open(STATIC_CACHE).then((cache) => cache.put(request, clone));
          }
          return response;
        })
        .catch(
          () =>
            cached ||
            new Response("Offline - Resource not available", {
              status: 503,
              statusText: "Service Unavailable",
            }),
        );

      return cached || network;
    }),
  );
});

// Handle messages from clients
self.addEventListener("message", (event) => {
  if (event.data && event.data.type === "SKIP_WAITING") {
    self.skipWaiting();
  }
});

// Background sync for offline actions
self.addEventListener("sync", (event) => {
  console.log("[Service Worker] Background sync:", event.tag);
  if (event.tag === "sync-payments") {
    event.waitUntil(syncPendingPayments());
  }
  if (event.tag === "sync-inventory") {
    event.waitUntil(syncInventoryChanges());
  }
  if (event.tag === "sync-offline-taci") {
    event.waitUntil(syncOfflineQueue());
  }
});

async function syncPendingPayments() {
  try {
    const cache = await caches.open(DYNAMIC_CACHE);
    const requests = await cache.keys();
    for (const request of requests) {
      if (request.url.includes("/api/payments") && request.method === "POST") {
        const response = await fetch(request);
        if (response.ok) {
          await cache.delete(request);
        }
      }
    }
  } catch (error) {
    console.error("[Service Worker] Sync error:", error);
  }
}

async function syncInventoryChanges() {
  try {
    const cache = await caches.open(DYNAMIC_CACHE);
    const requests = await cache.keys();
    for (const request of requests) {
      if (request.url.includes("/api/inventory") && request.method === "POST") {
        const response = await fetch(request);
        if (response.ok) {
          await cache.delete(request);
        }
      }
    }
  } catch (error) {
    console.error("[Service Worker] Sync error:", error);
  }
}

// Sync the IndexedDB offline queue (transactions stored under 'taci_offline' DB)
async function idbOpen() {
  return new Promise((resolve) => {
    const req = indexedDB.open('taci_offline', 1);
    req.onupgradeneeded = (e) => {
      const db = e.target.result;
      if (!db.objectStoreNames.contains('transactions')) db.createObjectStore('transactions', { autoIncrement: true });
    };
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => resolve(null);
  });
}

async function idbGetAll() {
  const db = await idbOpen();
  if (!db) return [];
  return new Promise((resolve) => {
    const txn = db.transaction('transactions', 'readonly');
    const store = txn.objectStore('transactions');
    const req = store.getAll();
    req.onsuccess = () => { db.close(); resolve(req.result || []); };
    req.onerror = () => { db.close(); resolve([]); };
  });
}

async function idbClear() {
  const db = await idbOpen();
  if (!db) return false;
  return new Promise((resolve) => {
    const txn = db.transaction('transactions', 'readwrite');
    txn.objectStore('transactions').clear();
    txn.oncomplete = () => { db.close(); resolve(true); };
    txn.onerror = () => { db.close(); resolve(false); };
  });
}

async function syncOfflineQueue() {
  try {
    const q = await idbGetAll();
    if (!q || !q.length) return;
    // Post to server sync endpoint
    const res = await fetch('/api/sync', { method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify({ transactions: q }) });
    if (res && res.ok) {
      const json = await res.json();
      // clear store on success
      await idbClear();
      // notify clients about result
      const clientsList = await clients.matchAll({ includeUncontrolled: true });
      for (const c of clientsList) {
        c.postMessage({ type: 'OFFLINE_SYNC_RESULT', results: json.results || [], accepted: json.accepted || 0 });
      }
    }
  } catch (err) {
    console.error('[Service Worker] offline sync failed', err);
  }
}

// Push notifications
self.addEventListener("push", (event) => {
  console.log("[Service Worker] Push notification received");
  const data = event.data ? event.data.json() : {};
  const options = {
    body: data.body || "New notification",
    icon: "/images/icon-192x192.png",
    badge: "/images/icon-192x192.png",
    tag: data.tag || "notification",
    requireInteraction: data.requireInteraction || false,
    data: {
      url: data.url || "/",
    },
  };

  event.waitUntil(
    self.registration.showNotification(data.title || "APP_NAME", options),
  );
});

// Handle notification clicks
self.addEventListener("notificationclick", (event) => {
  console.log("[Service Worker] Notification clicked");
  event.notification.close();

  event.waitUntil(
    clients.matchAll({ type: "window" }).then((clientList) => {
      // Check if window is already open
      for (let i = 0; i < clientList.length; i++) {
        if (
          clientList[i].url === event.notification.data.url &&
          "focus" in clientList[i]
        ) {
          return clientList[i].focus();
        }
      }
      // Open new window if not found
      if (clients.openWindow) {
        return clients.openWindow(event.notification.data.url);
      }
    }),
  );
});
