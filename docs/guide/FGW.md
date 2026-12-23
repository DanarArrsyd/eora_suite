# FG Warehouse (FGW)

Mengurus gudang barang jadi: menerima FG dan menyiapkan pengiriman.

## Menu Anda

**Inventory** (Persediaan)

- **Part Stock** (Stok Part) — Satu baris per part: spec bahan, bahan baku, di produksi, tunggu QC, repair dan FG, dengan kanban hari ini dan sisanya. Cari dengan nama, no. part, ID atau bahan.
- **Stock Overview** (Ringkasan Stok) — Stok per lokasi, lot, dan status.
- **Reversals** (Reversal) — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.

**Warehouse** (Gudang)

- **FG Receipt** (Penerimaan FG) — Penerimaan barang jadi (sudah QC release) ke rak FG.

**Delivery** (Pengiriman)

- **Allocation & Pick** (Alokasi & Pick) — Alokasi FG ke jadwal kirim dan pick ke staging.
- **Customer Returns** (Retur Customer) — Barang yang dikembalikan customer.
- **Customer Findings** (Temuan Customer) — Laporan temuan customer per part, bulan, dan alasan (bisa diekspor).

## Langkah kerja

1. Warehouse → FG Receipt → terima barang yang sudah QC release dari area QC ke rak FG (qty yang dihitung).
2. Delivery → Allocation & Pick → pick barang yang sudah dialokasikan ke staging.
3. Inventory → Stock Overview → cek stok FG.
4. Barang kembali dari customer: Delivery → Customer Returns → **Receive return** (Terima retur): isi surat jalan asal, qty per lot, dan alasan. Letakkan barang di area QC, jangan di rak FG: statusnya Hold sampai QC memutuskan.
5. Barang pengganti retur: pick alokasinya seperti pick biasa.

## Persetujuan

- Koreksi dokumen lewat Reversals, disetujui INV / CSA.

Kembali ke [Panduan Pengguna](README.md).
