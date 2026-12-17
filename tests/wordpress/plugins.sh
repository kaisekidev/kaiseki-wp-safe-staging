#!/usr/bin/env bash
# Checks the visitor block together with two bad plugins: one that answers a parameter on "init", and
# a broken Restricted Site Access. It puts both into the site and takes them away at the end.
#   bash plugins.sh BASE-URL WORDPRESS-PATH [curl options for the host]
base=$1; wp=$2; shift 2
host=("$@")
ok() { if [ "$2" = "$3" ]; then echo "ok    $1"; else echo "FAIL  $1 – expected '$2', saw '$3'"; fi; }
get() { curl -q -ks -m 30 -w ' %{http_code}' "${host[@]}" "$@" | tr '\n' ' '; }
status() { local all; all=$(get "$@"); echo "${all##* }"; }
leaks() { [[ $(get "$@") == *'SECRET TEXT'* ]] && echo yes || echo no; }

plugin=$(wp eval 'echo WPMU_PLUGIN_DIR;')/safe-staging-test.php
folder=$(wp eval 'echo WP_PLUGIN_DIR;')/restricted-site-access
main=$folder/restricted_site_access.php
before=$(mktemp)
had=no
if [ -e "$main" ]; then
  # The broken files of this script have no version. Never take one of them for the original.
  grep -q 'Version:' "$main" || { echo "FAIL  $main is already broken, perhaps by a run that was killed. Install the plugin again."; rm "$before"; exit 1; }
  had=yes
  cat "$main" > "$before" && cmp -s "$main" "$before" || { echo "FAIL  no copy of $main"; exit 1; }
fi
clean() {
  rm -f "$plugin"
  if [ "$had" = no ]; then
    rm -f "$main"; rmdir "$folder" 2>/dev/null
  elif ! { cat "$before" > "$main" && cmp -s "$before" "$main"; }; then
    echo "FAIL  $main is not as before. The copy is $before"
    return
  fi
  rm -f "$before"
}
trap clean EXIT

wp staging close all >/dev/null
echo '<?php add_action("init", function () { if (isset($_REQUEST["leak"]) || isset($_GET["leak"]) || isset($_POST["leak"])) { echo "SECRET TEXT"; exit; } });' > "$plugin"
chmod 644 "$plugin"
sleep "${WAIT:-3}" # longer than opcache.revalidate_freq
ok "the test plugin works: the login page shows its text" yes "$(leaks "$base$wp/wp-login.php?leak=1")"
ok "a plugin cannot answer a visitor on a page" no "$(leaks "$base/?leak=1")"
ok "… on wp-cron.php" no "$(leaks "$base$wp/wp-cron.php?leak=1")"
ok "… on wp-cron.php with POST" no "$(leaks -d leak=1 "$base$wp/wp-cron.php")"

mkdir -p "$folder"
for code in 'this is broken (' 'throw new Exception("broken");' 'missing_function();'; do
  printf '<?php\n/* Plugin Name: Restricted Site Access */\n%s\n' "$code" > "$main"; chmod a+r "$main"
  sleep "${WAIT:-3}"
  ok "Restricted Site Access with \"$code\": the site is closed, the login works" "403 200" "$(status "$base/") $(status "$base$wp/wp-login.php")"
  wp staging check >/dev/null 2>&1; ok "… and the check reports it" 1 $?
done
printf '<?php\n/* Plugin Name: Restricted Site Access */\nfunction add_action() {}\n' > "$main"
wp option get home >/dev/null 2>&1; ok "an error that PHP cannot catch stops WP-CLI" yes "$([ $? -ne 0 ] && echo yes)"
for option in --skip-plugins --skip-plugins=restricted-site-access; do
  wp option get home "$option" >/dev/null 2>&1; ok "… but not with $option" 0 $?
done
