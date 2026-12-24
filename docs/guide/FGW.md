# FG Warehouse (FGW)

Mengurus gudang barang jadi: menerima FG dan menyiapkan pengiriman.

## Menu Anda

**Daily Work → Part Stock** (Kerja Harian → Stok Part)

- **Part Stock** (Stok Part) — Satu baris per part: spec bahan, bahan baku, di produksi, tunggu QC, repair dan FG, dengan kanban hari ini dan sisanya. Cari dengan nama, no. part, ID atau bahan.

**Daily Work → Ship** (Kerja Harian → Kirim)

- **Ship** (Kirim) — Kirim kanban yang jatuh tempo sekali posting: pilih customer, cek qty dan lot, isi kendaraan.

**Advanced → Warehouse** (Lanjutan → Gudang)

- **FG Receipt** (Penerimaan FG) — Penerimaan barang jadi (sudah QC release) ke rak FG.

**Advanced → Inventory** (Lanjutan → Persediaan)

- **Stock Overview** (Ringkasan Stok) — Stok per lokasi, lot, dan status.
- **Reversals** (Reversal) — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.

**Advanced → Delivery** (Lanjutan → Pengiriman)

- **Allocation & Pick** (Alokasi & Pick) — Alokasi FG ke jadwal kirim dan pick ke staging.
- **Customer Returns** (Retur Customer) — Barang yang dikembalikan customer.
- **Customer Findings** (Temuan Customer) — Laporan temuan customer per part, bulan, dan alasan (bisa diekspor).

## Langkah kerja

1. Bila plant memilih release QC langsung masuk FG, barangnya sudah menjadi stok FG di lokasi FG pertama; tidak perlu diterima lagi. Selain itu (dan untuk part tanpa inspeksi): Advanced → Warehouse → FG Receipt → terima barang yang sudah QC release dari area QC ke rak FG (qty yang dihitung).
2. Daily Work → **Ship** (Kirim) → pilih customer → betulkan qty sesuai barang yang naik mobil → isi kendaraan dan sopir → **Ship**. Alokasi, pick dan surat jalan tercatat sekaligus.
   - Lot yang naik berbeda dari usulan: buka **Lots** (Lot) di baris itu, isi qty per lot.
   - Pesan "sudah dialokasikan di lot lain": kirim lot itu, atau minta DLV melepas alokasinya.
   - Barang disiapkan lebih awal: Advanced → Delivery → Allocation & Pick → pick yang sudah dialokasikan DLV ke staging.
3. Advanced → Inventory → Stock Overview → cek stok FG.
4. Barang kembali dari customer: Advanced → Delivery → Customer Returns → **Receive return** (Terima retur): isi surat jalan asal, qty per lot, dan alasan. Letakkan barang di area QC, jangan di rak FG: statusnya Hold sampai QC memutuskan.
5. Barang pengganti retur: pick alokasinya seperti pick biasa.

## Persetujuan

- Koreksi dokumen lewat Reversals, disetujui INV / CSA.

Kembali ke [Panduan Pengguna](README.md).
