const CACHE_NAME = "allcraft-v4.1.0";
const APP_ASSETS = ["preview.html", "account.html", "dashboard.html", "3d.html", "edit.html", "sites.html", "guide.html", "privacy.html", "terms.html", "manifest.webmanifest", "icon.svg", "support-robot.js"];

self.addEventListener("install", (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME)
      .then((cache) => Promise.allSettled(APP_ASSETS.map((asset) => cache.add(asset))))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener("activate", (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((key) => key !== CACHE_NAME).map((key) => caches.delete(key))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener("fetch", (event) => {
  if (event.request.method !== "GET") return;
  const url = new URL(event.request.url);
  if (url.origin !== self.location.origin) return;
  // Never cache API/account responses: they are personal and must be fresh.
  if (url.pathname.endsWith("api.php") || url.pathname.includes("/api/")) return;

  // Network-first so updated pages show immediately; cache is the offline
  // fallback only.
  event.respondWith(
    fetch(event.request)
      .then((response) => {
        if (response.ok) {
          const copy = response.clone();
          caches.open(CACHE_NAME).then((cache) => cache.put(event.request, copy));
        }
        return response;
      })
      .catch(() => caches.match(event.request).then((cached) => cached || caches.match("preview.html")))
  );
});
