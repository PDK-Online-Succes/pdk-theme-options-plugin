# Spam-monitor

Zoekt naar sporen van een gehackte of vervuilde WordPress-site: verborgen of geïnjecteerde spamlinks, application passwords, verdachte beheerderssessies, wijzigingen in de beheerders en onbekende pluginmappen. **Alleen detectie en melding**: de module verwijdert, wijzigt en blokkeert niets. Een alleen-lezen MCP-ability geeft de laatste scan aan een AI-agent.

Normatief ontwerp: `docs/spam-monitor-brief.md`. De module vervangt de losse plugin PDK Spam Monitor 1.0.0; er is geen overstaplogica (deactiveer en verwijder de losse plugin, dan neemt de module het over).

## Aan- en uitzetten

| | |
|---|---|
| Modulesleutel | `spam_monitor` (`includes/class-pdk-plugin.php`, `$module_map`) |
| Standaard | `enabled => false`, `email => ''`, `trusted_ips => []` (`includes/class-pdk-settings.php`, `get_defaults()`) |
| Eigen tab | Ja — "Spam-monitor", met twee losse formulieren (geen wrapper-form) |
| Rechten | `manage_options` |
| Opties (autoload uit) | `pdk_sm_admins`, `pdk_sm_last_hash`, `pdk_sm_last_scan` = `{ time, findings }` |
| Cron | `pdk_sm_daily`, dagelijks, de eerste run 5 minuten na het aanzetten |

Met de module aan plant `init` het event als het ontbreekt. Staat de module uit, dan meldt `load_modules()` de cron af zonder het modulebestand te laden; deactiveren van PDK meldt hem altijd af. Uitzetten laat de opties staan: na weer aanzetten meldt de eerste scan beheerderswijzigingen uit de tussentijd.

**Zet de module uit vóór je PDK verwijdert via de installer.** Als MU-plugin vuren deactivatie en uninstall niet, dus "Verwijderen" in de installer laat het cron-event en de `pdk_sm_*`-opties staan; het event vuurt dan in het niets. Uninstall via Plugins → Verwijderen ruimt beide wel op.

## Wat de scan zoekt

Elke scan loopt de zeven gebieden af en geeft een lijst platte regels. Tijden in de bevindingen staan in UTC; alleen "Scan van …" in de tab staat in de tijdzone van de site.

| # | Gebied | Bevinding |
|---|---|---|
| 1 | Posts, pagina's en templates (niet revisies of menu-items), in batches van 200 | `Post {ID} ({type}, {status}) "{titel}": {hit}` |
| 2 | Widgets (`widget_*`-opties) | `Widget {optie}: {hit}` |
| 3 | Posts met slug `seo-super-tool-probe-*`, in elke status | `Probe-post gevonden: ID {ID}` |
| 4 | Application passwords: alleen naam, aanmaaktijd, laatst gebruikt en IP; **nooit het wachtwoord** | `Application password "{naam}" bij user {id} (aangemaakt …, laatst gebruikt … vanaf …)` |
| 5 | Sessies van beheerders met een verdachte user-agent, of vanaf een IP buiten de vertrouwde lijst | `Sessie {login}: IP …, ingelogd …, UA …` |
| 6 | Lijst met beheerders (login en e-mail) tegenover de vorige scan; de eerste run is de baseline | `Beheerders gewijzigd. Was: … \| Nu: …` |
| 7 | Mappen in `wp-content/plugins` die bij geen plugin horen (zoals een lege map na een mislukte upload) | `Onbekende pluginmap: {naam}` |

De hits in post- en widgetinhoud (`{hit}`):

- `sst-link-marker: …`: de `sst-link-xxxxxxxx`-markers van de aanval van 2026-12.
- `verborgen link: {url} ({anker})`: een externe link in een element dat verborgen is (`display:none`, `visibility:hidden`, `opacity:0`, `font-size:0`, buiten beeld geplaatst, `text-indent` ver negatief).
- `gokterm in link: {url} ({anker})`: een externe link waarvan URL of anker een gokterm bevat (casino, bet, free spins, cruks, poker, enzovoort).
- `probe-link: …`: een link naar een `*.local`-host.

Een link is extern als de host niet de site-host (zonder `www.`) of een subdomein ervan is. De regexen en drempels zitten vast in `PDK_Spam_Detect`.

**Voorfilter.** De posts-query selecteert alleen posts waarvan `post_content` `sst-link-`, `.local` of `href` bevat (hoofdletterongevoelig). Dat is sluitend voor de regels hierboven, maar `%href%` laat bijna elke post met een link door.

### Niet gescand

- **Builder-postmeta**, zoals Oxygen 6 `_oxygen_data`. Alleen `post_content` en widgets worden gescand; spam die een builder buiten `post_content` bewaart, ziet de module niet.
- Revisies (daar blijft oude spam in staan), thema-bestanden, de uploads-map en de database buiten de gebieden hierboven.

## Meldingen

**Dagelijkse mail** (alleen met de module aan), in platte tekst, onderwerp `[PDK Spam Monitor] Verdachte zaken op {site}`. De mail gaat alleen uit als er bevindingen zijn en de hash afwijkt van die van de vorige run; de hash wordt altijd opgeslagen. De hash telt `last_used` en `last_ip` van application passwords niet mee: een password dat gewoon gebruikt wordt, geeft geen nieuwe mail. De bevinding zelf toont ze wel.

**Directe mail**, alleen met de module aan, bij:

- een nieuw application password (`Application password "{naam}" aangemaakt voor user {id}`), met site, gebruiker, IP, user-agent en tijd. De hook krijgt precies twee argumenten, dus het platte wachtwoord komt de module nooit binnen;
- een geïnstalleerde plugin (`Plugin geïnstalleerd`). Updates en themes tellen niet.

"Nu scannen" en `wp pdk-scan` mailen nooit en raken de hash niet. De module zet zelf geen content-type: een mailplugin met een globaal HTML-content-type kan de links in de mail klikbaar maken.

### Mailruis

- Een **verdwenen** bevinding (een weggehaald password, een opgeruimde post) verandert de hash en geeft dus ook een mail.
- Met **vertrouwde IP's** is elke beheerderssessie vanaf een ander IP een bevinding.
- Met de module AI-agent toegang aan is er altijd minstens één bevinding (het application password van de agent), dus de eerste cron-run na het aanzetten mailt altijd. Daarna alleen bij een wijziging.
- Een handmatige scan verbruikt de melding "Beheerders gewijzigd" vóór de cron-mail: de scan werkt `pdk_sm_admins` bij.
- Een mislukte mail wordt niet herhaald, en de cron hangt af van verkeer of een systeem-cron.

## De tab

1. **Laatste scan**: tijd, aantal en de bevindingen als lijst (`ul.pdk-sm-findings`). Alles wordt geëscaped en nooit als link getoond: de tekst komt van een aanvaller. Zonder scan staat er "Nog geen scan uitgevoerd.", zonder bevindingen "Niets verdachts gevonden."
2. **Nu scannen**: scant direct (maximaal 300 seconden) en slaat de scan op. Op een grote site kan dat lang duren; gebruik dan `wp pdk-scan`.
3. **Instellingen**: meldadres en vertrouwde IP's.

### Instellingen en constanten

| Instelling | Constante in `wp-config.php` | Werking |
|---|---|---|
| Meldadres | `PDK_SM_EMAIL` | De constante gaat voor; anders het opgeslagen adres; anders het beheerdersadres van de site |
| Vertrouwde IP's | `PDK_SM_TRUSTED_IPS` | Kommagescheiden. Is de constante gedefinieerd (ook leeg), dan geldt hij en telt de opgeslagen lijst niet; anders de opgeslagen lijst |

```php
define( 'PDK_SM_EMAIL', 'beheer@example.nl' );
define( 'PDK_SM_TRUSTED_IPS', '203.0.113.7,2001:db8::1' );
```

Is een constante gedefinieerd, dan is het veld in de tab uitgeschakeld en staat er "Ingesteld in wp-config.php (<constante>): <waarde>". De opgeslagen waarde blijft staan.

IP's matchen exact, zonder CIDR. Zijn er vertrouwde IP's, dan wordt elke beheerderssessie vanaf een ander IP gemeld; zonder lijst alleen sessies met een verdachte user-agent (bots uit het incident, `curl`, `wget`, `python-requests` en sterk verouderde Firefox- en Chrome-versies).

Validatie: het adres via `is_email`, IP's (komma of regel) via `FILTER_VALIDATE_IP` (IPv4 en IPv6), zonder dubbelen. Eén fout betekent dat er niets wordt opgeslagen; de melding noemt de foute waarde. Opslaan vervangt de hele lijst met IP's.

## CLI

```
wp pdk-scan
```

Zonder bevindingen `Success: Niets verdachts gevonden.` en exit code 0. Anders één regel per bevinding en exit code 1, bruikbaar in een loop over meerdere sites. Stuurtekens in de uitvoer (zoals ESC-reeksen in een user-agent) worden `?`; de opgeslagen scan blijft ongewijzigd. Elke aanroep slaat de scan op (zichtbaar in de tab en de ability), mailt niet en raakt de hash niet. Het commando bestaat alleen met de module aan.

## MCP-ability

`pdk-theme-options/spam-get-findings`, zie `docs/modules/agent-abilities.md`. Geeft `{ scanned_at, findings }` van de laatste opgeslagen scan (`null` en `[]` zonder scan). Scant niet en schrijft niets. Alleen voor `manage_options`, en alleen als de modules Spam-monitor en AI-agent toegang aan staan. De bevindingen zijn onbetrouwbare data (tekst van een aanvaller).

## Grenzen

- Alleen detectie. Opruimen, blokkeren, negeren of whitelisten van bevindingen bestaat niet.
- De detectie is regex-gebaseerd: geneste gelijke tags kunnen gemist worden. Geen scan van theme-bestanden of builder-postmeta.
- Geen historie: alleen de laatste scan wordt bewaard.
- Geen multisite-netwerkbeheer.

## Zelftest

`php tests/test-spam-monitor.php` (en via `php tests/run.php`).
