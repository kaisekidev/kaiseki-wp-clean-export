<?php

declare(strict_types=1);

namespace Kaiseki\Test\WordPress\CleanExport\Unit;

use ArrayObject;
use ErrorException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wpce_Accounts;
use Wpce_Exporter;
use Wpce_Matcher;
use Wpce_Parts;
use Wpce_Photo;
use Wpce_Schema;
use Wpce_Scrubber;
use Wpce_Serialized;
use Wpce_Text;

use function json_encode;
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

    public function testAnAddressInFrontOfAnotherDomainIsNotAKeptOne(): void
    {
        $accounts = new Wpce_Accounts(['agency.example']);
        self::assertTrue($accounts->has_foreign_mail('see x@agency.example@b.example'));
        self::assertTrue($accounts->has_foreign_mail('call anna&#x40;example.com'));
        self::assertFalse($accounts->has_foreign_mail("o'neil@agency.example"));
    }

    // --- addresses in other forms ------------------------------------------------------

    /**
     * The cleaner cannot replace all of these, but then the value goes: nothing of the address may stay.
     */
    #[DataProvider('addressesInOtherForms')]
    public function testAnAddressInAnotherFormDoesNotPass(string $address): void
    {
        $text = "Grüße an $address, bitte";
        self::assertTrue(Wpce_Text::has_mail($text));
        self::assertTrue((new Wpce_Accounts(['agency.example']))->has_foreign_mail($text));
        $photo = (string)Wpce_Photo::clean(serialize(['image_meta' => ['credit' => $text]]));
        foreach ([self::scrub($text), self::scrub(serialize(['a' => $text])), self::scrub((string)json_encode(['a' => $text])), $photo] as $out) {
            self::assertFalse(Wpce_Text::has_mail($out), $out);
            self::assertDoesNotMatchRegularExpression('/nna|muster|example\.com|mail\.js/', $out);
        }
    }

    /**
     * @return iterable<array{string}>
     */
    public static function addressesInOtherForms(): iterable
    {
        $forms = ['anna@example.com', 'anna%40example.com', 'anna%2540example.com', 'anna&#64;example.com', 'anna&#0064example.com', 'anna&#x40;example.com', 'anna&amp;#64;example.com',
            'anna&commat;example.com', '&#97;nna.muster&#64;ex&#97;mple.com', '&#97;&#110;&#110;&#97;.muster@example.com', 'mailto:anna%40m%C3%BCller.at', 'mailto:anna%40m%FCller.at',
            "anna@mu\u{308}ller.at", "jo\u{308}rg.muster@example.com", 'anna@m&uuml;ller.at', 'anna@m\u00fcller.at', 'anna@mail.js.org', 'anna@studio.css.example',
            'anna@example.com.png', 'anna@2x.png.example.com', 'anna@3.example.com', 'anna@1.2.example.com', 'anna@3.6.0.min.js.example.com', 'anna@3.6.0.min.js&#46;example.com',
            'x@3.6.0.min.js@anna.example', 'anna@3.6.0.zip', 'anna@5.3.0-alpha1.example.com', '<!-- wp:x {"m":"anna\u0040example.com"} -->', '<!-- wp:x {"m":"\u003canna@example.com\u003e"} -->', 'Hi\nanna@example.com',
            '"anna muster"@example.com', 'anna＠example.com', 'anna@example．com', "anna@exam\u{200b}ple.com", "anna@exam\u{ad}ple.com", 'anna@exam&shy;ple.com',
            'anna@my_host.example.com', 'anna@[192.0.2.1]', 'anna@192.0.2.1', 'anna.@example.com', 'd:anna@example.com;', 'a:1:{i:0;d:anna@example.com;}', 'annaredacted@example.invalid'];
        foreach ($forms as $form) {
            yield $form => [$form];
        }
    }

    #[DataProvider('textsWithoutAnAddress')]
    public function testATextWithoutAnAddressStays(string $text): void
    {
        self::assertFalse(Wpce_Text::has_mail($text));
        self::assertSame($text, self::scrub($text));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function textsWithoutAnAddress(): iterable
    {
        $texts = ['größe@2x.jpg', 'logo@2x-150x150.png', 'logo@1.5x.webp', '}@media screen and (max-width:1.5em){a.b{}}', 'https://cdn.example/npm/swiper@8.4.5/swiper.min.js',
            'https://cdn.example/jquery@3.6.0.min.js?x=1', 'https://cdn.example/bootstrap@5.3.0-alpha1.css', 'https://cdn.example/x%403.6.0.bundle.min.js', 'vue@3.js, a@1.2.mjs.map',
            'https://video.example/@museum.guide', "import '@scope/package.js'", '{"dependency":"@scope.name/x","b":"@foo.bar"}', 'family=Inter:wght@400;700&amp;x=1', '100%40 px &amp; more',
            'Hallo\nredacted@example.invalid', '50% & mehr'];
        foreach ($texts as $text) {
            yield $text => [$text];
        }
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

    public function testReplacesAddressesInKeysToo(): void
    {
        self::assertSame(serialize([self::FAKE => ['x' => 1]]), self::scrub(serialize(['anna@example.com' => ['x' => 1]])));
        self::assertSame('{"' . self::FAKE . '":{"x":1},"":2}', self::scrub('{"anna@example.com":{"x":1},"":2}'));
        self::assertSame('', self::scrub(serialize(['anna&#64;ex&#97;mple.com' => 1])));
        self::assertSame('', self::scrub('{"a":"anna@example.com","a":"x"}'), 'the first of two equal keys is not read');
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

    public function testRecognisesSecretNamesAlsoInsideAWordAndWithANumber(): void
    {
        $secret = ['smtp_password2', 'password1', 'accesstoken', 'passwort', 'clientsecret', 'apikey2', 'apiKey1', 'authkey', 'privatekey', 'secretkey', 'userpwd', 'pw', 'passcode',
            'kennwort', 'zugangscode', 'smtppass', 'APIKey', 'oauth2', 'license_key_2', 'webhook_url'];
        foreach ($secret as $name) {
            self::assertTrue(Wpce_Scrubber::is_secret_name($name), $name);
        }
        foreach (['author', 'passage', 'compass', 'bypass_cache', 'key', 'keyword', 'display', 'monkey', 'salty'] as $name) {
            self::assertFalse(Wpce_Scrubber::is_secret_name($name), $name);
        }
    }

    public function testKnowsTheSettingsInWhichAValueWasEmptied(): void
    {
        $scrub = new Wpce_Scrubber();
        $scrub->value(serialize(['a' => ['api_key' => 'x', 'token' => 5], 'b' => 'anna&#64;ex&#97;mple.com', 'secret' => 'on']), 'shop_1');
        $scrub->value('Anna', 'options_secretary_text');
        $scrub->value('x', 'pass', 'notes: pass');
        $scrub->value('anna@example.com', 'replaced');
        $scrub->value('', 'password');
        $scrub->value('x', 'token_anna@example.com');
        self::assertSame(['shop_#' => 3, 'options_secretary_text' => 1, 'notes: pass' => 1, '<email>' => 1], $scrub->emptied);
    }

    public function testEmptiesASecretThatIsANumber(): void
    {
        self::assertSame('a:3:{s:4:"pass";i:0;s:4:"port";i:587;s:3:"pin";d:1.5;}', self::scrub('a:3:{s:4:"pass";i:1234567890;s:4:"port";i:587;s:3:"pin";d:1.5;}'));
        self::assertSame('{"pass":0,"port":587,"password_on":1}', self::scrub('{"pass":1234567890,"port":587,"password_on":1}'));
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
        foreach (['2001:db8::24', '2001:db8:0:1:2:3:4:5', '::1', 'fe80::1', '::ffff:192.0.2.17'] as $ip) {
            self::assertSame('::, ok', self::scrub("$ip, ok", 'whitelist'));
        }
        self::assertSame('12:30:00', self::scrub('12:30:00', 'block_time'));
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

    public function testASerializedTextInsideAPhotoFieldStaysValid(): void
    {
        $value = static fn(string $mail): string => serialize(['image_meta' => ['credit' => serialize(['by' => $mail])]]);
        self::assertSame($value(self::FAKE), Wpce_Photo::clean($value('anna@example.com')));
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

    public function testAnEmptyValueDecidesNothingAndCaseAndSpacesDoNotMatter(): void
    {
        foreach ([null, '', ' ', 'hidden', 'Hidden '] as $state) {
            self::assertSame(['phone' => '', 'fax' => '', 'mail' => 'museum@example.com'], self::parts(['state' => $state] + self::museum())['contact']);
        }
        $keep = static fn(array $record, string $part): mixed => unserialize(Wpce_Parts::keep(serialize($record), [$part]));
        self::assertSame(['a' => 'x', 'hide' => false], $keep(['a' => 'x', 'hide' => false], 'a if hide!=1'), 'false is a decision');
        self::assertSame(['a' => '', 'hide' => false], $keep(['a' => 'x', 'hide' => true], 'a if hide!=1'));
        self::assertSame(['a' => '', 'file' => ''], $keep(['a' => 'x', 'file' => ''], 'a if file=*'));
        $rooms = ['open' => [''], 'rooms' => [['id' => null, 'note' => 'x']]];
        self::assertSame(['open' => [''], 'rooms' => [['id' => null, 'note' => '']]], $keep($rooms, 'rooms.#.note if rooms.#.id in open.#'));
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
        foreach (['', '0', '12', 'yes', 'off', '1.2.3', '1765971245', 'a:0:{}', '#aabbcc', serialize([5 => [7, 8], 9 => []])] as $v) {
            self::assertTrue(Wpce_Text::is_harmless($v), $v);
        }
        foreach (['Anna', '06641234567', '4915112345678', '192.0.2.17', 'a:1:{s:4:"anna";i:1;}', serialize([6641234567]), 'anna@example.com', "1\n", '1990-02-03'] as $v) {
            self::assertFalse(Wpce_Text::is_harmless($v), $v);
        }
    }

    public function testMasksNamesInTheReport(): void
    {
        foreach (['last_anna@example.com_x', 'anna_muster@example.com_x', 'anna.muster%40example.com', 'optin_anna&#64;example.com', 'anna@localhost'] as $name) {
            self::assertSame('<email>', Wpce_Text::mask($name));
        }
        self::assertSame('log_2024', Wpce_Text::mask('log_2024', false));
        self::assertSame('order_#_note', Wpce_Text::mask('order_123_note'));
        self::assertSame('lock_<hex>', Wpce_Text::mask('lock_0123456789abcdef'));
    }

    // --- table definitions ------------------------------------------------------------------------------

    public function testATableDefinitionLosesCommentsAndTextsOfTheSite(): void
    {
        $sql = "CREATE TABLE `x COMMENT 'y'` (\n  `id` int(11) NOT NULL AUTO_INCREMENT COMMENT 'ask Anna''s \\\\ office',\n  `note` varchar(9) NOT NULL DEFAULT 'for Anna',\n"
            . "  `mail` varchar(99) DEFAULT 'anna@example.com',\n  `state` varchar(9) DEFAULT 'new',\n  KEY `a` (`id`) COMMENT 'Anna'\n) ENGINE=InnoDB AUTO_INCREMENT=5000 COMMENT='Anna; x'";
        self::assertSame(
            "CREATE TABLE `x COMMENT 'y'` ( `id` int(11) NOT NULL AUTO_INCREMENT, `note` varchar(9) NOT NULL DEFAULT '', `mail` varchar(99) DEFAULT '',"
            . " `state` varchar(9) DEFAULT 'new', KEY `a` (`id`) ) ENGINE=InnoDB",
            Wpce_Schema::clean($sql, ['note']),
        );
        $column = static fn(string $default): string => "CREATE TABLE `x` (\n  `note` varchar(99) DEFAULT $default,\n  `b` int(11)\n)";
        self::assertStringContainsString("DEFAULT concat('',''),", Wpce_Schema::clean($column("concat('for ','Anna')"), ['note']));
        self::assertStringContainsString("DEFAULT (concat(_utf8mb4'',_utf8mb4'')),", Wpce_Schema::clean($column("(concat(_utf8mb4'for ',_utf8mb4'Anna'))"), ['note']));
        self::assertStringContainsString("DEFAULT '{}',", Wpce_Schema::clean($column("'{}'"), ['note']), 'a column for JSON may refuse an empty text');
    }

    // --- files ------------------------------------------------------------------------------------------

    public function testOnlyTheValuesOfAFieldAreIdsOfFiles(): void
    {
        self::assertSame(['26'], Wpce_Exporter::files_in_field('26'));
        self::assertSame(['26'], Wpce_Exporter::files_in_field(serialize(['26'])));
        self::assertSame(['5', '7', '8'], Wpce_Exporter::files_in_field(serialize([3 => ['image' => 5, 'width' => 1200, 'image_width' => 9, 'text' => '2'], 4 => ['id' => '7'], 6 => 8])));
        self::assertSame([], Wpce_Exporter::files_in_field('a:1:{i:0;s:2:"26"'));
    }

    public function testInAContentOnlyIdsOfMediaCount(): void
    {
        $ids = static fn(string $text): array => Wpce_Exporter::files_in_content($text);
        self::assertSame([], $ids('<!-- wp:navigation-link {"type":"category","id":3} /--><!-- wp:block {"ref":4} /--><p data-ids="5,6">"id":7</p>'));
        self::assertSame(['1'], $ids('<img class="size-full wp-image-1">'));
        self::assertSame(['2'], $ids('<!-- wp:image {"id":2,"sizeSlug":"large","style":{"a":{"b":"c"}}} --><figure></figure><!-- /wp:image -->'));
        self::assertSame(['3', '4'], $ids('<!-- wp:gallery {"ids":[3,4],"columns":2} -->'));
        self::assertSame(['5'], $ids('<!-- wp:acf/hero {"name":"acf/hero","data":{"image":"5","_image":"field_1"}} /-->'));
        self::assertSame(['6', '7'], $ids('[gallery columns="2" ids="6, 7"]'));
    }

    public function testInAnAcfBlockOnlyAFieldForAFileCounts(): void
    {
        $block = static fn(string $data): array => Wpce_Exporter::files_in_content('<!-- wp:acf/hero {"name":"acf/hero","data":{' . $data . '}} /-->');
        self::assertSame(['5'], $block('"bild":5,"_bild":"field_1"'));
        self::assertSame(['5', '6'], $block('"gallery":["5","6"],"_gallery":"field_1"'));
        self::assertSame(['5', '6'], $block('"image_row_a":[5,6],"_image_row_a":"field_1"'));
        self::assertSame([], $block('"image_row_a":5,"_image_row_a":"field_1"'));
        self::assertSame([], $block('"bild":5'), 'no reference of ACF');
        self::assertSame([], $block('"logos":3,"_logos":"field_1","logos_0_title":"x"'), 'a count of rows');
        self::assertSame([], $block('"logo_padding":3,"_logo_padding":"field_1","show_logo":1,"_show_logo":"field_2","posts":[7],"_posts":"field_3"'));
    }

    public function testInASettingOnlyAFieldForAFileCounts(): void
    {
        foreach (['site_icon', 'options_logo', 'options_footer_logo_dark', 'options_titelbild', 'options_team_0_photo', 'category_image_id', 'thumbnail_id', 'options_downloads',
            '_thumbnail_id', 'hero_image', '_product_image_gallery', 'hero_image_two_id', 'options_placeholder', 'options_placeholder_person', 'avatar'] as $name) {
            self::assertSame(['5'], Wpce_Exporter::files_in_setting('5', $name), $name);
            self::assertSame(['5', '6'], Wpce_Exporter::files_in_setting(serialize(['5', 6]), $name), $name);
            self::assertSame(['5', '6', '7'], Wpce_Exporter::files_in_setting('5,6, 7', $name), $name);
        }
        foreach (['options_logo_padding', 'options_image_quality', 'options_show_logo', 'options_profile', 'options_main_topic', 'options_gallery_columns', 'options_page', 'order',
            '_download_expiry', 'dont_crop_hero_image', 'no_image', 'infoprofile_visible', 'video_views', 'profile_age', 'topic_rank', 'placeholder_width', 'video_ratio', 'avatar_size'] as $name) {
            self::assertSame([], Wpce_Exporter::files_in_setting('5', $name), $name);
            self::assertSame([], Wpce_Exporter::files_in_setting('16,9', $name), $name);
        }
        $mods = ['custom_logo' => 5, 'logo_width' => 6, 'nav_menu_locations' => ['main' => 7], 'custom_css_post_id' => 8, 'header_image_data' => ['attachment_id' => 9, 'width' => 10], 11];
        self::assertSame(['5', '9'], Wpce_Exporter::files_in_setting(serialize($mods)));
    }

    public function testOnlyWidgetsForMediaThatHaveAPlaceShowAFile(): void
    {
        $sidebars = serialize(['wp_inactive_widgets' => ['media_image-3'], 'orphaned_widgets_1' => ['media_image-4'], 'footer' => ['media_image-2', 'media_gallery-2', 'posts-2']]);
        $widgets = serialize([2 => ['attachment_id' => 5, 'width' => 6, 'ids' => [7, 8]], 3 => ['attachment_id' => 9], 4 => ['attachment_id' => 10], '_multiwidget' => 1]);
        self::assertSame(['5', '7', '8'], Wpce_Exporter::files_in_widgets($widgets, 'media_image', $sidebars));
        self::assertSame([], Wpce_Exporter::files_in_widgets($widgets, 'posts', $sidebars));
        self::assertSame([], Wpce_Exporter::files_in_widgets($widgets, 'media_image', ''));
    }

    public function testALinkToAFileCountsOnlyOnThisSite(): void
    {
        $files = static fn(string $text): array => Wpce_Exporter::uploads_in($text, ['shop.example']);
        foreach (['https://shop.example/wp-content/uploads/2024/05/plan.pdf', '//www.shop.example/app/uploads/2024/05/plan.pdf', 'https:\\/\\/shop.example\\/uploads\\/2024\\/05\\/plan.pdf',
            '<a href="/wp-content/uploads/2024/05/plan.pdf">', 'url(/wp-content/uploads/2024/05/plan.pdf)', 'https://shop.example:8443/wp-content/uploads/2024/05/pl%61n.pdf?x=1.2',
            'See https://shop.example/wp-content/uploads/2024/05/plan.pdf.', 'https://viewer.example/?url=https://shop.example/wp-content/uploads/2024/05/plan.pdf'] as $text) {
            self::assertSame(['2024/05/plan.pdf'], $files($text), $text);
        }
        foreach (['https://other.example/wp-content/uploads/2024/05/plan.pdf', 'https://other.example/~a/wp-content/uploads/2024/05/plan.pdf', 'https://shop.example.com/uploads/plan.pdf',
            'https://notshop.example/uploads/plan.pdf', 'https://shop.example/myuploads/plan.pdf', 'https://shop.example/wp-content/uploads/'] as $text) {
            self::assertSame([], $files($text), $text);
        }
        self::assertSame(['a-300x200.jpg', 'a.jpg'], $files('srcset="/uploads/a-300x200.jpg 300w, /uploads/a.jpg 900w"'));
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
