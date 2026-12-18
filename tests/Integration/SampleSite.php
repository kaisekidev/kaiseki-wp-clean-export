<?php

declare(strict_types=1);

namespace Kaiseki\Test\WordPress\CleanExport\Integration;

use mysqli;

use function array_keys;
use function array_map;
use function implode;
use function serialize;
use function strtolower;
use function strtr;
use function substr;
use function ucfirst;

/**
 * Fills a database with a small invented site. Its table prefix starts with a digit.
 */
final class SampleSite
{
    public const PREFIX = '5site_';

    /** Every kind of character that could break a statement or a line of the dump. */
    public const BODY = "Line 1\nLine 2 \\ 'quotes' \"double\" \0 emoji 🎿 office@public.example <img class=\"wp-image-25\">;\nDROP TABLE x;\n-- end";

    /** The rules of the site, as a project writes them. */
    public const RULES = [
        'keep_accounts' => ['agency.example', 'editor@client.example'],
        'postmeta' => ['post' => ['museum_*', '!museum_secret']],
        'postmeta_parts' => ['post/museum_record' => ['name', 'mail', 'phone if state=Active']],
    ];

    private const ANNA = 'anna.muster@example.com';

    public function __construct(private readonly mysqli $db)
    {
    }

    public function create(): void
    {
        $this->db->set_charset('utf8mb4');
        $this->db->query("SET sql_mode=''");
        $this->tables();
        $this->users();
        $this->posts();
        $this->comments();
        $this->terms();
        $this->options();
        $this->files();
        $this->plugins();
    }

    private function tables(): void
    {
        $p = self::PREFIX;
        $id = 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $number = 'BIGINT UNSIGNED NOT NULL DEFAULT 0';
        $date = "DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00'";
        $text = static fn(int $size): string => "VARCHAR($size) NOT NULL DEFAULT ''";
        $tables = [
            'users' => "ID $id, user_login {$text(60)}, user_pass {$text(255)}, user_nicename {$text(50)}, user_email {$text(100)}, user_url {$text(100)},
                user_registered $date, user_activation_key {$text(255)}, user_status INT NOT NULL DEFAULT 0, display_name {$text(250)}, crm_note VARCHAR(200) NOT NULL DEFAULT 'ask " . self::ANNA . "' COMMENT 'Anna knows'",
            'posts' => "ID $id, post_author $number, post_date $date, post_content LONGTEXT NOT NULL, post_title TEXT NOT NULL, post_excerpt TEXT NOT NULL,
                post_status VARCHAR(20) NOT NULL DEFAULT 'publish', post_password {$text(255)}, post_name {$text(200)}, post_content_filtered LONGTEXT NOT NULL,
                post_parent $number, post_type VARCHAR(20) NOT NULL DEFAULT 'post'",
            'comments' => "comment_ID $id, comment_post_ID $number, comment_author TINYTEXT NOT NULL, comment_author_email {$text(100)}, comment_author_url {$text(200)},
                comment_author_IP {$text(100)}, comment_content TEXT NOT NULL, comment_agent {$text(255)}, comment_type VARCHAR(20) NOT NULL DEFAULT 'comment', user_id $number",
            'terms' => "term_id $id, name {$text(200)}, slug {$text(200)}, term_group BIGINT NOT NULL DEFAULT 0",
            'term_taxonomy' => "term_taxonomy_id $id, term_id $number, taxonomy {$text(32)}, description LONGTEXT NOT NULL, parent $number, count BIGINT NOT NULL DEFAULT 0",
            'term_relationships' => "object_id $number, term_taxonomy_id $number, term_order INT NOT NULL DEFAULT 0, PRIMARY KEY (object_id, term_taxonomy_id)",
            'options' => "option_id $id, option_name VARCHAR(191) NOT NULL DEFAULT '' UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes'",
            'gf_form_meta' => 'form_id MEDIUMINT UNSIGNED NOT NULL PRIMARY KEY, display_meta LONGTEXT, notifications LONGTEXT',
            'nf3_action_meta' => 'id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, parent_id INT, `key` LONGTEXT, `value` LONGTEXT',
            'yoast_primary_term' => 'id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, post_id BIGINT, term_id BIGINT',
            'brandnew_crm' => 'id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, email TEXT',
            'wpmembers_user_search_crud' => 'meta_key VARCHAR(255), bin VARBINARY(20), flag BIT(1), total INT AS (1+1) VIRTUAL',
        ];
        foreach (['usermeta' => ['umeta_id', 'user_id'], 'postmeta' => ['meta_id', 'post_id'], 'commentmeta' => ['meta_id', 'comment_id'], 'termmeta' => ['meta_id', 'term_id']] as $name => [$key, $owner]) {
            $tables[$name] = "$key $id, $owner $number, meta_key VARCHAR(255), meta_value LONGTEXT";
        }
        foreach ($tables as $name => $columns) {
            $this->db->query("CREATE TABLE `$p$name` ($columns) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='made by Anna Muster'");
        }
        $this->db->query("CREATE TABLE `{$p}gf_entry` (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, ip VARCHAR(39)) ENGINE=InnoDB AUTO_INCREMENT=5000");
        $this->db->query('CREATE TABLE someone_elses (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, email TEXT)');
        $this->db->query("CREATE VIEW `{$p}mail_view` AS SELECT user_email FROM `{$p}users`");
    }

    private function users(): void
    {
        $users = [
            1 => ['agencyadmin', 'Admin@agency.example'],
            2 => ['annamuster', self::ANNA],
            3 => ['mallory', 'x@agency.example.com'],
            4 => ['trudy', 'x@notagency.example'],
            5 => ['clienteditor', 'editor@client.example'],
            6 => ['clientother', 'other@client.example'],
        ];
        foreach ($users as $id => [$login, $mail]) {
            // WordPress makes the slug from the login, also from one that is an address.
            $nicename = [3 => 'mallory%40example.com', 6 => 'otherclient-example'][$id] ?? $login;
            $this->insert('users', ['ID' => $id, 'user_login' => $login, 'user_pass' => '$P$hash' . $id, 'user_nicename' => $nicename, 'user_email' => $mail,
                'user_url' => "https://$login.example", 'user_registered' => '2021-05-17 08:09:10', 'user_activation_key' => "key$id",
                'display_name' => $id === 3 ? 'mallory@example.com' : ucfirst($login) . ' Muster', 'crm_note' => 'calls at night']);
        }
        $this->meta('usermeta', 'user_id', [
            [1, 'session_tokens', 'a:1:{s:1:"t";i:1;}'], [1, '_application_passwords', 'x'], [1, 'fb_user_access_token', 'x'], [1, 'first_name', 'Alex'],
            [1, 'anything', 'stays'], [1, 'saved_filter', self::ANNA],
            [2, 'session_tokens', 'x'], [2, 'first_name', 'Anna'], [2, 'last_name', 'Muster'], [2, 'nickname', 'annamuster'], [2, 'phone1', '0664 1234567'],
            [2, 'description', 'Writes about museums. Mail ' . self::ANNA], [2, 'facebook', 'https://facebook.example/annamuster'],
            [2, '_two_factor_totp_key', 'JBSWY3DPEHPK3PXP'], [2, 'wpseo_title', 'Anna'], [2, 'api_key', 'abc123'],
            [4, '_two_factor_totp_key', 'JBSWY3DPEHPK3PXP'], [4, 'api_key', 'abc123'],
            [2, self::PREFIX . 'capabilities', 'a:1:{s:10:"subscriber";b:1;}'], [2, 'wp_capabilities', 'x'], [2, 'favourite_' . self::ANNA, '1'], [2, 'closedpostboxes_' . self::ANNA, ''],
            [1, 'seen_' . self::ANNA, '1'], [1, 'note', 'call anna&#x40;example.com'],
            [5, 'session_tokens', 'x'], [5, 'contact', 'editor@client.example'], [5, 'colleague', 'other@client.example'],
            [99, 'rich_editing', 'true'],
        ]);
    }

    private function posts(): void
    {
        $posts = [
            // The author terms of post 10 name other accounts than post_author. Account 4 writes only what the site does not show.
            [10, 'post', 'publish', ['post_content' => self::BODY, 'post_author' => 4]], [11, 'post', 'draft', ['post_author' => 4]], [12, 'post', 'private', ['post_author' => 4]],
            [13, 'post', 'publish', ['post_password' => 'geheim', 'post_author' => 4]],
            [14, 'revision', 'inherit', ['post_parent' => 10]], [15, 'nf_sub'], [16, 'shop_order'], [17, 'brand_new_type'],
            [18, 'user_request', 'publish', ['post_title' => self::ANNA]], [19, 'POST'],
            [20, 'attachment', 'inherit', ['post_parent' => 10, 'post_author' => 4]], [21, 'attachment', 'inherit', ['post_parent' => 11]], [22, 'attachment', 'inherit', ['post_parent' => 11]],
            [23, 'attachment', 'inherit'], [24, 'attachment', 'inherit', ['post_parent' => 15]], [25, 'attachment', 'inherit', ['post_parent' => 11]],
            [26, 'attachment', 'inherit', ['post_parent' => 11]], [27, 'attachment', 'inherit', ['post_parent' => 11]],
            // A deleted parent, a password of one space, a status that nobody knows, and files that only look used
            [31, 'attachment', 'inherit', ['post_parent' => 999]], [32, 'post', 'publish', ['post_password' => ' ', 'post_author' => 4]], [33, 'post', 'archive', ['post_author' => 4]],
            [1, 'attachment', 'inherit', ['post_parent' => 11]], [3, 'attachment', 'inherit', ['post_parent' => 11]],
            [34, 'page', 'publish', ['post_content' => '<!-- wp:navigation-link {"type":"category","id":3} /-->', 'post_author' => 3]],
            [30, 'wpcf7_contact_form', 'publish', ['post_content' => 'To: ' . self::ANNA]],
        ];
        foreach ($posts as $post) {
            [$id, $type] = $post;
            $this->insert('posts', ($post[3] ?? []) + ['ID' => $id, 'post_author' => 2, 'post_type' => $type, 'post_status' => $post[2] ?? 'publish',
                'post_title' => "Title $id", 'post_content' => "Content $id", 'post_excerpt' => '', 'post_content_filtered' => '']);
        }
        $record = ['id' => 5, 'name' => 'Testmuseum', 'owner' => 'Berta Beispiel', 'mail' => 'museum@example.com', 'phone' => '+43 1 2345678', 'state' => 'Active'];
        $field = 'field_5f0a1b2c3d4e5';
        $this->meta('postmeta', 'post_id', [
            [10, 'museum_record', serialize($record)], [30, 'museum_record', serialize($record)], [11, 'museum_record', serialize(['name' => 'Geheim'] + $record)],
            [15, 'museum_record', serialize(['state' => 'Hidden'] + $record)],
            [10, '_thumbnail_id', '22'], [10, '_wp_page_template', 'x.php'], [10, 'private_phone', '0664 1234567'], [10, '_private_phone', $field],
            [10, 'museum_secret', 'x'], [10, null, 'x'], [10, 'museum_gallery', serialize(['26'])], [10, 'private_image', '27'],
            [10, 'museum_title', 'Haus'], [10, '_museum_title', $field], [10, '_museum_name', 'Anna Muster'], [10, 'museum_name', 'Haus 2'],
            [15, '_thumbnail_id', '24'], [15, '_field_1', self::ANNA], [11, '_wp_page_template', 'x'], [16, '_billing_email', self::ANNA],
            [30, '_mail', serialize(['recipient' => self::ANNA, 'subject' => 'Grüße', 'api_key' => 'abc123'])],
            [20, '_wp_attachment_metadata', serialize(self::picture('Foto: ' . self::ANNA . ' – Jörg 📷'))],
            [23, '_wp_attachment_metadata', substr(serialize(self::picture(self::ANNA)), 0, -2)],
        ]);
    }

    /**
     * @param string $credit
     *
     * @return array<string, mixed>
     */
    public static function picture(string $credit): array
    {
        return ['width' => 1200, 'file' => '2024/05/bild.jpg', 'image_meta' => ['credit' => $credit, 'title' => 'Schloß', 'keywords' => ['Schloß', $credit]]];
    }

    private function comments(): void
    {
        $comments = [
            [1, 10, 'comment', self::ANNA, 2], [2, 10, 'comment', 'fake@agency.example', 0], [3, 10, 'comment', 'admin@agency.example', 1],
            [4, 11, 'comment', 'a@b.example', 0], [5, 10, 'order_note', 'a@b.example', 0], [6, 10, '', 'a@b.example', 0],
            [7, 10, 'comment', 'admin@agency.example', 1, 'Ask ' . self::ANNA . ' or 0664 1234567'], [8, 10, 'comment', 'old@client.example', 1],
        ];
        foreach ($comments as $comment) {
            [$id, $post, $type, $mail, $user] = $comment;
            $this->insert('comments', ['comment_ID' => $id, 'comment_post_ID' => $post, 'comment_author' => 'Anna Muster', 'comment_author_email' => $mail,
                'comment_author_url' => 'https://anna.example', 'comment_author_IP' => '192.0.2.44', 'comment_content' => $comment[5] ?? 'Call me: 0664 1234567',
                'comment_agent' => 'Firefox', 'comment_type' => $type, 'user_id' => $user]);
        }
        $this->meta('commentmeta', 'comment_id', [[1, 'rating', '5'], [1, 'akismet_as_submitted', self::ANNA], [5, 'rating', '1']]);
    }

    private function terms(): void
    {
        foreach ([1 => ['News', 'category'], 2 => ['Anna Muster', 'author'], 3 => ['annamuster', 'following_users'], 4 => ['VIP Anna', 'new_taxonomy']] as $id => [$name, $taxonomy]) {
            $this->insert('terms', ['term_id' => $id, 'name' => $name, 'slug' => strtolower(strtr($name, ' ', '-'))]);
            $this->insert('term_taxonomy', ['term_taxonomy_id' => $id + 100, 'term_id' => $id, 'taxonomy' => $taxonomy, 'description' => "About $name"]);
            $this->insert('term_relationships', ['object_id' => 10, 'term_taxonomy_id' => $id + 100]);
            $this->insert('term_relationships', ['object_id' => 11, 'term_taxonomy_id' => $id + 100]);
        }
        // Authors of PublishPress Authors: a second author of a published post, one of a draft only, and a guest without an account
        foreach ([5 => ['Clientother Muster', 10], 6 => ['Trudy Muster', 11], 7 => ['Gast Autorin', 35]] as $id => [$name, $post]) {
            $this->insert('terms', ['term_id' => $id, 'name' => $name, 'slug' => strtolower(strtr($name, ' ', '-'))]);
            $this->insert('term_taxonomy', ['term_taxonomy_id' => $id + 100, 'term_id' => $id, 'taxonomy' => 'author', 'description' => "About $name"]);
            $this->insert('term_relationships', ['object_id' => $post, 'term_taxonomy_id' => $id + 100]);
        }
        $this->meta('termmeta', 'term_id', [[1, 'order', '1'], [2, 'order', '1'], [2, 'user_id', '2'], [2, 'user_email', self::ANNA], [1, 'owner', 'Anna'],
            [2, 'description', 'Writes about museums'], [2, 'avatar', '68'], [5, 'user_id', '6'], [6, 'user_id', '4'], [6, 'user_id_4', '4'],
            [6, 'description', 'Writes drafts'], [6, 'avatar', '70'], [7, 'description', 'Guest']]);
    }

    private function options(): void
    {
        $options = [
            'siteurl' => 'https://shop.example', 'home' => 'https://shop.example', 'blogname' => "Anna's Shop", 'admin_email' => self::ANNA,
            'active_plugins' => serialize(['akismet/akismet.php', 'wp-mail-smtp/wp_mail_smtp.php', 'gravityforms/gravityforms.php']),
            self::PREFIX . 'user_roles' => 'a:0:{}', 'cron' => self::ANNA, 'wp_mail_smtp' => serialize(['smtp' => ['pass' => 'x']]),
            'widget_text' => serialize([2 => ['text' => 'Mail ' . self::ANNA, 'title' => 'ä']]), '_transient_x' => self::ANNA, 'auth_key' => 'x',
            'new_plugin_owner' => 'Anna Muster', 'new_plugin_switch' => '1', 'new_plugin_api_key' => '1', 'options_footer_token' => 'abc',
            'db_version' => '58975', 'new_plugin_version' => '1.2.3', 'category_children' => serialize([1 => [2, 3]]), 'summer_camp_children' => serialize(['Anna Muster' => '0664 1234567']),
            'newsletter_' . self::ANNA => '1', 'options_' . self::ANNA => 'x', 'widget_custom' => serialize([self::ANNA => ['x' => 1]]), 'widget_json' => '{"' . self::ANNA . '":{"x":1}}',
            'widget_block' => serialize([2 => ['content' => 'Mail &#97;nna&#64;ex&#97;mple.com', 'n' => 1]]),
        ];
        foreach ($options as $name => $value) {
            $this->insert('options', ['option_name' => $name, 'option_value' => $value]);
        }
    }

    /**
     * Files of a draft or of a deleted post. The site shows some of them, the others only look like it.
     */
    private function files(): void
    {
        $shown = [40 => 'icon', 41 => 'logo', 42 => 'header', 44 => 'option', 47 => 'row', 48 => 'widget', 50 => 'term', 52 => 'plan', 54 => 'photo-scaled', 55 => 'block', 56 => 'field', 57 => 'post-row', 58 => 'mod', 60 => 'product-a', 61 => 'product-b', 65 => 'sketch-e1700000000000'];
        $hidden = [43 => 'old-theme', 49 => 'old-widget', 51 => 'author', 53 => 'other-site', 59 => 'expiry', 62 => 'map-1200x800', 63 => 'form', 64 => 'mail', 66 => 'small', 67 => 'option-mail',
            68 => 'portrait', 70 => 'draft-portrait'];
        foreach ($shown + $hidden as $id => $name) {
            $this->insert('posts', ['ID' => $id, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => $id % 2 === 0 ? 11 : 999,
                'post_title' => "File of Anna Muster $id", 'post_content' => '', 'post_excerpt' => '', 'post_content_filtered' => '']);
            $this->meta('postmeta', 'post_id', [[$id, '_wp_attached_file', "2024/05/$name." . ($id > 51 && $id < 54 ? 'pdf' : 'jpg')]]);
        }
        // Public files with a name that is nearly the one of a hidden file
        foreach ([36 => 'map', 37 => 'small-300x200'] as $id => $name) {
            $this->insert('posts', ['ID' => $id, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => $name, 'post_content' => '', 'post_excerpt' => '', 'post_content_filtered' => '']);
            $this->meta('postmeta', 'post_id', [[$id, '_wp_attached_file', "2024/05/$name.jpg"]]);
        }
        $url = '/wp-content/uploads/2024/05';
        $this->insert('posts', ['ID' => 35, 'post_author' => 4, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Files', 'post_excerpt' => '', 'post_content_filtered' => '',
            'post_content' => "<a href=\"https://shop.example$url/plan.pdf\">Plan</a> <a href=\"https://other.example$url/other-site.pdf\">x</a> <img src=\"$url/photo-300x200.jpg\"> <img src=\"$url/map.jpg\"> <img src=\"$url/small-300x200.jpg\"> <img src=\"$url/sketch-150x150.jpg\">"
                . '<!-- wp:acf/hero {"name":"acf/hero","data":{"bild":55,"_bild":"field_1","logos":3,"_logos":"field_2","logos_0_title":"x"}} /-->']);
        $this->meta('postmeta', 'post_id', [[35, 'museum_text', "<img src=\"https://www.shop.example$url/field.jpg\">"],
            [35, 'museum_images', '3'], [35, 'museum_images_0_image', '57'], [35, 'museum_show_image', '1'], [35, 'museum_dont_crop_image', '3']]);
        $this->insert('posts', ['ID' => 38, 'post_author' => 4, 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Poster', 'post_content' => '', 'post_excerpt' => '', 'post_content_filtered' => '']);
        $this->meta('postmeta', 'post_id', [[38, '_product_image_gallery', '60,61'], [38, '_download_expiry', '59']]);
        $this->insert('posts', ['ID' => 39, 'post_author' => 4, 'post_type' => 'wpcf7_contact_form', 'post_status' => 'publish', 'post_title' => 'Form', 'post_excerpt' => '', 'post_content_filtered' => '',
            'post_content' => "Download: https://shop.example$url/form.jpg"]);
        $this->meta('postmeta', 'post_id', [[39, '_mail', "https://shop.example$url/mail.jpg"]]);
        $this->meta('termmeta', 'term_id', [[1, 'thumbnail_id', '50'], [2, 'thumbnail_id', '51']]);
        $options = [
            'site_icon' => '40', 'stylesheet' => 'museum', 'theme_mods_old' => serialize(['custom_logo' => 43]),
            'theme_mods_museum' => serialize(['custom_logo' => 41, 'header_image_data' => (object)['attachment_id' => 42, 'width' => 3], 'background_image' => "https://shop.example$url/mod.jpg", 'logo_padding' => 1]),
            'options_logo' => '44', 'options_logo_padding' => '1', 'options_show_logo' => '1', 'options_logos' => '3', 'options_logos_0_image' => '47', 'options_rows' => '3', 'options_form_mail_image' => '67',
            'widget_media_image' => serialize([2 => ['attachment_id' => 48, 'width' => 3], 3 => ['attachment_id' => 49], '_multiwidget' => 1]),
            'sidebars_widgets' => serialize(['wp_inactive_widgets' => ['media_image-3'], 'footer' => ['media_image-2'], 'array_version' => 3]),
        ];
        foreach ($options as $name => $value) {
            $this->insert('options', ['option_name' => $name, 'option_value' => $value, 'autoload' => 'files']);
        }
    }

    private function plugins(): void
    {
        $this->insert('gf_entry', ['id' => 1, 'ip' => '192.0.2.44']);
        $this->insert('gf_form_meta', ['form_id' => 1, 'display_meta' => '{"title":"Kontakt","fields":[{"id":1,"label":"E-Mail"}]}',
            'notifications' => '{"a1":{"to":"' . self::ANNA . '","subject":"{form_title}","isActive":true}}']);
        foreach (['to' => self::ANNA, 'api_secret' => 'abc', 'label' => 'Send'] as $key => $value) {
            $this->insert('nf3_action_meta', ['parent_id' => 1, 'key' => $key, 'value' => $value]);
        }
        $this->insert('yoast_primary_term', ['post_id' => 10, 'term_id' => 1]);
        $this->insert('yoast_primary_term', ['post_id' => 11, 'term_id' => 1]);
        $this->insert('brandnew_crm', ['email' => self::ANNA]);
        $this->insert('brandnew_crm', ['email' => 'b@example.com']);
        $this->db->query("INSERT INTO someone_elses (email) VALUES ('" . self::ANNA . "')");
        $this->db->query('INSERT INTO `' . self::PREFIX . "wpmembers_user_search_crud` (meta_key, bin, flag) VALUES ('a', x'00ff27', b'1')");
    }

    /**
     * @param string                                $table
     * @param string                                $owner
     * @param list<array{int, string|null, string}> $rows
     */
    private function meta(string $table, string $owner, array $rows): void
    {
        foreach ($rows as [$id, $key, $value]) {
            $this->insert($table, [$owner => $id, 'meta_key' => $key, 'meta_value' => $value]);
        }
    }

    /**
     * @param string                         $table
     * @param array<string, int|string|null> $row
     */
    private function insert(string $table, array $row): void
    {
        $values = array_map(fn(int|string|null $v): string => $v === null ? 'NULL' : "'" . $this->db->real_escape_string((string)$v) . "'", $row);
        $this->db->query('INSERT INTO `' . self::PREFIX . "$table` (`" . implode('`,`', array_keys($row)) . '`) VALUES (' . implode(',', $values) . ')');
    }
}
