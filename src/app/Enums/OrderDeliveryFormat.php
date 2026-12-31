<?php

namespace App\Enums;

enum OrderDeliveryFormat: string
{
    case Account = 'account';
    case LinkPackage = 'link_package';
}
