<?php

namespace App\Services\Telegram;

use App\Enums\CredentialAccessMethod;
use App\Enums\PaymentStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Credentials\CredentialDelivery;
use App\Services\Credentials\CredentialDeliveryAccount;
use App\Services\Credentials\CredentialDeliveryPresentation;
use App\Services\Credentials\CredentialDeliveryProductGroup;
use App\Storefront\StorefrontInvoiceUrl;
use InvalidArgumentException;
use Throwable;

/**
 * Builds the full credential export for automatic receipts and requested downloads in memory.
 *
 * The paid credential projection is the only source of credential values. The
 * resulting payload is intentionally usable only during the current transport
 * attempt and is never suitable for a queue, cache, or effect row.
 */
final class TelegramPaidOrderTxtExporter
{
    public const MAX_OUTPUT_BYTES = TelegramDocumentPayload::MAX_BYTES;

    public function __construct(
        private readonly CredentialDeliveryPresentation $credentialPresentation,
        private readonly TelegramLocale $locale,
        private readonly TelegramTranslationCatalog $translations,
        private readonly StorefrontInvoiceUrl $invoiceUrls,
    ) {}

    /**
     * @return ?TelegramDocumentPayload null when the paid Order has no allocated
     *                                  credentials to download
     */
    public function export(Order $order, Customer $customer): ?TelegramDocumentPayload
    {
        try {
            $linkPackage = $order->hasLinkPackages();
            $contents = $linkPackage
                ? $this->renderLinkPackages($order, $customer)
                : $this->renderForCustomer($order, $customer);

            return $contents === null ? null : new TelegramDocumentPayload($contents, $this->filename($order), linkPackage: $linkPackage);
        } catch (Throwable) {
            // Never let malformed persisted credential data or a renderer
            // detail become an exception/log value containing a secret.
            throw new InvalidArgumentException('TXT credential export is unavailable.');
        }
    }

    private function renderLinkPackages(Order $order, Customer $customer): ?string
    {
        if ($order->api_order_claim_id !== null) {
            return null;
        }

        $packages = $this->credentialPresentation->linkPackagesForCustomer($customer, $order);
        if ($packages === []) {
            return null;
        }

        $sections = ['LHIE STORE'."\n".'Order : '.$this->displayLine($this->orderReference($order), 'Order reference')];
        $previousItem = null;
        foreach ($packages as $unit) {
            if ($unit->orderItemId !== $previousItem) {
                $sections[] = 'Plan : '.$this->displayLine($unit->productName, 'Product name');
                $previousItem = $unit->orderItemId;
            }
            $blocks = [
                "=================================================\n"
                .$this->locale->translate($customer, 'link_package.unit', ['number' => $unit->number])."\n"
                .'=================================================',
            ];
            $step = 1;
            foreach ($unit->package->devices() as $device) {
                if ($device === 'tv') {
                    $blocks[] = $step.'. '.$this->locale->translate($customer, 'link_package.tv_pairing').":\n"
                        .$this->locale->translate($customer, 'link_package.tv_instructions');
                } else {
                    $blocks[] = $step.'. '.$this->locale->translate($customer, 'link_package.'.$device).":\n"
                        .$unit->package->links[$device];
                }
                $step++;
            }
            if ($unit->package->cookies !== null) {
                $blocks[] = "-------------------------------------------------\n"
                    .$this->locale->translate($customer, 'link_package.cookies_heading')."\n"
                    ."-------------------------------------------------\n"
                    .$unit->package->cookies;
            }
            if ($unit->package->note !== null) {
                $blocks[] = implode("\n", $this->blockLines($unit->package->note, 'Delivery note'));
            }
            $sections[] = implode("\n\n", $blocks);
        }

        return implode("\n\n", $sections);
    }

    /** @return list<TelegramDocumentPayload> */
    public function exportParts(Order $order, Customer $customer): array
    {
        try {
            $contents = $this->renderForCustomer($order, $customer);
            if ($contents === null) {
                return [];
            }
            $filename = $this->filename($order);
            $length = strlen($contents);
            if ($length <= self::MAX_OUTPUT_BYTES) {
                return [new TelegramDocumentPayload($contents, $filename)];
            }

            $parts = [];
            $stem = substr($filename, 0, -4);
            for ($offset = 0; $offset < $length;) {
                $part = mb_strcut($contents, $offset, self::MAX_OUTPUT_BYTES, 'UTF-8');
                if ($offset + strlen($part) < $length) {
                    $boundary = strrpos($part, "\n\nAccount #") ?: strrpos($part, "\n");
                    if ($boundary !== false && $boundary >= intdiv(self::MAX_OUTPUT_BYTES, 2)) {
                        $part = substr($part, 0, $boundary);
                    }
                }
                $parts[] = new TelegramDocumentPayload($part, $stem.'-part-'.(count($parts) + 1).'.txt');
                $offset += strlen($part);
            }

            return $parts;
        } catch (Throwable) {
            throw new InvalidArgumentException('TXT credential export is unavailable.');
        }
    }

    private function renderForCustomer(Order $order, Customer $customer): ?string
    {
        $order->loadMissing([
            'customer',
            'payments',
            'orderItems.stockItems',
            'orderItems.product',
        ]);

        // Only the owned order may supply credentials, never a callback or queue payload.
        $delivery = $this->credentialPresentation->forCustomer($customer, $order);
        $allocatedCredentialCount = $this->allocatedCredentialCount($order);
        if ($delivery->accountCount() === 0 && $allocatedCredentialCount === 0) {
            return null;
        }
        if ($delivery->accountCount() !== $allocatedCredentialCount) {
            throw new InvalidArgumentException('TXT credential projection is incomplete.');
        }

        return $this->contents($order, $delivery);
    }

    private function contents(Order $order, CredentialDelivery $delivery): string
    {
        $stars = $order->payments->first(fn (Payment $payment): bool => $payment->isTelegramStars() && $payment->status === PaymentStatus::Paid);
        $header = [
            'LHIE STORE',
            'Order : '.$this->displayLine($this->orderReference($order), 'Order reference'),
            'Items : '.$this->totalQuantity($order),
            ...($stars === null ? ['Invoice : '.url($this->invoiceUrls->show($order))] : [TelegramStarsCustomerInvoice::tender($stars)]),
            $this->translations->get('receipt.save_details', $this->locale->code($order->customer)),
        ];

        $sections = [];
        $emittedGuides = [];
        $knownGuides = [];
        foreach ($delivery->usageGuides() as $guide) {
            if (! is_array($guide)) {
                throw new InvalidArgumentException('TXT usage guide projection is invalid.');
            }

            $title = $this->singleLine($guide['title'] ?? null, 'Usage guide title');
            $url = $this->singleLine($guide['url'] ?? null, 'Usage guide URL');
            $knownGuides[$title."\n".$url] = ['title' => $title, 'url' => $url];
        }

        foreach ($delivery->groups() as $group) {
            $sections[] = $this->productSection($group, $emittedGuides, $knownGuides);
        }

        // A valid presentation derives these guides from the same groups. Keep
        // the aggregate projection authoritative if a future presentation adds
        // a guide that is not attached directly to a group.
        foreach ($knownGuides as $key => $guide) {
            if (isset($emittedGuides[$key])) {
                continue;
            }

            $sections[] = implode("\n", [
                'Usage guide : '.$guide['title'],
                'URL : '.$guide['url'],
            ]);
            $emittedGuides[$key] = true;
        }

        if ($sections === []) {
            throw new InvalidArgumentException('TXT credential export has no credential sections.');
        }

        return implode("\n\n", [implode("\n", $header), ...$sections]);
    }

    /**
     * @param  array<string, bool>  $emittedGuides
     * @param  array<string, array{title: string, url: string}>  $knownGuides
     */
    private function productSection(
        CredentialDeliveryProductGroup $group,
        array &$emittedGuides,
        array $knownGuides,
    ): string {
        $productName = $this->displayLine($group->productName(), 'Product name');
        $lines = ['Product : '.$productName];

        foreach ($group->accounts() as $account) {
            if (! $account instanceof CredentialDeliveryAccount || $account->number() < 1) {
                throw new InvalidArgumentException('TXT credential account projection is invalid.');
            }

            $lines[] = '';
            $lines[] = 'Account #'.$account->number();
            array_push($lines, ...$this->accountLines($account));

            $tutorial = $account->tutorial();
            if ($tutorial !== null && $tutorial !== $group->defaultTutorial()) {
                $lines[] = '';
                $lines[] = 'Delivery note :';
                array_push($lines, ...$this->blockLines($tutorial, 'Delivery note'));
            }
        }

        $defaultTutorial = $group->defaultTutorial();
        if ($defaultTutorial !== null) {
            $lines[] = '';
            $lines[] = 'Delivery note :';
            array_push($lines, ...$this->blockLines($defaultTutorial, 'Delivery note'));
        }

        $guide = $group->usageGuide();
        if ($guide !== null) {
            if (! is_array($guide)) {
                throw new InvalidArgumentException('TXT usage guide projection is invalid.');
            }

            $title = $this->singleLine($guide['title'] ?? null, 'Usage guide title');
            $url = $this->singleLine($guide['url'] ?? null, 'Usage guide URL');
            $key = $title."\n".$url;
            if (isset($knownGuides[$key]) && ! isset($emittedGuides[$key])) {
                $lines[] = '';
                $lines[] = 'Usage guide : '.$title;
                $lines[] = 'URL : '.$url;
                $emittedGuides[$key] = true;
            }
        }

        return implode("\n", $lines);
    }

    /** @return list<string> */
    private function accountLines(CredentialDeliveryAccount $account): array
    {
        if ($account->isLegacy()) {
            return $this->legacyLines($account->text());
        }

        $email = $this->credentialField($account->email(), 'email');
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('TXT structured email is invalid.');
        }
        $password = $this->credentialField($account->password(), 'password');
        $accessMethod = $account->accessMethod();
        if (! $accessMethod instanceof CredentialAccessMethod) {
            throw new InvalidArgumentException('TXT structured access method is invalid.');
        }

        $lines = [
            'email : '.$email,
            'password : '.$password,
        ];

        if ($account->readerMailLink() !== null) {
            $token = $this->credentialField($account->accessValue(), 'Akses Token');
            if (mb_strlen($token, 'UTF-8') > 3500 || ! $this->validOtpMailLink($account->readerMailLink())) {
                throw new InvalidArgumentException('TXT reader mail credential is invalid.');
            }

            $lines[] = 'akses token : '.$token;
            $lines[] = 'link reader mail : '.$account->readerMailLink();

            return $lines;
        }

        match ($accessMethod) {
            CredentialAccessMethod::None => $this->assertNoAccessValue($account->accessValue()),
            CredentialAccessMethod::OtpMailLink => $this->otpLines($lines, $account->accessValue()),
            CredentialAccessMethod::AuthToken => $this->authTokenLines($lines, $account->accessValue()),
        };

        return $lines;
    }

    /** @return list<string> */
    private function legacyLines(string $text): array
    {
        if ($text === '' || ! mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException('TXT legacy credential is invalid.');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text) === 1) {
            throw new InvalidArgumentException('TXT legacy credential contains unsafe characters.');
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $text);

        return explode("\n", $normalized);
    }

    /** @param list<string> $lines */
    private function otpLines(array &$lines, ?string $url): void
    {
        if (! $this->validOtpMailLink($url)) {
            throw new InvalidArgumentException('TXT OTP Mail Link is invalid.');
        }

        $lines[] = 'access: OTP Mail Link';
        $lines[] = 'OTP Mail Link : '.$url;
    }

    /** @param list<string> $lines */
    private function authTokenLines(array &$lines, ?string $token): void
    {
        $token = $this->credentialField($token, 'Auth Token');
        if (mb_strlen($token, 'UTF-8') > 3500) {
            throw new InvalidArgumentException('TXT Auth Token is too long.');
        }

        $lines[] = 'access: Auth Token';
        $lines[] = 'Auth Token : '.$token;
    }

    private function assertNoAccessValue(?string $accessValue): void
    {
        if ($accessValue !== null) {
            throw new InvalidArgumentException('TXT access value is not allowed for access method none.');
        }
    }

    private function validOtpMailLink(?string $url): bool
    {
        if ($url === null
            || mb_strlen($url, 'UTF-8') > 2048
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($url);
        $host = is_array($parts) ? ($parts['host'] ?? null) : null;
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';

        return $scheme === 'https'
            && is_string($host)
            && $host !== ''
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    private function credentialField(?string $value, string $field): string
    {
        if ($value === null
            || $value === ''
            || ! mb_check_encoding($value, 'UTF-8')
            || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException('TXT '.$field.' is invalid.');
        }

        return $value;
    }

    /** @return list<string> */
    private function blockLines(?string $value, string $field): array
    {
        if ($value === null || trim($value) === '' || ! mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('TXT '.$field.' is invalid.');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException('TXT '.$field.' contains unsafe characters.');
        }

        return explode("\n", str_replace(["\r\n", "\r"], "\n", $value));
    }

    private function singleLine(mixed $value, string $field): string
    {
        if (! is_string($value)
            || $value === ''
            || ! mb_check_encoding($value, 'UTF-8')
            || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException('TXT '.$field.' is invalid.');
        }

        return $value;
    }

    private function orderReference(Order $order): string
    {
        $invoice = $order->getAttribute('invoice_number');
        if (is_string($invoice) && trim($invoice) !== '') {
            return $invoice;
        }

        $key = $order->getKey();
        if ($key === null || (string) $key === '') {
            throw new InvalidArgumentException('TXT Order reference is unavailable.');
        }

        return (string) $key;
    }

    private function displayLine(mixed $value, string $field): string
    {
        if (! is_string($value) || $value === '' || ! mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('TXT '.$field.' is invalid.');
        }

        $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '';
        $value = trim($value);
        if ($value === '') {
            throw new InvalidArgumentException('TXT '.$field.' is invalid.');
        }

        return $value;
    }

    private function totalQuantity(Order $order): int
    {
        $total = 0;
        foreach ($order->orderItems as $item) {
            $quantity = $item->getAttribute('quantity');
            if (! is_int($quantity)) {
                $quantity = (int) $quantity;
            }
            if ($quantity < 0 || $total > PHP_INT_MAX - $quantity) {
                throw new InvalidArgumentException('TXT Order quantity is invalid.');
            }

            $total += $quantity;
        }

        return $total;
    }

    private function allocatedCredentialCount(Order $order): int
    {
        $count = 0;
        foreach ($order->orderItems as $item) {
            if (! $item->isLinkPackage()) {
                $count += $item->stockItems->whereNull('retired_at')->count();
            }
        }

        return $count;
    }

    private function filename(Order $order): string
    {
        $identifier = $this->orderReference($order);
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', $identifier) ?? '';
        $safe = preg_replace('/\.{2,}/', '.', $safe) ?? '';
        $safe = preg_replace('/-{2,}/', '-', $safe) ?? '';
        $safe = trim($safe, '.-');
        $safe = substr($safe, 0, 96);
        $safe = trim($safe, '.-');

        return 'lhie-store-'.($safe !== '' ? $safe : 'order').'.txt';
    }
}
