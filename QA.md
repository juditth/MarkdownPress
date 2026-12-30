# Ověření MarkdownPress 2.1.0

Z kořene vývojového projektu spusťte `ATLAS_CONTENT_ONLY=1 ./atlas integration` pro izolovaný test se Search a Cache. Celé `./atlas verify` zahrnuje WordPress 7.0 s PHP 8.2 a WordPress 7.2 s PHP 8.3.

- `tests/excerpts.php` ověřuje české úryvky, odstranění značek editoru a opakované využití již načtené stránky.
- `tests/visibility.php` ověřuje přechod ze starých pravidel Apache, zachování nastavení, plánovač, běžné i hezké odkazy, vykreslení pro hosta a obnovu kontextu editora. HTTP test nejdřív načte HTML z Atlas Cache a potom Markdown stejné adresy. Kontroluje skrytí, heslo, koncept, smazání, přejmenování, výjimky a regeneraci souhrnů. Kontrola poslední dávky ověřuje čas dokončení a odstranění fronty.
- Administrace v Chromiu kontroluje češtinu, dostupnost volby JSON-LD podle způsobu načítání a šířky 390, 640 a 1280 px.

Na kopii hostingu ještě ověřte finální ZIP, aktualizaci přes původní verzi, oprávnění k souborům, přímý přístup do úložiště, plánovač a chování CDN. Vyzkoušejte sitemapu a šablonu cílového webu. Při návratu obnovte zálohu souborů a databáze se zachovaným zákazem přímého přístupu. Původní statické přesměrování ponechte vypnuté.

## Další regrese převodu a exportu

Test formatting.php ověřuje český text, odkazy, vnořené seznamy, zvýraznění, kód, tabulky, data editoru a vynechání formulářů a skriptů. Test archives.php načítá řízenou vnořenou XML sitemapu a kontroluje skutečné odpovědi úvodní stránky, kategorie a autora při běžných i hezkých odkazech. Po změně na koncept musí uložené kopie všech tří zmizet. Společný test administrace navíc ověřuje omezení hodnot, spuštění a zastavení dávek, obnovu exportu a vyčištění protokolů.

## Integrační testy administrace

V místním projektu spusťte `ATLAS_ADMIN_ONLY=1 ./atlas frontend`. Sada `tests/integration/actions.php` běží na dočasném webu. Ověřuje migraci nastavení, chyby při načítání HTML, odstranění duplicit a drobečkové navigace z JSON-LD, dokončení úloh a obsah ZIPu. V archivu smějí být jen povolené exporty. Pro měření včetně veřejného webu použijte `./atlas coverage`.
