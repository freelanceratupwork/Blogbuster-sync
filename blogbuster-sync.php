<?php
/*
Plugin Name: BlogBuster Auto Sync
Description: Automatically syncs BlogBuster articles and sets featured images.
Version: 1.0
Author: Your Name
*/

add_action('init', 'sync_blogbuster_articles_to_wp');

function sync_blogbuster_articles_to_wp() {
    $api_key = 'BB_vSh1ldm63lDQuENzMy05qnBfkJAzCxIz8BblehHjdSw';
    $base_url = 'https://api.blogbuster.so/api/v1';

    $tenant_response = wp_remote_get("$base_url/get_tenants", [
        'headers' => ['X-API-Key' => $api_key]
    ]);

    $tenants = json_decode(wp_remote_retrieve_body($tenant_response), true);
    $tenant_id = $tenants[0]['tenant_id'] ?? null;
    if (!$tenant_id) return;

    $article_response = wp_remote_get("$base_url/get_tenant_articles?tenant_id=$tenant_id", [
        'headers' => ['X-API-Key' => $api_key]
    ]);

    $articles = json_decode(wp_remote_retrieve_body($article_response), true);

    foreach ($articles as $article) {
        if (get_page_by_title($article['title'], OBJECT, 'blogbuster_article')) continue;

        $post_id = wp_insert_post([
            'post_title'   => $article['title'],
            'post_type'    => 'blogbuster_article',
            'post_status'  => 'publish',
            'post_content' => $article['html_content']
        ]);

        if (!is_wp_error($post_id)) {
            update_field('title', $article['title'], $post_id);
            update_field('html_content', $article['html_content'], $post_id);
            update_field('excerpt', $article['excerpt'], $post_id);
            update_field('url_slug', $article['url_slug'], $post_id);
            update_field('keywords', implode(', ', $article['keywords'] ?? []), $post_id);
            update_field('published_at', $article['published_at'], $post_id);
            update_field('author_name', $article['author']['author_name'] ?? '', $post_id);

            if (!empty($article['hero_image_url'])) {
                $image_url = esc_url_raw($article['hero_image_url']);
                $alt_text  = $article['hero_image_alt_text'] ?? '';
                $image_id = set_featured_image_from_url($image_url, $post_id, $alt_text);
                if ($image_id && !is_wp_error($image_id)) {
                    update_field('hero_image_url', $image_id, $post_id);
                }
            }
        }
    }
}

function set_featured_image_from_url($image_url, $post_id, $alt = '') {
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $image_url = str_replace("'", "%27", $image_url);
    $tmp_file = download_url($image_url);
    if (is_wp_error($tmp_file)) return false;

    $file = [
        'name'     => basename($image_url),
        'type'     => mime_content_type($tmp_file),
        'tmp_name' => $tmp_file,
        'error'    => 0,
        'size'     => filesize($tmp_file),
    ];

    $sideload = wp_handle_sideload($file, ['test_form' => false]);
    if (!empty($sideload['error'])) return false;

    $attachment_id = wp_insert_attachment([
        'post_mime_type' => $sideload['type'],
        'post_title'     => sanitize_file_name($file['name']),
        'post_content'   => '',
        'post_status'    => 'inherit',
    ], $sideload['file'], $post_id);

    if (is_wp_error($attachment_id)) return false;

    $attach_data = wp_generate_attachment_metadata($attachment_id, $sideload['file']);
    wp_update_attachment_metadata($attachment_id, $attach_data);

    if (!empty($alt)) {
        update_post_meta($attachment_id, '_wp_attachment_image_alt', sanitize_text_field($alt));
    }

    set_post_thumbnail($post_id, $attachment_id);

    return $attachment_id;
}

// 1. Register Cron Interval (every 2 mins)
add_filter('cron_schedules', function($schedules) {
    $schedules['every_2_minutes'] = [
        'interval' => 120,
        'display'  => __('Every 2 Minutes')
    ];
    return $schedules;
});

// 2. Schedule Cron If Not Exists
if (!wp_next_scheduled('sync_blogbuster_articles_to_wp')) {
    wp_schedule_event(time(), 'every_2_minutes', 'sync_blogbuster_articles_to_wp');
}

// 3. Hook the Sync Function to Cron Action
add_action('sync_blogbuster_articles_to_wp', 'sync_blogbuster_articles_to_wp');

// 4. Add Admin Menu for Manual Trigger
add_action('admin_menu', function () {
    add_menu_page('BlogBuster Sync', 'BlogBuster Sync', 'manage_options', 'blogbuster-sync', 'render_blogbuster_sync_admin');
});

// 5. Render Sync Page & Handle Sync Button
function render_blogbuster_sync_admin() {
    if (isset($_POST['run_blogbuster_sync'])) {
        sync_blogbuster_articles_to_wp();
        echo '<div class="updated"><p><strong>✅ Sync complete!</strong></p></div>';
    }
    echo '<div class="wrap"><h1>Sync BlogBuster Articles</h1>
        <form method="post">
            <input type="submit" name="run_blogbuster_sync" class="button button-primary" value="Sync Now">
        </form>
    </div>';
}
