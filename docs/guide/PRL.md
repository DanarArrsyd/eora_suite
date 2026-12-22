# Production Leader (PRL)

Memimpin produksi di lini: membuka run, mencatat hasil dan konsumsi, menutup run.

## Menu Anda

**PPIC / Planning**

- **Work Orders** — Work order: Draft, minta rilis, rilis (orang kedua), tutup.

**Materials**

- **Material Return** — Pengembalian sisa bahan dari produksi ke gudang.
- **Material Lots** — Lot bahan per lokasi dan status; split lot (sisa / potongan).

**Production**

- **SPK Line** — SPK per line per hari yang dirilis PPIC: WO, proses, mesin, qty, prioritas, dan beban jam per mesin (hanya lihat).
- **Production Runs** — Membuka, mencatat, dan menutup run produksi per WO dan work center.
- **Production Postings** — Riwayat posting produksi (konsumsi, hasil, scrap).
- **Unplanned Output** — Melaporkan hasil produksi tanpa work order, dan memeriksa laporan orang lain.
- **Rework Orders** — Order repair barang NG rework: buat, posting hasil Good / Rejected, batalkan sisanya.

**Inventory**

- **Stock Overview** — Stok per lokasi, lot, dan status.
- **Material at Production** — Bahan yang ada di work center dan belum dipakai / dikembalikan.
- **Reversals** — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.

## Langkah kerja

1. Production → **SPK Line** → buka SPK line Anda untuk hari ini (notifikasi **SPK released** di lonceng membuka SPK-nya). Kerjakan baris sesuai **Priority**; bila SPK direvisi, notifikasi menyebut revisi barunya.
2. Production → Production Runs → **Open run** untuk WO di work center (bahan harus sudah di-issue).
3. Di run: **Post** hasil per tanggal produksi dan shift — good, NG rework, NG reject, scrap, dan sisa bahan (ditimbang / dihitung). Kalau bahan benar-benar tidak bisa ditimbang/dihitung, pilih **Not measured: all of it** dan tulis alasannya: semua sisa lot itu di work center dianggap terpakai, posting jadi *Provisional* dan otomatis membuka case rekonsiliasi `RC-…` yang nanti dijelaskan dan diselesaikan (langkah 9). Pakai hanya kalau terpaksa. Kalau memang tidak ada scrap, centang **No scrap from this run**. Kalau pcs yang dilaporkan melebihi hasil teoritis bahan yang terpakai (T), sistem meminta **alasan**; posting tetap masuk, ditandai *Over-reported* dan membuka case. Di daftar posting terlihat **Theoretical**, **GYV** (selisih pcs) dan **UMV** (selisih kg) — masih *provisional* sampai WO close; *Not calculable* menyebut data yang belum ada (conversion profile, berat bersih, scrap).
   - WO yang membuat dua part (RH/LH): isi hasil part pertama, lalu hasil part kedua di bagian **Second output**. Bahan diisi sekali. Tiap part mendapat lot sendiri.
   - **NG rework** masuk area repair, **NG reject** masuk NG area. Kalau plant punya lebih dari satu area, pilihannya muncul di bawah qty.
   - NG rework diperbaiki lewat **Rework Orders** oleh tim repair (atau Anda); caranya di [panduan Repair](RPR.md). Hasil Good kembali ke antrean QC dan tidak mengubah hasil WO.
4. Materials → Material Return → minta pengembalian sisa bahan ke gudang.
5. Tutup run setelah selesai.
6. Hasil produksi **tanpa work order**: Production → **Unplanned Output** → **Report unplanned output**. Cara mengisinya di [panduan operator](OPR.md) langkah 3.
7. Memeriksa laporan orang lain (bukan laporan sendiri): buka dari lonceng atau daftar Unplanned Output → cocokkan pcs, bahan dan alasan → **Accept** (WO-nya ditutup) atau **Correction needed** dengan catatan. Batasnya 2 hari kerja.
8. Setelah **Correction needed**: minta reversal posting-nya di Inventory → Reversals. Setelah disetujui, buka run dari laporan itu → **Post a correction** dengan angka yang benar → PPC menutup WO-nya.

## Persetujuan

- Posting yang salah dibetulkan lewat reversal, disetujui INV / CSA.

Kembali ke [Panduan Pengguna](README.md).

## Reconciliation Cases (M5 langkah 9b)

- **Traceability → Reconciliation Cases**: case *Explanation required* untuk WO/posting Anda. Buka, pilih **Resolution**, tulis **What happened** dan **Evidence** (angka timbang, hitungan, nomor dokumen), lalu **Send for decision**. Kalau dikembalikan, alasannya tampil di atas form.
- Konsumsi tidak terukur hanya bisa dijelaskan sebagai *Approved exception*. *Actual material loss* wajib memilih stock adjustment yang sudah posted.
