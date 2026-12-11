<?php

declare(strict_types=1);

namespace Jofotara;

/** Sends an invoice to JoFotara and sorts the answer into one of four outcomes. */
final class Client
{
    public const ENDPOINT = 'https://backend.jofotara.gov.jo/core/invoices/';

    private const LOOPBACK = ['localhost', '127.0.0.1', '[::1]'];

    private readonly string $clientId;
    private readonly string $secretKey;
    private readonly string $endpoint;
    private readonly int $timeout;
    /** @var callable|null */
    private $transport;

    /**
     * @param string $clientId From the device-linking screen in the JoFotara portal.
     * @param callable|null $transport fn(string $url, array $headers, string $body, int $timeout): array{status: int, body: string}
     *                                 It must not follow redirects, and throws when there is no answer.
     */
    public function __construct(
        #[\SensitiveParameter] string $clientId,
        #[\SensitiveParameter] string $secretKey,
        string $endpoint = self::ENDPOINT,
        int $timeout = 30,
        ?callable $transport = null,
    ) {
        $this->clientId = self::credential($clientId, 'clientId');
        $this->secretKey = self::credential($secretKey, 'secretKey');
        $this->endpoint = self::checkEndpoint($endpoint);
        $this->timeout = max(1, $timeout);
        $this->transport = $transport;
    }

    /** Keeps the keys out of var_dump() and print_r(). */
    public function __debugInfo(): array
    {
        return ['endpoint' => $this->endpoint, 'timeout' => $this->timeout];
    }

    /**
     * Send the XML once. It never retries: after "unknown", resend the very same XML.
     *
     * @param string $xml The "xml" returned by Invoice::build().
     * @return array<string, mixed> See classify().
     */
    public function submit(string $xml): array
    {
        if (!str_starts_with($xml, '<?xml')) {
            throw new JofotaraError('xml', 'must be the XML from Invoice::build()');
        }
        $headers = [
            'Client-Id' => $this->clientId,
            'Secret-Key' => $this->secretKey,
            'Content-Type' => 'application/json',
        ];
        $body = json_encode(['invoice' => base64_encode($xml)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $send = $this->transport ?? self::curl(...);
        try {
            $response = $send($this->endpoint, $headers, $body, $this->timeout);
        } catch (\RuntimeException $error) {
            return ['httpStatus' => null, 'message' => "No answer from JoFotara ({$error->getMessage()})"]
                + self::classify(0, '');
        }
        return self::classify($response['status'], $response['body']);
    }

    /**
     * Read an HTTP answer from JoFotara.
     * outcome: "accepted" (keep the QR), "rejected" (fix and resend with the same number and UUID),
     * "unauthorized" (check the credentials), "unknown" (it may or may not have arrived: resend the same XML).
     *
     * @return array<string, mixed>
     */
    public static function classify(int $httpStatus, string $bodyText): array
    {
        $decoded = json_decode($bodyText, true);
        // PHP decodes both {} and [] to an empty array; only a JSON object counts, as in the other libraries.
        $isObject = is_array($decoded)
            && (!array_is_list($decoded) || ($decoded === [] && str_starts_with(ltrim($bodyText, " \t\n\r"), '{')));
        $body = $isObject ? $decoded : null;
        $string = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? $v : null;
        $entries = static function (mixed $list): array {
            if (!is_array($list) || !array_is_list($list)) {
                return [];
            }
            $text = static fn (mixed $e, string $key): string => is_array($e) && is_string($e[$key] ?? null) ? $e[$key] : '';
            return array_values(array_map(static fn (mixed $e): array => [
                'code' => $text($e, 'EINV_CODE'),
                'category' => $text($e, 'EINV_CATEGORY'),
                'message' => $text($e, 'EINV_MESSAGE'),
            ], $list));
        };

        $status = $string($body['EINV_STATUS'] ?? null);
        $results = is_array($body['EINV_RESULTS'] ?? null) ? $body['EINV_RESULTS'] : [];
        $errors = array_merge($entries($results['ERRORS'] ?? null), $entries($body['ERRORS'] ?? null));
        $note = $string($body['EINV_MESSAGE'] ?? null);
        if ($note !== null) {
            $errors[] = ['code' => '', 'category' => '', 'message' => $note];
        }

        $ok = $httpStatus >= 200 && $httpStatus < 300;
        // The guide (p104) says EINV_STATUS decides, not the HTTP code: a 400 that says submitted is not a rejection.
        $saysSubmitted = $status === 'SUBMITTED' || $status === 'ALREADY_SUBMITTED';
        $qr = $string($body['EINV_QR'] ?? null);
        $outcome = 'unknown';
        $message = '';
        if ($httpStatus === 401 || $httpStatus === 403) {
            $outcome = 'unauthorized';
            $message = 'JoFotara refused the Client-Id or Secret-Key';
        } elseif (($ok && $status === 'NOT_SUBMITTED') || ($httpStatus === 400 && !$saysSubmitted)) {
            $outcome = 'rejected';
            $message = ($errors[0]['message'] ?? '') ?: 'JoFotara did not accept the invoice';
        } elseif ($ok && $saysSubmitted) {
            if ($qr !== null) {
                $outcome = 'accepted';
            } else {
                $message = 'The answer says submitted but has no QR code';
            }
        } else {
            $message = "Unexpected answer (HTTP {$httpStatus})";
        }

        return [
            'outcome' => $outcome,
            'httpStatus' => $httpStatus,
            'status' => $status,
            'alreadySubmitted' => $outcome === 'accepted' && $status === 'ALREADY_SUBMITTED',
            'qr' => $outcome === 'accepted' ? $qr : null,
            'signedInvoice' => $string($body['EINV_SINGED_INVOICE'] ?? null), // spelled this way by the API
            'number' => $string($body['EINV_NUM'] ?? null),
            'uuid' => $string($body['EINV_INV_UUID'] ?? null),
            'errors' => $errors,
            'warnings' => $entries($results['WARNINGS'] ?? null),
            'message' => $message,
            'body' => $body ?? substr($bodyText, 0, 2000),
        ];
    }

    private static function credential(#[\SensitiveParameter] string $value, string $field): string
    {
        // The value is never put in an error message.
        if (preg_match('/^[\x21-\x7E]+$/D', $value) !== 1) {
            throw new JofotaraError($field, 'is required and may not contain spaces or line breaks');
        }
        return $value;
    }

    private static function checkEndpoint(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $local = $scheme === 'http' && in_array($host, self::LOOPBACK, true);
        if (
            preg_match('/^[\x21-\x5B\x5D-\x7E]+$/D', $url) !== 1
            || $host === ''
            || ($scheme !== 'https' && !$local)
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            throw new JofotaraError('endpoint', 'must use https (plain http is allowed for localhost only)');
        }
        return $url;
    }

    /** @return array{status: int, body: string} */
    private static function curl(string $url, #[\SensitiveParameter] array $headers, string $body, int $timeout): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('the PHP curl extension is not installed');
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        $handle = curl_init($url);
        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [...$lines, 'Expect:'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false, // a redirect must not carry the keys elsewhere
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        // An http_proxy variable must not carry the keys of a local test call to another machine.
        if (in_array(strtolower((string) parse_url($url, PHP_URL_HOST)), self::LOOPBACK, true)) {
            $options[CURLOPT_PROXY] = '';
        }
        curl_setopt_array($handle, $options);
        $response = curl_exec($handle);
        if ($response === false) {
            throw new \RuntimeException(curl_errno($handle) === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'network error');
        }
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => (string) $response];
    }
}
