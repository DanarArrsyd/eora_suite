# 46 — UI ringkas: tabel satu baris, teks minimal, tombol dan card — lembar keputusan

**Status:** **APPROVED (D-154, 2026-12-09)** — owner: "Approve, pakai usulan"; U-1..U-11 sesuai usulan. M7 **A12**, dikerjakan sebelum UAT A8. Contoh sebelum/sesudah: [`design/mockups/06-ui-declutter.html`](../design/mockups/06-ui-declutter.html).

**Dasar:** permintaan owner 2026-12-09 ("minimal word", tabel tanpa wrap, palet tombol, card lebih rapi dan presisi). Mengubah sebagian ADR-0010 / D-029 (default density Comfortable). Token warna, Inter, dual sidebar dan tema tunggal Modern Corporate Blue **tidak berubah** (D-021).

## 1. Temuan (audit kode, 2026-12-09)

| Area | Temuan | Akibat |
|---|---|---|
| Tabel | Komponen tabel sudah satu baris (teks panjang dipotong "…" + tooltip). Tapi **178 kolom** punya baris kedua kecil di bawah nilai utama (mis. nama + e-mail di Users) | baris terlihat "wrap", tinggi tidak rata; bertentangan dengan aturan "no compound rows" (tokens §5) |
| Density | Default **Comfortable** 44 px (D-029) | lebih sedikit baris per layar |
| Teks | **154** deskripsi (judul halaman, dialog, halaman kosong), banyak 2 kalimat; **53** hint form, 6 lebih dari 80 karakter | layar ramai, user tidak membaca |
| Tombol | Hanya primary / secondary / ghost / link / destructive. Destructive hampir tidak dipakai (2×). Tombol pemicu aksi merusak di halaman (Cancel SPK, Revoke role) tampil sama dengan tombol biasa; tidak ada urutan tombol yang ditetapkan | aksi berbahaya tidak menonjol, posisi tombol berubah-ubah antar layar |
| Card | Panel samping sempit memaksa label dan nilai bersebelahan; pesan error terjepit (contoh: kartu *Logo for documents*, kata "Forbidden" terpotong per huruf) | terlihat tidak rapi, sulit dibaca |

## 2. Prinsip

1. **Satu sel, satu nilai, satu baris.** Info tambahan jadi kolom sendiri atau pindah ke detail.
2. **Kata secukupnya.** Judul + tombol sudah menjelaskan; penjelasan panjang pindah ke panduan role (`docs/guide`, Indonesia).
3. **Warna tombol = akibatnya.** Biru = lanjut, merah = merusak / tidak bisa dibatalkan, putih = batal / kembali, tanpa bingkai = ikon.
4. **Grid yang sama di semua card.** Jarak, padding, judul dan posisi aksi tetap.

## 3. Keputusan

| ID | Pertanyaan | Opsi | Usulan |
|---|---|---|---|
| U-1 | Baris kedua di sel tabel | (a) dihapus di semua tabel; info penting jadi kolom sendiri, sisanya ke detail drawer / row expansion — tooltip pada teks bebas yang terpotong hanya pelengkap (muncul saat hover dan focus), tidak pernah satu-satunya jalan; kode (nomor dokumen, lot, item) **tidak pernah dipotong** — kolomnya selebar kode terpanjang, teks bebas (nama, catatan) yang dipotong "…" + tooltip; (b) dibiarkan | **(a)** |
| U-2 | Density default | (a) **Compact 34 px** untuk semua user baru; toggle tetap ada; (b) tetap Comfortable | **(a)** — mengganti D-029 |
| U-3 | Kalimat di bawah judul halaman | (a) dihapus; (b) maks 1 kalimat | **(a)** |
| U-4 | Dialog konfirmasi | (a) judul = pertanyaan dengan objeknya ("Cancel SPK-P1-2026-0012?"), isi **maks 1 kalimat** tentang akibat, tombol = nama aksinya; (b) tetap | **(a)** |
| U-5 | Halaman kosong | (a) 1 baris + tombol aksi bila ada ("No work orders yet" · **New work order**); (b) tetap | **(a)** |
| U-6 | Hint di bawah field | (a) hanya untuk aturan yang tidak terlihat dari field (format, batas ukuran), **maks 60 karakter**, satu baris; (b) tetap | **(a)** |
| U-7 | Palet tombol | (a) **Primary** biru terisi `#3559C7` — aksi utama, maks **satu per layar/dialog** (Save, Approve, Post, Release). **Secondary** putih + border abu `#CBD5E1` — Cancel, Back, Close. **Danger** merah terisi `#DC2626` — hanya tombol konfirmasi aksi merusak di dialog (Reject, Revoke, Cancel dokumen, Delete, Remove). **Danger outline** (baru) — teks + border merah, latar putih — pemicu aksi merusak di halaman. **Ghost** — tombol ikon (✕ tutup, ⋯ menu), abu, hover `#F1F5F9`. Hijau **tidak** dipakai untuk tombol (hijau = status). (b) sama, tapi Approve hijau | **(a)** — satu aksen biru (D-021); hijau tetap berarti "status OK" |
| U-8 | Urutan tombol | (a) rata kanan; **aksi utama paling kanan**, Cancel di kirinya; aksi merusak di halaman dipisah ke kiri atau ke menu ⋯; (b) bebas per layar | **(a)** |
| U-9 | Card | (a) header 56 px (judul 16/600 kiri, aksi kanan), body padding 20 (16 di HP, sama dengan komponen Card yang sudah ada), jarak antar card 16; label di atas nilai; detail dalam 2 kolom label/nilai; panel samping minimal 320 px atau turun ke bawah card utama; pesan (error/info) selebar card di bawah header; tidak ada card di dalam card; radius 8 (tokens §5); (b) tetap | **(a)** |
| U-10 | Teks tombol dan notifikasi | (a) kata kerja + objek, sentence case; notifikasi memakai kata yang sama ("Revoke role" → "Role revoked"); (b) tetap | **(a)** |
| U-11 | Kapan | (a) M7 sebagai **A12**, frontend saja, sebelum UAT A8 (UAT memakai tampilan final); (b) setelah pilot | **(a)** |
| U-12 | Nama dan nomor part/item, lebar kolom *(owner 2026-12-09, D-155)* | (a) selalu dua kolom: nama dulu, lalu nomor; lebar setiap kolom bisa ditarik seperti Excel, disimpan di browser ini per tabel; klik pinggir kolom = menu Wider / Narrower / Natural width | **(a)** — dipilih |

## 4. Pekerjaan (setelah approval)

1. **Komponen bersama dulu** (`packages/ui`, `packages/features`): `Button` varian `danger-outline`; `DataTable` tanpa baris kedua + default Compact; `EnterprisePage` tanpa deskripsi; `ConfirmDialog` judul-pertanyaan + 1 kalimat; `EmptyState` 1 baris + aksi; `Card` grid/padding/aksi tetap; aturan lint/test yang menolak kembalinya baris kedua dan deskripsi halaman.
   **Tahap 1 (komponen bersama, sementara):** teks kedua di sel tampil di **baris yang sama** setelah `·` (tetap satu baris, tidak ada info yang hilang); kalimat penjelas statis di 15 judul halaman dihapus, konteks record (plant, tanggal, status) tetap satu baris kecil; deskripsi halaman kosong **masih tampil** sampai tiap modul menulis ulang jadi satu baris yang bisa ditindaklanjuti (banyak yang berisi syarat atau akibat). Penjaga: `apps/web/modules/ui-declutter.test.ts` (judul dialog "X this Y", deskripsi halaman statis, deskripsi empty state, baris kedua untuk fakta identitas, sel dua baris, tombol pemicu merusak berupa ghost) — gagal dengan nama file dan baris. Boleh tetap sebagai teks pendamping: tipe/status/tanggal/jumlah, dan rujukan ke dokumen terkait ("carried over from SPK-…", "Corrects …"); kode identitas baris itu sendiri (lot, item, part, WO, plant, gudang, lokasi, customer, orang) selalu kolom.
2. **Per modul** (satu PR per kelompok; menyelesaikan U-1, U-3, U-4, U-5 per layar): Admin + Master Data → Inventory + Materials → Production + Quality → PPIC (MPS, MRP, Daily Recovery, SPK) → Delivery.
3. Docs: `docs/uiux` (density, tombol, page header, sub-line, empty state dan card sudah diperbarui bersama D-154), panduan role ikut menerima penjelasan yang dihapus dari layar.
4. Cek: e2e + axe di 1440 / 1024 / 390 px, tinggi baris 34/44 px terukur, kontras ≥ 4.5:1 untuk teks tombol danger outline (`#DC2626` di putih = 4.83:1; hover memakai pasangan token badge danger `#991B1B` di `#FEE2E2` = 6.80:1 — `#DC2626` di `#FEF2F2` 4.41:1 dilarang).

## 5. Kriteria terima

1. Tidak ada sel tabel dengan dua baris di desktop; HP tetap kartu.
2. User baru melihat tabel Compact; pilihan Comfortable tetap tersimpan per user. *(Sejak D-160, 2026-12-15: semua tabel Compact, tanpa pilihan.)*
3. Tidak ada kalimat di bawah judul halaman; dialog konfirmasi maks 1 kalimat; halaman kosong 1 baris.
4. Setiap layar/dialog punya maks satu tombol primary; aksi merusak selalu merah (outline di halaman, terisi di dialog); tombol ✕ dan ⋯ ghost.
5. Card mengikuti U-9 di 1440 / 1024 / 390 px tanpa teks terpotong per huruf.
6. Semua e2e + axe hijau; tidak ada perubahan API atau data.

**Pilihan owner:** ☑ Setuju · ☑ U-1..U-11 sesuai usulan (2026-12-09)
