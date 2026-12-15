'use strict';

self.addEventListener('install', event => event.waitUntil(self.skipWaiting()));
self.addEventListener('activate', event => event.waitUntil(self.clients.claim()));
self.addEventListener('fetch', event => {
    if (event.request.mode === 'navigate' && event.request.method === 'GET') {
        event.respondWith(fetch(event.request).catch(() => new Response(
            '<!doctype html><html lang="sv"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Ingen anslutning</title><h1>Ingen anslutning</h1><p>Anslut till internet och öppna KaltoFixIT Admin igen.</p></html>',
            { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } }
        )));
    }
});
