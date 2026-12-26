<?php
/** Resolve the public WordPress object before reading a cached representation. */
defined('ABSPATH') || exit;

final class MDP_Server
{
    public static function init()
    {
        $options = mdp_get_options();
        if (!$options['enabled'] || !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) return;

        $path = wp_parse_url(wp_unslash($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $base = trailingslashit(wp_parse_url(home_url('/'), PHP_URL_PATH));
        if ($options['generate_llms_txt'] && in_array($path, [$base.'llms.txt', $base.'llms-full.txt'], true)) {
            self::send(MDP_CACHE_DIR . basename($path), 'text/plain');
        }

        $accept = strtolower($_SERVER['HTTP_ACCEPT'] ?? '');
        if (($_GET['format'] ?? '') !== 'markdown' && !preg_match('~(?:^|,)\s*(?:text/(?:x-)?markdown|application/markdown)\s*(?:[,;]|$)~', $accept)) return;
        $converter = new MDP_Converter();
        foreach (['_sitemap', '_all'] as $name) {
            if (in_array($path, [$base.$name, $base.$name.'.md', $base.$name.'/'], true)) {
                if ($name === '_all' && !$options['generate_all_md']) self::missing();
                self::send(MDP_CACHE_DIR.$name.'.md');
            }
        }
        if (is_404() || is_preview() || is_feed() || is_search()) self::missing();
        if (is_singular()) {
            $post = get_queried_object();
            if (!$converter->public_post($post)) self::missing();
            $url = get_permalink($post);
            $generate = static fn() => $converter->convert_post($post->ID);
        } elseif (is_front_page()) {
            $url = home_url('/');
            $generate = static fn() => $converter->convert_homepage();
        } elseif ((is_tax() || is_category() || is_tag()) && $options['include_taxonomies']) {
            $term = get_queried_object();
            if (!$term instanceof WP_Term || !is_taxonomy_viewable($term->taxonomy)) self::missing();
            $url = get_term_link($term);
            $generate = static fn() => $converter->convert_term($term->term_id, $term->taxonomy);
        } elseif (is_author() && $options['include_authors']) {
            $id = get_queried_object_id();
            $url = get_author_posts_url($id);
            $generate = static fn() => $converter->convert_author($id);
        } else {
            self::missing();
        }
        if (!$url || is_wp_error($url) || $converter->is_excluded($url)) self::missing();
        $file = $converter->url_to_cache_path($url);
        if (!is_file($file) && !$generate()) self::missing();
        self::send($file);
    }

    private static function missing(): never
    {
        nocache_headers();
        status_header(404);
        header('Content-Type: text/plain; charset=UTF-8');
        header('X-Robots-Tag: noindex');
        exit;
    }

    private static function send(string $file, string $mime = 'text/markdown'): never
    {
        if (!is_file($file) || is_link($file) || !is_readable($file)) self::missing();
        $handle = fopen($file, 'rb');
        if (!$handle) self::missing();
        status_header(200);
        nocache_headers();
        header('Vary: Accept', false);
        header('Content-Type: '.$mime.'; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('X-Content-Source: markdownpress');
        header('X-Robots-Tag: noindex');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') fpassthru($handle);
        fclose($handle);
        exit;
    }
}
