#!/usr/bin/env bash
# Run in a disposable Debian container with nginx, PHP-FPM, php-cli, curl, rsync and python3.
set -euo pipefail
[[ -f /.dockerenv && $EUID == 0 ]] || { echo "Run inside a disposable Docker container" >&2; exit 2; }
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"
chmod 755 "$T"
cleanup() {
  if [[ -n "$NGINX_PID" ]]; then kill "$NGINX_PID" 2>/dev/null || true; fi
  if [[ -n "$FPM_PID" ]]; then kill "$FPM_PID" 2>/dev/null || true; fi
  rm -rf "$T"
}
NGINX_PID="" FPM_PID=""
trap cleanup EXIT
export T
INSTALL_DIR="$T/current"
STATE_DIR="$T/state"
SOURCE_DIR="$T/src"
NGINX_AVAILABLE="$T/site.conf"
NGINX_ENABLED="$T/site.enabled"
RBT_ALLOW_FILE="$T/allow.conf"
DOMAIN=localhost
mkdir -p "$SOURCE_DIR"/{bin,scripts,public}
install -d -o www-data "$STATE_DIR"
touch "$SOURCE_DIR"/scripts/{install.sh,package-release.sh,sesame-portal-update.sh}
echo 'allow 127.0.0.1; deny all;' > "$RBT_ALLOW_FILE"
source <(sed -n '/^copy_release() {$/,/^}$/p; /^ensure_rbt_allow_file() {$/,/^write_cron() {$/ { /^write_cron() {$/!p; }' "$ROOT/scripts/install.sh")

cat > "$SOURCE_DIR/bin/portal" <<'PHP'
<?php
$state = getenv('SESAME_PORTAL_STATE_DIR');
if ($argv[1] !== 'migrate' || realpath(dirname($state).'/current') === dirname(__DIR__)) exit(2);
if (file_exists("$state/fail")) exit(42);
PHP
cat > "$SOURCE_DIR/public/index.php" <<'PHP'
<?php
$state = getenv('SESAME_PORTAL_STATE_DIR');
if (isset($_GET['hold'])) {
    touch("$state/started");
    for ($i=0; $i<1500 && !file_exists("$state/resume"); $i++) usleep(10000);
}
echo require __DIR__.'/version.php';
PHP
echo '<?php return "old";' > "$SOURCE_DIR/public/version.php"
copy_release
[[ -L "$INSTALL_DIR" ]]
echo '<?php return "new";' > "$SOURCE_DIR/public/version.php"
tar -czf "$T/archive.tar.gz" -C "$T" src
# Stub GitHub only. The updater, symlink, FPM and all nginx requests are real.
curl() {
  local out="${!#}"
  case "$out" in
    */commit.json) printf '{"sha":"%d%039d"}' "$REV" 0 > "$out" ;;
    */source.tar.gz) cp "$T/archive.tar.gz" "$out" ;;
    *) return 1 ;;
  esac
}
systemctl() { touch "$T/unexpected-systemctl"; return 1; }
export -f curl systemctl
export SESAME_PORTAL_UPDATE_CONFIG="$T/no-config"
update() {
  REV="$1" bash "$ROOT/scripts/sesame-portal-update.sh" --install-link "$INSTALL_DIR" --state-dir "$STATE_DIR"
}
touch "$STATE_DIR/fail"
previous="$(readlink "$INSTALL_DIR")"
rc=0
update 1 || rc=$?
[[ $rc == 42 && $(readlink "$INSTALL_DIR") == "$previous" ]]
rm "$STATE_DIR/fail"

cat > "$T/fpm.conf" <<CONF
[global]
error_log=$T/fpm.log
[www]
user=www-data
group=www-data
listen=$T/fpm.sock
listen.owner=www-data
pm=static
pm.max_children=6
CONF
fpm="$(find /usr/sbin -name 'php-fpm*' | head -1)"
"$fpm" -F -y "$T/fpm.conf" -d opcache.enable=1 -d opcache.validate_timestamps=0 -d realpath_cache_ttl=600 &
FPM_PID=$!
write_nginx_https "unix:$T/fpm.sock"
[[ $(grep -c 'SCRIPT_FILENAME \$realpath_root' "$NGINX_AVAILABLE") == 4 ]]
write_nginx_http "unix:$T/fpm.sock"
sed -i 's|listen 80;|listen 127.0.0.1:18080;|; /listen \[::\]/d; s|include fastcgi_params;|include /etc/nginx/fastcgi_params;|' "$NGINX_AVAILABLE"
cat > "$T/nginx.conf" <<CONF
user www-data;
pid $T/nginx.pid;
error_log $T/nginx.log;
events {}
http { access_log off; include $NGINX_ENABLED; }
CONF
nginx -c "$T/nginx.conf" -g 'daemon off;' &
NGINX_PID=$!
for i in {1..100}; do
  if [[ -S "$T/fpm.sock" ]] && command curl -fsS http://127.0.0.1:18080/login >/dev/null; then break; fi
  sleep .05
done
command curl -fsS "http://127.0.0.1:18080/login?hold=1" > "$T/held" &
HELD_PID=$!
for i in {1..100}; do [[ -e "$STATE_DIR/started" ]] && break; sleep .05; done
test -e "$STATE_DIR/started"
python3 - <<'PY' &
import concurrent.futures, http.client, os, pathlib, time
from collections import Counter
root = pathlib.Path(os.environ["T"])
routes = ["/login", "/api/sesamedvr/auth", "/admin/floor-plans", "/api/rbt/v1/secrets"]
def run(route):
    client = http.client.HTTPConnection("127.0.0.1",18080,timeout=5)
    counts = Counter()
    end = time.monotonic() + 20
    while time.monotonic() < end:
        switched = (root / "switched").exists()
        client.request("GET", route)
        response = client.getresponse()
        data = response.read().decode()
        assert response.status == 200 and data in ("old","new"), (route,response.status,data[:80])
        if switched:
            assert data == "new", (route,data)
        counts[data] += 1
        if counts["old"] == 10:
            (root / ("ready" + str(routes.index(route)))).touch()
        if switched and counts["new"] >= 100:
            return counts
    raise TimeoutError(route)
with concurrent.futures.ThreadPoolExecutor(4) as pool:
    for route, counts in zip(routes, pool.map(run,routes)):
        print(route, counts)
PY
LOAD_PID=$!
for i in {1..200}; do
  [[ -f "$T/ready0" && -f "$T/ready1" && -f "$T/ready2" && -f "$T/ready3" ]] && break
  sleep .05
done
for i in {0..3}; do test -e "$T/ready$i"; done
update 2
touch "$T/switched" "$STATE_DIR/resume"
wait "$HELD_PID"
wait "$LOAD_PID"
[[ $(cat "$T/held") == old ]]
echo '<?php return "next";' > "$SOURCE_DIR/public/version.php"
tar -czf "$T/archive.tar.gz" -C "$T" src
update 3
for i in {1..20}; do
  [[ $(command curl -fsS http://127.0.0.1:18080/login) == next ]]
done
[[ ! -e "$T/unexpected-systemctl" ]]
echo "Release switch passed: failed migration kept old link, held request stayed on old release, new requests use new release"
