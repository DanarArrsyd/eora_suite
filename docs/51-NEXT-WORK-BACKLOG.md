# 51 — Daftar kerja berikutnya (per 2026-12-16)

Daftar ini mengumpulkan pekerjaan yang belum selesai dan yang direncanakan. Sumber keputusan tetap `docs/13-DECISION-REGISTER.md` dan dokumen scope tiap item; daftar ini hanya urutan kerja. Perbarui saat item selesai (isi PR dan commit merge).

Tanda: ☐ belum · ◐ sedang jalan · ☑ selesai.

## 1. Sedang jalan

| | Item | Posisi | Langkah berikutnya |
|---|---|---|---|
| ◐ | Data master untuk produksi | `docs/import-prod/` (lokal, tidak di-commit): 13 file + 00 BACA DULU dari `List Part_ID Part (rapi) 3.xlsx`; uji lokal 0 error | owner: kode customer di 02, kode plant prod, tanggal efektif, 36 part dilewati, pola RH/LH 18 usulan |

## 2. M7 Fase A — sisa sebelum pilot (doc 44)

| | # | Item | Isi singkat | Butuh |
|---|---|---|---|---|
| ☑ | A15 | Produksi tanpa WO (doc 49, D-162) | PR-1 backend #153; PR-2 #174: form desktop/PWA, daftar review + temuan lewat batas di Control Tower, notifikasi, panduan, UAT | owner: "Gas PR-2"; konfirmasi kasus nyata U-6 |
| ◐ | A16 | Part RH/LH dengan proses pertama bersama (doc 53, D-164 approved) — PR-1 coil #166, PR-2 pasangan finished #167, PR-3 import, label dan SPK dua output (doc 53 §4a); sisa UAT M7 §A16 | paired untuk input coil, output paired finished, SPK satu baris, import kolom pasangan + item semi-finished `<ID PART>-<TAHAP>` | owner: "Gas A16"; owner isi kolom pola RH/LH di Excel; sebelum import Routing/BOM ke produksi |
| ☑ | A17 | Rework Order: repair sebelum final QC (doc 54, D-165 approved) — PR-1 backend #171, PR-2 `FG_RECALL` dan "dalam repair" #172, PR-3 layar, panduan dan UAT | lot `REWORK` dari produksi, final QC dan barang retur → Rework Order → Good ke Pending QC / Reject; role Repair; HOLD → Rework; tarik FG dari gudang ke repair | owner: "Gas A17"; sebelum UAT A8 |
| ☑ | A19 | Mode operator tunggal (doc 55, D-167 approved) | saklar per tenant: Supervisor menyetujui buatannya sendiri, ditandai "disetujui sendiri"; role lain tetap orang kedua | PR-1 backend merged #162; PR-2 layar saklar, Submit and approve, Self-Approvals, panduan + UAT (`feat/a19-operator-mode-ui`) |
| ☑ | A18 | Aksi massal (doc 55, D-166 approved) | pilih semua + Ajukan / Setujui / Kembalikan / Release / Batalkan; hasil per baris | PR-1 (`feat/a18-bulk-actions`): BOMs, Routings, Net weights, Work Orders; kotak persetujuan campuran, import, planned order dan permintaan inventory menyusul |
| ◐ | A20 | Tenant bersih untuk data asli Kenco (doc 55, D-168 approved) | provision tenant baru, ganti nama tenant lama jadi LATIHAN, import `docs/import-prod/` | `eora:tenant:rename` + runbook §13 (`feat/a20-clean-tenant`); dijalankan owner di PC kantor; owner: perbaiki kode 02 Customers dulu |
| ◐ | A14 | Dua bahasa EN/ID (D-161) | rencana dulu: inventaris teks per layar tahap 1, glosarium Indonesia, satu migrasi (bahasa user, default tenant); lalu tahap 1 (shell, navigasi, login/MFA, pesan API, layar OPR/QCI/MAT/FGW/DLV + PWA), tahap 2 (layar kantor) | rencana disetujui (D-170); PR-1 merged #175; PR-2 merged #176; PR-3 merged #177; PR-4 merged #178; PR-5 merged #179: tahap 1 selesai di kode, UAT §A14 oleh owner; tahap 2 butuh rencana sendiri |
| ◐ | A21 | Alur ringkas (doc 57, D-171 approved): 8 menu harian, Stok Part, Kanban, Kirim, QC OK langsung FG | 6 PR (doc 57 §9) | PR-1 merged #180; PR-2 (menu harian dan Lanjutan) merged #183; PR-3 (Kanban) merged #184; PR-4 (Kirim) merged #185; PR-5 (Produksi, Material Masuk) merged #186; PR-6 (QC OK langsung FG) merged #187: selesai di kode, UAT 170–218 oleh owner |
| ☐ | A7 | Sisa M6 | uji restore ke mesin lain (§9), uji listrik mati (§10), hardisk eksternal untuk backup, runbook §12 | owner di PC kantor |
| ☐ | A8 | UAT alur utama | SO → WO → SPK → run → posting → QC → FG → delivery di tenant demo server; sebaiknya setelah A13–A15 | owner |
| ☐ | A9 | Uji aksesibilitas (O-021) | NVDA, VoiceOver, HP/tablet sungguhan, High Contrast, zoom 200/400 % | owner + Claude, perangkat sungguhan |

Sudah selesai di M7: A1–A6, A10, A11, A12, A13 (#151, main `c8cdd95`) (lihat doc 44 dan register). Dokumen D-162/D-163 dan doc 49–52: #152, main `2ac1d26`.

## 3. M7 Fase B — nilai untuk PPIC (doc 44 §2)

| | # | Item | Butuh |
|---|---|---|---|
| ☐ | B0 | Lembar keputusan Fase B (siapa input NG trial, definisi Miss per cohort) | dibuat setelah Fase A |
| ☐ | B1 | Material Monitoring bulanan (doc 35) | approval B0 |
| ☐ | B2 | Asal NG: NG produksi, NG trial/line, NG QC final terpisah tanpa dobel hitung | approval B0 |
| ☐ | B3 | Stock & Availability (doc 52, D-163 approved): % ketersediaan FG dan material global + per customer, qty per tahap, CT-1/CT-2/CT-3 jadi data asli | setelah Fase A; owner cek contoh hitung §4 dengan data nyata |

## 4. Kandidat M8 (butuh approval milestone M8)

| | Item | Catatan |
|---|---|---|
| ☐ | **Achievement Delivery + Production** (doc 50), di grup Control Tower; CT-4 dan CT-5 jadi data asli | keputusan K-1..K-12 dulu |
| ☐ | **SPK Quality Final Inspection** (doc 50 §4) | lembar keputusan sendiri: sumber Before Check, rencana produksi, kanban; lalu tab Achievement Quality |
| ☐ | Stock count / blind count (O-006) | tenggat keputusan dari M7-D7 |
| ☐ | Multi-plant transfer, subcontract, consignment (O-005 sisa) | idem |
| ☐ | Penjualan salvage, toleransi per proses (O-002 sisa) | idem |
| ☐ | Data Correction Center, handling unit/polybox (O-014 sisa) | idem |
| ☐ | Blanket order + import jadwal kirim (D-039) | — |
| ☐ | Lampiran bukti case, rantai case penuh (doc 16 §7), `PHYSICAL_DISCREPANCY_CONFIRMED` | — |
| ☐ | PDF surat jalan, finance export (D-089), reason code per tenant, master timbangan | — |
| ☐ | Label barcode/QR, scan di PWA, PWA offline; Web Push / realtime | O-009 |
| ☐ | Aturan retensi audit sebelum tenant kedua (M7-D6) | — |

## 5. Keputusan yang masih terbuka

- O-021 aksesibilitas: tetap OPEN sampai A9.
- O-002, O-005, O-006, O-014 (sisa): tenggat ke M8 (M7-D7).
- O-001 data konversi aktual per part pilot: diisi owner per item.
- Doc 50 K-1..K-12 (Achievement).

## 6. Perawatan dan risiko

| | Item | Catatan |
|---|---|---|
| ☑ | Database stack validasi lokal (`eora_m2s2`) gagal migrate di `2026_12_08_006200` | dibangun ulang 2026-12-16; dipakai untuk uji import data master (0 error) |
| ☐ | Stack `eora` milik owner di Mac: worker terus restart, API mati | dicek bersama owner; tidak disentuh tanpa izin |
| ☐ | Pilihan item yang memuat semua item sekaligus (filter Stock Overview, ledger, form BOM) akan lambat bila item sudah ribuan | dari review A21 PR-1; pindah ke pencarian server (`searchOptions`); belum perlu untuk ± 370 item Kenco |
| ☐ | `gitleaks` tidak terpasang; scan secret sebelum push masih regex | pemasangan alat = dependency baru, butuh izin owner |
| ☐ | `composer.json` mengabaikan advisory PKSA-4hy6 / PKSA-8qx3 (rentang Packagist salah) | hapus begitu Packagist memperbaikinya |
| ◐ | Update PC kantor ke `main` terbaru | PC di `a3f9544` (2026-12-16); update lagi untuk fix pgbouncer #156 (tanpa migrasi) |

## 7. Tugas owner

- UAT di tenant demo: M7-UAT §A1–A4, §A10, §A11, lalu A8.
- Cocokkan semua record DNS hPanel (MX, TXT) dengan Cloudflare.
- Konfirmasi kasus nyata produksi tanpa WO (doc 49 U-6).
- Jawab doc 50 K-1..K-12 saat siap merencanakan M8.
- Periksa contoh hitung doc 52 §4 dengan data nyata.
