# Simple Library Access Management System (LAMS)

Single-institution, single-library digital access register built strictly with:

- **Backend:** Native PHP 8.x (OOP + PDO, zero Composer dependencies)
- **Database:** MariaDB 10.4+ / MySQL 8.0+ (InnoDB, `utf8mb4`)
- **Frontend:** HTML5, CSS3, plain JavaScript, Bootstrap 5.3
- **QR Codes:** `qrcodejs` (opaque token generation + PNG download) and `html5-qrcode` (browser webcam scanner + USB wedge/manual fallback)
- **Charts:** Chart.js 4
- **Exports:** Native PHP binary PDF generator (`classes/SimplePdf.php`) and Excel `.xls` SpreadsheetML / `.csv` exporter (`api/export_excel.php`)

---

## WampServer Setup Steps

1. **Copy the folder** into your WampServer web root:
   ```text
   C:\wamp64\www\lams\
   ```
2. **Start WampServer** and wait until the tray icon turns **green** (Apache and MariaDB/MySQL running).
3. **Create & import the database:**
   - Open `http://localhost/phpmyadmin/` and sign in (WampServer default: username `root`, blank password; note whether you select **MariaDB** or **MySQL**).
   - Go to **Import**, choose `C:\wamp64\www\lams\database\schema.sql`, and click **Import**.
   - This creates the `lams_db` database with all 8 tables (`roles`, `students`, `users`, `access_sessions`, `access_logs`, `visitors`, `library_settings`, `audit_logs`), foreign keys, constraints, the 3 roles, and the single library configuration row.
4. **Optional environment configuration (`.env`):**
   - If your database runs on a different port (in WampServer 3, **MariaDB** often runs on `3306` and **MySQL** on `3307`, or vice versa) or uses a password, copy `.env.example` to `.env` inside `C:\wamp64\www\lams\` and update `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASS`.
5. **Run the first-time setup wizard:**
   - Open `http://localhost/lams/` in Chrome, Edge, or Firefox.
   - You will be directed to `setup.php` to set your institution name, library name, maximum capacity, local timezone, and **Administrator** account password (plus an optional Librarian/Security Officer account and optional sample data with 12 students, 7 days of attendance logs, and 3 visitors).
   - Once the Administrator account is created, `setup.php` locks itself automatically and redirects to `login.php`.

---

## Roles Included

| Role | Default Page | Capabilities |
| --- | --- | --- |
| **Administrator** (`admin`) | `dashboard.php` | Live 7-metric dashboard & charts, student registration & QR passes, student access status, scanning terminal, full entry/exit log, visitors, all 7 reports (PDF/Excel/CSV), system user accounts, operating hours & capacity settings, audit logs. |
| **Librarian / Security Officer** (`librarian`) | `scanner.php` | Webcam/USB/manual scanning terminal, student verification, entry & exit recording, live occupancy view, quick desk check-out, visitor registration & exit, access history. |
| **Student** (`student`) | `student_portal.php` | Personal access status, inside/outside presence, personal visit history, library operating hours & seat availability, personal QR pass (print / download PNG). |

---

## Database Tables (`database/schema.sql`)

1. `roles`
2. `students`
3. `users`
4. `access_sessions` (includes a generated `open_lock` unique index preventing duplicate `OPEN` sessions per student at the database level)
5. `access_logs`
6. `visitors`
7. `library_settings` (single-row `id = 1` check constraint for one library)
8. `audit_logs`

---

## Scanner Notes

- **Webcam access:** Browsers treat `http://localhost/lams/` as a secure context and permit camera scanning. If you open the app from another PC over LAN IP, serve it over HTTPS so the browser grants camera access.
- **USB barcode/QR scanners:** Work offline automatically — keep the text field on `scanner.php` focused and scan (most handheld scanners append `Enter`).
- **Offline mode:** Bootstrap, Chart.js, `qrcodejs`, and `html5-qrcode` load from jsDelivr CDN. If deploying on a completely offline network, download those JS/CSS files into `assets/vendor/` and point `includes/header.php` and `includes/footer.php` to them. PDF and Excel exports already run 100% offline in PHP.
- **Security highlights:** PDO prepared statements with emulated prepares disabled, bcrypt/Argon2 password hashing via `password_hash()`, CSRF token checks on every `POST` form and JSON scan endpoint, session regeneration and idle timeout, failed-login throttling, role-based access enforcement on every page and API route, validated image uploads with script execution disabled inside `uploads/`, spreadsheet formula neutralization, audit logging, and opaque QR identifiers (`LAMS-...`) containing no personal student information.
