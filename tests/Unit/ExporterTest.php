<?php

declare(strict_types=1);

namespace Kaiseki\Test\WordPress\CleanExport\Unit;

use ArrayObject;
use ErrorException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wpce_Accounts;
use Wpce_Matcher;
use Wpce_Parts;
use Wpce_Photo;
use Wpce_Scrubber;
use Wpce_Serialized;
use Wpce_Text;

use function restore_error_handler;
use function serialize;
use function set_error_handler;
use function str_repeat;
use function str_replace;
use function substr;
use function unserialize;

/**
 * The decisions of the exporter that need no database. All data is invented.
 */
final class ExporterTest extends TestCase
{
    private const FAKE = 'redacted@example.invalid';

    /** The parts of the invented museum record that its page shows. */
    private const SHOWN = [
        'contact.phone if state!=Hidden',
        'contact.mail',
        'state',
        'hours.#.kind',
        'hours.#.days.* if hours.#.kind=1|2',
        'rooms.#.note if rooms.#.number in open_rooms.#',
        'film.0.link if film.0.link=https://video.example/*',
    ];

    // --- accounts that stay ---------------------------------------------------------

    public function testKeepsNoAccountWithoutADomain(): void
    {
        $accounts = new Wpce_Accounts([]);
        foreach (['x@agency.example', 'x@', '@', '', null] as $address) {
            self::assertFalse($accounts->keeps($address));
        }
        self::assertTrue($accounts->has_foreign_mail('x@agency.example'));
    }

    public function testKeepsAnAddressAtExactlyOneOfTheDomains(): void
    {
        $accounts = new Wpce_Accounts(['agency.example', 'studio.example']);
        foreach (['x@agency.example', 'X@AGENCY.EXAMPLE', 'first.last+tag@Agency.example', 'x@studio.example'] as $address) {
            self::assertTrue($accounts->keeps($address), $address);
        }
    }

    #[DataProvider('addressesThatOnlyLookRight')]
    public function testDoesNotKeepAnAddressThatOnlyLooksRight(string|null $address): void
    {
        self::assertFalse((new Wpce_Accounts(['agency.example', 'studio.example']))->keeps($address));
    }

    /**
     * @return iterable<array{string|null}>
     */
    public static function addressesThatOnlyLookRight(): iterable
    {
        yield 'domain goes on' => ['x@agency.example.com'];
        yield 'domain starts earlier' => ['x@notagency.example'];
        yield 'subdomain' => ['x@mail.agency.example'];
        yield 'no local part' => ['@agency.example'];
        yield 'no @' => ['agency.example'];
        yield 'space behind' => ['x@agency.example '];
        yield 'space before' => [' x@agency.example'];
        yield 'space inside' => ['x y@agency.example'];
        yield 'line break behind' => ["x@agency.example\n"];
        yield 'line break inside' => ["evil@example.com\nx@agency.example"];
        yield 'null byte' => ["x@agency.example\0"];
        yield 'underscore for the dot' => ['x@agency_example'];
        yield 'letter for the dot' => ['x@agencyXexample'];
        yield 'second @' => ['a@b.example@agency.example'];
        yield 'second @ behind' => ['x@agency.example@b.example'];
        yield 'two addresses' => ['x@agency.example,evil@example.com'];
        yield 'another letter that looks alike' => ['x@agéncy.example'];
        yield 'two domains in one' => ['x@agency.example|studio.example'];
        yield 'empty' => [''];
        yield 'null' => [null];
    }

    public function testKeepsExactlyTheOneAddressOfAnEntryThatIsAnAddress(): void
    {
        $accounts = new Wpce_Accounts(['agency.example', 'anna.muster+wp@client.example']);
        foreach (['anna.muster+wp@client.example', 'Anna.Muster+WP@Client.Example', 'x@agency.example'] as $address) {
            self::assertTrue($accounts->keeps($address), $address);
        }
        $others = ['anna.muster@client.example', 'annaXmuster+wp@client.example', 'x.anna.muster+wp@client.example', 'berta@client.example',
            'anna.muster+wp@client.example.com', 'anna.muster+wp@client.example ', "anna.muster+wp@client.example\n", 'a@anna.muster+wp@client.example',
            'anna.muster+wp@client.example@agency.example', 'client.example'];
        foreach ($others as $address) {
            self::assertFalse($accounts->keeps($address), $address);
        }
    }

    public function testSeesAnAddressOfSomebodyElseNextToAKeptOne(): void
    {
        $accounts = new Wpce_Accounts(['agency.example']);
        self::assertFalse($accounts->has_foreign_mail('a@agency.example, B@AGENCY.EXAMPLE'));
        self::assertTrue($accounts->has_foreign_mail('a@agency.example,b@example.com'));
        self::assertTrue($accounts->has_foreign_mail("\xff b@example.com"));
    }

    // --- serialized values -------------------------------------------------------------

    public function testSerializedArraysStayValidWhenAStringChangesItsLength(): void
    {
        $in = ['to' => 'anna@example.com', 'n' => 5, 'f' => 1.5, 'b' => true, 'z' => null, 'deep' => [1 => ['ümlaut anna@example.com']]];
        $out = Wpce_Serialized::map(serialize($in), self::shorten(...));
        self::assertSame(
            ['to' => 'x@y.invalid', 'n' => 5, 'f' => 1.5, 'b' => true, 'z' => null, 'deep' => [1 => ['ümlaut x@y.invalid']]],
            unserialize((string)$out),
        );
    }

    public function testSerializedObjectsOfAnUnknownClassKeepClassAndPrivateProperties(): void
    {
        $in = "O:7:\"Unknown\":2:{s:13:\"\0Unknown\0mail\";s:16:\"anna@example.com\";s:1:\"r\";r:1;}";
        self::assertSame(
            "O:7:\"Unknown\":2:{s:13:\"\0Unknown\0mail\";s:11:\"x@y.invalid\";s:1:\"r\";r:1;}",
            Wpce_Serialized::map($in, self::shorten(...)),
        );
    }

    public function testPassesOnTheKeyPathOfANestedValue(): void
    {
        $seen = [];
        Wpce_Serialized::map(serialize(['smtp' => ['user' => 'a', 3 => 'b']]), static function (string $v, string $k) use (&$seen): string {
            $seen[$k] = $v;

            return $v;
        }, 'opt');
        self::assertSame(['opt.smtp.user' => 'a', 'opt.smtp.3' => 'b'], $seen);
    }

    public function testRecognisesBrokenSerializedValues(): void
    {
        foreach (['a:1:{s:1:"a";s:9:"abc";}', 'a:2:{i:0;i:1;}', 'a:1:{i:0;i:1;}x', 'O:3:"Foo":1:{', 'C:3:"Foo":2:{ab}'] as $broken) {
            self::assertNull(Wpce_Serialized::map($broken, self::shorten(...)), $broken);
        }
    }

    // --- settings ------------------------------------------------------------------------

    public function testReplacesAddressesInPlainSerializedJsonAndEncodedText(): void
    {
        $fake = self::FAKE;
        self::assertSame("To $fake, $fake!", self::scrub('To anna@example.com, Bob.Ü@büro-muster.example!'));
        self::assertSame(serialize(['a' => $fake]), self::scrub(serialize(['a' => 'anna@example.com'])));
        self::assertSame('{"to":"' . $fake . '","n":1,"e":{}}', self::scrub('{"to":"anna@example.com","n":1,"e":{}}'));
        self::assertSame("mailto:$fake", self::scrub('mailto:anna%40example.com'));
        self::assertSame($fake, self::scrub('anna&#64;example.com'));
        self::assertSame(serialize(['j' => '{"to":"' . $fake . '"}']), self::scrub(serialize(['j' => '{"to":"anna@example.com"}'])));
    }

    public function testKeepsWhatIsNoAddress(): void
    {
        foreach (['{admin_email}', '{Email:3}', 'logo@2x.png', '@media screen', 'foo @ bar', 'plain', '{"a":1.0,"b":"c\/d"}'] as $v) {
            self::assertSame($v, self::scrub($v));
        }
    }

    public function testEmptiesSecretsByKeyNameAlsoWhenNested(): void
    {
        $in = ['smtp' => ['host' => 'mail.example.com', 'pass' => 'hunter2'], 'apiKey' => 'abcdef', 'api_key' => 'x1', 'license' => ['data' => 'zzz'],
            'client-secret' => 's', 'accessToken' => 't', 'author' => 'kept', 'passage' => 'kept', 'password_enabled' => 'yes', 'key' => 'group_1'];
        $out = ['smtp' => ['host' => 'mail.example.com', 'pass' => ''], 'apiKey' => '', 'api_key' => '', 'license' => ['data' => ''],
            'client-secret' => '', 'accessToken' => '', 'author' => 'kept', 'passage' => 'kept', 'password_enabled' => 'yes', 'key' => 'group_1'];
        self::assertSame(serialize($out), self::scrub(serialize($in)));
        self::assertSame('', self::scrub('abc', 'woocommerce_stripe_secret_key'));
    }

    public function testEmptiesSecretsByTheirFormWhenTheKeySaysNothing(): void
    {
        // The token-like strings are built here, so that no scanner takes them for real ones.
        $secrets = ['sk_' . 'live_' . str_repeat('a1', 12), 'https://hooks.' . 'slack.com/services/T0/B0/xyz', 'https://hooks.zapier.com/hooks/catch/1/abc/',
            'eyJhbGciOiJIUzI1NiJ9.' . 'eyJzdWIiOiIxMjM0In0.' . str_repeat('b', 20), '-----BEGIN ' . 'PRIVATE KEY-----abc', 'https://user:pw@example.com/x',
            str_repeat('0a', 16) . '-us12'];
        foreach ($secrets as $secret) {
            self::assertSame('', self::scrub($secret, 'thing'), substr($secret, 0, 12));
        }
    }

    public function testEmptiesARandomLookingKeyAlsoUnderAHarmlessOrMisspelledName(): void
    {
        self::assertSame('', self::scrub('x', 'captcha_secrete_key'));
        self::assertSame('', self::scrub(str_repeat('6LcAbC0_dEf-', 3), 'site_key'));
        self::assertSame('', self::scrub(str_repeat('0a1b', 8), 'index_now_key'));
        foreach (['firstname_1500000000000', 'field_5f0a1b2c3d4e5', 'group_1', 'https://example.com/A1b2C3d4E5f6G7h8'] as $v) {
            self::assertSame($v, self::scrub($v, 'key'));
        }
    }

    public function testRemovesAnIpAddressWhereTheKeySpeaksOfOne(): void
    {
        self::assertSame('0.0.0.0', self::scrub('192.0.2.17', 'allowed_ip'));
        self::assertSame('1.2.3.4', self::scrub('1.2.3.4', 'plugin_version'));
    }

    public function testEmptiesABrokenSerializedOrJsonValue(): void
    {
        self::assertSame('', self::scrub('a:1:{s:1:"a";s:99:"anna";}'));
        self::assertSame('', self::scrub('{"name":"Anna", broken'));
    }

    // --- photo fields --------------------------------------------------------------------------

    public function testRemovesAddressesFromThePhotoFieldsAndKeepsEverythingElse(): void
    {
        $fake = self::FAKE;
        $picture = static fn(string $mail): array => [
            'width' => 1200,
            'file' => '2024/05/größe@2x.jpg',
            'sizes' => ['thumbnail' => ['file' => 'größe-150x150.jpg', 'width' => 150]],
            'image_meta' => [
                'aperture' => '2.8',
                'credit' => "Jörg Müller 📷 <$mail>",
                'copyright' => "© $mail – alle Rechte",
                'caption' => "Schloß, $mail und $mail",
                'title' => 'Ein Schloß',
                'created_timestamp' => '1500000000',
                'keywords' => ['Schloß', $mail, ['tief' => ["日本 $mail", 7, null, true, 1.5]]],
            ],
        ];
        $out = Wpce_Photo::clean(serialize($picture('jörg.müller@foto-muster.example')));
        self::assertSame($picture($fake), unserialize((string)$out));
        self::assertSame($picture($fake), unserialize((string)Wpce_Photo::clean(serialize($picture('foto&#64;example.com')))));
    }

    public function testPhotoFieldsAreFoundDeeperAndInAValueThatIsSerializedTwice(): void
    {
        $value = static fn(string $mail): array => ['original' => ['image_meta' => ['credit' => $mail]], 'image_metadata' => 'stays@example.com'];
        self::assertSame(serialize($value(self::FAKE)), Wpce_Photo::clean(serialize($value('anna@example.com'))));
        self::assertSame(
            serialize(serialize($value(self::FAKE))),
            Wpce_Photo::clean(serialize(serialize($value('anna@example.com')))),
        );
    }

    public function testPhotoFieldsWithoutAnAddressStayByteForByte(): void
    {
        $value = serialize(['width' => 1, 'image_meta' => ['credit' => 'Jörg Müller', 'keywords' => ['a', 'ö']]]);
        self::assertSame($value, Wpce_Photo::clean($value));
        self::assertSame('', Wpce_Photo::clean(''));
    }

    public function testPhotoFieldsThatCannotBeReadGo(): void
    {
        $value = serialize(['image_meta' => ['credit' => 'anna@example.com']]);
        self::assertNull(Wpce_Photo::clean(substr($value, 0, -2)));
        self::assertNull(Wpce_Photo::clean('anna@example.com'));
        self::assertSame(
            serialize(['image_meta' => ['credit' => '', 'title' => 'x']]),
            Wpce_Photo::clean(serialize(['image_meta' => ['credit' => "\xff anna@example.com", 'title' => 'x']])),
        );
    }

    // --- parts of a record ------------------------------------------------------------------------

    public function testOfARecordOnlyTheNamedPartsStayAndTheyStayAsTheyAre(): void
    {
        $out = self::parts(self::museum());
        self::assertSame(['phone' => '+43 1 2345678', 'fax' => '', 'mail' => 'museum@example.com'], $out['contact']);
        self::assertSame([0, '', [0, 0]], [$out['id'], $out['nr'], $out['open_rooms']]);
        self::assertSame([['link' => 'https://video.example/a'], ['link' => '']], $out['film']);
    }

    public function testAConditionDecidesPerRecordAndPerEntryOfAList(): void
    {
        $out = self::parts(self::museum());
        self::assertSame([['kind' => 1, 'days' => ['8-12']], ['kind' => 9, 'days' => ['']]], $out['hours']);
        self::assertSame([['number' => 0, 'note' => 'fresh paint'], ['number' => 0, 'note' => '']], $out['rooms']);

        $hidden = self::parts(['state' => 'Hidden'] + self::museum());
        self::assertSame(['phone' => '', 'fax' => '', 'mail' => 'museum@example.com'], $hidden['contact']);

        $elsewhere = self::parts(['film' => [['link' => 'https://other.example/a']]] + self::museum());
        self::assertSame([['link' => '']], $elsewhere['film']);
    }

    public function testWhenAConditionCannotBeDecidedThePartGoes(): void
    {
        $record = self::museum();
        unset($record['state'], $record['open_rooms']);
        $record['hours'] = [['days' => ['8-12']]];
        $out = self::parts($record);
        self::assertSame(['phone' => '', 'fax' => '', 'mail' => 'museum@example.com'], $out['contact']);
        self::assertSame([['number' => 0, 'note' => ''], ['number' => 0, 'note' => '']], $out['rooms']);
        self::assertSame([['days' => ['']]], $out['hours']);
    }

    public function testARecordThatCannotBeReadBecomesEmptyWithoutAWarning(): void
    {
        $values = ['Anna Muster', substr(serialize(self::museum()), 0, -3), serialize(new ArrayObject(['contact' => 1])), serialize(['a' => new ArrayObject()])];
        // As in the exporter, where each warning stops the run.
        set_error_handler(static fn(int $level, string $message) => throw new ErrorException($message));

        try {
            foreach ($values as $value) {
                self::assertSame('', Wpce_Parts::keep($value, self::SHOWN));
            }
            self::assertSame(serialize(['ok' => 0]), Wpce_Parts::keep(serialize(['ok' => 1, 'anna@example.com' => 'x']), self::SHOWN));
        } finally {
            restore_error_handler();
        }
    }

    // --- names -------------------------------------------------------------------------------------

    public function testPatternsKnowExactNamesWildcardsExclusionsAndThePrefix(): void
    {
        $matcher = new Wpce_Matcher(['foo', 'box_*', '!box_secret*', '{prefix}capabilities'], '5site_');
        $expected = ['foo' => 'keep', 'Foo' => 'unknown', 'foo2' => 'unknown', "foo\n" => 'unknown', 'box_1_title' => 'keep', 'box_secret_note' => 'skip',
            '5site_capabilities' => 'keep', 'wp_capabilities' => 'unknown', '' => 'unknown'];
        foreach ($expected as $name => $verdict) {
            self::assertSame($verdict, $matcher->decide($name), $name);
        }
        self::assertSame('unknown', (new Wpce_Matcher([], 'wp_'))->decide(''));
        self::assertSame('unknown', (new Wpce_Matcher(['a.c'], 'wp_'))->decide('abc'), 'a dot is no wildcard');
    }

    public function testTheLaterExactNameWins(): void
    {
        self::assertSame('keep', (new Wpce_Matcher(['!foo', 'foo'], 'wp_'))->decide('foo'));
        self::assertSame('skip', (new Wpce_Matcher(['foo', '!foo'], 'wp_'))->decide('foo'));
        self::assertSame('keep', (new Wpce_Matcher(['!foo*', 'foo_1'], 'wp_'))->decide('foo_1'));
    }

    public function testAnUnknownOptionPassesOnlyWhenItsValueSaysNothingAboutAPerson(): void
    {
        foreach (['', '0', '12', 'yes', 'off', '1.2.3', '1765971245', 'a:0:{}', '#aabbcc'] as $v) {
            self::assertTrue(Wpce_Text::is_harmless($v), $v);
        }
        foreach (['Anna', '06641234567', '4915112345678', '192.0.2.17', 'a:1:{s:4:"anna";i:1;}', 'anna@example.com', "1\n", '1990-02-03'] as $v) {
            self::assertFalse(Wpce_Text::is_harmless($v), $v);
        }
    }

    public function testMasksNamesInTheReport(): void
    {
        self::assertSame('last_<email>_x', Wpce_Text::mask('last_anna@example.com_x'));
        self::assertSame('order_#_note', Wpce_Text::mask('order_123_note'));
        self::assertSame('lock_<hex>', Wpce_Text::mask('lock_0123456789abcdef'));
    }

    // --- helpers --------------------------------------------------------------------------------------

    private static function shorten(string $value, string $path): string
    {
        return str_replace('anna@example.com', 'x@y.invalid', $value);
    }

    private static function scrub(string $value, string $key = 'some_option'): string
    {
        return (new Wpce_Scrubber())->value($value, $key);
    }

    /**
     * @return array<string, mixed>
     */
    private static function museum(): array
    {
        return [
            'id' => 7,
            'nr' => '1234567',
            'open_rooms' => [11, 12],
            'contact' => ['phone' => '+43 1 2345678', 'fax' => '+43 1 2345679', 'mail' => 'museum@example.com'],
            'state' => 'Active',
            'hours' => [['kind' => 1, 'days' => ['8-12']], ['kind' => 9, 'days' => ['ask Anna']]],
            'rooms' => [['number' => 11, 'note' => 'fresh paint'], ['number' => 99, 'note' => 'not open']],
            'film' => [['link' => 'https://video.example/a'], ['link' => 'https://video.example/b']],
        ];
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return array<array-key, mixed>
     */
    private static function parts(array $record): array
    {
        $out = unserialize(Wpce_Parts::keep(serialize($record), self::SHOWN));
        self::assertIsArray($out);

        return $out;
    }
}
