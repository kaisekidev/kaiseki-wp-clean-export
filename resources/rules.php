<?php

declare(strict_types=1);

/**
 * The built-in rules for WordPress and common plugins. The file of a site adds to them (see README).
 *
 * What is not listed here or in the site file is not exported and appears in the report as UNKNOWN. "!name" means: known,
 * left out on purpose, so it does not appear in the report. "*" is a wildcard.
 */

// Tables with no rows in the export: submissions, orders, votes, sessions, mail, security, search and consent logs, caches and
// indexes that their plugin builds again. These tables are not read.
$structure = [
    'links signups failed_jobs queue',
    'actionscheduler_actions actionscheduler_claims actionscheduler_groups actionscheduler_logs',
    // Forms
    'gf_entry gf_entry_meta gf_entry_notes gf_draft_submissions gf_form_view gf_form_revisions gf_rest_api_keys gf_addon_feed rg_zapier',
    'rg_lead rg_lead_detail rg_lead_detail_long rg_lead_meta rg_lead_notes rg_form_view rg_incomplete_submissions',
    'nf3_chunks ninja_forms_uploads hustle_entries hustle_entries_meta hustle_tracking db7_forms cf7dbplugin_submits',
    // Shop
    'woocommerce_order_items woocommerce_order_itemmeta woocommerce_payment_tokens woocommerce_payment_tokenmeta woocommerce_sessions',
    'woocommerce_api_keys woocommerce_log woocommerce_downloadable_product_permissions wc_download_log wc_webhooks wc_orders wc_orders_meta',
    'wc_order_addresses wc_order_operational_data wc_order_stats wc_order_product_lookup wc_order_tax_lookup wc_order_coupon_lookup',
    'wc_customer_lookup wc_admin_notes wc_admin_note_actions wc_rate_limits wc_reserved_stock mailchimp_carts mailchimp_jobs',
    'shopwp_customers shopwp_orders shopwp_shop wps_settings_connection wps_settings_license wps_settings_syncing',
    // Consent
    'borlabs_cookie_consent_log borlabs_cookie_consent_logs borlabs_cookie_consent_stats_day borlabs_cookie_consent_stats_day_grp',
    'borlabs_cookie_consent_stats_hour borlabs_cookie_consent_stats_hour_grp borlabs_cookie_legacy_consent_log borlabs_cookie_legacy_statistics',
    'borlabs_cookie_statistics borlabs_cookie_logs borlabs_cookie_jobs borlabs_cookie_cloud_scans borlabs_cookie_cloud_scan_cookies',
    'borlabs_cookie_cloud_scan_ext_res borlabs_cookie_cloud_scan_suggests',
    // Mail
    'wpmailsmtp_debug_events wpmailsmtp_tasks_meta wpmailsmtp_emails_log wpml_mails email_log',
    // Security and activity
    'activity_log aryo_activity_log wsal_metadata wsal_occurrences patchstack_event_log patchstack_firewall_log patchstack_logic gglcptch_allowlist',
    'redirection_404 redirection_logs login_redirects simple_history simple_history_contexts safe_staging_log',
    // People: logins, votes, avatars, statistics
    'social_users avatar_privacy avatar_privacy_hashes totalpoll_entries totalpoll_log totalpoll_votes presto_player_visits',
    'presto_player_email_collection presto_player_webhooks h5p_results h5p_events h5p_contents_user_data h5p_tmpfiles h5p_counters',
    'pum_subscribers pum_analytics_events pum_analytics_sessions pum_analytics_visitors pp_group_members ac_segments',
    // Search
    'relevanssi relevanssi_log relevanssi_tracking search_filter_cache search_filter_term_results',
    'yoast_indexable yoast_indexable_hierarchy yoast_seo_links yoast_seo_meta yoast_expiring_store yoast_prominent_words yarpp_related_cache',
    // Caches, queues and reports of tools
    'blc_filters blc_instances blc_links blc_synch mclean_cache mclean_duplicates mclean_operations mclean_refs mclean_runs mclean_scan mclean_support mclean_work',
    'wpr_above_the_fold wpr_lazy_render_content wpr_rocket_cache wpr_rocket_cdn wpr_rucss_used_css wpr_performance_monitoring wpr_preconnect_external_domains wpr_preload_fonts',
    'pmxi_files pmxi_hash pmxi_history pmxi_images pmxi_imports pmxi_posts pmxi_templates ewwwio_images ewwwio_pages ewwwio_queue jetpack_sync_queue',
    'shortpixel_folders shortpixel_meta shortpixel_queue smush_dir_images wcsc_error_logs wcsc_logs postexpirator_debug ppi_errors ppi_imported ppi_runs',
    'ppfuture_actions_args ppfuture_event_driven_actions ppfuture_event_driven_actions_log ppfuture_notifications ppfuture_workflow_scheduled_steps',
    'stellarwp_tec_migration_executions stellarwp_tec_migration_logs shepherd_tec_tasks tec_kv_cache tm_tasks tm_taskmeta',
];

return [
    // The accounts that stay as they are: a domain or a whole address. None is built in: only the file of a site can keep one.
    'keep_accounts' => [],

    // name => 'structure', or the known columns. "column~" is cleaned of addresses and secrets. "post:column" exports a row only
    // when the post in that column is exported. A column that is not listed is exported empty
    // and reported; "!column" is the same without the report.
    'tables' => array_fill_keys(explode(' ', implode(' ', $structure)), 'structure') + [
        // Gravity Forms, Ninja Forms, Hustle: the forms without their submissions
        'gf_form' => 'id title date_created date_updated is_active is_trash',
        'gf_form_meta' => 'form_id display_meta~ entries_grid_meta~ confirmations~ notifications~',
        'nf3_actions' => 'id title key type active parent_id created_at updated_at',
        'nf3_action_meta' => 'id parent_id key value~ meta_key meta_value~',
        'nf3_fields' => 'id label key type parent_id created_at updated_at field_label field_key order required default_value label_pos personally_identifiable',
        'nf3_field_meta' => 'id parent_id key value~ meta_key meta_value~',
        'nf3_forms' => 'id title key created_at updated_at form_title default_label_pos show_title clear_complete hide_complete logged_in seq_num !views !subs',
        'nf3_form_meta' => 'id parent_id key value~ meta_key meta_value~',
        'nf3_objects' => 'id type title created_at updated_at object_title',
        'nf3_object_meta' => 'id parent_id key value~ meta_key meta_value~',
        'nf3_relationships' => 'id child_id child_type parent_id parent_type created_at updated_at',
        'nf3_upgrades' => 'id cache~ stage maintenance',
        'hustle_modules' => 'module_id blog_id module_name module_type active module_mode',
        'hustle_modules_meta' => 'meta_id module_id meta_key meta_value~',
        // Borlabs Cookie: the configuration
        'borlabs_cookie_compatibility_patches' => 'id borlabs_service_package_key key file_name hash',
        'borlabs_cookie_content_blockers' => 'id provider_id service_id borlabs_service_package_key key description javascript_global javascript_initialization language language_strings name preview_css preview_html preview_image repeatable_settings_fields~ settings_fields~ status undeletable',
        'borlabs_cookie_content_blocker_locations' => 'id content_blocker_id hostname path',
        'borlabs_cookie_countries' => 'id country_code is_european_union',
        'borlabs_cookie_iab_tcf_vendors' => 'id vendor_id cookie_max_age_seconds data_declaration data_retention device_storage_disclosure_url features leg_int_purposes name purposes special_features special_purposes urls uses_cookies uses_non_cookie_access status',
        'borlabs_cookie_packages' => 'id borlabs_service_package_key borlabs_service_package_successor_key borlabs_service_package_version borlabs_service_updated_at auto_update_enabled auto_update_overwrite_code auto_update_overwrite_translation category components installed_at is_deprecated is_featured name required_borlabs_cookie_version thumbnail translations type updated_at version',
        'borlabs_cookie_providers' => 'id borlabs_service_package_key borlabs_service_provider_key iab_vendor_id key address~ cookie_url description~ language name opt_out_url~ partners~ privacy_url~ undeletable',
        'borlabs_cookie_script_blockers' => 'id borlabs_service_package_key key name handles on_exist phrases status undeletable',
        'borlabs_cookie_services' => 'id provider_id service_group_id borlabs_service_package_key key description fallback_code language name opt_in_code opt_out_code position repeatable_settings_fields~ settings_fields~ status undeletable',
        'borlabs_cookie_service_cookies' => 'id service_id description hostname lifetime name path purpose type',
        'borlabs_cookie_service_groups' => 'id key description language name position pre_selected status undeletable',
        'borlabs_cookie_service_locations' => 'id service_id hostname path',
        'borlabs_cookie_service_options' => 'id service_id description language type',
        'borlabs_cookie_style_blockers' => 'id borlabs_service_package_key key handles name phrases status undeletable',
        'borlabs_cookie_legacy_content_blocker' => 'id content_blocker_id language name description privacy_policy_url hosts preview_html preview_css global_js init_js settings~ status undeletable',
        'borlabs_cookie_legacy_cookies' => 'id cookie_id language cookie_group_id service name provider~ purpose privacy_policy_url hosts cookie_name cookie_expiry opt_in_js opt_out_js fallback_js settings~ position status undeletable',
        'borlabs_cookie_legacy_groups' => 'id group_id language name description pre_selected position status undeletable',
        'borlabs_cookie_legacy_script_blocker' => 'id script_blocker_id name handles js_block_phrases status undeletable',
        // WooCommerce: the catalogue and the shop settings
        'woocommerce_attribute_taxonomies' => 'attribute_id attribute_name attribute_label attribute_type attribute_orderby attribute_public',
        'woocommerce_shipping_zones' => 'zone_id zone_name zone_order',
        'woocommerce_shipping_zone_locations' => 'location_id zone_id location_code location_type',
        'woocommerce_shipping_zone_methods' => 'zone_id instance_id method_id method_order is_enabled',
        'woocommerce_tax_rates' => 'tax_rate_id tax_rate_country tax_rate_state tax_rate tax_rate_name tax_rate_priority tax_rate_compound tax_rate_shipping tax_rate_order tax_rate_class',
        'woocommerce_tax_rate_locations' => 'location_id location_code tax_rate_id location_type',
        'wc_product_meta_lookup' => 'post:product_id sku virtual downloadable min_price max_price onsale stock_quantity stock_status rating_count average_rating total_sales tax_status tax_class global_unique_id',
        'wc_product_attributes_lookup' => 'product_id post:product_or_parent_id taxonomy term_id is_variation_attribute in_stock',
        'wc_tax_rate_classes' => 'tax_rate_class_id name slug',
        'wc_category_lookup' => 'category_tree_id category_id',
        // Other plugins
        'relevanssi_stopwords' => 'stopword',
        'redirection_items' => 'id url match_url match_data regex position last_count last_access group_id status action_type action_code action_data match_type title',
        'redirection_groups' => 'id name tracking module_id status position',
        'yoast_migrations' => 'id version',
        'yoast_primary_term' => 'id post:post_id term_id taxonomy created_at updated_at blog_id',
        'tec_events' => 'event_id post:post_id start_date end_date timezone start_date_utc end_date_utc duration updated_at hash rset',
        'tec_occurrences' => 'occurrence_id event_id post:post_id start_date start_date_utc end_date end_date_utc duration hash updated_at has_recurrence sequence is_rdate',
        'h5p_contents' => 'id created_at updated_at user_id title library_id parameters filtered slug embed_type disable content_type source year_from year_to license license_version license_extras default_language a11y_title !authors !author_comments !changes',
        'h5p_contents_libraries' => 'content_id library_id dependency_type weight drop_css',
        'h5p_contents_tags' => 'content_id tag_id',
        'h5p_tags' => 'id name',
        'h5p_libraries' => 'id created_at updated_at name title major_version minor_version patch_version runnable restricted fullscreen embed_types preloaded_js preloaded_css drop_library_css semantics tutorial_url has_icon metadata_settings add_to',
        'h5p_libraries_cachedassets' => 'library_id hash',
        'h5p_libraries_hub_cache' => 'id machine_name major_version minor_version patch_version h5p_major_version h5p_minor_version title summary description icon created_at updated_at is_recommended popularity screenshots license example tutorial keywords categories owner',
        'h5p_libraries_languages' => 'library_id language_code translation',
        'h5p_libraries_libraries' => 'library_id required_library_id dependency_type',
        'admin_columns' => 'id list_id list_key title columns~ settings~ date_created date_modified',
        'apmm_custom_theme' => 'theme_id title slug theme_settings~ created modified',
        'apmm_menugrouplists' => 'id menuid group_type widget_details~ totalgroup group_details~',
        'pp_circles' => 'ID group_type group_id circle_type post_type',
        'pp_conditions' => 'assignment_id attribute condition_name scope item_source item_id assign_for mode inherited_from',
        'pp_groups' => 'ID metagroup_id metagroup_type !group_name !group_description',
        'ppc_exceptions' => 'exception_id agent_type agent_id for_item_source for_item_type for_item_status operation mod_type via_item_source via_item_type assigner_id',
        'ppc_exception_items' => 'eitem_id exception_id item_id assign_for inherited_from assigner_id',
        'ppc_roles' => 'assignment_id agent_id agent_type role_name assigner_id',
        'wpmembers_user_search_crud' => 'meta_key',
        'ppma_author_categories' => 'id category_name plural_name slug category_order category_status created_at meta_data~',
        'ppma_author_categories_meta' => 'meta_id category_id meta_key meta_value~',
        'ppma_author_relationships' => 'id category_id category_slug post:post_id author_term_id author_user_id',
        'presto_player_presets' => 'id name slug icon skin play-large rewind play fast-forward progress current-time mute volume speed pip fullscreen captions reset_on_end auto_hide captions_enabled save_player_position sticky_scroll sticky_scroll_position on_video_end play_video_viewport hide_youtube lazy_load_youtube hide_logo border_radius caption_style caption_background is_locked cta~ watermark~ search~ email_collection~ action_bar~ created_by created_at updated_at deleted_at',
        'presto_player_audio_presets' => 'id name slug icon skin rewind play play-large fast-forward progress current-time mute volume speed pip reset_on_end save_player_position sticky_scroll sticky_scroll_position on_video_end play_video_viewport hide_logo border_radius background_color control_color is_locked cta~ email_collection~ action_bar~ created_by created_at updated_at deleted_at',
        'presto_player_videos' => 'id title type external_id attachment_id post_id src created_by created_at updated_at deleted_at',
        'shopwp_collections' => 'id postId collectionId description descriptionHtml handle image productsCount ruleSet seo sortOrder title updatedAt',
        'shopwp_collects' => 'id collectId productId collectionId position',
        'shopwp_images' => 'id imageId collectionId productId altText width height url isFeatured',
        'shopwp_metafields' => 'id metafieldId productId createdAt type updatedAt',
        'shopwp_options' => 'id optionId productId name optionPosition optionValues',
        'shopwp_products' => 'id postId productId createdAt customProductType description descriptionHtml featuredImage handle hasOnlyDefaultVariant hasOutOfStockVariants isGiftCard mediaCount onlineStoreUrl options priceRangeV2 productType publishedAt seo status tags title totalInventory totalVariants tracksInventory updatedAt vendor collections',
        'shopwp_tags' => 'id productId tag',
        // Without this row ShopWP stops every page. Left out: keys, webhooks and the login for customers.
        'wps_settings_general' => 'id url_products url_collections enable_default_pages enable_products_page enable_collections_page num_posts styles_all styles_core styles_grid plugin_name plugin_textdomain plugin_version compatibility_plugin_version plugin_author price_with_currency currency_display_style language_code country_code currency_symbol currency_code currency_sign cart_loaded title_as_alt selective_sync_all selective_sync_shop selective_sync_products selective_sync_collections selective_sync_images selective_sync_metafields selective_sync_customers selective_sync_orders selective_sync_tags selective_sync_variants selective_sync_options products_link_to products_link_target show_breadcrumbs hide_pagination pagination_load_more_button_color global_border_radius align_height is_free is_pro related_products_show related_products_sort related_products_amount save_connection_only app_uninstalled items_per_request enable_beta enable_cart_terms enable_customer_accounts cart_terms_content~ cart_checkout_button_text enable_cart_notes cart_notes_placeholder~ note_required add_to_cart_color variant_color dropdown_button_text_color checkout_color cart_icon_color cart_icon_background_color cart_counter_background_color cart_counter_text_color products_heading_toggle products_plp_descriptions_toggle products_heading collections_heading_toggle collections_heading related_products_heading_toggle related_products_heading products_images_sizing_toggle products_images_sizing_width products_images_sizing_height products_images_sizing_crop products_images_sizing_scale products_images_show_zoom products_thumbnail_images_sizing_toggle products_thumbnail_images_sizing_width products_thumbnail_images_sizing_height products_thumbnail_images_sizing_crop products_thumbnail_images_sizing_scale collections_images_sizing_toggle collections_images_sizing_width collections_images_sizing_height collections_images_sizing_crop collections_images_sizing_scale related_products_images_sizing_toggle related_products_images_sizing_width related_products_images_sizing_height related_products_images_sizing_crop related_products_images_sizing_scale enable_custom_checkout_domain products_compare_at products_show_price_range checkout_button_target show_fixed_cart_tab cart_conditional_fixed_tab_loading cart_conditional_manually_selected_pages pricing_local_currency_toggle pricing_local_currency_with_base is_syncing_posts search_by plugin_free_basename account_page_login account_page_register account_page_account account_page_forgot_password account_page_set_password hide_decimals enable_data_cache data_cache_length direct_checkout enable_automatic_syncing allow_tracking sync_media variant_style wizard_completed default_pages_created enable_discount_codes yotpo_reviews subscriptions show_estimated_tax sync_featured_images_only clear_before_sync sync_products_as_draft sync_into_post_meta sync_cron_interval include_metafields_on_payload skip_draft_products cart_max_quantity add_attrs_to_order javascript_overrides~ checkout_button_text_color',
        'shopwp_variants' => 'id variantId productId availableForSale barcode compareAtPrice createdAt displayName image inventoryPolicy inventoryQuantity position price selectedOptions sku taxable title updatedAt weight weightUnit',
    ],

    // content: exported unchanged. settings: addresses and secrets are removed. skip: known, never exported.
    'post_types' => array_fill_keys(explode(' ', 'post page attachment nav_menu_item wp_block wp_template wp_template_part wp_global_styles wp_navigation wp_font_family wp_font_face custom_css '
        . 'product product_variation tablepress_table tribe_events tribe_venue tribe_organizer ml-slider'), 'content')
        + array_fill_keys(explode(' ', 'acf acf-field acf-field-group acf-taxonomy acf-post-type acf-ui-options-page popup popup_theme wpcf7_contact_form '
        . 'redirect_rule search-filter-widget wpmm_theme ppma_boxes ppmacf_field ppmacf_layout ep-synonym shopwp_shortcodes'), 'settings')
        + array_fill_keys(explode(' ', 'revision oembed_cache customize_changeset user_request nf_sub flamingo_inbound flamingo_contact flamingo_outbound feedback '
        . 'shop_order shop_order_refund shop_order_placehold shop_subscription shop_coupon shop_webhook scheduled-action wpforms_log edd_payment give_payment invoice '
        . 'psppnotif_workflow ppfuture_workflow bnfw_notification omapi wmpc-trash tribe-ea-record deleted_event tribe_rsvp_attendees tribe_tpp_attendees tec_tc_attendee tec_tc_order'), 'skip'),

    // An attachment has the status "inherit" and follows the post that it was uploaded to. A post with a password is never exported.
    'post_statuses' => ['publish'],

    // Keys per post type; "*" is for all types. An ACF reference (_name => field_...) follows "name".
    'postmeta' => [
        '*' => explode(' ', '_thumbnail_id _wp_page_template _wp_old_slug _wp_old_date _yoast_wpseo_* footnotes inline_featured_image classic-editor-remember enclosure '
            . '_dp_original _ez-toc-* _relevanssi_* _rocket_exclude_* ep_exclude_from_search _force_https '
            . '!_edit_last !_edit_lock !_oembed_* !_encloseme !_pingme !_acf_changed !_wp_desired_post_slug !_wp_trash_* !_yoast_indexnow_last_ping !_yoast_post_redirect_info '
            . '!_dp_has_rewrite_republish_copy !_expiration-date* !expiration_log !_pp_* !ppma_authors_name !_ppma_* !pw_spe_expiration !_relevanssi_related_posts'),
        'attachment' => explode(' ', '_wp_attached_file _wp_attachment_metadata _wp_attachment_image_alt _wp_attachment_backup_sizes _wp_attachment_context '
            . 'theiaSmartThumbnails_position ml-slider_type ml-slider_settings _meta_slider_slide_* !wp-smpro-smush-data !wp-smush-lossy !wp-smush-resize_savings !_shortpixel_status !_rs_file_key !_emr_replace_author'),
        'nav_menu_item' => ['_menu_item_*'],
        'acf' => ['field_*', 'hide_on_screen', 'layout', 'position', 'rule'],
        'product' => $product = explode(' ', '_backorders _button_text _children _crosssell_ids _default_attributes _download_expiry _download_limit _downloadable _downloadable_files _height '
            . '_length _low_stock_amount _manage_stock _product_attributes _product_image_gallery _product_url _product_version _purchase_note _regular_price _sale_price _price '
            . '_sale_price_dates_from _sale_price_dates_to _sku _sold_individually _stock _stock_status _tax_class _tax_status _upsell_ids _variation_description _virtual '
            . '_wc_average_rating _wc_rating_count _wc_review_count _weight _width _wpcom_is_markdown total_sales attribute_*'),
        'product_variation' => $product,
        'popup' => ['popup_*', 'data_version', 'enabled', 'pum_example_popup', '_pum_*', 'om_disable_all_campaigns'],
        'popup_theme' => ['popup_theme_*', '_pum_*'],
        'wpcf7_contact_form' => ['_form', '_mail', '_mail_2', '_messages', '_additional_settings', '_locale', '!_config_errors'],
        'redirect_rule' => ['_redirect_rule_*'],
        'search-filter-widget' => ['_search-filter-*'],
        'ml-slider' => ['ml-slider_settings', 'metaslider_slideshow_theme'],
        'tablepress_table' => ['_tablepress_table_options', '_tablepress_table_visibility'],
        'tribe_events' => $tribe = ['_Event*', '_Venue*', '_Organizer*', '_tribe_*', '!_tribe_*attendee*', '!_tribe_ticket*', '!_tribe_modified_fields', '!_tec_ct*'],
        'tribe_venue' => $tribe,
        'tribe_organizer' => $tribe,
        'ppma_boxes' => ['ppma_boxes_*'],
        'ppmacf_field' => ['ppmacf_*'],
        'shopwp_shortcodes' => ['layout_type'],
    ],

    // For the accounts that are made up. An account that stays (keep_accounts) keeps all meta except login secrets. nickname, first_name and last_name are made up.
    'usermeta' => explode(' ', '{prefix}capabilities {prefix}user_level {prefix}user-settings {prefix}user-settings-time {prefix}persisted_preferences {prefix}media_library_mode rich_editing syntax_highlighting '
        . 'comment_shortcuts admin_color use_ssl show_admin_bar_front locale dismissed_wp_pointers closedpostboxes_* metaboxhidden_* meta-box-order_* screen_layout_* '
        . 'managenav-menuscolumnshidden manage*columnshidden nav_menu_recently_edited edit_*_per_page upload_per_page users_per_page acf_user_settings '
        // known and left out
        . '!session_tokens !_application_passwords !description !community-events-location !default_password_nag !*_wp_reviews_* !_pum_* !*dismiss* !wp_mail_smtp_* !wpseo_* !_yoast_* '
        . '!*_yoast_notifications !facebook !instagram !googleplus !gform_recent_forms !gform_entries_screen_options !rocket* !{prefix}dashboard_quick_press_last_post_id !{prefix}nf_* !{prefix}ac_preferences_* '
        . '!ac_preferences_* !manageedit-*columnshidden-form-*'),

    'comment_types' => ['', 'comment', 'pingback', 'trackback', 'review'],
    'commentmeta' => ['rating', 'verified', '!akismet_*', '!_wp_trash_*'],

    // keep, skip, or fake: the term stands for a person and gets a made-up name.
    'taxonomies' => array_fill_keys(explode(' ', 'category post_tag post_format nav_menu link_category wp_theme wp_template_part_area wp_pattern_category product_cat product_tag product_type '
        . 'product_visibility product_shipping_class tribe_events_cat ml-slider media_category'), 'keep')
        + ['author' => 'fake', 'action-group' => 'skip', 'post_status' => 'skip', 'pp_usergroup' => 'skip', 'pp_notify_user' => 'skip', 'pp_notify_email' => 'skip',
            'pp_notify_role' => 'skip', 'pp_editorial_meta' => 'skip', 'following_users' => 'skip'],
    'termmeta' => [
        '*' => ['order', 'thumbnail_id', 'display_type', 'product_count_*', '!_yoast_term_redirect_info'],
        // Only these keys for author terms: the ID lets PublishPress Authors find the (made-up) user.
        'author' => ['user_id', 'user_id_*', 'author_category', '!user_email*', '!user_login*', '!user_url*', '!first_name*', '!last_name*', '!description', '!job_title', '!avatar*'],
    ],

    // Only when the value is a switch, a small number, a version, a time stamp, a colour or a list of IDs: names that are too
    // general to trust, and switches of WordPress. A site file cannot add to this list: it names its options in "options".
    'options_simple' => explode(' ', 'admin_email_lifespan auto_update_core_* blog_public comment_max_links comment_moderation comment_previously_approved comment_registration comments_notify '
        . 'comments_per_page db_upgraded db_version default_email_category default_link_category default_pingback_flag embed_autourls embed_size_* fresh_site gmt_offset hack_file https_migration_required '
        . 'initial_db_version large_size_* link_manager_enabled medium_large_size_* medium_size_* moderation_notify page_comments posts_per_page posts_per_rss require_name_email rss_use_excerpt '
        . 'show_avatars show_comments_cookies_opt_in start_of_week theme_switched thread_comments thread_comments_depth thumbnail_crop thumbnail_size_* uploads_use_yearmonth_folders use_balanceTags '
        . 'use_smilies use_trackback users_can_register wp_calendar_block_has_published_posts wp_force_deactivated_plugins '
        . 'popmake_default_theme disable_popup_* *_version *-version *Version *_db_ver *_children cme_* ep_* mla_* pp_* pum_* rda_* tec_*'),

    // Options are exported after cleaning. Transients are never read.
    'options' => explode(' ', 'siteurl home blogname blogdescription WPLANG admin_email active_plugins template stylesheet current_theme theme_mods_* widget_* sidebars_widgets {prefix}user_roles '
        . 'permalink_structure category_base tag_base date_format time_format timezone_string links_updated_date_format blog_charset html_type default_role default_comments_page rg_form_version default_comment_status default_ping_status '
        . 'show_on_front page_on_front page_for_posts wp_page_for_privacy_policy sticky_posts site_icon site_logo nav_menu_options upload_path upload_url_path avatar_default avatar_rating '
        . 'comment_order close_comments_* default_category default_post_format wp_attachment_pages_enabled wp_collaboration_enabled uninstall_plugins bedrock_autoloader '
        // ACF option pages and plugin settings
        . 'options_* _options_* acf_version acf_site_health cptui_* duplicate_post_* tadv_settings tadv_admin_settings image_default_* classic-editor-* disable_comments_options bodhi_svgs_settings '
        . 'wpseo wpseo_titles wpseo_social wpseo_taxonomy_meta wpseo_llmstxt wpseo-premium-* BorlabsCookie* woocommerce_* rg_gforms_* gform_* ninja_forms_settings nf_form_* wp_rocket_settings '
        . 'rocket_* relevanssi_* WP_Email_Encoder_Bundle_options capsman_frontend_features_elements elasticpress_weighting wpseo_news wpmc_options relevanssi_index_user_fields relevanssi_trim_logs gf_db_version gf_previous_db_version gf_rest_api_db_version tribe_events_calendar_options tribe_customizer cpac_options_* ac_sorting_* presspermit_* publishpress_* capability-manager* '
        . 'multiple_authors_* search-filter* search_filter_* popmake_settings popup_maker_* pum_completed_upgrades pum_db_versions ml-slider* metaslider_* nestedpages_* nested_pages_* mla_taxonomy_support tablepress_* bcn_options '
        . 'redirection_options happyfiles_* expirationdate* ep_feature_settings ep_feature_requirement_statuses ep_host ep_language ep_bulk_setting yarpp xmlsf_* login_designer* rsa_options rda_access_switch rda_access_cap rda_redirect_url rda_enable_profile rda_login_message ez-toc-settings wpuxss_eml_* ACFFA_* acffa_settings cpto_options '
        . 'apmega_settings apmm_* hustle_settings addtoany_options redux-framework* '
        // known and left out: keys, accounts, recipients, people, caches
        . '!auth_key !auth_salt !logged_in_* !nonce_key !nonce_salt !secure_auth_* !secret_key !mailserver_* !recovery_keys !recovery_mode_email_last_sent !new_admin_email !cron !rewrite_rules '
        . '!user_count !recently_activated !recently_edited !*license* !*License* !fs_* !updraft* !patchstack_* !wp_mail_* !wpmandrill* !jetpack_* !jp_sync_* !gravityformsaddon_* !gf_* !dkgfsib* '
        . '!*_api_key* !*_jwt* !*_edd_key !*credentials* !*_log !*_logs !*_query_log* !*_history !*_queue !*_snapshot !*-cache !*_cache_* !*_cached_* !*-cached-* !*_last_* !*_tracker_* !ep_pending_* !ep_unindexable_* !relevanssi_user_* !relevanssi_index !relevanssi_indexed !publishpress_slack* !publishpress_user* !pp_role* !*_remote_* !capsman_backup* !cme_backup* !*_session_* !wpmembers_email* '
        . '!woocommerce_meta_box_errors !woocommerce_queue_* !woocommerce_admin_* !woocommerce_*_from_* !woocommerce_*email* !woocommerce_*_settings !woocommerce_bacs_* !BorlabsCookie*News* !rg_gforms_key !rg_gforms_captcha_* '
        . '!rg_gforms_message !gform_sticky_admin_messages !cpac_options_*users* !ac_sorting_* !theme_mods_*_backup* !moderation_keys !disallowed_keys !ping_sites !auto_core_update_notified !auto_plugin_* !wp_notes_* '
        . '!finished_* !https_detection_errors !can_compress_scripts !blocklist_keys !hustle_hub_* !tec_freemius* !mla_custom_field_mapping !sm_status !action_scheduler_* !schema-* !udp_* !wpmudev_* !edd_* !wsblc_* !safe_staging_openings !safe_staging_cleaned'),

    // These plugins are removed from the list of active plugins: they send mail or copy data to a remote system with production settings.
    'disable_plugins' => explode(' ', 'wp-mail-smtp/* wp-mail-smtp-pro/* post-smtp/* easy-wp-smtp/* fluent-smtp/* smtp-mailer/* wpmandrill/* mailgun/* sendgrid-email-delivery-simplified/* '
        . 'mailin/* mailpoet/* newsletter/* wp-offload-ses* gravityformsmailgun/* gravityformssendgrid/* gravityformspostmark/* bnfw/* updraftplus/* backwpup/* wp-sync-db* wp-migrate-db* '
        . 'gravityformswebhooks/* gravityformszapier/* wpconnect-gf-sendinblue/* patchstack/*'),
];
