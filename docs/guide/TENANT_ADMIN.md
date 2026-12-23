# Tenant Administrator (TENANT_ADMIN)

Mengelola akses user.

## Menu Anda

**Administration** (Administrasi)

- **Users** (User) — Undang user dan beri role.
- **Roles & Permissions** (Role & Izin) — Role dan siapa yang memegangnya.
- **Single-Operator Mode** (Mode Operator Tunggal) — Lihat apakah Supervisor sedang boleh menyetujui buatannya sendiri (D-167); hanya Supervisor yang mengubahnya.
- **Self-Approvals** (Persetujuan Sendiri) — Daftar keputusan Supervisor atas buatannya sendiri selama mode operator tunggal, untuk ditinjau.

## Langkah kerja

1. Administration → Users → **Invite** user (email) → setelah aktif, beri role sesuai tugasnya.
2. Administration → Roles & Permissions → lihat isi role dan siapa yang memegangnya.
3. Administration → Users → buka user → **Reset two-step sign-in** bila HP dan recovery code-nya hilang. Pastikan dulu orangnya sendiri yang meminta. Semua sesinya berakhir dan ia mendaftarkan HP baru saat login. Akun Anda sendiri direset administrator lain.
4. Pesan **Two-step sign-in locked** tentang user lain → hubungi orangnya. Bila bukan ia yang mengisi kode, minta ia mengganti password lewat **Forgot your password?** di halaman login, atau **Suspend** dulu di Administration → Users.

## Persetujuan

- Role Supervisor (SUP) untuk pemilik; role lain sesuai pekerjaan — satu orang boleh punya beberapa role.

Kembali ke [Panduan Pengguna](README.md).
