# UAT alur utama (A8) dan §A22 di PC kantor

Tenant latihan `kenco`, plant P1. Semua part, customer dan supplier di file ini fiktif. Tanggal berlakunya **2026-12-28**: impor di hari itu juga. Routing dan BOM dengan tanggal yang sudah lewat ditolak; filenya harus dibuat ulang.

Login dengan akun **Supervisor (SUP)** untuk semua langkah. Role lain di tenant ini belum ada orangnya.

## 1. Nyalakan mode operator tunggal

Administrasi → **Single-Operator Mode** → isi alasan "UAT" → **Switch on** → kode authenticator. Tanpa ini, orang yang mengisi hasil tidak bisa meloloskan QC-nya sendiri. Matikan lagi di langkah 7.

## 2. Impor data

Master Data → **Import**. Satu file per template, sesuai urutan. Setiap file: unggah, periksa tidak ada baris merah, kirim, lalu commit.

| File | Template | Baris |
|---|---|---|
| `1-items` | Items | 7 |
| `2-customers` | Customers | 1 |
| `3-customer-parts` | Customer Part Mapping | 3 |
| `4-suppliers` | Suppliers | 1 |
| `5-process-types` | Process Types | 4 |
| `6-routings` | Routings | 6 |
| `7-boms` | BOMs | 4 |

Lalu Master Data → **Routings** dan **BOMs**: buka versi draft `BRK-A100`, `BRK-B200` dan `BRK-C300`, masing-masing **Submit and approve**. Setelah itu impor `8-bom-routing-maps` (4 baris) dan setujui ketiga map-nya di halaman BOM.

## 3. Terima bahan

Material Masuk, supplier `UAT-SUP`, rak `RM-A01`: `UAT-COIL` 1.000 KG, `UAT-NUT` 5.000 PCS, `UAT-SHEET` 130 SHEET. Loloskan `UAT-COIL` (yang lain langsung siap pakai).

## 4. Kanban dan SPK

1. Kanban → **Tambah part** untuk `UAT-CUST`: ketiga part, PO `UAT-PO-1`, masing-masing **100** untuk hari ini → **Simpan**.
2. SPK → **Generate SPK** untuk hari ini.

| Part | Work order | Per proses | Bahan |
|---|---|---|---|
| `BRK-A100` | 100 | Forming 100 (LINE-A), Nut welding 100 (LINE-W) | 32 KG coil, 200 nut |
| `BRK-B200` | **160** | satu proses (LINE-B) | 2 sheet, 80 pcs per lembar |
| `BRK-C300` | 100 | Blanking **104**, Forming 100 (LINE-B) | 8 sheet, 13 pcs per lembar |

Tenant ini mungkin punya kanban lain untuk hari yang sama; barisnya ikut dibuat. Rilis SPK LINE-A, LINE-B dan LINE-W.

## 5. Produksi dan QC

Produksi → pilih barisnya → Ambil material → Mulai → isi hasil → Selesai.

| Baris | Diisi | Hasil yang benar |
|---|---|---|
| `BRK-A100` Forming | sisa coil 0, good 100 | 100 pindah ke LINE-W; **tidak ada** yang masuk QC |
| `BRK-A100` Nut welding | sisa barang 0, sisa nut 0, good 97, NG reject 3 | 97 menunggu QC, 3 di NG area |
| `BRK-B200` | sisa sheet 0, good 160 | 160 menunggu QC; WO-nya tanpa tabel Proses |

QC → loloskan 97 `BRK-A100` dan 160 `BRK-B200`. Saklar *QC OK langsung FG* menyala di plant ini, jadi barangnya langsung ada di FG.

## 6. Kirim dan lacak

1. Kirim → `UAT-CUST`: `BRK-A100` hanya 97 yang siap dari 100; `BRK-B200` 100 dari 160. Isi kendaraan dan sopir → **Kirim**. Sisa FG: `BRK-A100` 0, `BRK-B200` 60.
2. Kanban: `BRK-A100` sisa 3, `BRK-B200` sisa 0.
3. Lanjutan → Ketertelusuran → **Lacak Mundur** surat jalannya: `BRK-A100`, lalu Forming, lalu lot `UAT-COIL`.

## 7. Selesai

Matikan **Single-Operator Mode**. Catat yang tidak sesuai beserta screenshot-nya. Transaksi yang sudah diposting tidak dihapus, hanya di-reversal.

`BRK-C300` dibiarkan untuk mencoba sisa antar proses (§A22 bagian 2 dan 3).
