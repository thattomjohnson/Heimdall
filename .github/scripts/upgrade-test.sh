#!/usr/bin/env bash
# Upgrade test: start the previous published image with an empty /config, add a user
# password, a tile, an appearance and a widget, stop it, start the candidate image on the
# same /config, and check that everything is still there and every migration ran.
#
#   upgrade-test.sh <previous image> <candidate image> <config dir>
set -euo pipefail

prev=$1
cand=$2
config=$3
port=18081

wait_health() {
  local name=$1
  for _ in $(seq 1 90); do
    if curl -fs "http://127.0.0.1:$port/health" | jq -e '.status == "ok"' >/dev/null 2>&1; then return 0; fi
    sleep 2
  done
  docker logs "$name" || true
  echo "::error::$name: /health never answered"
  return 1
}

artisan() {
  local name=$1; shift
  docker exec -e HOME=/tmp "$name" s6-setuidgid abc php /app/www/artisan "$@" --no-ansi
}

mkdir -p "$config"

echo "== previous: $prev"
docker run -d --name up-prev -e PUID=1000 -e PGID=1000 -e TZ=America/New_York \
  -v "$config:/config" -p "$port:80" "$prev"
wait_health up-prev

# Plain table inserts, so the seed works on any version that has these tables.
artisan up-prev tinker --execute '
use Illuminate\Support\Facades\DB;
$now = now();
DB::table("users")->where("id", 1)->update(["password" => bcrypt("upgrade-test"), "email" => "upgrade@example.com"]);
DB::table("items")->insert(["title" => "Upgrade tile", "url" => "https://example.com", "user_id" => 1, "created_at" => $now, "updated_at" => $now]);
DB::table("appearances")->updateOrInsert(["user_id" => 1], ["accent" => "#12ab34", "dim" => 40, "created_at" => $now, "updated_at" => $now]);
DB::table("widgets")->insert(["user_id" => 1, "type" => "clock", "x" => 2, "y" => 1, "w" => 5, "h" => 3, "config" => "[]", "created_at" => $now, "updated_at" => $now]);
echo "seeded\n";
'
docker stop up-prev >/dev/null
docker rm up-prev >/dev/null

echo "== candidate: $cand"
docker run -d --name up-cand -e PUID=1000 -e PGID=1000 -e TZ=America/New_York \
  -v "$config:/config" -p "$port:80" "$cand"
wait_health up-cand

status=$(artisan up-cand migrate:status)
echo "$status"
if echo "$status" | grep -q Pending; then
  echo "::error::migrations still pending after the upgrade"; exit 1
fi

result=$(artisan up-cand tinker --execute '
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
$u = DB::table("users")->where("id", 1)->first();
$w = DB::table("widgets")->where("user_id", 1)->where("type", "clock")->first();
$a = DB::table("appearances")->where("user_id", 1)->first();
echo json_encode([
  "password" => Hash::check("upgrade-test", $u->password),
  "email" => $u->email,
  "tile" => DB::table("items")->where("user_id", 1)->where("title", "Upgrade tile")->whereNull("deleted_at")->count(),
  "accent" => $a->accent ?? null,
  "dim" => (int) ($a->dim ?? 0),
  "widget" => $w ? [(int) $w->x, (int) $w->y, (int) $w->w, (int) $w->h] : null,
]), "\n";
' | tail -n 1)
echo "after upgrade: $result"
echo "$result" | jq -e '
  .password == true and .email == "upgrade@example.com" and .tile == 1
  and .accent == "#12ab34" and .dim == 40 and .widget == [2, 1, 5, 3]' >/dev/null \
  || { echo "::error::data did not survive the upgrade: $result"; exit 1; }

code=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port/")
case "$code" in 200|302) ;; *) docker logs up-cand; echo "::error::dashboard returned $code after the upgrade"; exit 1;; esac

docker stop up-cand >/dev/null
echo "upgrade ok: $prev -> $cand"
