# 51 — Daftar kerja berikutnya (per 2026-12-31)

Daftar ini mengumpulkan pekerjaan yang belum selesai dan yang direncanakan. Sumber keputusan tetap `docs/13-DECISION-REGISTER.md` dan dokumen scope tiap item; daftar ini hanya urutan kerja. Perbarui saat item selesai (isi PR dan commit merge).

Tanda: ☐ belum · ◐ sedang jalan · ☑ selesai.

## 1. Sedang jalan

| | Item | Posisi | Langkah berikutnya |
|---|---|---|---|
| ◐ | Data master untuk produksi | `docs/import-prod/` (lokal, tidak di-commit): 13 file + 00 BACA DULU; uji lokal 0 error; tanggal efektif 2026-12-21 sudah lewat | owner: kode customer di 02, plant P1, *Inspection required* 200 part jadi (sekarang kosong = lewat QC), pola RH/LH, ID pasangan, pcs per sisi per cycle, satu step key yang dobel. Lalu file dibuat ulang dengan step key, *Count point* dan tanggal baru |

## 2. M7 Fase A — sisa sebelum pilot (doc 44)

| | # | Item | Isi singkat | Butuh |
|---|---|---|---|---|
| ☑ | A15 | Produksi tanpa WO (doc 49, D-162) | PR-1 backend #153; PR-2 #174: form desktop/PWA, daftar review + temuan lewat batas di Control Tower, notifikasi, panduan, UAT | owner: "Gas PR-2"; konfirmasi kasus nyata U-6; V-5 (doc 59, pilihan A, D-177): kode selesai 2027-01-01, PR dari `feat/v5-unplanned-multi-line`, belum di-merge |
| ◐ | A16 | Part RH/LH dengan proses pertama bersama (doc 53, D-164) | #166, #167, #169, cetak SPK #170 | kode selesai; sisa UAT M7 §A16 |
| ☑ | A17 | Rework Order: repair sebelum final QC (doc 54, D-165 approved) — PR-1 backend #171, PR-2 `FG_RECALL` dan "dalam repair" #172, PR-3 layar, panduan dan UAT | lot `REWORK` dari produksi, final QC dan barang retur → Rework Order → Good ke Pending QC / Reject; role Repair; HOLD → Rework; tarik FG dari gudang ke repair | owner: "Gas A17"; sebelum UAT A8 |
| ☑ | A19 | Mode operator tunggal (doc 55, D-167 approved) | saklar per tenant: Supervisor menyetujui buatannya sendiri, ditandai "disetujui sendiri"; role lain tetap orang kedua | PR-1 backend merged #162; PR-2 layar saklar, Submit and approve, Self-Approvals, panduan + UAT (`feat/a19-operator-mode-ui`) |
| ☑ | A18 | Aksi massal (doc 55, D-166 approved) | pilih semua + Ajukan / Setujui / Kembalikan / Release / Batalkan; hasil per baris | PR-1 (`feat/a18-bulk-actions`): BOMs, Routings, Net weights, Work Orders; kotak persetujuan campuran, import, planned order dan permintaan inventory menyusul |
| ◐ | A20 | Tenant bersih untuk data asli Kenco (doc 55, D-168 approved) | provision tenant baru, ganti nama tenant lama jadi LATIHAN, import `docs/import-prod/` | `eora:tenant:rename` + runbook §13 (`feat/a20-clean-tenant`); dijalankan owner di PC kantor; owner: perbaiki kode 02 Customers dulu |
| ◐ | A14 | Dua bahasa EN/ID (doc 56, D-161, D-170) | tahap 1 selesai: #175 sampai #179 (login, menu, pesan API, layar lapangan, panduan) | UAT §A14; tahap 2 (layar kantor: SPK Line, Routing, Daily Recovery, Calendars, Reconciliation Cases) butuh rencana dan approval |
| ☑ | A21 | Alur ringkas (doc 57, D-171) | #180, #183 sampai #187; satu run per baris SPK #188 (D-172); perbaikan UAT #189 | temuan T-3 menunggu keputusan owner |
| ◐ | A22 | Part dengan beberapa proses (doc 58, D-173, D-174) | kode selesai: #190 sampai #193; `EORA_PROCESS_STAGES` menyala | inti §A22 lolos di PC kantor (2026-12-28, 2026-12-31); PR kecil melepas sakelar menunggu owner |
| ☐ | A7 | Sisa M6 | uji restore ke mesin lain (§9), uji listrik mati (§10), hardisk eksternal untuk backup, runbook §12 | owner di PC kantor |
| ◐ | A8 | UAT alur utama | §A21 dan sebagian besar §A22 sudah dicoba Claude di demo Mac, dan alur utamanya di PC kantor (2026-12-28); hasil per langkah di `docs/uat/M7-UAT.md` | V-6 sampai V-8 selesai dan lolos di PC kantor (2026-12-31); HP asli belum. Kecil, belum dikerjakan: halaman SPK masih menampilkan *Start run* untuk WO yang sudah ditutup (server menolaknya). Data demo ditolak di server produksi: pakai Import dari `docs/uat/samples` |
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
| ☑ | Update PC kantor ke `main` terbaru | #195 (`c8b0d7fa`) sejak 2026-12-30; ulangi setelah merge berikutnya (runbook §11) |

## 7. Tugas owner

- UAT §A1 sampai §A4, §A10 dan §A11 di PC kantor belum tercatat; butuh akun selain Supervisor.
- Putuskan T-3: kanban yang diturunkan ikut turun lagi bila surat jalannya di-reversal.
- Cocokkan semua record DNS hPanel (MX, TXT) dengan Cloudflare.
- Konfirmasi kasus nyata produksi tanpa WO (doc 49 U-6).
- Jawab doc 50 K-1..K-12 saat siap merencanakan M8.
- Periksa contoh hitung doc 52 §4 dengan data nyata.
