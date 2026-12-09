# Spam-monitor live-resultaten (2026-12-09, PDK 2.16.0)

Scripts: `spam-monitor-dev.sh` (L, dev.local), `spam-monitor-testsite.sh` (T), `spam-monitor-live.php`, `spam-monitor-mailcap.php`.
Alle mail ging naar de mailcap (`pre_wp_mail`); er is geen echte mail verstuurd. Op T staan alleen aantallen per categorie.
Tree-checksum (sha256 over `pdk-theme-options/`, 84 bestanden): `d14d86e97d7703cf6fd7f08a9c10e6b9742cc8c220172c5a6685d3e8a1c331f6`.

## L: dev.local (WP 7.1.4, Oxygen actief, mu-plugins-kopie, `diff -r` schoon)
Voor-staat: module uit, `agent_abilities` aan, geen `pdk_sm_*`-opties, geen event. Na afloop: snapshot identiek.

| AC | Resultaat |
|----|-----------|
| AC-SM-002 | uit: klasse niet geladen, tab = Modules, `wp pdk-scan` onbekend, 0 events. Aan (2 evals): tab zonder `pdk-settings-form`, 1 event op +300 s, `wp help pdk-scan` bestaat. Weer uit: 0 events, geen klasse. |
| AC-SM-004 | B0 = 7 (`Application password` 1, `Post/probe-link` 6). Seed: delta = verwacht (`Beheerders gewijzigd` 1, `Application password` 1, `Onbekende pluginmap` 1, `Sessie` 4, `Probe-post` 1, `Post`: marker 1, verborgen 5, gokterm 6, probe 1; `Widget`: marker 1, verborgen 1, gokterm 1), 1 mail. Na cleanup: B0 + `Beheerders gewijzigd` 1; daarna exact B0. Revisies = 4, geen regel met `(revision,`. |
| AC-SM-005 | hash gewist, cron-run: 1 mail; run 2: 0 extra; na `last_used`/`last_ip` (203.0.113.7): 0 extra. |
| AC-SM-006 | password-seed: 1 mail, plat wachtwoord niet in de mail. `plugin install`: 1 mail. Module uit (password + plugin): 0 mails. |
| AC-SM-007 | met seed `wp pdk-scan` exit 1 (30 regels). Na cleanup exit 1 omdat B0 niet leeg is (7); exit 0 wordt door H gedekt. |
| AC-SM-009 | admin + nonce: `last_scan.time` >= start, redirect naar `tab=spam_monitor`, hash ongemoeid, 0 mails. Editor: tab leeg, handler 403, `time` gelijk. Module uit: geen `admin_post`-actie. |
| AC-SM-012 | beide aan: `execute()` = `pdk_sm_last_scan`, REST 200. Editor: `WP_Error` + REST 403. `agent_abilities` uit en module uit: ability `null`. |
| AC-SM-013 | tab bevat `&lt;script&gt;alert(1)`, geen `<script>alert(1)`, geen `<a ` in de lijst. |

Eerste L-run: 2 FAIL waren testfouten in het live-script (pdk-scan-check en een closure-by-value bij de 403-capture), opgelost; 2e run `fails=0`.
Noot: de eerste run herstelde `pdk_theme_options` via een JSON-roundtrip (md5 week af, inhoud gelijk); het script bewaart nu de exacte serialisatie (`opt-save`/`opt-restore`).

## T: testsite (WP 7.2, PHP 8.5.13)
Voor: 2.15.0, module uit, `agent_abilities` en `opcache` aan, geen seeds. Backup: `~/pdk-theme-options-2.15.0-backup` (2.15.0).

| Stap | Resultaat |
|------|-----------|
| 1-2 | backup 2.15.0; gedeployde tree == lokale tree (checksum hierboven); home http 200, versie 2.16.0 |
| 3-4 | module aan + baseline-cron-run binnen 2 s; baseline had 0 bevindingen dus 0 mails; `pdk_sm_last_hash` staat |
| 5 | B0 met constante: 1 (`Sessie` 1); `wp pdk-scan` exit 1 |
| 6 | 1 event `pdk_sm_daily`; ability niet `null`, geeft opgeslagen scan |
| 7 | delta: `Application password` 1, `Beheerders gewijzigd` 1, `Onbekende pluginmap` 1, `Sessie` 4, `Probe-post` 1, `Post`: marker 1, verborgen 4, gokterm 4, probe 1; exit 1; 1 mail van de module (+1 mail van de site-eigen security-MU-plugin bij het nieuwe password) |
| 8 | tab 200, nonce gevonden, POST `admin-post.php` 302 naar `tab=spam_monitor` in 0,21 s, `last_scan.time` >= start; LIKES-voorfilter 3 van 166 posts; token vernietigd |
| 9 | cleanup: B0 + `Beheerders gewijzigd` 1; daarna exact B0 |
| 10 | zonder constante: hash van `scan()` == `pdk_sm_last_hash` |
| 11 | 2.16.0, module aan, 1 event, mailcap/state/`fix`/seeds weg, backup blijft, home http 200 en geen `sst-link-` |

Eindstand-script: `FAILS=0`.
