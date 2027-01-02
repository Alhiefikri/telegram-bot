<?php

namespace App\Services\Credentials;

use InvalidArgumentException;

final readonly class LinkPackagePayload
{
    public const MAX_PASTE_BYTES = 16384;

    public const MAX_NOTE_LENGTH = 500;

    public const MAX_COOKIES_LENGTH = 12288;

    /** @var list<string> */
    public const DEFAULT_ORIGINS = [
        'https://www.netflix.com',
        'https://netflix.com',
    ];

    private const DEVICES = [
        'mobile' => [
            'mobile',
            'hp',
            'tablet',
            'mobile (hp/tablet)',
            'mobile (hp)',
            'hp (mobile)',
            'hp/tablet',
            'mobile/hp',
            'mobile/tablet',
            'buka di hp',
            'buka di hp (mobile)',
        ],
        'desktop' => [
            'desktop',
            'pc',
            'laptop',
            'desktop (pc/laptop)',
            'desktop (pc)',
            'pc (desktop)',
            'pc/laptop',
            'desktop/pc',
            'desktop/laptop',
            'buka di pc',
            'buka di pc (desktop)',
            'buka di pc/laptop',
        ],
        'tv' => [
            'smart tv',
            'tv',
            'pairing tv',
            'tv pairing',
            'smart tv (pairing)',
            'tv (pairing)',
            'pairing smart tv',
            'aktivasi smart tv',
        ],
    ];

    private const PAIRING_LABELS = [
        'pairing tv',
        'tv pairing',
        'smart tv (pairing)',
        'tv (pairing)',
        'pairing smart tv',
        'aktivasi smart tv',
    ];

    private const REDIRECT_HOSTS = ['bit.ly', 't.co', 'tinyurl.com', 'goo.gl', 'cutt.ly', 'is.gd', 'rebrand.ly', 'lnkd.in', 'buff.ly', 'ow.ly', 'shorturl.at', 't.ly'];

    private function __construct(
        public array $links,
        public ?string $note,
        public bool $tvPairing,
        public ?string $cookies = null,
    ) {}

    /** @return list<string> */
    public static function approvedOrigins(?string $input): array
    {
        $origins = [];
        foreach (preg_split('/\R/u', $input ?? '') ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $origin = self::origin($line);
            $parts = parse_url($line);
            if ($origin === null || ! in_array($parts['path'] ?? '', ['', '/'], true)
                || isset($parts['query']) || isset($parts['fragment'])) {
                throw new InvalidArgumentException('Gunakan origin HTTPS resmi penerbit, tanpa path, query atau fragmen.');
            }
            $origins[] = $origin;
        }

        return array_values(array_unique($origins));
    }

    /** @param list<string> $origins */
    public static function parse(string $paste, ?string $note, array $origins): self
    {
        if (strlen($paste) > self::MAX_PASTE_BYTES || ! mb_check_encoding($paste, 'UTF-8')) {
            throw new InvalidArgumentException('Blok Paket Link tidak valid atau melebihi 16 KiB.');
        }
        if (str_starts_with($paste, "\xEF\xBB\xBF")) {
            $paste = substr($paste, 3);
        }
        if (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]|\p{Cf}/u', $paste)) {
            throw new InvalidArgumentException('Blok Paket Link tidak valid atau melebihi 16 KiB.');
        }
        $urls = [];
        $tvPairing = false;
        $cookies = [];
        $lastCookieKey = null;
        $lastCookieSourceLine = null;
        $lines = array_filter(
            array_map(fn (string $line): string => trim($line, " \t"), preg_split('/\r\n|\r|\n/', $paste)),
            fn (string $line): bool => $line !== '',
        );
        $lineNumbers = array_keys($lines);
        $continuation = null;
        foreach ($lineNumbers as $position => $index) {
            if ($index === $continuation) {
                continue;
            }
            $location = 'Baris '.($index + 1).': ';
            $line = $lines[$index];
            $cookie = self::parseNetscapeCookieLine($line);
            if ($cookie !== null) {
                if (self::cookieDomainMatchesOrigins($cookie['domain'], $origins)) {
                    $cookies[] = $cookie['row'];
                    $lastCookieKey = array_key_last($cookies);
                    $lastCookieSourceLine = $index;
                } else {
                    $lastCookieKey = null;
                    $lastCookieSourceLine = null;
                }

                continue;
            }
            if ($lastCookieKey !== null
                && $lastCookieSourceLine === $index - 1
                && preg_match('/^[A-Za-z0-9%._~+\/=-]+$/', $line)
                && ! preg_match('/^[=\-*_~#]{3,}$/', $line)) {
                $cookies[$lastCookieKey] .= $line;
                $lastCookieSourceLine = $index;

                continue;
            }
            $lastCookieKey = null;
            $lastCookieSourceLine = null;

            [$rawLabel, $value] = self::splitLabelAndValue($line);
            $label = self::normalizeLabel($rawLabel);
            $device = self::device($label);
            if ($device === null) {
                if (preg_match('~://|\b(?:https?|ftp):~i', $line) || self::isAmbiguousDeviceLabel($label)) {
                    throw new InvalidArgumentException($location.'Label/perangkat ambigu atau tidak dikenali untuk tautan ini.');
                }

                continue;
            }
            $url = trim($value, " \t");
            $nextIndex = $lineNumbers[$position + 1] ?? null;
            $continuationUsed = false;
            if ($url === '' && $nextIndex !== null && preg_match('~^[a-z][a-z0-9+.-]*://~i', $lines[$nextIndex])) {
                $url = $lines[$nextIndex];
                $location = 'Baris '.($nextIndex + 1).': ';
                $continuationUsed = true;
            }
            $hasUrl = $url !== '' && preg_match('~://|\b(?:https?|ftp):~i', $url);
            $pairingLabel = in_array($label, self::PAIRING_LABELS, true);
            if (isset($urls[$device])) {
                if (! $hasUrl) {
                    continue;
                }
                if ($url === $urls[$device]) {
                    if ($continuationUsed) {
                        $continuation = $nextIndex;
                    }
                    $tvPairing = $tvPairing || $pairingLabel;

                    continue;
                }

                throw new InvalidArgumentException($location.'Perangkat sudah dipakai pada unit ini.');
            }
            if ($url !== '' && ! $hasUrl && preg_match('/[ \t]/', $url)) {
                continue;
            }
            if ($device === 'tv' && $tvPairing) {
                if (! $hasUrl) {
                    continue;
                }

                throw new InvalidArgumentException($location.'Perangkat sudah dipakai pada unit ini.');
            }
            if ($continuationUsed) {
                $continuation = $nextIndex;
            }
            if ($pairingLabel && $url === '') {
                $tvPairing = true;

                continue;
            }
            if ($url === '') {
                throw new InvalidArgumentException($location.'Isi URL perangkat di baris ini atau tepat di bawah label.');
            }
            if (! in_array(self::origin($url), $origins, true)) {
                throw new InvalidArgumentException($location.'Gunakan satu URL HTTPS utuh dari origin yang disetujui.');
            }
            if (self::unsafeTarget($url)) {
                throw new InvalidArgumentException($location.'Tautan pengalihan atau parameter sesi tidak didukung.');
            }
            $urls[$device] = $url;
            $tvPairing = $tvPairing || $pairingLabel;
        }

        $cookieText = $cookies === [] ? null : implode("\n", array_values(array_unique($cookies)));

        return self::fromArray([
            'links' => $urls,
            'note' => $note,
            'tv_pairing' => $tvPairing,
            ...($cookieText !== null ? ['cookies' => $cookieText] : []),
        ]);
    }

    public static function fromArray(array $payload): self
    {
        $urls = $payload['links'] ?? null;
        if (! is_array($urls) || $urls === [] || array_diff_key($urls, self::DEVICES) !== []) {
            throw new InvalidArgumentException('Isi minimal satu link dengan label HP, PC atau TV.');
        }
        foreach ($urls as $url) {
            if (! is_string($url) || self::origin($url) === null || self::unsafeTarget($url)) {
                throw new InvalidArgumentException('URL Paket Link tidak valid.');
            }
        }
        $note = $payload['note'] ?? null;
        if ($note !== null && (! is_string($note) || ! mb_check_encoding($note, 'UTF-8')
            || mb_strlen($note) > self::MAX_NOTE_LENGTH || self::containsCredentials($note)
            || preg_match('~[^\p{L}\p{M}\p{N} \t\r\n.,:;!?()/\'"-]|\b[\w-]+\.[a-zA-Z]{2,}\b|\b[\w-]{20,}\b|\b\d{6,}\b|\b[A-Z0-9]{3,}(?:[- ][A-Z0-9]{3,}){2,}\b|://|//~u', $note)
            || preg_match('/\b(?:token|secret|username|pin|kode aktivasi|kode akses)\b|\b(?:email|kode|key)\s*:/i', $note))) {
            throw new InvalidArgumentException('Catatan: gunakan maksimal 500 karakter panduan teks tanpa URL, akun, kode atau data sesi.');
        }
        $note = $note === null ? null : trim($note);
        $cookies = $payload['cookies'] ?? null;
        if ($cookies !== null) {
            if (! is_string($cookies) || ! mb_check_encoding($cookies, 'UTF-8')
                || strlen($cookies) > self::MAX_COOKIES_LENGTH
                || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]|\p{Cf}/u', $cookies)) {
                throw new InvalidArgumentException('Format Cookie Netscape tidak valid.');
            }
            $normalizedCookies = [];
            foreach (preg_split('/\r\n|\r|\n/', $cookies) as $cookieLine) {
                $cookieLine = trim($cookieLine, " \t");
                if ($cookieLine === '') {
                    continue;
                }
                $parsedCookie = self::parseNetscapeCookieLine($cookieLine);
                if ($parsedCookie === null) {
                    throw new InvalidArgumentException('Format Cookie Netscape tidak valid.');
                }
                $normalizedCookies[] = $parsedCookie['row'];
            }
            $cookies = $normalizedCookies === [] ? null : implode("\n", array_values(array_unique($normalizedCookies)));
        }

        return new self(
            array_replace(array_intersect_key(self::DEVICES, $urls), $urls),
            $note === '' ? null : $note,
            ($payload['tv_pairing'] ?? false) === true,
            $cookies,
        );
    }

    public function toArray(): array
    {
        return [
            'links' => $this->links,
            'note' => $this->note,
            ...($this->tvPairing ? ['tv_pairing' => true] : []),
            ...($this->cookies !== null ? ['cookies' => $this->cookies] : []),
        ];
    }

    public function devices(): array
    {
        $devices = array_keys($this->links);
        if ($this->tvPairing && ! isset($this->links['tv'])) {
            $devices[] = 'tv';
        }

        return $devices;
    }

    public static function label(string $device): string
    {
        return match ($device) {
            'mobile' => 'HP',
            'desktop' => 'PC / Laptop',
            'tv' => 'TV',
        };
    }

    private static function device(string $label): ?string
    {
        foreach (self::DEVICES as $device => $aliases) {
            if (in_array($label, $aliases, true)) {
                return $device;
            }
        }

        return null;
    }

    /** @return ?array{domain: string, row: string} */
    private static function parseNetscapeCookieLine(string $line): ?array
    {
        if (! preg_match('/^(\.?[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+)[ \t]+(TRUE|FALSE)[ \t]+(\/[^\s]*)[ \t]+(TRUE|FALSE)[ \t]+(\d+)[ \t]+([A-Za-z0-9_.-]+)[ \t]+([^\s]+)$/i', $line, $match)) {
            return null;
        }
        $domain = strtolower($match[1]);
        $row = implode("\t", [
            $domain,
            strtoupper($match[2]),
            $match[3],
            strtoupper($match[4]),
            $match[5],
            $match[6],
            $match[7],
        ]);

        return ['domain' => $domain, 'row' => $row];
    }

    /** @param list<string> $origins */
    private static function cookieDomainMatchesOrigins(string $cookieDomain, array $origins): bool
    {
        $domain = ltrim(strtolower($cookieDomain), '.');
        foreach ($origins as $origin) {
            $host = strtolower((string) parse_url($origin, PHP_URL_HOST));
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{0: string, 1: string} */
    private static function splitLabelAndValue(string $line): array
    {
        if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $line)) {
            return ['', $line];
        }
        if (preg_match('~^(.*?)[ \t]*:[ \t]*([a-z][a-z0-9+.-]*://.*)$~i', $line, $match)) {
            return [$match[1], $match[2]];
        }
        if (preg_match('~^(.*?)[ \t]*(?:[\-–—|][ \t]*|[ \t]+)([a-z][a-z0-9+.-]*://.*)$~i', $line, $match)) {
            return [$match[1], $match[2]];
        }

        return array_pad(explode(':', $line, 2), 2, '');
    }

    private static function isAmbiguousDeviceLabel(string $label): bool
    {
        $parts = array_values(array_filter(
            preg_split('~[/|,&;+()]~', $label) ?: [],
            fn (string $part): bool => trim($part) !== '',
        ));
        if (count($parts) < 2) {
            return false;
        }
        $matched = [];
        foreach ($parts as $part) {
            $candidate = self::device(self::normalizeLabel($part));
            if ($candidate !== null) {
                $matched[$candidate] = true;
            }
        }

        return count($matched) > 1;
    }

    private static function normalizeLabel(string $label): string
    {
        $label = trim($label);
        $label = preg_replace('/^(?:[\p{So}\p{Sk}\x{FE0F}•▪▸►➤✓✔*\-]+[ \t]*|\d+[.)][ \t]*)+/u', '', $label) ?? $label;
        $label = preg_replace('/[ \t]+/', ' ', trim($label)) ?? $label;
        $label = preg_replace('/[ \t]*\/[ \t]*/', '/', $label) ?? $label;

        return strtolower($label);
    }

    private static function origin(string $url): ?string
    {
        if (strlen($url) > 2048 || preg_match('~[^\x21-\x7e]|[<>"`\\\\]|%(?![0-9a-f]{2})~i', $url)
            || ! preg_match('~^https://([a-z0-9.-]+)(?::443)?(?=[/?#]|$)~i', $url, $match)
            || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $host = strtolower($match[1]);
        if (! preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $host)
            || preg_match('/(?:^|\.)xn--/', $host)) {
            return null;
        }
        foreach (self::REDIRECT_HOSTS as $redirector) {
            if ($host === $redirector || str_ends_with($host, '.'.$redirector)) {
                return null;
            }
        }

        return 'https://'.$host;
    }

    private static function containsCredentials(string $text): bool
    {
        return (bool) preg_match('~\b(?:cookies?|session(?:id|[_ -]?token)?|phpsessid|jsessionid|set-cookie|bearer|authorization|password|passwd|kata sandi|sandi|credentials?|auth[_ -]?token|access[_ -]?token|refresh[_ -]?token|login|signin|sign-in|jwt|otp|mfa)\b|\b(?:sid|sessid|session_id|nftoken)=|\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.|[\w.+-]+@[\w.-]+\.[a-z]{2,}~i', $text);
    }

    private static function unsafeTarget(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return true;
        }
        $path = rawurldecode(rawurldecode($parts['path'] ?? ''));
        $query = $parts['query'] ?? '';
        $fragment = $parts['fragment'] ?? '';
        $decodedQuery = rawurldecode(rawurldecode($query));
        $decodedFragment = rawurldecode(rawurldecode($fragment));

        foreach ([$path, $decodedQuery, $decodedFragment] as $segment) {
            if (preg_match('~[\x00-\x1f\x7f\\\\]|://~', $segment)) {
                return true;
            }
        }
        if (preg_match('~(?:^|/)(?:redirect|login|signin|sign-in)(?:/|$)~i', $path)) {
            return true;
        }

        foreach ([$query, $fragment] as $paramString) {
            if ($paramString === '') {
                continue;
            }
            foreach (preg_split('/[&;]/', $paramString) ?: [] as $pair) {
                if ($pair === '') {
                    continue;
                }
                [$rawKey, $rawVal] = array_pad(explode('=', $pair, 2), 2, '');
                $key = rawurldecode(rawurldecode($rawKey));
                $val = rawurldecode(rawurldecode($rawVal));
                if (preg_match('/^(?:redirect(?:_?uri|_?url|_?to)?|return(?:_?url|_?to)?|next|destination|target|url|continue|callback|sid|sessid|session(?:id|[_ -]?id|[_ -]?token)?|phpsessid|jsessionid|set-cookie|cookies?|bearer|authorization|password|passwd|auth[_ -]?token|access[_ -]?token|refresh[_ -]?token|jwt|otp|mfa)$/i', $key)) {
                    return true;
                }
                if (preg_match('~\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.|[\w.+-]+@[\w.-]+\.[a-z]{2,}~i', $val)) {
                    return true;
                }
            }
        }

        return false;
    }
}
