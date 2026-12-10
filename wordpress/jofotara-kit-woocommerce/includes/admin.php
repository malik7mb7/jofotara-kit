<?php

/** The settings screen and the order screen. */

declare(strict_types=1);

namespace JofotaraKit\WooCommerce;

const FIELDS = [
    'client_id' => 'Client ID',
    'secret_key' => 'Secret Key (leave empty to keep the saved one)',
    'tax_number' => 'Seller tax number',
    'seller_name' => 'Seller registered name',
    'income_source' => 'Income source sequence',
    'kind' => 'Invoice type',
    'zero_category' => 'Meaning of a line without tax (sales invoices)',
    'receivable_gateways' => 'Payment method IDs sent as receivable (comma separated)',
    'auto_send' => 'Send automatically when an order is completed',
];

const CHOICES = [
    'kind' => ['' => 'Choose', 'income' => 'Income invoice', 'sales' => 'General sales invoice'],
    'zero_category' => ['' => 'Refuse to send', 'Z' => 'Exempt (Z)', 'O' => 'Zero rated (O)'],
];

function sanitize_settings(mixed $input): array
{
    $input = is_array($input) ? $input : [];
    $old = settings();
    $clean = [];
    foreach (array_keys(FIELDS) as $key) {
        $raw = (string) ($input[$key] ?? '');
        // sanitize_text_field() would silently alter a key that holds "%41" or "<"; the client checks keys itself.
        $value = $key === 'client_id' || $key === 'secret_key' ? trim($raw) : sanitize_text_field($raw);
        $clean[$key] = isset(CHOICES[$key]) && !isset(CHOICES[$key][$value]) ? '' : $value;
    }
    // The saved secret is never printed, so an empty field means "keep it".
    if ($clean['secret_key'] === '') {
        $clean['secret_key'] = (string) ($old['secret_key'] ?? '');
    }
    return $clean;
}

function settings_page(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }
    $saved = settings();
    echo '<div class="wrap"><h1>JoFotara</h1>';
    echo '<p>Try one order first and confirm it appears in the JoFotara portal.</p>';
    echo '<form method="post" action="options.php">';
    settings_fields('jofotara_kit');
    echo '<table class="form-table" role="presentation">';
    foreach (FIELDS as $key => $label) {
        $name = esc_attr(SETTINGS . '[' . $key . ']');
        $id = esc_attr('jofotara-' . $key);
        $value = (string) ($saved[$key] ?? '');
        echo '<tr><th scope="row"><label for="' . $id . '">' . esc_html($label) . '</label></th><td>';
        if (isset(CHOICES[$key])) {
            echo '<select id="' . $id . '" name="' . $name . '">';
            foreach (CHOICES[$key] as $option => $text) {
                echo '<option value="' . esc_attr($option) . '"' . selected($value, $option, false) . '>'
                    . esc_html($text) . '</option>';
            }
            echo '</select>';
        } elseif ($key === 'auto_send') {
            echo '<input type="checkbox" id="' . $id . '" name="' . $name . '" value="1"'
                . checked($value, '1', false) . '>';
        } elseif ($key === 'secret_key') {
            echo '<input type="password" class="regular-text" id="' . $id . '" name="' . $name
                . '" value="" autocomplete="new-password">';
        } else {
            echo '<input type="text" class="regular-text" id="' . $id . '" name="' . $name
                . '" value="' . esc_attr($value) . '">';
        }
        echo '</td></tr>';
    }
    echo '</table>';
    submit_button();
    echo '</form></div>';
}

function order_panel(object $order): void
{
    $state = state($order);
    if ($state === []) {
        return;
    }
    echo '<p><strong>JoFotara:</strong> ' . esc_html((string) ($state['status'] ?? '')) . '</p>';
    if (!empty($state['qr'])) {
        echo '<p><strong>QR text:</strong><br><code style="word-break:break-all">'
            . esc_html((string) $state['qr']) . '</code></p>';
    }
}

/** Returns are not sent by the plugin, so tell the shop when one is due. */
function remind_return(int $orderId): void
{
    $order = wc_get_order($orderId);
    if ($order && in_array(state($order)['status'] ?? '', ['accepted', 'unknown', 'prepared'], true)) {
        $order->add_order_note(
            'JoFotara: this order was sent as an invoice. The plugin does not send returns; issue the return invoice yourself.',
        );
    }
}
