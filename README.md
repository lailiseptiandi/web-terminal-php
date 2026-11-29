# web-terminal-php

Terminal web berbasis PHP untuk menjalankan perintah di server. Output CLI dari stdout dan stderr dikirim ke browser saat proses berjalan, lalu terminal menampilkan exit code. Contoh: `php migrate.php`, `php artisan migrate:status`, dan `composer install`.

## Menjalankan lokal

Butuh PHP 8.1+ dengan `proc_open`. Bash diperlukan untuk `skill.sh` dan mode Bash opsional.

```sh
cp .env.example .env
chmod 600 .env
php -r '$p = rtrim(fgets(STDIN), "\r\n"); echo password_hash($p, PASSWORD_DEFAULT), PHP_EOL;'
```

Ketik password untuk membuat hash, lalu salin seluruh hasilnya ke `TERMINAL_PASSWORD_HASH` di `.env`, termasuk semua karakter `$`. Nilai boleh diapit tanda kutip tunggal. Atur `TERMINAL_USERNAME` dan, bila perlu, path absolut `TERMINAL_WORKSPACE_ROOT` dan `TERMINAL_START_DIRECTORY`. Jangan commit `.env`.

```sh
bash skill.sh doctor
php -S 127.0.0.1:8080 -t public
```

Buka `http://127.0.0.1:8080/` dan login. Jalankan perintah server dari folder repo. Opsi `-t public` menyediakan halaman `/` dan menjaga `.env` di luar document root. `cd` menyimpan folder aktif dalam sesi; `Tab` melengkapi path direktori. `nano file` membuka editor browser. Ketik `help` untuk daftar perintah. Jika Composer atau Node belum ada, tersedia `composer portable-install` dan `node portable-install`; file hasil instalasi diabaikan oleh Git.

## Mode Bash

Mode bawaan menerima perintah CLI yang didukung, termasuk skrip `.php` di workspace. Aktifkan `TERMINAL_SHELL_MODE=1` untuk menjalankan perintah dengan Bash lewat `skill.sh`, termasuk pipe, redirection, dan `&&`:

```sh
php migrate.php 2>&1 | tee migrate.log
```

Bash membuat proses baru untuk tiap perintah. `cd` yang berdiri sendiri tetap menyimpan folder aktif di web, tetapi perubahan direktori di dalam rangkaian Bash dan `export` tidak bertahan ke perintah berikutnya. Input interaktif dan aplikasi seperti Vim atau Tinker memerlukan terminal SSH/PTY. Untuk exit code awal pada pipeline, gunakan `set -o pipefail` sebelum pipeline.

## Deploy ke server

Repo boleh publik; endpoint terminal sebaiknya tersedia hanya lewat HTTPS dan akses privat, misalnya VPN atau autentikasi tambahan dari reverse proxy. Jalankan sebagai user OS khusus tanpa hak root. Workspace membatasi navigasi dan editor web, tetapi bukan sandbox bagi proses: skrip PHP, hook Git, dan Bash berjalan dengan hak user server.

Simpan konfigurasi di luar document root dan set `TERMINAL_ENV_FILE` ke path absolutnya di environment worker PHP. Variabel environment langsung juga didukung dan mengalahkan nilai file. Jika memakai `.env` di folder aplikasi, pastikan server memblokir akses HTTP ke dotfiles; `.htaccess` yang disertakan memerlukan Apache 2.4 dengan override aktif. Tambahkan aturan setara pada Nginx. `TERMINAL_ALLOWED_IPS` opsional dan memeriksa alamat peer yang terlihat oleh PHP (`REMOTE_ADDR`).

Jika log baru masuk sekaligus di akhir, matikan buffering dan kompresi pada jalur PHP/FastCGI atau reverse proxy. Terminal menonaktifkan buffering di PHP dan mengirim `X-Accel-Buffering: no`, tetapi proxy masih bisa mengabaikannya. Aplikasi juga harus menulis atau flush log ke stdout/stderr; log yang hanya ditulis ke file tidak ikut ditampilkan. Proses web dibatasi 120 detik dan 50.000 byte output. Di Linux, `setsid` dan ekstensi POSIX membantu tombol Stop menghentikan seluruh grup proses.
