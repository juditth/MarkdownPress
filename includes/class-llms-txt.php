<?php
/**
 * Generates llms.txt and llms-full.txt files.
 *
 * llms.txt follows the emerging standard for LLM-readable site descriptions.
 * @see https://llmstxt.org/
 *
 * @package MarkdownPress
 */

if (!defined('ABSPATH')) {
    exit;
}

class MDP_Llms_Txt
{

    /**
     * Generate llms.txt and llms-full.txt files.
     */
    public static function generate()
    {
        self::generate_llms_txt();
        self::generate_llms_full_txt();
    }

    /**
     * Generate the compact llms.txt file.
     * This is the "summary" version — enough for an LLM to understand the site.
     */
    private static function generate_llms_txt()
    {
        $converter = new MDP_Converter();
        $site_name = get_bloginfo('name');
        $site_desc = get_bloginfo('description');
        $site_url = home_url('/');

        $txt = "# {$site_name}\n\n";
        $txt .= "> {$site_desc}\n\n";

        // About section.
        $txt .= "## About\n\n";
        $txt .= "Website: {$site_url}\n";
        $txt .= "Language: " . get_bloginfo('language') . "\n\n";

        // Main sections — top-level pages.
        $pages = get_pages(array(
            'parent' => 0,
            'sort_column' => 'menu_order,post_title',
            'post_status' => 'publish',
        ));

        if (!empty($pages)) {
            $txt .= "## Main Sections\n\n";
            foreach ($pages as $page) {
                if (!$converter->public_post($page)) continue;
                $url = get_permalink($page->ID);
                $md_url = $url . (strpos($url, '?') !== false ? '&' : '?') . 'format=markdown';
                $excerpt = $converter->get_post_excerpt($page, 20);
                $txt .= "- [{$page->post_title}]({$md_url}): {$excerpt}\n";
            }
            $txt .= "\n";
        }

        // Blog posts — most recent.
        $posts = get_posts(array(
            'post_type' => 'post',
            'post_status' => 'publish',
            'posts_per_page' => 20,
        ));

        if (!empty($posts)) {
            $txt .= "## Recent Posts\n\n";
            foreach ($posts as $post) {
                if (!$converter->public_post($post)) continue;
                $url = get_permalink($post->ID);
                $md_url = $url . (strpos($url, '?') !== false ? '&' : '?') . 'format=markdown';
                $date = get_the_date('Y-m-d', $post->ID);
                $txt .= "- [{$post->post_title}]({$md_url}) ({$date})\n";
            }
            $txt .= "\n";
        }

        // Custom post types.
        $custom_types = get_post_types(array(
            'public' => true,
            '_builtin' => false,
        ), 'objects');

        if (!empty($custom_types)) {
            $txt .= "## Content Types\n\n";
            foreach ($custom_types as $cpt) {
                if (!in_array($cpt->name, $converter->get_allowed_post_types(), true)) continue;
                $count = wp_count_posts($cpt->name);
                $publish_count = isset($count->publish) ? $count->publish : 0;
                if ($publish_count > 0) {
                    $archive_url = get_post_type_archive_link($cpt->name);
                    $txt .= "- **{$cpt->label}** ({$publish_count} items)";
                    if ($archive_url) {
                        $txt .= " — [{$archive_url}]({$archive_url})";
                    }
                    $txt .= "\n";
                }
            }
            $txt .= "\n";
        }

        // Resources.
        $txt .= "## Resources\n\n";
        $txt .= "- [Full Markdown Content](" . home_url('/llms-full.txt') . "): Complete site content in markdown\n";
        $txt .= "- [Sitemap](" . home_url('/?format=markdown') . "): Homepage / sitemap in markdown format\n";
        $txt .= "- [XML Sitemap](" . home_url('/wp-sitemap.xml') . "): Standard XML sitemap\n";
        $txt .= "\n";

        // How to access.
        $txt .= "## Access\n\n";
        $txt .= "Any page on this site can be retrieved as Markdown by:\n";
        $txt .= "1. Adding `?format=markdown` to any URL\n";
        $txt .= "2. Sending `Accept: text/markdown` in the HTTP request headers\n";

        file_put_contents(MDP_CACHE_DIR . 'llms.txt', MDP_Html_To_Markdown::normalize_text($txt));
    }

    /**
     * Generate the full llms-full.txt — all page content concatenated.
     */
    private static function generate_llms_full_txt()
    {
        $all_md_file = MDP_CACHE_DIR . '_all.md';
        if (mdp_get_options()['generate_all_md'] && is_file($all_md_file)) {
            copy($all_md_file, MDP_CACHE_DIR . 'llms-full.txt');
            return;
        }
        // Never reconstruct the full export from unfiltered raw posts.
        $out = fopen(MDP_CACHE_DIR . 'llms-full.txt', 'wb');
        if (!$out) return;
        fwrite($out, '# ' . get_bloginfo('name') . "\n\n");
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(MDP_CACHE_DIR, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->isLink() || !$file->isFile() || $file->getFilename() !== 'index.md') continue;
            $input = fopen($file->getPathname(), 'rb');
            if (!$input) continue;
            stream_copy_to_stream($input, $out);
            fclose($input);
            fwrite($out, "\n\n---\n\n");
        }
        fclose($out);
    }
}
