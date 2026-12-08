# Runbook M6 — EORA di PC Windows kantor (doc 43, D-149)

Panduan langkah demi langkah memasang EORA di PC Windows kantor (RAM 8 GB) dan membukanya di `https://eora.kencomanufactur.co.id`. Kerjakan berurutan; tiap bagian ada **Cek** untuk memastikan berhasil sebelum lanjut.

> **Jangan** pernah mengirim password, token Cloudflare, isi `.env` atau passphrase backup lewat chat/WA/email. Simpan di password manager kantor.

## 0. Yang disiapkan

- PC Windows 10/11 64-bit, RAM 8 GB, SSD dengan ruang kosong ≥ 60 GB, internet kantor stabil, UPS bila ada.
- Hardisk eksternal (untuk backup), akun Google Drive kantor.
- Akses: akun GitHub yang boleh membaca repo `DanarArrsyd/eora_suite`, akun hPanel Hostinger (domain + email), akun Cloudflare (gratis, dibuat di langkah 6).

## 1. WSL2 dan Ubuntu

1. Buka **PowerShell sebagai Administrator**, jalankan `wsl --install -d Ubuntu-24.04`, restart PC.
2. Setelah restart, jendela Ubuntu terbuka: buat username dan password Linux (password ini untuk `sudo`, catat).
3. Batasi memori WSL agar Windows tetap ringan: di Windows buat file `C:\Users\<nama-user>\.wslconfig` berisi:

   ```ini
   [wsl2]
   memory=4GB
   swap=4GB
   ```

   lalu di PowerShell: `wsl --shutdown`.

**Cek:** buka aplikasi **Ubuntu**, jalankan `free -h` → total memori sekitar 4 GB.

## 2. Docker Desktop

1. Unduh dan pasang **Docker Desktop for Windows** dari docker.com (pilih backend **WSL 2**).
2. Docker Desktop → Settings:
   - **General:** centang *Start Docker Desktop when you sign in to your computer*.
   - **Resources → WSL integration:** aktifkan untuk **Ubuntu-24.04**.
3. Apply & restart.

**Cek:** di Ubuntu: `docker version` dan `docker compose version` tampil tanpa error.

## 3. PC tetap menyala

1. Settings → System → Power: **Sleep = Never**, layar boleh mati. Matikan hibernate: PowerShell admin `powercfg /hibernate off`.
2. Settings → Windows Update → **Active hours**: jam kerja pabrik (mis. 06:00–23:00) supaya restart otomatis di luar jam itu.
3. Login otomatis Windows (agar Docker Desktop jalan setelah listrik mati): jalankan `netplwiz`, hilangkan centang *Users must enter a user name and password*, isi password. Kunci layar tetap bisa dipakai (Win+L).
4. BIOS (opsional): *Restore on AC power loss = Power On*.

## 4. Ambil kode EORA

Di Ubuntu (bukan PowerShell), simpan kode di filesystem Linux (lebih cepat):

```bash
sudo apt-get update && sudo apt-get install -y git gnupg
cd ~ && git clone https://github.com/DanarArrsyd/eora_suite.git
cd ~/eora_suite
```

(Login GitHub saat diminta: pakai *personal access token* read-only, bukan password.)

**Cek:** `ls compose.server.yaml scripts/ensure-server-env.sh` ada.

## 5. Konfigurasi server (`.env`) dan start pertama

1. Buat `.env` dengan secret baru khusus PC ini:

   ```bash
   sh scripts/ensure-server-env.sh
   ```

2. Buat mailbox `eora@kencomanufactur.co.id` di hPanel → Emails. Isi di `.env` (pakai `nano .env`):
   - `EORA_MAIL_USERNAME=eora@kencomanufactur.co.id`
   - `EORA_MAIL_PASSWORD=` password mailbox itu
   - `EORA_MAIL_HOST` / `EORA_MAIL_PORT` sesuai hPanel (default `smtp.hostinger.com` / `465`).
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
2. **Bandingkan** dengan hPanel → DNS Zone Editor: semua record A, CNAME, **MX, TXT (SPF/DKIM/DMARC)** harus ada di Cloudflare. Tambahkan yang kurang. Record email (MX dan target mail) biarkan **DNS only** (awan abu-abu).
3. Cloudflare memberi 2 nameserver → di hPanel (Domain → Nameservers) ganti ke nameserver Cloudflare. Tunggu status *Active* (beberapa menit sampai 24 jam).
4. **Cek:** website kantor dan kirim/terima email kantor tetap normal.
5. Cloudflare → **Zero Trust → Networks → Tunnels → Create a tunnel** (Cloudflared) → nama `eora-office` → salin **token** (string panjang setelah `--token`).
6. Di tunnel → **Public hostname**: subdomain `eora`, domain `kencomanufactur.co.id`, service **HTTP** → `web:3000`.
7. Di `.env`: `EORA_CLOUDFLARE_TUNNEL_TOKEN=<token>` dan `COMPOSE_PROFILES=tunnel`, lalu `docker compose up -d --wait`.

**Cek:** dari HP dengan data seluler (bukan WiFi kantor) buka `https://eora.kencomanufactur.co.id` → halaman Sign in dengan gembok HTTPS; login berhasil.

## 7. Backup harian

1. Pasang **Google Drive for desktop** di Windows, login akun kantor. Preferences → Google Drive → pilih **Mirror files** (salinan ada di `C:\Users\<nama-user>\My Drive`; mode *Stream* membuat drive virtual `G:` yang sering tidak terlihat dari WSL). Buat folder `eora-backup` di My Drive. Colok hardisk eksternal (mis. drive `E:`).
2. Buat passphrase backup (simpan juga di password manager — **tanpa ini backup tidak bisa dibuka**):

   ```bash
   openssl rand -hex 32 > ~/.eora-backup-passphrase && chmod 600 ~/.eora-backup-passphrase
   ```

3. Tambahkan di `.env` (sesuaikan huruf drive hardisk dan nama user Windows):

   ```
   EORA_BACKUP_LOCAL_DIR=/mnt/e/eora-backup
   EORA_BACKUP_CLOUD_DIR=/mnt/c/Users/<nama-user>/My Drive/eora-backup
   ```

4. Buat folder `eora-backup` di hardisk eksternal (Explorer). Script tidak pernah membuat folder tujuan sendiri: bila hardisk tidak tercolok atau folder tidak ada, backup **gagal** (dan Healthchecks mengirim email) — bukan diam-diam menulis ke disk PC.
5. Coba sekali: `bash scripts/server-backup.sh` → `written to 2 place(s)`.
6. Jadwal 02:00: Windows **Task Scheduler** → Create Basic Task `EORA backup`, Daily 02:00, Action *Start a program*: `wsl.exe`, arguments: `-d Ubuntu-24.04 -- bash -lc "cd ~/eora_suite && bash scripts/server-backup.sh"`. Centang *Run whether user is logged on or not*.

Retensi otomatis: 14 harian + 8 mingguan di hardisk, 7 harian + 8 mingguan di Google Drive.

## 8. Monitoring

1. Daftar **UptimeRobot** (gratis) → *New monitor* HTTP(s): `https://eora.kencomanufactur.co.id/api/v1/health`, interval 5 menit, notifikasi email owner.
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

## 12. Sebelum data asli (D-148)

Owner menjalankan alur utama `docs/uat/M5-UAT.md` (SO → WO → SPK → run → posting → QC → FG → delivery) di server ini. Setelah lolos, master data dan opening balance asli boleh dimasukkan.

## Masalah umum

| Gejala | Penyebab / tindakan |
|---|---|
| `https://eora…` tidak terbuka, `localhost:8080` bisa | tunnel: `docker compose logs cloudflared`; cek token & `COMPOSE_PROFILES=tunnel` |
| `localhost:8080` juga tidak bisa | Docker Desktop belum jalan / PC baru nyala: tunggu, lalu `docker compose ps`; service yang tidak healthy → `docker compose logs <service>` |
| Undangan / reset password tidak sampai | `docker compose logs delivery-worker`; cek mailbox & password SMTP di `.env` |
| Backup gagal | jalankan manual `bash scripts/server-backup.sh` dan baca pesannya (disk penuh, drive tidak tercolok, Google Drive belum login) |
