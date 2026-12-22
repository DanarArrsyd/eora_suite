# Quality Supervisor (QCS)

Mengawasi keputusan QC dan menyetujui release di luar kebijakan.

## Menu Anda

**Materials**

- **Incoming Release** — Pelepasan bahan yang menunggu inspeksi masuk.

**Quality**

- **Pending QC Queue** — Hasil produksi yang menunggu keputusan QC.
- **Dispositions** — Keputusan QC (release, hold, rework, reject) dan release di luar kebijakan.
- **FG Back to Repair** — Penarikan barang jadi yang rusak dari gudang FG ke area repair.

**Production**

- **Rework Orders** — Order repair; Anda bisa membuat dan membatalkan, tapi tidak memposting hasilnya.

**Inventory**

- **Reversals** — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.

**Delivery**

- **Customer Findings** — Laporan temuan customer per part, bulan, dan alasan (bisa diekspor).

**Master Data**

- **Conversion Data** — Berat per pcs dan konversi coil / sheet → pcs (berversi).

## Langkah kerja

1. Quality → Pending QC Queue / Dispositions → keputusan QC seperti QCI.
2. Quality → Dispositions → setujui release di luar kebijakan yang diajukan orang lain, termasuk barang retur customer yang masih bagus atau sudah direpair.
3. Quality → FG Back to Repair → buka permintaan → **Approve** atau **Reject** dengan alasan. Bila stoknya sudah dialokasikan ke delivery sejak diminta, persetujuan ditolak.
4. Pembatalan (reversal) keputusan QC dan penarikan FG juga Anda yang memutuskan: Inventory → Reversals. Penarikan tidak bisa dibatalkan setelah barangnya direpair atau dipindah.
5. Master Data → Conversion Data → setujui versi berat / konversi.

## Persetujuan

- Tidak bisa menyetujui yang Anda ajukan sendiri.

Kembali ke [Panduan Pengguna](README.md).
