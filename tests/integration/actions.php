<?php
if (PHP_SAPI!=='cli' || !defined('ATLAS_TEST_SUITE') || !ATLAS_TEST_SUITE) exit(1);
delete_option('mdp_options');
update_option('wpmc_options',['schedule_time'=>'04:20','include_tax'=>false]);
mdp_activate();
verify_case(mdp_get_options()['cron_time']==='04:20' && !mdp_get_options()['include_taxonomies'],'Legacy settings migration');
$admin=plugin_hook('admin_init',MDP_Admin::class,'register_settings');
verify_case($admin->sanitize_options(['post_types'=>['absent']])===mdp_get_options(),'Keep valid settings');
verify_case(str_contains($admin->add_settings_link([])[0],'markdownpress'),'Settings link');
$settings=['enabled'=>true,'content_method'=>'http','source'=>'all','append_json_schema'=>true,
    'batch_size'=>100,'regenerate_on_save'=>false]+mdp_get_options();
update_option('mdp_options',$settings);
$c=new MDP_Converter();
$c->set_last_error('Převod nebyl dokončen');
verify_case($c->get_last_error()==='Převod nebyl dokončen' && !(new MDP_Converter())->get_last_error(),'Independent converter error states');
$c->set_last_error('');
verify_case($c->get_last_error()==='','Clear converter error');
// The normal parser always wraps the input in a root node. Exercise its fallback separately.
$fallback=new ReflectionMethod(MDP_Html_To_Markdown::class,'fallback_strip');
verify_case($fallback->invoke(null,"  <p>Čaj &amp; káva</p>\n\n\n\n<b>&quot;Dárky&quot;</b>  ")==="Čaj & káva\n\n\"Dárky\"",'Fallback preserves entities and paragraph boundaries');
$id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Garden report','post_content'=>'Original']);
$url=get_permalink($id);
verify_case(!$c->convert_author(999999) && !$c->convert_term(999999,'category'),'Missing archives');
foreach ([[0,'','offline'],[302,'Redirect','200'],[200,'','empty body'],[200,'<body><br></body>','empty text']] as [$code,$body,$error]) {
    $reply=static fn()=> $code ? ['response'=>['code'=>$code],'body'=>$body] : new WP_Error('offline','offline');
    add_filter('pre_http_request',$reply,100);
    verify_case($c->fetch_content_via_http($url)==='' && str_contains($c->get_last_error(),$error),'Fetch error '.$error);
    remove_filter('pre_http_request',$reply,100);
}
verify_case(!$c->convert_post($id),'Empty export rejected');
verify_case($c->extract_main_content('')==='' && $c->extract_main_content('fragment')==='fragment','Fragments');
$crumb=['@type'=>'BreadcrumbList'];
$article=['@type'=>['Article','NewsArticle'],'name'=>'Příroda'];
$body='<html><head><script>void 0</script>';
foreach ([['@graph'=>[$article,$crumb]],['@graph'=>[$crumb]],[$article,$crumb],$crumb,$article,$article,['name'=>'Other']] as $schema) {
    $body.='<script type="application/ld+json">'.wp_json_encode($schema).'</script>';
}
$body.='<script type="application/ld+json"></script></head><body><p>Garden export</p></body></html>';
$reply=static fn()=>['response'=>['code'=>200],'body'=>$body];
add_filter('pre_http_request',$reply,100);
verify_case($c->append_json_schema('plain',$url.'/missing')==='plain','No previous fetch');
verify_case($c->convert_post($id),'HTTP page export');
$md=file_get_contents($c->url_to_cache_path($url));
verify_case(str_contains($md,'Garden export') && str_contains($md,'## JSON Schema') && !str_contains($md,'BreadcrumbList')
    && substr_count($md,'Příroda')===3,'JSON-LD filtering and deduplication');
update_option('show_on_front','page');
update_option('page_on_front',$id);
verify_case($c->convert_homepage(),'Static homepage');
update_option('show_on_front','posts');
update_option('mdp_options',['exclude_urls'=>home_url('/')]+$settings);
verify_case(!$c->convert_homepage() && !$c->convert_author($manager) && !$c->convert_term(1,'category'),'Excluded archives');
remove_filter('pre_http_request',$reply,100);
update_option('mdp_options',['content_method'=>'filter']+$settings);
verify_case($c->append_json_schema('plain',$url)==='plain','Disable schema in filter mode');
do_action('mdp_cron_generate');
verify_case((bool)wp_next_scheduled('mdp_cron_batch'),'Batch scheduled');
do_action('mdp_cron_batch');
verify_case(!wp_next_scheduled('mdp_cron_batch') && is_file(MDP_CACHE_DIR.'llms.txt'),'Summary and cron completion');
ob_start(); $admin->render_page(); $html=ob_get_clean();
verify_case(str_contains($html,'mdp_download_zip'),'Export link');
$query=['mdp_download_zip'=>1,'_wpnonce'=>wp_create_nonce('mdp_download_zip')];
submit_case([$admin,'handle_zip_download'],[],403,['mdp_download_zip'=>1,'_wpnonce'=>'bad'],'GET');
$export=$c->url_to_cache_path(get_permalink($id));
verify_case(is_file($export) && str_contains(file_get_contents($export),'Original'),'Current published content required');
$relative=substr($export,strlen(MDP_CACHE_DIR));
file_put_contents(MDP_CACHE_DIR.'private.txt','PRIVATE_FIXTURE_DO_NOT_EXPORT');
mkdir(MDP_CACHE_DIR.'linked-test');
verify_case(symlink(MDP_CACHE_DIR.'private.txt',MDP_CACHE_DIR.'linked-test/index.md'),'Linked fixture');
$expected=[];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(MDP_CACHE_DIR,FilesystemIterator::SKIP_DOTS)) as $entry) {
    if ($entry->isFile() && !$entry->isLink() && in_array($entry->getFilename(),['index.md','_all.md','_sitemap.md','llms.txt','llms-full.txt'],true)) {
        $expected[substr($entry->getPathname(),strlen(MDP_CACHE_DIR))]=file_get_contents($entry->getPathname());
    }
}
verify_case(isset($expected[$relative],$expected['llms.txt']),'Expected page and summary');
$_GET=$_REQUEST=$query;
$original='Česká káva';
$damaged='ÄŚeskĂˇ kĂˇva';
verify_case(MDP_Html_To_Markdown::normalize_text($original)===$original,'Preserve Czech UTF-8');
verify_case(MDP_Html_To_Markdown::normalize_text('Äpfel a čaj ☕')==='Äpfel a čaj ☕','Keep valid multilingual text intact');
verify_case(MDP_Html_To_Markdown::normalize_text($damaged)===$original,'Repair double-encoded Czech text');
verify_case(MDP_Html_To_Markdown::normalize_text("\xC8esk\xE1 k\xE1va")===$original,'Decode Windows-1250 bytes');
verify_case(MDP_Html_To_Markdown::normalize_text("\x8A\x9A\x8E\x9E \x80")==='ŠšŽž €','Preserve Windows-1250 punctuation and Czech letters');
verify_case(MDP_Html_To_Markdown::normalize_text($damaged.' ☕')===$damaged.' ☕','Never discard unrepresentable characters during repair');
verify_case(MDP_Html_To_Markdown::normalize_text("A\x81B")==="A\u{0081}B",'Undefined CP1250 byte falls back without dropping text');
// The real download exits. Validate its bytes before returning control to the shell.
ob_start();
add_action('shutdown',static function() use ($expected) {
    $bytes=ob_get_clean();
    $file=wp_tempnam('check.zip');
    file_put_contents($file,$bytes);
    $zip=new ZipArchive();
    verify_case($zip->open($file)===true && $zip->numFiles>0,'Valid ZIP');
    verify_case($zip->numFiles===count($expected),'Exact ZIP entry count');
    for ($i=0;$i<$zip->numFiles;$i++) {
        $path=$zip->getNameIndex($i);
        verify_case(isset($expected[$path]) && $zip->getFromIndex($i)===$expected[$path],'ZIP contents '.$path);
        verify_case(!str_contains($expected[$path],'PRIVATE_FIXTURE_DO_NOT_EXPORT'),'Private data in ZIP');
        unset($expected[$path]);
        verify_case(!str_contains($path,'..') && in_array(basename($path),['index.md','_all.md','_sitemap.md','llms.txt','llms-full.txt'],true),'Unexpected export '.$path);
    }
    $zip->close();
    unlink($file);
    verify_case(!$expected,'Omitted exports');
    define('ATLAS_CASES_COMPLETE',true);
    echo "PASS MarkdownPress migration, HTTP errors, JSON-LD, cron, ZIP\n";
},0);
$admin->handle_zip_download();
throw new RuntimeException('Download did not terminate');
