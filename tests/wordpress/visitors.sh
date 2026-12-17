#!/usr/bin/env bash
# Checks every entry point over HTTP.
#   bash visitors.sh closed|open BASE-URL WORDPRESS-PATH [curl options for the host]
state=$1; base=$2; wp=$3; shift 3
tmp=$(mktemp -d)
check() { # name, expected status (pattern), curl arguments
  local name=$1 want=$2; shift 2
  local code; code=$(curl -ks -m 30 -D "$tmp/head" -o "$tmp/body" -w '%{http_code}' "${host[@]}" "$@")
  local bad=''
  [[ $code =~ ^($want)$ ]] || bad="status $code"
  if [[ $name != *no-header* ]] && ! grep -qi '^x-robots-tag: noindex' "$tmp/head"; then bad="$bad, no X-Robots-Tag"; fi
  if [[ $code == 40[13] ]] && ! grep -qi '^cache-control:.*no-store' "$tmp/head"; then bad="$bad, no no-store"; fi
  if [ -z "$bad" ]; then echo "ok    $state: $name ($code)"; else echo "FAIL  $state: $name – $bad"; fi
}
host=("$@")
if [ "$state" = closed ]; then page=403 rest=401 admin=302; else page='200|301' rest=200 admin=302; fi
check "front page" "$page" "$base/"
check "REST" "$rest" "$base/wp-json/"
check "REST without pretty links" "$rest" "$base/?rest_route=/wp/v2/posts"
check "feed" "$page" "$base/feed/"
check "comments feed" "$page" "$base/?feed=comments-rss2"
check "login page" 200 "$base$wp/wp-login.php"
check "wp-cron.php (no-header)" 200 "$base$wp/wp-cron.php"
check "admin area: to the login" "$admin" "$base$wp/wp-admin/"
if [ "$state" = closed ]; then
  check "sitemap" 403 "$base/wp-sitemap.xml"
  check "page that does not exist" 403 "$base/does-not-exist"
  check "preview" 403 "$base/?p=1&preview=true"
  check "search" 403 "$base/?s=a"
  check "robots by WordPress" 403 "$base/?robots=1"
  check "admin-ajax.php" 403 "$base$wp/wp-admin/admin-ajax.php?action=heartbeat"
  check "admin-post.php: to the login" 302 "$base$wp/wp-admin/admin-post.php"
  check "xmlrpc.php" 403 -X POST -d '<?xml version="1.0"?><methodCall><methodName>system.listMethods</methodName></methodCall>' "$base$wp/xmlrpc.php"
  check "comment" 403 -X POST -d 'comment=x&comment_post_ID=1' "$base$wp/wp-comments-post.php"
  check "wp-links-opml.php" 403 "$base$wp/wp-links-opml.php"
  check "a path that looks like the login page" 403 "$base/index.php/wp-login.php"
  check "a query that looks like the login page" 403 "$base/?x=/wp-login.php"
  check "REST with a wrong password" 401 -u 'nobody:wrong' "$base/wp-json/wp/v2/users"
  check "method POST" 403 -X POST -d 'a=b' "$base/"
  check "method HEAD" 403 -I "$base/"
fi
rm -rf "$tmp"
