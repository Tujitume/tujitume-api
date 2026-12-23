# Secure files (shared by Library and Group messaging)

`app/Modules/SecureFiles` keeps every file uploaded in the new modules. It is not a switchable module: it is always
loaded, and **uploads are refused until a virus scanner is configured** (Q-17). Frontend reference:
`documentation/frontend/api/v1/programs/files/README.md`. Decisions: DECISIONS.md, "Shared: secure files".

## 1. How it works

1. A module authorizes the person, then calls `SecureFiles::store($upload, $organizationId, 'library', $user,
   ['types' => ['document', 'image'], 'max_kb' => 10240])`.
2. Refused at once (an `AccessRefused` 422 with `errors.file`): no scanner (`uploads_off`), too large
   (`file_too_large`), or the type (`file_type`). The type comes from the bytes (finfo): the extension and the
   sniffed type must agree inside an allowed group (`config/secure_files.php` `types`). Programs, scripts, HTML,
   SVG with scripts, office files with macros and blocked extensions anywhere in the name are refused.
3. The file is written private to `secure-files/quarantine/{organization}/{uuid}` on the private disk (`s3`, as the
   application files), with a `stored_files` row (`pending_scan`, sha256, sniffed type, cleaned name).
4. `Jobs\ScanStoredFile` (queued after the commit; inline on the sync queue) streams it to the scanner:
   - clean: moved to `secure-files/clean/{organization}/{module}/{uuid}`, status `clean`;
   - infected: the quarantined copy is deleted, status `infected`, `file_infected` in the organization's audit
     (subject `stored_file`, the uploader as actor, the signature name; never the content);
   - scanner problem: retried twice on a real queue, then `failed` (the copy stays in quarantine).
   `Events\FileScanned` is dispatched after every verdict.
5. Opening: `SecureFiles::download($file)` from an authorized controller, or `SecureFiles::signedUrl($file, 5)` for
   `<img>`/`<video>`/links (`GET /api/v1/secure-files/{uuid}`, `signed` + `throttle:secure-files`). Only `clean`
   files are served (`pending_scan` 409 `file_not_ready`, `infected`/`failed` 423 `file_blocked`).
6. `SecureFiles::delete($file)` removes the bytes and soft-deletes the row.

The path and disk are never sent to the browser (`toPublicArray()`: id, uuid, name, mime, size, status,
scanned_at).

## 2. Public API (for module code)

```php
use App\Modules\SecureFiles\SecureFiles;
use App\Modules\SecureFiles\Models\StoredFile;

SecureFiles::uploadsOn(): bool
SecureFiles::store(UploadedFile $file, int $organizationId, string $module, ?User $uploader, array $rules = []): StoredFile
    // $rules: types (list of document|image|video|audio|spreadsheet|presentation|archive, default all),
    //         max_kb (default config secure_files.max_kb = 20480), field (error field, default 'file')
SecureFiles::download(StoredFile $file, ?string $downloadName = null, bool $inline = false): Symfony\Component\HttpFoundation\Response
SecureFiles::signedUrl(StoredFile $file, int $minutes = 5, bool $inline = false): string
SecureFiles::delete(StoredFile $file): void
$file->toPublicArray(): array   // id, uuid, name, mime, size, status, scanned_at
Events\FileScanned($file)       // after each scan: $file->status is clean, infected or failed
```

The module keeps its own link to the file (for example `library_items.stored_file_id`) and checks the
organization (`$file->organization_id`) and the person before calling `download` or `signedUrl`.

## 3. Server setup (ClamAV)

Needs someone with root on the API server (Ubuntu or Debian).

```bash
sudo apt-get update
sudo apt-get install -y clamav-daemon clamav-freshclam
sudo systemctl stop clamav-freshclam && sudo freshclam && sudo systemctl start clamav-freshclam   # first signatures
sudo systemctl enable --now clamav-daemon
sudo systemctl status clamav-daemon        # active (running); the first start loads signatures (about a minute)
ls -l /var/run/clamav/clamd.ctl            # the daemon's unix socket
```

clamd needs about 1.5 GB of memory for its signatures.

**Let PHP use the socket.** The socket belongs to the `clamav` group. Add the PHP user (`www-data`, and the queue
worker's user if it is another one) to it, then restart PHP-FPM and the queue workers:

```bash
sudo usermod -aG clamav www-data
sudo systemctl restart php8.1-fpm
php artisan queue:restart
```

**File size.** clamd refuses streams over `StreamMaxLength` (25 MB by default), and such files would be marked
failed, so the app refuses them at upload. For bigger videos raise it in `/etc/clamav/clamd.conf`, then restart:

```
StreamMaxLength 100M
MaxFileSize 100M
MaxScanSize 400M
```

Optional, stricter: `AlertOLE2Macros yes` (old .doc/.xls with macros are reported infected) and
`AlertEncrypted yes` (password-protected archives and PDFs cannot be checked, so they are blocked).

**The app's `.env`:**

```
FILE_SCANNER=clamd
CLAMD_SOCKET=/var/run/clamav/clamd.ctl
# or over TCP instead of the socket (clamd.conf: TCPSocket 3310, TCPAddr 127.0.0.1):
# CLAMD_SOCKET=
# CLAMD_HOST=127.0.0.1
# CLAMD_PORT=3310
CLAMD_TIMEOUT=30
CLAMD_MAX_BYTES=26214400   # the same as StreamMaxLength (104857600 for 100M)
```

Then:

```bash
php artisan config:cache
php artisan secure-files:check   # "clamd answered PING." and "The EICAR test string was caught (...). Uploads are ON."
```

Until `secure-files:check` passes, keep `FILE_SCANNER=none` (the default): uploads stay refused and nothing else
changes. `FILE_SCANNER=fake` is ignored outside tests and local machines.

## 4. Operations

- `php artisan secure-files:rescan` queues files still waiting after 15 minutes (the queue lost the job, or the
  scanner was off). It is scheduled every 15 minutes by the module itself (`schedule:run` must be in cron, as for
  the other scheduled commands).
- `php artisan secure-files:rescan --failed` scans again the files that failed (for example while clamd was down).
- Logs: `secure_files: infected upload blocked` and `secure_files: scan failed` (ids and the scanner's words only).
- Infected uploads are in the organization's audit trail (`file_infected`).

## 5. Removing it

Delete `app/Modules/SecureFiles`, `routes/api/secure_files.php`, `config/secure_files.php`, the
`2026_12_23_050001_create_stored_files_table` migration (roll back first), the provider's line in `config/app.php`
and `stored_file` in `config/status.php`. The modules that use it must go first.
