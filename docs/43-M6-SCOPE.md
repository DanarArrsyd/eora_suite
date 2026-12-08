# 43 — M6 Online (server kantor) — scope untuk persetujuan owner

**Status:** **APPROVED (D-149, 2026-12-08)** — owner: "Approve scope M6"; M6-D1..D9 sesuai usulan. Implementasi di PR `feat/m6-…`. M6 menurut doc 27 M-01 / doc 11 = "staging online: image produksi, hosting (O-008), backup, monitoring, akses browser/HP".

**Dasar:** D-065 (O-008 sebelum M6; provider email produksi di M6), D-056 (libpq ≥ 17), D-082 (S3-compatible SeaweedFS, hanya endpoint yang berganti), D-148 (UAT M5 menjadi syarat sebelum pilot), ADR-0001 Amendment 2 (signed tenant context), doc 25 §2.1 (role database least-privilege).

## 1. Latar dan keputusan hosting (O-008)

Langganan Hostinger kantor (`kencomanufactur.co.id`) adalah **shared web hosting**: SSH terbatas tanpa root, tanpa Docker, tanpa PostgreSQL, tanpa proses yang jalan terus. EORA butuh PostgreSQL 18 (RLS, guard trigger), Redis, worker (import, export, outbox, delivery), scheduler, dan storage S3 — jadi EORA **tidak** dijalankan di sana. Pindah ke MySQL + shared hosting = menulis ulang 64 migration, 146 fungsi, 197 trigger, 94 policy RLS dan ~1.000 query (perkiraan 2–4 bulan) dan melemahkan isolasi tenant; tidak diambil. VPS ditunda karena biaya.

Pemakaian RAM stack EORA diukur 2026-12-08: ~1 GB idle, perkiraan 1,5–2 GB dengan beberapa user.

| ID | Keputusan | Status |
|---|---|---|
| M6-D1 | **Server = PC kantor Windows, RAM 8 GB**, Docker Desktop di atas WSL2 (owner 2026-12-08: "pakenya Windows aja"). PC tetap bisa dipakai Windows; WSL dibatasi ~4 GB. | DECIDED |
| M6-D2 | **Akses = Cloudflare Tunnel + domain kantor**: `https://eora.kencomanufactur.co.id` (owner 2026-12-08). DNS domain dipindah ke Cloudflare (gratis) setelah semua record lama (website `silembur`, email MX/SPF/DKIM) disalin; PC tidak butuh IP publik atau port terbuka. | DECIDED |
| M6-D3 | **Backup = hardisk eksternal + Google Drive kantor** (owner 2026-12-08), harian. | DECIDED |
| M6-D4 | **Email = SMTP Hostinger kantor** (owner 2026-12-08), mis. `eora@kencomanufactur.co.id` — menutup D-B1-18 (provider email produksi). | DECIDED |
| M6-D5 | Jadwal & retensi backup: `pg_dump` harian 02:00 + file upload (SeaweedFS); simpan 14 harian + 8 mingguan di hardisk, 7 harian + 8 mingguan di Google Drive; file dienkripsi sebelum diunggah. | DECIDED (D-149) |
| M6-D6 | Target pemulihan pilot: **RPO 24 jam** (data paling lama hilang 1 hari), **RTO 4 jam** (restore ke PC/laptop lain). Uji restore sekali sebelum go-live dan tiap bulan. | DECIDED (D-149) |
| M6-D7 | Monitoring: cek `https://eora.kencomanufactur.co.id/api/v1/health` tiap 5 menit dari luar (jalur publik lewat web → nginx → Laravel; `/up` tidak diteruskan web) (layanan uptime gratis, mis. UptimeRobot / Healthchecks.io) → email ke owner bila mati; job backup melapor sukses ke layanan yang sama. | DECIDED (D-149) |
| M6-D8 | Image dibangun di PC itu sendiri (`git pull` + `docker compose build`) — tanpa registry/token tambahan. Repo dibaca dengan deploy key read-only. | DECIDED (D-149) |
| M6-D9 | Data residency: data **tersimpan** di PC kantor di Indonesia; backup Google Drive dienkripsi sebelum diunggah. **Data dalam perjalanan:** Cloudflare membuka (terminate) HTTPS di edge-nya dan memproses request di sana — isi request/response terlihat oleh Cloudflare dan lokasi edge bisa di luar Indonesia; tunnel hanya mengenkripsi jalur edge → PC. Ini dicatat sebagai pemrosesan pihak ketiga dan diperiksa dalam review UU PDP formal (termasuk opsi lokasi pemrosesan Cloudflare) sebelum pilot dengan data pribadi pihak luar. | DECIDED (D-149) |

## 2. Yang dikerjakan di repo (setelah approval)

1. **`compose.server.yaml`** (override untuk server): `APP_ENV=production`, `APP_DEBUG=false`, tanpa Mailpit dan database test, `restart: unless-stopped` di semua service, log rotation, `SANCTUM_STATEFUL_DOMAINS` / `SESSION_DOMAIN` / `APP_URL` untuk `eora.kencomanufactur.co.id`, mail SMTP dari `.env`, tidak ada port yang dibuka ke luar selain lewat tunnel.
2. **Service web**: `apps/web/Dockerfile.server` (Next.js build produksi, `output: standalone` lewat `EORA_NEXT_OUTPUT`), `EORA_API_ORIGIN=http://api-web:8080` — nginx (`api-web`) di depan PHP-FPM (`apps/api/Dockerfile.server`); browser hanya bicara ke satu origin (web) — API tidak diekspos langsung. *(Diimplementasikan di #119.)*
3. **Service `cloudflared`** di compose dengan token tunnel dari `.env` → meneruskan `eora.kencomanufactur.co.id` ke service web.
4. **Secret server**: `scripts/ensure-server-secrets` membuat semua password/kunci baru di PC (tidak pernah dicopy dari laptop dev); `.env` tidak masuk git.
5. **Backup & restore**: script backup (PowerShell + `docker compose exec`) → hardisk + Google Drive (enkripsi), Task Scheduler Windows 02:00; script restore + drill tertulis.
6. **Windows tetap hidup**: panduan Docker Desktop start saat login, auto-login Windows, sleep/hibernate mati, jam aktif Windows Update, `.wslconfig` 4 GB, BIOS "power on after power loss" bila ada.
7. **Panduan instalasi** `docs/runbook/M6-SERVER-WINDOWS.md` langkah demi langkah (WSL2, Docker Desktop, clone, secret, start, Cloudflare + pindah DNS dengan checklist record, SMTP, backup, monitoring, update versi, restore).
8. **Seed awal produksi**: tenant + admin pertama via `eora:tenants:…` (bukan data demo); opening balance lewat fitur D-143.

## 3. Urutan pelaksanaan

1. PR repo (butir 2.1–2.5, 2.7) → CI hijau + Codex bersih → merge atas kata owner.
2. Owner menyiapkan PC (WSL2 + Docker Desktop) mengikuti runbook; Claude membantu bila error.
3. Start EORA di PC, cek lokal `http://localhost`.
4. Cloudflare: buat akun, tambah domain, salin semua record DNS, ganti nameserver di Hostinger, verifikasi website + email kantor tetap jalan, baru aktifkan tunnel EORA.
5. SMTP: buat akun email `eora@…` di hPanel, uji kirim undangan.
6. Backup + uji restore ke laptop; monitoring aktif.
7. Owner menjalankan alur utama UAT M5 (syarat D-148) di server → baru data asli masuk.

## 4. Kriteria exit M6

1. `https://eora.kencomanufactur.co.id` terbuka dari HP di luar jaringan kantor (HTTPS valid), login berhasil.
2. Website dan email kantor tetap jalan setelah DNS pindah.
3. PC di-restart (simulasi listrik mati) → EORA kembali sendiri tanpa disentuh, ≤ 10 menit.
4. Backup harian ada di hardisk dan Google Drive (terenkripsi); restore ke mesin lain berhasil dan `eora:inventory:verify-balances` = 0 selisih.
5. Monitoring mengirim email saat EORA dimatikan dengan sengaja.
6. Undangan user dan reset password terkirim lewat SMTP Hostinger.
7. Tidak ada port database/API terbuka ke luar; `APP_DEBUG=false`; secret server berbeda dari dev.
8. Alur utama UAT M5 dijalankan owner di server (D-148).

## 5. Risiko yang diterima

- PC kantor bukan server: mati bila PC dimatikan/rusak atau internet kantor putus (mitigasi: auto-start, monitoring, backup + restore ≤ 4 jam). Untuk pemakaian luas / banyak user, pindah ke VPS dengan stack dan backup yang sama.
- Pindah DNS menyentuh website & email kantor: dikerjakan dengan checklist dan oleh orang yang memegang akses domain.
- Windows Update / restart manual: dijadwalkan di luar jam kerja.

## 6. Tidak termasuk

VPS, high availability, multi-server, CDN untuk file, SSO, logo/watermark (O-010 — menyusul begitu logo dikirim), aplikasi mobile native.

**Pilihan owner:** ☑ Setuju scope M6 · ☑ M6-D5..D9 sesuai usulan (2026-12-08)
