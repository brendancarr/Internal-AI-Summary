<?php
/**
 * Plugin Name: Internal AI Summary
 * Description: Generates a short AI summary from rendered page content, saves it to post meta, and displays it on singular pages. Use shortcode: [internal_ai_summary]
 * Version: 1.1
 * Author: Infinus Technology
 * Author URI: https://infinus.ca
 */

if (!defined('ABSPATH')) {
    exit;
}

define('IAS_META_KEY', 'internal_ai_summary');
define('IAS_OPTION_API_KEY', 'ias_nebius_api_key');
define('IAS_OPTION_API_URL', 'ias_nebius_api_url');
define('IAS_OPTION_MODEL', 'ias_nebius_model');
define('IAS_OPTION_MAX_TOKENS', 'ias_max_tokens');
define('IAS_OPTION_SYSTEM_PROMPT', 'ias_system_prompt');
define('IAS_DEFAULT_MODEL', 'nvidia/NVIDIA-Nemotron-3-Nano-30B-A3B');
define('IAS_DEFAULT_API_URL', 'https://api.tokenfactory.nebius.com/v1/chat/completions');
define('IAS_DEFAULT_MAX_TOKENS', 220);
define('IAS_DEFAULT_SYSTEM_PROMPT', 'Write a clear, plain-language summary of the provided rendered web page content in one or two complete sentences. Do not add facts that are not present in the content. Finish with a complete sentence and no trailing fragment.');

function ias_enqueue_style()
{
    wp_enqueue_style(
        'internal-ai-summary',
        plugin_dir_url(__FILE__) . 'css/ai.css',
        array(),
        '1.0.0'
    );
}

function ias_enqueue_frontend_assets()
{
    if (!is_singular()) {
        return;
    }

    if (!current_user_can('edit_post', get_queried_object_id())) {
        return;
    }

    ias_enqueue_style();

    wp_enqueue_script(
        'internal-ai-summary',
        plugin_dir_url(__FILE__) . 'js/ai.js',
        array(),
        '1.0.0',
        true
    );

    wp_localize_script(
        'internal-ai-summary',
        'internalAiSummary',
        array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'adminNonce' => wp_create_nonce('ias_generate_summary'),
            'postId' => get_queried_object_id(),
            'selectors' => array(
                'main',
                'article',
                '.entry-content',
                '.page-content',
                '.post-content',
                '#content',
            ),
        )
    );
}
add_action('wp_enqueue_scripts', 'ias_enqueue_frontend_assets');

function ias_enqueue_admin_assets($hook)
{
    if (!in_array($hook, array('post.php', 'post-new.php'), true)) {
        return;
    }

    $post_id = isset($_GET['post']) ? absint($_GET['post']) : 0;

    if (!$post_id) {
        $post_id = get_the_ID();
    }

    if (!$post_id || !current_user_can('edit_post', $post_id)) {
        return;
    }

    wp_enqueue_script(
        'internal-ai-summary',
        plugin_dir_url(__FILE__) . 'js/ai.js',
        array(),
        '1.0.0',
        true
    );

    wp_localize_script(
        'internal-ai-summary',
        'internalAiSummary',
        array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'adminNonce' => wp_create_nonce('ias_generate_summary'),
            'postId' => $post_id,
            'selectors' => array(),
        )
    );

    ias_enqueue_style();
}
add_action('admin_enqueue_scripts', 'ias_enqueue_admin_assets');

function ias_add_admin_bar_button($wp_admin_bar)
{
    if (!is_singular() || !current_user_can('edit_post', get_queried_object_id())) {
        return;
    }

    $wp_admin_bar->add_node(
        array(
            'id' => 'ias-generate-summary',
            'title' => 'Generate AI Summary',
            'href' => '#',
            'meta' => array(
                'class' => 'ias-generate-summary',
            ),
        )
    );
}
add_action('admin_bar_menu', 'ias_add_admin_bar_button', 100);

function ias_generate_summary()
{
    check_ajax_referer('ias_generate_summary', 'nonce');

    $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
    $render_from_post = !empty($_POST['render_from_post']);
    $content = isset($_POST['content']) ? wp_unslash($_POST['content']) : '';
    $content = ias_prepare_content_for_summary($content);

    if (!$post_id || !current_user_can('edit_post', $post_id)) {
        wp_send_json_error('You do not have permission to update this summary.', 403);
    }

    if ($render_from_post || $content === '') {
        $content = ias_get_rendered_post_content($post_id);
        $content = ias_prepare_content_for_summary($content);
    }

    if (strlen($content) < 80) {
        wp_send_json_error('There is not enough rendered page text to summarize.', 400);
    }

    $summary = ias_request_nebius_summary($content);

    if (is_wp_error($summary)) {
        $error_data = $summary->get_error_data();
        wp_send_json_error(
            array(
                'message' => $summary->get_error_message(),
                'debug' => current_user_can('manage_options') ? $error_data : null,
            ),
            500
        );
    }

    update_post_meta($post_id, IAS_META_KEY, $summary);

    wp_send_json_success(
        array(
            'summary' => $summary,
        )
    );
}
add_action('wp_ajax_ias_generate_summary', 'ias_generate_summary');

function ias_generate_shortcode_summary()
{
    $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
    $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';

    if (!$post_id || !wp_verify_nonce($nonce, 'ias_generate_public_summary_' . $post_id)) {
        wp_send_json_error('The summary request could not be verified.', 403);
    }

    $post = get_post($post_id);

    if (!$post || $post->post_status !== 'publish' || !ias_post_can_publicly_generate_summary($post)) {
        wp_send_json_error('This summary cannot be generated from the public page.', 403);
    }

    if (!ias_public_generation_rate_limit_allows()) {
        wp_send_json_error('Too many summary generation requests. Please try again later.', 429);
    }

    $existing_summary = get_post_meta($post_id, IAS_META_KEY, true);

    if ($existing_summary) {
        wp_send_json_success(
            array(
                'summary' => $existing_summary,
                'cached' => true,
            )
        );
    }

    $lock_key = 'ias_generating_' . $post_id;

    if (get_transient($lock_key)) {
        wp_send_json_error('Summary generation is already in progress.', 429);
    }

    set_transient($lock_key, 1, MINUTE_IN_SECONDS);

    $content = ias_prepare_content_for_summary(ias_get_rendered_post_content($post_id));

    if (strlen($content) < 80) {
        delete_transient($lock_key);
        wp_send_json_error('There is not enough rendered page text to summarize.', 400);
    }

    $summary = ias_request_nebius_summary($content);

    delete_transient($lock_key);

    if (is_wp_error($summary)) {
        wp_send_json_error('The summary could not be generated.', 500);
    }

    update_post_meta($post_id, IAS_META_KEY, $summary);

    wp_send_json_success(
        array(
            'summary' => $summary,
            'cached' => false,
        )
    );
}
add_action('wp_ajax_ias_generate_shortcode_summary', 'ias_generate_shortcode_summary');
add_action('wp_ajax_nopriv_ias_generate_shortcode_summary', 'ias_generate_shortcode_summary');

function ias_post_can_publicly_generate_summary($post)
{
    if (has_shortcode($post->post_content, 'internal_ai_summary')) {
        return true;
    }

    return current_user_can('edit_post', $post->ID);
}

function ias_public_generation_rate_limit_allows()
{
    $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : 'unknown';
    $key = 'ias_public_rate_' . md5($ip);
    $attempts = absint(get_transient($key));

    if ($attempts >= 10) {
        return false;
    }

    set_transient($key, $attempts + 1, 10 * MINUTE_IN_SECONDS);

    return true;
}

function ias_get_rendered_post_content($post_id)
{
    $post = get_post($post_id);

    if (!$post) {
        return '';
    }

    $GLOBALS['post'] = $post;
    setup_postdata($post);

    $content = apply_filters('the_content', $post->post_content);

    wp_reset_postdata();

    return $content;
}

function ias_prepare_content_for_summary($content)
{
    $content = wp_strip_all_tags($content);
    $content = html_entity_decode($content, ENT_QUOTES, get_bloginfo('charset'));
    $content = preg_replace('/\s+/', ' ', $content);
    $content = trim($content);

    if (function_exists('mb_substr')) {
        return mb_substr($content, 0, 12000);
    }

    return substr($content, 0, 12000);
}

function ias_request_nebius_summary($content)
{
    $api_key = trim((string) get_option(IAS_OPTION_API_KEY));

    if ($api_key === '') {
        $api_key = trim((string) get_option('ai_api_key', get_option('nebius_api_key')));
    }

    if ($api_key === '') {
        return new WP_Error('ias_missing_api_key', 'Nebius API key is missing. Add it under Settings > Internal AI Summary.');
    }

    $api_url = esc_url_raw(trim((string) get_option(IAS_OPTION_API_URL, IAS_DEFAULT_API_URL)));
    $model = trim((string) get_option(IAS_OPTION_MODEL, IAS_DEFAULT_MODEL));
    $max_tokens = absint(get_option(IAS_OPTION_MAX_TOKENS, IAS_DEFAULT_MAX_TOKENS));
    $system_prompt = trim((string) get_option(IAS_OPTION_SYSTEM_PROMPT, IAS_DEFAULT_SYSTEM_PROMPT));

    if ($api_url === '') {
        $api_url = IAS_DEFAULT_API_URL;
    }

    if ($model === '') {
        $model = IAS_DEFAULT_MODEL;
    }

    if ($max_tokens < 120) {
        $max_tokens = IAS_DEFAULT_MAX_TOKENS;
    }

    if ($system_prompt === '') {
        $system_prompt = IAS_DEFAULT_SYSTEM_PROMPT;
    }

    $body = ias_send_nebius_summary_request($api_url, $api_key, $model, $system_prompt, $content, $max_tokens);

    if (is_wp_error($body)) {
        return $body;
    }

    if (ias_response_was_truncated($body)) {
        $retry_body = ias_send_nebius_summary_request($api_url, $api_key, $model, $system_prompt, $content, min($max_tokens * 2, 600));

        if (!is_wp_error($retry_body)) {
            $body = $retry_body;
        }
    }

    $summary = ias_extract_summary_from_response($body['decoded']);

    if ($summary === '') {
        return new WP_Error('ias_empty_summary', 'Nebius did not return a summary.', ias_get_nebius_debug_data($body['status_code'], $body['raw_body'], $body['decoded'], $api_url, $model));
    }

    return sanitize_textarea_field($summary);
}

function ias_send_nebius_summary_request($api_url, $api_key, $model, $system_prompt, $content, $max_tokens)
{
    $response = wp_remote_post(
        $api_url,
        array(
            'timeout' => 45,
            'headers' => array(
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $api_key,
            ),
            'body' => wp_json_encode(
                array(
                    'model' => $model,
                    'max_tokens' => $max_tokens,
                    'temperature' => 0.3,
                    'messages' => array(
                        array(
                            'role' => 'system',
                            'content' => $system_prompt,
                        ),
                        array(
                            'role' => 'user',
                            'content' => $content,
                        ),
                    ),
                )
            ),
        )
    );

    if (is_wp_error($response)) {
        return $response;
    }

    $status_code = wp_remote_retrieve_response_code($response);
    $raw_body = wp_remote_retrieve_body($response);
    $body = json_decode($raw_body, true);

    if ($status_code < 200 || $status_code >= 300) {
        $message = isset($body['error']['message']) ? $body['error']['message'] : 'Nebius returned an error while generating the summary.';
        return new WP_Error('ias_nebius_error', $message, ias_get_nebius_debug_data($status_code, $raw_body, $body, $api_url, $model));
    }

    return array(
        'status_code' => $status_code,
        'raw_body' => $raw_body,
        'decoded' => $body,
    );
}

function ias_response_was_truncated($response_body)
{
    return isset($response_body['decoded']['choices'][0]['finish_reason']) && $response_body['decoded']['choices'][0]['finish_reason'] === 'length';
}

function ias_extract_summary_from_response($body)
{
    if (!is_array($body)) {
        return '';
    }

    if (isset($body['choices'][0]['message']['content'])) {
        $content = $body['choices'][0]['message']['content'];

        if (is_string($content)) {
            return trim($content);
        }

        if (is_array($content)) {
            $parts = array();

            foreach ($content as $part) {
                if (is_array($part) && isset($part['text'])) {
                    $parts[] = $part['text'];
                } elseif (is_string($part)) {
                    $parts[] = $part;
                }
            }

            return trim(implode(' ', $parts));
        }
    }

    if (isset($body['choices'][0]['text']) && is_string($body['choices'][0]['text'])) {
        return trim($body['choices'][0]['text']);
    }

    if (isset($body['output_text']) && is_string($body['output_text'])) {
        return trim($body['output_text']);
    }

    return '';
}

function ias_get_nebius_debug_data($status_code, $raw_body, $body, $api_url, $model)
{
    $debug_data = array(
        'status_code' => $status_code,
        'api_url' => $api_url,
        'model' => $model,
        'response_keys' => is_array($body) ? array_keys($body) : array(),
        'raw_body_preview' => substr((string) $raw_body, 0, 2000),
    );

    error_log('Internal AI Summary Nebius debug: ' . wp_json_encode($debug_data));

    return $debug_data;
}

function ias_render_summary_html($summary, $class_name = '')
{
    if (!$summary) {
        return '';
    }

    $classes = trim('internal-ai-summary ' . $class_name);

    return sprintf(
        '<aside class="%s" aria-label="%s"><p>%s</p></aside>',
        esc_attr($classes),
        esc_attr__('Page summary', 'internal-ai-summary'),
        esc_html($summary)
    );
}

function ias_summary_shortcode($atts)
{
    if (!is_singular()) {
        return '';
    }

    $atts = shortcode_atts(
        array(
            'class' => '',
        ),
        $atts,
        'internal_ai_summary'
    );

    $post_id = get_the_ID();
    $summary = get_post_meta($post_id, IAS_META_KEY, true);
    $class_name = sanitize_html_class($atts['class']);

    ias_enqueue_style();

    if ($summary) {
        return ias_render_summary_html($summary, $class_name);
    }

    wp_enqueue_script(
        'internal-ai-summary',
        plugin_dir_url(__FILE__) . 'js/ai.js',
        array(),
        '1.0.0',
        true
    );

    wp_localize_script(
        'internal-ai-summary',
        'internalAiSummaryShortcode',
        array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'action' => 'ias_generate_shortcode_summary',
            'postId' => $post_id,
            'nonce' => wp_create_nonce('ias_generate_public_summary_' . $post_id),
            'loaderUrl' => plugin_dir_url(__FILE__) . 'img/loading.gif',
        )
    );

    return sprintf(
        '<div class="internal-ai-summary-placeholder %s" data-ias-summary-placeholder="%d" aria-live="polite"></div>',
        esc_attr($class_name),
        absint($post_id)
    );
}
add_shortcode('internal_ai_summary', 'ias_summary_shortcode');

function ias_add_meta_box()
{
    $post_types = get_post_types(array('public' => true), 'names');

    foreach ($post_types as $post_type) {
        add_meta_box(
            'ias-summary',
            'AI Summary',
            'ias_render_meta_box',
            $post_type,
            'side',
            'default'
        );
    }
}
add_action('add_meta_boxes', 'ias_add_meta_box');

function ias_render_meta_box($post)
{
    $summary = get_post_meta($post->ID, IAS_META_KEY, true);
    wp_nonce_field('ias_save_summary_meta', 'ias_summary_nonce');
    ?>
    <p>
        <textarea id="ias_summary" name="ias_summary" rows="5" class="widefat"><?php echo esc_textarea($summary); ?></textarea>
    </p>
    <p>
        <button type="button" class="button button-secondary" id="ias-generate-summary-button">Generate from rendered content</button>
    </p>
    <pre id="ias-summary-debug" class="ias-summary-debug" hidden></pre>
    <p class="description">Uses WordPress-rendered post content by ID, then saves the generated summary into this field.</p>
    <?php
}

function ias_save_summary_meta($post_id)
{
    if (!isset($_POST['ias_summary_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ias_summary_nonce'])), 'ias_save_summary_meta')) {
        return;
    }

    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
        return;
    }

    if (!current_user_can('edit_post', $post_id)) {
        return;
    }

    if (isset($_POST['ias_summary'])) {
        update_post_meta($post_id, IAS_META_KEY, sanitize_textarea_field(wp_unslash($_POST['ias_summary'])));
    }
}
add_action('save_post', 'ias_save_summary_meta');

function ias_add_admin_menu()
{
    add_options_page(
        'Internal AI Summary',
        'Internal AI Summary',
        'manage_options',
        'internal-ai-summary',
        'ias_render_settings_page'
    );
}
add_action('admin_menu', 'ias_add_admin_menu');

function ias_add_action_links($links)
{
    $settings_link = '<a href="' . esc_url(admin_url('options-general.php?page=internal-ai-summary')) . '">Settings</a>';
    array_unshift($links, $settings_link);

    return $links;
}
add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'ias_add_action_links');

function ias_register_settings()
{
    register_setting('ias_settings_group', IAS_OPTION_API_KEY, 'sanitize_text_field');
    register_setting('ias_settings_group', IAS_OPTION_API_URL, 'esc_url_raw');
    register_setting('ias_settings_group', IAS_OPTION_MODEL, 'sanitize_text_field');
    register_setting('ias_settings_group', IAS_OPTION_MAX_TOKENS, 'absint');
    register_setting('ias_settings_group', IAS_OPTION_SYSTEM_PROMPT, 'sanitize_textarea_field');
}
add_action('admin_init', 'ias_register_settings');

function ias_render_settings_page()
{
    ?>
    <div class="wrap">
        <h1>Internal AI Summary</h1>
        <form method="post" action="options.php">
            <?php settings_fields('ias_settings_group'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="ias_nebius_api_key">Nebius API Key</label></th>
                    <td>
                        <input type="password" id="ias_nebius_api_key" name="<?php echo esc_attr(IAS_OPTION_API_KEY); ?>" class="regular-text" value="<?php echo esc_attr(get_option(IAS_OPTION_API_KEY)); ?>" autocomplete="off" />
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="ias_nebius_api_url">Nebius API URL</label></th>
                    <td>
                        <input type="url" id="ias_nebius_api_url" name="<?php echo esc_attr(IAS_OPTION_API_URL); ?>" class="regular-text" value="<?php echo esc_attr(get_option(IAS_OPTION_API_URL, IAS_DEFAULT_API_URL)); ?>" />
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="ias_nebius_model">Model</label></th>
                    <td>
                        <input type="text" id="ias_nebius_model" name="<?php echo esc_attr(IAS_OPTION_MODEL); ?>" class="regular-text" value="<?php echo esc_attr(get_option(IAS_OPTION_MODEL, IAS_DEFAULT_MODEL)); ?>" />
                        <p class="description">Use the exact model id from Nebius. Default: <?php echo esc_html(IAS_DEFAULT_MODEL); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="ias_max_tokens">Max Output Tokens</label></th>
                    <td>
                        <input type="number" id="ias_max_tokens" name="<?php echo esc_attr(IAS_OPTION_MAX_TOKENS); ?>" class="small-text" min="120" max="600" step="10" value="<?php echo esc_attr(get_option(IAS_OPTION_MAX_TOKENS, IAS_DEFAULT_MAX_TOKENS)); ?>" />
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="ias_system_prompt">System Prompt</label></th>
                    <td>
                        <textarea id="ias_system_prompt" name="<?php echo esc_attr(IAS_OPTION_SYSTEM_PROMPT); ?>" rows="4" class="large-text"><?php echo esc_textarea(get_option(IAS_OPTION_SYSTEM_PROMPT, IAS_DEFAULT_SYSTEM_PROMPT)); ?></textarea>
                    </td>
                </tr>
            </table>
            <?php submit_button(); ?>
        </form>
        <p>Usage: Add the <code>[internal_ai_summary]</code> shortcode to any post or page to display the AI-generated summary. You can also generate a summary from the post edit screen using the "Generate from rendered content" button in the "AI Summary" meta box.</p>
        <p>At the time of page loading, the plugin will attempt to load a cached summary from post meta. If none exists, it will display a placeholder and generate the summary on demand using AJAX when the shortcode is rendered.</p>
    </div>
    <?php
}
