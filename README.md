# SIPJALIN Surakarta

Aplikasi pendataan titik dan tiang provider (utilitas telekomunikasi) di Kota Surakarta untuk Disperumkimtan. Publik dapat melihat statistik dan peta. Admin mengelola data, termasuk status izin setiap tiang.

![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php&logoColor=white) ![Laravel](https://img.shields.io/badge/Laravel-12-FF2D20?logo=laravel&logoColor=white) ![Vue](https://img.shields.io/badge/Vue-3-4FC08D?logo=vuedotjs&logoColor=white)

## Fitur

**Publik**

- Beranda: statistik, cakupan wilayah, data provider, dan status izin
- Peta (`/peta`): pin per titik dengan pengelompokan, filter wilayah, provider, jalan, status izin, dan kata kunci

**Admin**

- Dashboard ringkasan data
- Tambah, ubah, hapus, dan hapus massal titik beserta tiangnya
- Import Excel dengan pratinjau sebelum disimpan, dan export Excel
- Unduh backup database (`.sql`)
- Kelola pengguna (khusus `super_admin`)

Halaman admin hanya dapat dibuka oleh role `admin` dan `super_admin`.

## Teknologi

- Backend: PHP 8.2+, Laravel 12, Inertia 2, MySQL, PhpSpreadsheet
- Frontend: Vue 3, Vite 7, Tailwind CSS 3, Leaflet + markercluster, Unovis, TanStack Table, reka-ui
- Deploy: Docker (nginx, PHP-FPM, supervisor), GitHub Actions, GHCR

## Struktur data

```mermaid
erDiagram
    users |o--o{ titik : "menginput"
    titik ||--o{ tiang : "memiliki"
    titik {
        bigint id PK
        string kecamatan
        string kelurahan
        string sijali
        decimal x "longitude"
        decimal y "latitude"
        string foto "kode foto"
        date tgl_survey
        bigint id_user FK
    }
    tiang {
        bigint id PK
        bigint titik_id FK
        string n_provider
        boolean odp
        string status_izin
    }
```

Diagram hanya memuat kolom utama.

- Satu titik dapat memiliki banyak tiang. Satu tiang dimiliki satu provider.
- Dalam satu titik, nama provider tidak boleh berulang.
- Status izin disimpan per tiang. Nilai kosong berarti datanya belum ada, bukan tidak berizin.
- Menghapus titik ikut menghapus semua tiangnya.

| `status_izin` | Tampilan | Warna di peta |
| --- | --- | --- |
| `berizin` | Berizin | Hijau |
| `tidak_berizin` | Tidak Berizin | Merah |
| kosong (`NULL`) | Belum Ada Data Izin | Abu-abu |

Tabel `titik` sebelumnya bernama `providers`, dan `titik_id` sebelumnya `provider_id`. Route dan beberapa nama kelas masih memakai kata `provider`.

## Menjalankan di lokal

Kebutuhan: PHP 8.2+ (ekstensi `gd`, `zip`, `intl`, `pdo_mysql`), Composer, Node.js 20.19+, MySQL, dan `mysqldump` untuk fitur backup.

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
```

Buat database MySQL, isi `DB_DATABASE`, `DB_USERNAME`, dan `DB_PASSWORD` di `.env`, lalu:

```bash
php artisan migrate --seed
php artisan serve
npm run dev        # di terminal lain
```

Seeder membuat akun contoh untuk pengembangan (lihat `database/seeders/UserSeeder.php`), tanpa akun `super_admin`. Jangan pakai akun contoh di produksi. Data titik contoh bersifat opsional:

```bash
php artisan db:seed --class=ProviderSeeder
```

### Dengan Docker

Siapkan `.env.local` (salin dari `.env.example`), lalu:

```bash
docker compose -f docker-compose.local.yml up -d --build
docker compose -f docker-compose.local.yml exec app php artisan migrate --seed
```

Aplikasi tersedia di `http://localhost:8082`.

### Perintah make

| Perintah | Fungsi |
| --- | --- |
| `make dev` | Menjalankan Vite |
| `make ser` | Menjalankan server Laravel |
| `make run` | Build frontend |
| `make cln` | Membersihkan cache Laravel |
| `make db` | **Menghapus seluruh isi database**, lalu migrasi dan seed ulang |
| `make docs` | Membuat dokumentasi Swagger |

## Import Excel

Unduh template dari halaman admin provider. Isi data di sheet `Data`. Aturan lengkap ada di sheet `Petunjuk`.

| Kolom | Aturan |
| --- | --- |
| `KECAMATAN`, `KELURAHAN` | Wajib |
| `N_PROVIDER` | Wajib. Pisahkan dengan koma: `Link Net, Telkom` |
| `ODP` | Wajib untuk setiap provider: `Link Net Ada, Telkom Tidak Ada` |
| `X`, `Y` | Wajib. `X` = longitude, `Y` = latitude |
| `STATUS_IZIN` | Opsional: `Link Net Berizin, Telkom Tidak Berizin` |
| `TGL_SURVEY` | Opsional. Pakai `YYYY-MM-DD`. `12/10/2026` terbaca sebagai 10 Desember |
| `JML_TIANG` | Opsional. Jika diisi, harus sama dengan jumlah provider |

Titik dikenali dari `X` dan `Y` (6 desimal). Hasil pratinjau:

| Status | Arti |
| --- | --- |
| `baru` | Titik baru, akan disimpan |
| `timpa` | Titik sudah ada, hanya disimpan jika opsi timpa diaktifkan |
| `duplikat` | Koordinat berulang di file, dilewati |
| `error` | Data tidak valid, dilewati |

Baris `duplikat` dan `error` dapat diunduh untuk diperbaiki. Saat menimpa, sel opsional yang kosong umumnya tidak menghapus nilai lama. Pengecualiannya `PROVINSI` dan `KOTA`, yang diisi `Jawa Tengah` dan `Surakarta`. Tiang yang tidak disebut di file tidak dihapus.

Ukuran file maksimal 20 MB. Unduh backup sebelum import besar.

## Route utama

| Method | Path | Fungsi |
| --- | --- | --- |
| GET | `/` | Beranda |
| GET | `/peta` | Peta |
| GET | `/peta/titik` | Data titik peta (JSON, maksimal 3.000 titik per permintaan) |
| GET | `/admin/dashboard` | Dashboard |
| GET, POST, PUT/PATCH, DELETE | `/admin/provider` | Kelola titik dan tiang |
| GET | `/admin/provider/export` | Export Excel |
| GET | `/admin/provider/import/template` | Unduh template |
| POST | `/admin/provider/import/preview` | Periksa file import |
| POST | `/admin/provider/import/commit` | Simpan hasil import |
| GET | `/admin/provider/import/errors/{token}` | Unduh baris bermasalah |
| GET | `/admin/backup/database` | Unduh backup |
| GET, POST, PUT/PATCH, DELETE | `/admin/users` | Kelola pengguna (`super_admin`) |
| GET, PATCH, DELETE | `/profile` | Profil |

Daftar lengkap: `php artisan route:list`.

## Pengujian

```bash
composer test
```

Pengujian memakai SQLite di memori, sehingga memerlukan ekstensi `pdo_sqlite`. Beberapa test bawaan registrasi dan reset password saat ini gagal. Registrasi publik memang tidak memiliki route, dan tabel `password_reset_tokens` belum dibuat.

## Deploy

Push ke `main` menjalankan `.github/workflows/deploy.yml`:

1. Build image dan push ke GHCR.
2. Masuk ke server lewat SSH dan pull image terbaru.
3. Jalankan `php artisan migrate --force`. Jika gagal, deploy berhenti dan container lama tetap berjalan.
4. Ganti container dengan image baru.

Workflow tidak menjalankan test. Seeder tidak dijalankan saat deploy.

Secret GitHub Actions yang diperlukan: `VPS_HOST`, `VPS_USERNAME`, `VPS_SSH_KEY`, `VPS_PORT`, `GHCR_USERNAME`, `GHCR_TOKEN`.

Di server, `docker-compose.yml` dan `.env` produksi berada di `/var/www/provider`. Isi `APP_KEY`, kredensial database, `APP_ENV=production`, dan `APP_DEBUG=false`. Container memakai host network pada port 80.

## Dokumentasi lain

Folder `docs/` memuat catatan perubahan lama dan contoh file import. Sebagian catatan masih memakai nama tabel lama. Catatan SSO hanya referensi karena route SSO belum ada.
