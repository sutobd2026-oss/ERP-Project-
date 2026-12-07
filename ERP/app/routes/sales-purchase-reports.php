<?php
function ensure_transaction_item_metadata_schema_report(PDO $pdo): void {
    static $done=false; if($done)return; $done=true;
    try { $cols=$pdo->query('SHOW COLUMNS FROM transaction_items')->fetchAll(PDO::FETCH_COLUMN,0); foreach(['item_description'=>'TEXT NULL','item_warranty'=>'VARCHAR(255) NULL','item_weight_grams'=>'DECIMAL(14,4) NOT NULL DEFAULT 0'] as $c=>$def){if(!in_array($c,$cols,true))$pdo->exec('ALTER TABLE transaction_items ADD COLUMN `'.$c.'` '.$def);} } catch(Throwable $e) { error_log('report transaction item metadata schema: '.$e->getMessage()); }
    try { $cols=$pdo->query('SHOW COLUMNS FROM items')->fetchAll(PDO::FETCH_COLUMN,0); foreach(['weight_value'=>'DECIMAL(12,4) NULL','weight_unit'=>"VARCHAR(2) NOT NULL DEFAULT 'g'"] as $c=>$def){if(!in_array($c,$cols,true))$pdo->exec('ALTER TABLE items ADD COLUMN `'.$c.'` '.$def);} } catch(Throwable $e) { error_log('report product weight schema: '.$e->getMessage()); }
}

/* sense modular v1 route module extracted from the current public/index.php master. */
if($route==='payment-in'){
    $cid=(int)$u['company_id']; $pdo=db();
    if($_SERVER['REQUEST_METHOD']==='POST'){
        check_csrf();
        try{
            $action=(string)($_POST['payment_action']??'');
            $txActionId=(int)($_POST['transaction_id']??0);
            if($action==='delete'){
                if($txActionId<=0) throw new RuntimeException('Invalid Payment-In transaction.');
                $st=$pdo->prepare('SELECT * FROM transactions WHERE id=? AND company_id=? AND txn_type="payment_in" AND deleted_at IS NULL LIMIT 1');
                $st->execute([$txActionId,$cid]);$tx=$st->fetch();
                if(!$tx) throw new RuntimeException('Payment-In transaction not found.');
                $pdo->beginTransaction();
                $pdo->prepare('UPDATE transactions SET deleted_at=NOW() WHERE id=? AND company_id=?')->execute([$txActionId,$cid]);
                audit('delete','transaction',$txActionId,['type'=>'payment_in','document_no'=>$tx['document_no']??null,'reason'=>'Payment-In moved to Recycle Bin']);
                $pdo->commit();
                flash('success','Payment-In moved to Recycle Bin.');
                redirect('payment-in');
            }
            if($action==='duplicate'){
                if($txActionId<=0) throw new RuntimeException('Invalid Payment-In transaction.');
                $st=$pdo->prepare('SELECT * FROM transactions WHERE id=? AND company_id=? AND txn_type="payment_in" AND deleted_at IS NULL LIMIT 1');
                $st->execute([$txActionId,$cid]);$tx=$st->fetch();
                if(!$tx) throw new RuntimeException('Payment-In transaction not found.');
                $pdo->beginTransaction();
                $doc=next_document_in_transaction($pdo,$cid,'payment_in','PI-');
                $date=transaction_datetime(null);
                $pdo->prepare('INSERT INTO transactions(company_id,party_id,txn_type,document_no,txn_date,due_date,subtotal,total,paid,due,currency_code,status,notes,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$cid,$tx['party_id'],'payment_in',$doc,$date,null,(float)$tx['subtotal'],(float)$tx['total'],(float)$tx['paid'],(float)$tx['due'],$tx['currency_code']??$u['currency_code'],'final','Duplicate of '.$tx['document_no'].((string)($tx['notes']??'')!==''?' · '.(string)$tx['notes']:''),$u['id']]);
                $newId=(int)$pdo->lastInsertId();
                $ps=$pdo->prepare('SELECT method,account_name,reference_no,cheque_date,amount,status FROM payment_lines WHERE transaction_id=? ORDER BY id');
                $ps->execute([$txActionId]);$oldPayments=$ps->fetchAll();
                $pl=$pdo->prepare('INSERT INTO payment_lines(transaction_id,method,account_name,reference_no,cheque_date,amount,status) VALUES(?,?,?,?,?,?,?)');
                foreach($oldPayments as $p){$pl->execute([$newId,$p['method'],$p['account_name'],$p['reference_no'],$p['cheque_date'],$p['amount'],$p['status']]);}
                $ls=$pdo->prepare('SELECT account_code,account_name,debit,credit,memo FROM ledger_entries WHERE transaction_id=? ORDER BY id');
                $ls->execute([$txActionId]);$oldLedger=$ls->fetchAll();
                $le=$pdo->prepare('INSERT INTO ledger_entries(company_id,transaction_id,entry_date,account_code,account_name,debit,credit,memo) VALUES(?,?,?,?,?,?,?,?)');
                foreach($oldLedger as $l){$le->execute([$cid,$newId,$date,$l['account_code'],$l['account_name'],$l['debit'],$l['credit'],$l['memo']]);}
                audit('duplicate','transaction',$newId,['type'=>'payment_in','source_transaction_id'=>$txActionId,'document_no'=>$doc]);
                $pdo->commit();
                flash('success','Payment-In duplicated as '.$doc.'.');
                redirect('payment-in?view='.$newId);
            }
            $editId=(int)($_POST['transaction_id']??0);
            $existingTx=null;
            if($editId>0){
                $st=$pdo->prepare('SELECT t.* FROM transactions t WHERE t.id=? AND t.company_id=? AND t.txn_type="payment_in" AND t.deleted_at IS NULL LIMIT 1');
                $st->execute([$editId,$cid]); $existingTx=$st->fetch();
                if(!$existingTx) throw new RuntimeException('Payment-In transaction not found or it has been moved to Recycle Bin.');
            }
            $party=(int)($_POST['party_id']??0);
            if($party<=0)throw new RuntimeException('Party is required.');
            $st=db()->prepare('SELECT p.id,p.name,COALESCE((SELECT GROUP_CONCAT(pr.role ORDER BY pr.role SEPARATOR ",") FROM party_roles pr WHERE pr.party_id=p.id),"") role_list FROM parties p WHERE p.id=? AND p.company_id=? LIMIT 1');$st->execute([$party,$cid]);$pr=$st->fetch();
            if(!$pr)throw new RuntimeException('Invalid party.');
            $partyRoles=$pr['role_list']!==''?array_map('trim',explode(',',$pr['role_list'])):[];
            if(!array_intersect($partyRoles,['customer','investor','lender','other']))throw new RuntimeException('This party is not enabled for Payment In.');
            $methods=$_POST['pay_method']??[];$amounts=$_POST['pay_amount']??[];$accounts=$_POST['pay_account']??[];$refs=$_POST['pay_ref']??($_POST['pay_reference']??[]);$cheqDates=$_POST['pay_cheque_date']??[];
            $rows=[];$received=0;
            foreach($methods as $i=>$rawMethod){$a=max(0,(float)($amounts[$i]??0));if($a<=0)continue;[$m,$acct]=normalize_payment_method($pdo,$cid,(string)$rawMethod,trim($accounts[$i]??''));$ref=trim($refs[$i]??'');$cd=$cheqDates[$i]??null;if($m==='cheque'&&$ref==='')throw new RuntimeException('Cheque number is required.');$rows[]=[$m,$acct?:null,$ref?:null,$cd?:null,$a];$received+=$a;}
            if($received<=0)throw new RuntimeException('Enter received amount.');
            $outstandingSql='SELECT COALESCE(SUM(CASE WHEN txn_type="sale" THEN due WHEN txn_type="payment_in" THEN -total ELSE 0 END),0) FROM transactions WHERE company_id=? AND party_id=? AND deleted_at IS NULL';
            $outstandingArgs=[$cid,$party];
            if($editId>0){$outstandingSql.=' AND id<>?';$outstandingArgs[]=$editId;}
            $st=$pdo->prepare($outstandingSql);$st->execute($outstandingArgs);$outstanding=max(0,(float)$st->fetchColumn());
            $isDueBasedParty=in_array('customer',$partyRoles,true) && !in_array('investor',$partyRoles,true) && !in_array('lender',$partyRoles,true);
            if($isDueBasedParty && $received>$outstanding+0.01)throw new RuntimeException('Received amount cannot be greater than the customer outstanding due ('.money($outstanding).').');
            $date=transaction_datetime($_POST['txn_date']??null);$doc=trim((string)($_POST['document_no']??''));$pdo->beginTransaction();
            if($editId>0){
                if($doc==='')$doc=(string)$existingTx['document_no'];
                $tid=$editId;
                $pdo->prepare('UPDATE transactions SET party_id=?,document_no=?,txn_date=?,due_date=NULL,subtotal=?,total=?,paid=?,due=0,status="final",notes=? WHERE id=? AND company_id=? AND txn_type="payment_in" AND deleted_at IS NULL')
                    ->execute([$party,$doc,$date,$received,$received,$received,trim((string)($_POST['notes']??'')),$tid,$cid]);
                $pdo->prepare('DELETE FROM payment_lines WHERE transaction_id=?')->execute([$tid]);
                $pdo->prepare('DELETE FROM ledger_entries WHERE transaction_id=? AND company_id=?')->execute([$tid,$cid]);
            }else{
                if($doc==='')$doc=next_document_in_transaction($pdo,$cid,'payment_in','PI-');
                $pdo->prepare('INSERT INTO transactions(company_id,party_id,txn_type,document_no,txn_date,due_date,subtotal,total,paid,due,currency_code,status,notes,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$cid,$party,'payment_in',$doc,$date,null,$received,$received,$received,0,$u['currency_code'],'final',trim((string)($_POST['notes']??'')),$u['id']]);
                $tid=(int)$pdo->lastInsertId();
            }
            $pl=$pdo->prepare('INSERT INTO payment_lines(transaction_id,method,account_name,reference_no,cheque_date,amount,status) VALUES(?,?,?,?,?,?,?)');
            $ledger=[];
            foreach($rows as [$m,$acct,$ref,$cd,$a]){
                $pl->execute([$tid,$m,$acct,$ref,$cd,$a,'completed']);
                [$code,$name]=payment_account_code($m,$acct);
                $ledger[]=[$code,$name,$a,0,$doc];
            }
            if(in_array('investor',$partyRoles,true)){
                $ledger[]=['3100','Investor Capital',0,$received,$doc];
            }elseif(in_array('lender',$partyRoles,true)){
                $ledger[]=['2100','Loan Payable',0,$received,$doc];
            }else{
                $ledger[]=['1200','Accounts Receivable',0,$received,$doc];
            }
            post_ledger($pdo,$cid,$tid,$date,$ledger);
            audit($editId>0?'update':'create','transaction',$tid,['type'=>'payment_in','document'=>$doc,'total'=>$received,'party_id'=>$party,'edited'=>$editId>0]);
            $pdo->commit();
            flash('success',$editId>0?'Payment-In '.$doc.' updated successfully.':'Payment-In '.$doc.' saved successfully.');
            redirect('payment-in?view='.$tid);
        }catch(Throwable $e){if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();flash('error',$e->getMessage());redirect('payment-in');}
    }
    $partyRows=db()->prepare('SELECT p.id,p.name,p.phone,COALESCE((SELECT GROUP_CONCAT(pr.role ORDER BY pr.role SEPARATOR ", ") FROM party_roles pr WHERE pr.party_id=p.id),"") role_list,COALESCE((SELECT SUM(CASE WHEN t.txn_type="sale" THEN t.due WHEN t.txn_type="payment_in" THEN -t.total ELSE 0 END) FROM transactions t WHERE t.company_id=? AND t.party_id=p.id AND t.deleted_at IS NULL),0) outstanding FROM parties p WHERE p.company_id=? AND EXISTS(SELECT 1 FROM party_roles pr WHERE pr.party_id=p.id AND pr.role IN ("customer","investor","lender","other")) ORDER BY p.name');
    $partyRows->execute([$cid,$cid]);$parties=$partyRows->fetchAll();
    $banks=db()->prepare('SELECT id,name,bank_name,account_number FROM bank_accounts WHERE company_id=? AND active=1 ORDER BY name');$banks->execute([$cid]);$bankRows=$banks->fetchAll();
    $editTx=null;$editPayments=[];
    if(isset($_GET['edit'])){
        $editId=(int)$_GET['edit'];
        $editSt=$pdo->prepare('SELECT t.*,p.name party_name,p.phone party_phone FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.id=? AND t.company_id=? AND t.txn_type="payment_in" AND t.deleted_at IS NULL LIMIT 1');
        $editSt->execute([$editId,$cid]);$editTx=$editSt->fetch(PDO::FETCH_ASSOC);
        if(!$editTx){flash('error','Payment-In transaction not found or it has been moved to Recycle Bin.');redirect('payment-in');}
        $editPaySt=$pdo->prepare('SELECT * FROM payment_lines WHERE transaction_id=? ORDER BY id');$editPaySt->execute([$editId]);$editPayments=$editPaySt->fetchAll(PDO::FETCH_ASSOC);
    }
    $paymentBalanceDefaults=payment_method_current_balances_v252($cid,$bankRows,(int)($editTx['id']??0));
    $editPartyBalance=$editTx?party_current_balance_v253($cid,(int)$editTx['party_id'],(int)$editTx['id']):0.0;
    $showNewPayment=isset($_GET['new']) || (bool)$editTx;
    page_start('Payment In');
    if(isset($_GET['view'])){
        $tid=(int)$_GET['view'];$st=db()->prepare('SELECT t.*,p.name party_name,p.phone party_phone,p.address party_address FROM transactions t LEFT JOIN parties p ON p.id=t.party_id AND p.company_id=t.company_id WHERE t.id=? AND t.company_id=? AND t.txn_type="payment_in" LIMIT 1');$st->execute([$tid,$cid]);$tx=$st->fetch();
        if($tx){$ps=db()->prepare('SELECT * FROM payment_lines WHERE transaction_id=? ORDER BY id');$ps->execute([$tid]);$payments=$ps->fetchAll();
        ?><?php render_payment_document_v251($tx,$payments,$u,"in",isset($_GET['print'])); ?><?php page_end();exit;}
    }
    $st=db()->prepare('SELECT t.*,p.name party_name FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.company_id=? AND t.txn_type="payment_in" AND t.deleted_at IS NULL ORDER BY t.id DESC LIMIT 50');$st->execute([$cid]);$rows=$st->fetchAll();
    ?>
    <?php if($showNewPayment): ?>
    <div class="panel payment-in-entry-panel" id="newPayment"><form method="post"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><?php if($editTx): ?><input type="hidden" name="transaction_id" value="<?=(int)$editTx['id']?>"><?php endif; ?><div class="entry-top"><div><?php party_search_field('Party','customer_all',(int)($editTx['party_id']??0),(string)($editTx['party_name']??''),(string)($editTx['party_phone']??'')); ?><div class="subtle" id="partyDue" style="margin-top:6px">Select a party to see outstanding due.</div></div><div><div class="form-group"><label>Receipt Number</label><input name="document_no" value="<?=e((string)($editTx['document_no']??''))?>" placeholder="Auto: PI-01"></div><div class="form-group"><label>Date*</label><input type="date" name="txn_date" value="<?=e($editTx?date('Y-m-d',strtotime((string)$editTx['txn_date'])):date('Y-m-d'))?>" required></div></div><div class="entry-right"><div class="right-card"><div class="title">CURRENT DUE</div><div class="value" id="currentDue">৳0.00</div></div></div></div>
    <div class="payment-box"><div class="panel-head"><h2>Payment Methods</h2><span class="subtle">Split one receipt across multiple methods</span></div><div id="paymentRows">
      <?php $renderPaymentRows=$editPayments?:[null]; foreach($renderPaymentRows as $payRow): $payMethod=(string)($payRow['method']??'cash'); ?>
      <div class="payment-line"><select name="pay_method[]" onchange="togglePaymentFields(this)"><?=payment_select_options($bankRows,$payMethod,(string)($payRow['account_name']??''))?></select><input type="date" name="pay_cheque_date[]" class="pay-cheque-date" value="<?=e((string)($payRow['cheque_date']??''))?>" <?=$payMethod==='cheque'?'':'style="display:none"'?>><input name="pay_ref[]" placeholder="Reference / Cheque No." value="<?=e((string)($payRow['reference_no']??''))?>"><input type="number" min="0" step="0.01" name="pay_amount[]" value="<?=e((string)($payRow['amount']??'0'))?>" placeholder="Amount"><div class="payment-current-balance-v252" aria-live="polite" style="grid-column:1/-1;font-size:12px;color:#64748b;margin-top:-3px;">Balance after this payment: —</div></div>
      <?php endforeach; ?>
    </div><button type="button" class="btn" onclick="addPayment()">+ Add Payment</button>
    <section class="payment-balance-summary-v253" id="paymentBalanceSummary" aria-live="polite">
      <div class="payment-balance-summary-heading">CASH / BANK BALANCE AFTER RECEIPT</div>
      <div class="payment-party-balance-v253" id="paymentPartyBalanceSummary" aria-live="polite">
        <span>Party balance after receipt</span><strong>Choose a party to calculate.</strong>
      </div>
      <div class="payment-balance-summary-items"><span>Cash/Bank balance preview.</span></div>
    </section></div><div class="grid2" style="margin-top:12px"><div class="form-group"><label>Notes</label><textarea name="notes" rows="3" placeholder="Add description"><?=e((string)($editTx['notes']??''))?></textarea></div><div class="metric-card"><div class="label">Total Received</div><div class="value" id="receivedPreview">৳0.00</div></div></div><div class="form-footer" style="margin:0 -16px -16px"><a class="btn" href="<?=e(url('payment-in'))?>">Cancel</a><button class="btn primary"><?=$editTx?'Update Payment-In':'Save Payment-In'?></button></div></form></div>
    <?php endif; ?>
    <?php if(!$showNewPayment): ?>
    <div class="panel payment-in-list-panel" style="margin-top:0">
      <div class="panel-head payment-in-list-head">
        <h2>TRANSACTIONS</h2>
        <div class="payment-in-list-tools">
          <input class="input" id="paymentInSearch" type="search" autocomplete="off" placeholder="Search receipt, party or phone" aria-label="Search Payment-In transactions">
          <a class="btn primary" href="<?=e(url('payment-in?new=1'))?>">⊕ Add Payment-In</a>
        </div>
      </div>
      <div class="table-wrap"><table><thead><tr><th>DATE</th><th>RECEIPT NO.</th><th>PARTY NAME</th><th>PAYMENT TYPE</th><th>AMOUNT</th><th>ACTION</th></tr></thead><tbody id="paymentInTableBody"><?php foreach($rows as $r):?><tr data-payment-in-row="1"><td><?=e(!empty($r['txn_date'])?date('d/m/Y',strtotime($r['txn_date'])):'—')?></td><td><?=e($r['document_no'])?></td><td><?=e($r['party_name']??'')?></td><td>Multiple / See receipt</td><td><?=money((float)$r['total'])?></td><td class="action"><div style="display:flex;align-items:center;gap:6px;justify-content:flex-end">
          <a class="btn small-btn" href="<?=e(url('payment-in?edit='.(int)$r['id']))?>">View / Edit</a>
          <details class="row-actions"><summary class="dots" aria-label="Actions">⋮</summary>
            <div class="row-menu">
              <a href="<?=e(url('payment-in?view='.(int)$r['id']))?>">Print Preview</a>
              <a href="<?=e(url('payment-in?view='.(int)$r['id'].'&print=1'))?>">Print</a>
              <form method="post"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="payment_action" value="duplicate"><input type="hidden" name="transaction_id" value="<?=$r['id']?>"><button type="submit">Duplicate</button></form>
              <form method="post" onsubmit="return confirm('Delete this Payment-In? It will move to Recycle Bin.')"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="payment_action" value="delete"><input type="hidden" name="transaction_id" value="<?=$r['id']?>"><button type="submit">Delete</button></form>
            </div>
          </details>
        </div></td></tr><?php endforeach;if(!$rows):?><tr><td colspan="6" class="subtle">No payment-in transactions yet.</td></tr><?php endif;?><tr id="paymentInNoSearchResults" hidden><td colspan="6" class="subtle">No matching Payment-In transactions found.</td></tr></tbody></table></div></div>
    <?php endif; ?>
    <style>
      .payment-current-balance-v252{display:block!important;grid-column:1/-1!important;width:100%;box-sizing:border-box;padding:5px 8px;border-radius:5px;background:#f8fafc;font-size:12px!important;color:#64748b;line-height:1.35}
      .payment-balance-summary-v253{margin-top:12px;padding:12px 14px;border:1px solid #dce6ef;border-left:4px solid #16a36a;border-radius:7px;background:#f7fafc}
      .payment-party-balance-v253{display:flex;justify-content:space-between;align-items:center;gap:12px;margin:0 0 9px;padding:10px 11px;border:1px solid #d6e7dc;border-radius:6px;background:#fff}
      .payment-party-balance-v253 span{font-size:12px;color:#526174;font-weight:600}
      .payment-party-balance-v253 strong{font-size:15px;color:#14845f;white-space:nowrap}
      .payment-party-balance-v253 strong.is-negative{color:#b4232f}
      .payment-balance-summary-heading{font-size:11px;font-weight:800;letter-spacing:.45px;color:#526174;margin-bottom:8px}
      .payment-balance-summary-items{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:8px}
      .payment-balance-summary-item{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:8px 10px;background:#fff;border:1px solid #e7edf3;border-radius:5px;font-size:12px}
      .payment-balance-summary-item strong{font-size:13px;color:#14845f;white-space:nowrap}
      .payment-balance-summary-item strong.is-negative{color:#b4232f}
      .payment-current-balance-v252.is-negative{color:#b4232f!important;background:#fff1f2}
      .payment-in-list-head{gap:16px;flex-wrap:wrap}
      .payment-in-list-tools{display:flex;align-items:center;justify-content:flex-end;gap:10px;flex:1 1 380px;min-width:0}
      .payment-in-list-tools .input{width:min(360px,100%);max-width:360px;min-width:160px;height:40px}
      .payment-in-list-tools .btn{height:40px;white-space:nowrap}
      @media(max-width:700px){.payment-in-list-tools{flex:1 1 100%;justify-content:flex-start}.payment-in-list-tools .input{flex:1;min-width:0;width:auto}.payment-in-list-tools .btn{flex:0 0 auto}}
    </style>
    <script>
    document.addEventListener('DOMContentLoaded',()=>{const search=document.getElementById('paymentInSearch'),tbody=document.getElementById('paymentInTableBody'),noMatch=document.getElementById('paymentInNoSearchResults');if(search&&tbody){search.addEventListener('input',()=>{const q=search.value.trim().toLocaleLowerCase();const rows=[...tbody.querySelectorAll('tr[data-payment-in-row]')];let shown=0;rows.forEach(row=>{const match=row.textContent.toLocaleLowerCase().includes(q);row.hidden=!match;if(match)shown++;});if(noMatch)noMatch.hidden=shown>0||rows.length===0;});}
    const party=document.getElementById('partyPartyId'),due=document.getElementById('currentDue'),note=document.getElementById('partyDue');function upd(){const d=parseFloat(party?.dataset.due||0);const roles=(party?.dataset.roles||'').split(',').map(x=>x.trim());const special=roles.includes('investor')||roles.includes('lender')||roles.includes('other');if(due)due.textContent='৳'+d.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});if(note)note.textContent=party?.value?(special?'Payment In is available for this party; amount is not limited by customer due.':'Outstanding due: '+(due?.textContent||'৳0.00')):'Select a party to see outstanding due.';}party?.addEventListener('change',()=>{upd();refreshPartyBalance();});document.addEventListener('party-selected',()=>{upd();refreshPartyBalance();});function sum(){
      let total=0;
      document.querySelectorAll('#paymentRows input[name="pay_amount[]"]').forEach(input=>total+=Math.max(0,parseFloat(input.value||0)||0));
      const target=document.getElementById('receivedPreview');
      if(target)target.textContent='৳'+total.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});
      refreshPartyBalance();
    }
    const baseBalances=<?=json_encode($paymentBalanceDefaults,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>||{};
    const defaultPartyBalance=<?=json_encode($editPartyBalance)?>;
    const defaultPartyId=<?=json_encode((int)($editTx['party_id']??0))?>;
    function refreshPartyBalance(){
      const output=document.querySelector('#paymentPartyBalanceSummary strong');
      const partyInput=document.getElementById('partyPartyId');
      if(!output)return;
      if(!partyInput?.value){output.textContent='Choose a party to calculate.';output.classList.remove('is-negative');return;}
      const stored=partyInput.dataset.balance;
      const isOriginalEditParty=defaultPartyId>0&&String(partyInput.value)===String(defaultPartyId);
      const base=isOriginalEditParty?Number(defaultPartyBalance||0):(stored!==undefined&&stored!==''?Number(stored):Number(defaultPartyBalance||0));
      let total=0;document.querySelectorAll('#paymentRows input[name="pay_amount[]"]').forEach(input=>total+=Math.max(0,parseFloat(input.value||0)||0));
      const after=base-total;
      output.textContent='৳'+Math.abs(after).toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});
      output.classList.toggle('is-negative',after<0);
    }

    function refreshPaymentBalances(){
      const running=Object.assign({},baseBalances),labels={};
      document.querySelectorAll('#paymentRows .payment-line').forEach(row=>{
        const select=row.querySelector('select[name="pay_method[]"]');
        const method=select?.value||'cash';
        const amount=Math.max(0,parseFloat(row.querySelector('input[name="pay_amount[]"]')?.value||0)||0);
        const after=Number(running[method]??0)+amount;
        const optionLabel=select?.selectedOptions?.[0]?.textContent?.trim()||'';
        labels[method]=method==='cash'?'Cash In Hand':(method==='cheque'?'Cheque / Clearing':optionLabel);
        const output=row.querySelector('.payment-current-balance-v252');
        if(output){
          const label=method==='cash'?'Cash balance after this entry':(method==='cheque'?'Cheque / Clearing balance after this entry':'Bank balance after this entry');
          output.textContent=label+': ৳'+after.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});
          output.classList.toggle('is-negative',after< -0.0001);
        }
        running[method]=after;
      });
      const summary=document.querySelector('#paymentBalanceSummary .payment-balance-summary-items');
      if(summary){
        summary.replaceChildren();
        const used=[...new Set(document.querySelectorAll('#paymentRows select[name="pay_method[]"]'))].map(s=>s.value||'cash');
        used.forEach(method=>{
          const item=document.createElement('div');item.className='payment-balance-summary-item';
          const label=document.createElement('span');label.textContent=labels[method]||method;
          const value=document.createElement('strong');const balance=Number(running[method]??0);
          value.textContent='৳'+balance.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});
          value.classList.toggle('is-negative',balance< -0.0001);
          item.append(label,value);summary.append(item);
        });
      }
    }
    const paymentRowsWrap=document.getElementById('paymentRows');
    paymentRowsWrap?.addEventListener('input',event=>{
      if(event.target.matches('input[name="pay_amount[]"]')){sum();refreshPaymentBalances();}
    });
    paymentRowsWrap?.addEventListener('change',event=>{
      if(event.target.matches('select[name="pay_method[]"]'))refreshPaymentBalances();
    });
    if(paymentRowsWrap&&window.MutationObserver)new MutationObserver(refreshPaymentBalances).observe(paymentRowsWrap,{childList:true});
    upd();sum();refreshPaymentBalances();refreshPartyBalance();});
    </script><?php page_end();exit;
}


/**
 * Shared A4 print layout for Payment-In receipts and Payment-Out vouchers.
 */
function render_payment_document_v251(array $tx,array $payments,array $u,string $direction,bool $autoPrint=false): void {
    $isIn=$direction==='in';
    $companyId=(int)($u['company_id']??0);
    $paper=setting('print_paper_size','A4',$companyId);
    if(!in_array($paper,['A4','A5'],true))$paper='A4';
    $title=$isIn?'PAYMENT RECEIPT':'PAYMENT VOUCHER';
    $listUrl=url($isIn?'payment-in':'payment-out');
    $editUrl=url(($isIn?'payment-in':'payment-out').'?edit='.(int)($tx['id']??0));
    $amountLabel=$isIn?'AMOUNT RECEIVED':'AMOUNT PAID';
    $partyLabel=$isIn?'RECEIVED FROM':'PAID TO';
    $amount=(float)($tx['total']??0);
    $txnDate=!empty($tx['txn_date'])?date('d M Y',strtotime((string)$tx['txn_date'])):'—';
    $logo=saas_company_logo_url($u['logo_path']??null);
    $company=['name'=>(string)($u['company_name']??''),'email'=>'','phone'=>'','address'=>''];
    try {
        $companySt=db()->prepare('SELECT name,email,phone,address FROM companies WHERE id=? LIMIT 1');
        $companySt->execute([(int)($u['company_id']??0)]);
        $companyRow=$companySt->fetch(PDO::FETCH_ASSOC);
        if($companyRow)$company=array_merge($company,$companyRow);
    } catch(Throwable $ignored) {}
    $companyMeta=array_values(array_filter([
        trim((string)$company['address']),
        trim((string)$company['phone']),
        trim((string)$company['email'])
    ],fn($v)=>$v!==''));
    $partyName=trim((string)($tx['party_name']??''))?:'—';
    $partyPhone=trim((string)($tx['party_phone']??''));
    $partyAddress=trim((string)($tx['party_address']??''));
    $notes=trim((string)($tx['notes']??''));
    $purposeLabel='';
    if(!$isIn) {
        try {
            $purposeSt=db()->prepare('SELECT account_name FROM ledger_entries WHERE company_id=? AND transaction_id=? AND debit>0 AND account_code NOT IN ("1000","1010","1020") ORDER BY id DESC LIMIT 1');
            $purposeSt->execute([(int)($u['company_id']??0),(int)($tx['id']??0)]);
            $purposeLabel=trim((string)($purposeSt->fetchColumn()?:''));
        } catch(Throwable $ignored) {}
    }

    // Party balance after this transaction, using the same formula shown on /parties.
    // This is intentionally separate from the company's Cash/Bank balance.
    $paymentBalanceRows=[];
    try {
        $partyId=(int)($tx['party_id']??0);
        $transactionId=(int)($tx['id']??0);
        if($partyId>0 && $transactionId>0) {
            $paymentBalanceRows[]=[
                'label'=>$partyName,
                'balance'=>party_balance_after_transaction_v253($companyId,$partyId,$transactionId)
            ];
        }
    } catch(Throwable $balanceError) {
        error_log('Payment document party balance display failed: '.$balanceError->getMessage());
        $paymentBalanceRows=[];
    }
    ?>
    <style>
      .payment-doc-preview{max-width:100%;margin:0 auto;padding:18px 12px 92px;box-sizing:border-box;background:#f1f5f9;min-height:calc(100vh - 52px)}
      .payment-doc-toolbar{position:fixed;left:0;right:0;bottom:0;z-index:2147483600;display:flex;justify-content:space-between;align-items:center;gap:12px;padding:10px 18px;background:#fff;border:1px solid #e5e7eb;border-left:0;border-right:0;border-bottom:0;box-shadow:0 -4px 18px rgba(15,23,42,.13);box-sizing:border-box}
      .payment-doc-toolbar-left,.payment-doc-toolbar-right{display:flex;align-items:center;gap:8px;min-width:0}
      .payment-doc-toolbar-left strong{font-size:13px;color:#1f2937;white-space:nowrap}
      .payment-doc-default{font-size:12px;color:#64748b;white-space:nowrap}
      .payment-doc-paper-toggle{display:flex;align-items:center;gap:4px;padding:3px;background:#f3f4f6;border:1px solid #e5e7eb;border-radius:10px}
      .payment-doc-paper-btn{border:0;background:transparent;border-radius:8px;padding:7px 12px;font:600 13px/1 Arial,sans-serif;color:#475569;cursor:pointer}
      .payment-doc-paper-btn.active{background:#111827;color:#fff;box-shadow:0 1px 4px rgba(15,23,42,.18)}
      .payment-doc-toolbar-right .btn{height:34px;white-space:nowrap}
      .payment-doc-sheet{width:210mm;max-width:100%;min-height:297mm;margin:0 auto;padding:12mm;background:#fff;border:1px solid #e2e8f0;border-radius:10px;box-shadow:0 3px 18px rgba(15,23,42,.08);box-sizing:border-box;color:#202b38;font-family:Roboto,Arial,sans-serif}
      .payment-doc-sheet.paper-a5{width:148mm;min-height:210mm;padding:9mm}
      .payment-doc-header{display:flex;justify-content:space-between;align-items:flex-start;gap:24px;padding-bottom:18px;border-bottom:3px solid #fcb000}
      .payment-doc-brand{display:flex;align-items:flex-start;gap:14px;min-width:0}
      .payment-doc-logo{width:66px;height:66px;object-fit:contain;flex:0 0 66px}
      .payment-doc-company{font-size:22px;line-height:1.2;font-weight:800;color:#1d2939;margin:1px 0 7px}
      .payment-doc-company-meta{font-size:10px;line-height:1.65;color:#64748b;max-width:105mm;overflow-wrap:anywhere}
      .payment-doc-heading{text-align:right;min-width:175px}
      .payment-doc-heading .doc-type{display:inline-block;padding:6px 9px;background:#fff7e3;color:#8c5a00;border-radius:4px;font-size:10px;font-weight:800;letter-spacing:1px}
      .payment-doc-heading .doc-number{font-size:22px;font-weight:800;color:#1d2939;margin-top:9px;white-space:nowrap}
      .payment-doc-heading .doc-date{font-size:11px;color:#64748b;margin-top:4px}
      .payment-doc-info{display:grid;grid-template-columns:1fr 1fr;gap:13px;margin-top:20px}
      .payment-doc-info-card{padding:13px 15px;border:1px solid #e2e8f0;border-radius:7px;min-height:90px}
      .payment-doc-label{font-size:9px;letter-spacing:.7px;font-weight:800;color:#8290a0;text-transform:uppercase;margin-bottom:8px}
      .payment-doc-party-name{font-size:15px;font-weight:700;color:#263548}
      .payment-doc-party-meta{font-size:10px;line-height:1.6;color:#64748b;margin-top:5px;overflow-wrap:anywhere}
      .payment-doc-purpose{display:inline-block;margin-top:7px;padding:4px 7px;border-radius:4px;background:#f1f5f9;color:#526174;font-size:9px;font-weight:600}
      .payment-doc-amount{display:flex;justify-content:space-between;align-items:center;gap:16px;margin-top:15px;padding:15px 18px;border-radius:7px;background:#f7f9fc;border-left:4px solid #fcb000}
      .payment-doc-amount-label{font-size:10px;font-weight:700;letter-spacing:.6px;color:#64748b}
      .payment-doc-amount-value{font-size:25px;font-weight:800;line-height:1.25;color:#14845f;white-space:nowrap}
      .payment-doc-section-title{margin:24px 0 9px;font-size:12px;font-weight:800;letter-spacing:.35px;color:#263548}
      .payment-doc-table{width:100%;border-collapse:collapse;table-layout:auto}
      .payment-doc-table th{padding:9px 8px;background:#f4f6f8;border-bottom:1px solid #dce3ea;color:#59687a;font-size:9px;font-weight:800;text-align:left;letter-spacing:.35px}
      .payment-doc-table td{padding:11px 8px;border-bottom:1px solid #e7ecf1;font-size:10px;color:#334155;white-space:normal;vertical-align:top}
      .payment-doc-table .amount{text-align:right;white-space:nowrap;font-weight:700}
      .payment-doc-table .payment-party-balance-negative{color:#b4232f}
      .payment-doc-table tfoot td{padding:12px 8px;border-top:1.5px solid #9aa8b7;border-bottom:0;font-size:11px;font-weight:800}
      .payment-doc-notes{margin-top:19px;padding:11px 13px;background:#fafbfc;border:1px solid #e8edf2;border-radius:6px}
      .payment-doc-notes .payment-doc-label{margin-bottom:5px}
      .payment-doc-notes-text{font-size:10px;color:#475569;line-height:1.55;white-space:pre-wrap}
      .payment-doc-signatures{display:grid;grid-template-columns:1fr 1fr;gap:55px;margin-top:58px;padding:0 8px}
      .payment-doc-signature{border-top:1px solid #9aa6b2;padding-top:7px;text-align:center;font-size:10px;font-weight:600;color:#526174}
      .payment-doc-footer{margin-top:34px;padding-top:10px;border-top:1px solid #e4e9ef;text-align:center;color:#98a2b0;font-size:9px}
      @media(max-width:650px){
        .payment-doc-toolbar{align-items:flex-start;flex-direction:column;padding:9px 12px}
        .payment-doc-toolbar-left,.payment-doc-toolbar-right{width:100%;justify-content:flex-end;flex-wrap:wrap}
        .payment-doc-toolbar-left{justify-content:flex-start}
        .payment-doc-preview{padding-bottom:126px}
        .payment-doc-sheet{padding:18px 14px;min-height:0;width:100%}
        .payment-doc-sheet.paper-a5{width:100%;min-height:0;padding:14px}
        .payment-doc-header{gap:12px}
        .payment-doc-logo{width:48px;height:48px;flex-basis:48px}
        .payment-doc-company{font-size:17px}
        .payment-doc-company-meta{font-size:9px}
        .payment-doc-heading{min-width:120px}
        .payment-doc-heading .doc-number{font-size:17px}
        .payment-doc-info{gap:8px}
        .payment-doc-info-card{padding:10px;min-height:82px}
        .payment-doc-amount{padding:12px}
        .payment-doc-amount-value{font-size:20px}
        .payment-doc-table th,.payment-doc-table td{padding:8px 5px;font-size:9px}
        .payment-doc-signatures{gap:24px;margin-top:42px}
      }
      @page{size:A4 portrait;margin:0}
      @media print{
        html,body{margin:0!important;padding:0!important;background:#fff!important}
        .sidebar,.topbar,.page-title,.payment-doc-toolbar,.header-flashes{display:none!important}
        .main{margin:0!important;min-height:0!important}
        .content{padding:0!important;margin:0!important}
        .payment-doc-preview{max-width:none!important;margin:0!important;padding:0!important;background:#fff!important}
        .payment-doc-sheet{width:210mm!important;max-width:none!important;min-height:297mm!important;margin:0!important;padding:12mm!important;border:0!important;border-radius:0!important;box-shadow:none!important}
        .payment-doc-sheet.paper-a5{width:148mm!important;min-height:210mm!important;padding:9mm!important}
        .payment-doc-header,.payment-doc-info-card,.payment-doc-amount,.payment-doc-table tr,.payment-doc-notes,.payment-doc-signatures{break-inside:avoid}
        .payment-doc-amount,.payment-doc-table th{print-color-adjust:exact;-webkit-print-color-adjust:exact}
        a{color:inherit!important;text-decoration:none!important}
      }
    </style>
    <div class="payment-doc-preview">
      <div class="payment-doc-toolbar">
        <div class="payment-doc-toolbar-left">
          <strong><?=e($isIn?'Payment-In Print Preview':'Payment-Out Print Preview')?></strong>
          <span class="payment-doc-default">Default: <?=e($paper)?></span>
          <div class="payment-doc-paper-toggle" role="group" aria-label="Paper size">
            <button type="button" class="payment-doc-paper-btn <?=$paper==='A4'?'active':''?>" data-payment-paper="A4" onclick="paymentDocPreviewSetSize('A4')">A4</button>
            <button type="button" class="payment-doc-paper-btn <?=$paper==='A5'?'active':''?>" data-payment-paper="A5" onclick="paymentDocPreviewSetSize('A5')">A5</button>
          </div>
        </div>
        <div class="payment-doc-toolbar-right">
          <a class="btn" href="<?=e($listUrl)?>">Close Preview</a>
          <a class="btn" href="<?=e($editUrl)?>">Edit</a>
          <button type="button" class="btn primary" onclick="paymentDocPreviewPrint()">Print</button>
        </div>
      </div>
      <main class="payment-doc-sheet <?=$paper==='A5'?'paper-a5':'paper-a4'?>" id="paymentDocPreviewSheet">
        <header class="payment-doc-header">
          <div class="payment-doc-brand">
            <?php if($logo): ?><img class="payment-doc-logo" src="<?=e($logo)?>" alt="Company logo"><?php endif; ?>
            <div>
              <div class="payment-doc-company"><?=e((string)$company['name'])?></div>
              <?php if($companyMeta): ?><div class="payment-doc-company-meta"><?=e(implode(' · ',$companyMeta))?></div><?php endif; ?>
            </div>
          </div>
          <div class="payment-doc-heading">
            <div class="doc-type"><?=e($title)?></div>
            <div class="doc-number"><?=e((string)($tx['document_no']??''))?></div>
            <div class="doc-date">Date: <?=e($txnDate)?></div>
          </div>
        </header>
        <section class="payment-doc-info">
          <div class="payment-doc-info-card">
            <div class="payment-doc-label"><?=e($partyLabel)?></div>
            <div class="payment-doc-party-name"><?=e($partyName)?></div>
            <?php if($partyPhone!==''): ?><div class="payment-doc-party-meta">Phone: <?=e($partyPhone)?></div><?php endif; ?>
            <?php if($partyAddress!==''): ?><div class="payment-doc-party-meta"><?=e($partyAddress)?></div><?php endif; ?>
          </div>
          <div class="payment-doc-info-card">
            <div class="payment-doc-label">DOCUMENT DETAILS</div>
            <div class="payment-doc-party-name"><?=e($title)?></div>
            <div class="payment-doc-party-meta">Document No: <?=e((string)($tx['document_no']??''))?><br>Date: <?=e($txnDate)?></div>
            <?php if($purposeLabel!==''): ?><span class="payment-doc-purpose"><?=e($purposeLabel)?></span><?php endif; ?>
          </div>
        </section>
        <section class="payment-doc-amount">
          <div class="payment-doc-amount-label"><?=e($amountLabel)?></div>
          <div class="payment-doc-amount-value"><?=e(money($amount))?></div>
        </section>
        <h2 class="payment-doc-section-title">PAYMENT DETAILS</h2>
        <table class="payment-doc-table">
          <thead><tr><th style="width:7%">#</th><th>METHOD</th><th>ACCOUNT</th><th>REFERENCE</th><th>CHEQUE DATE</th><th class="amount">AMOUNT</th></tr></thead>
          <tbody>
            <?php if($payments): foreach($payments as $index=>$payment): ?>
              <tr>
                <td><?=($index+1)?></td>
                <td><?=e(ucwords(str_replace('_',' ',(string)($payment['method']??''))))?></td>
                <td><?=e((string)($payment['account_name']??'—')?:'—')?></td>
                <td><?=e((string)($payment['reference_no']??'—')?:'—')?></td>
                <td><?=!empty($payment['cheque_date'])?e(date('d/m/Y',strtotime((string)$payment['cheque_date']))):'—'?></td>
                <td class="amount"><?=e(money((float)($payment['amount']??0)))?></td>
              </tr>
            <?php endforeach; else: ?>
              <tr><td colspan="6" style="text-align:center;color:#8792a2">No payment details available.</td></tr>
            <?php endif; ?>
          </tbody>
          <tfoot><tr><td colspan="5" style="text-align:right">TOTAL <?=e($isIn?'RECEIVED':'PAID')?></td><td class="amount"><?=e(money($amount))?></td></tr></tfoot>
        </table>
        <?php if($paymentBalanceRows): ?>
          <h2 class="payment-doc-section-title"><?=e($isIn?'PARTY BALANCE AFTER RECEIPT':'PARTY BALANCE AFTER PAYMENT')?></h2>
          <table class="payment-doc-table payment-doc-balance-table">
            <thead><tr><th>PARTY</th><th class="amount">PARTY BALANCE AFTER THIS TRANSACTION</th></tr></thead>
            <tbody>
              <?php foreach($paymentBalanceRows as $balanceRow): ?>
                <tr><td><?=e($balanceRow['label'])?></td><td class="amount <?=((float)$balanceRow['balance'])<0?'payment-party-balance-negative':''?>"><?=e(money(abs((float)$balanceRow['balance'])))?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
        <?php if($notes!==''): ?>
          <section class="payment-doc-notes"><div class="payment-doc-label">NOTE</div><div class="payment-doc-notes-text"><?=e($notes)?></div></section>
        <?php endif; ?>
        <section class="payment-doc-signatures">
          <div class="payment-doc-signature"><?=$isIn?'Received By':'Paid By'?></div>
          <div class="payment-doc-signature">Authorized Signature</div>
        </section>
        <footer class="payment-doc-footer">This is a computer-generated <?=e(strtolower($title))?>.</footer>
      </main>
    </div>
    </div>
    <script>
    (function(){
      function getSheet(){return document.getElementById('paymentDocPreviewSheet');}
      window.paymentDocPreviewSetSize=function(size){
        size=size==='A5'?'A5':'A4';
        var sheet=getSheet();if(!sheet)return;
        sheet.classList.toggle('paper-a5',size==='A5');
        sheet.classList.toggle('paper-a4',size==='A4');
        document.querySelectorAll('[data-payment-paper]').forEach(function(btn){
          btn.classList.toggle('active',btn.dataset.paymentPaper===size);
        });
      };
      window.paymentDocPreviewPrint=function(){
        var sheet=getSheet();if(!sheet)return;
        var size=sheet.classList.contains('paper-a5')?'A5':'A4';
        var frame=document.createElement('iframe');
        frame.style.position='fixed';frame.style.right='0';frame.style.bottom='0';
        frame.style.width='0';frame.style.height='0';frame.style.border='0';
        frame.setAttribute('aria-hidden','true');document.body.appendChild(frame);
        var doc=frame.contentDocument||frame.contentWindow.document;
        var links=Array.from(document.querySelectorAll('link[rel="stylesheet"]')).map(function(link){return link.outerHTML;}).join('');
        var styles=Array.from(document.querySelectorAll('style')).map(function(style){return style.textContent||'';}).join('\n');
        var extra='@page{size:'+size+' portrait;margin:0}html,body{margin:0!important;padding:0!important;background:#fff!important}.payment-doc-preview{margin:0!important;padding:0!important;background:#fff!important}.payment-doc-sheet{display:block!important;position:relative!important;width:'+(size==='A5'?'148mm':'210mm')+'!important;max-width:none!important;min-height:'+(size==='A5'?'210mm':'297mm')+'!important;margin:0!important;padding:'+(size==='A5'?'9mm':'12mm')+'!important;border:0!important;border-radius:0!important;box-shadow:none!important;background:#fff!important}.payment-doc-toolbar{display:none!important}';
        doc.open();
        doc.write('<!doctype html><html><head><meta charset="utf-8">'+links+'<style>'+styles+'\n'+extra+'</style></head><body><div class="payment-doc-preview">'+sheet.outerHTML+'</div></body></html>');
        doc.close();
        setTimeout(function(){
          try{frame.contentWindow.focus();frame.contentWindow.print();}catch(e){}
          setTimeout(function(){frame.remove();},1200);
        },180);
      };
      <?php if($autoPrint): ?>window.addEventListener('load',function(){setTimeout(window.paymentDocPreviewPrint,250);});<?php else: ?>window.addEventListener('load',function(){paymentDocPreviewSetSize(<?=json_encode($paper)?>);});<?php endif; ?>
    })();
    </script>
    <?php
}

/** v220: dedicated invoice print preview with A4/A5 toggle and company-default paper size. */
function render_invoice_print_preview(array $tx,array $lines,array $payments,array $u,string $defaultPaper,string $companySize,string $invoiceSize,string $docType,string $partyLabel,string $companyName,string $companyEmail,string $companyPhone,string $companyAddress,bool $direct=false): void {
    $paper=$defaultPaper==='A5'?'A5':'A4';
    $companySize=in_array($companySize,['small','medium','large'],true)?$companySize:'medium';
    $invoiceSize=in_array($invoiceSize,['small','medium','large'],true)?$invoiceSize:'medium';
    $logo=saas_company_logo_url($u['logo_path']??null);
    $title=$docType==='Purchase Bill'?'PURCHASE BILL':'SALE INVOICE';
    $showProductWeight=$docType==='Sale Invoice' && setting('enable_product_weight','1',(int)($u['company_id']??0))==='1';
    $partyName=(string)($tx['party_name']??($partyLabel==='Customer'?'Walk-in':'—'));
    $partyPhone=(string)($tx['party_phone']??'');
    $partyAddress=(string)($tx['party_address']??'');
    $date=!empty($tx['txn_date'])?date('d/m/Y',strtotime((string)$tx['txn_date'])):'—';
    $dueDate=!empty($tx['due_date'])?date('d/m/Y',strtotime((string)$tx['due_date'])):'—';
    $companyLines=array_values(array_filter([$companyAddress,$companyPhone,$companyEmail],fn($x)=>trim((string)$x)!==''));
    $companyMeta=implode(' · ',array_map('strval',$companyLines));
    $previewCloseUrl=$docType==='Purchase Bill'?url('purchase'):url('sales');
    $formatProductWeight=static function(float $grams): string {
        $kilograms=max(0,$grams)/1000;
        $number=rtrim(rtrim(number_format($kilograms,4,'.',''),'0'),'.');
        return ($number!==''?$number:'0').' kg';
    };
    $totalProductWeightGrams=0.0;
    foreach($lines as $weightLine){
        if(($weightLine['item_type']??'product')!=='product') continue;
        $totalProductWeightGrams+=max(0,(float)($weightLine['qty']??0))*max(0,(float)($weightLine['effective_weight_grams']??$weightLine['item_weight_grams']??0));
    }
    $totalProductWeightLabel=$formatProductWeight($totalProductWeightGrams);
    ?>
    <style>
      .sense-invoice-preview-overlay{display:none;position:fixed;inset:0;background:rgba(15,23,42,.76);z-index:2147483642;overflow:auto;padding:18px;box-sizing:border-box}
      .sense-invoice-preview-overlay.open{display:block}
      .sense-invoice-preview-direct{display:block;position:static;inset:auto;z-index:auto;background:#f1f5f9;overflow:visible;padding:0 0 82px;min-height:calc(100vh - 1px);box-sizing:border-box}
      .sense-invoice-preview-direct .sense-invoice-preview-toolbar{border-radius:0;box-shadow:0 -2px 10px rgba(15,23,42,.14);max-width:none;padding:12px 18px;margin:0}
      .sense-invoice-preview-direct .sense-invoice-preview-frame{min-height:calc(100vh - 62px);padding:20px 12px 96px}
      .sense-invoice-preview-direct .sense-invoice-preview-sheet{margin:0 auto}
      .sense-invoice-preview-toolbar{position:fixed;left:0;right:0;bottom:0;z-index:2147483600;display:flex;justify-content:space-between;align-items:center;gap:10px;max-width:none;margin:0;padding:10px 18px;background:#fff;border:1px solid #e5e7eb;border-left:0;border-right:0;border-bottom:0;border-radius:0;box-shadow:0 -4px 18px rgba(15,23,42,.16)}
      .sense-invoice-preview-toolbar-left,.sense-invoice-preview-toolbar-right{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
      .sense-invoice-paper-toggle{display:flex;align-items:center;gap:4px;padding:3px;background:#f3f4f6;border-radius:10px;border:1px solid #e5e7eb}
      .sense-invoice-paper-btn{border:0;background:transparent;border-radius:8px;padding:7px 12px;font:600 13px/1 Arial,sans-serif;color:#475569;cursor:pointer}
      .sense-invoice-paper-btn.active{background:#111827;color:#fff;box-shadow:0 1px 4px rgba(15,23,42,.18)}
      .sense-invoice-default-label{font-size:12px;color:#64748b}
      .sense-invoice-preview-frame{display:flex;justify-content:center;align-items:flex-start;overflow:auto;padding:12px 4px 36px;min-height:calc(100vh - 100px);box-sizing:border-box}
      .sense-invoice-preview-sheet{width:210mm;min-height:297mm;background:#fff;box-shadow:0 4px 26px rgba(15,23,42,.28);box-sizing:border-box;color:#172033;font-family:Arial,Helvetica,sans-serif;padding:12mm;position:relative;transition:width .15s ease,min-height .15s ease,padding .15s ease;font-size:12px}
      .sense-invoice-preview-sheet.paper-a5{width:148mm;min-height:210mm;padding:9mm;font-size:10px}
      .sense-invoice-preview-sheet .sip-head{display:flex;justify-content:space-between;gap:20px;border-bottom:2px solid #111827;padding-bottom:12px;margin-bottom:12px}
      .sense-invoice-preview-sheet .sip-brand{display:flex;gap:10px;align-items:flex-start;min-width:0}
      .sense-invoice-preview-sheet .sip-logo{max-width:58mm;max-height:24mm;object-fit:contain}
      .sense-invoice-preview-sheet.paper-a5 .sip-logo{max-width:42mm;max-height:17mm}
      .sense-invoice-preview-sheet .sip-company-name{font-size:24px;font-weight:800;line-height:1.1;margin-bottom:5px}
      .sense-invoice-preview-sheet.paper-a5 .sip-company-name{font-size:18px}
      .sense-invoice-preview-sheet .sip-company-meta{font-size:10px;line-height:1.5;color:#64748b;white-space:pre-line;max-width:105mm}
      .sense-invoice-preview-sheet.paper-a5 .sip-company-meta{font-size:8px;max-width:70mm}
      .sense-invoice-preview-sheet .sip-title{text-align:right;min-width:38mm}
      .sense-invoice-preview-sheet .sip-title h1{font-size:20px;line-height:1.1;margin:0 0 7px;font-weight:800}
      .sense-invoice-preview-sheet.paper-a5 .sip-title h1{font-size:15px}
      .sense-invoice-preview-sheet .sip-title .sip-docno{font-size:15px;font-weight:800}
      .sense-invoice-preview-sheet.paper-a5 .sip-title .sip-docno{font-size:12px}
      .sense-invoice-preview-sheet .sip-title .sip-date{margin-top:3px;color:#64748b;font-size:10px}
      .sense-invoice-preview-sheet.paper-a5 .sip-title .sip-date{font-size:8px}
      .sense-invoice-preview-sheet .sip-info-grid{display:grid;grid-template-columns:1.45fr 1fr 1fr;gap:9px;margin-bottom:14px}
      .sense-invoice-preview-sheet.paper-a5 .sip-info-grid{gap:6px;margin-bottom:9px}
      .sense-invoice-preview-sheet .sip-info-box{border:1px solid #dfe3e8;border-radius:7px;padding:9px 10px;min-height:46px;box-sizing:border-box}
      .sense-invoice-preview-sheet.paper-a5 .sip-info-box{padding:6px 7px;min-height:34px}
      .sense-invoice-preview-sheet .sip-label{font-size:8px;text-transform:uppercase;letter-spacing:.08em;color:#7b8794;margin-bottom:4px;font-weight:700}
      .sense-invoice-preview-sheet.paper-a5 .sip-label{font-size:7px}
      .sense-invoice-preview-sheet .sip-value{font-weight:700;font-size:11px;line-height:1.35}
      .sense-invoice-preview-sheet.paper-a5 .sip-value{font-size:9px}
      .sense-invoice-preview-sheet .sip-sub{font-size:9px;color:#64748b;margin-top:2px;line-height:1.35}
      .sense-invoice-preview-sheet.paper-a5 .sip-sub{font-size:7.5px}
      .sense-invoice-preview-sheet table{width:100%;border-collapse:collapse}
      .sense-invoice-preview-sheet .sip-items thead th{background:#f3f4f6;border-top:1px solid #dfe3e8;border-bottom:1px solid #dfe3e8;padding:8px 7px;font-size:8px;text-align:left;text-transform:uppercase;letter-spacing:.05em;color:#475569}
      .sense-invoice-preview-sheet.paper-a5 .sip-items thead th{padding:6px 5px;font-size:6.5px}
      .sense-invoice-preview-sheet .sip-items tbody td{border-bottom:1px solid #e7eaee;padding:8px 7px;vertical-align:top;font-size:10px}
      .sense-invoice-preview-sheet.paper-a5 .sip-items tbody td{padding:6px 5px;font-size:8px}
      .sense-invoice-preview-sheet .sip-item-meta{display:flex;align-items:baseline;gap:8px;flex-wrap:wrap;margin-top:3px}.sense-invoice-preview-sheet .sip-item-description{font-size:8px;line-height:1.35;color:#64748b;white-space:pre-line}.sense-invoice-preview-sheet .sip-item-warranty{font-size:8px;font-weight:700;color:#475569;white-space:nowrap}.sense-invoice-preview-sheet .sip-item-weight{margin-top:2px;font-size:8px;color:#64748b}.sense-invoice-preview-sheet.paper-a5 .sip-item-description,.sense-invoice-preview-sheet.paper-a5 .sip-item-warranty,.sense-invoice-preview-sheet.paper-a5 .sip-item-weight{font-size:6.8px}
      .sense-invoice-preview-sheet .num{text-align:right;white-space:nowrap}.sense-invoice-preview-sheet .sip-items thead th.num,.sense-invoice-preview-sheet .sip-items tbody td.num{text-align:right!important}
      .sense-invoice-preview-sheet .sip-bottom{display:grid;grid-template-columns:minmax(0,1fr) 74mm;gap:18px;margin-top:14px}
      .sense-invoice-preview-sheet.paper-a5 .sip-bottom{grid-template-columns:minmax(0,1fr) 54mm;gap:10px;margin-top:9px}
      .sense-invoice-preview-sheet .sip-notes{font-size:9px;line-height:1.45;color:#475569;white-space:pre-line}
      .sense-invoice-preview-sheet.paper-a5 .sip-notes{font-size:7.5px}
      .sense-invoice-preview-sheet .sip-summary{border-top:1px solid #111827}
      .sense-invoice-preview-sheet .sip-summary-row{display:flex;justify-content:space-between;gap:10px;padding:5px 0;border-bottom:1px solid #e7eaee;font-size:10px}
      .sense-invoice-preview-sheet.paper-a5 .sip-summary-row{padding:4px 0;font-size:8px}
      .sense-invoice-preview-sheet .sip-summary-row.total{font-size:13px;font-weight:800;border-bottom:2px solid #111827;padding:8px 0}
      .sense-invoice-preview-sheet.paper-a5 .sip-summary-row.total{font-size:10px;padding:6px 0}
      .sense-invoice-preview-sheet .sip-payment{margin-top:12px}
      .sense-invoice-preview-sheet .sip-payment-title{font-size:8px;font-weight:800;text-transform:uppercase;color:#64748b;letter-spacing:.06em;margin-bottom:4px}
      .sense-invoice-preview-sheet.paper-a5 .sip-payment-title{font-size:7px}
      .sense-invoice-preview-sheet .sip-payment-row{display:flex;justify-content:space-between;gap:10px;font-size:9px;padding:3px 0;color:#475569}
      .sense-invoice-preview-sheet.paper-a5 .sip-payment-row{font-size:7.5px}
      .sense-invoice-preview-sheet .sip-footer{display:grid;grid-template-columns:1fr 1fr;gap:36px;margin-top:34px}
      .sense-invoice-preview-sheet.paper-a5 .sip-footer{gap:20px;margin-top:22px}
      .sense-invoice-preview-sheet .sip-sign{padding-top:18px;border-top:1px solid #94a3b8;text-align:center;font-size:8px;color:#64748b}
      .sense-invoice-preview-sheet.paper-a5 .sip-sign{padding-top:12px;font-size:6.5px}
      .sense-invoice-preview-sheet .sip-thanks{text-align:center;margin-top:18px;font-size:8px;color:#94a3b8}
      .sense-invoice-preview-sheet.paper-a5 .sip-thanks{margin-top:10px;font-size:6.5px}
      @media(max-width:800px){.sense-invoice-preview-overlay{padding:10px}.sense-invoice-preview-direct{padding-bottom:126px}.sense-invoice-preview-toolbar{align-items:flex-start;flex-direction:column;padding:9px 12px}.sense-invoice-preview-toolbar-left,.sense-invoice-preview-toolbar-right{width:100%;justify-content:flex-end}.sense-invoice-preview-direct .sense-invoice-preview-frame{padding-bottom:136px}}
      @media print{.sense-invoice-preview-overlay{display:none!important}.sense-invoice-preview-direct{background:#fff!important}.sense-invoice-preview-toolbar{display:none!important}.sense-invoice-preview-frame{padding:0!important;min-height:0!important}.sense-invoice-preview-sheet{box-shadow:none!important;margin:0!important}}
    .bundle-invoice-child td{border-top:0;color:#475569}.bundle-invoice-child td:nth-child(2){padding-left:18px;font-size:.96em}.bundle-invoice-child strong{font-weight:600}.bundle-invoice-child .num{white-space:nowrap}</style>
    <div class="sense-invoice-preview-overlay<?= $direct ? ' sense-invoice-preview-direct open' : '' ?>" id="senseInvoicePreviewOverlay" aria-hidden="<?= $direct ? 'false' : 'true' ?>" data-direct="<?= $direct ? '1' : '0' ?>" data-default-paper="<?=e($paper)?>" data-doc-type="<?=e($docType)?>" data-document="<?=e((string)$tx['document_no'])?>">
      <div class="sense-invoice-preview-toolbar">
        <div class="sense-invoice-preview-toolbar-left"><strong style="font-size:14px">Invoice Print Preview</strong><span class="sense-invoice-default-label">Default: <?=e($paper)?></span><div class="sense-invoice-paper-toggle" role="group" aria-label="Paper size"><button type="button" class="sense-invoice-paper-btn <?=($paper==='A4'?'active':'')?>" data-paper="A4" onclick="senseInvoicePreviewSetSize('A4')">A4</button><button type="button" class="sense-invoice-paper-btn <?=($paper==='A5'?'active':'')?>" data-paper="A5" onclick="senseInvoicePreviewSetSize('A5')">A5</button></div></div>
        <?php if($direct): ?><div class="sense-invoice-preview-toolbar-right"><a class="btn" href="<?=e($previewCloseUrl)?>">Close Preview</a><?php if($docType==='Sale Invoice'): ?><a class="btn" href="<?=e(url('sale-new?edit='.(int)$tx['id']))?>">Edit</a><?php endif; ?><button type="button" class="btn primary" onclick="senseInvoicePreviewPrint()">Print</button></div><?php else: ?><div class="sense-invoice-preview-toolbar-right"><button type="button" class="btn" onclick="senseInvoicePreviewClose()">Close Preview</button><button type="button" class="btn primary" onclick="senseInvoicePreviewPrint()">Print</button></div><?php endif; ?>
      </div>
      <div class="sense-invoice-preview-frame"><section class="sense-invoice-preview-sheet <?=($paper==='A5'?'paper-a5':'paper-a4')?>" id="senseInvoicePreviewSheet">
        <div class="sip-head"><div class="sip-brand"><?php if($logo): ?><img class="sip-logo" src="<?=e($logo)?>" alt="Company logo"><?php endif; ?><div><div class="sip-company-name"><?=e($companyName)?></div><?php if($companyMeta!==''): ?><div class="sip-company-meta"><?=e($companyMeta)?></div><?php endif; ?></div></div><div class="sip-title"><h1><?=e($title)?></h1><div class="sip-docno"><?=e((string)$tx['document_no'])?></div><div class="sip-date"><?=e($date)?></div></div></div>
        <div class="sip-info-grid"><div class="sip-info-box"><div class="sip-label"><?=e($partyLabel)?></div><div class="sip-value"><?=e($partyName)?></div><?php if($partyPhone!==''): ?><div class="sip-sub"><?=e($partyPhone)?></div><?php endif; ?><?php if($partyAddress!==''): ?><div class="sip-sub"><?=e($partyAddress)?></div><?php endif; ?></div><div class="sip-info-box"><div class="sip-label">Invoice Date</div><div class="sip-value"><?=e($date)?></div></div><div class="sip-info-box"><div class="sip-label">Due Date</div><div class="sip-value"><?=e($dueDate)?></div><div class="sip-sub">Status: <?=e(((float)($tx['due']??0)>0)?'Due':'Paid')?></div></div></div>
        <div class="sip-items"><table><thead><tr><th style="width:6%">#</th><th>ITEM</th><th class="num">QTY</th><th class="num">PRICE/UNIT</th><th class="num">DISCOUNT</th><th class="num">AMOUNT</th></tr></thead><tbody><?php if($lines): foreach($lines as $i=>$r): $isBundleChild=(int)($r['bundle_parent_transaction_item_id']??0)>0; $unitWeightGrams=(float)($r['effective_weight_grams']??$r['item_weight_grams']??0); ?><tr class="<?= $isBundleChild?'bundle-invoice-child':'' ?>"><td><?=($i+1)?></td><td><strong><?=e(($isBundleChild?'└─ ':'').(string)$r['item_name'])?></strong><?php if($showProductWeight && $unitWeightGrams>0): ?><div class="sip-item-weight">Unit Weight (kg): <?=e($formatProductWeight($unitWeightGrams))?></div><?php endif; ?><?php if(!$isBundleChild && (trim((string)($r['item_description']??''))!=='' || trim((string)($r['item_warranty']??''))!=='')): ?><div class="sip-item-meta"><?php if(trim((string)($r['item_description']??''))!==''): ?><span class="sip-item-description"><?=nl2br(e((string)$r['item_description']))?></span><?php endif; ?><?php if(trim((string)($r['item_warranty']??''))!==''): ?><span class="sip-item-warranty">Warranty: <?=e((string)$r['item_warranty'])?></span><?php endif; ?></div><?php endif; ?></td><td class="num"><?=e(qty((float)$r['qty']).' '.((string)($r['unit_symbol']??'')))?></td><td class="num"><?=e($isBundleChild?'Free':money((float)$r['unit_price']))?></td><td class="num"><?=e($isBundleChild?'—':money((float)$r['discount']))?></td><td class="num"><?=e($isBundleChild?'Free':money((float)$r['amount']))?></td></tr><?php endforeach; else: ?><tr><td colspan="6" style="text-align:center;color:#94a3b8">No items.</td></tr><?php endif; ?></tbody></table></div>
        <div class="sip-bottom"><div><?php if(!empty($tx['notes'])): ?><div class="sip-label">Notes</div><div class="sip-notes"><?=nl2br(e((string)$tx['notes']))?></div><?php endif; ?><?php if($payments): ?><div class="sip-payment"><div class="sip-payment-title">Payments</div><?php foreach($payments as $pay): ?><div class="sip-payment-row"><span><?=e(ucwords(str_replace('_',' ',(string)($pay['method']??''))))?><?=!empty($pay['reference_no'])?' · '.e((string)$pay['reference_no']):''?></span><strong><?=e(money((float)$pay['amount']))?></strong></div><?php endforeach; ?></div><?php endif; ?></div>
          <div class="sip-summary"><?php if($showProductWeight && $totalProductWeightGrams>0): ?><div class="sip-summary-row"><span>Total Product Weight (kg)</span><strong><?=e($totalProductWeightLabel)?></strong></div><?php endif; ?><div class="sip-summary-row"><span>Subtotal</span><strong><?=e(money((float)$tx['subtotal']))?></strong></div><?php if((float)$tx['item_discount']>0): ?><div class="sip-summary-row"><span>Item Discount</span><strong><?=e(money((float)$tx['item_discount']))?></strong></div><?php endif; ?><?php if((float)$tx['invoice_discount']>0): ?><div class="sip-summary-row"><span>Invoice Discount</span><strong><?=e(money((float)$tx['invoice_discount']))?></strong></div><?php endif; ?><?php if((float)$tx['tax']>0): ?><div class="sip-summary-row"><span>Tax / VAT</span><strong><?=e(money((float)$tx['tax']))?></strong></div><?php endif; ?><?php if((float)$tx['direct_expense']>0): ?><div class="sip-summary-row"><span>Direct Expense</span><strong><?=e(money((float)$tx['direct_expense']))?></strong></div><?php endif; ?><div class="sip-summary-row total"><span>Total</span><strong><?=e(money((float)$tx['total']))?></strong></div><div class="sip-summary-row"><span>Paid</span><strong><?=e(money((float)$tx['paid']))?></strong></div><div class="sip-summary-row"><span>Due</span><strong><?=e(money((float)$tx['due']))?></strong></div></div></div>
        <div class="sip-footer"><div class="sip-sign">Customer Signature</div><div class="sip-sign">Authorized Signature</div></div><div class="sip-thanks">Thank you for your business.</div>
      </section></div>
    </div>
    <script>
    (function(){
      function sheet(){return document.getElementById('senseInvoicePreviewSheet');}
      function overlay(){return document.getElementById('senseInvoicePreviewOverlay');}
      var directPage=overlay() && overlay().dataset.direct==='1';
      window.senseInvoicePreviewSetSize=function(size){size=size==='A5'?'A5':'A4';var s=sheet(),o=overlay();if(!s||!o)return;s.classList.toggle('paper-a5',size==='A5');s.classList.toggle('paper-a4',size==='A4');o.dataset.currentPaper=size;document.querySelectorAll('#senseInvoicePreviewOverlay [data-paper]').forEach(function(btn){btn.classList.toggle('active',btn.dataset.paper===size);});};
      window.senseInvoicePreviewOpen=function(){var o=overlay();if(!o)return;senseInvoicePreviewSetSize(o.dataset.currentPaper||o.dataset.defaultPaper||'A4');o.classList.add('open');o.setAttribute('aria-hidden','false');document.body.style.overflow='hidden';};
      window.senseInvoicePreviewClose=function(){var o=overlay();if(!o)return;if(directPage){history.back();return;}o.classList.remove('open');o.setAttribute('aria-hidden','true');document.body.style.overflow='';};
      window.senseInvoicePreviewPrint=function(){var o=overlay(),s=sheet();if(!o||!s)return;var paper=(o.dataset.currentPaper||o.dataset.defaultPaper||'A4')==='A5'?'A5':'A4';var iframe=document.createElement('iframe');iframe.style.position='fixed';iframe.style.right='0';iframe.style.bottom='0';iframe.style.width='0';iframe.style.height='0';iframe.style.border='0';iframe.setAttribute('aria-hidden','true');document.body.appendChild(iframe);var doc=iframe.contentDocument||iframe.contentWindow.document;var links=Array.from(document.querySelectorAll('link[rel="stylesheet"]')).map(function(l){return l.outerHTML;}).join('');var styles=Array.from(document.querySelectorAll('style')).map(function(st){return st.textContent||'';}).join('\n');var extra='@page{size:'+paper+' portrait;margin:0}html,body{margin:0!important;padding:0!important;background:#fff!important}body{font-family:Arial,Helvetica,sans-serif}.sense-invoice-preview-sheet{display:block!important;position:relative!important;width:'+(paper==='A5'?'148mm':'210mm')+'!important;min-height:'+(paper==='A5'?'210mm':'297mm')+'!important;margin:0 auto!important;padding:'+(paper==='A5'?'9mm':'12mm')+'!important;box-shadow:none!important;background:#fff!important}.sense-invoice-preview-sheet.paper-a5{font-size:10px}.sense-invoice-preview-overlay{display:block!important;position:static!important;padding:0!important;background:#fff!important}.sense-invoice-preview-frame{overflow:visible!important;padding:0!important;min-height:0!important}.sense-invoice-preview-toolbar{display:none!important}';doc.open();doc.write('<!doctype html><html><head><meta charset="utf-8">'+links+'<style>'+styles+'\n'+extra+'</style></head><body><div class="sense-invoice-preview-overlay open"><div class="sense-invoice-preview-frame">'+s.outerHTML+'</div></div></body></html>');doc.close();setTimeout(function(){try{iframe.contentWindow.focus();iframe.contentWindow.print();}catch(e){}setTimeout(function(){iframe.remove();},1200);},180);};
      document.addEventListener('keydown',function(ev){if(ev.key==='Escape' && !directPage)senseInvoicePreviewClose();});
      <?php if($direct): ?>window.addEventListener('load',function(){senseInvoicePreviewSetSize(<?=json_encode($paper)?>);<?php if(isset($_GET['autoprint'])): ?>setTimeout(function(){senseInvoicePreviewPrint();},350);<?php endif; ?>});<?php elseif(isset($_GET['print_preview']) || isset($_GET['preview'])): ?>window.addEventListener('load',function(){setTimeout(function(){senseInvoicePreviewOpen();},80);});<?php endif; ?>
    })();
    </script>
    <?php
}

if($route==='sales' && isset($_GET['view'])){
    $tid=(int)$_GET['view'];$cid=(int)$u['company_id'];
    $pdo=db(); ensure_transaction_item_metadata_schema_report($pdo);
    $st=db()->prepare('SELECT t.*,p.name party_name,p.phone party_phone,p.address party_address FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.id=? AND t.company_id=? AND t.txn_type="sale" LIMIT 1');$st->execute([$tid,$cid]);$tx=$st->fetch();
    if(!$tx){http_response_code(404);page_start('Invoice Not Found');echo '<div class="panel"><h1>Invoice not found</h1></div>';page_end();exit;}
    $itSt=db()->prepare('SELECT ti.*,i.name item_name,i.item_type,COALESCE(NULLIF(ti.item_description,""),i.description) item_description,COALESCE(NULLIF(ti.item_warranty,""),i.warranty) item_warranty,u.symbol unit_symbol FROM transaction_items ti JOIN items i ON i.id=ti.item_id LEFT JOIN units u ON u.id=i.unit_id WHERE ti.transaction_id=? ORDER BY ti.id');$itSt->execute([$tid]);$lines=$itSt->fetchAll();
    $pay=db()->prepare('SELECT * FROM payment_lines WHERE transaction_id=? ORDER BY id');$pay->execute([$tid]);$payments=$pay->fetchAll();
    $printPaper=setting('print_paper_size','A4',(int)$u['company_id']);
    $printCompanySize=setting('print_company_name_size','medium',(int)$u['company_id']);
    $printInvoiceSize=setting('print_invoice_text_size','medium',(int)$u['company_id']);
    $companySt=db()->prepare('SELECT name,email,phone,address,logo_path FROM companies WHERE id=? LIMIT 1');$companySt->execute([$cid]);$companyMetaRow=$companySt->fetch()?:[];
    if(!in_array($printPaper,['A4','A5'],true))$printPaper='A4';
    if(!in_array($printCompanySize,['small','medium','large'],true))$printCompanySize='medium';
    if(!in_array($printInvoiceSize,['small','medium','large'],true))$printInvoiceSize='medium';
    page_start('Invoice Print Preview');
    ?><style>
      .sense-direct-page-title{max-width:1180px;margin:12px auto 0;padding:0 12px;color:#475569;font-size:12px}
      .sense-direct-page-title strong{color:#0f172a;font-size:13px}
      @media print{body{background:#fff!important}.topbar,.sidebar,.gear,.sense-direct-page-title{display:none!important}}
    </style>
    <div class="sense-direct-page-title"><strong>Invoice Print Preview</strong> · <?=e($tx['document_no'])?></div>
    <?php render_invoice_print_preview($tx,$lines,$payments,$u,$printPaper,$printCompanySize,$printInvoiceSize,'Sale Invoice','Customer',(string)($companyMetaRow['name']??($u['company_name']??'')),(string)($companyMetaRow['email']??''),(string)($companyMetaRow['phone']??''),(string)($companyMetaRow['address']??''),true); page_end();exit;
}

function transaction_list(string $type,string $title,string $addRoute,string $prefix): void {
    global $u;
    $cid=(int)$u['company_id'];
    $q=trim($_GET['q']??'');
    $from=$_GET['from']??date('Y-m-01');
    $to=$_GET['to']??date('Y-m-d');
    $valid=function($d){$x=DateTime::createFromFormat('Y-m-d',$d);return $x&&$x->format('Y-m-d')===$d;};
    if(!$valid($from))$from=date('Y-m-01');
    if(!$valid($to))$to=date('Y-m-d');
    if($from>$to){[$from,$to]=[$to,$from];}

    $params=[$cid,$type,$from,$to];
    $sql='SELECT t.*,p.name party_name,p.phone party_phone,(SELECT GROUP_CONCAT(DISTINCT pl.method ORDER BY pl.id SEPARATOR ",") FROM payment_lines pl WHERE pl.transaction_id=t.id) payment_methods FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.company_id=? AND t.txn_type=? AND t.deleted_at IS NULL AND DATE(t.txn_date) BETWEEN ? AND ?';
    if($q!==''){$sql.=' AND (t.document_no LIKE ? OR p.name LIKE ? OR p.phone LIKE ?)';$like='%'.$q.'%';array_push($params,$like,$like,$like);}
    $sql.=' ORDER BY t.txn_date DESC,t.id DESC';
    $st=db()->prepare($sql);$st->execute($params);$rows=$st->fetchAll();

    $sumSql='SELECT COALESCE(SUM(t.paid),0),COALESCE(SUM(t.due),0),COALESCE(SUM(t.total),0) FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.company_id=? AND t.txn_type=? AND t.deleted_at IS NULL AND DATE(t.txn_date) BETWEEN ? AND ?';
    $sumParams=[$cid,$type,$from,$to];
    if($q!==''){$sumSql.=' AND (t.document_no LIKE ? OR p.name LIKE ? OR p.phone LIKE ?)';array_push($sumParams,'%'.$q.'%','%'.$q.'%','%'.$q.'%');}
    $qsum=db()->prepare($sumSql);$qsum->execute($sumParams);[$paid,$due,$total]=$qsum->fetch(PDO::FETCH_NUM);
    $base=url($type==='sale'?'sales':'purchase');
    $addLabel=$type==='sale'?'Sale':'Purchase';

    page_start($title);
    ?>
    <?php if($type!=='sale'): ?>
    <div class="page-title"><div><h1><?=e($title)?></h1><p><?=e(date('d M Y',strtotime($from)))?> → <?=e(date('d M Y',strtotime($to)))?><?= $q!==''?' · Search: '.e($q):''?></p></div><a class="btn primary" href="<?=e(url($addRoute))?>">⊕ Add <?=e($addLabel)?></a></div>
    <?php endif; ?>
    <div class="panel">
      <form class="filterbar sales-filterbar" method="get">
        <div class="between"><input type="date" name="from" value="<?=e($from)?>"><span>To</span><input type="date" name="to" value="<?=e($to)?>"></div>
        <input class="input sales-filter-search" name="q" value="<?=e($q)?>" placeholder="Search invoice, party or phone">
        <button class="btn primary" type="submit">Apply</button><a class="btn" href="<?=e($base)?>">Reset</a><button class="btn" type="button" onclick="window.print()">▤ Print</button><?php if($type==='sale'): ?><a class="btn primary sales-add-btn" href="<?=e(url('sale-new'))?>">⊕ Add Sale</a><?php endif; ?>
      </form>
      <div class="summary-strip"><div class="summary-box paid"><div class="lbl">Paid</div><div class="val"><?=money((float)$paid)?></div></div><b>+</b><div class="summary-box unpaid"><div class="lbl">Unpaid</div><div class="val"><?=money((float)$due)?></div></div><b>=</b><div class="summary-box total"><div class="lbl">Total</div><div class="val"><?=money((float)$total)?></div></div></div>
      <div class="panel-head"><h2>TRANSACTIONS</h2><span class="subtle"><?=count($rows)?> result<?=count($rows)===1?'':'s'?></span></div>
      <div class="table-wrap"><table><thead><tr><th>DATE</th><th>INVOICE NO.</th><th>PARTY NAME</th><th>TRANSACTION</th><th>PAYMENT TYPE</th><th>AMOUNT</th><th>BALANCE DUE</th><th>ACTION</th></tr></thead><tbody>
      <?php foreach($rows as $r):
        $methods=array_filter(array_map('trim',explode(',',(string)($r['payment_methods']??''))));
        $paymentLabel=$methods?ucwords(str_replace('_',' ',implode(' + ',$methods))):($r['due']>0?($r['paid']>0?'Partial/Credit':'Credit'):'Paid');
      ?>
      <tr>
        <td><?=e(!empty($r['txn_date'])?date('d/m/Y',strtotime($r['txn_date'])):'—')?></td>
        <td><a class="doc-link" href="<?=e($base.'?view='.(int)$r['id'])?>"><strong><?=e($r['document_no'])?></strong></a></td>
        <td><?=e($r['party_name']??'Walk-in')?><div class="subtle"><?=e($r['party_phone']??'')?></div></td>
        <td><?=e(ucwords(str_replace('_',' ',$r['txn_type'])))?></td>
        <td><span class="status <?=$r['due']>0?'open':'paid'?>"><?=e($paymentLabel)?></span></td>
        <td><?=money((float)$r['total'])?></td><td><?=money((float)$r['due'])?></td>
        <td class="action"><div style="display:flex;align-items:center;gap:6px;justify-content:flex-end">
          <?php $viewEditUrl=$type==='sale'?url('sale-new?edit='.(int)$r['id']):$base.'?view='.(int)$r['id']; ?>
          <a class="btn small-btn" href="<?=e($viewEditUrl)?>">View / Edit</a>
          <?php if($type==='purchase' && (float)$r['due']>0):?><a class="btn primary small-btn" href="<?=e(url('payment-out?party='.(int)$r['party_id']))?>">PAYMENT OUT</a><?php endif; ?>
          <details class="row-actions"><summary class="dots" aria-label="Actions">⋮</summary>
            <div class="row-menu">
              <?php if($type==='purchase' && (float)$r['due']>0):?><a href="<?=e(url('payment-out?party='.(int)$r['party_id']))?>">Payment Out</a><?php endif; ?>
              <form method="post" onsubmit="return confirm('Delete this transaction? It will move to Recycle Bin.')"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="transaction_id" value="<?=$r['id']?>"><button type="submit">Delete</button></form>
              <form method="post"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="duplicate"><input type="hidden" name="transaction_id" value="<?=$r['id']?>"><button type="submit">Duplicate</button></form>
              <a href="<?=e($base.'?view='.(int)$r['id'].'&print=1')?>">Open PDF</a><a href="<?=e($base.'?view='.(int)$r['id'].'&print_preview=1')?>">Preview</a><a href="<?=e($base.'?view='.(int)$r['id'].'&print_preview=1')?>">Print</a>
            </div>
          </details>
        </div></td>
      </tr>
      <?php endforeach;if(!$rows):?><tr><td colspan="8" class="subtle">No transactions found for the selected period.</td></tr><?php endif;?></tbody></table></div>
    </div>
    <?php page_end();
}

if($route==='sales'){
    $u=require_login();
    $cid=(int)$u['company_id'];
    $pdo=db();

    // Edit links from the Sales list must open the existing Sales editor route.
    if($_SERVER['REQUEST_METHOD']!=='POST' && isset($_GET['edit'])){
        $editId=(int)$_GET['edit'];
        if($editId>0){ redirect('sale-new?edit='.$editId); }
    }

    if($_SERVER['REQUEST_METHOD']==='POST'){
        check_csrf();
        $action=$_POST['action']??'';
        $txId=(int)($_POST['transaction_id']??0);
        try{
            if($action==='delete'){
                if($txId<=0) throw new RuntimeException('Invalid sales invoice.');
                $st=$pdo->prepare('SELECT * FROM transactions WHERE id=? AND company_id=? AND txn_type="sale" AND deleted_at IS NULL LIMIT 1');
                $st->execute([$txId,$cid]); $tx=$st->fetch();
                if(!$tx) throw new RuntimeException('Sales invoice not found for deletion.');

                $pdo->beginTransaction();

                // Release serial numbers sold by this invoice. Keep transaction_item_serials
                // as an audit trail so Recycle Bin restore can claim them again safely.
                $releaseSerials=$pdo->prepare('UPDATE item_serials isx
                    JOIN transaction_item_serials tis
                      ON tis.serial_id=isx.id AND tis.company_id=isx.company_id
                    SET isx.status="available", isx.sale_transaction_id=NULL
                    WHERE tis.company_id=? AND tis.transaction_id=? AND tis.movement_type="sale"
                      AND isx.status="sold" AND isx.sale_transaction_id=?');
                $releaseSerials->execute([$cid,$txId,$txId]);

                // Soft delete the source transaction.
                $pdo->prepare('UPDATE transactions SET deleted_at=NOW() WHERE id=? AND company_id=?')->execute([$txId,$cid]);

                // Reverse stock movements linked to this transaction.
                $st=$pdo->prepare('SELECT * FROM stock_movements WHERE company_id=? AND transaction_id=?');
                $st->execute([$cid,$txId]); $moves=$st->fetchAll();
                foreach($moves as $mv){
                    $reverse=-1*(float)$mv['quantity'];
                    if(abs($reverse)>0.0000001){
                        $pdo->prepare('INSERT INTO stock_movements(company_id,item_id,transaction_id,movement_date,quantity,unit_price,movement_type,note) VALUES(?,?,?,?,?,?,?,?)')
                            ->execute([$cid,$mv['item_id'],null,date('Y-m-d'),$reverse,$mv['unit_price'],'reversal','Reversal of deleted sale SI#'.$txId]);
                    }
                }

                // Soft delete transaction lines if supported; otherwise leave them attached to the deleted transaction.
                try{
                    $pdo->prepare('UPDATE transaction_items SET deleted_at=NOW() WHERE transaction_id=?')->execute([$txId]);
                }catch(Throwable $ignore){}

                audit('delete','transaction',$txId,['type'=>'sale','document_no'=>$tx['document_no']??null,'reason'=>'Sales invoice moved to Recycle Bin']);
                $pdo->commit();
                flash('success','Sales invoice moved to Recycle Bin.');
                redirect('sales');
            }

            if($action==='duplicate'){
                if($txId<=0) throw new RuntimeException('Invalid sales invoice.');
                $st=$pdo->prepare('SELECT * FROM transactions WHERE id=? AND company_id=? AND txn_type="sale" AND deleted_at IS NULL LIMIT 1');
                $st->execute([$txId,$cid]); $tx=$st->fetch();
                if(!$tx) throw new RuntimeException('Sales invoice not found.');
                flash('success','Open the invoice to duplicate it.');
                redirect('sales?view='.$txId.'&duplicate=1');
            }
        }catch(Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            flash('error',$e->getMessage());
            redirect('sales');
        }
    }

transaction_list('sale','Sales Invoice','sale-new','SI-');exit;}
if($route==='purchase'){
    $u=require_login();
    $cid=(int)$u['company_id'];
    $pdo=db();

    if($_SERVER['REQUEST_METHOD']!=='POST' && isset($_GET['view'])){
        $tid=(int)$_GET['view'];
        $st=$pdo->prepare('SELECT t.*,p.name party_name,p.phone party_phone,p.address party_address FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.id=? AND t.company_id=? AND t.txn_type="purchase" LIMIT 1');
        $st->execute([$tid,$cid]); $tx=$st->fetch();
        if(!$tx){http_response_code(404);page_start('Purchase Bill Not Found');echo '<div class="panel"><h1>Purchase Bill not found</h1></div>';page_end();exit;}
        ensure_transaction_item_metadata_schema_report($pdo); $itSt=$pdo->prepare('SELECT ti.*,i.name item_name,i.item_type,COALESCE(NULLIF(ti.item_description,""),i.description) item_description,COALESCE(NULLIF(ti.item_warranty,""),i.warranty) item_warranty,CASE WHEN i.item_type="product" THEN COALESCE(ti.item_weight_grams,0) ELSE 0 END effective_weight_grams,u.symbol unit_symbol FROM transaction_items ti JOIN items i ON i.id=ti.item_id LEFT JOIN units u ON u.id=i.unit_id WHERE ti.transaction_id=? ORDER BY ti.id');$itSt->execute([$tid]);$lines=$itSt->fetchAll();
        $pay=$pdo->prepare('SELECT * FROM payment_lines WHERE transaction_id=? ORDER BY id');$pay->execute([$tid]);$payments=$pay->fetchAll();
        $printPaper=setting('print_paper_size','A4',$cid);$printCompanySize=setting('print_company_name_size','medium',$cid);$printInvoiceSize=setting('print_invoice_text_size','medium',$cid);
        $companySt=db()->prepare('SELECT name,email,phone,address,logo_path FROM companies WHERE id=? LIMIT 1');$companySt->execute([$cid]);$companyMetaRow=$companySt->fetch()?:[];
        if(!in_array($printPaper,['A4','A5'],true))$printPaper='A4'; if(!in_array($printCompanySize,['small','medium','large'],true))$printCompanySize='medium'; if(!in_array($printInvoiceSize,['small','medium','large'],true))$printInvoiceSize='medium';
        $printMargin=$printPaper==='A5'?'10mm':'12mm'; $invoiceFont=$printInvoiceSize==='small'?'10px':($printInvoiceSize==='large'?'14px':'12px'); $invoiceSubFont=$printInvoiceSize==='small'?'9px':($printInvoiceSize==='large'?'13px':'11px'); $companyFont=$printCompanySize==='small'?'18px':($printCompanySize==='large'?'30px':'24px');
        page_start('Purchase Bill');
        ?><style>@media print{@page{size:<?=e($printPaper)?>;margin:<?=e($printMargin)?>}.invoice-print{font-size:<?=e($invoiceFont)?>}.invoice-print .invoice-head h2{font-size:<?=e($companyFont)?>}.invoice-print .invoice-head p{font-size:<?=e($invoiceSubFont)?>}.print-company-header{display:block!important}.page-title{display:none!important}.btn,.gear,.topbar,.sidebar{display:none!important}}</style><script>document.title='Purchase Bill · '+<?=json_encode((string)($u['company_name']??''),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?>;</script>
        <div class="page-title"><div><h1>Purchase Bill <?=e($tx['document_no'])?></h1><p><?=e($tx['txn_date'])?></p></div><div><a class="btn" href="<?=e(url('purchase-new?edit='.(int)$tx['id']))?>">Edit</a><button class="btn primary" type="button" onclick="senseInvoicePreviewOpen()">Print Preview</button><a class="btn" href="<?=e(url('purchase-new'))?>">+ Add Purchase</a></div></div>
        <div class="panel invoice-print"><div class="invoice-head"><div><?php $logo=saas_company_logo_url($u['logo_path']??null); if($logo): ?><img src="<?=e($logo)?>" alt="Company logo" class="print-company-logo" style="max-height:56px;max-width:180px;object-fit:contain;margin-bottom:6px"><br><?php endif; ?><h2><?=e($u['company_name'] ?? '')?></h2><p>Purchase Bill</p></div><div><strong><?=e($tx['document_no'])?></strong><br><?=e(date('d/m/Y',strtotime($tx['txn_date'])))?></div></div>
        <div class="grid3"><div><div class="subtle">Supplier</div><strong><?=e($tx['party_name']??'—')?></strong><div class="subtle"><?=e($tx['party_phone']??'')?></div></div><div><div class="subtle">Total</div><strong><?=money((float)$tx['total'])?></strong></div><div><div class="subtle">Paid / Due</div><strong><?=money((float)$tx['paid'])?> / <?=money((float)$tx['due'])?></strong></div></div>
        <div class="table-wrap" style="margin-top:16px"><table><thead><tr><th>#</th><th>ITEM</th><th>QTY</th><th>PRICE/UNIT</th><th>DISCOUNT</th><th>AMOUNT</th></tr></thead><tbody><?php foreach($lines as $i=>$r): $isBundleChild=(int)($r['bundle_parent_transaction_item_id']??0)>0;?><tr><td><?=$i+1?></td><td><?=e(($isBundleChild?'└─ ':'').$r['item_name'])?></td><td><?=qty((float)$r['qty']).' '.e($r['unit_symbol']??'')?></td><td><?=$isBundleChild?'Free':money((float)$r['unit_price'])?></td><td><?=$isBundleChild?'—':money((float)$r['discount'])?></td><td><?=$isBundleChild?'Free':money((float)$r['amount'])?></td></tr><?php endforeach;?></tbody></table></div>
        <div class="invoice-totals"><div>Subtotal <b><?=money((float)$tx['subtotal'])?></b></div><?php if((float)$tx['item_discount']>0):?><div>Item Discount <b><?=money((float)$tx['item_discount'])?></b></div><?php endif;?><?php if((float)$tx['invoice_discount']>0):?><div>Invoice Discount <b><?=money((float)$tx['invoice_discount'])?></b></div><?php endif;?><?php if((float)$tx['tax']>0):?><div>Tax/VAT <b><?=money((float)$tx['tax'])?></b></div><?php endif;?><?php if((float)$tx['direct_expense']>0):?><div>Direct Expense <b><?=money((float)$tx['direct_expense'])?></b></div><?php endif;?><div class="total-line">Total <b><?=money((float)$tx['total'])?></b></div><div>Paid <b><?=money((float)$tx['paid'])?></b></div><div>Due <b><?=money((float)$tx['due'])?></b></div></div>
        <div style="margin-top:16px"><h3>Payments</h3><?php if($payments):?><div class="table-wrap"><table><thead><tr><th>METHOD</th><th>ACCOUNT</th><th>REFERENCE</th><th>AMOUNT</th></tr></thead><tbody><?php foreach($payments as $p):?><tr><td><?=e(ucwords(str_replace('_',' ',$p['method'])))?></td><td><?=e($p['account_name']??'')?></td><td><?=e($p['reference_no']??'')?></td><td><?=money((float)$p['amount'])?></td></tr><?php endforeach;?></tbody></table></div><?php else:?><p class="subtle">No payment recorded.</p><?php endif;?></div>
        <?php if(!empty($tx['notes'])):?><div style="margin-top:16px"><div class="subtle">Notes</div><div><?=nl2br(e($tx['notes']))?></div></div><?php endif;?></div><?php render_invoice_print_preview($tx,$lines,$payments,$u,$printPaper,$printCompanySize,$printInvoiceSize,'Purchase Bill','Supplier',(string)($companyMetaRow['name']??($u['company_name']??'')),(string)($companyMetaRow['email']??''),(string)($companyMetaRow['phone']??''),(string)($companyMetaRow['address']??'')); page_end();exit;
    }

    // Edit links from the Purchase list must open the existing Purchase editor route.
    if($_SERVER['REQUEST_METHOD']!=='POST' && isset($_GET['edit'])){
        $editId=(int)$_GET['edit'];
        if($editId>0){ redirect('purchase-new?edit='.$editId); }
    }

    if($_SERVER['REQUEST_METHOD']==='POST'){
        check_csrf();
        $action=$_POST['action']??'';
        $txId=(int)($_POST['transaction_id']??0);

        try{
            if($action==='delete'){
                if($txId<=0) throw new RuntimeException('Invalid purchase bill.');

                $st=$pdo->prepare('SELECT * FROM transactions WHERE id=? AND company_id=? AND txn_type="purchase" AND deleted_at IS NULL LIMIT 1');
                $st->execute([$txId,$cid]);
                $tx=$st->fetch();
                if(!$tx) throw new RuntimeException('Purchase bill not found for deletion.');

                $pdo->beginTransaction();

                // Move the purchase bill to Recycle Bin. Serial-tracked purchases cannot be deleted after a serial has been sold.
                $chk=$pdo->prepare('SELECT COUNT(*) FROM item_serials WHERE purchase_transaction_id=? AND company_id=? AND status="sold"');$chk->execute([$txId,$cid]);if((int)$chk->fetchColumn()>0)throw new RuntimeException('This purchase cannot be deleted because one or more serial numbers have already been sold.');
                $pdo->prepare('UPDATE item_serials SET status="void" WHERE purchase_transaction_id=? AND company_id=?')->execute([$txId,$cid]);
                $pdo->prepare('UPDATE transactions SET deleted_at=NOW() WHERE id=? AND company_id=?')->execute([$txId,$cid]);

                // Reverse every stock movement created by this purchase.
                $st=$pdo->prepare('SELECT * FROM stock_movements WHERE company_id=? AND transaction_id=?');
                $st->execute([$cid,$txId]);
                $moves=$st->fetchAll();

                foreach($moves as $mv){
                    $reverse=-1*(float)$mv['quantity'];
                    if(abs($reverse)>0.0000001){
                        $pdo->prepare('INSERT INTO stock_movements(company_id,item_id,transaction_id,movement_date,quantity,unit_price,movement_type,note) VALUES(?,?,?,?,?,?,?,?)')
                            ->execute([
                                $cid,
                                $mv['item_id'],
                                null,
                                date('Y-m-d'),
                                $reverse,
                                $mv['unit_price'],
                                'reversal',
                                'Reversal of deleted purchase '.$tx['document_no']
                            ]);
                    }
                }

                // Soft-delete line records when the column exists.
                try{
                    $pdo->prepare('UPDATE transaction_items SET deleted_at=NOW() WHERE transaction_id=?')->execute([$txId]);
                }catch(Throwable $ignore){}

                audit('delete','transaction',$txId,[
                    'type'=>'purchase',
                    'document_no'=>$tx['document_no']??null,
                    'reason'=>'Purchase Bill moved to Recycle Bin'
                ]);

                $pdo->commit();
                flash('success','Purchase Bill moved to Recycle Bin.');
                redirect('purchase');
            }

            if($action==='duplicate'){
                if($txId<=0) throw new RuntimeException('Invalid purchase bill.');

                $st=$pdo->prepare('SELECT * FROM transactions WHERE id=? AND company_id=? AND txn_type="purchase" AND deleted_at IS NULL LIMIT 1');
                $st->execute([$txId,$cid]);
                $tx=$st->fetch();
                if(!$tx) throw new RuntimeException('Purchase bill not found.');

                // Keep duplication inside the existing Purchase Bill flow.
                redirect('purchase?view='.$txId.'&duplicate=1');
            }
        }catch(Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            flash('error',$e->getMessage());
            redirect('purchase');
        }
    }

    transaction_list('purchase','Purchase Bills','purchase-new','PB-');
    exit;
}



function report_date_bounds(): array {
    $from=$_GET['from']??date('Y-m-01');
    $to=$_GET['to']??date('Y-m-d');
    $valid=function($d){$x=DateTime::createFromFormat('Y-m-d',$d);return $x&&$x->format('Y-m-d')===$d;};
    if(!$valid($from))$from=date('Y-m-01'); if(!$valid($to))$to=date('Y-m-d');
    if($from>$to){[$from,$to]=[$to,$from];}
    return [$from,$to];
}
function report_rows(string $report,int $cid,string $from,string $to,?int $partyId=null): array {
    $pdo=db();
    return match($report){
        'sales' => (function()use($pdo,$cid,$from,$to){$q=$pdo->prepare('SELECT t.txn_date date,t.document_no document,p.name party,t.total,t.paid,t.due,t.status FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.company_id=? AND t.txn_type="sale" AND t.deleted_at IS NULL AND DATE(t.txn_date) BETWEEN ? AND ? ORDER BY t.txn_date DESC,t.id DESC');$q->execute([$cid,$from,$to]);return $q->fetchAll();})(),
        'purchase' => (function()use($pdo,$cid,$from,$to){$q=$pdo->prepare('SELECT t.txn_date date,t.document_no document,p.name party,t.total,t.paid,t.due,t.status FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.company_id=? AND t.txn_type="purchase" AND t.deleted_at IS NULL AND DATE(t.txn_date) BETWEEN ? AND ? ORDER BY t.txn_date DESC,t.id DESC');$q->execute([$cid,$from,$to]);return $q->fetchAll();})(),
        'expenses' => (function()use($pdo,$cid,$from,$to){$q=$pdo->prepare('SELECT t.txn_date date,t.document_no document,ed.expense_type type,ed.category,t.total,t.paid,t.due FROM transactions t JOIN expense_details ed ON ed.transaction_id=t.id WHERE t.company_id=? AND t.txn_type="expense" AND t.deleted_at IS NULL AND DATE(t.txn_date) BETWEEN ? AND ? ORDER BY t.txn_date DESC,t.id DESC');$q->execute([$cid,$from,$to]);return $q->fetchAll();})(),
        'payment_in' => (function()use($pdo,$cid,$from,$to){$q=$pdo->prepare('SELECT t.txn_date date,t.document_no document,p.name party,t.total amount,t.status FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.company_id=? AND t.txn_type="payment_in" AND t.deleted_at IS NULL AND DATE(t.txn_date) BETWEEN ? AND ? ORDER BY t.txn_date DESC,t.id DESC');$q->execute([$cid,$from,$to]);return $q->fetchAll();})(),
        'payment_out' => (function()use($pdo,$cid,$from,$to){$q=$pdo->prepare('SELECT t.txn_date date,t.document_no document,p.name party,t.total amount,t.status FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.company_id=? AND t.txn_type="payment_out" AND t.deleted_at IS NULL AND DATE(t.txn_date) BETWEEN ? AND ? ORDER BY t.txn_date DESC,t.id DESC');$q->execute([$cid,$from,$to]);return $q->fetchAll();})(),
        'customer_outstanding' => (function()use($pdo,$cid){$q=$pdo->prepare('SELECT p.name party,p.phone,ROUND(p.opening_balance + COALESCE((SELECT SUM(CASE WHEN t.txn_type="sale" THEN t.due WHEN t.txn_type="payment_in" THEN -t.total WHEN t.txn_type="sale_return" THEN -t.total ELSE 0 END) FROM transactions t WHERE t.company_id=p.company_id AND t.party_id=p.id AND t.deleted_at IS NULL AND t.txn_date<=CURDATE()),0),2) outstanding FROM parties p WHERE p.company_id=? AND EXISTS(SELECT 1 FROM party_roles pr WHERE pr.party_id=p.id AND pr.role="customer") ORDER BY outstanding DESC,p.name');$q->execute([$cid]);return $q->fetchAll();})(),
        'supplier_outstanding' => (function()use($pdo,$cid){$q=$pdo->prepare('SELECT p.name party,p.phone,ROUND(p.opening_balance + COALESCE((SELECT SUM(CASE WHEN t.txn_type="purchase" THEN t.due WHEN t.txn_type="payment_out" THEN -t.total WHEN t.txn_type="purchase_return" THEN -t.total ELSE 0 END) FROM transactions t WHERE t.company_id=p.company_id AND t.party_id=p.id AND t.deleted_at IS NULL AND t.txn_date<=CURDATE()),0),2) outstanding FROM parties p WHERE p.company_id=? AND EXISTS(SELECT 1 FROM party_roles pr WHERE pr.party_id=p.id AND pr.role="supplier") ORDER BY outstanding DESC,p.name');$q->execute([$cid]);return $q->fetchAll();})(),
        'party_ledger' => (function()use($pdo,$cid,$from,$to,$partyId){if(!$partyId)return []; $q=$pdo->prepare('SELECT t.txn_date date,t.document_no document,t.txn_type type,t.total,t.paid,t.due FROM transactions t WHERE t.company_id=? AND t.party_id=? AND t.deleted_at IS NULL AND DATE(t.txn_date) BETWEEN ? AND ? ORDER BY t.txn_date,t.id');$q->execute([$cid,$partyId,$from,$to]);return $q->fetchAll();})(),
        'stock' => (function()use($pdo,$cid){$q=$pdo->prepare('SELECT i.name item,i.code,i.item_type,COALESCE((SELECT SUM(sm.quantity) FROM stock_movements sm WHERE sm.company_id=i.company_id AND sm.item_id=i.id
                     ),0) stock,i.purchase_price,ROUND(COALESCE((SELECT SUM(sm.quantity) FROM stock_movements sm WHERE sm.company_id=i.company_id AND sm.item_id=i.id
                     ),0)*i.purchase_price,2) stock_value,i.low_stock_limit FROM items i WHERE i.company_id=? AND i.active=1 ORDER BY i.name');$q->execute([$cid]);return $q->fetchAll();})(),
        'cash_book' => (function()use($pdo,$cid,$from,$to){$q=$pdo->prepare('SELECT entry_date date,account_name account,debit,credit,memo FROM ledger_entries WHERE company_id=? AND account_code IN("1000","1100") AND entry_date BETWEEN ? AND ? ORDER BY entry_date,id');$q->execute([$cid,$from,$to]);return $q->fetchAll();})(),
        'bank_book' => (function()use($pdo,$cid,$from,$to){$q=$pdo->prepare('SELECT entry_date date,account_name account,debit,credit,memo FROM ledger_entries WHERE company_id=? AND (account_code IN("1010","1110") OR account_name LIKE "Bank - %") AND entry_date BETWEEN ? AND ? ORDER BY entry_date,id');$q->execute([$cid,$from,$to]);return $q->fetchAll();})(),
        'cheque' => (function()use($pdo,$cid,$from,$to){$q=$pdo->prepare('SELECT t.txn_date date,t.document_no document,pl.reference_no cheque_no,pl.cheque_date,pl.amount,t.txn_type type,p.name party,pl.status FROM payment_lines pl JOIN transactions t ON t.id=pl.transaction_id LEFT JOIN parties p ON p.id=t.party_id WHERE t.company_id=? AND pl.method="cheque" AND t.deleted_at IS NULL AND DATE(t.txn_date) BETWEEN ? AND ? ORDER BY t.txn_date DESC,t.id DESC');$q->execute([$cid,$from,$to]);return $q->fetchAll();})(),
        'loan' => (function()use($pdo,$cid){$q=$pdo->prepare('SELECT name,lender,opening_balance,currency_code,active FROM loan_accounts WHERE company_id=? ORDER BY name');$q->execute([$cid]);return $q->fetchAll();})(),
        'day_book' => (function()use($pdo,$cid,$from,$to){$q=$pdo->prepare('SELECT t.txn_date date,t.document_no document,t.txn_type type,COALESCE(p.name,"") party,t.total,t.paid,t.due,t.status FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.company_id=? AND t.deleted_at IS NULL AND DATE(t.txn_date) BETWEEN ? AND ? ORDER BY t.txn_date,t.id');$q->execute([$cid,$from,$to]);return $q->fetchAll();})(),
        'general_ledger' => (function()use($pdo,$cid,$from,$to){$q=$pdo->prepare('SELECT entry_date date,account_code code,account_name account,debit,credit,memo,transaction_id FROM ledger_entries WHERE company_id=? AND entry_date BETWEEN ? AND ? ORDER BY entry_date,id');$q->execute([$cid,$from,$to]);return $q->fetchAll();})(),
        'trial_balance' => (function()use($pdo,$cid,$from,$to){$q=$pdo->prepare('SELECT account_code code,account_name account,ROUND(SUM(debit),2) debit,ROUND(SUM(credit),2) credit,ROUND(SUM(debit-credit),2) balance FROM ledger_entries WHERE company_id=? AND entry_date BETWEEN ? AND ? GROUP BY account_code,account_name ORDER BY account_code');$q->execute([$cid,$from,$to]);return $q->fetchAll();})(),
        'profit_loss' => (function()use($pdo,$cid,$from,$to){$q=$pdo->prepare('SELECT account_code code,account_name account,ROUND(SUM(debit),2) debit,ROUND(SUM(credit),2) credit FROM ledger_entries WHERE company_id=? AND entry_date BETWEEN ? AND ? GROUP BY account_code,account_name ORDER BY account_code');$q->execute([$cid,$from,$to]);$rows=$q->fetchAll();$out=[];foreach($rows as $r){if((string)$r['code'][0]<'4')continue;if(in_array($r['code'],['4000','4200','4300','5100','5200'],true) || (strpos(strtolower($r['account']),'expense')!==false) || strpos(strtolower($r['account']),'rent')!==false || strpos(strtolower($r['account']),'salary')!==false || strpos(strtolower($r['account']),'utilities')!==false || strpos(strtolower($r['account']),'transport')!==false || strpos(strtolower($r['account']),'marketing')!==false)$out[]=$r;}return $out;})(),
        'balance_sheet' => (function()use($pdo,$cid,$from,$to){$q=$pdo->prepare('SELECT account_code code,account_name account,ROUND(SUM(debit-credit),2) balance FROM ledger_entries WHERE company_id=? AND entry_date<=? GROUP BY account_code,account_name ORDER BY account_code');$q->execute([$cid,$to]);$rows=$q->fetchAll();$out=[];foreach($rows as $r){$code=(string)$r['code'];if(str_starts_with($code,'1')||str_starts_with($code,'2')||str_starts_with($code,'3'))$out[]=$r;}return $out;})(),
        'accounting_health' => (function()use($pdo,$cid,$from,$to){$q=$pdo->prepare('SELECT t.id,t.txn_date date,t.document_no document,t.txn_type type,ROUND(COALESCE(SUM(le.debit),0),2) debit,ROUND(COALESCE(SUM(le.credit),0),2) credit,ROUND(COALESCE(SUM(le.debit),0)-COALESCE(SUM(le.credit),0),2) difference FROM transactions t LEFT JOIN ledger_entries le ON le.transaction_id=t.id WHERE t.company_id=? AND t.deleted_at IS NULL AND DATE(t.txn_date) BETWEEN ? AND ? GROUP BY t.id,t.txn_date,t.document_no,t.txn_type HAVING ABS(difference)>0.01 ORDER BY t.txn_date DESC,t.id DESC');$q->execute([$cid,$from,$to]);return $q->fetchAll();})(),
        default => []
    };
}
function report_title(string $report): string { return ['sales'=>'Sales Report','purchase'=>'Purchase Report','expenses'=>'Expense Report','payment_in'=>'Payment In Report','payment_out'=>'Payment Out Report','customer_outstanding'=>'Customer Outstanding','supplier_outstanding'=>'Supplier Outstanding','party_ledger'=>'Party Ledger','stock'=>'Stock Report','cash_book'=>'Cash Book','bank_book'=>'Bank Book','cheque'=>'Cheque Report','loan'=>'Loan Report','day_book'=>'Day Book','general_ledger'=>'General Ledger','trial_balance'=>'Trial Balance','profit_loss'=>'Profit & Loss','balance_sheet'=>'Balance Sheet','accounting_health'=>'Accounting Health'][$report]??'Report'; }

if($route==='reports'){
    $u=require_login();$cid=(int)$u['company_id'];[$from,$to]=report_date_bounds();
    $allowed=['sales','purchase','expenses','payment_in','payment_out','customer_outstanding','supplier_outstanding','party_ledger','stock','cash_book','bank_book','cheque','loan','day_book','general_ledger','trial_balance','profit_loss','balance_sheet','accounting_health'];
    $report=$_GET['report']??'sales';if(!in_array($report,$allowed,true))$report='sales';
    $partyId=isset($_GET['party_id'])?(int)$_GET['party_id']:null;
    $rows=report_rows($report,$cid,$from,$to,$partyId);
    $columns=$rows?array_keys($rows[0]):[];
    if(!$columns){
        $columns=match($report){'party_ledger'=>['date','document','type','total','paid','due'],'stock'=>['item','code','item_type','stock','purchase_price','stock_value','low_stock_limit'],'cash_book'=>['date','account','debit','credit','memo'],'bank_book'=>['date','account','debit','credit','memo'],'cheque'=>['date','document','cheque_no','cheque_date','amount','type','party','status'],'loan'=>['name','lender','opening_balance','currency_code','active'],'trial_balance'=>['code','account','debit','credit','balance'],'profit_loss'=>['code','account','debit','credit'],'balance_sheet'=>['code','account','balance'],'accounting_health'=>['date','document','type','debit','credit','difference'],default=>['date','document','party','total','paid','due']};
    }
    if(($_GET['export']??'')==='csv'){
        header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="'.preg_replace('/[^A-Za-z0-9_-]+/','-',strtolower($report)).'-'.date('Ymd-His').'.csv"');
        $out=fopen('php://output','w');fputcsv($out,$columns);foreach($rows as $r){$line=[];foreach($columns as $c)$line[]=$r[$c]??'';fputcsv($out,$line);}fclose($out);exit;
    }
    $parties=[];$q=db()->prepare('SELECT p.id,p.name,p.party_type FROM parties p WHERE p.company_id=? ORDER BY p.name');$q->execute([$cid]);$parties=$q->fetchAll();
    $sumTotal=0;$sumPaid=0;$sumDue=0;$sumDebit=0;$sumCredit=0;foreach($rows as $r){$sumTotal+=(float)($r['total']??$r['amount']??0);$sumPaid+=(float)($r['paid']??0);$sumDue+=(float)($r['due']??0);$sumDebit+=(float)($r['debit']??0);$sumCredit+=(float)($r['credit']??0);}
    page_start('Reports');
    ?><div class="page-title"><div><h1>Reports</h1><p><?=e(report_title($report))?> · <?=e($from)?> to <?=e($to)?></p></div><div class="top-actions"><a class="btn" href="<?=e(url('reports?report='.urlencode($report).'&from='.$from.'&to='.$to.'&party_id='.(int)($partyId??0).'&export=csv'))?>">Export CSV</a><button class="btn primary" onclick="window.print()">Print</button></div></div>
    <div class="panel report-filters"><form method="get" class="filterbar"><input type="hidden" name="report" value="<?=e($report)?>"><label>Report</label><select name="report" onchange="this.form.submit()"><?php foreach($allowed as $r):?><option value="<?=e($r)?>" <?=$r===$report?'selected':''?>><?=e(report_title($r))?></option><?php endforeach;?></select><label>From</label><input type="date" name="from" value="<?=e($from)?>"><label>To</label><input type="date" name="to" value="<?=e($to)?>"><?php if($report==='party_ledger'):?><label>Party</label><select name="party_id"><option value="">Select party</option><?php foreach($parties as $p):?><option value="<?=$p['id']?>" <?=$partyId===(int)$p['id']?'selected':''?>><?=e($p['name'])?> · <?=e(ucfirst($p['party_type']))?></option><?php endforeach;?></select><?php endif;?><button class="btn primary">Apply</button></form></div>
    <div class="cards-top" style="margin-top:14px"><div class="metric-card"><div class="label">Rows</div><div class="value"><?=count($rows)?></div></div><div class="metric-card"><div class="label">Summary</div><div class="value" style="font-size:18px"><?php if($report==='accounting_health'):?><?php if(!$rows):?><span class="health-ok">✓ All selected transactions are balanced</span><?php else:?><span class="health-bad">⚠ <?=count($rows)?> unbalanced transaction(s)</span><?php endif;?><?php elseif(in_array($report,['general_ledger','trial_balance','cash_book','bank_book'],true)):?>Dr <?=money($sumDebit)?> · Cr <?=money($sumCredit)?><?php elseif($report==='stock'):?>Stock <?=qty((float)$sumTotal)?><?php else:?>Total <?=money($sumTotal)?><?php endif;?></div></div></div>
    <div class="panel report-panel" style="margin-top:14px"><div class="panel-head"><h2><?=e(strtoupper(report_title($report)))?></h2><span class="subtle"><?=e($from)?> → <?=e($to)?></span></div><div class="table-wrap"><table><thead><tr><?php foreach($columns as $c):?><th><?=e(strtoupper(str_replace('_',' ',$c)))?></th><?php endforeach;?></tr></thead><tbody><?php if($rows):foreach($rows as $r):?><tr><?php foreach($columns as $c):$v=$r[$c]??'';if(is_numeric($v)&&in_array($c,['total','paid','due','amount','debit','credit','balance','purchase_price','stock_value','opening_balance'],true))$v=money((float)$v);?><td><?=e((string)$v)?></td><?php endforeach;?></tr><?php endforeach;else:?><tr><td colspan="<?=count($columns)?>" class="subtle">No data found for the selected report/filter.</td></tr><?php endif;?></tbody></table></div></div><?php page_end();exit;
}

function placeholder_page(string $title,string $desc): void { page_start($title);?><div class="page-title"><div><h1><?=e($title)?></h1><p><?=e($desc)?></p></div></div><div class="panel"><div style="padding:30px;text-align:center"><h2><?=e($title)?></h2><p class="subtle">This module is scaffolded in v2. The next development pass will add its full workflow and reports.</p></div></div><?php page_end(); }

if($route==='payment-out'){
    $cid=(int)$u['company_id']; $pdo=db();
    if($_SERVER['REQUEST_METHOD']==='POST'){
        check_csrf();
        try{
            $action=(string)($_POST['payment_action']??'');
            $txId=(int)($_POST['transaction_id']??0);
            if($action==='delete'){
                if($txId<=0) throw new RuntimeException('Invalid Payment-Out transaction.');
                $st=$pdo->prepare('SELECT * FROM transactions WHERE id=? AND company_id=? AND txn_type="payment_out" AND deleted_at IS NULL LIMIT 1');
                $st->execute([$txId,$cid]);$tx=$st->fetch();
                if(!$tx) throw new RuntimeException('Payment-Out transaction not found.');
                $pdo->beginTransaction();
                $pdo->prepare('UPDATE transactions SET deleted_at=NOW() WHERE id=? AND company_id=?')->execute([$txId,$cid]);
                audit('delete','transaction',$txId,['type'=>'payment_out','document_no'=>$tx['document_no']??null,'reason'=>'Payment-Out moved to Recycle Bin']);
                $pdo->commit();
                flash('success','Payment-Out moved to Recycle Bin.');
                redirect('payment-out');
            }
            if($action==='duplicate'){
                if($txId<=0) throw new RuntimeException('Invalid Payment-Out transaction.');
                $st=$pdo->prepare('SELECT * FROM transactions WHERE id=? AND company_id=? AND txn_type="payment_out" AND deleted_at IS NULL LIMIT 1');
                $st->execute([$txId,$cid]);$tx=$st->fetch();
                if(!$tx) throw new RuntimeException('Payment-Out transaction not found.');
                $pdo->beginTransaction();
                $doc=next_document_in_transaction($pdo,$cid,'payment_out','PO-');
                $date=transaction_datetime(null);
                $pdo->prepare('INSERT INTO transactions(company_id,party_id,txn_type,document_no,txn_date,due_date,subtotal,total,paid,due,currency_code,status,notes,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$cid,$tx['party_id'],'payment_out',$doc,$date,null,(float)$tx['subtotal'],(float)$tx['total'],(float)$tx['paid'],(float)$tx['due'],$tx['currency_code']??$u['currency_code'],'final','Duplicate of '.$tx['document_no'].((string)($tx['notes']??'')!==''?' · '.(string)$tx['notes']:''),$u['id']]);
                $newId=(int)$pdo->lastInsertId();
                $ps=$pdo->prepare('SELECT method,account_name,reference_no,cheque_date,amount,status FROM payment_lines WHERE transaction_id=? ORDER BY id');
                $ps->execute([$txId]);$oldPayments=$ps->fetchAll();
                $pl=$pdo->prepare('INSERT INTO payment_lines(transaction_id,method,account_name,reference_no,cheque_date,amount,status) VALUES(?,?,?,?,?,?,?)');
                foreach($oldPayments as $p){$pl->execute([$newId,$p['method'],$p['account_name'],$p['reference_no'],$p['cheque_date'],$p['amount'],$p['status']]);}
                $ls=$pdo->prepare('SELECT account_code,account_name,debit,credit,memo FROM ledger_entries WHERE transaction_id=? ORDER BY id');
                $ls->execute([$txId]);$oldLedger=$ls->fetchAll();
                $le=$pdo->prepare('INSERT INTO ledger_entries(company_id,transaction_id,entry_date,account_code,account_name,debit,credit,memo) VALUES(?,?,?,?,?,?,?,?)');
                foreach($oldLedger as $l){$le->execute([$cid,$newId,$date,$l['account_code'],$l['account_name'],$l['debit'],$l['credit'],$l['memo']]);}
                audit('duplicate','transaction',$newId,['type'=>'payment_out','source_transaction_id'=>$txId,'document_no'=>$doc]);
                $pdo->commit();
                flash('success','Payment-Out duplicated as '.$doc.'.');
                redirect('payment-out?view='.$newId);
            }
            $editId=$txId;
            $existingTx=null;
            if($editId>0){
                $editSt=$pdo->prepare('SELECT * FROM transactions WHERE id=? AND company_id=? AND txn_type="payment_out" AND deleted_at IS NULL LIMIT 1');
                $editSt->execute([$editId,$cid]);$existingTx=$editSt->fetch(PDO::FETCH_ASSOC);
                if(!$existingTx)throw new RuntimeException('Payment-Out transaction not found or it has been moved to Recycle Bin.');
            }
            $party=(int)($_POST['party_id']??0);
            if($party<=0)throw new RuntimeException('Party is required.');
            $st=db()->prepare("SELECT p.id,p.name,COALESCE((SELECT GROUP_CONCAT(pr.role ORDER BY pr.role SEPARATOR ',') FROM party_roles pr WHERE pr.party_id=p.id),'') role_list FROM parties p WHERE p.id=? AND p.company_id=? AND p.deleted_at IS NULL LIMIT 1");
            $st->execute([$party,$cid]);$pr=$st->fetch();
            if(!$pr)throw new RuntimeException('Invalid party.');
            $partyRoles=$pr['role_list']!==''?array_map('trim',explode(',',$pr['role_list'])):[];
            $allowedRoles=['supplier','lender','investor','borrower','employee','customer','other'];
            if(!array_intersect($partyRoles,$allowedRoles))throw new RuntimeException('This party is not enabled for Payment Out.');
            $paymentPurpose=(string)($_POST['payment_purpose']??'');
            $purposeMap=[
                'supplier_payment'=>['supplier','Supplier Payment','2100','Accounts Payable'],
                'loan_repayment'=>['lender','Loan Repayment','2200','Loan Payable'],
                'investor_payout'=>['investor','Investor Payout','3100','Investor Capital'],
                'loan_disbursement'=>['borrower','Loan Disbursement','1300','Loan Receivable'],
                'customer_refund'=>['customer','Customer Refund','1200','Accounts Receivable'],
                'employee_payment'=>['employee','Employee Payment','5000','Employee / Staff Expense'],
                'other_payment'=>['other','Other Payment','5000','General Expense'],
            ];
            if(!isset($purposeMap[$paymentPurpose]))throw new RuntimeException('Select a valid payment purpose.');
            [$purposeRole,$purposeLabel,$counterCode,$counterName]=$purposeMap[$paymentPurpose];
            if(!in_array($purposeRole,$partyRoles,true))throw new RuntimeException('The selected payment purpose does not match this party role.');
            $methods=$_POST['pay_method']??[];$amounts=$_POST['pay_amount']??[];$accounts=$_POST['pay_account']??[];$refs=$_POST['pay_ref']??($_POST['pay_reference']??[]);$cheqDates=$_POST['pay_cheque_date']??[];
            $rows=[];$paidOut=0;
            foreach($methods as $i=>$rawMethod){$a=max(0,(float)($amounts[$i]??0));if($a<=0)continue;[$m,$acct]=normalize_payment_method($pdo,$cid,(string)$rawMethod,trim($accounts[$i]??''));$ref=trim($refs[$i]??'');$cd=$cheqDates[$i]??null;if($m==='cheque'&&$ref==='')throw new RuntimeException('Cheque number is required.');$rows[]=[$m,$acct?:null,$ref?:null,$cd?:null,$a];$paidOut+=$a;}
            if($paidOut<=0)throw new RuntimeException('Enter paid amount.');
            $outstanding=0.0;
            if($purposeRole==='supplier'){
                $outstandingSql='SELECT COALESCE(SUM(CASE WHEN txn_type="purchase" THEN due WHEN txn_type="payment_out" THEN -total ELSE 0 END),0) FROM transactions WHERE company_id=? AND party_id=? AND deleted_at IS NULL';
                $outstandingArgs=[$cid,$party];
                if($editId>0){$outstandingSql.=' AND id<>?';$outstandingArgs[]=$editId;}
                $st=db()->prepare($outstandingSql);$st->execute($outstandingArgs);$outstanding=max(0,(float)$st->fetchColumn());
                if($paidOut>$outstanding+0.01)throw new RuntimeException('Paid amount cannot be greater than the supplier outstanding due ('.money($outstanding).').');
            }
            $date=transaction_datetime($_POST['txn_date']??null);$doc=trim((string)($_POST['document_no']??''));$pdo->beginTransaction();
            if($editId>0){
                if($doc==='')$doc=(string)$existingTx['document_no'];
                $tid=$editId;
                $pdo->prepare('UPDATE transactions SET party_id=?,document_no=?,txn_date=?,due_date=NULL,subtotal=?,total=?,paid=?,due=0,status="final",notes=? WHERE id=? AND company_id=? AND txn_type="payment_out" AND deleted_at IS NULL')
                    ->execute([$party,$doc,$date,$paidOut,$paidOut,$paidOut,trim((string)($_POST['notes']??'')),$tid,$cid]);
                $pdo->prepare('DELETE FROM payment_lines WHERE transaction_id=?')->execute([$tid]);
                $pdo->prepare('DELETE FROM ledger_entries WHERE transaction_id=? AND company_id=?')->execute([$tid,$cid]);
            }else{
                if($doc==='')$doc=next_document_in_transaction($pdo,$cid,'payment_out','PO-');
                $pdo->prepare('INSERT INTO transactions(company_id,party_id,txn_type,document_no,txn_date,due_date,subtotal,total,paid,due,currency_code,status,notes,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$cid,$party,'payment_out',$doc,$date,null,$paidOut,$paidOut,$paidOut,0,$u['currency_code'],'final',trim((string)($_POST['notes']??'')),$u['id']]);
                $tid=(int)$pdo->lastInsertId();
            }
            $pl=$pdo->prepare('INSERT INTO payment_lines(transaction_id,method,account_name,reference_no,cheque_date,amount,status) VALUES(?,?,?,?,?,?,?)');
            $ledger=[];
            foreach($rows as [$m,$acct,$ref,$cd,$a]){
                $pl->execute([$tid,$m,$acct,$ref,$cd,$a,'completed']);
                [$code,$name]=payment_account_code($m,$acct);
                $ledger[]=[$code,$name,0,$a,$doc];
            }
            $ledger[]=[$counterCode,$counterName,$paidOut,0,$doc];
            post_ledger($pdo,$cid,$tid,$date,$ledger);
            audit($editId>0?'update':'create','transaction',$tid,['type'=>'payment_out','document'=>$doc,'total'=>$paidOut,'party_id'=>$party,'payment_purpose'=>$paymentPurpose,'edited'=>$editId>0]);
            $pdo->commit();
            flash('success',$editId>0?'Payment-Out '.$doc.' updated successfully.':'Payment-Out '.$doc.' saved successfully.');
            redirect('payment-out?view='.$tid);
        }catch(Throwable $e){if($pdo&&$pdo->inTransaction())$pdo->rollBack();flash('error',$e->getMessage());redirect('payment-out');}
    }
    $partyRows=db()->prepare('SELECT p.id,p.name,p.phone,COALESCE((SELECT GROUP_CONCAT(pr.role ORDER BY pr.role SEPARATOR ",") FROM party_roles pr WHERE pr.party_id=p.id),"") role_list,COALESCE((SELECT SUM(CASE WHEN t.txn_type="purchase" THEN t.due WHEN t.txn_type="payment_out" THEN -t.total ELSE 0 END) FROM transactions t WHERE t.company_id=? AND t.party_id=p.id AND t.deleted_at IS NULL),0) outstanding FROM parties p WHERE p.company_id=? AND p.deleted_at IS NULL AND EXISTS(SELECT 1 FROM party_roles pr WHERE pr.party_id=p.id AND pr.role IN ("supplier","lender","investor","borrower","employee","customer","other")) ORDER BY p.name');
    $partyRows->execute([$cid,$cid]);$parties=$partyRows->fetchAll();
    $banks=db()->prepare('SELECT id,name,bank_name,account_number FROM bank_accounts WHERE company_id=? AND active=1 ORDER BY name');$banks->execute([$cid]);$bankRows=$banks->fetchAll();
    $editTx=null;$editPayments=[];$editPurpose='';$editPartyName='';$editPartyPhone='';
    if(isset($_GET['edit'])){
        $editId=(int)$_GET['edit'];
        $editSt=$pdo->prepare('SELECT t.*,p.name party_name,p.phone party_phone FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.id=? AND t.company_id=? AND t.txn_type="payment_out" AND t.deleted_at IS NULL LIMIT 1');
        $editSt->execute([$editId,$cid]);$editTx=$editSt->fetch(PDO::FETCH_ASSOC);
        if(!$editTx){flash('error','Payment-Out transaction not found or it has been moved to Recycle Bin.');redirect('payment-out');}
        $editPaySt=$pdo->prepare('SELECT * FROM payment_lines WHERE transaction_id=? ORDER BY id');$editPaySt->execute([$editId]);$editPayments=$editPaySt->fetchAll(PDO::FETCH_ASSOC);
        $purposeSt=$pdo->prepare('SELECT account_code,account_name FROM ledger_entries WHERE transaction_id=? AND company_id=? AND debit>0 AND account_code NOT IN ("1000","1010","1020") ORDER BY id DESC LIMIT 1');
        $purposeSt->execute([$editId,$cid]);$purposeRow=$purposeSt->fetch(PDO::FETCH_ASSOC)?:[];
        $editPurpose=match((string)($purposeRow['account_code']??'')){
            '2100'=>'supplier_payment','2200'=>'loan_repayment','3100'=>'investor_payout',
            '1300'=>'loan_disbursement','1200'=>'customer_refund',
            '5000'=>(stripos((string)($purposeRow['account_name']??''),'employee')!==false?'employee_payment':'other_payment'),
            default=>''
        };
    }
    $paymentBalanceDefaults=payment_method_current_balances_v252($cid,$bankRows,(int)($editTx['id']??0));
    $editPartyBalance=$editTx?party_current_balance_v253($cid,(int)$editTx['party_id'],(int)$editTx['id']):0.0;
    $showNewPayment=isset($_GET['new']) || (bool)$editTx;
    page_start('Payment Out');
    if(isset($_GET['view'])){
        $tid=(int)$_GET['view'];$st=db()->prepare('SELECT t.*,p.name party_name,p.phone party_phone,p.address party_address FROM transactions t LEFT JOIN parties p ON p.id=t.party_id AND p.company_id=t.company_id WHERE t.id=? AND t.company_id=? AND t.txn_type="payment_out" LIMIT 1');$st->execute([$tid,$cid]);$tx=$st->fetch();
        if($tx){$ps=db()->prepare('SELECT * FROM payment_lines WHERE transaction_id=? ORDER BY id');$ps->execute([$tid]);$payments=$ps->fetchAll();
        ?><?php render_payment_document_v251($tx,$payments,$u,"out",isset($_GET['print'])); ?><?php page_end();exit;}
    }
    $st=db()->prepare('SELECT t.*,p.name party_name FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.company_id=? AND t.txn_type="payment_out" AND t.deleted_at IS NULL ORDER BY t.id DESC LIMIT 50');$st->execute([$cid]);$rows=$st->fetchAll();
    ?>
    <?php if($showNewPayment): ?>
    <div class="panel payment-out-entry-panel" id="newPayment"><form method="post"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><?php if($editTx): ?><input type="hidden" name="transaction_id" value="<?=(int)$editTx['id']?>"><?php endif; ?><div class="entry-top"><div><?php party_search_field('Party','payment_out',(int)($editTx['party_id']??0),(string)($editTx['party_name']??''),(string)($editTx['party_phone']??'')); ?>
    <div class="form-group"><label>Payment Purpose*</label><select name="payment_purpose" id="paymentPurpose" required>
      <option value="">Select purpose</option>
      <option value="supplier_payment" <?=$editPurpose==='supplier_payment'?'selected':''?>>Supplier Payment</option>
      <option value="loan_repayment" <?=$editPurpose==='loan_repayment'?'selected':''?>>Loan Repayment</option>
      <option value="investor_payout" <?=$editPurpose==='investor_payout'?'selected':''?>>Investor Payout</option>
      <option value="loan_disbursement" <?=$editPurpose==='loan_disbursement'?'selected':''?>>Loan Disbursement</option>
      <option value="customer_refund" <?=$editPurpose==='customer_refund'?'selected':''?>>Customer Refund</option>
      <option value="employee_payment" <?=$editPurpose==='employee_payment'?'selected':''?>>Employee Payment</option>
      <option value="other_payment" <?=$editPurpose==='other_payment'?'selected':''?>>Other Payment</option>
    </select></div>
    <div class="subtle" id="partyDue" style="margin-top:6px">Select a party to see available payment purpose and due information.</div></div><div><div class="form-group"><label>Payment Number</label><input name="document_no" value="<?=e((string)($editTx['document_no']??''))?>" placeholder="Auto: PO-01"></div><div class="form-group"><label>Date*</label><input type="date" name="txn_date" value="<?=e($editTx?date('Y-m-d',strtotime((string)$editTx['txn_date'])):date('Y-m-d'))?>" required></div></div><div class="entry-right"><div class="right-card"><div class="title">CURRENT DUE</div><div class="value" id="currentDue">৳0.00</div></div></div></div>
    <div class="payment-box"><div class="panel-head"><h2>Payment Methods</h2><span class="subtle">Split one payment across multiple methods</span></div><div id="paymentRows"><?php $renderOutPaymentRows=$editPayments?:[null]; foreach($renderOutPaymentRows as $payRow): $payMethod=(string)($payRow['method']??'cash'); ?>
      <div class="payment-line"><select name="pay_method[]" onchange="togglePaymentFields(this)"><?=payment_select_options($bankRows,$payMethod,(string)($payRow['account_name']??''))?></select><input type="date" name="pay_cheque_date[]" class="pay-cheque-date" value="<?=e((string)($payRow['cheque_date']??''))?>" <?=$payMethod==='cheque'?'':'style="display:none"'?>><input name="pay_ref[]" placeholder="Reference / Cheque No." value="<?=e((string)($payRow['reference_no']??''))?>"><input type="number" min="0" step="0.01" name="pay_amount[]" value="<?=e((string)($payRow['amount']??'0'))?>" placeholder="Amount"><div class="payment-current-balance-v252" aria-live="polite" style="grid-column:1/-1;font-size:12px;color:#64748b;margin-top:-3px;">Balance after this payment: —</div></div><?php endforeach; ?></div><button type="button" class="btn" onclick="addPayment()">+ Add Payment</button>
    <section class="payment-balance-summary-v253" id="paymentBalanceSummary" aria-live="polite">
      <div class="payment-balance-summary-heading">CASH / BANK BALANCE AFTER PAYMENT</div>
      <div class="payment-party-balance-v253" id="paymentPartyBalanceSummary" aria-live="polite">
        <span>Party balance after payment</span><strong>Choose a party to calculate.</strong>
      </div>
      <div class="payment-balance-summary-items"><span>Cash/Bank balance preview.</span></div>
    </section></div><div class="grid2" style="margin-top:12px"><div class="form-group"><label>Notes</label><textarea name="notes" rows="3" placeholder="Add description"><?=e((string)($editTx['notes']??''))?></textarea></div><div class="metric-card"><div class="label">Total Paid</div><div class="value" id="receivedPreview">৳0.00</div></div></div><div class="form-footer" style="margin:0 -16px -16px"><a class="btn" href="<?=e(url('payment-out'))?>">Cancel</a><button class="btn primary"><?=$editTx?'Update Payment-Out':'Save Payment-Out'?></button></div></form></div>
    <?php endif; ?>
    <?php if(!$showNewPayment): ?>
    <div class="panel payment-out-list-panel" style="margin-top:0">
      <div class="panel-head payment-out-list-head">
        <h2>TRANSACTIONS</h2>
        <div class="payment-out-list-tools">
          <input class="input" id="paymentOutSearch" type="search" autocomplete="off" placeholder="Search payment, party or phone" aria-label="Search Payment-Out transactions">
          <a class="btn primary" href="<?=e(url('payment-out?new=1'))?>">⊕ Add Payment-Out</a>
        </div>
      </div>
      <div class="table-wrap"><table><thead><tr><th>DATE</th><th>PAYMENT NO.</th><th>PARTY NAME</th><th>PAYMENT TYPE</th><th>AMOUNT</th><th>ACTION</th></tr></thead><tbody id="paymentOutTableBody"><?php foreach($rows as $r):?><tr data-payment-out-row="1"><td><?=e(!empty($r['txn_date'])?date('d/m/Y',strtotime($r['txn_date'])):'—')?></td><td><?=e($r['document_no'])?></td><td><?=e($r['party_name']??'')?></td><td>Multiple / See receipt</td><td><?=money((float)$r['total'])?></td><td class="action"><div style="display:flex;align-items:center;gap:6px;justify-content:flex-end">
          <a class="btn small-btn" href="<?=e(url('payment-out?edit='.(int)$r['id']))?>">View / Edit</a>
          <details class="row-actions"><summary class="dots" aria-label="Actions">⋮</summary>
            <div class="row-menu">
              <a href="<?=e(url('payment-out?view='.(int)$r['id']))?>">Print Preview</a>
              <a href="<?=e(url('payment-out?view='.(int)$r['id'].'&print=1'))?>">Print</a>
              <form method="post"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="payment_action" value="duplicate"><input type="hidden" name="transaction_id" value="<?=$r['id']?>"><button type="submit">Duplicate</button></form>
              <form method="post" onsubmit="return confirm('Delete this Payment-Out? It will move to Recycle Bin.')"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="payment_action" value="delete"><input type="hidden" name="transaction_id" value="<?=$r['id']?>"><button type="submit">Delete</button></form>
            </div>
          </details>
        </div></td></tr><?php endforeach;if(!$rows):?><tr><td colspan="6" class="subtle">No payment-out transactions yet.</td></tr><?php endif;?><tr id="paymentOutNoSearchResults" hidden><td colspan="6" class="subtle">No matching Payment-Out transactions found.</td></tr></tbody></table></div></div>
    <?php endif; ?>
    <style>
      .payment-current-balance-v252{display:block!important;grid-column:1/-1!important;width:100%;box-sizing:border-box;padding:5px 8px;border-radius:5px;background:#f8fafc;font-size:12px!important;color:#64748b;line-height:1.35}
      .payment-balance-summary-v253{margin-top:12px;padding:12px 14px;border:1px solid #dce6ef;border-left:4px solid #16a36a;border-radius:7px;background:#f7fafc}
      .payment-party-balance-v253{display:flex;justify-content:space-between;align-items:center;gap:12px;margin:0 0 9px;padding:10px 11px;border:1px solid #d6e7dc;border-radius:6px;background:#fff}
      .payment-party-balance-v253 span{font-size:12px;color:#526174;font-weight:600}
      .payment-party-balance-v253 strong{font-size:15px;color:#14845f;white-space:nowrap}
      .payment-party-balance-v253 strong.is-negative{color:#b4232f}
      .payment-balance-summary-heading{font-size:11px;font-weight:800;letter-spacing:.45px;color:#526174;margin-bottom:8px}
      .payment-balance-summary-items{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:8px}
      .payment-balance-summary-item{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:8px 10px;background:#fff;border:1px solid #e7edf3;border-radius:5px;font-size:12px}
      .payment-balance-summary-item strong{font-size:13px;color:#14845f;white-space:nowrap}
      .payment-balance-summary-item strong.is-negative{color:#b4232f}
      .payment-current-balance-v252.is-negative{color:#b4232f!important;background:#fff1f2}
      .payment-out-list-head{gap:16px;flex-wrap:wrap}
      .payment-out-list-tools{display:flex;align-items:center;justify-content:flex-end;gap:10px;flex:1 1 380px;min-width:0}
      .payment-out-list-tools .input{width:min(360px,100%);max-width:360px;min-width:160px;height:40px}
      .payment-out-list-tools .btn{height:40px;white-space:nowrap}
      @media(max-width:700px){.payment-out-list-tools{flex:1 1 100%;justify-content:flex-start}.payment-out-list-tools .input{flex:1;min-width:0;width:auto}.payment-out-list-tools .btn{flex:0 0 auto}}
    </style>
    <script>
    document.addEventListener('DOMContentLoaded',()=>{const search=document.getElementById('paymentOutSearch'),tbody=document.getElementById('paymentOutTableBody'),noMatch=document.getElementById('paymentOutNoSearchResults');if(search&&tbody){search.addEventListener('input',()=>{const q=search.value.trim().toLocaleLowerCase();const rows=[...tbody.querySelectorAll('tr[data-payment-out-row]')];let shown=0;rows.forEach(row=>{const match=row.textContent.toLocaleLowerCase().includes(q);row.hidden=!match;if(match)shown++;});if(noMatch)noMatch.hidden=shown>0||rows.length===0;});}
    const party=document.getElementById('paymentParty'),purpose=document.getElementById('paymentPurpose'),due=document.getElementById('currentDue'),note=document.getElementById('partyDue');const options={supplier:'supplier_payment',lender:'loan_repayment',investor:'investor_payout',borrower:'loan_disbursement',customer:'customer_refund',employee:'employee_payment',other:'other_payment'};const labels={supplier:'Supplier Payment',lender:'Loan Repayment',investor:'Investor Payout',borrower:'Loan Disbursement',customer:'Customer Refund',employee:'Employee Payment',other:'Other Payment'};function upd(){const d=parseFloat(party?.dataset.due||0);const roles=(party?.dataset.roles||'').split(',').map(x=>x.trim()).filter(Boolean);if(purpose){let current=purpose.value;[...purpose.options].forEach(o=>{if(!o.value){o.hidden=false;o.disabled=false;return;}const key=Object.keys(options).find(k=>options[k]===o.value);const ok=!!key&&roles.includes(key);o.hidden=!ok;o.disabled=!ok;});if(!current||!roles.includes(Object.keys(options).find(k=>options[k]===current)??'')){const first=[...purpose.options].find(o=>o.value&&!o.disabled);purpose.value=first?.value||'';}}if(due)due.textContent='৳'+d.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});if(note){if(!party?.value){note.textContent='Select a party to choose the payment purpose.';}else if(purpose?.value==='supplier_payment'&&roles.includes('supplier')){note.textContent='Supplier outstanding due: '+(due?.textContent||'৳0.00');}else{note.textContent='No automatic due limit for this payment purpose.';}}}party?.addEventListener('change',()=>{upd();refreshPartyBalance();});document.addEventListener('party-selected',()=>{upd();refreshPartyBalance();});purpose?.addEventListener('change',upd);function sum(){
      let total=0;
      document.querySelectorAll('#paymentRows input[name="pay_amount[]"]').forEach(input=>total+=Math.max(0,parseFloat(input.value||0)||0));
      const target=document.getElementById('receivedPreview');
      if(target)target.textContent='৳'+total.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});
      refreshPartyBalance();
    }
    const baseBalances=<?=json_encode($paymentBalanceDefaults,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>||{};
    const defaultPartyBalance=<?=json_encode($editPartyBalance)?>;
    const defaultPartyId=<?=json_encode((int)($editTx['party_id']??0))?>;
    function refreshPartyBalance(){
      const output=document.querySelector('#paymentPartyBalanceSummary strong');
      const partyInput=document.getElementById('paymentParty');
      if(!output)return;
      if(!partyInput?.value){output.textContent='Choose a party to calculate.';output.classList.remove('is-negative');return;}
      const stored=partyInput.dataset.balance;
      const isOriginalEditParty=defaultPartyId>0&&String(partyInput.value)===String(defaultPartyId);
      const base=isOriginalEditParty?Number(defaultPartyBalance||0):(stored!==undefined&&stored!==''?Number(stored):Number(defaultPartyBalance||0));
      let total=0;document.querySelectorAll('#paymentRows input[name="pay_amount[]"]').forEach(input=>total+=Math.max(0,parseFloat(input.value||0)||0));
      const after=base+total;
      output.textContent='৳'+Math.abs(after).toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});
      output.classList.toggle('is-negative',after<0);
    }

    function refreshPaymentBalances(){
      const running=Object.assign({},baseBalances),labels={};
      document.querySelectorAll('#paymentRows .payment-line').forEach(row=>{
        const select=row.querySelector('select[name="pay_method[]"]');
        const method=select?.value||'cash';
        const amount=Math.max(0,parseFloat(row.querySelector('input[name="pay_amount[]"]')?.value||0)||0);
        const after=Number(running[method]??0)-amount;
        const optionLabel=select?.selectedOptions?.[0]?.textContent?.trim()||'';
        labels[method]=method==='cash'?'Cash In Hand':(method==='cheque'?'Cheque / Clearing':optionLabel);
        const output=row.querySelector('.payment-current-balance-v252');
        if(output){
          const label=method==='cash'?'Cash balance after this entry':(method==='cheque'?'Cheque / Clearing balance after this entry':'Bank balance after this entry');
          output.textContent=label+': ৳'+after.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});
          output.classList.toggle('is-negative',after< -0.0001);
        }
        running[method]=after;
      });
      const summary=document.querySelector('#paymentBalanceSummary .payment-balance-summary-items');
      if(summary){
        summary.replaceChildren();
        const used=[...new Set(document.querySelectorAll('#paymentRows select[name="pay_method[]"]'))].map(s=>s.value||'cash');
        used.forEach(method=>{
          const item=document.createElement('div');item.className='payment-balance-summary-item';
          const label=document.createElement('span');label.textContent=labels[method]||method;
          const value=document.createElement('strong');const balance=Number(running[method]??0);
          value.textContent='৳'+balance.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});
          value.classList.toggle('is-negative',balance< -0.0001);
          item.append(label,value);summary.append(item);
        });
      }
    }
    const paymentRowsWrap=document.getElementById('paymentRows');
    paymentRowsWrap?.addEventListener('input',event=>{
      if(event.target.matches('input[name="pay_amount[]"]')){sum();refreshPaymentBalances();}
    });
    paymentRowsWrap?.addEventListener('change',event=>{
      if(event.target.matches('select[name="pay_method[]"]'))refreshPaymentBalances();
    });
    if(paymentRowsWrap&&window.MutationObserver)new MutationObserver(refreshPaymentBalances).observe(paymentRowsWrap,{childList:true});
    upd();sum();refreshPaymentBalances();refreshPartyBalance();});</script><?php page_end();exit;
}


function return_module(string $returnType): void {
    global $u;
    $cid=(int)$u['company_id'];
    $isSale=$returnType==='sale_return';
    $baseType=$isSale?'sale':'purchase';
    $title=$isSale?'Sale Return / Cr. Note':'Purchase Return / Dr. Note';
    $prefix=$isSale?'SR-':'PR-';
    $partyLabel=$isSale?'Customer':'Supplier';
    $pdo=db();
    if($_SERVER['REQUEST_METHOD']==='POST'){
        check_csrf();
        try{
            $sourceId=(int)($_POST['source_id']??0);
            $date=transaction_datetime($_POST['txn_date']??null);
            $notes=trim($_POST['notes']??'');
            $st=$pdo->prepare('SELECT t.*,p.name party_name FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.id=? AND t.company_id=? AND t.txn_type=? AND t.deleted_at IS NULL');
            $st->execute([$sourceId,$cid,$baseType]); $source=$st->fetch();
            if(!$source) throw new RuntimeException('Select a valid original '.strtolower($baseType).'.');
            $its=$pdo->prepare('SELECT ti.*,i.name item_name,i.item_type FROM transaction_items ti JOIN items i ON i.id=ti.item_id WHERE ti.transaction_id=? ORDER BY ti.id');
            $its->execute([$sourceId]); $sourceItems=$its->fetchAll();
            if(!$sourceItems) throw new RuntimeException('The original transaction has no items.');
            $returnQty=$_POST['return_qty']??[]; $rows=[]; $subtotal=0; $itemDiscount=0;
            foreach($sourceItems as $r){
                $qid=(string)$r['item_id']; $q=max(0,(float)($returnQty[$qid]??0));
                if($q<=0) continue;
                $available=(float)$r['qty'];
                if($q>$available+0.0001) throw new RuntimeException('Return quantity for '. $r['item_name'] .' cannot exceed the original quantity.');
                 $unit=(float)$r['unit_price'];
                $discPerUnit=$available>0 ? ((float)$r['discount']/$available) : 0;
                $lineGross=$q*$unit;
                $lineDisc=$q*$discPerUnit;
                $amount=max(0,$lineGross-$lineDisc);
                $rows[]=[$r['item_id'],$q,$unit,$lineDisc,$amount]; $subtotal+=$lineGross; $itemDiscount+=$lineDisc;
            }
            if(!$rows) throw new RuntimeException('Enter a return quantity for at least one item.');
            $tax=0; $invoiceDiscount=0; $directExpense=0; $total=max(0,$subtotal-$itemDiscount);
            $pdo->beginTransaction();
            $doc=trim($_POST['document_no']??'');
            if($doc==='') $doc=next_document_in_transaction($pdo,$cid,$returnType,$prefix);
            $paid=0; $due=$total;
            $status='final';
            $pdo->prepare('INSERT INTO transactions(company_id,party_id,txn_type,document_no,txn_date,due_date,subtotal,item_discount,invoice_discount,tax,direct_expense,total,paid,due,currency_code,status,notes,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$cid,$source['party_id'],$returnType,$doc,$date,null,$subtotal,$itemDiscount,$invoiceDiscount,$tax,$directExpense,$total,$paid,$due,$u['currency_code'],$status,$notes,$u['id']]);
            $tid=(int)$pdo->lastInsertId();
            $ins=$pdo->prepare('INSERT INTO transaction_items(transaction_id,item_id,qty,unit_price,discount,amount) VALUES(?,?,?,?,?,?)');
            foreach($rows as [$itemId,$q,$unit,$disc,$amount]){
                $ins->execute([$tid,$itemId,$q,$unit,$disc,$amount]);
                $itemTypeSt=$pdo->prepare('SELECT item_type FROM items WHERE id=? AND company_id=?');
                $itemTypeSt->execute([$itemId,$cid]);
                $itemType=(string)$itemTypeSt->fetchColumn();
                if ($itemType==='product') {
                    $pdo->prepare('INSERT INTO stock_movements(company_id,item_id,transaction_id,movement_date,quantity,movement_type,note) VALUES(?,?,?,?,?,?,?)')
                        ->execute([$cid,$itemId,$tid,$date,$isSale?$q:-$q,$isSale?'sale_return':'purchase_return',$doc]);
                }
            }
            $pdo->prepare('INSERT INTO transaction_links(company_id,from_transaction_id,to_transaction_id,relation_type,quantity) VALUES(?,?,?,?,NULL)')
                ->execute([$cid,$sourceId,$tid,$isSale?'sale_to_return':'purchase_to_return']);
            if($isSale){
                $ledger=[['4200','Sales Returns',$total,0,$doc],['1200','Accounts Receivable',0,$total,$doc]];
                $inventoryValue=0;
                foreach($rows as [$itemId,$q]){
                    $x=$pdo->prepare('SELECT purchase_price FROM items WHERE id=? AND company_id=?');$x->execute([$itemId,$cid]);$cost=(float)$x->fetchColumn();$inventoryValue += $q*$cost;
                }
                if($inventoryValue>0){$ledger[]=['1300','Inventory',$inventoryValue,0,$doc];$ledger[]=['5100','Cost of Goods Sold',0,$inventoryValue,$doc];}
            }else{
                $ledger=[['2100','Accounts Payable',$total,0,$doc],['1300','Inventory',0,$total,$doc]];
            }
            post_ledger($pdo,$cid,$tid,$date,$ledger);
            audit('create','transaction',$tid,['type'=>$returnType,'document'=>$doc,'source_id'=>$sourceId,'total'=>$total]);
            $pdo->commit(); flash('success',$title.' '.$doc.' saved successfully.'); redirect($returnType==='sale_return'?'sale-return':'purchase-return');
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();flash('error',$e->getMessage());redirect($returnType==='sale_return'?'sale-return':'purchase-return');}
    }
    $sourceSt=$pdo->prepare('SELECT t.id,t.document_no,t.txn_date,t.total,t.due,t.party_id,p.name party_name FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.company_id=? AND t.txn_type=? AND t.deleted_at IS NULL ORDER BY t.id DESC LIMIT 100');
    $sourceSt->execute([$cid,$baseType]);$sources=$sourceSt->fetchAll();
    $showNewReturn=isset($_GET['new']);
    page_start($title);
    if(isset($_GET['view'])){
        $tid=(int)$_GET['view'];
        $st=$pdo->prepare('SELECT t.*,p.name party_name FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.id=? AND t.company_id=? AND t.txn_type=?');$st->execute([$tid,$cid,$returnType]);$tx=$st->fetch();
        if($tx){$it=$pdo->prepare('SELECT ti.*,i.name item_name FROM transaction_items ti JOIN items i ON i.id=ti.item_id WHERE ti.transaction_id=?');$it->execute([$tid]);$lines=$it->fetchAll();$ln=$pdo->prepare('SELECT * FROM ledger_entries WHERE transaction_id=? ORDER BY id');$ln->execute([$tid]);$led=$ln->fetchAll();
        ?><div class="page-title"><div><h1><?=e($title)?> <?=e($tx['document_no'])?></h1><p><?=e($tx['party_name']??'')?> · <?=e($tx['txn_date'])?></p></div><div><button class="btn" onclick="window.print()">Print</button><a class="btn primary" href="<?=e(url($returnType==='sale_return'?'sale-return':'purchase-return'))?>">+ New Return</a></div></div>
        <div class="grid3"><div class="metric-card"><div class="label">Total</div><div class="value"><?=money((float)$tx['total'])?></div></div><div class="metric-card"><div class="label">Reference</div><div class="value" style="font-size:20px"><?=e($tx['document_no'])?></div></div><div class="metric-card"><div class="label">Party</div><div class="value" style="font-size:20px"><?=e($tx['party_name']??'')?></div></div></div>
        <div class="panel" style="margin-top:14px"><div class="panel-head"><h2>RETURN ITEMS</h2></div><div class="table-wrap"><table><thead><tr><th>ITEM</th><th>QTY</th><th>PRICE/UNIT</th><th>DISCOUNT</th><th>AMOUNT</th></tr></thead><tbody><?php foreach($lines as $r):?><tr><td><?=e($r['item_name'])?></td><td><?=qty((float)$r['qty'])?></td><td><?=money((float)$r['unit_price'])?></td><td><?=money((float)$r['discount'])?></td><td><?=money((float)$r['amount'])?></td></tr><?php endforeach;?></tbody></table></div></div>
        <div class="panel" style="margin-top:14px"><div class="panel-head"><h2>LEDGER</h2></div><div class="table-wrap"><table><thead><tr><th>ACCOUNT</th><th>DEBIT</th><th>CREDIT</th></tr></thead><tbody><?php foreach($led as $r):?><tr><td><?=e($r['account_name'])?></td><td><?=money((float)$r['debit'])?></td><td><?=money((float)$r['credit'])?></td></tr><?php endforeach;?></tbody></table></div></div>
        <?php page_end(); exit;}
    }
    $addTitle=$isSale?'Add Sale Return':'Add Purchase Return';
    ?><div class="page-title"><div><h1><?=e($title)?></h1><p><?=e($partyLabel)?> return against an original <?=e($baseType)?></p></div><a class="btn primary" href="<?=e(url($returnType.'?new=1'))?>">⊕ <?=$addTitle?></a></div>
    <?php if($showNewReturn): ?>
    <div class="panel standard-entry-form sense-transaction-entry" id="returnForm"><div class="panel-head"><h2><?=$addTitle?></h2><span class="subtle">Partial or full return supported · Return amount updates automatically</span></div>
    <form method="post" class="standard-return-form"><input type="hidden" name="_csrf" value="<?=csrf_token()?>">
      <div class="entry-top standard-entry-top return-entry-top"><div class="form-group"><label>Original <?=ucfirst($baseType)?>*</label><select name="source_id" id="returnSource" required><option value="">Select original <?=e($baseType)?></option><?php foreach($sources as $s):?><option value="<?=$s['id']?>" data-party="<?=e($s['party_name']??'')?>" data-total="<?=e((string)$s['total'])?>"><?=e($s['document_no'])?> · <?=e($s['party_name']??'')?> · <?=e(date('d/m/Y',strtotime($s['txn_date'])))?> · <?=money((float)$s['total'])?></option><?php endforeach;?></select></div><div class="form-group"><label>Return Number</label><input name="document_no" placeholder="Auto: <?=$prefix?>01"></div><div class="form-group"><label>Return Date*</label><input type="date" name="txn_date" value="<?=date('Y-m-d')?>" required></div></div>
      <div class="return-meta-strip"><span class="subtle" id="sourceParty">Select an original transaction.</span><strong id="sourceTotal">৳0.00</strong></div>
      <div class="table-wrap"><table><thead><tr><th>ITEM</th><th>ORIGINAL QTY</th><th>PRICE/UNIT</th><th>RETURN QTY</th><th>RETURN AMOUNT</th></tr></thead><tbody id="returnItems"><tr><td colspan="5" class="subtle">Select an original transaction to load its items.</td></tr></tbody></table></div>
      <div class="grid2" style="margin-top:12px"><div class="form-group"><label>Notes</label><textarea name="notes" rows="3" placeholder="Reason for return"></textarea></div><div class="metric-card"><div class="label">Return Total</div><div class="value" id="returnTotal">৳0.00</div></div></div>
      <div class="form-footer" style="margin:0 -16px -16px"><a class="btn" href="<?=e(url($returnType))?>">Cancel</a><button class="btn primary">Save <?=$isSale?'Credit Note':'Debit Note'?></button></div>
    </form></div>
    <?php endif; ?>
    <div class="panel" style="margin-top:14px"><div class="panel-head"><h2>TRANSACTIONS</h2><input class="input" style="max-width:240px" placeholder="Search"></div><div class="table-wrap"><table><thead><tr><th>DATE</th><th>RETURN NO.</th><th>PARTY</th><th>ORIGINAL</th><th>TOTAL</th><th>ACTION</th></tr></thead><tbody><?php $rs=$pdo->prepare('SELECT r.*,p.name party_name,s.document_no source_doc FROM transactions r LEFT JOIN parties p ON p.id=r.party_id LEFT JOIN transaction_links l ON l.to_transaction_id=r.id AND l.relation_type=? LEFT JOIN transactions s ON s.id=l.from_transaction_id WHERE r.company_id=? AND r.txn_type=? AND r.deleted_at IS NULL ORDER BY r.id DESC LIMIT 100');$rs->execute([$isSale?'sale_to_return':'purchase_to_return',$cid,$returnType]);foreach($rs as $r):?><tr><td><?=e(!empty($r['txn_date'])?date('d/m/Y',strtotime($r['txn_date'])):'—')?></td><td><?=e($r['document_no'])?></td><td><?=e($r['party_name']??'')?></td><td><?=e($r['source_doc']??'-')?></td><td><?=money((float)$r['total'])?></td><td><a class="btn" href="<?=e(url($returnType.'?view='.(int)$r['id']))?>">View</a></td></tr><?php endforeach;if(!$rs):?><tr><td colspan="6" class="subtle">No returns yet.</td></tr><?php endif;?></tbody></table></div></div>
    <script>
    const source=document.getElementById('returnSource');
    const itemsBox=document.getElementById('returnItems');
    const totalBox=document.getElementById('returnTotal'); const sourceTotal=document.getElementById('sourceTotal'); const sourceParty=document.getElementById('sourceParty');
    function fmt(n){return '৳'+Number(n||0).toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});}
    function returnRecalc(){
      let t=0;
      document.querySelectorAll('.return-qty').forEach(i=>{
        const max=Number(i.dataset.max||0);
        let q=Number(i.value||0);
        if(!Number.isFinite(q)) q=0;
        q=Math.max(0,Math.min(max,q));
        const unit=Number(i.dataset.unit||0);
        const a=Math.round((q*unit + Number.EPSILON)*100)/100;
        t+=a;
        const cell=i.closest('tr')?.querySelector('.return-amount');
        if(cell) cell.textContent=fmt(a);
      });
      t=Math.round((t + Number.EPSILON)*100)/100;
      if(totalBox) totalBox.textContent=fmt(t);
    }
    async function loadReturnItems(){
      const id=source?.value;
      const opt=source?.selectedOptions[0];
      sourceTotal.textContent=fmt(opt?.dataset.total||0);
      sourceParty.textContent=opt?.dataset.party?('Party: '+opt.dataset.party):'Select an original transaction.';
      if(!id){itemsBox.innerHTML='<tr><td colspan="5" class="subtle">Select an original transaction to load its items.</td></tr>';returnRecalc();return;}
      try{
        const r=await fetch('<?=e(url('return-items'))?>?source_id='+encodeURIComponent(id),{headers:{'Accept':'application/json'}});
        if(!r.ok) throw new Error('Request failed');
        const data=await r.json();
        itemsBox.innerHTML=data.map(x=>{
          const qty=Number(x.qty||0);
          const gross=Number(x.unit_price||0);
          const lineAmount=Number(x.amount||0);
          const sourceUnit=Number(x.unit_price||0);
          const netUnit=qty>0 && lineAmount>0 ? lineAmount/qty : sourceUnit;
          return `<tr>
          <td>${x.name}</td>
          <td>${qty.toLocaleString('en-US',{minimumFractionDigits:3,maximumFractionDigits:3})}</td>
          <td>${fmt(gross)}</td>
          <td><input type="number" min="0" max="${qty}" step="0.01" name="return_qty[${x.item_id}]" value="0" class="return-qty" data-unit="${netUnit}" data-max="${qty}" inputmode="decimal" oninput="returnRecalc()"></td>
          <td class="return-amount">${fmt(0)}</td>
        </tr>`;
        }).join('')||'<tr><td colspan="5" class="subtle">No items.</td></tr>';
        returnRecalc();
      }catch(e){itemsBox.innerHTML='<tr><td colspan="5" class="subtle">Could not load items.</td></tr>';returnRecalc();}
    }
    itemsBox?.addEventListener('input',e=>{if(e.target.matches('.return-qty'))returnRecalc();});
    itemsBox?.addEventListener('change',e=>{if(e.target.matches('.return-qty'))returnRecalc();});
    source?.addEventListener('change',loadReturnItems);
    </script><?php page_end(); exit;
}

