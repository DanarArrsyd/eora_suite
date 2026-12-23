# Auditor / Viewer (AUD)

Melihat semua data untuk audit; tidak menginput apa pun.

## Menu Anda

**Demand** (Permintaan)

- **Sales Orders** (Sales Order) — Sales Order dari PO customer beserta jadwal kirimnya; revisi jadwal kirim.
- **Forecast** — Perkiraan kebutuhan per part customer per minggu; versi aktif dipakai MPS.

**PPIC / Planning** (PPIC / Perencanaan)

- **Master Production Schedule** (Jadwal Induk Produksi (MPS)) — Rencana produksi per minggu (12 minggu); dihitung, disubmit, disetujui.
- **MRP Results** (Hasil MRP) — Hasil MRP: planned work order dan daftar kekurangan bahan; rilis planned order ke WO.
- **Work Orders** (Work Order) — Work order: Draft, minta rilis, rilis (orang kedua), tutup.
- **WO Close Exceptions** (Pengecualian Tutup WO) — Sisa bahan di produksi yang dibuang ke scrap agar WO bisa ditutup.
- **SPK Line** — SPK per line per hari: WO, proses, mesin, qty dan prioritas (hanya lihat).
- **Daily Recovery Planner** (Rencana Recovery Harian) — Rencana produksi harian untuk mengejar jadwal kirim (hanya lihat).

**Materials** (Bahan)

- **Inbound Schedule** (Jadwal Kedatangan) — Jadwal kedatangan bahan dari supplier.
- **RM Receipts** (Penerimaan Bahan Baku) — Penerimaan bahan baku dari supplier.
- **Incoming Release** (Pelolosan Bahan Masuk) — Pelepasan bahan yang menunggu inspeksi masuk.
- **Material Issue** (Pengeluaran Bahan) — Pengeluaran bahan ke work center untuk WO yang sudah dirilis.
- **Material Return** (Pengembalian Bahan) — Pengembalian sisa bahan dari produksi ke gudang.
- **Return to Sender** (Retur ke Pengirim) — Bahan cacat dikembalikan ke supplier atau customer pemiliknya, disetujui orang kedua.
- **Material Lots** (Lot Bahan) — Lot bahan per lokasi dan status; split lot (sisa / potongan).

**Production** (Produksi)

- **Production Runs** (Run Produksi) — Membuka, mencatat, dan menutup run produksi per WO dan work center.
- **Production Postings** (Posting Produksi) — Riwayat posting produksi (konsumsi, hasil, scrap).
- **Unplanned Output** (Hasil Tanpa WO) — Laporan hasil produksi tanpa work order dan pemeriksaannya (hanya lihat).
- **Rework Orders** (Rework Order) — Order repair dan hasilnya (hanya lihat).

**Quality** (Kualitas)

- **Pending QC Queue** (Antrean QC) — Hasil produksi yang menunggu keputusan QC.
- **Dispositions** (Keputusan QC) — Keputusan QC (release, hold, rework, reject) dan release di luar kebijakan.
- **FG Back to Repair** (Tarik FG ke Repair) — Penarikan barang jadi yang rusak ke area repair (hanya lihat).

**Inventory** (Persediaan)

- **Part Stock** (Stok Part) — Satu baris per part: spec bahan, bahan baku, di produksi, tunggu QC, repair dan FG, dengan kanban hari ini dan sisanya. Cari dengan nama, no. part, ID atau bahan.
- **Stock Overview** (Ringkasan Stok) — Stok per lokasi, lot, dan status.
- **Material at Production** (Bahan di Produksi) — Bahan yang ada di work center dan belum dipakai / dikembalikan.
- **Movement Ledger** (Ledger Pergerakan) — Semua pergerakan stok, terbaru di atas.
- **Adjustments** (Koreksi Stok) — Koreksi stok dengan alasan, disetujui orang kedua.
- **Reversals** (Reversal) — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.
- **Period Close** (Tutup Periode) — Tutup / buka kembali periode stok bulanan.

**Warehouse** (Gudang)

- **FG Receipt** (Penerimaan FG) — Penerimaan barang jadi (sudah QC release) ke rak FG.

**Delivery** (Pengiriman)

- **Allocation & Pick** (Alokasi & Pick) — Alokasi FG ke jadwal kirim dan pick ke staging.
- **Shipments** (Surat Jalan) — Pengiriman barang yang sudah di staging ke customer.
- **Customer Returns** (Retur Customer) — Barang yang dikembalikan customer dan kewajiban gantinya.
- **Customer Findings** (Temuan Customer) — Laporan temuan customer per part, bulan, dan alasan (bisa diekspor).

**Traceability** (Ketertelusuran)

- **Backward Trace** (Lacak Mundur) — Telusur mundur: lot / pengiriman → bahan asal.
- **Forward Trace** (Lacak Maju) — Telusur maju: lot bahan → produk dan pengiriman.
- **Reconciliation Cases** (Kasus Rekonsiliasi) — Kasus selisih bahan dan hasil: penjelasan, bukti, dan keputusannya (hanya lihat).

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
- **Exports** (Export) — File Excel hasil ekspor Anda (24 jam).
- **Calendars** (Kalender) — Jam shift dan hari kerja plant (hanya lihat).

**Administration** (Administrasi)

- **Company** (Perusahaan) — Data perusahaan.
- **Users** (User) — Undang user dan beri role.
- **Roles & Permissions** (Role & Izin) — Role dan siapa yang memegangnya.
- **Single-Operator Mode** (Mode Operator Tunggal) — Lihat apakah Supervisor sedang boleh menyetujui buatannya sendiri (D-167); hanya Supervisor yang mengubahnya.
- **Self-Approvals** (Persetujuan Sendiri) — Daftar keputusan Supervisor atas buatannya sendiri selama mode operator tunggal, untuk ditinjau.

## Langkah kerja

1. Buka menu mana pun untuk melihat daftar dan detail; ekspor daftar ke Excel dari tombol Export.
2. Traceability → Backward / Forward Trace untuk menelusuri lot dan pengiriman.

Kembali ke [Panduan Pengguna](README.md).
