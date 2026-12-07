# Panduan Cloudflare WAF, Rate Limiting & DNS Proteksi untuk OJS 3.5

Panduan ini dirancang khusus agar **alat kloning/scraper** (`HTTrack`, *crawler* agresif, pencurian aset) terblokir di edge Cloudflare **tanpa mengganggu** indeksasi ilmiah (**Google Scholar, Crossref, DOAJ, GARUDA, SINTA, OpenAlex, OAI-PMH, CLOCKSS/LOCKSS**).

---

## 1. WAF Custom Rule #1 — Kecualikan (*Skip*) Bot & Endpoint Indeksasi Akademik

Pastikan aturan pemblokiran tidak menyentuh jalur OAI-PMH maupun *crawler* sah.

- **Rule Name**: `Allowlist OAI-PMH & Academic Indexers`
- **Posisi**: Urutan ke-1 (paling atas)
- **Expression**:
  ```text
  (http.request.uri.path contains "/oai") or
  (cf.client.bot) or
  (lower(http.user_agent) contains "googlebot") or
  (lower(http.user_agent) contains "scholar") or
  (lower(http.user_agent) contains "crossref") or
  (lower(http.user_agent) contains "doaj") or
  (lower(http.user_agent) contains "garuda") or
  (lower(http.user_agent) contains "lockss") or
  (lower(http.user_agent) contains "clockss")
  ```
- **Action**: `Skip` -> centang *All remaining custom rules* (dan *Super Bot Fight Mode* / *Rate limiting* sesuai kebutuhan bila Pro).

---

## 2. WAF Custom Rule #2 — Blokir Tool *Website Mirroring* & Probe Sensitif

- **Rule Name**: `Block Mirroring Tools & Sensitive File Probes`
- **Expression**:
  ```text
  (
    lower(http.user_agent) matches "(httrack|webcopier|sitesucker|offline explorer|teleport|webzip|blackwidow|scrapy|libwww-perl|emailcollector)"
    or (http.user_agent eq "" and not http.request.uri.path contains "/oai")
  ) or (
    http.request.uri.path matches "(?i)/(\\.git|\\.env|\\.htaccess|config\\.inc\\.php|sha256sums|wp-login\\.php|xmlrpc\\.php)"
  )
  ```
- **Action**: `Block`

---

## 3. Rate Limiting Rules (Tersedia di Paket Cloudflare Free)

Aturan ini sangat efektif menghentikan *cloner* yang mengunduh seluruh situs/PDF dalam hitungan detik, tanpa menyentuh pembaca normal:

1. **Proteksi Unduhan Artikel & Galley Massal**
   - **Rule Name**: `Anti-Bulk Scraping Article & PDF Downloads`
   - **Expression**:
     ```text
     (http.request.uri.path contains "/article/view/" or http.request.uri.path contains "/article/download/")
     and not cf.client.bot
     ```
   - **Characteristics**: `IP`
   - **Threshold**: `60` requests dalam `10 seconds` (atau `120` requests / `1 minute`)
   - **Action**: `Managed Challenge` (atau `Block` selama `60 seconds`)

2. **Proteksi Brute Force Login / Register**
   - **Rule Name**: `Protect OJS Login & Registration`
   - **Expression**:
     ```text
     (http.request.uri.path contains "/login" or http.request.uri.path contains "/user/register")
     and http.request.method eq "POST"
     ```
   - **Characteristics**: `IP`
   - **Threshold**: `10` requests dalam `1 minute`
   - **Action**: `Managed Challenge` / `Block`

---

## 4. Pengaturan Cloudflare Lainnya (Dashboard)

- **Security > Bots**:
  - Aktifkan **Bot Fight Mode** *(uji terlebih dahulu endpoint `https://domain-anda.com/index.php/smk/oai?verb=Identify`; jika terblokir, buat rule pengecualian untuk `/oai`)*.
- **Scrape Shield**:
  - **Hotlink Protection**: **ON** (mencegah situs tiruan me-load gambar/logo langsung dari server Anda).
  - **Email Address Obfuscation**: **OFF** (disarankan OFF untuk OJS agar metadata HTML/XML/REST API tidak rusak oleh script Cloudflare).
- **SSL/TLS > Edge Certificates**:
  - **Always Use HTTPS**: **ON**
  - **Minimum TLS Version**: **TLS 1.2**
  - **HTTP Strict Transport Security (HSTS)**: aktifkan setelah yakin seluruh subdomain mendukung HTTPS.

---

## 5. Checklist DNS Anti-Phishing & Keaslian Jurnal

1. **SPF Record** (`TXT` pada `@`): izinkan hanya IP server/mail relay resmi.
2. **DKIM** (`TXT` dari cPanel Email Deliverability): pastikan status **VALID**.
3. **DMARC Record** (`TXT` pada `_dmarc`): mulai dari `v=DMARC1; p=quarantine; rua=mailto:editor@domain-anda.com`, lalu tingkatkan ke `p=reject` agar email penipuan (*APC scam* mengatasnamakan domain jurnal) langsung ditolak server penerima.
4. **Domain Registrar Lock**: aktifkan *Transfer Lock* & 2FA di akun registrar dan akun Cloudflare.
