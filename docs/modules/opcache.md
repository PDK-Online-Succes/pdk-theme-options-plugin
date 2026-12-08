# OPcache-controle

Toont de live OPcache-status van de PHP-omgeving die de request afhandelt, met een oordeel per check. Alleen lezen: de module roept nooit `opcache_reset()`, `opcache_invalidate()` of `opcache_get_status( true )` aan en slaat niets op. Een alleen-lezen MCP-ability geeft dezelfde gegevens aan een AI-agent.

Normatief ontwerp: `docs/opcache-brief.md`.

## Aan- en uitzetten

| | |
|---|---|
| Modulesleutel | `opcache` (`includes/class-pdk-plugin.php`, `$module_map`) |
| Standaard | `enabled => false` (`includes/class-pdk-settings.php`, `get_defaults()`) |
| Eigen tab | Ja — "OPcache-controle", zonder formulier of Opslaan-knop (`includes/class-pdk-admin.php`, `MODULE_TABS`, `$standalone_tabs`, `render_tab_content()`) |
| Instellingen | Geen; alleen de aan/uit-schakelaar |
| Rechten | `manage_options` (de instellingenpagina zelf) |

## Wat de tab toont

Een tabel met de kolommen **Controle | Ingesteld | Huidig | Oordeel**: wat er is ingesteld (de directive zonder `opcache.`-prefix met de waarde, bv. `max_accelerated_files 10000`), wat de huidige waarde is, en het oordeel. De acht checks hebben een oordeel; informatieve rijen (Revalidate, gecachte scripts, handmatige restarts, "actief sinds") tonen "–" in de kolom Oordeel. Het oordeel van verspild geheugen gebruikt een vaste 5%, niet de ingestelde `max_wasted_percentage`.

De waarden komen rechtstreeks uit `opcache_get_status( false )` en `opcache_get_configuration()['directives']`, in de request zelf. Geen temp-bestand, loopback, cache of transient. Alle waarden gaan op één plek door een cast naar int, float of bool (`PDK_OPcache::collect()`).

Geheugen, interned strings en bytes worden getoond in MB (`round( bytes / 1048576 )`), verspild geheugen met twee decimalen, hit rate als `%.2f%%`, "actief sinds" als `wp_date( 'Y-m-d H:i' )`, de revalidate-instelling als `validate_timestamps aan, freq <n>s` en de load (1, 5 en 15 minuten) als `%.2f`, of "niet beschikbaar" als de server er geen levert. Elk oordeel staat als tekst bij (Goed, Let op, Probleem, Onbekend), niet alleen als kleur.

## Oordelen

| Check | Probleem (rood) | Let op (oranje) |
|---|---|---|
| `cache_full` | cache vol | — |
| `oom_restarts` | `> 0` | — |
| `cached_keys` | `num_cached_keys` ≥ 95% van `max_cached_keys` | — |
| `wasted` | — | `current_wasted_percentage` ≥ 5 |
| `hit_rate` | — | hit rate < 95% |
| `free_memory` | — | vrij geheugen < 10% van `opcache.memory_consumption` |
| `interned_strings` | — | gebruikt ≥ 90% van de buffer |
| `hash_restarts` | — | `> 0` |

Anders Goed. Een noemer ≤ 0, of een ontbrekend interned-strings-blok (`opcache.interned_strings_buffer=0`), geeft Onbekend. De verhoudingen (keys, vrij geheugen, interned strings) zijn integer-vergelijkingen; verspild en hit rate zijn float-drempels. Zonder oordeel (informatief): aantal scripts, hits en misses, handmatige restarts, "actief sinds", de revalidate-instelling en de load.

**Hit rate vlak na een herstart.** De drempel geldt letterlijk: een hit rate onder 95% is Let op, ook bij weinig verkeer na een herstart van PHP-FPM of een reset. Dat is geen fout; kijk later nog eens.

## Advies

Onder de tabel staat een sectie **Advies** (alleen bij `state` = `ok`): welke waarden `opcache.memory_consumption`, `opcache.interned_strings_buffer`, `opcache.max_accelerated_files` en `opcache.revalidate_freq` zouden moeten krijgen, met per regel de reden en een kopieerbaar `php.ini`-blok met alleen de gewijzigde regels. Het advies is nooit lager dan de huidige waarde. Zonder wijzigingen staat er "De huidige instellingen zijn goed; geen wijziging nodig."

- **Interned strings (MB):** is ≥ 90% van de buffer in gebruik, dan `min( 64, max( 16, 2 × huidig ) )`.
- **Geheugen (MB):** gebruikt + verspild + extra interned strings mag hooguit 60% van de cache zijn; kleinste stap uit 128, 192, 256, 384, 512, 768, 1024. Bij een volle cache of oom-restarts minstens 2× huidig. Past het niet binnen 1024 MB, dan 1024 en de reden zegt dat.
- **Max. scripts:** PHP rondt `max_accelerated_files` op naar het volgende priemgetal (10000 wordt 16229, 60000 wordt 65407). Kleinste stap uit 10000, 20000, 30000, 60000, 100000 waarvan dat priemgetal minstens 2 × het aantal gecachte keys is.
- **Revalidate:** staat `validate_timestamps` aan en is `revalidate_freq` lager dan 60, dan 60.

`memory_consumption`, `interned_strings_buffer` en `max_accelerated_files` zijn `PHP_INI_SYSTEM`: alleen via de php.ini editor in Enhance (website → php.ini editor → "Add directive", directive en waarde apart, waarden zonder eenheid) of de `php.ini` van de server, niet in `.user.ini`, en PHP moet daarna herstarten. De tab toont de gewijzigde directives daarom als tabel Directive / Settings, zoals Enhance ze vraagt. `revalidate_freq` is `PHP_INI_ALL` en mag ook in `.user.ini`. Logica: `PDK_OPcache::advise()`.

## Toestanden

Altijd in deze volgorde; bij elke toestand behalve `ok` toont de tab alleen de melding en de load.

| `state` | Wanneer | Melding |
|---|---|---|
| `extension_missing` | `extension_loaded( 'Zend OPcache' )` is false | De OPcache-extensie is niet geladen op deze server. |
| `disabled` | `opcache.enable` (web) of `opcache.enable_cli` (CLI) is uit | OPcache staat uit (`<directive>` = 0). |
| `unavailable` | een OPcache-functie staat in `disable_functions`, status of configuratie is geen array (`opcache.restrict_api`), of `memory_usage`/`opcache_statistics` ontbreekt (`opcache.file_cache_only`) | De OPcache-status is niet volledig op te vragen (disable_functions, opcache.restrict_api of opcache.file_cache_only). |
| `ok` | anders | — |

## CLI en `enable_cli`

Onder WP-CLI (`PHP_SAPI` = `cli`) meet de module de OPcache van het CLI-proces, niet die van PHP-FPM. Die staat op veel servers uit: `opcache.enable_cli = 0`. De module meldt dan `disabled` met `opcache.enable_cli` in de melding, ook als `opcache.enable` aan staat. De ability geeft daarom `sapi` mee, zodat een agent ziet waar hij meet. Een MCP-transport over STDIO (WP-CLI) meet dus de CLI-OPcache; gebruik voor de webomgeving de REST-route.

## MCP-ability

`pdk-theme-options/opcache-get-status`, zie `docs/modules/agent-abilities.md`. Uitvoer: `state`, `message`, `sapi`, `opcache` (ruwe bytes, `start_time` als Unix-timestamp, plus een blok `settings` met de ingestelde directives: `memory_consumption` in bytes, `interned_strings_buffer` in MB, `max_accelerated_files`, `max_wasted_percentage` als fractie, `validate_timestamps`, `revalidate_freq`), `load`, `checks` en `advice` (`{ items, ini, note }`, `null` bij `state` ≠ `ok`). Zonder de module OPcache-controle, of zonder AI-agent toegang, bestaat de ability niet.

## Grenzen

- Met meerdere PHP-FPM-masters of -pools ziet de tab alleen de pool die wp-admin bedient.
- De drempels zitten vast in de code.
- Geen historie, grafieken, alerts, reset-knop of scriptlijst.

## Zelftest

`php tests/test-opcache.php` (en via `php tests/run.php`).
