#!/usr/bin/env bash
# Checks that openings end, and that a copied or changed database closes everything.
ok() { if [ "$2" = "$3" ]; then echo "ok    $1"; else echo "FAIL  $1 – expected '$2', saw '$3'"; fi; }
open() { wp staging status 2>/dev/null | awk -F'\t' '$2 == "open" {print $1}' | paste -sd' '; }
options=$(wp eval 'global $wpdb; echo $wpdb->options;')
row() { wp eval 'global $wpdb; echo $wpdb->get_var("SELECT option_value FROM $wpdb->options WHERE option_name = \"safe_staging_openings\"");'; }
write() { wp eval 'global $wpdb; $wpdb->update($wpdb->options, ["option_value" => stream_get_contents(STDIN)], ["option_name" => "safe_staging_openings"]);'; }
dump=/tmp/safe-staging-options.sql

wp staging close all >/dev/null
ok "everything is closed" "" "$(open)"
wp staging allow mail --for=30m >/dev/null; wp staging allow visitors >/dev/null
ok "two kinds are open" "visitors mail" "$(open)"
wp staging allow mail --for=25h >/dev/null 2>&1; ok "more than the maximum is an error" 1 $?
wp staging allow payments >/dev/null 2>&1; ok "there is no opening for payments" 1 $?
wp staging allow service:unknown >/dev/null 2>&1; ok "an unknown service cannot open" 1 $?
for time in 0h -1h 2 2d '1h 1h' ''; do
  wp staging allow mail --for="$time" >/dev/null 2>&1; ok "the time \"$time\" is an error" 1 $?
done

good=$(row)
end=$(echo "$good" | php -r 'echo json_decode(stream_get_contents(STDIN), true)[0]["until"];')
echo "$good" | sed "s/$end/$((end + 3600))/" | write; ok "a later end makes the row worthless" "visitors" "$(open)"
echo "$good" | sed 's/"kind":"mail"/"kind":"cron"/' | write; ok "another kind makes the row worthless" "visitors" "$(open)"
echo "$good" | sed 's/WP-CLI/somebody/g' | write; ok "another name makes the row worthless" "" "$(open)"
echo 'broken' | write; ok "a broken row closes everything" "" "$(open)"
echo "$good" | write; ok "the good row opens again" "visitors mail" "$(open)"
WP_HOME_BEFORE=$(wp eval 'echo WP_HOME;')
export WP_HOME=https://other.example.invalid
[ "$(wp eval 'echo WP_HOME;')" = "$WP_HOME" ] && ok "the row of another site is worthless" "" "$(open)"
unset WP_HOME

sleep 2
wp db export "$dump" --tables="$options" >/dev/null
wp db import "$dump" >/dev/null
ok "the import of a copy into the same site closes everything" "" "$(open)"
ok "… although the row is the same" "$good" "$(row)"

wp staging allow mail --for=1m >/dev/null; ok "a short opening is open" "mail" "$(open)"
sleep 61; ok "… and ends by itself" "" "$(open)"
wp staging allow mail >/dev/null
wp eval 'wp_cache_set("safe_staging_openings", "[]", "options"); WP_CLI::runcommand("staging close all", ["launch" => false]);' >/dev/null
ok "an old value in the object cache does not keep mail open" "" "$(open)"
wp eval 'wp_cache_set("safe_staging_openings", "x", "options"); WP_CLI::runcommand("staging allow mail", ["launch" => false]);' >/dev/null
ok "… and does not stop an opening" "mail" "$(open)"
wp staging allow cron >/dev/null; wp staging allow mail >/dev/null
wp staging close mail >/dev/null; ok "one kind closes" "cron" "$(open)"
wp staging close all >/dev/null; ok "all close" "" "$(open)"
rm -f "$dump"
