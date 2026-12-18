<?php
/**
 * wp-clean-export: the exporter.
 *
 * The local command fills in the rules and pipes this file over SSH into
 *   wp eval-file - --skip-wordpress
 * on the server. It reads the database in one read-only snapshot and writes a clean SQL dump to stdout. It writes nothing
 * on the server and does not load WordPress, so no plugin, mu-plugin or cron job runs. Messages go to stderr.
 *
 * The package is not installed on the server. So this file stands alone: no autoloader, no other file, and no syntax that
 * PHP 8.1 does not know. Without the rules filled in, it only defines its classes: the local command and the tests use them.
 *
 * Rule of the whole file: what is not known is not exported, and the report names it.
 */

class Wpce_Error extends RuntimeException
{
}

/** Small decisions about single strings. */
final class Wpce_Text
{
    public const FAKE_MAIL = 'redacted@example.invalid';

    private const LETTER = '[\p{L}\p{M}\p{N}._%+\-]';

    /** Names of files and no addresses: logo@2x.png for a sharp screen, jquery@3.6.0.min.js with a version. No domain ends like them. */
    private const FILE = '(?:\d+(?:\.\d+)?x[\w\-]*\.(?:png|jpe?g|gif|svg|webp|avif)'
        . '|\d+(?:\.\d+){0,3}(?:-(?:alpha|beta|rc|next|dev)[.\-]?\d*(?:\.\d+)*)?(?:\.(?:min|slim|bundle|umd|esm|prod|global|rtl))*\.(?:[mc]?js|css)(?:\.map)?)';

    private const DOMAIN = '(?!' . self::FILE . '(?![\p{L}\p{N}_\-]|\.[\p{L}\p{N}]))'
        . '(?:[\p{L}\p{M}\p{N}_\-]+\.)+\p{L}[\p{L}\p{M}\p{N}_\-]+';

    /** What the cleaner can replace in its place. An escape like \n or \u003c in front is no part of the address. */
    private const MAIL = '/(?:\\\\(?:u[0-9a-f]{4}|[nrtbf])\K|(?<!' . self::LETTER . '))' . self::LETTER . '+[!#$*^~]*'
        . '(?:@|＠|﹫|%40|&#0*64;|&#x0*40;|&commat;|\\\\u0040)' . self::DOMAIN . '/iu';

    /** What counts as an address in a decoded text: more than the cleaner can replace. */
    private const ANY_MAIL = '/(?:(?<!\\\\)\\\\++[nrtbf]|(?<!' . self::LETTER . '))(?:' . self::LETTER . '+[!#$*^~]*|"[\p{L}\p{N}][^"\r\n@]{0,62}")'
        . '@(?:' . self::DOMAIN . '|\[(?:\d|ipv6)[^\]\s]*\]?|\d{1,3}(?:\.\d{1,3}){3}(?![\w.]))@?/iu';

    /** Replaces every address. Null when one is left that cannot be replaced, or when the text cannot be searched. */
    public static function without_mail(string $v): ?string
    {
        if (!self::has_mail($v)) {
            return preg_match('//u', $v) ? $v : null;
        }
        $v = preg_replace(self::MAIL, self::FAKE_MAIL, $v);
        return $v === null || self::has_mail($v) ? null : $v;
    }

    /** True when a text holds an address that is not made up. */
    public static function has_mail(string $v): bool
    {
        return array_filter(self::addresses($v), static fn (string $a): bool => !self::is_made_up($a)) !== [];
    }

    public static function is_made_up(string $address): bool
    {
        return preg_match('/\A(?:redacted|user\d+|comment\d+)@example\.invalid\z/i', $address) === 1;
    }

    /**
     * Every address in a text, decoded. This search is wider than the cleaner on purpose: it finds what the cleaner missed.
     *
     * @return list<string>
     */
    public static function addresses(string $v): array
    {
        // Cheap test first: without one of these there is no "@", also not an encoded one.
        if (!preg_match('/[@%&]|\\\\[ux]|\xef\xbc\xa0|\xef\xb9\xab/i', $v)) {
            return [];
        }
        $v = self::decode($v);
        if (!str_contains($v, '@')) {
            return [];
        }
        if (preg_match_all(self::ANY_MAIL, $v, $m) === false) {
            return ['@']; // cannot be searched: in doubt there is one
        }
        return preg_replace('/\A\\\\+[nrtbf]/', '', $m[0]);
    }

    /** A copy for the search: without HTML, URL and JavaScript encoding (also twice), invisible characters and accents. */
    private static function decode(string $v): string
    {
        for ($i = 0; $i < 5; $i++) {
            $before = $v;
            $v = preg_replace('/(?<!\\\\)\\\\++(?:u([0-9a-f]{4})|x([0-9a-f]{2}))/i', '&#x$1$2;', $v);
            $v = html_entity_decode(preg_replace('/&#(x[0-9a-f]+|\d+);?/i', '&#$1;', rawurldecode($v)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($v === $before) {
                break;
            }
        }
        if (!preg_match('//u', $v)) {
            // A byte that is no UTF-8 counts as a letter.
            $v = preg_replace('/(?:[\xc2-\xdf][\x80-\xbf]|[\xe0-\xef][\x80-\xbf]{2}|[\xf0-\xf4][\x80-\xbf]{3})(*SKIP)(*F)|[\x80-\xff]/', 'x', $v);
            $v = preg_match('//u', $v) ? $v : preg_replace('/[\x80-\xff]/', 'x', $v);
        }
        return strtr(preg_replace('/[\p{Cf}\p{Mn}\p{Me}]+/u', '', $v), ['＠' => '@', '﹫' => '@', '．' => '.', '。' => '.', '｡' => '.']);
    }

    /** True when a value says nothing about a person: a switch, a small number, a version, a time stamp, a colour, a list of IDs. */
    public static function is_harmless(string $v): bool
    {
        return preg_match('/\A(?:|-?\d{1,6}|1[4-9]\d{8}|yes|no|on|off|true|false|none|null|default|enabled|disabled|a:0:\{\}|\[\]|\{\}'
            . '|v?\d{1,3}(?:\.\d{1,4}){1,2}(?:[.\-]?(?:alpha|beta|rc)[.\-]?\d*)?|#[0-9a-f]{3}(?:[0-9a-f]{3})?|(?:a:\d+:\{|i:\d{1,7};|\})+)\z/i', $v) === 1;
    }

    /** A name for the report, which leaves the server. Nobody can tell where an address in a name begins, so all of it is hidden. */
    public static function mask(string $name, bool $numbers = true): string
    {
        if (self::has_mail($name) || str_contains(self::decode($name), '@')) {
            return '<email>';
        }
        $name = preg_replace('/[0-9a-f]{12,}/i', '<hex>', $name);
        $name = $numbers ? preg_replace('/\d+/', '#', $name) : $name;
        return substr(preg_replace('/[^\x20-\x7e]+/', '?', $name), 0, 100);
    }
}

/**
 * The accounts that stay as they are. An entry of "keep_accounts" is a domain (every address at exactly this domain) or a whole
 * address (exactly this one). Without an entry, no account stays.
 */
final class Wpce_Accounts
{
    private ?string $regex = null;

    /** @param list<string> $entries */
    public function __construct(array $entries)
    {
        $local = '[A-Z0-9.!#$%&\'*+\/=?^_`{|}~\-]+@'; // holds no "@" and no space
        $allowed = array_map(static fn (string $e): string => (str_contains($e, '@') ? '' : $local) . preg_quote($e, '/'), $entries);
        if ($allowed !== []) {
            $this->regex = '/\A(?:' . implode('|', $allowed) . ')\z/i';
        }
    }

    /** The only test for this. Upper and lower case are the same, as in WordPress. */
    public function keeps(?string $address): bool
    {
        return $this->regex !== null && preg_match($this->regex, (string) $address) === 1;
    }

    /** True when a text holds an address of somebody else. */
    public function has_foreign_mail(string $v): bool
    {
        return !$this->keeps($v) && array_filter(Wpce_Text::addresses($v), fn (string $a): bool => !$this->keeps($a)) !== [];
    }
}

/**
 * Changes the strings and numbers inside a serialized value without creating objects, so the plugin classes are not needed.
 * Addresses in the keys are always replaced.
 */
final class Wpce_Serialized
{
    private int $at = 0;

    private function __construct(private string $s, private $change)
    {
    }

    public static function looks_like(string $s): bool
    {
        return preg_match('/\A(?:[aOCE]:\d+:|s:\d+:"|[ibd]:[^;]*;\z|N;\z)/', $s) === 1;
    }

    /** @param callable(string,string):string $change gets a string or number and its key path. Returns null for a broken value. */
    public static function map(string $s, callable $change, string $path = ''): ?string
    {
        $walker = new self($s, $change);
        $out = $walker->value($path, 0);
        return $out !== null && $walker->at === strlen($s) ? $out : null;
    }

    private function token(string $regex): ?array
    {
        if (!preg_match($regex . 'A', $this->s, $m, 0, $this->at)) {
            return null;
        }
        $this->at += strlen($m[0]);
        return $m;
    }

    /** Reads <length>:"...." and returns the text; $this->at is behind the closing quote. */
    private function text(int $length): ?string
    {
        if (($this->s[$this->at] ?? '') !== '"' || ($this->s[$this->at + 1 + $length] ?? '') !== '"') {
            return null;
        }
        $text = substr($this->s, $this->at + 1, $length);
        $this->at += $length + 2;
        return $text;
    }

    private function value(string $path, int $depth): ?string
    {
        if ($depth > 200) {
            return null;
        }
        if ($m = $this->token('/N;|b:[01];|[rR]:\d+;/')) {
            return $m[0];
        }
        if ($m = $this->token('/([id]):([+-]?\d+|(?<=d:)(?:[+-]?(?:\d+\.?\d*|\.\d+)(?:E[+-]?\d+)?|-?INF|NAN));/')) {
            return ($this->change)($m[2], $path) === $m[2] ? $m[0] : "$m[1]:0;";
        }
        if ($m = $this->token('/s:(\d+):/')) {
            $text = $this->text((int) $m[1]);
            if ($text === null || !$this->token('/;/')) {
                return null;
            }
            $text = ($this->change)($text, $path);
            return 's:' . strlen($text) . ':"' . $text . '";';
        }
        if ($m = $this->token('/E:(\d+):/')) {
            $case = $this->text((int) $m[1]);
            return $case !== null && $this->token('/;/') ? 'E:' . $m[1] . ':"' . $case . '";' : null;
        }
        $head = '';
        if ($m = $this->token('/O:(\d+):/')) {
            $class = $this->text((int) $m[1]);
            if ($class === null || !$this->token('/:/')) {
                return null;
            }
            $head = 'O:' . $m[1] . ':"' . $class . '":';
        } elseif ($this->token('/a:/')) {
            $head = 'a:';
        } else {
            return null; // also C:, whose content only its class can read
        }
        if (!$m = $this->token('/(\d+):\{/')) {
            return null;
        }
        $parts = [$head . $m[0]];
        for ($i = (int) $m[1]; $i > 0; $i--) {
            if ($k = $this->token('/i:(-?\d+);/')) {
                $key = $k[1];
                $parts[] = $k[0];
            } elseif ($k = $this->token('/s:(\d+):/')) {
                $key = $this->text((int) $k[1]);
                if ($key === null || !$this->token('/;/') || ($key = Wpce_Text::without_mail($key)) === null) {
                    return null;
                }
                $parts[] = 's:' . strlen($key) . ':"' . $key . '";';
                $key = preg_replace('/\A\0[^\0]*\0/', '', $key); // private and protected properties
            } else {
                return null;
            }
            $item = $this->value($path === '' ? $key : "$path.$key", $depth + 1);
            if ($item === null) {
                return null;
            }
            $parts[] = $item;
        }
        return $this->token('/\}/') ? implode('', $parts) . '}' : null;
    }
}

/**
 * Keeps the named parts of one serialized record that mixes public and private data, unchanged. Every other text becomes empty,
 * every other number 0. A part can have a condition, which is checked in the same record. In doubt the part goes: also when the
 * value that decides is empty.
 *
 *   contact.phone                                        # stands for a number, * for anything
 *   contact.phone if state!=Hidden                       also "=a|b"; * is allowed in a value
 *   goods.#.note if goods.#.sid in tags.#                before "in": the same # as in the part; after it: any
 */
final class Wpce_Parts
{
    private const PART = '/\A(\S+)(?: if (\S+?)(?:(!?=)(\S(?:.*\S)?)| in (\S+)))?\z/';

    public static function valid(string $part): bool
    {
        // With "*", or with a "#" that the part does not have, the condition would look at another entry than the part.
        return preg_match(self::PART, $part, $m) === 1 && !str_contains($m[4] ?? '', ' if ')
            && !str_contains($m[2] ?? '', '*') && substr_count($m[2] ?? '', '#') <= substr_count($m[1], '#');
    }

    /** @param list<string> $parts */
    public static function keep(string $value, array $parts): string
    {
        // unserialize() warns about a broken value, and a warning stops the export: look first
        if (!str_starts_with($value, 'a:') || Wpce_Serialized::map($value, static fn (string $s): string => $s) === null) {
            return '';
        }
        $record = unserialize($value, ['allowed_classes' => false]);
        $flat = [];
        if (!is_array($record) || !self::flatten($record, '', $flat)) {
            return '';
        }
        $keep = [];
        foreach ($parts as $part) {
            preg_match(self::PART, $part, $m);
            foreach (preg_grep(self::regex($m[1]), array_map('strval', array_keys($flat))) as $path) {
                preg_match(self::regex($m[1]), $path, $numbers);
                if (!isset($m[2]) || self::holds($flat, $m, array_slice($numbers, 1))) {
                    $keep[$path] = true;
                }
            }
        }
        return serialize(self::blank($record, '', $keep));
    }

    private static function regex(string $path, array $numbers = []): string
    {
        $path = preg_replace_callback('/\\\\#/', static function () use (&$numbers): string {
            return array_shift($numbers) ?? '(\d+)';
        }, preg_quote($path, '/'));
        return '/\A' . str_replace('\*', '.*', $path) . '\z/s';
    }

    /** @return list<string> */
    private static function values(array $flat, string $path, array $numbers = []): array
    {
        $paths = preg_grep(self::regex($path, $numbers), array_map('strval', array_keys($flat)));
        return array_values(array_map(static fn (string $p): string => $flat[$p] === false ? '0' : (string) $flat[$p], $paths));
    }

    private static function holds(array $flat, array $m, array $numbers): bool
    {
        $found = self::values($flat, $m[2], $numbers);
        if ($found === [] || in_array('', array_map('trim', $found), true)) {
            return false;
        }
        if (isset($m[5])) {
            return array_intersect($found, self::values($flat, $m[5])) !== [];
        }
        $wanted = '/\A(?:' . str_replace(['\*', '\|'], ['.*', '|'], preg_quote($m[4], '/')) . ')\z/s';
        // What must not be there counts also in another case or with spaces around it.
        return $m[3] === '=' ? preg_grep($wanted, $found) !== [] : preg_grep($wanted . 'iu', array_map('trim', $found)) === [];
    }

    /** @param array<string, mixed> $flat path => value */
    private static function flatten(array $node, string $path, array &$flat): bool
    {
        foreach ($node as $key => $item) {
            $at = $path === '' ? (string) $key : "$path.$key";
            if (is_object($item) || (is_array($item) && !self::flatten($item, $at, $flat))) {
                return false;
            }
            if (!is_array($item)) {
                $flat[$at] = $item;
            }
        }
        return true;
    }

    private static function blank(array $node, string $path, array $keep): array
    {
        $out = [];
        foreach ($node as $key => $item) {
            $at = $path === '' ? (string) $key : "$path.$key";
            if (is_string($key) && !preg_match('/\A[\w\-]{1,64}\z/', $key)) {
                continue; // a name like this could be data
            }
            $out[$key] = match (true) {
                is_array($item) => self::blank($item, $at, $keep),
                isset($keep[$at]) || $item === null => $item,
                is_string($item) => '',
                is_bool($item) => false,
                is_float($item) => 0.0,
                default => 0,
            };
        }
        return $out;
    }
}

/** Cleans a setting: addresses, secrets and IP addresses go, the structure stays valid. */
final class Wpce_Scrubber
{
    /** The first group counts also inside a word (smtppassword, clientsecret), the second only as a whole word. Too much is better than too little. */
    private const SECRET_NAME = '/passw|passphrase|passcode|kennw|pwd|zugangs(?:code|daten)|secret|token|credential|webhook|bearer'
        . '|(?:api|private|access|consumer|encryption|auth|client|master|account|app|security|licen[cs]e|captcha|edd|activation) ?key'
        . '|(?:^| )(?:(?:db|ftp|smtp|mail|user|admin|login|auth|proxy)?pass|pw|jwt|salt|nonce|signature|oauth|licen[cs]es?|(?:access|auth|security) ?code'
        . '|(?:api|private|access|consumer|encryption|auth|client|master|account|app|security|licen[cs]e|captcha|edd|activation) id)(?: |$)/';

    private const SECRET_FORM = '/\b(?:sk|rk|pk|whsec)_(?:live|test)_\w{8}|\bxox[abprs]-\w|\bAKIA[0-9A-Z]{12}|\bAIza[\w\-]{30}|\bSG\.[\w\-]{10}|\bgh[pousr]_\w{20}|\bey[\w\-]{8,}\.ey[\w\-]{8,}\.|-----BEGIN [A-Z ]*PRIVATE KEY|hooks\.(?:slack|zapier)\.com\/|\b[0-9a-f]{32}-us\d+\b|\bkey-[0-9a-f]{32}\b|:\/\/[^\/\s:@]+:[^\/\s:@]+@/';

    /** How many values were emptied because they could not be read, or because an address in them could not be replaced. */
    public int $broken = 0;

    /** @var array<string, int> name of a setting => how many values in it were emptied, for one of these reasons or as a secret */
    public array $emptied = [];

    private int $gone = 0;

    public static function is_secret_name(string $path): bool
    {
        $words = preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $path);
        return preg_match(self::SECRET_NAME, strtolower(preg_replace('/[^A-Za-z]+/', ' ', $words))) === 1;
    }

    /** True for a key that a machine made: long, without spaces, upper case, lower case and digits mixed, or 32 and more hex digits. */
    private static function is_random(string $v): bool
    {
        return preg_match('/\A(?=.*\d)(?=.*[a-z])(?=.*[A-Z])[\w\-+\/=.:]{20,}\z|\A[0-9a-f]{32,}\z/', $v) === 1 && !str_contains($v, '://');
    }

    /** $name is the name for the report, when the path alone does not say where the value is. */
    public function value(string $v, string $path, ?string $name = null): string
    {
        $before = $this->gone;
        $v = $this->clean($v, $path);
        // The parts are clean. Look at the whole again: JSON can hold a key twice, and only one of them was read.
        $v = Wpce_Text::has_mail($v) ? $this->broken() : $v;
        if ($this->gone > $before) {
            $name = Wpce_Text::mask($name ?? $path);
            $this->emptied[$name] = ($this->emptied[$name] ?? 0) + $this->gone - $before;
        }
        return $v;
    }

    private function clean(string $v, string $path): string
    {
        if ($v === '') {
            return '';
        }
        if (Wpce_Serialized::looks_like($v)) {
            $out = Wpce_Serialized::map($v, fn (string $s, string $p): string => $this->clean($s, $p), $path);
            return $out ?? $this->broken();
        }
        if (preg_match('/\A\s*(?:\{\s*(?:\\\\?"|\})|\[\s*[\[{"\]\d])/', $v)) {
            $json = json_decode($v, false, 200, JSON_BIGINT_AS_STRING);
            if ($json !== null) {
                $changed = false;
                $json = $this->json($json, $path, $changed);
                if (!$changed) {
                    return $v;
                }
                $flags = JSON_PRESERVE_ZERO_FRACTION | (str_contains($v, '\/') ? 0 : JSON_UNESCAPED_SLASHES) | (str_contains($v, '\u') ? 0 : JSON_UNESCAPED_UNICODE);
                return (string) json_encode($json, $flags);
            }
            if (preg_match('/\A\s*(?:\{|\[\s*\{)/', $v) && !preg_match('/\A\s*\{[^"{}]*\}/', $v)) {
                return $this->broken();
            }
        }
        if (self::is_secret_name($path) && !preg_match('/\A(?:[01]|yes|no|on|off|true|false)\z/i', $v)) {
            return $this->secret();
        }
        if (preg_match(self::SECRET_FORM, $v) || (preg_match('/(?:key|code|id|auth|hash)\z/i', $path) && self::is_random($v))) {
            return $this->secret();
        }
        $v = Wpce_Text::without_mail($v) ?? $this->broken();
        if (preg_match('/(?:^|[^a-z])(?:ips?|addr|address|allow\w*|block\w*|white\w*|black\w*|ban\w*)(?:[^a-z]|$)/i', $path)) {
            $v = preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '0.0.0.0', $v);
            // IPv6, also short: two colons or more, but not a time like 12:30:00
            $v = preg_replace('/(?<![\w:.])(?!\d{1,2}:\d\d:\d\d(?![\w:]))(?=[0-9a-f]*:[0-9a-f]*:)[0-9a-f:.]+(?![\w:])/i', '::', $v);
        }
        return $v;
    }

    private function json(mixed $node, string $path, bool &$changed): mixed
    {
        if (is_string($node)) {
            $new = $this->clean($node, $path);
            $changed = $changed || $new !== $node;
            return $new;
        }
        if (is_int($node) || is_float($node)) {
            $secret = $this->clean((string) $node, $path) === '';
            $changed = $changed || $secret;
            return $secret ? 0 : $node;
        }
        if (is_array($node)) {
            foreach ($node as $k => $child) {
                $node[$k] = $this->json($child, "$path.$k", $changed);
            }
        } elseif (is_object($node)) {
            $out = new stdClass();
            foreach (get_object_vars($node) as $k => $child) {
                $key = Wpce_Text::without_mail((string) $k) ?? $this->broken();
                $changed = $changed || $key !== (string) $k;
                $out->{$key} = $this->json($child, "$path.$k", $changed);
            }
            return $out;
        }
        return $node;
    }

    private function broken(): string
    {
        $this->broken++;
        $this->gone++;
        return '';
    }

    private function secret(): string
    {
        $this->gone++;
        return '';
    }
}

/**
 * Cleans what WordPress stores about a picture (_wp_attachment_metadata). The photo fields in "image_meta" (credit, copyright,
 * caption, keywords ...) come out of the uploaded file and can hold the address of the photographer: addresses are replaced.
 */
final class Wpce_Photo
{
    /** Returns null for a value that cannot be read. */
    public static function clean(string $value): ?string
    {
        if ($value === '') {
            return '';
        }
        return Wpce_Serialized::looks_like($value) ? Wpce_Serialized::map($value, static function (string $s, string $path): string {
            if ($path === '') {
                return (string) self::clean($s); // WordPress sometimes serializes twice
            }
            return preg_match('/(?:\A|\.)image_meta(?:\.|\z)/', $path) === 1 ? self::text($s) : $s;
        }) : null;
    }

    private static function text(string $s): string
    {
        return (string) (Wpce_Serialized::looks_like($s) ? Wpce_Serialized::map($s, self::text(...)) : Wpce_Text::without_mail($s));
    }
}

/**
 * Cleans a CREATE TABLE statement: comments go, and so do texts that hold an address. In a column that is exported empty every text
 * goes that could say something, because its default value comes back with the import.
 */
final class Wpce_Schema
{
    private const NAME = '`(?:[^`]|``)*+`';
    private const TEXT = "'(?:[^'\\\\]|''|\\\\.)*+'";

    /** @param list<string> $emptied names of text columns */
    public static function clean(string $sql, array $emptied = []): string
    {
        $sql = preg_replace_callback('/(' . self::NAME . ')|(\s+COMMENT\s*=?\s*)?(' . self::TEXT . ')/s', static fn (array $m): string => match (true) {
            $m[1] !== '' => $m[0],
            $m[2] !== '' => '',
            default => Wpce_Text::has_mail($m[3]) ? "''" : $m[0],
        }, $sql);
        foreach ($emptied as $column) {
            $sql = preg_replace_callback('/^\s*' . preg_quote("`$column`", '/') . ' .*$/m', static fn (array $line): string => preg_replace_callback(
                '/' . self::TEXT . '/',
                static fn (array $m): string => Wpce_Text::is_harmless(substr($m[0], 1, -1)) ? $m[0] : "''",
                $line[0]
            ), $sql);
        }
        return preg_replace(['/\sAUTO_INCREMENT=\d+/', '/\s*[\r\n]+\s*/'], ['', ' '], $sql);
    }
}

/** A list of names with "*" as wildcard. "!name" means: known, left out on purpose. */
final class Wpce_Matcher
{
    private array $exact = [];
    private array $wild = ['keep' => [], 'skip' => []];
    private array $regex = [];

    public function __construct(array $patterns, string $prefix)
    {
        foreach ($patterns as $p) {
            $verdict = $p[0] === '!' ? 'skip' : 'keep';
            $p = str_replace('{prefix}', $prefix, ltrim($p, '!'));
            if (!str_contains($p, '*')) {
                $this->exact[$p] = $verdict; // the site file comes last and wins
            } else {
                $this->wild[$verdict][] = str_replace('\*', '.*', preg_quote($p, '/'));
            }
        }
        foreach (array_filter($this->wild) as $verdict => $list) {
            foreach (array_chunk($list, 200) as $chunk) {
                $this->regex[$verdict][] = '/\A(?:' . implode('|', $chunk) . ')\z/s';
            }
        }
    }

    /** @return 'keep'|'skip'|'unknown' An exact name beats a wildcard, and among wildcards "!" beats the rest. */
    public function decide(string $name): string
    {
        if (isset($this->exact[$name])) {
            return $this->exact[$name];
        }
        foreach (['skip', 'keep'] as $verdict) {
            foreach ($this->regex[$verdict] ?? [] as $regex) {
                if (preg_match($regex, $name)) {
                    return $verdict;
                }
            }
        }
        return 'unknown';
    }
}

final class Wpce_Exporter
{
    public const VERSION = '1.0.0';
    public const HEADER = '-- wp-clean-export dump v1';
    public const TRAILER = '-- wp-clean-export end';

    private const BINARY = ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'geometry', 'point', 'linestring', 'polygon'];
    private const TEXT = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'];
    private const NUMBER = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double', 'bit', 'year'];

    /** The columns of the tables that have their own code below. */
    private const CORE = [
        'users' => 'ID user_login user_pass user_nicename user_email user_url user_registered user_activation_key user_status display_name',
        'usermeta' => 'umeta_id user_id meta_key meta_value',
        'posts' => 'ID post_author post_date post_date_gmt post_content post_title post_excerpt post_status comment_status ping_status post_password post_name to_ping pinged post_modified post_modified_gmt post_content_filtered post_parent guid menu_order post_type post_mime_type comment_count',
        'postmeta' => 'meta_id post_id meta_key meta_value',
        'comments' => 'comment_ID comment_post_ID comment_author comment_author_email comment_author_url comment_author_IP comment_date comment_date_gmt comment_content comment_karma comment_approved comment_agent comment_type comment_parent user_id',
        'commentmeta' => 'meta_id comment_id meta_key meta_value',
        'terms' => 'term_id name slug term_group term_order',
        'termmeta' => 'meta_id term_id meta_key meta_value',
        'term_taxonomy' => 'term_taxonomy_id term_id taxonomy description parent count',
        'term_relationships' => 'object_id term_taxonomy_id term_order',
        'options' => 'option_id option_name option_value autoload',
    ];

    private const NO_COMMENT = 'Comment text removed by wp-clean-export.';

    /** User meta that opens an account or proves a login. It never leaves the server, whatever a rule says. */
    private const LOGIN_META = '/session|application_password|two_?factor|2fa|totp|authenticator|backup_code|webauthn|passkey|recovery|magic_?link/i';

    /** Known and not public, so the report does not name them. */
    private const PRIVATE_STATUSES = ['draft', 'pending', 'private', 'future', 'trash', 'auto-draft', 'inherit'];

    /** A list in a field with such a name can hold the IDs of files ... */
    private const FILE_FIELD = '/thumbnail_id|image|img|logo|gallery|icon|photo|foto|bild|avatar|video|file|pdf|download|media|pic|slider|background/i';

    /** ... but not with such an ending or such a word. */
    private const NO_FILE_FIELD = '/(?:count|number|width|height|size|order|position|columns?|speed|duration|time|limit|total|year|date|opacity|type|style)\z'
        . '|(?:\A|_)(?:show|hide|has|is|use|no|dont|crop|enabled?|disabled?|num|max|min)_/i';

    /** A single number can be anything (logo_padding, _download_expiry), so there the name must end like this. */
    private const ONE_FILE = '/(?:(?:thumbnail|image|logo|gallery|icon|photo|foto|bild|avatar|background|picture|attachment|pdf|(?<![a-z])(?:img|video|file|download|media|pic))s?'
        . '(?:_(?:data|ids?|dark|light|white|black|mobile|desktop|small|large|default|retina|one|two|three|\d+))*|(?:\A|_)placeholder(?:_[a-z]+)*)\z/i';

    private array $columns = [];
    private array $estimate = [];
    private Wpce_Scrubber $scrub;
    private array $matchers = [];

    private Wpce_Accounts $accounts;
    private array $kept = [];       // ID of a user whose account stays => true
    private array $authors = [];    // ID of a user whom the site shows as an author => true (public_authors)
    private array $author_terms = []; // ID of an author term that the site shows => true (public_authors)
    private array $posts = [];      // exported post ID => post type
    private array $comments = [];   // exported comment ID => true
    private array $terms = [];      // exported term ID => taxonomy
    private array $taxonomies = []; // exported term_taxonomy_id => true
    private array $files = [];      // IDs of the files that are left out because nothing shows them

    private array $unknown = [];
    private array $rows = [];
    private array $notes = [];
    private $hash;

    public function __construct(
        private mysqli $db,
        private string $prefix,
        private array $rules,
        private $out,
        private $log,
        private string $run = ''
    ) {
        $this->scrub = new Wpce_Scrubber();
        $this->accounts = new Wpce_Accounts($rules['keep_accounts'] ?? []);
        $this->hash = hash_init('sha256');
    }

    public function run(): void
    {
        $this->begin();
        $this->load_columns();
        foreach (['users', 'usermeta', 'posts', 'postmeta', 'options'] as $needed) {
            if (!isset($this->columns[$this->prefix . $needed])) {
                throw new Wpce_Error("table {$this->prefix}$needed not found: wrong prefix?");
            }
        }
        $this->write(self::HEADER . ' | tool ' . self::VERSION . ' | run ' . $this->run . ' | prefix ' . $this->prefix
            . ' | source ' . Wpce_Connection::identity($this->db, $this->run) . ' | ' . gmdate('Y-m-d\TH:i:s\Z') . "\n");
        foreach (['NAMES utf8mb4', 'FOREIGN_KEY_CHECKS=0', 'UNIQUE_CHECKS=0', "SQL_MODE='NO_AUTO_VALUE_ON_ZERO'", "TIME_ZONE='+00:00'"] as $set) {
            $this->write("SET $set;\n");
        }
        $this->in_savepoint('posts', fn () => $this->select_posts());

        // The order matters only for comments before commentmeta and term_taxonomy before terms and termmeta.
        $special = ['users' => 'users', 'usermeta' => 'usermeta', 'posts' => 'posts', 'postmeta' => 'postmeta', 'comments' => 'comments',
            'commentmeta' => 'commentmeta', 'term_taxonomy' => 'term_taxonomy', 'terms' => 'terms', 'termmeta' => 'termmeta',
            'term_relationships' => 'term_relationships', 'options' => 'options'];
        foreach ($special as $name => $method) {
            if (isset($this->columns[$this->prefix . $name])) {
                $this->in_savepoint($name, fn () => $this->{$method}());
            }
        }
        foreach (array_keys($this->columns) as $table) {
            $name = str_starts_with($table, $this->prefix) ? substr($table, strlen($this->prefix)) : null;
            if ($name !== null && isset($special[$name])) {
                continue;
            }
            $rule = $name === null ? null : ($this->rules['tables'][$name] ?? null);
            if ($rule === null) {
                $this->unknown['tables'][$table] = $this->count_rows($table);
            } elseif ($rule === 'structure') {
                $this->create($table);
                $this->rows[$table] = 0;
            } else {
                $this->in_savepoint($name, fn () => $this->other($name, $rule));
            }
        }
        $digest = hash_final(hash_copy($this->hash));
        $this->write(self::TRAILER . ' | tables ' . count($this->rows) . ' | rows ' . array_sum($this->rows) . " | sha256 $digest\n");
        if (!fflush($this->out)) {
            throw new Wpce_Error('the dump could not be written to the end');
        }
        $this->report();
    }

    // --- reading ---------------------------------------------------------------

    private function begin(): void
    {
        $this->db->set_charset('utf8mb4');
        foreach (['net_write_timeout=3600', 'net_read_timeout=3600', 'wait_timeout=28800', 'max_statement_time=0', 'max_execution_time=0'] as $set) {
            try {
                $this->db->query("SET SESSION $set");
            } catch (mysqli_sql_exception) {
                // MySQL and MariaDB know different names; a limit that stays can only stop the export, not leak.
            }
        }
        $this->db->query("SET SESSION sql_mode='', time_zone='+00:00'");
        $this->db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    }

    /** Frees the lock on the table definition after each table, so that the site can still change its tables. */
    private function in_savepoint(string $name, callable $do): void
    {
        $this->db->query('SAVEPOINT wpce');
        $do();
        $this->db->query('ROLLBACK TO SAVEPOINT wpce');
    }

    private function load_columns(): void
    {
        $tables = $this->db->query('SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME');
        foreach ($tables->fetch_all() as [$table, $type, $engine, $rows]) {
            if (str_contains($table, '`')) {
                throw new Wpce_Error('the name of the table ' . Wpce_Text::mask($table, false) . ' holds a backtick: not supported');
            }
            if ($type !== 'BASE TABLE') {
                $this->unknown['views'][$table] = 0;
                continue;
            }
            $this->columns[$table] = [];
            $this->estimate[$table] = (int) $rows;
            if (strcasecmp((string) $engine, 'InnoDB') !== 0) {
                $this->notes[] = 'table ' . Wpce_Text::mask($table, false) . " uses $engine: it is not part of the consistent snapshot";
            }
        }
        $columns = $this->db->query('SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION');
        foreach ($columns->fetch_all() as [$table, $column, $type, $extra]) {
            if (str_contains($column, '`')) {
                throw new Wpce_Error('the name of a column in the table ' . Wpce_Text::mask($table, false) . ' holds a backtick: not supported');
            }
            // A generated column is calculated again by the import.
            if (isset($this->columns[$table]) && !preg_match('/GENERATED|VIRTUAL|PERSISTENT/i', str_ireplace('DEFAULT_GENERATED', '', $extra))) {
                $this->columns[$table][$column] = strtolower($type);
            }
        }
    }

    private function count_rows(string $table): int
    {
        // A big table is only estimated, so that nothing reads it.
        return $this->estimate[$table] > 100000 ? $this->estimate[$table] : (int) $this->db->query("SELECT COUNT(*) FROM `$table`")->fetch_row()[0];
    }

    private function rows(string $sql): Generator
    {
        $result = $this->db->query($sql, MYSQLI_USE_RESULT);
        try {
            while ($row = $result->fetch_assoc()) {
                yield $row;
            }
        } finally {
            $result->free();
        }
    }

    /** Streams the known columns of a table through $change (null leaves the row out) into INSERT statements. */
    private function export(string $name, array $known, callable $change, string $from = '', string $extra = '', array $silent = []): void
    {
        $table = $this->prefix . $name;
        $all = $this->columns[$table];
        $columns = array_intersect_key($all, array_flip($known));
        $this->create($table, array_keys(array_filter(array_diff_key($all, $columns), static fn (string $type): bool => in_array($type, [...self::TEXT, ...self::BINARY], true))));
        foreach (array_diff_key($all, $columns, array_flip($silent)) as $column => $_) {
            $this->unknown['columns']["$name.$column"] = $this->estimate[$table];
        }
        if (!$columns) {
            throw new Wpce_Error("no known column in $table");
        }
        $select = implode(', ', array_map(fn ($c, $type) => $type === 'bit' ? "t.`$c`+0 AS `$c`" : "t.`$c`", array_keys($columns), $columns));
        $insert = "INSERT INTO `$table` (`" . implode('`,`', array_keys($columns)) . '`) VALUES ';
        $buffer = '';
        $count = 0;
        foreach ($this->rows("SELECT $select$extra FROM `$table` t $from") as $row) {
            $row = $change($row);
            if ($row === null) {
                continue;
            }
            $values = [];
            foreach ($columns as $c => $type) {
                $values[] = $this->quote($row[$c], $type);
            }
            $buffer .= ($buffer === '' ? $insert : ',') . '(' . implode(',', $values) . ')';
            $count++;
            if (strlen($buffer) > 500000) {
                $this->write($buffer . ";\n");
                $buffer = '';
            }
        }
        if ($buffer !== '') {
            $this->write($buffer . ";\n");
        }
        $this->rows[$table] = $count;
        ($this->log)("exported $table: $count rows");
    }

    private function quote(mixed $v, string $type): string
    {
        if ($v === null) {
            return 'NULL';
        }
        if (in_array($type, self::NUMBER, true) && is_numeric($v)) {
            return (string) $v;
        }
        if (in_array($type, self::BINARY, true)) {
            return $v === '' ? "''" : '0x' . bin2hex($v);
        }
        return "'" . $this->db->real_escape_string((string) $v) . "'"; // no raw line break: one statement is one line
    }

    private function create(string $table, array $emptied = []): void
    {
        $sql = Wpce_Schema::clean($this->db->query("SHOW CREATE TABLE `$table`")->fetch_row()[1], array_map('strval', $emptied));
        $this->write("$sql;\n");
    }

    private function write(string $s): void
    {
        hash_update($this->hash, $s);
        for ($done = 0, $size = strlen($s); $done < $size; $done += $n) {
            $n = fwrite($this->out, $done ? substr($s, $done) : $s);
            if (!$n) {
                throw new Wpce_Error('nobody reads the dump any more');
            }
        }
    }

    // --- rules -------------------------------------------------------------------

    private function matcher(string $list, string $group = ''): Wpce_Matcher
    {
        return $this->matchers["$list/$group"] ??= new Wpce_Matcher(
            $group === '' ? ($this->rules[$list] ?? []) : array_merge(
                str_starts_with($group, '=') ? [] : ($this->rules[$list]['*'] ?? []),
                $this->rules[$list][ltrim($group, '=')] ?? []
            ),
            $this->prefix
        );
    }

    /** Counts a name that no rule knows. */
    private function missing(string $kind, string $name): void
    {
        $name = Wpce_Text::mask($name);
        $this->unknown[$kind][$name] = ($this->unknown[$kind][$name] ?? 0) + 1;
    }

    /** A meta row: true when its key is known. An ACF reference (_name => field_...) follows the field "name". */
    private function meta(string $list, string $group, array $row): bool
    {
        $key = (string) $row['meta_key'];
        $verdict = Wpce_Text::has_mail($key) ? 'unknown' : $this->matcher($list, $group)->decide($key);
        if ($verdict === 'unknown' && ($key[0] ?? '') === '_' && preg_match('/\A(?:_?field_[0-9a-z]+)+\z/', (string) $row['meta_value'])) {
            return $this->matcher($list, $group)->decide(substr($key, 1)) === 'keep';
        }
        if ($verdict === 'unknown') {
            $this->missing($list, ltrim($group, '=') === '' ? $key : ltrim($group, '=') . ': ' . $key);
        }
        return $verdict === 'keep';
    }

    // --- tables ------------------------------------------------------------------

    private function known(string $name): array
    {
        return explode(' ', self::CORE[$name]);
    }

    private function users(): void
    {
        $named = 0;
        $this->export('users', $this->known('users'), function (array $u) use (&$named): array {
            $id = (int) $u['ID'];
            if ($this->accounts->keeps($u['user_email'])) {
                $this->kept[$id] = true;
                $u['user_activation_key'] = ''; // opens the account, like a session
                return $u;
            }
            $made_up = ['user_nicename' => "user$id", 'display_name' => "User $id"];
            if (isset($this->authors[$id])) {
                // The name and the slug that the site shows, but no address in them: a name like that was made from the login.
                foreach ($made_up as $column => $name) {
                    $made_up[$column] = Wpce_Text::has_mail((string) $u[$column]) ? $name : $u[$column];
                }
                $named += (int) ($made_up !== ['user_nicename' => "user$id", 'display_name' => "User $id"]);
            }
            return array_merge($u, $made_up, [
                'user_login' => "user$id", 'user_pass' => '!', 'user_email' => "user$id@example.invalid",
                'user_url' => '', 'user_registered' => substr((string) $u['user_registered'], 0, 7) . '-01 00:00:00',
                'user_activation_key' => '',
            ]);
        });
        $this->notes[] = count($this->kept) . ' accounts unchanged (keep_accounts)';
        if (isset($this->rules['public_authors'])) {
            $this->notes[] = "$named accounts keep their public name (public_authors)";
        }
    }

    private function usermeta(): void
    {
        $this->export('usermeta', $this->known('usermeta'), function (array $m): ?array {
            $id = (int) $m['user_id'];
            $key = (string) $m['meta_key'];
            // A login secret never leaves the server, for no account and whatever a rule says.
            if (preg_match(self::LOGIN_META, $key) || Wpce_Scrubber::is_secret_name($key)) {
                return null;
            }
            if (isset($this->kept[$id])) {
                // A saved filter or a notice can hold the address of somebody else.
                if ($this->accounts->has_foreign_mail((string) $m['meta_value']) || $this->accounts->has_foreign_mail($key)) {
                    $this->notes[] = 'meta of an unchanged account left out, it holds an address of somebody else: ' . Wpce_Text::mask($key);
                    return null;
                }
                return $m;
            }
            if (isset($this->authors[$id]) && $this->is_author_meta($key)) {
                $m['meta_value'] = $this->scrub->value((string) $m['meta_value'], $key);
                return $m;
            }
            $fake = ['nickname' => "user$id", 'first_name' => 'User', 'last_name' => (string) $id];
            if (isset($fake[$key])) {
                return array_merge($m, ['meta_value' => $fake[$key]]);
            }
            if (!$this->meta('usermeta', '', $m)) {
                return null;
            }
            $m['meta_value'] = $this->scrub->value((string) $m['meta_value'], $key);
            return $m;
        });
    }

    /**
     * A key in the "usermeta" of "public_authors". The built-in "!" rules for user meta count too, so the site writes the exact name to
     * export what a built-in "!name*" leaves out, as everywhere.
     */
    private function is_author_meta(string $key): bool
    {
        $named = $this->rules['public_authors']['usermeta'] ?? [];
        $site = $this->matchers['public_authors/site'] ??= new Wpce_Matcher($named, $this->prefix);
        $all = $this->matchers['public_authors/all'] ??= new Wpce_Matcher(array_merge($this->rules['usermeta'] ?? [], $named), $this->prefix);
        return !Wpce_Text::has_mail($key) && $site->decide($key) === 'keep' && $all->decide($key) === 'keep';
    }

    /**
     * The authors that the site shows, of the published posts of a type in "public_authors" (post ID => ID of the account in
     * post_author). A post with terms of the taxonomy "author" (PublishPress Authors) shows these terms and not post_author, which can
     * be any account: then the authors are the accounts that the terms name in their meta "user_id". A guest author has none. With the
     * rule "skip" the site does not show these terms, for example when the plugin is gone: then post_author counts.
     *
     * @param array<int, int> $published
     */
    private function select_authors(array $published): void
    {
        $p = $this->prefix;
        $shown = in_array($this->rules['taxonomies']['author'] ?? null, ['keep', 'fake'], true);
        if ($shown && isset($this->columns["{$p}termmeta"], $this->columns["{$p}term_taxonomy"], $this->columns["{$p}term_relationships"])) {
            $sql = "SELECT r.object_id, t.term_id, m.meta_value FROM `{$p}term_relationships` r JOIN `{$p}term_taxonomy` t ON t.term_taxonomy_id = r.term_taxonomy_id"
                . " LEFT JOIN `{$p}termmeta` m ON m.term_id = t.term_id AND m.meta_key = 'user_id' WHERE t.taxonomy = 'author'";
            $by_terms = [];
            foreach ($this->rows($sql) as $r) {
                $post = (int) $r['object_id'];
                if (isset($published[$post])) {
                    $by_terms[$post] = true;
                    $this->author_terms[(int) $r['term_id']] = true;
                    if (self::is_number((string) $r['meta_value'])) {
                        $this->authors[(int) $r['meta_value']] = true;
                    }
                }
            }
            $published = array_diff_key($published, $by_terms);
        }
        foreach ($published as $author) {
            $this->authors[$author] = true;
        }
        unset($this->authors[0]);
    }

    /**
     * True for a term that stands for a person and gets an invented name: by its rule, or as an author term that the site does not
     * show, when the site shows its authors.
     */
    private function is_fake(string $taxonomy, int $id): bool
    {
        return ($this->rules['taxonomies'][$taxonomy] ?? '') === 'fake' || $this->is_hidden_author($taxonomy, $id);
    }

    private function is_hidden_author(string $taxonomy, int $id): bool
    {
        return $taxonomy === 'author' && isset($this->rules['public_authors']) && !isset($this->author_terms[$id]);
    }

    /** Decides for every post whether it is exported. Meta, comments, terms and other tables follow this list. */
    private function select_posts(): void
    {
        $types = $this->rules['post_types'];
        $statuses = array_flip($this->rules['post_statuses']);
        $left_out = $attachments = [];
        $authors = array_flip($this->rules['public_authors']['post_types'] ?? []);
        $published = [];
        foreach ($this->rows("SELECT ID, post_type, post_status, post_parent, post_author, CHAR_LENGTH(post_password) = 0 AS open FROM `{$this->prefix}posts`") as $p) {
            $id = (int) $p['ID'];
            $type = (string) $p['post_type'];
            if (!isset($types[$type])) {
                $this->missing('post_types', $type);
                continue;
            }
            if ($types[$type] === 'skip' || !$p['open']) {
                $left_out[] = $types[$type] === 'skip' ? $type : 'with a password';
            } elseif ($type === 'attachment' ? $p['post_status'] !== 'inherit' : !isset($statuses[$p['post_status']])) {
                $left_out[] = 'not published';
                if (!in_array($p['post_status'], self::PRIVATE_STATUSES, true)) {
                    $this->missing('post_statuses', (string) $p['post_status']);
                }
            } elseif ($type === 'attachment' && (int) $p['post_parent'] > 0) {
                $attachments[$id] = (int) $p['post_parent'];
            } else {
                $this->posts[$id] = $type;
                if (isset($authors[$type]) && $types[$type] === 'content' && $p['post_status'] === 'publish') {
                    $published[$id] = (int) $p['post_author'];
                }
            }
        }
        if (isset($this->rules['public_authors'])) {
            $this->select_authors($published);
        }
        // A file that was uploaded to a post that is not exported, or is deleted, stays out, except when the site shows it.
        foreach ($attachments as $id => $parent) {
            if (isset($this->posts[$parent])) {
                $this->posts[$id] = 'attachment';
                unset($attachments[$id]);
            }
        }
        if ($attachments) {
            $this->keep_used_files($attachments);
        }
        $this->files = array_keys($attachments);
        sort($this->files);
        foreach (array_count_values($left_out) + ['files of posts that are not exported' => count($attachments)] as $why => $n) {
            $this->notes[] = "posts left out on purpose: $why $n";
        }
    }

    /**
     * Keeps the files that the site shows: in an exported post (its image, a field for files, the content), in a term, in the active
     * theme, in a widget that has a place, or in an ACF option page. Only a real reference counts: an ID where only the ID of a
     * file can be, or the address of the file on this site.
     */
    private function keep_used_files(array &$files): void
    {
        $show = function (array $ids) use (&$files): void {
            foreach ($ids as $id) {
                if (isset($files[(int) $id])) {
                    $this->posts[(int) $id] = 'attachment';
                    unset($files[(int) $id]);
                }
            }
        };
        $options = $this->options_with_files();
        $hosts = self::hosts($options);
        $by_path = $this->files_by_path($files);
        $in_text = static function (string $text) use ($hosts, $by_path): array {
            $ids = self::files_in_content($text);
            foreach (self::uploads_in($text, $hosts) as $path) {
                $ids = array_merge($ids, $by_path($path));
            }
            return $ids;
        };
        // Fields that name one of the files: [ID, table, column of the owner, owner, column of the name, name]. They are checked at the end.
        $single = [];
        $later = static function (array $ids, ...$field) use (&$single, &$files): void {
            foreach ($ids as $id) {
                if (isset($files[(int) $id])) {
                    $single[] = [$id, ...$field];
                }
            }
        };

        // A post with the rule "settings", such as a form with its mails, is nothing that a visitor sees as it is.
        $public = fn (?string $type): bool => $type !== null && $this->rules['post_types'][$type] === 'content';
        $where = 'p.post_type IN (' . $this->in_types() . ") AND p.post_type <> 'attachment'";
        foreach ($this->rows("SELECT p.ID, p.post_content FROM `{$this->prefix}posts` p WHERE $where") as $p) {
            if ($public($this->posts[(int) $p['ID']] ?? null)) {
                $show($in_text((string) $p['post_content']));
            }
        }
        $meta = "SELECT m.post_id, m.meta_key, m.meta_value FROM `{$this->prefix}posts` p JOIN `{$this->prefix}postmeta` m ON m.post_id = p.ID WHERE $where"
            . " AND ((CHAR_LENGTH(m.meta_value) < 20000 AND m.meta_value REGEXP '^[0-9]+(, ?[0-9]+)*$|^a:') OR m.meta_value LIKE '%uploads%')";
        foreach ($this->rows($meta) as $m) {
            $type = $this->posts[(int) $m['post_id']] ?? null;
            $key = (string) $m['meta_key'];
            $value = (string) $m['meta_value'];
            if (!$public($type) || isset($this->rules['postmeta_parts']["$type/$key"]) || $this->matcher('postmeta', $type)->decide($key) !== 'keep') {
                continue;
            }
            if (str_contains($value, 'uploads')) {
                $show($in_text($value));
            }
            $later(self::files_in_setting($value, $key), 'postmeta', 'post_id', $m['post_id'], 'meta_key', $key);
            if (self::is_file_field($key) && str_starts_with($value, 'a:')) {
                $show(self::files_in_field($value));
            }
        }
        if (isset($this->columns[$this->prefix . 'termmeta'], $this->columns[$this->prefix . 'term_taxonomy'])) {
            $meta = "SELECT m.term_id, m.meta_key, m.meta_value, t.taxonomy FROM `{$this->prefix}termmeta` m JOIN `{$this->prefix}term_taxonomy` t ON t.term_id = m.term_id";
            foreach ($this->rows($meta) as $m) {
                $key = (string) $m['meta_key'];
                // A term that stands for a person shows nothing.
                $taxonomy = (string) $m['taxonomy'];
                if (($this->rules['taxonomies'][$taxonomy] ?? '') !== 'keep' || $this->is_hidden_author($taxonomy, (int) $m['term_id'])
                    || $this->matcher('termmeta', $taxonomy)->decide($key) !== 'keep') {
                    continue;
                }
                $later(self::files_in_setting((string) $m['meta_value'], $key), 'termmeta', 'term_id', $m['term_id'], 'meta_key', $key);
            }
        }
        foreach ($options as $name => $value) {
            $name = (string) $name;
            if (str_starts_with($name, 'widget_')) {
                $show(self::files_in_widgets($value, substr($name, 7), $options['sidebars_widgets'] ?? ''));
                foreach (self::texts_in_widgets($value, substr($name, 7), $options['sidebars_widgets'] ?? '') as $text) {
                    $show($in_text($text));
                }
            } elseif (str_starts_with($name, 'theme_mods_') || str_starts_with($name, 'options_') || in_array($name, ['site_icon', 'site_logo'], true)) {
                if (str_contains($value, 'uploads')) {
                    $show($in_text($value));
                }
                $later(self::files_in_setting($value, str_starts_with($name, 'theme_mods_') ? '' : $name), 'options', null, null, 'option_name', $name);
            }
        }
        foreach ($single as $field) {
            if (isset($files[(int) $field[0]]) && !$this->is_row_count(...array_slice($field, 1))) {
                $show([$field[0]]);
            }
        }
    }

    /** True when the number in a field is the count of rows of an ACF repeater: then the fields of its first row are there. */
    private function is_row_count(string $table, ?string $owner_column, ?string $owner, string $column, string $name): bool
    {
        $like = $this->db->real_escape_string(addcslashes($name, '%_\\') . '\\_0\\_%');
        $where = "`$column` LIKE '$like'" . ($owner_column === null ? '' : " AND `$owner_column` = " . (int) $owner);
        return $this->db->query("SELECT 1 FROM `{$this->prefix}$table` WHERE $where LIMIT 1")->num_rows > 0;
    }

    /** The exported options that can show a file, and those that say where the site is. @return array<string, string> */
    private function options_with_files(): array
    {
        $options = [];
        $sql = "SELECT option_name, option_value FROM `{$this->prefix}options` WHERE option_name IN ('siteurl', 'home', 'upload_url_path', 'stylesheet', 'sidebars_widgets', 'site_icon', 'site_logo')"
            . " OR option_name LIKE 'theme\\_mods\\_%' OR option_name LIKE 'widget\\_%' OR option_name LIKE 'options\\_%'";
        foreach ($this->rows($sql) as $o) {
            // What belongs to a mail is not on the site.
            if (stripos((string) $o['option_name'], 'mail') === false && $this->matcher('options')->decide((string) $o['option_name']) === 'keep') {
                $options[$o['option_name']] = (string) $o['option_value'];
            }
        }
        // The settings of a theme that is not active show nothing.
        $active = 'theme_mods_' . ($options['stylesheet'] ?? '');
        return array_filter($options, static fn ($name): bool => !str_starts_with((string) $name, 'theme_mods_') || $name === $active, ARRAY_FILTER_USE_KEY);
    }

    /** The hosts of this site. wp-config.php can set other ones than the database. @return list<string> */
    private static function hosts(array $options): array
    {
        $urls = [$options['siteurl'] ?? '', $options['home'] ?? '', $options['upload_url_path'] ?? ''];
        foreach (['WP_HOME', 'WP_SITEURL', 'WP_CONTENT_URL'] as $constant) {
            $urls[] = defined($constant) ? (string) constant($constant) : '';
        }
        return array_values(array_unique(array_filter(array_map(static fn (string $url): string => self::host((string) parse_url($url, PHP_URL_HOST)), $urls))));
    }

    private static function host(string $host): string
    {
        return preg_replace('/\Awww\.|:\d+\z/', '', strtolower($host));
    }

    /**
     * Returns a function that finds the given files by a link: path below "uploads" => IDs. A link can name a smaller copy or the
     * original of an edited picture, but when another file has exactly this name, the link means that one.
     */
    private function files_by_path(array $files): Closure
    {
        $sql = "SELECT post_id, meta_value FROM `{$this->prefix}postmeta` WHERE meta_key = '_wp_attached_file'";
        $exact = $edited = $others = [];
        foreach ($this->rows($sql) as $m) {
            if (isset($files[(int) $m['post_id']])) {
                $exact[(string) $m['meta_value']][] = (int) $m['post_id'];
                $edited[self::without_edit((string) $m['meta_value'])][] = (int) $m['post_id'];
            }
        }
        foreach ($this->rows($sql) as $m) {
            $path = (string) $m['meta_value'];
            if (!isset($files[(int) $m['post_id']]) && isset($edited[self::without_edit(self::without_size($path))])) {
                $others[$path] = true;
            }
        }
        return static function (string $path) use ($exact, $edited, $others): array {
            $original = self::without_edit(self::without_size($path));
            foreach ([$path, self::without_size($path), $original] as $name) {
                if (isset($exact[$name]) || isset($others[$name])) {
                    return $exact[$name] ?? [];
                }
            }
            return $edited[$original] ?? [];
        };
    }

    /** The name without what WordPress adds for a smaller copy. */
    private static function without_size(string $path): string
    {
        return preg_replace('/-\d+x\d+(?=\.\w+\z)/', '', $path);
    }

    /** The name without what WordPress adds for a scaled, turned or edited picture. */
    private static function without_edit(string $path): string
    {
        return preg_replace('/-(?:scaled|rotated|e\d{10,})(?=\.\w+\z)/', '', $path);
    }

    /**
     * The files below "uploads" that a text links to on one of these hosts or without a host: 2024/05/plan.pdf
     *
     * @param list<string> $hosts
     * @return list<string>
     */
    public static function uploads_in(string $text, array $hosts): array
    {
        $text = str_replace('\/', '/', $text);
        preg_match_all('~(?:(?:https?:)?//([^/\s"\'<>]+)|(?<![^\s"\'(=,>]))/(?:[\w.\-]+/)*?uploads/([^\s"\'<>?#(),\\\\]+\.\w+)~i', $text, $m, PREG_SET_ORDER);
        $own = array_filter($m, static fn (array $link): bool => $link[1] === '' || in_array(self::host($link[1]), $hosts, true));
        return array_values(array_unique(array_map(static fn (array $link): string => rawurldecode($link[2]), $own)));
    }

    private static function is_file_field(string $name): bool
    {
        return preg_match(self::FILE_FIELD, $name) === 1 && preg_match(self::NO_FILE_FIELD, $name) !== 1;
    }

    private static function is_number(string $v): bool
    {
        return preg_match('/\A\d+\z/', $v) === 1;
    }

    /**
     * The IDs in a number or a serialized field. Lengths, positions and values like "width" are no IDs.
     *
     * @return list<string>
     */
    public static function files_in_field(string $value): array
    {
        if (self::is_number($value)) {
            return [$value];
        }
        $ids = [];
        Wpce_Serialized::map($value, static function (string $v, string $path) use (&$ids): string {
            $key = substr((string) strrchr(".$path", '.'), 1);
            if (self::is_number($v) && self::is_file_key($key)) {
                $ids[] = $v;
            }
            return $v;
        });
        return $ids;
    }

    private static function is_file_key(string $key): bool
    {
        return self::is_number($key) || preg_match('/\A(?:.*_)?ids?\z/i', $key) === 1 || self::is_file_field($key);
    }

    private static function can_be_one_file(string $name): bool
    {
        return preg_match(self::ONE_FILE, $name) === 1 && preg_match(self::NO_FILE_FIELD, $name) !== 1;
    }

    /**
     * The IDs in a setting or a meta field: a number, a list of numbers, or a serialized value. Without a name, the value is a list
     * of settings with their own names, as in theme_mods_*.
     *
     * @return list<string>
     */
    public static function files_in_setting(string $value, string $name = ''): array
    {
        $ids = [];
        $look = static function (string $v, string $path) use (&$ids): string {
            $keys = explode('.', $path);
            // WooCommerce writes a gallery as "12,13".
            if (preg_match('/\A\d+(?:, ?\d+)*\z/', $v) && self::can_be_one_file($keys[0]) && (count($keys) === 1 || self::is_file_key(end($keys)))) {
                $ids = array_merge($ids, preg_split('/, ?/', $v));
            }
            return $v;
        };
        Wpce_Serialized::looks_like($value) ? Wpce_Serialized::map($value, $look, $name) : $look($value, $name);
        return $ids;
    }

    /** Calls $see(value, name of the field) for the widgets of this kind that have a place on the site. */
    private static function in_widgets(string $value, string $kind, string $sidebars, callable $see): void
    {
        $placed = [];
        Wpce_Serialized::map($sidebars, static function (string $v, string $path) use (&$placed): string {
            if (!preg_match('/\A(?:wp_inactive_widgets|orphaned_widgets|array_version)/', $path)) {
                $placed[$v] = true;
            }
            return $v;
        });
        Wpce_Serialized::map($value, static function (string $v, string $path) use ($placed, $kind, $see): string {
            [$number, $field] = explode('.', $path, 2) + [1 => ''];
            if (isset($placed["$kind-$number"])) {
                $see($v, $field);
            }
            return $v;
        });
    }

    /** The IDs in the widgets for a picture, a gallery, a video or a sound. @return list<string> */
    public static function files_in_widgets(string $value, string $kind, string $sidebars): array
    {
        $ids = [];
        self::in_widgets($value, $kind, $sidebars, static function (string $v, string $field) use (&$ids, $kind): void {
            if (str_starts_with($kind, 'media_') && self::is_number($v) && preg_match('/\A(?:attachment_id|ids\.\d+)\z/', $field)) {
                $ids[] = $v;
            }
        });
        return $ids;
    }

    /** @return list<string> */
    private static function texts_in_widgets(string $value, string $kind, string $sidebars): array
    {
        $texts = [];
        self::in_widgets($value, $kind, $sidebars, static function (string $v) use (&$texts): void {
            $texts[] = $v;
        });
        return $texts;
    }

    /**
     * The IDs of the files that a text shows: the class that WordPress gives to a picture, galleries, and blocks. "id" is the ID of
     * a file only in the blocks for media; in others it is a post, a term or a menu.
     *
     * @return list<string>
     */
    public static function files_in_content(string $text): array
    {
        preg_match_all('/\bwp-image-(\d+)|"(?:mediaId|image|imageId)":"?(\d+)"?(?=\s*[,}\]])/', $text, $m);
        $ids = array_merge($m[1], $m[2]);
        preg_match_all('/<!--\s+wp:(?:core\/)?(?:image|gallery|cover|media-text|video|audio|file)\s+(\{.*?\})\s+\/?-->/s', $text, $m);
        foreach ($m[1] as $json) {
            $block = json_decode($json, true);
            $ids = array_merge($ids, [$block['id'] ?? ''], array_values((array) ($block['ids'] ?? [])));
        }
        // A field of an ACF block, with the reference that ACF writes next to it
        preg_match_all('/<!--\s+wp:acf\/[\w\-]+\s+(\{.*?\})\s+\/?-->/s', $text, $m);
        foreach ($m[1] as $json) {
            $data = (array) (json_decode($json, true)['data'] ?? []);
            foreach ($data as $name => $value) {
                $reference = $data["_$name"] ?? null;
                $is_row_count = !is_array($value) && preg_grep('/\A' . preg_quote((string) $name, '/') . '_0_/', array_map('strval', array_keys($data)));
                if (is_string($reference) && str_starts_with($reference, 'field_') && !$is_row_count
                    && (is_array($value) ? self::is_file_field((string) $name) : self::can_be_one_file((string) $name))) {
                    $ids = array_merge($ids, array_values((array) $value));
                }
            }
        }
        preg_match_all('/\[\w*(?:gallery|playlist|slider)\w*\s[^\]]*?\bids=["\']?([\d,\s]+)/', $text, $m);
        $ids = array_merge($ids, ...array_map(static fn (string $list): array => preg_split('/[,\s]+/', $list), $m[1]));
        return array_values(array_unique(array_filter(array_map(static fn ($id): string => is_scalar($id) ? (string) $id : '', $ids), self::is_number(...))));
    }

    private function posts(): void
    {
        $this->export('posts', $this->known('posts'), function (array $p): ?array {
            $type = $this->posts[(int) $p['ID']] ?? null;
            if ($type === null) {
                return null;
            }
            if ($this->rules['post_types'][$type] === 'settings') {
                foreach (['post_content', 'post_title', 'post_excerpt', 'post_content_filtered'] as $c) {
                    $p[$c] = $this->scrub->value((string) $p[$c], $c, "$type: $c");
                }
            }
            return $p;
        }, 'WHERE t.post_type IN (' . $this->in_types() . ')');
    }

    private function in_types(): string
    {
        $types = array_keys(array_filter($this->rules['post_types'], fn ($rule) => $rule !== 'skip'));
        return implode(',', array_map(fn ($t) => "'" . $this->db->real_escape_string((string) $t) . "'", $types));
    }

    private function postmeta(): void
    {
        // The join only keeps dropped rows on the database server; the decision is the list of exported posts.
        $join = "JOIN `{$this->prefix}posts` p ON p.ID = t.post_id WHERE p.post_type IN (" . $this->in_types() . ')';
        $this->export('postmeta', $this->known('postmeta'), function (array $m): ?array {
            $type = $this->posts[(int) $m['post_id']] ?? null;
            if ($type === null) {
                return null;
            }
            if ($parts = $this->rules['postmeta_parts']["$type/{$m['meta_key']}"] ?? null) {
                $value = (string) $m['meta_value'];
                $m['meta_value'] = Wpce_Parts::keep($value, $parts);
                $this->scrub->broken += (int) ($value !== '' && $m['meta_value'] === '');
            } elseif (!$this->meta('postmeta', $type, $m)) {
                return null;
            }
            if ($m['meta_key'] === '_wp_attachment_metadata' && $m['meta_value'] !== null) {
                $value = Wpce_Photo::clean((string) $m['meta_value']);
                $m['meta_value'] = (string) $value;
                $this->scrub->broken += (int) ($value === null);
            }
            if ($this->rules['post_types'][$type] === 'settings') {
                $m['meta_value'] = $this->scrub->value((string) $m['meta_value'], (string) $m['meta_key'], "$type: {$m['meta_key']}");
            }
            return $m;
        }, $join);
    }

    private function comments(): void
    {
        $types = array_flip($this->rules['comment_types']);
        $this->export('comments', $this->known('comments'), function (array $c) use ($types): ?array {
            if (!isset($this->posts[(int) $c['comment_post_ID']])) {
                return null;
            }
            if (!isset($types[$c['comment_type']])) {
                $this->missing('comment_types', (string) $c['comment_type']);
                return null;
            }
            $id = (int) $c['comment_ID'];
            $this->comments[$id] = true;
            $c['comment_author_IP'] = $c['comment_agent'] = '';
            // The account decides: anybody can type such an address into the comment form.
            $person = "{$c['comment_author']} {$c['comment_author_email']} {$c['comment_author_url']}";
            if (!isset($this->kept[(int) $c['user_id']]) || $this->accounts->has_foreign_mail($person)) {
                $c = array_merge($c, ['comment_author' => "Commenter $id", 'comment_author_email' => "comment$id@example.invalid",
                    'comment_author_url' => '', 'comment_content' => self::NO_COMMENT]);
            } elseif ($this->accounts->has_foreign_mail((string) $c['comment_content'])) {
                $c['comment_content'] = self::NO_COMMENT;
            }
            return $c;
        });
    }

    private function commentmeta(): void
    {
        $this->export('commentmeta', $this->known('commentmeta'),
            fn (array $m): ?array => isset($this->comments[(int) $m['comment_id']]) && $this->meta('commentmeta', '', $m) ? $m : null);
    }

    private function term_taxonomy(): void
    {
        $rules = $this->rules['taxonomies'];
        $this->export('term_taxonomy', $this->known('term_taxonomy'), function (array $t) use ($rules): ?array {
            $rule = $rules[$t['taxonomy']] ?? null;
            if ($rule === null) {
                $this->missing('taxonomies', (string) $t['taxonomy']);
            }
            if ($rule === null || $rule === 'skip') {
                return null;
            }
            $this->taxonomies[(int) $t['term_taxonomy_id']] = true;
            $id = (int) $t['term_id'];
            $fake = $this->is_fake((string) $t['taxonomy'], $id);
            if ($fake || !isset($this->terms[$id])) {
                $this->terms[$id] = $t['taxonomy'];
            }
            if ($fake) {
                $t['description'] = '';
            }
            return $t;
        });
    }

    private function is_fake_term(int $id): bool
    {
        return $this->is_fake((string) $this->terms[$id], $id);
    }

    private function terms(): void
    {
        $this->export('terms', $this->known('terms'), function (array $t): ?array {
            $id = (int) $t['term_id'];
            if (!isset($this->terms[$id])) {
                return null;
            }
            return $this->is_fake_term($id) ? array_merge($t, ['name' => "Author $id", 'slug' => "author-$id"]) : $t;
        });
    }

    private function termmeta(): void
    {
        $this->export('termmeta', $this->known('termmeta'), function (array $m): ?array {
            $id = (int) $m['term_id'];
            if (!isset($this->terms[$id])) {
                return null;
            }
            // An author that the site does not show keeps only the link to its account, not the public keys of the shown ones.
            if ($this->is_hidden_author((string) $this->terms[$id], $id) && !preg_match('/\Auser_id(?:_\d+)?\z/', (string) $m['meta_key'])) {
                return null;
            }
            // For terms that stand for a person only the keys listed for that taxonomy count, not those for all.
            return $this->meta('termmeta', ($this->is_fake_term($id) ? '=' : '') . $this->terms[$id], $m) ? $m : null;
        });
    }

    private function term_relationships(): void
    {
        $this->export('term_relationships', $this->known('term_relationships'),
            fn (array $r): ?array => isset($this->taxonomies[(int) $r['term_taxonomy_id']], $this->posts[(int) $r['object_id']]) ? $r : null);
    }

    private function options(): void
    {
        $disabled = new Wpce_Matcher($this->rules['disable_plugins'], $this->prefix);
        $this->export('options', $this->known('options'), function (array $o) use ($disabled): ?array {
            $name = (string) $o['option_name'];
            $value = (string) $o['option_value'];
            $verdict = Wpce_Text::has_mail($name) ? 'unknown' : $this->matcher('options')->decide($name);
            if ($verdict === 'unknown') {
                $simple = Wpce_Text::is_harmless($value) && !Wpce_Scrubber::is_secret_name($name);
                if (!$simple || Wpce_Text::has_mail($name) || $this->matcher('options_simple')->decide($name) !== 'keep') {
                    $this->missing($simple ? 'options_simple' : 'options', $name);
                    return null;
                }
            }
            if ($verdict === 'skip') {
                return null;
            }
            if ($name === 'active_plugins') {
                $plugins = unserialize($value, ['allowed_classes' => false]);
                if (!is_array($plugins)) {
                    throw new Wpce_Error('the list of active plugins cannot be read');
                }
                $off = array_filter($plugins, fn ($p) => $disabled->decide((string) $p) !== 'unknown');
                $o['option_value'] = serialize(array_values(array_diff($plugins, $off)));
                if ($off) {
                    $this->notes[] = 'plugins switched off: ' . implode(', ', $off);
                }
                return $o;
            }
            $o['option_value'] = $this->scrub->value($value, $name);
            return $o;
        }, "WHERE t.option_name NOT LIKE '\\_transient\\_%' AND t.option_name NOT LIKE '\\_site\\_transient\\_%'");
    }

    /** A table from the rules: "id title note~ !ip" ("~" cleans, "!" empties without a report), "post:column" ties rows to exported posts. */
    private function other(string $name, string $rule): void
    {
        $known = $clean = $silent = [];
        $post = null;
        foreach (explode(' ', $rule) as $word) {
            if ($word[0] === '!') {
                $silent[] = substr($word, 1);
                continue;
            }
            if (str_starts_with($word, 'post:')) {
                $post = $word = substr($word, 5);
            }
            $known[] = rtrim($word, '~');
            if (str_ends_with($word, '~')) {
                $clean[] = rtrim($word, '~');
            }
        }
        $name_column = array_values(array_intersect(['meta_key', 'key', 'name'], $known, array_keys($this->columns[$this->prefix . $name])))[0] ?? null;
        $this->export($name, $known, function (array $r) use ($name, $clean, $post, $name_column): ?array {
            if ($post !== null && !isset($this->posts[(int) $r[$post]])) {
                return null;
            }
            foreach ($clean as $c) {
                if (isset($r[$c])) {
                    // In a table of names and values, the name says what the value is.
                    $key = in_array($c, ['value', 'meta_value'], true) && $name_column ? (string) $r[$name_column] : null;
                    $r[$c] = $this->scrub->value((string) $r[$c], $key ?? $c, "$name.$c" . ($key === null ? '' : " [$key]"));
                }
            }
            return $r;
        }, '', '', $silent);
    }

    private function report(): void
    {
        $log = $this->log;
        foreach ($this->notes as $note) {
            $log("note: $note");
        }
        if ($this->scrub->broken) {
            $log("note: {$this->scrub->broken} values could not be read or cleaned and are now empty");
        }
        $labels = ['tables' => 'tables', 'views' => 'views', 'columns' => 'columns (exported empty)', 'post_types' => 'post types', 'comment_types' => 'comment types',
            'taxonomies' => 'taxonomies', 'postmeta' => 'post meta keys', 'usermeta' => 'user meta keys', 'termmeta' => 'term meta keys',
            'commentmeta' => 'comment meta keys', 'post_statuses' => 'post statuses', 'options' => 'options',
            'options_simple' => 'options with only a switch, a number or a version'];
        foreach ($labels as $kind => $label) {
            if (!empty($this->unknown[$kind])) {
                arsort($this->unknown[$kind]);
                $log("UNKNOWN $label, left out (rows):");
                foreach ($this->unknown[$kind] as $name => $n) {
                    $name = in_array($kind, ['tables', 'views', 'columns'], true) ? Wpce_Text::mask((string) $name, false) : $name;
                    $log("    $name ($n)");
                }
            }
        }
        if ($this->scrub->emptied) {
            arsort($this->scrub->emptied);
            $log('settings in which a value is now empty, as a secret or because it could not be cleaned (values):');
            foreach ($this->scrub->emptied as $name => $n) {
                $log("    $name ($n)");
            }
        }
        if ($this->files) {
            $log('files left out, by ID: their post is not exported or deleted, and nothing that is exported shows them:');
            foreach (array_chunk($this->files, 20) as $ids) {
                $log('    ' . implode(' ', $ids));
            }
        }
        $log('done: ' . count($this->rows) . ' tables, ' . array_sum($this->rows) . ' rows, peak memory ' . round(memory_get_peak_usage(true) / 1048576) . ' MB');
    }
}

final class Wpce_Connection
{
    /** Connects like WordPress does: host, host:port, host:/socket, [ipv6]:port. */
    public static function open(string $host, string $user, string $password, string $name, int $flags = 0): mysqli
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $port = $socket = null;
        if (($at = strpos($host, ':/')) !== false) {
            $socket = substr($host, $at + 1);
            $host = substr($host, 0, $at) ?: 'localhost';
        } elseif (preg_match('/\A\[?([0-9a-f:]*:[0-9a-f:]*:[0-9a-f:]*)\]?(?::(\d+))?\z/i', $host, $m) || preg_match('/\A([^:]*):(\d+)\z/', $host, $m)) {
            $host = str_contains($m[1], ':') ? "[$m[1]]" : $m[1]; // mysqlnd wants an IPv6 address in brackets
            $port = isset($m[2]) ? (int) $m[2] : null;
        }
        $db = mysqli_init();
        $db->real_connect($host, $user, $password, $name, $port, $socket, $flags);
        return $db;
    }

    /** The same for two connections to the same database. The run number in it makes it say nothing to anybody else. */
    public static function identity(mysqli $db, string $run): string
    {
        $row = $db->query('SELECT @@hostname, @@port, @@datadir, @@version, DATABASE()')->fetch_row();
        return hash('sha256', $run . '|' . implode('|', $row));
    }
}

/** Runs inside "wp eval-file - --skip-wordpress". */
function wpce_main(array $payload): void
{
    ini_set('display_errors', 'stderr');
    ini_set('log_errors', '0');
    $log = static function (string $line): void {
        fwrite(STDERR, "wp-clean-export: $line\n");
    };
    ob_start(static fn (string $s): string => ''); // whatever wp-config.php prints must not reach the dump
    try {
        $config = WP_CLI::get_runner()->get_wp_config_code();
        $prefix = (static function () use ($config): string {
            eval($config);
            return (string) ($table_prefix ?? $GLOBALS['table_prefix'] ?? '');
        })();
        if (defined('MULTISITE') && MULTISITE) {
            throw new Wpce_Error('this is a multisite: not supported');
        }
        if ($prefix === '') {
            throw new Wpce_Error('wp-config.php sets no table prefix');
        }
        // From here on a PHP warning stops the export: its text could hold a value, and its cause is not understood.
        set_error_handler(static function (int $level, string $message, string $file, int $line): never {
            throw new Wpce_Error("PHP warning of level $level in line $line");
        });
        $flags = defined('MYSQL_CLIENT_FLAGS') ? (int) MYSQL_CLIENT_FLAGS : 0;
        $db = Wpce_Connection::open(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME, $flags);
        (new Wpce_Exporter($db, $prefix, $payload['rules'], STDOUT, $log, $payload['run']))->run();
    } catch (Throwable $e) {
        // The message can hold a value ("Duplicate entry 'anna@...'"), so only known messages are shown in full.
        $log('FAILED, the dump is not complete: ' . ($e instanceof Wpce_Error ? $e->getMessage() : get_class($e) . ' code ' . $e->getCode()) . ' at line ' . $e->getLine());
        exit(1);
    }
    exit(0);
}

/** The rules that the local command filled in, or null in the file as it is in the package. */
function wpce_payload(): ?array
{
    return json_decode((string) base64_decode('@@WPCE_PAYLOAD@@', true), true);
}

if (($wpce_payload = wpce_payload()) !== null) {
    wpce_main($wpce_payload);
}
