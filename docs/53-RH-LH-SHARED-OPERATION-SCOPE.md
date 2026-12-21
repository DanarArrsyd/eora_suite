# 53 — Part RH/LH dengan proses pertama bersama — lembar keputusan

**Status:** **APPROVED (D-164, 2026-12-16)** — owner: "Approve, pakai usulan"; R-1..R-10 sesuai usulan. Masuk M7 Fase A sebagai **A16**, sebelum import Routing/BOM ke produksi.

**Dasar:** permintaan owner 2026-12-16 saat merapikan data master untuk import ke produksi (`List Part_ID Part (rapi) 3.xlsx`): beberapa part RH/LH dibuat dalam **satu proses pertama** (1 stroke = 1 RH + 1 LH), lalu proses berikutnya berjalan terpisah per sisi. Contoh: REINF G RH/LH (coil, progressive, lalu bending 1 dan 2), PLATE GRIP RH/LH (sheet, blanking, lalu bending), PLATE FOOTREST NUT RH/LH (sheet, satu proses BLANK+PI). Owner juga ingin sifat seperti ini bisa diubah setelah data diimport. Aturan terkait: D-059 (Semi-Finished Material per tahap), D-131 (blank bersama Beam Inner), D-132 (paired blanking Plate Grip), D-080 (conversion data berversi), BR-OUT-09, BR-PLN-01 (snapshot rilis WO), doc 26 §Import (routing/BOM hasil import masuk DRAFT dan butuh approval).

## 1. Yang sudah ada di EORA

| Pola | Contoh | Sudah didukung? |
|---|---|---|
| **A. Blank bersama, bisa dipakai RH atau LH** | Beam Inner (D-131): satu item blank semi-finished, di-issue ke WO RH atau LH | **Ya** |
| **B. Paired blanking, satu proses menghasilkan RH dan LH sekaligus** | Plate Grip (D-132): satu WO, input **sheet**, dua output semi-finished (RH dan LH), lot dan Good/NG per sisi, material dihitung sekali | **Ya, tapi terbatas:** hanya **satu operasi**, input **SHEET** (dibulatkan ke lembar utuh), dan kedua output harus **semi-finished** |
| **C. RH dan LH terpisah sejak awal** | Part biasa | **Ya** |

Alur "proses pertama bersama, lalu berpisah" sebenarnya **sudah bisa** dengan pola B ditambah multi-level BOM: WO blanking menghasilkan blank RH dan blank LH (semi-finished), lalu routing FG RH dan FG LH masing-masing memakai blank sisinya sendiri. Yang **belum** bisa:

1. **Input COIL** (REINF G progressive): pola B hanya mengenal lembar sheet dan "pairs per sheet".
2. **Output langsung FINISHED** (PLATE FOOTREST NUT, yang hanya punya satu proses): pola B mewajibkan output semi-finished.

## 2. Keputusan yang diminta (usulan dicetak **tebal**)

| # | Keputusan | Pilihan | Usulan |
|---|---|---|---|
| R-1 | Model umum | (a) **tetap tiga pola A/B/C; proses bersama hanya di awal (sebelum berpisah), sisanya routing per sisi lewat item semi-finished**; (b) satu routing dengan operasi bersama di tengah | **(a)** — memakai model yang sudah teruji (D-131, D-132, D-059); stok setelah proses pertama tetap terlihat per sisi |
| R-2 | Paired dengan input COIL | (a) **boleh: `pcs per sisi per cycle` = pcs per sisi per stroke (REINF G: 1, bukan cavity 2); BOM satu baris coil dalam KG **per stroke** (berat satu stroke, mis. REINF G 0,5907 kg); kebutuhan WO = (qty per sisi ÷ pcs per sisi per cycle) × KG per stroke; COIL_V1 `parts_per_stroke` = pcs per sisi per cycle; tanpa pembulatan lembar**; (b) tidak | **(a)** — dibutuhkan REINF G; dasar per stroke mencegah coil terhitung separuh |
| R-3 | Output paired langsung FINISHED | (a) **boleh bila proses bersama adalah satu-satunya proses (mis. FOOTREST NUT 1/1); kedua output tetap lot-controlled dan PCS**; (b) tetap wajib semi-finished, lalu "proses" kosong ke FG | **(a)** — tanpa langkah palsu |
| R-4 | Batas jumlah operasi paired | **tetap satu operasi** (proses bersama); proses lanjutan selalu routing per sisi | sesuai kolom ini |
| R-5 | Item semi-finished per sisi | (a) **dibuat otomatis saat import dengan kode `<ID PART>-<TAHAP>` mengikuti D-059 (mis. `-BLK` untuk blanking, `-PRG` untuk progressive) dan nama `<PART NAME> (<TAHAP>)`**, lot-controlled, satuan PCS; (b) diisi owner manual | **(a)** — owner tinggal cek |
| R-6 | Perencanaan | **MRP menetting RH dan LH terpisah, lalu mengambil kekurangan yang lebih besar dalam stroke (coil) atau lembar utuh (sheet); material dibeli dan dijadwalkan sekali (sama dengan D-132). Bila output pasangan adalah FG (R-3), MPS menetting kedua sisi dari demand masing-masing lalu membuat satu planned order dan satu WO untuk pasangan itu (sekarang item paired hanya dihitung sebagai demand turunan)** | sesuai kolom ini |
| R-7 | Posting dan selisih material | **konsumsi diukur sekali; Good/NG dan lot per sisi; T dan selisih material dihitung per sisi tanpa menghitung input dua kali (BR-OUT-09, doc 35)**; coil memakai profil konversi COIL_V1 dengan cavity per sisi | sesuai kolom ini |
| R-8 | SPK | (a) **WO paired tampil sebagai satu baris SPK dengan dua output (RH dan LH) dan satu jam mesin; hasil kedua sisi dihitung sebagai aktual baris itu (mengubah doc 38 X-2 yang hanya menghitung item WO sendiri); coil tanpa pembulatan lembar**; (b) dua baris | **(a)** — satu stroke, satu jam mesin |
| R-9 | Mengubah sifat RH/LH setelah import | **lewat revisi routing biasa (tanpa tombol khusus): tambah atau lepas pasangan, ubah pairs per cycle, berlaku mulai tanggal tertentu, disetujui orang kedua; WO yang sudah rilis tetap memakai versinya** | sesuai kolom ini — menjawab permintaan owner soal "tombol ubah" |
| R-10 | Data di Excel | **kolom baru di DB MASTER: `POLA RH/LH` (A/B/C), `ID PASANGAN`, `PCS PER SISI PER CYCLE`; owner mengisi untuk 3 pasangan yang sudah digabung dan 18 usulan di sheet USULAN RH-LH; file import Routing/BOM/semi-finished dibuat dari kolom itu. Untuk paired coil, BOM memakai KG per stroke (kolom rumus), **bukan** kolom KG / PCS** | sesuai kolom ini |

## 3. Contoh hasil import (setelah R-1..R-10 disetujui)

**REINF G RH/LH** (coil, 2 cavity: 1 RH + 1 LH per stroke):

| Item | Jenis | Routing | BOM |
|---|---|---|---|
| AMI009-PRG REINF G RH (PRG) | semi-finished | PROGRESSIVE di P1, paired dengan AMI010-PRG, 1 pcs per sisi per stroke | coil MJSH270 1,8 × 312, 0,5907 KG per stroke |
| AMI010-PRG REINF G LH (PRG) | semi-finished | (output pasangan dari routing AMI009-PRG) | — |
| AMI009 REINF G RH | finished | BENDING 1 (C4) → BENDING 2 (C5) | 1 pcs AMI009-PRG |
| AMI010 REINF G LH | finished | BENDING 1 (C4) → BENDING 2 (C5) | 1 pcs AMI010-PRG |

**PLATE FOOTREST NUT RH/LH** (satu proses): routing SUP086 BLANK+PI paired dengan SUP087 (keduanya finished, R-3), satu BOM sheet. Excel sekarang mencatat 39 pcs per lembar; karena angka ganjil, owner mengisi `PCS PER SISI PER CYCLE` per lembar per sisi sebelum import.

## 4. Kriteria terima

1. Routing paired dengan input coil bisa disetujui, dirilis jadi satu WO, diposting dengan satu konsumsi coil dan Good/NG per sisi.
2. Paired dengan output finished hanya diterima bila routing itu satu operasi.
3. MRP tidak membeli material dua kali; kekurangan RH dan LH dihitung terpisah lalu dibulatkan per stroke atau per lembar; untuk pasangan FG, MPS membuat satu planned order dari demand kedua sisi; kebutuhan coil = (qty per sisi ÷ pcs per sisi per cycle) × KG per stroke.
4. SPK menampilkan WO paired sebagai satu baris dengan dua output, dan hasil kedua sisi dihitung sebagai aktual baris itu.
5. Revisi routing bisa menambah atau melepas pasangan; WO lama tidak berubah.
6. Import Routing dan Items menerima kolom pasangan dan membuat item semi-finished `<ID PART>-<TAHAP>` bila diminta.
7. Plate Grip (sheet, semi-finished) tetap berjalan seperti sekarang (regression).

**Dokumen yang ikut diubah di A16 PR-1:** doc 26 §paired blanking, doc 17 paragraf D-132, BR-OUT-09 (konsumsi coil), doc 38 X-2.

## 4a. Implementasi

**PR-1 (`feat/a16-rh-lh-paired`, migration `2026_12_18_007600_add_paired_coil_input`):**

- R-2 coil: routing paired boleh memakai satu bahan baku KG (coil); baris BOM berisi KG per stroke; `pairs_per_sheet` dibaca "pcs per sisi per cycle" (per lembar untuk SHEET, per stroke untuk coil). Material WO = (qty per sisi ÷ pcs per sisi per cycle) × KG per stroke; WO harus kelipatan cycle utuh.
- R-3 (pasangan finished) dipindah ke PR-2 bersama perencanaannya (review PR-1).
- MRP: satu planned order untuk pasangan, kekurangan sisi terbesar dibulatkan ke cycle utuh; kebutuhan coil = stroke × KG per stroke. WO Draft dari Daily Recovery memakai routing pasangan yang berlaku (bukan hanya dari planned order), untuk kebutuhan material dan supply sisi kedua. Daily Recovery / Generate SPK menghitung kapasitas material per stroke coil, sama persis dengan kebutuhan WO.
- Tidak berubah dan sudah benar untuk coil/finished: posting (konsumsi sekali, Good/NG dan lot per sisi), variance (COIL_V1 `parts_per_stroke` per sisi × 2 sisi), jam SPK.
- Test: `PairedCoilTest` (REINF G coil 2 pcs per sisi per stroke: kapasitas, MRP dibulatkan per stroke, rilis cycle utuh, posting; pasangan finished ditolak sampai PR-2) + regresi `PairedBlankingTest` (Plate Grip).

**PR-2 (`feat/a16-pr2-finished-pairs`, migration `2026_12_19_007700_add_finished_pairs`):**

- R-3: kedua output boleh finished (atau keduanya semi-finished seperti sebelumnya); campuran ditolak di API dan database. Routing dan BOM cukup ada di satu part (part utama); WO selalu dibuat untuk part utama.
- R-6 MPS: kedua sisi dinetting dari demand, stok dan supply masing-masing. Per minggu dibuat satu planned order di part utama: kebutuhan sisi terbesar dibulatkan ke cycle utuh, due di hari pertama yang belum tercover dari kedua sisi; kelebihan tiap sisi jadi stok perusahaan untuk minggu berikutnya. Lead time memakai lead time part utama. Minggu yang start-nya sebelum routing pasangan berlaku direncanakan terpisah. Adjust hanya kelipatan pcs per cycle.
- MRP menulis planned order MPS pasangan apa adanya (material sekali), lalu menetting kebutuhan turunan kedua sisi bersama. Bila routing pasangan berubah setelah MPS dihitung sehingga order tidak cocok lagi, MRP menolak (409) dan meminta MPS baru.
- WO pasangan (termasuk Draft dari rencana) dihitung sebagai supply kedua sisi di MPS, Daily Recovery dan Control Tower (delivery at risk), masing-masing dikurangi Good sisinya.
- Daily Recovery: material yang dipakai satu sisi juga membuat sisi lain, tidak dihitung dua kali. Create work order dari sisi mana pun membuat satu WO part utama untuk rencana terbesar, dan kedua rencana menunjuk WO itu.
- Generate SPK: satu WO per customer untuk kebutuhan terbesar kedua sisi. Bila RH dan LH dibeli customer berbeda, hasil yang tidak dibutuhkan customer WO itu dihitung sebagai supply customer lain.
- Perbaikan bersamaan: rencana Daily Recovery yang sudah disimpan sekarang bisa ditautkan ke WO hasil Generate SPK (sebelumnya database hanya menerima WO Draft, sehingga Generate SPK gagal bila ada rencana tersimpan).
- Kepemilikan hasil WO pasangan yang belum jadi, sama di MPS, Daily Recovery dan Control Tower: stok perusahaan, kecuali WO bisa memakai material milik customer-nya sendiri (D-135, D-141). Di Daily Recovery, kebutuhan customer WO itu dipenuhi lebih dulu.
- Output tanpa WO (A15): dilaporkan di part utama dengan jumlah kedua sisi (isi 0 bila tidak ada); laporan dari sisi kedua diarahkan ke part utama.
- Batasan: bila RH dan LH dibeli customer berbeda yang **masing-masing memasok material sendiri**, satu planned order MPS dibagi menurut sisi terbesar per customer, sehingga kebutuhan customer kedua bisa baru muncul di perhitungan berikutnya.
- Batasan: mengganti pasangan (partner lain, atau part utama ditukar) di tengah horizon 12 minggu membuat MPS plant itu ditolak (409) selama kedua pasangan sama-sama berlaku di horizon; menambah, melepas, atau mengubah pcs per cycle tetap bisa.
- Test: `MpsPairPlannerTest`, `FinishedPairTest`.

**PR-3 (`feat/a16-pr3-pair-import-spk`, migration `2026_12_19_007800_count_paired_output_on_spk_lines`):**

- R-5 import Items: kolom opsional **Semi-finished stage** (mis. `PRG`, `BLK`) di baris part finished juga membuat item `<ID PART>-<TAHAP>`, nama `<PART NAME> (<TAHAP>)`, lot-controlled, PCS. Dibuat di import Items, bukan Routing, karena BOM membutuhkan item itu lebih dulu. Part yang sudah ada di EORA: tambahkan item tahapnya sebagai baris SEMI_FINISHED biasa.
- R-10 import Routing: kolom `Paired output item code` dan `Pairs per sheet` (judul tetap supaya file lama jalan) dibaca pcs per sisi per cycle, per lembar atau per stroke coil. BOM pasangan coil berisi KG per stroke.
- Layar routing, MRP, MPS dan WO memakai "per cycle"; beban pasangan di MRP dan MPS ditulis dalam lembar atau stroke.
- R-8 SPK: WO pasangan satu baris dengan dua output dan satu jam mesin, di layar, PDF dan Excel (PDF: dua baris RH dan LH, bagian mesin digabung, owner 2026-12-21; Excel: hasil part kedua di baris bawahnya, tanpa rencana dan jam). Good/NG per sisi; rencana adalah pcs tiap sisi; *Made* mengikuti sisi yang lebih banyak karena satu stroke membuat keduanya. Guard database (`eora_spk_line_done`) memakai hitungan yang sama. Doc 38 X-2 ikut diubah.
- Sisa review PR-2: MPS juga menolak part kedua yang punya pasangan lain di horizon, dan supply WO pasangan semi-finished di MRP memakai aturan kepemilikan yang sama. MRP tetap memeriksa pasangan seluruh plant.
- Test: `ImportTest`, `FinishedPairTest`, `PairedCoilTest`; e2e `spk-line.spec.ts`. UAT: M7-UAT §A16.

## 5. Tidak termasuk

- Operasi bersama di tengah atau di akhir routing (setelah RH dan LH berpisah).
- Lebih dari dua output per stroke (mis. 4 part berbeda dari satu die).
- Tombol ubah massal di luar revisi routing.

## 6. Waktu

Usulan: dikerjakan **sebelum import Routing/BOM ke produksi** (item, customer, material spec boleh diimport lebih dulu), sebagai item M7 **A16**. Perkiraan: PR-1 backend (migrasi kecil: pairs per cycle untuk coil, output finished, MRP/SPK), PR-2 import + layar routing + panduan.
