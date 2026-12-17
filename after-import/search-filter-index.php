<?php
// Builds the index of Search & Filter Pro again. Without it, its lists are empty after an import.
// Run it on the local site: wp eval-file - < after-import/search-filter-index.php
if (!class_exists('Search_Filter_Post_Cache')) {
    WP_CLI::error('Search & Filter Pro is not active.');
}
$cache = new Search_Filter_Post_Cache();
$cache->init_cache_options();
$cache->setup_cached_search_forms();
$data = $cache->get_cache_data();
if (empty($data['post_types'])) {
    WP_CLI::error('Search & Filter Pro has no search form.');
}
global $wpdb;
$marks = implode(',', array_fill(0, count($data['post_types']), '%s'));
$ids = $wpdb->get_col($wpdb->prepare(
    "SELECT ID FROM $wpdb->posts WHERE post_type IN ($marks) AND post_status IN ('publish','pending','draft','future','private','inherit') ORDER BY ID",
    $data['post_types']
));
$cache->empty_cache();
wp_suspend_cache_addition(true);
foreach ($ids as $id) {
    $cache->update_post_cache((int) $id);
}
$state = ['status' => 'finished', 'restart' => false, 'locked' => false, 'process_id' => 0, 'progress_percent' => 100, 'cache_list' => [], 'caching_data' => $data,
    'current_post_index' => count($ids), 'total_post_index' => count($ids), 'last_update' => time()];
update_option('search-filter-cache', array_merge((array) get_option('search-filter-cache', []), $state), false);
WP_CLI::success(count($ids) . ' posts in the index.');
