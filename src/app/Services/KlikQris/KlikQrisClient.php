<?php

namespace App\Services\KlikQris;

use App\Enums\KlikQrisEnvironment;
use App\Models\Payment;
use App\Models\StoreBalanceTopUp;
use App\Services\ProviderVerification\ProviderVerificationProfiles;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

final readonly class KlikQrisClient implements KlikQrisProviderAdapter, KlikQrisTopUpProviderAdapter
{
    private readonly KlikQrisEnvironment $environment;

    public function __construct(
        private KlikQrisProviderReadiness $readiness,
        ?KlikQrisEnvironment $environment = null,
    ) {
        $this->environment = $environment ?? KlikQrisEnvironment::runtime();
    }

    public function createTransaction(Payment $payment): KlikQrisTransaction
    {
        $pulse = KlikQrisPulse::uses($this->environment, $payment);
        $this->prepareCreate($pulse, (string) $payment->merchant_ref, (int) $payment->amount);

        try {
            $body = [
                'order_id' => $payment->merchant_ref,
                'id_merchant' => $this->merchantId($pulse),
                'amount' => (int) $payment->amount,
                'keterangan' => 'Payment '.$payment->merchant_ref,
            ];
            $callbackUrl = config($this->environment->configKey('callback_url'));
            if (is_string($callbackUrl) && filled($callbackUrl)) {
                $body['callback_url'] = $callbackUrl;
            }

            $response = $this->request($pulse)->post($this->transactionEndpoint('/create', $pulse), $body);
        } catch (ConnectionException $exception) {
            throw new KlikQrisCreateOutcomeUnknownException('KlikQRIS create outcome is unknown: connection error.', $exception);
        } catch (Throwable $exception) {
            throw new KlikQrisCreateOutcomeUnknownException('KlikQRIS create outcome is unknown: '.class_basename($exception).'.', $exception);
        }

        $this->throwIfCreateHttpFailed($response);

        return $this->parseCreateResponse($response, $payment, $pulse);
    }

    public function transactionStatus(Payment $payment): KlikQrisTransaction
    {
        $pulse = KlikQrisPulse::uses($this->environment, $payment);
        $this->assertReady($pulse);

        $attempt = 0;
        $maxAttempts = ProviderVerificationProfiles::budget()['max_attempts'];

        while (true) {
            $attempt++;

            try {
                $this->reservePulseRequest($pulse);
                $response = $this->request($pulse)->get($this->transactionEndpoint('/status/'.rawurlencode((string) $payment->merchant_ref), $pulse));
                $this->throwIfHttpFailed($response, 'status', $pulse);

                return $this->parseStatusResponse($response, $payment, $pulse);
            } catch (Throwable $exception) {
                if ($attempt >= $maxAttempts || ! $this->shouldRetryStatus($exception)) {
                    if ($this->shouldRetryStatus($exception)) {
                        throw new KlikQrisStatusUnavailableException;
                    }

                    if ($exception instanceof RuntimeException) {
                        throw $exception;
                    }

                    throw new RuntimeException('KlikQRIS status request failed: '.class_basename($exception).'.', previous: $exception);
                }

                $this->sleepBeforeStatusRetry($attempt);
            }
        }
    }

    public function createTopUpTransaction(StoreBalanceTopUp $topUp): KlikQrisTransaction
    {
        $pulse = KlikQrisPulse::uses($this->environment, $topUp);
        $this->prepareCreate($pulse, (string) $topUp->merchant_ref, (int) $topUp->amount);

        try {
            $body = [
                'order_id' => $topUp->merchant_ref,
                'id_merchant' => $this->merchantId($pulse),
                'amount' => (int) $topUp->amount,
                'keterangan' => 'Balance top-up '.$topUp->merchant_ref,
            ];
            $callbackUrl = config($this->environment->configKey('callback_url'));
            if (is_string($callbackUrl) && filled($callbackUrl)) {
                $body['callback_url'] = $callbackUrl;
            }

            $response = $this->request($pulse)->post($this->transactionEndpoint('/create', $pulse), $body);
        } catch (ConnectionException $exception) {
            throw new KlikQrisCreateOutcomeUnknownException('KlikQRIS top-up create outcome is unknown: connection error.', $exception);
        } catch (Throwable $exception) {
            throw new KlikQrisCreateOutcomeUnknownException('KlikQRIS top-up create outcome is unknown: '.class_basename($exception).'.', $exception);
        }

        $this->throwIfCreateHttpFailed($response);

        return $this->parseCreateTopUpResponse($response, $topUp, $pulse);
    }

    public function topUpTransactionStatus(StoreBalanceTopUp $topUp): KlikQrisTransaction
    {
        $pulse = KlikQrisPulse::uses($this->environment, $topUp);
        $this->assertReady($pulse);

        $attempt = 0;
        $maxAttempts = ProviderVerificationProfiles::budget()['max_attempts'];

        while (true) {
            $attempt++;

            try {
                $this->reservePulseRequest($pulse);
                $response = $this->request($pulse)->get($this->transactionEndpoint('/status/'.rawurlencode((string) $topUp->merchant_ref), $pulse));
                $this->throwIfHttpFailed($response, 'status', $pulse);

                return $this->parseTopUpStatusResponse($response, $topUp, $pulse);
            } catch (Throwable $exception) {
                if ($attempt >= $maxAttempts || ! $this->shouldRetryStatus($exception)) {
                    if ($this->shouldRetryStatus($exception)) {
                        throw new KlikQrisStatusUnavailableException;
                    }

                    if ($exception instanceof RuntimeException) {
                        throw $exception;
                    }

                    throw new RuntimeException('KlikQRIS top-up status request failed: '.class_basename($exception).'.', previous: $exception);
                }

                $this->sleepBeforeStatusRetry($attempt);
            }
        }
    }

    public function historyPage(int $page = 1): KlikQrisHistoryPage
    {
        if ($page < 1) {
            throw KlikQrisReportingException::validation();
        }

        $this->assertReportingReady();
        $parameters = ['page' => $page];
        $result = $this->rememberReporting(
            $this->reportingCacheKey('history', $parameters),
            fn (): KlikQrisHistoryPage => $this->fetchHistoryPage($page),
        );

        if (! $result instanceof KlikQrisHistoryPage) {
            throw KlikQrisReportingException::schema();
        }

        return $result;
    }

    public function withdrawalOrdersPage(KlikQrisWithdrawalQuery $query): KlikQrisWithdrawalPage
    {
        $this->assertReportingReady();

        try {
            $parameters = $query->toArray();
        } catch (Throwable) {
            throw KlikQrisReportingException::validation();
        }

        $result = $this->rememberReporting(
            $this->reportingCacheKey('withdrawal-orders', $parameters),
            fn (): KlikQrisWithdrawalPage => $this->fetchWithdrawalOrdersPage($parameters),
        );

        if (! $result instanceof KlikQrisWithdrawalPage) {
            throw KlikQrisReportingException::schema();
        }

        return $result;
    }

    private function fetchHistoryPage(int $page): KlikQrisHistoryPage
    {
        $payload = $this->reportingPayload(
            $this->reportingResponse('/qris/history', ['page' => $page]),
        );

        try {
            return KlikQrisHistoryPage::fromPayload($payload);
        } catch (Throwable) {
            throw KlikQrisReportingException::schema();
        }
    }

    /** @param array<string, int|string> $parameters */
    private function fetchWithdrawalOrdersPage(array $parameters): KlikQrisWithdrawalPage
    {
        $payload = $this->reportingPayload(
            $this->reportingResponse('/withdraw/orders', $parameters),
        );

        try {
            return KlikQrisWithdrawalPage::fromPayload($payload, $this->environment);
        } catch (Throwable) {
            throw KlikQrisReportingException::schema();
        }
    }

    private function assertReportingReady(): void
    {
        try {
            $this->assertReady();
        } catch (Throwable) {
            throw KlikQrisReportingException::readiness();
        }
    }

    /**
     * @param  array<string, int|string>  $parameters
     */
    private function reportingResponse(string $path, array $parameters): Response
    {
        try {
            $budget = ProviderVerificationProfiles::budget();
            $response = $this->request()
                ->retry(
                    $budget['max_attempts'],
                    fn (int $attempt): int => $this->reportingRetryDelay($attempt),
                    fn (Throwable $exception): bool => $this->shouldRetryReporting($exception),
                )
                ->get($this->endpoint($path), $parameters);

            if ($response->failed()) {
                throw KlikQrisReportingException::http($response->status());
            }

            return $response;
        } catch (KlikQrisReportingException $exception) {
            throw $exception;
        } catch (ConnectionException) {
            throw KlikQrisReportingException::connection();
        } catch (RequestException $exception) {
            $status = $exception->response?->status();
            if ($status === null) {
                throw KlikQrisReportingException::transport();
            }

            throw KlikQrisReportingException::http($status);
        } catch (Throwable) {
            throw KlikQrisReportingException::transport();
        }
    }

    /** @return array<mixed> */
    private function reportingPayload(Response $response): array
    {
        try {
            $payload = $response->json();
        } catch (Throwable) {
            throw KlikQrisReportingException::json();
        }

        if (! is_array($payload)) {
            throw KlikQrisReportingException::json();
        }

        return KlikQrisPayloadSanitizer::sanitize($payload);
    }

    private function shouldRetryReporting(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        if (! $exception instanceof RequestException) {
            return false;
        }

        $status = $exception->response?->status();

        return $status === 408
            || $status === 429
            || ($status !== null && $status >= 500 && $status <= 599);
    }

    private function reportingRetryDelay(int $attempt): int
    {
        $budget = ProviderVerificationProfiles::budget();

        return min(
            $budget['retry_delay_ms'] * (2 ** max(0, $attempt - 1)),
            $budget['retry_max_delay_ms'],
        );
    }

    private function reportingCacheSeconds(): int
    {
        $value = config('services.klikqris.reporting_cache_seconds', 15);
        if (! is_numeric($value)) {
            return 15;
        }

        return min(300, max(0, (int) $value));
    }

    /** @param array<string, int|string> $parameters */
    private function reportingCacheKey(string $operation, array $parameters): string
    {
        try {
            $hash = hash('sha256', json_encode($parameters, JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            throw KlikQrisReportingException::validation();
        }

        return 'klikqris:reporting:'.$operation.':'.$this->environment->value.':'.$hash;
    }

    private function rememberReporting(string $key, Closure $callback): mixed
    {
        $seconds = $this->reportingCacheSeconds();
        if ($seconds === 0) {
            return $callback();
        }

        return Cache::remember($key, $seconds, $callback);
    }

    private function prepareCreate(bool $pulse, string $reference, int $amount): void
    {
        if ($pulse) {
            KlikQrisPulse::assertCreateInput($reference, $amount);
        }
        try {
            $this->assertReady($pulse);
            $this->reservePulseRequest($pulse);
        } catch (Throwable $exception) {
            throw new KlikQrisCreatePreRequestException('KlikQRIS create request was not sent: configuration or request budget unavailable.', $exception);
        }
    }

    private function reservePulseRequest(bool $pulse): void
    {
        if ($this->isPulseLive($pulse)) {
            KlikQrisPulseRequestBudget::reserve();
        }
    }

    private function assertReady(bool $pulse = false): void
    {
        try {
            $this->readiness->forEnvironment($this->environment)->assertReady(
                'KlikQRIS '.$this->environment->label().' environment is not ready.',
            );
            if ($this->isPulseLive($pulse) && ! KlikQrisPulse::liveConfigured()) {
                throw new RuntimeException('Pulse Live credentials are unavailable.');
            }
        } catch (Throwable $exception) {
            throw new RuntimeException('KlikQRIS '.$this->environment->label().' environment is not ready: configuration unavailable.', previous: $exception);
        }
    }

    private function request(?bool $pulse = null): PendingRequest
    {
        $pulse ??= KlikQrisPulse::usesSandbox($this->environment);
        $budget = ProviderVerificationProfiles::budget();

        return ProviderVerificationProfiles::prepareRequest(
            $this->authenticatedRequest($pulse),
            $budget['timeout_seconds'],
            $budget['connect_timeout_seconds'],
        );
    }

    private function authenticatedRequest(bool $pulse): PendingRequest
    {
        $request = Http::asJson()->acceptJson()->withHeaders([
            'x-api-key' => $this->apiKey($pulse),
            'id_merchant' => $this->merchantId($pulse),
        ]);

        return $pulse ? $request->withoutRedirecting() : $request;
    }

    private function throwIfHttpFailed(Response $response, string $operation, bool $pulse): void
    {
        if (! $response->failed()) {
            return;
        }

        if ($operation === 'status' && $response->status() === 429 && $pulse) {
            throw new KlikQrisStatusUnavailableException;
        }
        if ($operation === 'status') {
            throw new KlikQrisStatusResponseException(
                sprintf('KlikQRIS %s request failed with HTTP %d.', $operation, $response->status()),
                $response->status(),
            );
        }

        throw new RuntimeException(sprintf('KlikQRIS %s request failed with HTTP %d.', $operation, $response->status()));
    }

    private function throwIfCreateHttpFailed(Response $response): void
    {
        if (! $response->failed()) {
            return;
        }

        throw new KlikQrisCreateOutcomeUnknownException(
            sprintf('KlikQRIS create outcome is unknown after HTTP %d.', $response->status()),
            httpStatus: $response->status(),
        );
    }

    private function parseCreateResponse(Response $response, Payment $payment, bool $pulse): KlikQrisTransaction
    {
        $payload = $this->jsonPayload($response, 'create');
        try {
            $transaction = KlikQrisTransaction::fromCreatePayload($this->transactionPayload($payload, $pulse), $this->environment);
            $transaction->assertMatches($payment);

            return $transaction;
        } catch (UnexpectedValueException $exception) {
            throw new KlikQrisCreateOutcomeUnknownException('KlikQRIS create outcome is unknown: response validation failed.', $exception);
        }
    }

    private function parseCreateTopUpResponse(Response $response, StoreBalanceTopUp $topUp, bool $pulse): KlikQrisTransaction
    {
        $payload = $this->jsonPayload($response, 'create');
        try {
            $transaction = KlikQrisTransaction::fromCreatePayload($this->transactionPayload($payload, $pulse), $this->environment);
            $transaction->assertMatchesTopUp($topUp);

            return $transaction;
        } catch (UnexpectedValueException $exception) {
            throw new KlikQrisCreateOutcomeUnknownException('KlikQRIS top-up create outcome is unknown: response validation failed.', $exception);
        }
    }

    private function parseStatusResponse(Response $response, Payment $payment, bool $pulse): KlikQrisTransaction
    {
        $payload = $this->jsonPayload($response, 'status');

        try {
            $transaction = KlikQrisTransaction::fromStatusPayload($this->transactionPayload($payload, $pulse), $this->environment);
            $transaction->assertMatches($payment);

            return $transaction;
        } catch (Throwable $exception) {
            throw new KlikQrisStatusResponseException(
                'KlikQRIS status response validation failed: '.class_basename($exception).'.',
                previous: $exception,
            );
        }
    }

    private function parseTopUpStatusResponse(Response $response, StoreBalanceTopUp $topUp, bool $pulse): KlikQrisTransaction
    {
        $payload = $this->jsonPayload($response, 'status');

        try {
            $transaction = KlikQrisTransaction::fromStatusPayload($this->transactionPayload($payload, $pulse), $this->environment);
            $transaction->assertMatchesTopUp($topUp);

            return $transaction;
        } catch (Throwable $exception) {
            throw new KlikQrisStatusResponseException(
                'KlikQRIS top-up status response validation failed: '.class_basename($exception).'.',
                previous: $exception,
            );
        }
    }

    /** @param array<mixed> $payload */
    private function transactionPayload(array $payload, bool $pulse): array
    {
        return $pulse ? KlikQrisPulse::normalizeTransaction($payload) : $payload;
    }

    /** @return array<mixed> */
    private function jsonPayload(Response $response, string $operation): array
    {
        try {
            $payload = $response->json();
        } catch (Throwable $exception) {
            if ($operation === 'create') {
                throw new KlikQrisCreateOutcomeUnknownException('KlikQRIS create outcome is unknown: invalid JSON.', $exception);
            }

            throw new KlikQrisStatusResponseException(
                'KlikQRIS '.$operation.' response parse failed: invalid JSON.',
                previous: $exception,
            );
        }

        if (! is_array($payload)) {
            if ($operation === 'create') {
                throw new KlikQrisCreateOutcomeUnknownException('KlikQRIS create outcome is unknown: invalid JSON.');
            }

            throw new KlikQrisStatusResponseException('KlikQRIS '.$operation.' response parse failed: invalid JSON.');
        }

        return $payload;
    }

    private function shouldRetryStatus(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        if (! $exception instanceof RuntimeException) {
            return false;
        }

        if (! preg_match('/HTTP (\d{3})/', $exception->getMessage(), $matches)) {
            return false;
        }

        $status = (int) $matches[1];

        return $status === 408 || $status === 429 || $status >= 500;
    }

    private function sleepBeforeStatusRetry(int $attempt): void
    {
        $budget = ProviderVerificationProfiles::budget();
        $baseDelayMs = $budget['retry_delay_ms'];
        if ($baseDelayMs === 0) {
            return;
        }

        $delayMs = min($baseDelayMs * (2 ** max(0, $attempt - 1)), $budget['retry_max_delay_ms']);
        ProviderVerificationProfiles::pause($delayMs);
    }

    private function endpoint(string $path): string
    {
        return rtrim((string) config($this->environment->configKey('base_url')), '/').$path;
    }

    private function transactionEndpoint(string $path, bool $pulse): string
    {
        return $this->isPulseLive($pulse)
            ? KlikQrisPulse::LIVE_URL.$path
            : $this->endpoint($pulse ? $path : '/qris'.$path);
    }

    private function apiKey(bool $pulse): string
    {
        return (string) config($this->isPulseLive($pulse) ? 'services.klikqris.pulse_live_api_key' : $this->environment->configKey('api_key'));
    }

    private function merchantId(bool $pulse): string
    {
        return (string) config($this->isPulseLive($pulse) ? 'services.klikqris.pulse_live_merchant_id' : $this->environment->configKey('merchant_id'));
    }

    private function isPulseLive(bool $pulse): bool
    {
        return $pulse && $this->environment === KlikQrisEnvironment::Production;
    }
}
