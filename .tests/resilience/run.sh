#!/usr/bin/env bash
# Faults in this plugin's own files, database rows and shutdown work must not take the site down, and the
# administrator must be told. On a real folder from a built zip, over HTTP.
#
#   bash .tests/resilience/run.sh <plugin.zip> [<older-plugin.zip>] [blocks]
#
# blocks: any of files state locks writes update shutdown mixed (default: all; mixed needs the older zip).
# Site: tests-resilience for the wordpress.org edition, tests-resilience-pro for Pro. Left as it ends; reset first.
set -uo pipefail
ZIP=$(readlink -f "${1:?plugin zip}"); OLD=${2:-}; [ -n "$OLD" ] && OLD=$(readlink -f "$OLD")
BLOCKS=" ${3:-files state locks writes update shutdown mixed} "
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"; ROOT="$(cd "$HERE/../.." && pwd)"
PLUGIN_FOLDER=$(unzip -Z1 "$ZIP" | head -1 | cut -d/ -f1); BASE=super-speedy-performance-analysis; COUNT=0; FAILED=0
case "$PLUGIN_FOLDER" in *-pro) export SSPA_SCENARIO=tests-resilience-pro ;; *) export SSPA_SCENARIO=tests-resilience ;; esac
[ -n "${SSPA_RESILIENCE_SITE:-}" ] && export SSPA_SCENARIO=$SSPA_RESILIENCE_SITE
source "$ROOT/.tests/env.sh"
D=$SSPA_SITE_DIR; U=$SSPA_SITE_URL; P=$D/wp-content/plugins/$PLUGIN_FOLDER; MU=$D/wp-content/mu-plugins; LOG=$D/wp-content/debug.log
case "$D" in /var/www/sites/*|/opt/homebrew/var/www/sites/*) ;; *) echo "refusing to use $D"; exit 1 ;; esac
# One working folder per site, on disk: the previous run's goes here, at the start, and this run's stays to be looked at.
TMP=$ROOT/.data/resilience/${SSPA_SCENARIO:?}; rm -rf "$TMP"; mkdir -p "$TMP" || exit 1; JAR=$TMP/cookies
pass() { COUNT=$((COUNT+1)); echo "PASS: $*"; }; fail() { COUNT=$((COUNT+1)); FAILED=$((FAILED+1)); echo "FAIL: $*"; }
is() { [ "$1" = "$2" ] && pass "$3 ($1)" || fail "$3 (got '$1', expected '$2')"; }
ok() { if "${@:2}"; then pass "$1"; else fail "$1"; fi; }
cli() { wp --path="$D" "$@"; }
sql() { cli db query "$1" --skip-column-names 2>/dev/null; }
get() { curl -s -o /dev/null -m 60 -w '%{http_code}' "$@"; }
admin() { curl -s -m 60 -b "$JAR" "$U/wp-admin/$1"; }
fatals() { local n; n=$(grep -aEc "PHP (Fatal|Parse) error" "$LOG" 2>/dev/null); echo "${n:-0}"; }
events() { sql "SELECT COUNT(*) FROM wp_sspa_traffic_events WHERE event_code = 14" | tr -d '[:space:]'; }
change() { "$WORKSPACE/tools/parallel-dev/bin/update-plugin.sh" "$D" "$@"; } # maintenance mode on, the change, OPcache flushed, maintenance mode off
settle() { sleep 3; } # php-fpm looks at changed PHP files at most every 2 s
pages() { # label
    local p codes= before; before=$(fatals)
    for p in / /shop/ /wp-login.php; do codes="$codes $(get "$U$p")"; done
    codes="$codes $(get -b "$JAR" "$U/wp-admin/plugins.php")"
    is "${codes# }" "200 200 200 200" "$1: home, shop, login, wp-admin"
    is "$(( $(fatals) - before ))" 0 "$1: new PHP fatals"
}
visits() { local i; for i in 1 2 3; do curl -s -o /dev/null -b woocommerce_items_in_cart=1 "$U/?visit=$i"; done; }
recorded() { local b; b=$(events); visits; is "$(( $(events) - b ))" "$2" "$1: visits with a basket recorded"; }
record() { # a new recording from the screen
    local nonce answer
    cli eval 'try { $a = SSPA_Traffic_Collection::active(); if ($a) { SSPA_Traffic_Collection::stop((int) $a["id"], true); } } catch (Throwable $e) { echo $e->getMessage(); }' > /dev/null 2>&1
    nonce=$(admin 'admin.php?page=sspa' | grep -o 'var sspa_admin = {[^;]*' | grep -o '"nonce":"[a-f0-9]*"' | head -1 | cut -d'"' -f4)
    answer=$(curl -s -b "$JAR" -d "action=sspa_traffic_start&confirmed=1&duration=1h&nonce=$nonce" "$U/wp-admin/admin-ajax.php")
    case "$answer" in '{"success":true'*'"status":"running"'*) pass "$1: a recording starts from the screen" ;;
        *) fail "$1: a recording starts from the screen: $(printf '%s' "$answer" | sed 's/<[^>]*>//g' | cut -c1-200)" ;; esac
    settle
}
reason() { cli eval '$s = SSPA_Traffic_Collection::status(); echo $s["collection"]["status"], " ", $s["collection"]["stop_reason"];' 2>/dev/null | tail -1; }
says() { # label, text, page: does an administrator's page contain it
    admin "${3:-plugins.php}" > "$TMP/page"
    if grep -qF -- "$2" "$TMP/page"; then pass "$1"; else fail "$1 (not on ${3:-plugins.php}: '$2')"; fi
}
silent() { # label, text, page: the page works and does not show it
    admin "$3" > "$TMP/page"
    if ! grep -qF 'id="wpbody-content"' "$TMP/page"; then fail "$1 ($3 is not an admin screen)"
    elif grep -qF -- "$2" "$TMP/page"; then fail "$1 (on $3: '$2')"; else pass "$1"; fi
}
screens() { # label, text: an error about our own files is for the screens an administrator would act on
    local p
    for p in index.php plugins.php update-core.php; do says "$1: shown on $p" "$2" "$p"; done
    for p in edit.php options-general.php; do silent "$1: not on $p" "$2" "$p"; done
}
stopped() { # label, text the notice must hold
    ok "$1: the recorder has removed itself" test ! -e "$MU/sspa-traffic-observer.php"
    is "$(reason)" "incomplete recorder_error" "$1: stop reason"
    says "$1: an administrator is told why" "$2"
}
unpack() { change rsync -a --delete "$1/" "$P/" || { echo "FAIL: the files could not be changed"; exit 1; }; } # no activation and no wp-admin visit: the installed recorder and loader stay as they are
extract() { mkdir -p "$TMP/$2"; unzip -q "$1" -d "$TMP/$2"; }

echo "=== $U  $(basename "$ZIP") ${OLD:+older $(basename "$OLD")}"
tool=create-site.sh; [ -f "$D/wp-config.php" ] && tool=reset-site.sh
"$WORKSPACE/tools/parallel-dev/bin/$tool" $BASE "$SSPA_SCENARIO" > "$TMP/site.log" 2>&1 || { cat "$TMP/site.log"; exit 1; }
keep=$D/wp-content/moved-aside-$(date +%s); mkdir -p "$keep"
for f in "$D/wp-content/plugins/$BASE" "$D/wp-content/plugins/$BASE-pro" "$MU"/sspa-*.php "$MU"/zz-*.php "$D/wp-content/db.php" "$LOG" "$D/wp-content/uploads/$BASE"; do
    if [ -e "$f" ] || [ -L "$f" ]; then mv "$f" "$keep/"; fi
done
[ -e "$D/wp-content/plugins/woocommerce" ] || ln -s "${SUPERSPEEDY_WP_ROOT:?the main WordPress install, for its WooCommerce}/wp-content/plugins/woocommerce" "$D/wp-content/plugins/woocommerce"
cli config set WP_DEBUG true --raw > /dev/null; cli config set WP_DEBUG_LOG true --raw > /dev/null; cli config set WP_DEBUG_DISPLAY false --raw > /dev/null
cli plugin activate woocommerce > /dev/null 2>&1; cli transient delete _wc_activation_redirect > /dev/null 2>&1
cli option update woocommerce_coming_soon no > /dev/null; cli option update woocommerce_store_pages_only no > /dev/null
cli eval 'WC_Install::create_pages();' > /dev/null 2>&1; cli rewrite structure '/%postname%/' > /dev/null 2>&1
cli plugin install "$ZIP" --activate > "$TMP/install.log" 2>&1 || { cat "$TMP/install.log"; exit 1; }; touch "$LOG"; chmod 666 "$LOG"
extract "$ZIP" new; [ -n "$OLD" ] && extract "$OLD" old
curl -s -o /dev/null -c "$JAR" "$U/wp-login.php"
curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "log=$ADMIN_USER" --data-urlencode "pwd=$ADMIN_PASS" -d "wp-submit=Log+In&testcookie=1" "$U/wp-login.php"
pages "before anything is broken"

if [[ $BLOCKS == *" files "* ]]; then
    echo "--- a recorder file is missing or cut short"
    record files; recorded files 3
    mv "$P/traffic-observer/bootstrap.php" "$TMP/aside"; settle; screens "a file only the recorder uses is missing" "bootstrap.php"
    cp "$TMP/aside" "$P/traffic-observer/bootstrap.php"; settle
    for f in includes/locations.php includes/class-sspa-filesystem.php includes/traffic/class-sspa-traffic-authority.php includes/traffic/class-sspa-traffic-codes.php \
             traffic-observer/bootstrap.php traffic-observer/class-sspa-traffic-hot-path.php; do
        mv "$P/$f" "$TMP/aside"; settle; pages "$f missing"; says "$f missing: an administrator is told" "$(basename "$f")"
        head -c "$(( $(wc -c < "$TMP/aside") / 2 ))" "$TMP/aside" > "$P/$f"; settle; pages "$f cut short"; says "$f cut short: an administrator is told" "$(basename "$f")"
        cp "$TMP/aside" "$P/$f"; settle
    done
    if [ -d "$P/super-speedy-settings" ]; then # not in the wordpress.org edition
        for f in super-speedy-settings.php super-speedy-settings-core.php abstract-class-super-speedy-settings.php class-ssp-mcp.php; do
            cp "$P/super-speedy-settings/$f" "$TMP/aside"
            if [ $f != super-speedy-settings-core.php ]; then # the settings library cannot answer for its own core file
                head -c "$(( $(wc -c < "$TMP/aside") / 2 ))" "$TMP/aside" > "$P/super-speedy-settings/$f"; settle; pages "settings library, $f cut short"; says "settings library, $f cut short: an administrator is told" "$f"
            fi
            rm "$P/super-speedy-settings/$f"; settle; pages "settings library, $f missing"
            is "$(get -b "$JAR" "$U/wp-admin/admin.php?page=sspa")" 200 "settings library, $f missing: our own screen"
            case $f in super-speedy-settings.php|super-speedy-settings-core.php) ;; # without them the plugin has its own menu, as in the wordpress.org edition
                *) says "settings library, $f missing: an administrator is told" "$f" ;; esac
            cp "$TMP/aside" "$P/super-speedy-settings/$f"; settle
        done
    fi
    pages "files restored"; recorded "files restored" 3
    mv "$P/traffic-observer/class-sspa-traffic-hot-path.php" "$TMP/aside"; settle; get "$U/" > /dev/null
    cli eval '$f = get_option("sspa_traffic_fault"); if (is_array($f)) { $f["since"] -= 400; update_option("sspa_traffic_fault", $f, true); }' 2>/dev/null
    get "$U/" > /dev/null; cp "$TMP/aside" "$P/traffic-observer/class-sspa-traffic-hot-path.php"; settle
    ok "a file missing for over five minutes: the recorder has removed itself" test ! -e "$MU/sspa-traffic-observer.php"
    says "a file missing for over five minutes: an administrator is told why" "class-sspa-traffic-hot-path.php"
    mv "$P/includes/class-sspa-mail.php" "$TMP/aside"; settle; pages "a file every page uses is missing"; says "a file every page uses is missing: an administrator is told" "class-sspa-mail.php"
    screens "a file every page uses is missing" "class-sspa-mail.php"
    cp "$TMP/aside" "$P/includes/class-sspa-mail.php"; settle; pages "file restored"
    mv "$P/includes/traffic/class-sspa-traffic-fault.php" "$TMP/aside"; settle; pages "a file loaded when its hook runs is missing"
    screens "a file loaded when its hook runs is missing" "class-sspa-traffic-fault.php"
    cp "$TMP/aside" "$P/includes/traffic/class-sspa-traffic-fault.php"; settle
fi

if [[ $BLOCKS == *" state "* ]]; then
    echo "--- the stored recording state is damaged"
    record state
    sql "UPDATE wp_options SET option_value = 'x' WHERE option_name = 'sspa_traffic_authority'"; cli cache flush > /dev/null 2>&1
    pages "damaged state"; is "$(get -b "$JAR" "$U/wp-admin/admin.php?page=sspa")" 200 "damaged state: our own screen"
    stopped "damaged state" "traffic authority state is invalid"
    record "after damaged state"; recorded "after damaged state" 3
    if admin plugins.php | grep -F "traffic authority state is invalid" > /dev/null; then fail "a new recording clears the notice"; else pass "a new recording clears the notice"; fi
fi

if [[ $BLOCKS == *" locks "* ]]; then
    echo "--- the tables are locked, as a backup without --single-transaction does"
    cat > "$MU/zz-wait-probe.php" <<'X'
<?php // What another plugin's query after the recorder would be allowed to wait.
add_action('plugins_loaded', static function () { add_action('shutdown', static function () {
    global $wpdb; $v = $wpdb->get_row('SELECT @@SESSION.lock_wait_timeout a, @@SESSION.innodb_lock_wait_timeout b, @@GLOBAL.lock_wait_timeout c, @@GLOBAL.innodb_lock_wait_timeout d', ARRAY_A);
    file_put_contents(WP_CONTENT_DIR . '/waits.txt', ($v['a'] === $v['c'] && $v['b'] === $v['d'] ? 'default' : 'changed') . "\n", FILE_APPEND);
}, PHP_INT_MAX); }, 200);
X
    record locks; mv "$D/wp-content/waits.txt" "$keep/" 2>/dev/null; recorded locks 3
    burst() { local i; for i in 1 2 3 4 5 6; do curl -s -o /dev/null -m 60 -b woocommerce_items_in_cart=1 -w '%{http_code} %{time_total}\n' "$U/?burst=$i" & done | sort -k2 -n; }
    tables=$(sql "SHOW TABLES" | sed '/^[[:space:]]*$/d; s/.*/`&` READ/' | paste -sd, -) # WP-CLI prints a blank line on some machines
    db() { cli config get "$1"; }
    usual=$(burst | tail -1 | cut -d" " -f2); echo "   not locked: $usual"
    ( printf 'LOCK TABLES %s; SELECT SLEEP(15);\n' "$tables" | MYSQL_PWD=$(db DB_PASSWORD) mysql -u "$(db DB_USER)" -h "$(db DB_HOST | cut -d: -f1)" "$(db DB_NAME)" > /dev/null 2>"$TMP/lock.err" ) & holder=$!
    sleep 1.5; first=$(burst); second=$(burst)
    echo "$first" | sed 's/^/   first  /'; echo "$second" | sed 's/^/   second /'
    ok "locked tables: the lock was held" test ! -s "$TMP/lock.err"
    is "$(printf '%s\n%s\n' "$first" "$second" | cut -d' ' -f1 | sort -u | tr '\n' ' ')" "200 " "locked tables: every visitor is answered"
    ok "locked tables: the first visitors wait under 2 s longer than usual" awk -v u="$usual" -v t="$(echo "$first" | tail -1 | cut -d' ' -f2)" 'BEGIN{exit !(t-u<2)}'
    ok "locked tables: later visitors wait under 0.7 s longer than usual" awk -v u="$usual" -v t="$(echo "$second" | tail -1 | cut -d' ' -f2)" 'BEGIN{exit !(t-u<0.7)}'
    is "$(sort -u "$D/wp-content/waits.txt")" default "locked tables: the next plugin's queries keep their own limits"
    wait $holder; ok "locked tables: the recording is still on" test -e "$MU/sspa-traffic-observer.php"
    says "locked tables: an administrator is told of the pause" "paused the traffic recording"
    touch -d '3 minutes ago' "$D/wp-content/uploads/$BASE/sspa-traffic-observer.paused" 2>/dev/null
    recorded "after the lock" 3
    is "$(cli eval '$s = SSPA_Traffic_Collection::status(); echo $s["collection"]["pauses"] ?? "none";' 2>/dev/null | tail -1)" 1 "after the lock: pauses reported"
fi

if [[ $BLOCKS == *" writes "* ]]; then
    echo "--- a write is cut short"
    cli --user=1 eval '$r = SSPA_Helper_Files::enable_profiler(); echo is_wp_error($r) ? $r->get_error_message() : "";' 2>/dev/null
    settle
    for target in "$MU/sspa-loader.php" "$D/wp-content/db.php"; do
        name=$(basename "$target"); kb=4; [ "$name" = sspa-loader.php ] && kb=8; ok "$name is installed" test -s "$target"
        printf '\n// an older build\n' >> "$target"; cp "$target" "$TMP/before"
        answer=$(bash -c "trap '' XFSZ; ulimit -f $kb; exec wp --path=$D --user=1 eval '\$r = SSPA_Helper_Files::enable_profiler(); echo is_wp_error(\$r) ? \$r->get_error_message() : \"installed\"; echo json_encode(SSPA_Helper_Files::health());'" 2>/dev/null | tail -1)
        ok "$name: a write cut short leaves the working file as it was" cmp -s "$target" "$TMP/before"
        if [ "$name" = sspa-loader.php ]; then case "$answer" in installed*) fail "$name: the failure is reported ($answer)" ;; *) pass "$name: the failure is reported ($(echo "$answer" | cut -c1-60))" ;; esac; fi
        settle; pages "$name after a write cut short"
        cp "$TMP/before" "$target" # so that a failure here does not spoil what follows
        ok "$name: no part-written file is left" test -z "$(find "$(dirname "$target")" -maxdepth 1 -name '*.tmp-*')"
        cli --user=1 eval 'SSPA_Helper_Files::enable_profiler();' > /dev/null 2>&1
        if grep -q 'an older build' "$target"; then fail "$name: the next write replaces it"; else pass "$name: the next write replaces it"; fi
    done
    cli --user=1 eval 'SSPA_Helper_Files::remove_all();' > /dev/null 2>&1; settle
fi

traffic() { # seconds of four visitors and an administrator, until the file $TMP/stop appears
    local p pids=; for p in / /shop/ /wp-login.php /; do ( while [ ! -e "$TMP/stop" ]; do curl -s -o /dev/null -m 60 -w "%{http_code} $p\n" "$U$p"; done ) & pids="$pids $!"; done
    ( while [ ! -e "$TMP/stop" ]; do curl -s -o /dev/null -m 60 -b "$JAR" -w "%{http_code} admin\n" "$U/wp-admin/index.php"; done ) & wait $pids $!
}
update() { # label zip times: installs under traffic, prints the code counts
    mv "$TMP/stop" "$TMP/stopped" 2>/dev/null; local before; before=$(fatals); traffic > "$TMP/codes" & local t=$! i
    sleep 1; for i in $(seq "$3"); do change wp --path="$D" plugin install "$2" --force > "$TMP/update.log" 2>&1 || { fail "$1: update $i"; tail -3 "$TMP/update.log"; }; sleep 1; done; touch "$TMP/stop"; wait $t
    echo "   $1: $(sort "$TMP/codes" | uniq -c | tr -s ' ' | paste -sd, -)"
    is "$(( $(fatals) - before ))" 0 "$1: new PHP fatals"
    [ "$(fatals)" = "$before" ] || grep -aE "PHP (Fatal|Parse) error" "$LOG" | tail -n "$(( $(fatals) - before ))" | sed -E "s#^\[[^]]*\] ##; s#$D##g" | cut -c1-170 | sort | uniq -c | sort -rn | head -4
}
answered() { # a visitor gets the page, or WordPress's own 503 while maintenance mode is on
    is "$(grep -Evc '^(200|503) ' "$TMP/codes")" 0 "$1: requests answered with neither the page nor the maintenance notice"
    ok "$1: pages were answered" grep -q '^200 ' "$TMP/codes"
}
if [[ $BLOCKS == *" update "* ]]; then
    echo "--- requests while the plugin's files are being replaced"
    cli eval '$a = SSPA_Traffic_Collection::active(); if ($a) { SSPA_Traffic_Collection::stop((int) $a["id"], true); }' > /dev/null 2>&1
    update "recording off" "$ZIP" 5; answered "recording off, five updates"
    record update
    update "recording on" "$ZIP" 5; answered "recording on, five updates"
    settle; pages "after the updates"; recorded "after the updates" 3
fi

if [[ $BLOCKS == *" shutdown "* ]]; then
    echo "--- an error inside the recorder's own work"
    cat > "$MU/zz-late-work.php" <<'X'
<?php // Work another plugin does after the page is sent.
add_action('plugins_loaded', static function () { add_action('shutdown', static function () {
    if (isset($_GET['late'])) { file_put_contents(WP_CONTENT_DIR . '/late.txt', $_GET['late'] . "\n", FILE_APPEND); }
}, PHP_INT_MAX); }, 200);
X
    late() { # name, text the notice must hold
        local before; before=$(fatals); settle
        is "$(get -b woocommerce_items_in_cart=1 "$U/?late=$1")" 200 "$1: the page"
        ok "$1: later shutdown work runs" grep -qx "$1" "$D/wp-content/late.txt"
        is "$(( $(fatals) - before ))" 0 "$1: new PHP fatals"; stopped "$1" "$2"; pages "$1 afterwards"
    }
    record shutdown
    printf '<?php $GLOBALS["ssf_archive_gate_policy"] = array(); function ssf_archive_gate_decision($a, $b, $c) { throw new RuntimeException("gate broke"); }' > "$MU/zz-gate.php"; late gate-throws "gate broke"
    printf '<?php $GLOBALS["ssf_archive_gate_policy"] = array(); function ssf_archive_gate_decision($a, $b, $c, $d) { return array(); }' > "$MU/zz-gate.php"; settle; record "gate arguments"; late gate-arguments "Too few arguments"
    mv "$MU/zz-gate.php" "$keep/"; settle; record basket
    printf '<?php add_action("wp_loaded", static function () { if (isset($_GET["late"])) { WC()->cart = new stdClass; do_action("woocommerce_add_to_cart"); } });' > "$MU/zz-basket.php"
    settle; before=$(fatals); is "$(get "$U/?late=basket")" 200 "basket: the page"; ok "basket: later shutdown work runs" grep -qx basket "$D/wp-content/late.txt"
    is "$(( $(fatals) - before ))" 0 "basket: new PHP fatals"; stopped basket "get_total"; mv "$MU/zz-basket.php" "$keep/"
    settle; record config
    cli eval '$f = SSPA_Traffic_Helper::config_path(); $c = json_decode(file_get_contents($f), true); $c["collection_id"] = array("x"); $c["key_option"] = array("x"); file_put_contents($f, json_encode($c));'
    before=$(fatals); is "$(get -b woocommerce_items_in_cart=1 "$U/?late=config")" 200 "config: the page"
    ok "config: later shutdown work runs" grep -qx config "$D/wp-content/late.txt"; is "$(( $(fatals) - before ))" 0 "config: new PHP fatals"
    # A window that samples what plugins do has hooks of its own.
    sampler() { # label, PHP of another plugin that breaks it, text the notice must hold
        settle; cli eval '$a = SSPA_Traffic_Collection::active(); if ($a) { SSPA_Traffic_Collection::stop((int) $a["id"], true); }' > /dev/null 2>&1
        printf '<?php add_action("wp_ajax_nopriv_zz_sampled", static function () { wp_send_json_success("answered"); }); %s' "$2" > "$MU/zz-sampled.php"
        is "$(cli --user=1 eval '$w = SSPA_Ajax_Profile::start(array("scenario" => "Sampled", "label" => "Sampled", "detail" => true, "endpoints" => array("admin_ajax:zz_sampled"))); echo is_wp_error($w) ? $w->get_error_message() : "started";' 2>/dev/null | tail -1)" started "$1: a window starts"
        settle; before=$(fatals); is "$(curl -s -m 60 -d action=zz_sampled "$U/wp-admin/admin-ajax.php")" '{"success":true,"data":"answered"}' "$1: the answer"
        is "$(( $(fatals) - before ))" 0 "$1: new PHP fatals"; stopped "$1" "$3"; mv "$MU/zz-sampled.php" "$keep/"
    }
    sampler "sampler, another plugin throws" 'function spro_fast_ajax_measurement_context() { throw new RuntimeException("context broke"); }' "context broke"
    mv "$P/traffic-observer/class-sspa-endpoint-detail.php" "$TMP/aside"
    sampler "sampler, its file missing" '' "class-sspa-endpoint-detail.php"
    cp "$TMP/aside" "$P/traffic-observer/class-sspa-endpoint-detail.php"
    mv "$MU/zz-late-work.php" "$keep/"; settle; record "after the errors"; recorded "after the errors" 3
fi

if [[ $BLOCKS == *" mixed "* ]] && [ -n "$OLD" ]; then
    echo "--- an older installed recorder and loader with the new files, and the reverse"
    old_files=$TMP/old/$(ls "$TMP/old"); new_files=$TMP/new/$PLUGIN_FOLDER; hot=traffic-observer/class-sspa-traffic-hot-path.php
    # The copies in mu-plugins are made from mu/: with the same files in both zips there is nothing older to install.
    for f in sspa-loader.php sspa-traffic-observer.php; do
        cmp -s "$old_files/mu/$f" "$new_files/mu/$f" && { echo "FAIL: $f is the same in $(basename "$OLD") and $(basename "$ZIP"): give an older zip"; exit 1; }
    done
    unpack "$old_files"; cli --user=1 eval 'SSPA_Helper_Files::enable_profiler();' > /dev/null 2>&1; record "older build"; recorded "older build" 3
    cp "$MU/sspa-traffic-observer.php" "$TMP/old-observer"; cp "$MU/sspa-loader.php" "$TMP/old-loader"
    unpack "$new_files"; ok "the older recorder is still installed" cmp -s "$MU/sspa-traffic-observer.php" "$TMP/old-observer"
    for p in / /shop/ /wp-login.php; do is "$(get "$U$p")" 200 "older recorder, new files: $p"; done; recorded "older recorder, new files" 3
    mv "$P/$hot" "$TMP/aside"; settle; is "$(get "$U/")" 200 "older recorder, new files, hot path missing"
    head -c 9000 "$TMP/aside" > "$P/$hot"; settle; is "$(get "$U/")" 200 "older recorder, new files, hot path cut short"; cp "$TMP/aside" "$P/$hot"; settle
    is "$(get -b "$JAR" "$U/wp-admin/index.php")" 200 "the first wp-admin page after the update"
    if cmp -s "$MU/sspa-traffic-observer.php" "$TMP/old-observer"; then fail "wp-admin installs the new recorder"; else pass "wp-admin installs the new recorder"; fi
    cli --user=1 eval 'SSPA_Helper_Files::enable_profiler();' > /dev/null 2>&1
    if cmp -s "$MU/sspa-loader.php" "$TMP/old-loader"; then fail "the new loader is installed"; else pass "the new loader is installed"; fi
    settle; pages "new recorder, new files"; recorded "new recorder, new files" 3
    cp "$MU/sspa-traffic-observer.php" "$TMP/new-observer"; unpack "$old_files"
    for p in / /shop/ /wp-login.php; do is "$(get "$U$p")" 200 "new recorder, older files: $p"; done; recorded "new recorder, older files" 3
    mv "$P/$hot" "$TMP/aside"; settle; is "$(get "$U/")" 200 "new recorder, older files, hot path missing"; cp "$TMP/aside" "$P/$hot"
    unpack "$new_files"; is "$(get -b "$JAR" "$U/wp-admin/index.php")" 200 "back to the new files"; settle; pages "back to the new files"
    update "from the older build" "$OLD" 1; answered "from the older build"; update "older build to new, one update" "$ZIP" 1; answered "older build to new"; pages "after updating from the older build"
fi
echo "=== $((COUNT-FAILED)) pass, $FAILED fail  $U"
[ "$FAILED" = 0 ]
