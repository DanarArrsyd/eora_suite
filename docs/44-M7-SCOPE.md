# 44 — M7 Siap Pilot — scope untuk persetujuan owner

**Status:** **APPROVED (D-151, 2026-12-09)** — owner: "Approve, pakai usulan"; M7-D1..D9 sesuai usulan. Implementasi per PR (§4). M7 menurut doc 27 M-01 / doc 11 = "fitur R1 lanjutan dan hardening (B10), iteratif".

**Dasar:** D-054 (urutan milestone), D-057 (TOTP MFA untuk role privileged di B1.1, *sebelum pilot*), D-065 (tenggat O-002/O-005/O-006/O-014 di M7, O-009 sebelum pilot, D-B1-12 sebelum kontrak pilot), D-141 + doc 39 (owner-aware planning, slice 3–5 belum dikerjakan), D-148 (UAT alur utama syarat sebelum pilot), D-149 + doc 43 (server kantor online), doc 35 (Material Monitoring bulanan).

## 1. Kenapa M7 = "siap pilot", bukan tambah fitur

EORA sudah online di `https://eora.kencomanufactur.co.id` (M6). Sebelum data asli Kenco dipakai harian, ada dua hal yang **memblokir**:

1. **MPS dan MRP berhenti begitu ada material milik customer di stok.** Material ownership (D-135) sudah aktif di server. Daily Recovery dan Generate SPK sudah owner-aware (doc 39 slice 1–2), tapi MPS dan MRP masih menolak dengan `409 OWNER_PEGGING_REQUIRED` selama ada lot milik customer (DPM, SJM, AMI, SUP) di plant. Begitu opening balance coil customer diinput, layar MPS/MRP tidak bisa dihitung.
2. **Belum ada MFA** padahal EORA sekarang bisa diakses dari internet. D-057 mewajibkan TOTP MFA untuk role privileged sebelum pilot.

Fitur R1 lain (stock count, blanket, dll.; retur masuk M7 lewat A10, D-152) tidak dibutuhkan untuk mulai pilot dan dipindah ke M8+ (§5).

## 2. Isi M7

### Fase A — wajib sebelum pilot
| # | Pekerjaan | Isi | Dasar |
|---|---|---|---|
| A1 | **MPS owner-aware** | doc 39 slice 3: breakdown per owner (D-6 a), netting per owner, kolom snapshot; gate 409 dicabut untuk MPS | D-141 (sudah disetujui) |
| A2 | **MRP + release WO owner-aware** | doc 39 slice 4: netting per owner, "customer to supply / company to buy", owner di inbound line (D-4 a), production customer di WO hasil release; gate 409 dicabut | D-141 |
| A3 | **Docs + UAT owner-aware planning** | doc 39 slice 5: BR doc 15, panduan role (Indonesia), skrip UAT | D-141 |
| A4 | **TOTP MFA** | aplikasi authenticator (Google Authenticator / Microsoft Authenticator), wajib untuk role privileged (M7-D2), recovery code, reset MFA oleh admin lain dengan audit; **step-up saat approve**: setiap aksi yang memakai izin `*.approve` (semua izin approve sensitif menurut doc 18 §3, mis. stock adjustment, reversal, opening balance, MPS, rilis WO, buka ulang periode, approval master data, penutupan case) dan reset MFA meminta kode TOTP lagi bila verifikasi terakhir di sesi itu lebih dari 15 menit lalu — menutup gap SoD-02 dari D-100; reset password tidak menghapus MFA (doc 25 §2.3 butir 4). *Progress:* PR-1 login, daftar, recovery code, reset (`feat/mfa-1`, 2026-12-13; D-158, doc 25 §2.11); PR-2 kode ulang saat approve dan atur akses, pemberitahuan saat kode terkunci (`feat/mfa-2`, 2026-12-14) | D-057, D-158 |
| A5 | **Security review** | `laravel-security-checklist` pada permukaan publik: login/session/CSRF, rate limit, upload (import Excel, logo), export, header HTTP, cookie `Secure`, error tanpa detail; temuan P0/P1 diperbaiki. *Progress:* review selesai 2026-12-14 tanpa temuan Critical/High (doc 47, D-159); PR-1 permukaan publik (#148), PR-2 batas import, export dan request, rotasi log, `/health/ready` ditutup (`chore/hardening-2`) | B10, AGENTS.md |
| A6 | **Uji beban ringan** | k6 subset W-01..W-11 (login, daftar, posting, hitung MPS/Daily Recovery) di Mac dengan batas RAM seperti PC kantor (WSL 4 GB) — **tidak** dijalankan ke server operasional. *Progress:* lulus 2026-12-15 (doc 48): 15 user, daftar p95 84 ms, posting p95 104 ms; 30 user juga lulus (`chore/load-test`) | B10, doc 20 |
| A7 | **Sisa M6** | uji restore (§9) + perbaikan runbook (tunnel/SMTP dimatikan di mesin uji), uji listrik mati (§10), hardisk eksternal, runbook §12 diperbaiki (UAT di tenant demo, bukan tenant `kenco`) | doc 43 §4 |
| A8 | **UAT alur utama** | owner menjalankan SO → WO → SPK → run → posting → QC → FG → delivery sekali di tenant demo server | D-148 |
| A9 | **Uji aksesibilitas (O-021)** | satu pass terdokumentasi sebelum pilot: NVDA dan VoiceOver, HP/tablet sentuh sungguhan, Windows High Contrast, zoom 200 % dan 400 %; perbaikan masuk ke komponen bersama | O-021, doc 30 §6 |
| A10 | **Retur & tukar guling** | retur dari customer ke QC HOLD + kewajiban ganti sebagai demand + shipment Replacement; retur material cacat ke pengirim (MAT minta, INV setuju) — doc 45 | D-152 |
| A11 | **PWA minimal (bisa diinstal)** | manifest (nama, ikon EORA — bukan logo tenant, warna Corporate Blue, tampil tanpa address bar) + service worker sederhana: bisa "Add to Home Screen" / "Install app", halaman "Tidak ada koneksi" saat offline; service worker network-only untuk `/api/*` dan navigasi, cache hanya aset statis berversi + halaman offline, cache versi lama dihapus saat activate; saat logout cache dibersihkan dan hanya halaman offline yang disimpan lagi; **tanpa** data offline, posting offline, push atau scan. *Progress:* kode selesai (`feat/pwa-install`, 2026-12-13); uji install di perangkat sungguhan lewat M7-UAT §A11 | D-153 |
| A12 | **UI ringkas** | tabel satu baris, default Compact, teks minimal, palet tombol menurut akibat, layout card tetap — doc 46 U-1..U-11, frontend saja, sebelum UAT A8 | D-154 |
| A13 | **Compact saja** | hapus pilihan Comfortable/Compact; semua tabel Compact, termasuk grid isian; frontend saja | D-160 |
| A14 | **Dua bahasa (EN/ID) per user** | pilihan bahasa di profil user, default per tenant; kamus bertipe tanpa dependency baru; format angka/tanggal/satuan tetap; tahap 1 (shell, navigasi, login/MFA, pesan API, layar OPR/QCI/MAT/FGW/DLV + PWA) sebelum UAT A8, tahap 2 layar kantor; scope + migrasi disetujui sebelum kode | D-161 |
| A15 | **Produksi tanpa WO** | PRL/OPR melaporkan hasil produksi tanpa WO; sistem membuat WO *Unplanned* dan memposting run biasa; BOM wajib; alih lot antar-WO di work center; review PPC/PRL lain ≤ 2 hari kerja; tidak jadi supply MPS — doc 49 | D-162 |
| A16 | **Part RH/LH proses pertama bersama** | paired output untuk input coil (pcs per sisi per stroke), output paired boleh finished bila satu operasi, MRP/SPK/posting per sisi, import kolom pasangan + item semi-finished `<ID PART>-<TAHAP>`; ubah lewat revisi routing — doc 53 | D-164 |
| A17 | **Rework Order (repair)** | role Repair (RPR), area repair, Rework Order: Good → Pending QC / Reject; HOLD → Rework (juga barang retur); tarik FG dari gudang ke repair (QCI ajukan, QCS setuju); stok dalam repair tampil terpisah — doc 54 | D-165 |
| A18 | **Aksi massal** | pilih semua + Ajukan / Setujui / Kembalikan / Release / Batalkan di daftar berstatus; server cek per baris; hasil per baris — doc 55 | D-166 |
| A19 | **Mode operator tunggal** | saklar per tenant (default mati): Supervisor menyetujui buatannya sendiri di semua kelompok, ditandai "disetujui sendiri"; role lain tetap butuh orang kedua; SoD-06 tetap — doc 55 | D-167 |
| A20 | **Tenant bersih untuk data asli** | tenant baru via provision, tenant lama jadi LATIHAN (perintah ganti nama), import master data ke tenant baru, akses latihan dicabut saat go-live — doc 55 | D-168 |
| A21 | **Alur ringkas** | 8 menu harian, Stok Part satu baris per part, tabel Kanban, kirim sekali posting, QC OK langsung FG; menu lain di grup Lanjutan — doc 57 | D-171 |
| A22 | **Part dengan beberapa proses** | hasil tiap proses menjadi stok setengah jadi otomatis dalam satu WO; sisa bisa disimpan dan dipakai lagi; *Count point* = NO untuk proses yang langsung lanjut; rencana sheet dibulatkan ke lembar utuh; selisih hitung dicatat dengan penyebabnya — doc 58. **Kode selesai (PR-1 sampai PR-4)**; UAT §A22 di PC kantor menyusul | D-173 |

### Fase B — nilai untuk PPIC (setelah Fase A, bagian dari exit M7 — M7-D9 a)
| # | Pekerjaan | Isi | Dasar |
|---|---|---|---|
| B1 | **Material Monitoring bulanan** | tabel PPIC yang dipilih: Customer · Part Name · Part No. · Spec Material · IN RM · OUT ke Produksi · Terpakai · Good · NG · Miss, detail lot/event yang bisa dibuka, filter owner/customer/bulan; Export Excel | doc 35 |
| B2 | **Asal NG** | NG produksi, NG trial/line dan NG QC final tercatat terpisah tanpa dobel hitung; NG QC final mengurangi Good, bukan menambah konsumsi | doc 35, handoff |
| B3 | **Stock & Availability** | satu layar Control Tower: % ketersediaan FG dan material global + per customer, qty per tahap, rincian part/lot; CT-1, CT-2, CT-3 jadi data asli — doc 52 | D-163 |

B1–B2 butuh lembar keputusan sendiri (siapa input NG trial, definisi Miss per cohort) sebelum kode — dibuat setelah Fase A selesai. B3 sudah diputuskan (doc 52, D-163).

## 3. Keputusan yang dibutuhkan

| ID | Pertanyaan | Opsi | Usulan |
|---|---|---|---|
| M7-D1 | Tema M7 | (a) siap pilot dulu (§2), fitur R1 lain M8+; (b) kejar fitur R1 sisa dulu | **(a)** — dua blocker di §1 menghentikan pemakaian harian; fitur lain tidak |
| M7-D2 | Siapa wajib MFA | (a) role privileged: admin tenant, CSA, dan semua role yang punya izin approve (adjustment, reversal, MPS, opening balance, case); lainnya opsional; (b) semua user; (c) hanya admin | **(a)** — sesuai D-057; operator lantai tidak dibebani |
| M7-D3 | Kalau HP authenticator hilang | (a) 10 recovery code sekali pakai + reset oleh admin lain (tidak bisa reset diri sendiri), tercatat di audit; (b) hanya reset admin | **(a)** |
| M7-D4 | Target uji beban | (a) 15 user aktif bersamaan, respons layar daftar < 2 dtk p95, posting < 3 dtk p95 di profil 4 GB; (b) angka lain dari owner | **(a)** — perkiraan pemakaian pilot Kenco |
| M7-D5 | O-009 untuk pilot | data awal = import master + opening balance (sudah ada); label barcode/QR → M8; perangkat = Chrome di PC Windows + Chrome Android; offline = tidak ada (online saja) | **seperti di kolom opsi** |
| M7-D6 | D-B1-12 retensi audit | (a) simpan semua audit selama pilot, tanpa hapus otomatis; aturan retensi ditetapkan sebelum EORA dipakai tenant lain; (b) tetapkan masa simpan sekarang | **(a)** — pilot internal Kenco |
| M7-D7 | Tenggat O-002 (salvage/toleransi per proses), O-005 sisa (multi-plant, subcontract, consignment; retur masuk M7 lewat A10, D-152), O-006 (stock count), O-014 sisa (Data Correction Center, handling unit) | (a) diputuskan di M8; (b) diputuskan sekarang | **(a)** — tidak dibutuhkan untuk mulai pilot; step-up MFA (bagian O-014) tertutup oleh A4 |
| M7-D8 | Tempat UAT A8 | (a) tenant demo terpisah di server (data fiktif, tidak masuk ledger `kenco`), dinonaktifkan setelah UAT; (b) di Mac | **(a)** — sekaligus menguji server sungguhan |
| M7-D9 | Fase B | (a) masuk M7 setelah Fase A, dengan lembar keputusan sendiri; (b) pindah ke M8 | **(a)** |

## 4. Urutan PR dan kriteria exit

Urutan: A1 → A2 → A3 (satu cabang `feat/owner-planning-2..3`, PR per slice) · A10 setelah A2 (`feat/returns`, doc 45 §5) · A11 (`feat/pwa-install`) · A12 sebelum UAT A8 (komponen bersama dulu, lalu per modul, doc 46 §4) · A13 (`feat/ui-compact-only`) lalu A14 tahap 1 sebelum UAT A8 · A15 (`feat/unplanned-output`, 2 PR, doc 49 §7) sebelum UAT A8 · A16 (doc 53) sebelum import Routing/BOM ke produksi · A17 (doc 54) sebelum UAT A8 · A19 → A18 → A20 (doc 55 §3) sebelum A16, A20 sebelum import ke produksi · A4 (`feat/mfa`) · A5 + A6 (`chore/hardening`) · A7/A8 dikerjakan owner + Claude di server · A9 sebelum pilot (owner + Claude, perangkat sungguhan) · B1/B2 setelah keputusan Fase B · B3 sudah diputuskan (D-163), dikerjakan setelah Fase A. Setiap PR: migration + rollback, tes RLS sebagai runtime role, OpenAPI tanpa drift, e2e mock + stack, CI hijau + Codex bersih, merge atas kata owner.

**Exit M7:**
1. Plant dengan lot milik customer bisa menghitung MPS dan MRP; stok customer hanya menutup demand customer itu, stok company dihitung sekali (doc 39 §7; tes: dua customer berebut stok company, stok customer dikecualikan, retry bersamaan).
2. Tidak ada endpoint yang masih mengembalikan `OWNER_PEGGING_REQUIRED`.
3. Role privileged tidak bisa login tanpa kode TOTP; setiap aksi dengan izin `*.approve` dan reset MFA meminta kode TOTP lagi setelah 15 menit (tes: sesi lama ditolak sampai kode dimasukkan); recovery code dan reset oleh admin lain teruji; audit mencatatnya.
4. Security review: tidak ada temuan P0/P1 terbuka.
5. Uji beban memenuhi M7-D4 atau hasilnya dicatat dengan tindakan.
6. Restore ke mesin lain berhasil (`0 with differences`), uji listrik mati ≤ 10 menit (exit M6 butir 3–4).
7. Owner menjalankan UAT alur utama dan UAT owner-aware planning di tenant demo server.
8. Uji aksesibilitas O-021 terdokumentasi (A9), tanpa temuan yang memblokir pemakaian.
9. Retur & tukar guling memenuhi doc 45 §5 kriteria 1–8 (A10, D-152).
10. EORA bisa diinstal dari Chrome desktop dan Chrome Android, terbuka tanpa address bar, menampilkan halaman "Tidak ada koneksi" saat offline, dan tidak menyimpan data bisnis di perangkat (A11, D-153).
11. UI memenuhi doc 46 §5 kriteria 1–6 (A12, D-154).
12. Tidak ada pilihan density; semua tabel Compact 34 px (A13, D-160).
13. User lapangan bisa memakai layar tahap 1 dalam bahasa Indonesia; tidak ada key yang hilang di salah satu bahasa; format angka sama di kedua bahasa (A14, D-161).
14. Hasil produksi tanpa WO bisa dilaporkan dan direview sesuai doc 49 §5 kriteria 1–8 (A15, D-162).
15. Stock & Availability memenuhi doc 52 §5 kriteria 1–8 (B3, D-163).
16. Part RH/LH dengan proses pertama bersama memenuhi doc 53 §4 kriteria 1–7 (A16, D-164).
17. Rework Order memenuhi doc 54 §5 kriteria 1–8 (A17, D-165).
18. Aksi massal, mode operator tunggal dan tenant bersih memenuhi doc 55 §5 kriteria 1–8 (A18–A20, D-166..D-168).
19. Fase B selesai setelah lembar keputusannya disetujui: Material Monitoring bulanan cocok dengan contoh perhitungan doc 35 §Acceptance 4–7.
20. Alur ringkas memenuhi doc 57 §10 kriteria 1–10 (A21, D-171), sebelum UAT A8.
21. Part dengan beberapa proses memenuhi doc 58 §6 kriteria 1–11 (A22, D-173), sebelum data asli masuk (A20).

## 5. Tidak termasuk (M8+)

Stock count / blind count (O-006), transfer antar plant (retur customer dan retur ke pengirim masuk M7 lewat A10, D-152), subcontract, consignment (O-005), penjualan salvage (O-002), Data Correction Center, handling unit/polybox, blanket order + import jadwal kirim (D-039), lampiran file sebagai bukti case, rantai case penuh doc 16 §7, `PHYSICAL_DISCREPANCY_CONFIRMED`, PDF surat jalan, finance export (D-089), reason code per tenant, master timbangan, toleransi per operasi, Web Push / realtime, label barcode/QR, PWA offline dan scan (PWA yang bisa diinstal masuk M7 lewat A11, D-153).

**Pilihan owner:** ☑ Setuju scope M7 · ☑ M7-D1..D9 sesuai usulan (2026-12-09)
