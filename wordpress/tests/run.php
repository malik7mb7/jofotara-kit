<?php

// Tests for the plugin with stand-ins for WordPress and WooCommerce: php wordpress/tests/run.php
// This is not a real WooCommerce; it checks the plugin's own rules.

declare(strict_types=1);

namespace {
    error_reporting(E_ALL);
    set_error_handler(static function (int $level, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $level, $file, $line);
    });

    define('ABSPATH', __DIR__);

    final class Fake
    {
        public static array $hooks = [];
        public static array $options = [];
        public static array $orders = [];
        public static array $requests = [];
        public static array $answers = [];
        public static array $queued = [];
        public static int $lastInsertId = 0;
        public static int $uuid = 0;
    }

    function add_action(string $name, callable|string $callback): void
    {
        Fake::$hooks[$name][] = $callback;
    }
    function add_filter(string $name, callable|string $callback): void
    {
        Fake::$hooks[$name][] = $callback;
    }
    function apply_filters(string $name, mixed $value, mixed ...$rest): mixed
    {
        foreach (Fake::$hooks[$name] ?? [] as $callback) {
            $value = $callback($value, ...$rest);
        }
        return $value;
    }
    function do_hook(string $name, mixed ...$arguments): void
    {
        foreach (Fake::$hooks[$name] ?? [] as $callback) {
            $callback(...$arguments);
        }
    }
    function register_activation_hook(string $file, callable $callback): void
    {
    }
    function get_option(string $name, mixed $default = false): mixed
    {
        return Fake::$options[$name] ?? $default;
    }
    function sanitize_text_field(string $value): string
    {
        return trim(strip_tags($value));
    }
    function esc_html(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES);
    }
    function esc_attr(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES);
    }
    function current_user_can(string $capability): bool
    {
        return true;
    }
    function settings_fields(string $group): void
    {
    }
    function submit_button(): void
    {
    }
    function selected(string $a, string $b, bool $echo): string
    {
        return $a === $b ? ' selected' : '';
    }
    function checked(string $a, string $b, bool $echo): string
    {
        return $a === $b ? ' checked' : '';
    }
    function wp_generate_uuid4(): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', ++Fake::$uuid);
    }
    function current_time(string $format): string
    {
        return '2026-03-05';
    }
    function as_enqueue_async_action(string $hook, array $arguments, string $group): void
    {
        Fake::$queued[] = [$hook, $arguments];
    }
    function wp_remote_post(string $url, array $arguments): array
    {
        Fake::$requests[] = ['url' => $url] + $arguments;
        $answer = array_shift(Fake::$answers) ?? [200, '{"EINV_STATUS":"SUBMITTED","EINV_QR":"QR-TEXT","EINV_NUM":"1001"}'];
        return $answer === 'down' ? ['error' => true] : ['code' => $answer[0], 'body' => $answer[1]];
    }
    function is_wp_error(array $response): bool
    {
        return isset($response['error']);
    }
    function wp_remote_retrieve_response_code(array $response): int
    {
        return $response['code'];
    }
    function wp_remote_retrieve_body(array $response): string
    {
        return $response['body'];
    }
    function wc_get_order(int $id): FakeOrder|false
    {
        return Fake::$orders[$id] ?? false;
    }

    /** Just enough of $wpdb for the lock and the counter. */
    $wpdb = new class {
        public string $options = 'wp_options';

        public function prepare(string $sql, mixed ...$values): array
        {
            return [$sql, $values];
        }

        public function query(array $query): int
        {
            [$sql, $v] = $query;
            if (str_starts_with($sql, 'INSERT IGNORE')) {
                if (isset(Fake::$options[$v[0]])) {
                    return 0;
                }
                Fake::$options[$v[0]] = $v[1] ?? '0';
                return 1;
            }
            if (str_contains($sql, 'LAST_INSERT_ID(option_value + 1)')) {
                Fake::$options[$v[0]] = Fake::$lastInsertId = (int) Fake::$options[$v[0]] + 1;
                return 1;
            }
            if (str_starts_with($sql, 'UPDATE')) {
                if ((int) Fake::$options[$v[1]] < $v[2]) {
                    Fake::$options[$v[1]] = $v[0];
                    return 1;
                }
                return 0;
            }
            unset(Fake::$options[$v[0]]);
            return 1;
        }

        public function get_var(string $sql): int
        {
            return Fake::$lastInsertId;
        }
    };

    final class FakeItem
    {
        public function __construct(private array $data)
        {
        }
        public function __call(string $method, array $arguments): mixed
        {
            return $this->data[substr($method, 4)];
        }
    }

    final class FakeOrder
    {
        public array $notes = [];
        public array $meta = [];
        private array $stored = [];
        public bool $failSave = false;

        public function __construct(public array $data)
        {
        }
        public function __call(string $method, array $arguments): mixed
        {
            return $this->data[substr($method, 4)] ?? '';
        }
        public function get_items(string $type = 'line_item'): array
        {
            return $this->data['items'][$type] ?? [];
        }
        public function get_meta(string $key): mixed
        {
            return $this->meta[$key] ?? '';
        }
        public function update_meta_data(string $key, mixed $value): void
        {
            $this->meta[$key] = $value;
        }
        public function read_meta_data(bool $force): void
        {
            $this->meta = $this->stored;
        }
        /** Like WordPress, saving removes backslashes from every string. */
        public function save(): void
        {
            if ($this->failSave) {
                return;
            }
            $unslash = static fn (mixed $v) => is_string($v) ? stripslashes($v) : $v;
            $walk = static function (mixed $value) use (&$walk, $unslash): mixed {
                return is_array($value) ? array_map($walk, $value) : $unslash($value);
            };
            $this->stored = $walk($this->meta);
        }
        public function add_order_note(string $note): void
        {
            $this->notes[] = $note;
        }
    }
}

namespace {
    require __DIR__ . '/../jofotara-kit-woocommerce/jofotara-kit-woocommerce.php';

    use Jofotara\JofotaraError;
    use function JofotaraKit\WooCommerce\amount;
    use function JofotaraKit\WooCommerce\map_order;

    const STATE = '_jofotara_kit';

    function item(string $name, int|float $quantity, string $subtotal, string $total, string $tax, array $rates = []): FakeItem
    {
        return new FakeItem([
            'name' => $name, 'quantity' => $quantity, 'subtotal' => $subtotal, 'total' => $total,
            'total_tax' => $tax, 'taxes' => ['total' => $rates],
        ]);
    }

    /** 2 x 10.000 with 16% tax, plus 3.000 shipping with 16% tax. */
    function sales_order(int $id, array $changes = []): FakeOrder
    {
        $order = new FakeOrder($changes + [
            'id' => $id, 'order_number' => (string) (1000 + $id), 'status' => 'completed', 'currency' => 'JOD', 'payment_method' => 'cod',
            'billing_country' => 'JO', 'shipping_country' => '', 'billing_state' => 'JO-AM', 'billing_postcode' => '11118',
            'billing_phone' => '+962 7 7788 8999', 'billing_company' => '', 'billing_first_name' => 'Sample',
            'billing_last_name' => 'Customer', 'total' => '26.680', 'total_tax' => '3.680', 'total_refunded' => 0,
            'items' => [
                'line_item' => [item('Coffee', 2, '20.000', '20.000', '3.200', [1 => '3.2'])],
                'shipping' => [item('Delivery', 1, '', '3.000', '0.480', [1 => '0.48'])],
                'tax' => [new FakeItem(['rate_id' => 1, 'rate_percent' => 16.0])],
            ],
        ]);
        return Fake::$orders[$id] = $order;
    }

    function reset_shop(array $settings = []): void
    {
        Fake::$options = [
            'jofotara_kit_settings' => $settings + [
                'client_id' => 'test-client', 'secret_key' => 'test-secret', 'tax_number' => '12345678',
                'seller_name' => 'Sample Shop', 'income_source' => '9932895', 'kind' => 'sales',
                'zero_category' => '', 'receivable_gateways' => 'cheque', 'auto_send' => '',
            ],
        ];
        Fake::$orders = Fake::$requests = Fake::$answers = Fake::$queued = [];
    }

    function sent_xml(int $n): string
    {
        return base64_decode(json_decode(Fake::$requests[$n]['body'], true)['invoice']);
    }

    function press_send(FakeOrder $order): void
    {
        do_hook('woocommerce_order_action_jofotara_kit_send', $order);
    }

    $passed = 0;
    $failed = [];
    $test = static function (string $name, callable $body) use (&$passed, &$failed): void {
        reset_shop();
        try {
            $body();
            $passed++;
        } catch (Throwable $e) {
            $failed[] = "{$name}: {$e->getMessage()} (line {$e->getLine()})";
        }
    };
    function same(mixed $expected, mixed $actual): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException('expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }
    function refused(callable $body, string $field): void
    {
        try {
            $body();
        } catch (JofotaraError $e) {
            same($field, $e->field);
            return;
        }
        throw new RuntimeException("expected an error on {$field}");
    }

    $test('a completed sales order is built, sent and stored', static function (): void {
        $order = sales_order(1);
        press_send($order);
        same(1, count(Fake::$requests));
        same('https://backend.jofotara.gov.jo/core/invoices/', Fake::$requests[0]['url']);
        same(0, Fake::$requests[0]['redirection']);
        same(true, Fake::$requests[0]['sslverify']);
        same('test-secret', Fake::$requests[0]['headers']['Secret-Key']);
        $xml = sent_xml(0);
        foreach (['<cbc:ID>1001</cbc:ID>', 'name="012">388<', '<cbc:PayableAmount currencyID="JO">26.680<',
            '<cbc:Telephone>962777888999<', '<cbc:CountrySubentityCode>JO-AM<', 'Sample Customer', '<cbc:Name>Delivery<'] as $part) {
            same(true, str_contains($xml, $part));
        }
        same('accepted', $order->meta[STATE]['status']);
        same('QR-TEXT', $order->meta[STATE]['qr']);
        same(1, $order->meta[STATE]['counter']);
        same(false, isset(Fake::$options['jofotara_kit_lock_1']));
        same(false, str_contains(implode(' ', $order->notes), 'test-secret'));
    });

    $test('an accepted order is never sent twice', static function (): void {
        $order = sales_order(1);
        press_send($order);
        press_send($order);
        same(1, count(Fake::$requests));
    });

    $test('after an unknown answer the very same XML is resent', static function (): void {
        $order = sales_order(1);
        Fake::$answers = ['down', [403, ''], [500, 'oops']];
        press_send($order);
        same('unknown', $order->meta[STATE]['status']);
        $order->data['total'] = '99.000'; // a later edit must not change what is resent
        press_send($order);
        same('unknown', $order->meta[STATE]['status']); // wrong keys say nothing about the first try
        press_send($order);
        press_send($order);
        same('accepted', $order->meta[STATE]['status']);
        same(4, count(Fake::$requests));
        same(sent_xml(0), sent_xml(3));
        same(1, Fake::$options['jofotara_kit_icv']);
    });

    $test('a rejected invoice is rebuilt with the same UUID and counter', static function (): void {
        $order = sales_order(1);
        Fake::$answers = [[400, '{"EINV_MESSAGE":"<b>Bad</b> tax number"}']];
        press_send($order);
        same('rejected', $order->meta[STATE]['status']);
        same(true, str_contains($order->notes[0], '&lt;b&gt;Bad'));
        $first = $order->meta[STATE];
        Fake::$options['jofotara_kit_settings']['tax_number'] = '87654321';
        press_send($order);
        same($first['uuid'], $order->meta[STATE]['uuid']);
        same($first['counter'], $order->meta[STATE]['counter']);
        same(true, str_contains(sent_xml(1), '<cbc:CompanyID>87654321<'));
    });

    $test('counters go up by one and refused orders use none', static function (): void {
        press_send(sales_order(1));
        $bad = sales_order(2, ['currency' => 'USD']);
        press_send($bad);
        press_send(sales_order(3));
        same(2, Fake::$orders[3]->meta[STATE]['counter']);
        same([], $bad->meta);
        same(true, str_contains($bad->notes[0], 'only JOD'));
        same(2, count(Fake::$requests));
    });

    $test('a locked order is not sent, and a stale lock is taken over', static function (): void {
        $order = sales_order(1);
        Fake::$options['jofotara_kit_lock_1'] = (string) (time() + 60);
        press_send($order);
        same(0, count(Fake::$requests));
        Fake::$options['jofotara_kit_lock_1'] = (string) (time() - 1);
        press_send($order);
        same(1, count(Fake::$requests));
    });

    $test('a cloned order does not inherit the sent state', static function (): void {
        $order = sales_order(1);
        press_send($order);
        $copy = sales_order(2);
        $copy->meta = $order->meta;
        $copy->save();
        press_send($copy);
        same(2, count(Fake::$requests));
        same(false, $copy->meta[STATE]['uuid'] === $order->meta[STATE]['uuid']);
    });

    $test('automatic sending is off until switched on, then queued', static function (): void {
        $order = sales_order(1);
        do_hook('woocommerce_order_status_completed', 1);
        same([], Fake::$queued);
        Fake::$options['jofotara_kit_settings']['auto_send'] = '1';
        do_hook('woocommerce_order_status_completed', 1);
        same([['jofotara_kit_async_send', [1]]], Fake::$queued);
        do_hook('jofotara_kit_async_send', 1);
        same('accepted', $order->meta[STATE]['status']);
    });

    $test('a refund or cancellation after sending leaves a reminder', static function (): void {
        $order = sales_order(1);
        do_hook('woocommerce_order_refunded', 1);
        same([], $order->notes);
        press_send($order);
        do_hook('woocommerce_order_refunded', 1);
        same(true, str_contains($order->notes[1], 'return invoice'));
    });

    $test('missing keys stop before anything is sent', static function (): void {
        Fake::$options['jofotara_kit_settings']['secret_key'] = '';
        $order = sales_order(1);
        press_send($order);
        same(0, count(Fake::$requests));
        same(true, str_contains($order->notes[0], 'secretKey'));
        same(false, isset(Fake::$options['jofotara_kit_icv']));
    });

    $test('totals that differ from the order are refused', static function (): void {
        $order = sales_order(1, ['total' => '27.000']);
        press_send($order);
        same(0, count(Fake::$requests));
        same(true, str_contains($order->notes[0], 'the order says 27.000'));
    });

    function action(FakeOrder $order, string $name): void
    {
        do_hook("woocommerce_order_action_jofotara_kit_{$name}", $order);
    }

    $test('after HTTP 500 the shop can rebuild with the same number, UUID and counter', static function (): void {
        $order = sales_order(1);
        Fake::$answers = [[500, ''], [500, '']];
        press_send($order);
        same(true, str_contains($order->notes[0], 'tax number'));
        same(true, str_contains($order->notes[0], 'rebuild and send'));
        Fake::$options['jofotara_kit_settings']['tax_number'] = '87654321';
        press_send($order); // a plain send still resends the old XML
        same(sent_xml(0), sent_xml(1));
        $order->data['order_number'] = '5555';
        action($order, 'rebuild');
        same(true, str_contains(sent_xml(2), '<cbc:CompanyID>87654321<'));
        same(true, str_contains(sent_xml(2), '<cbc:ID>1001</cbc:ID>'));
        preg_match('~<cbc:UUID>[^<]+</cbc:UUID>~', sent_xml(0), $first);
        same(true, str_contains(sent_xml(2), $first[0]));
        same(1, $order->meta[STATE]['counter']);
        same(1, Fake::$options['jofotara_kit_icv']);
        same('accepted', $order->meta[STATE]['status']);
        action($order, 'rebuild');
        same(3, count(Fake::$requests));
    });

    $test('a rebuild that turns out to be already submitted says so', static function (): void {
        $order = sales_order(1);
        Fake::$answers = [[500, ''], [200, '{"EINV_STATUS":"ALREADY_SUBMITTED","EINV_QR":"Q"}']];
        press_send($order);
        action($order, 'rebuild');
        same(true, str_contains($order->notes[1], 'check in the portal'));
    });

    $test('a cancelled or refunded order is only resent after a separate confirmation', static function (): void {
        foreach ([['status' => 'cancelled'], ['status' => 'refunded'], ['total_refunded' => '1.000']] as $i => $change) {
            reset_shop();
            $order = sales_order($i + 1);
            Fake::$answers = ['down'];
            press_send($order);
            $order->data = $change + $order->data;
            press_send($order);
            action($order, 'rebuild');
            same(1, count(Fake::$requests));
            same(true, str_contains($order->notes[1], 'return invoice'));
            action($order, 'resend_closed');
            same(2, count(Fake::$requests));
            same(sent_xml(0), sent_xml(1));
            same(true, str_contains(end($order->notes), 'return invoice may be needed'));
        }
    });

    $test('the confirmation does not send an order that was never attempted', static function (): void {
        $order = sales_order(1, ['status' => 'cancelled']);
        action($order, 'resend_closed');
        press_send($order);
        same(0, count(Fake::$requests));
    });

    $test('the stored XML survives WordPress removing backslashes', static function (): void {
        $order = sales_order(1, ['billing_company' => 'Back\\slash Co']);
        Fake::$answers = ['down'];
        press_send($order);
        press_send($order);
        same(true, str_contains(sent_xml(1), 'Back\\slash Co'));
        same(sent_xml(0), sent_xml(1));
    });

    $test('nothing is sent when the invoice cannot be saved', static function (): void {
        $order = sales_order(1);
        $order->failSave = true;
        press_send($order);
        same(0, count(Fake::$requests));
        same(true, str_contains($order->notes[0], 'could not be saved'));
        same(false, isset(Fake::$options['jofotara_kit_lock_1']));
    });

    $test('the signed invoice and the warnings of an accepted answer are kept', static function (): void {
        $order = sales_order(1);
        Fake::$answers = [[200, '{"EINV_STATUS":"SUBMITTED","EINV_QR":"Q","EINV_SINGED_INVOICE":"U0lHTkVE",'
            . '"EINV_RESULTS":{"WARNINGS":[{"EINV_CODE":"W1","EINV_MESSAGE":"Check the <date>"}]}}']];
        press_send($order);
        same('U0lHTkVE', $order->meta[STATE]['signed_invoice']);
        same('Check the <date>', $order->meta[STATE]['warnings'][0]['message']);
        same(true, str_contains($order->notes[0], 'Warning: Check the &lt;date&gt;'));
    });

    $test('HTML entities in names are escaped once', static function (): void {
        $order = sales_order(1, ['billing_company' => 'Salt &amp; Pepper']);
        $order->data['items']['line_item'] = [item('Mug 12&quot; &#8211; blue', 2, '20.000', '20.000', '3.200', [1 => '3.2'])];
        $order->data['items']['shipping'] = [item('Door &amp; delivery', 1, '', '3.000', '0.480', [1 => '0.48'])];
        press_send($order);
        $xml = sent_xml(0);
        same(true, str_contains($xml, '<cbc:RegistrationName>Salt &amp; Pepper<'));
        same(true, str_contains($xml, '<cbc:Name>Mug 12&quot; – blue<'));
        same(true, str_contains($xml, '<cbc:Name>Door &amp; delivery<'));
        same(false, str_contains($xml, '&amp;amp;'));
    });

    $test('the total tolerance does not grow with the number of lines', static function (): void {
        $built = ['totals' => ['payable' => '1000.000', 'tax' => '0.000']];
        $check = static fn (string $total, int $lines) => JofotaraKit\WooCommerce\check_totals(
            $built,
            ['total' => $total, 'total_tax' => '0'],
            $lines,
        );
        $check('1000.0005', 1);
        refused(static fn () => $check('1000.001', 1), 'total');
        $check('1000.002', 4);
        $check('1000.005', 1000);
        refused(static fn () => $check('1000.006', 1000), 'total');
        refused(static fn () => $check('1000.9', 1000), 'total');
    });

    $base = static fn (array $changes = []): array => $changes + [
        'number' => '7', 'status' => 'processing', 'currency' => 'JOD', 'payment_method' => 'cod', 'country' => 'JO', 'state' => 'Amman',
        'postcode' => '', 'phone' => '', 'name' => 'A', 'total' => '10', 'total_tax' => '0', 'refunded' => 0,
        'items' => [['name' => 'X', 'quantity' => 3, 'subtotal' => '10', 'total' => '9', 'tax' => '0', 'rates' => []]],
    ];
    $settings = static fn (array $changes = []): array => $changes + [
        'kind' => 'income', 'tax_number' => '1', 'seller_name' => 'S', 'income_source' => '2',
    ];

    $test('a price that does not divide evenly keeps the charged total', static function () use ($base, $settings): void {
        $input = map_order($base(), $settings());
        same(['name' => 'X', 'quantity' => '3.000', 'unitPrice' => '3.333333334', 'discount' => '1.000000002'], $input['lines'][0]);
        $built = Jofotara\Invoice::build($input + [
            'uuid' => '00000000-0000-4000-8000-000000000001', 'date' => '2026-03-05', 'counter' => 1,
        ]);
        same('9.000', $built['totals']['payable']);
    });

    $test('receivable gateways, odd state codes and free items', static function () use ($base, $settings): void {
        $data = $base(['payment_method' => 'cheque']);
        $data['items'][] = ['name' => 'Gift', 'quantity' => 1, 'subtotal' => '0', 'total' => '0', 'tax' => '0', 'rates' => []];
        $input = map_order($data, $settings(['receivable_gateways' => 'bacs, cheque']));
        same('receivable', $input['payment']);
        same(1, count($input['lines']));
        same(['name' => 'A'], $input['buyer']);
    });

    $test('orders the plugin cannot express are refused', static function () use ($base, $settings): void {
        $line = static fn (array $c): array => [$c + ['name' => 'X', 'quantity' => 1, 'subtotal' => '10', 'total' => '10', 'tax' => '0', 'rates' => []]];
        foreach (['cancelled', 'failed', 'pending', 'on-hold', 'refunded'] as $status) {
            refused(static fn () => map_order($base(['status' => $status]), $settings()), 'status');
        }
        refused(static fn () => map_order($base(['country' => 'SA']), $settings()), 'country');
        refused(static fn () => map_order($base(['refunded' => '1.000']), $settings()), 'refunded');
        refused(static fn () => map_order($base(), []), 'kind');
        refused(static fn () => map_order($base(['items' => []]), $settings()), 'items');
        refused(static fn () => map_order($base(['items' => $line(['total' => '11'])]), $settings()), 'items[0]');
        refused(static fn () => map_order($base(['items' => $line(['subtotal' => '-1'])]), $settings()), 'items[0].subtotal');
        refused(static fn () => map_order($base(['items' => $line(['tax' => '1.6', 'rates' => ['16']])]), $settings()), 'items[0]');
        $sales = $settings(['kind' => 'sales']);
        refused(static fn () => map_order($base(['items' => $line([])]), $sales), 'items[0]');
        refused(static fn () => map_order($base(['items' => $line(['tax' => '1.5', 'rates' => ['15']])]), $sales), 'items[0]');
        refused(static fn () => map_order($base(['items' => $line(['tax' => '2.6', 'rates' => ['16', '10']])]), $sales), 'items[0]');
        refused(static fn () => map_order($base(['items' => $line(['tax' => '1.61', 'rates' => ['16']])]), $sales), 'items[0]');
        same('Z', map_order($base(['items' => $line([])]), $settings(['kind' => 'sales', 'zero_category' => 'Z']))['lines'][0]['taxCategory']);
    });

    $test('amounts from WooCommerce floats are read exactly', static function (): void {
        same(300_000_000, amount(0.1 + 0.2, 'x'));
        same(0, amount('', 'x'));
        same(0, amount(1e-12, 'x'));
    });

    $test('the keys passed to the HTTP transport are hidden from stack traces', static function (): void {
        $headers = (new ReflectionFunction('JofotaraKit\\WooCommerce\\transport'))->getParameters()[1];
        same('headers', $headers->getName());
        same(1, count($headers->getAttributes(SensitiveParameter::class)));
    });

    $test('the settings keep the secret and never print it', static function (): void {
        $clean = JofotaraKit\WooCommerce\sanitize_settings(['client_id' => ' a%41<b ', 'secret_key' => '', 'kind' => 'special']);
        same('a%41<b', $clean['client_id']);
        same('test-secret', $clean['secret_key']);
        same('', $clean['kind']);
        ob_start();
        JofotaraKit\WooCommerce\settings_page();
        same(false, str_contains((string) ob_get_clean(), 'test-secret'));
    });

    foreach ($failed as $failure) {
        echo "FAIL {$failure}\n";
    }
    echo "{$passed} passed, " . count($failed) . " failed\n";
    exit($failed === [] ? 0 : 1);
}
