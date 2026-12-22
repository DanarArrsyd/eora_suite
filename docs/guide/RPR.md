# Repair (RPR)

Memperbaiki barang NG sebelum diperiksa lagi oleh QC.

## Menu Anda

**Production**

- **Rework Orders** — Order repair: barang yang harus diperbaiki, hasilnya, dan sisanya.

**Quality**

- **FG Back to Repair** dan **Pending QC Queue** bisa dibuka lewat link atau pencarian, hanya untuk melihat.

## Dari mana barangnya

Barang masuk area repair dengan status **Rework** dari empat jalan: NG rework yang dilaporkan produksi, keputusan **Rework** dari QC, barang retur customer yang diputus Rework, dan barang jadi yang ditarik dari gudang FG.

## Langkah kerja

1. Production → Rework Orders → **New rework order** → pilih **Goods to repair** (part, lot, area) → isi qty → **Create rework order**. Satu barang hanya bisa punya satu order yang terbuka.
2. Bila muncul *Goods of different origin lie here*, di baris itu ada barang retur dan barang produksi sekaligus: buat order untuk barang retur dulu, lalu order terpisah untuk sisanya.
3. Setelah diperbaiki, buka order → isi **Good** dan **Rejected** (yang tidak bisa diperbaiki, dengan alasan) → **Post result**. Boleh bertahap; yang belum diisi tetap menunggu.
4. Barang **Good** kembali ke antrean QC. Barang **Rejected** masuk NG area. Order selesai sendiri (**Completed**) setelah semua pcs diposting.
5. Kalau sisanya tidak jadi diperbaiki: **Cancel order** dengan alasan. Hasil yang sudah diposting tetap.

## Persetujuan

- Yang memposting repair tidak bisa me-release lot itu di QC, termasuk lot hasil split-nya. Orang lain yang memeriksa.
- Hasil yang salah dibetulkan lewat **reversal**, disetujui INV / CSA. Setelah itu order terbuka lagi. Kalau QC sudah memutus barangnya, keputusan QC di-reversal dulu.

Kembali ke [Panduan Pengguna](README.md).
