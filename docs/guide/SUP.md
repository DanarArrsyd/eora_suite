# Supervisor (SUP)

Akun pemilik / kepala operasional. Melihat semua menu yang sudah jalan dan bisa menginput apa saja: planning, produksi, gudang, kualitas, dan user. **Satu-satunya pengubah master data** (D-128): item, satuan, customer, part customer, supplier, gudang/lokasi, work center, mesin, dies, process type, routing, BOM, conversion data, dan import Excel.

## Menu Anda

**Daily Work → Part Stock** (Kerja Harian → Stok Part)

- **Part Stock** (Stok Part) — Satu baris per part: spec bahan, bahan baku, di produksi, tunggu QC, repair dan FG, dengan kanban hari ini dan sisanya. Cari dengan nama, no. part, ID atau bahan.

**Daily Work → Kanban** (Kerja Harian → Kanban)

- **Kanban** — Tabel kanban customer per part per tanggal: isi, revisi, atau tempel dari Excel.

**Daily Work → SPK** (Kerja Harian → SPK)

- **SPK Line** — SPK per line per hari dari WO yang sudah rilis: mesin, qty, prioritas, shift, beban jam per mesin; rilis ke produksi.

**Daily Work → Incoming Material** (Kerja Harian → Material Masuk)

- **Incoming Material** (Material Masuk) — Kedatangan yang ditunggu, bahan yang menunggu diloloskan, dan penerimaan terakhir, dalam satu layar.

**Daily Work → Production** (Kerja Harian → Produksi)

- **Production** (Produksi) — Baris SPK hari itu: ambil material, mulai, isi hasil.

**Daily Work → QC** (Kerja Harian → QC)

- **Pending QC Queue** (Antrean QC) — Hasil produksi yang menunggu keputusan QC.
- **Dispositions** (Keputusan QC) — Keputusan QC (release, hold, rework, reject) dan release di luar kebijakan.

**Daily Work → Repair** (Kerja Harian → Repair)

- **Rework Orders** (Rework Order) — Order repair barang NG rework: buat, posting hasil Good / Rejected, batalkan sisanya.

**Daily Work → Ship** (Kerja Harian → Kirim)

- **Ship** (Kirim) — Kirim kanban yang jatuh tempo sekali posting: pilih customer, cek qty dan lot, isi kendaraan.

**Advanced → Demand** (Lanjutan → Permintaan)

- **Sales Orders** (Sales Order) — Sales Order dari PO customer beserta jadwal kirimnya; revisi jadwal kirim.
- **Forecast** — Perkiraan kebutuhan per part customer per minggu; versi aktif dipakai MPS.

**Advanced → PPIC / Planning** (Lanjutan → PPIC / Perencanaan)

- **Master Production Schedule** (Jadwal Induk Produksi (MPS)) — Rencana produksi per minggu (12 minggu); dihitung, disubmit, disetujui.
- **MRP Results** (Hasil MRP) — Hasil MRP: planned work order dan daftar kekurangan bahan; rilis planned order ke WO.
- **Work Orders** (Work Order) — Work order: Draft, minta rilis, rilis (orang kedua), tutup.
- **WO Close Exceptions** (Pengecualian Tutup WO) — Sisa bahan di produksi yang dibuang ke scrap agar WO bisa ditutup.
- **Daily Recovery Planner** (Rencana Recovery Harian) — Rencana produksi harian untuk mengejar jadwal kirim.

**Advanced → Materials** (Lanjutan → Bahan)

- **Inbound Schedule** (Jadwal Kedatangan) — Jadwal kedatangan bahan dari supplier.
- **RM Receipts** (Penerimaan Bahan Baku) — Penerimaan bahan baku dari supplier.
- **Incoming Release** (Pelolosan Bahan Masuk) — Pelepasan bahan yang menunggu inspeksi masuk.
- **Material Issue** (Pengeluaran Bahan) — Pengeluaran bahan ke work center untuk WO yang sudah dirilis.
- **Material Return** (Pengembalian Bahan) — Pengembalian sisa bahan dari produksi ke gudang.
- **Return to Sender** (Retur ke Pengirim) — Bahan cacat dikembalikan ke supplier atau customer pemiliknya, disetujui orang kedua.
- **Material Lots** (Lot Bahan) — Lot bahan per lokasi dan status; split lot (sisa / potongan).

**Advanced → Production** (Lanjutan → Produksi)

- **Production Runs** (Run Produksi) — Membuka, mencatat, dan menutup run produksi per WO dan work center.
- **Production Postings** (Posting Produksi) — Riwayat posting produksi (konsumsi, hasil, scrap).
- **SPK Line** — SPK per line per hari yang dirilis PPIC: WO, proses, mesin, qty, prioritas, dan beban jam per mesin.
- **Unplanned Output** (Hasil Tanpa WO) — Hasil produksi tanpa work order dan pemeriksaannya.
- **Count Differences** (Selisih Hitung) — Selisih hitung barang antar proses per tanggal, dan alasannya.

**Advanced → Quality** (Lanjutan → Kualitas)

- **FG Back to Repair** (Tarik FG ke Repair) — Penarikan barang jadi yang rusak dari gudang FG ke area repair.

**Advanced → Warehouse** (Lanjutan → Gudang)

- **FG Receipt** (Penerimaan FG) — Penerimaan barang jadi (sudah QC release) ke rak FG.

**Advanced → Inventory** (Lanjutan → Persediaan)

- **Stock Overview** (Ringkasan Stok) — Stok per lokasi, lot, dan status.
- **Material at Production** (Bahan di Produksi) — Bahan yang ada di work center dan belum dipakai / dikembalikan.
- **Movement Ledger** (Ledger Pergerakan) — Semua pergerakan stok, terbaru di atas.
- **Adjustments** (Koreksi Stok) — Koreksi stok dengan alasan, disetujui orang kedua.
- **Reversals** (Reversal) — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.
- **Period Close** (Tutup Periode) — Tutup / buka kembali periode stok bulanan.
- **Opening Balance** (Saldo Awal) — Stok awal saat go-live, disetujui orang kedua.

**Advanced → Delivery** (Lanjutan → Pengiriman)

- **Allocation & Pick** (Alokasi & Pick) — Alokasi FG ke jadwal kirim dan pick ke staging.
- **Shipments** (Surat Jalan) — Pengiriman barang yang sudah di staging ke customer.
- **Customer Returns** (Retur Customer) — Barang yang dikembalikan customer dan kewajiban gantinya.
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
- **Customers** (Customer) — Data customer. **Company material may top up**: Yes bila bahan perusahaan boleh menambal kekurangan bahan yang biasanya dikirim customer itu (D-141).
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
- **Reconciliation Settings** (Pengaturan Rekonsiliasi) — Toleransi selisih dan ketelitian timbangan.

**Administration** (Administrasi)

- **Company** (Perusahaan) — Data perusahaan.
- **Users** (User) — Undang user dan beri role.
- **Roles & Permissions** (Role & Izin) — Role dan siapa yang memegangnya.
- **Single-Operator Mode** (Mode Operator Tunggal) — Saklar mode operator tunggal (D-167): Supervisor menyetujui buatannya sendiri selama menyala.
- **Self-Approvals** (Persetujuan Sendiri) — Daftar keputusan Supervisor atas buatannya sendiri selama mode operator tunggal, untuk ditinjau.

## Langkah kerja

1. Master data: tambah / ubah / nonaktifkan item, customer, supplier, dan master lain di menu Master Data, atau lewat **Import** template Excel (urutan: Units → Customers → Items → Material specs → Unit conversions → Customer parts → Process types → Routings → BOMs).
2. Routing, BOM, dan conversion data yang Anda siapkan → **Submit** → disetujui **CSA** (atau oleh Anda sendiri selama **mode operator tunggal** menyala, lihat *Mode operator tunggal* di bawah).
   - Di operasi routing untuk item dengan satuan dasar PCS, isi **Standard Good Output (pcs/h)** dengan jumlah pcs good per jam mesin berjalan. Isi **Setup time (min)** terpisah. Di template Excel Routings, isi salah satu antara **Standard Good Output (pcs/h)** dan **Cycle seconds**. Buat revisi routing untuk memperbarui standar yang sudah berlaku.
   - Part RH/LH yang dibuat bersama dalam satu proses (D-164): buat routing dan BOM di **satu** part saja, lalu di versi routing pilih **Second output** dan **Pieces of each part per cycle** (per lembar, atau per stroke untuk coil). Kedua part harus lot-controlled, satuan PCS, dan sama-sama semi-finished atau sama-sama finished. **Standard Good Output** menghitung kedua part. Untuk coil, BOM berisi **KG per stroke**.
   - Masih ada proses per sisi sesudahnya? Yang dipasangkan adalah item tahapnya (mis. `AMI009-PRG` dan `AMI010-PRG`), dan BOM tiap part finished memakai item tahapnya sendiri. Di template **Items**, isi **Semi-finished stage** (mis. `PRG`) di baris part untuk sekalian membuat item itu.
   - Menambah, melepas, atau mengubah pasangan dilakukan lewat versi routing baru; WO yang sudah rilis tetap memakai versi lamanya.
   - Part dengan beberapa proses (D-173): isi **Step key** yang berbeda di tiap proses (mis. `BLANK`, `BEND`). Kode itu menamai barang setengah jadinya: `<kode part>-BLANK`, dibuat otomatis saat routing disetujui.
   - **Reports quantity** (Count point di Excel) = No untuk proses yang langsung lanjut di line yang sama dan tidak perlu dihitung sendiri. Hasilnya dicatat di proses berikutnya, yang harus ada di work center yang sama. Proses terakhir selalu Yes.
   - Yang masih salah tampil di **Fix before submitting** pada draft routing.
   - Bahan yang dipakai di proses kedua atau sesudahnya (mis. nut) ditentukan lewat BOM-routing map.
3. Kerjakan tugas role mana pun dari menu yang sesuai (lihat panduan role terkait).
4. Setujui pekerjaan orang lain: MPS, rilis WO, koreksi stok, reversal, tutup buku, routing / BOM, conversion data. Banyak sekaligus: centang atau **Select all** di daftar BOMs, Routings, Net weights dan Work Orders (lihat *Banyak sekaligus* di [Panduan Pengguna](README.md)).
5. Kelola user: Administration → Users → undang, lalu beri role.
6. Administration → Users → buka user → **Reset two-step sign-in** bila HP dan recovery code-nya hilang. Pastikan dulu orangnya sendiri yang meminta. Semua sesinya berakhir dan ia mendaftarkan HP baru saat login. Akun Anda sendiri direset administrator lain.
7. Pesan **Two-step sign-in locked** tentang user lain → hubungi orangnya. Bila bukan ia yang mengisi kode, minta ia mengganti password lewat **Forgot your password?** di halaman login, atau **Suspend** dulu di Administration → Users.

## Persetujuan

- Retur ke pengirim dan pembatalan kewajiban ganti yang Anda ajukan tetap harus disetujui orang lain, kecuali selama mode operator tunggal menyala.
- Biasanya Anda **tidak bisa** menyetujui atau merilis pekerjaan yang Anda buat sendiri (routing / BOM / conversion data yang Anda siapkan, MPS yang Anda hitung, WO yang Anda minta rilis, koreksi yang Anda ajukan). Penyetujunya **CSA**. Pengecualiannya mode operator tunggal di bawah.
- Data master tidak dihapus permanen: item, customer, supplier **dinonaktifkan**; routing, BOM, conversion data diganti **versi baru**; draft yang belum dipakai bisa dibatalkan.

## Mode operator tunggal (D-167)

Untuk masa ketika hanya Anda yang memakai EORA: Anda menyetujui, merilis dan memposting buatan sendiri tanpa ganti akun.

1. Administration → **Single-Operator Mode** → isi **Reason** → **Switch on** → isi kode dari aplikasi authenticator. Hanya Supervisor dengan cakupan seluruh perusahaan yang bisa. Administrator, Supervisor lain dan CSA mendapat notifikasi.
2. Selama menyala:
   - Routing, BOM, map, conversion data dan net weight: tombol **Submit and approve** / **Submit and validate** di panel Approval.
   - Work order: **Ask and release**, atau **Release** pada permintaan Anda sendiri.
   - MPS, adjustment, reversal, saldo awal, tutup/buka bulan, keputusan QC atas hasil yang Anda laporkan, case rekonsiliasi, retur: tombol **Approve** biasa sekarang menerima pekerjaan Anda sendiri.
   - Setiap keputusan atas buatan sendiri dicatat **self-approved** dan tampil di Administration → **Self-Approvals**.
3. Tidak berubah: role lain tetap butuh orang kedua; tidak ada yang bisa mengubah role-nya sendiri; cek data (BOM lengkap, stok cukup, bulan tertutup) tetap berlaku.
4. Bila halaman menampilkan **Someone else can check your work now**, sudah ada Supervisor atau CSA lain. Matikan: Administration → Single-Operator Mode → **Reason** → **Switch off**. Setelah mati, semua persetujuan kembali ke orang kedua.

## Release QC langsung masuk FG (D-171)

Master Data → Plants → pilih plant → **Parts released by QC** = *Go straight into FG stock*. Sejak itu part jadi yang lolos QC langsung menjadi stok FG di lokasi FG aktif pertama menurut kode. Yang sudah lolos sebelumnya tetap diterima lewat FG Receipt. Pastikan plant punya lokasi FG aktif; tanpa itu keputusan release ditolak.

Kembali ke [Panduan Pengguna](README.md).
