# 55 — Mode operator tunggal, aksi massal, tenant bersih — lembar keputusan

**Status:** **APPROVED (D-166, D-167, D-168; 2026-12-17)** — owner: "gas approve" setelah diskusi 2026-12-16/17. Masuk M7 Fase A sebagai **A18** (aksi massal), **A19** (mode operator tunggal) dan **A20** (tenant bersih untuk data asli).

**Dasar:** owner 2026-12-16/17, saat mulai memakai EORA di server kantor:

1. Membuka draft satu per satu untuk diajukan atau di-release (mis. BOM baru) memakan waktu → perlu **pilih semua** dan satu aksi untuk banyak baris.
2. Saat ini hanya owner yang memakai sistem. Setiap master data, planning dan koreksi yang dibuat dengan akun Supervisor harus disetujui akun lain (CSA), jadi owner harus bolak-balik ganti akun.
3. Data uji coba di production sudah bercampur. Owner ingin mulai dari data bersih tanpa menunggu semua fitur selesai.

## 1. Kondisi sekarang

| Hal | Sekarang | Catatan |
|---|---|---|
| Aksi untuk banyak baris | **Tidak ada** | ajukan, setujui, release dan batalkan dibuka satu per satu |
| Supervisor menyetujui buatan user lain | **Sudah bisa** | role SUP memegang semua izin (D-126) |
| Supervisor menyetujui buatannya sendiri | **Ditolak** | aturan orang kedua (D-060), dicek di API dan di database: BOM, routing, data konversi, import, release WO, tutup WO, MPS, planned order, adjustment, reversal (termasuk reversal FG receipt dan shipment), hitung stok, tutup/buka periode, saldo awal, disposisi QC, case rekonsiliasi, retur, tarik FG ke repair. FG receipt sendiri diposting langsung tanpa orang kedua (D-114) |
| Saklar "setujui sendiri" per tenant | **Pernah ditolak** | D-112: owner dulu memilih akun UAT berisi semua role, persetujuan tetap lewat akun kedua |
| Tenant baru | **Ada** | perintah server `eora:tenant:provision` (tenant, company, plant, kalender, admin pertama dengan role TENANT_ADMIN saja) |
| Mencabut akses user | **Ada** | anggota bisa di-suspend dan diaktifkan lagi dari layar Users |
| Mengganti nama tenant | **Tidak ada** | perlu ditambah (lihat T-3) |

## 2. Keputusan (disetujui)

### D-166 — Aksi massal (A18)

| # | Keputusan |
|---|---|
| M-1 | Daftar yang punya status (draft master data, BOM, routing, data konversi, import, WO, planned order, kotak persetujuan) mendapat **kotak centang per baris** dan **pilih semua**. "Pilih semua" mengambil ID di server dengan **cakupan query yang sama** dengan daftarnya (RLS + cakupan plant, seperti export), maksimal **500 baris** per aksi; layar menampilkan jumlahnya sebelum aksi dijalankan. |
| M-2 | Aksi yang tersedia mengikuti status dan izin user: **Ajukan, Setujui, Kembalikan, Release, Batalkan**. Kembalikan dan Batalkan memakai **satu alasan untuk semua baris** yang dipilih. Tombol hanya muncul untuk aksi yang boleh dilakukan user itu. |
| M-3 | Aksi menerima **daftar ID yang eksplisit beserta versi tiap baris** (bukan filter yang dijalankan ulang), dengan `Idempotency-Key`. Server memeriksa **setiap baris dalam transaksinya sendiri** dengan aturan yang sama seperti aksi satu per satu (izin, cakupan, status, versi, kelengkapan data, aturan orang kedua). Satu baris gagal tidak menggagalkan yang lain. Satu verifikasi kode (step-up) per aksi massal berlaku untuk semua barisnya. |
| M-4 | Hasil ditampilkan per baris: "18 berhasil, 2 gagal" + alasan tiap kegagalan; baris yang gagal tetap tercentang untuk diperbaiki. |
| M-5 | Setiap baris dicatat di audit seperti aksi tunggal; aksi massal tidak membuat jalan pintas baru. |
| M-6 | Berlaku untuk semua role, bukan hanya Supervisor. |

### D-167 — Mode operator tunggal untuk Supervisor (A19)

| # | Keputusan |
|---|---|
| S-1 | **Saklar per tenant** "Mode operator tunggal", default **mati**. Hanya pemegang role **SUP di cakupan tenant** yang bisa menyalakan dan mematikan, lewat fungsi database yang membaca konteks bertanda tangan; butuh **verifikasi kode (step-up, seperti D-158)** dan alasan; setiap perubahan dicatat di audit dan **diberitahukan ke semua anggota TENANT_ADMIN, SUP dan CSA**. |
| S-2 | Saat menyala, **Supervisor boleh menyetujui, me-release dan memposting buatannya sendiri di semua pengecekan orang kedua, kecuali SoD-06**: master data (BOM, routing, data konversi, commit import — D-128 (2)), planning (MPS SoD-07, WO manual D-109, tutup WO, planned order D-125, review output tanpa WO D-162), stok (adjustment dan reversal SoD-02, hitung stok SoD-03, serah terima dua langkah SoD-04, saldo awal D-143, tutup/buka periode D-102 (1)(2)), kualitas (release QC atas output yang dia laporkan SoD-01, release di luar policy dan reversal disposisi D-113 (3)(4)(5), lot hasil repair D-165 (7), tarik FG ke repair D-165 (10)), retur (D-152 R-5, RTS) dan case rekonsiliasi (SoD-05). |
| S-3 | Persetujuan tetap tercatat sebagai **langkah terpisah** (pembuat, penyetuju, waktu), ditandai **"disetujui sendiri"**. Supervisor mendapat tombol **"Ajukan & setujui"** sekali klik, termasuk sebagai aksi massal. |
| S-4 | **Hanya role Supervisor.** Pengecekan memakai **kode role `SUP`** yang dipegang saat menyetujui, bukan kumpulan izin (role buatan tenant dengan izin yang sama tidak ikut). Role lain (PPC, gudang, QC, produksi, CSA, dan seterusnya) tetap tidak bisa menyetujui buatannya sendiri, walaupun saklar menyala. |
| S-5 | Yang **tidak berubah**: validasi data (BOM lengkap, stok cukup, periode tertutup menolak posting), data yang sudah diposting dikoreksi lewat reversal (tidak dihapus), isolasi tenant, dan **SoD-06** (tidak ada yang bisa mengubah role-nya sendiri). |
| S-6 | Audit punya filter **"Disetujui sendiri"** supaya mudah ditinjau. |
| S-7 | Saklar **dimatikan manual** oleh Supervisor begitu ada orang kedua yang memegang SUP atau CSA (TENANT_ADMIN saja tidak dihitung). Selama saklar menyala dan ada anggota aktif lain yang memegang SUP atau CSA, sistem menampilkan pengingat di layar dan notifikasi ke Supervisor. Setelah dimatikan, aturan orang kedua berlaku lagi untuk semua. |
| S-9 | **Risiko yang diterima:** sesuai D-069, admin tenant bisa memberi role SUP ke identitas lain yang dia kuasai; dengan saklar menyala, satu identitas itu bisa menyetujui semuanya sendiri. Penangkalnya: step-up dan notifikasi di S-1, tanda "disetujui sendiri" di S-3 dan filter audit di S-6. |
| S-8 | Aturan ini dibuat sebagai **satu fungsi database** yang dipakai oleh semua pengecekan orang kedua, supaya tidak ada tabel yang terlewat; test memastikan setiap pengecekan menolak saat saklar mati dan menerima Supervisor saat saklar menyala. |

### D-168 — Tenant bersih untuk data asli Kenco (A20)

| # | Keputusan |
|---|---|
| T-1 | Database production **tidak dihapus**. Dibuat **tenant baru yang bersih** untuk data asli Kenco dengan `eora:tenant:provision`; master data dari `docs/import-prod/` masuk ke tenant ini. Admin yang dibuat provision (TENANT_ADMIN) memakai **e-mail lain** dari akun kerja owner: admin itu mengundang akun kerja owner dan memberinya role SUP (diaudit), karena SoD-06 melarang orang memberi role ke dirinya sendiri; baru setelah itu Supervisor menyalakan mode operator tunggal. |
| T-2 | Tenant lama dipakai untuk **latihan dan training** user. |
| T-3 | Tenant lama diberi nama jelas, mis. **"LATIHAN – bukan data asli"**; mengganti nama tenant ditambahkan sebagai perintah server kecil yang diaudit. |
| T-4 | User lapangan diundang **hanya** ke tenant asli, jadi tidak bisa salah masuk (isolasi dijaga database). Halaman pilih tenant hanya muncul untuk akun yang menjadi anggota lebih dari satu tenant. |
| T-5 | Saat go-live, akses ke tenant latihan **dicabut** (suspend anggota) untuk akun yang tidak membutuhkannya lagi. |
| T-6 | Langkah-langkahnya ditulis di runbook server Windows (backup dulu, provision, admin memberi SUP ke akun owner, nyalakan saklar, import, cek). Perintah dijalankan di PC kantor hanya atas perintah owner. |

## 3. Urutan kerja yang diusulkan

1. **A19** mode operator tunggal — paling banyak menghemat waktu owner.
2. **A18** aksi massal — bersama A19 membuat import dan persetujuan ratusan BOM/routing cukup beberapa klik.
3. **A20** tenant bersih — provision, ganti nama tenant lama, import master data (part tanpa RH/LH bisa langsung; part RH/LH menyusul A16).
4. Lanjut A16 → A17 → A15 PR-2 → A8 (UAT).

## 4. Contoh

Owner mengimport 167 BOM: **commit import** → daftar BOM berstatus Draft → **pilih semua** → **Ajukan & setujui** → "165 berhasil, 2 gagal (routing belum disetujui)". Tanpa ganti akun.

Owner melakukan adjustment stok karena hitung ulang: membuat pengajuan, lalu langsung **Setujui** di layar yang sama; audit mencatat "disetujui sendiri oleh Supervisor".

PPC membuat WO manual dan mengajukannya: PPC tidak bisa menyetujui sendiri; owner (Supervisor) yang menyetujui.

## 5. Kriteria terima

1. Pilih semua + Ajukan/Setujui/Kembalikan/Release/Batalkan bekerja di daftar yang disebut M-1; hasil per baris tampil; satu baris gagal tidak menggagalkan yang lain.
2. Dengan saklar mati, semua aturan orang kedua tetap menolak seperti sekarang (test regresi untuk setiap tabel).
3. Dengan saklar menyala, Supervisor bisa menyetujui buatannya sendiri di setiap kelompok S-2; role lain tetap ditolak.
4. Persetujuan sendiri tercatat terpisah dan bisa difilter di audit; perubahan saklar tercatat.
5. SoD-06 tetap menolak walaupun saklar menyala; menyalakan saklar tanpa step-up atau tanpa role SUP di cakupan tenant ditolak; setiap perubahan saklar memberi notifikasi.
6. Aksi massal memakai daftar ID + versi; mengulang permintaan dengan `Idempotency-Key` yang sama tidak menjalankan aksi dua kali; baris di luar cakupan user ditolak.
7. Tenant baru bisa dibuat, tenant lama bisa diganti nama, anggota tenant lama bisa di-suspend; user yang hanya anggota satu tenant tidak melihat halaman pilih tenant.
8. Panduan Supervisor, skrip UAT dan runbook server diperbarui.

## 6. Tidak termasuk

- Batas nilai (mis. adjustment di atas X butuh orang kedua walau saklar menyala) — bisa ditambah nanti.
- Menghapus atau mengosongkan database production.

## 7. Implementasi A19

**PR-1 (backend, `feat/a19-operator-mode`, migration `2026_12_17_007400_add_single_operator_mode`):**

- `single_operator_mode_changes`: riwayat saklar per tenant (append-only, baris terakhir = status, tanpa baris = mati). Trigger `eora_guard_single_operator_mode` hanya menerima pemegang role SUP (kode dan template SUP) di cakupan tenant, atas namanya sendiri, dengan alasan.
- Satu aturan untuk semua cek orang kedua kecuali SoD-06: `eora_self_approval_ok()`. Di setiap titik cek, perbandingan "penyetuju = pembuat" dievaluasi dulu (`CASE`); kalau sama, `eora_note_self_approval(subject, id)` mencatat ke `self_approvals` dan meloloskan, atau mengembalikan false dan cek menolak seperti biasa. SoD-01 (dicek per lot) memakai `eora_self_exempt(user)`; pencatatannya dari API.
- Titik cek yang memakai aturan ini: `lifecycle_api` approve/validate BOM, routing, map BOM–routing, profil konversi, berat bersih (`database/bootstrap/50_lifecycle.sql`); trigger dokumen inventory (adjustment, reversal, saldo awal, retur ke pengirim, pengecualian tutup WO), periode (tutup/buka), retur material, MPS (setujui + supersede), release QC di luar policy, SoD-01, case rekonsiliasi, pembatalan penggantian retur, review output tanpa WO, release WO. Test S-8 memastikan tidak ada fungsi cek yang terlewat dan SoD-06 tidak tersentuh. Lot hasil repair dan tarik FG ke repair (D-165 (7)(10)) belum dibangun; A17 wajib memakai aturan yang sama (test S-8 akan menangkapnya).
- Tiga CHECK constraint yang mengulang "penyetuju ≠ pembuat" (MPS, case rekonsiliasi, pembatalan penggantian) kehilangan bagian itu; trigger guard-nya tetap menjaga, dengan pengecualian di atas.
- API: `GET/PUT /api/v1/core/single-operator-mode` (`{enabled, reason}`, step-up, audit `single_operator_mode.enabled/disabled`, notifikasi ke TENANT_ADMIN/SUP/CSA lain); `otherCheckers` untuk pengingat S-7, plus notifikasi ke Supervisor saat role SUP/CSA diberikan ke orang lain selama saklar menyala. Pre-check PHP yang menolak lebih awal (MPS, BOM/routing/konversi, release WO, permintaan inventory, periode, QC, rekonsiliasi, review output tanpa WO, pembatalan penggantian) memakai `SelfApproval`. Kotak persetujuan mengirim tugas ke Supervisor untuk buatannya sendiri saat saklar menyala.

- Catatan: di dokumen inventory, release QC di luar policy dan pembatalan penggantian, Supervisor yang **menolak** permintaannya sendiri juga tercatat di `self_approvals` (aturannya satu untuk setuju dan tolak); daftar di PR-2 menampilkan status dokumennya. Menolak versi BOM/routing sendiri diizinkan tanpa catatan.
- Rollback: `down()` mengembalikan patch dan CHECK (NOT VALID); db-bootstrap dari commit sebelumnya juga harus dijalankan ulang supaya `lifecycle_api` tidak memanggil fungsi yang sudah dihapus.

**PR-2 (layar, `feat/a19-operator-mode-ui`):**

- Administration → **Single-Operator Mode**: status, siapa/kapan/alasan perubahan terakhir, pengingat S-7, saklar dengan alasan (kode verifikasi diminta otomatis). Pemegang `core.users_roles.view` melihatnya; hanya Supervisor seluruh perusahaan yang bisa mengubah.
- Administration → **Self-Approvals** (S-6): query `core.self_approvals` (izin `core.audit.view`) dari `self_approvals`, dengan jenis catatan, nomor, status sekarang, siapa, kapan dan tautan ke dokumennya; bisa dicari dan diexport. Dibaca dalam cakupan pembaca: catatan sebuah plant oleh cakupan plant itu, master data seluruh tenant hanya oleh cakupan tenant. EORA belum punya layar audit umum, jadi daftar ini yang dipakai untuk meninjau.
- **Submit and approve / Submit and validate** di panel Approval routing, BOM, map, conversion data dan net weight; **Ask and release** di work order (S-3). Tombol Approve/Release biasa di adjustment, reversal, saldo awal, retur ke pengirim, retur material, keputusan QC, tutup/buka bulan, case rekonsiliasi, pembatalan penggantian dan pengecualian tutup WO juga tampil untuk pekerjaan sendiri selama mode menyala.
- Panduan SUP, TENANT_ADMIN, CSA, AUD, INV dan skrip UAT M7 langkah 71–80.
- Aksi massal "Ajukan & setujui" untuk banyak baris menyusul di A18.

## 8. Implementasi A18

**PR-1 (`feat/a18-bulk-actions`):**

- `GET /api/v1/bulk/{resource}/selection` — "pilih semua": baris daftar dengan filter, pencarian, cakupan dan urutan yang sama (QueryRunner), sebagai id + versi + status + nama, maksimal 500 (M-1). Pilihan per halaman juga diselesaikan di sini (`filter[id][]`), jadi versi yang dikirim selalu versi saat aksi dipilih.
- `POST /api/v1/bulk/{resource}/actions/{action}` dengan `Idempotency-Key`, `{rows: [{id, version}], reason?}` (M-2, M-3): tiap baris dikunci, versinya dicek, lalu dijalankan lewat route aksi tunggal yang sama di savepoint sendiri (izin, cakupan, status, data, aturan orang kedua dan audit sama persis, M-5); pemeriksaan database yang ditunda dijalankan di akhir tiap baris supaya kegagalan tetap di baris itu. Satu kode verifikasi untuk aksi yang memutuskan. Jawaban per baris (M-4); kunci yang sama mengulang jawaban yang tersimpan.
- Pengaman (review): sebelum dikunci atau dibandingkan versinya, setiap id dicocokkan dulu dengan daftar milik pemanggil (izin baca dan cakupan plant); di luar itu dijawab *not found* dan dicatat sebagai security event (`access.not_found` / `access.forbidden` / `access.scope_forbidden` / `access.sod_violation`), sama seperti aksi tunggal. Savepoint per baris dibuat dan dilepas manual (`savepoint` / `release` / `rollback to`), jadi 500 baris tidak meninggalkan 500 subtransaksi terbuka. Route tujuan tidak boleh butuh middleware selain milik route bulk (`tenant`); test memeriksanya.
- Target (`BulkTargets`): versi BOM, routing (versi yang menunggu), map BOM–routing, net weight, versi conversion profile, work order. Aksi: submit, approve (validate), reject, withdraw, submit_approve (Supervisor, D-167); WO: submit, release, return, cancel, withdraw, submit_release.
- Layar: daftar BOMs, Routings, Net weights dan Work Orders punya centang, **Select all**, bar aksi sesuai izin, satu alasan untuk Reject/Return/Cancel, dan hasil dikelompokkan per alasan; baris gagal tetap tercentang.
- Menyusul: kotak persetujuan campuran, import, planned order dan permintaan inventory (adjustment, reversal, dll.) memakai endpoint yang sama dengan target baru.

## 9. Implementasi A20

- Perintah server `eora:tenant:rename {code} {name} --reason=` (dan `--list`): mengganti **nama** tenant saja (kode, data dan anggota tetap), dijalankan sebagai `eora_provisioner` di konteks tenant itu, tercatat di audit `tenant.renamed` (nama lama, nama baru, alasan). Migration `2026_12_18_007500_allow_tenant_rename`: role provisioner membaca kode/nama dan mengubah nama tenant di konteksnya saja (RLS).
- Membuat tenant baru memakai `eora:tenant:provision` yang sudah ada; mencabut akses tenant latihan memakai **Suspend** di Administration → Users.
- Langkah lengkap di runbook `docs/runbook/M6-SERVER-WINDOWS.md` §13 (T-6): backup, provision dengan e-mail admin lain, admin memberi SUP ke akun owner, mode operator tunggal, rename tenant lama, import `docs/import-prod/`, undang user lapangan hanya ke tenant baru, suspend di tenant latihan saat go-live.

**Dokumen yang ikut diubah saat PR:** D-060 (b), D-069 (risiko diperluas, S-9), D-102 (1)(2), D-109, D-112 (saklar sekarang diterima, khusus Supervisor), D-113 (3)(4)(5), D-125, D-126, D-128 (2), D-143, D-152 R-5 dan RTS, D-162 (review), D-165 (7)(10), SoD-01/02/03/04/05/07 di doc 18 (SoD-06 tidak berubah), BR terkait di doc 05, CLAUDE.md "Independent approval for sensitive corrections" (default, bisa dimatikan per tenant oleh Supervisor), runbook `docs/runbook/M6-SERVER-WINDOWS.md`.
