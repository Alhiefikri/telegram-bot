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
            'unknown device with url' => [$good."\nConsole: ".self::ORIGIN.'/redeem'],
            'ambiguous label' => ['HP/PC: '.self::ORIGIN.'/redeem'],
            'two URLs' => [$good.' '.self::ORIGIN.'/another'],
            'bare URL without label' => [self::ORIGIN.'/redeem'],
            'wrong scheme' => ['TV: http://activation.example.test/redeem'],
            'lookalike' => ['TV: https://activation.example.test.attacker.test/a'],
            'similar domain' => ['TV: https://actlvation.example.test/a'],
            'userinfo' => ['TV: https://fixture-secret@activation.example.test/a'],
            'wrong port' => ['TV: https://activation.example.test:8443/a'],
            'standard public redirector' => ['TV: https://bit.ly/fixture-secret'],
            'redirect parameter' => ['TV: '.self::ORIGIN.'/invite?url=%252Felsewhere'],
            'known login path' => ['TV: '.self::ORIGIN.'/login'],
            'session query' => ['TV: '.self::ORIGIN.'/redeem?session_token=fixture-secret'],
            'session metadata' => [$good."\nSet-Cookie: fixture-secret"],
            'cookie export' => [$good."\n.activation.example.test\tTRUE\t/\tTRUE\t0\tsid\tfixture-secret"],
            'too long URL' => [$good.str_repeat('a', 2048)],
            'too long paste' => [$good."\n".str_repeat(' ', 16384)],
            'no links' => ['Plan: Contoh'],
            'note contains url' => [$good, 'Buka '.$good],
            'note with markup' => [$good, '<a>fixture-secret</a>'],
            'note contains token' => [$good, 'Token: fixture-secret'],
            'note contains password' => [$good, 'Password fixture-secret'],
            'note contains code' => [$good, '123456'],
            'note too long' => [$good, str_repeat('é', 501)],
        ];
    }
}
