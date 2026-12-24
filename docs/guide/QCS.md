# Quality Supervisor (QCS)

Mengawasi keputusan QC dan menyetujui release di luar kebijakan.

## Menu Anda

**Daily Work → Part Stock** (Kerja Harian → Stok Part)

- **Part Stock** (Stok Part) — Satu baris per part: spec bahan, bahan baku, di produksi, tunggu QC, repair dan FG. Cari dengan nama, no. part, ID atau bahan.

**Daily Work → Incoming Material** (Kerja Harian → Material Masuk)

- **Incoming Material** (Material Masuk) — Kedatangan yang ditunggu, bahan yang menunggu diloloskan, dan penerimaan terakhir, dalam satu layar.

**Daily Work → QC** (Kerja Harian → QC)

- **Pending QC Queue** (Antrean QC) — Hasil produksi yang menunggu keputusan QC.
- **Dispositions** (Keputusan QC) — Keputusan QC (release, hold, rework, reject) dan release di luar kebijakan.

**Daily Work → Repair** (Kerja Harian → Repair)

- **Rework Orders** (Rework Order) — Order repair; Anda bisa membuat dan membatalkan, tapi tidak memposting hasilnya.

**Advanced → Materials** (Lanjutan → Bahan)

- **Incoming Release** (Pelolosan Bahan Masuk) — Pelepasan bahan yang menunggu inspeksi masuk.

**Advanced → Quality** (Lanjutan → Kualitas)

- **FG Back to Repair** (Tarik FG ke Repair) — Penarikan barang jadi yang rusak dari gudang FG ke area repair.

**Advanced → Inventory** (Lanjutan → Persediaan)

- **Reversals** (Reversal) — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.

**Advanced → Delivery** (Lanjutan → Pengiriman)

- **Customer Findings** (Temuan Customer) — Laporan temuan customer per part, bulan, dan alasan (bisa diekspor).

**Advanced → Traceability** (Lanjutan → Ketertelusuran)

- **Reconciliation Cases** (Kasus Rekonsiliasi) — Kasus selisih bahan dan hasil: penjelasan, bukti, dan keputusannya (hanya lihat).

**Master Data**

- **Conversion Data** (Data Konversi) — Berat per pcs dan konversi coil / sheet → pcs (berversi).

## Langkah kerja

1. Daily Work → QC → Pending QC Queue / Dispositions → keputusan QC seperti QCI.
2. Daily Work → QC → Dispositions → setujui release di luar kebijakan yang diajukan orang lain, termasuk barang retur customer yang masih bagus atau sudah direpair.
3. Advanced → Quality → FG Back to Repair → buka permintaan → **Approve** (Setujui) atau **Reject** (Tolak) dengan alasan. Bila stoknya sudah dialokasikan ke delivery sejak diminta, persetujuan ditolak.
4. Pembatalan (reversal) keputusan QC dan penarikan FG juga Anda yang memutuskan: Advanced → Inventory → Reversals. Bila keputusan itu langsung masuk FG, penerimaan FG-nya ikut dibatalkan. Penarikan tidak bisa dibatalkan setelah barangnya direpair atau dipindah.
5. Master Data → Conversion Data → setujui versi berat / konversi.

## Persetujuan

- Tidak bisa menyetujui yang Anda ajukan sendiri.

Kembali ke [Panduan Pengguna](README.md).
