# Delivery (DLV)

Mencatat permintaan customer (Sales Order, PO, kanban/jadwal kirim, forecast) dan mengatur pengiriman ke customer.

## Menu Anda

**Daily Work → Part Stock** (Kerja Harian → Stok Part)

- **Part Stock** (Stok Part) — Satu baris per part: spec bahan, bahan baku, di produksi, tunggu QC, repair dan FG, dengan kanban hari ini dan sisanya. Cari dengan nama, no. part, ID atau bahan.

**Daily Work → Kanban** (Kerja Harian → Kanban)

- **Kanban** — Tabel kanban customer per part per tanggal: isi, revisi, atau tempel dari Excel.

**Daily Work → Ship** (Kerja Harian → Kirim)

- **Ship** (Kirim) — Kirim kanban yang jatuh tempo sekali posting: pilih customer, cek qty dan lot, isi kendaraan.

**Advanced → Demand** (Lanjutan → Permintaan)

- **Sales Orders** (Sales Order) — Sales Order dari PO customer beserta jadwal kirimnya (kanban / delivery schedule); revisi jadwal kirim.
- **Forecast** — Perkiraan kebutuhan per part customer per minggu; versi aktif dipakai MPS.

**Advanced → Inventory** (Lanjutan → Persediaan)

- **Stock Overview** (Ringkasan Stok) — Stok per lokasi, lot, dan status.
- **Reversals** (Reversal) — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.

**Advanced → Delivery** (Lanjutan → Pengiriman)

- **Allocation & Pick** (Alokasi & Pick) — Alokasi FG ke jadwal kirim dan pick ke staging.
- **Shipments** (Surat Jalan) — Pengiriman barang yang sudah di staging ke customer.
- **Customer Returns** (Retur Customer) — Barang yang dikembalikan customer dan kewajiban gantinya.
- **Customer Findings** (Temuan Customer) — Laporan temuan customer per part, bulan, dan alasan (bisa diekspor).

## Langkah kerja

1. Daily Work → **Kanban** → pilih customer dan bulan → isi qty per tanggal → **Save** (Simpan).
   - Part baru atau PO baru: **Add part** (Tambah part) → pilih part → isi nomor PO. Cukup sekali; kanban berikutnya memakai baris yang sama.
   - Dari Excel: **Paste from Excel** (Tempel dari Excel) → tempel sel beserta judul PART NO dan tanggal 1–31 → periksa hasilnya → **Use in the table** (Pakai di tabel) → **Save**. Sel kosong tidak menghapus kanban; tulis 0 untuk menghapus.
   - Mengubah kanban yang sudah ada meminta satu alasan per simpan. Qty tidak bisa di bawah yang sudah terkirim, dan tanggal yang barangnya sudah dialokasikan harus dilepas dulu.
   - Bila orang lain mengubah tanggal yang sama lebih dulu, simpan ditolak. **Load again** (Muat ulang) menunjukkan qty terbarunya; **Keep my quantities** (Pakai qty saya) hanya bila qty Anda memang yang benar.
   - Bila shipment di-reversal setelah kanbannya direvisi atau ditutup, isi lagi qty yang masih harus dikirim di Kanban: qty lama tidak terbuka sendiri.
   - Hari yang sudah lewat hanya bisa dilihat.

   Order dengan rincian lain: Advanced → Demand → Sales Orders → **New sales order** (Tambah sales order) → pilih customer dan plant → tambah line (part customer, nomor PO dan line PO, jadwal kirim per tanggal) → **Confirm order** (Konfirmasi sales order). Jadwal yang sudah Firm diubah lewat **Revise** (Revisi) dengan alasan; dibatalkan dengan alasan.
2. Advanced → Demand → Forecast → versi baru per customer → isi qty per minggu → **Activate** (Aktifkan). Versi aktif langsung dipakai planner di MPS.
3. Daily Work → **Ship** (Kirim) → pilih customer. Yang telat dan yang jatuh tempo hari ini sudah terisi dari lot terlama.
   - Betulkan qty sesuai barang yang naik mobil. Kosongkan yang tidak dikirim.
   - Lot yang naik berbeda: buka **Lots** (Lot) di baris itu, isi qty per lot.
   - Isi kendaraan dan sopir → **Ship** → periksa totalnya → **Ship**. Alokasi, pick dan surat jalan tercatat sekaligus.
   - Bila ditolak, tidak ada yang tercatat. Pesannya menyebut part dan jumlah yang ada; betulkan lalu kirim lagi.
   - Salah kirim: minta reversal surat jalannya. Barangnya kembali ke staging dan diusulkan lebih dulu di layar ini.
4. Memesan stok sebelum hari kirim: Advanced → Delivery → Allocation & Pick → alokasikan FG ke jadwal kirim.
5. Advanced → Inventory → Stock Overview → cek stok FG yang tersedia.

## Retur dan tukar guling

1. Barang kembali dari customer: Advanced → Delivery → Customer Returns → **Receive return** (Terima retur) → pilih customer, surat jalan (`SHP-…`), item → isi qty per lot dan alasan → **Receive return**. Barang masuk area QC dengan status Hold. Kanban yang sudah terkirim tidak berubah; EORA membuka **kewajiban ganti**.
2. Kirim pengganti: buka retur itu → **Allocate & pick** (Alokasi & pick) → alokasikan FG → FGW pick ke staging → Advanced → Delivery → Shipments → **Ship** → **Ships** (Yang dikirim) = *Replacements of returns* (Barang pengganti retur). Boleh bertahap; tidak bisa melebihi sisa kewajiban.
3. Tanggal ganti berubah: isi **New replace-by date** (Tenggat ganti baru) → **Change date** (Ubah tanggal). Planner langsung melihatnya sebagai kebutuhan.
4. Customer tidak minta ganti: isi alasan → **Ask to cancel** (Minta pembatalan). CSA yang memutuskan.

## Persetujuan

- Sales Order dan forecast tidak perlu penyetuju kedua: Anda sendiri yang confirm / activate.
- Pembatalan kewajiban ganti disetujui CSA.
- Surat jalan yang barangnya sudah diretur tidak bisa di-reversal sebelum returnya di-reversal.
- Shipment yang salah dibetulkan lewat Reversals, disetujui INV / CSA.

Bila Anda juga memegang FG Warehouse (FGW), menu Anda adalah gabungan keduanya.

Kembali ke [Panduan Pengguna](README.md).
