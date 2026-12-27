<?php
if (PHP_SAPI !== 'cli') exit(1);
require getcwd().'/wp-load.php';
if (!defined('ATLAS_TEST_SUITE') || !ATLAS_TEST_SUITE || !str_starts_with(DB_NAME,'atlas_suite_')) exit(1);
function check_format($html, $expected, $absent=[]) {
    $out=MDP_Html_To_Markdown::convert($html);
    foreach ($expected as $token) {
        if (!str_contains($out,$token)) throw new RuntimeException("Expected $token in $out");
    }
    foreach ($absent as $token) {
        if (str_contains($out,$token)) throw new RuntimeException("Unexpected $token in $out");
    }
}
check_format('<section><h2>Žluťoučký kůň</h2><p><strong>tučně</strong> <em>kurzíva</em><br>řádek</p><hr>
<blockquote>citace</blockquote><details><summary>Otázka</summary><span>Odpověď</span></details>
<a href="/cil/">Odkaz</a><a>Bez URL</a><img src="/foto.webp" alt="Květ">
<script>nevidět</script><form><input type="text">nesmí</form><style>.tajne{}</style></section>',
['## Žluťoučký kůň','**tučně**','*kurzíva*','řádek','---','> citace','Otázka','Odpověď','[Odkaz](/cil/)','Bez URL','![Květ]('.home_url('/foto.webp').')'],
['nevidět','nesmí','.tajne','<input']);
check_format('<ol><li>První<ul><li><b>Vnořený</b></li></ul></li><li>Druhý <a href="/detail/">detail</a> <code>id</code></li></ol><pre><code class="language-php">echo 42;</code></pre><code>inline</code>',
['1. První','  - **Vnořený**','2. Druhý [detail](/detail/) `id`',"```php\necho 42;\n```",'`inline`']);
check_format('<table><thead><tr><th>Jméno</th><th>Cena</th></tr></thead><tbody><tr><td>Modrá</td><td>45 Kč</td></tr><tr><td>Bílá</td></tr></tbody></table>',
["| Jméno | Cena |\n| --- | --- |",'| Modrá | 45 Kč |','| Bílá |  |']);
check_format('<table><tr><td>Velikost</td></tr><tr><td>M</td></tr></table>',["| Velikost |\n| --- |\n| M |"]);
check_format('<table></table><p>Viditelné</p>', ['Viditelné'],['---']);
$builder=base64_encode(serialize(['content'=>'<h2>Nadpis stránky</h2>','items'=>[
    ['text'=>'Text článku','caption'=>'#ffaaaa','name'=>'https://example.invalid','other'=>'neexportovat'],
    ['text'=>'<svg>symbol</svg>','title'=>'OK','description'=>'25%','enabled'=>true]]]));
check_format($builder,['## Nadpis stránky','Text článku'],[$builder,'#ffaaaa','example.invalid','neexportovat','symbol','25%']);
$opaque=base64_encode(str_repeat('ordinary data ',15));
check_format($opaque,[$opaque]);
echo "PASS MarkdownPress Czech formatting, links, nesting, code, tables, builder data and ignored elements\n";
