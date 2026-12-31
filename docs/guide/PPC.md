# PPIC Planner (PPC)

Merencanakan produksi dari order dan forecast yang dicatat Delivery: MPS, MRP, dan work order.

## Menu Anda

**Daily Work → Part Stock** (Kerja Harian → Stok Part)

- **Part Stock** (Stok Part) — Satu baris per part: spec bahan, bahan baku, di produksi, tunggu QC, repair dan FG, dengan kanban hari ini dan sisanya. Cari dengan nama, no. part, ID atau bahan.

**Daily Work → Kanban** (Kerja Harian → Kanban)

- **Kanban** — Tabel kanban customer per part per tanggal, dengan yang sudah terkirim dan sisanya (hanya lihat; diisi Delivery).

**Daily Work → SPK** (Kerja Harian → SPK)

- **SPK Line** — SPK per line per hari dari WO yang sudah rilis: mesin, qty, prioritas, shift, beban jam per mesin; rilis ke produksi.

**Daily Work → Incoming Material** (Kerja Harian → Material Masuk)

- **Incoming Material** (Material Masuk) — Kedatangan yang ditunggu, bahan yang menunggu diloloskan, dan penerimaan terakhir, dalam satu layar.

**Daily Work → QC** (Kerja Harian → QC)

- **Pending QC Queue** (Antrean QC) — Barang hasil produksi yang masih menunggu QC (hanya lihat). Belum dihitung sebagai stok tersedia.

**Advanced → Demand** (Lanjutan → Permintaan)

- **Sales Orders** (Sales Order) — Order customer dan jadwal kirimnya (hanya lihat; dicatat Delivery).
- **Forecast** — Forecast per part customer per minggu (hanya lihat; diaktifkan Delivery).

**Advanced → PPIC / Planning** (Lanjutan → PPIC / Perencanaan)

- **Master Production Schedule** (Jadwal Induk Produksi (MPS)) — Rencana produksi per minggu (12 minggu); dihitung, disubmit, disetujui.
- **MRP Results** (Hasil MRP) — Hasil MRP: planned work order dan daftar kekurangan bahan; rilis planned order ke WO.
- **Work Orders** (Work Order) — Work order: Draft, minta rilis, rilis (orang kedua), tutup.
- **WO Close Exceptions** (Pengecualian Tutup WO) — Sisa bahan di produksi yang dibuang ke scrap agar WO bisa ditutup.

**Advanced → Materials** (Lanjutan → Bahan)

- **Inbound Schedule** (Jadwal Kedatangan) — Jadwal kedatangan bahan dari supplier.

**Advanced → Production** (Lanjutan → Produksi)

- **Unplanned Output** (Hasil Tanpa WO) — Hasil produksi tanpa work order yang menunggu pemeriksaan Anda.

**Advanced → Inventory** (Lanjutan → Persediaan)

- **Stock Overview** (Ringkasan Stok) — Stok per lokasi, lot, dan status.
- **Reversals** (Reversal) — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.

**Advanced → Delivery** (Lanjutan → Pengiriman)

- **Customer Returns** (Retur Customer) — Barang yang dikembalikan customer dan tanggal gantinya.
- **Customer Findings** (Temuan Customer) — Laporan temuan customer per part, bulan, dan alasan (bisa diekspor).

**Advanced → Traceability** (Lanjutan → Ketertelusuran)

- **Reconciliation Cases** (Kasus Rekonsiliasi) — Kasus selisih bahan dan hasil: penjelasan, bukti, dan keputusannya.

**Master Data**

- **Planning Parameters** (Parameter Perencanaan) — Lead time dan safety stock per item dan plant.
- **Calendars** (Kalender) — Jam shift dan hari kerja plant.

Item, customer, routing, BOM, dan master lain diubah oleh **Supervisor** (D-128). Bila ada part, BOM, atau routing baru / berubah, sampaikan ke Supervisor.

## Langkah kerja

1. Daily Work → **Kanban**, dan Advanced → Demand → Forecast → periksa kanban dan forecast Active yang dicatat Delivery.
2. Daily Work → QC → Pending QC Queue → lihat barang yang masih di QC sebelum menambah produksi.
3. Master Data → Planning Parameters → lead time dan safety stock per item.
4. Advanced → PPIC / Planning → Master Production Schedule → **Calculate MPS** → periksa planned order (boleh **Adjust** dengan alasan) → **Submit for approval**.
   - Di **Capacity load**, operasi dengan **Standard Good Output** memakai target good dibagi rate per jam, lalu ditambah setup. Contoh 1.200 good pcs pada 600 pcs/jam dengan setup 15 menit membebani work center selama 2,25 jam.
   - MPS menghitung per pemilik (D-156): FG milik customer hanya menutup kebutuhan customer itu; stok Company dipakai bersama (tanggal kirim paling awal dulu). Safety stock hanya dari stok Company. Bila ada stok, WO atau Pending QC milik customer, item menampilkan tabel **Stock per owner**.
5. Setelah MPS Approved: **Run MRP** → Advanced → PPIC / Planning → MRP Results → lihat kekurangan bahan → centang planned order → **Release to WO**.
   - MRP menghitung per pemilik (D-157). Planned WO dipecah per customer **hanya** bila customer itu mengirim bahan untuk item tersebut (kolom **Customer**); sisanya satu order **Company**.
   - **Material shortages**: **Customer to supply** = bahan customer kurang dan customer tidak ditandai *Company material may top up* (diatur Supervisor di Master Data → Customers); **Company to buy** = dibeli perusahaan.
   - **Release to WO** mengisi **Production customer** WO dari planned order; WO Semi-Finished ikut customer induknya. Bila customer sudah nonaktif, rilis ditolak.
   - Barang pengganti retur customer yang belum dikirim muncul sebagai kebutuhan sendiri di MPS (**Replacement of a return**, nomor `CRT-…`) dan di Daily Recovery, tidak dobel dengan jadwal kirim.
6. Advanced → PPIC / Planning → Work Orders → buka WO Draft → periksa → **Ask for release**. Untuk WO di luar plan: **New work order** dengan alasan.
   - Isi **Production customer** bila WO memakai bahan milik customer. Bahan customer hanya bisa dipakai untuk WO customer itu. Bila WO untuk delivery, customer-nya harus sama.
   - Part dengan beberapa proses (D-173): setelah rilis, halaman WO punya tabel **Processes** (Proses): rencana, good, NG, yang diambil dari sisa, dan yang menunggu di line. Sisa di rak dipakai dulu, jadi proses awal bisa direncanakan lebih sedikit dari qty WO.
   - Proses yang memakai sheet direncanakan dalam lembar utuh (D-174). Bila proses terakhir atau satu-satunya yang memakai sheet, qty WO ikut dibulatkan: butuh 800 dengan 13 pcs per lembar menjadi 806 (62 lembar), dan halaman WO menuliskannya.
   - **Close work order** baru bisa setelah tidak ada sisa di line. Minta produksi mengembalikannya ke gudang.
7. Advanced → Production → **Unplanned Output** → periksa hasil produksi tanpa work order (notifikasi di lonceng, atau **Review overdue** di Control Tower bila lewat 2 hari kerja): cocokkan pcs, bahan, alasan, dan **Processes** bila ada pernyataan pelapor bahwa semua proses sudah selesai → **Accept** (WO-nya ditutup) atau **Correction needed** dengan catatan. Part yang dikerjakan di beberapa line tidak bisa dilaporkan tanpa work order: buatkan WO-nya bila produksi memintanya. Setelah koreksinya diposting, tutup WO itu di Work Orders. WO ini tidak dihitung sebagai rencana di MPS dan MRP.

## Persetujuan

- MPS dan rilis WO disetujui CSA.

Kembali ke [Panduan Pengguna](README.md).

## Daily Recovery Planner (D-134)

1. Buka **Advanced → PPIC / Planning → Daily Recovery Planner**, pilih tanggal target di kiri toolbar.
2. Tiap baris: kebutuhan kirim customer per part (**Demand to target**) dan **Next step** (mis. Plan needed, Waiting for QC, Material short). Kolom **Supply covering the demand** berisi **FG stock** dan **Pending QC** (Before Check); **QC released** dan **Remaining WO** bisa ditampilkan lewat tombol kolom. Kolom **Work order plan** berisi **Net need** dan **Proposed**; **Material capacity** dan **Planned** juga lewat tombol kolom. Klik nama part (atau **Review**) untuk melihat lot, WO sumber dan hasil produksi hari ini.
   - Filter **Next step** untuk melihat yang perlu dikerjakan saja, misalnya *Plan needed*. Klik judul kolom untuk mengurutkan.
3. Isi **Minimum work order (pcs)** (default 500), **Pcs per material batch**, **Buffer (pcs)** dan **Shift I–III plan (pcs)**. Tulis **Reason**, lalu **Save shift plan**.
4. **Create draft work order** (SPK) dari rencana yang sudah disimpan. Lanjutkan alur WO biasa: **Ask for release**.

Catatan:
- Pending QC (Before Check) hanya dihitung untuk planning produksi, tidak bisa dikirim.
- Stok yang dipakai bersama dialokasikan sekali ke semua customer sebelum filter.
- Bila stok, QC, demand atau parameter berubah, muncul **Position changed since the plan was saved**: periksa dan simpan ulang dulu.
- Menekan ulang **Create draft work order** membuka WO yang sama. Rencana tambahan setelah WO dibuat menjadi revisi baru; revisi lama tetap tersimpan.
- Tanpa BOM yang berlaku atau konversi batch, **Material capacity** tidak terhitung.
- Stok milik customer dihitung per pemilik (D-141): stok dan bahan milik customer hanya menutup part customer itu sendiri dan dipakai lebih dulu; stok perusahaan dipakai bersama, sekali, mulai due date paling awal. Di **Lots and positions** tiap lot tertulis **Owner <kode customer>** atau **Company stock**. Safety stock hanya dijaga dari stok perusahaan.
- Bahan yang biasa dikirim customer tidak ditambal bahan perusahaan, kecuali customer itu ditandai **Company material may top up** = Yes (Master Data → Customers, diubah Supervisor).

## SPK Line (D-138)

1. Buka **Daily Work → SPK → SPK Line** → **New SPK**: pilih **Line** dan **Production date** (hari ini atau sesudahnya). Satu line hanya punya satu SPK per hari. **Factory reference** boleh diisi nomor di form kertas.
2. Di draft: **Add line** → pilih **Work order operation** (hanya WO yang sudah rilis / in progress dengan proses di line ini), **Machine** di line itu, **Shift** (boleh kosong), **Planned qty**, **Priority**. **Setup (min)** diambil dari routing; **QC sample (min)** default 5. Klik **Save SPK**.
   - **Planned qty** terisi dengan yang masih harus dibuat proses itu, setelah dikurangi SPK lain. Bila di bawahnya tertulis **Counted at**, hasil proses itu dicatat di proses yang disebut; barisnya tetap ada untuk beban mesin.
3. Panel **Machine load** menghitung jam per mesin: qty ÷ SPH + setup/60 + QC sample/60, dibandingkan jam per shift line (Work Center → hours per shift). Lewat kapasitas ditandai merah, tapi tetap boleh disimpan. Tanpa SPH tertulis *Not calculable*.
4. **Release to production**: nomor `SPK-{kode perusahaan}-{DDMMYY}-{urut}` diberikan saat rilis, dan tim produksi menerima notifikasi.
5. Perlu ubah setelah rilis? **Revise** + alasan → draft revisi baru dengan baris yang sama; SPK lama tetap berlaku sampai revisi dirilis, lalu jadi *Superseded* dan nomornya tetap sama. **Close SPK** bila rencana hari itu selesai.

### Part RH/LH yang dibuat bersama (D-164)

Bila satu proses membuat dua part sekaligus, rencananya juga satu:

- **MPS**: kebutuhan tiap part dihitung sendiri, tapi planned order hanya ada di part utama (*of each: … and …*). Saat **Adjust**, isi kelipatan pcs per cycle (lembar atau stroke).
- **Daily Recovery**: buat WO dari part mana pun; hasilnya satu WO part utama untuk kebutuhan yang lebih besar.
- **SPK**: satu baris dengan dua part. RH dan LH ditulis bertumpuk, masing-masing dengan **Planned** dan **Made** sendiri (di PDF dan Excel: baris terpisah). Jam mesin dihitung sekali, dan **Remaining** mengikuti part yang lebih banyak.
- MRP menolak dengan *Paired routing changed*? Routing pasangan berubah setelah MPS dihitung: hitung dan setujui MPS lagi.

### Generate SPK (D-139)

1. **Daily Work → SPK → SPK Line → New SPK → Generate SPK**: pilih **Production date** lalu **Generate SPK** → **Generate**.
2. Sistem mengambil kekurangan dari **Daily Recovery** tanggal itu (part finished goods), dengan buffer = nilai terbesar antara buffer Daily Recovery dan **safety stock** di Plan Parameters. Kalau rencana shift Daily Recovery sudah disimpan, qty itu yang dipakai.
3. Untuk kebutuhan itu sistem membuat **WO dengan reason SPK** dan langsung merilisnya atas nama Anda (tanpa orang kedua, tercatat di audit). Material hanya cukup untuk sebagian? WO dibuat sebesar yang cukup, sisanya muncul di **Material short**.
4. Semua WO finished goods yang sudah rilis dan jatuh tempo sampai tanggal itu dibagi ke **draft SPK per line**: mesin *preferred* dulu, lalu shift lain, lalu mesin alternatif. Proses 20 boleh di hari yang sama setelah proses 10. Part dan proses yang sama di satu mesin hanya kena setup sekali.
   - Tabel **Work orders created** menunjukkan **Needed** (yang dibutuhkan), **Quantity** (qty WO setelah lembar utuh), **Sheets** dan **Leftovers used** (sisa di rak yang dipakai, jadi tidak dibuat lagi).
5. Jam yang tidak muat ditaruh di mesin preferred shift terakhir dan ditampilkan sebagai **Proposed overtime** (mesin, shift, jam, WO, customer); melewati batas OT plant ditandai *over the plant limit*.
6. Buka tiap draft SPK dari link hasil generate, cek dan ubah seperlunya, lalu **Release to production** seperti biasa. Generate ulang di tanggal yang sama hanya menambah yang belum direncanakan.
7. Baris WO hasil generate dihapus dari semua SPK (atau draft-nya dibatalkan)? WO itu otomatis dibatalkan selama belum ada issue material atau production run.

Generate memakai hasil Daily Recovery per pemilik; WO yang dibuat selalu membawa **Production customer** dari baris rencananya, jadi bahan milik customer itu bisa di-issue ke WO tersebut.

SPK tidak memindahkan stok: WO manual tetap dirilis orang kedua seperti biasa, dan hasil produksi dicatat dari baris SPK di layar **Production** (Produksi).

## Calendars (D-142)

**Master Data → Calendars** menyimpan jam shift dan hari kerja per plant. Dipakai MPS (kapasitas), SPK Line dan Generate SPK (jam per shift), serta posting (shift dan tanggal produksi). CSA dan PPC boleh mengubah; role lain hanya melihat.

1. Tab **Shifts** → **New shift version**: isi kode (mis. `STD`), nama, dan **First day**. Versi pertama boleh mulai hari ini; versi berikutnya mulai besok atau sesudahnya.
2. Per shift isi jam **mulai–selesai** dan **break** (menit) tiap hari. Hari yang tidak dicentang = shift tidak jalan hari itu. **Copy Monday to Tue–Thu** menyalin jam Senin. Jam kerja = panjang shift − break; shift yang lewat tengah malam (mis. 22:30–06:30) milik hari ia mulai.
3. Kapasitas line per shift = **yang lebih kecil** antara jam kerja shift dan **hours per shift** work center (kosong = jam kerja shift). Contoh: Sabtu 5 jam walau work center 7 jam.
4. Tab **Working days**: hari kerja Senin–Sabtu. **New version** mengubah **jam mulai hari produksi** mulai tanggal tertentu (posting sebelum jam itu milik tanggal produksi sebelumnya). **Add exception day**: *Holiday* / *Non-working day* (hari kerja jadi libur) atau *Extra working day* (Minggu masuk). Hanya hari ini atau sesudahnya; bisa **Edit** atau hapus.
5. Versi yang sudah berlaku tidak bisa diubah. Mau ganti jam? Buat versi baru dari tanggal berikutnya. Versi yang belum mulai boleh dihapus (**Remove**); hari pengecualiannya ikut terhapus.

## Rekonsiliasi WO (M5 langkah 9a)

- Halaman WO punya kartu **Reconciliation**: T (hasil teoritis) vs pcs dilaporkan, **GYV**, **PvS**, **UMV** dengan status *Provisional* / *Final* / *Not calculable*. Close WO menghitungnya otomatis; tombol **Reconcile now** menghitung ulang (versi baru).
- *Final* hanya setelah WO close, tanpa output Pending QC dan tanpa konsumsi by-difference. Nilai final di luar toleransi membuka case *Variance beyond tolerance*.
- Toleransi per part: **Master Data → Planning Parameters** (GYV pcs + %, UMV kg + %; kosong = default tenant).

