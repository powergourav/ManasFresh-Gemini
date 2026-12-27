<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\Phone;
use ManasFresh\Core\Settings;

/**
 * Builds safe WhatsApp (wa.me) click-to-chat order and Pan-India shipping links.
 * Uses `whatsapp_number` setting when configured, otherwise falls back to `site_phone`.
 */
final class WhatsApp
{
    /**
     * Returns digits-only Indian WhatsApp number (e.g. "919820012345"), or null if disabled/invalid.
     */
    public static function numberDigits(): ?string
    {
        if (Settings::get('whatsapp_enabled', '1') === '0') {
            return null;
        }
        $raw = trim(Settings::get('whatsapp_number', ''));
        if ($raw === '') {
            $raw = trim(Settings::get('site_phone', ''));
        }
        $normalized = Phone::normalize($raw);
        if ($normalized === null) {
            return null;
        }
        return ltrim($normalized, '+');
    }

    public static function isEnabled(): bool
    {
        return self::numberDigits() !== null;
    }

    public static function link(?string $message = null): ?string
    {
        $digits = self::numberDigits();
        if ($digits === null) {
            return null;
        }
        $url = 'https://wa.me/' . $digits;
        $msg = trim((string) ($message ?? ''));
        if ($msg !== '') {
            $url .= '?text=' . rawurlencode($msg);
        }
        return $url;
    }

    public static function generalOrderLink(): ?string
    {
        $site = Settings::get('site_name', 'ManasFresh');
        return self::link("Namaste {$site}! I would like to explore your products and place an order. Could you please help me?");
    }

    /**
     * @param array<string, mixed> $product
     */
    public static function productOrderLink(array $product, string $priceFormatted, string $productUrl, int $qty = 1): ?string
    {
        $site = Settings::get('site_name', 'ManasFresh');
        $qty = max(1, min(50, $qty));
        $name = (string) ($product['name'] ?? 'Product');
        $sku = (string) ($product['sku'] ?? '');
        $unit = !empty($product['unit_label']) ? ' (' . (string) $product['unit_label'] . ')' : '';
        $inStock = !array_key_exists('in_stock', $product) || (bool) $product['in_stock'];

        if (!$inStock) {
            $lines = [
                "Namaste {$site}! I would like to enquire about restock for:",
                "• Product: {$name}{$unit}",
            ];
            if ($sku !== '') {
                $lines[] = "• SKU: {$sku}";
            }
            $lines[] = "• Link: {$productUrl}";
            $lines[] = "Please let me know when it will be available to order.";
            return self::link(implode("\n", $lines));
        }

        $lines = [
            "Namaste {$site}! I would like to order:",
            "• Product: {$name}{$unit}",
        ];
        if ($sku !== '') {
            $lines[] = "• SKU: {$sku}";
        }
        $lines[] = "• Price: {$priceFormatted} (incl. GST)";
        $lines[] = "• Quantity: {$qty}";
        $lines[] = "• Link: {$productUrl}";
        $lines[] = "Please confirm availability and payment steps.";
        return self::link(implode("\n", $lines));
    }

    /**
     * @param array<string, mixed> $product
     */
    public static function deliveryHelpLink(array $product, string $productUrl): ?string
    {
        $site = Settings::get('site_name', 'ManasFresh');
        $name = (string) ($product['name'] ?? 'Product');
        $unit = !empty($product['unit_label']) ? ' (' . (string) $product['unit_label'] . ')' : '';
        $lines = [
            "Namaste {$site}! Please share expected delivery time and COD eligibility for:",
            "• Product: {$name}{$unit}",
            "• Link: {$productUrl}",
            "My pincode is: ",
        ];
        return self::link(implode("\n", $lines));
    }
}
