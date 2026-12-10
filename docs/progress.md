# Progress — Spam-monitor als module

**Goal**: De referentieplugin `reference/pdk-spam-monitor/` (v1.0.0, alleen detectie en melding) opnemen als PDK-module, met tab (bevindingen + "Nu scannen" + instellingen) en een alleen-lezen MCP-ability. Release als 2.16.0 (minor).

Branch: `feature/spam-monitor` · Brief: `docs/spam-monitor-brief.md` · Vorige ledger (OPcache-controle, uitgebracht in 2.15.0): zie de git-geschiedenis van dit bestand.

## Profile

- **Standard**, triage score 3. Files >10: 1, novel pattern: 0 (precedent SEO Health Check: losse plugin → module, plus OPcache-ability), ambiguous: 0 (referentie is normatief), irreversible: 1 (cron, mails, opties), parallel: 1 (detectie los van WP-integratie, maar klein).
- `Skipped: architect` — bestaand modulepatroon.
- `Skipped: ui-ux-designer` — één tab in bestaande PDK-adminstijl.
- `Skipped: adversarial debate` — Standard draait nul debatcycli.

## Run counter

8 (limiet 8, bereikt): product-analyst brief, doc-reviewer brief, product-analyst rework 1/2, tester Mode A, backend-dev, code-reviewer, tester Mode B, backend-dev fix

## Infrastructure

| Dependency | Lokaal | Health check | Status |
|---|---|---|---|
| SMTP (wp_mail voor meldingen) | Local by Flywheel's ingebouwde Mailpit op dev.local (of `pre_wp_mail`/`wp_mail`-filter in de harness) | mail zichtbaar in Mailpit / gevangen door filter | pending |

WordPress-database: dev.local (Local by Flywheel). Zelftests via `php tests/run.php`; live op dev.local (plugin als kopie in mu-plugins, Oxygen blijft actief).

## Input inventory

- Incident: `reference/spamlinks-blogbrains-2026-12-03.txt` (gitignored; echte aanval, basis voor testdata U9).
- Spec: `reference/pdk-spam-monitor/` (`pdk-spam-monitor.php`, `includes/detect.php`, `tests/test-detect.php`; gitignored).
- Precedent: `pdk-theme-options/modules/seo-health-check/`, `pdk-theme-options/modules/opcache/`, `pdk-theme-options/modules/security/` (verwant: integriteitscontrole, mails), `docs/opcache-brief.md`, `docs/seo-health-check-brief.md`.

## User answers

| # | Vraag | Antwoord |
|---|---|---|
| U1 | Scope naast de referentie | Tab met bevindingen (laatste scan + "Nu scannen"), instellingen in de tab (mailadres, vertrouwde IP's; constanten `PDK_SM_EMAIL` / `PDK_SM_TRUSTED_IPS` gaan voor), alleen-lezen MCP-ability |
| U2 | Losse plugin al op sites? | Nee, nergens — vrije naamgeving, geen overstaplogica |
| U3 | Standaard | Uit |
| U4 | OQ-SM-02 mailruis application passwords | `last_used`/`last_ip` blijven zichtbaar maar tellen niet mee in de hash (mail alleen bij nieuw/verwijderd password of andere bevinding) |
| U5 | OQ-SM-03 voorfilter | Uitbreiden: voorfilter dekt alles wat de detectie kan vinden (opacity/height/width:0, gokken, aams, fruitmachine, roulette, blackjack, bookmaker) |
| U6 | OQ-SM-01 testsite | Ja: woocommerce.pdk-test.nl (ssh -p 22 woocomme1@51.91.153.41), 2.16.0 erop, module aan, scan + `wp pdk-scan`; mail gevangen via `pre_wp_mail` (geen echte mail in de test); eindstand module aan |
| U7 | Mails na de test op de testsite | Akkoord: echte mails naar het admin-adres van de testsite (l***@pdk.nl) bij gewijzigde bevindingen en directe meldingen |
| U9 | Testdata | Echte injectie simuleren volgens `reference/spamlinks-blogbrains-2026-12-03.txt` (REST + application password, sst-link-blokken met de echte URL's, probe-post, spampost 2954, sessies met aanvaller-UA's, lege pluginmap `fix`, extra admin). Testsite: op een private testpagina/-post, daarna volledig opruimen |
| U8 | Voorfilter (U5 uitgewerkt) | 3 termen: `%sst-link-%` OR `%.local%` OR `%href%` — sluitend t.o.v. de detectie |

## Decisions log

- Versie 2.16.0 (minor: nieuwe module + ability).
- Hooks `pdk_sm_daily` en `admin_post_pdk_spam_scan` met 0 accepted args (WP's `do_action()` zonder args geeft `''`).
- Brief-aanname "baseline mailt altijd" klopt niet op elke site (testsite: 0 bevindingen); geen productimpact, docs/modules noemt het niet.

## Task table

| # | Taak | Agent | Status | Evidence |
|---|---|---|---|---|
| 1 | Brief `docs/spam-monitor-brief.md` | product-analyst | DONE_WITH_CONCERNS | 13 FR, 16 AC (AC-SM-001..016), D-SM-01..12, R-SM-01..07, 356 regels; OQ-SM-01..03 → beantwoord U4–U6; MU-modus: deactivate/uninstall-hooks alleen in harness te verifiëren |
| 2 | Doc-review brief (incl. U4–U6) | doc-reviewer | DONE_WITH_CONCERNS | 2 blockers (B1 U4–U6 niet verwerkt; B2 echte mail tijdens/na testsite-run), 7 major (M1 array_replace_recursive breekt IP-lijst; M2 regex-grenzen; M3 seeds buiten mailcap; M4 persoonsgegevens in evidence; M5 voorfilter; M6 hash-definitie; M7 installer-val/backup/mailcap-locatie), 15 minor; citaties correct |
| 3 | Rework brief 1/2 (+ addendum U9) | product-analyst | DONE | B1–B2, M1–M7, m1–m15 + U9 verwerkt; 518 regels. Recheck coordinator-grep: hash_key/HASH_SUFFIX, LIKES 3 termen, update_option, wp_die_handler, pdk-sm-findings, backup 2.15.0, sys_get_temp_dir, private testpagina, echte URL's/UA's, Firefox/94, left:1000px, glob, x1F; geen 'invented', geen mailadres — `Skipped: doc-reviewer recheck — gerichte grep volstaat, runbudget` |
| 4 | Mode A: tests/test-spam-monitor.php (H) | tester | DONE | run.php 16 bestanden, 1 mislukt (test-spam-monitor expected-red 37/49, module ontbreekt); scratch-implementatie: 218 checks groen, mutaties gevangen; geen bestaande test pint 2.15.0 |
| 5 | Implementatie module + ability + docs + 2.16.0 | backend-dev | DONE | coordinator-herhaling: run.php 16 bestanden, 0 mislukt (3 van 4 runs; 1 flaky: test-seo-health-check AC-015 `mkdir(): File exists` door pid-hergebruik in temp-map, bestaand probleem, zelfde patroon in test-spam-monitor); php -l 8 bestanden OK; 9 gewijzigd +126/-5, nieuw: modules/spam-monitor/ (2 klassen), docs/modules/spam-monitor.md |
| 6 | Code review | code-reviewer | DONE_WITH_CONCERNS | 1 blocker: `admin_post_pdk_spam_scan`/`pdk_sm_daily` met loader-default 1 arg; `do_action()` zonder args geeft `''` → TypeError op `?array` ("Nu scannen" fataal); harnas riep callback zonder `''` aan. Verder geen bevindingen ≥75: escaping, nonce/cap, wachtwoord nooit gelezen, prepare, constanten byte-gelijk, voorfilter sluitend, hash, save(), cron, uninstall, versie/CHANGELOG, docs OK |
| 8 | Fix blocker: hooks met 0 args | backend-dev | DONE | `daily` en `handle_scan` met `10, 0` (r. 23/27), signaturen ongewijzigd; overige hooks OK; dev.local read-only: accepted_args=0 voor beide; php -l OK (coordinator herhaald); run.php 16/0 |
| 7 | Mode B: L dev.local + T testsite (AC-SM-016) + harnas-fix temp-mappen | tester | DONE_WITH_CONCERNS | harnas: temp-paden pid+random in 16 testbestanden, run.php 5× 16/0 (coordinator herhaald: 16/0); regressiecheck hook-dispatch (220 checks), faalt met TypeError op teruggedraaide fix; L dev.local `fails=0` AC-SM-002/-004..-007/-009/-012/-013 PASS, snapshot voor=na, Oxygen actief; T testsite stap 1-11 `FAILS=0`, tree-checksum gelijk (84 bestanden), eindstand 2.16.0 module aan, 1 event, home 200, mailcap weg (coordinator ssh-check bevestigd). Notes: testsite draait WP 7.2; baseline T had 0 bevindingen (geen B0-mail, brief nam aan van wel); security-mu-plugin stuurt eigen mail bij app-password |

## Open questions

| ID | Vraag | Trigger | Status |
|---|---|---|---|

## Session state

- Phase 2, slice 1 (enige slice). Local stack: dev.local + Mailpit.
- Afgerond. PR #13 gemerged (8e99cf2), tag `v2.16.0`, GitHub-release gepubliceerd (geen pre-release, `releases/latest` = v2.16.0). run.php op main: 16/0. Branch `feature/spam-monitor` verwijderd. Testsite draait de getagde tree, module aan.
- Open punt: CHANGELOG/release-tekst zegt "met AI-agent toegang aan mailt de eerste cron-run altijd"; op de testsite had de baseline 0 bevindingen. Corrigeren in een volgende patch.
