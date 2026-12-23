# Materials PIC (MAT)

Mengurus bahan baku: kedatangan, penerimaan, pengeluaran ke produksi, dan pengembalian.

## Menu Anda

**PPIC / Planning** (PPIC / Perencanaan)

- **MRP Results** (Hasil MRP) — Hasil MRP: planned work order dan daftar kekurangan bahan; rilis planned order ke WO.
- **Work Orders** (Work Order) — Work order: Draft, minta rilis, rilis (orang kedua), tutup.

**Materials** (Bahan)

- **Inbound Schedule** (Jadwal Kedatangan) — Jadwal kedatangan bahan dari supplier.
- **RM Receipts** (Penerimaan Bahan Baku) — Penerimaan bahan baku dari supplier.
- **Material Issue** (Pengeluaran Bahan) — Pengeluaran bahan ke work center untuk WO yang sudah dirilis.
- **Material Return** (Pengembalian Bahan) — Pengembalian sisa bahan dari produksi ke gudang.
- **Return to Sender** (Retur ke Pengirim) — Bahan cacat dikembalikan ke supplier atau customer pemiliknya, disetujui INV.
- **Material Lots** (Lot Bahan) — Lot bahan per lokasi dan status; split lot (sisa / potongan).

**Inventory** (Persediaan)

- **Part Stock** (Stok Part) — Satu baris per part: spec bahan, bahan baku, di produksi, tunggu QC, repair dan FG. Cari dengan nama, no. part, ID atau bahan.
- **Stock Overview** (Ringkasan Stok) — Stok per lokasi, lot, dan status.
- **Material at Production** (Bahan di Produksi) — Bahan yang ada di work center dan belum dipakai / dikembalikan.
- **Reversals** (Reversal) — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.

**Traceability** (Ketertelusuran)

- **Reconciliation Cases** (Kasus Rekonsiliasi) — Kasus selisih bahan dan hasil: penjelasan, bukti, dan keputusannya (hanya lihat).

**Master Data**

- **Calendars** (Kalender) — Jam shift dan hari kerja plant (hanya lihat).

Master data (item, supplier, satuan) diubah oleh **Supervisor** (D-128); minta ke Supervisor bila ada bahan atau supplier baru.

## Langkah kerja

1. Materials → Inbound Schedule → catat jadwal kedatangan dari supplier.
   - Isi **Material owner** (Pemilik bahan) = customer bila yang datang bahan milik customer (mis. coil kiriman OEM-A); Company untuk bahan beli. MRP langsung menghitungnya sebagai bahan customer itu. Owner masih bisa diganti selama belum ada penerimaan dari line itu.
2. Materials → RM Receipts → terima bahan (lot supplier, qty); bahan yang perlu inspeksi menunggu Incoming Release.
   - Pilih **Material owner**: **Company (purchased material)** (Perusahaan (bahan yang dibeli)) untuk bahan yang dibeli perusahaan, atau customer bila bahan dikirim/dimiliki customer (mis. DPM). **Supplier** tetap pihak yang mengirim. Bahan customer harus item yang di-track per lot; nomor lot menjadi `RM-{kode pemilik}-{DDMMYY}-{urut}`.
   - Penerimaan dari inbound line milik customer harus memakai owner yang sama dengan line-nya.
3. PPIC → MRP Results → lihat **Material shortages** (Kekurangan bahan): tanggal butuh, tanggal harus pesan.
   - Kolom **Action** (Tindakan): **Customer to supply** (Dipasok customer) = bahan customer (kolom **Customer**) kurang dan bahan perusahaan tidak boleh menambal; minta customer mengirim. **Company to buy** (Dibeli perusahaan) = perusahaan yang membeli. EORA tidak membuat PO.
4. Materials → Material Issue → keluarkan bahan untuk WO yang sudah dirilis ke work center-nya.
   - Pilihan lot hanya menampilkan lot **Company** dan lot milik customer WO tersebut. Satu posting produksi memakai bahan satu pemilik saja.
5. Materials → Material Return → terima sisa bahan yang dikembalikan produksi (timbang / hitung).
6. Bahan cacat (penyok, karat, spec salah): Materials → **Return to Sender** (Retur ke Pengirim) → **New return** (Tambah retur) → pilih baris stok → cek **Returned to** (Dikirim ke) → isi qty dan alasan → **Request return** (Minta retur). Stok baru berkurang setelah INV menyetujui.
   - Tujuan ditentukan lot: bahan milik customer hanya bisa kembali ke customer itu; bahan Company ke supplier di receipt-nya. Bila EORA tidak punya receipt-nya (opening balance atau item tanpa lot), pilih supplier sendiri.
   - Bahan yang sudah di produksi dikembalikan dulu ke gudang lewat Material Return.
   - Penggantinya diterima sebagai **RM Receipt baru** (lot baru).

## Persetujuan

- Retur ke pengirim disetujui INV; Anda tidak bisa menyetujui permintaan sendiri.
- Pembatalan dokumen yang salah lewat Inventory → Reversals, disetujui INV / CSA.

Kembali ke [Panduan Pengguna](README.md).
