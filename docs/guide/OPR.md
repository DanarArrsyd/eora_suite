# Production Operator (OPR)

Membantu pencatatan produksi di lini.

## Menu Anda

**PPIC / Planning**

- **Work Orders** — Work order: Draft, minta rilis, rilis (orang kedua), tutup.

**Materials**

- **Material Return** — Pengembalian sisa bahan dari produksi ke gudang.
- **Material Lots** — Lot bahan per lokasi dan status; split lot (sisa / potongan).

**Production**

- **Production Runs** — Membuka, mencatat, dan menutup run produksi per WO dan work center.
- **Production Postings** — Riwayat posting produksi (konsumsi, hasil, scrap).
- **Unplanned Output** — Melaporkan hasil produksi yang dibuat tanpa work order.

**Inventory**

- **Material at Production** — Bahan yang ada di work center dan belum dipakai / dikembalikan.

## Langkah kerja

1. Production → Production Runs → lihat run yang berjalan. Hasil produksi diposting oleh Production Leader (PRL); kecuali hasil tanpa work order (langkah 3).
2. Inventory → Material at Production → cek bahan yang ada di work center.
3. Ada hasil produksi tanpa work order (sisa bahan, trial, permintaan customer mendesak, pengganti NG)? Production → **Unplanned Output** → **Report unplanned output**, bisa dari HP:
   1. Pilih **Work center** dan **Part**. Hanya part dengan BOM dan routing yang sudah disetujui yang muncul; bila part Anda tidak ada, hubungi PPC.
   2. Pilih alasan di **Why without a work order**; untuk *Other*, tulis penjelasannya di Note.
   3. Isi **Good**, **NG rework**, **NG reject**. Untuk part RH/LH, isi hasil kedua part.
   4. **Material used**: pilih bahan dan lot yang dipakai, cara ukurnya, angkanya, dan buktinya (mis. *Scale S-01*). Bahan harus sudah ada di work center itu untuk WO lain yang masih jalan. Sisanya tetap milik WO itu.
   5. Isi scrap, atau centang **There was no scrap** → **Report output**.
   6. Bila pcs lebih banyak dari yang mungkin dari bahannya, EORA meminta alasannya. Isi, lalu kirim lagi.
4. Hasil langsung terposting dan masuk QC seperti biasa. PPC atau Production Leader lain memeriksa laporan Anda paling lambat 2 hari kerja; Anda mendapat pesan **Accepted** atau **Correction needed** di lonceng.

Kembali ke [Panduan Pengguna](README.md).
