#!/usr/bin/env bash
# Case 173's own site: its content folder is not called wp-content. Checked twice, with the folder inside the
# WordPress root (app/) and outside it (a sibling of the root, as Composer layouts have it).
set -uo pipefail
export SSPA_SCENARIO="${SSPA_RENAMED_CONTENT_SCENARIO:-tests-renamed-content}"
source "$(dirname "${BASH_SOURCE[0]}")/../env.sh"
set -uo pipefail
D=$SSPA_SITE_DIR
case "$D" in /var/www/sites/*|/opt/homebrew/var/www/sites/*) ;; *) echo "Refusing non-isolated site: $D" >&2; exit 1 ;; esac
[ -f "$D/wp-config.php" ] || "$WORKSPACE/tools/parallel-dev/bin/create-site.sh" "$PLUGIN_SLUG" "$SSPA_SCENARIO" || exit 1
if [ -d "$D/wp-content" ] && [ ! -d "$D/app" ]; then
    mv "$D/wp-content" "$D/app"
fi
if ! grep -q SSPA_TEST_CONTENT_DIR "$D/wp-config.php"; then
    { printf "<?php\ndefine('WP_CONTENT_DIR', getenv('SSPA_TEST_CONTENT_DIR') ?: __DIR__ . '/app');\ndefine('WP_CONTENT_URL', '%s/app');\n?>" "$SSPA_SITE_URL"; cat "$D/wp-config.php"; } > "$D/wp-config.new" && mv "$D/wp-config.new" "$D/wp-config.php" || exit 1
fi
ln -sfn "$D/app" "$D.content"
ln -sfn "$PLUGIN_DIR" "$D/app/plugins/$PLUGIN_SLUG"
echo "Test site: $SSPA_SITE_URL ($D), PA from $PLUGIN_DIR"
wp --path="$D" plugin activate "$PLUGIN_SLUG" --quiet || exit 1
status=0
wp --path="$D" eval-file "$PLUGIN_DIR/.tests/renamed-content/case.php" app || status=1
SSPA_TEST_CONTENT_DIR="$D.content" wp --path="$D" eval-file "$PLUGIN_DIR/.tests/renamed-content/case.php" "$SSPA_SCENARIO.content" || status=1
exit $status
