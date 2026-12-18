<?php
declare(strict_types=1);
$autoload = dirname(__DIR__) . '/vendor/autoload.php';
require is_file($autoload) ? $autoload : dirname(__DIR__, 3) . '/autoload.php';

function verifyTicket($ok, $label) {
    if (!$ok) {
        throw new RuntimeException($label);
    }
}

class TicketFixture {
    public static ?array $failure = null;
    public static array $rows = [];
    public static array $offsets = [];
    public static function response($method, $url, $headers) {
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        verifyTicket($method === 'GET' && isset($headers['Signature']) &&
            basename(parse_url($url, PHP_URL_PATH)) === 'GetWithdrawTickets' &&
            $params['OMSId'] === '1' && $params['AccountId'] === '42', 'signed ticket route');
        self::$offsets[] = (int) $params['StartIndex'];
        $page = array_slice(self::$rows, (int) $params['StartIndex'], (int) $params['Limit']);
        return str_replace('"decimal"', '1.234567890123456789', json_encode($page, JSON_THROW_ON_ERROR));
    }
}
$options = ['number' => 'strval', 'enableRateLimit' => false, 'apiKey' => 'fixture', 'uid' => '1',
    'login' => 'fixture@example.invalid', 'secret' => 'fixture', 'requiredCredentials' => ['password' => false]];
$sync = new class($options) extends ccxt\ndax {
    public function fetch($url, $method = 'GET', $headers = null, $body = null) {
        return $this->parse_json(TicketFixture::response($method, $url, $headers));
    }
};
$async = new class($options) extends ccxt\async\ndax {
    public function set_request_browser($connector) {
        $this->browser = new class {
            public function request($method, $url, $headers, $body) {
                $json = TicketFixture::response($method, $url, $headers);
                [$code, $body] = TicketFixture::$failure ?? [200, $json];
                return React\Promise\resolve(new React\Http\Message\Response($code, [], $body));
            }
        };
    }
};
foreach ([$sync, $async] as $exchange) {
    $exchange->accounts = [['id' => '42']];
    $exchange->set_markets([['id' => '1', 'symbol' => 'XRP/CAD', 'base' => 'XRP', 'quote' => 'CAD',
        'baseId' => '1', 'quoteId' => '2', 'spot' => true, 'type' => 'spot', 'precision' => [], 'limits' => []]],
        ['XRP' => ['id' => '1', 'code' => 'XRP'], 'CAD' => ['id' => '2', 'code' => 'CAD']]);
    $fetch = function (...$args) use ($exchange, $async) {
        $out = $exchange->fetch_withdrawals(...$args);
        return $exchange === $async ? React\Async\await($out) : $out;
    };
    $fixture = [];
    foreach (range(9, 1) as $i) {
        $fixture[] = ['AccountId' => 42, 'AssetId' => 1 + $i % 2, 'TicketNumber' => $i, 'Amount' => 'decimal',
            'FeeAmt' => '0.000000000000000001', 'Status' => 'FullyProcessed',
            'CreatedTimeStamp' => "2025-01-0{$i}T00:00:00.1234567", 'LastUpdateTimestamp' => 1740000000000];
    }
    TicketFixture::$rows = $fixture;
    TicketFixture::$offsets = [];
    $rows = $fetch(null, 0, 100, ['Limit' => 3]);
    verifyTicket(TicketFixture::$offsets === [0, 3, 6, 9] && count($rows) === 9, 'page coverage');
    foreach ($rows as $i => $row) {
        verifyTicket($row['id'] === (string) ($i + 1) && $row['type'] === 'withdrawal' &&
            $row['currency'] === ($i % 2 ? 'XRP' : 'CAD') && $row['status'] === 'ok' &&
            $row['timestamp'] === 1735689600123 + $i * 86400000 &&
            $row['fee']['currency'] === $row['currency'] && $row['amount'] === '1.234567890123456789' &&
            $row['fee']['cost'] === '0.000000000000000001', 'withdrawal or fee mapping');
    }
    verifyTicket(array_column($fetch('CAD', $rows[2]['timestamp'], 2), 'id') === ['3','5'], 'unified filters');
    TicketFixture::$rows = [];
    verifyTicket($fetch() === [], 'empty history');
    $ticket = array_change_key_case($fixture[0]);
    $ticket['createdtimestamp'] = 1735689600123;
    foreach ([5 => 'ok', 7 => 'pending', 3 => 'rejected', 6 => 'failed', 11 => 'canceled'] as $status => $expected) {
        TicketFixture::$rows = [['status' => $status] + $ticket];
        verifyTicket($fetch()[0]['status'] === $expected, 'numeric status');
    }
    foreach ([[$ticket, $ticket], [null], [['accountid' => 77] + $ticket], [['assetid' => 91] + $ticket],
        [['feeamt' => null] + $ticket], [['status' => 'unknown'] + $ticket], [['createdtimestamp' => 'bad'] + $ticket]] as $bad) {
        TicketFixture::$rows = $bad;
        try {
            $fetch(null, 0, 100, ['Limit' => 1]);
            throw new RuntimeException('Accepted invalid history');
        } catch (ccxt\ExchangeError $expected) {}
    }
}
foreach ([[404, '<html>missing</html>', ccxt\ExchangeNotAvailable::class],
    [404, '{"errorcode":20}', ccxt\PermissionDenied::class], [200, '{}', ccxt\ExchangeError::class]] as [$http, $body, $class]) {
    TicketFixture::$failure = [$http, $body];
    try {
        $fetch(null, 0, 100);
        throw new RuntimeException('Invalid ticket response accepted');
    } catch (Throwable $e) {
        verifyTicket(get_class($e) === $class, 'ticket exception ' . get_class($e));
    }
}
$async->close();
echo "NDAX signed sync and async ticket tests passed.\n";
