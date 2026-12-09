#!/usr/bin/env bash
# AC-SM-016 (T): Spam-monitor op de testsite, stappen 1-11 van docs/spam-monitor-brief.md in volgorde. Draaien (Git Bash, lokaal):
#   bash tests/live/spam-monitor-testsite.sh
# Dit lokale deel rekent de checksum van de repo-tree pdk-theme-options/ uit, uploadt de tree plus de mailcap en
# spam-monitor-live.php naar ~ (buiten public_html/mu-plugins) en draait het remote deel via
#   ssh -p 22 woocomme1@51.91.153.41 'HISTFILE=/dev/null bash -s'
# Regels: geen echte mail (mailcap alleen via wp --require, na afloop verwijderd); geen geheimen, e-mailadressen of
# letterlijke bevindingen in de uitvoer (alleen aantallen per categorie); documentatie-IP's; alles private; MU-loader en
# pdk-mu-installer blijven onaangeroerd. Eindstand: 2.16.0 met de module AAN; backup in ~/pdk-theme-options-2.15.0-backup.
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"; REPO="$(cd "$HERE/../.." && pwd)"
SSH=(ssh -p 22 woocomme1@51.91.153.41); SCP=(scp -P 22 -q)
HOST=woocomme1@51.91.153.41
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT

LSUM=$(cd "$REPO/pdk-theme-options" && find . -type f | LC_ALL=C sort | xargs -d '\n' sha256sum | sed -E 's/^([0-9a-f]+) [* ]/\1  /' | sha256sum | cut -c1-64)
echo "lokale tree-checksum: $LSUM ($(cd "$REPO/pdk-theme-options" && find . -type f | wc -l) bestanden)"
grep -q "'handle_scan', 10, 0" "$REPO/pdk-theme-options/modules/spam-monitor/class-pdk-spam-monitor.php" || { echo "STOP: hook-fix (10, 0) ontbreekt"; exit 9; }
tar czf "$TMP/deploy.tgz" -C "$REPO" pdk-theme-options
"${SCP[@]}" "$TMP/deploy.tgz" "$HOST:pdk-sm-deploy.tgz"
"${SCP[@]}" "$HERE/spam-monitor-mailcap.php" "$HOST:pdk-sm-mailcap.php"
"${SCP[@]}" "$HERE/spam-monitor-live.php" "$HOST:pdk-sm-live.php"

"${SSH[@]}" "HISTFILE=/dev/null LSUM=$LSUM bash -s" <<'REMOTE'
set -u
W=/var/www/739187d8-7a29-42ba-89d1-aaaf31e1b2bc/public_html; URL=https://woocommerce.pdk-test.nl
MU=$W/wp-content/mu-plugins; BK=$HOME/pdk-theme-options-2.15.0-backup
cd "$W"
S=$HOME/.pdk-sm-state; rm -rf "$S"; mkdir -m 700 "$S"
export PDK_SM_STATE=$S PDK_SM_MAILLOG=$S/mail.jsonl
MC=$HOME/pdk-sm-mailcap.php; LIVE=$HOME/pdk-sm-live.php
EXECC='define("WP_ADMIN",true);define("PDK_SM_TRUSTED_IPS","192.0.2.10");'
fails=0
wpm()   { wp --require="$MC" "$@"; }
liveb() { wp --require="$MC" --exec='define("WP_ADMIN",true);' eval-file "$LIVE" "$@"; }   # zonder constante
livec() { wp --require="$MC" --exec="$EXECC" eval-file "$LIVE" "$@"; }                    # met PDK_SM_TRUSTED_IPS
step()  { echo; echo "=== $*"; }
ok()    { if [ "$2" = 1 ]; then echo "PASS  $1"; else echo "FAIL  $1"; fails=$((fails+1)); fi; }
mails() { [ -f "$PDK_SM_MAILLOG" ] && wc -l < "$PDK_SM_MAILLOG" | tr -d ' ' || echo 0; }
code()  { curl -s -o /dev/null -w '%{http_code}' "$URL/"; }
final_cleanup() {
  if [ -f "$LIVE" ] && [ -f "$MC" ]; then livec cleanup >/dev/null 2>&1; livec session-destroy >/dev/null 2>&1; fi
  rm -rf "$S" "$HOME/pdk-sm-new" "$HOME/pdk-sm-old" "$MC" "$LIVE" "$HOME/pdk-sm-deploy.tgz"
}
trap final_cleanup EXIT
restore_backup() { rm -rf "$MU/pdk-theme-options"; cp -a "$BK" "$MU/pdk-theme-options"; echo "BACKUP TERUGGEZET; site http=$(code)"; }

step "0 voor-staat"
echo "WP $(wp core version), PHP $(php -r 'echo PHP_VERSION;'), home http=$(code)"
liveb snapshot | tee "$S/before.txt" | sed 's/"settings_md5":"[0-9a-f]*",//'
echo "mu-plugins: $(ls "$MU" | tr '\n' ' ')"

step "1 backup 2.15.0"
if [ -d "$BK" ]; then echo "backup bestaat al: $(grep -m1 '^ \* Version:' "$BK/pdk-theme-options-plugin.php")"; else cp -a "$MU/pdk-theme-options" "$BK" && echo "backup gemaakt: $(grep -m1 '^ \* Version:' "$BK/pdk-theme-options-plugin.php")"; fi
grep -q 'Version:[[:space:]]*2.15.0' "$BK/pdk-theme-options-plugin.php" && ok "backup is 2.15.0" 1 || { ok "backup is 2.15.0" 0; exit 3; }

step "2 deploy van de te taggen tree"
mkdir "$HOME/pdk-sm-new" && tar xzf "$HOME/pdk-sm-deploy.tgz" -C "$HOME/pdk-sm-new" && chmod -R u+rwX,go+rX "$HOME/pdk-sm-new"
sumdir() { (cd "$1" && find . -type f | LC_ALL=C sort | xargs -d '\n' sha256sum | sed -E 's/^([0-9a-f]+) [* ]/\1  /' | sha256sum | cut -c1-64); }
[ "$(sumdir "$HOME/pdk-sm-new/pdk-theme-options")" = "$LSUM" ] && ok "uitgepakte tree == lokale tree (checksum)" 1 || { ok "uitgepakte tree == lokale tree (checksum)" 0; exit 3; }
mv "$MU/pdk-theme-options" "$HOME/pdk-sm-old" && mv "$HOME/pdk-sm-new/pdk-theme-options" "$MU/pdk-theme-options"
[ "$(sumdir "$MU/pdk-theme-options")" = "$LSUM" ] && ok "gedeployde tree == lokale tree (checksum $LSUM)" 1 || ok "gedeployde tree == lokale tree" 0
h=$(code); v=$(wp eval 'echo PDK_PLUGIN_VERSION;' 2>&1 | tail -1)
echo "na deploy: home http=$h, PDK_PLUGIN_VERSION=$v"
if [ "$h" -ge 500 ] || [ "$v" != "2.16.0" ]; then restore_backup; exit 3; fi
[ "$(diff -r "$MU/pdk-theme-options" "$HOME/pdk-sm-old" >/dev/null 2>&1; echo $?)" != 0 ] && echo "(oude 2.15.0-map verschilt van de nieuwe: verwacht)"

step "3+4 module aan (eigen eval) en binnen 300 s de baseline-cron-run met mailcap"
: > "$PDK_SM_MAILLOG"; t0=$(date +%s)
wpm eval 'PDK_Settings::update(["spam_monitor"=>["enabled"=>true]]); echo "spam_monitor enabled=true\n";'
wpm cron event run pdk_sm_daily 2>&1 | tail -1; t1=$(date +%s)
echo "verstreken tussen aanzetten en baseline-run: $((t1-t0)) s (< 300 vereist)"; [ $((t1-t0)) -lt 300 ] && ok "baseline binnen 300 s" 1 || ok "baseline binnen 300 s" 0
echo "gevangen mails baseline (B0-mail): $(mails)"
fnd=$(liveb ac016-tab | sed -n 's/.*findings=\([0-9]*\).*/\1/p'); echo "bevindingen baseline-scan: $fnd"
[ "$(mails)" = 1 ] || [ "$fnd" = 0 ] && ok "B0-mail gevangen (of geen bevindingen)" 1 || ok "B0-mail gevangen" 0
[ -n "$(wp option get pdk_sm_last_hash 2>/dev/null)" ] && ok "pdk_sm_last_hash staat (B2)" 1 || ok "pdk_sm_last_hash staat (B2)" 0

step "5 B0 met PDK_SM_TRUSTED_IPS=192.0.2.10"
livec scan b0 | sed 's/^/  /'
tot=$(livec scan b0 | sed -n 's/^scan\[b0\]: totaal=\([0-9]*\).*/\1/p')
wp --require="$MC" --exec="$EXECC" pdk-scan >/dev/null 2>&1; rc=$?
echo "wp pdk-scan exit=$rc (totaal=$tot)"; { [ "$tot" = 0 ] && [ $rc = 0 ]; } || { [ "$tot" != 0 ] && [ $rc = 1 ]; } && ok "exit code past bij de uitvoer" 1 || ok "exit code past bij de uitvoer" 0

step "6 precies één event en ability"
liveb ac016-pre

step "7 seed (private) en scan"
: > "$PDK_SM_MAILLOG"
livec seed T
livec scan seed b0 seed-T | sed 's/^/  /'
mm=$(grep -cF '"subject":"[PDK Spam Monitor]' "$PDK_SM_MAILLOG"); echo "gevangen mails na seed+scan: totaal=$(mails), van de module=$mm (de rest is de melding van de site-eigen security-MU-plugin bij een nieuw application password)"; [ "$mm" = 1 ] && ok "1 directe mail van de module in de JSONL" 1 || ok "1 directe mail van de module in de JSONL" 0
wp --require="$MC" --exec="$EXECC" pdk-scan >/dev/null 2>&1; rc=$?; echo "wp pdk-scan met seed: exit=$rc"; [ $rc = 1 ] && ok "pdk-scan exit 1 met seed" 1 || ok "pdk-scan exit 1 met seed" 0

step "8 Nu scannen via curl als beheerder (cookie 600 s)"
livec likes-count
livec session-cookie
ts=$(date +%s)
tc=$(curl -s -o "$S/tab.html" -w '%{http_code}' -H @"$S/cookie" "$URL/wp-admin/admin.php?page=pdk-theme-options&tab=spam_monitor")
N=$(perl -0ne 'print $1 if /class="pdk-spam-monitor".*?name="_wpnonce" value="([^"]+)"/s' "$S/tab.html")
echo "tab http=$tc; scan-nonce gevonden: $([ -n "$N" ] && echo ja || echo nee); tab bevat pdk-sm-findings: $(grep -c 'pdk-sm-findings' "$S/tab.html")"
printf 'action=pdk_spam_scan&_wpnonce=%s' "$N" > "$S/post"; chmod 600 "$S/post"
res=$(curl -s -o /dev/null -w '%{http_code} %{time_total} %{redirect_url}' -H @"$S/cookie" --data @"$S/post" "$URL/wp-admin/admin-post.php")
pc=${res%% *}; rest=${res#* }; dur=${rest%% *}; loc=${rest#* }
echo "POST admin-post.php: http=$pc, duur=${dur}s, redirect naar tab=spam_monitor: $(echo "$loc" | grep -q 'tab=spam_monitor' && echo ja || echo nee)"
[ "$pc" = 302 ] && echo "$loc" | grep -q 'tab=spam_monitor' && ok "302 naar tab=spam_monitor" 1 || ok "302 naar tab=spam_monitor" 0
lt=$(wp eval 'echo (int) get_option("pdk_sm_last_scan")["time"];'); echo "last_scan.time >= start (${ts}): $([ "$lt" -ge "$ts" ] && echo ja || echo nee)"
[ "$lt" -ge "$ts" ] && ok "last_scan.time bijgewerkt" 1 || ok "last_scan.time bijgewerkt" 0
tc2=$(curl -s -o "$S/tab2.html" -w '%{http_code}' -H @"$S/cookie" "$URL/wp-admin/admin.php?page=pdk-theme-options&tab=spam_monitor")
echo "tab na scan: http=$tc2, bevindingen-<li> in de tab: $(grep -o '<li>' "$S/tab2.html" | wc -l) (alle <li> op de pagina), <script>alert(1) in de tab: $(grep -c '<script>alert(1)' "$S/tab2.html")"
liveb session-destroy

step "9 cleanup, dan scan = B0 + Beheerders gewijzigd, dan precies B0"
livec cleanup
livec scan after-clean b0 cleanup | sed 's/^/  /'
livec scan after-clean2 b0 equal | sed 's/^/  /'

step "10 zonder constante: hash == pdk_sm_last_hash"
liveb hash-check

step "11 eindstand"
liveb snapshot | tee "$S/after.txt" | sed 's/"settings_md5":"[0-9a-f]*",//'
strip() { sed 's/^SNAPSHOT //' "$1" | tr ',' '\n' | grep -E '"(posts_seed|users_seed|app_pw_rows|dir_fix|dir_testplugin|opt_widget)"'; }
[ "$(strip "$S/before.txt")" = "$(strip "$S/after.txt")" ] && ok "seed-opruiming compleet: posts/users/app-passwords/fix/widget gelijk aan voor-staat" 1 || ok "seed-opruiming compleet" 0
wpm eval 'echo "spam_monitor=", (int) PDK_Settings::is_module_enabled("spam_monitor"), " agent_abilities=", (int) PDK_Settings::is_module_enabled("agent_abilities"), " opcache=", (int) PDK_Settings::is_module_enabled("opcache"), " versie=", PDK_PLUGIN_VERSION, "\n";'
echo "home http=$(code); sst-link- op de homepage: $(curl -s "$URL/" | grep -c 'sst-link-')"
[ "$(sumdir "$MU/pdk-theme-options")" = "$LSUM" ] && ok "eind-tree == lokale tree" 1 || ok "eind-tree == lokale tree" 0
echo "FAILS=$fails"
REMOTE
echo "remote exit=$?"
"${SSH[@]}" 'HISTFILE=/dev/null; cd /var/www/739187d8-7a29-42ba-89d1-aaaf31e1b2bc/public_html; echo "home ~: $(ls ~ | tr "\n" " ")"; echo "cron-events pdk_sm_daily: $(wp cron event list --hook=pdk_sm_daily --format=count)"; echo "mailcap weg: $([ -e ~/pdk-sm-mailcap.php ] && echo NEE || echo ja); state weg: $([ -e ~/.pdk-sm-state ] && echo NEE || echo ja); fix weg: $([ -e wp-content/plugins/fix ] && echo NEE || echo ja)"; echo "backup: $(grep -m1 "Version:" ~/pdk-theme-options-2.15.0-backup/pdk-theme-options-plugin.php)"'
