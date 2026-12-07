# smkTheme (OJS 3.5 Child Theme)

Hardened child theme for *Kisi Berkelanjutan: Sains Medis dan Kesehatan* extending OJS 3.5 `defaultthemeplugin` with Frontiers-inspired layout enhancements, interactive JATS XML full-text reader, SDG badges, real COUNTER R5 analytics, editorial Docs Viewer, and anti-clone / anti-mirror protections.

## Fitur Keamanan & Anti-Kloning Bawaan (`v1.2.0.0+`)

1. **HTTP Security Headers Otomatis (`SmkThemePlugin::emitSecurityHeaders`)**
   - `X-Frame-Options: SAMEORIGIN` & `Content-Security-Policy: frame-ancestors 'self'` — mencegah domain luar membungkus (*iframe hijacking*) tampilan jurnal, sekaligus tetap mengizinkan *Docs Viewer* dan penampil PDF pada domain yang sama.
   - `X-Content-Type-Options: nosniff` & `Referrer-Policy: strict-origin-when-cross-origin`.
2. **Tag Kanonikal Otomatis (`<link rel="canonical">`)**
   - Disematkan dari `config.inc.php` (`general.base_url`) di setiap halaman frontend (`frontend/pages/*`) agar mesin pencari selalu menautkan peringkat dan sitasi ke domain resmi (tahan terhadap *reverse-proxy host spoofing*).
3. **Proteksi Domain Resmi di Browser (*Domain-Integrity Guard*)**
   - Dapat dikonfigurasi di **Website Settings > Appearance > Theme** (`securityAntiMirrorEnabled` & `securityOfficialHosts`).
   - Jika salinan HTML situs dibuka dari domain tiruan (*mirror/phishing*) atau `file://`, halaman menampilkan banner peringatan domain tidak resmi serta mengunci tombol kirim pada formulir login, pendaftaran, dan pengiriman naskah.
   - **Aman untuk Indeksasi**: tidak memblokir Googlebot, Google Scholar, Crossref, DOAJ, Garuda, SINTA, maupun endpoint `/oai`.
4. **Pengerasan `.htaccess` Direktori Tema**
   - `Options -Indexes` aktif di root tema dan seluruh subdirektori (`assets/`, `js/`, `styles/`, `locale/`, `templates/`).
   - Akses langsung ke file konfigurasi, `.php` internal, `.tpl`, `.po`, `.xml`, `.yml`, `.ps1`, `.sh`, `.git*`, `.env*`, dan `SHA256SUMS` diblokir (`Require all denied`).
   - Proteksi *anti-hotlink* berbasis `%{HTTP_HOST}` di `assets/.htaccess`, `js/.htaccess`, dan `styles/.htaccess` untuk menolak pengambilan aset langsung oleh situs lain tanpa menaruh domain hardcode.

## Pengerasan Server Root OJS & Cloudflare WAF

Setelah melakukan **Update from Remote -> Deploy HEAD Commit** di cPanel Git Version Control, folder acuan keamanan otomatis ikut tersalin ke `~/public_html/plugins/themes/smkTheme/security/` (dan diproteksi `Require all denied` oleh `security/.htaccess` agar tidak dapat diakses lewat HTTP):
- `security/ojs-root-hardening.htaccess` — aturan `.htaccess` untuk direktori web root OJS (`~/public_html/.htaccess`) untuk memblokir tool *mirroring* (`HTTrack`, `WebCopier`, `SiteSucker`), melindungi `config.inc.php` / `.git` / `.env`, mematikan *directory listing*, dan mencegah *hotlink* folder `public/`. *(Gabungkan di atas blok routing `index.php`; jangan menimpa aturan cPanel/OJS yang sudah ada).*
- `security/CLOUDFLARE-WAF-OJS-GUIDE.md` — panduan aturan WAF Custom Rules, *Rate Limiting* artikel/PDF, *allowlist* OAI-PMH & crawler ilmiah, serta checklist SPF/DKIM/DMARC.
