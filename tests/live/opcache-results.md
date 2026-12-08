# OPcache-controle — L- en T-resultaten (2026-12-08)

Scripts: `tests/live/opcache-live.php` (dev.local, WP-CLI, `--user=1 --exec='define("WP_ADMIN", true);' eval-file ... <modus>`; elke moduletoggle een aparte `wp eval`) en `tests/live/opcache-live-testsite.sh` (testsite, R1 -> T -> A -> R2 in een ssh-sessie). `docs/test-plan.md` bestaat niet; dit bestand is het record.

## L — dev.local (WP 7.1.4, PHP 8.5.12, CLI met `enable_cli=1`, mu-plugins-kopie van 2.15.0)

| AC | Methode | Resultaat |
|----|---------|-----------|
| AC-OC-002 uit | opcache uit; `class_exists('PDK_OPcache', false)`; render `tab=opcache` | PASS: klasse niet geladen, actieve tab "Modules", geen `pdk-opcache`, errorhandler 0 |
| AC-OC-002 aan | opcache aan (aparte eval); render als user 1 | PASS: actieve tab "OPcache-controle", geen `class="pdk-settings-form"`, geen `id="submit"`, state `ok` met 8 oordelen (interned_strings en hit_rate "Let op", rest "Goed"), errorhandler 0 |
| AC-OC-003 | tijdelijke editor (id 634, geen `manage_options`); `render_settings_page` met `tab=opcache` | PASS: lege uitvoer (0 bytes) |
| AC-OC-011 L user 1 | beide modules aan; `execute([])` | PASS: sapi `cli`, state `ok` (nooit `unavailable`), sleutels exact §4, 8 checks, load `null` (Windows) |
| AC-OC-011 L editor | `execute()` en `rest_do_request GET .../opcache-get-status/run` | PASS: `WP_Error ability_invalid_permissions`; REST 403 (user 1: 200) |
| AC-OC-011 L ability null | (a) opcache uit + agent_abilities aan, (b) opcache aan + agent_abilities uit, aparte evals | PASS: `wp_has_ability` false in beide |

Opruimen: editor verwijderd. Modulestatus dev.local: voor = na, behalve `opcache` (voor: niet gezet = uit, na: aan, zoals opdracht; `agent_abilities` en `seo_health_check` aan zoals gevonden). Mu-plugins-kopie bijgewerkt naar de huidige repo-inhoud.
Let op: Oxygen stond bij aanvang van deze run al **inactief** op dev.local (`wp plugin list`), niet door deze run veroorzaakt en niet aangeraakt.

## T — testsite (WP 7.1.5, PHP 8.5.13, web SAPI `litespeed`)

Deploy: 2.6.0-map naar `~/pdk-theme-options-2.6.0-backup` (blijft staan), 2.15.0 ernaast geplaatst; `PDK_PLUGIN_VERSION` = 2.15.0; home 200, wp-login 200 voor en na. Opcache aan via `PDK_Settings::update`. Onder WP-CLI geeft de module `disabled` (`enable_cli=0`), zoals bedoeld.

AC-OC-013, run van 15:17:17-15:17:24Z (eerste poging geldig: R1 en R2 exact gelijk):

| Veld | R1 | R2 | T (tab) | A (ability) |
|------|----|----|---------|-------------|
| cache_full / oom / hash / manual | nee / 0 / 0 / 0 | idem | nee / 0 / 0 / 0 | idem |
| memory_consumption, buffer, max keys, revalidate | 134217728, 8388608, 16229, 2 | idem | 128 MB, 8 MB, 16229, 2s | idem (raw) |
| start_time | 1796130122 | 1796130122 | "2026-12-01 14:02" (= `wp_date` van R1) | 1796130122 |
| hits | 1436157 | 1442064 | 1438048 | 1440064 |
| misses | 2644 | 2646 | 2645 | 2645 |
| scripts / keys | 2592 / 2950 | 2593 / 2951 | 2593 / 2951 | 2593 / 2951 |
| used / free | 102998680 / 30306216 | 103039656 / 30265240 | 98 MB / 29 MB | 103039656 / 30265240 |
| wasted % / hit rate % | 0.68 / 99.8162 | 0.68 / 99.8168 | 0.68 / 99.82 | 0.68 / 99.8167 |

- Exact-velden: R1 = R2 = A, T gelijk in MB/formaat. Drift: alle T- en A-waarden binnen R1-R2 (met de toleranties uit de brief). PASS.
- T: HTTP 200, actieve tab "OPcache-controle", 0x `pdk-settings-form`, 0x `id="submit"`, load "1.73 / 1.60 / 1.76". Oordelen T op eigen cijfers kloppen met §3: alle "Goed" behalve interned strings "Let op" (8388592 x 10 >= 9 x 8388608). A idem (`interned_strings: orange`, hit_rate green).
- A: HTTP 200, `state: ok`, `message: null`, `sapi: litespeed`, §4-vorm, load numeriek. Anoniem: HTTP 401 `rest_ability_cannot_execute`. Niet getest: een ingelogde niet-beheerder op de testsite (geen aparte gebruiker aangemaakt; die rol is op dev.local met 403 gedekt).
- Eindtoestand: 2.15.0; opcache aan; application password verwijderd (0 over); sessietoken vernietigd (verify = nee); `public_html/oc-*.php` leeg; tijdelijke map `~/.octmp.*` weg; home 200 en wp-login 200; geen nieuwe fatals in `~/php-error.log` (alleen WP-CLI-deprecations).
- **Afwijking:** `agent_abilities` stond op de testsite al **aan** vóór deze run (en is niet door mij aangezet). Conform "elke andere module-instelling zoals ervoor" is hij **aan** gelaten, niet uit zoals de brief-eindtoestand veronderstelt. De 2.6.0-backup staat nog in `~`.
