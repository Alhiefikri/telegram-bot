<?php

namespace App\Services\Suppliers;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

final class SupplierResponseSink implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;

    public function __construct(private int $remainingBytes)
    {
        $this->stream = Utils::streamFor(Utils::tryFopen('php://memory', 'w+b'));
    }

    public function write($string): int
    {
        $bytes = strlen($string);
        if ($bytes > $this->remainingBytes) {
            $this->close();

            throw new SupplierUnavailable('invalid_payload');
        }
        $written = $this->stream->write($string);
        $this->remainingBytes -= $written;

        return $written;
    }
}
