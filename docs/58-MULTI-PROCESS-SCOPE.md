# 58 — Part dengan beberapa proses: hasil per proses dan sisa produksi — lembar keputusan

**Status:** **APPROVED (D-173, 2026-12-24)** — owner: "Approve, pakai usulan"; P-1..P-17 sesuai usulan; P-16 diubah owner di hari yang sama: alasan selisih boleh dikosongkan dan diisi belakangan. Masuk M7 Fase A sebagai **A22**, sebelum tenant data asli (A20). **Kode selesai** dalam empat PR (#190, #191, #192 dan PR-4); sakelarnya menyala, dan dilepas setelah UAT §A22 di PC kantor lulus.

**Dasar:** temuan T-2 dari UAT A21 (doc 57, `docs/uat/M7-UAT.md`) dan penjelasan owner 2026-12-24: satu part bisa punya beberapa proses; ada yang langsung lanjut ke proses berikutnya, ada yang disimpan di gudang dulu, dan ada sisa produksi. Contoh owner: Blank 1000, Bending 800, sisa 200. Aturan terkait: D-002 (tidak ada modul atau label WIP), D-059 (barang setengah jadi per tahap sebagai default, tanpa stok antar proses boleh per part), D-063 (WO ditutup setelah sisa bahan di line dikembalikan), D-135 (satu pemilik bahan), D-138/D-139 (SPK Line), D-164 (RH/LH).

## 1. Kondisi sekarang

Satu WO dengan beberapa proses menjadi beberapa baris SPK, satu per proses. Yang terjadi saat hasilnya diisi (dicoba di tenant demo, 2026-12-24):

| Kejadian di lapangan | Yang dicatat EORA |
|---|---|
| Proses pertama selesai, barang baru berbentuk blank | Langsung jadi **part jadi** yang menunggu QC. Bila QC me-release, blank itu terhitung FG |
| Proses kedua mengerjakan blank tadi | Barisnya meminta **bahan baku lagi**; sisa rencananya tidak pernah berkurang |
| Sisa blank | Tidak bisa dicatat sebagai blank |

**Seberapa sering:** di file routing yang disiapkan untuk import, **133 dari 167 part punya 2 sampai 6 proses** (240 proses di antara awal dan akhir). Pada 81 dari 133 part itu, semua proses ada di line yang sama.

**Yang sudah ada dan bisa dipakai:** jenis barang *Semi-Finished Material* dengan lot dan stok, pengambilan dan pengembalian bahan per WO, sambungan lot dari bahan ke hasil, pemetaan baris BOM ke proses, dan kolom *Count point* di routing (tersimpan, tetapi belum dipakai di mana pun).

## 2. Alur yang diusulkan

```
Coil ──→ BLANK ──→ blank di line Bending ──→ BENDING ──→ part jadi ──→ QC ──→ FG
                        │  (sisa)
                        └──→ dikembalikan ke rak ──→ diambil lagi untuk WO berikutnya
```

Satu WO tetap cukup untuk semua proses. Tiap proses mengambil hasil proses sebelumnya, bukan bahan baku lagi.

## 3. Keputusan yang diminta (usulan dicetak **tebal**)

| # | Keputusan | Pilihan | Usulan |
|---|---|---|---|
| P-1 | Model | (a) **satu WO; hasil tiap proses selain yang terakhir menjadi stok setengah jadi**; (b) satu WO per proses, dengan BOM dan routing sendiri (sudah bisa hari ini, tetapi Generate SPK hanya merencanakan part jadi, dan perlu ±240 BOM dan routing tambahan); (c) hanya catat jumlah per proses, tanpa stok | **(a)** — sisa 200 tercatat sebagai barang nyata, tanpa menambah pekerjaan planner. (c) tidak bisa mencatat sisa |
| P-2 | Barang setengah jadi | (a) **dibuat otomatis saat routing disetujui, kode `<ID PART>-<step key>` (mis. `DMO001-BLK`), satuan PCS, pakai lot**; (b) didaftarkan manual | **(a)** — nama mengikuti D-059. Step key harus unik di satu routing, karena 20 part memakai jenis proses yang sama lebih dari sekali |
| P-3 | Ke mana hasil proses | **otomatis ke line proses berikutnya, untuk WO yang sama; operator tidak menginput pemindahan** | sesuai kolom ini |
| P-4 | Bahan proses berikutnya | **hanya hasil good proses sebelumnya, tidak bisa melebihi yang ada; bahan tambahan (mis. nut) diminta di proses yang memakainya, sesuai pemetaan BOM** | sesuai kolom ini |
| P-5 | Sisa | **tetap di line selama WO berjalan. Untuk disimpan: dikembalikan ke rak lewat Pengembalian Bahan dan dihitung gudang; bila hitungannya kurang, berlaku P-16. WO tidak bisa ditutup selama masih ada sisa di line (aturan D-063 yang sudah ada)** | sesuai kolom ini |
| P-6 | Memakai sisa | **sisa di rak diusulkan lebih dulu di Ambil material, lot terlama dulu. Generate SPK mengurangi rencana proses sebelumnya sebesar sisa itu** | sesuai kolom ini |
| P-7 | Proses awal dibuat lebih banyak dari WO | (a) **boleh; lebihnya menjadi sisa setengah jadi**; (b) ditolak | **(a)** — coil sering dihabiskan sekalian |
| P-8 | NG di tengah proses | **NG reject ke NG area. NG repair ke area repair; setelah good, kembali menjadi stok proses itu, bukan ke final QC. Jumlahnya tercatat per proses** | sesuai kolom ini |
| P-9 | QC di antara proses | (a) **tidak ada di tahap ini; QC hanya di proses terakhir seperti sekarang**; (b) bisa dinyalakan per proses | **(a)** — paling ringkas; (b) bisa ditambah nanti tanpa mengubah data |
| P-10 | Proses yang langsung lanjut dan tidak perlu dihitung | (a) **pakai kolom *Count point* di routing: NO berarti proses itu tidak meminta input hasil dan tidak punya stok; hasilnya dicatat di proses berikutnya yang YES. NO hanya boleh bila proses berikutnya ada di line yang sama. Barisnya tetap ada di SPK untuk beban mesin, tanpa input hasil. Proses terakhir selalu YES; default YES**; (b) semua proses wajib diinput | **(a)** — part dengan 5–6 proses di satu line tidak perlu 5–6 kali input |
| P-11 | Selisih | **bahan baku dihitung di proses yang memakainya. Antar proses dibandingkan pcs masuk dengan good + NG; selisihnya ditulis "belum terjelaskan", bukan hilang** | sesuai kolom ini |
| P-12 | Stok Part dan perencanaan | **setengah jadi tampil di kolom sendiri, tidak dihitung sebagai FG. MRP menghitungnya sebelum meminta coil baru, untuk pemilik bahan yang sama (D-135, D-141)** | sesuai kolom ini |
| P-13 | RH/LH | **proses pertama bersama tetap seperti D-164 (WO sendiri); proses lanjutan per sisi mengikuti lembar ini** | sesuai kolom ini |
| P-14 | Mulai berlaku | **WO yang dirilis setelah fitur ini dipasang; WO lama tetap dengan caranya. Dikerjakan sebagai A22, sebelum data asli masuk (A20)** | sesuai kolom ini — mengubahnya setelah ada stok asli jauh lebih sulit |
| P-15 | Rencana proses yang memakai sheet | (a) **dibulatkan ke atas ke lembar utuh memakai konversi part itu (pcs per lembar), setelah sisa di rak dikurangi; hanya proses pemakai sheet yang dibulatkan, proses berikutnya tetap sebesar kebutuhan; lebihnya menjadi sisa (P-7); planner bisa mengubahnya, dan layar menampilkan jumlah lembarnya**; (b) dibulatkan ke bawah; (c) tidak dibulatkan (seperti sekarang) | **(a)** — sheet tidak bisa diambil setengah, dan rencana tidak menggantung. Coil (KG) tidak dibulatkan |
| P-16 | Hitungan fisik **kurang** dari data | (a) **stok langsung mengikuti hitungan fisik dan angka selisihnya tercatat otomatis saat itu juga. Penyebab boleh langsung dipilih (NG belum dicatat, yang pindah ke NG; salah hitung di proses sebelumnya; trial/setup; belum diketahui) atau dikosongkan: selisihnya tetap tampil di daftar pantauan sebagai "alasan belum diisi", lengkap dengan part, proses, WO, jumlah, siapa yang mengisi hasil dan tanggal selisihnya, dan alasannya bisa diisi belakangan. Alasan kosong tidak pernah menahan hasil, pengembalian atau penutupan WO; berlaku saat isi hasil dan saat gudang menerima sisa**; (b) ditolak sampai sama | **(a)** — angka fisik yang dipakai untuk kerja berikutnya. Yang belum diketahui ditulis "belum terjelaskan", tidak pernah "hilang", dan masuk Kasus Rekonsiliasi bila melewati toleransi (pengaturan toleransi sudah ada) |
| P-17 | Hitungan fisik **lebih** dari data | **tidak menambah stok otomatis: hasil proses sebelumnya dikoreksi, atau stok disesuaikan dengan persetujuan orang kedua** | sesuai kolom ini — stok tidak boleh bertambah tanpa asal |

## 4. Contoh

### 4.1 Contoh owner: Blank 1000, Bending 800

WO 1000 pcs, proses Blank lalu Bending.

| Langkah | Coil | Blank di line | Blank di rak | Part jadi (menunggu QC) |
|---|---|---|---|---|
| Ambil coil untuk 1000 | di line | 0 | 0 | 0 |
| Blank: good 1000 | terpakai | 1000 | 0 | 0 |
| Bending: ambil 800, good 790, NG reject 10 | | **200** | 0 | 790 |
| Hari itu selesai, blank disimpan | | 0 | **200** | 790 |

- Baris SPK Blank: rencana 1000, dibuat 1000, sisa 0.
- Baris SPK Bending: rencana 1000, dibuat 800 (790 good, 10 NG), sisa 200.

### 4.2 Besoknya

- **WO yang sama dilanjutkan:** 200 blank diambil dari rak, Bending berjalan, WO selesai.
- **WO ditutup, lalu ada kebutuhan baru 1000:** Generate SPK merencanakan Blank **800** dan Bending 1000. Coil yang diminta hanya untuk 800. Bila bahannya sheet, 800 dibulatkan ke lembar utuh (4.4).

### 4.3 Yang langsung lanjut

Part dengan empat proses di satu line, tanpa penumpukan. Tiga proses pertama diberi *Count point* = NO. Operator hanya mengisi hasil sekali, di proses terakhir. Coil diambil dan diukur di situ juga.

### 4.4 Sheet: butuh 800 blank, konversi 13 pcs per lembar

800 ÷ 13 = 61,54 lembar.

| | Sekarang | Usulan (P-15) |
|---|---|---|
| Kebutuhan sheet di WO | 61,54 lembar | **62 lembar** |
| Rencana Blank | 800 | **806** (62 × 13) |
| Rencana Bending | 800 | 800 |
| Sisa yang sudah diketahui sejak awal | tidak terlihat | **6 blank** |

Hari ini hanya part RH/LH bersama yang dibulatkan ke lembar utuh (D-132). Usulan lot di Ambil material sudah dibulatkan ke atas, tetapi rencananya tidak. Di file import, 121 dari 167 part memakai sheet.

### 4.5 Selisih hitung: data 200, fisik 150

Blank 1000, Bending good 800. Menurut data sisa blank 200, tetapi yang dihitung di lapangan 150.

| Kapan ketahuan | Yang dilakukan | Yang tercatat |
|---|---|---|
| Saat isi hasil Bending | Leader mengisi sisa **150** | Terpakai 850, good 800, **selisih 50**; stok blank langsung 150. Penyebabnya boleh diisi nanti |
| Saat sisa dikembalikan ke gudang | Gudang menerima **150** | Rak 150, selisih 50 tercatat, penyebabnya boleh menyusul; line menjadi 0, WO bisa ditutup |
| Saat sudah di rak | Penyesuaian stok dengan alasan | Stok 150 setelah disetujui orang kedua (sudah ada hari ini) |

Bila 50 itu ternyata NG yang lupa dicatat dan ketahuan saat mengisi, 50 masuk NG dan selisihnya nol. Bila ketahuannya belakangan, alasannya diisi "NG belum dicatat"; memindahkannya ke NG lewat koreksi hasil.

Selama alasannya kosong, 50 itu tetap terlihat di pantauan. Contoh satu baris: *Bracket front · Bending · WO-P1-2026-0012 · −50 pcs · 24 Des 2026 · alasan belum diisi*.

**Kondisi sekarang:** sisa yang diisi 150 memang sudah menghitung 850 terpakai, tetapi penyebabnya tidak ditanya. Bila gudang menerima 150 dari 200, yang 50 tertinggal di line dan menahan penutupan WO sampai ada pengecualian yang disetujui, dan pengecualian itu memindahkannya ke scrap.

## 5. Yang berubah untuk tiap orang

| Role | Perubahan |
|---|---|
| Planner (PPC) | SPK tetap dibuat seperti sekarang; rencana proses awal berkurang bila ada sisa |
| Gudang bahan (MAT) | Menerima sisa setengah jadi ke rak dan mengeluarkannya lagi |
| Leader produksi (PRL) | Di proses kedua dan seterusnya, yang diisi adalah sisa barang dari proses sebelumnya, bukan coil |
| QC | Hanya melihat part yang benar-benar selesai |
| Supervisor (SUP) | Menentukan *Count point* per proses di routing |

## 6. Kriteria terima

1. Hasil proses yang bukan terakhir tidak pernah masuk antrean QC part jadi atau stok FG.
2. Contoh 4.1 dan 4.2 menghasilkan angka yang sama persis, di layar Produksi, SPK, Stok Part dan ledger.
3. Dua orang yang mengambil blank yang sama bersamaan tidak pernah memakai lebih dari yang ada.
4. Lot part jadi bisa dilacak mundur sampai coil lewat setiap proses, dan sebaliknya.
5. Sisa milik customer hanya dipakai untuk customer itu.
6. Hasil satu proses tidak bisa di-reversal selama barangnya sudah dipakai proses berikutnya.
7. WO tidak bisa ditutup selama masih ada setengah jadi di line.
8. Part satu proses, RH/LH bersama (D-164), Hasil Tanpa WO, dan WO lama berjalan seperti sekarang. (Hasil Tanpa WO untuk part dengan beberapa proses diubah oleh D-177, doc 59.) Kecuali (D-174, owner 2026-12-25): bila proses terakhir atau satu-satunya memakai sheet, WO-nya dibulatkan ke lembar utuh (butuh 800, 13 pcs per lembar, WO 806 dan 62 lembar).
9. Tidak ada layar, menu atau kolom bernama WIP.
10. Contoh 4.4: kebutuhan 62 lembar, Blank 806, Bending 800, sisa 6.
11. Contoh 4.5: stok blank menjadi 150 dan selisih 50 tercatat sekali di ketiga titik, juga bila penyebabnya dikosongkan; selisih tanpa alasan tampil di pantauan sampai diisi; hitungan fisik yang lebih dari data tidak menambah stok.

## 7. Pelaksanaan

Tiga PR berurutan, masing-masing dengan test, review independen dan migration yang bisa dibatalkan:

1. **PR-1, stok dan posting:** barang setengah jadi otomatis, hasil per proses, pengambilan oleh proses berikutnya, *Count point*, NG, reversal, penutupan WO, selisih hitung (P-16, P-17). Menyentuh ledger, jadi direview dua kali.
2. **PR-2, perencanaan:** kemajuan per baris SPK, Generate SPK, MRP dan Daily Recovery dengan sisa setengah jadi, dan pembulatan lembar (P-15).
3. **PR-3, layar:** Produksi, Stok Part, pantauan selisih hitung, panduan role dan skrip UAT, lalu UAT di tenant demo.

**Dokumen yang ikut diubah setelah disetujui:** doc 13 (keputusan baru), doc 15 (aturan BR), doc 17, 24, 38, 44 dan 57, ADR-0004, serta template import Routing (*Count point*).

**Rollback:** WO baru kembali ke cara lama selama belum ada stok setengah jadi. Setelah ada, stoknya dihabiskan atau dikembalikan dulu; dokumen yang sudah diposting tetap sah.

## 8. Sampai fitur ini selesai

- UAT alur utama (A8) memakai **part satu proses** (34 part di file import).
- Part multi-proses jangan dipakai untuk produksi asli. Bila harus dicoba, isi hasil **sekali saja** per WO, jangan di setiap baris prosesnya.

## 9. Tidak termasuk

- QC di antara proses (P-9 b), subcon, kapasitas dan urutan mesin yang lebih rinci.
- Perhitungan biaya per proses.
- Scan barcode per proses.

**Pilihan owner:** ☑ Setuju, pakai usulan (2026-12-24)
