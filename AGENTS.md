![alt text](image.png)# Panduan Agent AI — SSIS
> **Wajib dibaca di awal setiap sesi kerja.** Ini adalah ringkasan konteks proyek dan sumber awal untuk orientasi agent, agar tidak perlu membaca seluruh repository sebelum memahami sistem. Konteks di bawah ini disusun dari dokumentasi dan kode yang ada saat ini; bila ada perbedaan, verifikasi bagian kode yang relevan dan perbarui dokumen ini.

## Aturan wajib pemeliharaan dokumen
Setelah melakukan perubahan pada proyek, agent **WAJIB memperbarui `AGENTS.md` dalam pekerjaan yang sama** jika perubahan tersebut mengubah atau menambahkan salah satu hal berikut: fitur/perilaku, arsitektur atau alur data, model/schema, route/API, dependensi/konfigurasi, cara instalasi atau menjalankan aplikasi, proses background, keamanan/otorisasi, keterbatasan, atau status pekerjaan.

- Perbarui bagian konteks terkait supaya sesuai dengan implementasi aktual.
- Tambahkan catatan di [Riwayat perubahan](#riwayat-perubahan) untuk perubahan yang bermakna: tanggal, ringkasan, dan file/komponen utama.
- Jangan mencatat perubahan yang belum benar-benar dibuat atau belum diverifikasi. Tandai hal yang belum pasti dengan jelas.
- Perubahan dokumentasi saja atau refactor internal yang tidak memengaruhi konteks sistem tidak harus masuk ke riwayat, tetapi koreksi informasi yang sudah tidak benar.
- Jika pekerjaan terhenti sebelum perubahan dokumentasi selesai, catat sebagai tindak lanjut yang belum selesai; jangan membuat klaim bahwa dokumentasi sudah mutakhir.
- Sebelum menyelesaikan tugas, cek apakah dokumen ini perlu diperbarui. Jika tidak ada perubahan konteks yang relevan, tidak perlu menambah entri riwayat.

## Ringkasan proyek
**SSIS (Sparepart Stock Information System)** adalah aplikasi web Laravel untuk pengelolaan master data suku cadang, merek, kategori, pengguna dan hak akses, ditambah pencarian teks dan pencarian gambar berdasarkan kemiripan visual (CBIR). Backend web dan layanan pencarian gambar Python adalah proses terpisah.

### Stack yang diketahui
- **Backend:** Laravel 10, PHP `^8.1`, Eloquent ORM.
- **Database:** relasional; konfigurasi aktual lewat `.env` (README mencontohkan MySQL/MariaDB).
- **UI:** Blade, Vite, Tailwind CSS, Alpine.js; Bootstrap Icons juga tersedia.
- **Paket penting:** `spatie/laravel-permission` (role/permission), `yajra/laravel-datatables-oracle` (DataTables), `maatwebsite/excel` (import/template), `rap2hpoutre/laravel-log-viewer`, Laravel Breeze.
- **Pencarian gambar:** Flask + TensorFlow/Keras ResNet50 dan MobileNetV3Small + FAISS + NumPy/Pillow, berjalan dari virtual environment `venv-tf/` di Windows.
- **Background jobs:** Laravel queue; dokumentasi proyek mengasumsikan database queue dan worker yang berjalan terus-menerus.
- Versi dan paket yang benar adalah yang tercantum di `composer.json`, `package.json`, serta lockfile; jangan menebak versi library Python yang belum dipatok di dependency manifest.

### Catatan kompatibilitas Python/Keras (penting)
- Environment lokal memakai **TensorFlow 2.21 dengan Keras 3.12**. Di Keras 3, `MobileNetV3Small` **tidak lagi tersedia** di submodule `keras.applications.mobilenet_v3` (submodule itu hanya mengekspor `MobileNetV3`); kelas tersebut hanya ada di tingkat atas: `keras.applications.MobileNetV3Small`.
- Karena itu `scripts/faiss_service.py` mengimpor dengan urutan fallback: coba jalur Keras 3 (`keras.applications`), lalu jatuh ke jalur lama `tensorflow.keras.*` untuk TF < 2.16. Jangan mengubah kembali ke satu jalur import tunggal dari `tensorflow.keras.applications.mobilenet_v3`, karena akan gagal dengan `ImportError`.
- Import gambar hasil dekode PIL memakai `keras.utils.img_to_array` (dengan fallback `tensorflow.keras.preprocessing.image.img_to_array`). Modul `tensorflow.keras.preprocessing.image` tidak dipakai lagi sebagai jalur utama.
- Service tidak memakai `keras_image.load_img` karena gambar datang dari stream upload; gambar didekode PIL lalu di-resize ke 224×224.

## Fitur dan domain
- **Akun dan profil:** autentikasi, verifikasi email, perubahan profil/password; rute auth ada di `routes/auth.php`.
- **Otorisasi:** role dan permission melalui Spatie; pengelolaan pengguna, role, permission, serta akses berbasis permission. Seeder terkait berada di `database/seeders/`.
- **Master data:** CRUD merek, kategori, sparepart; daftar data menggunakan DataTables server-side. Modul merek dan sparepart memiliki import Excel dan unduh template.
- **Sparepart:** kode/nama barang, deskripsi, merek, kategori, lokasi penyimpanan, jumlah stok dan satuan. Satu sparepart dapat memiliki beberapa gambar.
- **Pencarian:** pencarian teks serta pencarian gambar dari halaman search.
- **Pemantauan:** log viewer dilindungi permission `log-viewers.read`.

## Arsitektur dan alur penting
### Struktur kode utama
- `app/Models/` — model `User`, `Brand`, `Category`, `Sparepart`, `SparepartImage` dan relasi.
- `app/Http/Controllers/` — controller auth/profil, user/role/permission, merek/kategori/sparepart, dan pencarian.
- `app/Http/Requests/` — validasi input.
- `app/Policies/` — otorisasi resource.
- `app/Jobs/IndexSparepartVector.php` — job queue untuk indexing gambar.
- `app/Services/ResnetServiceClient.php` — klien HTTP Laravel ke layanan Python.
- `app/Console/Commands/` — perintah indexing/reindex dan utilitas uji/debug.
- `routes/web.php`, `routes/auth.php`, `routes/console.php` — route web/auth/console.
- `database/migrations/`, `database/seeders/` — schema dan data awal.
- `resources/views/` — template Blade.
  - `welcome`, `search`, `auth/login` adalah halaman publik mandiri (Bootstrap) dengan tema sendiri: class `dark-mode` pada `<html>`, script anti-FOUC inline di `<head>`, dan `public/assets/js/ssis-theme.js`.
  - `layouts/master` (dashboard, master data, pengaturan) memakai template Sneat. Tema gelapnya diselaraskan lewat `public/assets/js/ssis-app-theme.js` + `public/assets/css/ssis-app-dark.css`.
- `public/assets/js/ssis-app-theme.js` — menyalakan/mematikan class `dark-mode` untuk area aplikasi, memuat stylesheet dark mode secara dinamis, dan menggerakkan dropdown tema navbar (`#ssis-theme-toggle`). Kunci penyimpanan bersama halaman publik: `localStorage['ssis-theme']` = `light`/`dark`.
- `public/assets/css/ssis-app-dark.css` — override dark mode untuk background layout, sidebar (`bg-menu-theme`), navbar, footer, tabel/DataTables, form, modal, dan select2.
- `scripts/resnet_service.py` — layanan Flask ResNet50/ChromaDB lama (arsip, tidak dipakai alur aktif Laravel).
- `scripts/faiss_service.py` — layanan Flask FAISS dual-model ResNet50/MobileNetV3Small dan ID vektor `sparepart_images.id`, aktif untuk integrasi Laravel.
- `storage/app/chroma_db/` — penyimpanan vektor lama ChromaDB; data/runtime lokal, jangan dianggap sebagai kode sumber.
- `storage/app/faiss_db/resnet.index` dan `mobilenet.index` — indeks FAISS terpisah yang dibuat/dimuat layanan baru; data/runtime lokal.

### Status migrasi CBIR ke FAISS
- Integrasi Laravel telah dimigrasikan pada service `ResnetServiceClient`, job indexing, controller pencarian, dan launcher Windows ke kontrak multipart layanan FAISS. Runtime end-to-end tetap perlu diverifikasi di environment yang memiliki FAISS/TensorFlow, database, file gambar, dan queue worker.
- FAISS memakai `SparepartImage.id` sebagai ID integer unik. Setiap gambar perlu di-index untuk masing-masing model yang ingin didukung; indeks ResNet dan MobileNet tidak saling dapat dipertukarkan. Hapus vektor dari kedua indeks saat gambar dihapus.
- Setelah migrasi, lakukan reindex semua gambar dari tabel `sparepart_images`; indeks ChromaDB lama tidak kompatibel dan tidak dapat dipakai sebagai indeks FAISS.
- Endpoint service baru menggunakan multipart/form-data: `POST /index` (`image`, `image_id`, `model`), `POST /search` (`image`, `model`, opsional `top_k`), `POST /delete` (`image_id`, `model`), serta `GET /health`. Response pencarian mencakup `latency_ms` yang hanya mengukur operasi `index.search()` FAISS; timer memakai `time.perf_counter()` untuk presisi sub-milidetik.
- File FAISS disimpan di `storage/app/faiss_db/`; instalasi Python juga memerlukan paket FAISS yang sesuai platform selain Flask, TensorFlow, NumPy, dan Pillow.
- **Startup bersifat eager:** kedua model dimuat saat proses start. Startup butuh puluhan detik sehingga `/health` belum bisa dihubungi sampai model selesai dimuat; launcher menunggu hingga 180 detik. Job indexing akan gagal dan di-retry selama service belum siap, jadi tunggu pesan "Both models are ready" sebelum menilai hasil indexing.

### Search gambar (CBIR)

**Alur aktif Laravel saat ini (FAISS):**

1. `scripts/faiss_service.py` memuat ResNet50 dan MobileNetV3Small; setiap model menggunakan index FAISS tersendiri dan `SparepartImage.id` sebagai ID vektor integer.
2. Laravel menghubungi service melalui `ResnetServiceClient` pada `services.faiss.url` (fallback kompatibilitas `services.resnet.url`, keduanya memakai `PY_SERVICE_URL`).
3. Job queue mengirim setiap record gambar dengan multipart `/index` dua kali, satu request untuk tiap model. Job mencoba ulang hingga 3 kali dengan backoff 15 detik; pastikan queue worker aktif.
4. Pencarian mengirim gambar, `model_choice`, dan Top-5 ke `/search`; response berisi `image_id`, squared-L2 `distance` dan waktu `latency_ms` untuk operasi FAISS saja.
5. Controller mengambil record `sparepart_images` berdasar ID hasil, eager-load sparepart/brand/category, menyusun ulang koleksi sesuai ranking FAISS, lalu view menampilkan jarak dan latency.
6. Penghapusan record gambar memanggil `/delete` pada kedua indeks. ChromaDB lama tidak digunakan oleh Laravel.

**Detail layanan FAISS:**
- `scripts/faiss_service.py` membuat/memuat `IndexIDMap(IndexFlatL2)` berukuran fitur model masing-masing pada `storage/app/faiss_db/resnet.index` dan `mobilenet.index`. Vector ID adalah `SparepartImage.id`.
- Upload indexing mengirim setiap gambar secara multipart dua kali, sekali per model. Endpoint `/search` mengembalikan Top-K, `image_id`, squared-L2 `distance`, model, serta latency `index.search()`.
- Laravel mengirim setiap record gambar melalui queue/reindex, menyusun hasil database menurut ranking FAISS, dan menghapus vector per image saat penghapusan.
- Jalankan reindex seluruh `sparepart_images` setelah migrasi; indeks ChromaDB tidak dapat dikonversi langsung.
- Launcher Windows menjalankan `faiss_service.py`; URL dapat diatur memakai `PY_SERVICE_URL` (`services.faiss.url` dengan fallback kompatibilitas `services.resnet.url`).

<!-- OLD_CBIR_SECTION_END -->

## Data dan konfigurasi yang perlu diketahui
- `Sparepart` memiliki relasi `brand`, `category`, dan `images`; `is_indexed` adalah boolean status indexing; `vector_path` menyimpan path terkait indexing.
- Gambar sparepart disimpan di disk publik Laravel (contoh `storage/app/public/spareparts/`). Model gambar membentuk URL melalui route `storage.media`; ada pula route fallback `/storage/{path}`.
- Konfigurasi lokal rahasia ada di `.env`; jangan pernah menyalin credential, APP_KEY, token, password, atau data sensitif ke dokumen/commit.
- Database harus dimigrasikan dan storage publik perlu disiapkan sesuai lingkungan. Jangan menjalankan perintah reset/destruktif seperti `migrate:fresh` tanpa permintaan eksplisit.
- `.env.example` dan README adalah panduan setup; cocokkan dengan konfigurasi aplikasi aktual sebelum mengubah instruksi.

## Route dan akses level tinggi
- `/` halaman awal; `/dashboard` memerlukan `auth` dan `verified`; `/profile` memerlukan `auth`.
- `/search` dan `/search/results`; pencarian gambar `POST /search/image`.
- Pengaturan akun berada di prefix `/setting/manage_account/` (users, roles, permissions), di balik `auth`.
- Master data berada di prefix `/master_data/` dan di balik `auth`: merek, sparepart, endpoint data DataTables, import/template.
- Log viewer memakai middleware `can:log-viewers.read`.
- Periksa `routes/web.php` untuk nama route, HTTP verb, serta middleware terbaru; ringkasan ini bukan daftar route lengkap.

## Menjalankan dan memverifikasi (Windows / PowerShell)

Ikuti `README.md` untuk setup lengkap dan nilai env. Secara umum komponen development yang diperlukan adalah:

1. MySQL/MariaDB dan database sesuai `.env`.
2. Dependency: `composer install`, `npm install`; setup key, migrasi/seeder, dan `php artisan storage:link` bila dibutuhkan. Python environment juga memerlukan Flask, TensorFlow, NumPy, Pillow, dan FAISS yang sesuai platform.
3. Layanan pencarian: `venv-tf\Scripts\python.exe scripts\faiss_service.py` (atau `scripts\start_resnet_service.bat`); tunggu dua model siap.
4. Worker: `php artisan queue:work --tries=3 --timeout=300` (atau launcher `scripts\start_queue_worker.bat`).
5. Laravel: `php artisan serve` untuk development lokal; dokumentasi performa menyarankan web server multi-worker untuk penggunaan lebih serius.
6. Frontend: `npm run dev` untuk hot reload atau `npm run build`.

### Menjalankan seluruh stack dalam satu terminal (Windows)
Dari root proyek, jalankan `start-ssis.bat` atau `powershell -ExecutionPolicy Bypass -File .\scripts\start-ssis.ps1`. Python FAISS service, queue worker, Vite, dan Laravel dijalankan sebagai proses anak tanpa membuka jendela console baru; Laravel tersedia di `http://127.0.0.1:8000`. Launcher menunggu health check Python hingga 180 detik sebelum melanjutkan. Semua proses berjalan selama terminal ini terbuka; tekan `Ctrl+C` untuk menghentikan launcher dan seluruh service yang dijalankannya. Perintah ini juga cocok dijalankan di terminal terintegrasi IDE.

<!-- RETAINED_CONTEXT_END -->

### Menjalankan seluruh stack dalam satu terminal (Windows)
Dari root proyek, jalankan `start-ssis.bat` atau `powershell -ExecutionPolicy Bypass -File .\scripts\start-ssis.ps1`. Python FAISS service, queue worker, Vite, dan Laravel dijalankan sebagai proses anak tanpa membuka jendela console baru; Laravel tersedia di `http://127.0.0.1:8000`. Launcher menunggu health check Python hingga 180 detik sebelum melanjutkan. Semua proses berjalan selama terminal ini terbuka; tekan `Ctrl+C` untuk menghentikan launcher dan seluruh service yang dijalankannya. Perintah ini juga cocok dijalankan di terminal terintegrasi IDE.

Prasyarat: MySQL/MariaDB harus aktif dan `.env`/database sudah dikonfigurasi, serta `venv-tf`, dependency Composer, dan npm sudah terpasang. Launcher tidak menyalakan database dan tidak melakukan instalasi atau migrasi otomatis. Jika dependency belum siap atau konfigurasi DB tidak valid, jalankan setup README terlebih dahulu.

Perintah reindex: `php artisan image:index-parts` mengindeks gambar milik sparepart yang belum ditandai terindeks; `php artisan spareparts:reindex` mengirim seluruh gambar ke queue, sedangkan `php artisan spareparts:reindex --sync` memproses sinkron.

Evaluasi CBIR tersedia melalui `php artisan cbir:evaluate --model=resnet --top_k=5` (atau `--model=mobilenet`). Dataset gambar query berada di `storage/app/test_dataset/{sparepart_id}/`; hanya berkas gambar di folder dengan ID sparepart numerik yang diproses. Command menyimpan ringkasan dan metrik per query ke `storage/app/evaluation_results/` dalam JSON dan CSV. Query yang gagal dicatat, tidak masuk agregat TP/TN/FP/FN/latency, dan menyebabkan command berakhir dengan status gagal. Untuk interpretasi confusion matrix per query, satuan kelas relevan ditetapkan sebagai seluruh gambar database milik `sparepart_id` ground truth.

### Verifikasi perubahan
- PHP: jalankan test relevan (`php artisan test`) dan/atau formatter/linter yang sesuai perubahan.
- Frontend: `npm run build` bila ada perubahan asset/view terkait.
- Python: verifikasi sintaks/perilaku service yang berubah sesuai environment yang tersedia.
- Integrasi CBIR memerlukan database, queue worker, dan service Python aktif; jangan klaim integrasi end-to-end berhasil jika prasyarat tersebut tidak diuji.
- Python: cek cepat sebelum menyalakan stack adalah `venv-tf\Scripts\python.exe -c "import ast;ast.parse(open('scripts/faiss_service.py',encoding='utf-8').read())"` untuk sintaks, dan pastikan `GET http://127.0.0.1:5005/health` merespons `{"status": "ok", ...}` setelah model selesai dimuat.
- Catat pengujian yang dijalankan dan hasilnya di ringkasan respons; bila relevan, tambahkan status pentingnya ke riwayat perubahan di bawah.

## Dokumen rujukan
- `README.md` — instalasi, konfigurasi, menjalankan sistem, reindex, troubleshooting.
- `README_PERFORMANCE_FIX.md` — latar belakang pemindahan indexing ke queue dan layanan ResNet persisten.
- `PRD_CONTEXT.md` — ringkasan kebutuhan dan overview historis; bila berbeda dengan implementasi, kode dan konfigurasi terkini yang menjadi sumber kebenaran.
- File sumber terkait — rujuk hanya bagian yang relevan bila perlu detail implementasi atau ketika informasi ringkas ini tidak cukup.

## Status konteks dan hal yang perlu dikonfirmasi
- Dokumen ini merangkum desain dan implementasi yang tampak di repository saat dibuat; **bukan bukti bahwa semua layanan/deployment sedang berjalan**.
- ChromaDB dan `scripts/resnet_service.py` adalah alur lama/arsip; implementasi Laravel dan launcher saat ini menargetkan Flask FAISS. Runtime end-to-end tetap perlu diverifikasi dengan dependensi AI serta database.
- README menyatakan URL layanan dapat diatur melalui `PY_SERVICE_URL`; untuk memastikan pemetaan env persis, periksa `config/services.php` dan `.env.example` saat mengubah alur konfigurasi.
- Jangan menganggap dokumentasi ini catatan lengkap setiap commit. Riwayat di bawah dimulai saat file ini dibuat; tambahkan entri pada perubahan berikutnya yang memengaruhi konteks.

## Tema (light/dark) di area aplikasi
- Satu sumber preferensi: `localStorage['ssis-theme']` (`light`/`dark`), sama dengan halaman welcome/search/login. Jadi pengguna yang memilih dark di halaman publik tetap mendapat dark setelah login.
- `layouts/master` memasang script inline anti-FOUC di `<head>` (sebelum stylesheet template dimuat) lalu memuat `ssis-app-theme.js` di akhir body. Script itu menerapkan `dark-mode`, memuat `ssis-app-dark.css` dengan query `?v=<filemtime>`, dan menyinkronkan ikon + item aktif pada dropdown tema navbar.
- Dropdown tema navbar tetap ada dengan tiga pilihan: `Light`, `Dark`, `System` (mengikuti `prefers-color-scheme`). Saat mode system aktif dan tema OS berubah, tema mengikuti bila pengguna belum memilih eksplisit.
- Konfigurasi dibawa lewat atribut `data-*` pada `<html>` di `layouts/master` (`data-ssis-theme-base`, `data-ssis-theme-version`, `data-ssis-theme-css`, `data-ssis-theme-template`). Bila path asset atau nama class CSS diubah, ubah juga di sana.
- Konsumen utama tetap class `dark-mode` pada `<html>`; CSS halaman yang ingin ikut gelap cukup menulis `html.dark-mode ...` (contoh: `dashboard.blade.php`).
- Catatan: `dashboard.blade.php` masih memakai tema sendiri (`--accent #4154f1`, `--bg #0f1629`, surface `#1e2d4a`) yang kompatibel dengan `dark-mode`. Bila `ssis-app-dark.css` diubah, cek ulang visualnya.

## Riwayat perubahan
- **2026-11-14** — Memperbaiki presisi timer latency pencarian FAISS dengan `time.perf_counter()` dan menghapus indeks usang setelah audit menemukan 31 spareparts tetapi 0 `sparepart_images`; tidak ada kolom soft-delete, dan sparepart ID 1–4 tidak memiliki gambar. Service FAISS lokal dimulai kembali dengan indeks kosong. Reindex ditunda sampai tersedia record gambar referensi; sintaks Python diverifikasi, startup service/reindex belum diverifikasi.
- **2026-11-14** — Memperbarui `cbir:evaluate` agar menghentikan evaluasi dengan pesan jelas jika tabel `sparepart_images` kosong, menghindari metrik yang menyesatkan saat index FAISS tidak punya pasangan data database. Sintaks PHP diverifikasi; eksekusi terhadap dataset belum dijalankan.
- **2026-11-14** — Menambahkan Artisan command `cbir:evaluate` untuk evaluasi batch Top-K CBIR dengan model FAISS pilihan, metrik TP/TN/FP/FN, accuracy, precision, latency rata-rata, dan ekspor JSON/CSV per query ke `storage/app/evaluation_results/`. Hasil evaluasi runtime bergantung pada dataset, database, dan service FAISS.
- **2026-11-01** — Membuat `AGENTS.md` sebagai pintu masuk konteks agent; merangkum stack, fitur, alur CBIR, queue, konfigurasi penting, cara menjalankan, dan aturan wajib pemutakhiran dokumentasi. Disusun dari dokumentasi dan file kode yang ditinjau; belum merupakan verifikasi runtime seluruh sistem.
- **2026-11-01** — Menambahkan launcher Windows `start-ssis.bat` dan `scripts/start-ssis.ps1` untuk menjalankan Python ResNet, queue worker, Vite, dan Laravel dalam satu terminal; dokumentasi diperbarui. MySQL harus dijalankan terpisah.
- **2026-11-01** — Memperbaiki peluncuran proses anak di `scripts/start-ssis.ps1`: PHP dan Node dijalankan lewat executable `.exe` yang ditemukan di PATH, menghindari pemanggilan `npm.ps1` yang bukan aplikasi Win32. Sintaks script dan keberadaan executable/dependency lokal sudah diperiksa; peluncuran end-to-end belum diuji ulang.
- **2026-11-01** — Menyelaraskan elemen konten halaman `/dashboard` (font Inter/Poppins, palet warna biru dan dark mode, ikon Bootstrap, kartu akses/role, dan quick access) dengan tema `/` dan `/search`, sambil mempertahankan layout aplikasi dan sidebar yang sudah ada; implementasi di `resources/views/dashboard.blade.php`. Kompilasi Blade berhasil; pemeriksaan visual browser tidak tersedia karena dependensi browser automation (`patchright`) tidak ditemukan.
- **2026-11-14** — Memperbaiki bug kolom GAMBAR pada DataTable spareparts tidak menampilkan thumbnail gambar. Root cause: (1) CSS `overflow: hidden` pada semua `td` memotong konten gambar; (2) kolom terlalu sempit (40px); (3) render JavaScript menggunakan template literal mix yang rentan terhadap karakter khusus di nama barang. Perbaikan di `resources/views/spareparts/index.blade.php`: tambahkan CSS class `.col-gambar` dengan `overflow: visible`, perlebar kolom ke 90px, refactor render function menggunakan string concatenation dengan `onerror` fallback, dan tambahkan border/radius pada class `.sparepart-img`.
- **2026-11-08** — Menambahkan layanan Flask FAISS dual-model `scripts/faiss_service.py`: index ResNet50/MobileNetV3Small terpisah, `SparepartImage.id` sebagai vector ID, endpoint multipart index/search/delete dan latency pencarian FAISS.
- **2026-11-08** — Memigrasikan alur Laravel ke FAISS: multipart client mengindeks image ID pada kedua model, job/command memproses semua gambar, delete membersihkan kedua indeks, pencarian mendukung pilihan model dan menampilkan hasil berurutan dengan squared-L2 distance serta FAISS latency; launcher Windows menjalankan service FAISS. Syntax PHP dan runtime full stack belum diverifikasi pada environment dengan dependensi AI/database.

- **2026-11-14** — Memperbaiki kegagalan startup launcher karena `ImportError: cannot import name 'MobileNetV3Small' from 'tensorflow.keras.applications.mobilenet_v3'` pada TF 2.21 / Keras 3.12. `scripts/faiss_service.py` kini memakai import berlapis (jalur `keras.applications` lalu fallback `tensorflow.keras.*`) untuk `MobileNetV3Small`, `preprocess_input` kedua model, dan `keras.utils.img_to_array`; `keras_image.load_img` tidak dipakai lagi pada ekstraksi fitur. Diverifikasi: AST sintaks lolos, import nyata lolos di `venv-tf`, service memuat kedua model dan `GET /health` merespons `ok`. Catatan: job `IndexSparepartVector` yang berjalan saat service belum siap masih tercatat FAIL lalu di-retry; perilaku akhir setelah perbaikan belum diuji ulang end-to-end.
- **2026-11-14** — Merapikan `AGENTS.md`: menghapus enam blok duplikat (567 → 143 baris) yang membuat bagian CBIR, konfigurasi, dan riwayat berulang dan menyesatkan.
- **2026-11-14** — Memperbaiki gambar query pencarian gambar hilang setelah submit di `resources/views/search.blade.php`. Tiga penyebab: (1) `lastImageKey` dipakai sebelum deklarasinya (`const` → temporal dead zone) sehingga `setItem` melempar `ReferenceError` dan gambar tidak pernah tersimpan; kunci kini dideklarasikan sebagai `LAST_IMAGE_KEY` di awal handler. (2) `localStorage.removeItem` selalu dijalankan saat halaman hasil dimuat karena `$query` berisi `"Pencarian Gambar"`; kini hanya dibersihkan untuk hasil pencarian teks (`!isImageResultPage`). (3) Tidak ada elemen yang menampilkan foto query di area hasil; ditambahkan blok `.ssis-query-card` + CSS yang mengisi thumbnail dari data URL tersimpan, dengan fallback ke thumbnail hasil teratas. Ditambah `saveQueryImage()` yang mengecilkan gambar ke maks 640px/JPEG 0.82 dan fallback `sessionStorage` bila kuota `localStorage` terlampaui. Juga blok pesan "tidak ditemukan hasil" kini dibungkus `!$isImageSearch` agar tidak muncul palsu pada hasil pencarian gambar. Diverifikasi dengan browser headless: upload gambar → 5 hasil, `cardVisible: true`, `imgIsDataUrl: true`, 0 console error, 0 request gagal.
- **2026-11-14** — Memperbaiki dark mode area aplikasi: sebelumnya tombol tema di navbar hanya mengubah class template (`templateCustomizer`), tidak memakai class `dark-mode`, sehingga `dashboard.blade.php` tetap terang (selalu memakai palet light). Perubahan: (1) `resources/views/layouts/master.blade.php` memasang script anti-FOUC di `<head>` yang menerapkan `dark-mode` dari `localStorage['ssis-theme']` sebelum stylesheet dimuat, menambah atribut `data-ssis-*` di `<html>`, dan memuat `public/assets/js/ssis-app-theme.js` di akhir body; (2) script baru `public/assets/js/ssis-app-theme.js` menerapkan/menyimpan tema, memuat `public/assets/css/ssis-app-dark.css` dengan cache-busting `?v=filemtime`, menyinkronkan ikon (`bx-sun`/`bx-moon`) dan item aktif dropdown, mendukung mode System + sinkron antar tab, serta membuka dropdown tema sendiri bila `bootstrap` global tidak tersedia; (3) `resources/views/layouts/header.blade.php` menambah `id="ssis-theme-toggle"` dan ikon awal; (4) `public/assets/css/ssis-app-dark.css` mengoverride background layout, sidebar (`bg-menu-theme`), navbar, footer, card, tabel/DataTables, form, modal/offcanvas/dropdown, dan select2. Diverifikasi dengan browser headless (login `admin` → `/dashboard`): Light→Dark mengubah body/menu/navbar/footer ke palet SSIS, reload tetap gelap (class dipasang sebelum render), halaman `/master_data/spareparts` tetap gelap dengan 10 baris tabel terbaca, `/search` mengikuti tema yang sama, 0 console error. Catatan: `jQuery`/`bootstrap` global tidak termuat di halaman aplikasi (berkas vendor ada, tetapi tidak mengekspos global), sehingga dropdown tema ditangani script SSIS; ini keterbatasan lama, bukan akibat perubahan ini.
