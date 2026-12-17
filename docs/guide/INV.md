# Inventory Controller (INV)

Menjaga kebenaran stok: koreksi, reversal, tutup buku, dan pengawasan menyeluruh.

## Menu Anda

**PPIC / Planning**

- **MRP Results** — Hasil MRP: planned work order dan daftar kekurangan bahan; rilis planned order ke WO.
- **Work Orders** — Work order: Draft, minta rilis, rilis (orang kedua), tutup.
- **WO Close Exceptions** — Sisa bahan di produksi yang dibuang ke scrap agar WO bisa ditutup.

**Materials**

- **Inbound Schedule** — Jadwal kedatangan bahan dari supplier.
- **RM Receipts** — Penerimaan bahan baku dari supplier.
- **Incoming Release** — Pelepasan bahan yang menunggu inspeksi masuk.
- **Material Issue** — Pengeluaran bahan ke work center untuk WO yang sudah dirilis.
- **Material Return** — Pengembalian sisa bahan dari produksi ke gudang.
- **Return to Sender** — Permintaan mengembalikan bahan cacat ke pengirimnya; Anda menyetujui atau menolak.
- **Material Lots** — Lot bahan per lokasi dan status; split lot (sisa / potongan).

**Production**

- **Production Runs** — Membuka, mencatat, dan menutup run produksi per WO dan work center.
- **Production Postings** — Riwayat posting produksi (konsumsi, hasil, scrap).

**Quality**

- **Pending QC Queue** — Hasil produksi yang menunggu keputusan QC.
- **Dispositions** — Keputusan QC (release, hold, rework, reject) dan release di luar kebijakan.

**Inventory**

- **Stock Overview** — Stok per lokasi, lot, dan status.
- **Material at Production** — Bahan yang ada di work center dan belum dipakai / dikembalikan.
- **Movement Ledger** — Semua pergerakan stok, terbaru di atas.
- **Adjustments** — Koreksi stok dengan alasan, disetujui orang kedua.
- **Opening Balance** — Stok awal saat go-live (RM, blank, FG), banyak baris sekaligus, disetujui orang kedua.
- **Reversals** — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.
- **Period Close** — Tutup / buka kembali periode stok bulanan.

**Warehouse**

- **FG Receipt** — Penerimaan barang jadi (sudah QC release) ke rak FG.

**Delivery**

- **Allocation & Pick** — Alokasi FG ke jadwal kirim dan pick ke staging.
- **Shipments** — Pengiriman barang yang sudah di staging ke customer.
- **Customer Findings** — Laporan temuan customer per part, bulan, dan alasan (bisa diekspor).

**Traceability**

- **Backward Trace** — Telusur mundur: lot / pengiriman → bahan asal.
- **Forward Trace** — Telusur maju: lot bahan → produk dan pengiriman.

**Master Data**

- **Plants & Warehouses** — Plant, gudang, dan lokasi.
- **Work Centers** — Lini / cell produksi, mesin, dies.
- **Items** — Part dan material.
- **Units & Conversions** — Satuan dan konversi satuan per item.
- **Customers** — Data customer.
- **Customer Part Mapping** — Nomor part customer → item internal.
- **Suppliers** — Data supplier.
- **Process Types** — Jenis proses operasi (blanking, bending, inspeksi, …).
- **Routings** — Urutan operasi per item dan plant (berversi, disetujui orang kedua).
- **BOMs** — Kebutuhan bahan per pcs (berversi, disetujui orang kedua).
- **Conversion Data** — Berat per pcs dan konversi coil / sheet → pcs (berversi).
- **Planning Parameters** — Lead time dan safety stock per item dan plant.
- **Import** — Impor master data dari template Excel.
- **Exports** — File Excel hasil ekspor Anda (24 jam).

**Administration**

- **Self-Approvals** — Daftar keputusan Supervisor atas buatannya sendiri selama mode operator tunggal (D-167), untuk ditinjau.
- **Company** — Data perusahaan.

## Langkah kerja

1. Inventory → Stock Overview / Movement Ledger → pantau stok dan pergerakan.
   - Kolom **Owner** menunjukkan **Company** atau kode customer. Pakai filter **Owner** (Company atau satu customer) untuk melihat bahan per pemilik. Pemilik lot tidak bisa diubah; koreksi lewat reversal dokumen asal.
2. Inventory → Adjustments → ajukan koreksi stok dengan alasan (disetujui CSA).
   - Saat go-live: Inventory → Opening Balance → **New opening balance**, satu baris per lot / coil / bundel (RM dan blank ke rak RM, FG ke rak FG). Disetujui CSA; lot baru dibuat saat disetujui. Item yang sudah punya transaksi lain di plant itu dikoreksi lewat Adjustments.
3. Inventory → Reversals → setujui pembatalan dokumen yang diajukan orang lain.
4. Materials → Return to Sender → buka permintaan MAT → cocokkan barang fisik, qty, dan tujuan → **Approve** atau **Reject** dengan alasan. Setelah disetujui terbit nomor `RTS-…` dan stok berkurang.
5. Inventory → Period Close → ajukan tutup buku bulanan (disetujui CSA).
6. PPIC → WO Close Exceptions → setujui sisa bahan dibuang ke scrap.

Menu Master Data hanya untuk dilihat; perubahannya oleh **Supervisor** (D-128).

## Persetujuan

- Koreksi dan tutup buku yang Anda ajukan disetujui CSA.

Kembali ke [Panduan Pengguna](README.md).

## Reconciliation Cases (M5 langkah 9b)

- Sama seperti CSA: **Close case** atau **Send back** untuk case *Waiting for decision*; penjelas tidak memutuskan sendiri. Bila terbukti kehilangan material, buat **Stock Adjustment** (dua orang) dulu; case *Actual material loss* menyebut nomornya.
