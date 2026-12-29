<?php

namespace App\Services\Ad;

use InvalidArgumentException;

/** LDAP uses definite lengths and primitive octet strings. All offsets are byte offsets. */
final class LdapBerCodec
{
    private int $offset = 0;

    public function __construct(private readonly string $bytes) {}

    public static function tlv(int $tag, string $value): string
    {
        $size = strlen($value);
        $length = chr($size);
        if ($size >= 128) {
            $bytes = ltrim(pack('N', $size), "\0");
            $length = chr(0x80 | strlen($bytes)).$bytes;
        }

        return chr($tag).$length.$value;
    }

    public static function sequence(string ...$items): string
    {
        return self::tlv(0x30, implode('', $items));
    }

    public static function set(string ...$items): string
    {
        return self::tlv(0x31, implode('', $items));
    }

    public static function octet(string $value): string
    {
        return self::tlv(0x04, $value);
    }

    public static function boolean(bool $value): string
    {
        return self::tlv(0x01, $value ? "\xff" : "\0");
    }

    public static function integer(int $value, int $tag = 0x02): string
    {
        $bytes = '';
        do {
            $byte = $value & 0xFF;
            $bytes = chr($byte).$bytes;
            $value >>= 8;
        } while (! (($value === 0 && $byte < 128) || ($value === -1 && $byte >= 128)));

        return self::tlv($tag, $bytes);
    }

    public static function enumerated(int $value): string
    {
        return self::integer($value, 0x0A);
    }

    public static function decodeLength(callable $read): int
    {
        $length = ord($read(1));
        if ($length < 128) {
            return $length;
        }
        $count = $length & 0x7F;
        if ($count < 1 || $count > 4) {
            throw new InvalidArgumentException('目录消息长度无效。');
        }

        return unpack('N', str_pad($read($count), 4, "\0", STR_PAD_LEFT))[1];
    }

    public function done(): bool
    {
        return $this->offset === strlen($this->bytes);
    }

    public function tag(): int
    {
        if ($this->done()) {
            throw new InvalidArgumentException('目录消息不完整。');
        }

        return ord($this->bytes[$this->offset]);
    }

    public function read(int $tag): string
    {
        if ($this->tag() !== $tag) {
            throw new InvalidArgumentException('目录消息类型无效。');
        }
        $this->offset++;

        return $this->take(self::decodeLength($this->take(...)));
    }

    public function nested(int $tag = 0x30): self
    {
        return new self($this->read($tag));
    }

    public function number(int $tag = 0x02): int
    {
        $bytes = $this->read($tag);
        if ($bytes === '' || strlen($bytes) > PHP_INT_SIZE) {
            throw new InvalidArgumentException('目录数值无效。');
        }
        $value = ord($bytes[0]) >= 128 ? -1 : 0;
        for ($i = 0; $i < strlen($bytes); $i++) {
            $value = ($value << 8) | ord($bytes[$i]);
        }

        return $value;
    }

    private function take(int $count): string
    {
        if ($count < 0 || $count > strlen($this->bytes) - $this->offset) {
            throw new InvalidArgumentException('目录消息不完整。');
        }
        $result = substr($this->bytes, $this->offset, $count);
        $this->offset += $count;

        return $result;
    }

    public static function escapeFilter(string $value): string
    {
        return strtr($value, ["\0" => '\00', '(' => '\28', ')' => '\29', '*' => '\2a', '\\' => '\5c']);
    }

    public static function filter(string $filter): string
    {
        $offset = 0;
        $result = self::parseFilter($filter, $offset, 0);
        if ($offset !== strlen($filter)) {
            throw new InvalidArgumentException('目录筛选条件无效。');
        }

        return $result;
    }

    private static function parseFilter(string $filter, int &$offset, int $depth): string
    {
        $error = new InvalidArgumentException('目录筛选条件无效。');
        if ($depth > 32 || ($filter[$offset++] ?? '') !== '(') {
            throw $error;
        }
        $op = $filter[$offset] ?? '';
        $tags = ['&' => 0xA0, '|' => 0xA1, '!' => 0xA2];
        if (isset($tags[$op])) {
            $offset++;
            $children = self::parseFilter($filter, $offset, $depth + 1);
            while ($op !== '!' && ($filter[$offset] ?? '') === '(') {
                $children .= self::parseFilter($filter, $offset, $depth + 1);
            }
            if (($filter[$offset++] ?? '') !== ')') {
                throw $error;
            }

            return self::tlv($tags[$op], $children);
        }
        $end = strpos($filter, ')', $offset);
        if ($end === false || ! preg_match('/\A([a-zA-Z][a-zA-Z0-9-]*)(?::([0-9]+(?:\.[0-9]+)+):)?=([^\x00(]*)\z/',
            substr($filter, $offset, $end - $offset), $parts)) {
            throw $error;
        }
        $offset = $end + 1;
        [, $name, $oid, $raw] = $parts;
        if ($raw === '*' && $oid === '') {
            return self::tlv(0x87, $name);
        }
        if (str_contains($raw, '*') || preg_match('/\\\\(?![0-9a-f]{2})/i', $raw)) {
            throw $error;
        }
        $value = preg_replace_callback('/\\\\([0-9a-f]{2})/i', fn ($match) => hex2bin($match[1]), $raw);

        return $oid === ''
            ? self::tlv(0xA3, self::octet($name).self::octet($value))
            : self::tlv(0xA9, self::tlv(0x81, $oid).self::tlv(0x82, $name).self::tlv(0x83, $value));
    }

    public static function dnValues(string $dn, string $attribute): array
    {
        $values = [];
        // Consume escapes before looking for RDN separators, including escaped backslashes.
        foreach (preg_split('/\\\\.(*SKIP)(*F)|[,+]/s', $dn) as $rdn) {
            $parts = explode('=', $rdn, 2);
            if (isset($parts[1]) && strcasecmp(trim($parts[0]), $attribute) === 0) {
                $values[] = preg_replace_callback('/\\\\([a-f0-9]{2}|.)/is',
                    fn ($m) => strlen($m[1]) === 2 ? hex2bin($m[1]) : $m[1], $parts[1]);
            }
        }

        return $values;
    }

    public static function ouPath(string $dn): string
    {
        return implode('/', array_map(fn ($ou) => strtr($ou, ['%' => '%25', '/' => '%2F']),
            array_reverse(self::dnValues($dn, 'OU'))));
    }

    public static function department(string $path, string $prefix): string
    {
        $prefix = trim($prefix, '/ ');
        if (in_array(strtolower($prefix), ['true', '1', 'yes'], true)) {
            $path = explode('/', $path, 2)[1] ?? '';
        } elseif ($prefix !== '' && ! in_array(strtolower($prefix), ['false', '0', 'no'], true)
            && ($path === $prefix || str_starts_with($path, $prefix.'/'))) {
            $path = substr($path, strlen($prefix) + 1);
        }

        return $path === '' ? '未分配部门' : $path;
    }

    public static function guid(string $value): string
    {
        if (strlen($value) === 16) {
            $data = unpack('Vfirst/vsecond/vthird/H4fourth/H12last', $value);

            return vsprintf('%08x-%04x-%04x-%s-%s', array_values($data));
        }
        if (str_starts_with($value, '{') && str_ends_with($value, '}')) {
            $value = substr($value, 1, -1);
        }
        if (! preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $value)) {
            throw new InvalidArgumentException('目录组织标识无效。');
        }

        return strtolower($value);
    }
}
