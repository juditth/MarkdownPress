# Ochrana exportů MarkdownPress

Správce s oprávněním `manage_options` smí měnit nastavení, obsluhovat frontu, číst logy a stáhnout export. Akce vyžadují nonce. Veřejný Markdown má být dostupný prostřednictvím WordPressu. Pro členské weby přidejte pravidlo `mdp_public_post` podle oprávnění anonymního čtenáře. Po změně pravidel smažte exporty a vytvořte je znovu.

Úložiště obsahuje i frontu, logy a stav úloh. Vyhraďte mu vlastní adresář, ideálně mimo webový kořen pomocí filtru `mdp_cache_dir` s koncovým lomítkem. Apache musí respektovat zákaz v souboru .htaccess. Pro výchozí cestu na Nginxu použijte v konfiguraci webu například

```nginx
location ^~ /wp-content/markdownpress/ { deny all; }
```

Upravte cestu pro vlastní umístění WordPressu. Před nasazením zálohujte nastavení a pravidla serveru. Ověřte odstranění bloku MarkdownPress 1.x i všech ručně přidaných přepisů. Zkontrolujte, že běžný návštěvník nedostane soubory přímo z adresáře. Vyprázdněte také nadřazené cache. Deaktivace zastaví plánovač a zachová nastavení i soubory. Před trvalým odstraněním pluginu vymažte exporty v administraci.

Podezření ohlaste soukromě autorce přes [kontakt projektu](https://vyladeny-web.cz/atlas-plugins/). Uveďte verze, roli, typ serveru a dopad na smyšleném příkladu. Nepřikládejte skutečný export, cookies ani přístupy.
