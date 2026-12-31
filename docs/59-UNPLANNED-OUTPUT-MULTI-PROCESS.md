# 59 — Hasil Tanpa WO untuk part dengan beberapa proses — lembar keputusan

**Status:** **APPROVED (owner, 2026-12-29: "Setuju deh pake usulan lo dulu aja")** — H-1 sampai H-5 sesuai usulan; alurnya mungkin dirombak lagi nanti. Dikerjakan 2026-12-31 atas kata owner ("Gas V-5"): D-177, BR-OUT-13.

**Dasar:** temuan V-5 dari UAT §A14 sampai §A17 (`docs/uat/M7-UAT.md`). Aturan terkait: D-162 (doc 49, Hasil Tanpa WO), D-173 (doc 58, part dengan beberapa proses), D-109 (WO manual dirilis orang kedua), D-135 (satu pemilik bahan).

## 1. Masalahnya

Doc 58 §6 butir 8 menetapkan bahwa Hasil Tanpa WO tetap berjalan seperti sebelum A22. Akibatnya laporan tidak mengenal proses: apa pun yang dilaporkan dianggap **part jadi**.

Bukti di tenant demo (2026-12-26, part fiktif `BRK-A100`: forming di `PRS-200`, lalu las nut di `WLD-NUT`):

| Dokumen | Yang tercatat |
|---|---|
| `UPO-P1-2026-0002` di `PRS-200` | Bahan: 5 KG coil dan 10 nut |
| `PRD-P1-2026-0010` | 30 pcs `BRK-A100` masuk antrean QC akhir |
| `QCD-P1-2026-0007` | 30 pcs diloloskan QC |
| `FGR-P1-2026-0004` | 30 pcs masuk rak FG |

30 pcs itu tidak pernah lewat las. Yang bisa mencegahnya hanya mata inspector QC; sistem tidak memberi tanda apa pun.

Sejak perbaikan V-1, coil dan nut `BRK-A100` ada di line yang berbeda. Satu laporan tidak bisa lagi mencatat keduanya, jadi untuk part seperti ini laporannya juga tidak akan pernah lengkap.

## 2. Seberapa banyak part yang kena

Dari file routing yang disiapkan untuk import (167 part):

| Kelompok | Part | Risiko |
|---|---|---|
| Satu proses | 34 | Tidak ada; laporan sudah benar |
| Beberapa proses, semua di **satu line** | 81 | Kecil: pelapor bisa menyelesaikan semua proses di line itu. Salah hanya bila yang dilaporkan masih setengah jadi |
| Beberapa proses di **lebih dari satu line** | 52 | **Pasti salah**: satu laporan hanya untuk satu line, jadi part-nya belum mungkin selesai |

## 3. Yang sudah bisa tanpa Hasil Tanpa WO

- **Sisa coil dihabiskan untuk part yang WO-nya masih jalan:** catat di WO itu. Hasil lebih banyak dari WO memang boleh, dan lebihnya menjadi sisa setengah jadi (D-173, P-7).
- **Customer minta mendadak:** PPC membuat WO manual dan orang kedua merilisnya (D-109). Dalam mode operator tunggal, Supervisor bisa melakukan keduanya (D-167).

Yang tidak tertampung hanya part multi-line yang dikerjakan **sebelum** ada WO-nya. Apakah itu benar terjadi belum pernah dikonfirmasi (doc 49 §1 dan U-6).

## 4. Pilihan

| | A. Tolak part multi-line | B. "Selesai sampai proses mana" | C. Satu laporan per proses | D. Biarkan |
|---|---|---|---|---|
| Cara kerja | Part yang prosesnya di lebih dari satu line tidak bisa dilaporkan tanpa WO. Pesannya menyuruh minta WO ke PPC | Pelapor memilih proses terakhir yang sudah dikerjakan di line itu. Bila belum proses terakhir, hasilnya menjadi barang setengah jadi dan dikembalikan ke rak | Tiap proses yang dihitung punya laporannya sendiri, seperti hasil di WO | Seperti sekarang; mengandalkan QC |
| 34 part satu proses | Tidak berubah | Tidak berubah | Tidak berubah | Tidak berubah |
| 81 part satu line | Tetap bisa, dengan pernyataan "semua proses selesai" | Bisa, juga saat masih setengah jadi | Bisa, tetapi input berkali-kali | Bisa; setengah jadi terhitung part jadi |
| 52 part multi-line | **Harus lewat WO** | Bisa | Bisa | **Salah catat** |
| Barang belum selesai bisa jadi FG? | Tidak untuk multi-line; untuk satu line hanya bila pernyataannya salah | Tidak, kecuali salah pilih proses | Tidak | **Ya** |
| Beban operator | Menunggu WO untuk 52 part | Satu pilihan tambahan | Paling berat | Tidak ada |
| Pekerjaan | Kecil: satu PR, tanpa migrasi | Besar: ledger, aturan database, pengembalian ke rak, MRP; dua PR dengan migrasi | Lebih besar dari B | Tidak ada |

## 5. Usulan

**A sekarang, sebelum tenant data asli (A20). B baru dikerjakan bila pilot menunjukkan kasusnya nyata.**

A menutup semua kasus yang pasti salah dengan perubahan kecil, dan jalur penggantinya sudah ada. B menyentuh ledger untuk kejadian yang belum terbukti ada. A tidak menghalangi B: penolakannya tinggal diganti dengan pilihan proses.

Harga yang dibayar: bila produksi terlanjur mengerjakan part multi-line tanpa WO, hasilnya baru bisa dicatat setelah PPC membuat WO dan orang kedua merilisnya. Barangnya tetap ada di line, tetapi belum terlihat di EORA selama menunggu.

## 6. Keputusan yang diminta (usulan dicetak **tebal**)

| # | Keputusan | Pilihan | Usulan |
|---|---|---|---|
| H-1 | Aturan | A, B, C atau D di §4 | **A sekarang, B bila kasusnya nyata** |
| H-2 | Part mana yang ditolak | (a) **yang prosesnya di lebih dari satu line**; (b) semua part dengan beberapa proses | **(a)** — (b) menutup 133 dari 167 part, termasuk 81 yang bisa selesai di satu line |
| H-3 | Part dengan beberapa proses di satu line | (a) **pelapor mencentang "Semua proses sudah selesai: …" dengan nama prosesnya sebelum mengirim**; (b) tanpa pernyataan | **(a)** — satu centang, dan tercatat di laporan |
| H-4 | Yang dilihat pelapor | (a) **part multi-line tetap tampil di pilihan, tidak bisa dipilih, dengan alasannya**; (b) disembunyikan | **(a)** — kalau hilang begitu saja, operator mengira master datanya salah |
| H-5 | Kapan | (a) **sebelum tenant data asli (A20)**; (b) setelah pilot | **(a)** |

## 7. Kriteria terima untuk A

1. Laporan untuk `BRK-A100` ditolak di `PRS-200` maupun `WLD-NUT`, juga lewat API. Pesannya menyebut line-nya dan apa yang harus dilakukan, misalnya: *BRK-A100 dikerjakan di beberapa line (PRS-200, WLD-NUT). Minta PPC membuat WO, lalu catat hasil tiap proses di sana.*
2. Tidak ada WO, posting atau perpindahan bahan yang tersisa dari laporan yang ditolak.
3. Part satu proses dan pasangan RH/LH berjalan persis seperti sekarang.
4. Part beberapa proses di satu line hanya bisa dikirim setelah pernyataan H-3 dicentang, dan pemeriksa melihat pernyataan itu.
5. Kiriman ulang untuk laporan yang sudah diterima sebelum aturan ini tetap mendapat jawaban lamanya. Laporan lama tetap bisa diperiksa, di-reversal dan dikoreksi.
6. Teks tersedia dalam dua bahasa; panduan OPR, PRL dan PPC serta UAT §A15 diperbarui (contohnya memakai part satu proses).

## 8. Gambaran B, bila nanti dibutuhkan

- Pelapor memilih proses terakhir yang selesai di line itu. Bahan yang diminta adalah bahan semua proses sampai titik itu, atau pcs dari proses sebelumnya.
- Bila bukan proses terakhir, hasil good menjadi barang setengah jadi (`BRK-A100-FORM`), tidak masuk QC akhir, dan dibuatkan permintaan pengembalian supaya gudang menghitung dan menyimpannya di rak. Setelah itu stoknya diusulkan lebih dulu untuk WO berikutnya, seperti sisa biasa (D-173, P-6).
- Yang masih harus diputuskan saat itu: siapa yang menyimpan ke rak, dan apakah WO laporan menunggu barangnya diterima gudang sebelum ditutup.

## 9. Tidak termasuk

- Alasan laporan yang baru, atau laporan tanpa BOM dan routing.
- Memperbaiki laporan lama yang sudah terlanjur salah: itu lewat reversal yang sudah ada.

**Pilihan owner:** ☑ Setuju, pakai usulan (2026-12-29) ☐ Ubah: …
