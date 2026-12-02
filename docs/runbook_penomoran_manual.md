# Runbook — Deploy Sumber PT Badak NGL + Metode Penomoran Manual

Runbook ini untuk men-deploy dua perubahan schema yang saling berkaitan ke production:

| Urutan | Migration | Isi |
|---|---|---|
| 1 | `2026_11_06_100000_add_pt_badak_ngl_to_asset_source` | menambah nilai ENUM `pt_badak_ngl` pada `assets.asset_source` dan `import_rows.asset_source_override` |
| 2 | `2026_11_07_100000_add_numbering_method_to_assets_table` | menambah `numbering_method`, `manual_code`, `sequence_no` nullable, mendefinisikan ulang kolom generated `asset_code`, `uq_assets_asset_code`, CHECK baru |

Detail perilaku API: `docs/api_convention.md` §17.5 dan §21.

> **Penting — DDL tidak atomik.** MySQL/MariaDB meng-commit setiap `ALTER TABLE` sendiri-sendiri.
> Migration ini **tidak** dibungkus transaksi dan **tidak bisa** dibatalkan otomatis bila gagal
> di tengah. Satu-satunya jalan pulang yang pasti adalah **backup yang sudah diverifikasi**.

> **MariaDB 10.11 belum diuji.** Kode dan migration baru diuji di MySQL 8.4.3 (lokal). Jangan
> deploy ke server MariaDB sebelum §1 selesai di salinan database production.

---

## 0. Ringkasan urutan

1. Uji di salinan production (§1) — wajib sekali sebelum deploy pertama.
2. Maintenance mode (§3).
3. Backup + verifikasi backup (§2).
4. Deploy kode **beserta** `public/build` hasil `npm run build` (§4).
5. `php artisan migrate --step --force` — tiap migration mendapat batch sendiri (§4).
6. Validasi schema (§5) dan smoke test (§6).
7. Keluar dari maintenance mode.

Kode baru dan migration harus masuk **dalam satu jendela maintenance**: kode baru menulis kolom
`numbering_method` / `manual_code`, sehingga tanpa migration setiap simpan aset gagal
("Unknown column"). Sebaliknya migration numbering tidak boleh dijalankan dengan kode lama:
`up()` dan `down()`-nya memakai `App\Enums\NumberingMethod`, yang hanya ada di kode baru.

---

## 1. Uji wajib di salinan production (sebelum deploy pertama)

Jalankan pada **salinan** database production, di versi server yang sama (MariaDB 10.11 bila
production MariaDB). Jangan pakai database production.

1. Restore backup production terbaru ke database salinan.
2. `php artisan migrate --step` dengan `.env` yang menunjuk ke salinan.
3. Periksa:
   - Kedua migration selesai tanpa error; pemeriksaan per baris `id → asset_code` di dalam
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

---

## 2. Backup yang wajib diverifikasi

Backup dibuat **setelah** maintenance mode aktif (tidak ada penulisan baru) dan **sebelum**
kode baru / migration apa pun.

```bash
mysqldump --single-transaction --routines --triggers --events --hex-blob \
  --default-character-set=utf8mb4 -u <user> -p <db_production> > backup_<db>_<YYYYMMDD_HHMM>.sql
```

Verifikasi (semua wajib, catat hasilnya):

1. File backup tidak kosong dan diakhiri `-- Dump completed`.
2. Restore ke database **lain** (mis. `<db>_verify`) dan bandingkan dengan production:
   ```sql
   SELECT COUNT(*) FROM assets;               -- termasuk aset di Trash
   SELECT COUNT(*) FROM assets WHERE deleted_at IS NOT NULL;
   SELECT COUNT(*) FROM import_rows;
   SELECT COUNT(*) FROM mutation_logs;
   SELECT COUNT(*) FROM migrations;
   SELECT MAX(id) FROM assets;
   ```
   Angka harus sama persis.
3. Simpan juga `SHOW CREATE TABLE assets;` dan `SHOW CREATE TABLE import_rows;` dari production
   (pembanding untuk pemulihan §8).
4. Simpan backup di luar server aplikasi. Hapus database `<db>_verify` setelah selesai.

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
5. Cek dulu: `php artisan migrate:status` — hanya dua migration di atas yang `Pending`.
6. Jalankan **dengan `--step`**:
   ```bash
   php artisan migrate --step --force
   ```
   `--step` memberi tiap migration batch sendiri, sehingga rollback nanti bisa per migration
   (§7). Tanpa `--step` keduanya masuk satu batch dan `migrate:rollback` biasa akan mencoba
   membatalkan keduanya sekaligus (lihat §7, larangan).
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
SELECT migration, batch FROM migrations ORDER BY id DESC LIMIT 2;
```

Untuk pemeriksaan paling ketat, bandingkan `SELECT id, asset_code, sequence_no FROM assets
ORDER BY id` dari production dengan hasil yang sama dari database verifikasi backup (§2)
— harus identik baris per baris. (Migration sendiri sudah melakukan perbandingan ini dan
melempar exception bila ada selisih.)

---

## 6. Smoke test sebelum `php artisan up`

Dengan akun admin (maintenance secret atau dari server):

1. Daftar Inventaris terbuka; sort Nomor Urut berjalan.
2. Tambah 1 aset **otomatis** → nomor berikutnya sesuai pola lama.
3. Tambah 1 aset **manual** (mis. `TEST-MANUAL-<tanggal>`) → tersimpan, badge "Manual".
4. Cetak label aset manual itu ukuran kecil, sedang, dan besar; periksa hasil cetak nyata
   (nomor 40 karakter di ukuran besar adalah ukuran yang direkomendasikan).
5. Export Excel → kolom W/X terisi.
6. Hapus aset uji ke Trash bila tidak dibutuhkan. **Catatan:** aset manual, walau di Trash,
   memblokir rollback numbering (§7). Bila rollback mungkin dibutuhkan dalam waktu dekat,
   lakukan uji manual hanya di salinan (§1), bukan di production.

Lalu `php artisan up`.

---

## 7. Rollback — ketergantungan dan urutan

### Larangan

- **Jangan** menjalankan `php artisan migrate:rollback` biasa sebelum memeriksa prasyarat di
  bawah. Bila kedua migration berada di satu batch, rollback menjalankan `down()` numbering
  lebih dulu (berhasil), lalu `down()` PT Badak NGL bisa **menolak** — schema tertinggal
  setengah jalan, sementara kode yang ter-deploy masih membutuhkan kolom numbering.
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
```

### Urutan

1. Maintenance mode (§3) dan **backup baru yang diverifikasi** (§2) — data sejak deploy ikut.
2. Kode baru **tetap ter-deploy** selama rollback migration (`down()` numbering memakai
   `App\Enums\NumberingMethod` dari kode baru).
3. `php artisan migrate:status` — pastikan dua migration ada di batch berbeda (hasil `--step`).
4. Numbering dulu: prasyarat = 0 aset manual, lalu
   `php artisan migrate:rollback --step=1 --force`. Jalankan §5 versi lama (asset_code lama,
   tanpa `numbering_method`).
5. PT Badak NGL: prasyarat ketiga kueri = 0, lalu `php artisan migrate:rollback --step=1 --force`.
6. Baru deploy kode lama + `public/build` lama, clear cache (§4 langkah 4), smoke test, `up`.

Bila prasyarat tidak terpenuhi (sudah ada aset manual / PT Badak NGL), rollback migration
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
3. Restore:
   ```bash
   mysql -u <user> -p -e "DROP DATABASE <db_production>; CREATE DATABASE <db_production> CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   mysql -u <user> -p <db_production> < backup_<db>_<YYYYMMDD_HHMM>.sql
   ```
   (Gunakan charset/collation database production yang tercatat, bukan contoh di atas bila
   berbeda.)
4. Ulangi kueri verifikasi §2 — angka harus sama dengan sebelum deploy.
5. `php artisan migrate:status` — kedua migration kembali `Pending`.
6. Deploy kode lama + build lama, clear cache, `up`. Selidiki penyebab di salinan (§1) sebelum
   mencoba lagi.

---

## 9. Keterbatasan yang diketahui

- MariaDB 10.11 belum diuji (§1).
- Label manual memakai DejaVu Sans Mono Bold. Validasi hanya menerima karakter yang punya
  glyph di file font itu (`resources/data/label-font-glyphs.json`, dibuat dari file TTF yang
  dipakai dompdf). **Setelah upgrade dompdf** jalankan `php artisan inventory:label-font-glyphs`
  — bila gagal, jalankan dengan `--write`, tinjau diff-nya, dan deploy bersama kode.
- Nomor manual panjang: 20–29 karakter cetak di ukuran sedang/besar; 30–40 karakter di ukuran
  **besar** (label kecil hanya ±4,1 pt, dua baris). Ukuran bawaan (kecil) dan dimensi label
  tidak diubah sampai ada uji cetak nyata — tabel lengkap di `docs/api_convention.md` §21.7.
- Keunikan nomor mengikuti collation kolom (case- dan accent-insensitive). Mengubahnya adalah
  keputusan terpisah (lihat `docs/api_convention.md` §21.1).
