# 49 — Produksi tanpa WO (laporan produksi tanpa rencana) — lembar keputusan

**Status:** **APPROVED (D-162, 2026-12-15)** — owner: "Approve, pakai usulan"; U-1..U-10 sesuai usulan. Masuk M7 Fase A sebagai **A15**, sebelum UAT A8. Kasus nyata di §1 masih perlu dikonfirmasi owner untuk daftar alasan U-6.

**Dasar:** permintaan owner 2026-12-15: ada FG yang dihasilkan tanpa WO/SPK dari planner, dan tim produksi harus bisa menginput hasil itu. Aturan yang terkait: D-109 / BR-PLN-08 (WO manual: PPC membuat, orang kedua merilis), D-110 (issue material hanya ke WO yang sudah rilis, per baris material WO), BR-CON-03 (konsumsi tidak melebihi lot WO di work center), D-111 (satu lot output per posting), D-034 (satu identitas demand), D-043 (Pending QC tidak pernah dihitung sebagai stok tersedia), D-061/D-075 (selisih material yang tidak terjelaskan membuka case).

## 1. Kejadian di lapangan

Produksi menghasilkan FG yang tidak punya WO, karena planner tidak membuat WO/SPK untuk pekerjaan itu. **Contoh berikut adalah dugaan; owner perlu mengonfirmasi kasus yang benar-benar terjadi** (U-6):

1. Sisa coil/sheet di mesin dipakai sampai habis, jadi hasilnya lebih banyak dari rencana, untuk part yang hari itu tidak ada di WO mana pun.
2. Trial die atau sampel yang hasilnya Good dan disimpan sebagai FG.
3. Customer minta mendadak; produksi sudah jalan sebelum PPC sempat membuat WO.
4. Ganti NG yang dikerjakan langsung di lantai produksi.

## 2. Kondisi EORA sekarang

| Kebutuhan | Ada? | Catatan |
|---|---|---|
| Input hasil produksi **tanpa SPK**, tapi WO-nya ada | **Ada** | run boleh dimulai langsung dari WO; `production_runs.spk_line_id` opsional |
| Hasil **lebih banyak dari qty WO** | **Ada** | tidak dibatasi qty WO; yang dijaga hanya hasil dibanding material yang dipakai (`overReportReason` wajib bila melebihi hitungan material) |
| Input hasil produksi **tanpa WO sama sekali** | **Tidak** | `production_runs.work_order_id` wajib (NOT NULL) dan WO harus sudah RELEASED |
| WO di luar MPS | Ada, tapi hanya PPC | PPC membuat draft dengan alasan, **orang kedua** merilis (D-109); produksi harus menunggu |
| Material untuk WO baru | Ada, lewat MAT | issue hanya ke WO yang sudah rilis (D-110); konsumsi hanya dari lot milik WO itu di work center (BR-CON-03) |

Jadi kebutuhan sebenarnya hanya baris ketiga. Tanpa fitur ini, kejadian di §1 akan dicatat lewat stock adjustment: stok FG naik tanpa material yang terpakai, lalu Material at Production terlihat "hilang" saat rekonsiliasi.

## 3. Keputusan yang diminta (usulan dicetak **tebal**)

| # | Keputusan | Pilihan | Usulan |
|---|---|---|---|
| U-1 | Alur | (a) **Laporan Produksi Tanpa Rencana**: produksi menginput hasilnya, sistem membuat WO bertanda *Unplanned* secara otomatis lalu memposting run seperti biasa; (b) produksi membuat WO manual sendiri, dirilis supervisor dulu, baru diposting; (c) posting tanpa WO sama sekali | **(a)** — operator tidak menunggu, genealogi dan rekonsiliasi tetap utuh. (b) tetap lambat; (c) ditolak karena konsumsi material tidak tercatat per WO |
| U-2 | Siapa yang boleh melapor | (a) **PRL (Production Leader) dan OPR** di work center yang ditugaskan, lewat izin baru `production.unplanned.report`; (b) hanya PRL | **(a)**; tenant bisa mencabutnya dari OPR lewat role |
| U-3 | Syarat master data | (a) **part wajib punya BOM dan routing yang approved dan berlaku**, juga BOM–routing map; (b) boleh tanpa BOM (konsumsi diisi manual) | **(a)** — tanpa BOM, pemakaian material tidak bisa diperiksa. Bila belum ada, layar menolak dengan pesan *"This part has no approved BOM. Ask PPC to approve one."* |
| U-4 | Asal material | (a) **lot yang sudah ada di Material at Production work center itu, dialihkan dari WO lain yang masih jalan** (diposting sebagai return dari WO asal + issue ke WO *Unplanned* di lokasi yang sama, jadi WO asal, MRP dan rekonsiliasi ikut membacanya); bila tidak ada, MAT meng-issue ke WO *Unplanned* seperti biasa; (b) hanya lewat issue baru dari MAT; (c) produksi mengambil langsung dari gudang | **(a)** — sesuai kasus sisa coil di mesin. (c) ditolak karena melanggar pemisahan tugas MAT |
| U-5 | Kontrol setelah posting | (a) **review wajib oleh PPC atau PRL lain (bukan pelapor) maksimal 2 hari kerja, lewat izin baru `production.unplanned.review`**: *Accepted* atau *Correction needed* dengan alasan; yang lewat batas muncul sebagai temuan di Control Tower; (b) cukup notifikasi | **(a)** — ini pengganti persetujuan sebelum rilis di D-109. Koreksi selalu lewat reversal posting, tidak pernah dihapus |
| U-6 | Kode alasan | **`MATERIAL_REMNANT`** (sisa material), **`TRIAL_SAMPLE`**, **`URGENT_CUSTOMER`**, **`NG_REPLACEMENT`**, **`OTHER`** (catatan wajib) | owner menambah atau mengganti sesuai kasus nyata |
| U-7 | Jalur QC | (a) **sama seperti output biasa: Good masuk Pending QC, NG ke NG area; QC tidak menunggu review U-5**; (b) QC menunggu review dulu | **(a)** — barangnya sudah ada secara fisik; review menilai laporannya, QC menilai barangnya |
| U-8 | Dampak ke planning | (a) **WO *Unplanned* tidak pernah menjadi supply terbuka untuk MPS/MRP; FG-nya dihitung sekali: QC released sebagai kelas B (Projected), Firm Available (kelas A) setelah FG receipt (D-043); Daily Recovery mencatatnya sebagai hasil aktual**; (b) dihitung juga sebagai rencana | **(a)** — mencegah double count |
| U-9 | Bentuk WO otomatis | qty WO = Good + NG yang dilaporkan; status langsung RELEASED → IN_PROGRESS; WO selesai saat run ditutup; nomor dari seri WO biasa dengan penanda *Unplanned* di daftar | **sesuai kolom ini** |
| U-10 | Kapan dikerjakan | (a) **M7 Fase A sebagai A15, sebelum UAT A8**; (b) M8 | **(a)** — kejadian ini akan muncul di minggu pertama pilot |

**Mengubah:** D-109 (WO tanpa rencana dirilis tanpa orang kedua, diganti review setelah posting U-5), D-110 (alih lot antar-WO di work center yang sama, U-4) dan D-111 (5) / doc 18 `production.posting` (OPR boleh memposting hanya lewat laporan *Unplanned*, U-2; posting lain tetap PRL). BR-PLN-08 mendapat pengecualian bertanda untuk sumber *Unplanned*.

## 4. Alur yang diusulkan

1. Di menu Production, PRL/OPR membuka **Report unplanned output** (halaman form, D-140; bisa dari PWA di HP).
2. Isi: part FG, work center, mesin, tanggal produksi, alasan (U-6), qty Good / NG rework / NG reject / scrap, dan lot material yang dipakai dari Material at Production work center itu (U-4).
3. Sistem memeriksa BOM, routing dan map (U-3), stok lot di work center (BR-CON-03) dan hitungan material (`overReportReason` bila melebihi).
4. Dalam satu transaksi: WO *Unplanned* dibuat dan dirilis (U-9), lot dialihkan dari WO asal bila perlu lewat return + issue yang diposting (U-4), run diposting dengan ledger yang sama seperti run biasa (konsumsi, output ke Pending QC / NG area, scrap, genealogi).
5. PPC dan PRL mendapat notifikasi; review di daftar *Unplanned output to review* (U-5).
6. QC memproses output seperti biasa (U-7). Reversal mengikuti aturan reversal posting produksi yang sudah ada.

## 5. Kriteria terima

1. Hasil produksi tanpa WO bisa diposting dalam satu langkah oleh PRL/OPR; tidak ada endpoint lain yang memposting output tanpa WO.
2. Part tanpa BOM/routing/map yang approved ditolak dengan pesan yang jelas.
3. Konsumsi tidak pernah melebihi lot di work center; alih lot antar-WO adalah movement yang diposting (return dari WO asal + issue ke WO *Unplanned* di lokasi yang sama), tampil di kedua WO, dan ikut dihitung di qty issued WO asal, committed MRP dan rekonsiliasi saat WO ditutup.
4. Pelapor tidak bisa me-review laporannya sendiri (juga ditolak database); laporan yang lewat 2 hari kerja muncul sebagai temuan.
5. Output masuk Pending QC / NG area dengan genealogi lengkap; trace dari lot FG menunjukkan laporan, WO *Unplanned* dan lot material.
6. MPS/MRP tidak menghitung WO *Unplanned* sebagai supply terbuka; FG-nya dihitung sekali (kelas B setelah QC release, kelas A setelah FG receipt).
7. Reversal mengembalikan ledger dan alokasi lot; idempotency dan concurrency (dua laporan bersamaan atas lot yang sama) teruji.
8. Panduan PRL, OPR dan PPC serta skrip UAT diperbarui.

## 6. Tidak termasuk

- Output tanpa BOM atau dengan material pengganti (substitusi).
- Pembuatan BOM/routing dari layar produksi.
- Perubahan aturan qty WO biasa (hasil melebihi qty WO memang sudah boleh).

## 7. Rencana PR (setelah approval)

- **PR-1 backend:** satu migrasi (sumber WO *Unplanned*, alasan U-6, kolom review, alih alokasi lot, izin `production.unplanned.report` dan review), endpoint `POST /api/v1/production/unplanned-reports`, review, aturan di database, test domain dan concurrency.
  *Status PR-1 (2026-12-15, `feat/unplanned-output`):* migrasi `2026_12_16_007300` (WO alasan `UNPLANNED`, `unplanned_output_reports`, dokumen `MAT_REALLOCATE` `RAL-…`, izin view/report/review, jalur reporter di guard database hanya untuk WO *Unplanned* miliknya, hanya di transaksi yang menulis laporannya dan hanya sebelum posting tercatat), endpoint lapor/lihat/review, test.
  *Keputusan owner 2026-12-15 ("Pakai usulan, fix semua"):* (1) WO *Unplanned* berhenti di **Production complete** (bukan supply untuk planning; posting masih bisa di-reversal); review **Accepted** menutup WO; setelah **Correction needed**, PRL memposting koreksi atas posting yang sudah di-reversal lalu planner menutup WO seperti biasa — mengubah U-9. (2) Cakupan pelapor = **plant** (penugasan per work center belum ada) — mengubah U-2. (3) WO asal material hanya **Released** atau **In progress**. (4) Jalur "MAT issue ke WO *Unplanned*" (U-4 bagian kedua) **ditunda** sampai ada kasus nyata; PR-1 hanya mengambil material yang sudah ada di work center di bawah WO lain. Laporan juga butuh BOM–routing map yang approved (U-3).
- *Status PR-2 (2026-12-23, `feat/a15-unplanned-ui`):* Production → **Unplanned Output** (form, daftar, pemeriksaan), data form lewat `GET …/unplanned-reports/options` karena operator tidak punya izin baca master data, notifikasi ke pemeriksa dan pelapor, temuan **Review overdue** di Control Tower, alasan *Unplanned output* di daftar WO, panduan dan UAT. Tanpa migration. Daftar alasan U-6 tetap yang disetujui; kasus nyata dari owner belum ada.
- **PR-2 frontend + dokumen:** form laporan (desktop dan PWA), daftar review, penanda *Unplanned* di daftar WO, panduan role, UAT, baris keputusan dan BR.
