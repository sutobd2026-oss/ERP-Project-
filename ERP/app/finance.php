<?php
declare(strict_types=1);

/* Shared finance helpers required by Dashboard, Cash, Banking, Expenses,
 * Transaction Entry, Returns and Delivery Challan modules. */

function normalize_payment_method(PDO $pdo,int $cid,string $rawMethod,?string $legacyAccount=null): array {
    $rawMethod=trim($rawMethod);
    if($rawMethod==='cash') return ['cash',null];
    if($rawMethod==='cheque') return ['cheque',null];
    if(str_starts_with($rawMethod,'bank|')) {
        $bankId=(int)substr($rawMethod,5);
        if($bankId<=0) throw new RuntimeException('Select a valid bank account.');
        $st=$pdo->prepare('SELECT id,name FROM bank_accounts WHERE id=? AND company_id=? AND active=1 LIMIT 1');
        $st->execute([$bankId,$cid]);
        $bank=$st->fetch();
        if(!$bank) throw new RuntimeException('Selected bank account is invalid or inactive.');
        return ['bank',(string)$bank['name']];
    }
    if($rawMethod==='bank' && trim((string)$legacyAccount)!=='') {
        $st=$pdo->prepare('SELECT id,name FROM bank_accounts WHERE company_id=? AND name=? AND active=1 LIMIT 1');
        $st->execute([$cid,trim((string)$legacyAccount)]);
        $bank=$st->fetch();
        if(!$bank) throw new RuntimeException('Selected bank account is invalid or inactive.');
        return ['bank',(string)$bank['name']];
    }
    throw new RuntimeException('Invalid payment method.');
}

function payment_select_options(array $bankRows,string $selectedMethod='cash',string $selectedAccount=''): string {
    $selected=$selectedMethod==='cheque' ? 'cheque' : ($selectedMethod==='cash' ? 'cash' : '');
    if($selectedMethod==='bank') {
        foreach($bankRows as $b){if((string)$b['name']===$selectedAccount){$selected='bank|'.(int)$b['id'];break;}}
    }
    $html='<option value="cash"'.($selected==='cash'?' selected':'').'>Cash</option>';
    $html.='<option value="cheque"'.($selected==='cheque'?' selected':'').'>Cheque</option>';
    foreach($bankRows as $b){
        $v='bank|'.(int)$b['id']; $label=(string)$b['name'];
        if(!empty($b['bank_name'])) $label.=' · '.(string)$b['bank_name'];
        $html.='<option value="'.e($v).'"'.($selected===$v?' selected':'').'>'.e($label).'</option>';
    }
    return $html;
}

function payment_account_code(string $method, ?string $account=null): array {
    $account=trim((string)($account??''));
    return match($method) {
        'cash' => ['1000','Cash In Hand'],
        'bank' => ['1010','Bank - '.($account ?: 'Bank Account')],
        'cheque' => ['1020','Cheque / Clearing'],
        default => throw new RuntimeException('Unsupported payment method.'),
    };
}

function company_cash_balance(int $cid): float {
    /* Exclude ledger rows belonging to transactions moved to Recycle Bin. */
    $st=db()->prepare("SELECT
        COALESCE((SELECT opening_balance FROM cash_accounts WHERE company_id=? AND active=1 LIMIT 1),0)
        + COALESCE((
            SELECT SUM(le.debit-le.credit)
            FROM ledger_entries le
            LEFT JOIN transactions t ON t.id=le.transaction_id AND t.company_id=le.company_id
            WHERE le.company_id=?
              AND le.account_code IN ('1000','1100')
              AND (le.transaction_id IS NULL OR (t.id IS NOT NULL AND t.deleted_at IS NULL))
        ),0) AS bal");
    $st->execute([$cid,$cid]);
    return (float)$st->fetchColumn();
}

function bank_balance(int $cid,int $bankId): float {
    $st=db()->prepare('SELECT b.opening_balance + COALESCE(SUM(CASE WHEN le.account_code=? THEN le.debit-le.credit ELSE 0 END),0) FROM bank_accounts b LEFT JOIN ledger_entries le ON le.company_id=b.company_id AND le.transaction_id IS NOT NULL AND le.account_name=CONCAT("Bank - ",b.name) LEFT JOIN transactions t ON t.id=le.transaction_id AND t.company_id=le.company_id WHERE b.company_id=? AND b.id=? AND (le.transaction_id IS NULL OR (t.id IS NOT NULL AND t.deleted_at IS NULL)) GROUP BY b.id');
    $st->execute(['1010',$cid,$bankId]);
    return (float)$st->fetchColumn();
}
/**
 * Opening balances for the Payment-In/Out live balance preview.
 * When editing an existing payment, its posted cash/bank/cheque ledger rows are
 * removed from the base first; the form then reapplies its current row amounts.
 *
 * Keys match payment_select_options(): cash, cheque, and bank|{bank_id}.
 */

/**
 * Match the Parties page balance formula:
 * opening balance + Sale due - Payment-In + Purchase payable reversal + Payment-Out.
 * Excluding an edited payment prevents its old amount from being counted twice.
 */
function party_current_balance_v253(int $cid,int $partyId,int $excludeTransactionId=0): float {
    if($cid<=0 || $partyId<=0)return 0.0;
    $sql='SELECT p.opening_balance + COALESCE(SUM(
        CASE
          WHEN t.txn_type="sale" THEN t.due
          WHEN t.txn_type="payment_in" THEN -t.total
          WHEN t.txn_type="purchase" THEN -t.due
          WHEN t.txn_type="payment_out" THEN t.total
          ELSE 0
        END
    ),0)
    FROM parties p
    LEFT JOIN transactions t
      ON t.company_id=p.company_id AND t.party_id=p.id AND t.deleted_at IS NULL';
    $args=[];
    if($excludeTransactionId>0){
        $sql.=' AND t.id<>?';
        $args[]=$excludeTransactionId;
    }
    $sql.=' WHERE p.id=? AND p.company_id=? AND p.deleted_at IS NULL GROUP BY p.id,p.opening_balance';
    $args[]=$partyId;$args[]=$cid;
    $st=db()->prepare($sql);$st->execute($args);
    return (float)($st->fetchColumn()?:0);
}

/** Party balance immediately after a specific Payment-In/Out transaction. */
function party_balance_after_transaction_v253(int $cid,int $partyId,int $transactionId): float {
    if($cid<=0 || $partyId<=0 || $transactionId<=0)return 0.0;
    $txSt=db()->prepare('SELECT txn_date FROM transactions WHERE id=? AND company_id=? AND party_id=? LIMIT 1');
    $txSt->execute([$transactionId,$cid,$partyId]);
    $txDate=$txSt->fetchColumn();
    if(!$txDate)return party_current_balance_v253($cid,$partyId);

    $sql='SELECT p.opening_balance + COALESCE(SUM(
        CASE
          WHEN t.txn_type="sale" THEN t.due
          WHEN t.txn_type="payment_in" THEN -t.total
          WHEN t.txn_type="purchase" THEN -t.due
          WHEN t.txn_type="payment_out" THEN t.total
          ELSE 0
        END
    ),0)
    FROM parties p
    LEFT JOIN transactions t
      ON t.company_id=p.company_id AND t.party_id=p.id AND t.deleted_at IS NULL
     AND (t.txn_date<? OR (t.txn_date=? AND t.id<=?))
    WHERE p.id=? AND p.company_id=? AND p.deleted_at IS NULL
    GROUP BY p.id,p.opening_balance';
    $st=db()->prepare($sql);$st->execute([$txDate,$txDate,$transactionId,$partyId,$cid]);
    return (float)($st->fetchColumn()?:0);
}

function payment_method_current_balances_v252(int $cid,array $bankRows=[],int $excludeTransactionId=0): array {
    $balances=[
        'cash'=>company_cash_balance($cid),
        'cheque'=>0.0,
    ];
    $pdo=db();

    $chequeSql='SELECT COALESCE(SUM(le.debit-le.credit),0)
        FROM ledger_entries le
        LEFT JOIN transactions t ON t.id=le.transaction_id AND t.company_id=le.company_id
        WHERE le.company_id=? AND le.account_code="1020"
          AND (le.transaction_id IS NULL OR (t.id IS NOT NULL AND t.deleted_at IS NULL))';
    $chequeArgs=[$cid];
    if($excludeTransactionId>0){
        $chequeSql.=' AND (le.transaction_id IS NULL OR le.transaction_id<>?)';
        $chequeArgs[]=$excludeTransactionId;
    }
    $chequeSt=$pdo->prepare($chequeSql);
    $chequeSt->execute($chequeArgs);
    $balances['cheque']=(float)$chequeSt->fetchColumn();

    if($excludeTransactionId>0){
        $cashSt=$pdo->prepare('SELECT COALESCE(SUM(debit-credit),0)
            FROM ledger_entries
            WHERE company_id=? AND transaction_id=? AND account_code IN ("1000","1100")');
        $cashSt->execute([$cid,$excludeTransactionId]);
        $balances['cash']-=(float)$cashSt->fetchColumn();
    }

    foreach($bankRows as $bank){
        $bankId=(int)($bank['id']??0);
        $bankName=trim((string)($bank['name']??''));
        if($bankId<=0 || $bankName==='')continue;
        $balance=bank_balance($cid,$bankId);
        if($excludeTransactionId>0){
            $bankSt=$pdo->prepare('SELECT COALESCE(SUM(debit-credit),0)
                FROM ledger_entries
                WHERE company_id=? AND transaction_id=? AND account_code="1010" AND account_name=?');
            $bankSt->execute([$cid,$excludeTransactionId,'Bank - '.$bankName]);
            $balance-=(float)$bankSt->fetchColumn();
        }
        $balances['bank|'.$bankId]=$balance;
    }

    return $balances;
}

