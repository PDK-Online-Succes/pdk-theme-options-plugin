# Thin Delta Brief — module OPcache-controle (`opcache`)

Status: concept, 2026-12-08. Verwerkt: de gebruikersantwoorden U1–U4 en doc-review herstelronde 1 (B1–B2, M1–M7,
m1–m11).

**Scope.** Nieuwe module in PDK Theme Options. Hij toont de live OPcache-status van de PHP-omgeving die de request
afhandelt, met een oordeel per check, plus één alleen-lezen MCP-ability. PDK gaat van 2.14.0
(`pdk-theme-options/pdk-theme-options-plugin.php:6`, `:24`) naar **2.15.0** (minor, `CLAUDE.md`). Geen volledige PRD:
de module schrijft niets. Precedent: de SEO Health- en CSS Framework-abilities (`class-pdk-agent-abilities.php:118-131`,
`:153-182`).

**Verzoek (letterlijk):** *"feature Opcache Controle toevoegen. Gebruik ssh -p 22 woocomme1@51.91.153.41 ter controle"*

**Spec:** `reference/opcache-check.sh:19-33`. `reference/` staat in `.gitignore`; de normatieve kopie van de velden en
het formaat is daarom D-OC-08 en §4.

**Antwoorden gebruiker (normatief):**
- U1 — Scope: (a) een module, standaard uit, met een eigen tab die de spec-waarden plus een oordeel per check toont;
  (b) de alleen-lezen ability `pdk-theme-options/opcache-get-status` (`manage_options`), alleen geregistreerd als deze
  module én `agent_abilities` aan staan. **Niet:** dashboard-widget, reset-knop (`opcache_reset()`).
- U2 — Controle: de build gaat naar de testsite woocommerce.pdk-test.nl (`ssh -p 22 woocomme1@51.91.153.41`, WP in
  `/var/www/739187d8-7a29-42ba-89d1-aaaf31e1b2bc/public_html`, nu PDK 2.6.0 in `wp-content/mu-plugins/pdk-theme-options`,
  PHP 8.5.13, wp-cli). De tab-cijfers worden vergeleken met de temp-PHP-bestandsmethode van het script.
- U3 — Drempels. **Rood:** `cache_full`, `oom_restarts > 0`, `num_cached_keys ≥ 95%` van `max_cached_keys`.
  **Oranje:** `current_wasted_percentage ≥ 5`, hit rate `< 95%`, vrij geheugen `< 10%` van
  `opcache.memory_consumption`, interned strings `≥ 90%` van de buffer, `hash_restarts > 0`. Anders **groen**.
- U4 (2026-12-08, sluit OQ-OC-01) — Op de testsite mag `agent_abilities` tijdelijk aan, met een tijdelijk application
  password. Daarna gaat `agent_abilities` weer uit en wordt het password verwijderd.

**Geverifieerd op de testsite** (coördinator, `php -r` via ssh, 2026-12-08): CLI `ini_get('opcache.enable')` = `"1"`,
`ini_get('opcache.enable_cli')` = `"0"`, `opcache_get_status(false)` = `false` zonder warning,
`extension_loaded('Zend OPcache')` = true, `extension_loaded('opcache')` = false. WordPress = 7.1.5.

---

## 1. Besluiten

| ID | Besluit | Source |
|----|---------|--------|
| D-OC-01 | **Naamgeving.** Slug `opcache`, klasse `PDK_OPcache` in `modules/opcache/class-pdk-opcache.php`, label "OPcache-controle" (module en tab), `tab=opcache`. | U1, verzoek; `class-pdk-plugin.php:17-34` |
| D-OC-02 | **Tab zonder formulier.** In `MODULE_TABS`, `$standalone_tabs` (geen wrapper-form, geen Opslaan-knop), `get_tabs()` en een `case` in `render_tab_content()`. Module uit → deeplink valt terug op `modules` (`class-pdk-admin.php:734-736`). | U1; `class-pdk-admin.php:26-39`, `:739-740`, `:790`, `:839` |
| D-OC-03 | **Direct meten.** `opcache_get_status(false)` en `opcache_get_configuration()['directives']` in de request zelf. Geen temp-bestand, loopback, cache of transient. `opcache_get_status(true)` wordt nooit aangeroepen. | opdracht; spec `:19-20` |
| D-OC-04 | **Testbaar zonder echte OPcache.** Eén dunne verzamellaag doet de PHP-calls: de statusbron wordt met `@` aangeroepen, en elke waarde wordt **op één plek** gecast naar int, float of bool. Daarna berekent een pure functie toestand, waarden en oordelen uit geïnjecteerde invoer (extensie geladen, `PHP_SAPI`, de enable-directive, functie aanroepbaar, status, configuratie, load). | opdracht; review M2, M5 |
| D-OC-05 | **Toestanden**, in deze volgorde: (1) `extension_missing` — `! extension_loaded( 'Zend OPcache' )`; (2) `disabled` — `! ini_get( PHP_SAPI === 'cli' ? 'opcache.enable_cli' : 'opcache.enable' )`; (3) `unavailable` — een van beide functies is niet aanroepbaar (`disable_functions`), status of configuratie is geen array (bv. `opcache.restrict_api`), of de status mist `memory_usage` of `opcache_statistics` (bv. `opcache.file_cache_only`); (4) `ok`. | opdracht; testsite-feiten hierboven; review B2, M1, m1 |
| D-OC-06 | **Oordelen.** Acht checks (§3), elk `green`, `orange`, `red` of `unknown`. `unknown` komt alleen voor bij `interned_strings` als het blok ontbreekt (`opcache.interned_strings_buffer=0`). Eén generieke guard: een noemer ≤ 0 geeft `unknown`, nooit een deling door nul. Zonder oordeel (informatief): `num_cached_scripts`, hits/misses, `manual_restarts`, `start_time`, `revalidate_freq`, load. | U3; review M1 |
| D-OC-07 | **Load** via `sys_getloadavg()`, na `function_exists`. Geeft het `false` of bestaat de functie niet, dan is de load `null` en toont de tab "niet beschikbaar". De load staat er in elke toestand. | spec `:33`; review M7 |
| D-OC-08 | **Velden en weergave (normatieve kopie van de spec).** `cache_full` "ja (te klein)" / "nee"; geheugen used / free als `round( b / 1048576 ) . ' MB'`, wasted als `round( $w, 2 ) . '%'`, setting `opcache.memory_consumption` in MB; interned strings used / buffer in MB; `num_cached_scripts`, `num_cached_keys` van `max_cached_keys`; hit rate `sprintf( '%.2f%%' )` met hits en misses; restarts oom / hash / manual; "actief sinds" `wp_date( 'Y-m-d H:i', start_time )`; `revalidate_freq` als `<n>s`; load 1/5/15 min. **Tabelkolommen (wijziging gebruiker 2026-12-08: kolommen Ingesteld/Huidig/Oordeel):** Controle | Ingesteld (directive zonder `opcache.`-prefix met de waarde: `memory_consumption 128 MB`, `interned_strings_buffer 8 MB`, `max_accelerated_files 10000`, `max_wasted_percentage 5%` (fractie × 100), Revalidate `validate_timestamps aan, freq 2s`) | Huidig | Oordeel. Acht check-rijen (`data-check`) met precies één oordeel; de informatieve rijen (Revalidate, scripts, handmatige restarts, actief sinds) hebben geen `data-check` en tonen "–" waar iets niet van toepassing is. De drempels blijven ongewijzigd (wasted vast 5%, niet de ini-waarde). Elk oordeel staat er als tekst bij ("Goed", "Let op", "Probleem", "Onbekend"), niet alleen als kleur. | spec `:22-30`, `:33`; review m7, m9 |
| D-OC-09 | **Ability.** Geregistreerd als `class_exists( 'PDK_OPcache' )` (zoals `:119`); met `agent_abilities` uit laadt die klasse niet eens (`class-pdk-plugin.php:90-100`). Category `pdk-theme-options`, `show_in_rest`, `mcp.public`, annotaties readonly true / destructive false / idempotent true, permissie `manage_options`, input een leeg object met `additionalProperties: false` en `default: []` (`:153-161`). De execute-callback checkt zelf ook `current_user_can( 'manage_options' )`, omdat een MCP-plugin de `permission_callback` kan vervangen (`docs/modules/agent-abilities.md:83-84`). | U1; review m8 |
| D-OC-10 | **`sapi` in de uitvoer** (`PHP_SAPI`), zodat een agent ziet of hij via WP-CLI meet. | opdracht (CLI ≠ web-request); R-OC-01 |
| D-OC-11 | **Hit rate na een herstart:** U3 geldt letterlijk, dus `< 95` is oranje, ook bij weinig verkeer. Staat in het moduledoc. | U3 |
| D-OC-12 | **Advies (wens gebruiker 2026-12-08).** `PDK_OPcache::advise( array $opcache )`, aangeroepen uit `collect()`, alleen bij `ok`; nooit lager dan de huidige waarde. Vier items in vaste volgorde. (1) `interned_strings_buffer` (MB): `10*used >= 9*buffer` (de oranje check) -> `min( 64, max( 16, 2*huidig ) )`, anders ongewijzigd; extra MB = advies - huidig. (2) `memory_consumption` (MB): need = used + wasted (`wasted_percentage`/100 × consumption) + extra interned MB in bytes; kleinste stap uit [128, 192, 256, 384, 512, 768, 1024] met `10*need <= 6*stap_bytes`; bij `cache_full` of `oom_restarts > 0` minstens 2× huidig; boven 60% van 1024 MB -> 1024 en de reden zegt dat. (3) `max_accelerated_files`: PHP rondt op naar het volgende priemgetal uit [223, 463, 983, 1979, 3907, 7963, 16229, 32531, 65407, 130987, 262237, 524521, 1048793] (10000 -> 16229, 60000 -> 65407); kleinste stap uit [10000, 20000, 30000, 60000, 100000] waarvan het priemgetal ≥ 2 × `num_cached_keys`; voldoet de huidige al, dan blijft die; haalt zelfs 100000 het niet, dan 100000 plus reden. (4) `revalidate_freq`: `validate_timestamps` aan en huidig < 60 -> 60, anders ongewijzigd. De vorm staat in §4. De vaste `note` zegt: waarden zonder eenheid (MB); de eerste drie zijn PHP_INI_SYSTEM (alleen via de php.ini editor in Enhance of de server-php.ini, niet `.user.ini`, herstart nodig), `revalidate_freq` is PHP_INI_ALL (ook `.user.ini`). Tab: onder de tabel een sectie "Advies" (tabel Instelling / Nu / Advies / Waarom, een tabel Directive / Settings met alleen de gewijzigde `opcache.*`-regels, één-op-één in te voeren in de php.ini editor van Enhance via "Add directive" (wens gebruiker 2026-12-08), de note); zonder wijzigingen één regel "De huidige instellingen zijn goed; geen wijziging nodig." | wens gebruiker; `ini_get_all( 'zend opcache' )` access-waarden op de testsite |

## 2. Bestanden

| Bestand | Wijziging |
|---------|-----------|
| `modules/opcache/class-pdk-opcache.php` | NIEUW: verzamellaag, pure evaluatie, `render_inline()` |
| `includes/class-pdk-plugin.php:17-34` | `'opcache'` in `$module_map` |
| `includes/class-pdk-settings.php` | default `'opcache' => [ 'enabled' => false ]` (`:109-283`), label (`:290-311`), omschrijving (`:314-335`); de omschrijving van `agent_abilities` (`:329`) noemt de OPcache-ability |
| `includes/class-pdk-admin.php` | D-OC-02 |
| `modules/agent-abilities/class-pdk-agent-abilities.php` | D-OC-09 en de callback |
| `pdk-theme-options-plugin.php:6`, `:24`, `CHANGELOG.md` | 2.15.0 |
| `README.md` | nieuwe rij in de module-index (`:58-81`); de rij van AI-agent toegang (`:76`) noemt de OPcache-ability |
| `docs/modules/opcache.md` (nieuw), `docs/modules/agent-abilities.md` | documentatie |
| `tests/test-opcache.php` (nieuw), `tests/test-agent-abilities.php` (stub `:186`) | H-checks |
| `tests/test-seo-health-check.php:196-203`, `:469-473` | **B1.** Pint nu 2.14.0 en "de eerste CHANGELOG-kop"; breekt bij 2.15.0. Herschrijven zoals `tests/test-css-framework-slice2.php:694-705`: header == define, `version_compare( $hv, '2.14.0', '>=' )`, de sectie `## [2.14.0] — \d{4}-\d{2}-\d{2}` bestaat ergens, en de inhoud-asserts draaien op díe sectie |

Geen uninstall-wijziging (de instelling staat in `pdk_theme_options`), geen wijziging aan `pdk-mu-installer/`.

## 3. Checks (normatief, U3; integer-vergelijkingen)

| Check-ID | Rood als | Oranje als |
|----------|----------|------------|
| `cache_full` | `cache_full` | — |
| `oom_restarts` | `oom_restarts > 0` | — |
| `cached_keys` | `100 * num_cached_keys >= 95 * max_cached_keys` | — |
| `wasted` | — | `current_wasted_percentage >= 5` |
| `hit_rate` | — | `opcache_hit_rate < 95` |
| `free_memory` | — | `10 * free_memory < settings.memory_consumption` (bytes) |
| `interned_strings` | — | `10 * used_memory >= 9 * buffer_size`; blok ontbreekt → `unknown` |
| `hash_restarts` | — | `hash_restarts > 0` |

Anders `green`.

## 4. Uitvoer van de ability (normatief)

```
{
  "state":   "ok" | "extension_missing" | "disabled" | "unavailable",
  "message": null | "<NL-melding, gelijk aan de tab>",
  "sapi":    "<PHP_SAPI>",
  "opcache": null | {
    "cache_full": bool,
    "memory": { "used": int, "free": int, "wasted_percentage": float, },
    "interned_strings": null | { "used": int, "buffer_size": int },
    "scripts": { "num_cached_scripts": int, "num_cached_keys": int, "max_cached_keys": int },
    "hit_rate": float, "hits": int, "misses": int,
    "restarts": { "oom": int, "hash": int, "manual": int },
    "start_time": int,
    "settings": {   // opcache_get_configuration()['directives'], op één plek gecast (wijziging gebruiker 2026-12-08)
      "memory_consumption": int,        // bytes
      "interned_strings_buffer": int,   // MB, zoals gerapporteerd
      "max_accelerated_files": int,
      "max_wasted_percentage": float,   // fractie, zoals gerapporteerd (0.05 = 5%)
      "validate_timestamps": bool,
      "revalidate_freq": int            // seconden
    }
  },
  "load":   null | [ float, float, float ],
  "checks": {} | { "<8 check-ID's uit §3>": "green" | "orange" | "red" | "unknown" },
  "advice": null | {   // D-OC-12; null bij state != ok
    "items": [ { "setting": "<directive zonder opcache.>", "current": int, "recommended": int, "change": bool, "reason": "<NL>" } ],  // 4 items; MB voor memory_consumption en interned_strings_buffer
    "ini":   "<alleen de gewijzigde regels, bv. opcache.memory_consumption=192, gescheiden door 
; leeg bij geen wijziging>",
    "note":  "<vaste NL-tekst over PHP_INI_SYSTEM vs PHP_INI_ALL>"
  }
}
```

Bytes ruw, `start_time` als Unix-timestamp. Bij `state ≠ ok`: `opcache` = `null`, `checks` = `{}`, `advice` = `null`.

**Meldingen** (tab en `message`):
- `extension_missing` — "De OPcache-extensie is niet geladen op deze server."
- `disabled` — "OPcache staat uit (`<directive>` = 0)." met `<directive>` = `opcache.enable_cli` onder CLI, anders
  `opcache.enable`.
- `unavailable` — "De OPcache-status is niet volledig op te vragen (disable_functions, opcache.restrict_api of
  opcache.file_cache_only)."

## 5. Rollen en use cases

ROLE-001 WordPress-beheerder (human, `manage_options`, `class-pdk-admin.php:163`, `:726`). ROLE-002 AI-agent via MCP
(system, logt in als beheerder). Eén menselijke rol: geen `docs/use-cases.md`, geen permissiematrix.

- **UC-OC-01 | ROLE-001 | OPcache-gezondheid controleren.** Opent de tab, ziet de waarden met oordeel. Varianten:
  module uit → Modules-tab; geen of afgeschermde OPcache → melding; geen load → "niet beschikbaar"; geen
  `manage_options` → geen uitvoer. Covers: AC-OC-002, AC-OC-003, AC-OC-004, AC-OC-005, AC-OC-006, AC-OC-008.
- **UC-OC-02 | ROLE-002 | Status opvragen via MCP.** Krijgt het §4-object; via WP-CLI met `sapi = cli`; zonder rechten
  `WP_Error` / 403. Covers: AC-OC-011.
- Vrijgesteld (infra, invariant, release, verificatie): AC-OC-001, -007, -009, -010, -012, -013.

---

## 6. Acceptatiecriteria

**Verificatie.**
- **H** — `php tests/run.php`.
- **L** — dev.local, met de admin-bootstrap uit `docs/seo-health-check-brief.md:239-253`. Een module aan- of uitzetten
  is altijd een **aparte** `wpl eval` vóór de run, want modules laden één keer in `load_modules()`
  (`class-pdk-plugin.php:90-100`).
- **T** — de testsite (U2, U4).
- **Errorhandler-regel (H en L):** de test-errorhandler telt alleen meldingen waarvoor `error_reporting() & $errno` waar
  is. Telt hij er één, dan faalt de check.

### FR-OC-001 — Module en tab (Must) — Source: U1, D-OC-01, D-OC-02
- **AC-OC-001** (H): `get_defaults()['opcache']['enabled'] === false`; label "OPcache-controle" en omschrijving
  bestaan; `$module_map['opcache']` wijst naar een bestaand bestand; `opcache` staat in `MODULE_TABS`,
  `$standalone_tabs` en `get_tabs()`.
- **AC-OC-002** (L): **module uit:** `class_exists('PDK_OPcache', false)` is false en `tab=opcache` rendert de
  Modules-tab. **Module aan** (aparte `wpl eval`): "OPcache-controle" is de actieve tab, de HTML bevat geen
  `class="pdk-settings-form"` en geen `id="submit"`, en toont óf waarden met oordelen óf een melding uit §4. De
  errorhandler telt niets.

### FR-OC-002 — Toegang tot de tab (Must) — Source: U1; `class-pdk-admin.php:726-728`
- **AC-OC-003** (L): maak een tijdelijke gebruiker met de rol editor. Module aan, als die editor geeft
  `render_settings_page()` met `tab=opcache` een lege uitvoer. De gebruiker blijft bestaan voor AC-OC-011 en wordt
  daarna opgeruimd.

### FR-OC-003 — Waarden volgens de spec (Must) — Source: spec `:19-33`, D-OC-03, D-OC-07, D-OC-08
- **AC-OC-004** (H): met een geïnjecteerde fixture (in de test) bevat de verzamelde data elke sleutel uit §4 met exact de
  fixture-waarden, en toont de tab elk veld uit D-OC-08 in dat formaat, bv. `used_memory = 73400320` → `70 MB`,
  `current_wasted_percentage = 3.14159` → `3.14%`, `opcache_hit_rate = 99.456` → `99.46%`, `revalidate_freq = 2` →
  `2s`, "actief sinds" = `wp_date('Y-m-d H:i', start_time)`. Statische check: `opcache_get_status(` komt in de
  modulemap alleen voor met `false`.
- **AC-OC-005** (H): load. Geïnjecteerd `[0.52, 0.48, 0.40]` → drie floats in de uitvoer en de tab. Geïnjecteerd
  `false` → `load = null` en "niet beschikbaar". De errorhandler telt niets.

### FR-OC-004 — Oordeel per check (Must) — Source: U3, D-OC-06, §3
- **AC-OC-006** (H): elke rij is één geval; de rest komt uit een volledig groene fixture. De tab toont het juiste label.

  | Check | Groen | Grens → oordeel |
  |-------|-------|-----------------|
  | `cache_full` | `false` | `true` → red |
  | `oom_restarts` | 0 | 1 → red |
  | `cached_keys` | 94/100; 15417/16229 | 95/100 → red; 15418/16229 → red |
  | `wasted` | 4.99 | 5.0 → orange |
  | `hit_rate` | 95.0 | 94.99 → orange |
  | `free_memory` (consumption 134217728) | 13421773 | 13421772 → orange |
  | `interned_strings` (buffer 8388608) | 7549747 | 7549748 → orange |
  | `hash_restarts` | 0 | 1 → orange |
- **AC-OC-007** (H): status zonder `interned_strings_usage` → `opcache.interned_strings` = `null`, check
  `interned_strings` = `unknown`, de andere zeven checks kloppen, de errorhandler telt niets.

### FR-OC-005 — Nette toestanden (Must) — Source: opdracht, D-OC-05
- **AC-OC-008** (H): geïnjecteerde invoer → `state`:

  | Invoer | `state` |
  |--------|---------|
  | (a) extensie niet geladen | `extension_missing` |
  | (b) SAPI `fpm-fcgi`, `opcache.enable` = `"0"` | `disabled`, melding noemt `opcache.enable` |
  | (b2) SAPI `cli`, `opcache.enable` = `"1"`, `opcache.enable_cli` = `"0"` (testsite) | `disabled`, melding noemt `opcache.enable_cli` |
  | (c) een statusbron die een PHP-warning geeft en `false` teruggeeft | `unavailable` |
  | (d) status-array zonder `memory_usage` | `unavailable` |

  In elk geval: de tab toont de melding uit §4, geen waarden en geen oordelen, wel de load. De warning uit (c) staat
  niet in de gerenderde uitvoer, en de errorhandler (regel hierboven) telt niets; er is geen fatal.

### FR-OC-006 — Escaping en types (Must) — Source: opdracht; D-OC-04, NFR-OC-02
- **AC-OC-009** (H): een fixture waarin elk veld, ook de directives, de string `<script>x</script>"'` bevat, geeft geen
  `TypeError` en een tab zonder `<script`.

### FR-OC-007 — MCP-ability (Must) — Source: U1, D-OC-09, D-OC-10, §4
- **AC-OC-010** (H, `tests/test-agent-abilities.php`): met de klasse `PDK_OPcache` precies één naam
  `pdk-theme-options/opcache-get-status` met de meta en het input-schema uit D-OC-09; de permission callback geeft
  true met en false zonder `manage_options`; de execute-callback geeft zonder `manage_options` een `WP_Error`. Zonder de
  klasse ontbreekt de naam.
- **AC-OC-011** (H + L):
  - **H:** met de fixture van AC-OC-004 heeft de uitvoer precies de sleutels en typen uit §4, met acht checks; bij elke
    toestand uit AC-OC-008 is `opcache` `null`, `checks` `{}` en `message` gelijk aan de melding.
  - **L, user 1, beide modules aan:** `execute()` geeft een geldig §4-object met `sapi = cli` en
    `state ∈ { disabled, ok }`, nooit `unavailable`.
  - **L, de editor uit AC-OC-003:** `execute()` geeft een `WP_Error`; `rest_do_request()` op
    `GET /wp-abilities/v1/abilities/pdk-theme-options/opcache-get-status/run` geeft 403 (route en methode:
    `docs/modules/agent-abilities.md:89-90`, `tests/live/seohc-abilities.php:602-622`). Ruim de editor daarna op.
  - **L:** de ability is `null` met `opcache` uit, en ook met alleen `agent_abilities` uit (elke toggle een aparte
    `wpl eval`).

### FR-OC-008 — Release en documentatie (Must) — Source: `CLAUDE.md`
- **AC-OC-012** (H, `tests/test-opcache.php`), bestand tegen volgende releases:
  - header `Version:` == `PDK_PLUGIN_VERSION`, en `version_compare( $v, '2.15.0', '>=' )`;
  - `CHANGELOG.md` heeft ergens een sectie `## [2.15.0] — \d{4}-\d{2}-\d{2}`, en die sectie noemt "OPcache-controle" en
    `opcache-get-status`;
  - `README.md` heeft de rij `[**OPcache-controle**](docs/modules/opcache.md)` en `docs/modules/opcache.md` bestaat
    en noemt `enable_cli`;
  - `php tests/run.php` eindigt met "0 mislukt", dus ook met de herschreven `tests/test-seo-health-check.php` (§2, B1).

### FR-OC-009 — Vergelijking op de testsite (Must) — Source: U2, U4
- **AC-OC-013** (T):
  - **Geheimen:** cookies en het application password staan alleen in een tijdelijk bestand met mode 0600 buiten
    `public_html`, worden na afloop verwijderd, en komen nooit in de evidence, `docs/progress.md` of de shell-history.
  - **Voorbereiding:** kopieer de 2.6.0-map naar `~/pdk-theme-options-2.6.0-backup` (buiten `public_html`), zet de
    2.15.0-build in `wp-content/mu-plugins/pdk-theme-options`, zet `opcache` aan via `wp eval`. `wp core version` gaat
    alleen in de evidence.
  - **Authenticatie T:** in één `wp eval` maakt een beheerder een sessie van 10 minuten
    (`WP_Session_Tokens::get_instance( $id )->create( time() + 600 )`) en daarmee, met hetzelfde token, de auth-cookie
    (`wp_generate_auth_cookie`, scheme `secure_auth` bij https, anders `auth`) en de `logged_in`-cookie. curl gebruikt
    die cookies. Na afloop wordt het token vernietigd (`->destroy( $token )`).
  - **Meting, in deze volgorde:**
    1. **R1** — referentiemeting volgens `reference/opcache-check.sh:12-17`, `:32` (temp-bestand in `public_html`,
       willekeurige sleutel, `trap rm`), dat daarnaast `opcache_get_status(false)` en de `directives` als JSON print.
    2. **T** — de tab-HTML (`tab=opcache`) via curl met de cookies.
    3. **A** — zet `agent_abilities` aan (`wp eval`), maak een tijdelijk application password, en roep
       `GET /wp-abilities/v1/abilities/pdk-theme-options/opcache-get-status/run` aan met Basic auth.
    4. **R2** — dezelfde referentiemeting als R1.
  - **Exact gelijk** in R1, R2, T en A: `cache_full`, `memory_consumption`, `buffer_size`, `max_cached_keys`, de oom-,
    hash- en manual restarts, `revalidate_freq`, en `start_time` (in T: "actief sinds" =
    `wp_date('Y-m-d H:i', start_time van R1)`, berekend met `wp eval`). In T in MB, in A ruw. Verschillen R1 en R2
    hierin, dan was er een herstart: meting ongeldig, herhalen (hoogstens 3 keer).
  - **Drift in T** binnen R1–R2 (= min..max van R1 en R2): hits, misses, `num_cached_scripts`, `num_cached_keys`;
    used, free en interned used binnen R1–R2 ±1 MB; wasted % en hit rate binnen R1–R2 ±0,5 procentpunt.
  - **Verder:** T en A hebben `state = ok`, A heeft `sapi ≠ cli`, elk oordeel in T klopt met §3 op de eigen cijfers
    van T, de load is numeriek of "niet beschikbaar".
  - **Eindtoestand:** de site draait 2.15.0 met `opcache` **aan** en `agent_abilities` **uit**; het tijdelijke
    application password is verwijderd; het sessietoken is vernietigd; `ls public_html/oc-*.php` geeft niets.
  - **Evidence:** R1, T (relevante HTML), A, R2, de WP-versie en de vergelijking, zonder geheimen.

---

## 7. Niet-functioneel

- **NFR-OC-01** — Alleen lezen: geen `opcache_reset()` of `opcache_invalidate()`, geen optie, transient of bestand
  behalve de aan/uit-instelling.
- **NFR-OC-02** — Alle uitvoer geëscaped (`esc_html`, `esc_attr`) na de casts van D-OC-04. Tab en ability vereisen
  `manage_options`.
- **NFR-OC-03** — Een oordeel is nooit alleen een kleur (WCAG 2.1 AA, 1.4.1).
- **NFR-OC-04** — Platte PHP, geen composer of build. Nieuwe teksten Nederlands, textdomain `pdk-theme-options`.

## 8. Open vragen

Geen. OQ-OC-01 (tijdelijk `agent_abilities` en een application password op de testsite) is beantwoord met **ja** (U4).

## 9. Scope-alternatieven

- A — alleen de ability: afgewezen (U1).
- **B — tab plus alleen-lezen ability, direct gemeten: gekozen** (U1, D-OC-03). Kost: geen historie of alerts.
- C — B plus widget en reset-knop: afgewezen (U1); een reset raakt de performance van productie.
- D — meten via temp-bestand of loopback zoals het script: afgewezen; de request meet zijn eigen omgeving al, het
  script blijft alleen de referentie (AC-OC-013).

## 10. Negatieve scenario's

Extensie ontbreekt, OPcache uit (ook `enable_cli` onder WP-CLI), functie uitgeschakeld, `restrict_api` of
`file_cache_only` → een melding, geen fatal (AC-OC-008). Geen interned-strings-blok → `unknown` (AC-OC-007). Geen load
→ "niet beschikbaar" (AC-OC-005). Niet-beheerder → lege tab, `WP_Error` of 403 (AC-OC-003, AC-OC-011). Module of
`agent_abilities` uit → geen ability (AC-OC-010, AC-OC-011). Herstart tijdens de meting → herhalen (AC-OC-013).

## 11. Restrisico's

| ID | Risico | Mitigatie / acceptatie |
|----|--------|------------------------|
| R-OC-01 | Een MCP-transport over STDIO (WP-CLI) meet de CLI-OPcache; op de testsite staat die uit (`enable_cli` = 0). | `sapi` plus `disabled` met de juiste directive (D-OC-05, D-OC-10) en het moduledoc. Geaccepteerd. |
| R-OC-02 | Met meerdere FPM-masters of -pools ziet de tab alleen de pool die wp-admin bedient. | Gedocumenteerd. Geaccepteerd. |
| R-OC-03 | De testsite springt van 2.6.0 naar 2.15.0 en krijgt ook alle wijzigingen uit 2.7–2.14. | Backup `~/pdk-theme-options-2.6.0-backup`. Geaccepteerd door U2. |
| R-OC-04 | Hit rate oranje vlak na een herstart. | D-OC-11; gedocumenteerd. Geaccepteerd. |
| R-OC-05 | Een echte `restrict_api`-warning is lokaal niet na te bootsen (`PHP_INI_SYSTEM`). | Geïnjecteerde warning-bron (AC-OC-008 c) plus `@` in de verzamellaag. Geaccepteerd. |
| R-OC-06 | Tijdens het venster van stap A stelt `agent_abilities` op de testsite ook `read-custom-code`, `write-custom-code` en `get-site-info` open. | Venster zo kort mogelijk, alleen het tijdelijke password, daarna module uit en password weg (U4). Geaccepteerd. |
| R-OC-07 | Drempels zitten vast in de code. | U3 legt ze vast. Een filter kan later. |

## 12. Won't Have

Dashboard-widget, `opcache_reset()`, `opcache_invalidate()` of andere schrijfacties (U1); de scriptlijst
(`opcache_get_status(true)`), JIT-, preload- en file-cache-statistieken; historie, grafieken, alerts, auto-refresh of
een totaaloordeel; instelbare drempels; een WP-CLI-commando; wijzigingen aan `pdk-mu-installer/`.

## 13. Gereed wanneer

- `php tests/run.php` geeft "0 mislukt" (AC-OC-001, AC-OC-004 t/m AC-OC-010, AC-OC-011 H, AC-OC-012, en de
  herschreven SEO-test).
- Op dev.local zijn AC-OC-002, AC-OC-003 en AC-OC-011 (L) afgevinkt; Oxygen 6.2-rc.1 blijft actief.
- Op de testsite is AC-OC-013 afgevinkt tegen de **echte** PHP-omgeving van de site, met de eindtoestand bereikt.
- **Externe afhankelijkheid:** de testsite. Lokale route: dev.local voor weergave en rechten; voor de
  web-request-vergelijking is er geen lokaal equivalent (U2).
