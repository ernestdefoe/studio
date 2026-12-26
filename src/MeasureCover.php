<?php

/*
 * This file is part of ernestdefoe/studio.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ErnestDefoe\Studio;

use Flarum\Queue\AbstractJob;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Database\ConnectionInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Measures a cover hosted on another site, on the queue.
 *
 * Reads the first 128 KB at most (a picture's size is in its header), with a
 * short timeout, no redirects, and only from a public address: the address
 * came from a member's post, so it must not be able to reach this server's
 * own network. The host is resolved once and the request pinned to the
 * address that passed the check, so it cannot be re-pointed in between.
 *
 * A failure leaves the ratio at 0 (the gallery's 4:3 box) and is not
 * retried: the job is queued only when a cover is first worked out.
 */
final class MeasureCover extends AbstractJob
{
    private const BYTES = 131072;

    public function __construct(public int $discussionId, public string $url)
    {
    }

    public function handle(ConnectionInterface $db): void
    {
        $size = $this->fetch();

        if (! $size) {
            return;
        }

        $ratio = Covers::ratio($size[0], $size[1]);

        // Only if the cover is still this picture.
        $db->table('discussions')
            ->where('id', $this->discussionId)
            ->where('studio_cover', $this->url)
            ->update(['studio_ratio' => $ratio]);
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private function fetch(): ?array
    {
        $parts = parse_url($this->url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? '';

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $ip = self::publicAddress($host);

        if (! $ip || ! in_array($port, [80, 443, 8080, 8443], true) || ! function_exists('curl_init')) {
            return null;
        }

        $status = 0;
        $data = '';

        try {
            // cURL by name: Guzzle's own choice can be PHP's streams, which look
            // the host up again instead of using the address that was checked.
            (new Client(['handler' => new CurlHandler()]))->get($this->url, [
                'allow_redirects' => false,
                'connect_timeout' => 3,
                'timeout' => 5,
                'http_errors' => false,
                // A proxy would look the host up again.
                'proxy' => '',
                'on_headers' => function (ResponseInterface $response) use (&$status) {
                    $status = $response->getStatusCode();
                },
                // Taking less than it was given makes cURL hang up.
                'sink' => FnStream::decorate(Utils::streamFor(''), ['write' => function (string $part) use (&$data): int {
                    $part = substr($part, 0, self::BYTES - strlen($data));
                    $data .= $part;

                    return strlen($part);
                }]),
                'headers' => ['Range' => 'bytes=0-'.(self::BYTES - 1), 'Accept' => 'image/*'],
                'curl' => [CURLOPT_RESOLVE => [$host.':'.$port.':'.(str_contains($ip, ':') ? '['.$ip.']' : $ip)]],
            ]);
        } catch (GuzzleException) {
            // Also when it hung up at the limit: then the size is in what has come.
            if ($data === '') {
                return null;
            }
        }

        if (! in_array($status, [200, 206], true) || $data === '') {
            return null;
        }

        $size = @getimagesizefromstring($data);

        return $size && $size[0] > 0 && $size[1] > 0 ? [(int) $size[0], (int) $size[1]] : null;
    }

    /**
     * The host's address, if every address it has is a public one.
     *
     * 🚨 Global addresses only (PHP's FILTER_FLAG_GLOBAL_RANGE also refuses
     * CGNAT 100.64/10 and the documentation and benchmark ranges, which the
     * private/reserved flags let through), never NAT64 (64:ff9b::/96 and
     * 64:ff9b:1::/48 reach IPv4 addresses, 127.0.0.1 included), and never a
     * numeric host in a non-canonical form (0177.0.0.1, 0x7f.1, 2130706433), nor
     * one with a dot at the end, which cURL takes for another host than the one
     * the address was given for.
     */
    public static function publicAddress(string $host): ?string
    {
        $host = trim($host, '[]');

        if (! filter_var($host, FILTER_VALIDATE_IP) && preg_match('/^(0x[0-9a-f]+|\d+)(\.(0x[0-9a-f]+|\d+)){0,3}$/i', $host)) {
            return null;
        }

        if (str_ends_with($host, '.')) {
            return null;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $addresses = [$host];
        } else {
            $v4 = @gethostbynamel($host) ?: [];
            $v6 = array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');
            $addresses = array_merge($v4, $v6);
        }

        if (! $addresses) {
            return null;
        }

        foreach ($addresses as $address) {
            if (! self::isPublic($address)) {
                return null;
            }
        }

        return $addresses[0];
    }

    private static function isPublic(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        $bytes = (string) inet_pton($ip);

        if (strlen($bytes) === 4) {
            // Multicast and above; Azure's internal service has a public-looking address.
            return ord($bytes[0]) < 224 && $ip !== '168.63.129.16';
        }

        // Of IPv6, the public space only (2000::/3), without the parts that
        // carry an IPv4 address inside (Teredo, 6to4) and the one for examples.
        return (ord($bytes[0]) & 0xE0) === 0x20
            && ! str_starts_with($bytes, "\x20\x01\x00\x00")
            && ! str_starts_with($bytes, "\x20\x02")
            && ! (str_starts_with($bytes, "\x3F\xFF") && ord($bytes[2]) < 0x10);
    }
}
