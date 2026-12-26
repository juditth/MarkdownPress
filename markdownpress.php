<?php
/**
 * Plugin Name: MarkdownPress
 * Plugin URI: https://github.com/juditth/MarkdownPress/
 * Description: Creates a markdown mirror of your WordPress site. Serves content via Accept: text/markdown header, generates llms.txt for AI crawlers.
 * Version: 2.0.0
 * Author: Jitka Klingenbergová
 * Author URI: https://vyladeny-web.cz/atlas-plugins/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: markdownpress
 * Domain Path: /languages
 * Requires at least: 7.0
 * Requires PHP: 8.2
 * Update URI: https://vyladeny-web.cz/plugins/markdownpress/
 */

if (!defined('ABSPATH')) {
    exit;
}

/* ───────────────────────────── Constants ───────────────────────────── */

define('MDP_VERSION', '2.0.0');
define('MDP_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('MDP_PLUGIN_URL', plugin_dir_url(__FILE__));
define('MDP_PLUGIN_FILE', __FILE__);

// Where the markdown files live — inside wp-content/ for guaranteed write permissions.
// Use filter 'mdp_cache_dir' to override in wp-config.php or a mu-plugin if needed.
function mdp_get_default_cache_dir($blog_id = null)
{
    $base_dir = trailingslashit(WP_CONTENT_DIR) . 'markdownpress/';

    if (!is_multisite()) {
        return $base_dir;
    }

    $blog_id = $blog_id ? (int) $blog_id : get_current_blog_id();
    $details = get_blog_details($blog_id);
    $site_key = 'site-' . $blog_id;

    if ($details && !empty($details->domain)) {
        $site_key = sanitize_title($details->domain . '-' . trim($details->path, '/'));
    }

    return $base_dir . 'sites/' . $blog_id . '-' . $site_key . '/';
}

$mdp_default_cache_dir = apply_filters(
    'mdp_cache_dir_for_site',
    mdp_get_default_cache_dir(),
    is_multisite() ? get_current_blog_id() : null
);
define('MDP_CACHE_DIR', apply_filters('mdp_cache_dir', $mdp_default_cache_dir));

/* ───────────────────────────── Includes ───────────────────────────── */

require_once MDP_PLUGIN_DIR . 'includes/class-html-to-markdown.php';
require_once MDP_PLUGIN_DIR . 'includes/class-converter.php';
require_once MDP_PLUGIN_DIR . 'includes/class-generator.php';
require_once MDP_PLUGIN_DIR . 'includes/class-server.php';
require_once MDP_PLUGIN_DIR . 'includes/class-llms-txt.php';
require_once MDP_PLUGIN_DIR . 'includes/class-htaccess.php';
require_once MDP_PLUGIN_DIR . 'admin/class-admin.php';

/* ───────────────────────────── Bootstrap ───────────────────────────── */

/**
 * Get plugin options with defaults.
 */
function mdp_get_options()
{
    $defaults = array(
        'enabled' => true,
        'source' => 'sitemap',        // 'all' | 'sitemap'
        'post_types' => array('post', 'page'),
        'include_archives' => true,
        'include_authors' => false,
        'include_taxonomies' => true,
        'cron_time' => '02:00',
        'batch_size' => 10,
        'batch_delay' => 2,            // minutes between batches
        'generate_all_md' => true,
        'generate_llms_txt' => true,
        'exclude_urls' => '',
        'frontmatter' => true,
        'append_json_schema' => false,
        'regenerate_on_save' => true,
        'content_method' => 'both',     // 'filter' | 'http' | 'both'
    );
    $options = get_option('mdp_options', array());
    return wp_parse_args($options, $defaults);
}

/**
 * Plugin activation.
 */
function mdp_activate()
{
    MDP_Htaccess::protect();
    MDP_Generator::clear_cache();

    // Check for existing settings.
    $old_options = get_option('wpmc_options');
    $current_options = get_option('mdp_options');

    // MIGRATION: If old settings exist and no new settings are found, migrate them.
    if ($old_options && (false === $current_options || empty($current_options))) {
        $new_options = array();
        foreach ($old_options as $key => $val) {
            $new_key = $key;
            if ($key === 'schedule_time')
                $new_key = 'cron_time';
            if ($key === 'include_tax')
                $new_key = 'include_taxonomies';
            $new_options[$new_key] = $val;
        }
        update_option('mdp_options', $new_options);
        $current_options = $new_options;
    }

    // INITIALIZE: If still no settings, save defaults.
    if (false === $current_options) {
        update_option('mdp_options', mdp_get_options());
    }

    mdp_schedule_cron();
    update_option('mdp_version', MDP_VERSION);
}
register_activation_hook(__FILE__, 'mdp_activate');

/**
 * Run lightweight upgrade tasks after plugin files are updated.
 */
function mdp_maybe_upgrade()
{
    $installed_version = get_option('mdp_version');
    if ($installed_version === MDP_VERSION) {
        return;
    }

    MDP_Htaccess::protect();
    MDP_Generator::clear_cache();
    mdp_schedule_cron();
    update_option('mdp_version', MDP_VERSION);
}
add_action('init', 'mdp_maybe_upgrade');
add_action('init', static function () {
    load_plugin_textdomain('markdownpress', false, dirname(plugin_basename(__FILE__)) . '/languages');
});
add_action('update_option_mdp_options', static function ($old, $new) {
    mdp_schedule_cron();
    $keys = ['enabled','source','post_types','exclude_urls','include_taxonomies','include_authors','content_method','append_json_schema','frontmatter','generate_all_md','generate_llms_txt'];
    foreach ($keys as $key) {
        if (($old[$key] ?? null) !== ($new[$key] ?? null)) {
            wp_clear_scheduled_hook('mdp_cron_batch');
            MDP_Generator::clear_cache();
            break;
        }
    }
}, 10, 2);

/**
 * Plugin deactivation.
 */
function mdp_deactivate()
{
    wp_clear_scheduled_hook('mdp_cron_generate');
    wp_clear_scheduled_hook('mdp_cron_batch');

    // Remove .htaccess rules.
    MDP_Htaccess::remove_rules();
}
register_deactivation_hook(__FILE__, 'mdp_deactivate');

/* ───────────────────────────── Cron ───────────────────────────── */

add_filter('cron_schedules', function ($schedules) {
    $options = mdp_get_options();
    $schedules['mdp_batch_interval'] = array(
        'interval' => max(1, intval($options['batch_delay'])) * 60,
        'display' => __('MarkdownPress batch interval', 'markdownpress'),
    );
    return $schedules;
});

/**
 * Schedule daily cron event based on user-configured time.
 */
function mdp_schedule_cron()
{
    wp_clear_scheduled_hook('mdp_cron_generate');

    $options = mdp_get_options();
    if (!$options['enabled']) return;
    $time_parts = explode(':', $options['cron_time']);
    $hour = isset($time_parts[0]) ? intval($time_parts[0]) : 2;
    $minute = isset($time_parts[1]) ? intval($time_parts[1]) : 0;

    // Calculate next occurrence in site's timezone.
    $tz = wp_timezone();
    $now = new DateTime('now', $tz);
    $next = new DateTime('today', $tz);
    $next->setTime($hour, $minute);

    if ($next <= $now) {
        $next->modify('+1 day');
    }

    wp_schedule_event($next->getTimestamp(), 'daily', 'mdp_cron_generate');
}

/**
 * Cron: start full regeneration — just queues all URLs.
 */
add_action('mdp_cron_generate', function () {
    if (!mdp_get_options()['enabled']) return;
    $generator = new MDP_Generator();
    $generator->queue_all();
    // Schedule batch processing if not already running.
    if (!wp_next_scheduled('mdp_cron_batch')) {
        wp_schedule_event(time(), 'mdp_batch_interval', 'mdp_cron_batch');
    }
});

/**
 * Cron: process next batch from queue.
 */
add_action('mdp_cron_batch', function () {
    if (!mdp_get_options()['enabled']) return;
    $generator = new MDP_Generator();
    $remaining = $generator->process_batch();
    // If everything is done, clear the batch cron and generate summary files.
    if ($remaining === 0) {
        wp_clear_scheduled_hook('mdp_cron_batch');
        $generator->generate_summary_files();
        // Generate llms.txt.
        $options = mdp_get_options();
        if ($options['generate_llms_txt']) {
            MDP_Llms_Txt::generate();
        }
    }
});

/* ───────────────────────────── Event-driven updates ───────────────────────────── */

// Archive pages and summaries can also contain a withdrawn title or excerpt.
add_action('post_updated', static function ($id, $after, $before) {
    if ($before->post_status !== 'publish' || !is_post_type_viewable($before->post_type)) return;
    if ($after->post_status !== 'publish' || $after->post_password !== '' ||
        $before->post_name !== $after->post_name || $before->post_parent !== $after->post_parent ||
        $before->post_type !== $after->post_type || get_permalink($before) !== get_permalink($after)) {
        MDP_Generator::clear_cache(true);
    }
}, 10, 3);

add_action('before_delete_post', static function ($id, $post) {
    if ($post->post_status === 'publish' && is_post_type_viewable($post->post_type)) MDP_Generator::clear_cache(true);
}, 10, 2);

add_action('save_post', static function ($id, $post) {
    $options = mdp_get_options();
    if (!$options['enabled'] || !$options['regenerate_on_save'] || $post->post_status !== 'publish'
        || wp_is_post_revision($id) || wp_is_post_autosave($id)) return;
    (new MDP_Converter())->convert_post($id);
}, 20, 2);

add_action('template_redirect', [MDP_Server::class, 'init'], -10);

/**
 * Add "View Markdown" link to Admin Bar.
 */
add_action('admin_bar_menu', function ($wp_admin_bar) {
    if (!current_user_can('manage_options') || is_admin()) {
        return;
    }

    $options = mdp_get_options();
    if (!$options['enabled']) {
        return;
    }

    $wp_admin_bar->add_node(array(
        'id' => 'mdp-show-markdown',
        'title' => '<span class="ab-icon dashicons dashicons-media-text" style="top:2px;"></span> ' . esc_html__('View Markdown', 'markdownpress'),
        'href' => add_query_arg('format', 'markdown'),
        'meta' => array(
            'target' => '_blank',
            'title' => __('View the Markdown version of this page', 'markdownpress'),
        ),
    ));
}, 100);

/* ───────────────────────────── Admin ───────────────────────────── */

if (is_admin()) {
    new MDP_Admin();

    // Initialize Plugin Update Checker (only if library exists).
    $puc_path = plugin_dir_path(__FILE__) . 'plugin-update-checker/plugin-update-checker.php';
    if (file_exists($puc_path)) {
        require_once $puc_path;
        \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
            'https://vyladeny-web.cz/plugins/markdownpress/info.json',
            __FILE__,
            'markdownpress'
        );
    }
}
