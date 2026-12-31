# M7 UAT — Siap Pilot

**Untuk:** owner (M7, doc 44; A8 di tenant demo server, M7-D8). Skrip ini diisi bertahap: setiap PR M7 yang mengubah layar menambah bagiannya sendiri (doc 30 §6). **Data:** tenant sintetis "Demo Stamping", semua isinya fiktif. **Browser:** `http://localhost:3100` (lokal) atau alamat server.

Isi kolom **Hasil** dengan OK / Tidak OK + catatan singkat.

> **Letak menu sejak A21 PR-2 (D-171):** langkah di bawah menulis nama modul lama, mis. *Inventory → Reversals*. Menu harian sekarang ada di **Daily Work** (Kerja Harian); menu lain ada di **Advanced** (Lanjutan) → nama modul itu. **Ctrl K** menemukan semuanya, dan alamat lama tetap jalan.

## 0. Persiapan
1. Kode terbaru dan backend (migrate otomatis):
   ```bash
   git checkout main && git pull --ff-only
   ```
   ```bash
   docker compose up -d --build --wait
   ```
2. Izin terbaru ke role tenant:
   ```bash
   docker compose run --rm --entrypoint php db-migrate artisan eora:tenants:sync
   ```
3. Akun: `ppc@demo-stamping.test` (planner), `mat@demo-stamping.test` (gudang bahan), `csa@demo-stamping.test` (approver), `sup@demo-stamping.test` (master data), `dlv@demo-stamping.test` (sales order dan delivery).

## A1–A3. Perencanaan per pemilik material (D-141, D-156, D-157; doc 39)

Bahan milik customer hanya dipakai untuk kebutuhan customer itu. Stok perusahaan dipakai bersama dan dihitung sekali. Bagian ini membuktikan MPS, MRP, rilis WO, Daily Recovery dan Generate SPK tidak pernah lagi berhenti dengan pesan *customer material in stock*.

**Persiapan data** (sekali, sebagai `sup` / `dlv` / `ppc`):
- BOM, routing dan map BOM–routing BRK-A100 sudah **Approved** (seperti M5-UAT). Catat kebutuhan COIL-SPCC-12 per PCS di BOM (demo: 0,32 KG).
- Master Data → Customers → **OEM-A**: *Company material may top up* = **No**. TIER1-D dibiarkan apa adanya.
- COIL-SPCC-12 di-track per lot (Master Data → Items), dan ada stok COIL-SPCC-12 milik Company berstatus UNRESTRICTED di P1 (Inventory → Stock Overview, filter Owner = Company). Catat jumlahnya.
- Dua Sales Order Confirmed untuk BRK-A100 di P1, pengiriman Firm di **tanggal yang sama**, 2–3 minggu lagi: **OEM-A 300 PCS** (A-77101-BK) dan **TIER1-D 200 PCS** (D-BRK-A100).

### A. Inbound milik customer (D-4)
| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 1 | Login `mat` → Materials → **Inbound Schedule** → New inbound line → P1, SUP-STEEL, COIL-SPCC-12, **Material owner = OEM-A**, qty `50`, tanggal 3 hari sebelum pengiriman → simpan. | Baris baru; kolom **Owner** = OEM-A. | |
| 2 | Ulangi dengan item OIL-PRESS dan owner OEM-A. | Ditolak: "Customer material needs a lot-tracked item. Choose Company or another item." | |
| 3 | Materials → RM Receipts → New receipt → SUP-STEEL, COIL-SPCC-12, qty `40`, **Against inbound line** = line OEM-A tadi, **Material owner = Company** → post. | Ditolak: "Choose the material owner of the inbound line." | |
| 4 | Sama, tapi qty `20` dan Material owner **OEM-A** → post. | Posted; lot `RM-OEM-A-<DDMMYY>-…`, status Blocked (coil perlu incoming release). Inbound line: Partially received, outstanding 30. | |
| 4a | Materials → **Incoming Release** → lot RM-OEM-A-… (20 KG) → Release. | Lot OEM-A **Unrestricted** di RM-A01. | |
| 5 | Buka inbound line itu → ganti Material owner ke Company → simpan. | Ditolak: sudah ada penerimaan, owner tetap. | |

### B. MPS per pemilik (A1, D-156)
| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 6 | Login `ppc` → PPIC → Master Production Schedule → **Calculate MPS** → P1. | MPS terhitung, tanpa pesan "customer material in stock". | |
| 7 | Buka item BRK-A100 → buka **Daily due dates and supply**. | Kolom **Customer or owner**: kebutuhan OEM-A dan TIER1-D terpisah. | |
| 8 | (Bila ada stok, WO atau Pending QC BRK-A100 milik OEM-A, mis. dari UAT kepemilikan M5) lihat **Stock per owner**. | Stok OEM-A hanya menutup kebutuhan OEM-A (*Own stock used*); TIER1-D tidak pernah memakainya. Safety stock hanya dari stok Company. Tanpa supply milik customer, tabel ini tidak muncul. | |
| 9 | Submit → login `csa` → Approve. | MPS **Approved**. | |

### C. MRP per pemilik (A2, D-157)
| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 10 | Login `ppc` → MPS Approved → **Run MRP**. | Halaman run baru, tanpa pesan "customer material in stock". | |
| 11 | **Planned work orders** → baris BRK-A100 di minggu itu (bila stok FG Company tidak menutup kebutuhan OEM-A; stok Company dipakai ke tanggal kirim paling awal, lalu kode customer). | Kolom **Customer** = **OEM-A** untuk bagian OEM-A (karena OEM-A mengirim coil) dan **Company** untuk sisanya (TIER1-D). Jumlah keduanya = order MPS minggu itu. | |
| 12 | **Material shortages** → COIL-SPCC-12. | Baris **Customer to supply**, Customer **OEM-A**: bagian OEM-A × kebutuhan per PCS dikurangi coil OEM-A (20 diterima + 30 inbound; bila belum ada coil OEM-A lain). Demo, bagian OEM-A 300: 300 × 0,32 = 96 KG − 50 = **46 KG**. Coil Company tidak dipakai untuk OEM-A. Bila coil Company kurang untuk bagian Company: baris **Company to buy** tanpa customer. | |
| 13 | Login `sup` → Customers → OEM-A → *Company material may top up* = **Yes** → `ppc` → Run MRP lagi. | Tidak ada baris *Customer to supply* lagi; kekurangan OEM-A ditutup coil Company dulu, sisanya **Company to buy**. Kembalikan OEM-A ke **No** dan Run MRP lagi. | |

### D. Rilis ke WO dengan customer produksi
| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 14 | Run MRP terbaru → centang BRK-A100 **OEM-A** dan BRK-A100 **Company** → **Release to WO** → konfirmasi. | Dua WO Draft dibuat. | |
| 15 | Buka WO bagian OEM-A. | **Production customer = OEM-A**; delivery (bila ada) milik OEM-A. WO bagian Company tanpa production customer. | |
| 16 | Run MRP lagi dari MPS yang sama → lihat BRK-A100 OEM-A. | Kolom **Work order** berisi WO tadi; kotak centang baris itu tidak bisa dicentang (bila dua planner merilis bersamaan, sistem menolak "Already released"). Coil untuk bagian itu dihitung sekali lewat WO-nya, tidak dobel. | |
| 17 | `ppc` Ask for release kedua WO → `csa` rilis. | Kedua WO **Released**. | |
| 18 | Login `mat` → Material Issue → WO OEM-A → pilih lot COIL-SPCC-12. | Lot **OEM-A** (yang sudah di-release di 4a) dan lot Company tersedia. | |
| 19 | Material Issue → WO Company → pilih lot COIL-SPCC-12. | Hanya lot Company; lot OEM-A tidak muncul. | |

### E. Daily Recovery dan Generate SPK tetap jalan
| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 20 | `ppc` → PPIC → Daily Recovery Planner → tanggal pengiriman → tampilkan kolom **Material capacity**. | Baris OEM-A dan TIER1-D terhitung; tanpa pesan "customer material in stock". Kapasitas bahan baris OEM-A dihitung dari coil OEM-A (coil Company hanya bila top-up Yes). | |
| 21 | SPK Line → **Generate SPK** → hari produksi sebelum tanggal pengiriman. | SPK terbentuk tanpa error. WO baru (bila ada) untuk OEM-A ber-production customer OEM-A; satu baris SPK tidak mencampur pemilik. | |

**Setelah A–E lolos:** owner memutuskan kapan bahan customer asli boleh diterima di server produksi (doc 37, syarat rilis). Sebelum itu, terima bahan customer hanya di tenant demo.

## A10. Retur dan tukar guling (D-152, doc 45)

Bagian ini membuktikan dua kejadian lapangan: barang dikembalikan customer lalu diganti tanpa kanban baru, dan bahan cacat dikembalikan ke pengirimnya.

**Akun tambahan:** `fgw@`, `qci@`, `qcs@`, `inv@demo-stamping.test`. **Data:** satu shipment BRK-A100 ke OEM-A sebanyak 10 PCS yang sudah Posted (`SHP-…`), minimal 5 PCS BRK-A100 Unrestricted di rak FG, satu lot bahan milik OEM-A di RM-A01 (dari §A1–A3 langkah 4), dan dua RM Receipt yang sudah Posted dari SUP-STEEL: COIL-SPCC-12 milik Company dan OIL-PRESS.

### F. Retur dari customer dan kirim pengganti
| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 22 | Login `dlv` → Delivery → Customer Returns → **Receive return** → OEM-A → `SHP-…` tadi → BRK-A100 → Returned `11`. | Ditolak: paling banyak 10 PCS yang bisa kembali. | |
| 23 | Ganti qty `5`, Reason **Rust** → **Receive return** → konfirmasi. | Nomor `CRT-…`; Replacement **Open**, 5 PCS. | |
| 24 | Demand → Sales Orders → jadwal kirim asal. | Tetap terkirim 10 (Fulfilled); tidak terbuka lagi. | |
| 25 | Login `ppc` → Calculate MPS → BRK-A100 → **Daily due dates and supply**. | Baris **Replacement of a return** 5 PCS dengan nomor `CRT-…`, terpisah dari Firm order. | |
| 26 | Login `dlv` → buka retur → **Allocate & pick** → alokasikan 5. Login `fgw` → pick 5 ke staging. | Barang di staging untuk retur itu. | |
| 27 | `dlv` → Shipments → **Ship** → **Ships** = *Replacements of returns* → kirim `3`. | Shipment jenis **Replacement**; kewajiban **Partially replaced**. | |
| 28 | Kirim lagi `2`. | Kewajiban **Replaced**; jadwal kirim asal tetap tidak berubah. | |
| 29 | Login `inv` / `dlv` → Reversals → minta reversal `SHP-…` asal. | Ditolak: returnya harus di-reversal dulu. | |

### G. Keputusan QC atas barang retur
| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 30 | Login `qci` → Quality → Pending QC Queue → lot BRK-A100 status **Hold** 5 PCS → isi qty Reject `3` dan alasan Reject → **Post decision**. | 3 PCS ke area NG, Rejected. Pilihan Rework tidak ada. | |
| 31 | Lot yang sama → *Ask a release out of policy* → `2` + alasan → **Ask release**. | Menunggu persetujuan QCS; stok belum berubah. | |
| 32 | Login `qcs` → Dispositions → setujui. Login `fgw` → FG Receipt. | 2 PCS QC released, lalu bisa diterima ke rak FG. | |
| 33 | Login `csa` → PPIC → Work Orders → WO yang membuat lot itu → kartu rekonsiliasi (bandingkan dengan sebelum langkah 30). | Angka dan status hasilnya sama; keputusan QC barang retur tidak ikut dihitung. | |

### H. Pembatalan kewajiban ganti dan laporan temuan
| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 34 | `dlv` → retur kedua dari `SHP-…` yang sama, `1` PCS, Reason **Dent / deformed** → di halaman retur isi alasan → **Ask to cancel**. | Menunggu keputusan; `dlv` tidak punya tombol memutuskan. | |
| 35 | Login `csa` → Delivery → Customer Returns → buka retur itu → **Cancel obligation**. | Replacement **Cancelled**; tidak lagi muncul di MPS setelah dihitung ulang. | |
| 36 | `dlv` → Delivery → **Customer Findings**. | Bulan ini: Rust 5 dikembalikan, 5 diganti; Dent 1 dikembalikan, 1 Waived. Export menghasilkan Excel yang sama. | |

### I. Bahan cacat kembali ke pengirim
| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 37 | Login `mat` → Materials → **Return to Sender** → **New return** → pilih lot milik OEM-A. | **Returned to** = OEM-A dan nomor receipt-nya, walaupun yang mengantar SUP-STEEL. Tujuan tidak bisa diganti. | |
| 38 | Isi qty lebih besar dari stok. | Ditolak: "Only … is on hand there." | |
| 39 | Qty `4`, Reason **Dent / deformed** → **Request return** → konfirmasi. | Status Submitted; stok belum berkurang; `mat` tidak bisa menyetujui. | |
| 40 | Login `inv` → inbox → buka permintaan → **Approve**. | Nomor `RTS-…`; stok lot berkurang 4; owner lot tetap OEM-A. Movement Ledger: **Returned to sender**. | |
| 41 | `mat` → pilih lot milik Company hasil receipt biasa. | **Returned to** = supplier di receipt-nya. | |
| 42 | `mat` → pilih OIL-PRESS (tanpa lot). | Kolom **Returned to** harus dipilih sendiri dari daftar supplier. | |
| 43 | `mat` → Inventory → Reversals → minta reversal `RTS-…` tadi dengan alasan. Login `csa` → setujui. | `RTS-…` **Reversed**; stok lot OEM-A naik lagi 4. | |
| 44 | `mat` → RM Receipts → terima pengganti 4 milik OEM-A. | Lot **baru**; lot lama tidak bertambah. | |

**Setelah F–I lolos:** A10 selesai (doc 44, Exit M7 butir 9).

## A11. EORA sebagai aplikasi (D-153)

Dikerjakan di alamat server (HTTPS), di satu komputer dan satu HP Android sungguhan. Di `http://localhost:3100` langkah 45–46 juga bisa.

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 45 | Komputer, Chrome → buka EORA → ikon **Install** di address bar → **Install**. | EORA terbuka di jendela sendiri tanpa address bar; ikon EORA (bukan logo perusahaan) di daftar aplikasi. | |
| 46 | Login di aplikasi itu → buka PPIC dan Stock Overview. | Sama seperti di browser. | |
| 47 | HP Android, Chrome → buka EORA → menu ⋮ → **Add to Home screen** / **Install app** → buka dari ikonnya. | Ikon EORA utuh (tidak terpotong); terbuka tanpa address bar. | |
| 48 | HP: nyalakan mode pesawat. | Di atas halaman muncul tulisan kuning **No connection. Figures on this page may be out of date.** | |
| 48a | Tutup aplikasinya, lalu buka lagi dari ikonnya (masih mode pesawat). | Halaman **No connection** dengan tombol **Try again**; tidak ada stok atau dokumen yang tampil. | |
| 49 | Matikan mode pesawat. | Halaman terbuka lagi sendiri dalam beberapa detik, atau setelah **Try again**. | |
| 50 | **Sign out** → mode pesawat → buka EORA dari ikonnya. | Hanya halaman **No connection**. | |
| 51 | Setelah server di-update ke versi berikutnya: tutup dan buka aplikasinya. | Versi baru langsung tampil, tanpa install ulang atau hapus cache. | |

## A4. Login dua langkah (D-158) — bagian 1: daftar, login, reset

Siapkan satu HP dengan Google Authenticator atau Microsoft Authenticator. Di laptop lokal, pastikan `.env` tidak berisi `EORA_MFA_REQUIRED=false`.

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 52 | Login `csa` dengan password. | Layar **Set up two-step sign-in** dengan QR; menu EORA belum bisa dibuka. | |
| 53 | Scan QR dengan aplikasi authenticator → isi angka yang salah. | Ditolak: "This code is not correct or was already used…". | |
| 54 | Isi 6 angka dari aplikasi → **Turn on two-step sign-in**. | 10 recovery code; **Download codes** → **I saved the codes** → EORA terbuka. | |
| 55 | Sign out → login lagi. | Setelah password diminta 6 angka; angka yang sudah dipakai ditolak, angka berikutnya diterima. | |
| 56 | Sign out → login → **Use a recovery code** → satu kode. Ulangi dengan kode yang sama. | Pertama masuk, kedua ditolak. | |
| 57 | Menu akun → **Two-step sign-in**. | Sisa recovery code 9 of 10; tidak ada tombol **Turn off** untuk `csa`. | |
| 58 | Login `ppc`. | Tidak diminta mendaftar. Lewat menu akun boleh memasang, dan **Turn off** ada. | |
| 59 | Login `inv` dan daftarkan HP. Lalu `csa` → Administration → Users → `inv` → **Reset two-step sign-in**. | Kolom **Two-step sign-in** `inv` menjadi *Not set up*; sesi `inv` berakhir; login berikutnya mendaftar lagi; `inv` dan admin lain menerima pesan di lonceng. | |
| 60 | `csa` → Users → akunnya sendiri. | Tombol reset tidak bisa dipakai. | |
| 61 | Di server: `eora:mfa:reset <email demo>` (runbook §11). | "Two-step sign-in of … is reset". | |

## A4. Login dua langkah — bagian 2: kode ulang dan pesan terkunci

Pakai `inv` dan `csa` yang sudah mendaftarkan HP (bagian 1). Kode diminta lagi bila kode terakhir sudah lebih dari 15 menit, jadi sediakan waktu tunggu. Siapkan dua permintaan adjustment dari `inv`.

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 62 | `csa`, 15 menit setelah kode terakhir: buka permintaan adjustment → **Approve**. | Muncul **Enter a code to continue**. | |
| 63 | Tekan **Cancel**. | Permintaan tetap *Submitted*; tidak ada stok yang berubah. | |
| 64 | **Approve** lagi → isi kode → **Continue**. | Langsung disetujui, satu kali; tidak perlu menekan Approve lagi. | |
| 65 | Segera setelah itu **Reject** permintaan kedua dengan alasan. | Tidak diminta kode. | |
| 66 | `csa`, 15 menit setelah kode terakhir: Administration → Users → beri atau cabut satu role. | Diminta kode; setelah diisi perubahan tersimpan tanpa mengisi ulang role dan alasan. | |
| 67 | `ppc` menjalankan **Generate SPK**; `inv` meminta adjustment baru. | Keduanya tanpa kode. | |
| 68 | `inv`: sign out → login → isi kode yang salah 10 kali dalam 15 menit, lalu coba sekali lagi. Bila muncul "Wait one minute", tunggu lalu lanjutkan. | "Too many wrong codes. Wait 15 minutes, then try again." | |
| 69 | Buka lonceng `csa`. Setelah 15 menit login `inv` dan buka loncengnya. | Keduanya menerima **Two-step sign-in locked**; `ppc` tidak. | |
| 70 | Ulangi langkah 62–64 di HP. | Dialog kode muat di layar dan bisa diisi. | |

## A19. Mode operator tunggal (D-167, doc 55)

Pakai `sup` (Supervisor seluruh perusahaan, sudah mendaftarkan HP), `csa`, `ppc` dan `inv`. Mulai dengan saklar mati.

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 71 | `csa`: Administration → **Single-Operator Mode**. | Status **Off**; tidak ada tombol Switch on, hanya "Only a Supervisor of the whole company switches single-operator mode." | |
| 72 | `sup`: buat versi BOM baru → **Submit for approval** → **Approve**. | Ditolak: disetujui oleh orang yang tidak menyiapkannya. Tidak ada tombol **Submit and approve**. | |
| 73 | `sup`: Single-Operator Mode → isi Reason → **Switch on** → isi kode. | Status **On** dengan nama, waktu dan alasan. Muncul peringatan **Someone else can check your work now** (ada `csa`). `csa` dan tenant admin menerima notifikasi **Single-operator mode on**. | |
| 74 | `sup`: buat versi BOM lain → **Submit and approve**. | Langsung **Approved**, satu klik, tanpa ganti akun. | |
| 75 | `sup`: buat WO manual → **Ask and release**. | WO **Released**; BOM dan routing tersalin. | |
| 76 | `sup`: minta adjustment stok → buka lagi → **Approve**. | Diposting. | |
| 77 | `sup`: Administration → **Self-Approvals**. | Tiga baris (BOM, WO, adjustment) dengan nomor, status sekarang, "Decided by" `sup`; klik baris membuka dokumennya. | |
| 78 | `ppc`: minta rilis WO lalu coba **Release** sendiri (beri `ppc` role CSA dulu). | Ditolak: role lain tetap butuh orang kedua. | |
| 79 | `sup`: Users → coba beri diri sendiri role lain. | Ditolak (SoD-06), walaupun mode menyala. | |
| 80 | `sup`: Single-Operator Mode → Reason → **Switch off** → kode. Ulangi langkah 72. | Status **Off**; persetujuan sendiri ditolak lagi. Notifikasi **Single-operator mode off** terkirim. | |

## A18. Aksi massal (D-166, doc 55)

Pakai `sup` (saklar mode operator tunggal mati dulu), `csa` dan `ppc`. Siapkan beberapa versi BOM Draft buatan `sup` dan tiga WO Draft dari `ppc`.

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 81 | `sup`: Master Data → BOMs. | Di atas tabel: "Tick rows to act on several BOM versions at once" dan **Select all …**. | |
| 82 | Centang dua BOM Draft → **Submit for approval** → konfirmasi. | "Submit for approval: 2 done"; status jadi Submitted. | |
| 83 | `sup`: **Select all** → **Approve** → konfirmasi. | Yang sudah Approved dikeluarkan dan dihitung; semua buatan `sup` "not done: … approved by someone who did not prepare or edit it", dikelompokkan dengan contoh nama; baris gagal tetap tercentang. | |
| 84 | `csa`: BOMs → filter Status Submitted → **Select all** → **Approve**. | Semua done; status Approved; audit tiap versi seperti approve satu per satu. | |
| 85 | `ppc`: Work Orders → centang tiga Draft → **Ask for release**. | 3 done. | |
| 86 | `csa`: centang dua WO Submitted → **Return** → konfirmasi tanpa alasan, lalu isi alasan. | Tanpa alasan ditolak; dengan alasan 2 done, WO kembali Draft dengan alasan itu. | |
| 87 | `csa`: WO ketiga → **Release**; sementara itu `ppc` mengubah WO itu di tab lain sebelum konfirmasi. | Baris itu "changed after you selected it"; tidak ada yang berubah. | |
| 88 | `sup`: nyalakan mode operator tunggal → BOMs → centang Draft → **Submit and approve**. | Done; tercatat di Self-Approvals. Matikan lagi saklarnya. | |

## A16. Part RH/LH dengan proses pertama bersama (D-164, doc 53)

Pakai `sup`, `csa`, `ppc`, `mat`, `prl` dan `dlv`. Siapkan bahan sheet `SHEET-UAT` (SHEET, lot controlled) dengan stok 10 lembar, dan satu line press dengan mesin aktif.

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 89 | `sup`: Master Data → Import → **Items** → unduh template → isi `UAT-RH` dan `UAT-LH` (FINISHED, PCS) dengan **Semi-finished stage** `BLK` → import. | Empat item: dua part finished, `UAT-RH-BLK` dan `UAT-LH-BLK` (semi-finished, lot controlled). | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 90 | `sup`: buat `NUT-RH` dan `NUT-LH` (FINISHED, PCS, lot controlled). Buat BOM `NUT-RH` (1 baris `SHEET-UAT`) dan routing `NUT-RH` satu operasi; di detail versi pilih **Second output** `NUT-LH`, **Pieces of each part per cycle** `19`. | Tersimpan. Tertulis **Made together** `NUT-RH + NUT-LH · 19 pcs of each per cycle (sheet or stroke)`. | OK lewat API (Claude, demo di Mac, 2026-12-26); wajib juga *Standard Good Output* dan *Standard yield*, langkah ini belum menyebutnya |
| 91 | `sup`: coba pilih item semi-finished sebagai **Second output**. | Tidak ada di pilihan. | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 92 | Submit BOM dan routing → `csa` menyetujui. `sup`: daftarkan kedua part ke customer. `dlv`: SO `NUT-RH` 100 dan `NUT-LH` 150, tanggal kirim sama, minggu ini. | Approved; SO Confirmed. | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 93 | `ppc`: Calculate MPS. | Satu planned order **152** di `NUT-RH` (*of each*). Kartu `NUT-LH`: "Made together with NUT-RH". | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 94 | `ppc`: **Adjust** order itu ke `160`, lalu `171`. | `160` ditolak (kelipatan 19); `171` tersimpan. | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 95 | Submit → `csa` approve → `ppc` Run MRP. | Satu planned work order `NUT-RH` 171, "9 sheets"; kebutuhan `SHEET-UAT` 9, tidak dobel. | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 96 | `ppc`: rilis ke WO → ask for release → `csa` release. `mat`: issue 9 lembar ke line. | Satu WO; material 9 SHEET. | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 97 | `ppc`: New SPK → **Add line** → pilih operasi WO itu (`NUT-RH + NUT-LH`) → qty 171 → Save → Release → PDF dan Excel. | Satu baris rencana dengan `NUT-RH` di atas `NUT-LH`, masing-masing Planned 171; satu jam mesin. PDF: dua baris, `NUT-RH` 171 dan `NUT-LH` 171; mesin, material dan jam satu sel untuk keduanya; ukuran huruf tabel sama. Excel: dua baris, qty 171 di keduanya, jam hanya di baris pertama. | OK (Claude, demo di Mac, 2026-12-26); barisnya diisi lewat API. PDF dan Excel dua baris 171 |
| 98 | `prl`: **Start run** dari SPK → post `NUT-RH` good 150; `NUT-LH` good 160, NG reject 11; bahan sisa 0. Bila diminta alasan atau scrap, isi. | Dua lot, satu per part; bahan terpakai sekali. | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 99 | `ppc`: buka SPK lagi. | Made `NUT-RH` 150 (Good 150) dan `NUT-LH` 171 (Good 160, NG 11), Remaining **Done**. | OK (Claude, demo di Mac, 2026-12-26) |
| 100 | `ppc`: Daily Recovery tanggal kirim → buka `NUT-LH`. | "Made together with NUT-RH"; hasil dan sisa WO part itu sendiri terhitung. | OK lewat API (Claude, demo di Mac, 2026-12-26) |

## A17. Rework Order dan tarik FG ke repair (D-165, doc 54)

**Persiapan:** jalankan `eora:tenants:sync`. `sup`: Master Data → Plants & Warehouses → buat lokasi **REPAIR-01** bertipe **NG area** di P1. Administration → Users: undang satu akun baru dengan role **Repair** (di bawah disebut `rpr`). Pakai juga `prl`, `qci`, `qcs`, `inv`, `fgw`, `dlv`. Siapkan satu lot BRK-A100 yang menunggu QC (posting produksi good 100, NG rework 5) dan satu lot di gudang FG.

### A. Repair dari produksi dan QC
| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 101 | `prl`: post produksi dengan **NG rework** 5. | 5 pcs berstatus Rework di **REPAIR-01**, bukan di NG area. | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 102 | `qci`: Pending QC Queue → lot itu → Release 90, **Rework** 8 (Burr), **Reject** 2 (Crack) → **Post decision**. | 8 pcs masuk REPAIR-01, 2 pcs masuk NG area. | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 103 | `rpr`: Production → **Rework Orders** → **New rework order** → pilih lot itu, qty 13 → **Create rework order**. | `RWO-P1-…-0001` **Open**, Left to repair 13. | OK (Claude, demo di Mac, 2026-12-26) |
| 104 | `rpr`: buat order lagi untuk lot yang sama, qty 1. | Ditolak: semua pcs di sana sudah punya rework order. | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 105 | `rpr`: buka order → Good 9, Rejected 2 tanpa alasan → **Post result**; lalu pilih alasan Crack. | Tanpa alasan ditolak; dengan alasan `RWK-…` terposting. Left to repair 2. Good masuk Pending QC, Rejected masuk NG area. | OK (Claude, demo di Mac, 2026-12-26) |
| 106 | `rpr`: post Good 2. | Order **Completed**; tidak ada form hasil lagi. | OK (Claude, demo di Mac, 2026-12-26) |
| 107 | Beri `rpr` role Quality Inspector juga, login ulang → Pending QC Queue → lot itu → Release 1. | Ditolak: yang merepair lot tidak me-release-nya. Cabut lagi role itu. | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 108 | `qci`: buka lot itu di Pending QC Queue. | Bila ada sisa barang produksi, muncul *Goods of different origin lie here*. Release 11 diterima. | OK (Claude, demo di Mac, 2026-12-26): Release 11 diterima; keterangan asal campur tidak muncul karena tidak ada sisa barang produksi |
| 109 | `inv` meminta reversal posting `RWK-…` terakhir. | Ditolak karena QC sudah memutus barangnya. | OK lewat API (Claude, demo di Mac, 2026-12-26) |

### B. Barang retur customer
| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 110 | `dlv` / `fgw`: catat retur customer 5 pcs. `qci`: buka baris **Hold** → **Rework** 5 dengan alasan. | 5 pcs masuk REPAIR-01 (dulu ditolak). | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 111 | `rpr`: buat order 5 → lihat **Origin** → post Good 5. | Origin **Customer return**. Barang kembali ke Pending QC. | OK (Claude, demo di Mac, 2026-12-26) |
| 112 | `qci`: buka barang itu → Release 5. | Ditolak: *These goods came back from the customer: ask for their release below.* | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 113 | `qci`: isi *Ask the release of returned goods* → **Ask release**. `qcs`: Dispositions → **Approve**. | Released. Hasil rekonsiliasi WO asalnya tidak berubah. | OK (Claude, demo di Mac, 2026-12-26) |

### C. Tarik FG ke repair
| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 114 | `dlv`: alokasikan sebagian lot FG. `qci`: Quality → **FG Back to Repair** → **New request**. | Daftar stok menampilkan qty yang bebas saja (di luar alokasi). | OK (Claude, demo di Mac, 2026-12-26) |
| 115 | Isi qty di atas yang bebas; lalu qty 20, alasan Visual → **Request repair**. | Yang pertama ditolak; yang kedua **Submitted**, stok FG belum berubah. | OK (Claude, demo di Mac, 2026-12-26) |
| 116 | `qci` membuka permintaannya. | Tidak ada tombol Approve; tertulis siapa yang menyetujui. `qcs` menerima notifikasi. | OK (Claude, demo di Mac, 2026-12-26) |
| 117 | `qcs`: buka dari lonceng → **Approve**. | `FRC-…` **Posted**; 20 pcs di REPAIR-01 berstatus Rework. | OK (Claude, demo di Mac, 2026-12-26) |
| 118 | `inv` meminta reversal `FRC-…`; `csa` mencoba menyetujuinya, lalu `qcs`. | `csa` tidak bisa; `qcs` bisa, dan barang kembali ke gudang FG. | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 119 | Ulangi penarikan, lalu `rpr` buat order dan post hasilnya. `inv` minta reversal `FRC-…`. | Ditolak: barangnya sudah direpair. | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 120 | `ppc`: Daily Recovery dan Control Tower → FG Available / Reserved, selagi ada barang di REPAIR-01. | Kolom **In repair** terisi dan tidak ikut dihitung sebagai FG atau supply. | OK (Claude, demo di Mac, 2026-12-26): Daily Recovery lewat API, kolom di Control Tower dilihat |
| 121 | Ulangi langkah membuat order dan posting hasil di HP. | Form dan daftar muat di layar. | OK di layar 390 px tiruan (Claude, demo di Mac, 2026-12-26); HP asli belum |

## A15. Hasil produksi tanpa work order (D-162, doc 49)

**Persiapan:** `eora:tenants:sync`. Satu WO BRK-A100 **In progress** di PRS-01 dengan coil dan mur yang sudah di-issue ke sana, dan BOM, routing serta map BRK-A100 **Approved**. Pakai part satu proses; bila `BRK-A100` di tenant itu punya beberapa proses, pilih part lain. Part dengan beberapa proses ada di langkah 267 sampai 270. Akun `opr`, `prl`, satu `prl` kedua, `ppc`, `inv`, `csa`.

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 122 | `opr` di HP: Production → **Unplanned Output** → **Report unplanned output** → pilih PRS-01. | Form muat di layar. Daftar Part hanya berisi part yang bisa dibuat di PRS-01 dengan BOM dan routing yang disetujui; part yang dikerjakan di beberapa line tampil tetapi tidak bisa dipilih (langkah 267). | OK di layar 390 px tiruan (Claude, demo di Mac, 2026-12-26); HP asli belum |
| 123 | Pilih BRK-A100, alasan *Leftover material*, Good 20, NG reject 1. Material: coil, *Weighed what was used*, angka di atas yang ada di sana. | Ditolak: hanya sekian KG milik WO asal yang ada di sana. | OK (Claude, demo di Mac, 2026-12-26) |
| 124 | Isi angka yang benar dan buktinya; tambah mur; centang **There was no scrap** → **Report output**. | `UPO-…` terbuka dengan pcs, bahan (dan WO asalnya). Status **Waiting for review**. Bila pcs melebihi hitungan bahan, alasannya diminta dulu. | OK (Claude, demo di Mac, 2026-12-26). Lihat temuan V-5 |
| 125 | `opr`: buka laporannya. | Tidak ada tombol Accept; tertulis siapa yang memeriksa. | OK (Claude, demo di Mac, 2026-12-26) |
| 126 | `ppc`: buka Work Orders, filter Reason = *Unplanned output*. | WO otomatis dari laporan itu, status Production complete. MPS dan MRP tidak menghitungnya sebagai rencana. | OK (Claude, demo di Mac, 2026-12-26) |
| 127 | Buka WO asal bahan. | Bahan yang dipakai laporan berkurang dari WO itu; sisanya tetap. | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 128 | `ppc`: lonceng → buka laporan → **Accept**. | Laporan **Accepted**, WO **Closed**. `opr` menerima pesan Accepted. | OK (Claude, demo di Mac, 2026-12-26) |
| 129 | `prl` membuat laporan kedua, lalu mencoba memeriksanya sendiri. | Tidak bisa. `prl` kedua bisa. | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 130 | `prl` kedua: **Correction needed** dengan catatan. | Laporan menampilkan catatan dan langkah berikutnya. `prl` pertama menerima pesan. | OK (Claude, demo di Mac, 2026-12-26) |
| 131 | Minta reversal posting itu (`inv` / `csa` menyetujui) → `prl`: buka run dari laporan → **Post a correction** → `ppc` menutup WO. | Stok dan bahan sesuai angka yang benar; WO **Closed**. | OK (Claude, demo di Mac, 2026-12-26): reversal lewat API |
| 132 | Biarkan satu laporan lewat 2 hari kerja tanpa diperiksa → `ppc`: Control Tower. | Baris **Review overdue** di Exception queue; **Open** membuka daftar yang sudah tersaring. | OK (Claude, demo di Mac, 2026-12-26): tanggal batasnya dimundurkan di database demo |
| 133 | QC memproses hasil laporan sebelum diperiksa. | Bisa; QC tidak menunggu pemeriksaan laporan. | OK lewat API (Claude, demo di Mac, 2026-12-26) |

## A14. Dua bahasa (D-161, D-170, doc 56) — bagian 1: login, menu, komponen bersama

**Persiapan:** migrasi `008200`. Akun `mat` dan `opr`. Isi layar masih Inggris sampai bagian berikutnya.

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 134 | Halaman login → pilih **Indonesia** di kanan atas, lalu muat ulang. | Halaman login tetap dalam bahasa Indonesia di perangkat itu. | OK (Claude, demo di Mac, 2026-12-26) |
| 135 | `mat` login → menu akun → **Indonesia**. | Menu, filter, tabel dan status langsung berganti tanpa memuat ulang halaman. | OK (Claude, demo di Mac, 2026-12-26) |
| 136 | `mat` login di HP lain. | Langsung dalam bahasa Indonesia. | OK di browser kedua yang bersih (Claude, demo di Mac, 2026-12-26); HP asli belum |
| 137 | Bandingkan angka, tanggal dan satuan di kedua bahasa. | Sama persis, mis. `1,250.5 KG`, `27 Nov 2026`. | OK (Claude, demo di Mac, 2026-12-26): 60 halaman dibandingkan otomatis, semua angka sama |
| 138 | Dalam bahasa Indonesia, cari `material issue` lalu `pengeluaran` (Ctrl K). | Keduanya menemukan **Pengeluaran Bahan**. | OK (Claude, demo di Mac, 2026-12-26) |
| 139 | Operator server: `eora:tenant:language <kode> id`. `opr`, yang belum memilih bahasa, memuat ulang halaman. | `opr` melihat bahasa Indonesia; `mat` yang memilih English tetap English. | OK (Claude, demo di Mac, 2026-12-26) |
| 140 | Baca nama menu bersama `mat`, `opr`, `qci`, `fgw`, `dlv`. | Istilahnya dimengerti. Catat yang perlu diganti di doc 56 §3. | Belum: perlu dibaca bersama orang dari role itu |

### Bagian 2: pesan error dan lonceng

**Persiapan:** akun `mat`, `opr`, `inv`, `csa`; `mat` dan `opr` memakai bahasa Indonesia, `inv` English.

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 141 | `mat`: keluarkan bahan untuk WO yang belum dirilis, atau melebihi stok. | Pesan penolakannya dalam bahasa Indonesia, dengan nomor WO dan jumlah yang benar. | OK (Claude, demo di Mac, 2026-12-26): WO yang belum dirilis tidak ada di pilihan; melebihi stok ditolak dalam bahasa Indonesia |
| 142 | `opr`: kirim Unplanned Output dengan bahan melebihi yang ada di work center. | Pesan di isiannya dalam bahasa Indonesia. | OK (Claude, demo di Mac, 2026-12-26) |
| 143 | `mat` minta reversal → `inv` menolak dengan alasan. | Lonceng `mat` dalam bahasa Indonesia; alasannya persis seperti yang ditulis `inv`. | OK (Claude, demo di Mac, 2026-12-26). Lihat temuan V-4 |
| 144 | `mat` ganti ke English, buka lonceng yang sama. | Pesan yang sama dalam bahasa Inggris. Pesan dari sebelum update tetap Inggris di kedua bahasa. | OK (Claude, demo di Mac, 2026-12-26) |

### Bagian 3: bahan, stok, reversal, Work Order, MRP

**Persiapan:** akun `mat`, `qci`, `inv`, `ppc`; semuanya memakai bahasa Indonesia. Satu item coil yang wajib diloloskan sebelum dipakai (incoming release).

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 145 | `mat`: **Penerimaan Bahan Baku** → terima satu coil dari item itu. `qci`: **Pelolosan Bahan Masuk** → loloskan. | Kolom, isian, petunjuk, konfirmasi dan pesan hasilnya dalam bahasa Indonesia. Statusnya Diblokir, lalu Siap pakai. | OK (Claude, demo di Mac, 2026-12-26) |
| 146 | `mat`: **Pengeluaran Bahan** → isi jumlah melebihi yang tersedia, lalu jumlah yang benar. | Pesan kesalahan menyebut item, jumlah dan rak yang benar; setelah itu bahan keluar. | OK (Claude, demo di Mac, 2026-12-26) |
| 147 | `ppc`: buka WO yang masih punya bahan di produksi. | Bagian **Penutupan** dan **Rekonsiliasi** menjelaskan dalam bahasa Indonesia apa yang menahan dan kenapa belum final. | OK (Claude, demo di Mac, 2026-12-26). Lihat temuan V-2 |
| 148 | `mat` minta reversal → `inv` menyetujui. | Halaman reversal dan pesan "Reversal disetujui dan diposting" dalam bahasa Indonesia. | OK (Claude, demo di Mac, 2026-12-26) |
| 149 | `ppc`: **Hasil MRP** → buka satu run. | Tabel kekurangan bahan dan rencana work order dimengerti tanpa penjelasan. Angkanya sama dengan tampilan English. | OK (Claude, demo di Mac, 2026-12-26) |
| 150 | Baca istilah di layar ini bersama `mat`, `inv` dan `ppc`. | Istilahnya dimengerti. Catat yang perlu diganti di doc 56 §3. | Belum: perlu dibaca bersama orang dari role itu |

### Bagian 4: produksi, rework, QC

**Persiapan:** akun `prl` (production leader), `opr`, `rpr`, `qci`, `qcs`; semuanya memakai bahasa Indonesia. Satu WO yang sudah dirilis, bahannya sudah ada di work center, dan part-nya wajib diperiksa QC serta punya BOM dan routing yang disetujui. Satu lot barang jadi di gudang FG yang belum dialokasikan.

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 151 | `prl`: **Run Produksi** → buka run → posting produksi. Isi sisa bahan lebih besar dari yang ada, lalu betulkan. | Isian, cara ukur dan pesan kesalahannya dimengerti; jumlah dan lot di pesan benar. | OK (Claude, demo di Mac, 2026-12-26). Lihat temuan V-2 |
| 152 | `opr`: **Hasil Tanpa WO** → laporkan hasil part itu di HP, dengan bahan milik WO tersebut. `prl` memeriksa dan menerimanya. | Seluruh form dan halaman laporan dalam bahasa Indonesia, tanpa geser ke samping. | OK di layar 390 px tiruan (Claude, demo di Mac, 2026-12-26); HP asli belum |
| 153 | `qci`: **Antrean QC** → putuskan satu lot: sebagian Loloskan, Hold, Rework dan Reject. | Arti setiap keputusan dan tujuan barangnya jelas. Halaman **Keputusan QC** menampilkan alasannya dalam bahasa Indonesia; catatan tetap seperti yang ditulis. | OK (Claude, demo di Mac, 2026-12-26) |
| 154 | `rpr`: **Rework Order** → buat rework order dari barang rework langkah 153 → posting hasil repair, sebagian Good dan sebagian Reject. | Barang good menunggu QC akhir; sisa yang harus direpair benar. | OK (Claude, demo di Mac, 2026-12-26) |
| 155 | `qci`: **Tarik FG ke Repair** → minta repair untuk lot di gudang FG. `qcs` menyetujui. | Pesan "Permintaan disetujui: barangnya ada di area repair". | OK (Claude, demo di Mac, 2026-12-26) |
| 156 | Baca istilah di layar ini bersama `prl`, `opr`, `rpr`, `qci`. | Istilahnya dimengerti. Catat yang perlu diganti di doc 56 §3. | Belum: perlu dibaca bersama orang dari role itu |

### Bagian 5: gudang FG, pengiriman, permintaan, panduan

**Persiapan:** akun `dlv`, `fgw`, `csa`, `qci`; semuanya memakai bahasa Indonesia. Satu customer dengan part customer, dan satu lot barang jadi yang sudah lolos QC di area QC (jumlah minimal sebesar jadwal kirim di langkah 157).

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 157 | `dlv`: **Sales Order** → buat sales order, tambah baris dengan jadwal kirim, konfirmasi, lalu revisi jadwalnya. | Isian, konfirmasi dan pesannya dimengerti; jadwal lama tercatat Digantikan. | OK (Claude, demo di Mac, 2026-12-26) |
| 158 | `dlv`: **Forecast** → buat versi baru, isi minggu, aktifkan. | Forecast, permintaan firm dan forecast bersih dimengerti. Angkanya sama dengan tampilan English. | OK (Claude, demo di Mac, 2026-12-26) |
| 159 | `fgw`: **Penerimaan FG** → terima lot yang lolos QC. `dlv`: **Alokasi & Pick** → alokasikan ke jadwal kirim langkah 157. `fgw`: pick ke staging. | Arti Alokasikan, Pick, Lepas alokasi dan Kembalikan ke rak jelas. | OK (Claude, demo di Mac, 2026-12-26) |
| 160 | `dlv`: **Surat Jalan** → kirim sebagian, di HP. | Pesan kesalahan bila melebihi yang di staging; setelah itu surat jalan terkirim, tanpa geser ke samping. | OK di layar 390 px tiruan (Claude, demo di Mac, 2026-12-26); HP asli belum |
| 161 | `dlv`: **Retur Customer** → terima retur dari surat jalan itu, lalu minta pembatalan penggantiannya. `csa` menolak dengan alasan. `qci`: buka **Temuan Customer**. | Status penggantian dan tenggat gantinya dimengerti; retur itu muncul di laporan temuan. | OK (Claude, demo di Mac, 2026-12-26). Lihat temuan V-3 |
| 162 | Setiap role membuka panduannya (`docs/guide`) sambil melihat menu. | Nama menu di panduan sama dengan di layar, di kedua bahasa. | OK (Claude, demo di Mac, 2026-12-26): tes otomatis membandingkan 14 panduan dengan menu; layarnya tidak dibaca satu per satu |
| 163 | Baca istilah di layar ini bersama `dlv` dan `fgw`. | Istilahnya dimengerti. Catat yang perlu diganti di doc 56 §3. | Belum: perlu dibaca bersama orang dari role itu |

### Temuan UAT §A14 sampai §A17 (Claude, tenant demo di Mac, 2026-12-26)

Backend dan database asli, tiap role dengan akunnya sendiri di Chrome. Yang tertulis *lewat API* belum dicoba di layarnya. V-1 sampai V-4 diperbaiki di branch `fix/uat-a14-a17-findings` (2026-12-28); V-5 menunggu keputusan owner di doc 59.

| # | Temuan | Jenis |
|---|---|---|
| V-1 | **Pengeluaran Bahan ke line yang tidak memakainya diterima.** Untuk WO dengan beberapa proses, form Lanjutan → Pengeluaran Bahan menawarkan semua bahan WO di setiap work center, dan server menerimanya: coil masuk ke `WLD-NUT`, padahal hanya proses di `PRS-200` yang memakainya. Di sana bahannya tidak bisa dipakai, harus dikembalikan dulu. Form di Produksi sudah menyaringnya dengan benar. **Diperbaiki:** form hanya menawarkan bahan yang dipakai di line itu, dan server menolak yang lain dengan menyebut line yang benar. | Bug, §A22 (doc 58 P-4) |
| V-2 | Di WO dan run dengan beberapa proses, layar Indonesia masih menulis *worked out for the whole work order, as the part has several processes*. Tes penjaga terjemahan tidak melihatnya karena kalimatnya disimpan sebagai konstanta. **Diperbaiki**, dan tesnya sekarang membaca konstanta juga. | Bug kecil, §A14 |
| V-3 | Alasan penolakan pembatalan penggantian (retur customer) hanya masuk audit log. Peminta tidak mendapat pesan, dan halaman returnya kembali *Terbuka* tanpa keterangan. **Diperbaiki:** peminta mendapat lonceng *Pembatalan ditolak* dengan alasan dan tautan ke returnya. Penyetuju tetap tidak mendapat lonceng saat pembatalan diminta. | Kekurangan |
| V-4 | Judul lonceng memakai nama dokumen bahasa Inggris: *Ditolak: Reversal request*. Pola yang sama ada di *FG back to repair request*. **Diperbaiki** untuk semua permintaan yang belum bernomor. Judul tutup bulan dan versi master data (mis. *P1 2026-12 close*) masih Inggris, ikut tahap 2. | Bug kecil, §A14 |
| V-5 | **Hasil Tanpa WO untuk part dengan beberapa proses langsung menjadi part jadi.** `BRK-A100` dilaporkan di line proses pertama tanpa nut, dan pcs-nya masuk antrean QC akhir sebagai `BRK-A100`. Ini sesuai doc 58 (*Hasil Tanpa WO berjalan seperti sekarang*), tetapi barang yang belum di-weld bisa lolos menjadi FG. Sejak V-1 diperbaiki, coil dan nut `BRK-A100` ada di line yang berbeda, sehingga satu laporan tidak bisa lagi mencatat keduanya. **Diperbaiki** (D-177, doc 59): part yang dikerjakan di beberapa line ditolak. | Diperbaiki, belum dicoba di PC kantor |

#### Yang berubah setelah perbaikan V-1 sampai V-4

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 258 | `mat`: Lanjutan → **Pengeluaran Bahan** → WO dengan beberapa proses → ganti **Ke work center**. | Setiap line hanya menawarkan bahan yang dipakai prosesnya: coil di line press, nut di line las. | OK (Claude, demo di Mac, 2026-12-28) |
| 259 | `dlv`: minta pembatalan penggantian di satu retur. `csa`: tolak dengan alasan. `dlv`: buka lonceng. | *Pembatalan ditolak: CRT-…* dengan alasannya; **Buka** menampilkan retur itu. | OK (Claude, demo di Mac, 2026-12-28): permintaan dan penolakan lewat API, lonceng dan tautannya di layar |
| 260 | `mat` (bahasa Indonesia): minta reversal. `inv`: tolak. `mat`: buka lonceng. | Judulnya *Ditolak: Permintaan reversal*. | OK (Claude, demo di Mac, 2026-12-28) |

## A21. Alur ringkas (D-171, doc 57) — bagian 1: Stok Part dan pencarian part

**Persiapan:** akun `ppc`, `mat`, `sup`; satu part jadi dengan no. part customer, BOM yang disetujui dan bahan baku yang ada stoknya; satu jadwal kirim untuk hari ini.

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 164 | `ppc`: Kerja Harian → **Stok Part** → cari part itu dengan nama, lalu no. part, ID, dan spec bahannya (dengan dan tanpa spasi di sekitar `x`). | Part yang sama ditemukan setiap kali. Nama, no. part, spec dan ID ada di satu baris. | OK (Claude, server kantor, 2026-12-24) |
| 165 | Cocokkan bahan baku, di produksi, tunggu QC, repair dan FG dengan **Ringkasan Stok**. | Angkanya sama. | OK (Claude, demo di Mac, 2026-12-24) |
| 166 | Lihat Kanban hari ini, Terkirim, Sisa dan Telat; cocokkan dengan **Sales Order**. | Angkanya sama. Filter **Kanban → FG kurang** hanya menampilkan part yang FG-nya kurang. | Sebagian (Claude, demo di Mac): angka sama; tidak ada part yang FG-nya kurang untuk hari ini |
| 167 | Buka part yang bahannya dipakai part lain, dan pasangan RH/LH. | Stok bahannya sama di setiap part dan diberi tanda **dipakai bersama**. | OK (Claude, demo di Mac, 2026-12-26) untuk pasangan RH/LH: bertanda *shared* |
| 168 | `mat`: buka **Stok Part**. | Kolom kanban tidak ada, karena role ini tidak membaca Sales Order. | OK (Claude, demo di Mac, 2026-12-24) |
| 169 | `sup`: Master Data → Items, Routings, BOMs dan Conversion Data → cari dengan no. part dan spec bahan. | Part ditemukan; kolom **Part no.** dan **Material spec** terisi. Pilihan part di form juga bisa dicari dengan keduanya. | OK (Claude, demo di Mac, 2026-12-26) |

### Bagian 2: menu harian dan Lanjutan

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 170 | `sup`: login. | Halaman pertama **Kerja Harian** dengan 8 menu: Stok Part, Kanban, SPK, Material Masuk, Produksi, QC, Repair, Kirim. | OK (Claude, server kantor, 2026-12-24) |
| 171 | `sup`: klik **Lanjutan**, buka beberapa kelompok. | Kelompoknya tertutup saat pertama dibuka. Semua menu lama ada: MPS, MRP, Work Order, Ringkasan Stok, Reversal, Tutup Periode, retur, dan pelacakan lot. | OK (Claude, server kantor, 2026-12-24) |
| 172 | Login `mat`, `opr`, `qci`, `dlv` dan `fgw` bergantian. | Setiap role hanya melihat menu yang izinnya ia punya; pekerjaan hariannya ada di **Kerja Harian**. | OK (Claude, demo di Mac, 2026-12-24) |
| 173 | Buka bookmark atau link lama, mis. `/inventory` dan `/inventory/reversals`. | Halamannya terbuka seperti biasa. | OK (Claude, server kantor, 2026-12-24) |
| 174 | Di HP: **Menu** → **Semua modul** → **Lanjutan** → satu kelompok → satu menu. Lalu cari menu lain dengan pencarian. | Halamannya terbuka; tidak ada geser ke samping. | OK di layar 375 px tiruan, tanpa pencarian menu; HP asli belum |

### Bagian 3: Kanban

**Persiapan:** `dlv`; satu customer dengan dua part jadi; satu jadwal kirim yang sudah terkirim sebagian; Excel kanban bulan ini (sheet *PO&Kanban*).

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 175 | `dlv`: Kerja Harian → **Kanban** → **Tambah part** → pilih part, nomor PO baru → isi 500 di besok → **Simpan**. | Tersimpan tanpa alasan. Order baru muncul di Lanjutan → Permintaan → Sales Order, status Confirmed. | OK (Claude, demo di Mac, 2026-12-24) |
| 176 | Ubah 500 menjadi 400 → **Simpan** → isi alasan. Buka Sales Order-nya. | Kanban 400. Jadwal lama tetap ada sebagai Superseded. Totalnya 400, bukan 900. | OK (Claude, demo di Mac, 2026-12-24) |
| 177 | Pindahkan 400 ke lusa: kosongkan besok, isi lusa, simpan. | Total tetap 400, di lusa. | OK (Claude, demo di Mac, 2026-12-24) |
| 178 | Pada kanban yang terkirim sebagian: isi di bawah yang terkirim, lalu tepat sebesar yang terkirim. | Yang pertama ditolak dengan angkanya di sel itu. Yang kedua tersimpan, sisa 0. | OK (Claude, demo di Mac, 2026-12-24) |
| 179 | Alokasikan FG ke satu kanban, lalu ubah kanban itu. | Ditolak dengan alasannya; sel lain juga belum tersimpan. | OK (Claude, demo di Mac, 2026-12-24) |
| 180 | **Tempel dari Excel**: salin seluruh sheet, termasuk judulnya. Sertakan satu no. part yang salah. | Pratinjau menunjukkan baris yang salah dan tombolnya mati. Setelah dibetulkan, qty di tabel sama dengan Excel. | OK (Claude, demo di Mac, 2026-12-24) |
| 181 | Tempel Excel yang sama sekali lagi setelah disimpan. | Tidak ada yang berubah. | OK (Claude, demo di Mac, 2026-12-24) |
| 182 | Dua orang membuka kanban yang sama dan mengubah sel yang sama; keduanya menyimpan. | Yang kedua ditolak dan melihat qty terbaru. | OK (Claude, demo di Mac, 2026-12-24) |
| 183 | `ppc`: buka **Kanban**; dari **Stok Part** klik angka Kanban hari ini. | Hanya bisa melihat. Kanban part itu terbuka, dan angkanya sama. | OK (Claude, demo di Mac, 2026-12-24) |
| 184 | `ppc`: SPK → **Generate SPK** untuk tanggal kanban baru. | Qty SPK mengikuti kanban. | OK (Claude, demo di Mac, 2026-12-24) |
| 185 | `dlv` di HP: buka **Kanban**, geser ke besok, isi satu part. | Satu hari per layar, tidak ada geser ke samping, tersimpan. | OK di layar 390 px tiruan (Claude, demo di Mac); HP asli belum |

### Bagian 4: Kirim

**Persiapan:** `dlv` dan `fgw`; satu customer dengan dua part, satu kanban telat dan satu untuk hari ini; dua lot FG.

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 186 | `fgw`: Kerja Harian → **Kirim** → pilih customer. | Yang telat di atas dengan tanda **Telat**. Qty terisi dari lot terlama, dan tidak melebihi FG yang ada. | OK (Claude, demo di Mac, 2026-12-26): tanggal kanbannya dimundurkan di database demo |
| 187 | Ubah qty satu part menjadi lebih kecil, isi kendaraan dan sopir → **Kirim**. | Satu surat jalan `SHP-…`. FG di Stok Part berkurang tepat sebesar itu. Sisanya masih jatuh tempo. | OK (Claude, demo di Mac, 2026-12-24) |
| 188 | Buka **Lot** di satu baris, pindahkan qty ke lot lain, kirim. Cek di Surat Jalan. | Lot yang tercatat sama dengan yang diisi. | OK (Claude, demo di Mac, 2026-12-24) |
| 189 | Isi qty lebih dari kanban, lalu lebih dari FG yang ada. | Ditandai di kolomnya dan tidak bisa dikirim. | OK (Claude, demo di Mac, 2026-12-24) |
| 190 | `dlv`: alokasikan sebagian FG lewat Lanjutan → Alokasi & Pick. `fgw`: buka **Kirim**. | Lot yang dialokasikan diusulkan lebih dulu. | OK (Claude, demo di Mac, 2026-12-24) |
| 191 | `dlv` dan `fgw` membuka customer yang sama dan mengirim part yang sama hampir bersamaan. | Yang kedua ditolak bila FG-nya tidak cukup, dan angkanya diperbarui. Total terkirim tidak melebihi FG. | OK (Claude, demo di Mac, 2026-12-24) |
| 192 | Minta reversal surat jalan tadi, setujui dengan orang kedua, lalu buka **Kirim** lagi. | Barangnya di staging dan diusulkan lebih dulu. | OK (Claude, demo di Mac, 2026-12-24). Lihat temuan T-3 |
| 193 | `fgw` di HP: kirim satu part. | Kartu per part, tidak ada geser ke samping, surat jalan terbit. | OK di layar 390 px tiruan (Claude, demo di Mac); HP asli belum |
| 194 | `ppc`: buka Kanban hari itu. | Terkirim dan sisa sama dengan surat jalan. | OK (Claude, demo di Mac, 2026-12-24) |

### Bagian 5: Material Masuk dan Produksi

**Persiapan:** `mat`, `qci`, `prl` dan `opr`; satu bahan coil yang butuh Incoming Release; satu SPK hari ini yang sudah dirilis dengan dua baris; bahannya belum diambil.

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 195 | `mat`: Kerja Harian → **Material Masuk** → **Tambah jadwal** untuk kemarin, lalu buka lagi Material Masuk. | Jadwalnya di atas dengan tanda **Telat**. | OK (Claude, demo di Mac, 2026-12-24) |
| 196 | **Terima** → isi berat coil pertama saja, tempat simpan dan lot supplier → **Terima**. | Diterima. Layar tetap terbuka dengan sisa beratnya, lot supplier kosong lagi. | OK (Claude, demo di Mac, 2026-12-24) |
| 197 | Terima coil kedua sebesar sisanya. | Kembali ke daftar; jadwalnya hilang. Dua lot ada di **Menunggu diloloskan**. | OK (Claude, demo di Mac, 2026-12-24) |
| 198 | `qci`: Material Masuk → **Loloskan** satu lot. | Lotnya hilang dari daftar tunggu dan stok RM di Stok Part bertambah sebesar itu. | OK (Claude, demo di Mac, 2026-12-24) |
| 199 | `mat`: Kerja Harian → **Produksi** → **Ambil material** di satu baris. | Lot terlama dan qty yang dibutuhkan sudah terisi. Lot yang belum diloloskan tidak ada di pilihan. | OK (Claude, demo di Mac, 2026-12-24) |
| 200 | Ubah qty sesuai yang diambil → **Ambil material**. | Kolom **Bahan di line** terisi, statusnya **Siap mulai**. Stok RM berkurang tepat sebesar itu. | OK (Claude, demo di Mac, 2026-12-24) |
| 201 | `opr`: buka baris yang sama. | Bisa melihat; tidak ada tombol Mulai atau Simpan hasil. | OK (Claude, demo di Mac, 2026-12-24) |
| 202 | `prl`: baris itu → **Mulai**. Lalu isi sisa bahan lebih besar dari yang ada. | Run terbuka, statusnya **Berjalan**. Sisa yang salah ditandai di kolomnya dan tidak bisa disimpan. | OK (Claude, demo di Mac, 2026-12-24) |
| 203 | Isi sisa yang benar, alat ukur, good, NG repair, NG reject dan scrap → **Simpan hasil**. | Terposting sekali. Hasil dan sisa rencana berubah; barangnya ada di antrean QC dan Repair. | OK (Claude, demo di Mac, 2026-12-26) dengan `BRK-B200`: good, NG repair, NG reject dan scrap |
| 204 | Pada baris dengan dua lot di line: isi satu lot penuh (tidak dipakai). | Hanya lot yang dipakai yang berkurang. | OK (Claude, demo di Mac, 2026-12-24) |
| 205 | **Selesai**, lalu buka SPK Line milik PPIC. | Run ditutup. Hasil di SPK sama dengan di Produksi. | OK (Claude, demo di Mac, 2026-12-24). Lihat temuan T-2 |
| 206 | Biarkan satu run terbuka, buka Produksi besok. | Baris itu masih tampil dengan tanggal asalnya. | OK (Claude, demo di Mac, 2026-12-24) |
| 207 | `mat` dan `prl` di HP: terima satu coil, ambil material, isi hasil. | Kartu per baris, tidak ada geser ke samping, semuanya tersimpan. | Sebagian (Claude, layar 390 px tiruan): hasil tersimpan; terima dan ambil bahan hanya dilihat, HP asli belum |
| 208 | Buka **Lanjutan** → Bahan dan Produksi. | Jadwal Kedatangan, Penerimaan, Pelolosan, Pengeluaran Bahan, SPK Line, Run dan Posting masih ada dan bisa dibuka. | OK (Claude, demo di Mac, 2026-12-24) |

### Bagian 6: QC OK langsung FG

**Persiapan:** `sup`, `prl`, `qci`, `qcs`, `inv`, `fgw` dan `dlv`; satu part jadi dengan *Inspection required = YES*; hasil produksi 100 pcs yang menunggu QC; satu lokasi FG aktif.

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 209 | `sup`: Master Data → Plants → P1 → **Parts released by QC** = *Go straight into FG stock* → simpan. | Tersimpan. Yang sudah lolos QC sebelumnya tetap menunggu di FG Receipt. | OK (Claude, demo di Mac, 2026-12-24) |
| 210 | `prl`: coba putuskan QC atas hasil yang ia laporkan sendiri. | Ditolak: perlu orang kedua. | OK (Claude, demo di Mac, 2026-12-24) |
| 211 | `qci`: Kerja Harian → QC → lot itu. Isi **Release** 60 dan **Rework** 10 → **Post decision**. | Pesan menyebut `QCD-…` dan `FGR-…`. Di Stok Part: FG bertambah 60, Tunggu QC berkurang 70, repair bertambah 10. | OK (Claude, demo di Mac, 2026-12-24). Lihat temuan T-1 |
| 212 | Buka Ledger, cari kedua nomor itu. | Dua dokumen terpisah dengan lot dan qty yang sama. | OK (Claude, demo di Mac, 2026-12-24) |
| 213 | `qci`: **Hold** 10, lalu minta release-nya. `qcs`: setujui. | 10 pcs langsung masuk FG. | OK (Claude, demo di Mac, 2026-12-24) |
| 214 | `qci`: Reversal → isi nomor `FGR-…` dari langkah 211. | Satu permintaan; halamannya menyebut QCD dan FGR beserta barisnya. | OK (Claude, demo di Mac, 2026-12-24) |
| 215 | `inv` membuka permintaan itu, lalu `qcs` menyetujuinya. | `inv` tidak bisa memutuskan. Setelah `qcs` setuju: FG berkurang 60, Tunggu QC kembali 70, repair berkurang 10. | OK (Claude, demo di Mac, 2026-12-24) |
| 216 | `qci` release lagi 60. `dlv` mengalokasikan 30 dari lot itu. `qci` minta reversal. | Ditolak: stoknya sudah bergerak. | OK (Claude, demo di Mac, 2026-12-24) |
| 217 | `fgw`: kirim part itu dari layar Kirim. | FG yang baru lolos QC diusulkan dan bisa dikirim tanpa FG Receipt. | OK (Claude, demo di Mac, 2026-12-24) |
| 218 | `sup`: ubah semua lokasi FG menjadi Inactive (atau pakai plant tanpa lokasi FG), lalu `qci` release. | Ditolak dengan pesan lokasi FG belum ada; antrean QC tidak berubah. Aktifkan lagi lokasinya. | OK (Claude, demo di Mac, 2026-12-24) |

### Bagian 7: satu run per baris SPK, dan usulan bahan (D-172)

**Persiapan:** `prl` di dua browser; satu WO untuk customer yang memasok coil-nya sendiri, *Company material may top up* = tidak, dan BOM-nya memakai nut milik perusahaan.

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 219 | Buka baris SPK yang sama di dua browser, lalu tekan **Mulai** di keduanya hampir bersamaan. | Hanya satu run yang terbuka. Browser kedua menyebut nomor run itu dan menampilkannya sebagai berjalan. | OK (Claude, demo di Mac, 2026-12-24) |
| 220 | Selesaikan atau batalkan run itu, lalu **Mulai** lagi di baris yang sama. | Run baru terbuka. | OK (Claude, demo di Mac, 2026-12-24) |
| 221 | `mat`: ambil nut perusahaan ke line untuk WO customer itu, lalu buka **Ambil material** lagi. | Tidak ada lot yang diusulkan dan layar menyebut alasannya. Coil perusahaan tidak terisi otomatis. | OK (Claude, demo di Mac, 2026-12-24) |

### Temuan UAT A21 (Claude, tenant demo di Mac, 2026-12-24)

Backend dan database asli, tiap role dengan akunnya sendiri di Chrome. Ini tidak menggantikan UAT alur utama oleh owner (doc 44, exit M7 butir 7).

| # | Temuan | Jenis |
|---|---|---|
| T-1 | QC memutuskan **seluruh** sisa satu lot: posting berhasil, tetapi pesan sukses dengan nomor QCD/FGR tidak tampil. Layar hanya menulis "Nothing waits here any more". Penyebab: halaman lot mengganti isinya begitu stoknya habis (`apps/web/modules/quality/quality.tsx`, `LotPage`). | Bug. **Diperbaiki 2026-12-24**: pesannya tetap tampil |
| T-2 | SPK dari WO dengan beberapa proses: di layar Produksi, baris Blanking, Forming dan Nut welding tidak menampilkan nama prosesnya. Hasil proses pertama langsung menjadi part jadi yang menunggu QC. Baris proses sesudahnya tetap **Butuh bahan** tanpa usulan lot, dan sisanya tidak pernah berkurang. | Nama proses **sudah tampil 2026-12-24** (kolom Proses). Aturan hasil per proses menunggu keputusan owner |
| T-3 | Kanban diturunkan menjadi sebesar yang terkirim, lalu surat jalannya di-reversal: kanban ikut turun (contoh 27 menjadi 7) dan barang di staging tidak punya tujuan. Qty harus diisi ulang di Kanban. | Keputusan owner |
| T-4 | Kirim: dua jadwal untuk part dan PO yang sama punya nama kolom yang sama bagi pembaca layar; tanggalnya tidak disebut. | Kecil (aksesibilitas). **Diperbaiki 2026-12-24**: tanggalnya disebut |

## A22. Part dengan beberapa proses (D-173, D-174, doc 58)

**Persiapan:** `sup`, `csa`, `ppc`, `mat`, `prl`, `qci`, `inv` dan `dlv`; sakelar `EORA_PROCESS_STAGES` menyala (bawaan). Tiga part jadi dari file contoh:

- `BRK-A100` (coil dan nut): Blanking dan Forming di `PRS-200`, Nut welding di `WLD-NUT`. Blanking tidak dihitung sendiri.
- `BRK-C300` (sheet, 13 pcs per lembar): Blanking dan Forming di `PRS-80`, keduanya dihitung.
- `BRK-B200` (sheet): satu proses, Progressive stamping di `PRS-80`.

**Datanya:**

- Di Mac: buat tenant demo **baru** (`eora:demo:seed`, `eora:demo:master`, `eora:demo:stock`, masing-masing dengan `--code` yang sama). Tenant demo lama belum punya `BRK-C300`, dan data contoh hanya bisa dimuat sekali per tenant.
- Di PC kantor: perintah demo ditolak di server produksi. Impor `BRK-C300` (item, customer part, routing, BOM) dari `docs/uat/samples` lewat **Import**. Bila routing `BRK-A100` sudah disetujui, buat **New version** dengan step key `BLANK`, `FORM`, `WELD`, *Reports quantity* = No hanya di Blanking, tanpa Final inspection.
- Stok yang sudah lolos inspeksi: coil ±1.000 KG, nut ±5.000, sheet ±130. Sheet dari data demo menunggu `qci` meloloskannya dulu.

Kolom K menunjuk kriteria doc 58 §6.

### Bagian 1: routing dan Work Order

| # | Langkah | Yang diharapkan | K | Hasil |
|---|---|---|---|---|
| 222 | `sup`: Master Data → Routings → draft `BRK-A100`. | Kolom **Makes**: Forming membuat `BRK-A100-FORM`, Nut welding membuat `BRK-A100`; Blanking *Counted at the next process*. | | OK (Claude, demo di Mac, 2026-12-26) |
| 223 | Ubah step key dua proses menjadi sama, lalu **Submit**. | **Fix before submitting** menyebut prosesnya. Submit ditolak. Kembalikan seperti semula. | | OK (Claude, demo di Mac, 2026-12-26) |
| 224 | Pada proses Nut welding isi **Reports quantity** = No. | Ditandai: proses terakhir selalu melaporkan jumlahnya. Kembalikan ke Yes. | | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 225 | Submit routing dan BOM ketiga part, lalu map BOM–routing `BRK-A100` (coil → Blanking, nut → Nut welding). `csa`: setujui semuanya. | Disetujui. Item `BRK-A100-FORM` dan `BRK-C300-BLANK` ada di Master Data → Items. |  | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 226 | `ppc`: WO `BRK-A100` 1000, minta rilis. `csa`: rilis. | Halaman WO punya tabel **Proses**: Forming 1000, Nut welding 1000, belum ada hasil. | | OK (Claude, demo di Mac, 2026-12-26) |
| 227 | `ppc`: SPK hari ini untuk `PRS-200` dan `WLD-NUT`, tambah baris dari WO itu. | **Planned qty** terisi 1000. Baris Blanking menulis *Counted at Forming*. | | OK (Claude, demo di Mac, 2026-12-26) |
| 228 | Rilis kedua SPK. | Baris Blanking tetap ada untuk beban mesin. | 9 | OK lewat API (Claude, demo di Mac, 2026-12-26) |

### Bagian 2: contoh Blank 1000, proses berikutnya 800 (doc 58 §4.1)

| # | Langkah | Yang diharapkan | K | Hasil |
|---|---|---|---|---|
| 229 | `prl`: Produksi → baris Nut welding. | Status **Menunggu Forming**. Tombol Mulai tidak bisa ditekan dan alasannya tertulis. | | OK (Claude, demo di Mac, 2026-12-25) |
| 230 | Buka baris Blanking. | **Dilaporkan di Forming**, tanpa isian hasil. | | Tes otomatis saja |
| 231 | `mat`: ambil material di baris Forming. `prl`: Mulai, isi sisa coil dan good 1000 → Simpan hasil. | Pesannya menyebut 1000 pcs pindah ke proses berikutnya. Tidak ada yang masuk antrean QC. | 1 | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 232 | `mat`: ambil nut di baris Nut welding. `prl`: baris itu → Mulai → isi sisa barang 200, sisa nut, good 790, NG reject 10 → Simpan hasil. | Tidak ada selisih. 790 menunggu QC, 10 di NG area. | 2 | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 233 | Buka SPK Line, Stok Part dan halaman WO. | Forming: dibuat 1000, sisa 0. Nut welding: dibuat 800, sisa 200. Stok Part: Setengah jadi 200, FG tidak berubah. | 2 | OK (Claude, demo di Mac, 2026-12-26) |
| 234 | `ppc`: buka halaman WO. | **Close work order** tidak bisa ditekan. Penyebabnya tertulis: run yang masih terbuka dan bahan di produksi, dengan 200 `BRK-A100-FORM` di bawahnya. | 7 | OK (Claude, demo di Mac, 2026-12-26) dengan sisa 100 |
| 235 | `prl`: **Selesai** di baris Forming dan Nut welding. Di Nut welding: **Sisa di line** → hitung 200 → **Kembalikan ke gudang**. Sisa coil dan nut lewat Pengembalian Bahan. | Permintaan menunggu gudang; stok belum bergerak. |  | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 236 | `mat`: Material Masuk → **Kembali dari produksi** → Terima 200 ke rak, lalu sisa coil dan nut. | 200 di rak, 0 di line, tanpa selisih. | 2 | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 237 | `prl`: minta reversal hasil Forming tadi. `inv`: setujui. | Permintaannya masuk, tetapi persetujuannya ditolak: stoknya sudah bergerak. `inv` lalu menolak permintaan itu. | 6 | OK lewat API (Claude, demo di Mac, 2026-12-26) |

### Bagian 3: memakai sisa (doc 58 §4.2)

| # | Langkah | Yang diharapkan | K | Hasil |
|---|---|---|---|---|
| 238 | `ppc`: tutup WO tadi, lalu WO baru `BRK-A100` 1000 sampai rilis. | Tabel Proses: Forming **800**, Nut welding 1000 dengan 200 **Dari sisa**. Coil diminta untuk 800. | 2 | OK (Claude, demo di Mac, 2026-12-26) |
| 239 | **Revise** SPK `PRS-200` dan `WLD-NUT` hari ini, tambah baris WO baru, rilis, lalu cetak PDF dan Excel. | Di baris Nut welding tertulis `200 PCS FORM` di samping nut sebagai bahan yang diambil. |  | OK (Claude, demo di Mac, 2026-12-26): PDF dan Excel menulis `100 PCS FORM` |
| 240 | `mat`: baris Nut welding → Ambil material. Jangan simpan dulu. | Sisa 200 diusulkan, lot terlama dulu. Coil tidak ditawarkan di baris ini. | 2 | OK (Claude, demo di Mac, 2026-12-26) |
| 241 | Buka form yang sama di browser kedua, lalu simpan di keduanya hampir bersamaan. | Yang kedua ditolak; jumlah yang diambil tidak melebihi 200. | 3 | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 242 | Selesaikan WO itu sampai FG. `inv`: Lanjutan → Ketertelusuran → **Lacak Mundur** lot FG-nya. | Terlihat Nut welding, Forming, lalu lot coil; lot sisa dari WO pertama ikut tampil. | 4 | OK (Claude, demo di Mac, 2026-12-26) |

### Bagian 4: selisih hitung (doc 58 §4.5)

| # | Langkah | Yang diharapkan | K | Hasil |
|---|---|---|---|---|
| 243 | WO baru 1000, tambahkan ke SPK lewat **Revise**. Forming good 1000. Di Nut welding isi sisa 150, good 800. | **50 PCS belum terjelaskan** muncul saat mengetik. | 11 | OK (Claude, demo di Mac, 2026-12-25) |
| 244 | Isi 50 sebagai NG reject. | Peringatan selisih tidak tampil lagi. Hapus lagi angkanya. | 11 | Tes otomatis saja |
| 245 | Isi good 900. | Ditolak: yang terpakai hanya 850. Stok tidak bertambah. | 11 | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 246 | Kembalikan good ke 800, simpan tanpa alasan. | Tersimpan. Stok di line 150. Halaman Produksi menyebut satu selisih belum diisi alasannya. | 11 | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 247 | Lanjutan → Produksi → **Selisih Hitung**. | Satu baris 50 pcs dengan **tanggal**, part, proses dan WO; *Belum diisi*. | 11 | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 248 | **Isi alasan** → pilih alasan → simpan. | Alasannya tampil. Jumlah dan stoknya tidak berubah. | 11 | OK lewat API (Claude, demo di Mac, 2026-12-26) |
| 249 | `prl`: Selesai, lalu kembalikan sisa 150. `mat`: terima **100**. | Sebelum konfirmasi disebut bahwa 50 dikurangi dari stok line. Setelahnya rak 100, line 0, dan 50 itu tercatat sebagai selisih kedua. | 11 | OK lewat API (Claude, demo di Mac, 2026-12-26) |

### Bagian 5: sheet dan perencanaan (doc 58 §4.4)

| # | Langkah | Yang diharapkan | K | Hasil |
|---|---|---|---|---|
| 250 | `ppc`: WO `BRK-C300` 800 sampai rilis. | Blanking **806**, Forming 800, sheet **62**, 13 pcs per lembar. | 10 | OK (Claude, demo di Mac, 2026-12-26) |
| 251 | `ppc`: batalkan WO langkah 250. `dlv`: isi Kanban `BRK-C300` 800. `ppc`: **Generate SPK** untuk tanggal itu. | *Work orders created* menulis Needed 800, Quantity 800, 62 sheet. Baris Blanking 806. Quantity tetap 800 karena proses terakhirnya tidak memakai sheet. | 10 | OK lewat API dengan 1600 (Claude, demo di Mac, 2026-12-26): 124 sheet, Blanking 1612 |
| 252 | Hitung MPS dan jalankan MRP untuk part yang punya sisa. | Planned order menampilkan tiap proses dan yang diambil dari rak; coil diminta lebih sedikit. | 2 | OK (Claude, demo di Mac, 2026-12-26): 1.354 pcs, 100 dari rak, Forming 1.254, coil untuk 1.254 |

### Bagian 6: yang tidak berubah

| # | Langkah | Yang diharapkan | K | Hasil |
|---|---|---|---|---|
| 253 | WO part **satu proses** (`BRK-B200`), dari ambil bahan sampai QC. | Layarnya sama seperti sebelum A22; tidak ada tabel Proses. | 8 | OK (Claude, demo di Mac, 2026-12-26): QC lewat API |
| 254 | WO yang dirilis **sebelum** sakelar menyala: isi hasil dan tutup. | Berjalan dengan cara lama. | 8 | Tes otomatis saja |
| 255 | Cari kata WIP di menu, judul kolom dan pesan layar yang dipakai di atas. | Tidak ada. | 9 | OK (Claude, demo di Mac, 2026-12-26): 18 layar, dua bahasa |
| 256 | `prl` dan `mat` di HP: langkah 232, 235 dan 236. | Tidak ada geser ke samping; semuanya tersimpan. | | Belum; HP asli |
| 257 | Setel `EORA_PROCESS_STAGES=false`, mulai ulang, rilis WO baru. Nyalakan lagi. | WO baru tanpa proses; WO yang sudah punya proses tetap berjalan. | 8 | Tes otomatis saja |

Kriteria 5 (sisa milik customer hanya untuk customer itu) dibuktikan oleh tes otomatis (`StagePlanningTest`, `StageSpkTest`); coba di sini bila ada customer yang memasok bahannya sendiri.

### Hasil di PC kantor (Claude, tenant latihan `kenco`, 2026-12-28)

Versi `bb5eb865` (#194). Semua lewat layar, dengan data fiktif dari `docs/uat/office`, satu akun Supervisor dan mode operator tunggal menyala. Batas antar role tidak diuji di sini; itu sudah diuji di demo Mac.

| Bagian | Yang dilihat | Langkah terkait | Hasil |
|---|---|---|---|
| Impor dan persetujuan | 8 file tanpa baris merah; 3 routing, 3 BOM dan 3 map disetujui | 225 | OK |
| Bahan masuk | Coil 1.000 KG, nut 5.000, sheet 130; coil diloloskan dulu sebelum bisa dipakai | 196, 198 | OK |
| Kanban dan Generate SPK | WO 100 / 160 / 100; sheet 2 dan 8; Blanking `BRK-C300` 104 | 251 | OK |
| `BRK-A100` | Forming 100 pindah ke LINE-W tanpa masuk QC; form Forming hanya menawarkan coil. Las: 97 good menunggu QC, 3 di NG; nut berkurang 200 | 229, 231, 232 | OK, lihat V-6 |
| `BRK-B200` | Satu proses, 2 sheet menjadi 160 pcs | 253 | OK |
| QC | 97 dan 160 langsung masuk FG (`FGR-…`) | 211 | OK |
| Kirim dan Kanban | 97 dan 100 terkirim; FG sisa 0 dan 60; sisa kanban 3 dan 0 | 189 sampai 194 | OK |
| Lacak Mundur | Surat jalan, FG, Forming, lalu lot coil, nut dan sheet beserta lot suppliernya | 242 | OK |
| `BRK-C300`, selisih hitung | Blanking 104. Forming sisa 20: good 90 ditolak karena yang terpakai 84; good 80 tersimpan dengan selisih 4, lalu alasannya diisi | 243, 245 sampai 248 | OK |
| `BRK-C300`, sisa | WO tidak bisa ditutup selama 20 pcs masih di line, dan penyebabnya tertulis. Setelah 20 pcs diterima di rak `SF-A01`, WO bisa ditutup | 234 sampai 236 | OK |

Belum dicoba di PC kantor: memakai sisa di WO berikutnya (238 sampai 241), reversal (237), terima sisa kurang dari hitungan (249), MPS/MRP (252), HP asli (256).

| # | Temuan | Jenis |
|---|---|---|
| V-6 | **Proses kedua bisa dimulai, dan hasilnya bisa disimpan, tanpa bahan tambahannya.** Baris Nut welding langsung *Siap mulai* begitu barang dari Forming ada, padahal nut belum diambil (dilihat di layar). Server hanya mewajibkan barang dari proses sebelumnya (`ProductionController::checkStage`, dibaca di kode; menyimpan hasil tanpa nut belum dicoba). Akibatnya stok nut bisa terlalu tinggi dan lot nut hilang dari Lacak Mundur. **Diperbaiki** (D-175): hasil good ditolak dan menyebut bahan yang kurang; barisnya *Butuh bahan*. Hasil yang hanya NG reject tetap bisa disimpan. | Diperbaiki, lolos di PC kantor 2026-12-31 |
| V-7 | **WO yang sudah ditutup tampil *Draft* di daftar Work Order.** `WO-P1-2026-0005` di halamannya *Ditutup*, di daftarnya *Draft*. Penyebab: kolom status daftar tidak mengenal `CLOSED` dan memakai Draft untuk status yang tidak dikenal (`apps/web/modules/ppic/work-orders.tsx:280`). Datanya benar. **Diperbaiki**, dan daftarnya sekarang bisa disaring menurut *Ditutup*. | Bug tampilan. Diperbaiki, lolos di PC kantor 2026-12-31 |
| V-8 | **Baris Produksi milik WO yang sudah ditutup masih menawarkan *Ambil material*.** Terlihat oleh owner di `BRK-C300` Forming (80 dari 100, WO ditutup). **Diperbaiki:** statusnya *WO ditutup*, tanpa tombol ambil material atau mulai. | Bug tampilan. Diperbaiki, lolos di PC kantor 2026-12-31 |

#### Yang berubah setelah perbaikan V-6 dan V-7

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 261 | Produksi → baris proses kedua yang memakai bahan tambahan (nut), barang dari proses sebelumnya sudah ada, nut belum diambil. | Status **Butuh bahan**; halamannya menyebut nut belum ada di line. | OK (Claude, PC kantor, 2026-12-31) |
| 262 | Mulai run itu tanpa mengambil nut, isi good → **Simpan hasil**. | Ditolak, dan pesannya menyebut nut. Stok tidak berubah. | OK (Claude, PC kantor, 2026-12-31): stok tidak bergerak |
| 263 | Isi hanya NG reject → **Simpan hasil**. | Tersimpan tanpa nut. | OK (Claude, PC kantor, 2026-12-31): `PRD-P1-2026-0007` |
| 264 | **Selesai**, ambil nut, **Mulai** lagi, isi sisanya dan good → **Simpan hasil**. | Tersimpan; nut berkurang dan lotnya ada di Lacak Mundur. | OK (Claude, PC kantor, 2026-12-31): 16 nut untuk 8 pcs |
| 265 | Tutup satu WO, lalu buka daftar Work Order dan saring **Status** = *Ditutup*. | WO itu tampil dengan status *Ditutup*. | OK (Claude, PC kantor, 2026-12-31), juga dengan `WO-P1-2026-0005` |
| 266 | Buka Produksi pada hari WO itu. | Barisnya bertanda *WO ditutup*; tidak ada tombol Ambil material atau Mulai. WO yang dibatalkan bertanda *WO dibatalkan*. | OK (Claude, PC kantor, 2026-12-31). Yang dibatalkan: tes otomatis saja |

#### Hasil Tanpa WO untuk part dengan beberapa proses (D-177, V-5)

| # | Langkah | Yang diharapkan | Hasil |
|---|---|---|---|
| 267 | `opr`: Hasil Tanpa WO → Laporkan hasil tanpa WO → pilih line proses pertama dari part yang dikerjakan di dua line → buka daftar Part. | Part itu tampil tetapi tidak bisa dipilih; tertulis line-nya dan bahwa PPC harus membuat work order. Sama di line proses kedua. | |
| 268 | Pilih part dengan beberapa proses di satu line, isi hasil dan bahannya, jangan centang **Semua proses sudah selesai** → **Laporkan hasil**. | Belum terkirim; diminta mencentangnya, dengan nama prosesnya. | |
| 269 | Centang → **Laporkan hasil**. Lalu `ppc` atau `prl` lain membuka laporannya. | Terkirim. Baris **Proses** menyebut proses yang dinyatakan selesai oleh pelapor. | |
| 270 | Laporkan part satu proses dan pasangan RH/LH. | Tidak ada pernyataan yang diminta; berjalan seperti sebelumnya. | |
