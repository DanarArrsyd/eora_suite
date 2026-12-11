# M7 UAT — Siap Pilot

**Untuk:** owner (M7, doc 44; A8 di tenant demo server, M7-D8). Skrip ini diisi bertahap: setiap PR M7 yang mengubah layar menambah bagiannya sendiri (doc 30 §6). **Data:** tenant sintetis "Demo Stamping", semua isinya fiktif. **Browser:** `http://localhost:3100` (lokal) atau alamat server.

Isi kolom **Hasil** dengan OK / Tidak OK + catatan singkat.

## 0. Persiapan
1. Kode terbaru dan backend (migrate otomatis):
   ```bash
   git checkout main && git pull --ff-only
   ```
   ```bash
   docker compose up -d --build --wait
   ```
2. Izin terbaru ke role tenant:
   ```bash
   docker compose run --rm --entrypoint php db-migrate artisan eora:tenants:sync
   ```
3. Akun: `ppc@demo-stamping.test` (planner), `mat@demo-stamping.test` (gudang bahan), `csa@demo-stamping.test` (approver), `sup@demo-stamping.test` (master data).

## A1–A3. Perencanaan per pemilik material (D-141, D-156, D-157; doc 39)

Bahan milik customer hanya dipakai untuk kebutuhan customer itu. Stok perusahaan dipakai bersama dan dihitung sekali. Bagian ini membuktikan MPS, MRP, rilis WO, Daily Recovery dan Generate SPK tidak pernah lagi berhenti dengan pesan *customer material in stock*.

**Persiapan data** (sekali, sebagai `sup` / `dlv` / `ppc`):
- Master Data → Customers → **OEM-A**: *Company material may top up* = **No**. TIER1-D dibiarkan apa adanya.
- COIL-SPCC-12 di-track per lot (Master Data → Items).
- Dua Sales Order Confirmed untuk BRK-A100 di P1, pengiriman Firm di minggu yang sama, 2–3 minggu lagi: **OEM-A 300 PCS** (A-77101-BK) dan **TIER1-D 200 PCS** (D-BRK-A100).
- Catat stok COIL-SPCC-12 milik Company di P1 (Inventory → Stock Overview, filter Owner = Company).

### A. Inbound milik customer (D-4)
| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 1 | Login `mat` → Materials → **Inbound Schedule** → New inbound line → P1, SUP-STEEL, COIL-SPCC-12, **Material owner = OEM-A**, qty `100`, tanggal 3 hari sebelum pengiriman → simpan. | Baris baru; kolom **Owner** = OEM-A. | |
| 2 | Ulangi dengan item OIL-PRESS dan owner OEM-A. | Ditolak: "Customer material needs a lot-tracked item. Choose Company or another item." | |
| 3 | Materials → RM Receipts → New receipt → SUP-STEEL, COIL-SPCC-12, qty `40`, **Against inbound line** = line OEM-A tadi, **Material owner = Company** → post. | Ditolak: "Choose the material owner of the inbound line." | |
| 4 | Sama, tapi Material owner **OEM-A** → post. | Posted; lot `RM-OEM-A-<DDMMYY>-…`. Inbound line: Partially received, outstanding 60. | |
| 5 | Buka inbound line itu → ganti Material owner ke Company → simpan. | Ditolak: sudah ada penerimaan, owner tetap. | |

### B. MPS per pemilik (A1, D-156)
| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 6 | Login `ppc` → PPIC → Master Production Schedule → **Calculate MPS** → P1. | MPS terhitung, tanpa pesan "customer material in stock". | |
| 7 | Buka item BRK-A100 → tabel harian. | Kolom **Customer or owner**: kebutuhan OEM-A dan TIER1-D terpisah. | |
| 8 | (Bila ada FG BRK-A100 milik OEM-A, mis. dari UAT kepemilikan M5) lihat **Stock per owner**. | Stok OEM-A hanya menutup kebutuhan OEM-A (*Own stock used*); TIER1-D tidak pernah memakainya. Safety stock hanya dari stok Company. Tanpa FG milik customer, tabel ini tidak muncul. | |
| 9 | Submit → login `csa` → Approve. | MPS **Approved**. | |

### C. MRP per pemilik (A2, D-157)
| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 10 | Login `ppc` → MPS Approved → **Run MRP**. | Halaman run baru, tanpa pesan "customer material in stock". | |
| 11 | **Planned work orders** → baris BRK-A100 di minggu itu. | Dua baris: kolom **Customer** = **OEM-A** (bagian OEM-A, karena OEM-A mengirim coil) dan **Company** (bagian TIER1-D). Jumlah keduanya = order MPS minggu itu. | |
| 12 | **Material shortages** → COIL-SPCC-12. | Baris **Customer to supply**, Customer **OEM-A**: kebutuhan coil bagian OEM-A dikurangi coil OEM-A (40 diterima + 60 inbound). Coil Company tidak dipakai untuk OEM-A. Bila coil Company kurang untuk bagian TIER1-D: baris **Company to buy** tanpa customer. | |
| 13 | Login `sup` → Customers → OEM-A → *Company material may top up* = **Yes** → `ppc` → Run MRP lagi. | Tidak ada baris *Customer to supply* lagi; kekurangan OEM-A ditutup coil Company dulu, sisanya **Company to buy**. Kembalikan OEM-A ke **No** dan Run MRP lagi. | |

### D. Rilis ke WO dengan customer produksi
| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 14 | Run MRP terbaru → centang BRK-A100 **OEM-A** dan BRK-A100 **Company** → **Release to WO** → konfirmasi. | Dua WO Draft dibuat. | |
| 15 | Buka WO bagian OEM-A. | **Production customer = OEM-A**; delivery (bila ada) milik OEM-A. WO bagian Company tanpa production customer. | |
| 16 | Run MRP lagi dari MPS yang sama → coba rilis BRK-A100 OEM-A lagi. | Kolom Work order sudah berisi WO tadi; rilis ditolak "Already released". | |
| 17 | `ppc` Ask for release kedua WO → `csa` rilis. | Kedua WO **Released**. | |
| 18 | Login `mat` → Material Issue → WO OEM-A → pilih lot COIL-SPCC-12. | Lot **OEM-A** dan lot Company tersedia. | |
| 19 | Material Issue → WO Company → pilih lot COIL-SPCC-12. | Hanya lot Company; lot OEM-A tidak muncul. | |

### E. Daily Recovery dan Generate SPK tetap jalan
| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 20 | `ppc` → PPIC → Daily Recovery Planner → tanggal pengiriman. | Baris OEM-A dan TIER1-D terhitung; tanpa pesan "customer material in stock". Detail baris OEM-A menyebut coil OEM-A di kapasitas bahan. | |
| 21 | SPK Line → **Generate SPK** untuk hari produksi itu. | SPK terbentuk; WO yang dibuat untuk OEM-A ber-production customer OEM-A; satu baris SPK tidak mencampur pemilik. | |

**Setelah A–E lolos:** owner memutuskan kapan bahan customer asli boleh diterima di server produksi (doc 37, syarat rilis). Sebelum itu, terima bahan customer hanya di tenant demo.
