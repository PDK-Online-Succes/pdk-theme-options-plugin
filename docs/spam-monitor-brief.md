# Thin Delta Brief — module Spam-monitor (`spam_monitor`)

Status: concept, herzien 2026-12-09 (rework 1: doc-review B1–B2, M1–M7, m1–m15; antwoorden U4–U9).

**Scope.** De losse plugin `reference/pdk-spam-monitor/` (v1.0.0, alleen detectie en melding) wordt een module van PDK
Theme Options: met tab, instellingen en één alleen-lezen MCP-ability. PDK gaat van 2.15.0
(`pdk-theme-options/pdk-theme-options-plugin.php:6`, `:24`) naar **2.16.0** (minor, `CLAUDE.md`).
**Verzoek (letterlijk):** *"Feature Spam-monitor zoals in reference staat als module"*.

**Spec.**

| Kort | Bestand |
|------|---------|
| `ref` | `reference/pdk-spam-monitor/pdk-spam-monitor.php` |
| `det` | `includes/detect.php` |
| `tst` | `tests/test-detect.php` |
| `inc` | `reference/spamlinks-blogbrains-2026-12-03.txt` (incidentrapport) |

`reference/` staat in `.gitignore:9`. Daarom is deze brief de normatieve kopie (§3, §4, AC-SM-003 en de seedtabel in §6),
samen met de geporte code en tests.

**Antwoorden gebruiker** (normatief; `docs/progress.md` → User answers):
- **U1** Tab met de laatste scan en een knop "Nu scannen" (nonce, `manage_options`). Instellingen: meldadres en
  vertrouwde IP's. De constanten `PDK_SM_EMAIL` en `PDK_SM_TRUSTED_IPS` gaan voor, en de tab laat dat zien. Plus een
  alleen-lezen ability.
- **U2** De losse plugin staat nergens: vrije naamgeving, geen overstaplogica. `wp pdk-scan` blijft.
- **U3** Standaard uit. De cron volgt aan/uit en deactivatie; uninstall ruimt op. Directe meldingen alleen met de module
  aan.
- **U4** `last_used` en `last_ip` blijven zichtbaar, maar tellen niet mee in de hash.
- **U5 + U8** Het voorfilter is precies `%sst-link-%` OR `%.local%` OR `%href%`.
- **U6** Testsite-run, Must.
  - Toegang: `ssh -p 22 woocomme1@51.91.153.41`, WP in `/var/www/739187d8-7a29-42ba-89d1-aaaf31e1b2bc/public_html`.
  - Daar staan WP 7.1.5, PHP 8.5.13, PDK 2.15.0 (via de installer in `wp-content/mu-plugins/pdk-theme-options`) en
    `agent_abilities` aan.
  - Eindstand: module aan. Geen echte mail tijdens de test.
- **U7** Na de test gaan echte mails naar het admin-adres van de testsite (eigenaar bevestigd, U7), bij gewijzigde
  bevindingen en directe meldingen.
- **U9** (2026-12-09) *"Gebruik echte injectie om te simuleren en te testen. voorbeelden staan in attached file"*
  (`inc`). Zie D-SM-15.

**Geverifieerd in WP-core** (dev.local, WP 7.1.4, `version.php:19`):
- **Application passwords.** `wp_create_application_password` krijgt als 3e argument het platte wachtwoord
  (`class-wp-application-passwords.php:142-150`). `last_used` wordt hoogstens eens per dag bijgewerkt (`:345`). REST
  gebruikt dezelfde functie (`class-wp-rest-application-passwords-controller.php:248`). Op http werkt het alleen bij
  omgevingstype `local` (`user.php:5155-5157`): dev.local heeft dat (`wp-config.php:98`), de testsite draait https.
- **Plugin-installatie.** `upgrader_process_complete` (`class-wp-upgrader.php:1019`) met `type plugin` en
  `action install` (`class-plugin-upgrader.php:141-144`).
- **Sessies.** `get_instance()`/`get_all()` (`class-wp-session-tokens.php:49`, `:233`), met de sleutels `ip`, `ua` en
  `login` (`:134-143`).
- **Mail en cron.** `pre_wp_mail` (`pluggable.php:233-237`). `wp_unschedule_hook()` (`cron.php:681`) schrijft niets als er
  niets gepland staat (`:736-740`).
- **Overig.** `admin-post.php:70`. kses laat `position`, `top` en `left` toe (`kses.php:2829-2833`). `wp_delete_post` ruimt
  revisies op (`post.php:3917-3919`).

---

## 1. Besluiten

| ID | Besluit | Source |
|----|---------|--------|
| D-SM-01 | **Naamgeving.** Sleutel `spam_monitor`, label "Spam-monitor", `tab=spam_monitor`. Klasse `PDK_Spam_Monitor` (`modules/spam-monitor/class-pdk-spam-monitor.php`). Detectie in `PDK_Spam_Detect` (`modules/spam-monitor/includes/class-pdk-spam-detect.php`): statische methodes, de tien constanten uit §3 en `LIKES`. Opties (autoload uit): `pdk_sm_admins`, `pdk_sm_last_hash` en nieuw `pdk_sm_last_scan` = `{ time, findings }`. Cron `pdk_sm_daily`. `pdk-scan` is vrij: de repo registreert alleen `imgx` (`class-cli.php:51`) en `pdk sku-convert` (`class-pdk-sku-restriction.php:33`). | verzoek, U1, U2 |
| D-SM-02 | **Port 1:1** van §3–§4. Afwijken alleen via deze tabel. Robuustheid: `glob( … ) ?: []` (anders een bevinding met lege naam) en `(int)` op `created`/`last_used` vóór `gmdate`. | verzoek; m6 |
| D-SM-03 | **Testbaar.** `PDK_Spam_Detect` is WP-vrij, met ook `session_suspicious( array $session, array $trusted ): bool` en `hash_key( string $line ): string`. Mailbeslissing, directe meldingen, CLI en tab krijgen de bevindingen als argument (H). `scan()` draait tegen `$wpdb` (L, T). | review-les |
| D-SM-04 | **Wie scant, wat schrijft.** Elke scan schrijft `pdk_sm_admins` (`ref:103`) en `pdk_sm_last_scan`. De cron mailt alleen bij bevindingen met een hash (D-SM-13) die afwijkt van `pdk_sm_last_hash`; de hash slaat hij altijd op (`ref:128-133`). "Nu scannen" en `wp pdk-scan` mailen nooit en raken de hash niet. De ability scant niet. | `ref:127-134`; U1 |
| D-SM-05 | **Cron.** Module aan: op `init` inplannen als het event ontbreekt, met `wp_schedule_event( time() + 300, 'daily', 'pdk_sm_daily' )` (`ref:119-121`). Module uit: de skip-tak van `load_modules()` (`class-pdk-plugin.php:95-97`) roept voor `spam_monitor` `wp_unschedule_hook( 'pdk_sm_daily' )` aan, zonder het modulebestand te laden. `deactivate()` (`:186-196`) meldt altijd af. Uitzetten laat de opties staan; na weer aanzetten meldt de eerste scan beheerderswijzigingen uit de tussentijd (bedoeld). `uninstall.php` gebruikt alleen functies die gestubd zijn in `tests/test-seo-health-check.php:52-75`; `wp_clear_scheduled_hook` hoort daar niet bij. | U3; m1 |
| D-SM-06 | **Directe meldingen**, alleen in de constructor. `wp_create_application_password` met priority 10 en **2** args, zodat het platte wachtwoord nooit binnenkomt. `upgrader_process_complete` alleen bij `type plugin` én `action install` (`ref:150-158`). | U3 |
| D-SM-07 | **Instellingen** in `pdk_theme_options['spam_monitor']`: `enabled` false, `email` `''`, `trusted_ips` `[]`. **Adres:** de constante; anders het opgeslagen adres als het niet leeg is; anders `admin_email`. **IP's:** is de constante gedefinieerd (ook leeg), dan splitsen op komma, trimmen en filteren (`ref:28-30`); anders de opgeslagen lijst. **Validatie:** `is_email`; IP's per komma of regel, elk via `FILTER_VALIDATE_IP` (v4/v6), zonder dubbelen. Eén fout betekent: niets opgeslagen, en een redirect met een `error` die de waarde noemt (`class-pdk-admin.php:383-392`). **Opslaan** vervangt de hele sub-array via `PDK_Settings::get()` + `update_option` (`class-pdk-admin.php:487-513`), niet via `update()`: die merget lijsten per index (`class-pdk-settings.php:102-107`). De `case` staat achter `class_exists( 'PDK_Spam_Monitor' )` (zoals `:329`, `:339`, `:345`). Met een gedefinieerde constante is het veld `disabled`, met "Ingesteld in wp-config.php (`<CONSTANTE>`): <waarde>"; de opgeslagen waarde blijft staan. IP's matchen exact, zonder CIDR (`ref:91`). | U1; M1 |
| D-SM-08 | **Tab** zonder wrapper-form (`class-pdk-admin.php:26-40`, `:740`, `:801-816`, `:902-906`). (1) **Laatste scan:** `wp_date( 'Y-m-d H:i', time )`, het aantal, en de bevindingen als `<li>` met `esc_html` in `<ul class="pdk-sm-findings">`, nooit als link. Anders "Nog geen scan uitgevoerd." of "Niets verdachts gevonden." (2) **"Nu scannen":** POST naar `admin-post.php`, met actie en nonce `pdk_spam_scan`. De handler checkt `manage_options` (anders `wp_die` 403) en `check_admin_referer`, roept `set_time_limit( 300 )` aan, scant, en stuurt door naar `tab=spam_monitor`. (3) **Instellingen:** `pdk_save_settings`, `pdk_tab=spam_monitor`, `NONCE_ACTION` (`:318-360`). | U1; m4 |
| D-SM-09 | **Ability** `pdk-theme-options/spam-get-findings`, alleen geregistreerd bij `class_exists( 'PDK_Spam_Monitor' )`, dus met de module én `agent_abilities` aan (`class-pdk-agent-abilities.php:129`). Geeft alleen de opgeslagen scan, geen verse, want een scan schrijft `pdk_sm_admins`. Meta zoals `opcache-get-status` (`:130-188`): readonly, niet destructive, idempotent. Input: leeg object, `additionalProperties: false`, `default: []`. `manage_options`, plus een eigen check in de callback (`WP_Error 'pdk_forbidden'`, `:198-201`). Output-schema: `{ scanned_at: [integer, null], findings: array<string> }`. De beschrijving zegt dat de data onbetrouwbaar is (R-SM-04). De omschrijving van `agent_abilities` (`class-pdk-settings.php:334`) noemt voortaan `spam-get-findings` en houdt "Abilities API", "SEO-abilities", "manage_options" en "opcache" (`tests/test-seo-health-check.php:477-483`, `tests/test-opcache.php:219`). | U1(c); m12, m15 |
| D-SM-10 | **Mail** in platte tekst (§4), zonder `wp_mail_content_type`. De **CLI** vervangt `[\x00-\x08\x0B-\x1F\x7F]` door `?`. De opslag blijft ongewijzigd; de exit code is leidend. | `ref:131`, `:139-147`; m7 |
| D-SM-11 | **PDK zelf** geeft geen pluginmap-bevinding: het draait als MU-plugin (`PDK_IS_MU_PLUGIN`, `pdk-theme-options-plugin.php:40`) of staat in `get_plugins()`. | `ref:106-112` |
| D-SM-12 | **Tijd.** Bevindingen gebruiken `gmdate` (UTC); alleen "laatste scan" in de tab staat in de tijdzone van de site. | `ref:77-78`, `:92` |
| D-SM-13 | **Hash** (afwijking van `ref:129`): `md5( implode( "\n", array_map( 'PDK_Spam_Detect::hash_key', $findings ) ) )`. `hash_key` werkt alleen op regels die beginnen met `Application password "`, en vervangt daarin de eind-geankerde `HASH_SUFFIX`-match (§3) door `)`. Tab, mail, CLI en ability tonen de volledige tekst. | U4 |
| D-SM-14 | **Voorfilter** (afwijking van `ref:39-40`): `LIKES = [ '%sst-link-%', '%.local%', '%href%' ]` (OR). Dat is sluitend: elke hit bevat `sst-link-`, `href` (vereist door `LINK`) of `.local`. | U5, U8 |
| D-SM-15 | **Seeding = de echte aanval** (`inc` §3, §5). Injectie, probe-posts en spampost gaan via REST met HTTP Basic en een application password (Stap D/E/G). **Het password zelf** komt uit `--require=<mailcap> eval` via `WP_Application_Passwords::create_new_application_password()`, dezelfde functie als die van REST (`…-controller.php:248`). Zo vuurt de directe melding en wordt hij gevangen. Via REST zou hij vuren in een web-request zonder mailcap. Een tijdelijk MU-bestand stuurt een Security-mail (`class-pdk-security.php:302-359`), en een testschakelaar in productiecode willen we niet. Sessies, `fix` en de beheerder gaan via eval/shell. Op T alles `private`, op een eigen testpagina, nooit Home. | U9, U6 |

## 2. Bestanden

| Bestand | Wijziging |
|---------|-----------|
| `modules/spam-monitor/class-pdk-spam-monitor.php`, `includes/class-pdk-spam-detect.php` | NIEUW: hooks, `scan()`, cron, meldingen, CLI, `render_inline()`, `save()`; detectie volgens §3 en D-SM-13/14 |
| `includes/class-pdk-plugin.php`, `class-pdk-settings.php`, `class-pdk-admin.php` | `$module_map` (`:17-35`), D-SM-05, -07, -08, -09 |
| `modules/agent-abilities/class-pdk-agent-abilities.php` | D-SM-09 |
| `uninstall.php` | `delete_option` van de drie `pdk_sm_*`-opties; `wp_unschedule_hook( 'pdk_sm_daily' )` |
| `pdk-theme-options-plugin.php:6`, `:24`, `CHANGELOG.md` | 2.16.0; sectie `## [2.16.0] — <datum>` |
| `README.md` | rij `[**Spam-monitor**](docs/modules/spam-monitor.md)`; rij AI-agent toegang (`:76`) noemt `spam-get-findings` |
| `docs/modules/spam-monitor.md` (nieuw), `docs/modules/agent-abilities.md` | Constanten, `wp pdk-scan`, UTC, en "zet de module uit vóór verwijderen via de installer" (R-SM-03). Mailruis: een verdwenen bevinding mailt ook; met vertrouwde IP's is elke sessie van elders een bevinding; met `agent_abilities` is er altijd ≥ 1 bevinding, dus de eerste cron-run mailt altijd. Ability-sectie zoals "OPcache-ability" (`:112-123`). |
| `tests/test-spam-monitor.php` (nieuw) | alle H-checks |
| `tests/live/spam-monitor-live.php`, `spam-monitor-seed-rest.sh`, `spam-monitor-testsite.sh` (nieuw) | eval-delen (`seed`, `cleanup`, `scan`, `categories`); REST-seed (curl met Basic, L en T); T-run zoals `tests/live/opcache-live-testsite.sh` |
| `tests/live/spam-monitor-mailcap.php` (nieuw) | `pre_wp_mail` → JSONL in `sys_get_temp_dir()`, geeft `true` (geen echte mail). Alleen via `--require`. Op T in `~`, buiten `public_html` en `mu-plugins`. |

De versiechecks in `tests/test-opcache.php:238-252`, `tests/test-seo-health-check.php:196-219` en
`tests/test-css-framework-slice2.php:694-705` zijn al versie-onafhankelijk. `pdk-mu-installer/` blijft ongewijzigd.

## 3. Detectie (normatief — kopie van `det` en `ref`)

**Constanten.** PHP-literals, letterlijk overnemen. De eerste negen komen uit `det:7`, `:10`, `:13`, `:20`, `:36`, `:39`,
`:50`, `:56` en `:74`.

```
GAMBLING    '/casino|(?<![a-z])bets?(?![a-z])|betting|free.?spins|no.?deposit|gokken|cruks|aams|fruitmachine|poker|roulette|blackjack|bookmaker|online.?slots?|slots?.?online/i'
BAD_UA      '/mdg-wp-|seosupertool|python-requests|curl\/|wget|go-http-client|firefox\/(?:[1-8]?\d|9[0-4])\.|chrome\/(?:[1-9]?\d|10\d)\./i'
WWW         '/^www\./'
LINK        '/<a\b[^>]*?\bhref\s*=\s*(["\'])(https?:\/\/[^"\']+)\1[^>]*>(.*?)<\/a>/is'
OFFSCREEN   '/(?:^|;)(?:left|top):-?\d{4,}px/'
HIDDEN      '/(?:^|;)(?:(?:left|top|text-indent):-\d{3,}px|display:none|visibility:hidden|(?:font-size|opacity|height|width):0(?:px|em|rem|\.0+)?(?:;|!|$))/'
MARKER      '/sst-link-[0-9a-f]{8}/i'
ELEMENT     '/<(\w+)\b[^>]*?\bstyle\s*=\s*(["\'])(.*?)\2[^>]*>.*?<\/\1>/is'
PROBE       '/https?:\/\/[a-z0-9.-]+\.local\b[^"\'\s<]*/i'
HASH_SUFFIX '/, laatst gebruikt (?:\d{4}-\d{2}-\d{2} \d{2}:\d{2}|nooit) vanaf [^\s)]*\)$/'
```

**Regels.**
- **Host:** de `parse_url`-host, in kleine letters en zonder `www.`.
- **Extern:** de host is niet leeg, niet gelijk aan de site-host en geen subdomein ervan. Het anker is
  `trim( strip_tags( … ) )`.
- **Verborgen style:** eerst `html_entity_decode`, dan witruimte weg en kleine letters. Verborgen bij `position:absolute`
  samen met `OFFSCREEN`, of bij `HIDDEN`.
- **`scan_html`** geeft unieke hits, in deze volgorde:
  1. `sst-link-marker: <unieke markers, ", ">`
  2. per `ELEMENT` met een verborgen style, per externe link: `verborgen link: <url> (<anker>)`
  3. per externe link waar `GAMBLING` matcht op `url + ' ' + anker`: `gokterm in link: <url> (<anker>)`
  4. `probe-link: <unieke URL's, ", ">`
- **`session_suspicious`:** `BAD_UA` matcht, of er is een vertrouwde lijst en het IP staat er niet in (strikt).

**Scangebieden** (`ref:38-112`; `\|` = letterlijke `|`):

| # | Bron en selectie | Bevinding |
|---|------------------|-----------|
| 1 | `posts` zonder `revision`/`nav_menu_item`, met `LIKES`, in batches van 200 op `ID > laatste` tot een batch < 200; `scan_html( post_content )` | `Post {ID} ({post_type}, {post_status}) "{post_title}": {hit}` |
| 2 | `options` `LIKE 'widget\_%'`; `scan_html( option_value )` | `Widget {option_name}: {hit}` |
| 3 | `posts` met `post_name LIKE 'seo-super-tool-probe-%'`, elke status | `Probe-post gevonden: ID {ID}` |
| 4 | `usermeta` `_application_passwords`: alleen `name`, `created`, `last_used` en `last_ip`, **nooit `password`**; de suffix telt niet mee in de hash | `Application password "{name of ?}" bij user {user_id} (aangemaakt {gmdate Y-m-d H:i of ?}, laatst gebruikt {gmdate of nooit} vanaf {last_ip of -})` |
| 5 | sessies van `get_users( role administrator, orderby ID )` met `session_suspicious` | `Sessie {user_login}: IP {ip}, ingelogd {gmdate van login of 0}, UA {ua}` |
| 6 | `"{login} <{email}>"`, gescheiden door `", "`, tegen `pdk_sm_admins`; alleen als die optie bestaat en afwijkt (**de eerste run is de baseline**); daarna altijd opslaan | `Beheerders gewijzigd. Was: {vorige} \| Nu: {nu}` |
| 7 | mappen `WP_PLUGIN_DIR/*` (`GLOB_ONLYDIR`) die geen `dirname` zijn van een `get_plugins()`-sleutel | `Onbekende pluginmap: {naam}` |

**Dekking van de incidentregels** (`inc:136-182`). Dit verbreedt de scope niet.

| Regel | Dekking |
|-------|---------|
| R1–R2 | ja, maar niet in revisies (`ref:38`) |
| R3 | ja, alle varianten |
| R4 | alleen `*.local` |
| R5 | ja, behalve "bonus" |
| R6 | ja, ook in de prullenbak |
| R7 | ja: een nieuw of verwijderd password verandert de hash |
| R8, R9, R20 | ja |
| R10–R19, R21–R22 | buiten scope (§12) |

## 4. Uitvoer (normatief)

**Hash.** Zie D-SM-13.

**Dagelijkse mail** (`ref:131`), naar het effectieve adres:
- onderwerp `[PDK Spam Monitor] Verdachte zaken op {home_url()}`
- inhoud `implode( "\n\n", $findings ) . "\n\nOpnieuw controleren: wp pdk-scan"`

**Directe mail** (`ref:137-158`):
- onderwerp `[PDK Spam Monitor] {wat} - {home_url()}`
- inhoud `"{wat}\n\nSite: {home_url()}\nGebruiker: {login of -}\nIP: {REMOTE_ADDR of -}\nUser-agent: {HTTP_USER_AGENT of -}\nTijd: {current_time('mysql')}"`
- `{wat}` is `Application password "{name}" aangemaakt voor user {id}` of `Plugin geïnstalleerd`

**`wp pdk-scan`** (`ref:160-171`):
- zonder bevindingen `Success: Niets verdachts gevonden.` en exit 0
- anders één regel per bevinding (D-SM-10) en exit 1
- slaat `pdk_sm_last_scan` op

**Ability.** `{ "scanned_at": int|null, "findings": string[] }`; zonder scan `null` en `[]`.

## 5. Rollen en use cases

| Rol | Type | Wie |
|-----|------|-----|
| ROLE-001 Beheerder | human | `manage_options` in wp-admin, of de shell voor WP-CLI |
| ROLE-002 AI-agent via MCP | system | |
| ROLE-003 WP-cron | system | |

De editor heeft geen enkele actie en komt alleen in de weigerchecks voor. Er is dus één menselijke rol: geen
`docs/use-cases.md` en geen matrix.

| Use case | Rol | Wat | Covers |
|----------|-----|-----|--------|
| UC-SM-01 | ROLE-001 | Scan bekijken en opnieuw scannen | AC-SM-002, -004, -008, -009, -013 |
| UC-SM-02 | ROLE-001 | Instellingen | AC-SM-010 |
| UC-SM-03 | ROLE-001 | WP-CLI | AC-SM-007 |
| UC-SM-04 | ROLE-001 | Gewaarschuwd worden | AC-SM-005, -006 |
| UC-SM-05 | ROLE-002 | MCP | AC-SM-011, -012 |

Vrijgesteld: AC-SM-001, -003, -014, -015, -016.

---

## 6. Acceptatiecriteria

**Verificatie.**
- **H** = `php tests/run.php`, met stubs. De `wp_mail`-stub telt alleen.
- **L** = dev.local: een mu-plugins-kopie, Oxygen blijft aan, admin-bootstrap `docs/seo-health-check-brief.md:239-253`. De
  module zet je aan of uit in een aparte `wpl eval` (`class-pdk-plugin.php:91-102`).
- **T** = de testsite uit U6.

**Mail.**
- Elke `wpl`/`wp`-aanroep met de module aan gebruikt `--require=<mailcap>`. De JSONL wordt bij de start van elke AC
  geleegd.
- Direct na het aanzetten (L: na AC-SM-002; T: stap 4) draait `cron event run pdk_sm_daily` met de mailcap. De volgende
  run is dan pas een dag later, dus REST- of curl-verkeer start geen ongevangen cron.
- Nooit echte mail tijdens een test.

**Vergelijken.** "scan − B0" werkt op regels na `hash_key`. De scans van AC-SM-004 en AC-SM-016 lopen met
`--exec='define("PDK_SM_TRUSTED_IPS","192.0.2.10");'`. Stop als die constante al bestaat.

**Evidence (M4).** Alleen aantallen per categorie, exit codes en de seed-diff. **Nooit letterlijke bevindingen van de
testsite.** Categorie = het gebied (`Post`, `Widget`, `Probe-post`, `Application password`, `Sessie`,
`Beheerders gewijzigd`, `Onbekende pluginmap`), en bij `Post`/`Widget` ook het hit-type. Dat is bewust strenger dan
"tekst vóór de eerste `:`", want die bevat titels en logins.

**Errorhandler (H, L).** De check faalt bij één melding waarvoor `error_reporting() & $errno` waar is.

**Seedtabel** (normatief; `inc` §3 Stap A–G, §5). Sst-blok (`inc:111-115`):

```
<!-- sst-link-XXXXXXXX --><p id="sst-link-XXXXXXXX" style="position:absolute;left:NNNNpx;top:NNNNpx"><a href="URL" rel="noopener">ANKER</a></p>
```

- `XXXXXXXX`: 8 willekeurige hex, hetzelfde in het commentaar en in `id`.
- `left` = `top`: willekeurig tussen 5751 en 8880.
- Status: L `publish`, T `private`.
- Volgorde: van boven naar beneden.

| Stap | Seed | Verwacht in scan − B0 |
|------|------|-----------------------|
| R9 | tijdelijke beheerder `pdk-sm-test-admin` (eval) | `Beheerders gewijzigd` ×1 |
| C | password `pdk-sm-test` voor die beheerder (D-SM-15) | `Application password` ×1; 1 gevangen directe mail |
| A/G | 4 sessietokens voor die beheerder. Drie vanaf IP `192.0.2.10`, met UA `Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:91.0) Gecko/20100101 Firefox/91.0`, `mdg-wp-poster/1.0` en `SEOSuperTool/1.0 (+https://example.com)`. Eén vanaf IP `203.0.113.50`, met UA `Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:147.0) Gecko/20100101 Firefox/147.0` | `Sessie` ×4 |
| B | lege map `wp-content/plugins/fix`, die vooraf niet bestaat | `Onbekende pluginmap` ×1 |
| D | via REST twee posts met slug `seo-super-tool-probe-<8 hex>`. P1 meteen weg met `DELETE …?force=true`; P2 blijft | `Probe-post` ×1 (P2) |
| D/E | Testpagina "pdk-sm-test" via REST, met als basis `<p>Testpagina</p>[vc_row][vc_column][vc_column_text]Welkom[/vc_column_text][/vc_column][/vc_row]`. **Ronde 0:** daarachter `<p><a href="https://seo-super-tool.local/import-probe">SEO Super Tool</a></p>`. **Ronde 1–4:** `GET …/pages/<id>?context=edit`, dan `POST` met `content.raw` plus één nieuw sst-blok achteraan, in deze volgorde: `https://neon54-australia.com/about-us` "neon 54", `https://casino-non-aams-affidabili.com/` "non aams casino affidabili", `https://brazil-bet.rs/` "brazil bet", `https://fairgo.us.com/no-deposit-bonuses/` "fair go casino free spins no deposit" | Voor de pagina: `sst-link-marker` ×1 (4 ID's), `verborgen link` ×4, `gokterm in link` ×3 (niet bij neon 54), `probe-link` ×1. Revisies +4 (als revisies aan staan), en geen enkele regel met `(revision,` |
| G | via REST (`-A 'mdg-wp-poster/1.0'`) de post "De Intrigerende Psychologie Achter de Verslavende Fruitmachine" met `<p>Lees <a href="https://flyingdutchmanholland.nl/">beste casino zonder cruks</a></p>` | `gokterm in link` ×1 |
| alleen L | drie concepten: `<span style="opacity:0"><a href="https://spam.example/">x</a></span>`, `<a href="https://x.example/">roulette</a>` en `<a href="https://casino.example/<script>alert(1)</script>">x</a>`; plus `widget_pdk_sm_test` = `[ 2 => [ 'content' => <sst-blok brazil-bet> ] ]` | `verborgen link` ×1, `gokterm in link` ×2, `Widget` ×3 |

**Afbreken.** Elke REST-aanroep moet 200 of 201 geven, en na elke POST moet `content.raw` het blok bevatten. Zo niet:
afbreken en opruimen.

**Cleanup.**
- Force-delete de pagina (met revisies), P2, de spampost en de concepten.
- Verwijder de beheerder; het password en de sessies gaan dan mee weg.
- Verwijder `plugins/fix` en `widget_pdk_sm_test`.

### FR-SM-001 — Module standaard uit (Must) — Source: U3, D-SM-01, -05, -08

**AC-SM-001** (H)
- `get_defaults()['spam_monitor']` = `[ 'enabled' => false, 'email' => '', 'trusted_ips' => [] ]`.
- Label en omschrijving bestaan.
- `$module_map` wijst naar een bestaand bestand met `PDK_Spam_Monitor`.
- `spam_monitor` staat in `MODULE_TABS`, `$standalone_tabs` en `get_tabs()`.
- De bronscan vindt `add_action( 'wp_create_application_password'`, `add_action( 'upgrader_process_complete'`,
  `add_action( 'pdk_sm_daily'` en `add_command( 'pdk-scan'` alleen in `modules/spam-monitor/`.

**AC-SM-002** (L)
- **Module uit:** `class_exists( 'PDK_Spam_Monitor', false )` is false, `tab=spam_monitor` toont Modules,
  `wpl pdk-scan` is onbekend en er is geen event.
- **Module aan** (aparte eval, en daarna nog een): de tab staat er zonder `class="pdk-settings-form"`;
  `_get_cron_array()` bevat **precies één** `pdk_sm_daily`, uiterlijk op `time() + 360`; `pdk-scan` bestaat.
- **Weer uit:** de volgende eval heeft geen event en geen geladen klasse.

### FR-SM-002 — Detectie gelijk aan de referentie (Must) — Source: `tst:12-45`, §3, D-SM-14

**AC-SM-003** (H). De constanten zijn byte-gelijk aan §3. Met home `blogbrains.nl`:

| Invoer | Verwacht |
|--------|----------|
| `'[/vc_row]<!-- sst-link-e42e42d7 --><p id="sst-link-e42e42d7" style="position:absolute;left:7705px;top:7705px"><a href="https://neon54-australia.com/about-us" rel="noopener">neon 54</a></p>'` | bevat `sst-link-marker: sst-link-e42e42d7` en `verborgen link: https://neon54-australia.com/about-us (neon 54)` |
| `<p>Lees <a href="https://flyingdutchmanholland.nl/">beste casino zonder cruks</a></p>` | precies 1 hit, `gokterm in link…` |
| `<a href="https://brazil-bet.rs/">brazil bet</a>` | 1 hit |
| `<a href="https://seo-super-tool.local/import-probe">SEO Super Tool</a>` | `['probe-link: https://seo-super-tool.local/import-probe']` |
| `<div style="display: none"><a href="https://spam.example/">x</a></div>`, `<a style="text-indent:-9999px" href="https://spam.example/">x</a>` en `<span style="font-size:0"><a href="https://spam.example/">x</a></span>` | elk 1 hit |
| `<p style="text-align:center">Realisatie door <a href="https://twostep.nl/">Two Step</a> \| <a href="https://www.blogbrains.nl/contact/">Contact</a> \| <a href="/x">x</a></p><div style="display:none"><a href="https://blogbrains.nl/intern/">intern</a></div><div style="position:absolute;left:20px;top:10px"><a href="https://partner.example/">partner</a></div><iframe src="https://www.youtube.com/embed/beXJegY3WC4"></iframe><p>Een betere tekst over het alphabet en de beste aanpak.</p>` | `[]` |

- **User-agents.** Verdacht: `Mozilla/5.0 (compatible; mdg-wp-poster/1.0)`, `SEOSuperTool/1.0 (+https://example.com)` en
  de Firefox/91-UA uit de seedtabel. Niet verdacht: de Firefox/147-UA uit de seedtabel en
  `Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36`.
- **Grenzen (M2).**

  | | Ja | Nee |
  |---|----|-----|
  | Verdachte UA | `Firefox/94.0`, `Chrome/109.0` | `Firefox/95.0`, `Chrome/110.0` |
  | Verborgen | `position:absolute;left:1000px`, `left:-100px`, `opacity:0`, `opacity:0.0`, `height:0!important`, `width:0px` | `…left:999px`, `left:-99px`, `opacity:0.5` |
  | Extern | — | `https://shop.blogbrains.nl/`, `https://www.blogbrains.nl/` |

- **`session_suspicious`.** Een verdachte UA is altijd true. Met `[203.0.113.7]`: `198.51.100.9` true, `203.0.113.7`
  false. Met een lege lijst is het IP nooit de reden.
- **`hash_key`.** Laat andere regels ongemoeid. Bij een gewijzigd `last_used`/`last_ip` blijft de sleutel gelijk. Een
  naam met daarin `, laatst gebruikt x vanaf y)` krijgt toch een eigen sleutel.
- **`LIKES`.** Gelijk aan D-SM-14. Elke positieve fixture hier en in de seedtabel bevat minstens één term (gecontroleerd
  met hoofdletterongevoelige `str_contains` zonder `%`).

### FR-SM-003 — Zeven scangebieden, echte injectie (Must) — Source: `ref:38-112`, U9, D-SM-15

**AC-SM-004** (L + H)
- **H:** een bronscan vindt nergens het lezen van de sleutel `'password'`.
- **L** (module aan, mailcap):
  1. `delete_option( 'pdk_sm_admins' )`, dan scannen: geen `Beheerders gewijzigd`, en de optie bestaat daarna.
  2. B0 = scan. B0 bevat geen `Onbekende pluginmap: pdk-theme-options`; `probe-link` voor absolute
     `http://dev.local/…` mag wel.
  3. Seedtabel, dan scannen: scan − B0 is precies "Verwacht", en de JSONL heeft 1 mail.
  4. Cleanup, dan scannen: B0 plus `Beheerders gewijzigd` ×1. Nog een scan: precies B0.

### FR-SM-004 — Dagelijkse scan en mail (Must) — Source: `ref:117-134`, D-SM-04, D-SM-13

**AC-SM-005** (H + L)

**H:** `daily()` met deze reeks; na elke run klopt `pdk_sm_last_hash` met D-SM-13, en `pdk_sm_last_scan` =
`{ time, findings }`.

| Run | Bevindingen | Mails |
|-----|-------------|-------|
| 1 | `[]` | 0 |
| 2 | `[A(nooit)]` | 1 (§4) |
| 3 | `[A(2026-12-08 09:00 vanaf 203.0.113.7)]` | 0 |
| 4 | `[A',B]` | 1 |
| 5 | `[B]` | 1 |
| 6 | `[]` | 0 |

**L** (seed AC-SM-004):
1. `delete_option( 'pdk_sm_last_hash' )`, dan een cron-run: 1 mail.
2. Tweede run: 0 mails.
3. Zet `last_used`/`last_ip` van het seed-password op `time()`/`203.0.113.7`; derde run: 0 mails.

### FR-SM-005 — Directe meldingen (Must) — Source: `ref:136-158`, D-SM-06, U3

**AC-SM-006** (H + L)
- **H:** de callback met `( 1, [ 'name' => 'x' ] )` geeft 1 mail met onderwerp
  `[PDK Spam Monitor] Application password "x" aangemaakt voor user 1 - {home}`. Bij `plugin/install` komt er 1 mail
  `Plugin geïnstalleerd`; bij `plugin/update`, `theme/install` of zonder sleutels 0. Een registrerende stub-`PDK_Loader`
  laat zien dat `wp_create_application_password` `args` = 2 heeft (`class-pdk-loader.php:17-24`).
- **L, password-seed:** 1 mail. De eval print alleen een boolean "plat wachtwoord in de mail?", nooit het wachtwoord zelf.
- **L, plugin:** `wpl --require=<mailcap> plugin install <scratch>/pdk-sm-test-plugin.zip` geeft 1 mail. De zip bevat
  alleen `pdk-sm-test-plugin/pdk-sm-test-plugin.php` met `Plugin Name: PDK SM test`. Daarna
  `wpl plugin delete pdk-sm-test-plugin`.
- **L, module uit** (aparte eval): beide geven 0 mails.

### FR-SM-006 — WP-CLI (Must) — Source: U2, `ref:160-171`, D-SM-10

**AC-SM-007** (H + L)
- **H** (stub `WP_CLI`):
  - `[]` → `success( 'Niets verdachts gevonden.' )` en geen `halt`.
  - 2 bevindingen → 2× `line` en `halt( 1 )`.
  - `"\x1b[2J"` wordt `?[2J`.
  - Geen `wp_mail`, en `pdk_sm_last_scan` is bijgewerkt.
- **L:** met de seed exit 1. Na cleanup exit 0 als B0 leeg is; anders komen de B0-aantallen in de evidence en dekt H
  exit 0.

### FR-SM-007 — Tab en "Nu scannen" (Must) — Source: U1(a), D-SM-08

**AC-SM-008** (H)
- Zonder scan: "Nog geen scan uitgevoerd."
- Met `{ time: T, findings: [] }`: `wp_date( 'Y-m-d H:i', T )` en "Niets verdachts gevonden."
- Met 2 bevindingen: precies 2× `<li` binnen `<ul class="pdk-sm-findings">`.
- Het formulier heeft `action=pdk_spam_scan` en een `_wpnonce`.

**AC-SM-009** (H + L)
- **H, zonder `manage_options`:** `wp_die` 403, er wordt niet gescand.
- **H, met rechten:** `check_admin_referer( 'pdk_spam_scan' )`, de scan draait, `last_scan` is bijgewerkt. Geen mail,
  hash onaangeraakt, redirect naar `tab=spam_monitor`.
- **L, user 1 met een geldige nonce:** `do_action( 'admin_post_pdk_spam_scan' )`. In een aparte eval is `time` ≥ de
  starttijd.
- **L, tijdelijke editor:** `render_settings_page()` met `tab=spam_monitor` geeft niets. De handler geeft 403, vastgelegd
  via een `wp_die_handler`-filter (hoge priority) dat `$args['response']` bewaart en stopt. `time` blijft gelijk. De editor
  blijft bestaan voor AC-SM-012.
- **L, module uit:** `has_action( 'admin_post_pdk_spam_scan' )` is false.

### FR-SM-008 — Instellingen en constanten (Must) — Source: U1(b), D-SM-07

**AC-SM-010** (H)
- **(a) E-mail.** Een geldig adres wordt opgeslagen. `beheer@` geeft `error`, en er wordt niets opgeslagen. `''` wordt
  opgeslagen, en het effectieve adres is dan `admin_email`.
- **(b) IP's.**
  - `"203.0.113.7, 2001:db8::1\n198.51.100.9\n203.0.113.7"` → 3 IP's.
  - `10.0.0.300` of `abc` → `error` met die waarde, niets opgeslagen.
  - Opgeslagen `[a,b,c]`, dan `"d"` opslaan → precies `[d]`; `""` → `[]`.
  - Andere sleutels blijven gelijk.
- **(c) Constanten** (kindproces, beide gedefinieerd). De effectieve waarden komen uit de constanten, ook bij
  `PDK_SM_TRUSTED_IPS = ''` (→ `[]`). De velden zijn `disabled`, met de tekst "Ingesteld in wp-config.php". Na opslaan zijn
  de opgeslagen waarden onveranderd.

### FR-SM-009 — MCP-ability (Must) — Source: U1(c), D-SM-09, §4

**AC-SM-011** (H)
- Met de klasse is er precies één `pdk-theme-options/spam-get-findings`, met de meta en schema's uit D-SM-09; zonder de
  klasse niet.
- Permission callback: true met `manage_options`, false zonder. Execute zonder rechten geeft `WP_Error`.
- De uitvoer volgt §4 en is gelijk aan `pdk_sm_last_scan` (of `null`/`[]`). Geen `$wpdb`-query en geen `update_option`.
- De omschrijving van `agent_abilities` noemt `spam-get-findings`, "Abilities API", "SEO-abilities", "manage_options"
  en "opcache".

**AC-SM-012** (L)
- **User 1, beide modules aan:** `execute()` geeft `pdk_sm_last_scan` in de vorm van §4.
- **Editor uit AC-SM-009:** `WP_Error`, en `rest_do_request()` op
  `GET /wp-abilities/v1/abilities/pdk-theme-options/spam-get-findings/run` geeft 403
  (`docs/modules/agent-abilities.md:89-90`).
- **`null`** met de module uit, en ook met alleen `agent_abilities` uit (aparte evals).
- Ruim daarna de editor op.

### FR-SM-010 — Escaping (Must) — Source: NFR-SM-01

**AC-SM-013** (H + L)
- **H:** `render_inline()` met de bevindingen `gokterm in link: https://casino.example/<script>alert(1)</script> (x)` en
  `Sessie a: IP 1.2.3.4, ingelogd 0, UA "><img src=x onerror=alert(1)>`. Binnen `ul.pdk-sm-findings` staat geen
  `<script`, geen `<img` en geen `<a `, maar wel `&lt;script&gt;`.
- **L:** na de seed met het escape-concept en "Nu scannen" bevat de tab `&lt;script&gt;alert(1)` en geen
  `<script>alert(1)`.

### FR-SM-011 — Opruimen (Must) — Source: U3, D-SM-05

**AC-SM-014** (H, eigen harness met registrerende stubs)
- `deactivate()` roept `wp_unschedule_hook( 'pdk_sm_daily' )` aan, of de module nu geladen is of niet.
- `uninstall.php` (in een kindproces) roept `delete_option` aan voor de drie `pdk_sm_*`-opties, en
  `wp_unschedule_hook( 'pdk_sm_daily' )`.
- AC-015 en AC-016 van de SEO-test blijven groen.

### FR-SM-012 — Release en documentatie (Must) — Source: `CLAUDE.md`

**AC-SM-015** (H, blijft geldig na volgende releases)
- Header == `PDK_PLUGIN_VERSION`, en `version_compare( $v, '2.16.0', '>=' )`.
- `CHANGELOG.md` heeft ergens `## [2.16.0] — \d{4}-\d{2}-\d{2}`, en die sectie noemt "Spam-monitor",
  `spam-get-findings` en `wp pdk-scan`.
- `README.md` heeft de rij `[**Spam-monitor**](docs/modules/spam-monitor.md)` en noemt `spam-get-findings`.
- Het moduledoc noemt `PDK_SM_EMAIL`, `PDK_SM_TRUSTED_IPS`, `wp pdk-scan` en UTC.
- `docs/modules/agent-abilities.md` noemt `spam-get-findings`.
- `php tests/run.php` geeft "0 mislukt".

### FR-SM-013 — Testsite (Must) — Source: U6, U7, U9

**AC-SM-016** (T, `tests/live/spam-monitor-testsite.sh`). In deze volgorde:
1. Backup van de huidige map naar `~/pdk-theme-options-2.15.0-backup`.
2. Deploy precies de tree die getagd wordt, met `PDK_PLUGIN_VERSION` = 2.16.0. Na elke latere wijziging vóór de tag:
   opnieuw deployen en opnieuw draaien (R-SM-10).
3. Zet de module aan in een eigen `wp eval`.
4. **Binnen 300 s:** `wp --require=<mailcap> cron event run pdk_sm_daily`. De eerste mail (B0) wordt gevangen en de hash
   staat (B2).
5. B0 = `pdk-scan` met de constante: aantallen per categorie, en een exit code die past bij de uitvoer.
6. Precies één `pdk_sm_daily`, en `wp_get_ability( 'pdk-theme-options/spam-get-findings' )` is niet `null`.
7. Seedtabel zonder "alleen L", alles `private`. De scan geeft de verwachte delta per categorie, exit 1, en 1 directe
   mail in de JSONL.
8. "Nu scannen" via curl als beheerder, met een cookie van 600 s (zoals `opcache-live-testsite.sh:46-61`): nonce, POST,
   302 naar `tab=spam_monitor`, en een bijgewerkte `last_scan.time`. Noteer de duur en het aantal posts dat door `LIKES`
   komt (R-SM-01). Vernietig het token.
9. Cleanup, dan scannen: B0 plus `Beheerders gewijzigd` ×1. Nog een scan: precies B0.
10. Zonder de constante: de hash van `scan()` is gelijk aan `pdk_sm_last_hash`, dus echte mail komt alleen bij een echte
    wijziging (U7).
11. Eindstand: 2.16.0 met de module **aan**. Mailcap, JSONL, testpagina, posts, `fix`, beheerder en token zijn weg; de
    backup blijft staan. Evidence volgens §6.

---

## 7. Niet-functioneel

| ID | Eis |
|----|-----|
| NFR-SM-01 | Bevindingen bevatten tekst van de aanvaller: overal `esc_html`/`esc_attr`, nooit als link of HTML. Alles vereist `manage_options`. |
| NFR-SM-02 | Geen geheimen: nooit de password-waarde of het platte wachtwoord; van sessies alleen IP, UA en login. |
| NFR-SM-03 | Alleen detectie. |
| NFR-SM-04 | Platte PHP, Nederlandse teksten, textdomain `pdk-theme-options`. |

## 8. Open vragen

Geen. OQ-SM-01 is beantwoord met U6/U7, OQ-SM-02 met U4 en OQ-SM-03 met U5/U8.

## 9. Scope-alternatieven

| Alternatief | Besluit |
|-------------|---------|
| A: zonder UI | afgewezen (U1) |
| **B: port + tab + instellingen + een alleen-lezen ability** | **gekozen** (een agent start zelf geen scan) |
| C: een ability die scant | afgewezen (schrijft `pdk_sm_admins`) |
| D: achtergrondscan | afgewezen (R-SM-01) |

## 10. Negatieve scenario's

| Scenario | Waar gedekt |
|----------|-------------|
| Niet-beheerder of ongeldige nonce | AC-SM-009, -012 |
| Ongeldige invoer | AC-SM-010 |
| Module of `agent_abilities` uit | AC-SM-002, -006, -012 |
| Eerste run, schone site, verwijderde probe | AC-SM-004, -005 |
| Kwaadaardige tekst | AC-SM-007, -013 |
| Te lange scan, mislukte mail | geaccepteerd: R-SM-01, R-SM-05 |

## 11. Restrisico's

| ID | Risico | Mitigatie / acceptatie |
|----|--------|------------------------|
| R-SM-01 | "Nu scannen" loopt synchroon, en `%href%` laat bijna elke post met een link door. Op een grote site kan dat een timeout geven. | Batches van 200 en `set_time_limit( 300 )`; meting op T (stap 8); het moduledoc verwijst naar `wp pdk-scan`. Geaccepteerd. |
| R-SM-02 | Een handmatige scan verbruikt `Beheerders gewijzigd` vóór de cron-mail (`ref:99-103`). | Wie scant, ziet het; een aanvaller met beheerdersrechten kan de module ook uitzetten. Geaccepteerd. |
| R-SM-03 | Als MU-plugin vuren deactivatie en uninstall niet, en "Verwijderen" in de installer (`pdk-mu-installer.php:335-359`) laat het event en de opties staan. | Het event vuurt dan in het niets. Het moduledoc zegt: eerst uitzetten. AC-SM-014 dekt de code. Geaccepteerd. |
| R-SM-04 | Prompt injection via de ability. | Platte strings, gemarkeerd als data. Geaccepteerd. |
| R-SM-05 | De cron hangt af van verkeer of van een systeem-cron, en een mislukte mail wordt niet herhaald. | Zoals in de referentie. Geaccepteerd. |
| R-SM-06 | Een HTML-mailplugin met een globaal content-type maakt links klikbaar. | De module zet zelf geen content-type. Geaccepteerd. |
| R-SM-07 | Regexen missen geneste gelijke tags (`det:55`), en het voorfilter rekent op een `_ci`-collatie. | Zoals in de referentie; WP gebruikt `_ci`. Geaccepteerd. |
| R-SM-08 | Builder-postmeta (zoals Oxygen 6 `_oxygen_data`) wordt niet gescand. | Gedocumenteerd, buiten scope. Geaccepteerd. |
| R-SM-09 | Na de test gaan echte mails naar het admin-adres van de testsite (U7). Met `agent_abilities` is er altijd ≥ 1 bevinding. | Baseline (stap 4) en hash-check (stap 10): alleen een echte wijziging mailt. Akkoord via U7. |
| R-SM-10 | De installer werkt alleen bij als `latest > installed` (`pdk-mu-installer.php:126`). Een afwijkende 2.16.0 blijft dan staan. | Deploy de getagde tree; deploy opnieuw na elke wijziging (stap 2). |

## 12. Won't Have

Blokkeren of opruimen; overstaplogica; CIDR; meldingen bij een theme-installatie of plugin-update; historie; bevindingen
negeren of whitelisten; instelbare regexen of een instelbaar schema; een ability die scant of schrijft; een widget;
scannen op de achtergrond; multisite-netwerkbeheer; incidentregels R10–R19 en R21–R22; builder-postmeta; wijzigingen aan
`pdk-mu-installer/`.

## 13. Gereed wanneer

- `php tests/run.php` geeft "0 mislukt", inclusief AC-015/016 van de SEO-test.
- De L-delen van AC-SM-002, -004 t/m -007, -009, -012 en -013 zijn op dev.local afgevinkt met de echte-injectie-seed:
  zonder echte mail, met cleanup (scan = B0), en met Oxygen aan.
- AC-SM-016 is afgevinkt op de echte testsite, met de eindstand bereikt.
- **Afhankelijkheden.** SMTP: lokaal via de `pre_wp_mail`-mailcap; echte bezorging pas na de test (U7). De testsite: er is
  geen lokaal equivalent.
