<?php

declare(strict_types=1);

namespace Kaiseki\Test\WordPress\CleanExport\Unit;

use Kaiseki\WordPress\CleanExport\Database;
use Kaiseki\WordPress\CleanExport\Export;
use Kaiseki\WordPress\CleanExport\Rules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;
use Wpce_Error;
use Wpce_Matcher;

use function count;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function preg_match;
use function putenv;
use function restore_error_handler;
use function set_error_handler;
use function str_contains;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const PHP_BINARY;

final class RulesTest extends TestCase
{
    public function testTheBuiltInRulesKeepNoAccount(): void
    {
        self::assertSame([], Rules::load(null)->list('keep_accounts'));
    }

    public function testTheBuiltInRulesPassTheCheckForASiteFile(): void
    {
        $rules = Rules::builtIn()->all();
        self::assertGreaterThan(100, count($rules['tables']));
        unset($rules['options_simple']); // built in only
        self::assertSame($rules['post_types'], Rules::builtIn()->with($rules)->all()['post_types']);
    }

    public function testASiteAddsToTheBuiltInRulesAndWinsOverThem(): void
    {
        $builtIn = Rules::builtIn()->all();
        $rules = Rules::builtIn()->with([
            'keep_accounts' => ['agency.example', "anna.o'neil+wp@client.example"],
            'tables' => ['links' => 'link_id link_name', 'my_log' => 'structure'],
            'post_types' => ['museum' => 'content', 'product' => 'skip'],
            'postmeta' => ['*' => ['summary'], 'museum' => ['opening_*', '!curator_note']],
            'postmeta_parts' => ['museum/record' => ['a.#.b if a.#.c!=x|y', 'a', 'b.* if c in d.#']],
            'termmeta' => ['category' => ['colour']],
            'usermeta' => ['favourite_colour'],
            'public_authors' => ['post_types' => ['post', 'museum'], 'usermeta' => ['description']],
            'post_statuses' => ['archive'],
        ])->all();

        self::assertSame(['agency.example', "anna.o'neil+wp@client.example"], $rules['keep_accounts']);
        self::assertSame('link_id link_name', $rules['tables']['links']);
        self::assertSame('structure', $rules['tables']['my_log']);
        self::assertSame('structure', $rules['tables']['gf_entry']);
        self::assertSame('skip', $rules['post_types']['product']);
        self::assertSame('content', $rules['post_types']['page']);
        self::assertIsArray($builtIn['postmeta']['*']);
        self::assertSame([...$builtIn['postmeta']['*'], 'summary'], $rules['postmeta']['*']);
        self::assertSame(['opening_*', '!curator_note'], $rules['postmeta']['museum']);
        self::assertSame(['colour'], $rules['termmeta']['category']);
        self::assertSame([...$builtIn['usermeta'], 'favourite_colour'], $rules['usermeta']);
        self::assertSame(['publish', 'archive'], $rules['post_statuses']);
        self::assertSame(['post_types' => ['post', 'museum'], 'usermeta' => ['description']], $rules['public_authors']);
    }

    public function testAuthorsArePublicOnlyWhenTheSiteSaysSo(): void
    {
        self::assertArrayNotHasKey('public_authors', Rules::builtIn()->all());
        self::assertSame(['post_types' => ['post']], Rules::builtIn()->with(['public_authors' => ['post_types' => ['post']]])->all()['public_authors']);
    }

    /**
     * A site that shows its authors names what their page shows. What the built-in rules leave out stays out unless named exactly.
     */
    public function testASiteCanExportThePublicPartsOfAnAuthor(): void
    {
        $rules = Rules::builtIn()->with([
            'taxonomies' => ['author' => 'keep'],
            'termmeta' => ['author' => ['description', 'avatar', 'twitter']],
            'public_authors' => ['post_types' => ['post'], 'usermeta' => ['description', 'facebook', 'wpseo_*']],
        ])->all();
        self::assertIsArray($rules['termmeta']['*']);
        self::assertIsArray($rules['termmeta']['author']);
        // A taxonomy with "keep" has the keys for all taxonomies and its own ones, as in the exporter.
        $termmeta = new Wpce_Matcher([...$rules['termmeta']['*'], ...$rules['termmeta']['author']], 'wp_');
        foreach (['description' => 'keep', 'avatar' => 'keep', 'twitter' => 'keep', 'user_id' => 'keep', 'order' => 'keep', 'avatar_url' => 'skip',
            'user_email' => 'skip', 'user_email_hash' => 'skip', 'first_name' => 'skip', 'user_login' => 'skip', 'job_title' => 'skip'] as $key => $verdict) {
            self::assertSame($verdict, $termmeta->decide($key), $key);
        }
        self::assertIsArray($rules['usermeta']);
        self::assertIsArray($rules['public_authors']['usermeta']);
        // The exporter takes a key that the site names, unless a built-in "!" wins, as in this list.
        $usermeta = new Wpce_Matcher([...$rules['usermeta'], ...$rules['public_authors']['usermeta']], 'wp_');
        foreach (['description' => 'keep', 'facebook' => 'keep', 'wpseo_title' => 'skip', 'session_tokens' => 'skip', 'instagram' => 'skip'] as $key => $verdict) {
            self::assertSame($verdict, $usermeta->decide($key), $key);
        }
    }

    /**
     * @param array<array-key, mixed> $site
     */
    #[DataProvider('mistakes')]
    public function testAMistakeInASiteFileIsAnErrorAndNotASilentGap(array $site, string $message): void
    {
        $this->expectException(Wpce_Error::class);
        $this->expectExceptionMessage($message);
        Rules::builtIn()->with($site);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, string}>
     */
    public static function mistakes(): iterable
    {
        yield 'misspelled part' => [['post_meta' => []], 'unknown part in the site file: post_meta'];
        yield 'part without a name' => [[['usermeta']], 'unknown part in the site file: 0'];
        yield 'part that is no array' => [['options' => 'my_*'], 'options: write an array'];
        yield 'account with @' => [['keep_accounts' => ['@agency.example']], 'keep_accounts'];
        yield 'account with a second @' => [['keep_accounts' => ['x@client.example@agency.example']], 'keep_accounts'];
        yield 'two accounts in one entry' => [['keep_accounts' => ['x@client.example,y@client.example']], 'keep_accounts'];
        yield 'account with a name' => [['keep_accounts' => ['Anna <anna@client.example>']], 'keep_accounts'];
        yield 'address with a wildcard' => [['keep_accounts' => ['*@client.example']], 'keep_accounts'];
        yield 'address without a domain' => [['keep_accounts' => ['anna@client']], 'keep_accounts'];
        yield 'account with a wildcard' => [['keep_accounts' => ['*.example']], 'keep_accounts'];
        yield 'account with a space' => [['keep_accounts' => ['agency.example ']], 'keep_accounts'];
        yield 'account with a line break' => [['keep_accounts' => ["agency.example\n"]], 'keep_accounts'];
        yield 'account with a top-level domain only' => [['keep_accounts' => ['example']], 'keep_accounts'];
        yield 'account that is no text' => [['keep_accounts' => [true]], 'keep_accounts'];
        yield 'misspelled structure' => [['tables' => ['my_log' => 'structur']], 'table my_log'];
        yield 'table rule with two spaces' => [['tables' => ['my_log' => 'id  note']], 'table my_log'];
        yield 'table rule that is no text' => [['tables' => ['my_log' => ['id', 'note']]], 'table my_log'];
        yield 'table with a wildcard' => [['tables' => ['my_*' => 'structure']], 'write the whole name'];
        yield 'core table' => [['tables' => ['users' => 'ID user_email']], 'the table users has fixed rules'];
        yield 'misspelled post type rule' => [['post_types' => ['museum' => 'yes']], 'use one of content, settings, skip'];
        yield 'post types as a list' => [['post_types' => ['museum']], 'use one of content, settings, skip'];
        yield 'misspelled taxonomy rule' => [['taxonomies' => ['room' => 'content']], 'use one of keep, fake, skip'];
        yield 'keys without a group' => [['postmeta' => ['opening_*']], 'postmeta: write the keys per group'];
        yield 'keys as one text' => [['postmeta' => ['page' => 'opening_*']], 'postmeta: write the keys per group'];
        yield 'keys of an unknown post type' => [['postmeta' => ['musuem' => ['a']]], 'no rule in post_types exports this post type'];
        yield 'keys of a post type that is left out' => [['postmeta' => ['revision' => ['a']]], 'no rule in post_types exports this post type'];
        yield 'keys of an unknown taxonomy' => [['termmeta' => ['romo' => ['a']]], 'no rule in taxonomies exports this taxonomy'];
        yield 'everything' => [['postmeta' => ['*' => ['*']]], 'postmeta, *: not allowed'];
        yield 'everything, in another way' => [['options' => ['**']], 'options: not allowed'];
        yield 'no report' => [['options' => ['!*']], 'options: not allowed'];
        yield 'empty name' => [['usermeta' => ['']], 'usermeta: not allowed'];
        yield 'list with keys' => [['usermeta' => ['colour' => 'keep']], 'usermeta: write a plain list'];
        yield 'name that is no text' => [['usermeta' => [5]], 'usermeta: not allowed'];
        yield 'authors as a switch' => [['public_authors' => true], 'public_authors: write an array'];
        yield 'authors without post types' => [['public_authors' => []], "public_authors: write 'post_types'"];
        yield 'authors with only meta keys' => [['public_authors' => ['usermeta' => ['description']]], "public_authors: write 'post_types'"];
        yield 'authors as a list of keys' => [['public_authors' => ['description']], "public_authors: write 'post_types'"];
        yield 'authors with a misspelled part' => [['public_authors' => ['post_types' => ['post'], 'user_meta' => ['description']]], "public_authors: write 'post_types'"];
        yield 'authors of no post type' => [['public_authors' => ['post_types' => []]], "public_authors: write 'post_types'"];
        yield 'authors of an unknown post type' => [['public_authors' => ['post_types' => ['musuem']]], 'public_authors, musuem: no rule in post_types exports this post type as content'];
        yield 'authors of settings' => [['public_authors' => ['post_types' => ['wpcf7_contact_form']]], 'public_authors, wpcf7_contact_form: no rule'];
        yield 'authors of every post type' => [['public_authors' => ['post_types' => ['*']]], 'public_authors, post_types: not allowed'];
        yield 'authors of post types with a wildcard' => [['public_authors' => ['post_types' => ['post*']]], 'write the whole name'];
        yield 'post types of authors as one text' => [['public_authors' => ['post_types' => 'post']], "public_authors: write 'post_types'"];
        yield 'every meta key of authors' => [['public_authors' => ['post_types' => ['post'], 'usermeta' => ['*']]], 'public_authors, usermeta: not allowed'];
        yield 'meta keys of authors as one text' => [['public_authors' => ['post_types' => ['post'], 'usermeta' => 'description']], 'public_authors, usermeta: write a plain list'];
        yield 'meta keys of authors with a rule' => [['public_authors' => ['post_types' => ['post'], 'usermeta' => ['description' => 'keep']]], 'public_authors, usermeta: write a plain list'];
        yield 'parts without a post type' => [['postmeta_parts' => ['record' => ['a']]], "write 'post_type/key'"];
        yield 'parts with a wildcard' => [['postmeta_parts' => ['page/rec*' => ['a']]], "write 'post_type/key'"];
        yield 'parts of an unknown post type' => [['postmeta_parts' => ['musuem/record' => ['a']]], 'no rule in post_types exports this post type'];
        foreach (['rooms.*.n if rooms.*.h!=1', 'phone if flags.#.hidden!=1', 'a if', 'a if b', 'a if b=', 'a b', '', 'a if b in', 'a if b=c if d=e'] as $part) {
            yield "part \"$part\"" => [['postmeta_parts' => ['page/record' => [$part]]], 'cannot read the part'];
        }
    }

    public function testTheLogOfSafeStagingIsKnownAndLeftOut(): void
    {
        $rules = Rules::builtIn()->all();
        self::assertSame('structure', $rules['tables']['safe_staging_log']);
        $options = new Wpce_Matcher(Rules::builtIn()->list('options'), 'wp_');
        self::assertSame(['skip', 'skip'], [$options->decide('safe_staging_openings'), $options->decide('safe_staging_cleaned')]);
    }

    public function testANameOfDigitsKeepsItsName(): void
    {
        $rules = Rules::builtIn()->with(['post_types' => ['404' => 'content'], 'postmeta' => ['404' => ['note']], 'tables' => ['2024' => 'structure']])->all();
        self::assertSame('content', $rules['post_types']['404']);
        self::assertSame(['note'], $rules['postmeta']['404']);
        self::assertSame('structure', $rules['tables']['2024']);
    }

    public function testASiteFileThatEndsTheCommandIsAnError(): void
    {
        $file = (string)tempnam(sys_get_temp_dir(), 'wpce');
        file_put_contents($file, "<?php if (!defined('ABSPATH')) { exit; } return [];");
        exec(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/../../bin/wp-clean-export') . ' check ' . escapeshellarg("--site=$file") . ' 2>&1', $out, $exit);
        unlink($file);
        self::assertSame(1, $exit);
        self::assertStringContainsString('the site file ended the command', implode("\n", $out));
    }

    public function testOnlyThisMachineCountsAsLocal(): void
    {
        $refused = static function (string $host): bool {
            try {
                Database::target(['db-host' => $host, 'db-name' => 'x', 'db-user' => 'x']);
            } catch (Throwable $e) {
                return str_contains($e->getMessage(), 'is not local');
            }

            return false;
        };
        putenv('WP_ENV=local');
        set_error_handler(static fn(): bool => true); // a failed connection also gives a warning
        foreach (['db:1::5', '::1:2:3', '[::1]x', 'db.example.com', 'localhost.example.com', '192.0.2.1', 'ddev-x-db.example'] as $host) {
            self::assertTrue($refused($host), $host);
        }
        foreach (['localhost:1', '127.0.0.1:1', '[::1]:1', ':/no/such/socket', 'localhost:/no/such/socket'] as $host) {
            self::assertFalse($refused($host), $host);
        }
        restore_error_handler();
        putenv('WP_ENV');
    }

    public function testTheExampleInTheReadmeIsValid(): void
    {
        self::assertSame(1, preg_match('/^```php\n<\?php\n(.*?)^```/ms', (string)file_get_contents(__DIR__ . '/../../README.md'), $m));
        $site = eval($m[1]);
        self::assertIsArray($site);
        self::assertSame('content', Rules::builtIn()->with($site)->postType('museum'));
    }

    public function testAMissingSiteFileIsAnError(): void
    {
        $this->expectException(Wpce_Error::class);
        $this->expectExceptionMessage('site file not found: no-such-file.php');
        Rules::load('no-such-file.php');
    }

    public function testTheSshCommandQuotesWhatComesFromOutside(): void
    {
        self::assertSame(
            "exec ssh -C -p '2222' -- 'me@host.example' 'cd ~/'\\''my site'\\'' && wp eval-file - --skip-wordpress --skip-packages'",
            Export::sshCommand(['ssh' => 'me@host.example', 'port' => '2222', 'path' => '~/my site']),
        );
        self::assertSame(
            "exec ssh -C -- 'me@host.example' 'cd '\\''/var/www/site'\\'' && php8.3 wp.phar eval-file - --skip-wordpress --skip-packages'",
            Export::sshCommand(['ssh' => 'me@host.example', 'path' => '/var/www/site', 'wp' => 'php8.3 wp.phar']),
        );
    }
}
