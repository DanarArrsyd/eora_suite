# Quality Inspector (QCI)

Memeriksa bahan masuk dan hasil produksi.

## Menu Anda

**Daily Work → Part Stock** (Kerja Harian → Stok Part)

- **Part Stock** (Stok Part) — Satu baris per part: spec bahan, bahan baku, di produksi, tunggu QC, repair dan FG. Cari dengan nama, no. part, ID atau bahan.

**Daily Work → Incoming Material** (Kerja Harian → Material Masuk)

- **Incoming Material** (Material Masuk) — Kedatangan yang ditunggu, bahan yang menunggu diloloskan, dan penerimaan terakhir, dalam satu layar.

**Daily Work → QC** (Kerja Harian → QC)

- **Pending QC Queue** (Antrean QC) — Hasil produksi yang menunggu keputusan QC.
- **Dispositions** (Keputusan QC) — Keputusan QC (release, hold, rework, reject) dan release di luar kebijakan.

**Advanced → Materials** (Lanjutan → Bahan)

- **Incoming Release** (Pelolosan Bahan Masuk) — Pelepasan bahan yang menunggu inspeksi masuk.

**Advanced → Quality** (Lanjutan → Kualitas)

- **FG Back to Repair** (Tarik FG ke Repair) — Menarik barang jadi yang rusak dari gudang FG ke area repair.

**Advanced → Inventory** (Lanjutan → Persediaan)

- **Reversals** (Reversal) — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.

**Advanced → Delivery** (Lanjutan → Pengiriman)

- **Customer Findings** (Temuan Customer) — Laporan temuan customer per part, bulan, dan alasan (bisa diekspor).

**Advanced → Traceability** (Lanjutan → Ketertelusuran)

- **Reconciliation Cases** (Kasus Rekonsiliasi) — Kasus selisih bahan dan hasil: penjelasan, bukti, dan keputusannya (hanya lihat).

## Langkah kerja

1. Daily Work → **Incoming Material** (Material Masuk) → **Waiting for release** (Menunggu diloloskan) → **Release** (Loloskan) untuk bahan yang lolos inspeksi masuk. Sebagian lot saja: **Release part of a lot** (Loloskan sebagian lot).
2. Daily Work → QC → Pending QC Queue → buka lot → **Release / Hold / Rework / Reject** (Loloskan / Hold / Rework / Reject) dengan qty. Bila di sebelah Release tertulis *goes into FG stock* (langsung masuk stok FG), yang lolos langsung menjadi stok FG dan bisa dikirim.
   - Salah putus: Advanced → Inventory → Reversals → isi nomor `QCD-…` atau `FGR-…`. Keputusan dan penerimaan FG dibatalkan sekaligus setelah QCS menyetujui. Tidak bisa lagi bila barangnya sudah dipindah, dialokasikan atau dikirim.
   - Part dengan beberapa proses hanya masuk antrean ini setelah proses terakhirnya. NG di proses sebelumnya masuk area repair atau NG area, dan setelah direpair kembali ke prosesnya, bukan ke antrean QC.
3. Release di luar kebijakan (mis. dari Reject) → ajukan, disetujui QCS.
4. Barang retur customer muncul di Pending QC Queue dengan status **Hold**: yang bisa diperbaiki → **Rework**; yang jelek → **Reject**; yang masih bagus → isi qty dan alasan di *Ask a release out of policy* (Minta pelolosan di luar kebijakan) → **Ask release** (Minta pelolosan). Keputusan ini tidak mengubah hasil WO asalnya.
5. **Rework** mengirim barang ke area repair, **Reject** ke NG area. Kalau plant punya lebih dari satu area, pilihannya muncul di bawah qty; biarkan bila area biasanya sudah benar.
6. Barang yang sudah direpair kembali ke Pending QC Queue. Bila muncul *Goods of different origin lie here* (Di sini ada barang dari asal yang berbeda), putuskan per kelompok: barang retur dulu, lalu hasil repair, lalu barang produksi. Barang **retur** yang sudah direpair tidak bisa di-release langsung: isi *Ask the release of returned goods* (Minta pelolosan barang retur), disetujui QCS.
7. Barang rusak ditemukan di gudang FG → Advanced → Quality → **FG Back to Repair** (Tarik FG ke Repair) → **New request** (Tambah permintaan) → pilih stok, qty dan alasan → **Request repair** (Minta repair). Hanya stok yang tidak dipegang delivery; yang sudah dialokasikan atau di-pick harus dilepas dulu. Belum ada yang bergerak sampai QCS menyetujui.

## Persetujuan

- Release di luar kebijakan dan penarikan FG ke repair disetujui QCS.
- Yang memposting repair suatu lot tidak bisa me-release lot itu.

Kembali ke [Panduan Pengguna](README.md).
