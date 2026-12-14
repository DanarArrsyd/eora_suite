import type { NextConfig } from 'next';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

// Server image (M6, doc 43): a self-contained Node server with only the files it needs, traced from the monorepo root.
const standalone = process.env.EORA_NEXT_OUTPUT === 'standalone';

// Names this build for its service worker (D-153): set once, because the build's worker processes read this file again.
const build = (process.env.EORA_BUILD_ID ??= Date.now().toString(36));

const nextConfig: NextConfig = {
  env: { NEXT_PUBLIC_EORA_BUILD: build },
  reactStrictMode: true,
  // Keep a verification build separate from the locally running release.
  distDir: process.env.EORA_NEXT_DIST_DIR ?? '.next',
  transpilePackages: ['@eora/ui', '@eora/features', '@eora/design-tokens', '@eora/api-client'],
  poweredByHeader: false,
  ...(standalone ? { output: 'standalone' as const, outputFileTracingRoot: path.join(path.dirname(fileURLToPath(import.meta.url)), '../..') } : {}),
  // `next dev` would otherwise write apps/web/AGENTS.md (repository agent rules live in the root files).
  agentRules: false,
  // ADR-0006: the browser must see ONE origin (session cookie + CSRF, no CORS). In local development Next.js proxies
  // the API paths to Laravel; in deployed environments the reverse proxy does the same path routing.
  // D-076: organisation master moved from Administration to Master Data; old links (and their ?show= sections) keep working
  async redirects() {
    return [
      { source: '/admin/plants', destination: '/master/plants', permanent: false },
      { source: '/admin/work-centers', destination: '/master/work-centers', permanent: false },
      // export notifications link to /system/exports?job=… (ADR-0018); the page lives in Master Data → Data Exchange
      { source: '/system/exports', destination: '/master/exports', permanent: false },
    ];
  },
  // Browser protections on every page (A5, D-159). API answers get theirs from Laravel (SecurityHeaders middleware). A policy for
  // scripts needs a nonce per request and comes later. HSTS names this host only: the company runs other sites on its domain.
  async headers() {
    return [
      {
        source: '/((?!api/|sanctum/).*)',
        headers: [
          { key: 'X-Content-Type-Options', value: 'nosniff' },
          { key: 'X-Frame-Options', value: 'DENY' },
          { key: 'Content-Security-Policy', value: "frame-ancestors 'none'; base-uri 'self'; form-action 'self'" },
          { key: 'Referrer-Policy', value: 'same-origin' },
          { key: 'Permissions-Policy', value: 'camera=(self), microphone=(), geolocation=(), payment=()' },
          ...(standalone ? [{ key: 'Strict-Transport-Security', value: 'max-age=31536000' }] : []),
        ],
      },
    ];
  },
  async rewrites() {
    const api = process.env.EORA_API_ORIGIN ?? 'http://127.0.0.1:8000';

    return [
      { source: '/api/:path*', destination: `${api}/api/:path*` },
      { source: '/sanctum/:path*', destination: `${api}/sanctum/:path*` },
    ];
  },
};

export default nextConfig;
