<?php
namespace ccxt;

// Shared by the synchronous and asynchronous PHP adapters.
trait NdaxWithdrawalHistory {
    private function withdrawalTickets($oms, $account, $code, $since, $limit, array $params, callable $read): array {
        if (!$account || !$oms) {
            throw new ExchangeError('ndax missing withdrawal account or OMS');
        }
        $code = $code === null ? null : $this->currency($code)['code'];
        $params = array_change_key_case($params, CASE_LOWER) + ['startindex' => 0, 'limit' => 200];
        if (array_diff_key($params, ['startindex' => true, 'limit' => true, 'omsid' => true])) {
            throw new BadRequest('ndax unsupported withdrawal ticket parameter');
        }
        $oms = $params['omsid'] ?? $oms;
        $start = $params['startindex'];
        $size = $params['limit'];
        if (!is_int($start) || $start < 0 || !is_int($size) || $size < 1 || $size > 200) {
            throw new BadRequest('ndax invalid withdrawal page bounds');
        }
        $rows = [];
        // Read every offset before applying unified time/currency filters. A recent
        // page alone would skip older withdrawals when the Client starts at epoch.
        for ($page = 0; $page < 1000; ++$page) {
            $batch = $read(['OMSId' => $oms, 'AccountId' => $account, 'StartIndex' => $start, 'Limit' => $size]);
            if (!is_array($batch) || !array_is_list($batch) || count($batch) > $size) {
                throw new ExchangeError('ndax invalid withdrawal ticket page');
            }
            foreach ($batch as $raw) {
                $row = $this->withdrawalTicket($raw, $account);
                if (isset($rows[$row['id']])) {
                    throw new ExchangeError('ndax repeated withdrawal ticket');
                }
                $rows[$row['id']] = $row;
            }
            if (count($batch) < $size) {
                $sorted = $this->sort_by(array_values($rows), 'timestamp');
                return $this->filter_by_currency_since_limit($sorted, $code, $since, $limit);
            }
            $start += count($batch);
        }
        throw new ExchangeError('ndax withdrawal ticket pagination exhausted');
    }

    private function ticketTime($value): int {
        $time = null;
        if (is_string($value) || is_int($value)) {
            $value = (string) $value;
            if (preg_match('/^[0-9]{13}$/D', $value)) {
                $time = (int) $value;
            } elseif (preg_match('/^\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\d(?:\.\d+)?(Z|[+-]\d\d:?\d\d)?$/iD', $value, $m)) {
                $time = $this->parse8601(isset($m[1]) ? $value : $value . 'Z');
            }
        }
        if ($time === null || $time <= 0) {
            throw new ExchangeError('ndax invalid withdrawal ticket timestamp');
        }
        return $time;
    }

    private function withdrawalTicket($raw, $account): array {
        $r = is_array($raw) ? array_change_key_case($raw, CASE_LOWER) : [];
        $id = $this->safe_string($r, 'ticketnumber');
        $asset = $this->safe_string($r, 'assetid');
        if ($this->safe_string($r, 'accountid') !== (string) $account ||
            !preg_match('/^[1-9][0-9]*$/D', $id ?? '') || !isset($this->currencies_by_id[$asset]['code'])) {
            throw new ExchangeError('ndax invalid withdrawal ticket identity or asset');
        }
        $states = explode(' ', 'New AdminProcessing Accepted Rejected SystemProcessing FullyProcessed Failed Pending Pending2Fa AutoAccepted Delayed UserCanceled AdminCanceled AmlProcessing AmlAccepted AmlRejected AmlFailed LimitsAccepted LimitsRejected Submitted Confirmed ManuallyConfirmed Confirmed2Fa');
        $status = $this->safe_string($r, 'status');
        $status = $states[$status] ?? $status;
        if (!in_array($status, $states, true)) {
            throw new ExchangeError('ndax unknown withdrawal ticket status');
        }
        foreach (['amount', 'feeamt'] as $key) {
            $value = $r[$key] ?? null;
            if (!is_numeric($value) || !is_finite((float) $value) || $value < 0 || ($key === 'amount' && $value == 0)) {
                throw new ExchangeError('ndax invalid withdrawal amount or fee');
            }
        }
        // TicketNumber matches the ledger ReferenceId. The two ledger debits
        // (Other and Fee) represent ONE withdrawal. Amount already excludes FeeAmt.
        $row = $this->parse_transaction([
            'WithdrawId' => $id, 'ProductId' => $asset, 'TicketStatus' => $status,
            'Amount' => $r['amount'], 'FeeAmount' => $r['feeamt'],
            'TemplateForm' => is_string($r['templateform'] ?? null) ? $r['templateform'] : '{}',
        ]);
        $row['info'] = $raw;
        $row['timestamp'] = $this->ticketTime($r['createdtimestamp'] ?? null);
        $row['datetime'] = $this->iso8601($row['timestamp']);
        $row['updated'] = isset($r['lastupdatetimestamp']) ? $this->ticketTime($r['lastupdatetimestamp']) : null;
        return $row;
    }
}
