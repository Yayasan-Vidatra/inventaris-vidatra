# Runbook — Deploy Sumber PT Badak NGL + Metode Penomoran Manual

Runbook ini untuk men-deploy tiga migration ke production (production per 2026-12-02 berhenti di
`2026_10_16_100001`, jadi ketiganya `Pending` dan berjalan dalam satu jendela):

| Urutan | Migration | Isi |
|---|---|---|
| 1 | `2026_11_05_100000_create_asset_public_tokens_table` | tabel baru `asset_public_tokens` (token QR publik per aset; fitur halaman QR publik) |
| 2 | `2026_11_06_100000_add_pt_badak_ngl_to_asset_source` | menambah nilai ENUM `pt_badak_ngl` pada `assets.asset_source` dan `import_rows.asset_source_override` |
| 3 | `2026_11_07_100000_add_numbering_method_to_assets_table` | menambah `numbering_method`, `manual_code`, `sequence_no` nullable, mendefinisikan ulang kolom generated `asset_code`, `uq_assets_asset_code`, CHECK baru |

Detail perilaku API: `docs/api_convention.md` §17.5 dan §21.

> **Penting — DDL tidak atomik.** MySQL/MariaDB meng-commit setiap `ALTER TABLE` sendiri-sendiri.
> Migration ini **tidak** dibungkus transaksi dan **tidak bisa** dibatalkan otomatis bila gagal
> di tengah. Satu-satunya jalan pulang yang pasti adalah **backup yang sudah diverifikasi** (§2).

> **Diuji 2026-12-02 di MariaDB 10.11.20 dengan salinan production** (dump cPanel database
> production, 410 aset, restore ke database ber-default `latin1` seperti production,
> driver `mysql`). Ketiga migration, validasi §5, rollback §7 (ketiganya) dan migrate ulang
> **lulus**; `asset_code` 410 aset identik di setiap langkah; tidak ada tabel/kolom latin1. Import
> SMA (209 aset) dan smoke test juga lulus. Full test suite di MariaDB: 1850 lulus, 1 skip, 1 gagal
> — satu test yang mencocokkan teks pesan CHECK khas MySQL; test itu kini memeriksa errno
> (3819 MySQL / 4025 MariaDB) dan nama constraint. Rincian: §1.1.

---

## 0. Ringkasan urutan

1. Uji di salinan production (§1) — wajib sekali sebelum deploy pertama (selesai 2026-12-02).
2. Maintenance mode (§3).
3. Backup cPanel + verifikasi file + uji restore lokal (§2).
4. Deploy kode **beserta** `public/build` hasil `npm run build` (§4).
5. `php artisan migrate --step --force` — tiap migration mendapat batch sendiri (§4).
6. Validasi schema (§5) dan smoke test **tanpa label/QR** (§6).
7. Keluar dari maintenance mode.

Import SMA (Jendela 2) adalah jendela maintenance terpisah dengan backup sendiri; label/QR pertama
kali diuji di sana (§6).

Kode baru dan migration harus masuk **dalam satu jendela maintenance**: kode baru menulis kolom
`numbering_method` / `manual_code`, sehingga tanpa migration setiap simpan aset gagal
("Unknown column"). Sebaliknya migration numbering tidak boleh dijalankan dengan kode lama:
`up()` dan `down()`-nya memakai `App\Enums\NumberingMethod`, yang hanya ada di kode baru.
Begitu pula label dan halaman QR publik di kode baru membutuhkan tabel `asset_public_tokens`
(migration 2026_11_05).

---

## 1. Uji wajib di salinan production (sebelum deploy pertama)

Jalankan pada **salinan** database production, di versi server yang sama (MariaDB 10.11 bila
production MariaDB). Jangan pakai database production.

1. Restore backup production terbaru ke database salinan.
2. `php artisan migrate --step` dengan `.env` yang menunjuk ke salinan.
3. Periksa:
   - Ketiga migration selesai tanpa error; pemeriksaan per baris `id → asset_code` di dalam
     migration tidak melempar exception.
   - Kolom generated `asset_code` dengan `CASE`, `DROP CONSTRAINT` / `ADD CHECK`, dan unique
     index pada kolom generated diterima server.
   - Validasi schema §5 lulus.
   - Kueri generator: buat 1 aset otomatis dan 1 batch 2 unit lewat aplikasi — berhasil, nomor
     berurutan.
   - Revert mutasi klasifikasi aset otomatis berhasil (memakai `SELECT EXISTS(… FOR UPDATE)`;
     audit F-01: sintaks ini belum terbukti di MariaDB 10.11).
   - Collation production: kesetaraan `É-1` = `E-1`, `abc` = `ABC`, perilaku spasi di akhir
     (PAD SPACE) sesuai `docs/api_convention.md` §21.1.
   - Create manual dan otomatis bersamaan (dua sesi), batch 99 unit bersamaan dengan create
     tunggal: tidak ada 500, tidak ada nomor ganda; paling buruk 409/422.
4. Rollback berurutan (§7) di salinan: numbering ditolak saat ada aset manual; berhasil saat
   tidak ada, dan `asset_code` semua baris kembali identik.
5. Catat versi server (`SELECT VERSION()`), hasil, dan waktu eksekusi migration (untuk
   memperkirakan lama maintenance).

### 1.1 Hasil gladi 2026-12-02 (MariaDB 10.11.20, salinan production)

Lingkungan: MariaDB 10.11.20 lokal (port terpisah), server dan database default
`latin1` / `latin1_swedish_ci` seperti production, `sql_mode` default 10.11
(`STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION`),
Laravel `DB_CONNECTION=mysql` dengan charset/collation default config (`utf8mb4` /
`utf8mb4_unicode_ci`). Data: dump cPanel production (410 aset, 8 di Trash, 394 import_rows,
32 mutation_logs, 15 ruangan, 21 tabel).

| Langkah | Waktu terukur | Hasil |
|---|---|---|
| migrate 2026_11_05 | 61 ms | batch sendiri; `asset_public_tokens` InnoDB utf8mb4_unicode_ci |
| migrate 2026_11_06 | 62 ms | enum 7 nilai di kedua kolom |
| migrate 2026_11_07 | 486 ms | §5 lulus; `id → asset_code` 410 baris identik |
| rollback 2026_11_07 | 329 ms | definisi lama kembali; `asset_code` identik |
| rollback 2026_11_06 | 190 ms | enum 6 nilai |
| rollback 2026_11_05 | 60 ms | tabel di-drop (tabel kosong) |
| migrate ulang (3 migration) | ±0,6 s | schema identik dengan migrate pertama |
| backup `mariadb-dump` (opsi §2) | 0,4 s | file ±0,8 MB; uji restore ±2 s |
| import SMA: staging AC / LCD | 2,3 s / 1,2 s | 185 / 24 valid, 0 warning/error/duplikat |
| promosi AC / LCD | 1,8 s / 0,8 s | 410 → 619 aset; 410 aset lama tidak berubah |

Setelah rollback ketiganya, schema sama dengan sebelum migrate; satu-satunya selisih di
`SHOW CREATE TABLE assets` adalah **urutan** `chk_assets_sequence_no_not_empty` (pindah ke akhir
karena di-drop lalu ditambah ulang) — isinya sama.

Perbedaan MariaDB vs MySQL yang terlihat (tidak mempengaruhi aplikasi):

- Pelanggaran CHECK: MariaDB errno **4025** `CONSTRAINT \`<nama>\` failed for …`, MySQL errno
  **3819** `Check constraint '<nama>' is violated`. Aplikasi tidak memetakan kode ini (validasi
  request menolak lebih dulu); kode yang dipetakan (1062, 1213, 1205) sama di keduanya.
- Kolom JSON tampil sebagai `longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin` + CHECK
  `json_valid(...)` (alias JSON MariaDB) — normal, sudah begitu di production.
- Generated column dengan `CASE`, `DROP CONSTRAINT` / `ADD CHECK`, unique index pada kolom
  generated, `SELECT EXISTS(… FOR UPDATE)` (revert), dan collation (`É-1` = `E-1`, `abc` = `ABC`,
  spasi di akhir diabaikan) berperilaku sama.

Perkiraan durasi maintenance (waktu migrate/import dapat diabaikan; yang dominan langkah manual):

- **Jendela 1** (deploy + migrate): **45–60 menit** — backup cPanel + unduh 3–5 menit, verifikasi
  file + uji restore lokal 5–10 menit, upload kode + build + composer + clear cache 10–20 menit,
  migrate < 5 detik, validasi §5 + smoke test §6 10–15 menit.
- **Jendela 2** (import SMA): **60–90 menit** — backup + verifikasi 10–15 menit, 53 ruangan lewat
  UI 25–35 menit, upload/pratinjau/promosi 10 menit, verifikasi + uji label/QR 15–20 menit.

---

## 2. Backup yang wajib diverifikasi

Backup dibuat **setelah** maintenance mode aktif (tidak ada penulisan baru) dan **sebelum**
kode baru / migration apa pun. Aturan yang sama berlaku untuk backup sebelum Jendela 2 (import
SMA) dan sebelum rollback.

### 2.1 Cara membuat backup — wajib salah satu

1. **cPanel → Backup → Download a MySQL Database Backup** → pilih database production. Hasilnya
   `<db>.sql.gz` yang dibuat `mariadb-dump`/`mysqldump` (header `-- MariaDB dump …`).
2. Bila ada Terminal/SSH:
   ```bash
   mysqldump --single-transaction --routines --triggers --events --hex-blob \
     --default-character-set=utf8mb4 -u <user> -p <db_production> | gzip > backup_<db>_<YYYYMMDD_HHMM>.sql.gz
   ```

> **DILARANG: Export phpMyAdmin sebagai backup untuk rollback.** Terbukti pada gladi 2026-12-02:
> export phpMyAdmin (5.2.3) dari production menghilangkan **opsi tabel** (`ENGINE`,
> `DEFAULT CHARSET`, `COLLATE`) **dan semua named CHECK constraint** pada `assets`,
> `asset_photos`, dan `mutation_logs` (tabel yang memiliki named CHECK). Karena default database
> production `latin1`, restore file itu membuat ketiga tabel menjadi latin1 dan gagal memasang
> foreign key (`errno: 150`); kalaupun dipaksa, tabel inti kehilangan CHECK-nya. Export
> phpMyAdmin hanya boleh dipakai untuk daftar pembanding (CSV), bukan untuk pemulihan.

### 2.2 Verifikasi file backup (di laptop, Git Bash) — semua wajib, catat hasilnya

```bash
F=backup_<db>_<YYYYMMDD_HHMM>.sql.gz
sha256sum $F
gzip -t $F && echo gzip_ok
zcat $F | head -3 | grep -E 'MariaDB dump|mysqldump'     # alat pembuat (bukan phpMyAdmin)
zcat $F | tail -1                                         # -- Dump completed on …
zcat $F | grep -c '^CREATE TABLE'                         # 21 sebelum Jendela 1, 22 sesudahnya
zcat $F | grep -cE '^\) ENGINE=InnoDB.*DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'   # = jumlah tabel
zcat $F | grep -o 'CONSTRAINT `chk_[a-z_]*`' | sort       # 6 sebelum Jendela 1, 7 sesudahnya
zcat $F | grep -E '^(CREATE DATABASE|USE )'               # harus kosong
```

Named CHECK yang wajib ada: `chk_assets_sequence_no_not_empty`, `chk_assets_asset_year_range`,
`chk_assets_quantity_one`, `chk_asset_photos_slot`, `chk_mutation_logs_from_room_location`,
`chk_mutation_logs_to_room_location`; sesudah Jendela 1 ditambah `chk_assets_numbering_consistent`.
Satu saja tidak cocok → backup tidak sah; buat ulang sebelum melanjutkan.

### 2.3 Uji restore ke MariaDB lokal (versi sama dengan production)

Membuat database `<db>_verify` di shared hosting tidak praktis, jadi uji restore dilakukan di
MariaDB 10.11 lokal (port terpisah, data dir terpisah), ke database ber-default `latin1` seperti
production:

```bash
M="mariadb -h127.0.0.1 -P3307 -uroot"
$M -e "CREATE DATABASE prod_verify DEFAULT CHARACTER SET latin1 COLLATE latin1_swedish_ci"
zcat $F | $M prod_verify
$M -N prod_verify -e "
  SELECT COUNT(*) FROM assets;                                  -- termasuk aset di Trash
  SELECT COUNT(*) FROM assets WHERE deleted_at IS NOT NULL;
  SELECT COUNT(*) FROM import_rows;
  SELECT COUNT(*) FROM mutation_logs;
  SELECT COUNT(*) FROM migrations;
  SELECT MAX(id) FROM assets;
  SELECT COUNT(*) FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE();  -- 10 / 11
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND CHARACTER_SET_NAME = 'latin1';                            -- 0"
$M -e "DROP DATABASE prod_verify"
```

Angka harus sama persis dengan kueri yang sama di production (phpMyAdmin, hanya baca). Jumlah
CHECK di `information_schema` = 6 named + 4 `json_valid` (10), sesudah Jendela 1 menjadi 11.

### 2.4 Lain-lain

1. Simpan juga `SHOW CREATE TABLE assets;` dan `SHOW CREATE TABLE import_rows;` dari production
   (pembanding untuk pemulihan §8), serta `SELECT id, asset_code, sequence_no FROM assets ORDER BY id`.
2. Simpan backup di luar server aplikasi (laptop + satu salinan lain).

File foto aset (`storage`) tidak disentuh migration ini, tetapi ikut backup rutin seperti biasa.

---

## 3. Maintenance mode

```bash
php artisan down --retry=60
```

- Aktifkan **sebelum** backup dan biarkan aktif sampai §5 dan §6 lulus.
- Maintenance mode juga menutup celah waktu di `down()` numbering antara pengecekan
  "ada aset manual?" dan DDL (audit F-23), serta mencegah import/promosi berjalan saat
  `ALTER TABLE` mengunci tabel.
- Pastikan tidak ada queue worker / scheduler yang menulis ke `assets` atau `import_rows`
  selama jendela ini.

---

## 4. Deploy kode dan migration

1. Deploy source code versi baru.
2. Deploy `public/build` hasil `npm run build` dari versi yang sama (frontend baru dibutuhkan
   untuk pilihan metode penomoran, penghitung karakter, dan pesan import).
3. `composer install --no-dev --optimize-autoloader` (bila dependensi berubah).
4. `php artisan config:clear && php artisan route:clear && php artisan view:clear`
   (view label berubah — cache view lama harus dibuang).
5. Cek dulu: `php artisan migrate:status` — hanya tiga migration di atas yang `Pending`
   (2026_11_05, 2026_11_06, 2026_11_07).
6. Jalankan **dengan `--step`**:
   ```bash
   php artisan migrate --step --force
   ```
   `--step` memberi tiap migration batch sendiri, sehingga rollback nanti bisa per migration
   (§7). Tanpa `--step` ketiganya masuk satu batch dan `migrate:rollback` biasa akan mencoba
   membatalkan ketiganya sekaligus (lihat §7, larangan).
7. Bila ada error: **jangan jalankan ulang** begitu saja — ikuti §8.

---

## 5. Validasi schema setelah migration

Semua kueri di bawah hanya membaca. Jalankan di production setelah §4.

```sql
-- 1) Kolom baru dan sequence_no nullable
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, CHARACTER_SET_NAME, COLLATION_NAME
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assets'
  AND COLUMN_NAME IN ('numbering_method','manual_code','sequence_no','asset_code','asset_source');
--   numbering_method  enum('automatic','manual')  NO   automatic
--   manual_code       varchar(40)                 YES  NULL   (collation = kolom kode lain)
--   sequence_no       varchar(10)                 YES
--   asset_code        varchar(40)                 (generated)
--   asset_source      enum(… ,'pt_badak_ngl')      NO   belum_diberi_keterangan

-- 2) asset_code tetap STORED GENERATED dengan CASE
SELECT EXTRA, GENERATION_EXPRESSION FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assets' AND COLUMN_NAME = 'asset_code';
--   EXTRA berisi STORED GENERATED; ekspresi: CASE WHEN numbering_method = 'manual'
--   THEN manual_code ELSE concat_ws('.', rtrim(location_code), …) END

-- 3) Unique index nomor aset
SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assets'
  AND INDEX_NAME IN ('uq_assets_asset_code','uq_assets_number');
--   uq_assets_asset_code: NON_UNIQUE = 0 pada asset_code; uq_assets_number tidak berubah

-- 4) CHECK constraint
SELECT CONSTRAINT_NAME, CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
WHERE CONSTRAINT_SCHEMA = DATABASE()
  AND CONSTRAINT_NAME IN ('chk_assets_sequence_no_not_empty','chk_assets_numbering_consistent');

-- 5) Data tidak berubah
SELECT COUNT(*) FROM assets;                                         -- = angka backup
SELECT COUNT(*) FROM assets WHERE numbering_method <> 'automatic';   -- = 0
SELECT COUNT(*) FROM assets WHERE manual_code IS NOT NULL;           -- = 0
SELECT COUNT(*) FROM assets WHERE asset_code IS NULL OR sequence_no IS NULL;  -- = 0

-- 6) Migration tercatat, masing-masing batch sendiri
SELECT migration, batch FROM migrations ORDER BY id DESC LIMIT 3;

-- 7) Charset/collation: default database production latin1, tetapi semua tabel dan kolom teks
--    harus utf8mb4_unicode_ci (Laravel menulis charset/collation config di setiap CREATE TABLE)
SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND (TABLE_COLLATION <> 'utf8mb4_unicode_ci' OR ENGINE <> 'InnoDB');
--   0 baris (22 tabel, termasuk asset_public_tokens)
SELECT TABLE_NAME, COLUMN_NAME, CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND COLLATION_NAME IS NOT NULL AND COLLATION_NAME <> 'utf8mb4_unicode_ci';
--   hanya 4 baris, dan itu NORMAL: kolom JSON MariaDB (longtext utf8mb4_bin + CHECK json_valid)
--   import_rows.raw_payload, import_rows.validation_messages,
--   mutation_logs.before_snapshot, mutation_logs.after_snapshot
--   Kolom latin1 apa pun = BERHENTI (cek DB_CHARSET/DB_COLLATION di .env).
```

Untuk pemeriksaan paling ketat, bandingkan `SELECT id, asset_code, sequence_no FROM assets
ORDER BY id` dari production dengan hasil yang sama dari database verifikasi backup (§2)
— harus identik baris per baris. (Migration sendiri sudah melakukan perbandingan ini dan
melempar exception bila ada selisih.)

---

## 6. Smoke test sebelum `php artisan up`

> **Keputusan (2026-12-02): uji label/QR TIDAK dilakukan di Jendela 1.** Mencetak satu label
> pun membuat baris di `asset_public_tokens`, dan sejak itu rollback 2026_11_05 tertutup (§7).
> Smoke test Jendela 1 juga tidak menyimpan data apa pun (tidak membuat aset otomatis/manual),
> agar seluruh rollback §7 tetap terbuka sampai Jendela 2.

### 6.1 Smoke test Jendela 1 (tanpa menyimpan, tanpa label/QR)

Dengan akun admin (maintenance secret):

1. Login berhasil.
2. Daftar Inventaris terbuka; filter lokasi dan sort Nomor Urut berjalan; sumber
   "PT Badak NGL" muncul di pilihan filter.
3. Detail satu aset lama terbuka (nomor, ruangan, sumber, riwayat).
4. Form Tambah Aset terbuka: pilihan metode penomoran (Otomatis/Manual), penghitung karakter
   nomor manual, sumber PT Badak NGL — **tutup tanpa menyimpan**.
5. Laporan / Dashboard terbuka (legenda PT Badak NGL); Laporan PDF dapat dibuka.

**Jangan** mencetak label, membuka QR, membuat aset, atau mengimpor di Jendela 1. Lalu
`php artisan up` (atau langsung lanjut Jendela 2 dengan backup baru).

### 6.2 Uji label/QR — pertama kali di Jendela 2

Setelah import SMA terverifikasi: cetak label satu aset SMA (ukuran kecil) dan satu aset lama,
buka QR-nya (`/q/<token>`) — halaman publik tampil tanpa catatan dan tanpa sumber; token yang
tidak dikenal → 404. Export Excel → kolom W/X terisi.

Uji aset **manual** (tambah, label kecil/sedang/besar, cetak nyata) hanya di salinan lokal (§1),
bukan di production: aset manual, walau di Trash, memblokir rollback numbering (§7).

---

## 7. Rollback — ketergantungan dan urutan

### Larangan

- **Jangan** menjalankan `php artisan migrate:rollback` biasa sebelum memeriksa prasyarat di
  bawah. Bila migration berada di satu batch, rollback menjalankan `down()` numbering
  lebih dulu (berhasil), lalu `down()` PT Badak NGL atau public token bisa **menolak** — schema
  tertinggal setengah jalan, sementara kode yang ter-deploy masih membutuhkan kolom numbering.
- **Jangan** `migrate:fresh`, `migrate:refresh`, atau `migrate:reset` di production.
- **Jangan** menghapus, mengosongkan, atau mengubah aset manual menjadi otomatis lewat SQL
  agar rollback bisa jalan. Nomor manual tidak pernah dikonversi otomatis.

### Prasyarat (kueri baca saja)

```sql
-- numbering: rollback DITOLAK bila > 0 (aset di Trash ikut dihitung)
SELECT COUNT(*) FROM assets WHERE numbering_method = 'manual';

-- PT Badak NGL: rollback DITOLAK bila salah satu > 0
SELECT COUNT(*) FROM assets WHERE asset_source = 'pt_badak_ngl';               -- termasuk Trash
SELECT COUNT(*) FROM import_rows WHERE asset_source_override = 'pt_badak_ngl';
-- baris staging yang masih bisa dipromosikan dengan SUMBER PT Badak NGL:
SELECT COUNT(*) FROM import_rows r JOIN import_batches b ON b.id = r.import_batch_id
WHERE b.status IN ('validated','partially_imported','imported')
  AND r.promoted_asset_id IS NULL AND r.validation_status IN ('valid','warning')
  AND JSON_UNQUOTE(JSON_EXTRACT(r.raw_payload, '$.parsed.asset_source')) = 'pt_badak_ngl';

-- public token (2026_11_05): rollback DITOLAK bila > 0
SELECT COUNT(*) FROM asset_public_tokens;
```

> **Mencetak satu label pun menutup rollback 2026_11_05.** Setiap cetak label (tunggal maupun
> batch) membuat token QR permanen untuk aset itu di `asset_public_tokens`; token itu mungkin
> sudah tertempel di barang, jadi `down()` menolak men-drop tabel yang berisi token. Karena itu
> label/QR tidak diuji di Jendela 1 (§6). Setelah label pertama dicetak, mundur ke sebelum
> deploy hanya lewat restore backup (§8.3).

### Urutan

1. Maintenance mode (§3) dan **backup baru yang diverifikasi** (§2) — data sejak deploy ikut.
2. Kode baru **tetap ter-deploy** selama rollback migration (`down()` numbering memakai
   `App\Enums\NumberingMethod` dari kode baru).
3. `php artisan migrate:status` — pastikan ketiga migration ada di batch berbeda (hasil `--step`).
4. Numbering dulu: prasyarat = 0 aset manual, lalu
   `php artisan migrate:rollback --step=1 --force`. Jalankan §5 versi lama (asset_code lama,
   tanpa `numbering_method`).
5. PT Badak NGL: prasyarat ketiga kueri = 0, lalu `php artisan migrate:rollback --step=1 --force`.
6. Public token: prasyarat `asset_public_tokens` kosong, lalu
   `php artisan migrate:rollback --step=1 --force`.
7. Baru deploy kode lama + `public/build` lama, clear cache (§4 langkah 4), smoke test, `up`.

Diuji di gladi 2026-12-02 (MariaDB 10.11.20): langkah 4–6 masing-masing 329 / 190 / 60 ms,
tanpa error; `asset_code` identik; migrate ulang menghasilkan schema yang sama.

Bila prasyarat tidak terpenuhi (sudah ada aset manual / PT Badak NGL / token QR), rollback migration
**tidak dilakukan**. Pilihannya: perbaikan maju (fix forward) dengan schema tetap, atau
restore backup sebelum deploy — yang membuang semua data sejak deploy — hanya dengan
persetujuan eksplisit.

Kode lama di atas schema baru **tidak** aman sebagai jalan pintas: kode lama tidak mengenal
`pt_badak_ngl` (aset dengan sumber itu gagal dibaca) dan menganggap `sequence_no` selalu
terisi (aset manual).

---

## 8. Pemulihan bila migration gagal di tengah

Tetap dalam maintenance mode. **Jangan** menjalankan `migrate` ulang sebelum keadaan schema
diketahui. Simpan pesan error lengkap dan `SHOW CREATE TABLE assets;`.

### 8.1 PT Badak NGL (`2026_11_06_100000`)

Dua `ALTER` terpisah, tetapi migration idempoten per kolom (hanya mengubah kolom yang masih
di keadaan lama, dan menolak keadaan yang tidak dikenal). Bila gagal setelah ALTER pertama:
perbaiki penyebab, lalu `php artisan migrate --step --force` lagi — kolom yang sudah baru
dilewati. Bila guard menolak karena definisi kolom tidak dikenal: restore backup (§8.3).

### 8.2 Numbering (`2026_11_07_100000`)

Tentukan titik berhenti:

```sql
SELECT COLUMN_NAME, IS_NULLABLE, EXTRA FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assets'
  AND COLUMN_NAME IN ('numbering_method','manual_code','sequence_no','asset_code');
SELECT INDEX_NAME FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assets' AND INDEX_NAME = 'uq_assets_asset_code';
SELECT CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS
WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME LIKE 'chk_assets_%';
SELECT * FROM migrations WHERE migration = '2026_11_07_100000_add_numbering_method_to_assets_table';
```

| Keadaan | Arti | Tindakan |
|---|---|---|
| Kolom baru belum ada, migration tidak tercatat | gagal sebelum DDL pertama (mis. guard collation) | tidak ada yang berubah; perbaiki penyebab, jalankan lagi |
| `numbering_method`/`manual_code` ada, `asset_code` masih yang lama | gagal setelah langkah 1 | menjalankan ulang **ditolak** oleh guard; restore backup (§8.3) |
| `asset_code` atau `uq_assets_asset_code` **tidak ada** | gagal di tengah DDL — aplikasi tidak bisa berjalan | restore backup (§8.3) |
| Semua kolom/index/CHECK baru ada, migration **tidak** tercatat | DDL selesai, tetapi pemeriksaan identitas atau backfill melempar exception | ada `asset_code` yang berbeda dari sebelumnya — **jangan** catat migration secara manual; restore backup (§8.3), selidiki di salinan |

Jangan menyelesaikan DDL sisa secara manual di production atau menyisipkan baris ke tabel
`migrations` dengan tangan: pemeriksaan identitas per baris di migration adalah satu-satunya
bukti bahwa tidak ada nomor aset yang berubah.

### 8.3 Restore dari backup

1. Tetap maintenance mode.
2. Kembalikan kode ke versi lama **atau** biarkan kode baru tetapi jangan `up` (kode baru
   butuh schema baru).
3. Pastikan file backup lulus verifikasi §2.2 (dari cPanel/mysqldump, **bukan** export
   phpMyAdmin).
4. Restore **tanpa DROP DATABASE** (di cPanel user database biasanya tidak boleh membuat/men-drop
   database; database production juga ber-default `latin1`, jadi jangan membuatnya ulang).
   Dump cPanel/mysqldump hanya berisi `DROP TABLE IF EXISTS` untuk tabel yang ada **di dalam
   dump**. Tabel yang dibuat sesudah backup — `asset_public_tokens` bila backup diambil sebelum
   Jendela 1 — **tertinggal**, sementara `migrations` hasil restore menganggap 2026_11_05
   `Pending`; `migrate` berikutnya lalu gagal "table already exists" (terbukti di gladi).
   Karena itu, drop dulu tabel yang tidak ada di dump:
   ```sql
   -- phpMyAdmin (tab SQL) atau mysql di Terminal, pada database production:
   SET FOREIGN_KEY_CHECKS = 0;
   DROP TABLE IF EXISTS asset_public_tokens;   -- + tabel lain yang tidak ada di file backup
   SET FOREIGN_KEY_CHECKS = 1;
   ```
   Bandingkan daftar `SHOW TABLES` dengan `zcat <backup> | grep '^CREATE TABLE'` untuk memastikan
   tidak ada tabel lain yang tersisa. Lalu import:
   ```bash
   # Terminal:
   zcat backup_<db>_<YYYYMMDD_HHMM>.sql.gz | mysql -u <user> -p <db_production>
   # tanpa Terminal: phpMyAdmin → database production → Import → file .sql.gz
   #   (perhatikan batas ukuran upload; file production ±60 KB terkompresi)
   ```
5. Ulangi kueri verifikasi §2.3 di production — angka harus sama dengan sebelum deploy; jumlah
   tabel = jumlah `CREATE TABLE` di file; 6 named CHECK; tidak ada kolom latin1.
6. `php artisan migrate:status` — migration sesudah backup kembali `Pending`.
7. Deploy kode lama + build lama, clear cache, `up`. Selidiki penyebab di salinan (§1) sebelum
   mencoba lagi.

---

## 9. Keterbatasan yang diketahui

- Diuji 2026-12-02 di MariaDB 10.11.20 dengan salinan production (§1.1): migrate, validasi,
  rollback ketiga migration, migrate ulang, dan import SMA lulus; full test suite lulus kecuali
  satu test pesan CHECK (sudah disesuaikan, lihat header). Yang belum
  diuji di MariaDB: create manual/otomatis bersamaan dari dua sesi (§1 butir 3, terakhir) dan
  cetak label nyata di printer.
- Backup untuk rollback hanya dari cPanel "Download a MySQL Database Backup" atau mysqldump;
  export phpMyAdmin kehilangan opsi tabel dan named CHECK (§2.1).
- Label manual memakai DejaVu Sans Mono Bold. Validasi hanya menerima karakter yang punya
  glyph di file font itu (`resources/data/label-font-glyphs.json`, dibuat dari file TTF yang
  dipakai dompdf). **Setelah upgrade dompdf** jalankan `php artisan inventory:label-font-glyphs`
  — bila gagal, jalankan dengan `--write`, tinjau diff-nya, dan deploy bersama kode.
- Nomor manual panjang: 20–29 karakter cetak di ukuran sedang/besar; 30–40 karakter di ukuran
  **besar** (label kecil hanya ±4,1 pt, dua baris). Ukuran bawaan (kecil) dan dimensi label
  tidak diubah sampai ada uji cetak nyata — tabel lengkap di `docs/api_convention.md` §21.7.
- Keunikan nomor mengikuti collation kolom (case- dan accent-insensitive). Mengubahnya adalah
  keputusan terpisah (lihat `docs/api_convention.md` §21.1).
