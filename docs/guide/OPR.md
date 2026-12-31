# Production Operator (OPR)

Membantu pencatatan produksi di lini.

## Menu Anda

**Daily Work → Part Stock** (Kerja Harian → Stok Part)

- **Part Stock** (Stok Part) — Satu baris per part: spec bahan, bahan baku, di produksi, tunggu QC, repair dan FG. Cari dengan nama, no. part, ID atau bahan.

**Daily Work → Production** (Kerja Harian → Produksi)

- **Production** (Produksi) — Baris SPK hari itu: ambil material, mulai, isi hasil.

**Advanced → PPIC / Planning** (Lanjutan → PPIC / Perencanaan)

- **Work Orders** (Work Order) — Work order: Draft, minta rilis, rilis (orang kedua), tutup.

**Advanced → Materials** (Lanjutan → Bahan)

- **Material Return** (Pengembalian Bahan) — Pengembalian sisa bahan dari produksi ke gudang.
- **Material Lots** (Lot Bahan) — Lot bahan per lokasi dan status; split lot (sisa / potongan).

**Advanced → Production** (Lanjutan → Produksi)

- **Production Runs** (Run Produksi) — Membuka, mencatat, dan menutup run produksi per WO dan work center.
- **Production Postings** (Posting Produksi) — Riwayat posting produksi (konsumsi, hasil, scrap).
- **Unplanned Output** (Hasil Tanpa WO) — Melaporkan hasil produksi yang dibuat tanpa work order.
- **Count Differences** (Selisih Hitung) — Selisih hitung barang antar proses per tanggal, dan alasannya.

**Advanced → Inventory** (Lanjutan → Persediaan)

- **Material at Production** (Bahan di Produksi) — Bahan yang ada di work center dan belum dipakai / dikembalikan.

## Langkah kerja

1. Daily Work → **Production** (Produksi) → lihat baris SPK hari ini: mesin, rencana, sisa, bahan di line dan statusnya. Hasil produksi diisi oleh Production Leader (PRL); kecuali hasil tanpa work order (langkah 3).
   - Part dengan beberapa proses punya satu baris per proses. **Waiting for** (Menunggu) berarti hasil proses sebelumnya belum ada di line; **Reported at** (Dilaporkan di) berarti hasilnya dicatat di proses yang disebut.
2. Advanced → Inventory → Material at Production → cek bahan yang ada di work center.
3. Ada hasil produksi tanpa work order (sisa bahan, trial, permintaan customer mendesak, pengganti NG)? Advanced → Production → **Unplanned Output** (Hasil Tanpa WO) → **Report unplanned output** (Laporkan hasil tanpa WO), bisa dari HP:
   1. Pilih **Work center** dan **Part**. Hanya part dengan BOM dan routing yang sudah disetujui yang muncul; bila part Anda tidak ada, hubungi PPC.
      - Part yang dikerjakan di beberapa line tampil tetapi tidak bisa dipilih. Minta PPC membuat work order, lalu hasil tiap proses dicatat di sana.
   2. Pilih alasan di **Why without a work order** (Kenapa tanpa work order); untuk *Other* (Lainnya), tulis penjelasannya di Note.
   3. Isi **Good**, **NG rework**, **NG reject**. Untuk part RH/LH, isi hasil kedua part.
      - Part dengan beberapa proses di line ini: centang **All processes are finished** (Semua proses sudah selesai) hanya bila semua proses yang disebut memang sudah dikerjakan.
   4. **Material used** (Bahan terpakai): pilih bahan dan lot yang dipakai, cara ukurnya, angkanya, dan buktinya (mis. *Scale S-01*). Bahan harus sudah ada di work center itu untuk WO lain yang masih jalan. Sisanya tetap milik WO itu.
   5. Isi scrap, atau centang **There was no scrap** (Tidak ada scrap) → **Report output** (Laporkan hasil).
   6. Bila pcs lebih banyak dari yang mungkin dari bahannya, EORA meminta alasannya. Isi, lalu kirim lagi.
4. Hasil langsung terposting dan masuk QC seperti biasa. PPC atau Production Leader lain memeriksa laporan Anda paling lambat 2 hari kerja; Anda mendapat pesan **Accepted** (Diterima) atau **Correction needed** (Perlu koreksi) di lonceng.

Kembali ke [Panduan Pengguna](README.md).
