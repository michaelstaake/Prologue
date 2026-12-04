# Fresh installation on shared hosting

Use this procedure on a dedicated test site. The first release still requires browser and hosting validation. Keep the test site private and use synthetic account data.

## Prepare the site in the hosting panel

1. Create a dedicated test domain or subdomain with a valid TLS certificate. Use the hosting panel to make PHP 8.4 or later effective for that domain and enable PDO MySQL, mbstring, Fileinfo, GD, OpenSSL, ctype and sessions. Disable automatic PHP session start. The distributed `.htaccess` inherits the host's PHP handler. Use direct HTTPS or an explicitly approved reverse proxy, with a dedicated PHP document root.
2. Use the panel's database tool to create an empty database and a dedicated database account. Grant `CREATE`, `REFERENCES`, `SELECT`, `INSERT`, `UPDATE` and `DELETE` on that database. Schema updates can also require `ALTER`. For the Causette 2 upgrade from database schema 1.0.10, grant `ALTER` on `documents` before running `/update`. Keep grants confined to the dedicated database. In the database web interface, check the server version. MySQL and MariaDB are different engines even when the panel calls the database tool “MySQL”. The supplied schema requires InnoDB pages of at least 16 KiB.
3. In the file manager, upload and extract the package in a site directory outside all existing document roots. Set the test domain's document root to the extracted `public_html/` directory. Keep both sibling directories, `storage/` and `docs/`, outside every domain's document root and without public aliases. Keep the uploaded archive in the private site directory. Retain the `.htaccess` files in `docs/` and `storage/` as additional protection on Apache hosts that honor per-directory rewrite rules.
4. Make `storage/` accessible only to the account running PHP, using mode `0700` on compatible shared hosting. Ensure PHP can write to `storage/`, `storage/attachments/`, `storage/avatars/` and `storage/logs/`. The bundled `storage/emojis/` directory must be readable.
5. Use the file manager to create `storage/setup.json` with mode `0600`. Substitute the exact HTTPS origin without a final slash and the dedicated database details. Generate a unique operator token with a password manager. Use 64 random letters and digits.

```json
{
  "url": "https://your-test-domain.example",
  "bootstrap_token": "REPLACE_WITH_A_GENERATED_OPERATOR_TOKEN",
  "database": {
    "host": "localhost",
    "name": "your_test_database",
    "user": "your_test_database_user",
    "password": "REPLACE_WITH_THE_DEDICATED_DATABASE_PASSWORD"
  }
}
```

Keep the operator token and database password private. Use the setup form for the token and the hosting panel for the database password.

## Configure the public web server and HTTPS

The package provides Apache 2.4 per-directory rules. It relies on the host for the virtual host, certificate, PHP handler and any CDN, reverse proxy or firewall. A host that ignores `.htaccess` must implement and verify equivalent routing and deny rules before use.

- Use a dedicated virtual host for the canonical public name and port. Reject other authorities at the default virtual host or edge. Keep the application origin and its PHP and database listeners reachable only by the systems that need them. If a separate public edge is present, limit origin traffic to that edge and verify TLS on the origin connection when it crosses an untrusted network.
- Terminate TLS at the public edge and verify the certificate, TLS policy and renewal. Redirect HTTP GET and HEAD to the configured HTTPS host without forwarding sensitive query strings. Reject mutations on cleartext HTTP and keep any HTTP certificate challenge read-only. Check the redirect and certificate behavior for static files as well as application routes.
- Disable Apache MultiViews in the site's directory configuration so extensionless application routes reach PHP. The distributed rules serve files directly from `assets/` and `fonts/`, plus `robots.txt`, `service-worker.js` and the read-only certificate validation paths. Keep these trees limited to public content and avoid links to private paths. Review any operator-provided files at the document root before updating.
- Set total body limits at the public edge and web server before PHP parses the request. Apache `LimitRequestBody` belongs in the virtual host or directory configuration for a host that restricts overrides. Match the effective mounted URLs. Keep small limits for sign-in, recovery, verification, installation and administration. The installer already checks a 16 KiB declared length in PHP. Leave enough room on `/api/attachments/upload`, `/documents/upload` and `/settings/avatar` for their configured file maximum plus multipart overhead. Ensure PHP's `post_max_size` also includes that overhead and `upload_max_filesize` accommodates the permitted file size. Test an accepted upload and an HTTP 413 at the chosen limits.
- Bound receipt of slow headers and bodies at the public edge and web server. Apache `RequestReadTimeout` is a server or virtual-host setting. Coordinate proxy upstream and PHP execution deadlines using measured requests, including a slow permitted upload and concurrent calls. Signaling uses ordinary short HTTP requests and media uses WebRTC. The web server needs no WebSocket upgrade rule for Causette.

## Configure trusted proxy information

Use the full public HTTPS address in `url`, including a non-default port or mounted path when applicable. Leave `trusted_proxies` absent for direct HTTPS. When a proxy terminates the browser's TLS connection, add the proxy IPs as a `trusted_proxies` array in the private configuration. Setup carries this value into `storage/causette.json`. Use addresses assigned by the hosting provider to the immediate proxy that PHP sees in `REMOTE_ADDR`.

The approved proxy must replace every received `X-Forwarded-Proto` value with one `https` or `http` value based on the browser connection. Preserve the public `Host` and its configured port, and restrict direct access to the backend. Strip other client-supplied forwarding headers. Causette ignores forwarded hosts, ports and client addresses. Missing or ambiguous scheme reports from an approved proxy produce an error.

Password checks at sign-in and in sensitive settings each have an eight-check budget per account per ten-minute window. Sign-in by username and by email draws from the same account budget. Authentication operations share budgets of 48 per network bucket and 480 site-wide per minute. Successful sign-ins leave the counters in place until their windows expire.

Once the sign-in budget for an account runs out, Causette refuses all password checks for that account until the next window, including attempts with the correct password.

If PHP receives the proxy address in `REMOTE_ADDR`, visitors share a network budget. A hosting provider can configure [Apache `mod_remoteip`](https://httpd.apache.org/docs/2.4/mod/mod_remoteip.html) or its equivalent to supply the client address. Trust only the provider's actual proxy addresses and have the proxy overwrite the header it supplies. Once `REMOTE_ADDR` contains the client address, use HTTPS from the proxy to the backend so that PHP still sees a secure request. Check that the site and sign-in work over HTTPS through the proxy after the change.

For a mounted path, the web server must route that public prefix to the dedicated `public_html/` directory while preserving the request path. Keep `storage/` private and outside every document root. Local Apache tests exercise installed browser navigation at a mounted path, including when the mount is `/api` and an application API path begins with a second `/api` segment. The service worker script and scope use the same public mount. The shared-hosting profile uses a dedicated domain or subdomain.

The distributed Apache rules deny direct requests for hidden files, internal code, backups, logs and configuration files. They allow the certificate challenge paths and keep attachment routes in the application. Use your hosting panel's directory protection to add HTTP Basic authentication to an HTTPS test site. Keep its password file outside all document roots. The protection may be inherited from the site's parent directory. Preserve the panel-managed authentication settings when updating the application rules.

## Check edge rate limits and response headers

Keep application account and challenge limits enabled. Apply an additional edge budget to POST requests for sign-in, registration, MFA, email verification and resends, recovery, and setup and update actions. Use the client's validated address at that layer and test users sharing an address. Tune limits using several active tabs and an ongoing call before enforcing rules on polls. Chat, notifications and call signaling send frequent requests, and the application already limits matched API routes.

PHP sets the page CSP, cookie attributes, referrer policy and permissions policy. Keep camera and microphone available to the same origin. Apache normalizes `X-Content-Type-Options` when `mod_headers` is available. PHP sends host-only HSTS on validated HTTPS routes. If the edge supplies HSTS for static responses and edge errors as well, have it replace the upstream field so the public response carries exactly one policy. Verify subdomain ownership and HTTPS support before considering `includeSubDomains` or preload. A parent domain policy may already apply.

Preserve the application policies and prevent shared caching of login, setup, recovery, API and private downloads. Causette uses same-origin requests. Leave CORS grants absent unless a separate integration has been reviewed. Check headers on final responses from the public edge, including errors and redirects. A proposed tighter CSP can first be evaluated as `Content-Security-Policy-Report-Only` while the enforced CSP remains in place. Keep debug error output disabled.

Export or record the prior hosting settings and keep a copy of the previous package before applying the changes. If an edge size, timeout or rate rule disrupts a required flow, restore that rule's previous value while keeping the application checks active. If the Apache static rules need to be rolled back, restore the previous `public_html/.htaccess` and remove any private files or links found under the web root. An HSTS policy remains cached until it expires or the browser receives a replacement policy over valid HTTPS. To clear this host's dynamic policy, send `max-age=0` over HTTPS from its owning layer. Parent and preload policies are managed independently.

## Install in the browser

1. Open `/install` at the exact HTTPS address in the setup file. Enter the operator token. The administrator form appears after verification, with a ten-minute authorization window.
2. Enter a synthetic administrator email, choose a username and generate a unique password. Submit the form and record the PHP and database server versions shown on the completion page.
3. Sign in with the new administrator account. Check the database web interface for the administrator and the application version setting. Reopen `/install` in a separate browser session and verify that setup is unavailable.
4. In the file manager, create a temporary plain text file with a random filename and harmless text under `storage/`. Confirm that the corresponding HTTPS URL under `/storage/` returns 403 or 404 without serving the file. Check `/docs/install.md` and `/app/install/schema-v1.sql` the same way and confirm those files are present in the extracted package through the file manager. If the browser shows a generic error page, check the HTTP status in the hosting panel's access log. Remove the temporary file through the file manager.

Completion writes `storage/causette.json` with the connection settings, the installation identifier and two generated keys. It also creates `storage/integration-keys.json` with a separate encryption key for stored SMTP and VAPID secrets. Both files require mode `0600`. Causette checks the installation identifier against the database before serving the application. Keep both files in the matching private backup. A successful installation removes `setup.json` when the host permits deletion. If the panel still shows it, remove it there once sign-in and the setup lockout have been verified.

## Resume an interrupted installation

Use the same site directory, package, setup file and database. Follow any error message about permissions, available extensions or a setup request already in progress. After the prior request finishes, reopen `/install`, reauthorize and submit the original administrator details again. Keep `install-state.json` in place while resuming. It records the schema steps associated with this database.

If the setup reports a database or journal mismatch, stop and check the database selection and package in the hosting panel. Preserve any database and files you need to retain. Start a fresh attempt in a separate site directory with a new empty database if the original state cannot be restored.

Use the [import guide](import.md) to move an existing upstream backup. The [maintenance guide](maintenance.md) covers backups, updates and restore rehearsals.
