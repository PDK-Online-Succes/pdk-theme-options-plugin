#!/usr/bin/env bash
# L-delen van AC-SM-002, -004..-007, -009, -012, -013 op dev.local (echte-injectie-seed, brief §6). Draaien (Git Bash):
#   WPL=/pad/naar/wpl.sh tests/live/spam-monitor-dev.sh
# WPL = een wrapper die `wp` draait in ~/Local Sites/dev/app/public (Local-PHP + wp-cli.phar). De plugin staat als KOPIE in
# wp-content/mu-plugins/pdk-theme-options/ (vooraf `diff -r`). Oxygen blijft actief. Alle mail gaat naar de mailcap (JSONL).
# De oorspronkelijke optie pdk_theme_options wordt hersteld; wat het script zaait, wordt opgeruimd (voor/na-snapshot).
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"
WPL="${WPL:?WPL niet gezet}"
STATE="$(mktemp -d)"; LOG="$STATE/mail.jsonl"
export PDK_SM_STATE="$STATE" PDK_SM_MAILLOG="$LOG"
MC="$HERE/spam-monitor-mailcap.php"; LIVE="$HERE/spam-monitor-live.php"
EXEC='define("WP_ADMIN",true);define("PDK_SM_TRUSTED_IPS","192.0.2.10");'
fails=0
wpl()  { "$WPL" --user=1 --require="$MC" --exec="$EXEC" "$@"; }
live() { wpl eval-file "$LIVE" "$@"; }
step() { echo; echo "=== $*"; }
res()  { local rc=$?; [ $rc -ne 0 ] && fails=$((fails+1)); return 0; }
reset_log() { : > "$LOG"; }
mails() { [ -f "$LOG" ] && wc -l < "$LOG" | tr -d ' ' || echo 0; }
expect_mails() { local n; n=$(mails); if [ "$n" = "$2" ]; then echo "PASS  $1: mails=$n"; else echo "FAIL  $1: mails=$n (verwacht $2)"; fails=$((fails+1)); fi; }
run() { "$@"; local rc=$?; [ $rc -ne 0 ] && fails=$((fails+1)); return 0; }

if grep -q PDK_SM_TRUSTED_IPS "$("$WPL" eval 'echo ABSPATH;' 2>/dev/null)wp-config.php" 2>/dev/null; then echo "STOP: PDK_SM_TRUSTED_IPS staat al in wp-config.php"; exit 9; fi
echo "Oxygen actief: $("$WPL" plugin is-active oxygen && echo ja || echo NEE)"; "$WPL" plugin is-active oxygen || exit 9

step "VOOR-snapshot en oorspronkelijke staat"
live opt-save
live snapshot | tee "$STATE/before.txt"
AB_PRIOR=$(live snapshot | grep -o '"ability_mod_on":[a-z]*' | cut -d: -f2)
SM_PRIOR=$(grep -o '"module_on":[a-z]*' "$STATE/before.txt" | cut -d: -f2)
echo "vorige staat: spam_monitor=$SM_PRIOR agent_abilities=$AB_PRIOR"

step "AC-SM-002 module uit"
run live toggle off >/dev/null
reset_log
run live ac002 off
out=$("$WPL" pdk-scan 2>&1 | head -2); echo "wp pdk-scan (module uit): $out"; echo "$out" | grep -qi "not a registered\|is not a registered\|pdk-scan" && echo "PASS  pdk-scan onbekend" || { echo "FAIL  pdk-scan onbekend"; fails=$((fails+1)); }

step "AC-SM-002 module aan (twee aparte evals)"
run live toggle on
run live ac002 on
run live ac002 on
"$WPL" help pdk-scan >/dev/null 2>&1 && echo "PASS  pdk-scan bestaat" || echo "FAIL  pdk-scan bestaat"
if [ "$AB_PRIOR" = false ]; then run live toggle-ability on; fi

step "Baseline-cron-run (B2) met mailcap"
reset_log
wpl cron event run pdk_sm_daily 2>&1 | tail -1
echo "baseline cron: mails=$(mails) (eerste run mailt altijd bij >=1 bevinding)"

step "AC-SM-004 L stap 1 en 2: B0"
run live ac004-1
run live scan b0
echo "(B0 bevat geen 'Onbekende pluginmap: pdk-theme-options': zie PASS-regel hierboven)"

step "AC-SM-004 L stap 3: seed + scan; AC-SM-006 L password-seed"
run live editor-create
reset_log
run live seed L
run live scan seed b0 seed-L
expect_mails "AC-SM-004.3 / AC-SM-006 L password-seed: 1 directe mail in de JSONL" 1
grep -o '"subject":"[^"]*Application password[^"]*' "$LOG" | sed 's/user [0-9]*.*/user N - <site>/' | head -1

step "AC-SM-005 L"
reset_log
"$WPL" option delete pdk_sm_last_hash >/dev/null 2>&1
wpl cron event run pdk_sm_daily 2>&1 | tail -1; expect_mails "AC-SM-005.1 run 1 (hash gewist)" 1
wpl cron event run pdk_sm_daily 2>&1 | tail -1; expect_mails "AC-SM-005.2 run 2" 1
run live touch-ap
wpl cron event run pdk_sm_daily 2>&1 | tail -1; expect_mails "AC-SM-005.3 run 3 (last_used/last_ip gezet)" 1

step "AC-SM-006 L plugin-install"
reset_log
run live mkzip "$STATE/pdk-sm-test-plugin.zip"
wpl plugin install "$STATE/pdk-sm-test-plugin.zip" 2>&1 | tail -1
expect_mails "AC-SM-006 L plugin install (module aan)" 1
grep -o '"subject":"[^"]*' "$LOG" | sed 's/ - .*/ - <site>/'
wpl plugin delete pdk-sm-test-plugin 2>&1 | tail -1

step "AC-SM-007 L: met de seed exit 1"
out=$(wpl pdk-scan 2>&1); rc=$?
echo "wp pdk-scan met seed: exit=$rc, regels=$(echo "$out" | wc -l | tr -d ' ')"; [ $rc -eq 1 ] && echo "PASS  exit 1" || { echo "FAIL  exit 1"; fails=$((fails+1)); }

step "AC-SM-009 L admin (Nu scannen via admin_post), aparte eval voor de verificatie"
reset_log
run live ac009-admin
run live ac009-verify
step "AC-SM-009 L editor"
run live ac009-editor
step "AC-SM-013 L: tab na seed en Nu scannen"
run live ac013

step "AC-SM-012 L"
run live ac012 on
run live toggle-ability off; run live ac012 ability-off; run live toggle-ability on
run live toggle off; run live ac012 module-off; run live toggle on

step "AC-SM-006 L module uit: 0 mails"
run live toggle off
reset_log
run live ap-temp create
wpl plugin install "$STATE/pdk-sm-test-plugin.zip" 2>&1 | tail -1
expect_mails "AC-SM-006 L module uit (password + plugin)" 0
wpl plugin delete pdk-sm-test-plugin 2>&1 | tail -1
run live ap-temp delete
run live ac009-off
run live ac002 off
run live toggle on

step "Cleanup, scan = B0 plus Beheerders gewijzigd, dan precies B0 (AC-SM-004.4)"
run live cleanup
run live editor-delete
run live scan after-clean b0 cleanup
run live scan after-clean2 b0 equal
out=$(wpl pdk-scan 2>&1); rc=$?
echo "AC-SM-007 L na cleanup: wp pdk-scan exit=$rc"

step "Herstel oorspronkelijke staat"
live opt-restore
grep -q '"opt_admins":false' "$STATE/before.txt" && live purge-options
live snapshot | tee "$STATE/after.txt"
if [ "$(sed 's/^SNAPSHOT //' "$STATE/before.txt")" = "$(sed 's/^SNAPSHOT //' "$STATE/after.txt")" ]; then echo "PASS  cleanup compleet: voor- en na-snapshot identiek"; else echo "FAIL  snapshots verschillen"; diff "$STATE/before.txt" "$STATE/after.txt"; fails=$((fails+1)); fi
echo "Oxygen actief: $("$WPL" plugin is-active oxygen && echo ja || echo NEE)"
rm -rf "$STATE"
echo; echo "TOTAAL: fails=$fails"; exit $((fails>0))
