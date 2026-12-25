# Runbook M6 — EORA di PC Windows kantor (doc 43, D-149)

Panduan langkah demi langkah memasang EORA di PC Windows kantor (RAM 8 GB) dan membukanya di `https://eora.kencomanufactur.co.id`. Kerjakan berurutan; tiap bagian ada **Cek** untuk memastikan berhasil sebelum lanjut.

> **Jangan** pernah mengirim password, token Cloudflare, isi `.env` atau passphrase backup lewat chat/WA/email. Simpan di password manager kantor.

## 0. Yang disiapkan

- PC Windows 10/11 64-bit, RAM 8 GB, SSD dengan ruang kosong ≥ 60 GB, internet kantor stabil, UPS bila ada.
- Hardisk eksternal (untuk backup), akun Google Drive kantor.
- Akses: akun GitHub yang boleh membaca repo `DanarArrsyd/eora_suite`, akun hPanel Hostinger (domain + email), akun Cloudflare (gratis, dibuat di langkah 6).

## 1. WSL2 dan Ubuntu

Syarat: Windows 10 versi 2004 (build 19041) atau lebih baru / Windows 11 (cek: Win+R → `winver`), dan **Virtualization: Enabled** (Task Manager → Performance → CPU; bila *Disabled*, nyalakan *Intel VT-x* / *SVM* / *AMD-V* di BIOS).

Semua perintah di bagian ini di **PowerShell sebagai Administrator**, satu per satu:

1. Perbarui WSL (unduh langsung, tidak lewat Microsoft Store yang sering macet):

   ```powershell
   wsl --update --web-download
   ```

2. Pasang Ubuntu — **tunggu sampai selesai** dan diminta membuat username; jangan jalankan perintah lain dulu (unduhan ±0,5–1 GB):

   ```powershell
   wsl --install -d Ubuntu --web-download
   ```

   Buat **username** (huruf kecil tanpa spasi) dan **password** Linux (tidak terlihat saat diketik — normal; catat, dipakai untuk `sudo`).

   *Bila macet atau gagal:* aktifkan fitur Windows lalu restart, kemudian ulangi langkah 2:

   ```powershell
   dism.exe /online /enable-feature /featurename:Microsoft-Windows-Subsystem-Linux /all /norestart
   dism.exe /online /enable-feature /featurename:VirtualMachinePlatform /all /norestart
   ```

3. Pastikan versi 2 dan catat **nama distro** (di panduan ini `Ubuntu`; pakai nama yang tampil di kolom NAME bila berbeda):

   ```powershell
   wsl --list --verbose
   ```

   Kolom VERSION harus `2` (bila `1`: `wsl --set-version Ubuntu 2`).

4. Batasi memori WSL agar Windows tetap ringan, lalu restart WSL:

   ```powershell
   "[wsl2]`nmemory=4GB`nswap=4GB" | Set-Content -Path "$env:USERPROFILE\.wslconfig"
   wsl --shutdown
   ```

**Cek:** buka **Ubuntu** dari Start (atau `wsl -d Ubuntu`), jalankan `free -h` → total memori sekitar 4 GB.

> **Copy–paste di terminal Ubuntu:** paste = **klik kanan** atau **Ctrl+Shift+V**; copy = blok teks lalu **Ctrl+Shift+C**. **Ctrl+C** di terminal berarti *batalkan perintah*, bukan copy. Di dalam `nano` juga sama: tempel dari Windows dengan **klik kanan**. `^U` di menu nano hanya menempel teks yang dipotong di nano sendiri, bukan clipboard Windows.
>
> **Dua nama user:** user Ubuntu (dibuat di langkah 2, mis. `itkmi`) berbeda dengan user Windows (mis. `PC-SAP-1`, lihat folder `C:\Users\`). Path `/mnt/c/Users/<nama-user>/…` di panduan ini memakai **user Windows**.

## 2. Docker Desktop

1. Unduh **Docker Desktop for Windows (AMD64)** dari docker.com, jalankan installer. Di layar *Configuration* biarkan pilihan bawaan: **Per-user installation** + **WSL 2**; *Allow Windows Containers* tidak dicentang. OK, ikuti sampai selesai (bila diminta restart/log out, lakukan).
2. Buka Docker Desktop (login/survey boleh di-*Skip*) → **Settings**:
   - **General:** centang *Start Docker Desktop when you sign in to your computer*.
   - **Resources → WSL integration:** nyalakan **Ubuntu**.
3. **Apply & restart**.

**Cek:** di Ubuntu: `docker version` menampilkan bagian *Client* **dan** *Server*.

## 3. PC tetap menyala

1. Settings → System → Power: **Sleep = Never**, layar boleh mati. Matikan hibernate: PowerShell admin `powercfg /hibernate off`.
2. Settings → Windows Update → **Active hours**: jam kerja pabrik (mis. 06:00–23:00) supaya restart otomatis di luar jam itu.
3. Login otomatis Windows (agar Docker Desktop jalan setelah listrik mati): jalankan `netplwiz`, hilangkan centang *Users must enter a user name and password*, isi password. Kunci layar tetap bisa dipakai (Win+L).

   *Centang itu tidak muncul di `netplwiz`?* Windows menyembunyikannya bila *sign-in hanya dengan Windows Hello*. Di PowerShell admin jalankan perintah ini, lalu tutup dan buka lagi `netplwiz`:

   ```powershell
   reg ADD "HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\PasswordLess\Device" /v DevicePasswordLessBuildVersion /t REG_DWORD /d 0 /f
   ```
4. BIOS (opsional): *Restore on AC power loss = Power On*.

## 4. Ambil kode EORA

Repo-nya private: PC ini memakai **deploy key** (kunci baca-saja khusus repo ini). Semua di **Ubuntu**:

1. Alat yang dibutuhkan:

   ```bash
   sudo apt-get update && sudo apt-get install -y git gnupg openssl
   ```

2. Buat kunci SSH PC ini (path persis `~/.ssh/id_ed25519`):

   ```bash
   mkdir -p ~/.ssh && chmod 700 ~/.ssh
   ssh-keygen -t ed25519 -C "eora-office-pc" -f ~/.ssh/id_ed25519 -N ""
   cat ~/.ssh/id_ed25519.pub
   ```

3. Salin baris `ssh-ed25519 …` (kunci **publik**, aman dibagikan). Di GitHub `DanarArrsyd/eora_suite` → **Settings → Deploy keys → Add deploy key**: title `Office PC`, paste kunci, **Allow write access tidak dicentang** → Add key.
4. Ambil kodenya (jawab `yes` saat ditanya *continue connecting*; fingerprint resmi GitHub diawali `SHA256:+DiY3wvvV6TuJJhbpZisF`):

   ```bash
   git clone git@github.com:DanarArrsyd/eora_suite.git ~/eora_suite
   cd ~/eora_suite
   ```

**Cek:** `ls compose.server.yaml scripts/ensure-server-env.sh` menampilkan kedua file.

Kode di PC ini **tidak diubah dengan tangan** (selain `.env`): perubahan dibuat di laptop developer lewat pull request, lalu diambil dengan langkah 11.

## 5. Konfigurasi server (`.env`) dan start pertama

1. Buat `.env` dengan secret baru khusus PC ini:

   ```bash
   sh scripts/ensure-server-env.sh
   ```

2. Buat mailbox `eora.center@kencomanufactur.co.id` di hPanel → Emails (alamat ini juga pengirim email EORA). Isi di `.env` dengan `nano .env` (panah untuk pindah baris; simpan **Ctrl+O** lalu Enter; keluar **Ctrl+X**):

   ```
   EORA_MAIL_USERNAME=eora.center@kencomanufactur.co.id
   EORA_MAIL_PASSWORD='password-mailbox'
   ```

   Password **diapit tanda kutip satu** agar karakter seperti `$` atau `#` tidak terbaca salah. `EORA_MAIL_HOST` / `EORA_MAIL_PORT` sesuai hPanel (default `smtp.hostinger.com` / `465`). Belum punya mailbox? Isi sementara `'belum-diisi'`: EORA tetap jalan, hanya email (undangan, reset password) belum terkirim. Cek tanpa menampilkan password: `grep -E "^EORA_MAIL_(USERNAME|HOST|PORT)=" .env`.
3. Start (build pertama ±10–20 menit):

   ```bash
   docker compose up -d --build --wait
   ```

4. Buat tenant dan admin pertama (link undangan tampil sekali di layar, berlaku 72 jam — jangan dibagikan):

   ```bash
   docker compose run --rm --entrypoint php db-migrate artisan eora:tenant:provision kenco "Kenco Manufactur" <email-admin> \
     --company-code=KMI --company-name="PT Kenco Manufactur" --plant-code=P1 --plant-name="Plant 1" --day-starts=07:00 --deliver=console
   ```

**Cek:** di browser PC itu buka `http://localhost:8080` → halaman Sign in; buka link undangan (ganti bagian depannya dengan `http://localhost:8080` bila perlu), set password, login berhasil. `docker compose ps` → semua *healthy*.

## 6. Cloudflare: domain dan tunnel

Langkah ini menyentuh website dan email kantor — kerjakan oleh orang yang memegang akses domain, di luar jam sibuk.

1. Daftar di cloudflare.com (plan **Free**) → **Add a domain** → `kencomanufactur.co.id`. Cloudflare memindai record DNS yang ada.
2. **Samakan** dengan hPanel → DNS Zone Editor, record demi record: semua A, AAAA, CNAME, **MX, TXT (SPF/DKIM/DMARC)** di hPanel harus ada di Cloudflare dengan isi yang sama. Tambahkan yang kurang; **hapus** record hasil pindaian yang tidak ada di hPanel (pindaian Cloudflare bisa membawa IP lama Hostinger). Bila website utama di hPanel berupa CNAME `@` ke `…cdn.hstgr.net`, buat CNAME `@` yang sama (Cloudflare mengizinkan CNAME di apex) dan hapus A/AAAA `@` hasil pindaian.
3. Set **semua** record itu **DNS only** (awan abu-abu). Website dan email kantor tetap dilayani Hostinger seperti sebelumnya; CNAME DKIM email **tidak boleh** di-*proxy*. Hanya record tunnel EORA (dibuat otomatis di langkah 7) yang *Proxied*.
4. Cloudflare memberi 2 nameserver → di hPanel (Domain → Nameservers → *Change nameservers*) ganti ke nameserver Cloudflare. Tunggu status *Active* (beberapa menit sampai 24 jam).
5. **Cek:** website kantor dan kirim/terima email kantor tetap normal.
6. Cloudflare → **Zero Trust → Networks → Tunnels → Create a tunnel** (Cloudflared) → nama `eora-office` → pilih environment **Docker** → salin **token** (string panjang setelah `--token`, diawali `eyJ`). Tombol *Continue* baru aktif setelah tunnel **tersambung**, jadi kerjakan dulu:
   - Di `.env` (`nano .env`): `EORA_CLOUDFLARE_TUNNEL_TOKEN=<token>` (satu baris, tanpa tanda kutip, tanpa spasi; pastikan baris ini hanya ada **satu**) dan `COMPOSE_PROFILES=tunnel`.
   - `docker compose up -d --wait`, lalu `docker compose logs --tail=10 cloudflared` → ada `Registered tunnel connection`.
   - Kembali ke Cloudflare: *Connectors* menampilkan status **Connected** → *Continue*.
7. Di tunnel → **Add route** → **Published application**: subdomain `eora`, domain `kencomanufactur.co.id`, service **HTTP** → URL `web:3000`. Cloudflare membuat CNAME `eora` ke tunnel secara otomatis.

**Cek:** dari HP dengan data seluler (bukan WiFi kantor) buka `https://eora.kencomanufactur.co.id` → halaman Sign in dengan gembok HTTPS; login berhasil.

## 7. Backup harian

1. Pasang **Google Drive for desktop** di Windows, login akun kantor. Preferences → Google Drive → pilih **Mirror files** (salinan ada di `C:\Users\<nama-user>\My Drive`; mode *Stream* membuat drive virtual `G:` yang sering tidak terlihat dari WSL). Buat folder `eora-backup` di My Drive. Colok hardisk eksternal (mis. drive `E:`).

   Nama folder Drive mengikuti bahasa Windows (Windows berbahasa Indonesia: **`Drive Saya`**). Cek nama persisnya dari Ubuntu: `ls "/mnt/c/Users/<nama-user>/"`.

   *Belum ada hardisk eksternal?* Sementara boleh memakai partisi lain di PC (mis. `D:` → `/mnt/d/eora-backup`). Catatan: partisi `D:` biasanya **disk fisik yang sama** dengan `C:` — bila disk rusak, salinan ini ikut hilang dan yang tersisa hanya Google Drive. Ganti ke hardisk eksternal secepatnya (D-149).
2. Buat passphrase backup (simpan juga di password manager — **tanpa ini backup tidak bisa dibuka**):

   ```bash
   openssl rand -hex 32 > ~/.eora-backup-passphrase && chmod 600 ~/.eora-backup-passphrase
   ```

3. Tambahkan di `.env` (sesuaikan huruf drive hardisk, nama user Windows, dan nama folder Drive dari langkah 1 — di Windows berbahasa Indonesia `My Drive` diganti `Drive Saya`). **Tanpa tanda kutip**, walau path-nya ada spasi — script membaca nilainya apa adanya:

   ```
   EORA_BACKUP_LOCAL_DIR=/mnt/e/eora-backup
   EORA_BACKUP_CLOUD_DIR=/mnt/c/Users/<nama-user>/My Drive/eora-backup
   ```

   Contoh Windows berbahasa Indonesia: `EORA_BACKUP_CLOUD_DIR=/mnt/c/Users/<nama-user>/Drive Saya/eora-backup`.

4. Buat folder `eora-backup` di tujuan lokal yang dipakai (Explorer): hardisk eksternal, atau `D:` bila memakai pilihan sementara di langkah 1. Script tidak pernah membuat folder tujuan sendiri: bila hardisk tidak tercolok atau folder tidak ada, backup **gagal** (dan Healthchecks mengirim email) — bukan diam-diam menulis ke disk PC.
5. Coba sekali: `bash scripts/server-backup.sh` → `written to 2 place(s)`.
6. Jadwal 02:00: Windows **Task Scheduler** → panel kiri **Task Scheduler Library** → panel kanan **Create Task…** (bukan *Create Basic Task*):
   - **General:** Name `EORA backup`; pilih **Run only when user is logged on** (PC sudah login otomatis di langkah 3). *Run whether user is logged on or not* butuh password akun Windows dan gagal tersimpan bila akunnya tanpa password.
   - **Triggers → New:** Daily, 02:00:00.
   - **Actions → New:** Program `wsl.exe`, arguments `-d Ubuntu -- bash -lc "cd ~/eora_suite && bash scripts/server-backup.sh"`.
   - **Conditions:** hilangkan centang *Start the task only if the computer is on AC power*.

   Task tampil di **Task Scheduler Library** (bukan di subfolder Microsoft); pesan *already exists* berarti task sudah tersimpan. Cek dan jalankan dari PowerShell:

   ```powershell
   schtasks /query /tn "EORA backup" /v /fo list
   schtasks /run /tn "EORA backup"
   ```

   Sebelum pernah jalan, *Last Result* = `267011` (normal). Setelah `/run` dan ±1 menit, *Last Result* = `0` dan ada file `.tar.gpg` baru di folder backup.

Retensi otomatis: 14 harian + 8 mingguan di hardisk, 7 harian + 8 mingguan di Google Drive.

## 8. Monitoring

1. Daftar **UptimeRobot** (gratis) → *New monitor* HTTP(s): `https://eora.kencomanufactur.co.id/api/v1/health`, interval 5 menit, notifikasi email owner.
   `/api/v1/health/ready` (cek database dan Redis) tidak bisa dibuka dari internet (D-159). Dari PC server: `docker compose exec api-web wget -qO- http://127.0.0.1:8080/api/v1/health/ready || echo NOT READY`.
2. Untuk backup: daftar **Healthchecks.io** (gratis) → buat check *EORA backup* (period 1 hari, grace 2 jam) → salin URL ping → `.env`: `EORA_BACKUP_HEARTBEAT_URL=<url>`. Bila backup gagal atau tidak jalan, email terkirim.

**Cek:** matikan stack sebentar (`docker compose stop web`) → email "down" masuk dalam ±5–10 menit → `docker compose up -d --wait`.

## 9. Uji restore (wajib sebelum data asli, lalu tiap bulan)

Di laptop/PC lain dengan Docker: clone repo, lalu:

```bash
bash scripts/server-restore.sh <file-backup.tar.gpg> --extract-env   # mengembalikan .env server
docker compose up -d --build --wait
bash scripts/server-restore.sh <file-backup.tar.gpg>                  # ketik RESTORE
```

(Passphrase di `~/.eora-backup-passphrase` mesin itu.) Restore membuat ulang database persis seperti di backup, lalu migration kode yang sedang dipakai dijalankan di atasnya; karena itu kode harus versi yang sama atau lebih baru dari backup — script menolak dan menyebut commit-nya bila kode lebih lama. **Cek:** akhir script menulis `0 with differences`; login dengan akun yang sama berhasil.

## 10. Uji listrik mati

Restart PC (Start → Restart). **Cek:** tanpa menyentuh apa pun, dalam ±10 menit `https://eora.kencomanufactur.co.id` kembali bisa dibuka.

## 11. Update versi EORA

Setelah PR baru di-merge ke `main`:

```bash
cd ~/eora_suite && git pull && docker compose up -d --build --wait
docker compose run --rm --entrypoint php db-migrate artisan eora:tenants:sync
```

Lakukan di luar jam kerja; backup dulu (`bash scripts/server-backup.sh`).

**Cek hasilnya:** `docker compose ps` harus menampilkan `api`, `web` dan empat worker yang baru dibuat dan *healthy*. Kalau umurnya masih lama, build-nya belum selesai walaupun `git log` sudah menunjukkan versi baru. Kalau build berhenti dengan `container eora-api-web-1 is unhealthy`, lihat *Masalah umum* di bawah: buat ulang `api-web`, lalu `docker compose up -d --wait`.

Log setiap container dibatasi 5 file × 10 MB (D-159), jadi log lama hilang sendiri. Untuk menyelidiki masalah, ambil log secepatnya: `docker compose logs --since 24h <service> > log.txt`.

**Update yang membawa login dua langkah (D-158):** admin, CSA, SUP, INV dan QCS langsung diminta mendaftarkan HP saat login pertama setelah update. Beri tahu mereka dulu: siapkan Google / Microsoft Authenticator. `EORA_APP_KEY` di `.env` mengenkripsi kunci authenticator; jangan diganti.

**Admin kehilangan HP dan recovery code, dan tidak ada admin lain** (pastikan orangnya sendiri yang meminta):

```bash
docker compose run --rm --entrypoint php db-migrate artisan eora:mfa:reset <email>
```

Semua sesinya berakhir; ia mendaftarkan HP baru saat login berikutnya. Reset tercatat di security events.

**Bila migration `2026_12_13_007000` pernah di-rollback lalu dijalankan lagi:** jalankan bootstrap sekali lagi setelah migration, supaya akun yang sudah mendaftarkan HP tidak kembali login dengan password saja:

```bash
docker compose run --rm db-bootstrap
```

### Update ke A22: part dengan beberapa proses

Sejak versi ini, WO baru untuk part dengan beberapa proses menyimpan stok per proses (D-173). Sakelarnya `EORA_PROCESS_STAGES`, menyala bila tidak ditulis di `.env`.

- WO yang dirilis sebelum update tetap berjalan dengan cara lama sampai ditutup.
- Sebelum UAT §A22 lulus, ada jalan kembali: `cd ~/eora_suite`, `nano .env`, pastikan hanya ada **satu** baris `EORA_PROCESS_STAGES=false`, simpan, lalu `docker compose up -d --wait`. Untuk menyalakannya lagi, ubah menjadi `true` dan jalankan perintah yang sama. WO yang dirilis selama sakelar mati memakai cara lama. WO yang sudah punya proses diselesaikan seperti biasa; tidak ada data yang diubah.
- Routing yang disetujui sebelum update tidak perlu disetujui ulang; barang setengah jadinya dibuat saat WO pertama dirilis. **Periksa dulu** routing yang punya beberapa proses: setiap proses dengan *Reports quantity* = Yes sekarang diisi hasilnya sendiri, termasuk Final inspection. Proses dengan No yang diikuti work center lain juga tetap dihitung. Bila tidak sesuai, buat versi routing baru sebelum merilis WO.

## 12. Sebelum data asli (D-148)

Owner menjalankan alur utama `docs/uat/M5-UAT.md` (SO → WO → SPK → run → posting → QC → FG → delivery) di server ini. Setelah lolos, master data dan opening balance asli boleh dimasukkan. Bahan milik customer asli baru diterima setelah `docs/uat/M7-UAT.md` §A1–A3 lolos di tenant demo (doc 37).

## 13. Tenant bersih untuk data asli (A20, D-168)

Data uji coba di tenant `kenco` tidak dihapus. Data asli masuk ke **tenant baru yang bersih**, dan tenant lama diberi nama latihan. User hanya melihat tenant tempat dia menjadi anggota; halaman pilih tenant hanya muncul untuk akun yang anggota lebih dari satu tenant.

1. Backup dan update ke versi terbaru (bagian 7 dan 11).
2. Buat tenant baru. Admin pertamanya memakai **e-mail lain** dari akun kerja owner, karena orang tidak bisa memberi role ke dirinya sendiri (SoD-06). Kode `kmi` (dipilih owner 2026-12-23; beri tahu owner dan tunggu persetujuannya sebelum menjalankan langkah ini); kode harus unik dan tidak bisa diganti, nama bisa:

   ```bash
   docker compose run --rm --entrypoint php db-migrate artisan eora:tenant:provision kmi "PT Kenco Manufactur Indonesia" <email-admin-lain> \
     --company-code=KMI --company-name="PT Kenco Manufactur Indonesia" --plant-code=P1 --plant-name="Plant 1" --day-starts=07:00 --deliver=console
   ```

3. Buka link undangan admin, set password, login. Administration → Users → **Invite** akun kerja owner; owner membuka link undangannya (password lama tetap berlaku). Setelah akun itu aktif: beri role **Supervisor** dengan cakupan **seluruh perusahaan (Tenant)** dan alasan.
4. Login dengan akun kerja owner → pilih tenant **PT Kenco Manufactur Indonesia** → Administration → **Single-Operator Mode** → alasan → **Switch on** (bila owner masih bekerja sendiri).
5. Ganti nama tenant lama:

   ```bash
   docker compose run --rm --entrypoint php db-migrate artisan eora:tenant:rename kenco "LATIHAN – bukan data asli" --reason="Data asli pindah ke tenant kmi"
   docker compose run --rm --entrypoint php db-migrate artisan eora:tenant:rename --list
   ```

6. Di tenant baru: Data Exchange → **Import**, file `docs/import-prod/` berurutan 02 → 14 (baca `00 BACA DULU.xlsx`; kode plant di file harus `P1`). Part RH/LH ditahan sampai A16.
7. Cek: jumlah item, customer, routing dan BOM sesuai file; setujui routing dan BOM lewat **Select all → Submit and approve** (bila mode operator tunggal menyala).
8. Undang user lapangan **hanya** ke tenant baru. User yang **sudah** anggota tenant LATIHAN: begitu ia diundang ke tenant baru, **Suspend** dia di LATIHAN (Administration → Users) — kecuali memang masih perlu latihan. Selama masih aktif di dua tenant, ia melihat halaman pilih tenant dan bisa salah memasukkan data asli ke LATIHAN.

**Cek:** `eora:tenant:rename --list` menampilkan `kmi` dan `kenco` (LATIHAN); user yang hanya aktif di tenant baru login langsung masuk tanpa halaman pilih tenant. Akun owner (anggota dua tenant) memilih tenant saat login — pastikan nama di pojok atas adalah **PT Kenco Manufactur Indonesia** sebelum import.

## 14. Bahasa bawaan tenant (A14, D-170)

User yang belum memilih bahasa mengikuti bahasa bawaan tenant (awalnya Inggris). Untuk memakai bahasa Indonesia:

```bash
docker compose run --rm --entrypoint php db-migrate artisan eora:tenant:language kmi id
```

Kode tenant: `eora:tenant:rename --list`. User yang sudah memilih bahasa sendiri tidak berubah. Kembali ke Inggris: ganti `id` dengan `en`.

## Masalah umum

| Gejala | Penyebab / tindakan |
|---|---|
| `https://eora…` tidak terbuka, `localhost:8080` bisa | tunnel: `docker compose logs cloudflared`; cek token & `COMPOSE_PROFILES=tunnel` |
| Cloudflare *Error 1033*; `docker compose ps cloudflared` → *Restarting*; log *Provided Tunnel token is not valid* | token di `.env` rusak (terpotong, ada spasi/kutip, atau baris dobel). Salin ulang token dari Cloudflare (Tunnels → `eora-office` → Configure), ganti baris `EORA_CLOUDFLARE_TUNNEL_TOKEN=` (satu baris, tanpa kutip), lalu `docker compose up -d cloudflared` → log `Registered tunnel connection` |
| `localhost:8080` juga tidak bisa | Docker Desktop belum jalan / PC baru nyala: tunggu, lalu `docker compose ps`; service yang tidak healthy → `docker compose logs <service>` |
| Setelah update: `api-web` unhealthy, `docker compose logs api-web` berisi `connect() failed (111/113/110 …) … upstream: "fastcgi://…:9000"` | nginx masih memakai alamat lama container `api` (config sebelum fix resolver): `docker compose up -d --force-recreate api-web`, lalu `docker compose up -d --wait` |
| `pgbouncer` *Restarting* / unhealthy; `docker compose logs pgbouncer` berisi `FATAL pidfile '/tmp/pgbouncer.pid' exists, another instance running?`; service lain *not started* | sisa file penanda setelah PC/Docker mati mendadak (mati listrik). Versi sejak 2026-12-16 menghapusnya sendiri saat start. Versi lama: `docker compose up -d --force-recreate --no-deps pgbouncer`, lalu `docker compose up -d --wait`; data tidak hilang (pgbouncer tidak menyimpan data) |
| Undangan / reset password tidak sampai | `docker compose logs delivery-worker`; cek mailbox & password SMTP di `.env` |
| Kode authenticator selalu ditolak | jam HP tidak otomatis, atau jam PC server meleset: samakan jam Windows (Settings → Time → Sync now), lalu coba kode berikutnya |
| Backup gagal | jalankan manual `bash scripts/server-backup.sh` dan baca pesannya (disk penuh, drive tidak tercolok, Google Drive belum login) |
