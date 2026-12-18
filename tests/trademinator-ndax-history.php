<?php
declare(strict_types=1);
$autoload = dirname(__DIR__) . '/vendor/autoload.php';
require is_file($autoload) ? $autoload : dirname(__DIR__, 3) . '/autoload.php';

function checkHistory($ok, $label) {
    if (!$ok) { throw new RuntimeException($label); }
}
class HistoryFixture {
    public static array $trades = [], $offsets = [], $deposits = [], $credits = [];
    public static int $reads = 0;
    public static bool $repeat = false, $encoded = false;
    public static function response($method, $url, $headers) {
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        checkHistory($method === 'GET' && isset($headers['Signature']) && $q['AccountId'] === '42', 'signed GET');
        switch (basename(parse_url($url, PHP_URL_PATH))) {
            case 'GetTradesHistory':
                $offset = (int)($q['StartIndex'] ?? 0);
                self::$offsets[] = $offset;
                $rows = array_slice(self::$trades, self::$repeat ? 0 : $offset, (int)$q['Depth']);
                break;
            case 'GetDeposits':
                $rows = self::$deposits;
                break;
            case 'GetAccountDepositTransactions':
                ++self::$reads;
                $rows = self::$credits;
                break;
            default: throw new LogicException('Unexpected request');
        }
        $json = str_replace('"exact"', '586.22083400000000000000000000', json_encode($rows, JSON_THROW_ON_ERROR));
        return self::$encoded && str_ends_with(parse_url($url, PHP_URL_PATH), '/GetDeposits') ? json_encode($json) : $json;
    }
}
$options = ['number' => 'strval', 'enableRateLimit' => false, 'apiKey' => 'fixture', 'uid' => '1',
    'login' => 'fixture@example.invalid', 'secret' => 'fixture', 'requiredCredentials' => ['password' => false]];
$sync = new class($options) extends ccxt\ndax {
    public function fetch($url, $method = 'GET', $headers = null, $body = null) {
        return $this->parse_json(HistoryFixture::response($method, $url, $headers));
    }
};
$async = new class($options) extends ccxt\async\ndax {
    public function set_request_browser($connector) {
        $this->browser = new class {
            public function request($method, $url, $headers, $body) {
                $json = HistoryFixture::response($method, $url, $headers);
                $code = 200; $body = $json;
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
    $call = static function ($method, ...$args) use ($exchange, $async) {
        $out = $exchange->$method(...$args);
        return $exchange === $async ? React\Async\await($out) : $out;
    };
    $reject = static function ($method, ...$args) use ($call) {
        try { $call($method, ...$args); }
        catch (ccxt\ExchangeError $expected) { return; }
        throw new RuntimeException('Accepted inconsistent NDAX history');
    };
    // Synthetic dates and executions, with the reported page sizes and XRP totals.
    $cut = 1657809577356;
    HistoryFixture::$trades = HistoryFixture::$offsets = [];
    for ($i = 165; $i >= 1; --$i) {
        $buy = $i <= 52;
        $qty = $buy ? ($i === 52 ? '60' : '19') : ($i === 60 ? '81' : '80');
        HistoryFixture::$trades[] = ['AccountId'=>42, 'InstrumentId'=>1, 'TradeId'=>$i, 'OrderId'=>500+$i,
            'TradeTimeMS'=>$cut + ($i-61)*1000 + 1, 'Side'=>$buy?'Buy':'Sell', 'Price'=>'1', 'Quantity'=>$qty,
            'Value'=>$qty, 'FeeProductId'=>$buy?1:2, 'Fee'=>bcmul($qty,'0.002',3)];
    }
    $first = $call('fetch_my_trades', 'XRP/CAD', 0, 100);
    checkHistory(HistoryFixture::$offsets === [0,100] && count($first) === 100 && $first[0]['id'] === '1', 'older page');
    $second = $call('fetch_my_trades', 'XRP/CAD', $first[99]['timestamp'], 100);
    checkHistory(count($second) === 66 && $second[0]['id'] === '100', 'inclusive cursor');
    $all = array_column(array_merge($first,$second),null,'id');
    checkHistory(count($all) === 165, 'exact trade coverage');
    $net = '0';
    foreach ($all as $trade) {
        if ($trade['timestamp'] >= $cut) { continue; }
        $net = $trade['side'] === 'buy' ? bcadd($net,$trade['amount'],28) : bcsub($net,$trade['amount'],28);
        if ($trade['fee']['currency'] === 'XRP') { $net = bcsub($net,$trade['fee']['cost'],28); }
    }
    checkHistory(bccomp($net,'385.942',28) === 0, 'historical net');
    HistoryFixture::$repeat = true;
    $reject('fetch_my_trades','XRP/CAD',0,100);
    HistoryFixture::$repeat = false;
    checkHistory(count($call('fetch_my_trades','XRP/CAD',0,100,['StartIndex'=>100])) === 65, 'explicit offset');
    checkHistory($call('fetch_my_trades','XRP/CAD',null,1)[0]['id'] === '165', 'latest request');
    $deposit = ['AccountId'=>42,'DepositId'=>71,'TicketNumber'=>82,'ProductId'=>1,'Amount'=>'exact',
        'FeeAmount'=>'0','DepositInfo'=>'{"TXId":"fixture"}','TicketStatus'=>'FullyProcessed',
        'LastUpdateTimeStamp'=>637431291261187806];
    $credit = ['AccountId'=>42,'ProductId'=>1,'ReferenceId'=>82,'ReferenceType'=>'Deposit','TransactionType'=>'Other','CR'=>'exact','DR'=>0,'TimeStamp'=>$cut-300000];
    HistoryFixture::$deposits = [$deposit];
    HistoryFixture::$credits = [$credit];
    foreach ([false,true] as $encoded) {
        HistoryFixture::$encoded = $encoded;
        $rows = $call('fetch_deposits',null,0,100);
        checkHistory(count($rows) === 1 && $rows[0]['id'] === '71' && $rows[0]['timestamp'] === $credit['TimeStamp']
            && $rows[0]['amount'] === '586.22083400000000000000000000' && $rows[0]['status'] === 'ok'
            && $rows[0]['txid'] === 'fixture' && $rows[0]['currency'] === 'XRP', 'deposit recovery');
        checkHistory(bccomp(bcsub(bcadd($net,$rows[0]['amount'],28),'972.16',28),'0.002834',28) === 0, 'XRP remainder');
        checkHistory($call('fetch_deposits',null,$cut,100) === [], 'since filter');
        checkHistory($call('fetch_deposits','CAD',0,100) === [], 'currency filter');
    }
    foreach ([[],[$credit,$credit],[['ReferenceId'=>71]+$credit],[['ProductId'=>2]+$credit],
        [['AccountId'=>43]+$credit],[['DR'=>'1']+$credit],[['CR'=>'586.22083400000000000000000001']+$credit],
        [['ReferenceType'=>'DepositHold']+$credit],[['TransactionType'=>4]+$credit],[['TimeStamp'=>0]+$credit]] as $invalid) {
        HistoryFixture::$credits = $invalid;
        $reject('fetch_deposits',null,0,100);
    }
    HistoryFixture::$reads = 0;
    HistoryFixture::$deposits = [['DepositInfo'=>'{"TimeSubmitted":1657809000000}']+$deposit];
    checkHistory($call('fetch_deposits',null,0,100)[0]['timestamp'] === 1657809000000 && !HistoryFixture::$reads, 'existing time');
    HistoryFixture::$deposits = [['TicketStatus'=>'Pending']+$deposit];
    checkHistory($call('fetch_deposits',null,0,100) === [] && !HistoryFixture::$reads, 'pending not credited');
}
$async->close();
echo "NDAX sync and async trade pagination and deposit posting checks passed.\n";
