<?php

namespace Tests\Unit;

use App\Services\Credentials\LinkPackagePayload;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LinkPackagePayloadTest extends TestCase
{
    private const ORIGIN = 'https://activation.example.test';

    public function test_aliases_whitespace_crlf_and_order(): void
    {
        $paste = "Plan: Contoh\r\n Smart  TV : ".self::ORIGIN."/redeem/tv\r\n\tLaptop: ".self::ORIGIN."/redeem/pc\r\n Tablet\t: ".self::ORIGIN.'/invite?token=fixture';
        $package = LinkPackagePayload::parse($paste, ' Buka di aplikasi. ', [self::ORIGIN]);
        $this->assertSame(['mobile', 'desktop', 'tv'], $package->devices());
        $this->assertSame('Buka di aplikasi.', $package->note);
        $this->assertSame(self::ORIGIN.'/invite?token=fixture', $package->links['mobile']);

        $single = LinkPackagePayload::parse('Mobile: '.self::ORIGIN.'/invite', null, [self::ORIGIN]);
        $this->assertSame(['mobile'], $single->devices());
        $this->assertNull($single->note);
        $this->assertSame([self::ORIGIN], LinkPackagePayload::approvedOrigins("HTTPS://ACTIVATION.EXAMPLE.TEST:443/\r\n".self::ORIGIN));
    }

    #[DataProvider('deviceAliases')]
    public function test_device_aliases_round_trip_with_pairing_only_when_requested(string $alias, string $device, bool $pairing = false): void
    {
        $url = self::ORIGIN.'/redeem/fixture';
        $package = LinkPackagePayload::parse("\t$alias \t: $url", " \t ", [self::ORIGIN]);
        $stored = $package->toArray();
        $this->assertSame([$device => $url], $stored['links']);
        $this->assertNull($stored['note']);
        $this->assertSame($pairing, $stored['tv_pairing'] ?? false);
        $this->assertSame($stored, LinkPackagePayload::fromArray($stored)->toArray());
    }

    public static function deviceAliases(): array
    {
        return [
            'mobile' => ['Mobile', 'mobile'],
            'hp' => ['hp', 'mobile'],
            'tablet' => ['Tablet', 'mobile'],
            'desktop' => ['DESKTOP', 'desktop'],
            'pc' => ['PC', 'desktop'],
            'laptop' => ['Laptop', 'desktop'],
            'smart tv' => ["Smart \t TV", 'tv'],
            'tv' => ['TV', 'tv'],
            'tv pairing' => ["Pairing\tTV", 'tv', true],
        ];
    }

    public function test_accepts_exact_byte_and_character_limits(): void
    {
        $prefix = self::ORIGIN.'/redeem/';
        $url = str_pad($prefix, 2048, 'a');
        $paste = str_pad("HP: $url\nPlan: ", LinkPackagePayload::MAX_PASTE_BYTES, 'a');
        $note = str_repeat('Étape. ', 71).'Oui';
        $this->assertSame(LinkPackagePayload::MAX_NOTE_LENGTH, mb_strlen($note));

        $package = LinkPackagePayload::parse($paste, $note, [self::ORIGIN]);

        $this->assertSame(['mobile' => $url], $package->links);
        $this->assertSame($note, $package->note);
    }

    public function test_same_link_can_serve_more_than_one_device_in_a_single_unit(): void
    {
        $url = self::ORIGIN.'/redeem/fixture';
        $package = LinkPackagePayload::parse("TV: $url\rPC: $url\rHP: $url", null, [self::ORIGIN]);

        $this->assertSame(['mobile' => $url, 'desktop' => $url, 'tv' => $url], $package->links);
    }

    public function test_manual_tv_pairing_needs_no_url_and_survives_storage(): void
    {
        $url = self::ORIGIN.'/redeem/fixture';
        $package = LinkPackagePayload::parse("Pairing TV\r\nPC: $url", null, [self::ORIGIN]);
        $restored = LinkPackagePayload::fromArray($package->toArray());

        $this->assertSame(['desktop', 'tv'], $restored->devices());
        $this->assertSame(['desktop' => $url], $restored->links);
        $this->assertTrue($restored->tvPairing);
    }

    public function test_accepts_a_url_on_the_line_below_its_device_label(): void
    {
        $mobile = self::ORIGIN.'/redeem/mobile';
        $desktop = self::ORIGIN.'/redeem/desktop';
        $package = LinkPackagePayload::parse(
            "Plan: Contoh\r\nPC:\r\n\t$desktop\r\nHP\r\n\r\n  $mobile\r\nPairing TV",
            null,
            [self::ORIGIN],
        );

        $this->assertSame(['mobile' => $mobile, 'desktop' => $desktop], $package->links);
        $this->assertSame(['mobile', 'desktop', 'tv'], $package->devices());
        $this->assertTrue($package->tvPairing);
    }

    public function test_split_device_url_error_keeps_the_original_line_number(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Baris 4: Gunakan satu URL HTTPS utuh dari origin yang disetujui.');

        LinkPackagePayload::parse("Plan: Contoh\nPC:\n\nhttps://other.example.test/fixture", null, [self::ORIGIN]);
    }

    public function test_accepts_numbered_device_labels_for_transferable_links(): void
    {
        $mobile = self::ORIGIN.'/voucher/mobile';
        $desktop = self::ORIGIN.'/invite/desktop';
        $package = LinkPackagePayload::parse(
            "Paket: Contoh\n1. Mobile (HP/Tablet): $mobile\n2) Desktop (PC/Laptop):\n$desktop\n3. Smart TV (Pairing)",
            null,
            [self::ORIGIN],
        );

        $this->assertSame(['mobile' => $mobile, 'desktop' => $desktop], $package->links);
        $this->assertSame(['mobile', 'desktop', 'tv'], $package->devices());
        $this->assertTrue($package->tvPairing);
    }

    public function test_smart_parser_extracts_device_links_and_netscape_cookies_while_discarding_account_metadata(): void
    {
        $origin = 'https://www.netflix.com';
        $token = 'Bgi%2FxOvcAxLCAUKcZTuANVj%2Fotp%2Fnext%3D123%2BH%2BTTr8F83RxMyPH98ib8%2Ffixture';
        $mobile = $origin.'/unsupported?nftoken='.$token;
        $desktop = $origin.'/browse?nftoken='.$token;
        $tv = $origin.'/tv2?nftoken='.$token;

        $paste = "\xEF\xBB\xBF=================================================\r\n"
            ." KREDENSIAL PEMBELIAN RESMI\r\n"
            ."=================================================\r\n"
            ."Order Ref    : RNT-FIXTURE123456\r\n"
            ."Paket        : PREMIUM\r\n"
            ."Region       : RW [RW]\r\n"
            ."Tanggal      : 30/12/2026, 09.35.30 WIB\r\n"
            ."\r\n"
            ."- Name: ,…\r\n"
            ."- Email: fixture-buyer@example.test\r\n"
            ."- Country: RW\r\n"
            ."- Plan: Premium\r\n"
            ."- Member Since: 2024-03-04\r\n"
            ."- Next Billing: 2027-01-02\r\n"
            ."- Payment: VISA\r\n"
            ."- Card: **** 0000\r\n"
            ."- Phone: 01234-567890\r\n"
            ."- Quality: UHD (4K)\r\n"
            ."- Streams: 4\r\n"
            ."- Price: US\$9,99\r\n"
            ."- Hold Status: No\r\n"
            ."- Extra Member: No\r\n"
            ."- Email Verified: Yes\r\n"
            ."- Membership Status: CURRENT_MEMBER\r\n"
            ."- Profiles: ,…, Profile A, Profile B, Kids\r\n"
            ."\r\n"
            ."3 TAUTAN LOGIN INSTAN (1-KLIK LANGSUNG NONTON):\r\n"
            ."1. Mobile (HP/Tablet): $mobile\r\n"
            ."2. Desktop (PC/Laptop): $desktop\r\n"
            ."3. Smart TV (Pairing): $tv\r\n"
            ."\r\n"
            ."FORMAT COOKIE NETSCAPE (SIAP IMPOR KE COOKIE-EDITOR):\r\n"
            .".netflix.com\tTRUE\t/\tFALSE\t0\tNetflixId\tv%3D3%26ct%3Dfixture-cookie-secret\r\n"
            .".netflix.com\tTRUE\t/\tFALSE\t0\tSecureNetflixId\tv%3D3%26mac%3Dfixture-secure-secret\r\n"
            .".other-domain.test\tTRUE\t/\tFALSE\t0\tIgnored\tshould-not-be-kept\r\n";

        $package = LinkPackagePayload::parse($paste, null, [$origin]);

        $this->assertSame(['mobile' => $mobile, 'desktop' => $desktop, 'tv' => $tv], $package->links);
        $this->assertSame(['mobile', 'desktop', 'tv'], $package->devices());
        $this->assertTrue($package->tvPairing);
        $this->assertSame(
            ".netflix.com\tTRUE\t/\tFALSE\t0\tNetflixId\tv%3D3%26ct%3Dfixture-cookie-secret\n"
            .".netflix.com\tTRUE\t/\tFALSE\t0\tSecureNetflixId\tv%3D3%26mac%3Dfixture-secure-secret",
            $package->cookies,
        );
        $stored = $package->toArray();
        $serialized = json_encode($stored, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('fixture-buyer@example.test', $serialized);
        $this->assertStringNotContainsString('should-not-be-kept', $serialized);
        $this->assertStringNotContainsString('RNT-FIXTURE123456', $serialized);
        $this->assertSame($stored, LinkPackagePayload::fromArray($stored)->toArray());
    }

    public function test_smart_parser_accepts_flexible_separators_bullets_emojis_and_wrapped_space_cookies(): void
    {
        $origin = 'https://www.netflix.com';
        $mobile = $origin.'/unsupported?nftoken=fixture-mobile';
        $desktop = $origin.'/browse?nftoken=fixture-desktop';
        $tv = $origin.'/tv2?nftoken=fixture-tv';

        $paste = "COOKIE NETSCAPE (KLIK UNTUK SALIN)\n"
            ."Salin teks cookie di bawah lalu impor ke ekstensi Cookie-Editor pada browser PC / Android (Kiwi Browser):\n"
            .".netflix.com TRUE / FALSE 0 NetflixId v%3D3%26ct%3Dfixture-wrapped-line-1\n"
            ."fixture-wrapped-line-2\n"
            ."📱 1. Mobile (HP / Tablet) - $mobile\n"
            ."• Desktop (PC / Laptop) $desktop\n"
            ."- Smart TV (Pairing):\n"
            ."$tv";

        $package = LinkPackagePayload::parse($paste, null, [$origin]);

        $this->assertSame(['mobile' => $mobile, 'desktop' => $desktop, 'tv' => $tv], $package->links);
        $this->assertTrue($package->tvPairing);
        $this->assertSame(
            ".netflix.com\tTRUE\t/\tFALSE\t0\tNetflixId\tv%3D3%26ct%3Dfixture-wrapped-line-1fixture-wrapped-line-2",
            $package->cookies,
        );
    }

    public function test_smart_parser_ignores_device_guide_prose_and_exact_repeated_block(): void
    {
        $origin = 'https://www.netflix.com';
        $mobile = $origin.'/unsupported?nftoken=fixture-same';
        $desktop = $origin.'/browse?nftoken=fixture-same';
        $tv = $origin.'/tv2?nftoken=fixture-same';

        $block = "1. Mobile: Buka di Aplikasi Netflix\n"
            ."2. Desktop: Buka Browser PC / Laptop\n"
            ."3. Smart TV: Buka Pairing TV\n"
            ."\n"
            ."3 TAUTAN LOGIN INSTAN:\n"
            ."1. Mobile (HP/Tablet): $mobile\n"
            ."2. Desktop (PC/Laptop): $desktop\n"
            ."3. Smart TV (Pairing): $tv\n"
            ."\n"
            ."PANDUAN:\n"
            ."HP / Tablet: Klik link Mobile di atas\n"
            ."PC / Laptop:\n"
            ."Install Cookie-Editor lalu impor cookie\n"
            ."Aktivasi Smart TV:\n"
            ."Kirim kode 8 digit ke admin\n";

        $package = LinkPackagePayload::parse($block."\n".$block, null, [$origin]);

        $this->assertSame(['mobile' => $mobile, 'desktop' => $desktop, 'tv' => $tv], $package->links);
        $this->assertTrue($package->tvPairing);
    }

    #[DataProvider('unapprovedOrigins')]
    public function test_origin_config_rejects_non_origins_and_public_redirectors(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        LinkPackagePayload::approvedOrigins(self::ORIGIN."\n".$input);
    }

    public static function unapprovedOrigins(): array
    {
        return [
            'path' => [self::ORIGIN.'/redeem'],
            'query' => [self::ORIGIN.'?mode=redeem'],
            'fragment' => [self::ORIGIN.'#redeem'],
            'port' => [self::ORIGIN.':444'],
            'userinfo' => ['https://fixture@activation.example.test'],
            'redirector subdomain' => ['https://demo.bit.ly'],
            'localhost' => ['https://localhost'],
            'IP address' => ['https://127.0.0.1'],
            'internationalized lookalike' => ['https://xn--exmple-cua.test'],
        ];
    }

    #[DataProvider('invalidStoredPayloads')]
    public function test_invalid_stored_payload_is_not_renderable(array $payload): void
    {
        $this->expectException(InvalidArgumentException::class);
        LinkPackagePayload::fromArray($payload);
    }

    public static function invalidStoredPayloads(): array
    {
        return [
            'empty' => [['links' => []]],
            'unknown device' => [['links' => ['console' => self::ORIGIN.'/fixture']]],
            'wrong URL type' => [['links' => ['mobile' => [self::ORIGIN.'/fixture']]]],
            'wrong note type' => [['links' => ['mobile' => self::ORIGIN.'/fixture'], 'note' => ['fixture']]],
            'session link' => [['links' => ['mobile' => self::ORIGIN.'/fixture?session_id=fixture']]],
            'redirect link' => [['links' => ['mobile' => self::ORIGIN.'/fixture?redirect_uri=/other']]],
            'invalid cookies' => [['links' => ['mobile' => self::ORIGIN.'/fixture'], 'cookies' => 'not-a-netscape-cookie']],
        ];
    }

    #[DataProvider('rejections')]
    public function test_rejections_are_redacted(string $paste, ?string $note = null): void
    {
        try {
            LinkPackagePayload::parse($paste, $note, [self::ORIGIN]);
            $this->fail('Invalid input was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringNotContainsString('fixture-secret', $exception->getMessage());
            $this->assertStringNotContainsString('https://', $exception->getMessage());
        }
    }

    public static function rejections(): array
    {
        $good = 'HP: '.self::ORIGIN.'/invite/fixture-secret';

        return [
            'duplicate aliases' => [$good."\r\nMobile: ".self::ORIGIN.'/invite/other'],
            'duplicate TV after manual pairing marker' => [$good."\nPairing TV\nTV: ".self::ORIGIN.'/tv'],
            'manual pairing without any URL' => ['Pairing TV'],
            'unknown device with url' => [$good."\nConsole: ".self::ORIGIN.'/redeem'],
            'ambiguous label' => ['HP/PC: '.self::ORIGIN.'/redeem'],
            'numbered ambiguous label' => ['1. Mobile (HP/PC): '.self::ORIGIN.'/redeem'],
            'two URLs' => [$good.' '.self::ORIGIN.'/another'],
            'bare URL without label' => [self::ORIGIN.'/redeem'],
            'two URL lines for one device' => ["HP:\n".self::ORIGIN."/redeem\n".self::ORIGIN.'/other'],
            'unknown label followed by URL' => ["Console:\n".self::ORIGIN.'/redeem'],
            'intervening text leaves URL unattached' => ["HP:\nPlan: Contoh\n".self::ORIGIN.'/redeem'],
            'split session URL' => ["HP:\n".self::ORIGIN.'/redeem?session_token=fixture-secret'],
            'wrong scheme' => ['TV: http://activation.example.test/redeem'],
            'lookalike' => ['TV: https://activation.example.test.attacker.test/a'],
            'similar domain' => ['TV: https://actlvation.example.test/a'],
            'userinfo' => ['TV: https://fixture-secret@activation.example.test/a'],
            'wrong port' => ['TV: https://activation.example.test:8443/a'],
            'unapproved subdomain' => ['TV: https://other.activation.example.test/a'],
            'trailing host dot' => ['TV: https://activation.example.test./a'],
            'standard public redirector' => ['TV: https://bit.ly/fixture-secret'],
            'redirect parameter' => ['TV: '.self::ORIGIN.'/invite?url=%252Felsewhere'],
            'encoded redirect parameter' => ['TV: '.self::ORIGIN.'/invite?%256Eext=%252Felsewhere'],
            'invalid percent escape' => ['TV: '.self::ORIGIN.'/invite%ZZ'],
            'invalid UTF-8 paste' => [$good."\n\xFF"],
            'invisible direction control' => [$good."\u{202E}"],
            'known login path' => ['TV: '.self::ORIGIN.'/login'],
            'session query' => ['TV: '.self::ORIGIN.'/redeem?session_token=fixture-secret'],
            'jwt query value' => ['TV: '.self::ORIGIN.'/redeem?t=eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.fixture-secret'],
            'email query value' => ['TV: '.self::ORIGIN.'/redeem?u=fixture-secret@example.test'],
            'too long URL' => [$good.str_repeat('a', 2048)],
            'too long paste' => [$good."\n".str_repeat(' ', 16384)],
            'no links' => ['Plan: Contoh'],
            'note contains url' => [$good, 'Buka '.$good],
            'note with markup' => [$good, '<a>fixture-secret</a>'],
            'note contains token' => [$good, 'Token: fixture-secret'],
            'note contains password' => [$good, 'Password fixture-secret'],
            'note contains code' => [$good, '123456'],
            'note contains zero-width space' => [$good, "Buka\u{200B} aplikasi."],
            'note too long' => [$good, str_repeat('é', 501)],
        ];
    }
}
