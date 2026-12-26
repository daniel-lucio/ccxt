<?php

declare(strict_types=1);

// Offline regression test for both REST clients and the REST methods inherited by Pro.
// Run from the standalone fork or either application's installed package.
$autoload = dirname(__DIR__) . '/vendor/autoload.php';
require is_file($autoload) ? $autoload : dirname(__DIR__, 3) . '/autoload.php';

$cases = [
    ['empty', 404, '', ccxt\ExchangeNotAvailable::class],
    ['html', 404, '<html>PRIVATE_BODY</html>', ccxt\ExchangeNotAvailable::class],
    ['list', 404, '[]', ccxt\ExchangeNotAvailable::class],
    ['undocumented', 404, '{"result":false,"errormsg":"PRIVATE_BODY","errorcode":999}', ccxt\ExchangeNotAvailable::class],
    ['empty message', 404, '{"errormsg":null,"detail":"PRIVATE_BODY"}', ccxt\ExchangeNotAvailable::class],
    ['authorization code', 404, '{"errorcode":20,"detail":"PRIVATE_BODY"}', ccxt\PermissionDenied::class],
    ['authorization message', 404, '{"errormsg":"Not Authorized"}', ccxt\PermissionDenied::class],
    ['two factor', 404, '{"errormsg":"This endpoint requires 2FACode along with the payload PRIVATE_BODY"}', ccxt\AuthenticationError::class],
    ['missing order', 404, '{"errorcode":104,"errormsg":"Resource Not Found","detail":"PRIVATE_BODY"}', ccxt\OrderNotFound::class],
    ['bad instrument', 404, '{"errormsg":"Invalid InstrumentId: 10000"}', ccxt\BadSymbol::class],
    ['funds', 404, '{"errormsg":"Not_Enough_Funds"}', ccxt\InsufficientFunds::class],
    ['server', 404, '{"errormsg":"Server Error"}', ccxt\ExchangeError::class],
    ['regular success', 200, '{"result":true}', null],
    ['regular empty', 200, '', null],
    ['regular rejection', 200, '{"errormsg":"Not_Enough_Funds"}', ccxt\InsufficientFunds::class],
    ['regular unknown', 400, '{"errormsg":"Rejected"}', ccxt\ExchangeError::class],
    ['regular two factor', 200, '{"errormsg":"This endpoint requires 2FACode along with the payload"}', ccxt\AuthenticationError::class],
    ['unauthorized', 401, '', ccxt\AuthenticationError::class],
];

$count = 0;
foreach ([ccxt\ndax::class, ccxt\async\ndax::class, ccxt\pro\ndax::class] as $class) {
    $exchange = new $class();
    foreach ($cases as [$label, $status, $body, $expected]) {
        $url = 'https://example.invalid/GetTradesHistory?token=PRIVATE_URL';
        $error = null;
        try {
            $skip = $exchange->handle_errors($status, '', $url, 'GET', [], $body,
                json_decode($body, true), ['APIKey' => 'PRIVATE_KEY'], 'PRIVATE_REQUEST');
            if (!$skip) {
                $exchange->handle_http_status_code($status, '', $url, 'GET', $body);
            }
        } catch (Throwable $caught) {
            $error = $caught;
        }
        $actual = $error === null ? null : get_class($error);
        if ($actual !== $expected) {
            throw new RuntimeException("$class ($label) expected " . ($expected ?? 'success') . ', got ' . ($actual ?? 'success'));
        }
        if ($status === 404 && $error->getMessage() !== 'ndax HTTP 404 Not Found') {
            throw new RuntimeException("$class ($label) unexpected or unsafe 404 message");
        }
        ++$count;
    }
}
echo "NDAX error handling passed $count offline checks.\n";

// Exercise the real asynchronous GET pipeline, including status and JSON decoding.
// The injected browser has no network transport and the keys are dummy strings.
$adapter = new class([
    'apiKey' => 'PRIVATE_KEY', 'secret' => 'PRIVATE_SECRET', 'uid' => '1',
    'login' => 'fixture@example.invalid', 'requiredCredentials' => ['password' => false],
    'enableRateLimit' => false, 'number' => 'strval',
]) extends ccxt\async\ndax {
    public function set_request_browser($connector)
    {
        $this->browser = new class {
            public function request($method, $url, $headers, $body)
            {
                if ($method !== 'GET' || !isset($headers['Signature'])) {
                    throw new LogicException('Expected an offline signed GET');
                }
                $result = match (basename(parse_url($url, PHP_URL_PATH))) {
                    'GetUserAccounts' => new React\Http\Message\Response(200, [], '[42]'),
                    'GetTradesHistory' => new React\Http\Message\Response(404, [], '<html>PRIVATE_BODY</html>'),
                    default => throw new LogicException('Unexpected NDAX request'),
                };
                return React\Promise\resolve($result);
            }
        };
    }
};
$adapter->set_markets([['id' => '1', 'symbol' => 'XRP/CAD', 'base' => 'XRP', 'quote' => 'CAD',
    'baseId' => '1', 'quoteId' => '2', 'spot' => true, 'type' => 'spot', 'precision' => [], 'limits' => []]]);
try {
    React\Async\await($adapter->fetch_my_trades('XRP/CAD', 0, 10));
    throw new RuntimeException('NDAX missing history was silently accepted');
} catch (ccxt\ExchangeNotAvailable $failure) {
    if ($failure->getMessage() !== 'ndax HTTP 404 Not Found') {
        throw new RuntimeException('Unexpected asynchronous 404 message');
    }
} finally {
    $adapter->close();
}
echo "NDAX signed async history fixture passed.\n";
