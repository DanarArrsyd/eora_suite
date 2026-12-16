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
| R-2 | Paired dengan input COIL | (a) **boleh: "pairs per cycle" = pcs per sisi per stroke (cavity per sisi); BOM satu baris coil dalam KG; tanpa pembulatan lembar**; (b) tidak | **(a)** — dibutuhkan REINF G |
| R-3 | Output paired langsung FINISHED | (a) **boleh bila proses bersama adalah satu-satunya proses (mis. FOOTREST NUT 1/1)**; (b) tetap wajib semi-finished, lalu "proses" kosong ke FG | **(a)** — tanpa langkah palsu |
| R-4 | Batas jumlah operasi paired | **tetap satu operasi** (proses bersama); proses lanjutan selalu routing per sisi | sesuai kolom ini |
| R-5 | Item semi-finished per sisi | (a) **dibuat otomatis saat import dengan kode `<ID PART>-B` dan nama `<PART NAME> (BLANK)`**, lot-controlled, satuan PCS; (b) diisi owner manual | **(a)** — owner tinggal cek |
| R-6 | Perencanaan | **MRP menetting RH dan LH terpisah, lalu mengambil kekurangan yang lebih besar dalam stroke (coil) atau lembar utuh (sheet); material dibeli dan dijadwalkan sekali (sama dengan D-132)** | sesuai kolom ini |
| R-7 | Posting dan selisih material | **konsumsi diukur sekali; Good/NG dan lot per sisi; T dan selisih material dihitung per sisi tanpa menghitung input dua kali (BR-OUT-09, doc 35)**; coil memakai profil konversi COIL_V1 dengan cavity per sisi | sesuai kolom ini |
| R-8 | SPK | (a) **WO paired tampil sebagai satu baris SPK dengan dua output (RH dan LH) dan satu jam mesin**; (b) dua baris | **(a)** — satu stroke, satu jam mesin |
| R-9 | Mengubah sifat RH/LH setelah import | **lewat revisi routing biasa (tanpa tombol khusus): tambah atau lepas pasangan, ubah pairs per cycle, berlaku mulai tanggal tertentu, disetujui orang kedua; WO yang sudah rilis tetap memakai versinya** | sesuai kolom ini — menjawab permintaan owner soal "tombol ubah" |
| R-10 | Data di Excel | **kolom baru di DB MASTER: `POLA RH/LH` (A/B/C), `ID PASANGAN`, `PCS PER SISI PER CYCLE`; owner mengisi untuk 3 pasangan yang sudah digabung dan 18 usulan di sheet USULAN RH-LH; file import Routing/BOM/semi-finished dibuat dari kolom itu** | sesuai kolom ini |

## 3. Contoh hasil import (setelah R-1..R-10 disetujui)

**REINF G RH/LH** (coil, 2 cavity: 1 RH + 1 LH per stroke):

| Item | Jenis | Routing | BOM |
|---|---|---|---|
| AMI009-B REINF G RH (BLANK) | semi-finished | PROGRESSIVE di P1, paired dengan AMI010-B, 1 pcs per sisi per stroke | coil MJSH270 1,8 × 312 dalam KG per stroke |
| AMI010-B REINF G LH (BLANK) | semi-finished | (output pasangan dari routing AMI009-B) | — |
| AMI009 REINF G RH | finished | BENDING 1 (C4) → BENDING 2 (C5) | 1 pcs AMI009-B |
| AMI010 REINF G LH | finished | BENDING 1 (C4) → BENDING 2 (C5) | 1 pcs AMI010-B |

**PLATE FOOTREST NUT RH/LH** (satu proses): routing SUP086 BLANK+PI paired dengan SUP087 (keduanya finished, R-3), satu BOM sheet.

## 4. Kriteria terima

1. Routing paired dengan input coil bisa disetujui, dirilis jadi satu WO, diposting dengan satu konsumsi coil dan Good/NG per sisi.
2. Paired dengan output finished hanya diterima bila routing itu satu operasi.
3. MRP tidak membeli material dua kali; kekurangan RH dan LH dihitung terpisah lalu dibulatkan per stroke atau per lembar.
4. SPK menampilkan WO paired sebagai satu baris dengan dua output.
5. Revisi routing bisa menambah atau melepas pasangan; WO lama tidak berubah.
6. Import Routing dan Items menerima kolom pasangan dan membuat item semi-finished `-B` bila diminta.
7. Plate Grip (sheet, semi-finished) tetap berjalan seperti sekarang (regression).

## 5. Tidak termasuk

- Operasi bersama di tengah atau di akhir routing (setelah RH dan LH berpisah).
- Lebih dari dua output per stroke (mis. 4 part berbeda dari satu die).
- Tombol ubah massal di luar revisi routing.

## 6. Waktu

Usulan: dikerjakan **sebelum import Routing/BOM ke produksi** (item, customer, material spec boleh diimport lebih dulu), sebagai item M7 **A16**. Perkiraan: PR-1 backend (migrasi kecil: pairs per cycle untuk coil, output finished, MRP/SPK), PR-2 import + layar routing + panduan.
