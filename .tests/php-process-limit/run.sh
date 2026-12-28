#!/usr/bin/env bash
# PHP process limit, proved against a PHP-FPM that really reaches it. Starts its own PHP-FPM and nginx, with pools of 2 processes,
# on its own ports and sockets: no shared service is changed or reloaded. Own site tests-php-limit (made by setup-site.sh).
# For each kind of pool: a real analysis first (not reached), then bursts of 6 slow requests at once, then a real analysis again.
#   .tests/php-process-limit/run.sh [mode...]      modes: dynamic steady ondemand static tcp disabled
# PHP-FPM counts again only after it has stopped and restarted a process, so the bursts are separate spells: spare processes are
# stopped in between. "steady" keeps both processes, and shows that repeated bursts are then counted once.
export SSPA_SCENARIO="${SSPA_SCENARIO:-tests-php-limit}"
source "$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/env.sh"
set -uo pipefail
[ -f "$SSPA_SITE_DIR/wp-config.php" ] || "$PLUGIN_DIR/.tests/setup-site.sh" || exit 1
sspa_require_site || exit 1; sync_plugin || exit 1
FPM="${PHP_FPM:-$(command -v php-fpm8.5 || command -v php-fpm || ls /usr/sbin/php-fpm8* /opt/homebrew/opt/php*/sbin/php-fpm 2>/dev/null | tail -1)}"
[ -x "$FPM" ] || { echo "no php-fpm found"; exit 1; }
HOSTNAME_ONLY=$(printf %s "$SSPA_SITE_URL" | sed -E 's#https?://([^:/]+).*#\1#'); PORT="${SSPA_LIMIT_PORT:-8391}"
D=$(mktemp -d /tmp/sspa-limit.XXXXXX); FAILS=0; FPM_PID=''; NGINX_PID=''; OLD_HOME=$(cli option get home); OLD_SITEURL=$(cli option get siteurl)
stop() { [ -z "$FPM_PID" ] || { kill "$FPM_PID" 2>/dev/null; wait "$FPM_PID" 2>/dev/null; }; FPM_PID=''; }
trap 'stop; [ -z "$NGINX_PID" ] || kill "$NGINX_PID" 2>/dev/null; cli option update home "$OLD_HOME" --quiet; cli option update siteurl "$OLD_SITEURL" --quiet' EXIT
t() { if [ "$1" = 0 ]; then echo "PASS: $2"; else echo "FAIL: $2"; FAILS=$((FAILS+1)); fi; }
url="http://$HOSTNAME_ONLY:$PORT"
get() { curl -s --max-time 40 --resolve "$HOSTNAME_ONLY:$PORT:127.0.0.1" "$url/$1"; }
mkdir -p "$SSPA_SITE_DIR/wp-content/mu-plugins"; ln -sfn "$PLUGIN_DIR/.tests/php-process-limit/fixture.php" "$SSPA_SITE_DIR/wp-content/mu-plugins/000-sspa-php-limit.php"
cli option update home "$url" --quiet; cli option update siteurl "$url" --quiet
cli eval '$r = SSPA_Helper_Files::enable_profiler(); if (is_wp_error($r)) { WP_CLI::error($r->get_error_message()); }' || exit 1
MIME=$(ls /etc/nginx/mime.types /opt/homebrew/etc/nginx/mime.types 2>/dev/null | head -1); PARAMS=$(ls /etc/nginx/fastcgi_params /opt/homebrew/etc/nginx/fastcgi_params 2>/dev/null | head -1)

start() { # mode
  local pm=$1 listen="$D/php.sock" extra='' pass spare=1
  [ "$1" = steady ] && { pm=dynamic; spare=2; }
  [ "$1" = ondemand ] && extra='pm.process_idle_timeout = 1s'
  [ "$1" = tcp ] && { pm=dynamic; listen="127.0.0.1:$((PORT+1))"; }
  [ "$1" = disabled ] && { pm=dynamic; extra='php_admin_value[disable_functions] = fpm_get_status'; }
  pass=$listen; [ "$1" = tcp ] || pass="unix:$listen"
  [ $pm = dynamic ] && extra="$extra"$'\n''pm.start_servers = 1'$'\n''pm.min_spare_servers = 1'$'\n'"pm.max_spare_servers = $spare"
  printf '[global]\nerror_log = %s/fpm.log\ndaemonize = no\n[sspa-limit]\nlisten = %s\npm = %s\npm.max_children = 2\n%s\nphp_admin_value[memory_limit] = 512M\n' "$D" "$listen" $pm "$extra" > "$D/fpm.conf"
  cat > "$D/nginx.conf" <<N
pid $D/nginx.pid; error_log $D/nginx.log; daemon off; worker_processes 1;
events { worker_connections 256; }
http { include $MIME; access_log off; client_body_temp_path $D/b; proxy_temp_path $D/p; fastcgi_temp_path $D/f; uwsgi_temp_path $D/u; scgi_temp_path $D/s;
 server { listen 127.0.0.1:$PORT; listen [::1]:$PORT; server_name $HOSTNAME_ONLY; root $SSPA_SITE_DIR; index index.php;
  location / { try_files \$uri \$uri/ /index.php?\$args; }
  location ~ \.php\$ { include $PARAMS; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_read_timeout 60s; fastcgi_pass $pass; } } }
N
  stop; [ -z "$NGINX_PID" ] || { kill "$NGINX_PID"; wait "$NGINX_PID" 2>/dev/null; }
  "$FPM" -F -y "$D/fpm.conf" > "$D/fpm.out" 2>&1 & FPM_PID=$!
  nginx -p "$D" -c "$D/nginx.conf" > "$D/nginx.out" 2>&1 & NGINX_PID=$!
  for _ in $(seq 40); do [ "$(get '?sspa_test_slow=1')" ] && return 0; sleep 0.25; done
  echo "own PHP did not start"; tail -5 "$D/fpm.out" "$D/nginx.out"; exit 1
}
analyse() { # prints: count|busy|row|severity|headline
  cli eval '
    $id = SSPA_Run_Controller::start(array("type" => "spot", "page_keys" => array("home"), "user_id" => 1));
    if (is_wp_error($id)) { echo "ERROR|", $id->get_error_message(); return; }
    $end = time() + 120;
    do { SSPA_Run_Controller::process_batch($id); $s = SSPA_Run_Controller::status($id); } while ($s && in_array($s["status"], array("crawling", "analysing"), true) && time() < $end);
    global $wpdb;
    $blob = $wpdb->get_var($wpdb->prepare("SELECT profile_blob FROM %i WHERE run_id = %d AND profile_blob IS NOT NULL ORDER BY id LIMIT 1", SSPA_Schema::table("profiles"), $id));
    $c = json_decode((string) @gzuncompress((string) $blob), true); $f = $c["environment"]["php_processes"] ?? array();
    preg_match("~PHP process limit</th><td>(.*?)</td>~", SSPA_Profile_Panel::environment_html($c), $m);
    $r = SSPA_Insights::standalone($id, "php_process_limit");
    echo $f["limit_reached"] ?? "-", "|", $f["most_busy"] ?? "-", "|", html_entity_decode($m[1] ?? "", ENT_QUOTES), "|", $r["severity"] ?? "none", "|", $r ? SSPA_Insights::render($r)["headline"] : "";' 2>/dev/null | tail -1
}
# A burst: 6 slow requests at once. Prints the longest wait the client saw and the longest time PHP itself ran, in ms.
burst() { local i p=(); for i in 1 2 3 4 5 6; do curl -s --max-time 40 --resolve "$HOSTNAME_ONLY:$PORT:127.0.0.1" -w ' %{time_total}\n' "$url/?sspa_test_slow=1200" > "$D/r$i" & p+=($!); done; wait "${p[@]}"
  cat "$D"/r[1-6] | awk '{ if ($1>o) o=$1; if ($2*1000>w) w=$2*1000 } END { printf "%d %d\n", w, o }'; }
fpm() { get '?sspa_test_fpm=1' | php -r '$s=json_decode(stream_get_contents(STDIN),true); echo $s[$argv[1]] ?? "-";' "$1"; }

for mode in ${@:-dynamic steady ondemand static tcp disabled}; do
  echo "== $mode, 2 processes"; start "$mode"
  IFS='|' read -r n busy row sev head <<< "$(analyse)"; echo "   one request at a time: $row; finding: $sev"
  if [ "$mode" = disabled ]; then
    [ "$row" = "Can't be measured on this server" ] && [ "$sev" = none ]; t $? "disabled function: the row says it can't be measured, and no finding"
    IFS='|' read -r n busy row sev head <<< "$(burst > /dev/null; burst > /dev/null; burst > /dev/null; analyse)"
    [ "$row" = "Can't be measured on this server" ] && [ "$sev" = none ]; t $? "and still after the limit was reached"
    continue
  fi
  [ "$sev" = none ]; t $? "$mode: one request at a time gives no finding (count $n)"
  if [ "$mode" = ondemand ]; then
    get '?sspa_test_slow=600' > /dev/null & a=$!; get '?sspa_test_slow=600' > /dev/null; wait $a; before=$(fpm max-children-reached)
    get '?sspa_test_slow=300' > /dev/null; echo "   both processes started, then single requests with one free: count $before -> $(fpm max-children-reached)"
  fi
  base=$(fpm max-children-reached)
  for i in 1 2 3; do sleep 4; read -r waited own <<< "$(burst)"; echo "   burst $i: longest request $waited ms, longest inside PHP $own ms, count $(fpm max-children-reached)"; [ "$waited" -ge $((own * 2)) ]; t $? "$mode: requests really waited for a process"; done
  echo "   queue figure: $(fpm max-listen-queue) (tcp can read it, a Unix socket always says 0)"
  IFS='|' read -r n busy row sev head <<< "$(analyse)"; echo "   after the bursts: $row; finding: $sev; $head"
  if [ "$mode" = static ]; then
    [[ "$row" == "All 2 processes were busy"* ]] && [ "$sev" = none ]; t $? "static: the row says all were busy, and no finding, as PHP keeps no count"
  else
    [ "$n" -gt "$base" ] && [[ "$row" == Reached* ]]; t $? "$mode: the row says the limit was reached ($base -> $n)"
    if [ "$mode" = steady ]; then [ "$n" = 1 ] && [ "$sev" = none ] && [[ "$row" == "Reached at least once"* ]]; t $? "steady: three bursts are counted once, so the row says at least once"; continue; fi
    want=none; [ "$n" -ge 3 ] && want=warn; [ "$n" -ge 24 ] && want=critical
    [ "$sev" = "$want" ] && [ "$n" -ge 3 ]; t $? "$mode: and the finding is there ($sev for $n)"
  fi
done
out=$(cli eval 'require_once SSPA_PLUGIN_DIR . "profiler/class-sspa-environment-probe.php"; $m = new ReflectionMethod("SSPA_Environment_Probe", "php_processes"); if (PHP_VERSION_ID < 80100) { $m->setAccessible(true); } echo SSPA_Php_Process_Limit::row($m->invoke(null));' 2>/dev/null)
[ "$out" = "Can't be measured on this server" ]; t $? "PHP without PHP-FPM (WP-CLI): can't be measured"
echo "failed: $FAILS"; [ "$FAILS" = 0 ]
