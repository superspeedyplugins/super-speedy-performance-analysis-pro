#!/usr/bin/env bash
# The wordpress.org edition and Pro together, and Pro alone, with a traffic recording running. From built zips.
#
#   bash .tests/editions/run.sh <wporg.zip> <pro.zip> [<older-pro.zip>]
#
# tests-editions-screen     the wordpress.org edition records and has an analysis in progress; Pro is activated from the Plugins screen
# tests-editions-cli        the same, with Pro activated by WP-CLI, so visitors arrive before any admin page is opened
# tests-editions-first-pro  Pro alone starts its first recording, then the wordpress.org edition is activated beside it
#
# tests-editions-only-ours  a run that switches plugins off, with only the two editions active: neither may be switched off
# tests-editions-sweep      the same with one other plugin: only that one is switched off
# tests-editions-pro-off    both active, Pro recording: Pro is deactivated from the
#                           Plugins screen, by WP-CLI, and by renaming its folder; the wordpress.org edition takes over each time
# tests-editions-no-rec     no recording; Pro activated from the Plugins screen, then by WP-CLI
# tests-editions-own-name   Pro alone in its own folder, then in a renamed one: it never measures or judges itself (own-folder.php)
# tests-editions-update     only with <older-pro.zip>: active beside the wordpress.org edition, it is updated to <pro.zip>
#
# In each: every page answers 200 with no new PHP fatal, visits go on being recorded, and still are once the free copy is
# deleted. Recordings are started by the screen's own request. The sites are left as they end; the next run resets them first.
set -uo pipefail
FREE_ZIP=$(readlink -f "${1:?wporg zip}"); PRO_ZIP=$(readlink -f "${2:?pro zip}")
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"; ROOT="$(cd "$HERE/../.." && pwd)"
SLUG=super-speedy-performance-analysis; FAILED=0; NAME=
pass() { echo "PASS: $NAME: $*"; }; fail() { echo "FAIL: $NAME: $*"; FAILED=1; }
is() { [ "$1" = "$2" ] && pass "$3 ($1)" || fail "$3 (got '$1', expected '$2')"; }

site() { # scenario
    export SSPA_SCENARIO=$1; source "$ROOT/.tests/env.sh"
    D=$SSPA_SITE_DIR; U=$SSPA_SITE_URL; LOG=$D/wp-content/debug.log; JAR=$(mktemp); NAME=$1
    echo "=== $U"
    case "$D" in /var/www/sites/*|/opt/homebrew/var/www/sites/*) ;; *) fail "refusing to use $D"; exit 1 ;; esac
    local tool=create-site.sh; [ -f "$D/wp-config.php" ] && tool=reset-site.sh
    "$WORKSPACE/tools/parallel-dev/bin/$tool" $SLUG "$1" > /dev/null 2>&1
    # The copies must come from the zips, never from the checkout link a new site starts with.
    local old f; old=$D/wp-content/checkout-link; mkdir -p "$old"
    for f in "$D/wp-content/plugins/$SLUG" "$D/wp-content/plugins/$SLUG-pro" "$D"/wp-content/mu-plugins/sspa-*.php; do
        if [ -e "$f" ] || [ -L "$f" ]; then mv "$f" "$old/"; fi
    done
}
cli() { wp --path="$D" "$@"; }
login() {
    curl -s -o /dev/null -c "$JAR" "$U/wp-login.php"
    curl -s -o /dev/null -b "$JAR" -c "$JAR" --data-urlencode "log=$ADMIN_USER" --data-urlencode "pwd=$ADMIN_PASS" -d "wp-submit=Log+In&testcookie=1" "$U/wp-login.php"
    grep -q wordpress_logged_in "$JAR" || fail "could not log in"
}
record() {
    local nonce answer
    nonce=$(curl -s -b "$JAR" "$U/wp-admin/admin.php?page=sspa" | grep -o 'var sspa_admin = {[^;]*' | grep -o '"nonce":"[a-f0-9]*"' | head -1 | cut -d'"' -f4)
    answer=$(curl -s -b "$JAR" -d "action=sspa_traffic_start&confirmed=1&duration=1h&nonce=$nonce" "$U/wp-admin/admin-ajax.php")
    case "$answer" in
        '{"success":true'*'"status":"running"'*) pass "a recording starts from the screen" ;;
        *) fail "a recording starts from the screen: $(printf '%s' "$answer" | sed 's/<[^>]*>//g' | cut -c1-160)" ;;
    esac
}
fatals() { local n; n=$(grep -ac "PHP Fatal error" "$LOG" 2>/dev/null); echo "${n:-0}"; }
events() { cli db query "SELECT COUNT(*) FROM wp_sspa_traffic_events WHERE event_code = 14" --skip-column-names 2>/dev/null | tr -d '[:space:]'; }
pages() { # step
    local before p; before=$(fatals)
    for p in / /wp-admin/plugins.php "/wp-admin/admin.php?page=sspa" /; do
        is "$(curl -s -o /dev/null -b "$JAR" -m 60 -w '%{http_code}' "$U$p")" 200 "$1: $p answers"
    done
    is "$(( $(fatals) - before ))" 0 "$1: new PHP fatals"
    [ "$(fatals)" = "$before" ] || grep -a "PHP Fatal error" "$LOG" | tail -1 | sed "s#$D##g" | cut -c1-300
}
# Every visit that arrives with a basket is stored; plain page views are only sampled.
recorded() { # step
    local before after i; before=$(events)
    for i in 1 2 3; do curl -s -o /dev/null -b "woocommerce_items_in_cart=1" "$U/?visit=$i"; done
    after=$(events); is "$(( ${after:-0} - ${before:-0} ))" 3 "$1: visits with a basket recorded"
}
names() { grep -oE "plugins/$SLUG(-pro)?/" "$D/wp-content/mu-plugins/$1" 2>/dev/null | sort -u | tr '\n' ' ' | sed 's/ $//'; }
delete_free() {
    cli plugin deactivate $SLUG > /dev/null 2>&1; cli plugin uninstall $SLUG > /dev/null 2>&1
    [ -e "$D/wp-content/plugins/$SLUG" ] && fail "the free copy is still there"
    pages "free copy deleted"; recorded "free copy deleted"
}
plugins_screen() { # activate|deactivate Pro, with the link the Plugins screen prints
    local link; link=$(curl -s -b "$JAR" "$U/wp-admin/plugins.php" | grep -o "href=\"plugins.php?action=$1[^\"]*analysis-pro[^\"]*\"" | head -1 | sed -E 's/^href="//; s/"$//; s/&amp;/\&/g')
    [ -n "$link" ] && pass "the Plugins screen offers to $1 Pro" || fail "no $1 link for Pro"
    curl -s -b "$JAR" -o /dev/null "$U/wp-admin/$link"
}
running() { is "$(cli eval 'echo basename(dirname(SSPA_PLUGIN_FILE));' 2>/dev/null | tail -1)" "$1" "the copy running is"; }
begin_free() {
    cli plugin install "$FREE_ZIP" --activate > /dev/null 2>&1
    is "$(cli plugin get $SLUG --field=status 2>/dev/null)" active "the wordpress.org edition is"
    login; record
    is "$(cli eval 'wp_set_current_user(1); $id = SSPA_Run_Controller::start(array("type" => "spot", "page_keys" => array("home"), "user_id" => 1)); echo is_wp_error($id) ? $id->get_error_message() : SSPA_Run_Controller::status($id)["status"];' 2>/dev/null | tail -1)" crawling "an analysis is"
    pages "before Pro"; recorded "before Pro"
}
finish() { # the analysis the free copy started, then the takeover
    is "$(cli eval 'global $wpdb; $id = (int) $wpdb->get_var($wpdb->prepare("SELECT MAX(id) FROM %i", SSPA_Schema::table("runs"))); $end = time() + 120; do { SSPA_Run_Controller::process_batch($id); $s = SSPA_Run_Controller::status($id); } while (in_array($s["status"], array("crawling", "analysing"), true) && time() < $end); echo $id ? $s["status"] . " " . basename(dirname(SSPA_PLUGIN_FILE)) : "none";' 2>/dev/null | tail -1)" "done $SLUG-pro" "the analysis the free copy started ends"
    is "$(names sspa-traffic-observer.php)" "plugins/$SLUG-pro/" "the recorder names"
    is "$(names sspa-loader.php)" "plugins/$SLUG-pro/" "the profiler loader names"
}

site tests-editions-screen; begin_free
cli plugin install "$PRO_ZIP" > /dev/null 2>&1
plugins_screen activate
pages "Pro activated"; recorded "Pro activated"; finish; delete_free

site tests-editions-cli; begin_free
cli plugin install "$PRO_ZIP" --activate > /dev/null 2>&1
is "$(curl -s -o /dev/null -m 60 -w '%{http_code}' "$U/")" 200 "Pro activated by WP-CLI: the first visitor gets"
recorded "before any admin page"; pages "Pro activated by WP-CLI"; finish; delete_free

site tests-editions-first-pro
cli plugin install "$PRO_ZIP" --activate > /dev/null 2>&1; login; record; pages "Pro alone"; recorded "Pro alone"
cli plugin install "$FREE_ZIP" --activate > /dev/null 2>&1
is "$(cli plugin get $SLUG --field=status 2>/dev/null)/$(cli plugin get $SLUG-pro --field=status 2>/dev/null)" active/active "free and Pro are"
pages "both active"; recorded "both active"; delete_free

sweep() { # what a run that switches each other plugin off in turn reports
    cli eval 'wp_set_current_user(1); global $wpdb;
    $run = static function ($args) {
        $id = SSPA_Run_Controller::start($args + array("user_id" => 1));
        if (is_wp_error($id)) { echo $id->get_error_message(); exit; }
        $end = time() + 240;
        do { SSPA_Run_Controller::process_batch($id); $s = SSPA_Run_Controller::status($id); } while (in_array($s["status"], array("crawling", "analysing"), true) && time() < $end);
        return array($id, $s["status"]);
    };
    $run(array("type" => "spot", "page_keys" => array("home")));
    $off = SSPA_Dependency_Map::isolation_candidates();
    list($id, $status) = $run(array("type" => "deep", "suspects" => $off));
    $codes = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT response_code FROM %i WHERE run_id = %d", SSPA_Schema::table("profiles"), $id));
    echo $status . ", answers " . implode(" ", $codes) . ", switched off in turn: " . implode(" ", $off);' 2>/dev/null | tail -1
}
both() { cli plugin install "$PRO_ZIP" --activate > /dev/null 2>&1; cli plugin install "$FREE_ZIP" --activate > /dev/null 2>&1; }

site tests-editions-only-ours; both
is "$(cli plugin list --status=active --field=name | sort | tr '\n' ' ')" "$SLUG $SLUG-pro " "only the two editions are active"
B=$(fatals); is "$(sweep)" "No plugins are eligible for isolation testing." "a run with only the two editions"
is "$(( $(fatals) - B ))" 0 "that run: new PHP fatals"

site tests-editions-sweep; both; cli plugin install hello-dolly --activate > /dev/null 2>&1
is "$(cli plugin list --status=active --field=name | sort | tr '\n' ' ')" "hello-dolly $SLUG $SLUG-pro " "the two editions and one other plugin are active"
B=$(fatals); is "$(sweep)" "done, answers 200, switched off in turn: hello-dolly" "a run that switches each other plugin off in turn"
is "$(( $(fatals) - B ))" 0 "that run: new PHP fatals"
is "$(cli plugin list --status=active --field=name | sort | tr '\n' ' ')" "hello-dolly $SLUG $SLUG-pro " "all three are still active afterwards"

site tests-editions-pro-off
cli plugin install "$PRO_ZIP" --activate > /dev/null 2>&1; cli plugin install "$FREE_ZIP" --activate > /dev/null 2>&1; login; record
pages "both active"; recorded "both active"
again() {
    cli plugin activate $SLUG-pro > /dev/null 2>&1; cli plugin activate $SLUG > /dev/null 2>&1
    pages "Pro active again"; record; recorded "Pro active again"; running $SLUG-pro
}
plugins_screen deactivate; pages "Pro deactivated from the Plugins screen"; running $SLUG
record; recorded "the free copy after Pro"
again; cli plugin deactivate $SLUG-pro > /dev/null 2>&1; pages "Pro deactivated by WP-CLI"; running $SLUG
again; mv "$D/wp-content/plugins/$SLUG-pro" "$D/wp-content/plugins/$SLUG-pro.renamed"; pages "Pro's folder renamed"; running $SLUG

site tests-editions-no-rec
cli plugin install "$FREE_ZIP" --activate > /dev/null 2>&1; login; cli plugin install "$PRO_ZIP" > /dev/null 2>&1; pages "before Pro"
plugins_screen activate; pages "no recording, Pro from the Plugins screen"; running $SLUG-pro
cli plugin deactivate $SLUG-pro > /dev/null 2>&1; cli plugin activate $SLUG > /dev/null 2>&1; pages "the free copy again"; running $SLUG
cli plugin activate $SLUG-pro > /dev/null 2>&1; pages "no recording, Pro by WP-CLI"; running $SLUG-pro

site tests-editions-own-name
own_folder() { # folder
    local out; out=$(cli eval-file "$HERE/own-folder.php" 2>&1); echo "$out"
    if ! grep -q "^PASS: folder $1: no Measure button" <<< "$out" || grep -q ^FAIL <<< "$out"; then fail "$1: knows itself"; else pass "$1: knows itself"; fi
}
[ -e "$D/wp-content/plugins/performance-check" ] && mv "$D/wp-content/plugins/performance-check" "$D/wp-content/checkout-link/performance-check-$(date +%s)"
cli plugin install "$PRO_ZIP" --activate > /dev/null 2>&1; own_folder $SLUG-pro
cli plugin deactivate $SLUG-pro > /dev/null 2>&1; mv "$D/wp-content/plugins/$SLUG-pro" "$D/wp-content/plugins/performance-check"
cli plugin activate performance-check > /dev/null 2>&1; own_folder performance-check

if [ -n "${3:-}" ]; then
    OLD_PRO=$(readlink -f "$3"); VERSION=$(unzip -p "$PRO_ZIP" "$SLUG-pro/$SLUG.php" | sed -n 's/^ \* Version: //p')
    for RECORDING in no yes; do
        site tests-editions-update
        cli plugin install "$FREE_ZIP" --activate > /dev/null 2>&1; login; [ $RECORDING = yes ] && record
        # With a recording the older Pro stops WordPress loading, WP-CLI included, so it is activated in the database.
        unzip -qq -o "$OLD_PRO" -d "$D/wp-content/plugins"
        cli db query "UPDATE wp_options SET option_value = 'a:2:{i:0;s:71:\"$SLUG/$SLUG.php\";i:1;s:75:\"$SLUG-pro/$SLUG.php\";}' WHERE option_name = 'active_plugins'" > /dev/null 2>&1
        echo "INFO: recording $RECORDING, older Pro active: the front page answers $(curl -s -o /dev/null -m 60 -w '%{http_code}' "$U/")"
        # Updated by WordPress where it runs, else by copying the new files over the old ones.
        if [ $RECORDING = no ]; then "$WORKSPACE/tools/parallel-dev/bin/update-plugin.sh" "$D" wp --path="$D" plugin install "$PRO_ZIP" --force > /dev/null 2>&1; else "$WORKSPACE/tools/parallel-dev/bin/update-plugin.sh" "$D" unzip -qq -o "$PRO_ZIP" -d "$D/wp-content/plugins"; login; fi
        pages "recording $RECORDING, Pro updated"; running $SLUG-pro
        is "$(cli plugin get $SLUG-pro --field=version 2>/dev/null)" "$VERSION" "recording $RECORDING, Pro updated: version"
        [ $RECORDING = yes ] && recorded "Pro updated"
    done
fi
exit $FAILED
