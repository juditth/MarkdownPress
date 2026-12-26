<?php
if (PHP_SAPI !== 'cli') exit(1);
require getcwd() . '/wp-load.php';
if (!defined('ATLAS_TEST_SUITE') || !ATLAS_TEST_SUITE || !str_starts_with(DB_NAME, 'atlas_suite_')) exit(1);
function mdp_check($ok, $label) {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS MarkdownPress $label\n";
}
$oldPermalinks=get_option('permalink_structure');
$options = mdp_get_options();
$options['regenerate_on_save'] = false;
$options['content_method'] = 'filter';
$options['source'] = 'all';
update_option('mdp_options', $options);
$rules = ABSPATH . '.htaccess';
$savedRules = is_file($rules) ? file_get_contents($rules) : null;
try {
    file_put_contents($rules, "# custom\n# BEGIN MarkdownPress\r\nlegacy\r\n# END MarkdownPress\r\n# BEGIN WordPress\n# END WordPress\n");
    update_option('mdp_version', '1.0.0');
    mdp_maybe_upgrade();
    mdp_check(file_get_contents($rules) === "# custom\n# BEGIN WordPress\n# END WordPress\n", 'upgrade removes only legacy rules');
    mdp_check(trim(file_get_contents(MDP_CACHE_DIR.'.htaccess')) === 'Require all denied', 'Apache directory restriction installed');
    mdp_check(mdp_get_options() === $options && wp_next_scheduled('mdp_cron_generate'), 'upgrade retains settings and schedules export');
    mdp_deactivate();
    mdp_check(!wp_next_scheduled('mdp_cron_generate') && mdp_get_options() === $options, 'deactivation retains settings and stops schedule');
    mdp_activate();
} finally {
    if ($savedRules === null) wp_delete_file($rules);
    else file_put_contents($rules, $savedRules);
}
$converter = new MDP_Converter();
$generator = new MDP_Generator();
$make = static fn($name) => wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>$name,'post_content'=>'Visible-'.$name]);
$first = $make('Alpha');
$second = $make('Beta');
mdp_check($converter->url_to_cache_path(get_permalink($first)) !== $converter->url_to_cache_path(get_permalink($second)), 'distinct plain permalink paths');
wp_set_current_user(get_user_by('login','fixture')->ID);
add_shortcode('mdp_role', static fn()=>is_user_logged_in() ? 'MemberOnly' : 'Anonymous');
wp_update_post(['ID'=>$first,'post_content'=>'[mdp_role]']);
$GLOBALS['id'] = 999998;
mdp_check($converter->convert_post($first) && is_user_logged_in(), 'editor restored after public rendering');
mdp_check($GLOBALS['id'] === 999998, 'template context restored');
mdp_check(str_contains(file_get_contents($converter->url_to_cache_path(get_permalink($first))), 'Anonymous'), 'anonymous shortcode output');
wp_set_current_user(0);
update_option('permalink_structure','/%postname%/');
$GLOBALS['wp_rewrite']->init();
flush_rewrite_rules(false);
// Use a real cache hit as a control for content negotiation.
$cacheSettings = new AtlasCache\Config\SettingsRepository();
$cacheSettings->save(['enabled'=>true] + $cacheSettings->all());
AtlasCache\WordPress\Activator::activate();
$storage = new AtlasCache\Storage\FileCacheStorage(AtlasCache\WordPress\PluginFactory::paths());
$keyGenerator = new AtlasCache\Cache\CacheKeyGenerator(new AtlasCache\Storage\PathSanitizer());
foreach (['password','private','draft','delete','rename'] as $case) {
    $fixtureId = $make('UniqueFixture'.$case);
    $url = get_permalink($fixtureId);
    $path = $converter->url_to_cache_path($url);
    mdp_check($converter->convert_post($fixtureId), 'public export before '.$case);
    $generator->generate_summary_files();
    MDP_Llms_Txt::generate();
    $key = $keyGenerator->generate(wp_parse_url($url, PHP_URL_HOST), wp_parse_url($url, PHP_URL_PATH));
    $storage->write($key, 'Warm HTML', ['post_type'=>'page', 'generated_at'=>gmdate('c')]);
    mdp_check(wp_remote_retrieve_body(wp_remote_get($url)) === 'Warm HTML', 'Atlas Cache serves the warm HTML control');
    $response = wp_remote_get($url, ['headers'=>['Accept'=>'text/markdown'], 'redirection'=>0]);
    mdp_check(wp_remote_retrieve_response_code($response) === 200 && str_contains(wp_remote_retrieve_body($response),'Visible-UniqueFixture')
        && str_contains(wp_remote_retrieve_header($response,'cache-control'),'no-store'), 'public response and no-store');
    if ($case === 'delete') wp_delete_post($fixtureId,true);
    else wp_update_post(['ID'=>$fixtureId] + match($case) {
        'password'=>['post_password'=>'fixture'], 'rename'=>['post_name'=>'new-fixture'], default=>['post_status'=>$case],
    });
    if ($case === 'password') mdp_check(get_post($fixtureId)->post_password !== '' && !$converter->public_post(get_post($fixtureId)), 'password persisted');
    foreach ([$path,MDP_CACHE_DIR.'_all.md',MDP_CACHE_DIR.'_sitemap.md',MDP_CACHE_DIR.'llms.txt',MDP_CACHE_DIR.'llms-full.txt'] as $file) {
        mdp_check(!file_exists($file), $case.' removed '.basename($file));
    }
    $response = wp_remote_get(add_query_arg('format','markdown',$url), ['redirection'=>0]);
    mdp_check((int)wp_remote_retrieve_response_code($response) === 404, 'old endpoint closed after '.$case.' '.wp_remote_retrieve_response_code($response).' ');
    if ($case !== 'rename') mdp_check(!$converter->convert_post($fixtureId), 'cannot regenerate '.$case);
}
$options['generate_all_md'] = false;
$options['exclude_urls'] = '/beta/';
update_option('mdp_options', $options);
mdp_check(!$converter->convert_post($second), 'excluded URL');
$generator->queue_all();
while ($generator->process_batch()) {}
mdp_check(!file_exists(MDP_Generator::get_queue_file()) && !empty(MDP_Generator::get_status()['finished']), 'last batch closes the queue');
$generator->generate_summary_files();
MDP_Llms_Txt::generate();
foreach (['llms.txt','llms-full.txt','_sitemap.md'] as $name) {
    $text = file_get_contents(MDP_CACHE_DIR.$name);
    mdp_check(str_contains($text, 'Alpha') && !preg_match('/UniqueFixture(password|private|draft|delete)|Beta/', $text), 'only public content in '.$name);
}
$options['enabled'] = false;
update_option('mdp_options',$options);
mdp_check(!wp_next_scheduled('mdp_cron_generate') && !file_exists(MDP_CACHE_DIR.'llms.txt'), 'disabled clears schedule and exports');
AtlasCache\WordPress\Activator::deactivate();
update_option('permalink_structure', $oldPermalinks);
$GLOBALS['wp_rewrite']->init();
flush_rewrite_rules(false);
