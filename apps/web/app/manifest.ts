import type { MetadataRoute } from 'next';

/** Installable EORA (M7 A11, D-153): the product's own name and icon, never a tenant's. */
export default function manifest(): MetadataRoute.Manifest {
  return {
    id: '/',
    name: 'EORA Suite',
    short_name: 'EORA',
    description: 'Manufacturing operations, from customer order to delivered goods.',
    lang: 'en',
    start_url: '/',
    scope: '/',
    display: 'standalone',
    theme_color: '#172554',
    background_color: '#172554',
    icons: [
      { src: '/icons/eora-192.png', sizes: '192x192', type: 'image/png', purpose: 'any' },
      { src: '/icons/eora-512.png', sizes: '512x512', type: 'image/png', purpose: 'any' },
      // edge to edge, the mark inside the safe zone: Android cuts its own shape
      { src: '/icons/eora-maskable-512.png', sizes: '512x512', type: 'image/png', purpose: 'maskable' },
    ],
  };
}
