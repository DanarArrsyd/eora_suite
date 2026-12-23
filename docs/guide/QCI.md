# Quality Inspector (QCI)

Memeriksa bahan masuk dan hasil produksi.

## Menu Anda

**Materials** (Bahan)

- **Incoming Release** (Pelolosan Bahan Masuk) — Pelepasan bahan yang menunggu inspeksi masuk.

**Quality** (Kualitas)

- **Pending QC Queue** (Antrean QC) — Hasil produksi yang menunggu keputusan QC.
- **Dispositions** (Keputusan QC) — Keputusan QC (release, hold, rework, reject) dan release di luar kebijakan.
- **FG Back to Repair** (Tarik FG ke Repair) — Menarik barang jadi yang rusak dari gudang FG ke area repair.

**Inventory** (Persediaan)

- **Part Stock** (Stok Part) — Satu baris per part: spec bahan, bahan baku, di produksi, tunggu QC, repair dan FG. Cari dengan nama, no. part, ID atau bahan.
- **Reversals** (Reversal) — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.

**Delivery** (Pengiriman)

- **Customer Findings** (Temuan Customer) — Laporan temuan customer per part, bulan, dan alasan (bisa diekspor).

**Traceability** (Ketertelusuran)

- **Reconciliation Cases** (Kasus Rekonsiliasi) — Kasus selisih bahan dan hasil: penjelasan, bukti, dan keputusannya (hanya lihat).

## Langkah kerja

1. Materials → Incoming Release → lepas bahan yang lolos inspeksi masuk.
2. Quality → Pending QC Queue → buka lot → **Release / Hold / Rework / Reject** (Loloskan / Hold / Rework / Reject) dengan qty.
3. Release di luar kebijakan (mis. dari Reject) → ajukan, disetujui QCS.
4. Barang retur customer muncul di Pending QC Queue dengan status **Hold**: yang bisa diperbaiki → **Rework**; yang jelek → **Reject**; yang masih bagus → isi qty dan alasan di *Ask a release out of policy* (Minta pelolosan di luar kebijakan) → **Ask release** (Minta pelolosan). Keputusan ini tidak mengubah hasil WO asalnya.
5. **Rework** mengirim barang ke area repair, **Reject** ke NG area. Kalau plant punya lebih dari satu area, pilihannya muncul di bawah qty; biarkan bila area biasanya sudah benar.
6. Barang yang sudah direpair kembali ke Pending QC Queue. Bila muncul *Goods of different origin lie here* (Di sini ada barang dari asal yang berbeda), putuskan per kelompok: barang retur dulu, lalu hasil repair, lalu barang produksi. Barang **retur** yang sudah direpair tidak bisa di-release langsung: isi *Ask the release of returned goods* (Minta pelolosan barang retur), disetujui QCS.
7. Barang rusak ditemukan di gudang FG → Quality → **FG Back to Repair** (Tarik FG ke Repair) → **New request** (Tambah permintaan) → pilih stok, qty dan alasan → **Request repair** (Minta repair). Hanya stok yang tidak dipegang delivery; yang sudah dialokasikan atau di-pick harus dilepas dulu. Belum ada yang bergerak sampai QCS menyetujui.

## Persetujuan

- Release di luar kebijakan dan penarikan FG ke repair disetujui QCS.
- Yang memposting repair suatu lot tidak bisa me-release lot itu.

Kembali ke [Panduan Pengguna](README.md).
