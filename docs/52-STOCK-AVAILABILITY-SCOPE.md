# 52 — Stock & Availability (ketersediaan material dan FG) — lembar keputusan

**Status:** **APPROVED (D-163, 2026-12-15)** — owner: "Approve, pakai usulan"; S-1..S-14 sesuai usulan. Masuk M7 Fase B sebagai **B3**. Contoh hitung §4 tetap diperiksa owner dengan data nyata sebelum PR-1 digabung.

**Dasar:** permintaan owner 2026-12-15: persentase ketersediaan material dan finish good, global dan per customer, ditambah sisa stok RM/pcs, material di produksi, Before Check, FG, dan tabel selisih material, yang mudah dipantau di web. Aturan terkait: doc 19 (Control Tower = ruang baca; CT-1 rumus estimasi pcs; CT-7; CT-8), D-043 (kelas supply A Firm Available / B Projected / C Pending QC), D-134 (Before Check = supply sementara untuk perencanaan, bukan untuk kirim), D-141 / D-157 (netting owner-aware: material milik customer hanya untuk customer itu, stok company dibagi menurut due date paling awal), D-123 (hari kerja Senin–Sabtu), BR-DEM-10 (outstanding schedule line), D-152 (kewajiban ganti retur), BR-REC-02 (label "Material Variance", bukan "hilang", sebelum case dikonfirmasi), ADR-0016 (proyeksi bila query langsung terlalu lambat).

## 1. Kondisi sekarang

| Kebutuhan | Ada? | Di mana |
|---|---|---|
| Sisa stok per lot, lokasi, status, owner | Ada | Inventory → Stock Overview |
| Material di produksi | Ada | Inventory → Material at Production |
| Before Check / Pending QC / QC accepted / FG per part | Sebagian | Daily Recovery (dalam konteks rencana harian) |
| FG bebas vs dialokasikan | Ada | CT-7 (qty, tanpa persen) |
| Risiko kirim per schedule line | Ada | CT-8 |
| **% ketersediaan FG, global dan per customer** | **Tidak** | belum ada rumus |
| **% ketersediaan material, global dan per customer** | **Tidak** | belum ada rumus; CT-1 masih data contoh |
| Ringkasan tahap RM → produksi → Before Check → FG → terkirim | Tidak | dirancang di doc 19 (`MaterialFlowStrip`), belum live |
| Selisih material per WO (GYV/PvS/UMV) + case | Ada | dihitung saat WO ditutup; Traceability → Reconciliation Cases |
| Tabel selisih material bulanan per customer/part | Tidak | = M7 Fase B **B1** (doc 35) |
| CT-1 RM, CT-2, CT-3, CT-4, CT-5, CT-6 | Data contoh | tersembunyi dari menu (D-126) |

## 2. Usulan layar

Satu layar baru **Stock & Availability** di grup Control Tower:

```
[Plant ▾] [Horizon: 5 working days ▾] [Customer ▾] [Part ▾]                         as of 09:40 WIB

                 FG availability   Material availability   RM        At production   Before Check   QC released   FG available   FG allocated
All customers    92 %  (−1,240)    93 %  (−0.04 t)         18.2 t    1.4 t           3,100 pcs      800 pcs       14,600 pcs     9,800 pcs
Customer A       100 %             100 %                   …
Customer B       70.5 % (−1,240)   80 %  (−0.04 t)         …
No customer      —                 —                       …
```

- Klik baris customer → rincian per part (angka yang sama per part), klik part → lot (tautan ke Stock Overview, Material at Production, Pending QC, CT-8 untuk schedule line yang kurang).
- Angka dalam kg/lembar tidak pernah dicampur dengan pcs; estimasi pcs dari RM selalu diberi tanda *estimate* dan badge keyakinan (doc 19 CT-1).
- Export Excel dengan cakupan yang sama dengan layar.

## 3. Keputusan yang diminta (usulan dicetak **tebal**)

| # | Keputusan | Pilihan | Usulan |
|---|---|---|---|
| S-1 | Bentuk | (a) **satu layar Stock & Availability di Control Tower: baris global + per customer, rincian per part dan lot**; (b) persen ditempel di layar yang sudah ada | **(a)** |
| S-2 | Horizon | (a) **default 5 hari kerja (kalender plant, Senin–Sabtu, hari libur dilewati), bisa dipilih 1–30 hari kerja**; (b) angka lain | **(a)** — owner boleh mengganti default |
| S-3 | Demand yang dihitung | **outstanding schedule line/kanban yang jatuh tempo sampai akhir horizon, termasuk yang sudah lewat tanggal dan belum terkirim (BR-DEM-10), ditambah kewajiban ganti retur yang terbuka (D-152)** | **sesuai kolom ini** |
| S-4 | Rumus FG availability | (a) **Σ qty demand yang tertutup FG siap kirim ÷ Σ qty demand, dibatasi 100 % per baris; FG siap kirim = kelas A Firm Available (D-043); FG milik customer hanya untuk customer itu, FG company dibagi menurut due date paling awal lalu kode customer (sama dengan planning, D-141)**; (b) kelas A + B (QC released belum diterima) | **(a)** — persen hanya dari barang yang benar-benar bisa dikirim; QC released, Before Check dan Pending QC tampil sebagai kolom sendiri |
| S-5 | Rumus material availability | (a) **kebutuhan material = kekurangan FG di horizon setelah dikurangi FG siap kirim, QC released dan Before Check/Pending QC (supply sementara, D-134), dipecah lewat BOM ke kg/lembar; % = kebutuhan yang tertutup RM UNRESTRICTED + material di produksi ÷ kebutuhan, dengan urutan netting owner-aware yang sama dengan MRP (D-157), dihitung langsung tanpa menyimpan run MRP**; (b) dari hasil run MRP terakhir | **(a)** — satu aturan netting, selalu terbaru; (b) bergantung kapan PPC terakhir menjalankan MRP |
| S-6 | Tanpa kebutuhan | **bila kekurangan FG nol, material availability tampil "No requirement", bukan 100 %** | **sesuai kolom ini** |
| S-7 | Customer | **customer = customer demand dari schedule line; stok company dibagi seperti S-4; stok milik customer tanpa demand di horizon tampil di baris customer itu tanpa persen** | **sesuai kolom ini** |
| S-8 | Kolom qty per tahap | **RM (kg/lembar + estimasi pcs), At production (kg/lembar + estimasi pcs), Before Check/Pending QC (pcs), QC released belum diterima (pcs), FG available, FG allocated, terkirim di horizon yang sudah lewat** | **sesuai kolom ini** |
| S-8a | Dalam repair *(ditambah D-165, doc 54 W-9)* | **stok `REWORK` tampil di kolom sendiri (pcs), tidak dihitung sebagai FG atau supply** | **sesuai kolom ini** |
| S-9 | Target dan warna | (a) **target per tenant (default 100 % untuk FG dan material); badge hijau bila ≥ target, kuning bila ≥ target − 10 poin, merah di bawahnya**; (b) tanpa target | **(a)** — sama dengan doc 50 K-10 |
| S-10 | Kesegaran data | (a) **langsung dari ledger dengan `as of`; bila waktu muat p95 > 2 dtk di profil PC kantor, pindah ke proyeksi (ADR-0016) dengan badge lag**; (b) langsung proyeksi | **(a)** |
| S-11 | Tabel selisih material | **tidak di layar ini: selisih per WO tetap di Reconciliation Cases; tabel bulanan per customer/part = B1 Material Monitoring (doc 35), labelnya "Material Variance", kata "hilang" hanya untuk case yang sudah dikonfirmasi (BR-REC-02)** | **sesuai kolom ini** |
| S-12 | Layar Control Tower yang masih data contoh | (a) **slice ini menghidupkan CT-1 RM availability, CT-2 Material at Production dan CT-3 Pending QC (dibutuhkan untuk rincian); CT-4 dan CT-5 bersama Achievement (doc 50); CT-6 bersama B1**; (b) semuanya sekaligus | **(a)** |
| S-13 | Izin | **`planning.control_tower.view` + cakupan modul per kolom (kolom tanpa izin tampil terkunci, bukan nol, doc 19 §2)** | **sesuai kolom ini** |
| S-14 | Kapan | (a) **M7 Fase B sebagai B3, bersama B1–B2 (setelah Fase A)**; (b) M8 | **(a)** — nilai langsung untuk PPIC selama pilot |

## 4. Contoh hitung (diperiksa owner sebelum kode)

Horizon 5 hari kerja, part P milik demand customer B:

| | Qty |
|---|---|
| Kanban jatuh tempo (termasuk 200 pcs telat) | 4,200 pcs |
| FG siap kirim untuk B (milik B 1,000 + bagian company menurut due date 1,960) | 2,960 pcs |
| **FG availability** | 2,960 ÷ 4,200 = **70.5 %**, kurang 1,240 pcs |
| QC released belum diterima + Before Check/Pending QC | 900 pcs |
| Kekurangan yang harus diproduksi | 1,240 − 900 = 340 pcs |
| Material untuk 340 pcs lewat BOM | 0.20 t |
| Material tersedia untuk B (milik B + bagian company) | 0.16 t |
| **Material availability** | 0.16 ÷ 0.20 = **80 %** |

Angka di atas hanya ilustrasi rumus, bukan data Kenco.

## 5. Kriteria terima

1. Baris global = jumlah baris customer + "No customer" untuk setiap kolom qty; persen global dihitung dari jumlah, bukan rata-rata persen.
2. Stok milik customer tidak pernah menutup demand customer lain; stok company dihitung sekali.
3. Persen FG hanya dari kelas A; Before Check, Pending QC dan QC released tampil terpisah.
4. Material availability memakai urutan netting owner-aware yang sama dengan MRP (milik customer untuk customer itu, company menurut due date paling awal); test membandingkan urutan dan pembagian stok, bukan total, karena MRP menetting MPS yang disetujui dan sisa output WO, sedangkan layar ini menetting kekurangan FG di horizon dan menghitung material di produksi.
5. kg/lembar dan pcs tidak pernah dijumlahkan; estimasi pcs diberi badge keyakinan.
6. Rincian part dan lot cocok dengan Stock Overview, Material at Production dan CT-8 untuk data yang sama.
7. Layar memenuhi target waktu M7-D4 (p95 < 2 dtk) di profil uji beban A6.
8. Panduan PPC diperbarui.

## 6. Tidak termasuk

- Persen untuk material di luar BOM (consumable, packaging).
- Forecast yang belum menjadi schedule line.
- Prediksi hasil QC (tidak ada tingkat lolos yang diasumsikan, D-043).
