# Company Super Admin / Approver (CSA)

Penyetuju utama dan admin perusahaan: menyetujui pekerjaan sensitif dan mengelola master data serta user.

## Menu Anda

**Daily Work → Part Stock** (Kerja Harian → Stok Part)

- **Part Stock** (Stok Part) — Satu baris per part: spec bahan, bahan baku, di produksi, tunggu QC, repair dan FG, dengan kanban hari ini dan sisanya. Cari dengan nama, no. part, ID atau bahan.

**Daily Work → Kanban** (Kerja Harian → Kanban)

- **Kanban** — Tabel kanban customer per part per tanggal, dengan yang sudah terkirim dan sisanya (hanya lihat; diisi Delivery).

**Daily Work → SPK** (Kerja Harian → SPK)

- **SPK Line** — SPK per line per hari: WO, proses, mesin, qty dan prioritas (hanya lihat).

**Daily Work → Incoming Material** (Kerja Harian → Material Masuk)

- **Incoming Material** (Material Masuk) — Kedatangan yang ditunggu, bahan yang menunggu diloloskan, dan penerimaan terakhir, dalam satu layar.

**Daily Work → Production** (Kerja Harian → Produksi)

- **Production** (Produksi) — Baris SPK hari itu: ambil material, mulai, isi hasil.

**Daily Work → QC** (Kerja Harian → QC)

- **Pending QC Queue** (Antrean QC) — Hasil produksi yang menunggu keputusan QC.
- **Dispositions** (Keputusan QC) — Keputusan QC (release, hold, rework, reject) dan release di luar kebijakan.

**Daily Work → Repair** (Kerja Harian → Repair)

- **Rework Orders** (Rework Order) — Order repair dan hasilnya (hanya lihat).

**Daily Work → Ship** (Kerja Harian → Kirim)

- **Ship** (Kirim) — Kanban yang jatuh tempo per customer dengan FG yang siap (hanya lihat).

**Advanced → Demand** (Lanjutan → Permintaan)

- **Sales Orders** (Sales Order) — Sales Order dari PO customer beserta jadwal kirimnya; revisi jadwal kirim.
- **Forecast** — Perkiraan kebutuhan per part customer per minggu; versi aktif dipakai MPS.

**Advanced → PPIC / Planning** (Lanjutan → PPIC / Perencanaan)

- **Master Production Schedule** (Jadwal Induk Produksi (MPS)) — Rencana produksi per minggu (12 minggu); dihitung, disubmit, disetujui.
- **MRP Results** (Hasil MRP) — Hasil MRP: planned work order dan daftar kekurangan bahan; rilis planned order ke WO.
- **Work Orders** (Work Order) — Work order: Draft, minta rilis, rilis (orang kedua), tutup.
- **WO Close Exceptions** (Pengecualian Tutup WO) — Sisa bahan di produksi yang dibuang ke scrap agar WO bisa ditutup.
- **Daily Recovery Planner** (Rencana Recovery Harian) — Rencana produksi harian untuk mengejar jadwal kirim (hanya lihat).

**Advanced → Materials** (Lanjutan → Bahan)

- **Inbound Schedule** (Jadwal Kedatangan) — Jadwal kedatangan bahan dari supplier.
- **RM Receipts** (Penerimaan Bahan Baku) — Penerimaan bahan baku dari supplier.
- **Material Issue** (Pengeluaran Bahan) — Pengeluaran bahan ke work center untuk WO yang sudah dirilis.
- **Material Return** (Pengembalian Bahan) — Pengembalian sisa bahan dari produksi ke gudang.
- **Material Lots** (Lot Bahan) — Lot bahan per lokasi dan status; split lot (sisa / potongan).

**Advanced → Production** (Lanjutan → Produksi)

- **Production Runs** (Run Produksi) — Membuka, mencatat, dan menutup run produksi per WO dan work center.
- **Production Postings** (Posting Produksi) — Riwayat posting produksi (konsumsi, hasil, scrap).
- **Unplanned Output** (Hasil Tanpa WO) — Laporan hasil produksi tanpa work order dan pemeriksaannya (hanya lihat).

**Advanced → Quality** (Lanjutan → Kualitas)

- **FG Back to Repair** (Tarik FG ke Repair) — Penarikan barang jadi yang rusak ke area repair (hanya lihat).

**Advanced → Warehouse** (Lanjutan → Gudang)

- **FG Receipt** (Penerimaan FG) — Penerimaan barang jadi (sudah QC release) ke rak FG.

**Advanced → Inventory** (Lanjutan → Persediaan)

- **Stock Overview** (Ringkasan Stok) — Stok per lokasi, lot, dan status.
- **Material at Production** (Bahan di Produksi) — Bahan yang ada di work center dan belum dipakai / dikembalikan.
- **Movement Ledger** (Ledger Pergerakan) — Semua pergerakan stok, terbaru di atas.
- **Adjustments** (Koreksi Stok) — Koreksi stok dengan alasan, disetujui orang kedua.
- **Opening Balance** (Saldo Awal) — Stok awal saat go-live; Anda menyetujui atau menolak.
- **Reversals** (Reversal) — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.
- **Period Close** (Tutup Periode) — Tutup / buka kembali periode stok bulanan.

**Advanced → Delivery** (Lanjutan → Pengiriman)

- **Allocation & Pick** (Alokasi & Pick) — Alokasi FG ke jadwal kirim dan pick ke staging.
- **Shipments** (Surat Jalan) — Pengiriman barang yang sudah di staging ke customer.
- **Customer Returns** (Retur Customer) — Barang yang dikembalikan customer; Anda memutuskan pembatalan kewajiban ganti.
- **Customer Findings** (Temuan Customer) — Laporan temuan customer per part, bulan, dan alasan (bisa diekspor).

**Advanced → Traceability** (Lanjutan → Ketertelusuran)

- **Backward Trace** (Lacak Mundur) — Telusur mundur: lot / pengiriman → bahan asal.
- **Forward Trace** (Lacak Maju) — Telusur maju: lot bahan → produk dan pengiriman.
- **Reconciliation Cases** (Kasus Rekonsiliasi) — Kasus selisih bahan dan hasil: penjelasan, bukti, dan keputusannya.

**Master Data**

- **Plants & Warehouses** (Plant & Gudang) — Plant, gudang, dan lokasi.
- **Work Centers** (Work Center) — Lini / cell produksi, mesin, dies.
- **Items** (Item) — Part dan material.
- **Units & Conversions** (Satuan & Konversi) — Satuan dan konversi satuan per item.
- **Customers** (Customer) — Data customer.
- **Customer Part Mapping** (Pemetaan Part Customer) — Nomor part customer → item internal.
- **Suppliers** (Supplier) — Data supplier.
- **Process Types** (Jenis Proses) — Jenis proses operasi (blanking, bending, inspeksi, …).
- **Routings** (Routing) — Urutan operasi per item dan plant (berversi, disetujui orang kedua).
- **BOMs** (BOM) — Kebutuhan bahan per pcs (berversi, disetujui orang kedua).
- **Conversion Data** (Data Konversi) — Berat per pcs dan konversi coil / sheet → pcs (berversi).
- **Planning Parameters** (Parameter Perencanaan) — Lead time dan safety stock per item dan plant.
- **Import** — Impor master data dari template Excel.
- **Exports** (Export) — File Excel hasil ekspor Anda (24 jam).
- **Calendars** (Kalender) — Jam shift dan hari kerja plant.

**Administration** (Administrasi)

- **Company** (Perusahaan) — Data perusahaan.
- **Users** (User) — Undang user dan beri role.
- **Roles & Permissions** (Role & Izin) — Role dan siapa yang memegangnya.
- **Single-Operator Mode** (Mode Operator Tunggal) — Lihat apakah Supervisor sedang boleh menyetujui buatannya sendiri (D-167); hanya Supervisor yang mengubahnya.
- **Self-Approvals** (Persetujuan Sendiri) — Daftar keputusan Supervisor atas buatannya sendiri selama mode operator tunggal, untuk ditinjau.

## Langkah kerja

1. Advanced → PPIC / Planning → Master Production Schedule → buka MPS **Submitted** → periksa → **Approve** atau **Return** dengan alasan.
2. Advanced → PPIC / Planning → Work Orders → WO **Waiting for release** → **Release** (BOM dan routing disalin) atau **Return**.
3. Advanced → Inventory → Adjustments / Opening Balance / Reversals / Period Close → setujui permintaan yang menunggu.
4. Master Data → Routings / BOMs / Conversion Data → setujui versi yang disubmit Supervisor.
5. Advanced → Delivery → Customer Returns → buka retur yang pembatalannya diminta → **Cancel obligation** atau **Refuse cancellation** dengan alasan.
6. Administration → Users → buka user → **Reset two-step sign-in** bila HP dan recovery code-nya hilang. Pastikan dulu orangnya sendiri yang meminta. Semua sesinya berakhir dan ia mendaftarkan HP baru saat login. Akun Anda sendiri direset administrator lain.
7. Pesan **Two-step sign-in locked** tentang user lain → hubungi orangnya. Bila bukan ia yang mengisi kode, minta ia mengganti password lewat **Forgot your password?** di halaman login, atau **Suspend** dulu di Administration → Users.
8. Master Data → **Calendars** → atur jam shift dan hari kerja plant (D-142, lihat panduan PPC bagian *Calendars*). Ini pengecualian dari aturan di bawah: CSA dan PPC sama-sama boleh mengubah kalender.

Master data diubah oleh **Supervisor** (D-128); CSA menyetujui, tidak menginput master.

## Persetujuan

- Tidak bisa menyetujui yang Anda buat sendiri.

Kembali ke [Panduan Pengguna](README.md).

## Reconciliation Settings (M5 langkah 9a)

- **Master Data → Reconciliation Settings**: toleransi default tenant (GYV pcs **dan** %, UMV kg **dan** %; kosong keduanya = default strict: setiap pcs / material di atas batas timbangan membuka case) dan **resolusi timbangan** (kg) untuk batas UMV.

## Reconciliation Cases (M5 langkah 9b)

- Case *Waiting for decision*: baca penjelasan, lalu **Close case** atau **Send back** dengan alasan. Anda tidak bisa memutuskan case yang Anda jelaskan sendiri. Case variance/over-report baru bisa ditutup bila hasil WO sudah *Final*, kecuali penyelesaiannya *Approved exception*.
