// sw.js — service worker do app instalável (PWA).
// De propósito, NÃO guarda páginas nem dados: o site sempre vem do servidor
// (preços, estoque e mensagens precisam estar atualizados). Só existe para o
// navegador permitir "instalar no celular" e para mostrar uma página amigável
// quando a pessoa está sem internet.
const CACHE = 'eoc-offline-v1';
const ARQUIVOS = ['offline.html', 'img/icone-192.png'];

self.addEventListener('install', (evento) => {
    evento.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(ARQUIVOS)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (evento) => {
    evento.waitUntil(
        caches.keys()
            .then((nomes) => Promise.all(nomes.filter((nome) => nome !== CACHE).map((nome) => caches.delete(nome))))
            .then(() => self.clients.claim())
    );
});

// Só a navegação entre páginas: se a rede falhar, mostra a página offline
self.addEventListener('fetch', (evento) => {
    if (evento.request.mode !== 'navigate') {
        return;
    }
    evento.respondWith(fetch(evento.request).catch(() => caches.match('offline.html')));
});
