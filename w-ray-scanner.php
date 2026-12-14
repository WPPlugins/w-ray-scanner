<?php
/**
 * Plugin Name: W-Ray Scanner
 * Plugin URI: https://dahai.com.tr
 * Description: WordPress SEO, WooCommerce & AI GEO diagnostic X-ray. Audits Rank Math scores, keyword density, H1/URL/Intro/Meta placement, unlinked posts, internal/external links, WebP/Alt-text issues, and optionally serves virtual llms.txt and robots.txt rules without modifying your posts.
 * Version: 1.4.6
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: W-Ray
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: w-ray-scanner
 */

if (!defined('ABSPATH')) {
    exit;
}

class W_Ray_Plugin {
    const VERSION         = '1.4.6';
    const OPTION_STATS    = 'wray_bot_stats';
    const OPTION_URL_HITS = 'wray_bot_url_hits';
    const OPTION_SETTINGS = 'wray_settings';
    const TRANSIENT_TTL   = 600; // 10 minutes

    public static function get_settings() {
        $defaults = [
            'wray_lang'       => '',
            'enable_blog_tab'   => 1,
            'enable_pages_tab'  => 1,
            'enable_woo_tab'    => 1,
            'excluded_page_ids' => '',
            'enable_llms'     => 0,
            'enable_robots'   => 0,
            'enable_bot_log'  => 0,
            'brand_summary'   => '',
        ];

        $saved = get_option(self::OPTION_SETTINGS, null);
        if ($saved === null) {
            // Migrate legacy v1.x settings if present
            $legacy = get_option('seogeo_settings', null);
            if (is_array($legacy)) {
                $legacy['wray_lang'] = 'tr';
                update_option(self::OPTION_SETTINGS, array_merge($defaults, $legacy), false);
                $saved = get_option(self::OPTION_SETTINGS, []);
            } else {
                $saved = [];
            }
        }
        if (!is_array($saved)) {
            $saved = [];
        }
        return array_merge($defaults, $saved);
    }

    private static function is_tr() {
        $s = self::get_settings();
        if (!empty($s['wray_lang'])) {
            return $s['wray_lang'] === 'tr';
        }
        return (strpos(strtolower((string)get_locale()), 'tr') === 0);
    }

    private static function t($en, $tr) {
        return self::is_tr() ? $tr : $en;
    }

    public static function init() {
        register_activation_hook(__FILE__, [__CLASS__, 'on_activate']);

        $s = self::get_settings();

        if (!empty($s['enable_robots'])) {
            add_filter('robots_txt', [__CLASS__, 'filter_robots_txt'], 99, 2);
        }
        if (!empty($s['enable_llms'])) {
            add_action('template_redirect', [__CLASS__, 'serve_virtual_llms'], 0);
            add_action('template_redirect', [__CLASS__, 'handle_markdown_endpoint'], 1);
            add_action('wp_head', [__CLASS__, 'add_head_links'], 5);
        }
        if (!empty($s['enable_bot_log'])) {
            add_action('template_redirect', [__CLASS__, 'log_ai_bot_visit'], 2);
        }

        add_action('save_post', [__CLASS__, 'invalidate_caches']);
        add_action('deleted_post', [__CLASS__, 'invalidate_caches']);
        add_action('edited_term', [__CLASS__, 'invalidate_caches']);
        add_action('created_term', [__CLASS__, 'invalidate_caches']);
        add_action('delete_term', [__CLASS__, 'invalidate_caches']);
        add_action('admin_menu', [__CLASS__, 'add_admin_menu']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin_assets']);
        add_action('admin_init', [__CLASS__, 'handle_actions']);
    }

    public static function enqueue_admin_assets($hook) {
        if ($hook !== 'toplevel_page_w-ray') {
            return;
        }
        wp_register_style('wray-admin-style', false, [], self::VERSION);
        wp_enqueue_style('wray-admin-style');
        wp_add_inline_style('wray-admin-style', '.wray-only-errors .wray-ok-pill { display:none !important; }');

        wp_register_script('wray-admin-script', false, [], self::VERSION, true);
        wp_enqueue_script('wray-admin-script');
        wp_localize_script('wray-admin-script', 'wrayAdminData', [
            'copied' => self::t('Copied!', 'Kopyalandı!'),
        ]);
        $inline_js = "document.addEventListener('click', function(e){
            const layerBtn = e.target.closest('.wray-copy-layer');
            if (layerBtn && navigator.clipboard) {
                navigator.clipboard.writeText(layerBtn.dataset.layer || '').then(function(){
                    const orig = layerBtn.textContent;
                    layerBtn.textContent = '\u2705 ' + (window.wrayAdminData ? window.wrayAdminData.copied : 'Copied!');
                    setTimeout(function(){ layerBtn.textContent = orig; }, 1600);
                });
                return;
            }
            const copyBtn = e.target.closest('#wray-copy-prompt');
            const src = document.getElementById('wray-prompt-src');
            if (copyBtn && src && navigator.clipboard) {
                navigator.clipboard.writeText(src.value).then(function(){
                    const orig = copyBtn.textContent;
                    copyBtn.textContent = '\u2705 ' + (window.wrayAdminData ? window.wrayAdminData.copied : 'Copied!');
                    setTimeout(function(){ copyBtn.textContent = orig; }, 1800);
                });
            }
        });";
        wp_add_inline_script('wray-admin-script', $inline_js);
    }

    public static function on_activate() {
        self::invalidate_caches();
        flush_rewrite_rules();
    }

    public static function invalidate_caches() {
        delete_transient('wray_cache_post');
        delete_transient('wray_cache_page');
        delete_transient('wray_cache_product');
    }

    public static function filter_robots_txt($output, $public) {
        if ('0' == $public) {
            return $output;
        }
        $ai_bots = [
            'GPTBot',
            'OAI-SearchBot',
            'ChatGPT-User',
            'Google-Extended',
            'PerplexityBot',
            'Perplexity-User',
            'ClaudeBot',
            'Claude-Web',
            'anthropic-ai',
            'Applebot-Extended',
        ];
        $extra = "\n# W-Ray — AI Bot Permissions\n";
        $added = false;
        foreach ($ai_bots as $bot) {
            if (stripos($output, "User-agent: {$bot}") === false) {
                $extra .= "User-agent: {$bot}\nAllow: /\n\n";
                $added = true;
            }
        }
        $llms_url = home_url('/llms.txt');
        if (stripos($output, 'llms.txt') === false) {
            $extra .= "LLMs-Txt: {$llms_url}\n";
            $added = true;
        }
        return $added ? ($output . $extra) : $output;
    }

    public static function serve_virtual_llms() {
        if (empty($_SERVER['REQUEST_URI'])) {
            return;
        }
        $req_raw = sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI']));
        $path = wp_parse_url($req_raw, PHP_URL_PATH);
        if (!$path) {
            return;
        }
        $trimmed = trim($path, '/');
        if ($trimmed !== 'llms.txt' && $trimmed !== 'llms-full.txt') {
            return;
        }

        $content = self::build_llms_content($trimmed === 'llms-full.txt');
        status_header(200);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex');
        echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text markdown output
        exit;
    }

    private static function render_public_content($post) {
        if (!$post || post_password_required($post) || $post->post_status !== 'publish') {
            return '';
        }
        $rendered = apply_filters('the_content', (string) $post->post_content);
        return preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', (string) $rendered);
    }

    private static function build_llms_content($full_mode = false) {
        $s = self::get_settings();
        $site_name = get_bloginfo('name');
        $site_desc = get_bloginfo('description');
        $brand_summary = trim((string)$s['brand_summary']);

        if (!$full_mode) {
            $out = "# {$site_name}\n\n";
            if ($brand_summary !== '') {
                $out .= "> {$brand_summary}\n\n";
            } elseif ($site_desc !== '') {
                $out .= "> {$site_desc}\n\n";
            }
            $out .= self::t(
                "This file is an automatically generated content index for AI assistants and search engines.\n\n",
                "Bu dosya, yapay zeka sistemleri ve arama motorları için otomatik oluşturulmuş güncel içerik özetidir.\n\n"
            );

            if (class_exists('WooCommerce')) {
                $products = get_posts([
                    'post_type'        => 'product',
                    'post_status'      => 'publish',
                    'has_password'     => false,
                    'numberposts'      => 100,
                    'orderby'          => 'date',
                    'order'            => 'DESC',
                        ]);
                if (!empty($products)) {
                    $out .= '## ' . self::t('Products', 'Ürünler') . "\n\n";
                    foreach ($products as $pr) {
                        $url = get_permalink($pr->ID);
                        $price = get_post_meta($pr->ID, '_price', true);
                        $stock = get_post_meta($pr->ID, '_stock_status', true);
                        $stock_txt = ($stock === 'outofstock') ? self::t('Out of stock', 'Tükendi') : self::t('In stock', 'Stokta');
                        $price_txt = $price !== '' ? "{$price} | {$stock_txt}" : $stock_txt;
                        $rendered = self::render_public_content($pr);
                        $excerpt = wp_strip_all_tags($pr->post_excerpt ?: wp_trim_words(wp_strip_all_tags($rendered), 25));
                        $out .= "- [{$pr->post_title}]({$url}) ({$price_txt}): {$excerpt}\n";
                    }
                    $out .= "\n";
                }
            }

            $posts = get_posts([
                'post_type'        => 'post',
                'post_status'      => 'publish',
                'has_password'     => false,
                'numberposts'      => 100,
                'orderby'          => 'date',
                'order'            => 'DESC',
                ]);
            if (!empty($posts)) {
                $out .= '## ' . self::t('Guides & Articles', 'Rehber ve Makaleler') . "\n\n";
                foreach ($posts as $p) {
                    $url = get_permalink($p->ID);
                    $rendered = self::render_public_content($p);
                    $excerpt = wp_strip_all_tags($p->post_excerpt ?: wp_trim_words(wp_strip_all_tags($rendered), 30));
                    $out .= "- [{$p->post_title}]({$url}): {$excerpt}\n";
                }
                $out .= "\n";
            }

            $exclude_slugs = ['sepet', 'cart', 'odeme', 'checkout', 'hesabim', 'my-account', 'favorilerim', 'wishlist'];
            $pages = get_posts([
                'post_type'        => 'page',
                'post_status'      => 'publish',
                'has_password'     => false,
                'numberposts'      => 30,
                ]);
            $valid_pages = [];
            foreach ($pages as $pg) {
                if (!in_array(strtolower($pg->post_name), $exclude_slugs, true)) {
                    $valid_pages[] = $pg;
                }
            }
            if (!empty($valid_pages)) {
                $out .= '## ' . self::t('Pages', 'Sayfalar') . "\n\n";
                foreach ($valid_pages as $pg) {
                    $url = get_permalink($pg->ID);
                    $rendered = self::render_public_content($pg);
                    $excerpt = wp_strip_all_tags($pg->post_excerpt ?: wp_trim_words(wp_strip_all_tags($rendered), 20));
                    $out .= "- [{$pg->post_title}]({$url}): {$excerpt}\n";
                }
            }
            return $out;
        }

        // Full mode
        $full = "# {$site_name} — " . self::t('Full Content Index', 'Tam İçerik Dökümü') . "\n\n";
        if ($brand_summary !== '') {
            $full .= "> {$brand_summary}\n\n";
        } elseif ($site_desc !== '') {
            $full .= "> {$site_desc}\n\n";
        }
        $posts = get_posts([
            'post_type'        => class_exists('WooCommerce') ? ['post', 'product'] : 'post',
            'post_status'      => 'publish',
            'has_password'     => false,
            'numberposts'      => 100,
            'orderby'          => 'date',
            'order'            => 'DESC',
        ]);
        foreach ($posts as $p) {
            $url = get_permalink($p->ID);
            $clean_body = trim(wp_strip_all_tags(self::render_public_content($p)));
            $full .= "## {$p->post_title}\n\n- URL: {$url}\n- Date: {$p->post_date}\n\n{$clean_body}\n\n---\n\n";
        }
        return $full;
    }

    public static function add_head_links() {
        echo '<link rel="alternate" type="text/plain" href="' . esc_url(home_url('/llms.txt')) . '" title="LLMs.txt" />' . "\n";
        if (is_singular()) {
            $md_url = add_query_arg('format', 'md', get_permalink());
            echo '<link rel="alternate" type="text/markdown" href="' . esc_url($md_url) . '" title="Markdown" />' . "\n";
        }
    }

    public static function handle_markdown_endpoint() {
        $fmt = isset($_GET['format']) ? sanitize_key(wp_unslash($_GET['format'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($fmt !== 'md' || !is_singular()) {
            return;
        }
        global $post;
        if (!$post || post_password_required($post) || $post->post_status !== 'publish') {
            return;
        }
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
        }
        header('Content-Type: text/markdown; charset=utf-8');
        header('Cache-Control: no-cache, must-revalidate');
        $url = get_permalink($post->ID);
        $title = wp_strip_all_tags($post->post_title);
        $body = self::render_public_content($post);
        $body = preg_replace('/<h2[^>]*>(.*?)<\/h2>/is', "\n## $1\n", $body);
        $body = preg_replace('/<h3[^>]*>(.*?)<\/h3>/is', "\n### $1\n", $body);
        $body = preg_replace('/<li[^>]*>(.*?)<\/li>/is', "- $1\n", $body);
        $body = wp_strip_all_tags($body);
        $body = preg_replace("/\n{3,}/", "\n\n", trim($body));

        echo "# {$title}\n\nURL: {$url}\nDate: {$post->post_date}\n\n{$body}\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/markdown response
        exit;
    }

    private static function get_bot_stats() {
        $stats = get_option(self::OPTION_STATS, null);
        if ($stats === null) {
            $legacy = get_option('geo_master_bot_stats', []);
            if (is_array($legacy) && !empty($legacy)) {
                $migrated = [];
                if (isset($legacy['counts']) && is_array($legacy['counts'])) {
                    foreach ($legacy['counts'] as $b => $cnt) {
                        $migrated[$b] = ['count' => (int)$cnt, 'last_seen' => current_time('mysql')];
                    }
                } else {
                    $migrated = $legacy;
                }
                update_option(self::OPTION_STATS, $migrated, false);
                return $migrated;
            }
            return [];
        }
        return is_array($stats) ? $stats : [];
    }

    private static function get_url_hits() {
        $hits = get_option(self::OPTION_URL_HITS, null);
        if ($hits === null) {
            $legacy = get_option('seogeo_bot_url_hits', []);
            if (is_array($legacy) && !empty($legacy)) {
                update_option(self::OPTION_URL_HITS, $legacy, false);
                return $legacy;
            }
            return [];
        }
        return is_array($hits) ? $hits : [];
    }

    public static function log_ai_bot_visit() {
        if (is_admin() || empty($_SERVER['HTTP_USER_AGENT'])) {
            return;
        }
        $ua = sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT']));
        $known = [
            'GPTBot'            => 'OpenAI GPTBot',
            'OAI-SearchBot'     => 'OpenAI SearchBot',
            'ChatGPT-User'      => 'ChatGPT User',
            'PerplexityBot'     => 'PerplexityBot',
            'ClaudeBot'         => 'Anthropic ClaudeBot',
            'Claude-Web'        => 'Claude-Web',
            'Google-Extended'   => 'Google Gemini',
            'Applebot-Extended' => 'Apple AI',
        ];
        foreach ($known as $sig => $label) {
            if (stripos($ua, $sig) !== false) {
                $stats = self::get_bot_stats();
                if (!isset($stats[$label])) {
                    $stats[$label] = ['count' => 0, 'last_seen' => ''];
                }
                $stats[$label]['count']++;
                $stats[$label]['last_seen'] = current_time('mysql');
                update_option(self::OPTION_STATS, $stats, false);

                $req_raw = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '/';
                $req_uri = wp_parse_url($req_raw, PHP_URL_PATH) ?: '/';
                $hits = self::get_url_hits();
                if (!isset($hits[$req_uri])) {
                    $hits[$req_uri] = 0;
                }
                $hits[$req_uri]++;
                if (count($hits) > 150) {
                    arsort($hits);
                    $hits = array_slice($hits, 0, 100, true);
                }
                update_option(self::OPTION_URL_HITS, $hits, false);
                break;
            }
        }
    }

    private static function analyze_images($post_id, $html) {
        $has_featured = has_post_thumbnail($post_id);
        $non_webp = [];
        $missing_alt = [];

        if ($has_featured) {
            $thumb_id = get_post_thumbnail_id($post_id);
            $thumb_url = wp_get_attachment_url($thumb_id);
            $ext = strtolower(pathinfo((string)wp_parse_url((string)$thumb_url, PHP_URL_PATH), PATHINFO_EXTENSION));
            if ($ext && !in_array($ext, ['webp', 'avif'], true)) {
                $non_webp[] = self::t('Featured', 'Öne Çıkan') . " (.{$ext})";
            }
            $thumb_alt = trim((string)get_post_meta($thumb_id, '_wp_attachment_image_alt', true));
            if ($thumb_alt === '') {
                $missing_alt[] = self::t('Featured', 'Öne Çıkan');
            }
        }

        if (preg_match_all('/<img\b[^>]*>/i', $html, $img_matches)) {
            foreach ($img_matches[0] as $i => $img_tag) {
                if (preg_match('/src=([\'"])([^\'"]+)\1/i', $img_tag, $sm)) {
                    $ext = strtolower(pathinfo((string)wp_parse_url($sm[2], PHP_URL_PATH), PATHINFO_EXTENSION));
                    if ($ext && !in_array($ext, ['webp', 'avif'], true)) {
                        $non_webp[] = self::t('Content #', 'İçerik #') . ($i + 1) . " (.{$ext})";
                    }
                }
                $alt_val = '';
                if (preg_match('/alt=([\'"])(.*?)\1/i', $img_tag, $am)) {
                    $alt_val = trim($am[2]);
                }
                if ($alt_val === '') {
                    $missing_alt[] = self::t('Content #', 'İçerik #') . ($i + 1);
                }
            }
        }

        return [
            'has_featured' => $has_featured,
            'non_webp'     => array_values(array_unique($non_webp)),
            'missing_alt'  => array_values(array_unique($missing_alt)),
        ];
    }

    private static function collect_rows($post_type = 'post', $force_refresh = false) {
        $cache_key = 'wray_cache_' . sanitize_key($post_type);
        if (!$force_refresh) {
            $cached = get_transient($cache_key);
            if (is_array($cached) && count($cached) === 2) {
                return $cached;
            }
        }

        $posts = get_posts([
            'post_type'        => $post_type,
            'post_status'      => ['publish', 'future', 'draft'],
            'numberposts'            => 300,
            'no_found_rows'          => true,
            'update_post_term_cache' => false,
            'orderby'                => 'date',
            'order'                  => 'DESC',
        ]);

        $site_host = wp_parse_url(home_url(), PHP_URL_HOST);
        $rows = [];
        $kw_counts = [];
        $incoming_map = [];

        $s = self::get_settings();
        $excluded_ids = array_filter(array_map('intval', explode(',', (string)($s['excluded_page_ids'] ?? ''))));
        $wc_sys_ids = [];
        if ($post_type === 'page' && function_exists('wc_get_page_id')) {
            foreach (['cart', 'checkout', 'myaccount', 'shop', 'terms'] as $wc_pg) {
                $pid = (int)wc_get_page_id($wc_pg);
                if ($pid > 0) $wc_sys_ids[] = $pid;
            }
        }

        foreach ($posts as $p) {
            if ($post_type === 'page') {
                if (in_array((int)$p->ID, $excluded_ids, true) || in_array((int)$p->ID, $wc_sys_ids, true)) {
                    continue;
                }
                $robots = get_post_meta($p->ID, 'rank_math_robots', true);
                if ((is_array($robots) && in_array('noindex', $robots, true)) || (is_string($robots) && stripos($robots, 'noindex') !== false)) {
                    continue;
                }
                $pg_slug = mb_strtolower((string)$p->post_name, 'UTF-8');
                if (in_array($pg_slug, ['sepet', 'odeme', 'hesabim', 'favorilerim', 'cart', 'checkout', 'my-account', 'wishlist'], true)) {
                    continue;
                }
            }
            $kw = trim((string)get_post_meta($p->ID, 'rank_math_focus_keyword', true));
            $primary_kw = $kw !== '' ? trim(explode(',', $kw)[0]) : '';
            $norm = mb_strtolower($primary_kw, 'UTF-8');
            if ($norm !== '' && $p->post_status === 'publish') {
                $kw_counts[$norm] = isset($kw_counts[$norm]) ? ($kw_counts[$norm] + 1) : 1;
            }

            $seo_score = get_post_meta($p->ID, 'rank_math_seo_score', true);
            $seo_score = ($seo_score !== '' && is_numeric($seo_score)) ? (int)$seo_score : null;
            $meta_title = trim((string)get_post_meta($p->ID, 'rank_math_title', true));
            $eff_title = $meta_title !== '' ? $meta_title : $p->post_title;
            $meta_desc = trim((string)get_post_meta($p->ID, 'rank_math_description', true));

            $plain = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags(strip_shortcodes($p->post_content))));
            $words = $plain !== '' ? count(preg_split('/\s+/u', $plain, -1, PREG_SPLIT_NO_EMPTY)) : 0;

            $kw_occurrences = 0;
            $density = 0.0;
            $in_h1 = false; $in_url = false; $in_intro = false; $in_meta = false;

            if ($primary_kw !== '' && $words > 0) {
                $tr_lower = function ($str) {
                    return mb_strtolower(str_replace(['İ', 'I'], ['i', 'ı'], (string)$str), 'UTF-8');
                };
                $kw_l = $tr_lower($primary_kw);
                preg_match_all('/(?<!\p{L})' . preg_quote($primary_kw, '/') . '(?!\p{L})/iu', $plain, $m);
                $kw_occurrences = count($m[0]);
                $density = round(($kw_occurrences / $words) * 100, 2);

                $in_h1 = (mb_strpos($tr_lower($p->post_title), $kw_l, 0, 'UTF-8') !== false);
                if (!$in_h1 && preg_match_all('/<h1\b[^>]*>(.*?)<\/h1>/is', $p->post_content, $h1m)) {
                    foreach ($h1m[1] as $h1_inner) {
                        if (mb_strpos($tr_lower(wp_strip_all_tags($h1_inner)), $kw_l, 0, 'UTF-8') !== false) {
                            $in_h1 = true;
                            break;
                        }
                    }
                }
                $kw_slug = sanitize_title($primary_kw);
                $in_url = ($kw_slug !== '' && stripos($p->post_name, $kw_slug) !== false);
                $intro_words = implode(' ', array_slice(preg_split('/\s+/u', $plain, -1, PREG_SPLIT_NO_EMPTY), 0, 100));
                $in_intro = (mb_strpos($tr_lower($intro_words), $kw_l, 0, 'UTF-8') !== false);
                $in_meta = ($meta_desc !== '' && mb_strpos($tr_lower($meta_desc), $kw_l, 0, 'UTF-8') !== false);
            }

            $permalink = get_permalink($p->ID);
            $own_path = rtrim((string)wp_parse_url($permalink, PHP_URL_PATH), '/') ?: '/';

            $internal_links = [];
            $external_links = [];
            $seen_int_urls = [];
            $dup_links = false;

            if (preg_match_all('/<a\b[^>]*href=([\'"])([^\'"]+)\1[^>]*>(.*?)<\/a>/is', $p->post_content, $lm, PREG_SET_ORDER)) {
                foreach ($lm as $link) {
                    $href = trim($link[2]);
                    if ($href === '' || strpos($href, '#') === 0 || strpos($href, 'mailto:') === 0 || strpos($href, 'tel:') === 0) {
                        continue;
                    }
                    $anchor = trim(wp_strip_all_tags($link[3]));
                    $l_host = wp_parse_url($href, PHP_URL_HOST);
                    $is_int = (!$l_host || strcasecmp($l_host, (string)$site_host) === 0);

                    if ($is_int) {
                        $t_path = rtrim((string)wp_parse_url($href, PHP_URL_PATH), '/') ?: '/';
                        if (isset($seen_int_urls[$t_path])) {
                            $dup_links = true;
                        }
                        $seen_int_urls[$t_path] = true;
                        $internal_links[] = ['url' => $href, 'path' => $t_path, 'anchor' => $anchor ?: $href];

                        if ($p->post_status === 'publish') {
                            if (!isset($incoming_map[$t_path])) {
                                $incoming_map[$t_path] = [];
                            }
                            $incoming_map[$t_path][] = [
                                'id'     => $p->ID,
                                'title'  => $p->post_title,
                                'url'    => $permalink,
                                'anchor' => $anchor ?: $href,
                            ];
                        }
                    } else {
                        $external_links[] = ['url' => $href, 'anchor' => $anchor ?: $href];
                    }
                }
            }

            $img_info = self::analyze_images($p->ID, $p->post_content);

            $cats = [];
            $tags = [];
            $price = '';
            $stock = '';
            if ($post_type === 'product') {
                $term_cats = wp_get_post_terms($p->ID, 'product_cat', ['fields' => 'names']);
                $cats = is_array($term_cats) ? $term_cats : [];
                $term_tags = wp_get_post_terms($p->ID, 'product_tag', ['fields' => 'names']);
                $tags = is_array($term_tags) ? $term_tags : [];
                $price = (string)get_post_meta($p->ID, '_price', true);
                $stock = (string)get_post_meta($p->ID, '_stock_status', true);
            } else {
                $term_cats = wp_get_post_terms($p->ID, 'category', ['fields' => 'names']);
                $cats = is_array($term_cats) ? $term_cats : [];
            }

            $issues = [];
            if ($primary_kw === '') {
                $issues[] = self::t('Focus Keyword Empty', 'Odak Kelime Boş');
            } elseif ($density < 0.5) {
                $issues[] = self::t("Low Density ({$density}%)", "Düşük Yoğunluk (%{$density})");
            } elseif ($density > 2.5) {
                $issues[] = self::t("High Density ({$density}%)", "Yüksek Yoğunluk (%{$density})");
            }
            if ($post_type === 'product' && $words < 250) {
                $issues[] = self::t("Weak Description ({$words} w)", "Zayıf Açıklama ({$words} klm)");
            }
            if ($post_type !== 'page' && !$img_info['has_featured']) {
                $issues[] = self::t('No Featured Image', 'Öne Çıkan Görsel Yok');
            }
            if (!empty($img_info['non_webp'])) {
                $issues[] = self::t('Non-WebP Image', 'WebP Olmayan Resim');
            }
            if (!empty($img_info['missing_alt'])) {
                $issues[] = self::t('Empty Alt Text', 'Alt Etiketi Boş');
            }
            if ($dup_links) {
                $issues[] = self::t('Duplicate Link', 'Mükerrer Link');
            }

            $rows[] = [
                'id'             => $p->ID,
                'title'          => $p->post_title,
                'eff_title_len'  => mb_strlen($eff_title, 'UTF-8'),
                'meta_desc_len'  => mb_strlen($meta_desc, 'UTF-8'),
                'url'            => $permalink,
                'own_path'       => $own_path,
                'status'         => $p->post_status,
                'date'           => substr($p->post_date, 0, 10),
                'kw'             => $kw,
                'primary_kw'     => $primary_kw,
                'norm_kw'        => $norm,
                'seo_score'      => $seo_score,
                'words'          => $words,
                'kw_count'       => $kw_occurrences,
                'density'        => $density,
                'in_h1'          => $in_h1,
                'in_url'         => $in_url,
                'in_intro'       => $in_intro,
                'in_meta'        => $in_meta,
                'internal_links' => $internal_links,
                'external_links' => $external_links,
                'has_faq'        => (strpos($p->post_content, 'FAQPage') !== false || strpos($p->post_content, 'rank-math/faq-block') !== false || strpos($p->post_content, 'yoast/faq-block') !== false),
                'has_tbl'        => (strpos($p->post_content, '<table') !== false),
                'img'            => $img_info,
                'cats'           => $cats,
                'tags'           => $tags,
                'price'          => $price,
                'stock'          => $stock,
                'issues'         => $issues,
                'edit_link'      => get_edit_post_link($p->ID, 'raw'),
            ];
        }

        if ($post_type === 'product' || $post_type === 'page') {
            $blog_posts = get_posts([
                'post_type'              => 'post',
                'post_status'            => 'publish',
                'numberposts'            => 300,
                'no_found_rows'          => true,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
                ]);
            foreach ($blog_posts as $bp) {
                if (preg_match_all('/<a\b[^>]*href=([\'"])([^\'"]+)\1[^>]*>(.*?)<\/a>/is', $bp->post_content, $lm, PREG_SET_ORDER)) {
                    $b_url = get_permalink($bp->ID);
                    foreach ($lm as $link) {
                        $href = trim($link[2]);
                        $l_host = wp_parse_url($href, PHP_URL_HOST);
                        if (!$l_host || strcasecmp($l_host, (string)$site_host) === 0) {
                            $t_path = rtrim((string)wp_parse_url($href, PHP_URL_PATH), '/') ?: '/';
                            if (!isset($incoming_map[$t_path])) {
                                $incoming_map[$t_path] = [];
                            }
                            $incoming_map[$t_path][] = [
                                'id'     => $bp->ID,
                                'title'  => $bp->post_title,
                                'url'    => $b_url,
                                'anchor' => trim(wp_strip_all_tags($link[3])) ?: $href,
                            ];
                        }
                    }
                }
            }
        }

        foreach ($rows as &$r) {
            $inc = isset($incoming_map[$r['own_path']]) ? $incoming_map[$r['own_path']] : [];
            $filtered_inc = [];
            foreach ($inc as $item) {
                if ((int)$item['id'] !== (int)$r['id']) {
                    $filtered_inc[] = $item;
                }
            }
            $r['incoming_links'] = $filtered_inc;
            $privacy_id = (int)get_option('wp_page_for_privacy_policy');
            $is_legal_page = ($post_type === 'page' && (
                ($privacy_id > 0 && (int)$r['id'] === $privacy_id) ||
                preg_match('/(gizlilik|mesafeli|cerez|kvkk|sozlesme|kullanim-kosullari|teslimat-ve-iade|privacy|terms|cookie|refund|shipping|return|legal|disclaimer|gdpr)/i', (string)$r['own_path'])
            ));
            if (empty($filtered_inc) && $r['status'] === 'publish' && !$is_legal_page) {
                $r['issues'][] = ($post_type === 'product')
                    ? self::t('Unlinked Product (0 Guides)', 'Linksiz Ürün (0 Rehber)')
                    : self::t('Unlinked Post (0 Incoming)', 'Linksiz Yazı (0 Gelen)');
            }
        }
        unset($r);

        $result = [$rows, $kw_counts];
        set_transient($cache_key, $result, self::TRANSIENT_TTL);
        return $result;
    }

    private static function collect_category_issues($taxonomy, $post_kw_counts = []) {
        $terms = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false]);
        if (is_wp_error($terms) || empty($terms)) {
            return [];
        }
        $issues = [];
        foreach ($terms as $t) {
            $kw = trim((string)get_term_meta($t->term_id, 'rank_math_focus_keyword', true));
            $desc = trim((string)get_term_meta($t->term_id, 'rank_math_description', true));
            $score = get_term_meta($t->term_id, 'rank_math_seo_score', true);
            $term_desc = trim((string)$t->description);
            $norm = mb_strtolower(trim(explode(',', $kw)[0]), 'UTF-8');

            $errs = [];
            if ($kw === '') {
                $errs[] = self::t('Focus Keyword Empty', 'Odak Kelime Boş');
            } elseif ($norm !== '' && isset($post_kw_counts[$norm])) {
                $errs[] = self::t('Keyword Conflict with Post', 'Yazı ile Kelime Çakışması');
            }
            if ($desc === '') {
                $errs[] = self::t('Meta Description Empty', 'Meta Açıklama Boş');
            }
            if ($term_desc === '') {
                $errs[] = self::t('Category Description Empty', 'Kategori Tanıtım Metni Boş');
            }

            if (!empty($errs)) {
                $issues[] = [
                    'id'        => $t->term_id,
                    'name'      => $t->name,
                    'count'     => $t->count,
                    'kw'        => $kw,
                    'score'     => ($score !== '' && is_numeric($score)) ? (int)$score : null,
                    'edit_link' => get_edit_term_link($t->term_id, $taxonomy),
                    'errs'      => $errs,
                ];
            }
        }
        return $issues;
    }

    public static function add_admin_menu() {
        add_menu_page(
            'W-Ray Scanner',
            'W-Ray Scanner',
            'manage_options',
            'w-ray',
            [__CLASS__, 'render_admin_page'],
            'dashicons-visibility',
            65
        );
    }

    public static function handle_actions() {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (isset($_POST['wray_save_lang']) && check_admin_referer('wray_lang_nonce')) {
            $lang = isset($_POST['wray_lang']) ? sanitize_key(wp_unslash($_POST['wray_lang'])) : 'en';
            $s = self::get_settings();
            $s['wray_lang'] = ($lang === 'tr') ? 'tr' : 'en';
            update_option(self::OPTION_SETTINGS, $s, false);
            self::invalidate_caches();
            wp_safe_redirect(admin_url('admin.php?page=w-ray'));
            exit;
        }

        if (isset($_POST['wray_toggle_geo']) && check_admin_referer('wray_toggle_geo_nonce')) {
            $s = self::get_settings();
            $key = sanitize_key(wp_unslash($_POST['wray_toggle_key'] ?? ''));
            if (in_array($key, ['enable_llms', 'enable_robots', 'enable_bot_log'], true)) {
                $s[$key] = empty($s[$key]) ? 1 : 0;
                update_option(self::OPTION_SETTINGS, $s, false);
                add_settings_error('wray', 'saved', self::t('GEO module updated.', 'GEO modül ayarı güncellendi.'), 'updated');
            }
        }

        if (isset($_POST['wray_save_settings']) && check_admin_referer('wray_settings_nonce')) {
            $lang = isset($_POST['wray_lang']) ? sanitize_key(wp_unslash($_POST['wray_lang'])) : 'en';
            $s = [
                'wray_lang'       => ($lang === 'tr') ? 'tr' : 'en',
                'enable_blog_tab'   => !empty($_POST['enable_blog_tab']) ? 1 : 0,
                'enable_pages_tab'  => !empty($_POST['enable_pages_tab']) ? 1 : 0,
                'enable_woo_tab'    => !empty($_POST['enable_woo_tab']) ? 1 : 0,
                'excluded_page_ids' => preg_replace('/[^0-9,]/', '', sanitize_text_field(wp_unslash($_POST['excluded_page_ids'] ?? ''))),
                'enable_llms'     => !empty($_POST['enable_llms']) ? 1 : 0,
                'enable_robots'   => !empty($_POST['enable_robots']) ? 1 : 0,
                'enable_bot_log'  => !empty($_POST['enable_bot_log']) ? 1 : 0,
                'brand_summary'   => sanitize_textarea_field(wp_unslash($_POST['brand_summary'] ?? '')),
            ];
            update_option(self::OPTION_SETTINGS, $s, false);
            self::invalidate_caches();
            add_settings_error('wray', 'saved', self::t('W-Ray settings saved.', 'W-Ray ayarları kaydedildi.'), 'updated');
        }

        if (isset($_GET['page'], $_GET['wray_refresh']) && $_GET['page'] === 'w-ray') {
            check_admin_referer('wray_refresh_nonce');
            self::invalidate_caches();
            $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'blog';
            wp_safe_redirect(admin_url('admin.php?page=w-ray&tab=' . $tab));
            exit;
        }

        if (isset($_GET['page'], $_GET['wray_export']) && $_GET['page'] === 'w-ray') {
            check_admin_referer('wray_export_nonce');
            $type = sanitize_key(wp_unslash($_GET['wray_export']));
            if ($type === 'blog_csv') {
                self::export_csv('post');
            } elseif ($type === 'pages_csv') {
                self::export_csv('page');
            } elseif ($type === 'woo_csv') {
                self::export_csv('product');
            } elseif ($type === 'ai_txt') {
                self::export_ai_txt();
            }
        }
    }

    private static function export_csv($post_type = 'post') {
        list($rows, $kw_counts) = self::collect_rows($post_type);
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        $filename = sanitize_file_name("w-ray-{$post_type}-{$host}-" . gmdate('Y-m-d') . '.csv');

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $csv_lines = [];
        $csv_row = function ($cols) {
            return implode(',', array_map(function ($v) {
                $s = (string)$v;
                if ($s !== '' && (in_array($s[0], ['=', '+', '-', '@', "\t", "\r", "\n"], true) || preg_match('/^[\r\n\t ]+[=+\-@]/', $s))) {
                    $s = "'" . $s;
                }
                return '"' . str_replace('"', '""', $s) . '"';
            }, $cols));
        };

        if ($post_type === 'product') {
            $csv_lines[] = $csv_row(['ID', 'Product', 'URL', 'Status', 'Categories', 'Tags', 'Price', 'Stock', 'Rank Math Score', 'Focus Keyword', 'Density %', 'Words', 'Guide Links', 'Link Sources', 'Image/WebP/Alt', 'Issues']);
            foreach ($rows as $r) {
                $inc_str = implode(' | ', array_map(function ($l) { return "{$l['title']} [{$l['anchor']}]"; }, $r['incoming_links']));
                $img_errs = [];
                if (!$r['img']['has_featured']) $img_errs[] = 'No Featured Image';
                if (!empty($r['img']['non_webp'])) $img_errs[] = 'Non-WebP (' . implode(',', $r['img']['non_webp']) . ')';
                if (!empty($r['img']['missing_alt'])) $img_errs[] = 'Empty Alt (' . implode(',', $r['img']['missing_alt']) . ')';
                $csv_lines[] = $csv_row([
                    $r['id'], $r['title'], $r['url'], $r['status'], implode(', ', $r['cats']), implode(', ', $r['tags']),
                    $r['price'], $r['stock'], $r['seo_score'] ?? '-', $r['kw'] ?: 'EMPTY', $r['density'] . '%', $r['words'],
                    count($r['incoming_links']), $inc_str ?: 'Unlinked Product',
                    $img_errs ? implode(' ; ', $img_errs) : 'OK',
                    $r['issues'] ? implode(' ; ', $r['issues']) : 'Clean',
                ]);
            }
        } else {
            $csv_lines[] = $csv_row(['ID', 'Title', 'URL', 'Status', 'Categories', 'Rank Math Score', 'Focus Keyword', 'Density %', 'Placement (H1/URL/Intro/Meta)', 'Duplicate KW', 'Words', 'Incoming Links', 'Outgoing Internal', 'Internal Targets', 'External Links', 'External Targets', 'Image/WebP/Alt', 'FAQ & Table', 'Issues']);
            foreach ($rows as $r) {
                $is_dup = ($r['norm_kw'] !== '' && isset($kw_counts[$r['norm_kw']]) && $kw_counts[$r['norm_kw']] > 1) ? 'CONFLICT' : 'Unique';
                $yer = ($r['in_h1'] ? 'H1:OK ' : 'H1:NO ') . ($r['in_url'] ? 'URL:OK ' : 'URL:NO ') . ($r['in_intro'] ? 'Intro:OK ' : 'Intro:NO ') . ($r['in_meta'] ? 'Meta:OK' : 'Meta:NO');
                $int_str = implode(' | ', array_map(function ($l) { return "[{$l['anchor']}] -> {$l['url']}"; }, $r['internal_links']));
                $ext_str = implode(' | ', array_map(function ($l) { return "[{$l['anchor']}] -> {$l['url']}"; }, $r['external_links']));
                $img_errs = [];
                if (!$r['img']['has_featured']) $img_errs[] = 'No Featured Image';
                if (!empty($r['img']['non_webp'])) $img_errs[] = 'Non-WebP';
                if (!empty($r['img']['missing_alt'])) $img_errs[] = 'Empty Alt';
                $csv_lines[] = $csv_row([
                    $r['id'], $r['title'], $r['url'], $r['status'], implode(', ', $r['cats']),
                    $r['seo_score'] ?? '-', $r['kw'] ?: 'EMPTY', $r['density'] . '%', $yer,
                    $is_dup, $r['words'], count($r['incoming_links']), count($r['internal_links']), $int_str,
                    count($r['external_links']), $ext_str,
                    $img_errs ? implode(' ; ', $img_errs) : 'OK (WebP/Alt)',
                    ($r['has_faq'] ? 'FAQ:Yes ' : 'FAQ:No ') . ($r['has_tbl'] ? 'Table:Yes' : 'Table:No'),
                    $r['issues'] ? implode(' ; ', $r['issues']) : 'Clean',
                ]);
            }
        }
        echo "\xEF\xBB\xBF" . implode("\r\n", $csv_lines) . "\r\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download
        exit;
    }

    private static function get_ai_prompt_text() {
        return self::t(
            "Analyze the W-Ray AI Knowledge Base below:\n1. Build an internal linking plan prioritizing Unlinked articles (INCOMING LINKS: 0) with natural anchor text.\n2. Flag any duplicate links or links pointing to missing URLs.\n3. List concrete SEO/WebP/Alt/FAQ fixes per post based on the ISSUES field.",
            "Aşağıdaki W-Ray AI Bilgi Bankası dosyasını analiz et:\n1. GELEN IC LINK: 0 adet olan Linksiz yazılara öncelik vererek doğal anchor text'lerle iç link planı çıkar.\n2. Mükerrer linkleri ve listede olmayan URL'lere giden linkleri işaretle.\n3. Her yazı için SORUNLAR satırına göre yapılacak SEO/WebP/Alt/FAQ düzeltmelerini madde madde listele."
        );
    }

    private static function export_ai_txt() {
        list($rows, $kw_counts) = self::collect_rows('post');
        $site_name = get_bloginfo('name');
        $home_url = home_url();
        $host = wp_parse_url($home_url, PHP_URL_HOST);
        $filename = sanitize_file_name("w-ray-ai-kb-{$host}-" . gmdate('Y-m-d') . '.txt');

        nocache_headers();
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $out  = "=================================================================\n";
        $out .= "SITE: {$site_name} ({$home_url})\n";
        $out .= self::t(
            "W-RAY AI CONTENT, INTERNAL LINK & DIAGNOSTIC KNOWLEDGE BASE (PUBLISHED)\n",
            "W-RAY YAPAY ZEKA ICERIK, IC LINK VE TESHIS BILGI BANKASI (YAYINDA)\n"
        );
        $out .= "=================================================================\n\n";
        $out .= self::t("READY-TO-USE AI PROMPT:\n", "HAZIR YAPAY ZEKA KOMUTU (PROMPT):\n");
        $out .= self::get_ai_prompt_text() . "\n\n";
        $out .= "-----------------------------------------------------------------\n\n";

        $i = 1;
        foreach ($rows as $r) {
            if ($r['status'] !== 'publish') {
                continue;
            }
            $cats = !empty($r['cats']) ? implode(', ', $r['cats']) : '-';
            $issues_txt = !empty($r['issues']) ? implode(' | ', $r['issues']) : self::t('None', 'Sorunsuz');
            $inc_cnt = count($r['incoming_links']);

            if (self::is_tr()) {
                $out .= "{$i}. BASLIK: {$r['title']}\n";
                $out .= "   URL: {$r['url']}\n";
                $out .= "   KATEGORI: {$cats}\n";
                $out .= "   ODAK KELIME: " . ($r['kw'] ?: '(Belirtilmemis)') . " | {$r['words']} kelime | Yogunluk: %{$r['density']}\n";
                $out .= "   GELEN IC LINK: {$inc_cnt} adet" . ($inc_cnt === 0 ? ' (LINKSIZ)' : '') . "\n";
                $out .= "   SORUNLAR: {$issues_txt}\n";
                if (!empty($r['internal_links'])) {
                    $out .= "   MEVCUT IC LINKLERI:\n";
                    foreach ($r['internal_links'] as $il) {
                        $out .= "     - [{$il['anchor']}] -> {$il['url']}\n";
                    }
                }
            } else {
                $out .= "{$i}. TITLE: {$r['title']}\n";
                $out .= "   URL: {$r['url']}\n";
                $out .= "   CATEGORIES: {$cats}\n";
                $out .= "   FOCUS KEYWORD: " . ($r['kw'] ?: '(Not set)') . " | {$r['words']} words | Density: {$r['density']}%\n";
                $out .= "   INCOMING LINKS: {$inc_cnt}" . ($inc_cnt === 0 ? ' (UNLINKED)' : '') . "\n";
                $out .= "   ISSUES: {$issues_txt}\n";
                if (!empty($r['internal_links'])) {
                    $out .= "   OUTGOING INTERNAL LINKS:\n";
                    foreach ($r['internal_links'] as $il) {
                        $out .= "     - [{$il['anchor']}] -> {$il['url']}\n";
                    }
                }
            }
            $out .= "\n";
            $i++;
        }
        echo $out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text download
        exit;
    }

    private static function render_score_badge($score) {
        if ($score === null) {
            echo '<span style="background:#f3f4f6; color:#6b7280; padding:2px 7px; border-radius:999px; font-size:11px; font-weight:600;">' . esc_html(self::t('No Score', 'Puan Yok')) . '</span>';
            return;
        }
        $score_int = (int) $score;
        if ($score_int >= 80) {
            $bg = '#dcfce7';
            $col = '#166534';
        } elseif ($score_int >= 50) {
            $bg = '#fef9c3';
            $col = '#854d0e';
        } else {
            $bg = '#fee2e2';
            $col = '#991b1b';
        }
        echo '<span style="background:' . esc_attr($bg) . '; color:' . esc_attr($col) . '; padding:2px 8px; border-radius:999px; font-size:11px; font-weight:700; margin-left:6px;">' . esc_html($score_int . '/100') . '</span>';
    }

    private static function render_check_pill($ok, $ok_label, $err_label) {
        if ($ok) {
            echo '<span class="wray-ok-pill" style="display:inline-block; background:#dcfce7; color:#166534; padding:2px 7px; border-radius:4px; font-size:11px; font-weight:600; margin:2px 2px 2px 0;">' . esc_html($ok_label) . ' ✓</span>';
            return;
        }
        echo '<span style="display:inline-block; background:#fee2e2; color:#991b1b; padding:2px 7px; border-radius:4px; font-size:11px; font-weight:600; margin:2px 2px 2px 0;">⚠️ ' . esc_html($err_label) . '</span>';
    }

    private static function render_onboarding($s) {
        $guess_tr = (strpos(strtolower((string)get_locale()), 'tr') === 0);
        ?>
        <div class="wrap">
            <h1 style="margin:0; padding:0; font-size:0; line-height:0;">W-Ray</h1>
            <div style="max-width:520px; margin:60px auto; background:#fff; border:1px solid #dcdcde; border-radius:12px; padding:32px; box-shadow:0 8px 24px rgba(15,23,42,0.06); text-align:center;">
                <div style="font-size:38px; margin-bottom:8px;">🩻</div>
                <h2 style="margin:0 0 8px; font-size:24px;">Welcome to W-Ray</h2>
                <p style="color:#6b7280; font-size:14px; margin:0 0 24px;">
                    Select Language / Dil Seçimi
                </p>
                <form method="post">
                    <?php wp_nonce_field('wray_lang_nonce'); ?>
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:24px;">
                        <label style="border:2px solid #e5e7eb; border-radius:8px; padding:14px; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:8px; font-weight:600;">
                            <input type="radio" name="wray_lang" value="en" <?php checked(!$guess_tr); ?>>
                            <span>English</span>
                        </label>
                        <label style="border:2px solid #e5e7eb; border-radius:8px; padding:14px; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:8px; font-weight:600;">
                            <input type="radio" name="wray_lang" value="tr" <?php checked($guess_tr); ?>>
                            <span>Türkçe</span>
                        </label>
                    </div>
                    <button type="submit" name="wray_save_lang" class="button button-primary button-hero" style="width:100%;">
                        Next / Devam →
                    </button>
                </form>
            </div>
        </div>
        <?php
    }

    public static function render_admin_page() {
        $s = self::get_settings();
        if (empty($s['wray_lang'])) {
            self::render_onboarding($s);
            return;
        }

        $has_woo = class_exists('WooCommerce');
        $active_tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'blog'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ($active_tab === 'blog' && empty($s['enable_blog_tab'])) {
            $active_tab = !empty($s['enable_pages_tab']) ? 'pages' : (($has_woo && !empty($s['enable_woo_tab'])) ? 'woo' : 'geo');
        }
        if ($active_tab === 'pages' && empty($s['enable_pages_tab'])) {
            $active_tab = !empty($s['enable_blog_tab']) ? 'blog' : (($has_woo && !empty($s['enable_woo_tab'])) ? 'woo' : 'geo');
        }
        if ($active_tab === 'woo' && (!$has_woo || empty($s['enable_woo_tab']))) {
            $active_tab = !empty($s['enable_blog_tab']) ? 'blog' : (!empty($s['enable_pages_tab']) ? 'pages' : 'geo');
        }

        settings_errors('wray');
        $refresh_url = wp_nonce_url(admin_url('admin.php?page=w-ray&wray_refresh=1&tab=' . $active_tab), 'wray_refresh_nonce');
        ?>
        <div class="wrap">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                <h1 style="display:flex; align-items:center; gap:10px; margin:0;">
                    <span>🩻 W-Ray Scanner</span>
                    <span style="font-size:12px; background:#eff6ff; color:#1d4ed8; padding:3px 10px; border-radius:999px; border:1px solid #bfdbfe;">v<?php echo esc_html(self::VERSION); ?> • SEO, Woo &amp; AI GEO</span>
                </h1>
                <a href="<?php echo esc_url($refresh_url); ?>" class="button button-secondary">🔄 <?php echo esc_html(self::t('Refresh X-Ray', 'Röntgeni Yenile')); ?></a>
            </div>

            <h2 class="nav-tab-wrapper" style="margin-bottom:20px;">
                <?php if (!empty($s['enable_blog_tab'])): ?>
                    <a href="?page=w-ray&tab=blog" class="nav-tab <?php echo $active_tab === 'blog' ? 'nav-tab-active' : ''; ?>">📝 <?php echo esc_html(self::t('Blog X-Ray', 'Blog Röntgeni')); ?></a>
                <?php endif; ?>
                <?php if (!empty($s['enable_pages_tab'])): ?>
                    <a href="?page=w-ray&tab=pages" class="nav-tab <?php echo $active_tab === 'pages' ? 'nav-tab-active' : ''; ?>">📄 <?php echo esc_html(self::t('Pages X-Ray', 'Sayfalar Röntgeni')); ?></a>
                <?php endif; ?>
                <?php if ($has_woo && !empty($s['enable_woo_tab'])): ?>
                    <a href="?page=w-ray&tab=woo" class="nav-tab <?php echo $active_tab === 'woo' ? 'nav-tab-active' : ''; ?>">🛒 <?php echo esc_html(self::t('WooCommerce X-Ray', 'WooCommerce Ürün Röntgeni')); ?></a>
                <?php endif; ?>
                <a href="?page=w-ray&tab=geo" class="nav-tab <?php echo $active_tab === 'geo' ? 'nav-tab-active' : ''; ?>">🤖 <?php echo esc_html(self::t('GEO & AI Bots', 'GEO & AI Bot Merkezi')); ?></a>
                <a href="?page=w-ray&tab=settings" class="nav-tab <?php echo $active_tab === 'settings' ? 'nav-tab-active' : ''; ?>">⚙️ <?php echo esc_html(self::t('Settings', 'Ayarlar (Aç / Kapa)')); ?></a>
                <a href="?page=w-ray&tab=dahai" class="nav-tab <?php echo $active_tab === 'dahai' ? 'nav-tab-active' : ''; ?>" style="color:#2563eb; font-weight:700;">✨ <?php echo esc_html(self::t('Free Article Generator', 'Ücretsiz Makale Üretimi')); ?></a>
            </h2>

            <?php
            if ($active_tab === 'blog') {
                self::render_blog_tab('post');
            } elseif ($active_tab === 'pages') {
                self::render_blog_tab('page');
            } elseif ($active_tab === 'woo') {
                self::render_woo_tab();
            } elseif ($active_tab === 'geo') {
                self::render_geo_tab($s);
            } elseif ($active_tab === 'dahai') {
                self::render_dahai_tab();
            } else {
                self::render_settings_tab($s, $has_woo);
            }
            ?>
        </div>
        <?php
    }

    private static function paginate_rows($rows, $tab) {
        $per_page = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 10; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!in_array($per_page, [10, 25, 50], true)) {
            $per_page = 10;
        }
        $paged = isset($_GET['paged']) ? max(1, (int)$_GET['paged']) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $total_items = count($rows);
        $total_pages = max(1, (int)ceil($total_items / $per_page));
        if ($paged > $total_pages) {
            $paged = $total_pages;
        }
        $offset = ($paged - 1) * $per_page;
        return [array_slice($rows, $offset, $per_page), $paged, $per_page, $total_pages, $total_items];
    }

    private static function render_pagination_bar($tab, $filter, $paged, $per_page, $total_pages, $total_items) {
        if ($total_items <= 10) {
            return;
        }
        $base = admin_url('admin.php?page=w-ray&tab=' . $tab . '&f=' . $filter);
        ?>
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-top:12px;">
            <div style="font-size:12px; color:#6b7280;">
                <?php echo esc_html(sprintf(self::t('Showing %d items • Page %d of %d', 'Toplam %d kayıt • Sayfa %d / %d'), $total_items, $paged, $total_pages)); ?>
            </div>
            <div style="display:flex; align-items:center; gap:6px;">
                <span style="font-size:12px; color:#6b7280;"><?php echo esc_html(self::t('Per page:', 'Sayfa başı:')); ?></span>
                <?php foreach ([10, 25, 50] as $pp): ?>
                    <a href="<?php echo esc_url($base . '&per_page=' . $pp . '&paged=1'); ?>" class="button button-small <?php echo $per_page === $pp ? 'button-primary' : ''; ?>"><?php echo (int)$pp; ?></a>
                <?php endforeach; ?>
                <?php if ($total_pages > 1): ?>
                    <span style="margin-left:8px;"></span>
                    <?php for ($p = 1; $p <= $total_pages; $p++): ?>
                        <?php if ($p === 1 || $p === $total_pages || abs($p - $paged) <= 2): ?>
                            <a href="<?php echo esc_url($base . '&per_page=' . $per_page . '&paged=' . $p); ?>" class="button button-small <?php echo $paged === $p ? 'button-primary' : ''; ?>"><?php echo (int)$p; ?></a>
                        <?php elseif (abs($p - $paged) === 3): ?>
                            <span>…</span>
                        <?php endif; ?>
                    <?php endfor; ?>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    private static function render_blog_tab($post_type = 'post') {
        $is_page = ($post_type === 'page');
        $tab_slug = $is_page ? 'pages' : 'blog';
        list($rows, $kw_counts) = self::collect_rows($post_type);
        $cat_issues = $is_page ? [] : self::collect_category_issues('category', $kw_counts);

        $total = count($rows);
        $published = 0; $kw_ok = 0; $orphans = 0; $img_issues = 0;
        foreach ($rows as $r) {
            if ($r['status'] === 'publish') $published++;
            if ($r['primary_kw'] !== '') $kw_ok++;
            if (empty($r['incoming_links']) && $r['status'] === 'publish') $orphans++;
            if ((!$is_page && !$r['img']['has_featured']) || !empty($r['img']['non_webp']) || !empty($r['img']['missing_alt'])) $img_issues++;
        }

        $filter = isset($_GET['f']) ? sanitize_key(wp_unslash($_GET['f'])) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $filtered_rows = array_values(array_filter($rows, function ($r) use ($filter, $is_page) {
            if ($filter === 'issues') return !empty($r['issues']);
            if ($filter === 'unlinked') return empty($r['incoming_links']) && $r['status'] === 'publish';
            if ($filter === 'media') return ((!$is_page && !$r['img']['has_featured']) || !empty($r['img']['non_webp']) || !empty($r['img']['missing_alt']));
            if ($filter === 'publish') return $r['status'] === 'publish';
            if ($filter === 'other') return $r['status'] !== 'publish';
            return true;
        }));

        list($page_rows, $paged, $per_page, $total_pages, $filtered_total) = self::paginate_rows($filtered_rows, $tab_slug);
        $csv_url = wp_nonce_url(admin_url('admin.php?page=w-ray&wray_export=' . ($is_page ? 'pages_csv' : 'blog_csv')), 'wray_export_nonce');
        $txt_url = wp_nonce_url(admin_url('admin.php?page=w-ray&wray_export=ai_txt'), 'wray_export_nonce');
        $base_filter_url = admin_url('admin.php?page=w-ray&tab=' . $tab_slug . '&per_page=' . $per_page);
        ?>
        <div style="display:flex; gap:12px; flex-wrap:wrap; margin-bottom:18px;">
            <div style="background:#fff; border:1px solid #dcdcde; border-left:4px solid #2563eb; padding:12px 18px; border-radius:6px; min-width:150px;">
                <div style="font-size:12px; color:#6b7280;"><?php echo esc_html(self::t('Total / Published', 'Toplam / Yayında')); ?></div>
                <div style="font-size:22px; font-weight:700;"><?php echo (int)$total; ?> <span style="font-size:14px; color:#16a34a;">(<?php echo (int)$published; ?> <?php echo esc_html(self::t('live', 'yayında')); ?>)</span></div>
            </div>
            <div style="background:#fff; border:1px solid #dcdcde; border-left:4px solid #16a34a; padding:12px 18px; border-radius:6px; min-width:150px;">
                <div style="font-size:12px; color:#6b7280;"><?php echo esc_html(self::t('Focus Keyword', 'Odak Kelime')); ?></div>
                <div style="font-size:22px; font-weight:700;"><?php echo (int)$kw_ok; ?> / <?php echo (int)$total; ?></div>
            </div>
            <div style="background:#fff; border:1px solid #dcdcde; border-left:4px solid <?php echo $orphans ? '#dc2626' : '#16a34a'; ?>; padding:12px 18px; border-radius:6px; min-width:150px;">
                <div style="font-size:12px; color:#6b7280;"><?php echo esc_html(self::t('Unlinked Posts (0 In)', 'Linksiz Yazı (0 Gelen)')); ?></div>
                <div style="font-size:22px; font-weight:700; color:<?php echo $orphans ? '#dc2626' : '#16a34a'; ?>;"><?php echo (int)$orphans; ?></div>
            </div>
            <div style="background:#fff; border:1px solid #dcdcde; border-left:4px solid <?php echo $img_issues ? '#d97706' : '#16a34a'; ?>; padding:12px 18px; border-radius:6px; min-width:170px;">
                <div style="font-size:12px; color:#6b7280;"><?php echo esc_html(self::t('Image / WebP / Alt', 'Görsel / WebP / Alt Eksiği')); ?></div>
                <div style="font-size:22px; font-weight:700; color:<?php echo $img_issues ? '#d97706' : '#16a34a'; ?>;"><?php echo (int)$img_issues; ?></div>
            </div>
        </div>

        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
            <div style="display:flex; gap:6px; flex-wrap:wrap;">
                <a href="<?php echo esc_url($base_filter_url . '&f=all'); ?>" class="button <?php echo $filter === 'all' ? 'button-primary' : ''; ?>"><?php echo esc_html(self::t('Overview', 'Genel Görünüm')); ?> (<?php echo (int)$total; ?>)</a>
                <a href="<?php echo esc_url($base_filter_url . '&f=issues'); ?>" class="button <?php echo $filter === 'issues' ? 'button-primary' : ''; ?>">⚠️ <?php echo esc_html(self::t('Only Errors', 'Sadece Eksikler / Hatalar')); ?></a>
                <a href="<?php echo esc_url($base_filter_url . '&f=unlinked'); ?>" class="button <?php echo $filter === 'unlinked' ? 'button-primary' : ''; ?>"><?php echo esc_html(self::t('Unlinked Posts (0 In)', 'Linksiz Yazılar (0 Gelen)')); ?></a>
                <a href="<?php echo esc_url($base_filter_url . '&f=media'); ?>" class="button <?php echo $filter === 'media' ? 'button-primary' : ''; ?>">🖼️ <?php echo esc_html(self::t('WebP / Alt / Image', 'WebP / Alt / Görsel Eksik')); ?></a>
                <a href="<?php echo esc_url($base_filter_url . '&f=publish'); ?>" class="button <?php echo $filter === 'publish' ? 'button-primary' : ''; ?>"><?php echo esc_html(self::t('Published', 'Yayında')); ?></a>
                <a href="<?php echo esc_url($base_filter_url . '&f=other'); ?>" class="button <?php echo $filter === 'other' ? 'button-primary' : ''; ?>"><?php echo esc_html(self::t('Scheduled / Draft', 'Zamanlı / Taslak')); ?></a>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <a href="<?php echo esc_url($csv_url); ?>" class="button button-secondary">📥 <?php echo esc_html(self::t('Full X-Ray CSV (Excel)', 'Tam Röntgen CSV (Excel)')); ?></a>
                <a href="<?php echo esc_url($txt_url); ?>" class="button button-primary">🤖 <?php echo esc_html(self::t('AI Knowledge Base (.txt)', 'AI Bilgi Bankası (.txt)')); ?></a>
                <button type="button" id="wray-copy-prompt" class="button button-secondary">📋 <?php echo esc_html(self::t('Copy AI Prompt', 'AI Promptu Kopyala')); ?></button>
            </div>
        </div>
        <textarea id="wray-prompt-src" style="display:none;"><?php echo esc_textarea(self::get_ai_prompt_text()); ?></textarea>

        <table class="wp-list-table widefat fixed striped <?php echo $filter === 'issues' ? 'wray-only-errors' : ''; ?>" id="wray-blog-table">
            <thead>
                <tr>
                    <th style="width:17%;"><?php echo esc_html(self::t('Focus Keyword & Density', 'Odak Kelime & Yoğunluk')); ?></th>
                    <th style="width:27%;"><?php echo esc_html(self::t('Title, Rank Math & Placement', 'Başlık, Rank Math & Yerleşim')); ?></th>
                    <th style="width:20%;"><?php echo esc_html(self::t('Image, WebP & Structure', 'Görsel, WebP & Yapı Kontrolleri')); ?></th>
                    <th style="width:18%;"><?php echo esc_html(self::t('Incoming / Outgoing Links', 'Gelen / Çıkan İç Linkler')); ?></th>
                    <th style="width:18%;"><?php echo esc_html(self::t('External Links & Diagnosis', 'Dış Linkler & Teşhis')); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($page_rows)): ?>
                    <tr><td colspan="5" style="text-align:center; padding:24px; color:#6b7280;"><?php echo esc_html(self::t('No matching posts found for this filter.', 'Bu filtreye uyan yazı bulunamadı.')); ?></td></tr>
                <?php endif; ?>
                <?php foreach ($page_rows as $r):
                    $is_dup = ($r['norm_kw'] !== '' && isset($kw_counts[$r['norm_kw']]) && $kw_counts[$r['norm_kw']] > 1);
                    $is_orphan = (empty($r['incoming_links']) && $r['status'] === 'publish');

                    $d_col = '#166534'; $d_bg = '#dcfce7';
                    $d_ok = ($r['density'] >= 0.5 && $r['density'] <= 2.5);
                    if (!$d_ok) { $d_col = '#991b1b'; $d_bg = '#fee2e2'; }
                    $is_ideal_d = ($r['density'] >= 0.7 && $r['density'] <= 1.5);
                ?>
                <tr>
                    <td>
                        <?php if ($r['primary_kw'] !== ''): ?>
                            <div style="font-weight:700; margin-bottom:5px;"><?php echo esc_html($r['kw']); ?></div>
                            <span class="<?php echo $d_ok ? 'wray-ok-pill' : ''; ?>" style="background:<?php echo esc_attr($d_bg); ?>; color:<?php echo esc_attr($d_col); ?>; padding:2px 7px; border-radius:4px; font-size:11px; font-weight:700;"><?php echo $is_ideal_d ? '⭐ ' : ''; ?><?php echo (int)$r['kw_count']; ?>x (<?php echo esc_html($r['density']); ?>%)</span>
                            <span class="<?php echo $is_dup ? '' : 'wray-ok-pill'; ?>" style="background:<?php echo $is_dup ? '#fee2e2' : '#dcfce7'; ?>; color:<?php echo $is_dup ? '#991b1b' : '#166534'; ?>; padding:2px 7px; border-radius:4px; font-size:11px; font-weight:600; margin-left:3px;"><?php echo esc_html($is_dup ? self::t('Conflict!', 'Çakışma!') : self::t('Unique', 'Tekil')); ?></span>
                        <?php else: ?>
                            <span style="background:#fee2e2; color:#991b1b; padding:3px 8px; border-radius:4px; font-size:11px; font-weight:700;">⚠️ <?php echo esc_html(self::t('Focus KW Empty', 'Odak Kelime Boş')); ?></span>
                        <?php endif; ?>
                        <div style="margin-top:6px; font-size:11px; color:#6b7280;">📝 <?php echo esc_html(number_format($r['words'])); ?> <?php echo esc_html(self::t('words', 'kelime')); ?> • <?php echo esc_html($r['date']); ?></div>
                    </td>
                    <td>
                        <div style="margin-bottom:4px;">
                            <a href="<?php echo esc_url($r['edit_link']); ?>" style="font-weight:700; text-decoration:none; color:#1d2327;"><?php echo esc_html($r['title']); ?></a>
                            <?php self::render_score_badge($r['seo_score']); ?>
                        </div>
                        <div style="font-size:11px; color:#6b7280; margin-bottom:6px;">
                            <a href="<?php echo esc_url($r['url']); ?>" target="_blank" style="text-decoration:none;"><?php echo esc_html($r['own_path']); ?> ↗</a>
                            <?php if ($r['status'] !== 'publish'):
                                $st_lbl = ($r['status'] === 'future') ? self::t('SCHEDULED', 'ZAMANLANDI') : (($r['status'] === 'draft') ? self::t('DRAFT', 'TASLAK') : strtoupper($r['status']));
                            ?>
                                <span style="background:#fef3c7; color:#92400e; padding:1px 6px; border-radius:4px; font-weight:700; margin-left:4px;"><?php echo esc_html($st_lbl); ?></span>
                            <?php endif; ?>
                            <br><?php echo esc_html(implode(', ', $r['cats'])); ?>
                        </div>
                        <div>
                            <?php
                            self::render_check_pill($r['in_h1'], 'H1', 'H1');
                            self::render_check_pill($r['in_url'], 'URL', 'URL');
                            self::render_check_pill($r['in_intro'], self::t('Intro', 'Giriş'), self::t('Intro', 'Giriş'));
                            self::render_check_pill($r['in_meta'], 'Meta', 'Meta');
                            ?>
                        </div>
                    </td>
                    <td>
                        <div>
                            <?php
                            self::render_check_pill($r['img']['has_featured'], self::t('Image', 'Görsel'), self::t('No Image', 'Görsel Yok'));
                            self::render_check_pill(empty($r['img']['non_webp']), 'WebP', self::t('No WebP (', 'WebP Yok (') . count($r['img']['non_webp']) . ')');
                            self::render_check_pill(empty($r['img']['missing_alt']), self::t('Alt Text', 'Alt Etiketi'), self::t('Empty Alt (', 'Alt Boş (') . count($r['img']['missing_alt']) . ')');
                            ?>
                        </div>
                        <div style="margin-top:4px;">
                            <?php
                            self::render_check_pill($r['has_tbl'], self::t('Table', 'Tablo'), self::t('No Table', 'Tablo Yok'));
                            self::render_check_pill($r['has_faq'], 'FAQ', self::t('No FAQ', 'FAQ Yok'));
                            ?>
                        </div>
                        <?php if (!empty($r['img']['non_webp']) || !empty($r['img']['missing_alt'])): ?>
                            <div style="font-size:11px; color:#991b1b; margin-top:4px;">
                                <?php if (!empty($r['img']['non_webp'])) echo '• ' . esc_html(self::t('Non-WebP: ', 'WebP Değil: ')) . esc_html(implode(', ', $r['img']['non_webp'])) . '<br>'; ?>
                                <?php if (!empty($r['img']['missing_alt'])) echo '• ' . esc_html(self::t('Empty Alt: ', 'Alt Boş: ')) . esc_html(implode(', ', $r['img']['missing_alt'])); ?>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div style="margin-bottom:6px;">
                            <?php if ($is_orphan): ?>
                                <span style="background:#fee2e2; color:#991b1b; padding:2px 7px; border-radius:4px; font-size:11px; font-weight:700;">⚠️ <?php echo esc_html(self::t('Unlinked (0 In)', 'Linksiz (0 Gelen İç Link)')); ?></span>
                            <?php else: ?>
                                <span class="wray-ok-pill" style="background:#dcfce7; color:#166534; padding:2px 7px; border-radius:4px; font-size:11px; font-weight:700;">⬅️ <?php echo count($r['incoming_links']); ?> <?php echo esc_html(self::t('Incoming', 'Gelen İç Link')); ?></span>
                            <?php endif; ?>
                        </div>
                        <div style="font-size:11px;">
                            <strong><?php echo esc_html(self::t('Outgoing', 'Çıkan İç')); ?> (<?php echo count($r['internal_links']); ?>):</strong>
                            <?php if (empty($r['internal_links'])): ?>
                                <span style="color:#9ca3af;"><?php echo esc_html(self::t('None', 'Yok')); ?></span>
                            <?php else: ?>
                                <div style="max-height:70px; overflow-y:auto; margin-top:2px;">
                                    <?php foreach ($r['internal_links'] as $il): ?>
                                        <div>• <a href="<?php echo esc_url($il['url']); ?>" target="_blank">"<?php echo esc_html($il['anchor']); ?>"</a></div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td>
                        <div style="font-size:11px; margin-bottom:6px;">
                            <strong><?php echo esc_html(self::t('External', 'Dış Link')); ?> (<?php echo count($r['external_links']); ?>):</strong>
                            <?php if (empty($r['external_links'])): ?>
                                <span style="color:#6b7280;"><?php echo esc_html(self::t('None', 'Yok')); ?></span>
                            <?php else: ?>
                                <div style="max-height:60px; overflow-y:auto; margin-top:2px;">
                                    <?php foreach ($r['external_links'] as $el): ?>
                                        <div>• <a href="<?php echo esc_url($el['url']); ?>" target="_blank">"<?php echo esc_html($el['anchor']); ?>" ↗</a></div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($r['issues'])): ?>
                            <div style="font-size:11px; color:#991b1b; background:#fef2f2; padding:4px 6px; border-radius:4px; border:1px solid #fecaca;">
                                <strong><?php echo esc_html(self::t('Findings:', 'Bulgular:')); ?></strong> <?php echo esc_html(implode(' • ', $r['issues'])); ?>
                            </div>
                        <?php else: ?>
                            <span style="color:#166534; font-size:11px; font-weight:700;">✅ <?php echo esc_html(self::t('Clean', 'Kusursuz')); ?></span>
                        <?php endif; ?>
                        <?php
                        $layer_issues = !empty($r['issues']) ? implode(', ', $r['issues']) : self::t('None', 'Sorunsuz');
                        $layer_out = implode(', ', array_map(function ($l) { return $l['anchor'] . ' -> ' . $l['url']; }, $r['internal_links']));
                        $layer_txt = self::t(
                            "[LAYER: POST] {$r['title']}\nURL: {$r['url']}\nKEYWORD: " . ($r['kw'] ?: 'Empty') . " | {$r['words']} words | {$r['kw_count']}x ({$r['density']}%, target 0.5-2.5%)\nINCOMING LINKS: " . count($r['incoming_links']) . " | OUTGOING: " . ($layer_out ?: 'None') . "\nFINDINGS: {$layer_issues}\nTASK: Fix only the findings listed above for this single post.",
                            "[KATMAN: YAZI] {$r['title']}\nURL: {$r['url']}\nODAK KELIME: " . ($r['kw'] ?: 'Bos') . " | {$r['words']} kelime | {$r['kw_count']}x (%{$r['density']}, hedef %0.5-%2.5)\nGELEN IC LINK: " . count($r['incoming_links']) . " | CIKAN: " . ($layer_out ?: 'Yok') . "\nBULGULAR: {$layer_issues}\nGOREV: Yalnizca bu tek yazi icin yukaridaki eksikleri duzeltecek onerileri ver."
                        );
                        ?>
                        <div style="margin-top:6px;">
                            <button type="button" class="button button-small wray-copy-layer" data-layer="<?php echo esc_attr($layer_txt); ?>">📋 <?php echo esc_html(self::t('Copy for AI', 'AI için Kopyala')); ?></button>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php self::render_pagination_bar($tab_slug, $filter, $paged, $per_page, $total_pages, $filtered_total); ?>

        <?php if (!$is_page): ?>
        <div style="background:#fff; border:1px solid #dcdcde; border-radius:6px; padding:16px; margin-top:22px;">
            <h3 style="margin-top:0;">📂 <?php echo esc_html(self::t('Blog Categories X-Ray (Issues Only)', 'Blog Kategorileri Röntgeni (Sadece Eksiği Olanlar)')); ?></h3>
            <?php if (empty($cat_issues)): ?>
                <p style="color:#166534; font-weight:600; margin:0;">✅ <?php echo esc_html(self::t('All blog categories have focus keyword, meta description, and intro text!', 'Tüm blog kategorilerinin odak kelimesi, meta açıklaması ve tanıtım metni eksiksiz!')); ?></p>
            <?php else: ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead><tr><th><?php echo esc_html(self::t('Category', 'Kategori')); ?></th><th><?php echo esc_html(self::t('Posts', 'Yazı Sayısı')); ?></th><th><?php echo esc_html(self::t('Focus Keyword', 'Odak Kelime')); ?></th><th>Rank Math</th><th><?php echo esc_html(self::t('Issues / Findings', 'Eksikler / Bulgular')); ?></th></tr></thead>
                    <tbody>
                        <?php foreach ($cat_issues as $ci): ?>
                        <tr>
                            <td><a href="<?php echo esc_url($ci['edit_link']); ?>" style="font-weight:700;"><?php echo esc_html($ci['name']); ?></a></td>
                            <td><?php echo (int)$ci['count']; ?></td>
                            <td><?php echo $ci['kw'] !== '' ? esc_html($ci['kw']) : '<span style="color:#991b1b;">' . esc_html(self::t('Empty', 'Boş')) . '</span>'; ?></td>
                            <td><?php self::render_score_badge($ci['score']); ?></td>
                            <td style="color:#991b1b;"><?php echo esc_html(implode(' • ', $ci['errs'])); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php
    }

    private static function render_woo_tab() {
        list($rows, $kw_counts) = self::collect_rows('product');
        $cat_issues = self::collect_category_issues('product_cat', $kw_counts);

        $total = count($rows);
        $orphans = 0; $media_err = 0; $weak = 0;
        foreach ($rows as $r) {
            if (empty($r['incoming_links']) && $r['status'] === 'publish') $orphans++;
            if (!$r['img']['has_featured'] || !empty($r['img']['non_webp']) || !empty($r['img']['missing_alt'])) $media_err++;
            if ($r['words'] < 250) $weak++;
        }

        $filter = isset($_GET['f']) ? sanitize_key(wp_unslash($_GET['f'])) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $filtered_rows = array_values(array_filter($rows, function ($r) use ($filter) {
            if ($filter === 'issues') return !empty($r['issues']);
            if ($filter === 'unlinked') return empty($r['incoming_links']) && $r['status'] === 'publish';
            if ($filter === 'media') return (!$r['img']['has_featured'] || !empty($r['img']['non_webp']) || !empty($r['img']['missing_alt']));
            return true;
        }));

        list($page_rows, $paged, $per_page, $total_pages, $filtered_total) = self::paginate_rows($filtered_rows, 'woo');
        $csv_url = wp_nonce_url(admin_url('admin.php?page=w-ray&wray_export=woo_csv'), 'wray_export_nonce');
        $base_filter_url = admin_url('admin.php?page=w-ray&tab=woo&per_page=' . $per_page);
        ?>
        <div style="display:flex; gap:12px; flex-wrap:wrap; margin-bottom:18px;">
            <div style="background:#fff; border:1px solid #dcdcde; border-left:4px solid #7c3aed; padding:12px 18px; border-radius:6px; min-width:150px;">
                <div style="font-size:12px; color:#6b7280;"><?php echo esc_html(self::t('Total Products', 'Toplam Ürün')); ?></div>
                <div style="font-size:22px; font-weight:700;"><?php echo (int)$total; ?></div>
            </div>
            <div style="background:#fff; border:1px solid #dcdcde; border-left:4px solid <?php echo $orphans ? '#dc2626' : '#16a34a'; ?>; padding:12px 18px; border-radius:6px; min-width:160px;">
                <div style="font-size:12px; color:#6b7280;"><?php echo esc_html(self::t('Unlinked Products (0 Guides)', 'Linksiz Ürün (0 Rehber)')); ?></div>
                <div style="font-size:22px; font-weight:700; color:<?php echo $orphans ? '#dc2626' : '#16a34a'; ?>;"><?php echo (int)$orphans; ?></div>
            </div>
            <div style="background:#fff; border:1px solid #dcdcde; border-left:4px solid <?php echo $weak ? '#d97706' : '#16a34a'; ?>; padding:12px 18px; border-radius:6px; min-width:160px;">
                <div style="font-size:12px; color:#6b7280;"><?php echo esc_html(self::t('Weak Description (<250w)', 'Zayıf Açıklama (<250)')); ?></div>
                <div style="font-size:22px; font-weight:700;"><?php echo (int)$weak; ?></div>
            </div>
            <div style="background:#fff; border:1px solid #dcdcde; border-left:4px solid <?php echo $media_err ? '#d97706' : '#16a34a'; ?>; padding:12px 18px; border-radius:6px; min-width:160px;">
                <div style="font-size:12px; color:#6b7280;"><?php echo esc_html(self::t('Image / WebP / Alt', 'Görsel / WebP / Alt')); ?></div>
                <div style="font-size:22px; font-weight:700;"><?php echo (int)$media_err; ?></div>
            </div>
        </div>

        <div style="display:flex; justify-content:space-between; margin-bottom:14px; flex-wrap:wrap; gap:10px;">
            <div style="display:flex; gap:6px; flex-wrap:wrap;">
                <a href="<?php echo esc_url($base_filter_url . '&f=all'); ?>" class="button <?php echo $filter === 'all' ? 'button-primary' : ''; ?>"><?php echo esc_html(self::t('Overview', 'Genel Görünüm')); ?> (<?php echo (int)$total; ?>)</a>
                <a href="<?php echo esc_url($base_filter_url . '&f=issues'); ?>" class="button <?php echo $filter === 'issues' ? 'button-primary' : ''; ?>">⚠️ <?php echo esc_html(self::t('Only Errors', 'Sadece Eksikler / Hatalar')); ?></a>
                <a href="<?php echo esc_url($base_filter_url . '&f=unlinked'); ?>" class="button <?php echo $filter === 'unlinked' ? 'button-primary' : ''; ?>"><?php echo esc_html(self::t('Unlinked Products', 'Linksiz Ürünler')); ?></a>
                <a href="<?php echo esc_url($base_filter_url . '&f=media'); ?>" class="button <?php echo $filter === 'media' ? 'button-primary' : ''; ?>">🖼️ <?php echo esc_html(self::t('WebP / Alt Missing', 'WebP / Alt Eksik')); ?></a>
            </div>
            <a href="<?php echo esc_url($csv_url); ?>" class="button button-secondary">📥 <?php echo esc_html(self::t('WooCommerce X-Ray CSV', 'WooCommerce Röntgen CSV')); ?></a>
        </div>

        <table class="wp-list-table widefat fixed striped <?php echo $filter === 'issues' ? 'wray-only-errors' : ''; ?>" id="wray-woo-table">
            <thead>
                <tr>
                    <th style="width:24%;"><?php echo esc_html(self::t('Product, Rank Math & Price/Stock', 'Ürün, Rank Math & Fiyat/Stok')); ?></th>
                    <th style="width:18%;"><?php echo esc_html(self::t('Focus Keyword & Tags', 'Odak Kelime & Etiketler')); ?></th>
                    <th style="width:20%;"><?php echo esc_html(self::t('Image / WebP / Alt', 'Görsel / WebP / Alt')); ?></th>
                    <th style="width:23%;"><?php echo esc_html(self::t('Incoming Guide Links', 'Rehberlerden Gelen İç Linkler')); ?></th>
                    <th style="width:15%;"><?php echo esc_html(self::t('Diagnosis', 'Teşhis')); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($page_rows)): ?>
                    <tr><td colspan="5" style="text-align:center; padding:24px; color:#6b7280;"><?php echo esc_html(self::t('No matching products found.', 'Bu filtreye uyan ürün bulunamadı.')); ?></td></tr>
                <?php endif; ?>
                <?php foreach ($page_rows as $r):
                    $has_issues = !empty($r['issues']);
                    $is_orphan = (empty($r['incoming_links']) && $r['status'] === 'publish');
                ?>
                <tr>
                    <td>
                        <a href="<?php echo esc_url($r['edit_link']); ?>" style="font-weight:700; text-decoration:none;"><?php echo esc_html($r['title']); ?></a>
                        <?php self::render_score_badge($r['seo_score']); ?>
                        <div style="font-size:11px; color:#6b7280; margin-top:4px;">
                            <a href="<?php echo esc_url($r['url']); ?>" target="_blank"><?php echo esc_html($r['own_path']); ?> ↗</a><br>
                            <?php echo esc_html(implode(', ', $r['cats'])); ?> • <strong><?php echo $r['price'] !== '' ? esc_html($r['price']) : '-'; ?></strong> (<?php echo esc_html($r['stock'] === 'outofstock' ? self::t('Out of stock', 'Tükendi') : self::t('In stock', 'Stokta')); ?>) • <?php echo (int)$r['words']; ?> <?php echo esc_html(self::t('words', 'kelime')); ?>
                        </div>
                    </td>
                    <td>
                        <?php if ($r['primary_kw'] !== ''): ?>
                            <strong><?php echo esc_html($r['kw']); ?></strong> <span style="font-size:11px;">(<?php echo esc_html($r['density']); ?>%)</span>
                        <?php else: ?>
                            <span style="color:#991b1b; font-weight:700;">⚠️ <?php echo esc_html(self::t('Empty', 'Boş')); ?></span>
                        <?php endif; ?>
                        <div style="font-size:11px; margin-top:4px;">
                            <strong><?php echo esc_html(self::t('Tags:', 'Etiketler:')); ?></strong> <?php echo !empty($r['tags']) ? esc_html(implode(', ', $r['tags'])) : '<span style="color:#d97706;">' . esc_html(self::t('None', 'Yok')) . '</span>'; ?>
                        </div>
                    </td>
                    <td>
                        <?php
                        self::render_check_pill($r['img']['has_featured'], self::t('Main Image', 'Ana Resim'), self::t('No Image', 'Resim Yok'));
                        self::render_check_pill(empty($r['img']['non_webp']), 'WebP', self::t('No WebP (', 'WebP Yok (') . count($r['img']['non_webp']) . ')');
                        self::render_check_pill(empty($r['img']['missing_alt']), self::t('Alt Text', 'Alt Etiketi'), self::t('Empty Alt (', 'Alt Boş (') . count($r['img']['missing_alt']) . ')');
                        ?>
                    </td>
                    <td>
                        <?php if ($is_orphan): ?>
                            <span style="background:#fee2e2; color:#991b1b; padding:2px 8px; border-radius:4px; font-size:11px; font-weight:700;">⚠️ <?php echo esc_html(self::t('Unlinked Product (0 Guides)', 'Linksiz Ürün (0 Rehber Linki)')); ?></span>
                        <?php else: ?>
                            <strong style="color:#166534; font-size:11px;">⬅️ <?php echo count($r['incoming_links']); ?> <?php echo esc_html(self::t('Incoming Links:', 'Gelen Link:')); ?></strong>
                            <div style="max-height:65px; overflow-y:auto; font-size:11px; margin-top:2px;">
                                <?php foreach ($r['incoming_links'] as $inc): ?>
                                    <div>• <a href="<?php echo esc_url($inc['url']); ?>" target="_blank"><?php echo esc_html($inc['title']); ?></a> <em>["<?php echo esc_html($inc['anchor']); ?>"]</em></div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($has_issues): ?>
                            <div style="font-size:11px; color:#991b1b;"><?php echo esc_html(implode(' • ', $r['issues'])); ?></div>
                        <?php else: ?>
                            <span style="color:#166534; font-weight:700;">✅ <?php echo esc_html(self::t('Clean', 'Kusursuz')); ?></span>
                        <?php endif; ?>
                        <?php
                        $wlayer_issues = !empty($r['issues']) ? implode(', ', $r['issues']) : self::t('None', 'Sorunsuz');
                        $wlayer_txt = self::t(
                            "[LAYER: PRODUCT] {$r['title']}\nURL: {$r['url']}\nKEYWORD: " . ($r['kw'] ?: 'Empty') . " ({$r['density']}%) | {$r['words']} words\nGUIDE LINKS: " . count($r['incoming_links']) . "\nFINDINGS: {$wlayer_issues}\nTASK: Fix only the findings listed above for this product.",
                            "[KATMAN: URUN] {$r['title']}\nURL: {$r['url']}\nODAK KELIME: " . ($r['kw'] ?: 'Bos') . " (%{$r['density']}) | {$r['words']} kelime\nGELEN REHBER LINKI: " . count($r['incoming_links']) . "\nBULGULAR: {$wlayer_issues}\nGOREV: Yalnizca bu tek urun icin yukaridaki eksikleri duzelt."
                        );
                        ?>
                        <div style="margin-top:6px;">
                            <button type="button" class="button button-small wray-copy-layer" data-layer="<?php echo esc_attr($wlayer_txt); ?>">📋 <?php echo esc_html(self::t('Copy for AI', 'AI için Kopyala')); ?></button>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php self::render_pagination_bar('woo', $filter, $paged, $per_page, $total_pages, $filtered_total); ?>

        <div style="background:#fff; border:1px solid #dcdcde; border-radius:6px; padding:16px; margin-top:22px;">
            <h3 style="margin-top:0;">📂 <?php echo esc_html(self::t('Product Categories X-Ray (Issues Only)', 'Ürün Kategorileri Röntgeni (Sadece Eksikler)')); ?></h3>
            <?php if (empty($cat_issues)): ?>
                <p style="color:#166534; font-weight:600; margin:0;">✅ <?php echo esc_html(self::t('All product categories are complete!', 'Tüm ürün kategorileri eksiksiz!')); ?></p>
            <?php else: ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead><tr><th><?php echo esc_html(self::t('Category', 'Kategori')); ?></th><th><?php echo esc_html(self::t('Products', 'Ürün')); ?></th><th><?php echo esc_html(self::t('Focus Keyword', 'Odak Kelime')); ?></th><th>Rank Math</th><th><?php echo esc_html(self::t('Issues', 'Eksikler')); ?></th></tr></thead>
                    <tbody>
                        <?php foreach ($cat_issues as $ci): ?>
                        <tr>
                            <td><a href="<?php echo esc_url($ci['edit_link']); ?>" style="font-weight:700;"><?php echo esc_html($ci['name']); ?></a></td>
                            <td><?php echo (int)$ci['count']; ?></td>
                            <td><?php echo $ci['kw'] !== '' ? esc_html($ci['kw']) : '<span style="color:#991b1b;">' . esc_html(self::t('Empty', 'Boş')) . '</span>'; ?></td>
                            <td><?php self::render_score_badge($ci['score']); ?></td>
                            <td style="color:#991b1b;"><?php echo esc_html(implode(' • ', $ci['errs'])); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function render_geo_tab($s) {
        $stats = self::get_bot_stats();
        $url_hits = self::get_url_hits();

        $render_toggle_btn = function ($key, $active) {
            $lbl = $active ? self::t('🟢 Active — Click to Disable', '🟢 Açık — Kapatmak için Tıkla') : self::t('⚪ Disabled — Click to Enable', '⚪ Kapalı — Açmak için Tıkla');
            $cls = $active ? 'button-secondary' : 'button-primary';
            ?>
            <form method="post" style="display:inline;">
                <?php wp_nonce_field('wray_toggle_geo_nonce'); ?>
                <input type="hidden" name="wray_toggle_key" value="<?php echo esc_attr($key); ?>">
                <button type="submit" name="wray_toggle_geo" class="button <?php echo esc_attr($cls); ?>"><?php echo esc_html($lbl); ?></button>
            </form>
            <?php
        };
        ?>
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:20px;">
            <div style="background:#fff; border:1px solid #dcdcde; border-radius:6px; padding:18px;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                    <h2 style="margin:0;">📄 llms.txt &amp; Markdown GEO</h2>
                    <?php $render_toggle_btn('enable_llms', !empty($s['enable_llms'])); ?>
                </div>
                <?php if (!empty($s['enable_llms'])): ?>
                    <p>
                        <a href="<?php echo esc_url(home_url('/llms.txt')); ?>" target="_blank" class="button button-secondary">llms.txt ↗</a>
                        <a href="<?php echo esc_url(home_url('/llms-full.txt')); ?>" target="_blank" class="button button-secondary">llms-full.txt ↗</a>
                    </p>
                <?php else: ?>
                    <p style="color:#6b7280;"><?php echo esc_html(self::t('Currently disabled. Enable to serve virtual llms.txt and ?format=md endpoints.', 'Şu an kapalı. Açtığınızda sanal llms.txt ve ?format=md uçları aktif olur.')); ?></p>
                <?php endif; ?>

                <hr>
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <div>
                        <strong><?php echo esc_html(self::t('robots.txt AI Bot Rules', 'robots.txt AI Bot İzinleri')); ?></strong>
                        (<a href="<?php echo esc_url(home_url('/robots.txt')); ?>" target="_blank"><?php echo esc_html(self::t('Check ↗', 'Kontrol Et ↗')); ?></a>)
                    </div>
                    <?php $render_toggle_btn('enable_robots', !empty($s['enable_robots'])); ?>
                </div>
            </div>

            <div style="background:#fff; border:1px solid #dcdcde; border-radius:6px; padding:18px;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                    <h2 style="margin:0;">🤖 <?php echo esc_html(self::t('AI Bot Visit Stats', 'AI Bot Ziyaret İstatistikleri')); ?></h2>
                    <?php $render_toggle_btn('enable_bot_log', !empty($s['enable_bot_log'])); ?>
                </div>
                <?php if (empty($s['enable_bot_log'])): ?>
                    <p style="color:#6b7280;"><?php echo esc_html(self::t('AI bot visit counter is disabled.', 'AI bot ziyaret sayacı kapalı.')); ?></p>
                <?php elseif (empty($stats)): ?>
                    <p style="color:#6b7280;"><?php echo esc_html(self::t('No AI bot visits recorded yet.', 'Henüz AI bot ziyareti kaydedilmedi.')); ?></p>
                <?php else: ?>
                    <table class="wp-list-table widefat fixed striped">
                        <thead><tr><th>AI Bot</th><th><?php echo esc_html(self::t('Visits', 'Ziyaret')); ?></th><th><?php echo esc_html(self::t('Last Seen', 'Son Görülme')); ?></th></tr></thead>
                        <tbody>
                            <?php foreach ($stats as $bot => $data): ?>
                            <tr>
                                <td><strong><?php echo esc_html($bot); ?></strong></td>
                                <td><?php echo isset($data['count']) ? (int)$data['count'] : 0; ?></td>
                                <td><?php echo isset($data['last_seen']) ? esc_html($data['last_seen']) : '-'; ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>

                <?php if (!empty($url_hits)): arsort($url_hits); ?>
                    <h4 style="margin:15px 0 6px;"><?php echo esc_html(self::t('Most Crawled Paths (Top 10)', 'En Çok Taranan Yollar (Top 10)')); ?></h4>
                    <ul style="margin:0; font-size:12px;">
                        <?php foreach (array_slice($url_hits, 0, 10, true) as $path => $cnt): ?>
                            <li><code><?php echo esc_html($path); ?></code> — <strong><?php echo (int)$cnt; ?></strong> hit</li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    private static function render_dahai_tab() {
        ?>
        <div style="background:linear-gradient(135deg,#0f172a 0%,#1e293b 100%); color:#f8fafc; border-radius:12px; padding:28px; max-width:920px; box-shadow:0 10px 25px rgba(15,23,42,0.18);">
            <div style="display:inline-block; background:rgba(56,189,248,0.15); color:#38bdf8; border:1px solid rgba(56,189,248,0.35); padding:4px 12px; border-radius:999px; font-size:12px; font-weight:700; margin-bottom:12px;">
                <?php echo esc_html(self::t('Start Free with Starter Credits', 'Ücretsiz Kredi ile Hemen Başlayın')); ?>
            </div>
            <h2 style="color:#ffffff; margin:0 0 10px; font-size:24px;">🤖 <?php echo esc_html(self::t('DahAI — Human-in-the-Loop Content & Publishing Assistant', 'DahAI — Kontrol Sende Akıllı İçerik & Yayın Asistanı')); ?></h2>
            <p style="color:#cbd5e1; font-size:14px; line-height:1.6; max-width:780px; margin-bottom:22px;">
                <?php echo esc_html(self::t(
                    'W-Ray reveals your site gaps (unlinked posts, missing internal links, weak content); DahAI helps you draft SEO & GEO-ready articles and schedule them after your final review.',
                    'W-Ray sitenizin eksiklerini (linksiz yazılar, eksik iç linkler, zayıf içerikler) ortaya çıkarır; DahAI ise SEO & GEO uyumlu içerik taslakları hazırlamanıza ve son kontrolü siz yaptıktan sonra zamanlamanıza yardımcı olur.'
                )); ?>
            </p>
            <a href="https://dahai.com.tr" target="_blank" rel="noopener" style="display:inline-block; background:#2563eb; color:#ffffff; text-decoration:none; font-weight:700; font-size:14px; padding:12px 24px; border-radius:8px;">
                🚀 <?php echo esc_html(self::t('Start Free on DahAI (dahai.com.tr) ↗', 'DahAI\'yi Ücretsiz Başlat (dahai.com.tr) ↗')); ?>
            </a>
        </div>
        <?php
    }

    private static function render_settings_tab($s, $has_woo) {
        $rm_llms_active = false;
        if (class_exists('RankMath\Helper') && method_exists('RankMath\Helper', 'is_module_active')) {
            $rm_llms_active = \RankMath\Helper::is_module_active('llms-txt');
        }
        ?>
        <div style="background:#fff; border:1px solid #dcdcde; border-radius:6px; padding:20px; max-width:720px;">
            <h2 style="margin-top:0;">⚙️ <?php echo esc_html(self::t('Modular Settings (Conflict Prevention)', 'Modüler Aç / Kapa (Çakışma Önleme Merkezi)')); ?></h2>
            <p style="color:#4b5563;"><?php echo esc_html(self::t('Enable or disable any module independently. Diagnostic X-Ray tabs are strictly read-only.', 'Diğer eklentilerle çakışmaması için istediğiniz modülü tek tıkla kapatıp açabilirsiniz. Röntgen modülleri sadece okuma yapar, içeriğe müdahale etmez.')); ?></p>

            <?php if ($rm_llms_active && !empty($s['enable_llms'])): ?>
                <div style="background:#fef2f2; border:1px solid #fecaca; color:#991b1b; padding:10px 14px; border-radius:6px; margin-bottom:15px;">
                    <strong>⚠️ <?php echo esc_html(self::t('Conflict Warning:', 'Çakışma Uyarısı:')); ?></strong> <?php echo esc_html(self::t('Rank Math\'s own llms-txt module is also active. Disable one of them.', 'Sitede Rank Math\'ın kendi llms-txt modülü de açık görünüyor! İkisinden birini kapatmanız önerilir.')); ?>
                </div>
            <?php endif; ?>

            <form method="post">
                <?php wp_nonce_field('wray_settings_nonce'); ?>
                <table class="form-table">
                    <tr>
                        <th><?php echo esc_html(self::t('Language / Dil', 'Dil / Language')); ?></th>
                        <td>
                            <select name="wray_lang">
                                <option value="en" <?php selected($s['wray_lang'], 'en'); ?>>English</option>
                                <option value="tr" <?php selected($s['wray_lang'], 'tr'); ?>>Türkçe</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th><?php echo esc_html(self::t('Blog X-Ray Tab', 'Blog Röntgeni Sekmesi')); ?></th>
                        <td><label><input type="checkbox" name="enable_blog_tab" value="1" <?php checked($s['enable_blog_tab'], 1); ?>> <?php echo esc_html(self::t('Active', 'Aktif')); ?></label></td>
                    </tr>
                    <tr>
                        <th><?php echo esc_html(self::t('Pages X-Ray Tab', 'Sayfalar Röntgeni Sekmesi')); ?></th>
                        <td>
                            <label><input type="checkbox" name="enable_pages_tab" value="1" <?php checked($s['enable_pages_tab'], 1); ?>> <?php echo esc_html(self::t('Active', 'Aktif')); ?></label>
                            <div style="margin-top:8px;">
                                <label style="font-size:12px; color:#4b5563;"><?php echo esc_html(self::t('Excluded Page IDs (comma-separated):', 'Hariç Tutulan Sayfa ID\'leri (virgülle):')); ?></label><br>
                                <input type="text" name="excluded_page_ids" value="<?php echo esc_attr($s['excluded_page_ids'] ?? ''); ?>" placeholder="12, 45" class="regular-text" style="max-width:220px; margin-top:4px;">
                                <p class="description"><?php echo esc_html(self::t('WooCommerce system pages (Cart, Checkout, My Account) and noindex pages are excluded automatically.', 'WooCommerce sistem sayfaları (Sepet, Ödeme, Hesabım) ve noindex sayfalar otomatik hariç tutulur.')); ?></p>
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <th><?php echo esc_html(self::t('WooCommerce X-Ray', 'WooCommerce Ürün Röntgeni')); ?></th>
                        <td><label><input type="checkbox" name="enable_woo_tab" value="1" <?php checked($s['enable_woo_tab'], 1); ?>> <?php echo esc_html(self::t('Active', 'Aktif')); ?> <?php echo esc_html($has_woo ? self::t('(WooCommerce detected)', '(WooCommerce algılandı)') : self::t('(WooCommerce not installed)', '(WooCommerce kurulu değil)')); ?></label></td>
                    </tr>
                    <tr>
                        <th><?php echo esc_html(self::t('Virtual llms.txt & llms-full.txt', 'Sanal llms.txt & llms-full.txt')); ?></th>
                        <td><label><input type="checkbox" name="enable_llms" value="1" <?php checked($s['enable_llms'], 1); ?>> <?php echo esc_html(self::t('Active', 'Aktif')); ?></label></td>
                    </tr>
                    <tr>
                        <th><?php echo esc_html(self::t('robots.txt AI Bot Rules', 'robots.txt AI Bot İzinleri')); ?></th>
                        <td><label><input type="checkbox" name="enable_robots" value="1" <?php checked($s['enable_robots'], 1); ?>> <?php echo esc_html(self::t('Active', 'Aktif')); ?></label></td>
                    </tr>
                    <tr>
                        <th><?php echo esc_html(self::t('AI Bot Visit Counter', 'AI Bot Ziyaret Sayacı')); ?></th>
                        <td><label><input type="checkbox" name="enable_bot_log" value="1" <?php checked($s['enable_bot_log'], 1); ?>> <?php echo esc_html(self::t('Active (no cookies, User-Agent only)', 'Aktif (çerez kullanmaz, sadece bot User-Agent sayar)')); ?></label></td>
                    </tr>
                    <tr>
                        <th><?php echo esc_html(self::t('Brand Summary (llms.txt)', 'Marka Özeti (llms.txt)')); ?></th>
                        <td>
                            <textarea name="brand_summary" rows="3" style="width:100%;" placeholder="<?php echo esc_attr(self::t('How should AI assistants (ChatGPT, Gemini, Perplexity) describe your site? Write 1-2 sentences about your niche and expertise. (Uses site tagline if empty.)', 'Yapay zeka asistanlarının (ChatGPT, Gemini, Perplexity) sitenizi nasıl anlatmasını istersiniz? Uzmanlık alanınızı 1-2 cümleyle yazın... (Boş bırakılırsa site sloganı kullanılır.)')); ?>"><?php echo esc_textarea($s['brand_summary']); ?></textarea>
                        </td>
                    </tr>
                </table>
                <button type="submit" name="wray_save_settings" class="button button-primary">💾 <?php echo esc_html(self::t('Save Settings', 'Ayarları Kaydet')); ?></button>
            </form>
        </div>
        <?php
    }
}

W_Ray_Plugin::init();
