# 50 — Achievement (pencapaian) per modul — usulan untuk diskusi

**Status:** **PROPOSED** — arah dan keputusan K-1..K-12 menunggu owner. Belum ada kode. Dikerjakan setelah M7 (usulan K-12).

**Dasar:** permintaan owner 2026-12-15: setiap modul yang punya SPK/rencana punya layar pencapaian yang bisa dipantau langsung di web, dengan pilihan tanggal (satu hari atau beberapa hari), untuk semua customer dan per customer. Aturan terkait: D-034 (SO line = identitas demand, schedule line/kanban = anaknya), D-038 (revisi tidak memindahkan qty yang sudah dikirim), D-044 (tanggal produksi vs tanggal kalender), D-141 (owner-aware), D-152 (shipment Replacement), D-162 (output tanpa WO), doc 19 (Control Tower = ruang baca, tidak menulis), CLAUDE.md (tidak ada dashboard dekoratif atau angka palsu).

## 1. Yang diminta owner

| Modul | Pencapaian | Pembanding (target) | Ada datanya sekarang? |
|---|---|---|---|
| Delivery | qty terkirim | kanban / schedule line yang jatuh tempo di rentang tanggal | **Ya** — schedule line + shipment |
| Produksi | FG Good hasil produksi | SPK produksi yang dirilis untuk tanggal produksi di rentang | **Ya** — SPK line + posting produksi (`production_runs.spk_line_id`) |
| Quality | lot/pcs selesai final inspection | SPK Quality Final Inspection | **Belum** — modul SPK QC FI belum ada (§4) |

Semua: rentang 1 hari sampai beberapa hari, total semua customer, rincian per customer, dan filter customer.

## 2. Arah yang gw rekomendasikan

1. **Satu layar baca "Achievement" di grup Control Tower** (ruang monitoring PPIC, doc 19; lihat juga doc 52), bukan dashboard terpisah di tiap modul: satu layar dengan tab **Delivery · Production · Quality**, plus tautan "Achievement" dari layar tiap modul yang membuka tab-nya dengan filter yang sama. Satu rumus per tab, satu tempat cek, export Excel dengan cakupan yang sama.
2. **Server menghitung semua angka**, langsung dari ledger dan dokumen (shipment, posting produksi, disposisi QC), dengan `as of` di layar. Tidak ada tabel total yang bisa diedit, tidak ada hitungan di browser.
3. **Tampilan kerja, bukan hiasan:** baris angka utama (pencapaian %, target, selisih qty), tabel per customer, tabel per hari, lalu rincian sampai ke baris kanban / SPK line yang kurang. Grafik hanya batang harian sederhana bila memang membantu membaca tren.
4. **Persen tidak boleh menyesatkan:** pencapaian per baris dibatasi 100 % (kelebihan di satu part tidak menutup kekurangan di part lain); kelebihan dan hasil di luar rencana ditampilkan terpisah, tidak masuk persen.
5. **Quality menyusul** setelah modul SPK QC Final Inspection disetujui dan jadi; tab-nya dirancang sekarang supaya bentuknya sama.

## 3. Keputusan yang diminta (usulan dicetak **tebal**)

| # | Keputusan | Pilihan | Usulan |
|---|---|---|---|
| K-1 | Bentuk | (a) **satu layar Achievement di grup Control Tower dengan tab per modul + tautan dari tiap modul**; (b) layar achievement di dalam tiap modul | **(a)** — semua monitoring di satu tempat (doc 52) |
| K-2 | Rumus Delivery | (a) **dua angka: Qty achievement = Σ min(terkirim sampai akhir rentang, qty kanban) ÷ Σ qty kanban yang jatuh tempo di rentang; On-time = % baris kanban yang terkirim penuh pada atau sebelum tanggal jatuh temponya**; (b) hanya qty %; (c) hanya on-time % | **(a)** — qty % menjawab "berapa yang terpenuhi", on-time % menjawab "tepat waktu atau tidak" |
| K-3 | Kanban terlambat dari sebelum rentang | (a) **ditampilkan terpisah sebagai "Backlog dari sebelumnya" (qty dan jumlah baris), tidak masuk persen rentang ini**; (b) dimasukkan ke persen | **(a)** — persen hari ini tidak turun karena utang kemarin, tapi utangnya tetap terlihat |
| K-4 | Yang tidak dihitung di Delivery | **shipment Replacement (D-152) dan kelebihan kirim tidak menambah pencapaian kanban; kanban yang dibatalkan tidak jadi pembagi; revisi kanban memakai qty yang berlaku (D-038)** | **sesuai kolom ini** |
| K-5 | Rumus Production | (a) **Σ min(Good yang diposting pada SPK line, qty rencana SPK line) ÷ Σ qty rencana SPK line dari SPK yang dirilis untuk tanggal produksi di rentang (revisi terakhir); baris carry-over (doc 38) dihitung per rantai dari baris asalnya: qty-nya masuk pembagi hanya bila baris asalnya di luar rentang, jadi sisa yang dibawa ke hari berikutnya tidak dihitung dua kali**; NG ditampilkan sebagai NG rate; (b) dibanding qty WO | **(a)** — SPK adalah rencana harian yang dirilis |
| K-6 | Hasil di luar SPK | **output dari run tanpa SPK line dan output *Unplanned* (D-162) ditampilkan sebagai "Di luar rencana", tidak masuk persen; kelebihan di atas SPK line ditampilkan sebagai "Lebih dari rencana"** | **sesuai kolom ini** |
| K-7 | Customer di Production | (a) **production customer di WO (owner-aware, D-157); bila kosong, customer demand-nya; tanpa keduanya = "Tanpa customer (stok)"**; (b) hanya customer demand | **(a)** |
| K-8 | Dasar tanggal | **Delivery: tanggal jatuh tempo kanban dan tanggal kirim di zona waktu plant; Production: tanggal produksi (D-044, shift malam ikut tanggal produksinya)** | **sesuai kolom ini** |
| K-9 | Rentang | (a) **1–92 hari, default hari ini; ringkasan per hari di rentang**; (b) bebas | **(a)** — batas supaya layar tetap cepat di PC kantor |
| K-10 | Target dan warna | (a) **target per tenant per tab (default 100 % qty, 95 % on-time); badge hijau bila ≥ target, kuning bila ≥ target − 10 poin, merah di bawahnya**; (b) tanpa target | **(a)** — badge saja, tanpa angka palsu |
| K-11 | Izin | **`achievement.delivery.view`, `achievement.production.view`, `achievement.quality.view`; default: PPC, SUP, AUD semua tab; DLV/FGW Delivery; PRL Production; QCS/QCI Quality** | **sesuai kolom ini** |
| K-12 | Kapan | (a) **M8 slice pertama: Delivery + Production; Quality setelah modul SPK QC FI (§4)**; (b) masuk M7 sebelum pilot | **(a)** — M7 fokus siap pilot; pencapaian paling berguna setelah ada data pilot nyata |

## 4. Modul berikutnya yang dibutuhkan: SPK Quality Final Inspection

Owner akan membuat SPK QC Final Inspection dari **data Before Check**, **rencana produksi** dan **data kanban**. Ini modul baru dan butuh lembar keputusan sendiri sebelum kode. Pertanyaan yang perlu dijawab di sana:

1. Satuan rencana: per lot, per part per hari, atau per shift; siapa membuat dan siapa merilis (QCS?).
2. Prioritas: urutan dari kanban terdekat, umur Pending QC / Before Check, atau manual.
3. Kapasitas inspeksi: jam inspektor per shift dan waktu inspeksi per part (mirip jam SPK produksi).
4. Hubungan dengan disposisi QC yang sudah ada (`QC_DISPOSITION`, D-113): FI SPK hanya rencana; hasil tetap dibaca dari disposisi (satu ledger), sama seperti SPK produksi.
5. Revisi dan carry-over sisa ke hari berikutnya, mengikuti pola doc 38.

Setelah itu, tab Quality memakai rumus yang sejajar dengan K-5: pcs yang selesai didisposisi pada baris FI SPK ÷ pcs rencana baris FI SPK, dengan reject rate terpisah.

## 5. Pola untuk modul lain

Setiap modul baru yang punya SPK/rencana harian (mis. SPK QC FI, nanti SPK gudang atau delivery plan) menambah satu tab dengan pola yang sama: rencana yang dirilis sebagai pembagi, hasil dari ledger/dokumen sebagai pembilang, batas 100 % per baris, kelebihan dan di luar rencana terpisah, filter tanggal + customer + part, export dengan cakupan yang sama.

## 6. Rencana kerja (setelah K-1..K-12 disetujui)

1. Spesifikasi rumus dan query (doc 15 BR-ACH-*, doc 24 endpoint `GET /api/v1/achievement/{delivery|production}`), dengan contoh hitung yang diperiksa owner.
2. PR-1 backend: query server, izin, test rumus (termasuk kanban revisi, Replacement, run tanpa SPK, output *Unplanned*, shift malam).
3. PR-2 frontend: menu Achievement, filter tanggal + customer + part, tabel per customer dan per hari, rincian, export; desktop dan PWA.
4. Tab Quality setelah modul SPK QC FI.
