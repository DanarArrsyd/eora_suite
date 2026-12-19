# Supervisor (SUP)

Akun pemilik / kepala operasional. Melihat semua menu yang sudah jalan dan bisa menginput apa saja: planning, produksi, gudang, kualitas, dan user. **Satu-satunya pengubah master data** (D-128): item, satuan, customer, part customer, supplier, gudang/lokasi, work center, mesin, dies, process type, routing, BOM, conversion data, dan import Excel.

## Menu Anda

**Demand**

- **Sales Orders** — Sales Order dari PO customer beserta jadwal kirimnya; revisi jadwal kirim.
- **Forecast** — Perkiraan kebutuhan per part customer per minggu; versi aktif dipakai MPS.

**PPIC / Planning**

- **Master Production Schedule** — Rencana produksi per minggu (12 minggu); dihitung, disubmit, disetujui.
- **MRP Results** — Hasil MRP: planned work order dan daftar kekurangan bahan; rilis planned order ke WO.
- **Work Orders** — Work order: Draft, minta rilis, rilis (orang kedua), tutup.
- **WO Close Exceptions** — Sisa bahan di produksi yang dibuang ke scrap agar WO bisa ditutup.

**Materials**

- **Inbound Schedule** — Jadwal kedatangan bahan dari supplier.
- **RM Receipts** — Penerimaan bahan baku dari supplier.
- **Incoming Release** — Pelepasan bahan yang menunggu inspeksi masuk.
- **Material Issue** — Pengeluaran bahan ke work center untuk WO yang sudah dirilis.
- **Material Return** — Pengembalian sisa bahan dari produksi ke gudang.
- **Return to Sender** — Bahan cacat dikembalikan ke supplier atau customer pemiliknya, disetujui orang kedua.
- **Material Lots** — Lot bahan per lokasi dan status; split lot (sisa / potongan).

**Production**

- **Production Runs** — Membuka, mencatat, dan menutup run produksi per WO dan work center.
- **Production Postings** — Riwayat posting produksi (konsumsi, hasil, scrap).

**Quality**

- **Pending QC Queue** — Hasil produksi yang menunggu keputusan QC.
- **Dispositions** — Keputusan QC (release, hold, rework, reject) dan release di luar kebijakan.

**Inventory**

- **Stock Overview** — Stok per lokasi, lot, dan status.
- **Material at Production** — Bahan yang ada di work center dan belum dipakai / dikembalikan.
- **Movement Ledger** — Semua pergerakan stok, terbaru di atas.
- **Adjustments** — Koreksi stok dengan alasan, disetujui orang kedua.
- **Reversals** — Membatalkan dokumen yang sudah diposting, disetujui orang kedua.
- **Period Close** — Tutup / buka kembali periode stok bulanan.

**Warehouse**

- **FG Receipt** — Penerimaan barang jadi (sudah QC release) ke rak FG.

**Delivery**

- **Allocation & Pick** — Alokasi FG ke jadwal kirim dan pick ke staging.
- **Shipments** — Pengiriman barang yang sudah di staging ke customer.
- **Customer Returns** — Barang yang dikembalikan customer dan kewajiban gantinya.
- **Customer Findings** — Laporan temuan customer per part, bulan, dan alasan (bisa diekspor).

**Traceability**

- **Backward Trace** — Telusur mundur: lot / pengiriman → bahan asal.
- **Forward Trace** — Telusur maju: lot bahan → produk dan pengiriman.

**Master Data**

- **Plants & Warehouses** — Plant, gudang, dan lokasi.
- **Work Centers** — Lini / cell produksi, mesin, dies.
- **Items** — Part dan material.
- **Units & Conversions** — Satuan dan konversi satuan per item.
- **Customers** — Data customer. **Company material may top up**: Yes bila bahan perusahaan boleh menambal kekurangan bahan yang biasanya dikirim customer itu (D-141).
- **Customer Part Mapping** — Nomor part customer → item internal.
- **Suppliers** — Data supplier.
- **Process Types** — Jenis proses operasi (blanking, bending, inspeksi, …).
- **Routings** — Urutan operasi per item dan plant (berversi, disetujui orang kedua).
- **BOMs** — Kebutuhan bahan per pcs (berversi, disetujui orang kedua).
- **Conversion Data** — Berat per pcs dan konversi coil / sheet → pcs (berversi).
- **Planning Parameters** — Lead time dan safety stock per item dan plant.
- **Import** — Impor master data dari template Excel.
- **Exports** — File Excel hasil ekspor Anda (24 jam).

**Administration**

- **Company** — Data perusahaan.
- **Users** — Undang user dan beri role.
- **Roles & Permissions** — Role dan siapa yang memegangnya.
- **Single-Operator Mode** — Saklar mode operator tunggal (D-167): Supervisor menyetujui buatannya sendiri selama menyala.
- **Self-Approvals** — Daftar keputusan Supervisor atas buatannya sendiri selama mode operator tunggal, untuk ditinjau.

## Langkah kerja

1. Master data: tambah / ubah / nonaktifkan item, customer, supplier, dan master lain di menu Master Data, atau lewat **Import** template Excel (urutan: Units → Customers → Items → Material specs → Unit conversions → Customer parts → Process types → Routings → BOMs).
2. Routing, BOM, dan conversion data yang Anda siapkan → **Submit** → disetujui **CSA** (atau oleh Anda sendiri selama **mode operator tunggal** menyala, lihat *Mode operator tunggal* di bawah).
   - Di operasi routing untuk item dengan satuan dasar PCS, isi **Standard Good Output (pcs/h)** dengan jumlah pcs good per jam mesin berjalan. Isi **Setup time (min)** terpisah. Di template Excel Routings, isi salah satu antara **Standard Good Output (pcs/h)** dan **Cycle seconds**. Buat revisi routing untuk memperbarui standar yang sudah berlaku.
   - Part RH/LH yang dibuat bersama dalam satu proses (D-164): buat routing dan BOM di **satu** part saja, lalu di versi routing pilih **Second output** dan **Pieces of each part per cycle** (per lembar, atau per stroke untuk coil). Kedua part harus lot-controlled, satuan PCS, dan sama-sama semi-finished atau sama-sama finished. **Standard Good Output** menghitung kedua part. Untuk coil, BOM berisi **KG per stroke**.
   - Masih ada proses per sisi sesudahnya? Yang dipasangkan adalah item tahapnya (mis. `AMI009-PRG` dan `AMI010-PRG`), dan BOM tiap part finished memakai item tahapnya sendiri. Di template **Items**, isi **Semi-finished stage** (mis. `PRG`) di baris part untuk sekalian membuat item itu.
   - Menambah, melepas, atau mengubah pasangan dilakukan lewat versi routing baru; WO yang sudah rilis tetap memakai versi lamanya.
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

Kembali ke [Panduan Pengguna](README.md).
