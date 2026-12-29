<?php

namespace App\Services\Ad;

use App\Services\Ad\LdapBerCodec as Ber;
use Closure;
use Throwable;

final class NativeLdapTransport implements LdapTransportInterface
{
    private const PAGE_OID = '1.2.840.113556.1.4.319';

    private const START_TLS_OID = '1.3.6.1.4.1.1466.20037';

    private const TLS = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

    private const USER_ATTRIBUTES = ['sAMAccountName', 'employeeID', 'displayName', 'cn', 'distinguishedName',
        'mail', 'company', 'title', 'manager', 'userAccountControl'];

    public function __construct(
        private readonly ?Closure $streamFactory = null,
        private readonly ?Closure $enableCrypto = null,
        private readonly ?Closure $resolver = null,
    ) {}

    public function snapshot(AdConfigData $config, bool $countsOnly = false): array
    {
        return $this->connection($config, $config->bindDn, $config->bindPassword, function ($stream, int &$id) use ($config, $countsOnly) {
            return [
                'ous' => $this->search($stream, $id, $config->syncBaseDn, '(objectClass=organizationalUnit)',
                    ['distinguishedName', 'objectGUID']),
                'users' => $this->search($stream, $id, $config->syncBaseDn, '(&(objectCategory=person)(objectClass=user))',
                    $countsOnly ? ['distinguishedName', 'employeeID', 'userAccountControl'] : self::USER_ATTRIBUTES),
            ];
        });
    }

    public function findEmployee(AdConfigData $config, string $employeeNo): array
    {
        $filter = '(&(objectCategory=person)(objectClass=user)(employeeID='.Ber::escapeFilter($employeeNo).')'
            .'(!(userAccountControl:1.2.840.113556.1.4.803:=2)))';

        return $this->connection($config, $config->bindDn, $config->bindPassword, function ($stream, int &$id) use ($config, $filter) {
            return $this->search($stream, $id, $config->baseDn, $filter,
                ['distinguishedName', 'userAccountControl', 'employeeID', 'sAMAccountName'], 2);
        });
    }

    public function bindUser(AdConfigData $config, string $dn, #[\SensitiveParameter] string $password): bool
    {
        try {
            return $this->connection($config, $dn, $password);
        } finally {
            $password = '';
        }
    }

    private function socketHost(string $host): string
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $addresses = [$host];
        } elseif ($this->resolver) {
            $addresses = ($this->resolver)($host);
        } else {
            $addresses = @gethostbynamel($host) ?: [];
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
                if (isset($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }
        if (! $addresses) {
            throw new AdDirectoryException;
        }
        foreach ($addresses as $ip) {
            // AD permits private networks, but never a mixed answer containing a blocked target.
            AdConfigData::assertAllowedAddress($ip);
        }

        // Pin the socket to an inspected address. TLS still verifies the configured peer name.
        $ip = $addresses[0];

        return str_contains($ip, ':') ? '['.$ip.']' : $ip;
    }

    private function connection(AdConfigData $config, string $dn, #[\SensitiveParameter] string $password, ?Closure $query = null): mixed
    {
        $temp = $stream = null;
        $id = 0;
        $bound = false;
        try {
            if (blank($dn) || $password === '') {
                return false;
            }
            $ca = $config->caFile;
            if ($config->caCertPem !== null) {
                $temp = @tempnam(sys_get_temp_dir(), 'mes-ad-');
                if (! $temp || ! @chmod($temp, 0600) || @file_put_contents($temp, $config->caCertPem) !== strlen($config->caCertPem)) {
                    throw new AdDirectoryException;
                }
                $ca = $temp;
            }
            $context = stream_context_create(['ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $config->tlsServerName,
                'allow_self_signed' => false,
                'cafile' => $ca,
                'crypto_method' => self::TLS,
            ]]);
            $address = 'tcp://'.$this->socketHost($config->host).':'.$config->port;
            $stream = $this->streamFactory
                ? ($this->streamFactory)($address, $context, 5)
                : @stream_socket_client($address, $errno, $error, 5, STREAM_CLIENT_CONNECT, $context);
            if (! is_resource($stream) || ! stream_set_timeout($stream, 15)) {
                throw new AdDirectoryException;
            }
            // LDAPS begins with a TLS handshake on the raw socket. StartTLS first negotiates the extension.
            if ($config->useStarttls) {
                $this->send($stream, ++$id, Ber::tlv(0x77, Ber::tlv(0x80, self::START_TLS_OID)));
                if ($this->result($this->response($stream, $id)->nested(0x78)) !== 0) {
                    throw new AdDirectoryException;
                }
            }
            $secure = $this->enableCrypto
                ? ($this->enableCrypto)($stream, true, self::TLS)
                : @stream_socket_enable_crypto($stream, true, self::TLS);
            if ($secure !== true) {
                throw new AdDirectoryException;
            }
            $this->send($stream, ++$id, Ber::tlv(0x60, Ber::integer(3).Ber::octet($dn).Ber::tlv(0x80, $password)));
            $password = '';
            $code = $this->result($this->response($stream, $id)->nested(0x61));
            if ($query === null && $code === 49) {
                return false;
            }
            if ($code !== 0) {
                throw new AdDirectoryException;
            }

            $bound = true;

            return $query === null ? true : $query($stream, $id);
        } catch (Throwable) {
            throw new AdDirectoryException;
        } finally {
            $password = '';
            if (is_resource($stream)) {
                try {
                    if ($bound) {
                        $this->send($stream, ++$id, Ber::tlv(0x42, ''));
                    }
                } catch (Throwable) {
                    // The peer may have already closed the connection.
                }
                @fclose($stream);
            }
            if ($temp) {
                @unlink($temp);
            }
        }
    }

    private function search($stream, int &$id, string $base, string $filter, array $attributes, int $limit = 0): array
    {
        $request = Ber::tlv(0x63, Ber::octet($base).Ber::enumerated(2).Ber::enumerated(0)
            .Ber::integer($limit).Ber::integer(0).Ber::boolean(false).Ber::filter($filter)
            .Ber::sequence(...array_map(Ber::octet(...), $attributes)));
        $entries = [];
        $cookie = '';
        $pages = 0;
        do {
            if (++$pages > 10000) {
                throw new AdDirectoryException;
            }
            $controls = $limit ? '' : Ber::tlv(0xA0, Ber::sequence(Ber::octet(self::PAGE_OID), Ber::boolean(true),
                Ber::octet(Ber::sequence(Ber::integer(500), Ber::octet($cookie)))));
            $this->send($stream, ++$id, $request.$controls);
            $references = 0;
            while (true) {
                $response = $this->response($stream, $id);
                if ($response->tag() === 0x73) {
                    if (++$references > 1000) {
                        throw new AdDirectoryException;
                    }

                    continue;
                }
                if ($response->tag() === 0x64) {
                    $entries[] = $this->entry($response->nested(0x64), $attributes);
                    if ($limit && count($entries) > $limit) {
                        throw new AdDirectoryException;
                    }

                    continue;
                }
                $code = $this->result($response->nested(0x65));
                if ($code === 4 && $limit > 0 && count($entries) === $limit) {
                    return $entries;
                }
                if ($code !== 0) {
                    throw new AdDirectoryException;
                }
                $cookie = $limit ? '' : $this->pageCookie($response);
                break;
            }
        } while ($cookie !== '');

        return $entries;
    }

    private function entry(Ber $entry, array $attributes): array
    {
        $dn = $entry->read(0x04);
        $list = $entry->nested();
        $values = [];
        $names = array_combine(array_map('strtolower', $attributes), $attributes);
        while (! $list->done()) {
            $attribute = $list->nested();
            $name = $names[strtolower($attribute->read(0x04))] ?? null;
            $set = $attribute->nested(0x31);
            if ($name !== null && ! $set->done()) {
                $values[$name] = $set->read(0x04);
                if (! $set->done()) {
                    throw new AdDirectoryException;
                }
            }
        }
        if (isset($names['distinguishedname'])) {
            $values['distinguishedName'] ??= $dn;
        }

        return $values;
    }

    private function pageCookie(Ber $response): string
    {
        $controls = $response->nested(0xA0);
        while (! $controls->done()) {
            $control = $controls->nested();
            if ($control->read(0x04) !== self::PAGE_OID) {
                continue;
            }
            if ($control->tag() === 0x01) {
                $control->read(0x01);
            }
            $page = (new Ber($control->read(0x04)))->nested();
            $page->number();

            return $page->read(0x04);
        }

        // A missing critical control cannot establish that this snapshot is complete.
        throw new AdDirectoryException;
    }

    private function result(Ber $response): int
    {
        $code = $response->number(0x0A);
        $response->read(0x04);
        $response->read(0x04);

        return $code;
    }

    private function send($stream, int $id, #[\SensitiveParameter] string $operation): void
    {
        $packet = Ber::sequence(Ber::integer($id), $operation);
        for ($offset = 0; $offset < strlen($packet); $offset += $written) {
            $written = @fwrite($stream, substr($packet, $offset));
            if (! $written) {
                throw new AdDirectoryException;
            }
        }
    }

    private function response($stream, int $id): Ber
    {
        $read = static function (int $count) use ($stream): string {
            $buffer = '';
            while (strlen($buffer) < $count) {
                $chunk = @fread($stream, $count - strlen($buffer));
                if ($chunk === false || $chunk === '') {
                    throw new AdDirectoryException;
                }
                $buffer .= $chunk;
            }

            return $buffer;
        };
        if ($read(1) !== "\x30" || ($length = Ber::decodeLength($read)) > 16777216) {
            throw new AdDirectoryException;
        }
        $message = new Ber($read($length));
        if ($message->number() !== $id) {
            throw new AdDirectoryException;
        }

        return $message;
    }
}
