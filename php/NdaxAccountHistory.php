<?php
namespace ccxt;

/** Shared PHP REST history rules. The async caller awaits each signed GET. */
trait NdaxAccountHistory {
    private function ndaxHistoryList($raw): array {
        // GetDeposits can return a JSON-encoded list inside a JSON string.
        if (is_string($raw) && str_starts_with(ltrim($raw), '"')) {
            $raw = $this->parse_json($raw);
        }
        if (is_string($raw) && str_starts_with(ltrim($raw), '[')) {
            $raw = $this->parse_json($raw);
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new ExchangeError('ndax invalid account history page');
        }
        foreach ($raw as $row) {
            if (!is_array($row) || array_is_list($row)) {
                throw new ExchangeError('ndax invalid account history record');
            }
        }
        return $raw;
    }

    private function ndaxTradePages(array $query, ?int $since, array $params, callable $read): array {
        // Preserve explicit exchange paging and ordinary latest-trades requests.
        if ($since === null || array_intersect(['startindex', 'depth'], array_keys(array_change_key_case($params)))) {
            return $this->ndaxHistoryList($read($query));
        }
        // Depth selects the NEWEST rows. Collect older pages before CCXT sorts
        // ascending and applies its inclusive millisecond cursor and unified limit.
        $query['Depth'] = 100;
        $rows = [];
        $seen = [];
        $previous = null;
        for ($page = 0; $page < 1000; ++$page) {
            $query['StartIndex'] = $page * 100;
            $batch = $this->ndaxHistoryList($read($query));
            if (count($batch) > 100) {
                throw new ExchangeError('ndax oversized trade history page');
            }
            foreach ($batch as $trade) {
                $id = $this->safe_string($trade, 'TradeId');
                $instrument = $this->safe_string($trade, 'InstrumentId');
                $time = $this->safe_string_2($trade, 'TradeTimeMS', 'ReceiveTime');
                if ($id === null || $instrument === null || !preg_match('/^[1-9][0-9]{12}$/D', $time ?? '')
                    || (isset($query['InstrumentId']) && (string)$query['InstrumentId'] !== $instrument)
                    || (isset($trade['AccountId']) && (string)$query['AccountId'] !== (string)$trade['AccountId'])) {
                    throw new ExchangeError('ndax invalid trade identity or time');
                }
                $key = $instrument . ':' . $id;
                if (isset($seen[$key]) || ($previous !== null && (int)$time > $previous)) {
                    throw new ExchangeError('ndax repeated or unordered trade history');
                }
                $previous = (int)$time;
                $seen[$key] = true;
                $rows[] = $trade;
            }
            if (count($batch) < 100 || $previous < $since) {
                return $rows;
            }
        }
        throw new ExchangeError('ndax trade history pagination exhausted');
    }

    private function ndaxDeposits($raw, $oms, $account, ?array $currency, ?int $since, ?int $limit, callable $read): array {
        $rows = $this->ndaxHistoryList($raw);
        $result = $used = [];
        $credits = null;
        foreach ($rows as $deposit) {
            $product = $this->safe_string($deposit, 'ProductId');
            $id = $this->safe_string($deposit, 'DepositId');
            if ($id === null || isset($result[$id]) || $product === null
                || $this->safe_string($deposit, 'AccountId') !== (string)$account) {
                throw new ExchangeError('ndax invalid or repeated deposit identity');
            }
            $item = $this->parse_transaction($deposit);
            // Keep a valid existing timestamp. Never infer receipt from an
            // administrative update, the current clock or the requested cursor.
            if ($item['status'] === 'ok' && !preg_match('/^[1-9][0-9]{12}$/D', (string)$item['timestamp'])) {
                if ($credits === null) {
                    $credits = [];
                    $postings = $this->ndaxHistoryList($read(['OMSId'=>$oms, 'AccountId'=>$account,
                        'Depth'=>max(200, count($rows))]));
                    foreach ($postings as $posting) {
                        $p = array_change_key_case($posting);
                        if ((string)($p['accountid'] ?? '') !== (string)$account) {
                            throw new ExchangeError('ndax deposit posting account mismatch');
                        }
                        $credits[$p['productid'] ?? ''][$p['referenceid'] ?? ''][] = $p;
                    }
                }
                $ticket = $this->safe_string($deposit, 'TicketNumber');
                $matches = $credits[$product][$ticket] ?? [];
                if (!preg_match('/^[1-9][0-9]*$/D', $ticket ?? '') || count($matches) !== 1 || isset($used[$product][$ticket])) {
                    throw new ExchangeError('ndax missing or ambiguous deposit posting');
                }
                $used[$product][$ticket] = true;
                $p = $matches[0];
                if ((isset($p['referencetype']) && !in_array(strtolower((string)$p['referencetype']), ['2', 'deposit'], true))
                    || (isset($p['transactiontype']) && !in_array(strtolower((string)$p['transactiontype']), ['3', 'other'], true))) {
                    throw new ExchangeError('ndax unexpected deposit posting type');
                }
                $time = $this->safe_string($p, 'timestamp');
                $credit = $this->safe_string($p, 'cr');
                $debit = $this->safe_string($p, 'dr');
                $amount = $this->safe_string($deposit, 'Amount');
                foreach ([$credit, $debit, $amount] as $value) {
                    if (!preg_match('/^[0-9]{1,40}(?:\.[0-9]{1,40})?$/D', $value ?? '')) {
                        throw new ExchangeError('ndax invalid deposit posting amount');
                    }
                }
                if (!Precise::string_gt($credit, '0') || !Precise::string_equals($debit, '0')
                    || !Precise::string_equals($credit, $amount) || !preg_match('/^[1-9][0-9]{12}$/D', $time ?? '')) {
                    throw new ExchangeError('ndax deposit posting amount or time mismatch');
                }
                $item['timestamp'] = (int)$time;
                $item['datetime'] = $this->iso8601($item['timestamp']);
            }
            $result[$id] = $item;
        }
        return $this->filter_by_currency_since_limit($this->sort_by(array_values($result), 'timestamp'),
            $currency['code'] ?? null, $since, $limit);
    }
}
