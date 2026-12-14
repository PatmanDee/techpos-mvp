<?php

namespace App\Domain\Purchasing;

use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantPack;
use App\Domain\Catalogue\Unit;
use App\Domain\Licensing\LicenceState;
use App\Domain\Purchasing\Models\PurchaseOrder;
use App\Domain\Purchasing\Models\PurchaseOrderLine;
use App\Domain\Stock\Quantity;
use App\Domain\Stock\StockItems;
use App\Domain\Stock\StockPeople;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\Store;

/**
 * SUP-09, ADR 0028 part 10: the order as a WhatsApp message, and a wa.me
 * link that opens it in the owner's own WhatsApp (to the supplier's number,
 * or to a chat the owner picks when there is none). ZimOrbit sends nothing,
 * so no provider, consent record or message log is involved; a sender
 * behind Contracts/ can reuse this text when the Business API arrives
 * (Stage 8). The words come from the translation files; no prices.
 */
final class SupplierOrderMessage
{
    public static function text(PurchaseOrder $order): string
    {
        $business = Business::query()->findOrFail($order->business_id);
        $businessName = $business->trading_name ?? $business->name;
        $shop = Store::query()->whereKey($order->store_id)->value('name');
        $order->loadMissing('lines');
        $variants = ProductVariant::query()->with('product')->whereIn('id', $order->lines->pluck('variant_id'))->get()->keyBy('id');
        $packs = VariantPack::query()->whereIn('id', $order->lines->pluck('pack_id')->filter())->pluck('name', 'id');
        $sender = $order->membership_id === null ? null : (StockPeople::names([$order->membership_id])[$order->membership_id] ?? null);

        $lines = $order->lines->map(function (PurchaseOrderLine $line) use ($variants, $packs): string {
            $variant = $variants->get($line->variant_id);
            $unit = $variant === null ? Unit::Each : $variant->unit;
            $name = $variant === null ? '?' : StockItems::name($variant);
            $item = $line->supplier_code === null ? $name : self::say('item_coded', ['name' => $name, 'code' => $line->supplier_code]);
            $pack = $line->pack_id === null ? null : $packs->get($line->pack_id);

            return is_string($pack)
                ? self::say('line_pack', [
                    'position' => (string) $line->position,
                    'item' => $item,
                    'quantity' => Quantity::show($line->quantity),
                    'pack' => $pack,
                    'factor' => self::amount($line->pack_factor, $unit),
                    'units' => self::amount($line->base_quantity, $unit),
                ])
                : self::say('line', [
                    'position' => (string) $line->position,
                    'item' => $item,
                    'quantity' => self::amount($line->quantity, $unit),
                ]);
        })->all();

        $parts = [
            self::say('title', ['number' => $order->label(), 'business' => $businessName, 'shop' => is_string($shop) ? $shop : '']),
            $order->sent_at->setTimezone(LicenceState::timezone())->format('j M Y'),
            '',
            ...$lines,
            '',
        ];

        if ($order->note !== null && $order->note !== '') {
            $parts[] = self::say('note', ['note' => $order->note]);
            $parts[] = '';
        }

        $parts[] = self::say('closing');
        $parts[] = $sender === null ? $businessName : self::say('signature', ['name' => $sender, 'business' => $businessName]);

        return implode("\n", $parts);
    }

    /**
     * https://wa.me/263771234567?text=…, or https://wa.me/?text=… to let
     * the owner choose the chat.
     */
    public static function link(?string $whatsapp, string $text): string
    {
        $number = $whatsapp === null ? '' : ltrim($whatsapp, '+');

        return 'https://wa.me/'.$number.'?text='.rawurlencode($text);
    }

    /**
     * 6 for items sold each, 12.5 kg for the rest.
     */
    private static function amount(string $quantity, Unit $unit): string
    {
        return $unit === Unit::Each ? Quantity::show($quantity) : Quantity::show($quantity).' '.$unit->value;
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function say(string $key, array $replace = []): string
    {
        $text = __('backoffice.orders.message.'.$key, $replace);

        return is_string($text) ? $text : $key;
    }
}
