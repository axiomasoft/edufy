#!/usr/bin/env bash
# All listeners are private to this single disposable test container.
set -eu
dir=$1
php_bin=$2
router=$(dirname "$0")/room-router.php
pids=()
stop() {
  if (( ${#pids[@]} )); then
    kill "${pids[@]}" 2>/dev/null || true
    # The test already observed the final room event. Bound the hub's drain while tearing down its backend.
    sleep 0.2
    kill -KILL "${pids[@]}" 2>/dev/null || true
    wait || true
  fi
}
trap stop EXIT
trap 'exit 0' TERM INT
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=localhost \
  -addext 'subjectAltName=IP:127.0.0.1' -keyout "$dir/key.pem" -out "$dir/ca.pem" >/dev/null 2>&1
"$php_bin" -S 127.0.0.1:9030 "$router" &
pids+=("$!")
backend=http://127.0.0.1:9030
redis="redis://${TEST_REVERB_REDIS_HOST}:6379"
env -i PATH="$PATH" DOTENV_CONFIG_PATH=/dev/null VAULTER_BACKEND_URL="$backend" VAULTER_COLLAB_PORT=9031 VAULTER_COLLAB_MANAGEMENT_PORT=9032 \
  VAULTER_COLLAB_ALLOWED_ORIGINS=https://127.0.0.1:9034 VAULTER_COLLAB_STRICT_PROFILE=true VAULTER_COLLAB_MODE=durable VAULTER_COLLAB_CONTROL_REDIS_URL="$redis" \
  VAULTER_COLLAB_WEBHOOK_SECRET="$VAULTER_COLLAB_WEBHOOK_SECRET" node /opt/vaulter-collaboration-hub/src/cli.js serve &
pids+=("$!")
env -i PATH="$PATH" PORT=9033 SHEETS_REALTIME_OWNER_URL="$backend/api/vaulter-sheets/v1/realtime/owner" \
  SHEETS_REALTIME_REDIS_URL="$redis" SHEETS_REALTIME_OWNER_TOKEN_FILE="$SHEETS_REALTIME_OWNER_TOKEN_FILE" \
  node /opt/vaulter-sheets/packages/realtime/dist/server.js &
pids+=("$!")
for pair in '9034 9031' '9035 9033'; do
  read -r tls plain <<< "$pair"
  socat "OPENSSL-LISTEN:$tls,bind=127.0.0.1,reuseaddr,fork,cert=$dir/ca.pem,key=$dir/key.pem,verify=0" "TCP:127.0.0.1:$plain" &
  pids+=("$!")
done
wait -n
