#!/usr/bin/env bash
# Breaks and removes each PHP file of the package, with a page cache on: production must not notice,
# and a protected site must not show anything. Needs a site that loads early.php as the README says,
# with WP_CACHE on and the package as a real folder. Without early.php, a protected site shows the old
# page: the README names this limit.
#   cd FOLDER-OF-WORDPRESS && bash broken.sh production|protected BASE-URL PACKAGE-FOLDER [curl options]
kind=$1; base=$2; package=$3; shift 3
content=$(wp eval 'echo WP_CONTENT_DIR;') || exit 1
[ -e "$content/advanced-cache.php" ] && { echo 'This site has a page cache of its own.'; exit 1; }
trap 'rm -f "$content/advanced-cache.php"' EXIT
echo '<?php if (!defined("WP_CLI") && !str_contains($_SERVER["REQUEST_URI"], "wp-login")) { echo "OLD CACHED PAGE"; exit; }' > "$content/advanced-cache.php"
chmod 644 "$content/advanced-cache.php"
look() { # name
  sleep "${WAIT:-0}" # longer than opcache.revalidate_freq
  local front login old
  front=$(curl -q -ks -m 30 -w ' %{http_code}' "${options[@]}" "$base/" | tr '\n' ' '); login=$(curl -q -ks -m 30 -o /dev/null -w '%{http_code}' "${options[@]}" "$login_url")
  old=no; [[ $front == *'OLD CACHED PAGE'* ]] && old=yes
  front=${front##* }
  if [ "$kind" = production ]; then [ "$front $login $old" = '200 200 yes' ]; else [[ "$front $old" =~ ^(403|503)\ no$ ]] && [[ $login =~ ^(200|503)$ ]]; fi &&
    echo "ok    $kind, $name: front $front, login $login, cached page: $old" || echo "FAIL  $kind, $name: front $front, login $login, cached page: $old"
}
options=("$@"); set --
login_url=$(wp eval 'echo wp_parse_url(site_url("wp-login.php"), PHP_URL_PATH);'); login_url=$base$login_url
name='package complete'; look
while read -r file; do
  cp -p "$package/$file" /tmp/safe-staging-file
  echo '<?php this is broken (' > "$package/$file"; name="$file broken"; look
  rm "$package/$file"; name="$file missing"; look
  cp -p /tmp/safe-staging-file "$package/$file"
done < <(cd "$package" && { [ "$kind" = protected ] || echo early.php; } && echo wp-safe-staging.php && ls src/*.php)
mv "$package" "$package-away"; name='package missing'; [ "$kind" = production ] && look; mv "$package-away" "$package"
name='package complete again'; look
