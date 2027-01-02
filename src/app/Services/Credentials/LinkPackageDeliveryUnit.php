<?php

namespace App\Services\Credentials;

use App\Enums\CredentialFormat;

final readonly class LinkPackageDeliveryUnit
{
    public function __construct(
        public string $id,
        public string $orderItemId,
        public string $productName,
        public int $number,
        public LinkPackagePayload $package,
    ) {}

    public function toArray(): array
    {
        $links = [];
        foreach ($this->package->links as $device => $url) {
            $links[] = ['device' => $device, 'label' => LinkPackagePayload::label($device), 'url' => $url];
        }

        return [
            'id' => $this->id,
            'order_item_id' => $this->orderItemId,
            'product_name' => $this->productName,
            'number' => $this->number,
            'format' => CredentialFormat::LinkPackage->value,
            'links' => $links,
            ...($this->package->note === null ? [] : ['note' => $this->package->note]),
            ...($this->package->cookies === null ? [] : ['cookies' => $this->package->cookies]),
        ];
    }
}
