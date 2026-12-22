<?php

namespace App\Services\Sakurupiah;

use App\Enums\SakurupiahEnvironment;
use Carbon\CarbonImmutable;

final readonly class SakurupiahProviderReadinessReport
{
    public const CHANNEL_LIST_UNAVAILABLE = 'channel_list_unavailable';

    /**
     * @param  list<string>  $missing
     * @param  array<string, string>  $invalid
     */
    public function __construct(
        private array $missing,
        private array $invalid,
        private ?SakurupiahEnvironment $environment = null,
        private bool $enabled = false,
        private ?SakurupiahChannel $qrisChannel = null,
        private bool $channelObserved = false,
        private ?CarbonImmutable $checkedAt = null,
        private ?string $configurationFingerprint = null,
        private ?string $failureReason = null,
        private ?int $retryAt = null,
    ) {}

    public function isReady(): bool
    {
        return $this->missing === [] && $this->invalid === [];
    }

    public function permitsCheckout(): bool
    {
        return $this->isReady() || $this->canUseDocumentedLimits();
    }

    public function canUseDocumentedLimits(): bool
    {
        return $this->failureReason === self::CHANNEL_LIST_UNAVAILABLE
            && $this->missing === []
            && array_keys($this->invalid) === ['SAKURUPIAH_QRIS_CHANNEL_LOOKUP'];
    }

    /** @return list<string> */
    public function missing(): array
    {
        return $this->missing;
    }

    /** @return array<string, string> */
    public function invalid(): array
    {
        return $this->invalid;
    }

    /** @return list<string> */
    public function problemLabels(): array
    {
        return array_values(array_merge($this->missing, array_keys($this->invalid)));
    }

    public function environment(): ?SakurupiahEnvironment
    {
        return $this->environment;
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function qrisChannel(): ?SakurupiahChannel
    {
        return $this->qrisChannel;
    }

    public function channelObserved(): bool
    {
        return $this->channelObserved;
    }

    public function checkedAt(): ?CarbonImmutable
    {
        return $this->checkedAt;
    }

    public function configurationFingerprint(): ?string
    {
        return $this->configurationFingerprint;
    }

    public function failureReason(): ?string
    {
        if ($this->isReady()) {
            return null;
        }

        return $this->failureReason ?? 'configuration_invalid';
    }

    public function retryAt(): ?int
    {
        return $this->retryAt;
    }

    public function configurationMessage(): string
    {
        $messages = [];
        if ($this->missing !== []) {
            $messages[] = 'Configure '.$this->joinLabels($this->missing).' for the provider environment.';
        }

        foreach ($this->invalid as $message) {
            $messages[] = $message;
        }

        return implode(' ', $messages);
    }

    public function operatorReason(): string
    {
        return $this->configurationMessage();
    }

    public function assertReady(string $message = 'Sakurupiah provider is not ready.'): void
    {
        if ($this->isReady()) {
            return;
        }

        throw new SakurupiahReadinessException(trim($message.' '.$this->configurationMessage()));
    }

    /** @param list<string> $labels */
    private function joinLabels(array $labels): string
    {
        return match (count($labels)) {
            0 => '',
            1 => $labels[0],
            2 => $labels[0].' and '.$labels[1],
            default => implode(', ', array_slice($labels, 0, -1)).', and '.$labels[array_key_last($labels)],
        };
    }
}
