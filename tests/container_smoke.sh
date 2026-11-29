#!/bin/bash
# Starts the add-on image the way Home Assistant does (an empty /data) and
# checks it really serves GRACe, whichever PHP the image picked:
#
#   - nginx, PHP-FPM (with /etc/grace/php-fpm.conf) and the report reminder
#     service all stay up, and PHP-FPM answers nginx's health check
#   - with the demo data in, every page the Tracking, Reporting and
#     Administration hubs link to answers through nginx and PHP-FPM
#   - the report reminder check runs
#   - PHP says nothing in the log, with every warning and deprecation shown
#     (Alpine's php.ini hides deprecations, so this adds a setting that
#     shows them, for this run only)
#
#   bash tests/container_smoke.sh IMAGE [PLATFORM]
#
# Needs Docker and curl. CI runs it on every image it builds
# (.github/workflows/ci.yml). It never touches the /data on this machine.
set -euo pipefail
cd "$(dirname "$0")/.."

IMAGE=${1:?usage: bash tests/container_smoke.sh IMAGE [PLATFORM]}
PLATFORM=${2:-linux/amd64}
PORT=${SMOKE_PORT:-8420}
NAME=grace-smoke-$$
DATA=$(mktemp -d)
INI=$(mktemp -d)
fail=0

cleanup() {
    docker rm -f "$NAME" >/dev/null 2>&1 || true
    # The container's files in /data belong to root
    docker run --rm --platform "$PLATFORM" -v "$DATA:/data" --entrypoint /bin/sh "$IMAGE" -c 'rm -rf /data/* /data/.[!.]*' >/dev/null 2>&1 || true
    rm -rf "$DATA" "$INI"
}
trap cleanup EXIT

php=$(docker run --rm --platform "$PLATFORM" --entrypoint cat "$IMAGE" /etc/grace-php)
echo "== $IMAGE ($PLATFORM), $php"
printf 'error_reporting = -1\nlog_errors = On\n' > "$INI/99-smoke.ini"

docker run -d --name "$NAME" --platform "$PLATFORM" -p "127.0.0.1:$PORT:8420" \
    -v "$DATA:/data" -v "$PWD:/repo:ro" -v "$INI/99-smoke.ini:/etc/$php/conf.d/99-smoke.ini:ro" \
    "$IMAGE" >/dev/null

URL="http://127.0.0.1:$PORT"
up=0
for _ in $(seq 1 90); do
    if [ "$(curl -s -o /dev/null -w '%{http_code}' "$URL/index.php" || true)" != 000 ]; then
        up=1
        break
    fi
    sleep 1
done
if [ "$up" -ne 1 ]; then
    echo "FAIL: GRACe never answered. The log:" >&2
    docker logs "$NAME" >&2
    exit 1
fi
echo "  ok: answering on port 8420"

# The services. Each one has to stay up, not keep restarting.
sleep 5
for service in nginx php-fpm report-reminders; do
    status=$(docker exec "$NAME" s6-svstat /run/service/$service 2>&1 || true)
    if [[ $status =~ ^up\ \(pid\ [0-9]+.*\)\ ([0-9]+)\ seconds ]] && [ "${BASH_REMATCH[1]}" -ge 3 ]; then
        echo "  ok: $service is up ($status)"
    else
        echo "FAIL: $service isn't staying up: $status" >&2
        fail=1
    fi
done
# PHP-FPM names its process "php-fpm: master process (<settings file>)".
# Under ARM emulation (QEMU) ps shows the command line it started with.
if docker exec "$NAME" ps -o args | grep -qE 'php-fpm: master process \(/etc/grace/php-fpm\.conf\)|/usr/local/sbin/php-fpm .*-y /etc/grace/php-fpm\.conf'; then
    echo "  ok: PHP-FPM runs with /etc/grace/php-fpm.conf"
else
    echo "FAIL: no PHP-FPM with /etc/grace/php-fpm.conf:" >&2
    docker exec "$NAME" ps -o args >&2
    fail=1
fi
if [ "$(docker exec "$NAME" curl -fsS http://127.0.0.1:8420/php-fpm-ping 2>&1)" = pong ]; then
    echo "  ok: PHP-FPM answers nginx's health check"
else
    echo "FAIL: /php-fpm-ping didn't say pong" >&2
    fail=1
fi

# The demo data (tests/seed_demo_data.php), into this container's /data only
if docker exec "$NAME" /usr/local/bin/php /repo/tests/seed_demo_data.php --force > "$INI/seed.log" 2>&1; then
    echo "  ok: demo data in"
else
    echo "FAIL: the demo data didn't go in:" >&2
    cat "$INI/seed.log" >&2
    fail=1
fi

# Every page the hubs link to
pages=$(for hub in dashboard.php tracking.php reporting.php administration.php; do
    curl -fsS "$URL/$hub" || echo "FAIL: $hub didn't load" >&2
done | grep -oE 'href="[a-z_]+\.php(\?[^"#]*)?"' | sed 's/^href="//; s/"$//' | sort -u || true)
count=0
for page in $pages get_companies.php get_all_genetics.php get_annual_plant_stocktake.php get_plants_for_harvest.php; do
    code=$(curl -s -o "$INI/page" -w '%{http_code}' "$URL/$page" || true)
    count=$((count + 1))
    if [ "$code" != 200 ]; then
        echo "FAIL: $page answered $code" >&2
        fail=1
    fi
done
if [ "$count" -lt 30 ]; then
    echo "FAIL: only found $count pages to load" >&2
    fail=1
else
    echo "  ok: $count pages answer with the demo data in"
fi

# The report reminder check, the way its service runs it
if docker exec "$NAME" /usr/local/bin/php /www/public/report_reminder_notify.php >> "$INI/seed.log" 2>&1; then
    echo "  ok: the report reminder check runs"
else
    echo "FAIL: the report reminder check failed:" >&2
    cat "$INI/seed.log" >&2
    fail=1
fi

# PHP's own messages reach the log through nginx ("FastCGI sent in stderr")
# or straight from the command line. GRACe's notes to itself (error_log(),
# like the one-off data fixes on a new install) aren't counted.
if { docker logs "$NAME" 2>&1; cat "$INI/seed.log"; } | grep -E 'PHP (Warning|Notice|Deprecated|Fatal error|Parse error)'; then
    echo "FAIL: PHP reported problems (above)" >&2
    fail=1
else
    echo "  ok: nothing from PHP in the log"
fi

if [ "$fail" -ne 0 ]; then
    echo "Container smoke test FAILED. The whole log:" >&2
    docker logs "$NAME" >&2
    exit 1
fi
echo "Container smoke test OK"
