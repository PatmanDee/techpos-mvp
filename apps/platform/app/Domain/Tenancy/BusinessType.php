<?php

namespace App\Domain\Tenancy;

/**
 * ONB-05: business templates that preload categories and settings.
 */
enum BusinessType: string
{
    case Grocery = 'grocery';
    case Hardware = 'hardware';
    case Clothing = 'clothing';
    case Pharmacy = 'pharmacy';
    case PhoneShop = 'phone_shop';
    case Cosmetics = 'cosmetics';
    case General = 'general';
}
