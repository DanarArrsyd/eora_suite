# Repair (RPR)

Memperbaiki barang NG sebelum diperiksa lagi oleh QC.

## Menu Anda

**Daily Work → Part Stock** (Kerja Harian → Stok Part)

- **Part Stock** (Stok Part) — Satu baris per part: spec bahan, bahan baku, di produksi, tunggu QC, repair dan FG. Cari dengan nama, no. part, ID atau bahan.

**Daily Work → Repair** (Kerja Harian → Repair)

- **Rework Orders** (Rework Order) — Order repair: barang yang harus diperbaiki, hasilnya, dan sisanya.

**Advanced → Inventory** (Lanjutan → Persediaan)

- **Reversals** (Reversal) — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.

**FG Back to Repair** (Tarik FG ke Repair) dan **Pending QC Queue** (Antrean QC) bisa dibuka lewat link atau pencarian, hanya untuk melihat.

## Dari mana barangnya

Barang masuk area repair dengan status **Rework** dari empat jalan: NG rework yang dilaporkan produksi, keputusan **Rework** dari QC, barang retur customer yang diputus Rework, dan barang jadi yang ditarik dari gudang FG.

## Langkah kerja

1. Daily Work → Repair → Rework Orders → **New rework order** (Tambah rework order) → pilih **Goods to repair** (Barang yang direpair: part, lot, area) → isi qty → **Create rework order** (Buat rework order). Satu barang hanya bisa punya satu order yang terbuka.
2. Bila muncul *Goods of different origin lie here* (Di sini ada barang dari asal yang berbeda), di baris itu ada barang retur dan barang produksi sekaligus: buat order untuk barang retur dulu, lalu order terpisah untuk sisanya.
3. Setelah diperbaiki, buka order → isi **Good** dan **Rejected** (yang tidak bisa diperbaiki, dengan alasan) → **Post result** (Posting hasil). Boleh bertahap; yang belum diisi tetap menunggu.
4. Barang **Good** kembali ke antrean QC. Barang dari proses yang bukan terakhir kembali ke prosesnya, bukan ke QC; lokasinya tertulis di daftar hasil. Barang **Rejected** (Reject) masuk NG area. Order selesai sendiri (**Completed** / Selesai) setelah semua pcs diposting.
5. Kalau sisanya tidak jadi diperbaiki: **Cancel order** (Batalkan rework order) dengan alasan. Hasil yang sudah diposting tetap.

## Persetujuan

- Yang memposting repair tidak bisa me-release lot itu di QC, termasuk lot hasil split-nya. Orang lain yang memeriksa.
- Hasil yang salah dibetulkan lewat **reversal**, disetujui INV / CSA. Setelah itu order terbuka lagi. Kalau QC sudah memutus barangnya, keputusan QC di-reversal dulu.

Kembali ke [Panduan Pengguna](README.md).
