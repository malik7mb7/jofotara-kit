<?php

/**
 * Turns plain order data into the input of Jofotara\Invoice::build().
 * No WordPress calls here, so the money rules can be tested on their own.
 */

declare(strict_types=1);

namespace JofotaraKit\WooCommerce;

use Jofotara\Decimal;
use Jofotara\Invoice;
use Jofotara\JofotaraError;

/** The difference tolerated between a line's tax and its rate, 0.001 JOD in the library's scaled units. */
const TOLERANCE = 1_000_000;
/** Between the invoice and the order totals: half a fils per line, and never more than 5 fils. */
const LINE_DRIFT = 500_000;
const MAX_DRIFT = 5_000_000;

/**
 * @param array<string, mixed> $order    See order_data() in sender.php.
 * @param array<string, mixed> $settings The plugin settings.
 * @return array<string, mixed> The input without uuid, counter and date.
 * @throws JofotaraError When the order cannot be turned into a correct invoice.
 */
function map_order(array $order, array $settings): array
{
    // A cancelled, failed or unpaid order is not a sale.
    if (!in_array($order['status'], ['processing', 'completed'], true)) {
        throw new JofotaraError('status', 'only processing or completed orders can be sent');
    }
    if ($order['currency'] !== 'JOD') {
        throw new JofotaraError('currency', 'only JOD orders can be sent');
    }
    if (!in_array($order['country'], ['', 'JO'], true)) {
        throw new JofotaraError('country', 'the plugin handles sales inside Jordan only; send export invoices with the library');
    }
    if (amount($order['refunded'], 'refunded') !== 0) {
        throw new JofotaraError('refunded', 'the order has a refund; issue this invoice by hand');
    }
    $kind = $settings['kind'] ?? '';
    if ($kind !== 'income' && $kind !== 'sales') {
        throw new JofotaraError('kind', 'choose the invoice type in the plugin settings');
    }

    $lines = [];
    foreach ($order['items'] as $index => $item) {
        $field = 'items[' . $index . ']';
        $quantity = amount($item['quantity'], "{$field}.quantity");
        $subtotal = amount($item['subtotal'], "{$field}.subtotal");
        $total = amount($item['total'], "{$field}.total");
        $tax = amount($item['tax'], "{$field}.tax");
        // Free gifts and free shipping have nothing to invoice, and a price of 0 is not accepted.
        if ($subtotal === 0 && $total === 0 && $tax === 0) {
            continue;
        }
        if ($quantity === 0 || $subtotal === 0) {
            throw new JofotaraError($field, 'has an amount but no quantity or no price');
        }
        if ($total > $subtotal) {
            throw new JofotaraError($field, 'costs more after discount than before it');
        }
        if (count($item['rates']) > 1) {
            throw new JofotaraError($field, 'has more than one tax rate');
        }

        // Round the unit price up, so that quantity x price never falls below the subtotal.
        $unitPrice = unit_price($subtotal, $quantity, $field);
        $gross = Decimal::multiply($quantity, $unitPrice, $field);
        $line = [
            'name' => plain((string) $item['name']),
            'quantity' => Decimal::format($quantity),
            'unitPrice' => Decimal::format($unitPrice),
            'discount' => Decimal::format(max(0, $gross - $total)),
        ];

        if ($kind === 'income') {
            if ($tax !== 0) {
                throw new JofotaraError($field, 'has sales tax, but the settings say income invoice');
            }
        } else {
            $percent = amount($item['rates'][0] ?? '0', "{$field}.rate");
            $rate = intdiv($percent, Decimal::SCALE);
            if ($percent % Decimal::SCALE !== 0 || !in_array($rate, Invoice::TAX_RATES, true)) {
                throw new JofotaraError($field, 'has a tax rate that JoFotara does not list');
            }
            if (abs(Decimal::percentOf($total, $rate) - $tax) > TOLERANCE) {
                throw new JofotaraError($field, 'tax does not match its rate (set WooCommerce to 3 decimals)');
            }
            $line['taxRate'] = $rate;
            if ($rate === 0) {
                $category = $settings['zero_category'] ?? '';
                if ($category !== 'Z' && $category !== 'O') {
                    throw new JofotaraError($field, 'has no tax; choose exempt or zero rated in the plugin settings');
                }
                $line['taxCategory'] = $category;
            }
        }
        $lines[] = $line;
    }
    if ($lines === []) {
        throw new JofotaraError('items', 'the order has nothing to invoice');
    }

    $receivable = array_filter(array_map('trim', explode(',', (string) ($settings['receivable_gateways'] ?? ''))));
    $buyer = ['name' => plain((string) $order['name'])];
    $phone = (string) preg_replace('/[\s()+\-]+/', '', (string) $order['phone']);
    if (preg_match('/^[0-9]{9,14}$/D', $phone) === 1) {
        $buyer['phone'] = $phone;
    }
    if (preg_match('/^[0-9A-Za-z]{1,5}$/D', (string) $order['postcode']) === 1) {
        $buyer['postalCode'] = (string) $order['postcode'];
    }
    if (in_array($order['state'], Invoice::GOVERNORATES, true)) {
        $buyer['governorate'] = $order['state'];
    }

    return [
        'number' => (string) $order['number'],
        'kind' => $kind,
        'payment' => in_array($order['payment_method'], $receivable, true) ? 'receivable' : 'cash',
        'seller' => [
            'taxNumber' => (string) ($settings['tax_number'] ?? ''),
            'name' => (string) ($settings['seller_name'] ?? ''),
            'incomeSourceSequence' => (string) ($settings['income_source'] ?? ''),
        ],
        'buyer' => $buyer,
        'lines' => $lines,
    ];
}

/**
 * Refuse to send an invoice whose totals differ from what the customer was charged.
 *
 * @param array{xml: string, totals: array<string, string>} $built
 * @param array<string, mixed> $order
 */
function check_totals(array $built, array $order, int $lineCount): void
{
    $allowed = min(LINE_DRIFT * max(1, $lineCount), MAX_DRIFT);
    foreach (['payable' => 'total', 'tax' => 'total_tax'] as $ours => $theirs) {
        $difference = Decimal::parse($built['totals'][$ours], $ours) - amount($order[$theirs], $theirs);
        if (abs($difference) > $allowed) {
            throw new JofotaraError(
                $theirs,
                "the invoice says {$built['totals'][$ours]} but the order says {$order[$theirs]}",
            );
        }
    }
}

/** WordPress keeps names with HTML entities ("&amp;"); the XML escapes them once, itself. */
function plain(string $text): string
{
    return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** A WooCommerce amount (string or float) as a scaled integer. Negative amounts are refused. */
function amount(mixed $value, string $field): int
{
    if ($value === '' || $value === null) {
        return 0;
    }
    if (!is_numeric($value)) {
        throw new JofotaraError($field, 'is not a number');
    }
    $number = round((float) $value, 9);
    if ($number < 0) {
        throw new JofotaraError($field, 'is negative; issue this invoice by hand');
    }
    return Decimal::parse($number === 0.0 ? 0 : $number, $field);
}

/** subtotal / quantity, rounded up at the ninth decimal. */
function unit_price(int $subtotal, int $quantity, string $field): int
{
    // Quantities are small, so a float estimate is corrected with exact integer steps.
    $price = (int) round($subtotal / $quantity * Decimal::SCALE);
    Decimal::check($price, $field);
    while (Decimal::multiply($quantity, $price, $field) < $subtotal) {
        $price += max(1, intdiv(($subtotal - Decimal::multiply($quantity, $price, $field)) * Decimal::SCALE, $quantity));
    }
    return $price;
}
