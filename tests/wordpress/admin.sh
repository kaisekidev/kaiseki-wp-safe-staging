#!/usr/bin/env bash
# Checks over HTTP, as logged-in people: who may open and close, and who may change which account.
#   bash admin.sh BASE-URL WORDPRESS-PATH [curl options for the host]
base=$1; wp=$2; shift 2; host=("$@")
tmp=$(mktemp -d); name=safe$RANDOM; : > "$tmp/nobody"
ok() { if [[ $3 =~ ^($2)$ ]]; then echo "ok    $1"; else echo "FAIL  $1 – expected '$2', saw '$3'"; fi; }
open() { wp staging status 2>/dev/null | awk -F'\t' '$2 == "open" {print $1}' | paste -sd' '; }
user() { wp user create "$name$1" "$name$1@$2" --role="$3" --user_pass=x --porcelain; }
field() { wp user get "$1" --field="$2"; }
login() { # name, password: prints the status
  curl -ks "${host[@]}" -D "$tmp/$1" -o /dev/null -w '%{http_code}' -b 'wordpress_test_cookie=WP%20Cookie%20check' \
    --data-urlencode "log=$1" --data-urlencode "pwd=$2" -d 'wp-submit=x&testcookie=1' "$base$wp/wp-login.php"
}
cookies() { grep -i '^set-cookie: wordpress' "$tmp/$1" | sed 's/^[^:]*: //; s/;.*//' | paste -sd';'; }
as() { local who=$1; shift; curl -ks "${host[@]}" -H "Cookie: $(cookies "$who")" -o "$tmp/body" -w '%{http_code}' "$@"; }
nonce() { # name, action: a nonce that is right for the session of this person
  local session; session=$(grep -io 'wordpress_logged_in_[^;]*' "$tmp/$1" | tail -1 | cut -d= -f2-)
  wp eval-file - "$1" "$session" "$2" <<< '<?php $_COOKIE[LOGGED_IN_COOKIE] = urldecode($args[1]); wp_set_current_user(get_user_by("login", $args[0])->ID); echo wp_create_nonce($args[2]);'
}
save() { as "$1" -d "action=safe-staging&_wpnonce=$2&$3" "$base$wp/wp-admin/admin-post.php"; }
rest() { as "$1" -H "X-WP-Nonce: $2" -d "$3" "$base/?rest_route=/wp/v2/users$4"; }

wp staging close all >/dev/null
a=$(user opener team.example administrator); b=$(user other example.invalid administrator)
c=$(user plain team.example subscriber); d=$(user sub example.invalid subscriber)
for who in opener other sub; do ok "$who can log in" 302 "$(login $name$who x)"; done
right=$(nonce ${name}opener safe-staging); wrong=$(nonce ${name}other safe-staging)

ok "a person who may open sees the forms" 200 "$(as ${name}opener "$base$wp/wp-admin/tools.php?page=safe-staging")"
ok "… with the nonce of this check" "$right" "$(grep -o 'name="_wpnonce" value="[^"]*' "$tmp/body" | head -1 | cut -d'"' -f4)"
ok "another administrator sees the page" 200 "$(as ${name}other "$base$wp/wp-admin/tools.php?page=safe-staging")"
ok "… without forms" 0 "$(grep -c 'name="_wpnonce"' "$tmp/body")"
ok "a subscriber does not see the page" 403 "$(as ${name}sub "$base$wp/wp-admin/tools.php?page=safe-staging")"

ok "opening without a nonce is refused" 403 "$(save ${name}opener '' 'kind=mail&hours=1')"; ok "… and nothing is open" "" "$(open)"
ok "opening with the nonce of another person is refused" 403 "$(save ${name}opener "$wrong" 'kind=mail&hours=1')"; ok "… and nothing is open" "" "$(open)"
ok "another administrator with a right nonce cannot open" 403 "$(save ${name}other "$wrong" 'kind=mail&hours=1')"; ok "… and nothing is open" "" "$(open)"
ok "the right person opens" 302 "$(save ${name}opener "$right" 'kind=mail&hours=1')"; ok "… and mail is open" "mail" "$(open)"
ok "another administrator cannot close" 403 "$(save ${name}other "$wrong" 'kind=mail&close=1')"; ok "… and mail is open" "mail" "$(open)"
ok "the right person closes" 302 "$(save ${name}opener "$right" 'kind=mail&close=1')"; ok "… and nothing is open" "" "$(open)"
ok "an unknown kind does not open" 500 "$(save ${name}opener "$right" 'kind=payments&hours=1')"; ok "… and nothing is open" "" "$(open)"

api=$(nonce ${name}other wp_rest)
rest ${name}other "$api" "email=${name}new@team.example" "/$d" >/dev/null; ok "REST: no other account gets an address of the openers" "${name}sub@example.invalid" "$(field $d user_email)"
rest ${name}other "$api" "email=${name}new@team.example" "/$b" >/dev/null; ok "REST: … not the own one either" "${name}other@example.invalid" "$(field $b user_email)"
rest ${name}other "$api" "username=${name}x&email=${name}x@team.example&password=x&roles=administrator" "" >/dev/null; ok "REST: … and no new one" "" "$(wp user get ${name}x --field=ID 2>/dev/null)"
# WordPress calls itself "installing" there, on every site.
activate() { as ${name}other -H "X-WP-Nonce: $api" -d "$1" "$base$wp/wp-activate.php?rest_route=/wp/v2/users$2"; }
ok "wp-activate.php answers REST" 200 "$(activate "email=${name}new@team.example" /me)"; ok "… and gives the own account no address of the openers" "${name}other@example.invalid" "$(field $b user_email)"
activate "username=${name}y&email=${name}y@team.example&password=x&roles=administrator" "" >/dev/null; ok "… and makes no new account with one" "" "$(wp user get ${name}y --field=ID 2>/dev/null)"
ok "REST: other changes of other accounts work" 200 "$(rest ${name}other "$api" 'first_name=New' "/$d")"
before=$(field $c user_pass)
ok "REST: no role for an account with an address of the openers" 403 "$(rest ${name}other "$api" 'roles=administrator' "/$c")"
ok "REST: … and no password" 403 "$(rest ${name}other "$api" 'password=new' "/$c")"
ok "REST: … and no removal" 403 "$(rest ${name}other "$api" "force=1&reassign=$b" "/$c&_method=DELETE")"
ok "profile page: refused for this account" '403|500' "$(as ${name}other "$base$wp/wp-admin/user-edit.php?user_id=$c")"
as ${name}other -d "action=update&user_id=$c&role=administrator&pass1=new&pass2=new&email=${name}plain@team.example&nickname=x&_wpnonce=$(nonce ${name}other update-user_$c)" "$base$wp/wp-admin/user-edit.php" >/dev/null
bulk=$(nonce ${name}other bulk-users)
as ${name}other "$base$wp/wp-admin/users.php?new_role=administrator&changeit=Change&users%5B%5D=$c&_wpnonce=$bulk" >/dev/null
as ${name}other -d "action=dodelete&delete_option=delete&users%5B%5D=$c&_wpnonce=$(nonce ${name}other delete-users)" "$base$wp/wp-admin/users.php" >/dev/null
ok "forms: the role stays" subscriber "$(field $c roles)"; ok "forms: the password stays" "${before//\$/\\\$}" "$(field $c user_pass)"
as ${name}other "$base$wp/wp-admin/users.php?new_role=editor&changeit=Change&users%5B%5D=$d&_wpnonce=$bulk" >/dev/null
ok "forms: the same step works for another account" editor "$(field $d roles)"
ok "REST: a person who may open changes the role" 200 "$(rest ${name}opener "$(nonce ${name}opener wp_rest)" 'roles=editor' "/$c")"
wp user update $c --role=author --skip-email >/dev/null; ok "WP-CLI changes the role" author "$(field $c roles)"

registration=$(wp option get users_can_register); wp option update users_can_register 1 >/dev/null
as nobody "$base$wp/wp-login.php?action=register" >/dev/null; ok "closed: nobody can register" 0 "$(grep -c 'name="registerform"\|id="registerform"' "$tmp/body")"
wp staging allow visitors >/dev/null
as nobody "$base$wp/wp-login.php?action=register" >/dev/null; ok "open: people can register again" '[1-9]' "$(grep -c 'id="registerform"' "$tmp/body")"
wp staging close all >/dev/null; wp option update users_can_register "$registration" >/dev/null
wp user delete $a $b $c $d $(wp user get ${name}y --field=ID 2>/dev/null) --yes --reassign=1 >/dev/null 2>&1
rm -rf "$tmp"
