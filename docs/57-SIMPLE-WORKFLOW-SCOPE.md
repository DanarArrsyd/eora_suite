# 57 — Alur ringkas: 8 menu harian, Stok Part, Kanban, kirim sekali posting — lembar keputusan

**Status:** **APPROVED (D-171, 2026-12-23)** — owner: "Approve, pakai usulan"; R-1..R-12 sesuai usulan. PR-1 merged #180, PR-2 merged #183, PR-3 merged #184, PR-4 merged #185, PR-5 merged #186, PR-6 merged #187.

**Tempat:** M7 Fase A sebagai **A21**, dikerjakan sebelum UAT A8, supaya UAT memakai alur final.

**Dasar:** permintaan owner 2026-12-23: part sulit dicari karena part name, part no dan spec material tidak ada dalam satu baris; alur membingungkan dan menunya terlalu banyak. Yang dibutuhkan: kanban sebagai acuan SPK dan delivery hari itu, qty SPK otomatis, FG bertambah setelah dicek QC dan berkurang saat delivery, kedatangan dan stok material, dan alur repair. Acuan bentuk: Excel owner *project Inventory Control*, sheet `Master_Data` (satu baris per part) dan `PO&Kanban` (part × tanggal).

**Aturan terkait:** D-014, D-034, D-108, D-113..D-116, D-122, D-126, D-127, D-139, D-154, D-155, D-163, D-165; BR-CON-05, BR-FG-01, BR-OUT-02.

## 1. Kondisi sekarang (dicek di kode, 2026-12-23)

| Keluhan | Penyebab |
|---|---|
| Part sulit dicari | Daftar Items menampilkan nama dan kode. Part no customer ada di Customer Part Mapping. Spec ada di item bahan baku, yang terhubung ke part lewat BOM. Pencarian Items mencakup awal kode, nama dan nomor gambar saja |
| Menu terlalu banyak | 59 menu aktif; Supervisor melihat semuanya (D-126) |
| Kanban tidak terlihat | Kanban = jadwal kirim di dalam line Sales Order. Layar Kanban belum dibuat |
| Kirim panjang | Alokasi, pick ke staging, lalu shipment: tiga transaksi di dua layar |
| FG tidak langsung bertambah | QC release memberi status `QC_RELEASED`; stok FG baru bertambah setelah FG Receipt |

**Temuan yang harus dibetulkan sebelum go-live:** kolom `Inspection required` kosong di semua 200 part jadi pada `docs/import-prod/03 Items.xlsx`, dan kosong berarti **NO**. Bila diimport apa adanya, hasil produksi **tidak masuk antrean QC**. Lihat R-2.

## 2. Alur baru

```
Kanban ──► SPK (qty otomatis, planner klik Rilis) ──► Produksi ──► QC ──OK──► FG ──► Kirim
  │                                                      ▲          │                  ▲
  │                          Material Masuk ──► Stok RM ─┘          └─repair─► Repair ─► QC
  └──────────────────────────── acuan kirim hari itu ──────────────────────────────────┘
```

| Menu harian | Isi | Menggantikan menu | Dipakai |
|---|---|---|---|
| **Stok Part** | satu baris per part jadi, §3 | Stock Overview dan Material at Production untuk pemakaian harian | semua |
| **Kanban** | tabel part × tanggal, §4 | Sales Orders untuk input harian | DLV isi, PPC lihat |
| **SPK** | Generate SPK dan SPK Line yang sudah ada | SPK Line (PPIC), Daily Recovery, Work Orders | PPC |
| **Material Masuk** | jadwal datang + penerimaan dalam satu layar | Inbound Schedule, RM Receipts, Incoming Release | MAT |
| **Produksi** | dari baris SPK: ambil material, mulai, isi hasil, §6 | SPK Line (Production), Material Issue, Production Runs, Production Postings | MAT, PRL, OPR |
| **QC** | antrean QC dan keputusannya; OK langsung FG | Pending QC Queue, Dispositions, FG Receipt | QCI, QCS |
| **Repair** | Rework Orders yang sudah ada | Rework Orders | RPR |
| **Kirim** | kanban hari itu, satu posting, §5 | Allocation & Pick, Shipments | DLV, FGW |

Master Data dan Administration tetap di tempatnya. Menu aktif lain pindah ke grup **Lanjutan**: MPS, MRP, Forecast, Daily Recovery, Work Orders, WO Close Exceptions, Sales Orders, lot, retur, Unplanned Output, Count Differences (A22, D-173), ledger, adjustment, opening balance, reversal, tutup bulan, trace dan rekonsiliasi.

## 3. Layar Stok Part

```
[Cari kode, nama, part no, spec…]                  [Customer ▾]  [Kurang untuk kanban ☐]        as of 09:40

Cust │ ID part │ Part name         │ Part no     │ Spec material          │ RM      │ ± pcs │ Produksi │ Tunggu QC │ Repair │ FG  │ Telat │ Kanban hari ini │ Terkirim │ Sisa
OEM  │ DMO001  │ BRACKET FRONT     │ 11111-22J00 │ SPCC270C 1.4x250x1219  │ 40 SHEET│ 240   │ 10 SHEET │ 120       │ 5      │ 300 │ 0     │ 500             │ 200      │ 300
```

- **Spec material** = nama item bahan baku dari BOM yang berlaku (mis. `SPCC270C 1.4 x 250 x 1219`). Panjang lembar tidak punya kolom sendiri di Material Spec; nama bahan sudah memuatnya, jadi tidak perlu kolom database baru.
- Semua angka dibaca dari ledger dan jadwal kirim. Layar ini tidak menyimpan total stok sendiri.
- **RM dipakai bersama:** 16 dari 145 bahan di file import dipakai lebih dari satu part. Stok bahan itu muncul di setiap part pemakainya dengan tanda *dipakai bersama*, dan kolom RM tidak pernah dijumlahkan.
- `± pcs` = perkiraan dari BOM. Tanpa BOM yang disetujui, tampil "—", bukan 0.
- Klik baris membuka lot, lokasi dan jadwal kirim part itu. Di HP tampil sebagai kartu.

**Identitas part yang sama di layar lain:** kolom part name, ID part, part no dan spec material muncul di daftar Items, Routings, BOMs, Conversion Data dan di pilihan part. Keempatnya bisa dicari dari satu kotak.

**Catatan pelaksanaan (PR-1):**

- Urutan kolom mengikuti D-155: nama part dulu, lalu no. part. Kolom tambahan **QC OK** menampilkan barang yang lolos QC tetapi belum diterima gudang, supaya tidak hilang dari pandangan sampai PR-6.
- Part dengan lebih dari satu bahan menampilkan jumlah bahannya; `± pcs` memakai bahan yang paling sedikit.
- `± pcs` tidak menghitung bahan perusahaan untuk customer yang memasok bahannya sendiri, kecuali customer itu boleh ditambah bahan perusahaan (D-141). Kolom RM tetap menampilkan semuanya. Satu run memakai bahan satu pemilik (D-135): bila coil milik customer dan mur milik perusahaan, `± pcs` bisa 0 walau keduanya ada stoknya.
- Kanban hari ini memasukkan yang sudah terkirim sebelum jadwalnya direvisi, sama dengan Sales Order.
- User yang membaca stok di dua plant tetapi Sales Order hanya di satu plant hanya melihat plant itu di Stok Part; plant lainnya lewat Stock Overview.
- Bahan milik customer lain tidak ikut dihitung. Bahan yang masih diblokir (menunggu incoming release) belum masuk stok RM.
- Role tanpa izin Sales Order tidak melihat kolom kanban.
- **Buka** menuju Stock Overview part itu; klik angka **Kanban hari ini** membuka layar Kanban part itu (sejak PR-3).

## 4. Layar Kanban

```
[Customer ▾] [Desember 2026 ▾]                                                        [Tempel dari Excel] [Simpan]

ID part │ Part name         │ Part no     │ Spec material         │  1 │  2 │ … │ 23  │ … │ 31 │ Total │ Terkirim │ Sisa
DMO001  │ BRACKET FRONT     │ 11111-22J00 │ SPCC270C 1.4x250x1219 │    │    │   │ 500 │   │    │ 500   │ 200      │ 300
```

- Satu sel = jadwal kirim di bawah line Sales Order part itu. Tidak ada demand kedua (D-034).
- Mengubah sel yang sudah Firm = revisi dengan satu alasan per simpan (D-122). Riwayat lama tersimpan. Qty tidak bisa di bawah yang sudah terkirim.
- Hari yang sudah lewat hanya bisa dilihat. Sel yang barangnya sudah dialokasikan ditolak dengan alasannya.
- Tempel dari Excel: cocokkan part no, tampilkan pratinjau, lalu simpan semua atau tidak sama sekali. Part no yang tidak dikenal ditunjukkan per baris.

**Catatan pelaksanaan (PR-3):**

- Satu baris = satu line Sales Order: part + nomor PO. Part dengan dua PO punya dua baris, dan nomor PO selalu terlihat di layar lebar.
- Tambah part atau tempel dengan PO baru membuat Sales Order yang langsung Confirmed. Bila customer sudah punya order dengan nomor PO itu, baris barunya masuk ke order itu. Baris PO boleh kosong; sistem memakai no. part.
- Alasan diminta bila kanban yang belum terkirim diubah atau dihapus. Menambah kanban di hari yang masih kosong tidak butuh alasan.
- Qty boleh diturunkan tepat ke yang sudah terkirim; jadwalnya ditutup di qty itu (migrasi `008300`).
- Memindah kanban ke hari lain = mengosongkan satu sel dan mengisi sel lain. Sistem tidak menebak pasangannya.
- Bila orang lain mengubah sel yang sama lebih dulu, simpan ditolak dan qty terbarunya ditunjukkan.
- Tempel mengerti sheet *PO&Kanban* (tanggal di baris judul kedua) dan angka `1,000` atau `1.000`. Sel kosong tidak menghapus kanban; tulis 0 untuk menghapus. Pratinjau menyebutkan keduanya.
- Baris tanpa kanban di bulan itu tetap tampil selama masih ada sisa kirim atau ada kanban dalam 3 bulan terakhir.
- Di HP tampil satu hari per layar.
- Sales Orders pindah ke Lanjutan → Permintaan. Order lama, pembatalan line dan revisi yang memecah jadwal tetap di sana.

## 5. Layar Kirim

Pilih tanggal dan customer. Sistem menampilkan kanban yang jatuh tempo dan yang telat, lalu mengusulkan lot FG terlama. User mengoreksi qty yang benar-benar naik mobil, mengisi kendaraan dan sopir, lalu menekan **Kirim** sekali.

Di belakangnya alokasi, `PICK` dan `SHIPMENT` tetap tercatat, dalam satu transaksi database: semua berhasil atau semua batal. Kelebihan kirim tetap ditolak. Lot milik customer hanya untuk customer itu.

**Catatan pelaksanaan (PR-4):**

- Tanggal yang dipilih = batas jatuh tempo: yang telat ikut tampil di atas. Untuk kirim lebih awal, pilih tanggal yang lebih jauh.
- Lot yang diusulkan: barang yang sudah di staging atau sudah dialokasikan untuk jadwal itu dulu, lalu FG terlama. Stok yang dipakai beberapa jadwal dibagi dari yang paling lama jatuh tempo.
- User boleh mengubah qty, atau membuka **Lot** dan mengisi qty per lot sesuai barang yang naik mobil.
- Bila sebagian barang jadwal itu sudah dialokasikan di lot lain, sistem menyebutkannya; tidak ada alokasi yang dilepas diam-diam.
- FGW boleh mengalokasi hanya di layar ini. Database menolak alokasi FGW yang tidak langsung dikirim (migrasi `008400`).
- Satu pengiriman = satu customer, paling banyak 100 jadwal. Yang tercatat: satu dokumen pick dan satu surat jalan.
- Salah kirim dibetulkan lewat reversal seperti biasa. Barangnya kembali ke staging dan layar Kirim mengusulkannya lebih dulu.
- Alokasi & Pick dan Surat Jalan pindah ke Lanjutan → Pengiriman: untuk memesan stok lebih awal, mengembalikan barang dari staging, barang pengganti retur, dan daftar pengiriman.

## 6. Layar Produksi

Dari satu baris SPK yang sudah dirilis: **Ambil material** (MAT) → **Mulai** → **Isi hasil** (Good, NG repair, NG reject, scrap, sisa material).

Pemakaian material **tetap diisi**, karena EORA tidak memotong bahan otomatis dari BOM (BR-CON-05). Layar mengisi lot dan satuannya lebih dulu, sehingga user cukup mengisi sisa timbang atau sisa hitung.

**Catatan pelaksanaan (PR-5), Produksi:**

- Daftar per work center untuk satu tanggal produksi. Tombol di tiap baris menyebut langkah berikutnya menurut izin user: **Ambil material**, **Mulai**, **Isi hasil**, atau **Buka**.
- MAT dan OPR melihat baris SPK di layar ini tanpa izin SPK Line milik PPIC. Draft tidak tampil. Baris hari sebelumnya tetap tampil selama run-nya belum selesai.
- **Ambil material** mengusulkan lot terlama sebanyak kebutuhan work order dikurangi yang sudah diambil. Tidak ada usulan bila satuan BOM berbeda dari satuan stok. Bahan customer dan bahan perusahaan tidak dicampur dalam satu usulan (D-135). Usulan mengikuti pemilik bahan yang sudah ada di line. Bila customer memasok bahannya sendiri dan tidak boleh ditambah bahan perusahaan (D-141), bahan perusahaan tidak diusulkan; user masih bisa menambahnya sendiri. Bila bahan perusahaan (mis. nut) sudah ada di line untuk customer seperti itu, tidak ada lot yang diusulkan sama sekali dan layar menyebut alasannya (D-172).
- **Isi hasil** menampilkan semua lot di line. User mengisi sisanya dan alat ukurnya sekali. Lot yang diisi penuh dianggap tidak dipakai dan tidak ikut diposting. Satuan berat dicatat sebagai ditimbang, satuan lain sebagai dihitung.
- Satu run tetap menerima satu hasil per shift (BR-OUT-08). Setelah hasil disimpan, layar menawarkan **Selesai**.
- Bila jawaban server tidak sampai, isian dikunci dan tombol **Coba lagi** mengirim isian yang sama persis, jadi tidak tersimpan dua kali. Sebelum memulai run, layar mengecek dulu apakah baris itu sudah dimulai orang lain. Server juga menolak run kedua di baris yang sama selama run pertamanya terbuka (D-172).
- Koreksi, pembatalan run dan "ditimbang yang terpakai" tetap di halaman Run Produksi (Lanjutan). Pengembalian sisa bahan ke gudang tetap di Pengembalian Bahan (Lanjutan).
- **Part dengan beberapa proses (A22, D-173):** tiap baris mengambil bahan prosesnya sendiri dan menunggu proses sebelumnya. Selisih hitung tampil saat mengetik. Setelah **Selesai**, sisa di line bisa dikembalikan dari layar ini, dan gudang menerimanya di Material Masuk.
- WO yang tidak ada di SPK dikerjakan lewat Lanjutan seperti sebelumnya.

**Catatan pelaksanaan (PR-5), Material Masuk:**

- Tiga bagian: yang akan datang (yang telat ditandai), yang menunggu diloloskan, dan 10 penerimaan terakhir. Setiap role hanya melihat bagian yang boleh ia baca.
- Penerimaan dari jadwal diisi per lot. Layarnya tetap terbuka dengan sisanya sampai semua coil diterima. Lebih dari jadwal diberi tahu, tidak ditolak, sama seperti layar lama.
- **Loloskan** di layar ini untuk seluruh lot di satu lokasi; sebagian lot lewat Pelolosan Bahan Masuk.
- Tambah jadwal dan terima tanpa jadwal memakai formulir yang sudah ada.

## 7. Keputusan yang diminta (usulan dicetak **tebal**)

| # | Keputusan | Pilihan | Usulan |
|---|---|---|---|
| R-1 | QC OK jadi FG | **DIJAWAB owner: langsung FG.** Teknis: satu tombol QC, dua dokumen (`QC_DISPOSITION` dan `FG_RECEIPT`) dalam satu transaksi, ke lokasi FG default plant. Berlaku juga untuk release yang disetujui orang kedua | **sesuai jawaban**; saklar per plant, default mati untuk plant lain |
| R-2 | Part tanpa inspeksi | (a) **FG otomatis hanya setelah ada keputusan QC; semua part jadi Kenco diimport dengan `Inspection required = YES`; part yang sengaja NO tetap lewat FG Receipt**; (b) tanpa QC pun langsung FG | **(a)** — FG selalu sudah dicek |
| R-3 | Salah keputusan QC | (a) **satu permintaan reversal membalik FG Receipt dan keputusan QC sekaligus, tetap disetujui orang kedua; ditolak bila barangnya sudah dialokasikan atau dikirim**; (b) dua reversal terpisah | **(a)** |
| R-4 | Rilis SPK | (a) **qty dan mesin dihitung otomatis, planner klik Rilis sekali**; (b) rilis otomatis tanpa klik | **(a)** — kanban yang salah input tidak langsung sampai ke produksi |
| R-5 | Menu lama | (a) **pindah ke grup Lanjutan, izin dan alamatnya tetap; tidak ada fungsi yang dihapus**; (b) dihapus | **(a)** |
| R-6 | Siapa melihat Lanjutan | (a) **menu tampil menurut izin seperti sekarang (D-126); grupnya tertutup saat pertama dibuka**; (b) hanya Supervisor | **(a)** — INV dan CSA tetap butuh reversal dan tutup bulan |
| R-7 | Kanban tanpa PO | (a) **nomor PO wajib sekali per part per PO, kanban berikutnya memakai line yang sama**; (b) kanban boleh tanpa PO | **(a)** — D-034, D-108 |
| R-8 | Qty PO dan `+/- PO` | (a) **menyusul: versi pertama hanya kanban, terkirim dan sisa kanban**; (b) langsung dibuat, butuh kolom qty PO baru (D-039) | **(a)** — kanban sudah cukup untuk SPK dan kirim |
| R-9 | Siapa menekan Kirim | (a) **DLV atau FGW, satu orang untuk alokasi, pick dan kirim**; (b) tetap dibagi: DLV alokasi, FGW pick | **(a)** — FGW mendapat izin alokasi, hanya lewat layar Kirim |
| R-10 | Hubungan dengan B3 (doc 52) | (a) **Stok Part mengambil bagian qty per tahap dari B3; persen ketersediaan tetap di B3**; (b) B3 dikerjakan penuh sekarang | **(a)** |
| R-11 | Bahasa | **layar baru langsung dua bahasa, EN dan ID (D-161)** | **sesuai kolom ini** |
| R-12 | Waktu | (a) **sebelum UAT A8**; (b) setelah A8 | **(a)** — UAT cukup sekali |

## 8. Pendekatan yang dipertimbangkan

| | Pendekatan | Untung | Rugi |
|---|---|---|---|
| 1 | **Layar harian baru di atas transaksi yang sudah ada (usulan)** | ledger, lot dan koreksi tetap; bisa dirilis bertahap | layar lama tetap harus dirawat |
| 2 | Sembunyikan menu saja | paling cepat | part tetap sulit dicari; kirim tetap tiga langkah |
| 3 | Hapus modul lama dan tulis ulang alurnya | menu paling sedikit | membuang fungsi yang sudah teruji, risiko data tinggi |

Bentuk layar memakai komponen dan design system yang sudah disetujui (ADR-0010, doc 46). Bila sebuah tabel terlalu lebar, kolom identitas part tetap terlihat saat digeser.

## 9. Urutan PR

Menu lama baru dipindah ke Lanjutan setelah penggantinya ada.

1. **PR-1** identitas part di master data dan pilihan part, layar Stok Part. Hanya baca.
2. **PR-2** grup menu harian dan Lanjutan, untuk layar yang tidak butuh pengganti.
3. **PR-3** layar Kanban dan tempel dari Excel.
4. **PR-4** layar Kirim.
5. **PR-5** layar Produksi dan Material Masuk.
6. **PR-6** QC OK langsung FG dan reversal gabungan (ledger, review risiko tinggi).

**Catatan pelaksanaan (PR-2):**

- Sidebar kiri berisi empat bagian: **Kerja Harian** (Daily Work), **Lanjutan** (Advanced), **Master Data**, **Administrasi**. Yang kosong untuk sebuah role tidak tampil.
- Sampai penggantinya ada, menu lama tetap di menu hariannya: Sales Orders di Kanban (sampai PR-3); Inbound Schedule, RM Receipts dan Incoming Release di Material Masuk; Material Issue, SPK Line, Production Runs dan Postings di Produksi; FG Receipt di QC; Allocation & Pick dan Shipments di Kirim (sampai PR-4).
- Daily Recovery dan Work Orders pindah ke Lanjutan karena Generate SPK menggantikannya. Stock Overview dan Material at Production pindah karena Stok Part menggantikannya untuk pemakaian harian.
- FG Back to Repair (penarikan FG rusak) ada di Lanjutan → Kualitas, karena tidak termasuk 8 menu harian.
- Alamat dan izin halaman tetap. Halaman pertama setelah login adalah Kerja Harian, atau bagian pertama yang dimiliki role itu.

**Catatan pelaksanaan (PR-6):**

- Saklarnya ada di Master Data → Plants → **Parts released by QC**, default menunggu FG Receipt. **Harus dinyalakan sekali per plant** sebelum QC OK langsung menjadi FG.
- Barang masuk ke lokasi FG aktif pertama menurut kode. Bila plant belum punya lokasi FG aktif, keputusan QC ditolak dan tidak ada yang tercatat.
- Berlaku untuk keputusan inspector dan release yang disetujui orang kedua, juga untuk barang retur atau hasil repair yang lolos. Keputusan campuran (mis. release dan repair) hanya memasukkan yang lolos.
- Yang sudah lolos QC sebelum saklar dinyalakan, dan part tanpa inspeksi, tetap lewat FG Receipt. Menu itu pindah ke Lanjutan → Gudang.
- Reversal boleh diminta dari nomor QCD atau FGR; keduanya selalu dibatalkan bersama. Yang memutuskan **QCS**, sama dengan reversal keputusan QC (D-113). Ditolak sejak diminta bila barangnya sudah dipindah, dialokasikan atau dikirim. Yang dihitung adalah stok bebas lot itu di lokasi FG-nya, sama dengan reversal FG Receipt biasa: bila lot yang sama punya stok lain di sana, stok itu ikut dihitung.

Setiap PR membawa test, panduan role dan langkah UAT. PR-6 mengubah BR-FG-01 dan D-114; D-014 tetap, karena dua transaksinya tetap terpisah di ledger.

**Rollback:** PR-1 sampai PR-5 menambah layar, jadi menu lama bisa ditampilkan lagi. PR-6 dimatikan lewat saklar plant; dokumen yang sudah diposting tetap sah.

## 10. Kriteria terima

1. Mencari `11111-22J00`, `BRACKET`, `DMO001` atau `SPCC270C` di Stok Part dan Items menemukan part yang sama.
2. Angka Stok Part sama dengan Stock Overview dan jadwal kirim untuk part dan waktu yang sama.
3. Bahan yang dipakai dua part tidak pernah dijumlahkan dua kali.
4. Kanban 500 yang disimpan dua kali dengan permintaan yang sama tetap 500. Revisi menjadi 400 setelah terkirim 200 menyisakan 200.
5. QC OK 100 menambah FG tepat 100 dan mengurangi antrean QC tepat 100. Bila salah satu dokumen gagal, keduanya batal.
6. Yang melaporkan hasil produksi tetap tidak bisa me-release lot itu (SoD-01), kecuali mode operator tunggal (D-167).
7. Dua orang mengirim lot yang sama bersamaan: hanya stok yang ada yang terkirim.
8. Stok milik customer tidak pernah terkirim ke customer lain.
9. Supervisor melihat 8 menu harian lebih dulu; semua fungsi lama tetap bisa dibuka dari Lanjutan atau pencarian.
10. Layar lulus uji di 1920, 1440, 1024, 768, 390 dan 375 px, keyboard dan axe.

## 11. Tidak termasuk

- Rilis SPK tanpa planner, dan pemotongan material otomatis dari BOM.
- Saldo PO (R-8), scan barcode, PDF surat jalan.
- Penghapusan modul, tabel atau riwayat apa pun.

**Pilihan owner:** ☑ Setuju, pakai usulan (2026-12-23)
