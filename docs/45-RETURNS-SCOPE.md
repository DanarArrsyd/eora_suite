# 45 — Retur & Tukar Guling — scope untuk persetujuan owner

**Status:** **APPROVED (D-152, 2026-12-09)** — owner: "Approve, pakai usulan"; R-1..R-10 sesuai usulan (R-9, R-10 setelah review). Masuk M7 Fase A sebagai **A10**, dikerjakan setelah A1–A2 (mengubah D-151 untuk bagian retur dari O-005).

**Dasar:** owner 2026-12-09 (dua kejadian lapangan di §1), O-005 (retur), D-135 (owner lot tidak berubah), D-062 (material masuk BLOCKED + release manual), D-116 (shipment), BR-DEM-09 (shipment dialokasikan ke schedule line), D-034 (satu identitas demand, tidak dobel hitung), D-024 (selisih bukan otomatis hilang), doc 04 posting matrix.

## 1. Kejadian di lapangan

1. **Retur dari customer + tukar guling.** Kanban part A 10 pcs sudah dikirim. Di customer ditemukan 5 pcs karat. Kelima pcs itu dikembalikan, lalu Delivery mengirim **5 pcs pengganti dari part yang sama** tanpa kanban / schedule baru.
2. **Material cacat dikembalikan ke pengirim.** Material A dari customer datang 10 sheet dan sudah diterima di Inventory. Saat akan diproduksi ternyata **cacat** (penyok, karat, spec tidak sesuai), lalu dikembalikan ke customer. Penggantinya datang belakangan.

## 2. Kondisi EORA sekarang

| Kebutuhan | Ada? | Catatan |
|---|---|---|
| Barang dari customer masuk kembali ke pabrik | **Tidak** | belum ada dokumen dari `V_CUSTOMER` ke dalam pabrik |
| Kirim barang tanpa schedule line | **Tidak** | shipment wajib dialokasikan ke schedule line (BR-DEM-09) |
| Material keluar kembali ke pengirim | **Tidak** | `RM_RECEIPT` hanya masuk; reversal untuk salah input, bukan retur fisik |
| Material dari produksi kembali ke gudang | Ada | `MAT_RETURN` (doc 04 #6) |
| Material ditahan sebelum dipakai | Ada | masuk `BLOCKED` + release manual (D-062) |
| QC memutus barang Pending QC → lolos / hold / rework / reject; dari HOLD hanya reject, atau release lewat persetujuan QCS | Ada | `QC_DISPOSITION` (doc 04 #9, D-113) |
| WO pengganti NG | Ada | alasan WO `NG_REPLACEMENT` |

Tanpa fitur ini user akan memakai stock adjustment untuk barang retur. Ledger jadi tidak bisa ditelusuri (lot asal, customer, alasan hilang), jadi fitur ini perlu ada sebelum pilot.

## 3. Usulan alur

### 3.1 Retur dari customer (`CUSTOMER_RETURN`, nomor `CRT-<plant>-<tahun>-NNNN`)
- Dibuat oleh **DLV atau FGW** saat barang datang. Isinya: customer, **surat jalan asal** (`SHP-…`), item, **lot** (item tanpa lot: per baris shipment), qty, alasan (kode + catatan, mis. `RUST` "karat"), nomor dokumen customer (opsional).
- Qty retur per lot (atau per baris shipment untuk item tanpa lot) tidak boleh melebihi qty di shipment tersebut dikurangi retur sebelumnya.
- Ledger: `V_CUSTOMER` → `QC_AREA` / **HOLD**, lot tetap sama (owner tetap, D-135), movement code baru `RETURN_FROM_CUSTOMER`. Barang retur **bukan** stok FG yang bisa dikirim.
- **Qty terkirim di schedule line tidak berubah** (kanban 10 tetap Fulfilled). Retur membuka **kewajiban ganti** (§3.2), bukan membuka kembali kanban.
- Trace: dari lot retur langsung terlihat run, WO, coil dan tanggal produksinya (sudah ada).

### 3.2 Kewajiban tukar guling (replacement obligation)
- Satu retur = satu kewajiban: *ganti 5 pcs part A ke customer X*, status Open → Partially replaced → Replaced, atau **Cancelled** bila customer tidak minta ganti (misal diganti nota kredit di luar EORA).
- Tanggal butuh: diisi DLV/PPC saat retur (default hari ini).
- Kewajiban terbuka = **demand FIRM** untuk MPS, Daily Recovery dan Generate SPK, dengan identitas demand sendiri bertipe `REPLACEMENT`, terhubung ke CRT dan ke SO line / schedule line asalnya; tidak pernah dihitung sebagai outstanding schedule line (BR-DEM-07), jadi tidak dobel. **Mengubah** BR-DEM-07, BR-DEM-12 dan D-034 / BR-DEM-05 (identitas demand kedua, khusus tukar guling). Bila stok FG kurang, PPC membuat WO dengan alasan `NG_REPLACEMENT` yang sudah ada.

### 3.3 Pengiriman tukar guling
- Shipment biasa (`SHP-…`) dengan **jenis Replacement**: dialokasikan ke kewajiban ganti, bukan ke schedule line — **mengubah** BR-DEM-09 dan BR-FG-03 (shipment Replacement tidak memakai schedule line) (allocation demand type baru `REPLACEMENT`). Ledger sama dengan shipment biasa: `STAGING` → `V_CUSTOMER`, movement `SHIP_REPLACEMENT`.
- Barang pengganti boleh dari lot FG mana pun yang Unrestricted dan boleh untuk customer itu (aturan owner D-135 berlaku).
- Qty tidak boleh melebihi sisa kewajiban.

### 3.4 Nasib barang retur
- QC memutus dengan alur HOLD yang sudah ada (D-113, R-9): **reject** → NG_AREA / REJECTED diposting langsung oleh inspector (`QC_DISPOSITION`, dalam policy); **lolos** (→ `QC_RELEASED`, lalu FG Receipt) di luar policy: inspector mengajukan (`quality.inspection.submit`, alasan wajib), **QCS menyetujui** (`quality.disposition_release.approve`, bukan yang mengajukan, D-060). **Rework dari HOLD** boleh sejak A17 (D-165, doc 54 W-6): barang retur direpair lewat Rework Order sendiri, tandanya ikut ke `PENDING_QC`, dan release setelah repair tetap diajukan QCI dan disetujui QCS. Tidak ada transisi baru. SoD-01 berlaku: yang melaporkan output lot itu tidak memutus QC-nya.
- **Tidak mengubah hasil produksi lama (R-10):** keputusan QC atas stok `RETURN_FROM_CUSTOMER` tidak ikut rekonsiliasi WO asal (hasil FINAL tidak dibuka lagi) dan tidak masuk NG produksi / asal NG (Fase B2); hanya tercatat di laporan Temuan customer.
- Setiap retur tercatat di laporan **Temuan customer per part / customer / bulan** (qty retur, alasan, status ganti).
- Kode alasan retur (R-7) **terpisah** dari kode alasan QC (D-113: DIMENSION / VISUAL / BURR / CRACK / MATERIAL / OTHER); keduanya tidak saling menggantikan.

### 3.4a Reversal (tidak boleh dobel hitung)
- Reversal selalu satu dokumen utuh (D-101). Shipment yang punya CRT terposting (belum di-reversal) **tidak bisa** di-reversal (`409 REVERSAL_BLOCKED_BY_DOWNSTREAM`): reversal CRT dulu, lalu shipment.
- CRT tidak bisa di-reversal selama kewajibannya sudah terganti sebagian/penuh; reversal hanya untuk kewajiban yang masih Open penuh.
- Reversal shipment Replacement membuka kembali sisa kewajibannya.
- Reversal keputusan QC atas stok retur juga tidak membuka hasil WO asal (R-10).

### 3.5 Retur material ke pengirim (`RETURN_TO_SENDER`, nomor `RTS-<plant>-<tahun>-NNNN`)
- Diminta **MAT**: item, **lot**, qty terukur, alasan (kode + catatan), referensi receipt asal (otomatis dari lot). **Tujuan menurut owner lot:** lot milik company → supplier di receipt asal; lot milik customer → **customer pemiliknya** (dicatat sebagai referensi customer di RTS), walaupun yang mengantar dulu supplier/mill lain.
- Sumber: gudang RM, status **UNRESTRICTED atau BLOCKED**. Material yang sudah di produksi dikembalikan dulu ke gudang dengan `MAT_RETURN` (sudah ada), lalu diretur.
- Ledger: `RM_WAREHOUSE` → `V_SUPPLIER` (pihak luar, termasuk customer pengirim), movement `RETURN_TO_SENDER`. Owner lot tidak berubah. Material milik customer hanya bisa kembali ke customer pemiliknya.
- Material pengganti masuk sebagai **receipt baru** (lot baru), tidak menghidupkan lot lama.
- Bila owner-aware MRP (A2) sudah jalan, kekurangan material customer muncul sebagai "customer to supply".

### 3.6 Pencegahan
Untuk material yang sering bermasalah, tandai item *wajib release* agar masuk **BLOCKED** (D-062, sudah ada) dan dicek sebelum dipakai produksi.

## 4. Keputusan yang dibutuhkan

| ID | Pertanyaan | Opsi | Usulan |
|---|---|---|---|
| R-1 | Kapan dikerjakan | (a) M7 Fase A sebagai A10, setelah A1–A2; (b) tetap M8 | **(a)** — pasti terjadi di minggu pertama pilot; tanpa ini ledger dikotori adjustment |
| R-2 | Retur dari customer mengubah qty terkirim kanban? | (a) tidak: kanban tetap Fulfilled, retur membuka kewajiban ganti terpisah; (b) ya: kanban dibuka lagi | **(a)** — kanban dan tukar guling tidak tercampur, laporan delivery tetap benar |
| R-3 | Barang retur masuk ke mana | (a) QC_AREA / HOLD, QC yang memutus; (b) langsung FG | **(a)** — barang bermasalah tidak boleh ikut terkirim lagi tanpa dicek |
| R-4 | Siapa mencatat retur dan kirim pengganti | (a) DLV atau FGW, tanpa approval kedua (dokumen fisik); (b) perlu approval | **(a)** — sama dengan shipment (D-116) |
| R-5 | Batalkan kewajiban ganti (customer tidak minta ganti) | (a) diminta DLV/PPC, disetujui CSA, **tidak pernah oleh yang meminta** (403 `SOD_VIOLATION`, juga ditolak database, D-060); (b) tanpa approval | **(a)** |
| R-6 | Siapa meretur material ke pengirim | (a) MAT meminta, INV menyetujui (material keluar pabrik); (b) MAT langsung posting | **(a)** — barang keluar pabrik tanpa dijual perlu orang kedua |
| R-7 | Kode alasan retur | (a) daftar tetap: `RUST` karat, `DENT` penyok/deformasi, `DIMENSION` dimensi/spec, `SURFACE` cacat permukaan, `WRONG_ITEM` salah barang, `QTY_DIFF` selisih jumlah, `OTHER` (catatan wajib); (b) diatur per tenant | **(a)** — reason code per tenant tetap M8 (doc 44 §5, D-151) |
| R-9 | Barang retur di HOLD boleh di-rework? *(setelah review, owner 2026-12-09)* | (a) hanya release (QCI ajukan, QCS setuju) atau reject; rework bersama eksekusi rework M8; (b) transisi baru HOLD → REWORK | **(a)** — dipilih; **diubah D-165 (A17): HOLD → Rework boleh** |
| R-10 | Keputusan QC barang retur memengaruhi rekonsiliasi WO asal? *(setelah review, owner 2026-12-09)* | (a) tidak: dikecualikan dari rekonsiliasi WO dan NG produksi, hanya di laporan Temuan customer; (b) ya | **(a)** — dipilih |
| R-8 | Dokumen cetak untuk sopir | (a) nomor dokumen + Excel dulu; PDF bukti retur bersama PDF surat jalan (M8); (b) PDF sekarang | **(a)** |

## 5. Pekerjaan dan kriteria terima

**PR (setelah A1–A2):** (0) docs: BR baru/ubah di doc 15 (BR-DEM-07, -09, -12, BR-FG-03, BR-QC-02 bila R-9 berubah), baris posting matrix + movement code `RETURN_FROM_CUSTOMER`, `SHIP_REPLACEMENT`, `RETURN_TO_SENDER` di doc 04, izin di doc 18; (1) migration: doc type `CUSTOMER_RETURN`, `RETURN_TO_SENDER`, tabel kewajiban ganti, allocation demand type `REPLACEMENT`, movement code baru, izin `delivery.customer_return.*`, `materials.return_to_sender.*`, RLS + guard trigger; (2) rekonsiliasi WO dan pencarian pending reversal melewati keputusan QC atas stok yang masuk lewat `RETURN_FROM_CUSTOMER` (R-10); API + layar Customer Returns, Replacement shipment, Return to Sender (form halaman `EoraFormPage`, D-140); (3) MPS / Daily Recovery / Generate SPK membaca kewajiban ganti sebagai demand; (4) laporan temuan customer + export; (5) panduan role (Indonesia) + skrip UAT.

**Progress:** PR-1 retur customer + kewajiban ganti (#139, 2026-12-11; BR-RET-01..05). PR-2 pengiriman tukar guling (#140, 2026-12-12; BR-RET-06..07, migration `2026_12_12_006700`): shipment pengganti adalah dokumen sendiri, tidak dicampur dengan schedule line; barang yang dialokasikan atau di-staging untuk pengganti hanya menutup kewajibannya sendiri di MPS (sejak PR-3 sebagai demand; di luar horizon tidak dihitung). PR-3 kewajiban ganti sebagai demand + laporan temuan (#141, 2026-12-12; BR-RET-08..09, migration `2026_12_12_006800`): MPS, MRP, Daily Recovery dan Generate SPK menghitungnya per customer pada tanggal butuhnya; Control Tower (weekly demand, delivery risk) belum menampilkannya. PR-4 retur material ke pengirim (`feat/returns-4`, 2026-12-12; BR-RET-10, migration `2026_12_12_006900`) + panduan role dan `docs/uat/M7-UAT.md` §A10. Satu baris stok per permintaan. Stok tanpa receipt di EORA (opening balance, item tanpa lot) memilih supplier sendiri. Belum dikerjakan: notifikasi inbox untuk permintaan pembatalan kewajiban ganti (CSA melihatnya di Customer Returns).

**Kriteria terima:**
1. Kanban 10 dikirim, retur 5 karat: kanban tetap Fulfilled 10; 5 pcs ada di QC_AREA / HOLD dengan lot asal; kewajiban ganti 5 Open.
2. Retur lebih dari yang dikirim di shipment/lot itu ditolak.
3. Kewajiban ganti muncul sebagai demand di MPS dan Daily Recovery; tidak dobel dengan schedule line.
4. Kirim pengganti 3 lalu 2: kewajiban Partially replaced → Replaced; lebih dari sisa ditolak; shipment pengganti tidak mengubah schedule line mana pun.
5. Inspector mengajukan release 2 dari 5 retur, QCS menyetujui → `QC_RELEASED` → bisa FG Receipt lagi; inspector mengajukan release sendiri ditolak untuk disetujui sendiri; 3 reject diposting inspector → NG_AREA / REJECTED; rework dari HOLD ditolak; hasil rekonsiliasi WO asal dan angka NG produksinya tidak berubah, juga setelah keputusan QC itu di-reversal.
6. Material customer 10 sheet, 4 cacat diretur: stok turun 4, lot dan owner tetap tercatat, receipt pengganti membuat lot baru.
7. Material milik DPM tidak bisa diretur ke pengirim lain; MAT tidak bisa menyetujui permintaannya sendiri.
8. Reversal mengikuti §3.4a (shipment dengan CRT ditolak sampai CRT di-reversal, CRT yang sudah terganti ditolak, shipment Replacement membuka kewajiban); pembatalan kewajiban oleh yang meminta ditolak. Semua dokumen bisa di-reversal sesuai aturan periode; RLS, audit dan idempotency teruji seperti dokumen inventory lain.

**Pilihan owner:** ☑ Setuju scope · ☑ R-1..R-8 sesuai usulan (2026-12-09) · ☑ R-9, R-10 sesuai usulan setelah review (2026-12-09)
