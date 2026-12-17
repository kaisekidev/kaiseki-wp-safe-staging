#!/usr/bin/env bash
# Runs the checks in a real WordPress. Use a throw-away site: the checks change its database.
#   cd FOLDER-OF-WORDPRESS && bash run.sh BASE-URL WORDPRESS-PATH [curl options for the host]
# See README.md in this folder.
here=$(cd "$(dirname "$0")" && pwd)
base=$1; path=$2; shift 2
file() { wp eval-file --use-include "$here/$1" "${@:2}"; }
has() { wp eval "exit($1 ? 0 : 1);" >/dev/null 2>&1; }

wp staging check || { echo 'This is no protected site with correct settings.'; exit 1; }
php -S 0.0.0.0:8099 "$here/server.php" >/dev/null 2>&1 &
server=$!
trap 'kill $server' EXIT
{
  echo "# visitors"; wp staging close all >/dev/null
  bash "$here/visitors.sh" closed "$base" "$path" "$@"
  wp staging allow visitors >/dev/null; bash "$here/visitors.sh" open "$base" "$path" "$@"
  echo "# openings"; file openers.php; bash "$here/openings.sh"
  echo "# admin"; bash "$here/admin.sh" "$base" "$path" "$@"
  echo "# plugins"; bash "$here/plugins.sh" "$base" "$path" "$@"
  echo "# mail"; file mail.php; wp staging allow mail >/dev/null; file mail-open.php
  if has 'function_exists("wp_mail_smtp")'; then
    echo "# WP Mail SMTP"; wp staging close all >/dev/null; file wp-mail-smtp.php closed
    wp staging allow mail >/dev/null; file wp-mail-smtp.php open
  fi
  wp staging close all >/dev/null
  echo "# requests"; file requests.php
  if has 'class_exists("ActionScheduler")'; then
    echo "# cron"; bash "$here/cron.sh" "$base$path/wp-cron.php" "$@"
  fi
  if has 'class_exists("WC_Stripe")'; then echo "# payments"; file payments.php; fi
  echo "# log"; file log.php
} 2>&1 | tee /tmp/safe-staging-result
echo; echo "$(grep -c '^ok' /tmp/safe-staging-result) ok, $(grep -c '^FAIL' /tmp/safe-staging-result) failed"
! grep -q '^FAIL\|Error:' /tmp/safe-staging-result
