# Inventory Controller (INV)

Menjaga kebenaran stok: koreksi, reversal, tutup buku, dan pengawasan menyeluruh.

## Menu Anda

**Daily Work → Part Stock** (Kerja Harian → Stok Part)

- **Part Stock** (Stok Part) — Satu baris per part: spec bahan, bahan baku, di produksi, tunggu QC, repair dan FG. Cari dengan nama, no. part, ID atau bahan.

**Daily Work → Incoming Material** (Kerja Harian → Material Masuk)

- **Incoming Material** (Material Masuk) — Kedatangan yang ditunggu, bahan yang menunggu diloloskan, dan penerimaan terakhir, dalam satu layar.

**Daily Work → Production** (Kerja Harian → Produksi)

- **Production** (Produksi) — Baris SPK hari itu: ambil material, mulai, isi hasil.

**Daily Work → QC** (Kerja Harian → QC)

- **Pending QC Queue** (Antrean QC) — Hasil produksi yang menunggu keputusan QC.
- **Dispositions** (Keputusan QC) — Keputusan QC (release, hold, rework, reject) dan release di luar kebijakan.

**Daily Work → Repair** (Kerja Harian → Repair)

- **Rework Orders** (Rework Order) — Order repair dan hasilnya (hanya lihat).

**Daily Work → Ship** (Kerja Harian → Kirim)

- **Ship** (Kirim) — Kanban yang jatuh tempo per customer dengan FG yang siap (hanya lihat).

**Advanced → PPIC / Planning** (Lanjutan → PPIC / Perencanaan)

- **MRP Results** (Hasil MRP) — Hasil MRP: planned work order dan daftar kekurangan bahan; rilis planned order ke WO.
- **Work Orders** (Work Order) — Work order: Draft, minta rilis, rilis (orang kedua), tutup.
- **WO Close Exceptions** (Pengecualian Tutup WO) — Sisa bahan di produksi yang dibuang ke scrap agar WO bisa ditutup.

**Advanced → Materials** (Lanjutan → Bahan)

- **Inbound Schedule** (Jadwal Kedatangan) — Jadwal kedatangan bahan dari supplier.
- **RM Receipts** (Penerimaan Bahan Baku) — Penerimaan bahan baku dari supplier.
- **Incoming Release** (Pelolosan Bahan Masuk) — Pelepasan bahan yang menunggu inspeksi masuk.
- **Material Issue** (Pengeluaran Bahan) — Pengeluaran bahan ke work center untuk WO yang sudah dirilis.
- **Material Return** (Pengembalian Bahan) — Pengembalian sisa bahan dari produksi ke gudang.
- **Return to Sender** (Retur ke Pengirim) — Permintaan mengembalikan bahan cacat ke pengirimnya; Anda menyetujui atau menolak.
- **Material Lots** (Lot Bahan) — Lot bahan per lokasi dan status; split lot (sisa / potongan).

**Advanced → Production** (Lanjutan → Produksi)

- **Production Runs** (Run Produksi) — Membuka, mencatat, dan menutup run produksi per WO dan work center.
- **Production Postings** (Posting Produksi) — Riwayat posting produksi (konsumsi, hasil, scrap).
- **Unplanned Output** (Hasil Tanpa WO) — Laporan hasil produksi tanpa work order dan pemeriksaannya (hanya lihat).

**Advanced → Quality** (Lanjutan → Kualitas)

- **FG Back to Repair** (Tarik FG ke Repair) — Penarikan barang jadi yang rusak ke area repair (hanya lihat).

**Advanced → Warehouse** (Lanjutan → Gudang)

- **FG Receipt** (Penerimaan FG) — Penerimaan barang jadi (sudah QC release) ke rak FG.

**Advanced → Inventory** (Lanjutan → Persediaan)

- **Stock Overview** (Ringkasan Stok) — Stok per lokasi, lot, dan status.
- **Material at Production** (Bahan di Produksi) — Bahan yang ada di work center dan belum dipakai / dikembalikan.
- **Movement Ledger** (Ledger Pergerakan) — Semua pergerakan stok, terbaru di atas.
- **Adjustments** (Koreksi Stok) — Koreksi stok dengan alasan, disetujui orang kedua.
- **Opening Balance** (Saldo Awal) — Stok awal saat go-live (RM, blank, FG), banyak baris sekaligus, disetujui orang kedua.
- **Reversals** (Reversal) — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.
- **Period Close** (Tutup Periode) — Tutup / buka kembali periode stok bulanan.

**Advanced → Delivery** (Lanjutan → Pengiriman)

- **Allocation & Pick** (Alokasi & Pick) — Alokasi FG ke jadwal kirim dan pick ke staging.
- **Shipments** (Surat Jalan) — Pengiriman barang yang sudah di staging ke customer.
- **Customer Findings** (Temuan Customer) — Laporan temuan customer per part, bulan, dan alasan (bisa diekspor).
- **Customer Returns** (Retur Customer) — Barang yang dikembalikan customer dan kewajiban gantinya (hanya lihat).

**Advanced → Traceability** (Lanjutan → Ketertelusuran)

- **Backward Trace** (Lacak Mundur) — Telusur mundur: lot / pengiriman → bahan asal.
- **Forward Trace** (Lacak Maju) — Telusur maju: lot bahan → produk dan pengiriman.
- **Reconciliation Cases** (Kasus Rekonsiliasi) — Kasus selisih bahan dan hasil: penjelasan, bukti, dan keputusannya.

**Master Data**

- **Plants & Warehouses** (Plant & Gudang) — Plant, gudang, dan lokasi.
- **Work Centers** (Work Center) — Lini / cell produksi, mesin, dies.
- **Items** (Item) — Part dan material.
- **Units & Conversions** (Satuan & Konversi) — Satuan dan konversi satuan per item.
- **Customers** (Customer) — Data customer.
- **Customer Part Mapping** (Pemetaan Part Customer) — Nomor part customer → item internal.
- **Suppliers** (Supplier) — Data supplier.
- **Process Types** (Jenis Proses) — Jenis proses operasi (blanking, bending, inspeksi, …).
- **Routings** (Routing) — Urutan operasi per item dan plant (berversi, disetujui orang kedua).
- **BOMs** (BOM) — Kebutuhan bahan per pcs (berversi, disetujui orang kedua).
- **Conversion Data** (Data Konversi) — Berat per pcs dan konversi coil / sheet → pcs (berversi).
- **Planning Parameters** (Parameter Perencanaan) — Lead time dan safety stock per item dan plant.
- **Import** — Impor master data dari template Excel.
- **Exports** (Export) — File Excel hasil ekspor Anda (24 jam).
- **Calendars** (Kalender) — Jam shift dan hari kerja plant (hanya lihat).

**Administration** (Administrasi)

- **Self-Approvals** (Persetujuan Sendiri) — Daftar keputusan Supervisor atas buatannya sendiri selama mode operator tunggal (D-167), untuk ditinjau.
- **Company** (Perusahaan) — Data perusahaan.

## Langkah kerja

1. Advanced → Inventory → Stock Overview / Movement Ledger → pantau stok dan pergerakan.
   - Kolom **Owner** menunjukkan **Company** atau kode customer. Pakai filter **Owner** (Company atau satu customer) untuk melihat bahan per pemilik. Pemilik lot tidak bisa diubah; koreksi lewat reversal dokumen asal.
   - Part dengan beberapa proses punya stok **Semi-finished** (Setengah jadi) berkode `<kode part>-<proses>`. Di Part Stock tampil di kolom sendiri, tidak termasuk FG. Hitungan fisik yang **kurang** di rak dikoreksi lewat Adjustments; yang **lebih** tidak menambah stok otomatis.
2. Advanced → Inventory → Adjustments → ajukan koreksi stok dengan alasan (disetujui CSA).
   - Saat go-live: Advanced → Inventory → Opening Balance → **New opening balance**, satu baris per lot / coil / bundel (RM dan blank ke rak RM, FG ke rak FG). Disetujui CSA; lot baru dibuat saat disetujui. Item yang sudah punya transaksi lain di plant itu dikoreksi lewat Adjustments.
3. Advanced → Inventory → Reversals → setujui pembatalan dokumen yang diajukan orang lain.
4. Advanced → Materials → Return to Sender → buka permintaan MAT → cocokkan barang fisik, qty, dan tujuan → **Approve** atau **Reject** dengan alasan. Setelah disetujui terbit nomor `RTS-…` dan stok berkurang.
5. Advanced → Inventory → Period Close → ajukan tutup buku bulanan (disetujui CSA).
6. Advanced → PPIC / Planning → WO Close Exceptions → setujui sisa bahan dibuang ke scrap.

Menu Master Data hanya untuk dilihat; perubahannya oleh **Supervisor** (D-128).

## Persetujuan

- Koreksi dan tutup buku yang Anda ajukan disetujui CSA.

Kembali ke [Panduan Pengguna](README.md).

## Reconciliation Cases (M5 langkah 9b)

- Sama seperti CSA: **Close case** atau **Send back** untuk case *Waiting for decision*; penjelas tidak memutuskan sendiri. Bila terbukti kehilangan material, buat **Stock Adjustment** (dua orang) dulu; case *Actual material loss* menyebut nomornya.
