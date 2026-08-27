<?php
/**
 * Usage: php tests/acs_keepalive_client.php [host] [port]
 * Sends a full CWMP exchange over one TCP socket with Connection: keep-alive.
 */
declare(strict_types=1);

$host = $argv[1] ?? '127.0.0.1';
$port = (int)($argv[2] ?? 18755);
$fixture = __DIR__ . '/fixtures/huawei_tr181_inform.xml';
$inform = file_get_contents($fixture);
if ($inform === false) {
    throw new RuntimeException('Inform fixture unavailable');
}

function assertKeepAlive(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function sendRequest($socket, string $host, string $body): array {
    $headers = [
        'POST /ACS HTTP/1.1',
        'Host: ' . $host,
        'Authorization: Basic ' . base64_encode('xritms:xritms'),
        'User-Agent: XR-ITMS-KEEPALIVE-SMOKE',
        'Content-Type: text/xml; charset=utf-8',
        'SOAPAction: ""',
        'Content-Length: ' . strlen($body),
        'Connection: keep-alive',
        '',
        ''
    ];
    $request = implode("\r\n", $headers) . $body;
    $remaining = strlen($request);
    $offset = 0;
    while ($remaining > 0) {
        $written = fwrite($socket, substr($request, $offset));
        assertKeepAlive($written !== false && $written > 0, 'TCP connection closed while writing request');
        $offset += $written;
        $remaining -= $written;
    }

    $headerText = '';
    while (!str_contains($headerText, "\r\n\r\n")) {
        $chunk = fread($socket, 4096);
        assertKeepAlive($chunk !== false && $chunk !== '', 'TCP connection closed while reading response headers');
        $headerText .= $chunk;
    }
    [$rawHeaders, $bodyRemainder] = explode("\r\n\r\n", $headerText, 2);
    $lines = explode("\r\n", $rawHeaders);
    preg_match('#^HTTP/\d\.\d\s+(\d+)#', $lines[0] ?? '', $statusMatch);
    $status = (int)($statusMatch[1] ?? 0);
    $headersMap = [];
    foreach (array_slice($lines, 1) as $line) {
        if (strpos($line, ':') !== false) {
            [$name, $value] = explode(':', $line, 2);
            $headersMap[strtolower(trim($name))] = trim($value);
        }
    }
    $contentLength = (int)($headersMap['content-length'] ?? 0);
    $responseBody = $bodyRemainder;
    while (strlen($responseBody) < $contentLength) {
        $chunk = fread($socket, $contentLength - strlen($responseBody));
        assertKeepAlive($chunk !== false && $chunk !== '', 'TCP connection closed while reading response body');
        $responseBody .= $chunk;
    }
    return [$status, $headersMap, $responseBody];
}

$socket = stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 5);
assertKeepAlive($socket !== false, "Unable to connect: {$errstr} ({$errno})");
stream_set_timeout($socket, 5);

[$informStatus, $informHeaders, $informBody] = sendRequest($socket, "{$host}:{$port}", $inform);
assertKeepAlive($informStatus === 200, 'Inform did not receive HTTP 200');
assertKeepAlive(str_contains($informBody, '<cwmp:InformResponse>'), 'InformResponse is missing');
assertKeepAlive(($informHeaders['connection'] ?? '') !== 'close', 'Inform response closed the keep-alive connection');

[$commandStatus, $commandHeaders, $commandBody] = sendRequest($socket, "{$host}:{$port}", '');
assertKeepAlive($commandStatus === 200, 'Empty POST did not receive ACS command');
assertKeepAlive(str_contains($commandBody, '<cwmp:SetParameterValues>'), 'Expected SetParameterValues is missing');
assertKeepAlive(($commandHeaders['connection'] ?? '') !== 'close', 'ACS command response closed the keep-alive connection');

$cpeResponse = '<?xml version="1.0" encoding="UTF-8"?>'
    . '<soap-env:Envelope xmlns:soap-env="http://schemas.xmlsoap.org/soap/envelope/" xmlns:cwmp="urn:dslforum-org:cwmp-1-2">'
    . '<soap-env:Header><cwmp:ID soap-env:mustUnderstand="1">keepalive-response</cwmp:ID></soap-env:Header>'
    . '<soap-env:Body><cwmp:SetParameterValuesResponse><Status>0</Status></cwmp:SetParameterValuesResponse></soap-env:Body>'
    . '</soap-env:Envelope>';
[$finishStatus, $finishHeaders, $finishBody] = sendRequest($socket, "{$host}:{$port}", $cpeResponse);
assertKeepAlive($finishStatus === 204, 'SetParameterValuesResponse did not close the CWMP session with HTTP 204');
assertKeepAlive($finishBody === '', 'Final HTTP 204 response must not include a SOAP payload');
assertKeepAlive(($finishHeaders['connection'] ?? '') !== 'close', 'Final response closed the keep-alive connection before CPE can complete cleanly');

fclose($socket);
echo "Keep-alive smoke suite passed: one TCP connection completed Inform, empty POST, SetParameterValues and final HTTP 204.\n";
