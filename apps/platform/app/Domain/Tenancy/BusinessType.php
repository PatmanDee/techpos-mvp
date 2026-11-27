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

    public function label(): string
    {
        return match ($this) {
            self::Grocery => __('Grocery'),
            self::Hardware => __('Hardware'),
            self::Clothing => __('Clothing'),
            self::Pharmacy => __('Pharmacy'),
            self::PhoneShop => __('Phone shop'),
            self::Cosmetics => __('Cosmetics'),
            self::General => __('General shop'),
        };
    }
}
