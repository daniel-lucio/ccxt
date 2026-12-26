<?php
namespace ccxt;

/** NDAX account postings shared by REST, async REST and Pro. */
trait NdaxLedger {
    private function ndaxLedgerRequest(array $request, array $params, ?int $limit): array {
        $strict = $params['rejectAtDepth'] ?? false;
        unset($params['rejectAtDepth']);
        if (!is_bool($strict)) {
            throw new BadRequest('ndax rejectAtDepth must be boolean');
        }
        if ($limit !== null) {
            $request['Depth'] = $limit;
        }
        // Depth counts raw account rows across every product. A currency or
        // since filter can hide a full response. Retention is exchange-specific.
        if ($strict && ($limit !== null || array_diff_key($params, ['Depth'=>true])
            || !is_int($params['Depth'] ?? null) || $params['Depth'] < 1)) {
            throw new BadRequest('ndax rejectAtDepth requires explicit Depth and no unified limit or extra filters');
        }
        return [$this->extend($request, $params), $strict];
    }

    private function ndaxLedgerRows($response, array $request, bool $strict): array {
        $rows = $this->ndaxHistoryList($response);
        if ($strict && count($rows) >= $request['Depth']) {
            throw new ExchangeError('ndax account history reached Depth; coverage is uncertain');
        }
        $seen = [];
        foreach ($rows as $row) {
            $r = array_change_key_case($row);
            $id = $this->safe_string($r, 'transactionid');
            if ($this->safe_string($r, 'accountid') !== (string)$request['AccountId']
                || $id === null || isset($seen[$id])) {
                throw new ExchangeError('ndax invalid or repeated account ledger identity');
            }
            $seen[$id] = true;
        }
        return $rows;
    }

    private function ndaxLedgerDecimal(array $row, string $field): string {
        $value = $this->safe_string($row, $field);
        if (!preg_match('/^-?[0-9]{1,64}(?:\.[0-9]{1,64})?(?:[eE][+-]?[0-9]{1,2})?$/D', $value ?? '')) {
            throw new ExchangeError('ndax invalid ledger decimal');
        }
        return $value;
    }

    public function parse_ledger_entry(array $item, ?array $currency = null): array {
        $r = array_change_key_case($item);
        if (count($r) !== count($item)) {
            throw new ExchangeError('ndax ambiguous ledger fields');
        }
        $product = $this->safe_string($r, 'productid');
        $timestamp = $this->safe_string($r, 'timestamp');
        if ($product === null || !preg_match('/^[1-9][0-9]{12}$/D', $timestamp ?? '')) {
            throw new ExchangeError('ndax missing product or invalid ledger timestamp');
        }
        $resolved = $this->safe_currency($product, $currency);
        $credit = $this->ndaxLedgerDecimal($r, 'cr');
        $debit = $this->ndaxLedgerDecimal($r, 'dr');
        $in = Precise::string_gt($credit, '0');
        $out = Precise::string_gt($debit, '0');
        if (($in && $out) || Precise::string_lt($credit, '0') || Precise::string_lt($debit, '0')) {
            throw new ExchangeError('ndax inconsistent ledger credit and debit');
        }
        $direction = $in ? 'in' : ($out ? 'out' : null);
        $amount = $in ? $credit : $debit;
        $reference = $this->safe_string($r, 'referencetype');
        $transaction = $this->safe_string($r, 'transactiontype');
        $type = $this->parse_ledger_entry_type($reference);
        $dust = null;
        // Observed against NDAX ledger exports. Individual reference IDs differ
        // across the legs. Do not infer a conversion group or an exchange rate.
        if (in_array(strtolower($reference ?? ''), ['manualentry', '10'], true)) {
            $dust = ['109'=>'out', '110'=>'in', '111'=>'fee'][$transaction] ?? null;
            $type = match ($dust) {
                'out', 'in' => 'conversion',
                'fee' => 'fee',
                default => 'manual',
            };
            if ($dust !== null && ($direction !== ($dust === 'in' ? 'in' : 'out')
                || $this->safe_string($r, 'transactionid') === null
                || $this->safe_string($r, 'accountid') === null
                || !isset($this->currencies_by_id[$product]['code']))) {
                throw new ExchangeError('ndax inconsistent dust ledger posting');
            }
        }
        $after = isset($r['balance']) ? $this->ndaxLedgerDecimal($r, 'balance') : null;
        $before = $after === null ? null : ($out ? Precise::string_add($after, $amount) : Precise::string_sub($after, $amount));
        // Each fee is its own debit. Attaching it again to the credit would double count.
        $entry = $this->safe_ledger_entry([
            'info'=>$item, 'id'=>$this->safe_string($r, 'transactionid'),
            'account'=>$this->safe_string($r, 'accountid'), 'direction'=>$direction,
            'referenceId'=>$this->safe_string($r, 'referenceid'),
            'referenceAccount'=>$this->safe_string($r, 'counterparty'),
            'type'=>$type, 'amount'=>$amount, 'before'=>$before, 'after'=>$after,
            'status'=>'ok', 'timestamp'=>(int)$timestamp, 'fee'=>null,
        ], $resolved);
        return $entry + ['ndaxReferenceType'=>$reference, 'ndaxTransactionType'=>$transaction, 'ndaxDust'=>$dust];
    }
}
