# 54 — Rework Order (repair sebelum final QC) — lembar keputusan

**Status:** **APPROVED (D-165, 2026-12-16)** — owner: "Approve, pakai usulan"; W-1..W-11 sesuai usulan. Masuk M7 Fase A sebagai **A17**, sebelum UAT A8.

**Dasar:** owner 2026-12-16: (1) hasil produksi yang sudah diinput ternyata harus masuk **area repair** dulu sebelum final QC; (2) tim **Final Inspect QC** menemukan barang yang harus direpair saat pengecekan; (3) barang **retur customer** (tukar guling, A10) harus direpair, dicek QC lagi, lalu masuk FG. Repair dikerjakan **tim/MP khusus repair**. Untuk sekarang cukup qty **Good** dan **Reject**; laporan harian repair dibahas nanti. Aturan terkait: BR-OUT-06 (Rework Order, D-011, ditunda ke M8), D-113 (disposisi QC: Rework → NG area `REWORK`; dari HOLD hanya Reject), BR-QC-02, BR-QC-03 (SoD), D-152 R-9 (barang retur di HOLD belum boleh rework sampai eksekusi rework ada) dan R-10 (keputusan atas barang retur tidak membuka hasil WO asal), D-043 (kelas supply), doc 16 §Quality (Rework → Rework Order).

## 1. Kondisi sekarang

| Kejadian | Ada? | Catatan |
|---|---|---|
| Input produksi dengan NG rework | **Ada** | posting produksi: NG rework → NG area, status `REWORK` |
| Final QC menemukan barang yang perlu repair | **Ada** | disposisi QC **Rework** (alasan DIMENSION / VISUAL / BURR / CRACK / MATERIAL / OTHER) → NG area, `REWORK` |
| Barang retur customer (HOLD) masuk repair | **Tidak** | R-9: dari HOLD hanya Reject atau Release lewat QCS |
| **Mengerjakan repair dan mengembalikan hasilnya ke final QC** | **Tidak** | dokumen `REWORK_POSTING` sudah ada di ledger, tapi masih ditolak database ("menunggu M4") |

Akibatnya barang berstatus `REWORK` hari ini hanya bisa menumpuk di NG area; satu-satunya jalan keluar adalah koreksi stok, yang tidak boleh dipakai untuk alur rutin.

## 2. Alur yang diusulkan

```
Posting produksi (NG rework) ──┐
Final QC: disposisi Rework ────┼──→ Area repair (status REWORK) ──→ Rework Order ──→ Good   → Pending QC → final QC lagi → QC release → FG Receipt → FG
Barang retur (HOLD): Rework ───┤                                                  └→ Reject → NG area (REJECTED)
FG di gudang: tarik ke repair ─┘  (QCI ajukan, QCS setuju)
```

## 3. Keputusan yang diminta (usulan dicetak **tebal**)

| # | Keputusan | Pilihan | Usulan |
|---|---|---|---|
| W-1 | Siapa mengerjakan | (a) **role baru `RPR` (Repair) untuk tim repair dengan izin `production.rework.*`; PRL dan SUP juga boleh**; (b) PRL saja | **(a)** — sesuai tim/MP khusus repair |
| W-2 | Area repair | (a) **lokasi bertipe NG area bernama mis. `REPAIR-01`; disposisi QC dan posting produksi memilih lokasi terpisah per hasil: Rework ke area repair (default), Reject ke NG area biasa** (sekarang satu lokasi NG dipakai untuk keduanya); (b) work center baru | **(a)** — tanpa perencanaan kapasitas di tahap ini |
| W-3 | Dokumen | **Rework Order `RWO-<plant>-<tahun>-NNNN`: lot `REWORK`, qty, lokasi asal, catatan; dibuat tim repair, PRL atau QCS (QCS memakai izin `production.rework.create`, tanpa izin posting); posting hasilnya bernomor `RWK-<plant>-<tahun>-NNNN` (dokumen ledger `REWORK_POSTING`)** | sesuai kolom ini |
| W-4 | Hasil repair | (a) **posting `REWORK_POSTING`: qty Good → QC area `PENDING_QC` (final QC lagi), qty Reject → NG area `REJECTED` dengan alasan; sisa tetap `REWORK` untuk posting berikutnya; lot tetap sama sehingga trace tidak putus; setiap posting repair dan setiap keputusan QC atas stok hasil repair **ditandai** (seperti `customer_return_dispositions`), lalu dikecualikan dari finalitas rekonsiliasi WO, dari pengecekan reversal yang tertunda, dan dari pembukaan ulang hasil FINAL setelah reversal**; (b) lot baru untuk hasil repair | **(a)** — barangnya sama, hanya diperbaiki |
| W-5 | Data yang dicatat | **qty Good dan Reject saja (owner 2026-12-16); jam kerja, material tambahan dan laporan harian repair dibahas nanti** | sesuai kolom ini |
| W-6 | Barang retur customer | (a) **inspector boleh memutus HOLD → Rework (dalam policy) untuk barang retur dan barang HOLD lain; hasil repair barang retur tetap tidak membuka hasil WO asal (R-10) dan tercatat di laporan Temuan customer; tanda barang retur ikut terbawa lewat `REWORK` → `PENDING_QC`; release barang retur setelah repair tetap **di luar policy** (QCI mengajukan, QCS menyetujui, sama seperti R-9)**; (b) hanya barang retur | **(a)** — mengubah D-113 (3) dan D-152 R-9; rework lebih aman daripada release |
| W-7 | Pemisahan tugas | **yang memposting hasil repair tidak boleh me-release lot itu (seluruh lot) di final QC; untuk item tanpa lot: siapa pun yang memposting repair item itu di plant tersebut (sama seperti SoD-01 untuk output produksi); juga ditolak database** | sesuai kolom ini |
| W-8 | Rekonsiliasi WO | **repair tidak membuka hasil WO yang sudah FINAL (lewat penandaan di W-4; mengubah BR-REC-05 / ADR-0005 untuk stok bertanda); qty repair dicatat per lot dan dilaporkan terpisah (asal NG, Fase B2)** | sesuai kolom ini |
| W-9 | Planning | **stok `REWORK` tampil sebagai kolom "dalam repair" di Daily Recovery dan Stock & Availability (B3), tidak dihitung sebagai FG siap kirim atau supply** | sesuai kolom ini |
| W-10 | Kapan | (a) **M7 Fase A sebagai A17, sebelum UAT A8**; (b) M8 | **(a)** — kasus ini akan muncul di minggu pertama pilot |
| W-11 | FG di gudang ditemukan perlu repair (jaga-jaga) | (a) **dokumen baru "tarik FG ke repair" (`FG_RECALL`, `FRC-<plant>-<tahun>-NNNN`): inspector mengajukan lot + qty + alasan, QCS menyetujui (orang kedua, karena stok siap kirim berkurang); stok `UNRESTRICTED` di gudang FG pindah ke area repair sebagai `REWORK`, lot dan owner tetap; qty tidak boleh melebihi stok tersedia yang belum dialokasikan untuk lot, lokasi dan owner itu, dicek lagi saat QCS menyetujui (dengan lock, karena alokasi bisa terjadi di antara pengajuan dan persetujuan); pengajuan tidak memesan stok; stok yang sudah dialokasikan atau di-pick harus dilepas dulu; lalu ikut Rework Order seperti W-4; pembatalan lewat reversal dengan persetujuan, dan Rework Order setelahnya harus di-reversal lebih dulu (doc 16)**; (b) pakai koreksi stok | **(a)** — tercatat, bisa ditelusuri, tidak lewat koreksi stok |

## 4. Contoh

Final QC memeriksa 100 pcs lot L-0412: 90 release, **10 rework (BURR)** → `REPAIR-01` / `REWORK`. Tim repair membuat `RWO-P1-2026-0001` untuk 10 pcs, lalu memposting **8 Good, 2 Reject**: 8 pcs kembali ke `QC-01` / `PENDING_QC`, 2 pcs ke `NG-01` / `REJECTED`. Inspector lain me-release 8 pcs → FG Receipt. Trace lot L-0412 menunjukkan produksi → QC → repair → QC → FG.

Barang di gudang FG ternyata ada 20 pcs penyok: inspector mengajukan **tarik ke repair** dengan alasan VISUAL, QCS menyetujui → 20 pcs pindah ke `REPAIR-01` / `REWORK` → Rework Order seperti di atas.

Barang retur 5 pcs karat (HOLD): inspector memutus **Rework** → repair 5 Good → final QC → release → FG Receipt; bisa dipakai untuk pengiriman tukar guling.

## 5. Kriteria terima

1. Lot `REWORK` dari posting produksi, disposisi QC dan barang retur bisa dibuatkan Rework Order dan diposting Good/Reject; jumlah tidak pernah melebihi qty `REWORK` di lokasi itu.
2. Good kembali `PENDING_QC` di QC area; final QC memutus seperti biasa; yang memposting repair tidak bisa me-release lot itu.
3. HOLD → Rework diterima untuk barang retur dan HOLD lain; Release dari HOLD tetap butuh QCS.
4. Barang retur yang direpair tidak mengubah rekonsiliasi WO asal; release barang retur setelah repair butuh QCS; hasil repair yang kembali `PENDING_QC` tidak menahan finalitas WO, dan reversal keputusan QC atas stok itu tidak membuka hasil WO yang sudah FINAL (test: retur direpair, keputusan QC di-reversal, WO tetap FINAL).
5. Stok `REWORK` tampil terpisah dan tidak dihitung sebagai FG siap kirim.
6. Reversal posting repair mengembalikan qty ke `REWORK` (dengan persetujuan seperti reversal lain).
7. FG di gudang bisa ditarik ke repair lewat pengajuan inspector dan persetujuan QCS (bukan orang yang sama); qty di atas stok tersedia yang belum dialokasikan ditolak, juga saat disetujui; stok yang dialokasikan atau di-pick ditolak; setelah repair dan final QC, barang masuk FG lagi lewat FG Receipt.
8. Panduan role RPR, QCI, QCS dan PRL serta skrip UAT diperbarui.

## 5a. Implementasi

Tiga PR: **PR-1** backend (role RPR, Rework Order, posting repair, HOLD → Rework, pemisahan tugas, reversal), **PR-2** `FG_RECALL` (W-11) dan kolom "dalam repair" di planning (W-9), **PR-3** layar, panduan role dan UAT.

PR-1 (migration `007900`), rincian yang tidak tertulis di W-1..W-8:

- Area repair dikenali dari kode lokasi yang berawalan `REPAIR`. Plant tanpa lokasi itu tetap memakai NG area untuk keduanya.
- Satu lot di QC/NG area bisa berisi barang produksi, hasil repair dan retur sekaligus. Database menghitung sisa tiap asal per baris stok (`eora_stock_pools`); satu dokumen hanya mengambil satu asal, retur dulu, lalu hasil repair, lalu produksi.
- Transfer dan split lot stok hasil repair atau retur ikut membawa tandanya.
- Permintaan release yang menunggu persetujuan tidak mengubah asal barang: barang retur yang sedang diajukan tidak bisa di-release langsung. Database juga menolak dokumen yang mengambil lebih banyak dari sisa asal yang ditandainya.
- Barang `REWORK` yang masih diminta Rework Order OPEN tidak bisa dipindah, dan disposisi QC atau posting produksi asalnya tidak bisa di-reversal, sebelum order itu diposting atau dibatalkan.
- Barang Reject tidak pernah otomatis masuk area repair; plant yang hanya punya area repair harus memilih lokasi.
- W-7 berlaku juga untuk lot hasil split dari lot yang direpair. Keputusan selain release (mis. Reject) tetap boleh oleh yang merepair.
- Rework Order yang seluruh qty-nya terposting menjadi COMPLETED; reversal posting membukanya lagi. Order OPEN bisa dibatalkan dengan alasan, sisa qty bebas untuk order lain.
- Reversal dokumen ditolak bila barang yang ditaruhnya di QC/NG area sudah diputus, direpair atau dipindah, walaupun baris stok yang sama masih berisi barang lain dari lot itu.

PR-2 (migration `008000`), rincian:

- Izin baru `quality.fg_recall.view/create/approve`. QCI dan QCS boleh mengajukan; QCS memutus, tidak pernah yang mengajukan.
- Alasan memakai daftar alasan QC (DIMENSION, VISUAL, BURR, CRACK, MATERIAL, OTHER dengan catatan).
- Reversal ditolak begitu ada posting repair, transfer atau split yang mengambil barang dari baris stok itu setelah penarikan, walaupun baris itu terisi lagi oleh barang lain; dokumen itu di-reversal dulu. Barang retur customer dihitung terpisah.
- Reversal penarikan disetujui **QCS** (`quality.fg_recall.approve`), bukan INV atau CSA (owner, 2026-12-23; migration `008100`), seperti reversal keputusan QC (D-113 (5)).
- Kolom "In repair" tampil di Daily Recovery dan di FG Available / Reserved (Control Tower). Layar Stock & Availability (doc 52, B3) belum dibangun; saat dibangun, kolom "dalam repair" ikut di sana.

PR-3, layar: Production → **Rework Orders**, Quality → **FG Back to Repair**, pilihan area Rework dan Reject di form QC dan produksi (muncul bila plant punya lebih dari satu pilihan), Rework dari HOLD, permintaan release barang retur setelah repair, dan catatan asal barang di baris stok QC (`GET /quality/stock-lines/{id}/origins`).

## 6. Tidak termasuk

- Jam kerja repair, material tambahan, laporan harian repair (dibahas nanti).
- Perencanaan kapasitas tim repair.

**Dokumen yang ikut diubah saat PR:** D-113 (3), D-152 R-9 di doc 45, BR-QC-02, BR-REC-05 / ADR-0005 (stok hasil repair bertanda), BR-OUT-06 (dipakai sesuai W-4), doc 04 baris `REWORK_POSTING` dan `FG_RECALL` (baru), doc 18 (role RPR, izin `production.rework.*`).
