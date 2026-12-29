<?php
/**
 * Admin settings page for MarkdownPress.
 * Adds a menu page under Settings, handles options, manual triggers, and AJAX status check.
 *
 * @package MarkdownPress
 */

if (!defined('ABSPATH')) {
    exit;
}

class MDP_Admin
{

    public function __construct()
    {
        add_action('admin_menu', array($this, 'add_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));

        // AJAX handlers.
        add_action('wp_ajax_mdp_generate_now', array($this, 'ajax_generate_now'));
        add_action('wp_ajax_mdp_stop_generation', array($this, 'ajax_stop_generation'));
        add_action('wp_ajax_mdp_clear_cache', array($this, 'ajax_clear_cache'));
        add_action('wp_ajax_mdp_get_status', array($this, 'ajax_get_status'));
        add_action('wp_ajax_mdp_get_logs', array($this, 'ajax_get_logs'));
        add_action('wp_ajax_mdp_clear_logs', array($this, 'ajax_clear_logs'));

        // Handle ZIP download.
        add_action('admin_init', array($this, 'handle_zip_download'));

        // Add settings link to plugins page.
        add_filter('plugin_action_links_' . plugin_basename(MDP_PLUGIN_FILE), array($this, 'add_settings_link'));
    }

    /**
     * Add settings page.
     */
    public function add_menu()
    {
        add_options_page(
            'MarkdownPress',
            'MarkdownPress',
            'manage_options',
            'markdownpress',
            array($this, 'render_page')
        );
    }

    /**
     * Add "Settings" link to the plugins page.
     */
    public function add_settings_link($links)
    {
        if (!current_user_can('manage_options')) return $links;
        $settings_link = '<a href="options-general.php?page=markdownpress">' . __('Settings', 'markdownpress') . '</a>';
        array_unshift($links, $settings_link);
        return $links;
    }

    /**
     * Enqueue admin CSS and JS.
     */
    public function enqueue_assets($hook)
    {
        if ($hook !== 'settings_page_markdownpress') {
            return;
        }
        wp_enqueue_style('mdp-base', MDP_PLUGIN_URL . 'admin/assets/atlas-admin.css', [], MDP_VERSION);
        wp_enqueue_style('mdp-admin', MDP_PLUGIN_URL . 'admin/assets/admin.css', array(), MDP_VERSION);
        wp_enqueue_script('mdp-admin', MDP_PLUGIN_URL . 'admin/assets/admin.js', array('jquery'), MDP_VERSION, true);
        wp_localize_script('mdp-admin', 'mdpAdmin', array(
            'start' => __('Generate Now', 'markdownpress'),
            'empty' => __('No entries yet.', 'markdownpress'),
            'working' => __('Processing...', 'markdownpress'),
            'starting' => __('Starting...', 'markdownpress'),
            'generating' => __('Generating...', 'markdownpress'),
            'done' => __('Done!', 'markdownpress'),
            'error' => __('Error: ', 'markdownpress'),
            'unknown' => __('Unknown error', 'markdownpress'),
            'failed' => __('Request failed. Please try again.', 'markdownpress'),
            'stop' => __('Stop', 'markdownpress'),
            'stopping' => __('Stopping...', 'markdownpress'),
            'stopConfirm' => __('Stop the current generation? You can start again later.', 'markdownpress'),
            'clearConfirm' => __('Delete all cached markdown files? This cannot be undone.', 'markdownpress'),
            'clearLog' => __('Clear all processing logs?', 'markdownpress'),
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('mdp_admin_nonce'),
        ));
    }

    /**
     * Register settings.
     */
    public function register_settings()
    {
        register_setting('mdp_options_group', 'mdp_options', array(
            'sanitize_callback' => array($this, 'sanitize_options'),
        ));
    }

    /**
     * Sanitize options on save.
     */
    public function sanitize_options($input)
    {
        $sanitized = array();

        $sanitized['enabled'] = !empty($input['enabled']);
        $sanitized['source'] = in_array($input['source'] ?? '', array('all', 'sitemap')) ? $input['source'] : 'all';
        $sanitized['post_types'] = array_values(array_intersect(get_post_types(['public'=>true]), array_filter((array)($input['post_types'] ?? []), 'is_string')));
        $sanitized['include_archives'] = mdp_get_options()['include_archives'];
        $sanitized['include_authors'] = !empty($input['include_authors']);
        $sanitized['include_taxonomies'] = !empty($input['include_taxonomies']);
        $sanitized['cron_time'] = is_string($input['cron_time'] ?? null) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $input['cron_time']) ? $input['cron_time'] : '02:00';
        $sanitized['batch_size'] = max(1, min(100, intval($input['batch_size'] ?? 20)));
        $sanitized['batch_delay'] = max(1, min(30, intval($input['batch_delay'] ?? 2)));
        $sanitized['generate_all_md'] = !empty($input['generate_all_md']);
        $sanitized['generate_llms_txt'] = !empty($input['generate_llms_txt']);
        $sanitized['exclude_urls'] = sanitize_textarea_field($input['exclude_urls'] ?? '');
        $sanitized['frontmatter'] = !empty($input['frontmatter']);
        $sanitized['regenerate_on_save'] = !empty($input['regenerate_on_save']);
        $sanitized['content_method'] = in_array($input['content_method'] ?? '', array('filter', 'http', 'both')) ? $input['content_method'] : 'filter';
        $sanitized['append_json_schema'] = $sanitized['content_method'] === 'http' && !empty($input['append_json_schema']);

        if (!$sanitized['post_types']) {
            add_settings_error('mdp_options', 'no_types', __('Select at least one post type.', 'markdownpress'));
            return mdp_get_options();
        }

        return $sanitized;
    }

    /**
     * Render the settings page.
     */
    public function render_page()
    {
        if (!current_user_can('manage_options')) return;
        $options = mdp_get_options();
        $status = MDP_Generator::get_status();
        $all_post_types = get_post_types(array('public' => true), 'objects');
        $cache_size = $this->get_cache_size();
        $cache_files = $this->count_cache_files();
        $next_cron = wp_next_scheduled('mdp_cron_generate');
        $is_processing = MDP_Generator::has_queue();
        ?>
        <div class="wrap mdp-wrap atlas-admin">
            <header class="aa-head"><div><h1>MarkdownPress <small><?php echo esc_html(MDP_VERSION); ?></small></h1>
                <p><?php esc_html_e('Public pages in Markdown and summaries for AI tools.', 'markdownpress'); ?></p>
            </div></header>
            <details open class="aa-section"><summary><span class="dashicons dashicons-chart-bar" aria-hidden="true"></span><?php esc_html_e('Export status', 'markdownpress'); ?></summary><div class="aa-body">
            <!-- Status cards -->
            <div class="mdp-status-cards">
                <div class="mdp-card">
                    <div class="mdp-card-icon dashicons dashicons-media-document"></div>
                    <div class="mdp-card-content">
                        <div class="mdp-card-number">
                            <?php echo esc_html(number_format($cache_files)); ?>
                        </div>
                        <div class="mdp-card-label"><?php esc_html_e('Processed files', 'markdownpress'); ?></div>
                    </div>
                </div>
                <div class="mdp-card">
                    <div class="mdp-card-icon dashicons dashicons-database"></div>
                    <div class="mdp-card-content">
                        <div class="mdp-card-number">
                            <?php echo esc_html(size_format($cache_size)); ?>
                        </div>
                        <div class="mdp-card-label"><?php esc_html_e('Markdown files folder size', 'markdownpress'); ?></div>
                    </div>
                </div>
                <div class="mdp-card">
                    <div class="mdp-card-icon dashicons dashicons-clock"></div>
                    <div class="mdp-card-content">
                        <div class="mdp-card-number">
                            <?php echo esc_html($next_cron ? wp_date('H:i', $next_cron) : '—'); ?>
                        </div>
                        <div class="mdp-card-label"><?php esc_html_e('Next cron run', 'markdownpress'); ?></div>
                    </div>
                </div>
                <div class="mdp-card <?php echo $is_processing ? 'mdp-card-active' : ''; ?>">
                    <div
                        class="mdp-card-icon dashicons dashicons-<?php echo $is_processing ? 'update mdp-spin' : 'yes-alt'; ?>">
                    </div>
                    <div class="mdp-card-content">
                        <div class="mdp-card-number" id="mdp-status-text">
                            <?php echo esc_html($is_processing ? __('Processing...', 'markdownpress') : __('Idle', 'markdownpress')); ?>
                        </div>
                        <div class="mdp-card-label" id="mdp-status-detail">
                            <?php
                            if ($status['total'] > 0) {
                                echo esc_html($status['processed']) . ' / ' . esc_html($status['total']);
                                if ($status['errors'] > 0) {
                                    echo ' (' . esc_html($status['errors']) . ' ' . esc_html__('errors', 'markdownpress') . ')';
                                }
                            }
                            ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Action buttons -->
            <div class="mdp-actions aa-actions">
                <button id="mdp-generate-now" class="button button-primary " <?php disabled($is_processing || !$options['enabled']); ?>>
                    <span class="dashicons dashicons-controls-play"></span>
                    <?php esc_html_e('Generate Now', 'markdownpress'); ?>
                </button>
                <button id="mdp-stop-generation" class="button button-secondary button-stop"
                    style="<?php echo $is_processing ? '' : 'display:none;'; ?>">
                    <span class="dashicons dashicons-controls-pause"></span>
                    <?php esc_html_e('Stop', 'markdownpress'); ?>
                </button>
                <button id="mdp-clear-cache" class="button button-secondary">
                    <span class="dashicons dashicons-trash"></span>
                    <?php esc_html_e('Clear Cache', 'markdownpress'); ?>
                </button>

                <?php if (file_exists(MDP_CACHE_DIR . 'llms.txt')): ?>
                    <a href="<?php echo esc_url(home_url('/llms.txt')); ?>" target="_blank" class="button">
                        <span class="dashicons dashicons-external"></span>
                        <?php esc_html_e('View llms.txt', 'markdownpress'); ?>
                    </a>
                <?php endif; ?>

                <?php if ($cache_files > 0): ?>
                    <?php $download_url = wp_nonce_url(add_query_arg('mdp_download_zip', '1', admin_url('options-general.php?page=markdownpress')), 'mdp_download_zip'); ?>
                    <a href="<?php echo esc_url($download_url); ?>" class="button">
                        <span class="dashicons dashicons-archive"></span>
                        <?php esc_html_e('Download ZIP', 'markdownpress'); ?>
                    </a>
                <?php endif; ?>
            </div>
            <!-- Progress bar -->
            <div id="mdp-progress" class="mdp-progress" style="<?php echo $is_processing ? '' : 'display:none;'; ?>">
                <div class="mdp-progress-bar">
                    <div class="mdp-progress-fill"
                        style="width: <?php echo $status['total'] > 0 ? esc_attr(round($status['processed'] / $status['total'] * 100)) : 0; ?>%">
                    </div>
                </div>
                <div class="mdp-progress-text" id="mdp-progress-text">
                    <?php if ($status['total'] > 0): ?>
                        <?php echo esc_html($status['processed']); ?> /
                        <?php echo esc_html($status['total']); ?>             <?php esc_html_e('pages', 'markdownpress'); ?>
                    <?php endif; ?>
                </div>
            </div>

            </div></details>
            <form method="post" action="options.php" class="mdp-settings-form">
                <?php settings_fields('mdp_options_group'); ?>
                <details open class="aa-section">
                    <summary><span class="dashicons dashicons-admin-settings" aria-hidden="true"></span><?php esc_html_e('Content and visibility', 'markdownpress'); ?></summary>
                    <div class="aa-body">
                        <?php self::toggle('enabled', __('Enable MarkdownPress', 'markdownpress'), __('Serve public content with ?format=markdown or the Accept: text/markdown header.', 'markdownpress'), $options); ?>
                        <label class="aa-row"><strong><?php esc_html_e('Content source', 'markdownpress'); ?></strong>
                            <select name="mdp_options[source]">
                                <option value="sitemap" <?php selected($options['source'], 'sitemap'); ?>><?php esc_html_e('XML sitemap', 'markdownpress'); ?></option>
                                <option value="all" <?php selected($options['source'], 'all'); ?>><?php esc_html_e('All public content', 'markdownpress'); ?></option>
                            </select>
                        </label>
                        <fieldset><legend><?php esc_html_e('Post types', 'markdownpress'); ?></legend>
                        <?php foreach ($all_post_types as $pt) : if (!is_post_type_viewable($pt)) continue; ?>
                            <label><input type="checkbox" name="mdp_options[post_types][]" value="<?php echo esc_attr($pt->name); ?>" <?php checked(in_array($pt->name, $options['post_types'], true)); ?>> <?php echo esc_html($pt->label); ?></label>
                        <?php endforeach; ?>
                        </fieldset>
                        <?php
                        self::toggle('include_taxonomies', __('Category and tag archives', 'markdownpress'), '', $options);
                        self::toggle('include_authors', __('Author archives', 'markdownpress'), '', $options);
                        ?>
                        <label class="mdp-wide"><strong><?php esc_html_e('Excluded URLs', 'markdownpress'); ?></strong>
                            <textarea name="mdp_options[exclude_urls]" rows="4" placeholder="/archive/"><?php echo esc_textarea($options['exclude_urls']); ?></textarea>
                            <span class="description"><?php esc_html_e('Enter one URL fragment per line. Changes to visibility clear existing exports. Run generation again after saving.', 'markdownpress'); ?></span>
                        </label>
                    </div>
                </details>
                <details open class="aa-section">
                    <summary><span class="dashicons dashicons-media-document" aria-hidden="true"></span><?php esc_html_e('Output and rendering', 'markdownpress'); ?></summary>
                    <div class="aa-body">
                        <label class="aa-row"><strong><?php esc_html_e('Rendering method', 'markdownpress'); ?></strong>
                            <select name="mdp_options[content_method]" id="mdp-content-method">
                            <?php foreach (['both'=>__('Filters with HTTP fallback', 'markdownpress'), 'filter'=>__('WordPress filters', 'markdownpress'), 'http'=>__('Public HTML via HTTP', 'markdownpress')] as $value=>$label) : ?>
                                <option value="<?php echo esc_attr($value); ?>" <?php selected($options['content_method'], $value); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                            </select>
                        </label>
                        <?php
                        self::toggle('frontmatter', __('YAML metadata', 'markdownpress'), __('Add a title, URL, dates and terms to each file.', 'markdownpress'), $options);
                        self::toggle('append_json_schema', __('Append JSON-LD', 'markdownpress'), __('Only available with public HTML via HTTP.', 'markdownpress'), $options);
                        self::toggle('generate_all_md', __('Generate _all.md', 'markdownpress'), __('A combined file may be very large.', 'markdownpress'), $options);
                        self::toggle('generate_llms_txt', __('Generate llms.txt and llms-full.txt', 'markdownpress'), __('Publish the site overview and full public export.', 'markdownpress'), $options);
                        ?>
                    </div>
                </details>
                <details class="aa-section">
                    <summary><span class="dashicons dashicons-clock" aria-hidden="true"></span><?php esc_html_e('Schedule and performance', 'markdownpress'); ?></summary>
                    <div class="aa-body">
                        <label class="aa-row"><strong><?php esc_html_e('Daily generation time', 'markdownpress'); ?></strong>
                            <span class="description"><?php echo esc_html(wp_timezone_string()); ?></span>
                            <input type="time" required name="mdp_options[cron_time]" value="<?php echo esc_attr($options['cron_time']); ?>">
                        </label>
                        <?php foreach (['batch_size'=>[__('Pages per batch', 'markdownpress'),100], 'batch_delay'=>[__('Minutes between batches', 'markdownpress'),30]] as $key=>[$label,$max]) : ?>
                            <label class="aa-row"><strong><?php echo esc_html($label); ?></strong>
                                <input type="number" required min="1" max="<?php echo (int)$max; ?>" name="mdp_options[<?php echo esc_attr($key); ?>]" value="<?php echo (int)$options[$key]; ?>">
                            </label>
                        <?php endforeach;
                        self::toggle('regenerate_on_save', __('Regenerate on save', 'markdownpress'), __('Withdrawn pages are removed even when this is off.', 'markdownpress'), $options); ?>
                    </div>
                </details>
                <?php submit_button(__('Save settings', 'markdownpress')); ?>
            </form>
            <details class="aa-section" id="mdp-logs-section">
                <summary><span class="dashicons dashicons-list-view" aria-hidden="true"></span><?php esc_html_e('Storage and logs', 'markdownpress'); ?></summary>
                <div class="aa-body">
                    <p><code><?php echo esc_html(MDP_CACHE_DIR); ?></code></p>
                    <p><?php esc_html_e('Block direct access to this directory on the web server. Remove any old static Markdown redirects.', 'markdownpress'); ?></p>
                    <div class="mdp-actions aa-actions">
                        <button type="button" class="button" id="mdp-refresh-logs"><?php esc_html_e('Refresh log', 'markdownpress'); ?></button>
                        <button type="button" class="button-link-delete" id="mdp-clear-logs"><?php esc_html_e('Clear log', 'markdownpress'); ?></button>
                    </div>
                    <pre id="mdp-logs-container" aria-live="polite"></pre>
                </div>
            </details>
        </div>
        <?php
    }

    private static function toggle($key, $label, $help, $options)
    {
        $schema = $key === 'append_json_schema';
        $disabled = $schema && $options['content_method'] !== 'http';
        ?>
        <label class="aa-row">
            <strong><?php echo esc_html($label); ?></strong>
            <?php if ($help) : ?><span class="description"><?php echo esc_html($help); ?></span><?php endif; ?>
            <input id="mdp-<?php echo esc_attr(str_replace('_','-',$key)); ?>" type="checkbox"
                name="mdp_options[<?php echo esc_attr($key); ?>]" value="1" <?php checked(!$disabled && $options[$key]); disabled($disabled); ?>>
        </label>
        <?php
    }

    /* ───────────────────────────── AJAX Handlers ───────────────────────────── */

    /**
     * AJAX: Start generation now.
     */
    public function ajax_generate_now()
    {
        check_ajax_referer('mdp_admin_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Permission denied', 'markdownpress'), 403);
        }

        if (!mdp_get_options()['enabled']) wp_send_json_error(__('Enable MarkdownPress first.', 'markdownpress'));
        $generator = new MDP_Generator();
        $total = $generator->queue_all();

        // Process first batch immediately.
        $remaining = $generator->process_batch();

        // Schedule subsequent batches.
        if ($remaining > 0 && !wp_next_scheduled('mdp_cron_batch')) {
            wp_schedule_event(time() + 10, 'mdp_batch_interval', 'mdp_cron_batch');
        }

        // If everything was done in one batch, generate summary files.
        if ($remaining === 0) {
            $generator->generate_summary_files();
            $options = mdp_get_options();
            if ($options['generate_llms_txt']) {
                MDP_Llms_Txt::generate();
            }
        }

        wp_send_json_success(array(
            'total' => $total,
            'remaining' => $remaining,
            'status' => MDP_Generator::get_status(),
        ));
    }

    /**
     * AJAX: Stop generation.
     */
    public function ajax_stop_generation()
    {
        check_ajax_referer('mdp_admin_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Permission denied', 'markdownpress'), 403);
        }

        // 1. Clear CRON.
        wp_clear_scheduled_hook('mdp_cron_batch');

        // 2. Delete queue file.
        if (file_exists(MDP_CACHE_DIR . '_queue.json')) {
            wp_delete_file(MDP_CACHE_DIR . '_queue.json');
        }

        // 3. Finalize status.
        if (file_exists(MDP_CACHE_DIR . '_status.json')) {
            $status = json_decode(file_get_contents(MDP_CACHE_DIR . '_status.json'), true);
            $status['finished'] = current_time('mysql');
            file_put_contents(MDP_CACHE_DIR . '_status.json', wp_json_encode($status));
        }

        wp_send_json_success(array('message' => __('Generation stopped.', 'markdownpress')));
    }

    /**
     * AJAX: Clear cache.
     */
    public function ajax_clear_cache()
    {
        check_ajax_referer('mdp_admin_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Permission denied', 'markdownpress'), 403);
        }

        wp_clear_scheduled_hook('mdp_cron_batch');
        MDP_Generator::clear_cache();

        // Queue and status are cleaned as part of clear_cache (they're JSON files in the cache dir).

        wp_send_json_success(array('message' => __('Cache cleared.', 'markdownpress')));
    }

    /**
     * AJAX: Get current generation status.
     */
    public function ajax_get_status()
    {
        check_ajax_referer('mdp_admin_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Permission denied', 'markdownpress'), 403);
        }

        $status = MDP_Generator::get_status();
        $remaining = MDP_Generator::get_queue_count();

        wp_send_json_success(array(
            'status' => $status,
            'remaining' => $remaining,
            'files' => $this->count_cache_files(),
            'size' => size_format($this->get_cache_size()),
        ));
    }

    /**
     * AJAX: Get error logs.
     */
    public function ajax_get_logs()
    {
        check_ajax_referer('mdp_admin_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Permission denied', 'markdownpress'), 403);
        }

        $log_file = MDP_Generator::get_error_log_file();
        if (!file_exists($log_file)) {
            wp_send_json_success(array('logs' => ''));
            return;
        }

        // Return last 1MB of logs at most.
        $logs = file_get_contents($log_file, false, null, max(0, filesize($log_file) - MB_IN_BYTES), MB_IN_BYTES);
        wp_send_json_success(array('logs' => $logs));
    }

    /**
     * AJAX: Clear error logs.
     */
    public function ajax_clear_logs()
    {
        check_ajax_referer('mdp_admin_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Permission denied', 'markdownpress'), 403);
        }

        $log_file = MDP_Generator::get_error_log_file();
        if (file_exists($log_file)) {
            wp_delete_file($log_file);
        }

        wp_send_json_success(array('message' => __('Logs cleared.', 'markdownpress')));
    }

    /* ───────────────────────────── Helpers ───────────────────────────── */

    /**
     * Handle the ZIP download request.
     */
    public function handle_zip_download()
    {
        if (!isset($_GET['mdp_download_zip']) || !current_user_can('manage_options')) {
            return;
        }

        check_admin_referer('mdp_download_zip', '_wpnonce');

        if (!class_exists('ZipArchive')) {
            wp_die(esc_html__('ZipArchive PHP extension is not enabled on your server.', 'markdownpress'));
        }

        $zip_file = tempnam(sys_get_temp_dir(), 'mdp');
        $zip = new ZipArchive();

        if ($zip->open($zip_file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            wp_die(esc_html__('Could not create temporary ZIP file.', 'markdownpress'));
        }

        $root_path = MDP_CACHE_DIR;
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root_path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($files as $name => $file) {
            if ($file->isFile() && !$file->isLink() && in_array($file->getFilename(), ['index.md','_all.md','_sitemap.md','llms.txt','llms-full.txt'], true)) {
                $file_path = $file->getRealPath();
                $relative_path = substr($file_path, strlen($root_path));
                $zip->addFile($file_path, $relative_path);
            }
        }

        if (!$zip->numFiles) {
            $zip->close();
            if (is_file($zip_file)) wp_delete_file($zip_file);
            wp_die(esc_html__('No exports available.', 'markdownpress'));
        }
        $zip->close();

        // Serve the file.
        $filename = 'markdown-cache-' . wp_date('Y-m-d') . '.zip';
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . esc_attr($filename) . '"');
        header('Content-Length: ' . filesize($zip_file));
        header('Pragma: no-cache');
        header('Expires: 0');

        // Note: Using direct readfile/unlink for temp download as WP_Filesystem
        // is overkill for serving a single temporary system file to header.
        readfile($zip_file);
        wp_delete_file($zip_file);
        exit;
    }

    /**
     * Get total markdown files directory size in bytes.
     */
    private function get_cache_size()
    {
        if (!file_exists(MDP_CACHE_DIR)) {
            return 0;
        }
        $size = 0;
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(MDP_CACHE_DIR, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            $size += $file->getSize();
        }
        return $size;
    }

    /**
     * Count total .md files in cache.
     */
    private function count_cache_files()
    {
        if (!file_exists(MDP_CACHE_DIR)) {
            return 0;
        }
        $count = 0;
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(MDP_CACHE_DIR, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            if (preg_match('/\.(md|txt)$/i', $file->getFilename())) {
                $count++;
            }
        }
        return $count;
    }
}
