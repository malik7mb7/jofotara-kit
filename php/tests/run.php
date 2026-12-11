<?php

// Plain test runner: php php/tests/run.php

declare(strict_types=1);

require __DIR__ . '/../autoload.php';

use Jofotara\Client;
use Jofotara\Decimal;
use Jofotara\Invoice;
use Jofotara\JofotaraError;

error_reporting(E_ALL);
set_error_handler(static function (int $level, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $level, $file, $line);
});

$passed = 0;
$failed = [];
$test = static function (string $name, callable $body) use (&$passed, &$failed): void {
    try {
        $body();
        $passed++;
    } catch (Throwable $e) {
        $failed[] = "{$name}: {$e->getMessage()}";
    }
};
$same = static function (mixed $expected, mixed $actual): void {
    if ($expected !== $actual) {
        throw new RuntimeException('expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};
$throws = static function (callable $body, string $field) use ($same): void {
    try {
        $body();
    } catch (JofotaraError $e) {
        $same($field, $e->field);
        return;
    }
    throw new RuntimeException("expected an error on {$field}");
};

$cases = __DIR__ . '/../../tests/cases';
$read = static fn (string $file): string => (string) file_get_contents("{$cases}/{$file}");
$json = static fn (string $file): array => json_decode($read($file), true, 64, JSON_THROW_ON_ERROR);

foreach (glob("{$cases}/[!_]*.json") as $path) {
    $name = basename($path, '.json');
    $test("golden XML: {$name}", static fn () => $same($read("{$name}.xml"), Invoice::build($json("{$name}.json"))['xml'] . "\n"));
}

foreach ($json('_invalid.json') as $spec) {
    $test("refused: {$spec['name']}", static function () use ($spec, $json, $throws): void {
        $data = $json("{$spec['base']}.json");
        if (isset($spec['set'])) {
            $data = array_replace($data, $spec['set']);
        } else {
            $keys = explode('.', $spec['path']);
            $last = array_pop($keys);
            $node = &$data;
            foreach ($keys as $key) {
                $node = &$node[$key];
            }
            if (array_key_exists('value', $spec)) {
                $node[$last] = $spec['value'];
            } else {
                unset($node[$last]);
            }
            unset($node);
        }
        $throws(static fn () => Invoice::build($data), $spec['field']);
    });
}

foreach ($json('_responses.json') as $spec) {
    $test("answer: {$spec['name']}", static function () use ($spec, $same): void {
        $result = Client::classify($spec['httpStatus'], $spec['body']);
        $same($spec['outcome'], $result['outcome']);
        $same($spec['alreadySubmitted'], $result['alreadySubmitted']);
        $same($spec['message'], $result['message']);
        $same($spec['outcome'] === 'accepted', $result['qr'] !== null);
        if (isset($spec['errorCount'])) {
            $same($spec['errorCount'], count($result['errors']));
        }
        if (isset($spec['bodyType'])) {
            $same($spec['bodyType'], is_string($result['body']) ? 'text' : 'object');
        }
    });
}

$test('amounts are exact and rounded half up at the ninth decimal', static function () use ($same): void {
    $show = static fn (mixed $v): string => Decimal::format(Decimal::parse($v, 'x'));
    $same('0.100', $show(0.1));
    $same('0.300', $show(0.1 + 0.2));
    $same('12.3456', $show('12.3456'));
    $same('0.0000001', $show(1e-7));
    $same('0.000000001', $show(5e-10));
    $same('0.000', $show(4e-10));
    $same('99999999.999999999', $show('99999999.999999999'));
    $same('100000000.000', $show(100000000));
});

$test('too large and not-a-number values are refused', static function () use ($throws): void {
    foreach ([1e30, INF, NAN, 100000001, '100000000.000000001', null, [], true, "1\n", '1e3', -0.5] as $bad) {
        $throws(static fn () => Decimal::parse($bad, 'x'), 'x');
    }
});

$test('multiplication does not overflow', static function () use ($same, $throws): void {
    $max = Decimal::LIMIT;
    $same($max, Decimal::multiply($max, Decimal::SCALE, 'x'));
    $throws(static fn () => Decimal::multiply($max, $max, 'x'), 'x');
    $same('99999999.99999999', Decimal::format(Decimal::multiply(9999999999999999, 10 * Decimal::SCALE, 'x')));
});

$test('negative zero and whole-number floats are accepted', static function () use ($json, $same): void {
    $data = $json('sales-cash.json');
    $data['counter'] = 1.0;
    $data['lines'][0]['id'] = 1.0;
    $data['lines'][0]['discount'] = -0.0;
    $same(true, str_contains(Invoice::build($data)['xml'], '<cac:InvoiceLine><cbc:ID>1</cbc:ID>'));
});

$test('an empty list is read as no buyer', static function () use ($json, $same): void {
    $data = $json('sales-cash.json');
    unset($data['buyer']);
    $same(Invoice::build($data)['xml'], Invoice::build(['buyer' => []] + $data)['xml']);
});

$test('invalid UTF-8 is refused', static function () use ($json, $throws): void {
    $data = $json('sales-cash.json');
    $data['lines'][0]['name'] = "\xC3\x28";
    $throws(static fn () => Invoice::build($data), 'lines[0].name');
});

$test('the keys are hidden from dumps and error messages', static function () use ($same, $throws): void {
    $client = new Client('id', 'TOPSECRET');
    $same(false, str_contains(print_r($client, true), 'TOPSECRET'));
    ob_start();
    var_dump($client);
    $same(false, str_contains((string) ob_get_clean(), 'TOPSECRET'));
    foreach (['', 'a b', "abc\r\nX: 1"] as $bad) {
        $throws(static fn () => new Client('id', $bad), 'secretKey');
    }
});

$test('the endpoint must be https, or http on this computer', static function () use ($throws, $same): void {
    foreach (['http://example.com/', 'http://localhost.example.com/', 'ftp://localhost/', 'https://u:p@example.com/', 'nonsense', "https://a.example/\n", 'http://localhost\\@example.com/'] as $bad) {
        $throws(static fn () => new Client('id', 'k', $bad), 'endpoint');
    }
    foreach ([Client::ENDPOINT, 'http://localhost:1/', 'http://127.0.0.1:1/', 'http://[::1]:1/'] as $good) {
        new Client('id', 'k', $good);
    }
    $same('https://backend.jofotara.gov.jo/core/invoices/', Client::ENDPOINT);
});

// A real HTTP exchange with a local fake, through the built-in curl transport.
if (function_exists('curl_init') && function_exists('proc_open')) {
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr(stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    $log = tempnam(sys_get_temp_dir(), 'jof');
    $process = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/fake-router.php'],
        [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes,
    );
    for ($i = 0; $i < 100; $i++) {
        try {
            $socket = @fsockopen('127.0.0.1', $port);
        } catch (\ErrorException) {
            $socket = false; // The fake server is still starting.
        }
        if ($socket) {
            fclose($socket);
            break;
        }
        usleep(50_000);
    }
    $base = "http://127.0.0.1:{$port}";
    $xml = Invoice::build($json('sales-cash.json'))['xml'];

    $test('the request is the one the guide describes (p96)', static function () use ($base, $xml, $same): void {
        $result = (new Client('test-client', 'test-secret', "{$base}/core/invoices/"))->submit($xml);
        $same('accepted', $result['outcome']);
        $same('EIN0001', $result['number']);
    });
    $test('a proxy variable is ignored for this computer', static function () use ($base, $xml, $same): void {
        $before = getenv('http_proxy');
        putenv('http_proxy=http://127.0.0.1:1');
        try {
            $same('accepted', (new Client('test-client', 'test-secret', "{$base}/core/invoices/", 5))->submit($xml)['outcome']);
        } finally {
            putenv($before === false ? 'http_proxy' : "http_proxy={$before}");
        }
    });
    $test('wrong keys', static function () use ($base, $xml, $same): void {
        $same('unauthorized', (new Client('test-client', 'nope', "{$base}/core/invoices/"))->submit($xml)['outcome']);
    });
    $test('a redirect is not followed', static function () use ($base, $xml, $same): void {
        $result = (new Client('test-client', 'test-secret', "{$base}/redirect"))->submit($xml);
        $same('unknown', $result['outcome']);
        $same(307, $result['httpStatus']);
    });
    $test('a timeout is unknown, not rejected', static function () use ($base, $xml, $same): void {
        $result = (new Client('test-client', 'test-secret', "{$base}/slow", 1))->submit($xml);
        $same('unknown', $result['outcome']);
        $same(null, $result['httpStatus']);
        $same('No answer from JoFotara (timeout)', $result['message']);
    });

    proc_terminate($process);
    proc_close($process);
    @unlink($log);
} else {
    echo "SKIPPED: HTTP tests (curl or proc_open is missing)\n";
}

foreach ($failed as $failure) {
    echo "FAIL {$failure}\n";
}
echo "{$passed} passed, " . count($failed) . " failed\n";
exit($failed === [] ? 0 : 1);
