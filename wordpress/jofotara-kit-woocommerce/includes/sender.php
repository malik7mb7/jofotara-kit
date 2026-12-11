<?php

/** Sends one order to JoFotara. */

declare(strict_types=1);

namespace JofotaraKit\WooCommerce;

use Jofotara\Client;
use Jofotara\Invoice;
use Jofotara\JofotaraError;

const META = '_jofotara_kit';
const SETTINGS = 'jofotara_kit_settings';
const COUNTER = 'jofotara_kit_icv';
/** Longer than the HTTP timeout, so that a running send keeps its lock. */
const LOCK_SECONDS = 120;

function settings(): array
{
    $saved = get_option(SETTINGS, []);
    return is_array($saved) ? $saved : [];
}

/** Constants in wp-config.php win over the saved settings, so keys can stay out of the database. */
function credential(string $constant, string $key): string
{
    return defined($constant) ? (string) constant($constant) : (string) (settings()[$key] ?? '');
}

/** The saved state of an order. A copy made by cloning an order does not count. */
function state(object $order): array
{
    $state = $order->get_meta(META);
    return is_array($state) && ($state['order_id'] ?? null) === $order->get_id() ? $state : [];
}

/** The plain data that map_order() reads. */
function order_data(object $order): array
{
    $percents = [];
    foreach ($order->get_items('tax') as $tax) {
        $percents[$tax->get_rate_id()] = $tax->get_rate_percent();
    }

    $items = [];
    foreach (['line_item', 'fee', 'shipping'] as $type) {
        foreach ($order->get_items($type) as $item) {
            $rates = [];
            foreach ($item->get_taxes()['total'] ?? [] as $rateId => $value) {
                if ($value !== '') {
                    if (!isset($percents[$rateId])) {
                        throw new JofotaraError('tax', 'a tax rate of this order is missing; recalculate the order');
                    }
                    $rates[] = (string) $percents[$rateId];
                }
            }
            $total = $item->get_total();
            $items[] = [
                'name' => $item->get_name(),
                'quantity' => $type === 'line_item' ? $item->get_quantity() : 1,
                'subtotal' => $type === 'line_item' ? $item->get_subtotal() : $total,
                'total' => $total,
                'tax' => $item->get_total_tax(),
                'rates' => $rates,
            ];
        }
    }

    $name = trim((string) $order->get_billing_company());
    if ($name === '') {
        $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
    }

    return [
        'number' => (string) $order->get_order_number(),
        'status' => $order->get_status(),
        'currency' => $order->get_currency(),
        'payment_method' => $order->get_payment_method(),
        'country' => $order->get_shipping_country() ?: $order->get_billing_country(),
        'state' => $order->get_billing_state(),
        'postcode' => $order->get_billing_postcode(),
        'phone' => $order->get_billing_phone(),
        'name' => $name,
        'total' => $order->get_total(),
        'total_tax' => $order->get_total_tax(),
        'refunded' => $order->get_total_refunded(),
        'items' => $items,
    ];
}

/** The invoice counter (ICV). The database does the increment, so two orders never share a number. */
function next_counter(): int
{
    global $wpdb;
    $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')",
        COUNTER,
    ));
    $updated = $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->options} SET option_value = LAST_INSERT_ID(option_value + 1) WHERE option_name = %s",
        COUNTER,
    ));
    $next = (int) $wpdb->get_var('SELECT LAST_INSERT_ID()');
    if ($updated !== 1 || $next < 1) {
        throw new JofotaraError('counter', 'the invoice counter could not be increased');
    }
    return $next;
}

function lock(int $orderId): bool
{
    global $wpdb;
    $name = 'jofotara_kit_lock_' . $orderId;
    $until = (string) (time() + LOCK_SECONDS);
    $inserted = $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
        $name,
        $until,
    ));
    if ($inserted === 1) {
        return true;
    }
    // Take over a lock left behind by a request that died.
    return $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
        $until,
        $name,
        time(),
    )) === 1;
}

function unlock(int $orderId): void
{
    global $wpdb;
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", 'jofotara_kit_lock_' . $orderId));
}

/** The WordPress HTTP API as the transport of the library. $headers holds the keys, so stack traces hide it. */
function transport(string $url, #[\SensitiveParameter] array $headers, string $body, int $timeout): array
{
    $response = wp_remote_post($url, [
        'headers' => $headers,
        'body' => $body,
        'timeout' => $timeout,
        'redirection' => 0,
        'sslverify' => true,
    ]);
    if (is_wp_error($response)) {
        throw new \RuntimeException('network error');
    }
    return [
        'status' => (int) wp_remote_retrieve_response_code($response),
        'body' => (string) wp_remote_retrieve_body($response),
    ];
}

/**
 * @param string $mode "send"; "rebuild" to make the XML again from the order, keeping its number, UUID and counter;
 *                     "closed" to confirm resending an order that was cancelled or refunded in the meantime.
 */
function send(int $orderId, string $mode = 'send'): void
{
    $order = wc_get_order($orderId);
    if (!$order) {
        return;
    }
    if (!lock($orderId)) {
        $order->add_order_note('JoFotara: this order is already being sent.');
        return;
    }
    try {
        // Read again inside the lock: another request may have just finished.
        $order->read_meta_data(true);
        send_locked($order, $mode);
    } catch (JofotaraError $error) {
        $order->add_order_note('JoFotara: not sent. ' . esc_html($error->getMessage()));
    } finally {
        unlock($orderId);
    }
}

/** Cancelled, refunded or unpaid: not something to invoice without asking. */
function is_closed(object $order): bool
{
    return !in_array($order->get_status(), ['processing', 'completed'], true) || (float) $order->get_total_refunded() > 0;
}

/** Save, read back from the database, and refuse to go on when the invoice is not there. */
function save_state(object $order, array $state): void
{
    $order->update_meta_data(META, $state);
    $order->save();
    $order->read_meta_data(true);
    $saved = state($order);
    if (($saved['xml_b64'] ?? null) !== $state['xml_b64'] || ($saved['status'] ?? null) !== $state['status']) {
        throw new JofotaraError('storage', 'the invoice could not be saved on the order, so nothing was sent');
    }
}

function send_locked(object $order, string $mode): void
{
    $state = state($order);
    $status = $state['status'] ?? '';
    if ($status === 'accepted') {
        $order->add_order_note('JoFotara: already accepted; nothing was sent.');
        return;
    }
    // "prepared" means a send started and never reported back.
    $mayHaveArrived = $status === 'prepared' || $status === 'unknown';
    if ($mode === 'closed' && !$mayHaveArrived) {
        $order->add_order_note('JoFotara: there is no unanswered attempt to resend.');
        return;
    }
    $closed = is_closed($order);
    if ($closed && $mayHaveArrived && $mode === 'send') {
        $order->add_order_note(
            'JoFotara: not sent. This order is cancelled, refunded or unpaid, and an earlier attempt may have arrived. '
            . 'Check the portal. To resend the stored invoice anyway, use "JoFotara: resend a cancelled or refunded order". '
            . 'A return invoice may then be needed.',
        );
        return;
    }

    $settings = settings();
    $client = new Client(
        credential('JOFOTARA_CLIENT_ID', 'client_id'),
        credential('JOFOTARA_SECRET_KEY', 'secret_key'),
        (string) apply_filters('jofotara_kit_endpoint', Client::ENDPOINT),
        30,
        __NAMESPACE__ . '\\transport',
    );

    $build = $mode === 'rebuild' || !$mayHaveArrived;
    if ($build) {
        $data = order_data($order);
        $input = (array) apply_filters('jofotara_kit_invoice_input', map_order($data, $settings), $order);
        $input['number'] = $state['invoice_number'] ?? $input['number'];
        $input['uuid'] = $state['uuid'] ?? wp_generate_uuid4();
        $input['date'] = $state['date'] ?? current_time('Y-m-d');
        // Check everything before taking a counter number, so refused orders leave no gap.
        $input['counter'] = $state['counter'] ?? 1;
        check_totals(Invoice::build($input), $data, count($input['lines']));
        $input['counter'] = $state['counter'] ?? next_counter();
        $state = [
            'order_id' => $order->get_id(),
            'invoice_number' => $input['number'],
            'uuid' => $input['uuid'],
            'date' => $input['date'],
            'counter' => $input['counter'],
            // Base64, because WordPress removes backslashes from saved values.
            'xml_b64' => base64_encode(Invoice::build($input)['xml']),
        ];
    }

    // Save before sending: if the request dies, the same XML is sent next time.
    $state['status'] = $mayHaveArrived ? 'unknown' : 'prepared';
    save_state($order, $state);

    $result = $client->submit((string) base64_decode($state['xml_b64'], true));

    $outcome = $result['outcome'];
    // Wrong keys say nothing about an earlier attempt.
    $state['status'] = $outcome === 'unauthorized' && $mayHaveArrived ? 'unknown' : $outcome;
    $state['qr'] = $result['qr'];
    $state['number'] = $result['number'];
    $state['signed_invoice'] = $result['signedInvoice'];
    $state['warnings'] = $result['warnings'];
    $order->update_meta_data(META, $state);
    $order->save();

    $unknown = 'JoFotara: the answer is unknown (' . $result['message'] . '). ';
    $unknown .= $result['httpStatus'] === 500
        // Guide, page 101.
        ? 'HTTP 500 usually means a wrong tax number or income source sequence, less often wrong keys or a tax rate '
            . 'the department does not use. Correct it, then use "JoFotara: rebuild and send" (same number, UUID and counter).'
        : 'Use "Send to JoFotara" again; the same invoice will be resent.';
    $notes = [
        'accepted' => 'JoFotara: accepted. Put the QR code on the customer\'s invoice.',
        'rejected' => 'JoFotara: rejected. ' . $result['message'],
        'unauthorized' => 'JoFotara: ' . $result['message'] . '. Check the plugin settings.',
        'unknown' => $unknown,
    ];
    $note = $notes[$outcome];
    foreach ($result['warnings'] as $warning) {
        $note .= ' Warning: ' . $warning['message'];
    }
    if ($result['alreadySubmitted'] && $build && $mayHaveArrived) {
        $note .= ' JoFotara had already received an earlier attempt: check in the portal that it matches this order.';
    }
    if ($outcome === 'accepted' && $closed) {
        $note .= ' This order is cancelled, refunded or unpaid: a return invoice may be needed.';
    }
    $order->add_order_note(esc_html($note));
}
