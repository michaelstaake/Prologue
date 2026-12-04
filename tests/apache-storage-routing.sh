#!/bin/sh
set -eu

# Run inside a disposable Apache environment with a writable /tmp and loopback.
fixture=$(mktemp -d /tmp/causette-apache.XXXXXX)
chmod 755 "$fixture"
package="$fixture/site"
public="$package/public_html"
mkdir -p "$public/storage/logs" "$public/storage/documents" "$public/app/install" "$public/assets" "$public/fonts" \
    "$public/.well-known/acme-challenge" "$public/.well-known/pki-validation" "$public/docs" \
    "$package/docs" "$package/storage/attachments"
cp "$1" "$public/.htaccess"
for path in docs storage; do
    rule="$(dirname "$1")/../$path/.htaccess"
    if [ -f "$rule" ]; then cp "$rule" "$package/$path/.htaccess"; fi
done
printf '%s\n' 'operator guide' > "$public/docs/install.md"
printf '%s\n' 'operator guide' > "$package/docs/install.md"
printf '%s\n' 'dummy configuration' > "$package/storage/causette.json"
printf '%s\n' 'dummy attachment' > "$package/storage/attachments/fixture.txt"
printf '%s\n' 'public asset' > "$public/assets/public.txt"
printf '%s\n' 'public asset' > "$public/robots.txt"
printf '%s\n' 'service worker fixture' > "$public/service-worker.js"
printf '%s\n' 'font fixture' > "$public/fonts/fixture.woff2"
printf '%s\n' 'private fixture' > "$public/operator-notes.txt"
printf '%s\n' 'front controller' > "$public/index.php"
printf '%s\n' 'private fixture' > "$public/storage/logs/fixture.txt"
printf '%s\n' 'private document fixture' > "$public/storage/documents/f0123456789abcdef0123456789abcde"
printf '%s\n' 'internal fixture' > "$public/app/install/schema-v1.sql"
printf '%s\n' 'script fixture' > "$public/assets/chat.js"
printf '%s\n' 'certificate fixture' > "$public/.well-known/acme-challenge/fixture_token"
printf '%s\n' 'certificate fixture' > "$public/.well-known/pki-validation/check.txt"
for path in .env assets/.private backup.sql.gz public.txt.bak accidentally-uploaded.zip probe.php probe.php.txt; do
    printf '%s\n' 'private fixture' > "$public/$path"
done

cat > "$fixture/httpd.conf" <<EOF
ServerRoot "$fixture"
ServerName localhost
Listen 127.0.0.1:8080
Listen 127.0.0.1:8081
PidFile "$fixture/httpd.pid"
ErrorLog "$fixture/error.log"
LoadModule mpm_event_module /usr/lib/apache2/modules/mod_mpm_event.so
LoadModule authz_core_module /usr/lib/apache2/modules/mod_authz_core.so
LoadModule headers_module /usr/lib/apache2/modules/mod_headers.so
LoadModule negotiation_module /usr/lib/apache2/modules/mod_negotiation.so
LoadModule mime_module /usr/lib/apache2/modules/mod_mime.so
LoadModule rewrite_module /usr/lib/apache2/modules/mod_rewrite.so
TypesConfig /etc/mime.types
User www-data
Group www-data
StartServers 1
ThreadsPerChild 4
MinSpareThreads 4
MaxSpareThreads 8
MaxRequestWorkers 8
DocumentRoot "$public"
<VirtualHost 127.0.0.1:8081>
    DocumentRoot "$package"
    <Directory "$package">
        Options FollowSymLinks
        AllowOverride FileInfo Options
        Require all granted
    </Directory>
</VirtualHost>
<Directory "$public">
    Options FollowSymLinks
    AllowOverride FileInfo Options
    Require all granted
</Directory>
EOF

apache2 -f "$fixture/httpd.conf" -t
apache2 -f "$fixture/httpd.conf" -DFOREGROUND &
server=$!
trap 'result=$?; if [ "$result" -ne 0 ] && [ -f "$fixture/error.log" ]; then tail -n 15 "$fixture/error.log" >&2; fi; kill "$server" 2>/dev/null || true; wait "$server" 2>/dev/null || true' EXIT

curl_local() {
    curl --noproxy '*' --connect-timeout 1 --max-time 3 --silent --show-error "$@"
}

origin=http://127.0.0.1:8080
for attempt in 1 2 3 4 5; do
    if curl_local --fail --output /dev/null "$origin/assets/public.txt" 2>/dev/null; then
        break
    fi
    sleep 1
done

test "$(curl_local --fail "$origin/assets/public.txt")" = 'public asset'
test "$(curl_local --fail "$origin/robots.txt")" = 'public asset'
test "$(curl_local --fail "$origin/service-worker.js")" = 'service worker fixture'
test "$(curl_local --fail "$origin/fonts/fixture.woff2")" = 'font fixture'
test "$(curl_local --fail "$origin/")" = 'front controller'
test "$(curl_local --fail "$origin/a/fixture.txt")" = 'front controller'
test "$(curl_local --fail "$origin/a/fixture.zip")" = 'front controller'
test "$(curl_local --fail "$origin/install")" = 'front controller'
test "$(curl_local --fail --data 'fixture=yes' "$origin/api/messages")" = 'front controller'
test "$(curl_local --fail "$origin/assets/chat.js")" = 'script fixture'
test "$(curl_local --fail --head "$origin/assets/chat.js" | grep -ic '^X-Content-Type-Options: nosniff')" = 1
for path in /.well-known/acme-challenge/fixture_token /.well-known/pki-validation/check.txt; do
    test "$(curl_local --fail "$origin$path")" = 'certificate fixture'
done
failed=0
if [ "$(curl_local --fail "$origin/assets/public")" != 'front controller' ]; then
    printf '%s\n' 'Expected an extensionless path to reach the front controller without content negotiation.' >&2
    failed=1
fi
for path in /storage /storage/ /storage/logs/fixture.txt /STORAGE/logs/fixture.txt \
    /storage/documents/f0123456789abcdef0123456789abcde /STORAGE/DOCUMENTS/f0123456789abcdef0123456789abcde \
    /app/install/schema-v1.sql /vendor/example.php /.env /assets/.private /backup.sql.gz \
    /public.txt.bak /accidentally-uploaded.zip /probe.php /probe.php.txt /operator-notes.txt; do
    status=$(curl_local --output /dev/null --write-out '%{http_code}' "$origin$path")
    if [ "$status" != 403 ]; then
        printf 'Expected HTTP 403 for %s, got %s\n' "$path" "$status" >&2
        failed=1
    fi
done
status=$(curl_local --request PUT --output /dev/null --write-out '%{http_code}' "$origin/api/messages")
test "$status" = 403
status=$(curl_local --request POST --output /dev/null --write-out '%{http_code}' "$origin/.well-known/acme-challenge/fixture_token")
if [ "$status" != 403 ]; then
    printf 'Expected HTTP 403 for POST to the certificate fixture, got %s\n' "$status" >&2
    failed=1
fi
for url in "$origin/docs/install.md" http://127.0.0.1:8081/docs/install.md \
    http://127.0.0.1:8081/storage/causette.json http://127.0.0.1:8081/storage/attachments/fixture.txt; do
    status=$(curl_local --output /dev/null --write-out '%{http_code}' "$url")
    if [ "$status" != 403 ]; then
        printf 'Expected HTTP 403 for %s, got %s\n' "$url" "$status" >&2
        exit 1
    fi
done
test "$failed" = 0
printf '%s\n' 'Apache checks passed for application routing, assets, certificate validation and restricted requests.'
