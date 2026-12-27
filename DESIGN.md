# Pedoman desain RUKUNDATA

Acuan tampilan untuk panel admin RUKUNDATA. Kalau tampilan di kode berbeda dengan dokumen ini, dokumen ini yang diikuti, atau dokumennya diperbarui lebih dulu.

Komentar di kode merujuk nomor bab di sini (misalnya `DESIGN.md §7.2`), jadi jangan mengubah nomor bab tanpa mengubah komentarnya.

## 1. Prinsip

Penggunanya perangkat desa, ketua RW, dan ketua RT. Sebagian berumur, dan banyak yang membuka aplikasi sambil melayani warga.

1. **Data dulu.** Hiasan yang tidak membantu orang membaca atau bertindak dihapus.
2. **Satu arti, satu tampilan.** Fungsi yang sama selalu terlihat sama di semua halaman.
3. **Palet dikunci.** Pakai warna yang sudah ada. Warna baru tidak ditambahkan (lihat §4).
4. **Terbaca tanpa usaha.** Teks minimal 12px, dan teks baru minimal 4,5:1.

## 2. Identitas

- **Nama:** RUKUNDATA, satu kata, huruf kapital semua.
- **Tagline:** Data Warga, Untuk Pembangunan.
- **Logo:** `public/images/logo-rukundata.png`. Pakai di atas latar putih, tinggi minimal 32px, dan beri jarak kosong minimal 16px.
- Jangan mengubah warna logo, memberi bayangan, atau meletakkannya di atas navy.
- File logo sekarang hanya 226 x 79px, jadi pecah di layar tajam. Versi SVG perlu diminta ke pembuat logo.
- `public/images/brand-mark.svg` masih teal dan bentuknya berbeda dari logo resmi. Jangan dipakai lagi.

## 3. Tipografi

Satu keluarga huruf: **Inter** (bawaan Filament). Angka di tabel dan statistik memakai `tabular-nums`.

| Gaya | Ukuran / tinggi baris | Tebal | Dipakai untuk |
|---|---|---|---|
| `stat` | 28 / 32px | 600 | Angka statistik |
| `judul-halaman` | 24 / 32px | 600 | Satu per halaman |
| `judul-bagian` | 18 / 26px | 600 | Judul bagian |
| `judul-kartu` | 16 / 24px | 600 | Judul kartu dan modal |
| `isi` | 14 / 22px | 400 | Teks, sel tabel, input |
| `label` | 14 / 20px | 500 | Label form, tombol, menu, tab |
| `keterangan` | 12 / 18px | 400 | Teks bantu, badge, kepala tabel |

- Hanya enam ukuran ini: 12, 14, 16, 18, 24, 28. Tidak ada 10, 11, atau 13px.
- Tebal huruf hanya 400, 500, dan 600.
- Tidak ada huruf kapital semua, termasuk judul kelompok menu di sidebar. Pengecualiannya singkatan seperti NIK dan RT.

## 4. Warna

**Palet dikunci.** Semua nilai di bawah sudah ada di aplikasi. Jangan menambah atau mengganti warna, kecuali ada masalah mendesak, yaitu teks yang nyaris tidak terbaca (kontras di bawah 3:1). Perbaikannya pun memakai warna lain dari palet ini.

### 4.1 Warna utama

| Token | Nilai | Dipakai untuk |
|---|---|---|
| `primary` | `#0b4a7d` | Tombol utama, tautan, menu aktif, checkbox, toggle |
| `primary-hover` | `#093c66` | Tombol utama saat disorot |
| `primary-soft` | `#ebf4ff` | Latar menu aktif dan chip terpilih |
| `primary-border` | `#cbe1fa` | Garis di sekitar `primary-soft` |

Teal yang tersisa di panel diselaraskan ke navy yang sudah ada. Kelas `teal-*` tidak ditulis langsung di kode.

### 4.2 Netral

| Token | Nilai | Dipakai untuk |
|---|---|---|
| `canvas` | `#edf2f8` | Latar halaman |
| `surface` | `#ffffff` | Kartu, tabel, input |
| `surface-muted` | `#e6eef7` | Kepala tabel, baris disorot |
| `line` | `#d3dfec` | Garis pemisah dan tepi kartu |
| `line-strong` | `#b4c7dc` | Tepi input dan tombol sekunder |
| `ink` | `#0f2643` | Judul dan isi |
| `ink-soft` | `#2c4057` | Isi sekunder |
| `muted` | `#4b6078` | Teks bantu |
| `muted-soft` | `#64748b` | Ikon menu, judul kelompok menu, placeholder |

Untuk teks baru, pakai `muted` atau yang lebih gelap.

### 4.3 Status

| Token | Teks | Latar | Artinya |
|---|---|---|---|
| `success` | `#2e8b22` | `#f0fdf4` | Aktif, terverifikasi |
| `warning` | `#b45309` | `#fffbeb` | Menunggu, perlu dicek |
| `danger` | `#b42318` | `#fef3f2` | Ditolak, dihapus, gagal |
| `info` | `#0b5694` | `#ebf4ff` | Keterangan netral |

- Status selalu disertai teks, tidak pernah warna saja.
- Badge hanya untuk status yang bisa berubah. Peran admin adalah keterangan, jadi ditulis sebagai teks biasa.
- Kontras badge `success` 4,15:1, sedikit di bawah 4,5:1. Dibiarkan karena tidak mendesak.

### 4.4 Tema per desa

Desa boleh memilih warna sendiri. Supaya hasilnya utuh:

- Tema hanya mengganti `primary` dan turunannya. Netral dan status tetap.
- Kode memakai token (`var(--primary-600)` atau kelas `primary-*`), bukan `#0b4a7d` langsung.
- Pilihan tema yang sudah ada tidak diubah.

## 5. Spasi, bentuk, dan bayangan

- **Spasi:** 4, 8, 12, 16, 24, 32px. Isi kartu 16px, antar kartu 16px, antar bagian 32px.
- **Radius:** 6px untuk elemen kecil, 8px untuk tombol dan input, 14px untuk kartu dan modal. Bentuk pil hanya untuk badge dan chip.
- **Garis:** 1px. Tidak ada garis tebal di sisi kiri sebagai hiasan.
- **Bayangan:** hanya untuk yang mengambang, yaitu modal, dropdown, dan toast. Kartu dan tombol cukup garis.
- **Ikon:** Heroicons outline, 20px di menu dan tombol, 16px di badge. Ikon tanpa teks wajib punya label untuk pembaca layar. Tidak ada ikon hiasan di judul bagian atau kartu statistik.
- **Hiasan:** tidak ada banner gradasi, blur di belakang popup, emoji, atau panah di ujung tautan. Kalau elemen dihapus dan pengguna tidak kehilangan informasi, elemen itu hiasan.
- **Pil:** hanya untuk status dan filter aktif. Jenis, tingkat, dan jumlah ditulis sebagai teks biasa.

## 6. Kerangka halaman

### 6.1 Urutan

Breadcrumb, judul dan tindakan, filter, lalu isi. Breadcrumb hanya muncul di halaman tingkat kedua dan tidak mengulang judul.

### 6.2 Sidebar

Kartu desa, judul kelompok, dan menu sejajar di tepi kiri yang sama (12px). Nama menu harus muat tanpa terpotong.

### 6.3 Tindakan halaman

- Satu tombol utama (navy) per halaman, di kanan atas.
- Paling banyak dua tombol sekunder. Sisanya masuk menu "Lainnya".
- Isi menu "Lainnya" berwarna netral, termasuk ajukan pindah, kunci data, dan nonaktifkan. Hanya Hapus yang merah.
- Tindakan menghapus selalu merah dan terpisah dari tindakan lain.

## 7. Pola halaman

### 7.1 Login

Logo, judul, dua kolom isian, satu tombol. Pesan gagal menyebut penyebabnya.

### 7.2 Daftar

- Bilah alat selalu sama: pencarian di kiri, lalu tombol "Filter" dengan teks.
- Filter yang aktif tampil sebagai chip yang bisa dihapus satu per satu.
- NIK dan No KK disamarkan sesuai hak akses, dengan ikon gembok di kolomnya.

### 7.3 Form

1. Label di atas input, teks bantu di bawahnya. Placeholder bukan pengganti label.
2. Kartu anggota bisa dibuka dan ditutup. Saat mengedit, hanya anggota pertama yang terbuka.
3. Paling banyak dua tingkat: kartu, lalu bagian di dalamnya yang dipisah garis. Tidak ada kartu di dalam kartu di dalam kartu.
4. Kolom wajib ditandai bintang merah, dan kolom opsional ditulis "(opsional)".
5. Tombol simpan menyebut bendanya, misalnya "Simpan keluarga".

### 7.4 Detail

Data pribadi yang tampil penuh selalu disertai keterangan privasi. Label memakai `muted`, nilainya `ink`, supaya nilai lebih cepat ditemukan. Anggota keluarga tampil sebagai daftar ringkas, dan rinciannya dibuka saat perlu.

### 7.5 Dashboard dan grafik

- Tiap kartu punya satu judul dan paling banyak satu kalimat keterangan. Tidak ada label kecil di atas judul.
- Grafik memakai palet grafik yang sudah ada: `#0b4a7d`, `#1d6fa5`, `#2563eb`, `#3b82f6`, `#60a5fa`, `#93c5fd`.
- Perbandingan laki-laki dan perempuan memakai `#0b4a7d` dan `#f59e0b`, dengan label.
- Batang memakai angka di ujungnya.

## 8. Tabel

- Tinggi baris satu baris teks sekitar 48px, dua baris sekitar 64px.
- Padding sel 12px atas-bawah dan 16px kiri-kanan, diatur di satu tempat. Judul kolom sejajar dengan isinya.
- Antarbaris dipisah garis `line`, tanpa warna selang-seling.
- Teks panjang dibatasi dua baris, sisanya dibuka di detail.
- Kolom penentu ada di kiri: nama dulu, status belakangan.
- Petunjuk seperti "klik untuk detail" ditulis sekali, bukan di setiap baris.

## 9. Bahasa

### 9.1 Istilah

| Pakai | Jangan |
|---|---|
| Kelola Warga | Jelajah Wilayah (untuk halaman yang sama) |
| Keluarga | KK (kecuali "No KK") |
| Persetujuan | Approval |
| Tambah, Masuk | Tambah (Create), Login (Masuk) |

Kalimat memakai huruf kapital di awal saja: "Tambah keluarga", bukan "Tambah Keluarga".

### 9.2 Tanda baca dan judul

- Tidak memakai tanda pisah panjang. Pakai koma, titik, atau kurung.
- Rentang ditulis "18 sampai 59".
- Judul singkat, tanpa "&", garis miring, atau nomor urut: "Arsip Data", "Ekonomi dan Aset".
- Data kosong ditulis "Belum diisi" di detail dan dikosongkan di tabel.

### 9.3 Nama tindakan

Kata kerja ditambah benda, dan tetap sama dari tombol sampai notifikasi: "Simpan keluarga" menghasilkan "Keluarga disimpan".

### 9.4 Tanggal dan angka

Tanggal `27 Des 2026`, waktu `27 Des 2026 21.39`, angka `1.250`. Bulan selalu dalam bahasa Indonesia.

### 9.5 Keadaan kosong

Sebutkan apa yang kosong dan langkah berikutnya, misalnya "Belum ada pengajuan. Pengajuan dari Admin RT akan muncul di sini."

## 10. Aksesibilitas

- Teks baru minimal 4,5:1. Warna lama hanya diganti kalau kontrasnya di bawah 3:1.
- Semua bisa dipakai lewat keyboard, dan fokusnya terlihat (cincin 2px warna `primary`).
- Area sentuh minimal 44 x 44px di HP.
- Animasi mati saat pengguna mengaktifkan pengurangan gerak.

## 11. HP

- HP hanya untuk melihat data. Tombol tambah, ubah, dan hapus tidak ditampilkan.
- Tabel berubah menjadi kartu ringkas: nama, status, dan satu informasi penting.
- Tidak ada tabel yang harus digeser ke samping untuk membaca isi utamanya.

## 12. Cek sebelum merge

- [ ] Tidak ada warna baru di luar §4
- [ ] Hanya enam ukuran huruf di §3
- [ ] Satu tombol utama per halaman
- [ ] Warna yang sudah ada tidak berubah
- [ ] Sudah dilihat di lebar 1440px dan 390px
- [ ] Istilah sesuai §9
