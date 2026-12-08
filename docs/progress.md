# Progress — OPcache-controle als module

**Goal**: Nieuwe PDK-module die de live OPcache-status van de site toont (cijfers uit `reference/opcache-check.sh`) met een oordeel per metriek, plus een alleen-lezen MCP-ability. Release als 2.15.0 (minor).

Branch: `feature/opcache-check` · Brief: `docs/opcache-brief.md` · Vorige ledger (SEO Health Check, uitgebracht in 2.14.0): zie de git-geschiedenis van dit bestand.

## Profile

- **Standard**, triage score 3. Files >10: 1 (~7), novel pattern: 0 (precedent: modules + admin-tab + agent-abilities), ambiguous: 1, irreversible: 0 (alleen lezen; deploy naar testsite), parallel: 0.
- `Skipped: architect` — bestaand modulepatroon.
- `Skipped: ui-ux-designer` — één tab in bestaande PDK-adminstijl.
- `Skipped: adversarial debate` — Standard draait nul debatcycli.
- Tester: collapsed A+B (bestaande harness `php tests/run.php`).

## Run counter

10 (limiet 10, bereikt): product-analyst brief, doc-reviewer brief, product-analyst rework 1/2, tester Mode A, backend-dev, code-reviewer, tester Mode B (L+T), backend-dev fixronde minors, backend-dev kolommen Ingesteld/Huidig/Oordeel, backend-dev advies

## Infrastructure

`Local stack: N/A — WordPress-plugin zonder externe runtime-afhankelijkheden. Zelftests via php tests/run.php; live op dev.local en op de testsite woocommerce.pdk-test.nl (ssh -p 22 woocomme1@51.91.153.41).`

## Input inventory

- Spec: `reference/opcache-check.sh` (gitignored, brondata).
- Precedent: `pdk-theme-options/modules/*`, `pdk-theme-options/includes/class-pdk-admin.php`, `pdk-theme-options/modules/agent-abilities/class-pdk-agent-abilities.php`, `docs/modules/*.md`.
- Testsite (2026-12-08, alleen gelezen): woocommerce.pdk-test.nl, WordPress 7.1.5, `/var/www/739187d8-7a29-42ba-89d1-aaaf31e1b2bc/public_html`, PHP 8.5.13, PDK 2.6.0 in `wp-content/mu-plugins/pdk-theme-options` via pdk-mu-installer 1.1.0, wp-cli aanwezig, `opcache.enable_cli=false` (meten kan alleen via een web-request).

## User answers

| # | Vraag | Antwoord |
|---|---|---|
| U1 | Scope | Admin-tab met status + MCP-ability `opcache-get-status`. Geen dashboard-widget, geen reset-knop |
| U2 | Controle | Nieuwe build deployen naar de testsite (2.6.0 → 2.15.0 in mu-plugins), module aan, tab-cijfers vergelijken met de tijdelijk-PHP-bestand-methode uit het script |
| U4 | OQ-OC-01 ability-test op testsite | Ja, tijdelijk `agent_abilities` aan + tijdelijk application password; na afloop weer weg |
| U5 | Tabel | Kolommen Controle / Ingesteld / Huidig / Oordeel; drempels blijven U3 (wasted vast 5%). Budget naar 10. Screenshot voor/nu: alleen ter info |
| U6 | Advies | Module geeft advies (tab + ability): interned ≥ 90% → ×2 (16–64 MB); memory: (gebruikt + verspild + extra interned) ≤ 60% van stap 128/192/256/384/512/768/1024, cache vol/oom → ≥ ×2; max_accelerated_files: stap 10000/20000/30000/60000/100000 met priem ≥ 2× keys; revalidate_freq < 60 bij validate_timestamps → 60; nooit lager. php.ini-blok met alleen wijzigingen + noot PHP_INI_SYSTEM (geverifieerd: access 4; revalidate_freq/validate_timestamps 7) |
| U7 | Invoer | Advies moet in de php.ini editor van Enhance ('Add directive', directive en waarde apart). Oxygen op dev.local weer geactiveerd (ja) |
| U3 | Drempels | Rood: cache_full, oom_restarts > 0, keys ≥ 95% van max. Oranje: wasted ≥ 5%, hit rate < 95%, vrij geheugen < 10%, interned strings ≥ 90%, hash_restarts > 0 |

## Decisions log

- Testsite: `agent_abilities` stond vóór de run al aan → zo gelaten (eindstaat 'zoals aangetroffen' gaat boven brief-aanname 'OFF'). Backup 2.6.0 blijft in `~/pdk-theme-options-2.6.0-backup`.

- Noemer ≤ 0 → check `unknown` (generieke guard, tester-lezing D-OC-06 bevestigd door coordinator; intern, omkeerbaar). Ability-H-tests in tests/test-opcache.php i.p.v. test-agent-abilities.php.

- B2 geverifieerd op testsite (php -r): CLI opcache.enable=1, enable_cli=0, opcache_get_status=false; extension_loaded('Zend OPcache')=true, 'opcache'=false.

- Versie 2.15.0 (minor: nieuwe module + ability).
- `.gitignore` (regel `reference/`, wijziging van de gebruiker) gaat mee in de featurecommit (gebruiker, 2026-12-08).

## Task table

| # | Taak | Agent | Status | Evidence |
|---|---|---|---|---|
| 1 | Brief `docs/opcache-brief.md` | product-analyst | DONE_WITH_CONCERNS | 9 FR, 13 AC (AC-OC-001..013), D-OC-01..11, R-OC-01..06; concerns: AC-OC-008 regel 210 onduidelijk, WP-versie testsite onbekend (ability ≥ 6.9), sprong 2.6.0→2.15.0 |
| 2 | Doc-review brief | doc-reviewer | DONE_WITH_CONCERNS | 2 blockers (B1 SEO-test pint 2.14.0 + eerste CHANGELOG-kop; B2 CLI enable_cli → onterecht unavailable), 7 major, 11 minor; AC-OC-006-grenzen herberekend: correct |
| 3 | Rework brief 1/2 | product-analyst | DONE | B1–B2, M1–M7, m1–m11 verwerkt; 307 regels. Recheck: coordinator-grep (enable_cli, sys_getloadavg, Zend OPcache, integer-checks, auth-cookie, SEO-test in scope, backup-pad; geen /proc, geen 6.9-caveat) — `Skipped: doc-reviewer recheck — gerichte grep volstaat, runbudget` |
| 4 | Mode A: tests/test-opcache.php + SEO-versietest (B1) | tester | DONE | run.php 15 bestanden, 1 mislukt (test-opcache expected-red, 18/21: module/versie ontbreken); test-seo-health-check 171 OK versie-onafhankelijk; referentie-impl in scratchpad haalt alle collect/render-checks |
| 5 | Implementatie module + ability + docs + 2.15.0 | backend-dev | DONE (coordinator-geverifieerd) | run.php 15 bestanden, 0 mislukt (test-opcache 72, seo 171); php -l 6/6 OK; diff class-pdk-admin.php alleen opcache-regels |
| 6 | Code review | code-reviewer | DONE | 0 critical/important; 5 minor: (1) extra ini-stringlijst + dode is_scalar-tak opcache:61 → `! $ini()`; (2) non-ok checks JSON [] i.p.v. {} (opcache:52, abilities:143); (3) opcache.md:36 'alle vergelijkingen integer' onjuist; (4) AC-OC-009-test checkt state ok niet, dode $json (test-opcache:490-507); (5) AC-OC-010 in test-opcache.php (al in decisions log) |
| 7 | Mode B: dev.local (L) + testsite (T, AC-OC-013) | tester | DONE | dev.local tab-off/tab-on/ability-on/ability-null ALL PASS (editor 0 bytes, REST 403; CLI state ok/disabled, nooit unavailable). Testsite 2.15.0, R1/T/R2/A geldig 1e poging (web-SAPI litespeed, start_time 1796130122 = 'Actief sinds 2026-12-01 14:02', 18 driftchecks OK, anoniem 401). Eindstaat: 0 app-passwords, geen oc-*.php, home/wp-login 200. Afwijkingen: agent_abilities stond al AAN op testsite → zo gelaten; Oxygen stond al INACTIEF op dev.local (niet door ons) → vraag gebruiker. Bewijs: tests/live/opcache-results.md |
| 8 | Fixronde minors 1–4 | backend-dev | DONE (coordinator-geverifieerd) | run.php 15/0; ini-lijst weg, checks {} bij non-ok, schema object, doc-zin, AC-OC-009-test strikt |
| 10 | Advies (advice in tab + ability) | backend-dev | DONE (coordinator-geverifieerd) | run.php 15/0 (test-opcache 86); testsite live: 128→192, 8→16, 10000 blijft, 2→60; A 200, anoniem 401, token weg, geen oc-*.php |
| 11 | Enhance-invoer: tabel Directive / Settings i.p.v. pre-blok + note (wens gebruiker) | coordinator (budget op, kleine tekst/markup-wijziging) | DONE | run.php 15/0; testsite live: tabel toont opcache.memory_consumption 192, opcache.interned_strings_buffer 16, opcache.revalidate_freq 60 |
| 9 | Kolommen Ingesteld/Huidig/Oordeel + `settings` in ability (wens gebruiker) | backend-dev | DONE (coordinator-geverifieerd) | run.php 15/0 (test-opcache 73); dev.local gesynct (diff -r leeg); testsite 2 bestanden + php -l, live-script opnieuw: T http 200, 4 kolommen, interned_strings 'Let op' (8 MB van 8 MB), rest Goed; A 200 state ok; anoniem 401; token vernietigd, 0 app-passwords, geen oc-*.php |

## Open questions

| ID | Vraag | Trigger | Status |
|---|---|---|---|
| OQ-OC-01 | Mag `agent_abilities` tijdelijk aan op de testsite met een tijdelijk application password, om de ability via REST te checken? | vóór AC-OC-013 (testsite-run) | answered (U4): ja, tijdelijk; na afloop module uit en application password verwijderd |

## Session state

- Phase 2, slice 1 (enige slice). Local stack: N/A.
- Phase 5. Gecommit (0deb0eb, incl. .gitignore), PR #12 geopend. Next: daarna gebruiker review → merge + tag v2.15.0 + release (niet pre-release). Open: Oxygen stond inactief op dev.local (vraag gebruiker).

## Release (2026-12-08)

- PR #12 merged (merge commit e7f7475), tag v2.15.0 pushed, GitHub release v2.15.0 published: not a pre-release, not a draft, `releases/latest` = v2.15.0. Release notes = the CHANGELOG 2.15.0 section.
- Customers get the update through the installer's `zipball_url`. pdk-mu-installer was unchanged, so no zip re-upload is needed.
- Test site woocommerce.pdk-test.nl already runs the same 2.15.0 code; the 2.6.0 backup stays in `~/pdk-theme-options-2.6.0-backup`.
- Branch `feature/opcache-check` deleted locally and on GitHub.
