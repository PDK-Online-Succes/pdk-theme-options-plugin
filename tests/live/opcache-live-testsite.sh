#!/usr/bin/env bash
# AC-OC-013 (T): R1 -> T -> A -> R2 op de testsite. Draait REMOTE:
#   ssh -p 22 woocomme1@51.91.153.41 'HISTFILE=/dev/null bash -s' < tests/live/opcache-live-testsite.sh
# Geheimen (cookie-header, application password, sessietoken) staan alleen in een 0600-bestand in een 0700-map
# buiten public_html en worden door de trap verwijderd/vernietigd. Uitvoer bevat geen geheimen.
set -u
W=/var/www/739187d8-7a29-42ba-89d1-aaaf31e1b2bc/public_html
URL=https://woocommerce.pdk-test.nl
cd "$W"
T=$(mktemp -d ~/.octmp.XXXXXX); chmod 700 "$T"
KEY=$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')
F="$W/oc-$KEY.php"
UID_ADMIN=$(wp user list --role=administrator --field=ID --number=1)
AP_WAS_ON=$(wp eval 'echo PDK_Settings::is_module_enabled("agent_abilities") ? 1 : 0;')
cleanup() {
  rm -f "$F"
  if [ -f "$T/token" ]; then wp eval '$t=trim(file_get_contents(getenv("TF"))); WP_Session_Tokens::get_instance((int)getenv("UID_ADMIN"))->destroy($t); echo "session token destroyed\n";' 2>&1 | tail -1; fi
  if [ -f "$T/uuid" ]; then wp user application-password delete "$UID_ADMIN" "$(cat "$T/uuid")" 2>&1 | tail -1; fi
  [ "$AP_WAS_ON" = 0 ] && wp eval 'PDK_Settings::update(["agent_abilities"=>["enabled"=>false]]); echo "agent_abilities back to off\n";'
  rm -rf "$T"
}
export TF="$T/token" UID_ADMIN
trap cleanup EXIT

measure() { # $1 = label
cat > "$F" <<'EOF'
<?php
if (($_GET['k'] ?? '') !== 'KEYKEY') { http_response_code(404); exit; }
header('Content-Type: text/plain');
$s = opcache_get_status(false);
$c = opcache_get_configuration()['directives'];
echo 'SAPI ', PHP_SAPI, "\n";
echo 'JSON ', json_encode(['s' => $s, 'c' => ['mc' => $c['opcache.memory_consumption'], 'rf' => $c['opcache.revalidate_freq']]]), "\n";
EOF
  sed -i "s/KEYKEY/$KEY/" "$F"
  echo "=== $1 ($(date -u +%H:%M:%S)Z)"
  curl -s "$URL/oc-$KEY.php?k=$KEY"
  rm -f "$F"
}

echo "wp core version: $(wp core version)"
echo "PDK: $(wp eval 'echo PDK_PLUGIN_VERSION;')  opcache module: $(wp eval 'echo (int) PDK_Settings::is_module_enabled("opcache");')  agent_abilities was on: $AP_WAS_ON"
measure R1

# --- T: tab als beheerder met kortlevende sessie
wp eval '
$id=(int)getenv("UID_ADMIN"); $exp=time()+600;
$tok=WP_Session_Tokens::get_instance($id)->create($exp);
file_put_contents(getenv("TF"),$tok);
$a=wp_generate_auth_cookie($id,$exp,"secure_auth",$tok); $l=wp_generate_auth_cookie($id,$exp,"logged_in",$tok);
file_put_contents(dirname(getenv("TF"))."/cookie","Cookie: ".SECURE_AUTH_COOKIE."=".rawurlencode($a)."; ".LOGGED_IN_COOKIE."=".rawurlencode($l));
'
chmod 600 "$T/token" "$T/cookie"
code=$(curl -s -o "$T/tab.html" -w '%{http_code}' -H @"$T/cookie" "$URL/wp-admin/admin.php?page=pdk-theme-options&tab=opcache")
echo "=== T http=$code"
echo "active tab: $(grep -o 'nav-tab-active[^>]*>[^<]*' "$T/tab.html" | head -1 | sed 's/.*>//')"
echo "settings-form: $(grep -c 'class="pdk-settings-form"' "$T/tab.html")  id=submit: $(grep -c 'id="submit"' "$T/tab.html")"
perl -0ne 'print $1,"\n" if /(<div class="pdk-opcache".*<\/div>)/s' "$T/tab.html" | sed 's/<\/tr>/<\/tr>\n/g'
wp eval 'echo "TOKEN_DESTROY_NEXT\n";' >/dev/null
wp eval '$t=trim(file_get_contents(getenv("TF"))); WP_Session_Tokens::get_instance((int)getenv("UID_ADMIN"))->destroy($t); echo "session token destroyed: ", WP_Session_Tokens::get_instance((int)getenv("UID_ADMIN"))->verify($t) ? "NO" : "yes", "\n";'
rm -f "$T/token" "$T/cookie"

# --- A: ability met tijdelijk application password
[ "$AP_WAS_ON" = 0 ] && wp eval 'PDK_Settings::update(["agent_abilities"=>["enabled"=>true]]); echo "agent_abilities temporarily on\n";'
LOGIN=$(wp user get "$UID_ADMIN" --field=user_login)
PW=$(wp user application-password create "$UID_ADMIN" pdk-opcache-test --porcelain)
wp user application-password list "$UID_ADMIN" --fields=uuid,name --format=csv | awk -F, '$2=="pdk-opcache-test"{print $1}' > "$T/uuid"
printf 'user = "%s:%s"\n' "$LOGIN" "$PW" > "$T/auth.cfg"; chmod 600 "$T/auth.cfg"; unset PW
ABIL="$URL/wp-json/wp-abilities/v1/abilities/pdk-theme-options/opcache-get-status/run"
code=$(curl -s -o "$T/a.json" -w '%{http_code}' -K "$T/auth.cfg" "$ABIL")
echo "=== A http=$code (admin, Basic)"; cat "$T/a.json"; echo
code=$(curl -s -o "$T/anon.json" -w '%{http_code}' "$ABIL")
echo "=== A anonymous http=$code: $(cut -c1-200 "$T/anon.json")"
measure R2
