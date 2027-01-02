<?php

namespace App\Services\Admin;

use App\Enums\CredentialFormat;
use App\Exceptions\InvalidOrderTransition;
use App\Models\OrderItem;
use App\Models\ProductStockItem;
use App\Services\Credentials\LinkPackagePayload;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;

final class LocalFulfillmentInput
{
    private static function accounts(mixed $input): array
    {
        $data = Validator::make(['account' => $input], [
            'account' => ['required', 'array:format,credentials'],
            'account.format' => ['required', 'in:legacy,structured_account'],
            'account.credentials' => ['required', 'string', 'max:1048576'],
        ])->validate()['account'];

        return self::parseAccounts($data['format'], $data['credentials']);
    }

    public static function parseAccounts(string $format, string $credentials): array
    {
        if ($format === 'legacy') {
            return array_values(array_filter(
                array_map('trim', preg_split('/\r\n|\r|\n/', $credentials)),
                fn (string $line): bool => $line !== '',
            ));
        }

        try {
            $accounts = json_decode($credentials, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages(['credentials' => 'JSON akun tidak valid. Periksa format lalu kirim ulang.']);
        }
        if (! is_array($accounts) || ! array_is_list($accounts)
            || count(array_filter($accounts, 'is_array')) !== count($accounts)) {
            throw ValidationException::withMessages(['credentials' => 'Input Akun harus berupa daftar JSON akun.']);
        }

        return $accounts;
    }

    /**
     * Read the staged mixed format using the locked order's missing unit counts.
     * Raw input never becomes part of the preview or an allocation.
     */
    public static function packages(Collection $items, Collection $missing, array $input): array
    {
        $seenUrls = [];
        $allocatedPackages = ProductStockItem::query()->whereIn('order_item_id', $items->modelKeys())
            ->where('credential_format', CredentialFormat::LinkPackage)->get();
        foreach ($allocatedPackages as $stock) {
            foreach (LinkPackagePayload::fromArray($stock->credential_payload)->links as $url) {
                $seenUrls[$url] = true;
            }
        }

        $normalized = [];
        $preview = [];
        $errors = [];
        foreach ($items as $item) {
            $quantity = $missing->get($item->id, 0);
            $row = $input[$item->id] ?? null;
            if (! $item->isLinkPackage()) {
                if ($quantity > 0) {
                    try {
                        $normalized[$item->id] = self::accounts($row);
                    } catch (ValidationException) {
                        $errors["items.{$item->id}"] = ['Isi data akun lama dengan format yang dipilih.'];
                    }
                }

                continue;
            }
            self::assertPackageAllocations($item, $quantity, $allocatedPackages);
            if ($quantity === 0) {
                continue;
            }
            $positions = range($item->quantity - $quantity + 1, $item->quantity);
            $units = $row['units'] ?? [];
            if ((is_array($row) && array_diff(array_keys($row), ['units']) !== [])
                || ! is_array($units) || array_diff(array_keys($units), $positions) !== []) {
                $errors["items.{$item->id}"] = ['Unit Paket Link tidak cocok dengan invoice.'];

                continue;
            }
            foreach ($positions as $position) {
                $field = "items.{$item->id}.units.{$position}";
                try {
                    $origins = $item->link_package_origins;
                    $package = self::linkPackage($units[$position] ?? null, is_array($origins) && $origins !== [] ? $origins : LinkPackagePayload::DEFAULT_ORIGINS);
                    foreach ($package->links as $url) {
                        if (isset($seenUrls[$url])) {
                            throw new InvalidArgumentException('Tautan identik sudah digunakan pada unit lain dalam invoice ini.');
                        }
                    }
                    foreach ($package->links as $url) {
                        $seenUrls[$url] = true;
                    }
                    $normalized[$item->id][] = $package;
                    $devices = array_map(
                        fn (string $device): string => $device === 'tv' && $package->tvPairing ? 'Pairing TV' : LinkPackagePayload::label($device),
                        $package->devices(),
                    );
                    if ($package->cookies !== null) {
                        $devices[] = 'Cookie Netscape';
                    }
                    $preview[$field] = $devices;
                } catch (InvalidArgumentException $exception) {
                    $errors[$field] = [$exception->getMessage()];
                }
            }
        }

        return [$normalized, $preview, $errors];
    }

    private static function assertPackageAllocations(OrderItem $item, int $missing, Collection $allocated): void
    {
        $valid = $allocated->where('order_item_id', $item->id)->whereNull('retired_at')
            ->whereNull('supplier_purchase_id')->where('is_order_only', true)->count();
        if (! $item->manual_stock || $item->localQuantity() !== $item->quantity
            || $valid !== $item->quantity - $missing) {
            throw new InvalidOrderTransition('Alokasi Paket Link tidak cocok dengan snapshot invoice.');
        }
    }

    private static function linkPackage(mixed $input, array $origins): LinkPackagePayload
    {
        if (! is_array($input) || array_diff(array_keys($input), ['paste', 'note']) !== []
            || ! is_string($input['paste'] ?? null)
            || (isset($input['note']) && ! is_string($input['note']))) {
            throw new InvalidArgumentException('Isi satu blok Paket Link dan catatan opsional untuk unit ini.');
        }

        return LinkPackagePayload::parse($input['paste'], $input['note'] ?? null, $origins);
    }
}
