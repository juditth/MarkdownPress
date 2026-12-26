<?php
/** Retire the v1 static shortcut. Public visibility must be checked by WordPress. */
defined('ABSPATH') || exit;

final class MDP_Htaccess
{
    public static function protect()
    {
        self::remove_rules();
        if (is_link(untrailingslashit(MDP_CACHE_DIR)) || !wp_mkdir_p(MDP_CACHE_DIR)) return;
        $file = MDP_CACHE_DIR . '.htaccess';
        if (is_link($file)) return;
        if (!is_file($file) || trim((string) file_get_contents($file)) === 'Options -Indexes') {
            file_put_contents($file, "Require all denied\n", LOCK_EX);
        }
    }

    public static function remove_rules()
    {
        $file = ABSPATH . '.htaccess';
        if (is_link($file)) return;
        if (!is_file($file) || !is_readable($file) || !is_writable($file)) return;
        $before = file_get_contents($file);
        if (!$before || !str_contains($before, '# BEGIN MarkdownPress')) return;
        $after = preg_replace('/^# BEGIN MarkdownPress[ \t]*\r?\n.*?^# END MarkdownPress[ \t]*\r?\n?/ms', '', $before);
        if (is_string($after) && $before !== $after) file_put_contents($file, $after, LOCK_EX);
    }
}
