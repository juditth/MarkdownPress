<?php
if (PHP_SAPI !== 'cli') exit(1);
require getcwd().'/wp-load.php';
if (!defined('ATLAS_TEST_SUITE') || !ATLAS_TEST_SUITE || !str_starts_with(DB_NAME,'atlas_suite_')) exit(1);
$previous=mdp_get_options();
update_option('mdp_options',['enabled'=>true,'regenerate_on_save'=>false,'content_method'=>'filter',
    'source'=>'sitemap','include_authors'=>true,'include_taxonomies'=>true] + $previous);
$writer=wp_insert_user(['user_login'=>'archive_writer','user_pass'=>wp_generate_password(),'role'=>'author','description'=>'Autor článků']);
$term=wp_insert_term('Příroda','category',['description'=>'Krajina kolem nás'])['term_id'];
foreach (['Louka'=>'','Neveřejný'=>'demo'] as $name=>$password) {
    $posts[]=wp_insert_post(['post_type'=>'post','post_status'=>'publish','post_title'=>$name,'post_content'=>'Kvetoucí zahrada',
        'post_author'=>$writer,'post_category'=>[$term],'post_password'=>$password]);
}
$archives=[home_url('/'),get_term_link($term,'category'),get_author_posts_url($writer)];
$entries=[...$archives,get_permalink($posts[0]),'https://example.invalid/ignore/'];
$xml='http://www.sitemaps.org/schemas/sitemap/0.9';
$fetches=[];
$feed=static function ($response,$args,$url) use ($entries,$xml,&$fetches) {
    $fetches[]=$url;
    $body=match ($url) {
        home_url('/wp-sitemap.xml')=>'<sitemapindex xmlns="'.$xml.'"><sitemap><loc>'.home_url('/pages.xml').'</loc></sitemap><sitemap><loc>https://example.invalid/other.xml</loc></sitemap></sitemapindex>',
        home_url('/pages.xml')=>'<urlset xmlns="'.$xml.'">'.implode('',array_map(static fn($u)=>'<url><loc>'.esc_xml($u).'</loc></url>',$entries)).'</urlset>',
        default=>throw new RuntimeException('Unexpected sitemap request')
    };
    return ['response'=>['code'=>200],'headers'=>[],'body'=>$body,'cookies'=>[]];
};
add_filter('pre_http_request',$feed,10,3);
$generator=new MDP_Generator();
$total=$generator->queue_all();
remove_filter('pre_http_request',$feed,10);
if ($total!==4 || count($fetches)!==2) throw new RuntimeException('Incorrect sitemap scope');
while ($generator->process_batch()) {}
if (MDP_Generator::get_status()['errors']) throw new RuntimeException('Archive batch incomplete '.file_get_contents(MDP_Generator::get_error_log_file()));
$converter=new MDP_Converter();
foreach ($archives as $url) {
    $path=$converter->url_to_cache_path($url);
    $response=wp_remote_get(add_query_arg('format','markdown',$url),['redirection'=>0]);
    $body=wp_remote_retrieve_body($response);
    if (!is_file($path) || wp_remote_retrieve_response_code($response)!==200 || !str_contains($body,'Louka')
        || str_contains($body,'Neveřejný') || $body!==file_get_contents($path)) throw new RuntimeException("Archive mismatch $url");
}
wp_update_post(['ID'=>$posts[0],'post_status'=>'draft']);
foreach ($archives as $url) {
    if (is_file($converter->url_to_cache_path($url))) throw new RuntimeException('Retained withdrawn title');
}
foreach ($posts as $postId) wp_delete_post($postId,true);
wp_delete_term($term,'category');
require_once ABSPATH.'wp-admin/includes/user.php';
wp_delete_user($writer);
update_option('mdp_options',$previous);
echo "PASS MarkdownPress nested sitemap, home, author and category, password filtering and withdrawal\n";
