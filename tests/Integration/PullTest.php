<?php

declare(strict_types=1);

namespace Kaiseki\Test\WordPress\CleanExport\Integration;

use Kaiseki\WordPress\CleanExport\Database;
use Kaiseki\WordPress\CleanExport\Rules;
use mysqli_sql_exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wpce_Connection;
use Wpce_Exporter;

use function addslashes;
use function array_diff_key;
use function array_map;
use function array_pop;
use function array_slice;
use function clearstatcache;
use function count;
use function escapeshellarg;
use function exec;
use function explode;
use function file;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function filesize;
use function fopen;
use function getenv;
use function getmypid;
use function glob;
use function hash;
use function implode;
use function is_file;
use function is_link;
use function json_encode;
use function mkdir;
use function preg_grep;
use function preg_replace;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function realpath;
use function rewind;
use function rtrim;
use function serialize;
use function sprintf;
use function str_repeat;
use function str_replace;
use function stream_get_contents;
use function substr;
use function symlink;
use function sys_get_temp_dir;
use function time;
use function tmpfile;
use function usleep;
use function var_export;

use const PHP_BINARY;

/**
 * The whole path on an invented site: a fake ssh, the real WP-CLI, the exporter, the import and the leak check.
 *
 * It needs a MySQL or MariaDB server where the databases wpce_test_src and wpce_test_dst may be made and dropped. Without
 * WPCE_TEST_HOST, all tests here are skipped. WPCE_TEST_WP names another WP-CLI command for the "server".
 */
final class PullTest extends TestCase
{
    private const P = SampleSite::PREFIX;
    private const FAKE = 'redacted@example.invalid';
    private const TOOLS = __DIR__ . '/../tools';

    private static string $work = '';
    private static Database $admin;
    private static Database $source;
    private static string $checksum = '';

    /** What the first pull wrote. */
    private static string $out = '';
    private static string $err = '';

    public static function setUpBeforeClass(): void
    {
        if (self::env('HOST') === '') {
            self::markTestSkipped('set WPCE_TEST_HOST, WPCE_TEST_USER and WPCE_TEST_PASSWORD to run the integration tests');
        }
        self::$work = sys_get_temp_dir() . '/wpce-test-' . getmypid();
        mkdir(self::$work . '/site/wp-includes', 0700, true);
        mkdir(self::$work . '/project/config', 0700, true);
        mkdir(self::$work . '/empty', 0700);
        self::$admin = self::connect('');
        foreach (['src', 'dst'] as $name) {
            self::$admin->run("DROP DATABASE IF EXISTS wpce_test_$name");
            self::$admin->run("CREATE DATABASE wpce_test_$name CHARACTER SET utf8mb4");
        }
        (new SampleSite(Wpce_Connection::open(self::env('HOST'), self::env('USER'), self::env('PASSWORD'), 'wpce_test_src')))->create();
        self::$source = self::connect('wpce_test_src');
        self::$checksum = self::checksum();

        $config = "<?php\necho 'noise from wp-config';\n";
        foreach (['DB_NAME' => 'wpce_test_src', 'DB_USER' => self::env('USER'), 'DB_PASSWORD' => self::env('PASSWORD'), 'DB_HOST' => self::env('HOST')] as $name => $value) {
            $config .= "define('$name', " . var_export($value, true) . ");\n";
        }
        $config .= "\$table_prefix = '" . self::P . "';\nrequire_once ABSPATH . 'wp-settings.php';\n";
        file_put_contents(self::$work . '/site/wp-config.php', $config);
        file_put_contents(self::$work . '/site/wp-includes/version.php', "<?php\n\$wp_version = '6.8';\n");
        self::writeRules('project/config/clean-export.php', SampleSite::RULES);

        foreach (['options', 'posts', 'users', 'rows'] as $name) {
            self::target()->run("CREATE TABLE old_$name (a INT)");
        }
        self::target()->run('CREATE VIEW old_view AS SELECT * FROM old_rows');
        [$exit, self::$out, self::$err] = self::cli(['pull', ...self::server()]);
        self::assertSame(0, $exit, self::$out . self::$err);
        [$exit, $out, $err] = self::cli(['export', ...self::server(), '--out=' . self::$work . '/good.sql']);
        self::assertSame(0, $exit, $out . $err);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$work === '') {
            return;
        }
        self::$admin->run('DROP DATABASE IF EXISTS wpce_test_src');
        self::$admin->run('DROP DATABASE IF EXISTS wpce_test_dst');
        exec('rm -rf ' . escapeshellarg(self::$work));
    }

    /**
     * Each test starts with the clean copy, also when an earlier test emptied the database on purpose.
     */
    protected function setUp(): void
    {
        if (self::tables() === []) {
            self::assertSame(0, self::cli(['import', self::$work . '/good.sql'])[0]);
        }
    }

    // --- the transport ------------------------------------------------------------------

    public function testTheSourceIsUnchanged(): void
    {
        self::assertSame(self::$checksum, self::checksum());
    }

    public function testPortHostAndPathReachSsh(): void
    {
        self::assertStringContainsString("-C -p 2222 -- me@server.example cd '" . self::$work . "/site' && ", (string)file_get_contents(self::$work . '/ssh.log'));
    }

    public function testTheSameSourceGivesTheSameDataInAFileForThisUserOnly(): void
    {
        $file = self::$work . '/again.sql';
        self::cli(['export', ...self::server(), "--out=$file"]);
        $lines = static fn(string $f): array => array_slice((array)file($f), 1, -1);
        self::assertGreaterThan(20, count($lines($file)));
        self::assertSame($lines(self::$work . '/good.sql'), $lines($file));
        self::assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
    }

    // --- tables ----------------------------------------------------------------------------

    public function testOldTablesAndViewsAreGone(): void
    {
        self::assertSame([], preg_grep('/^old_/', self::tables()));
    }

    public function testUnknownTablesForeignTablesAndViewsAreMissingAndReported(): void
    {
        foreach ([self::P . 'brandnew_crm', 'someone_elses', self::P . 'mail_view'] as $table) {
            self::assertNotContains($table, self::tables());
            self::assertStringContainsString($table, self::$err);
        }
        self::assertStringContainsString(self::P . 'brandnew_crm (2)', self::$err);
    }

    public function testAnUnknownColumnIsEmptyAndReported(): void
    {
        self::assertSame([['']], self::rows('SELECT DISTINCT crm_note FROM `5site_users`'));
        self::assertStringContainsString('users.crm_note', self::$err);
    }

    public function testTheTableDefinitionsCarryNoTextOfTheSite(): void
    {
        $dump = (string)file_get_contents(self::$work . '/good.sql');
        self::assertStringNotContainsString('made by', $dump);
        self::assertStringNotContainsString('Anna knows', $dump);
        self::assertStringContainsString("`crm_note` varchar(200) NOT NULL DEFAULT ''", $dump);
    }

    public function testATableOfSubmissionsIsThereWithoutRowsAndWithoutTheOldCounter(): void
    {
        self::assertSame([['0']], self::rows('SELECT COUNT(*) FROM `5site_gf_entry`'));
        self::assertStringNotContainsString('5000', (string)self::rows('SHOW CREATE TABLE `5site_gf_entry`')[0][1]);
    }

    public function testRowsTiedToPostsFollowThem(): void
    {
        self::assertSame([['10']], self::rows('SELECT post_id FROM `5site_yoast_primary_term`'));
    }

    public function testBinaryValuesAndBitsSurviveAndAGeneratedColumnIsCalculated(): void
    {
        self::writeRules('bits.php', ['tables' => ['wpmembers_user_search_crud' => 'meta_key bin flag']] + SampleSite::RULES);
        self::assertSame(0, self::cli(['pull', ...self::server(), '--site=' . self::$work . '/bits.php'])[0]);
        self::assertSame([['00FF27', '1', '2']], self::rows('SELECT HEX(bin), flag+0, total FROM `5site_wpmembers_user_search_crud`'));
    }

    // --- accounts ------------------------------------------------------------------------------

    public function testAKeptAccountIsUnchangedExceptForLoginSecrets(): void
    {
        $sql = 'SELECT user_login, user_pass, user_email, display_name, user_registered, user_activation_key FROM `5site_users` WHERE ID=';
        self::assertSame([['agencyadmin', '$P$hash1', 'Admin@agency.example', 'Agencyadmin Muster', '2021-05-17 08:09:10', '']], self::rows($sql . 1));
        self::assertSame([['clienteditor', '$P$hash5', 'editor@client.example', 'Clienteditor Muster', '2021-05-17 08:09:10', '']], self::rows($sql . 5));
        $meta = 'SELECT meta_key, meta_value FROM `5site_usermeta` WHERE user_id=%d ORDER BY meta_key';
        self::assertSame([['anything', 'stays'], ['first_name', 'Alex']], self::rows(sprintf($meta, 1)));
        self::assertSame([['contact', 'editor@client.example']], self::rows(sprintf($meta, 5)));
        self::assertStringContainsString('2 accounts unchanged (keep_accounts)', self::$err);
    }

    public function testOtherAccountsAreMadeUpAlsoThoseThatLookLikeAKeptOne(): void
    {
        foreach ([2, 3, 4, 6] as $id) {
            self::assertSame(
                [["user$id", '!', "user$id", "user$id@example.invalid", '', '2021-05-01 00:00:00', '', '0', "User $id", '']],
                self::rows("SELECT user_login, user_pass, user_nicename, user_email, user_url, user_registered, user_activation_key, user_status, display_name, crm_note
                    FROM `5site_users` WHERE ID=$id"),
            );
        }
        self::assertStringNotContainsString('public_authors', self::$err);
        self::assertSame(
            [['5site_capabilities', 'a:1:{s:10:"subscriber";b:1;}'], ['first_name', 'User'], ['last_name', '2'], ['nickname', 'user2']],
            self::rows('SELECT meta_key, meta_value FROM `5site_usermeta` WHERE user_id=2 ORDER BY meta_key'),
        );
    }

    public function testWithoutASiteFileNoAccountStays(): void
    {
        [$exit, $out, $err] = self::cli(['pull', ...self::server()], [], 'empty');
        self::assertSame(0, $exit, $out . $err);
        self::assertStringContainsString('only the built-in ones', $out);
        self::assertStringContainsString('0 accounts unchanged', $err);
        self::assertSame([['0']], self::rows("SELECT COUNT(*) FROM `5site_users` WHERE user_email NOT LIKE 'user_@example.invalid' OR user_pass <> '!'"));
        self::target()->empty(); // the next test gets the copy with the rules of the site
    }

    public function testTheCheckAcceptsTheKeptAccountsAndNoOther(): void
    {
        foreach ([['keep_accounts' => ['agency.example']], ['keep_accounts' => ['editor@client.example']], []] as $i => $accounts) {
            self::writeRules("accounts$i.php", $accounts + array_diff_key(SampleSite::RULES, ['keep_accounts' => 1]));
            [$exit, $out] = self::cli(['check', '--site=' . self::$work . "/accounts$i.php"]);
            self::assertSame(1, $exit);
            self::assertStringContainsString('LEAK: users: an account that is not made up and not in keep_accounts (' . ($accounts === [] ? 2 : 1) . ')', $out);
        }
        self::assertSame(0, self::cli(['check'])[0]);
    }

    // --- posts -------------------------------------------------------------------------------------

    public function testOnlyPublishedPostsOfKnownTypesAreExported(): void
    {
        self::assertSame([['10'], ['20'], ['22'], ['23'], ['25'], ['26'], ['30'], ['34'], ['35'], ['36'], ['37'], ['38'], ['39']], self::rows('SELECT ID FROM `5site_posts` WHERE ID < 40 ORDER BY ID'));
        self::assertMatchesRegularExpression('/UNKNOWN post statuses.*\n.* archive \(1\)/', self::$err);
    }

    /**
     * The other files of the sample are those that only look used: a count of rows, a switch, a size, a number of days, another site, an old
     * theme, a form, a file with nearly the same name.
     */
    public function testAFileOfAHiddenPostStaysOnlyWhenTheSiteShowsIt(): void
    {
        self::assertSame(
            [['40'], ['41'], ['42'], ['44'], ['47'], ['48'], ['50'], ['52'], ['54'], ['55'], ['56'], ['57'], ['58'], ['60'], ['61'], ['65']],
            self::rows('SELECT ID FROM `5site_posts` WHERE ID >= 40 ORDER BY ID'),
        );
        self::assertMatchesRegularExpression('/files left out, by ID: .*\n.*     1 3 21 24 27 31 43 49 51 53 59 62 63 64 66 67 68 70\n/', self::$err);
        self::assertStringNotContainsString('old-theme', self::$err);
    }

    public function testPublishedContentIsByteForByteTheSame(): void
    {
        self::assertSame([[SampleSite::BODY]], self::rows('SELECT post_content FROM `5site_posts` WHERE ID=10'));
    }

    public function testSettingsPostsLoseAddressesAndSecretsAndStayValid(): void
    {
        self::assertSame([['To: ' . self::FAKE]], self::rows('SELECT post_content FROM `5site_posts` WHERE ID=30'));
        self::assertSame(
            [[serialize(['recipient' => self::FAKE, 'subject' => 'Grüße', 'api_key' => ''])]],
            self::rows('SELECT meta_value FROM `5site_postmeta` WHERE post_id=30'),
        );
    }

    /**
     * An ACF reference follows its field. A private value under such a name does not.
     */
    public function testOnlyKnownPostMetaIsExported(): void
    {
        self::assertSame(
            [['_museum_title'], ['_thumbnail_id'], ['_wp_page_template'], ['museum_gallery'], ['museum_name'], ['museum_record'], ['museum_title']],
            self::rows('SELECT meta_key FROM `5site_postmeta` WHERE post_id=10 ORDER BY BINARY meta_key'),
        );
        self::assertSame([['10'], ['20'], ['23'], ['30']], self::rows('SELECT DISTINCT post_id FROM `5site_postmeta` WHERE post_id < 35 ORDER BY post_id'));
    }

    public function testOfARecordTheNamedPartsOfAPublishedPostArriveUnchanged(): void
    {
        $record = ['id' => 0, 'name' => 'Testmuseum', 'owner' => '', 'mail' => 'museum@example.com', 'phone' => '+43 1 2345678', 'state' => ''];
        self::assertSame([['10', serialize($record)]], self::rows("SELECT post_id, meta_value FROM `5site_postmeta` WHERE meta_key='museum_record'"));
    }

    public function testThePhotoFieldsOfAPictureLoseAddresses(): void
    {
        self::assertSame(
            [['20', serialize(SampleSite::picture('Foto: ' . self::FAKE . ' – Jörg 📷'))], ['23', '']],
            self::rows("SELECT post_id, meta_value FROM `5site_postmeta` WHERE meta_key='_wp_attachment_metadata' ORDER BY post_id"),
        );
        self::assertStringContainsString('2 values could not be read or cleaned and are now empty', self::$err);
    }

    // --- comments, terms, options, forms -----------------------------------------------------------

    /**
     * The account decides. An address that somebody typed into the form does not.
     */
    public function testCommentsAreMadeUpExceptForAKeptAccount(): void
    {
        $sql = 'SELECT comment_ID, comment_author, comment_author_email, comment_author_IP, comment_agent, comment_content FROM `5site_comments` ORDER BY comment_ID';
        $fake = static fn(string $id): array => [$id, "Commenter $id", "comment$id@example.invalid", '', '', 'Comment text removed by wp-clean-export.'];
        $kept = static fn(string $id, string $text): array => [$id, 'Anna Muster', 'admin@agency.example', '', '', $text];
        self::assertSame(
            [$fake('1'), $fake('2'), $kept('3', 'Call me: 0664 1234567'), $fake('6'), $kept('7', 'Comment text removed by wp-clean-export.'), $fake('8')],
            self::rows($sql),
        );
        self::assertSame([['1', 'rating']], self::rows('SELECT comment_id, meta_key FROM `5site_commentmeta`'));
    }

    public function testTermsOfAuthorsAreMadeUpAndUnknownTaxonomiesAreMissing(): void
    {
        self::assertSame(
            [['Author 2', 'author-2'], ['Author 5', 'author-5'], ['Author 6', 'author-6'], ['Author 7', 'author-7'], ['News', 'news']],
            self::rows('SELECT name, slug FROM `5site_terms` ORDER BY name'),
        );
        self::assertSame([['101', 'About News'], ['102', ''], ['105', ''], ['106', ''], ['107', '']], self::rows('SELECT term_taxonomy_id, description FROM `5site_term_taxonomy` ORDER BY 1'));
        self::assertSame([['10', '101'], ['10', '102'], ['10', '105'], ['35', '107']], self::rows('SELECT object_id, term_taxonomy_id FROM `5site_term_relationships` ORDER BY 2'));
        self::assertSame(
            [['1', 'order'], ['1', 'thumbnail_id'], ['2', 'user_id'], ['5', 'user_id'], ['6', 'user_id'], ['6', 'user_id_4']],
            self::rows('SELECT term_id, meta_key FROM `5site_termmeta` ORDER BY 1, 2'),
        );
    }

    /**
     * The site shows the authors of its published posts and pages, and only those. A post with author terms shows these terms and not
     * post_author. Account 4 writes only what the site does not show: a draft, a private post, posts with a password, a post with a
     * status from post_statuses, a product, a form, a file, and posts with author terms. An author term that the site does not show
     * is made up, with its picture.
     */
    public function testASiteThatShowsItsAuthorsKeepsTheirPublicName(): void
    {
        self::writeRules('authors.php', SampleSite::RULES + [
            'post_statuses' => ['archive'],
            'usermeta' => ['last_name', '_two_factor_*', 'api_key'],
            'public_authors' => ['post_types' => ['post', 'page'], 'usermeta' => ['description', 'facebook', 'first_name', '_two_factor_*', 'api_key', 'wpseo_*']],
            'taxonomies' => ['author' => 'keep'],
            'termmeta' => ['author' => ['description', 'avatar']],
        ]);
        [$exit, $out, $err] = self::cli(['pull', ...self::server(), '--site=' . self::$work . '/authors.php']);
        self::assertSame(0, $exit, $out . $err);
        self::assertStringContainsString('leak check passed', $out);
        self::assertSame([['33']], self::rows('SELECT ID FROM `5site_posts` WHERE ID IN (12, 13, 32, 33)'));
        // Account 3, the author of page 34, has an address in its name and in its slug: both are made up, so it does not count.
        self::assertStringContainsString('2 accounts keep their public name (public_authors)', $err);
        $made = static fn(int $id, string $nicename, string $name): array => [(string)$id, "user$id", '!', $nicename, "user$id@example.invalid", '', '', $name];
        self::assertSame(
            [$made(2, 'annamuster', 'Annamuster Muster'), $made(3, 'user3', 'User 3'), $made(4, 'user4', 'User 4'), $made(6, 'otherclient-example', 'Clientother Muster')],
            self::rows('SELECT ID, user_login, user_pass, user_nicename, user_email, user_url, user_activation_key, display_name FROM `5site_users` WHERE ID IN (2, 3, 4, 6) ORDER BY ID'),
        );
        // Not exported: login secrets, also when a rule names them, and a key that a built-in "!" rule leaves out. last_name is only in the
        // "usermeta" for all accounts.
        self::assertSame(
            [['5site_capabilities', 'a:1:{s:10:"subscriber";b:1;}'], ['description', 'Writes about museums. Mail ' . self::FAKE], ['facebook', 'https://facebook.example/annamuster'],
                ['first_name', 'Anna'], ['last_name', '2'], ['nickname', 'user2']],
            self::rows('SELECT meta_key, meta_value FROM `5site_usermeta` WHERE user_id=2 ORDER BY meta_key'),
        );
        self::assertSame([], self::rows('SELECT meta_key FROM `5site_usermeta` WHERE user_id=4'));
        self::assertSame(
            [['Anna Muster', 'anna-muster'], ['Author 6', 'author-6'], ['Clientother Muster', 'clientother-muster'], ['Gast Autorin', 'gast-autorin']],
            self::rows('SELECT name, slug FROM `5site_terms` WHERE term_id IN (2, 5, 6, 7) ORDER BY 1'),
        );
        self::assertSame(
            [['102', 'About Anna Muster'], ['105', 'About Clientother Muster'], ['106', ''], ['107', 'About Gast Autorin']],
            self::rows('SELECT term_taxonomy_id, description FROM `5site_term_taxonomy` WHERE term_id IN (2, 5, 6, 7) ORDER BY 1'),
        );
        self::assertSame(
            [['2', 'avatar', '68'], ['2', 'description', 'Writes about museums'], ['2', 'order', '1'], ['2', 'thumbnail_id', '51'], ['2', 'user_id', '2'],
                ['5', 'user_id', '6'], ['6', 'user_id', '4'], ['6', 'user_id_4', '4'], ['7', 'description', 'Guest']],
            self::rows('SELECT term_id, meta_key, meta_value FROM `5site_termmeta` WHERE term_id IN (2, 5, 6, 7) ORDER BY 1, 2'),
        );
        self::assertSame([['51'], ['68']], self::rows('SELECT ID FROM `5site_posts` WHERE ID IN (51, 68, 70) ORDER BY ID'));
        self::target()->empty(); // the next test gets the copy with the rules of the site
    }

    /**
     * With "skip" the site does not show the author terms, for example when the plugin is gone and its terms are left: post_author counts.
     */
    public function testAuthorTermsThatTheSiteDoesNotShowDoNotDecide(): void
    {
        self::writeRules('old-authors.php', SampleSite::RULES + [
            'public_authors' => ['post_types' => ['post']],
            'taxonomies' => ['author' => 'skip'],
        ]);
        [$exit, $out, $err] = self::cli(['pull', ...self::server(), '--site=' . self::$work . '/old-authors.php']);
        self::assertSame(0, $exit, $out . $err);
        self::assertStringContainsString('1 accounts keep their public name (public_authors)', $err);
        self::assertSame(
            [['2', 'user2', 'User 2'], ['4', 'trudy', 'Trudy Muster'], ['6', 'user6', 'User 6']],
            self::rows('SELECT ID, user_nicename, display_name FROM `5site_users` WHERE ID IN (2, 4, 6) ORDER BY ID'),
        );
        self::target()->empty(); // the next test gets the copy with the rules of the site
    }

    public function testOptionsAreKnownOrHarmlessAndClean(): void
    {
        self::assertSame(
            [
                ['5site_user_roles', 'a:0:{}'],
                ['active_plugins', serialize(['akismet/akismet.php', 'gravityforms/gravityforms.php'])],
                ['admin_email', self::FAKE],
                ['blogname', "Anna's Shop"],
                ['category_children', serialize([1 => [2, 3]])],
                ['db_version', '58975'],
                ['home', 'https://shop.example'],
                ['new_plugin_version', '1.2.3'],
                ['options_footer_token', ''],
                ['siteurl', 'https://shop.example'],
                ['widget_block', serialize([2 => ['content' => '', 'n' => 1]])],
                ['widget_custom', serialize([self::FAKE => ['x' => 1]])],
                ['widget_json', '{"' . self::FAKE . '":{"x":1}}'],
                ['widget_text', serialize([2 => ['text' => 'Mail ' . self::FAKE, 'title' => 'ä']])],
            ],
            self::rows('SELECT option_name, option_value FROM `5site_options` WHERE autoload = \'yes\' ORDER BY option_name'),
        );
        self::assertStringContainsString('new_plugin_owner (1)', self::$err);
        self::assertStringContainsString('summer_camp_children (1)', self::$err);
        self::assertMatchesRegularExpression('/options with only a switch, a number or a version, left out \(rows\):\n.* new_plugin_switch \(1\)/', self::$err);
    }

    public function testFormSettingsAreClean(): void
    {
        self::assertSame(
            [['{"a1":{"to":"' . self::FAKE . '","subject":"{form_title}","isActive":true}}']],
            self::rows('SELECT notifications FROM `5site_gf_form_meta`'),
        );
        self::assertSame([[self::FAKE], [''], ['Send']], self::rows('SELECT value FROM `5site_nf3_action_meta` ORDER BY id'));
    }

    // --- the report and the checks ---------------------------------------------------------------------

    public function testTheReportShowsNoValueAndMasksAnAddressInAKey(): void
    {
        foreach (['anna', 'muster', '0664', 'geheim', 'night'] as $bad) {
            self::assertStringNotContainsStringIgnoringCase($bad, self::$out . self::$err);
        }
        self::assertStringContainsString('<email>', self::$err);
    }

    public function testTheReportNamesTheSettingsInWhichAValueWasEmptied(): void
    {
        self::assertStringContainsString('settings in which a value is now empty', self::$err);
        foreach (['options_footer_token', 'widget_block', 'wpcf#_contact_form: _mail', 'nf#_action_meta.value [api_secret]'] as $name) {
            self::assertStringContainsString("    $name (1)\n", self::$err);
        }
        self::assertStringNotContainsString('    blogname', self::$err);
    }

    public function testTheCheckAcceptsAnAddressInPublishedContentOnly(): void
    {
        self::assertStringContainsString('in published content: posts.post_content (1)', self::$out);
        self::assertStringContainsString('leak check passed', self::$out);
    }

    public function testTheNameCheckWarnsAndSaysWhenTheModelDoesNotWork(): void
    {
        $redact = '--redact=' . self::TOOLS . '/fake-redact';
        $long = str_repeat('Das Haus liegt am Rand der Stadt und hat einen Garten. ', 9) . 'Bitte rufen Sie Anna Muster an.';
        $file = self::changedDump("INSERT INTO `5site_options` (`option_name`,`option_value`) VALUES ('my_text','" . addslashes(serialize(['text' => "<p>$long</p>"])) . "');\n");
        [$exit, $out, $err] = self::cli(['import', $file, $redact]);
        self::assertSame(0, $exit, $out . $err);
        self::assertStringContainsString('maybe a name: options [my_text] (1)', $out);
        self::assertStringNotContainsString('Muster', $out . $err);
        [$exit, $out] = self::cli(['import', $file, $redact], ['WPCE_FAKE_MODEL' => 'blind']);
        self::assertSame(0, $exit, $out);
        self::assertStringContainsString('WARNING: the name check did not work: the model does not find a name', $out);
        self::assertNotSame([], self::tables(), 'a warning must not empty the database');
        self::target()->empty();
    }

    // --- fail closed --------------------------------------------------------------------------------------

    #[DataProvider('badTransfers')]
    public function testACutFailedOrNoisyTransferDoesNotTouchTheDatabase(string $mode): void
    {
        $before = self::tables();
        [$exit, , $err] = self::cli(['pull', ...self::server()], ['WPCE_FAKE_SSH' => $mode, 'WPCE_FAKE_DUMP' => self::$work . '/good.sql']);
        self::assertSame(1, $exit);
        self::assertStringContainsString(['exit' => 'the export failed (exit code 3)', 'replay' => 'this dump belongs to another run'][$mode] ?? 'STOPPED', $err);
        self::assertSame($before, self::tables());
        self::assertSame([], glob(self::$work . '/wpce*'), 'temporary files');
    }

    /**
     * @return iterable<array{string}>
     */
    public static function badTransfers(): iterable
    {
        yield ['cut'];
        yield ['exit'];
        yield ['replay'];
        yield ['fail'];
        yield ['noise'];
    }

    public function testADamagedOrForeignDumpIsRefusedBeforeTheDatabaseIsTouched(): void
    {
        $good = (string)file_get_contents(self::$work . '/good.sql');
        $before = self::tables();
        $bad = ['changed' => str_replace('Content', 'Kontent', $good), 'raw' => "-- MariaDB dump\nCREATE TABLE x (a INT);\n", 'cut' => substr($good, 0, -200),
            'added' => $good . "SET x=1;\n", 'empty' => ''];
        foreach ($bad as $name => $content) {
            file_put_contents(self::$work . '/bad.sql', $content);
            self::assertSame(1, self::cli(['import', self::$work . '/bad.sql'])[0], $name);
            self::assertSame($before, self::tables(), $name);
        }
    }

    public function testWhenTheImportFailsTheDatabaseIsEmptyAndNotHalfClean(): void
    {
        $file = self::changedDump("INSERT INTO `no_such_table` (`a`) VALUES ('anna@example.com');\n");
        [$exit, $out, $err] = self::cli(['import', $file]);
        self::assertSame(1, $exit);
        self::assertSame([], self::tables());
        self::assertStringContainsString('is empty now', $err);
        self::assertStringNotContainsString('anna', $out . $err);
    }

    public function testWhenTheLeakCheckFailsTheDatabaseIsEmpty(): void
    {
        $file = self::changedDump("INSERT INTO `5site_options` (`option_name`,`option_value`) VALUES ('x','anna@example.com');\n");
        [$exit, $out] = self::cli(['import', $file]);
        self::assertSame(1, $exit);
        self::assertStringContainsString('LEAK: options.option_value [x] (1)', $out);
        self::assertSame([], self::tables());
    }

    /**
     * Like "| head": PHP normally ends at the first output that it cannot write.
     */
    public function testWhenNobodyReadsTheOutputTheDatabaseIsEmptiedAllTheSame(): void
    {
        $file = self::changedDump("INSERT INTO `5site_options` (`option_name`,`option_value`) VALUES ('x','anna@example.com');\n");
        [$exit, , $err] = self::cli(['import', $file], [], 'project', true, null, '/dev/full');
        self::assertSame(1, $exit);
        self::assertStringContainsString('the leak check failed. The database is empty now.', $err);
        self::assertSame([], self::tables());
    }

    public function testAnExportDoesNotReplaceALinkOrADevice(): void
    {
        $asked = file_get_contents(self::$work . '/ssh.log');
        symlink(self::$work . '/linked.sql', self::$work . '/link.sql');
        foreach (['/link.sql', '/empty'] as $name) {
            [$exit, , $err] = self::cli(['export', ...self::server(), '--out=' . self::$work . $name]);
            self::assertSame(1, $exit);
            self::assertStringContainsString('--out must be a new or a normal file', $err);
        }
        self::assertTrue(is_link(self::$work . '/link.sql'));
        self::assertSame($asked, file_get_contents(self::$work . '/ssh.log'));
    }

    public function testAMistakeInTheSiteFileStopsBeforeTheServerIsAsked(): void
    {
        $before = self::tables();
        $asked = file_get_contents(self::$work . '/ssh.log');
        self::writeRules('mistake.php', ['post_type' => ['museum' => 'content']]);
        [$exit, , $err] = self::cli(['pull', ...self::server(), '--site=' . self::$work . '/mistake.php']);
        self::assertSame(1, $exit);
        self::assertStringContainsString('unknown part in the site file: post_type', $err);
        self::assertSame($before, self::tables());
        self::assertSame($asked, file_get_contents(self::$work . '/ssh.log'));
    }

    public function testAFailedExportKeepsTheDumpThatWasThereBefore(): void
    {
        $file = self::$work . '/kept.sql';
        file_put_contents($file, 'older');
        self::assertSame(1, self::cli(['export', ...self::server(), "--out=$file"], ['WPCE_FAKE_SSH' => 'cut'])[0]);
        self::assertSame('older', file_get_contents($file));
        self::assertSame([], glob("$file.*"));
        self::assertSame(0, self::cli(['export', ...self::server(), "--out=$file", '--report=' . self::$work . '/report.txt'])[0]);
        self::assertStringContainsString('wp-clean-export end', (string)file_get_contents($file));
        self::assertSame('0600', substr(sprintf('%o', fileperms(self::$work . '/report.txt')), -4));
    }

    public function testAWrongNumberOfTablesAfterTheImportEmptiesTheDatabase(): void
    {
        [$exit, , $err] = self::cli(['import', self::changedDump("CREATE TABLE `5site_one_more` (`a` int);\n")]);
        self::assertSame(1, $exit);
        self::assertStringContainsString('tables after the import, found', $err);
        self::assertSame([], self::tables());
    }

    /**
     * @param string $statement
     * @param string $place
     */
    #[DataProvider('leaks')]
    public function testTheLeakCheckFinds(string $statement, string $place): void
    {
        [$exit, $out] = self::cli(['import', self::changedDump("$statement;\n")]);
        self::assertSame(1, $exit);
        self::assertStringContainsString("LEAK: $place (1)", $out);
        self::assertSame([], self::tables());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function leaks(): iterable
    {
        $meta = 'INSERT INTO `5site_usermeta` (`user_id`,`meta_key`,`meta_value`) VALUES ';
        yield 'a session' => [$meta . "(1,'session_tokens','x')", 'usermeta: login secrets'];
        yield 'an application password' => [$meta . "(1,'_application_passwords','x')", 'usermeta: login secrets'];
        yield 'a reset key' => ["INSERT INTO `5site_users` (`ID`,`user_login`,`user_pass`,`user_email`,`user_activation_key`) VALUES (9,'user9','!','user9@example.invalid','k')", 'users.user_activation_key'];
        foreach (['anna%40example.com', 'anna&#64;example.com', 'anna&#x40;example.com', 'Grüße an anna@müller.at', 'anna\\\\u0040example.com'] as $address) {
            yield $address => ["INSERT INTO `5site_options` (`option_name`,`option_value`) VALUES ('x','$address')", 'options.option_value [x]'];
        }
    }

    /**
     * This notices a wrong charset of the connection only on a server that was started with another one (see README).
     */
    public function testTheCheckReadsTextsOutsideAscii(): void
    {
        self::target()->run("INSERT INTO `5site_options` (option_name, option_value) VALUES ('x', 'Grüße an anna&#64;example.com'), ('y', 'anna@müller.at'), ('z', 'anna＠example.com')");
        [$exit, $out] = self::cli(['check']);
        self::target()->empty();
        self::assertSame(1, $exit);
        self::assertStringContainsString('options.option_value [x] (1)', $out);
        self::assertStringContainsString('options.option_value [y] (1)', $out);
        self::assertStringContainsString('options.option_value [z] (1)', $out);
    }

    // --- a stop during the import ------------------------------------------------------------------------

    #[DataProvider('signals')]
    public function testAStopDuringTheImportLeavesAnEmptyDatabase(int $signal): void
    {
        [$exit, , $err] = self::stopDuringTheImport($signal);
        self::assertSame(130, $exit, $err);
        self::assertStringContainsString('interrupted. The database is empty now.', $err);
        self::assertSame([], self::tables());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function signals(): iterable
    {
        yield 'Ctrl-C' => [2];
        yield 'closed terminal' => [1];
        yield 'stop' => [15];
    }

    public function testAStopDuringTheExportDoesNotTouchTheDatabaseAndDoesNotWait(): void
    {
        $before = self::tables();
        $asked = filesize(self::$work . '/ssh.log');
        $start = time();
        [$exit, , $err] = self::cli(['pull', ...self::server()], ['WPCE_FAKE_SSH' => 'hang'], 'project', true, static function ($process) use ($asked): void {
            for ($i = 0; $i < 100 && filesize(self::$work . '/ssh.log') === $asked; $i++) {
                usleep(50000);
                clearstatcache();
            }
            self::assertIsResource($process);
            proc_terminate($process);
        });
        self::assertSame(130, $exit, $err);
        self::assertLessThan(30, time() - $start);
        $ssh = '/proc/' . (int)file_get_contents(self::$work . '/ssh.log.pid') . '/cmdline';
        self::assertSame('', is_file($ssh) ? (string)file_get_contents($ssh) : '', 'ssh must not go on alone');
        self::assertSame($before, self::tables());
        self::assertSame([], glob(self::$work . '/wpce*'), 'temporary files');
    }

    public function testALostConnectionDuringTheImportLeavesAnEmptyDatabase(): void
    {
        [$exit, , $err] = self::stopDuringTheImport(null);
        self::assertSame(1, $exit);
        self::assertStringContainsString('The database is empty now.', $err);
        self::assertSame([], self::tables());
    }

    public function testAfterAHardKillTheCheckRefusesTheDatabaseAndTheNextImportWorks(): void
    {
        self::stopDuringTheImport(9);
        self::assertContains('wpce_import_not_finished', self::tables());
        [$exit, $out, $err] = self::cli(['check']);
        self::assertSame(1, $exit);
        self::assertStringContainsString('was not finished and not checked', $err);
        self::assertStringNotContainsString('passed', $out);
        self::assertSame(0, self::cli(['import', self::$work . '/good.sql'])[0]);
        self::assertNotContains('wpce_import_not_finished', self::tables());
        self::assertSame(0, self::cli(['check'])[0]);
    }

    // --- the wrong place ------------------------------------------------------------------------------------

    public function testRunsOnlyWhereTheEnvironmentIsALocalOne(): void
    {
        $before = self::tables();
        foreach (['production', 'staging', 'Production', 'prod', 'live', 'test', 'testing'] as $name) {
            self::assertStringContainsString("WP_ENV is $name", self::cli(['pull', ...self::server()], ['WP_ENV' => $name])[2]);
        }
        self::assertStringContainsString('WP_ENVIRONMENT_TYPE is production', self::cli(['import', self::$work . '/good.sql'], ['WP_ENVIRONMENT_TYPE' => 'production'])[2]);
        self::assertStringContainsString('WP_ENV is not set', self::cli(['import', self::$work . '/good.sql'], ['WP_ENV' => ''])[2]);
        self::assertSame($before, self::tables());
        self::assertSame(0, self::cli(['check'], ['WP_ENV' => '', 'WP_ENVIRONMENT_TYPE' => 'Development'])[0]);
    }

    public function testNeverUsesARemoteDatabaseByAccident(): void
    {
        [$exit, , $err] = self::cli(['pull', ...self::server()], ['DB_HOST' => 'db.example.com'], 'project', false);
        self::assertSame(1, $exit);
        self::assertStringContainsString('db.example.com is not local', $err);
        self::assertStringContainsString('no target database', self::cli(['pull', ...self::server()], ['DB_NAME' => ''])[2]);
    }

    public function testNeverOverwritesItsOwnSource(): void
    {
        foreach ([['pull', ...self::server()], ['import', self::$work . '/good.sql']] as $command) {
            [$exit, , $err] = self::cli($command, ['DB_NAME' => 'wpce_test_src']);
            self::assertSame(1, $exit);
            self::assertStringContainsString('the local database is the one that the dump was made of', $err);
            self::assertSame(self::$checksum, self::checksum());
        }
    }

    public function testNeverEmptiesADatabaseWithoutWordPress(): void
    {
        self::target()->empty();
        self::target()->run('CREATE TABLE invoices (a INT)');
        $asked = file_get_contents(self::$work . '/ssh.log');
        foreach ([['pull', ...self::server()], ['import', self::$work . '/good.sql']] as $command) {
            [$exit, , $err] = self::cli($command);
            self::assertSame(1, $exit);
            self::assertStringContainsString('no WordPress site', $err);
        }
        self::assertSame(['invoices'], self::tables());
        self::assertSame($asked, file_get_contents(self::$work . '/ssh.log'));
        self::target()->empty();
    }

    // --- the exporter on the server ------------------------------------------------------------------------------

    /**
     * Another connection changes the site while the exporter reads.
     */
    public function testReadsOneReadOnlySnapshot(): void
    {
        $db = Wpce_Connection::open(self::env('HOST'), self::env('USER'), self::env('PASSWORD'), 'wpce_test_src');
        $out = tmpfile();
        self::assertIsResource($out);
        $log = static function (string $line): void {
            if ($line === 'exported 5site_users: 6 rows') {
                self::$source->run("INSERT INTO `5site_options` (option_name, option_value) VALUES ('options_late', 'x')");
            }
        };

        try {
            (new Wpce_Exporter($db, self::P, Rules::builtIn()->all(), $out, $log, 'ab'))->run();
            rewind($out);
            self::assertSame([['1']], self::$source->all("SELECT COUNT(*) FROM `5site_options` WHERE option_name = 'options_late'"));
            self::assertStringNotContainsString('options_late', (string)stream_get_contents($out));
            $this->expectException(mysqli_sql_exception::class);
            $this->expectExceptionCode(1792); // cannot execute statement in a READ ONLY transaction
            $db->query("DELETE FROM `5site_options` WHERE option_name = 'options_late'");
        } finally {
            $db->close();
            self::$source->run("DELETE FROM `5site_options` WHERE option_name = 'options_late'");
        }
    }

    public function testAPhpWarningStopsTheExport(): void
    {
        $value = self::$source->all("SELECT option_value FROM `5site_options` WHERE option_name = 'active_plugins'")[0][0];
        self::$source->run("UPDATE `5site_options` SET option_value = 'a:1:{anna' WHERE option_name = 'active_plugins'");

        try {
            [$exit, , $err] = self::cli(['export', ...self::server(), '--out=' . self::$work . '/warning.sql']);
        } finally {
            self::$source->run('UPDATE `5site_options` SET option_value = ' . self::$source->quote((string)$value) . " WHERE option_name = 'active_plugins'");
        }
        self::assertSame(1, $exit);
        self::assertStringContainsString('PHP warning of level', $err);
        self::assertStringNotContainsString('anna', $err);
    }

    public function testRefusesAMultisite(): void
    {
        mkdir(self::$work . '/multi/wp-includes', 0700, true);
        file_put_contents(self::$work . '/multi/wp-includes/version.php', "<?php\n\$wp_version = '6.8';\n");
        file_put_contents(self::$work . '/multi/wp-config.php', str_replace('<?php', "<?php\ndefine('MULTISITE', true);", (string)file_get_contents(self::$work . '/site/wp-config.php')));
        [$exit, , $err] = self::cli(['export', '--ssh=me@server.example', '--path=' . self::$work . '/multi', '--out=' . self::$work . '/multi.sql']);
        self::assertSame(1, $exit);
        self::assertStringContainsString('this is a multisite', $err);
    }

    public function testATableWithABacktickInItsNameIsNamedInTheMessage(): void
    {
        self::$source->run('CREATE TABLE `odd``name` (a INT)');

        try {
            $err = self::cli(['export', ...self::server(), '--out=' . self::$work . '/odd.sql'])[2];
        } finally {
            self::$source->run('DROP TABLE `odd``name`');
        }
        self::assertStringContainsString('the name of the table odd`name holds a backtick', $err);
    }

    // --- helpers --------------------------------------------------------------------------------------------

    private static function env(string $name): string
    {
        return (string)getenv("WPCE_TEST_$name");
    }

    private static function connect(string $database): Database
    {
        $db = Wpce_Connection::open(self::env('HOST'), self::env('USER'), self::env('PASSWORD'), $database);
        $db->set_charset('utf8mb4');

        return new Database($db);
    }

    private static function target(): Database
    {
        return self::connect('wpce_test_dst');
    }

    /**
     * @param string $sql
     *
     * @return list<list<string|null>>
     */
    private static function rows(string $sql): array
    {
        return self::target()->all($sql);
    }

    /**
     * @return list<string>
     */
    private static function tables(): array
    {
        return array_map(static fn(array $row): string => (string)$row[0], self::rows('SHOW TABLES'));
    }

    private static function checksum(): string
    {
        $tables = self::$source->all("SELECT CONCAT('`', TABLE_NAME, '`') FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY 1");
        $names = implode(',', array_map(static fn(array $row): string => (string)$row[0], $tables));

        return (string)json_encode(self::$source->all("CHECKSUM TABLE $names"));
    }

    /**
     * @param string               $file
     * @param array<string, mixed> $rules
     */
    private static function writeRules(string $file, array $rules): void
    {
        file_put_contents(self::$work . "/$file", "<?php\n\nreturn " . var_export($rules, true) . ";\n");
    }

    /**
     * @return list<string>
     */
    private static function server(): array
    {
        $wp = self::env('WP');

        return ['--ssh=me@server.example', '--port=2222', '--path=' . self::$work . '/site', ...($wp === '' ? [] : ["--wp=$wp"])];
    }

    /**
     * A copy of the good dump with one more statement and a checksum that fits.
     *
     * @param string $statement
     */
    private static function changedDump(string $statement): string
    {
        $lines = explode("\n", rtrim((string)file_get_contents(self::$work . '/good.sql'), "\n"));
        $end = array_pop($lines);
        $body = implode("\n", $lines) . "\n" . $statement;
        $file = self::$work . '/changed.sql';
        file_put_contents($file, $body . preg_replace('/sha256 \w+/', 'sha256 ' . hash('sha256', $body), $end) . "\n");

        return $file;
    }

    /**
     * Imports a dump that the check would refuse, and sends a signal while the import waits. Without a signal, the database server
     * ends the connection.
     *
     * @param int|null $signal
     *
     * @return array{int, string, string}
     */
    private static function stopDuringTheImport(int|null $signal): array
    {
        $file = self::changedDump("INSERT INTO `5site_options` (`option_name`,`option_value`) VALUES ('x','anna@example.com');\nSET @wait=SLEEP(3);\n");

        return self::cli(['import', $file], [], 'project', true, static function ($process) use ($signal): void {
            $waiting = "SELECT ID FROM information_schema.PROCESSLIST WHERE DB = 'wpce_test_dst' AND INFO LIKE 'SET @wait=%'";
            $id = 0;
            for ($i = 0; $i < 100 && ($id = self::$admin->count($waiting)) === 0; $i++) {
                usleep(50000);
            }
            if ($signal === null) {
                self::$admin->run("KILL $id");

                return;
            }
            self::assertIsResource($process);
            proc_terminate($process, $signal);
        });
    }

    /**
     * Runs the command as a project does: from its folder, with the database in the environment.
     *
     * @param list<string>          $arguments
     * @param array<string, string> $env
     * @param string                $folder
     * @param bool                  $allowRemote
     * @param callable|null         $meanwhile   gets the running process
     * @param string|null           $output      where the output goes instead of the result
     *
     * @return array{int, string, string} exit code, output, messages
     */
    private static function cli(array $arguments, array $env = [], string $folder = 'project', bool $allowRemote = true, callable|null $meanwhile = null, string|null $output = null): array
    {
        $env += [
            'PATH' => realpath(self::TOOLS) . ':' . realpath(__DIR__ . '/../../vendor/bin') . ':' . getenv('PATH'),
            'HOME' => self::$work, 'TMPDIR' => self::$work, 'WPCE_FAKE_LOG' => self::$work . '/ssh.log', 'WP_CLI_ALLOW_ROOT' => '1',
            'WP_ENV' => 'local', 'DB_HOST' => self::env('HOST'), 'DB_USER' => self::env('USER'), 'DB_PASSWORD' => self::env('PASSWORD'), 'DB_NAME' => 'wpce_test_dst', 'DB_PREFIX' => self::P,
        ];
        $command = [PHP_BINARY, __DIR__ . '/../../bin/wp-clean-export', ...$arguments, ...($allowRemote && $arguments[0] !== 'export' ? ['--allow-remote-db'] : [])];
        $out = $output === null ? tmpfile() : fopen($output, 'w+');
        $err = tmpfile();
        self::assertIsResource($out);
        self::assertIsResource($err);
        $process = proc_open($command, [1 => $out, 2 => $err], $pipes, self::$work . "/$folder", $env);
        self::assertIsResource($process);
        if ($meanwhile !== null) {
            $meanwhile($process);
        }
        $exit = proc_close($process);
        rewind($err);
        if ($output !== null) {
            return [$exit, '', (string)stream_get_contents($err)]; // a device such as /dev/full never ends
        }
        rewind($out);

        return [$exit, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }
}
