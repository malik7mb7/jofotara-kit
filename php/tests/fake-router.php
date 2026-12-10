<?php

// A pretend JoFotara for the PHP tests: php -S 127.0.0.1:8765 php/tests/fake-router.php

declare(strict_types=1);

$path = $_SERVER['REQUEST_URI'];

if ($path === '/redirect') {
    header('Location: /core/invoices/', true, 307);
    return true;
}
if ($path === '/slow') {
    sleep(2);
    return true;
}

header('Content-Type: application/json');
$keysOk = ($_SERVER['HTTP_CLIENT_ID'] ?? '') === 'test-client' && ($_SERVER['HTTP_SECRET_KEY'] ?? '') === 'test-secret';
if (!$keysOk) {
    http_response_code(403);
    echo '{"message":"Forbidden"}';
    return true;
}
$request = json_decode((string) file_get_contents('php://input'), true);
$xml = is_array($request) && is_string($request['invoice'] ?? null) ? (string) base64_decode($request['invoice'], true) : '';
$found = preg_match('~<cbc:ID>([^<]*)</cbc:ID><cbc:UUID>([^<]*)</cbc:UUID>~', $xml, $match) === 1;
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $path !== '/core/invoices/' || !$found) {
    http_response_code(400);
    echo '{"EINV_STATUS":"NOT_SUBMITTED","EINV_MESSAGE":"Not an invoice"}';
    return true;
}
echo json_encode([
    'EINV_STATUS' => 'SUBMITTED',
    'EINV_QR' => base64_encode("FAKE-QR {$match[2]}"),
    'EINV_NUM' => $match[1],
    'EINV_INV_UUID' => $match[2],
]);
return true;
