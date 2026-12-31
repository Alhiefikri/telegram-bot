<?php

namespace App\Services\Credentials;

use InvalidArgumentException;

final readonly class LinkPackagePayload
{
    public const MAX_PASTE_BYTES = 16384;

    public const MAX_NOTE_LENGTH = 500;

    private const DEVICES = [
        'mobile' => ['Mobile', 'HP', 'Tablet'],
        'desktop' => ['Desktop', 'PC', 'Laptop'],
        'tv' => ['Smart TV', 'TV', 'Pairing TV'],
    ];

    private const REDIRECT_HOSTS = ['bit.ly', 't.co', 'tinyurl.com', 'goo.gl', 'cutt.ly', 'is.gd', 'rebrand.ly', 'lnkd.in', 'buff.ly', 'ow.ly', 'shorturl.at', 't.ly'];

    private function __construct(public array $links, public ?string $note, public bool $tvPairing) {}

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
        if (strlen($paste) > self::MAX_PASTE_BYTES || ! mb_check_encoding($paste, 'UTF-8')
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]|\p{Cf}/u', $paste)) {
            throw new InvalidArgumentException('Blok Paket Link tidak valid atau melebihi 16 KiB.');
        }
        $urls = [];
        $tvPairing = false;
        foreach (preg_split('/\r\n|\r|\n/', $paste) as $index => $line) {
            $location = 'Baris '.($index + 1).': ';
            $line = trim($line, " \t");
            if ($line === '') {
                continue;
            }
            [$label, $value] = array_pad(explode(':', $line, 2), 2, '');
            $device = self::device(trim($label));
            if ($device === null) {
                $labelParts = preg_split('~[/|,&;+]~', $label);
                $ambiguousDevice = count($labelParts) > 1
                    && array_filter($labelParts, fn (string $part): bool => self::device(trim($part)) !== null) !== [];
                if (preg_match('~://|\b(?:https?|ftp)\b|\b[\w-]+\.[a-z]{2,}\b|[<>]|(?:token|secret|email|user(?:name)?|key)\s*[:=]~i', $line)
                    || $ambiguousDevice || self::containsCredentials($line)) {
                    throw new InvalidArgumentException($location.'Label/perangkat ambigu atau berisi data sesi/akun.');
                }

                continue;
            }
            if (isset($urls[$device])) {
                throw new InvalidArgumentException($location.'Perangkat sudah dipakai pada unit ini.');
            }
            $url = trim($value, " \t");
            if (! in_array(self::origin($url), $origins, true)) {
                throw new InvalidArgumentException($location.'Gunakan satu URL HTTPS utuh dari origin yang disetujui.');
            }
            if (self::unsafeTarget($url)) {
                throw new InvalidArgumentException($location.'Tautan sesi login atau pengalihan tidak didukung.');
            }
            $urls[$device] = $url;
            $tvPairing = $tvPairing || ($device === 'tv' && strtolower(preg_replace('/[ \t]+/', ' ', trim($label))) === 'pairing tv');
        }

        return self::fromArray(['links' => $urls, 'note' => $note, 'tv_pairing' => $tvPairing]);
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

        return new self(array_replace(array_intersect_key(self::DEVICES, $urls), $urls), $note === '' ? null : $note, isset($urls['tv']) && ($payload['tv_pairing'] ?? false) === true);
    }

    public function toArray(): array
    {
        return ['links' => $this->links, 'note' => $this->note, ...($this->tvPairing ? ['tv_pairing' => true] : [])];
    }

    public function devices(): array
    {
        return array_keys($this->links);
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
        $label = strtolower(preg_replace('/[ \t]+/', ' ', $label));
        foreach (self::DEVICES as $device => $aliases) {
            if (in_array($label, array_map('strtolower', $aliases), true)) {
                return $device;
            }
        }

        return null;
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
        return (bool) preg_match('~\b(?:cookies?|session(?:id|[_ -]?token)?|phpsessid|jsessionid|set-cookie|bearer|authorization|password|passwd|kata sandi|sandi|credentials?|auth[_ -]?token|access[_ -]?token|refresh[_ -]?token|login|signin|sign-in|jwt|otp|mfa)\b|\b(?:sid|sessid|session_id)=|\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.|[\w.+-]+@[\w.-]+\.[a-z]{2,}~i', $text);
    }

    private static function unsafeTarget(string $url): bool
    {
        $parts = parse_url($url);
        $target = rawurldecode(rawurldecode(($parts['path'] ?? '').'?'.($parts['query'] ?? '').'#'.($parts['fragment'] ?? '')));

        return self::containsCredentials($target)
            || (bool) preg_match('~[\x00-\x1f\x7f\\\\]|://|(?:^|[?&#;/])(?:redirect(?:_?uri|_?url|_?to)?|return(?:_?url|_?to)?|next|destination|target|url|continue|callback)=|(?:^|/)redirect(?:/|[?#]|$)~i', $target);
    }
}
