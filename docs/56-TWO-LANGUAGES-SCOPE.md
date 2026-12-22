# 56 — Dua bahasa EN/ID tahap 1 (A14) — daftar teks, glosarium, rencana

**Status:** **PROPOSED** (2026-12-22), menunggu persetujuan owner. Belum ada kode, migrasi, atau teks UI yang diubah. Keputusan dasar: **D-161** (dua bahasa per user, DECIDED). Keputusan dari lembar ini dicatat sebagai D-170 setelah disetujui.

**Isi:** §1 layar tahap 1, §2 daftar teks, §3 glosarium, §4 temuan teknis, §5 keputusan yang diminta, §6 rencana PR.

## 1. Layar tahap 1

Dihitung dari izin role di migrasi dan `packages/features/src/navigation/config.ts` (aturan `isMenuItem`), bukan dari panduan role.

| Role | Menu yang terlihat |
|---|---|
| OPR (7) | Work Orders, Material Return, Material Lots, Production Runs, Production Postings, Unplanned Output, Material at Production |
| QCI (7) | Incoming Release, Pending QC Queue, Dispositions, FG Back to Repair, Reversals, Customer Findings, Reconciliation Cases |
| MAT (13) | MRP Results, Work Orders, Inbound Schedule, RM Receipts, Material Issue, Material Return, Return to Sender, Material Lots, Stock Overview, Material at Production, Reversals, Reconciliation Cases, Calendars |
| FGW (6) | Stock Overview, Reversals, FG Receipt, Allocation & Pick, Customer Returns, Customer Findings |
| DLV (8) | Sales Orders, Forecast, Stock Overview, Reversals, Allocation & Pick, Shipments, Customer Returns, Customer Findings |
| RPR (2) | Rework Orders, Reversals (role ini lebih baru dari D-161, lihat K-1) |

**Panduan role belum lengkap:** Reconciliation Cases (MAT, QCI), Calendars (MAT) dan Reversals (RPR) tampil di menu, tetapi tidak ada di daftar "Menu Anda" pada panduan role. Dibetulkan bersama pembaruan panduan.

## 2. Daftar teks

Daftar lengkap: [`review/2026-12-22-A14-TEXT-INVENTORY.csv`](review/2026-12-22-A14-TEXT-INVENTORY.csv), bisa dibuka di Excel. Kolomnya: tahap usulan, layar, teks Inggris, jumlah pemakaian, lokasi pertama.

| Bagian | Teks | Teks baru* |
|---|---:|---:|
| Login, MFA, undangan | 138 | 138 |
| Shell, navigasi, notifikasi, PWA | 269 | 266 |
| Komponen bersama (tabel, filter, form, status, dialog) | 351 | 344 |
| Bahan: inbound, receipt, incoming release, lot | 133 | 117 |
| Bahan: issue, return, Material at Production | 144 | 124 |
| Bahan: Return to Sender | 78 | 47 |
| Produksi: runs, postings | 166 | 138 |
| Produksi: Unplanned Output | 155 | 112 |
| Produksi: Rework Orders | 107 | 70 |
| QC: Pending QC, Dispositions | 109 | 79 |
| QC: FG Back to Repair | 67 | 28 |
| Gudang FG: FG Receipt | 46 | 32 |
| Delivery: Allocation & Pick | 87 | 73 |
| Delivery: Shipments | 58 | 40 |
| Delivery: Customer Returns | 97 | 62 |
| Delivery: Customer Findings | 19 | 9 |
| Demand: Sales Orders | 115 | 88 |
| Demand: Forecast | 60 | 40 |
| Inventory: Stock Overview | 41 | 18 |
| Inventory: Reversals | 69 | 45 |
| Work Orders | 156 | 108 |
| MRP Results | 93 | 76 |
| **Tahap 1** | | **2.054 (± 9.800 kata)** |
| Calendars + Reconciliation Cases (usulan: tahap 2) | 168 | 133 |

\* Teks yang belum muncul di baris atasnya. Teks yang sama diterjemahkan sekali.

- **Seluruh web** punya ± 4.050 teks unik, jadi tahap 1 kira-kira separuhnya.
- **Pesan API:** 143 pesan penolakan di modul Inventory, Production, Delivery, Demand, Quality dan Warehouse, ditambah 13 di login dan HTTP. Pesan ini ada di CSV sebagai 125 baris `API …` (yang kembar digabung). Enam modul itu juga punya 200 baris kode validasi isian; pesan validasi **belum** ada di CSV.
- **Cara hitung:** parser TypeScript atas kode web pada commit `004829e7`. Layar contoh dan data mock tidak dihitung. Angkanya perkiraan: kalimat yang dipotong komponen dihitung per potong, dan singkatan huruf besar saja (NG, BOM) bisa terlewat. Kelengkapan dijamin oleh pemeriksaan di §4 T-6, bukan oleh CSV ini.

## 3. Glosarium

### 3.1 Aturan

1. **Kalimat, tombol dan pesan diterjemahkan. Istilah lantai pabrik tetap.** Sapaan memakai "Anda", sama dengan panduan role.
2. **Satu konsep, satu istilah**, di semua layar dan panduan.
3. **Tetap Inggris atau singkatan:** WO, SPK, PO, BOM, routing, MPS, MRP, FG, QC, NG, lot, plant, shift, work center, run, scrap, supplier, customer, forecast, kanban, staging, pick, rework, repair, hold, Before Check.
4. **Tidak diterjemahkan:** kode, nomor dokumen, nama item, satuan, dan isian user (alasan, catatan).
5. **Format sama di dua bahasa** (D-161): `1,250.5 KG`, `27 Nov 2026`. Singkatan dan nama bulan tetap Inggris; nama hari di kalender diterjemahkan.
6. **Larangan tetap berlaku:** tidak ada "WIP"; selisih tidak disebut "hilang" atau "rugi"; Work Order tidak diterjemahkan menjadi SPK, karena SPK adalah dokumen lain.

### 3.2 Kata Inggris yang artinya lebih dari satu

Kata-kata ini harus dipisah di bahasa Indonesia. Karena itu terjemahan dibuat per konteks, bukan dengan cari-ganti kata.

| Inggris | Konteks | Indonesia |
|---|---|---|
| Release | WO | **Rilis** (status: Dirilis) |
| | keputusan QC dan incoming | **Loloskan** (status: Lolos QC) |
| | alokasi FG | **Lepas alokasi** |
| Reject / Rejected | barang | **Reject** |
| | permintaan atau dokumen | **Tolak / Ditolak** |
| Return | bahan dari produksi ke gudang | **Pengembalian bahan** |
| | dari customer, atau ke pengirim | **Retur** |
| | permintaan rilis WO ke planner | **Kembalikan** |
| Open | tombol | **Buka** |
| | status | **Terbuka** |
| Close | jendela, menu | **Tutup** |
| | WO, run | **Tutup WO**, **Tutup run** (status: Ditutup) |
| Cancel | tombol dialog | **Batal** |
| | dokumen | **Batalkan …** (status: Dibatalkan) |
| Issue | bahan ke produksi | **Pengeluaran bahan** / **Keluarkan** |
| Order | sales order, rework order | selalu disebut lengkap, tidak pernah "Order" saja |

### 3.3 Menu

| Inggris | Indonesia |
|---|---|
| Demand · Customer Orders · Releases & Forecast | Permintaan · Order Customer · Rilis & Forecast |
| Sales Orders · Forecast | Sales Order · Forecast |
| PPIC / Planning · Production Planning | PPIC / Perencanaan · Perencanaan Produksi |
| MRP Results · Work Orders | Hasil MRP · Work Order |
| Materials · Receiving · Issue & Return · Lots | Bahan · Penerimaan · Pengeluaran & Pengembalian · Lot |
| Inbound Schedule | Jadwal Kedatangan |
| RM Receipts | Penerimaan Bahan Baku |
| Incoming Release | Pelolosan Bahan Masuk |
| Material Issue · Material Return | Pengeluaran Bahan · Pengembalian Bahan |
| Return to Sender | Retur ke Pengirim |
| Material Lots | Lot Bahan |
| Production · Execution · Output | Produksi · Pelaksanaan · Hasil |
| Production Runs · Production Postings | Run Produksi · Posting Produksi |
| Unplanned Output | Hasil Tanpa WO |
| Rework Orders | Rework Order |
| Quality · Inspection | Kualitas · Pemeriksaan |
| Pending QC Queue | Antrean QC |
| Dispositions | Keputusan QC |
| FG Back to Repair | Tarik FG ke Repair |
| Inventory · Stock · Control | Persediaan · Stok · Kontrol |
| Stock Overview | Ringkasan Stok |
| Material at Production | Bahan di Produksi |
| Reversals | Reversal |
| Warehouse · Inbound · FG Receipt | Gudang · Barang Masuk · Penerimaan FG |
| Delivery · Shipping · Monitoring | Pengiriman · Kirim Barang · Pemantauan |
| Allocation & Pick | Alokasi & Pick |
| Shipments | Surat Jalan |
| Customer Returns · Customer Findings | Retur Customer · Temuan Customer |
| Traceability · Reconciliation Cases | Ketertelusuran · Kasus Rekonsiliasi |
| Master Data · Calendars | Master Data · Kalender |

### 3.4 Status

| Inggris | Indonesia | Inggris | Indonesia |
|---|---|---|---|
| Unrestricted | Siap pakai | Draft | Draft |
| Pending QC | Menunggu QC | Submitted | Diajukan |
| QC released | Lolos QC | Approved | Disetujui |
| Hold | Hold | Rejected (dokumen) | Ditolak |
| Rework | Rework | Confirmed | Dikonfirmasi |
| Rejected (stok) | Reject | Released (WO) | Dirilis |
| Blocked | Diblokir | In production | Sedang produksi |
| Firm | Firm | Posted | Diposting |
| Partially fulfilled | Terpenuhi sebagian | Reversed | Sudah di-reversal |
| Fulfilled | Terpenuhi | Cancelled | Dibatalkan |
| Open | Terbuka | Closed | Ditutup |
| Completed | Selesai | Superseded | Digantikan |
| Active / Inactive | Aktif / Nonaktif | Provisional / Final | Sementara / Final |
| Waiting for approval | Menunggu persetujuan | Not calculable | Belum bisa dihitung |
| Waiting for receipt | Menunggu diterima | Refused | Ditolak |
| Waiting for review | Menunggu pemeriksaan | Accepted | Diterima |
| Correction needed | Perlu koreksi | Review overdue | Pemeriksaan lewat tenggat |

### 3.5 Bahan, produksi, QC

| Inggris | Indonesia | Inggris | Indonesia |
|---|---|---|---|
| Material | Bahan | Good | Good |
| Raw material | Bahan baku | NG rework / NG reject | NG rework / NG reject |
| Semi-Finished Material | Bahan setengah jadi | Scrap | Scrap |
| Finished goods (FG) | Barang jadi (FG) | Consumed / Used | Terpakai |
| Consumable | Bahan pembantu | Left (what is left) | Sisa bahan |
| Material owner | Pemilik bahan | Evidence | Bukti ukur |
| Company (owner) | Perusahaan | Measured / Not measured | Diukur / Tidak diukur |
| Production customer | Customer produksi | Skeleton / web | Skeleton |
| Supplier lot / heat number | Lot supplier / heat number | Edge trim / coil end | Trim tepi / ujung coil |
| Lot split · parent / child lot | Pecah lot · lot induk / anak | Setup and trial pieces | Barang setting dan trial |
| On hand | Stok fisik | Over-reported | Lapor lebih |
| Available | Tersedia | Theoretical | Teoretis |
| Allocated | Dialokasikan | Variance | Selisih |
| Location / Rack | Lokasi / Rak | Miss | Miss |
| Machine | Mesin | Production date | Tanggal produksi |
| Repair area / NG area | Area repair / Area NG | Left to repair | Sisa yang harus direpair |
| Leftover material | Sisa bahan | Out of policy | Di luar kebijakan |
| Paired output | Hasil berpasangan (RH/LH) | Standard yield | Yield standar |

### 3.6 Permintaan dan pengiriman

| Inggris | Indonesia | Inggris | Indonesia |
|---|---|---|---|
| Customer PO | PO customer | Shipment | Surat jalan |
| Customer part | Part customer | Ship | Kirim |
| Delivery (jadwal) | Jadwal kirim | Staged | Di staging |
| Firm demand | Permintaan firm | Put back | Kembalikan ke rak |
| Outstanding | Sisa belum terkirim | Replacement | Barang pengganti |
| Net forecast | Forecast bersih | Replacement obligation | Kewajiban ganti |
| Revise delivery | Revisi jadwal kirim | Replace by | Tenggat ganti |
| Due | Tenggat | Oldest lot first | Lot terlama dulu |

"Outstanding" pada Jadwal Kedatangan memakai **Sisa belum datang**.

### 3.7 Tombol, form, akun

| Inggris | Indonesia | Inggris | Indonesia |
|---|---|---|---|
| Save / Save changes | Simpan / Simpan perubahan | Sign in / Sign out | Login / Logout |
| Submit / Ask for … | Ajukan / Minta … | Two-step sign-in | Login dua langkah |
| Approve / Reject | Setujui / Tolak | Authenticator app | Aplikasi authenticator |
| Withdraw request | Tarik permintaan | Recovery code | Kode cadangan |
| Post … | Posting … | Workspace | Ruang kerja |
| Request reversal | Minta reversal | Administrator | Administrator |
| Receive / Refuse | Terima / Tolak | Notifications | Notifikasi |
| Add / Remove | Tambah / Hapus | Needs action | Perlu ditindak |
| Try again | Coba lagi | Filters / Clear filters | Filter / Hapus filter |
| Edit / View | Ubah / Lihat | Saved views | Tampilan tersimpan |
| Reason / Note | Alasan / Catatan | Export / Print | Export / Cetak |
| Quantity | Jumlah | Search | Cari |
| Requested by / Posted by | Diminta oleh / Diposting oleh | Loading… | Memuat… |

### 3.8 Contoh kalimat

| Inggris | Indonesia |
|---|---|
| Receive 500 KG into stock? | Terima 500 KG ke stok? |
| A posted receipt is corrected only by its reversal. | Penerimaan yang sudah diposting hanya bisa dibetulkan lewat reversal. |
| Only 120 PCS is available here; the rest is allocated. | Di sini hanya tersedia 120 PCS; sisanya sudah dialokasikan. |
| You reported this lot's output; another person decides its quality. | Anda yang melaporkan hasil lot ini, jadi keputusan QC-nya harus dari orang lain. |
| This record was changed after you opened it. Reload it and apply your change again. | Data ini sudah diubah orang lain setelah Anda buka. Muat ulang, lalu ulangi perubahan Anda. |
| No connection. Figures on this page may be out of date. | Tidak ada koneksi. Angka di halaman ini mungkin sudah lama. |

## 4. Temuan teknis

| # | Temuan | Usulan |
|---|---|---|
| T-1 | Kolom `users.locale` (`en`/`id`) **sudah ada**, dibaca lewat `/auth/me`, dan user sudah boleh mengubah barisnya sendiri. Belum ada endpoint atau layar untuk mengubahnya. Semua akun dibuat dengan `en`, jadi pilihan user tidak bisa dibedakan dari nilai bawaan. | Migrasi `008200` menambah `users.locale_set_at` (kosong berarti ikut default tenant) dan `tenants.default_locale`. Data akun lama tidak ditulis ulang. |
| T-2 | **Kode error API terlalu umum** untuk kunci terjemahan: 247 pesan hanya memakai 55 kode, dan `INVALID_STATE_TRANSITION` saja punya 93 teks berbeda. | API menambah `messageKey` dan `params` di jawaban error (tambahan, tidak mengubah yang ada). Web menerjemahkan dari kamus, sesuai D-161 (2). Pesan tanpa kunci tampil dalam bahasa Inggris aslinya. |
| T-3 | **Isi lonceng disimpan sebagai kalimat Inggris jadi** (`inbox_notifications.title` dan `body`). D-161 tidak menyebutnya. | Lihat K-3. |
| T-4 | Sekitar 30 teks dirakit dari potongan, mis. `Create {singular}`, akhiran jamak, `.toLowerCase()`. Pola ini tidak bisa diterjemahkan dengan benar. | Diganti kalimat utuh per bahasa. |
| T-5 | Sebelum login, bahasa user belum diketahui. | Halaman login memakai bahasa terakhir di perangkat itu, lalu bahasa browser, dengan pilihan EN/ID di layar. Halaman offline memakai cara yang sama. |
| T-6 | Penjaga tampilan `ui-declutter.test.ts` (D-154) membaca teks langsung dari kode layar. Setelah teks pindah ke kamus, sebagian aturannya tidak lagi melihat teks. | Penjaga dipindah membaca kamus kedua bahasa. Tes baru gagal bila ada kunci yang kurang, parameter yang berbeda, atau teks langsung di layar tahap 1. |

## 5. Keputusan yang diminta

| # | Pertanyaan | Usulan |
|---|---|---|
| K-1 | Apakah role **Repair (RPR)** ikut tahap 1? | **Ikut.** Role lapangan juga, dan hanya menambah 66 teks. |
| K-2 | Layar kantor yang juga dilihat MAT/QCI | **MRP Results ikut tahap 1** (76 teks; dipakai MAT tiap hari untuk kekurangan bahan). **Calendars dan Reconciliation Cases masuk tahap 2** (dibaca saja). |
| K-3 | Isi lonceng | **Ikut tahap 1** untuk pesan yang diterima role lapangan. Migrasi yang sama menambah `message_key` dan `params` di `inbox_notifications`. Pesan lama tetap Inggris. |
| K-4 | Siapa mengubah default tenant? | **Perintah server dulu** (`eora:tenant:language`), layar menyusul di tahap 2. |
| K-5 | Istilah yang paling terasa di lapangan | **Bahan** (bukan Material), **Lolos QC**, **Siap pakai**, **Surat Jalan** untuk Shipment, **Hasil Tanpa WO**, **Login / Logout**. |

## 6. Rencana setelah disetujui

| PR | Isi |
|---|---|
| PR-1 | Migrasi `008200`, endpoint ganti bahasa, perintah default tenant, kamus bertipe dan tesnya, pilihan bahasa di menu akun dan login; teks login, MFA, shell, navigasi, komponen bersama, halaman offline |
| PR-2 | `messageKey` dan `params` untuk pesan API modul lapangan, isi lonceng |
| PR-3 | Layar bahan, stok, reversal, Work Order, MRP |
| PR-4 | Layar produksi, rework, QC |
| PR-5 | Layar gudang FG, delivery, demand; panduan role dengan label dua bahasa; UAT M7 §A14 |

- **Selama tahap 1**, layar yang belum diterjemahkan tetap Inggris walaupun user memilih Indonesia. Di antara PR, kedua bahasa bisa bercampur.
- **Tidak berubah:** aturan bisnis, izin, rute, export PDF/Excel, email, dan cetakan SPK. Tes browser tetap berjalan dalam bahasa Inggris.
- **Kembali ke semula:** migrasinya hanya menambah kolom dan bisa di-rollback; default tenant `en` mengembalikan tampilan sekarang bagi user yang belum memilih.
- **Selesai bila** (doc 44 butir 13): user lapangan bisa bekerja di layar tahap 1 dalam bahasa Indonesia, tidak ada kunci yang hilang di salah satu bahasa, dan format angka sama.
