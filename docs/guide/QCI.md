# Quality Inspector (QCI)

Memeriksa bahan masuk dan hasil produksi.

## Menu Anda

**Materials**

- **Incoming Release** — Pelepasan bahan yang menunggu inspeksi masuk.

**Quality**

- **Pending QC Queue** — Hasil produksi yang menunggu keputusan QC.
- **Dispositions** — Keputusan QC (release, hold, rework, reject) dan release di luar kebijakan.

**Inventory**

- **Reversals** — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.

**Delivery**

- **Customer Findings** — Laporan temuan customer per part, bulan, dan alasan (bisa diekspor).

## Langkah kerja

1. Materials → Incoming Release → lepas bahan yang lolos inspeksi masuk.
2. Quality → Pending QC Queue → buka lot → **Release / Hold / Rework / Reject** dengan qty.
3. Release di luar kebijakan (mis. dari Reject) → ajukan, disetujui QCS.
4. Barang retur customer muncul di Pending QC Queue dengan status **Hold**: yang jelek → **Reject**; yang masih bagus → isi qty dan alasan di *Ask a release out of policy* → **Ask release**. Rework dari Hold belum ada. Keputusan ini tidak mengubah hasil WO asalnya.

## Persetujuan

- Release di luar kebijakan disetujui QCS.

Kembali ke [Panduan Pengguna](README.md).
