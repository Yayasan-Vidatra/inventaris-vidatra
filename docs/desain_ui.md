# Desain UI (disetujui Desember 2026)

Menggantikan tampilan di `docs/mockups/` (Oktober 2026). Folder itu disimpan sebagai arsip;
contoh PDF laporan di sana masih berlaku karena PDF tidak berubah.

## Prinsip

- Yang bisa diklik bereaksi saat disentuh pointer. Panel yang tidak bisa diklik selalu diam.
- Satu jenis kontrol punya satu gaya dan satu efek di semua halaman.
- Setiap angka di Dashboard membuka Inventaris dengan filter yang menghasilkan angka itu.
- Warna tidak pernah menjadi satu-satunya penanda: selalu ada teks atau jumlahnya.

## Tempat mengubahnya

| Yang diubah | File |
| --- | --- |
| Warna, font, mode gelap | `resources/css/app.css`, bagian `@theme` dan `data-theme='dark'` |
| Tombol, kartu, tabel, isian, menu, animasi | `resources/css/app.css`, `@layer components` |
| Sidebar dan menu pengguna | `resources/js/layouts/AppShell.jsx` |
| Ikon | `resources/js/components/Icon.jsx` |
| Warna unit (Yayasan, SD, SMP, SMA) | token `--color-unit-*`, `resources/js/components/UnitBadge.jsx` |
| Grafik | `resources/js/components/charts/` |

## Kelas yang dipakai

| Kelas | Untuk | Efek |
| --- | --- | --- |
| `btn` + `btn-md`/`btn-sm` | tombol garis tepi | latar dan bayangan tipis, turun 1px saat ditekan |
| `btn-primary`, `btn-on`, `btn-danger`, `btn-danger-solid`, `btn-success` | varian tombol | sama |
| `chip` | filter aktif, klik untuk menghapus | garis tepi |
| `panel` | kotak isi biasa | tidak ada |
| `card-link` | kartu yang membuka atau memfilter sesuatu | naik 2px |
| `tbl` + `row` | tabel dan barisnya | baris berwarna, panah muncul |
| `option` | isi menu dan baris yang bisa dipilih | latar tipis |
| `link` | tautan teks | garis bawah dari kiri |
| `arrow` | panah di dalam elemen di atas | bergeser 3px |
| `field` | isian dan pilihan | cincin biru saat aktif |
| `popover`, `enter` | menu dan isi yang baru muncul | muncul halus |
| `badge` | label kecil | tidak ada |

Durasi 0,18 detik; tab sidebar dan garis tab 0,5 detik dengan sedikit pantulan. Semua animasi
mati bila perangkat meminta "kurangi gerakan" (`prefers-reduced-motion`).

Font Outfit (judul, angka besar) dan Nunito Sans (isi) dipasang lewat npm
(`@fontsource-variable/*`), jadi build tidak perlu mengunduh font dan CSP tidak berubah.
