# Panduan Pengguna EORA

Panduan singkat per role: menu yang terlihat, untuk apa, langkah kerja harian, dan siapa yang menyetujui. Menu di sidebar hanya menampilkan halaman yang sudah jalan dan yang bisa Anda kerjakan (D-126). Kalau sebuah menu tidak muncul, role Anda tidak memerlukannya — minta administrator tenant menambah role bila memang perlu.

## Susunan menu

- **Daily Work** (Kerja Harian): menu harian sesuai alur, **Part Stock** (Stok Part) → **Kanban** → **SPK** → **Incoming Material** (Material Masuk) → **Production** (Produksi) → **QC** → **Repair** → **Ship** (Kirim).
- **Advanced** (Lanjutan): semua menu lain, dikelompokkan per modul (mis. **Inventory**, **PPIC / Planning**). Kelompoknya tertutup; klik namanya untuk membuka.
- **Master Data** dan **Administration** (Administrasi) tetap di tempatnya.

Anda hanya melihat bagian yang ada isinya untuk role Anda. Cara tercepat menemukan menu: **Ctrl K**, ketik nama menunya. Alamat dan izin setiap halaman tidak berubah, jadi link dan bookmark lama tetap jalan.

## Alur kerja utama

1. **Demand** — DLV mencatat Sales Order dari PO customer (dengan kanban / jadwal kirim) dan forecast per minggu; PPC membacanya.
2. **Perencanaan** — PPC menghitung **MPS** (apa yang dibuat per minggu); CSA menyetujui. PPC menjalankan **MRP** (apa yang dibuat dan dibeli) lalu merilis planned order menjadi **Work Order** Draft.
3. **Rilis WO** — PPC meminta rilis; orang kedua (CSA) merilis. Saat rilis, BOM dan routing yang berlaku disalin ke WO.
4. **Bahan** — MAT menerima bahan dari supplier, QC melepas bahan yang perlu inspeksi, MAT mengeluarkan bahan ke work center.
5. **Produksi** — dari baris SPK di layar **Production** (Produksi): MAT mengambil material, PRL memulai, mengisi hasil (good / NG / scrap) dan sisa bahan, lalu menyelesaikannya.
6. **Kualitas** — QC memutuskan hasil produksi (release / hold / rework / reject). Barang rework diperbaiki tim repair lewat **Rework Order**, lalu diperiksa QC lagi.
7. **Gudang FG** — FGW menerima barang jadi yang sudah di-release QC ke rak FG.
8. **Pengiriman** — DLV atau FGW mengirim kanban yang jatuh tempo dari layar **Ship** (Kirim), sekali posting.
9. **Kontrol stok** — INV mengurus koreksi stok, reversal, dan tutup buku bulanan.

## Login dua langkah (kode dari HP)

Role yang menyetujui sesuatu atau mengatur akses (CSA, SUP, INV, QCS, TENANT_ADMIN) **wajib** memakai kode dari HP. Role lain boleh memakainya lewat menu akun (kanan atas) → **Two-step sign-in**.

**Pertama kali** (muncul sendiri setelah login):
1. Pasang **Google Authenticator** atau **Microsoft Authenticator** di HP.
2. Di aplikasi itu, tambah akun lalu scan QR di layar. Tidak bisa scan? **Cannot scan? Show the key**, lalu ketik kuncinya di aplikasi.
3. Ketik 6 angka yang tampil → **Turn on two-step sign-in**.
4. Simpan 10 **recovery code** (**Download codes** atau tulis di kertas), jangan di HP yang sama → **I saved the codes**. Kode ini hanya tampil sekali.

**Login berikutnya:** password, lalu 6 angka dari aplikasi. Satu kode hanya bisa dipakai sekali; tunggu angka berikutnya bila ditolak. Jam HP harus otomatis. Salah kode 10 kali dalam 15 menit: tunggu 15 menit. Salah 50 kali berturut-turut: pakai recovery code, atau minta administrator mereset.

**Saat bekerja:** EORA meminta kode lagi (**Enter a code to continue**) saat Anda menyetujui, mengembalikan, atau menolak permintaan, dan saat mengatur user atau role, bila kode terakhir sudah lebih dari 15 menit. Isi kodenya → **Continue**, dan pekerjaan tadi langsung diteruskan. **Cancel** berarti belum ada yang tersimpan. Generate SPK dan rilis SPK tidak meminta kode.

**Pesan "Two-step sign-in locked" di lonceng:** ada yang salah mengisi kode berkali-kali di akun itu. Bila bukan Anda, orang itu tahu password Anda atau memakai sesi Anda: **Sign out**, lalu segera ganti password lewat **Forgot your password?** di halaman login, dan beri tahu administrator.

**HP ketinggalan atau hilang:** di layar kode pilih **Use a recovery code**. Setiap kode sekali pakai. **Ganti HP:** menu akun → **Two-step sign-in** → **Change phone** selagi HP lama masih ada. **HP dan recovery code hilang:** minta administrator lain (CSA, SUP, atau TENANT_ADMIN) mereset di Administration → Users. Jangan pernah memberikan kode ke siapa pun, termasuk yang mengaku administrator.

## Bahasa

Menu akun (kanan atas) → **Language / Bahasa** → **English** atau **Indonesia**. Pilihan tersimpan di akun Anda dan berlaku di semua perangkat. Sebelum login, pilih bahasa di kanan atas halaman login.

**Sudah dua bahasa:** login, menu, filter, tabel, status, lonceng, pesan penolakan di layar lapangan, dan layar kerja OPR, PRL, QCI, QCS, RPR, MAT, FGW dan DLV. **Masih Inggris** di kedua pilihan: SPK Line, MPS, Daily Recovery, Control Tower, WO Close Exceptions, Reconciliation Cases, Backward / Forward Trace, Master Data, Administration, layar kontrol stok lain (ledger, koreksi, saldo awal, tutup buku) dan pesan lonceng yang lama. Angka, tanggal, satuan, export dan cetakan sama di kedua bahasa.

**Di panduan role**, nama menu dan tombol ditulis dalam bahasa Inggris, dan nama Indonesianya ada dalam kurung bila berbeda, mis. **RM Receipts** (Penerimaan Bahan Baku). Setelah disebut sekali, nama Inggrisnya saja yang dipakai. Mencari menu dengan Ctrl K menerima kedua nama.

## Pasang EORA sebagai aplikasi

EORA dibuka di browser, dan bisa dipasang supaya punya ikon sendiri dan tampil tanpa address bar.

- **Komputer (Chrome / Edge)**: buka alamat EORA → klik ikon **Install** di ujung kanan address bar → **Install**.
- **HP Android (Chrome)**: buka alamat EORA → menu ⋮ → **Add to Home screen** / **Install app**.
- **iPhone (Safari)**: tombol Share → **Add to Home Screen**.

EORA tetap butuh koneksi. Saat terputus, halaman yang sedang terbuka menampilkan tulisan kuning **No connection. Figures on this page may be out of date.** di atas: jangan pakai angkanya untuk mengambil keputusan, dan tunggu tersambung sebelum menyimpan. Tulisan itu hanya muncul bila perangkat Anda sendiri tidak punya jaringan; bila servernya yang mati, daftar yang dibuka menampilkan pesan error. Bila halaman dimuat ulang saat terputus, muncul halaman **No connection** yang terbuka lagi sendiri begitu jaringan kembali; isian form yang belum disimpan hilang. Data pabrik tidak disimpan di perangkat. Di perangkat yang dipakai bergantian, tetap **Sign out** setelah selesai.

## Tampilan daftar (semua menu)

- **Kolom**: tombol kolom di kanan toolbar memilih kolom yang tampil; kolom penting (mis. jumlah dan status) selalu tampil.
- **Views**: simpan pencarian, filter, urutan dan kolom dengan nama (**Save current view…**), lalu buka lagi kapan saja. View hanya terlihat oleh Anda; menyimpan nama yang sama menggantinya. Hapus lewat **Delete a view**.
- **Angka dan tanggal**: kuantitas memakai pemisah ribuan dan satuan (mis. `1,000 PCS`, `44.500 KG`); nol tampil sebagai `–`; tanggal seperti `27 Nov 2026`.
- **Owner**: di Stock Overview, RM Receipts dan Material Lots, filter **Owner** memilih bahan **Company** atau milik satu customer.

## Batas pemakaian

- **Import**: satu file Excel maksimal 20.000 baris data. File yang lebih besar ditolak dengan pesan *This file has more than 20,000 rows*; pecah menjadi beberapa file, lalu upload satu per satu.
- **Export**: maksimal 5 export yang masih menunggu per orang. Bila muncul *You have 5 exports waiting*, tunggu sampai salah satunya siap (lihat **Exports**), lalu export lagi.
- **Terlalu banyak permintaan**: bila muncul *Too many requests*, tunggu satu menit. Pemakaian biasa tidak pernah sampai ke batas ini.

## Siapa menyetujui apa (pembuat ≠ penyetuju)

| Pekerjaan | Dibuat oleh | Disetujui / dirilis oleh |
|---|---|---|
| Sales Order dan forecast | DLV | — (DLV confirm / activate sendiri) |
| MPS | PPC | CSA |
| Work Order | PPC | CSA |
| Koreksi stok (adjustment) | INV | CSA |
| Reversal dokumen | pemilik dokumen (MAT, PRL, QC, FGW, DLV, PPC, INV) | INV atau CSA (bukan peminta); keputusan QC dan penarikan FG: QCS |
| Tutup buku bulanan | INV | CSA |
| Master data (item, customer, supplier, …) dan import Excel | SUP | — (langsung berlaku) |
| Routing dan BOM | SUP | CSA (bukan pembuatnya) |
| Conversion data (berat, coil/sheet) | SUP | CSA atau QCS |
| Release QC di luar kebijakan, termasuk barang retur yang sudah direpair | QCI / QCS | QCS (bukan pemintanya) |
| Hasil produksi tanpa work order (diperiksa setelah diposting, ≤ 2 hari kerja) | OPR / PRL | PPC atau PRL lain (bukan pelapor) |
| Tarik FG ke repair | QCI / QCS | QCS (bukan pemintanya) |
| WO close exception | PPC | CSA / INV |
| Retur bahan ke pengirim | MAT | INV |
| Batal kewajiban ganti retur customer | DLV / PPC | CSA |

Aturan ini juga dijaga database: tidak ada yang bisa menyetujui pekerjaannya sendiri. Satu-satunya pengecualian: Supervisor, selama **mode operator tunggal** menyala (D-167); persetujuannya ditandai *self-approved* dan tercatat di Administration → Self-Approvals. Memberi role ke diri sendiri tetap tidak bisa.

Setelah Anda mengajukan sesuatu, layar dokumen menampilkan **siapa yang harus menyetujui** (role dan nama orangnya), dan mereka langsung menerima pesan di **lonceng** dengan link ke dokumen itu. Saat diputuskan, Anda menerima pesan **Approved / Returned / Rejected** beserta alasannya. Tidak perlu menebak harus minta ke siapa (D-129).

## Panduan per role

| Role | File |
|---|---|
| Supervisor (akun pemilik) | [SUP.md](SUP.md) |
| Company Super Admin / Approver | [CSA.md](CSA.md) |
| PPIC Planner | [PPC.md](PPC.md) |
| Materials PIC | [MAT.md](MAT.md) |
| Production Leader | [PRL.md](PRL.md) |
| Production Operator | [OPR.md](OPR.md) |
| Quality Inspector | [QCI.md](QCI.md) |
| Quality Supervisor | [QCS.md](QCS.md) |
| Repair | [RPR.md](RPR.md) |
| FG Warehouse | [FGW.md](FGW.md) |
| Delivery | [DLV.md](DLV.md) |
| Inventory Controller | [INV.md](INV.md) |
| Auditor / Viewer | [AUD.md](AUD.md) |
| Tenant Administrator | [TENANT_ADMIN.md](TENANT_ADMIN.md) |

Role **Approver (APR)** dan **Module Admin (MAD)** belum punya izin (D-068); akun dengan role itu saja belum melihat menu apa pun.

## Istilah singkat

- **Material at Production** (Bahan di Produksi) — bahan yang sudah dikeluarkan ke work center dan belum dipakai / dikembalikan (bukan "WIP").
- **Pending QC** (Menunggu QC) — hasil produksi yang menunggu keputusan QC; belum dihitung sebagai stok FG.
- **QC Released** (Lolos QC) — sudah lolos QC, masih di area QC; baru jadi stok FG setelah FG Receipt. Di plant yang memilih *Parts released by QC: Go straight into FG stock*, release QC langsung menjadi stok FG.
- **Firm** — jadwal kirim yang sudah pasti dari Sales Order; **net forecast** (Forecast bersih) — forecast yang belum tertutup order firm.
- **Reversal** — cara membetulkan dokumen yang sudah diposting (tidak pernah dihapus).

## Banyak sekaligus (D-166)

Di daftar **BOMs**, **Routings**, **Net weights** (Conversion Data) dan **Work Orders**, baris bisa dikerjakan bersama:

1. Centang baris, atau klik **Select all …** di atas tabel untuk semua baris yang cocok dengan filter (paling banyak 500 sekali jalan).
2. Pilih aksi di bar biru: **Submit for approval**, **Approve** / **Validate**, **Reject** (satu alasan untuk semua), atau untuk work order **Ask for release**, **Release**, **Return**, **Cancel**. Hanya aksi yang boleh untuk role Anda yang muncul.
3. Konfirmasi. Baris yang statusnya tidak cocok dikeluarkan dan dihitung. Setiap baris diperiksa sendiri persis seperti dikerjakan satu per satu.
4. Hasilnya: "18 done, 2 not done" dengan alasan tiap kegagalan; baris yang gagal tetap tercentang untuk diperbaiki.

Supervisor dengan **mode operator tunggal** menyala juga mendapat **Submit and approve** / **Ask and release** di bar ini.

