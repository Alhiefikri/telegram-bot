<?php

namespace App\Services\CustomerApi;

use App\Enums\OrderDeliveryFormat;
use Illuminate\Http\Request;

final class CustomerApiDeliveryCapabilities
{
    public static function supportsLinkPackages(Request $request): bool
    {
        $values = $request->headers->all('X-Delivery-Capabilities');

        return in_array(OrderDeliveryFormat::LinkPackage->value, array_map(trim(...), explode(',', implode(',', $values))), true);
    }
}
