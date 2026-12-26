<?php
declare(strict_types=1);
$autoload = dirname(__DIR__) . '/vendor/autoload.php';
require is_file($autoload) ? $autoload : dirname(__DIR__, 3) . '/autoload.php';

function dustCheck(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
}
class DustFixture {
    public static array $rows;
    public static function response($method, $url, $headers): string {
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        dustCheck($method === 'GET' && basename(parse_url($url, PHP_URL_PATH)) === 'GetAccountTransactions'
            && isset($headers['Signature']) && $q['AccountId'] === '42' && $q['omsId'] === '1'
            && !isset($q['rejectAtDepth']), 'Unexpected request');
        $rows = array_slice(array_reverse(self::$rows), 0, (int)$q['Depth']);
        // Serve unquoted decimals as NDAX does.
        return preg_replace('/"(CR|DR|Balance)":"([0-9.]+)"/', '"$1":$2', json_encode($rows, JSON_THROW_ON_ERROR));
    }
}
$options = ['number' => 'strval', 'enableRateLimit' => false, 'apiKey' => 'fixture', 'uid' => '1',
    'login' => 'fixture@example.invalid', 'secret' => 'fixture', 'requiredCredentials' => ['password' => false]];
$sync = new class($options) extends ccxt\ndax {
    public function fetch($url, $method = 'GET', $headers = null, $body = null) {
        return $this->parse_json(DustFixture::response($method, $url, $headers));
    }
};
$async = new class($options) extends ccxt\async\ndax {
    public function set_request_browser($connector) {
        $this->browser = new class {
            public function request($method, $url, $headers, $body) {
                $json = DustFixture::response($method, $url, $headers);
                $code = 200; $body = $json;
                return React\Promise\resolve(new React\Http\Message\Response($code, [], $body));
            }
        };
    }
};
// Fictional identities and dates. Posted quantities include sub-satoshi fees.
$fixture = [];
foreach ([
    [1, 'Transfer', 'Other', '0.06', '0'],
    [2, 'ManualEntry', 109, '0', '0.00042'],
    [3, 'ManualEntry', '109', '0', '6.228'],
    [4, 'ManualEntry', 110, '0.000010801725756', '0'],
    [4, 'ManualEntry', '111', '0', '0.00000021603451512'],
    [5, 10, 109, '0', '0.0342'],
    [4, 10, 110, '0.00000018878058', '0'],
    [4, 10, 111, '0', '0.0000000037756116'],
] as $i=>[$product,$reference,$transaction,$cr,$dr]) {
    $fixture[] = ['TransactionId'=>101+$i, 'AccountId'=>42, 'ProductId'=>$product,
        'TimeStamp'=>1700000000000+$i, 'ReferenceType'=>$reference, 'TransactionType'=>$transaction,
        'ReferenceId'=>301+$i, 'CR'=>$cr, 'DR'=>$dr, 'Balance'=>'1'];
}
$currencies = [];
foreach ([1=>'CAD',2=>'USDT',3=>'DOGE',4=>'BTC',5=>'ADA'] as $id=>$code) {
    $currencies[$code] = ['id'=>(string)$id, 'code'=>$code];
}
$pro = new ccxt\pro\ndax($options);
foreach ([$sync,$async,$pro] as $exchange) {
    $exchange->accounts = [['id'=>'42']];
    $exchange->set_markets([['id'=>'1','symbol'=>'BTC/CAD','base'=>'BTC','quote'=>'CAD',
        'baseId'=>'4','quoteId'=>'1','spot'=>true,'type'=>'spot','precision'=>[],'limits'=>[]]], $currencies);
    $parse = $exchange->parse_ledger_entry(...);
    $transfer = $parse($fixture[0]);
    dustCheck($transfer['type']==='transfer' && $transfer['ndaxDust']===null &&
        $transfer['direction']==='in' && $transfer['before']==='0.94', 'Transfer classification');
    $unknown = $parse(['TransactionType'=>999]+$fixture[1]);
    dustCheck($unknown['type']==='manual' && $unknown['ndaxDust']===null, 'Unknown manual entry');
    $regular = $parse(['ReferenceType'=>'Trade']+$fixture[1]);
    dustCheck($regular['type']==='trade' && $regular['ndaxDust']===null, 'Non-manual type collision');
    $fee = $parse(array_change_key_case($fixture[7]));
    dustCheck($fee['before']==='1.0000000037756116' && $fee['type']==='fee'
        && $fee['direction']==='out' && $fee['ndaxTransactionType']==='111', 'Fee precision');
    foreach ([['DR'=>'0'],['CR'=>'1'],['DR'=>'-1'],['DR'=>'invalid'],['ProductId'=>99],
        ['TransactionType'=>110],['TimeStamp'=>null]] as $bad) {
        try { $parse($bad+$fixture[1]); throw new RuntimeException('Invalid dust accepted'); }
        catch (ccxt\ExchangeError $expected) {}
    }
    if ($exchange === $pro) { continue; } // Pro inherits async REST. No live transport.
    $fetch = function(...$args) use ($exchange,$async) {
        $r = $exchange->fetch_ledger(...$args);
        return $exchange === $async ? React\Async\await($r) : $r;
    };
    DustFixture::$rows = $fixture;
    $params = ['Depth'=>10000,'rejectAtDepth'=>true];
    $all = $fetch(null,0,null,$params);
    dustCheck(array_column($all,'ndaxDust')===[null,'out','out','in','fee','out','in','fee'], 'Dust sequence');
    dustCheck(count(array_unique(array_column($all,'referenceId')))===8, 'Independent references');
    $btc = $fetch('BTC',0,null,$params);
    $net = '0';
    foreach ($btc as $row) {
        dustCheck($row['fee']===null && $row['currency']==='BTC' && is_string($row['amount']), 'Unexpected fee or asset');
        $net = bcadd($net, ($row['direction']==='in'?'':'-').$row['amount'], 24);
    }
    dustCheck(count($btc)===4 && bccomp($net,'0.00001077069620928',24)===0, 'Net BTC');
    dustCheck(count($fetch('BTC',1700000000006,null,$params))===2, 'Inclusive timestamp');
    foreach ([$fixture,[$fixture[0],$fixture[0]],[['AccountId'=>43]+$fixture[0]]] as $bad) {
        DustFixture::$rows = $bad;
        try {
            $fetch('BTC',0,null,['Depth'=>8,'rejectAtDepth'=>true]);
            throw new RuntimeException('Unverified page accepted');
        } catch (ccxt\ExchangeError $expected) {}
    }
}
$async->close();
$pro->close();
echo "NDAX dust and ledger checks passed.\n";
