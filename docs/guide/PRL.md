# Production Leader (PRL)

Memimpin produksi di lini: membuka run, mencatat hasil dan konsumsi, menutup run.

## Menu Anda

**Daily Work → Part Stock** (Kerja Harian → Stok Part)

- **Part Stock** (Stok Part) — Satu baris per part: spec bahan, bahan baku, di produksi, tunggu QC, repair dan FG. Cari dengan nama, no. part, ID atau bahan.

**Daily Work → Production** (Kerja Harian → Produksi)

- **Production** (Produksi) — Baris SPK hari itu: ambil material, mulai, isi hasil.

**Daily Work → Repair** (Kerja Harian → Repair)

- **Rework Orders** (Rework Order) — Order repair barang NG rework: buat, posting hasil Good / Rejected, batalkan sisanya.

**Advanced → PPIC / Planning** (Lanjutan → PPIC / Perencanaan)

- **Work Orders** (Work Order) — Work order: Draft, minta rilis, rilis (orang kedua), tutup.

**Advanced → Materials** (Lanjutan → Bahan)

- **Material Return** (Pengembalian Bahan) — Pengembalian sisa bahan dari produksi ke gudang.
- **Material Lots** (Lot Bahan) — Lot bahan per lokasi dan status; split lot (sisa / potongan).

**Advanced → Production** (Lanjutan → Produksi)

- **SPK Line** — SPK per line per hari yang dirilis PPIC: WO, proses, mesin, qty, prioritas, dan beban jam per mesin (hanya lihat).
- **Production Runs** (Run Produksi) — Membuka, mencatat, dan menutup run produksi per WO dan work center.
- **Production Postings** (Posting Produksi) — Riwayat posting produksi (konsumsi, hasil, scrap).
- **Unplanned Output** (Hasil Tanpa WO) — Melaporkan hasil produksi tanpa work order, dan memeriksa laporan orang lain.
- **Count Differences** (Selisih Hitung) — Selisih hitung barang antar proses per tanggal, dan alasannya.

**Advanced → Inventory** (Lanjutan → Persediaan)

- **Stock Overview** (Ringkasan Stok) — Stok per lokasi, lot, dan status.
- **Material at Production** (Bahan di Produksi) — Bahan yang ada di work center dan belum dipakai / dikembalikan.
- **Reversals** (Reversal) — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.

**Advanced → Traceability** (Lanjutan → Ketertelusuran)

- **Reconciliation Cases** (Kasus Rekonsiliasi) — Kasus selisih bahan dan hasil: penjelasan, bukti, dan keputusannya.

**Master Data**

- **Calendars** (Kalender) — Jam shift dan hari kerja plant (hanya lihat).

## Langkah kerja

1. Daily Work → **Production** (Produksi) → lihat baris SPK hari ini per work center. Kerjakan dari atas (urut prioritas). Baris hari sebelumnya tetap tampil selama run-nya belum selesai. Notifikasi **SPK released** di lonceng membuka SPK-nya; bila direvisi, notifikasi menyebut revisi barunya.
2. Di barisnya: **Start** (Mulai) setelah bahan ada di line. Satu baris hanya punya satu run terbuka; kalau orang lain sudah memulainya, sistem menyebut nomor run-nya. WO yang tidak ada di SPK: Advanced → Production → Production Runs → **Open run** (Buka run).
3. **Enter result** (Isi hasil): semua lot di line sudah tertulis dengan satuannya. Isi **sisanya** (ditimbang / dihitung) dan **Scale or counter** (Timbangan atau counter); lot yang tidak dipakai diisi jumlah penuhnya. Lalu isi good, NG to repair, NG reject dan scrap → **Save result** (Simpan hasil). Kalau bahan benar-benar tidak bisa ditimbang/dihitung, centang **Not measured, all of it used** (Tidak diukur, habis terpakai) dan tulis alasannya: semua sisa lot itu di work center dianggap terpakai, posting jadi *Provisional* (Sementara) dan otomatis membuka case rekonsiliasi `RC-…` yang nanti dijelaskan dan diselesaikan (langkah 9). Pakai hanya kalau terpaksa. Kalau memang tidak ada scrap, centang **No scrap from this run** (Tidak ada scrap dari run ini). Kalau pcs yang dilaporkan melebihi hasil teoritis bahan yang terpakai (T), sistem meminta **alasan**; posting tetap masuk, ditandai *Over-reported* (Lapor lebih) dan membuka case. Di daftar posting terlihat **Theoretical** (Teoretis), **GYV** (selisih pcs) dan **UMV** (selisih kg) — masih *provisional* sampai WO close; *Not calculable* (Belum bisa dihitung) menyebut data yang belum ada (conversion profile, berat bersih, scrap).
   - WO yang membuat dua part (RH/LH): isi hasil part pertama, lalu hasil part kedua di bagian **Second output** (Hasil kedua). Bahan diisi sekali. Tiap part mendapat lot sendiri.
   - **NG rework** masuk area repair, **NG reject** masuk NG area. Kalau plant punya lebih dari satu area, pilihannya muncul di bawah qty.
   - NG rework diperbaiki lewat **Rework Orders** (Rework Order) oleh tim repair (atau Anda); caranya di [panduan Repair](RPR.md). Hasil Good kembali ke antrean QC dan tidak mengubah hasil WO.
   - **Part dengan beberapa proses** (D-173): tiap proses punya barisnya sendiri. Proses kedua dan seterusnya mengerjakan hasil good proses sebelumnya, bukan coil. Barang itu datang sendiri ke line begitu hasil proses sebelumnya disimpan; sebelum itu statusnya **Waiting for** (Menunggu) nama prosesnya dan **Start** (Mulai) belum bisa ditekan.
   - Yang diisi di proses itu adalah **sisa barangnya, dihitung per pcs**; tidak perlu timbangan. Bila yang terpakai lebih banyak daripada good + NG, muncul selisihnya, misalnya **50 PCS not accounted for** (50 PCS belum terjelaskan). Cek dulu apakah ada NG yang belum diisi. Kalau memang selisih, simpan saja: alasannya boleh dipilih sekarang atau nanti.
   - Good + NG lebih banyak daripada yang terpakai tidak bisa disimpan. Hitung ulang, atau koreksi hasil proses sebelumnya.
   - Proses yang memakai bahan tambahan, misalnya nut, tetap **Needs material** (Butuh bahan) sampai bahannya diambil. Hasil good atau NG repair tanpa bahan itu ditolak; hasil yang hanya NG reject boleh.
   - Baris bertanda **Reported at** (Dilaporkan di) nama proses tidak punya isian: ambil bahan dan isi hasilnya di baris proses yang disebut.
4. Advanced → Materials → Material Return → minta pengembalian sisa bahan ke gudang.
5. **Finish** (Selesai) setelah pekerjaannya selesai. Satu run menerima satu hasil per shift: untuk tambahan di shift yang sama, tekan Finish lalu Start lagi; untuk shift berikutnya, **Enter the next shift** (Isi shift berikutnya).
   - Koreksi, pembatalan run, dan bahan yang ditimbang pemakaiannya (bukan sisanya): **Correct or cancel** (Koreksi atau batalkan).
   - Setelah Finish, sisa barang antar proses tampil di **Left at the line** (Sisa di line). Biarkan untuk run berikutnya, atau hitung lalu **Return to the warehouse** (Kembalikan ke gudang). WO baru bisa ditutup setelah tidak ada sisa di line.
   - Alasan selisih yang belum diisi: Advanced → Production → **Count Differences** (Selisih Hitung) → **Fill in the reason** (Isi alasan). Jumlahnya tidak bisa diubah di sini. Halaman Production memberi tahu bila masih ada yang kosong.
6. Hasil produksi **tanpa work order**: Advanced → Production → **Unplanned Output** (Hasil Tanpa WO) → **Report unplanned output** (Laporkan hasil tanpa WO). Cara mengisinya di [panduan operator](OPR.md) langkah 3.
7. Memeriksa laporan orang lain (bukan laporan sendiri): buka dari lonceng atau daftar Unplanned Output → cocokkan pcs, bahan, alasan, dan **Processes** (Proses) bila ada pernyataan pelapor bahwa semua proses sudah selesai → **Accept** (Terima; WO-nya ditutup) atau **Correction needed** (Perlu koreksi) dengan catatan. Batasnya 2 hari kerja.
8. Setelah **Correction needed**: minta reversal posting-nya di Advanced → Inventory → Reversals. Setelah disetujui, buka run dari laporan itu → **Post a correction** (Posting koreksi) dengan angka yang benar → PPC menutup WO-nya.

## Persetujuan

- Posting yang salah dibetulkan lewat reversal, disetujui INV / CSA.

Kembali ke [Panduan Pengguna](README.md).

## Reconciliation Cases (M5 langkah 9b)

- **Advanced → Traceability → Reconciliation Cases**: case *Explanation required* untuk WO/posting Anda. Buka, pilih **Resolution**, tulis **What happened** dan **Evidence** (angka timbang, hitungan, nomor dokumen), lalu **Send for decision**. Kalau dikembalikan, alasannya tampil di atas form.
- Konsumsi tidak terukur hanya bisa dijelaskan sebagai *Approved exception*. *Actual material loss* wajib memilih stock adjustment yang sudah posted.
