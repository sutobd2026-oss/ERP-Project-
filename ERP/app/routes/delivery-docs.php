<?php
/* sense modular v1 route module extracted from the current public/index.php master. */
if($route==='delivery-challans'){delivery_challans_list();exit;}

if($route==='delivery-challan-items'){
    header('Content-Type: application/json; charset=utf-8');
    try{
        $cid=(int)$u['company_id'];
        // Intentionally avoid any dependency on units, stock_movements, or get_items().
        // We load every item belonging to the logged-in company, and filter inactive items
        // only in PHP so a schema/data mismatch on the active flag cannot produce an empty selector.
        $st=db()->prepare("SELECT id,name,item_type,sale_price,purchase_price,unit_id,active FROM items WHERE company_id=? ORDER BY name,id");
        $st->execute([$cid]);
        $rows=$st->fetchAll(PDO::FETCH_ASSOC);
        // Resolve unit symbols independently and safely.
        $unitIds=[];
        foreach($rows as $r){ if(isset($r['unit_id']) && $r['unit_id']!==null && $r['unit_id']!=='') $unitIds[]=(int)$r['unit_id']; }
        $symbols=[];
        $unitIds=array_values(array_unique(array_filter($unitIds,fn($v)=>$v>0)));
        if($unitIds){
            $ph=implode(',',array_fill(0,count($unitIds),'?'));
            $ust=db()->prepare("SELECT id,symbol FROM units WHERE company_id=? AND id IN ($ph)");
            $ust->execute(array_merge([$cid],$unitIds));
            foreach($ust->fetchAll(PDO::FETCH_ASSOC) as $ur) $symbols[(int)$ur['id']]=$ur['symbol'];
        }
        $out=[];
        foreach($rows as $r){
            if((int)($r['active']??1)!==1) continue;
            $out[]=[
                'id'=>(int)$r['id'],
                'name'=>(string)$r['name'],
                'item_type'=>(string)$r['item_type'],
                'sale_price'=>(float)$r['sale_price'],
                'purchase_price'=>(float)$r['purchase_price'],
                'unit_id'=>$r['unit_id']===null?null:(int)$r['unit_id'],
                'unit_symbol'=>(string)($symbols[(int)($r['unit_id']??0)]??'')
            ];
        }
        echo json_encode(['ok'=>true,'count'=>count($out),'items'=>$out],JSON_UNESCAPED_UNICODE); exit;
    }catch(Throwable $e){
        http_response_code(500);
        echo json_encode(['ok'=>false,'error'=>$e->getMessage(),'items'=>[]],JSON_UNESCAPED_UNICODE); exit;
    }
}

function delivery_challans_list(): void {
    global $u;
    $cid=(int)$u['company_id']; $pdo=db();
    // Ensure Seller columns exist before a list-page Delivery Challan -> Sale conversion.
    ensure_company_seller_schema_v250();

    // Cancel a Delivery Challan without deleting its history.
    if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='cancel_document'){
        check_csrf();
        $docId=(int)($_POST['transaction_id']??0);
        try{
            if($docId<=0) throw new RuntimeException('Invalid Delivery Challan.');
            $pdo->beginTransaction();
            $st=$pdo->prepare('SELECT t.*,(SELECT tl.to_transaction_id FROM transaction_links tl WHERE tl.company_id=t.company_id AND tl.from_transaction_id=t.id AND tl.relation_type="challan_to_sale" LIMIT 1) sale_id FROM transactions t WHERE t.id=? AND t.company_id=? AND t.txn_type="delivery_challan" AND t.deleted_at IS NULL LIMIT 1 FOR UPDATE');
            $st->execute([$docId,$cid]);
            $doc=$st->fetch();
            if(!$doc) throw new RuntimeException('Delivery Challan not found.');
            if(!empty($doc['sale_id']) || strtolower((string)($doc['status']??''))==='converted'){
                throw new RuntimeException('Converted Delivery Challan cannot be cancelled.');
            }
            if(strtolower((string)($doc['status']??''))==='cancelled'){
                throw new RuntimeException('This Delivery Challan is already cancelled.');
            }
            $upd=$pdo->prepare('UPDATE transactions SET status="cancelled" WHERE id=? AND company_id=? AND txn_type="delivery_challan" AND deleted_at IS NULL');
            $upd->execute([$docId,$cid]);
            if($upd->rowCount()!==1) throw new RuntimeException('Delivery Challan could not be cancelled.');
            audit('cancel','transaction',$docId,[
                'type'=>'delivery_challan',
                'document_no'=>$doc['document_no']??null,
                'reason'=>'Delivery Challan cancelled because customer will not receive it'
            ]);
            $pdo->commit();
            if((float)($doc['paid']??0)>0.01){
                flash('success','Delivery Challan '.$doc['document_no'].' cancelled. Any advance already received remains recorded; process a refund separately if required.');
            }else{
                flash('success','Delivery Challan '.$doc['document_no'].' cancelled successfully.');
            }
        }catch(Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            flash('error',$e->getMessage());
        }
        redirect('delivery-challans');
    }

    // Delete a Delivery Challan: move it to Recycle Bin.
    // Converted challans are protected because they are linked to a Sale.
    if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='delete_document'){
        check_csrf();
        $docId=(int)($_POST['transaction_id']??0);
        try{
            if($docId<=0) throw new RuntimeException('Invalid Delivery Challan.');
            $st=$pdo->prepare('SELECT t.*,(SELECT tl.to_transaction_id FROM transaction_links tl WHERE tl.company_id=t.company_id AND tl.from_transaction_id=t.id AND tl.relation_type="challan_to_sale" LIMIT 1) sale_id FROM transactions t WHERE t.id=? AND t.company_id=? AND t.txn_type="delivery_challan" AND t.deleted_at IS NULL LIMIT 1');
            $st->execute([$docId,$cid]);
            $doc=$st->fetch();
            if(!$doc) throw new RuntimeException('Delivery Challan not found.');
            if(!empty($doc['sale_id']) || ($doc['status']??'')==='converted'){
                throw new RuntimeException('Converted Delivery Challan cannot be deleted.');
            }
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE transactions SET deleted_at=NOW(),status="deleted" WHERE id=? AND company_id=? AND txn_type="delivery_challan" AND deleted_at IS NULL')->execute([$docId,$cid]);
            try{
                $pdo->prepare('UPDATE transaction_items SET deleted_at=NOW() WHERE transaction_id=?')->execute([$docId]);
            }catch(Throwable $ignore){}
            audit('delete','transaction',$docId,[
                'type'=>'delivery_challan',
                'document_no'=>$doc['document_no']??null,
                'reason'=>'Delivery Challan moved to Recycle Bin'
            ]);
            $pdo->commit();
            flash('success','Delivery Challan '.$doc['document_no'].' moved to Recycle Bin.');
        }catch(Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            flash('error',$e->getMessage());
        }
        redirect('delivery-challans');
    }

    // Convert a challan to a sale from the list page.
    if(isset($_GET['convert']) && $_GET['convert']!==''){
        $sourceId=(int)$_GET['convert'];
        try{
            $st=$pdo->prepare('SELECT t.*,p.name party_name FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.id=? AND t.company_id=? AND t.txn_type="delivery_challan" AND t.deleted_at IS NULL');
            $st->execute([$sourceId,$cid]); $source=$st->fetch();
            if(!$source) throw new RuntimeException('Delivery Challan not found.');
            if(strtolower((string)($source['status']??''))==='cancelled') throw new RuntimeException('Cancelled Delivery Challan cannot be converted to Sale.');
            $lk=$pdo->prepare('SELECT to_transaction_id FROM transaction_links WHERE company_id=? AND from_transaction_id=? AND relation_type="challan_to_sale" LIMIT 1');
            $lk->execute([$cid,$sourceId]);
            if($lk->fetchColumn()) throw new RuntimeException('This Delivery Challan has already been converted to Sale.');
            $its=$pdo->prepare('SELECT ti.* FROM transaction_items ti WHERE ti.transaction_id=? ORDER BY ti.id'); $its->execute([$sourceId]); $sourceItems=$its->fetchAll();
            if(!$sourceItems) throw new RuntimeException('Delivery Challan has no items.');
            $sourceAdvance=(float)($source['paid']??0);
            $sourceAdvance=max(0,min((float)$source['total'],$sourceAdvance));
            $sourcePayments=$pdo->prepare('SELECT method,account_name,reference_no,cheque_date,amount,status FROM payment_lines WHERE transaction_id=? ORDER BY id');
            $sourcePayments->execute([$sourceId]); $sourcePaymentRows=$sourcePayments->fetchAll();
            if($sourceAdvance>0 && !$sourcePaymentRows){
                throw new RuntimeException('This Delivery Challan has an advance amount but no payment method records. Please review the challan before conversion.');
            }
            $pdo->beginTransaction();
            $doc=next_document_in_transaction($pdo,$cid,'sale','SI-');
            $saleDue=round(max(0,(float)$source['total']-$sourceAdvance),2);
            $pdo->prepare('INSERT INTO transactions(company_id,party_id,txn_type,document_no,txn_date,due_date,subtotal,item_discount,invoice_discount,tax,direct_expense,total,paid,due,currency_code,status,notes,created_by,seller_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
              ->execute([$cid,$source['party_id'],'sale',$doc,$source['txn_date'],null,$source['subtotal'],$source['item_discount'],$source['invoice_discount'],$source['tax'],$source['direct_expense'],$source['total'],$sourceAdvance,$saleDue,$source['currency_code'],$saleDue>0?'open':'final','Converted from '.$source['document_no'],$u['id'],$source['seller_id']??null]);
            $tid=(int)$pdo->lastInsertId();
            $ins=$pdo->prepare('INSERT INTO transaction_items(transaction_id,item_id,bundle_parent_transaction_item_id,qty,unit_price,discount,tax,amount,item_description,item_warranty,item_weight_grams) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
            $sourceToSaleItemIds=[];
            foreach($sourceItems as $r){
                $sourceParentId=(int)($r['bundle_parent_transaction_item_id']??0);
                $saleParentId=$sourceParentId>0?($sourceToSaleItemIds[$sourceParentId]??null):null;
                if($sourceParentId>0 && !$saleParentId) throw new RuntimeException('Bundle parent item could not be linked during Sale conversion.');
                $ins->execute([$tid,$r['item_id'],$saleParentId,$r['qty'],$r['unit_price'],$r['discount'],$r['tax'],$r['amount'],$r['item_description']??null,$r['item_warranty']??null,$r['item_weight_grams']??0]);
                $sourceToSaleItemIds[(int)$r['id']]=(int)$pdo->lastInsertId();
            }
            $cogs=0;
            $itq=$pdo->prepare('SELECT item_type,purchase_price FROM items WHERE id=? AND company_id=?');
            $stock=$pdo->prepare('INSERT INTO stock_movements(company_id,item_id,transaction_id,movement_date,quantity,movement_type,note) VALUES(?,?,?,?,?,?,?)');
            foreach($sourceItems as $r){
                $itq->execute([(int)$r['item_id'],$cid]); $it=$itq->fetch();
                if($it && $it['item_type']==='product'){
                    $qty=(float)$r['qty']; $cogs += max(0,$qty*(float)$it['purchase_price']);
                    $stock->execute([$cid,(int)$r['item_id'],$tid,$source['txn_date'],-$qty,'sale',$doc]);
                }
            }
            $net=max(0,(float)$source['subtotal']-(float)$source['item_discount']-(float)$source['invoice_discount']);
            $lines=[['1200','Accounts Receivable',(float)$source['total'],0,$doc],['4000','Sales Revenue',0,$net,$doc]];
            if((float)$source['tax']>0)$lines[]=['2100','Tax Payable',0,(float)$source['tax'], $doc];
            if((float)$source['direct_expense']>0)$lines[]=['4200','Direct Expense Recovery',0,(float)$source['direct_expense'],$doc];
            if($cogs>0){$lines[]=['5100','Cost of Goods Sold',$cogs,0,$doc];$lines[]=['1300','Inventory',0,$cogs,$doc];}
            // Apply the already-received challan advance against the new Sale.
            // Cash/Bank was recorded on the original challan, so do NOT debit
            // Cash/Bank again here; simply reduce the customer's receivable and
            // release the customer-advance liability.
            if($sourceAdvance>0){
                $lines[]=['2200','Customer Advances',$sourceAdvance,0,$doc];
                $lines[]=['1200','Accounts Receivable',0,$sourceAdvance,$doc];
            }
            $debit=0;$credit=0;foreach($lines as $l){$debit+=round((float)$l[2],2);$credit+=round((float)$l[3],2);}if(abs(round($debit-$credit,2))>0.01)throw new RuntimeException('Converted sale accounting entry is not balanced.');post_ledger($pdo,$cid,$tid,$source['txn_date'],$lines);
            if($sourcePaymentRows){
                $plSale=$pdo->prepare('INSERT INTO payment_lines(transaction_id,method,account_name,reference_no,cheque_date,amount,status) VALUES(?,?,?,?,?,?,?)');
                foreach($sourcePaymentRows as $pr){
                    $plSale->execute([$tid,$pr['method'],$pr['account_name'],$pr['reference_no'],$pr['cheque_date'],$pr['amount'],$pr['status']]);
                }
            }
            $pdo->prepare('INSERT INTO transaction_links(company_id,from_transaction_id,to_transaction_id,relation_type,quantity) VALUES(?,?,?,?,NULL)')->execute([$cid,$sourceId,$tid,'challan_to_sale']);
            $pdo->prepare('UPDATE transactions SET status="converted" WHERE id=? AND company_id=?')->execute([$sourceId,$cid]);
            audit('convert','transaction',$sourceId,['to_transaction'=>$tid,'relation'=>'challan_to_sale','target_document'=>$doc]);
            $pdo->commit(); flash('success',$source['document_no'].' converted to '.$doc.'.'); redirect('delivery-challans');
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();flash('error',$e->getMessage());redirect('delivery-challans');}
    }
    $q=trim((string)($_GET['q']??''));
    $dateFromRaw=trim((string)($_GET['date_from']??''));
    $dateToRaw=trim((string)($_GET['date_to']??''));
    $validDateFilter=static function(string $value):string{
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$value))return '';
        [$year,$month,$day]=array_map('intval',explode('-',$value));
        return checkdate($month,$day,$year)?$value:'';
    };
    $dateFrom=$validDateFilter($dateFromRaw);
    $dateTo=$validDateFilter($dateToRaw);
    if($dateFrom!=='' && $dateTo!=='' && $dateFrom>$dateTo){$swap=$dateFrom;$dateFrom=$dateTo;$dateTo=$swap;}
    $statusFilter=strtolower(trim((string)($_GET['status']??'')));
    if(!in_array($statusFilter,['','open','converted','cancelled'],true))$statusFilter='';
    $sellerFilter=(int)($_GET['seller_id']??0);
    $sellerRows=$pdo->prepare('SELECT id,name,is_active FROM company_sellers WHERE company_id=? ORDER BY is_active DESC,name');
    $sellerRows->execute([$cid]);$sellerOptions=$sellerRows->fetchAll(PDO::FETCH_ASSOC);

    $sql='SELECT t.*,p.name party_name,p.phone party_phone,cs.name seller_name,(SELECT tl.to_transaction_id FROM transaction_links tl WHERE tl.company_id=t.company_id AND tl.from_transaction_id=t.id AND tl.relation_type="challan_to_sale" LIMIT 1) sale_id FROM transactions t LEFT JOIN parties p ON p.id=t.party_id LEFT JOIN company_sellers cs ON cs.id=t.seller_id AND cs.company_id=t.company_id WHERE t.company_id=? AND t.txn_type="delivery_challan" AND t.deleted_at IS NULL';
    $params=[$cid];
    if($q!==''){ $sql.=' AND (t.document_no LIKE ? OR p.name LIKE ? OR p.phone LIKE ?)'; $like='%'.$q.'%'; $params[]=$like;$params[]=$like;$params[]=$like; }
    if($dateFrom!==''){ $sql.=' AND t.txn_date>=?'; $params[]=$dateFrom.' 00:00:00'; }
    if($dateTo!==''){ $sql.=' AND t.txn_date<?'; $params[]=date('Y-m-d',strtotime($dateTo.' +1 day')).' 00:00:00'; }
    if($sellerFilter>0){ $sql.=' AND t.seller_id=?'; $params[]=$sellerFilter; }
    if($statusFilter==='open'){
        $sql.=' AND LOWER(COALESCE(t.status,"")) NOT IN ("cancelled","converted","deleted")
                AND NOT EXISTS (SELECT 1 FROM transaction_links filter_tl WHERE filter_tl.company_id=t.company_id AND filter_tl.from_transaction_id=t.id AND filter_tl.relation_type="challan_to_sale")';
    }elseif($statusFilter==='converted'){
        $sql.=' AND (LOWER(COALESCE(t.status,""))="converted"
                OR EXISTS (SELECT 1 FROM transaction_links converted_tl
                           WHERE converted_tl.company_id=t.company_id
                             AND converted_tl.from_transaction_id=t.id
                             AND converted_tl.relation_type="challan_to_sale"))';
    }elseif($statusFilter==='cancelled'){
        $sql.=' AND LOWER(COALESCE(t.status,""))="cancelled"';
    }
    $sql.=' ORDER BY t.txn_date DESC,t.id DESC'; $st=$pdo->prepare($sql);$st->execute($params);$rows=$st->fetchAll(PDO::FETCH_ASSOC);
    $totalCod=0.0;$totalItemAmount=0.0;$totalAmount=0.0;
    foreach($rows as $summaryRow){
        $totalCod+=(float)($summaryRow['due']??0);
        $totalItemAmount+=(float)($summaryRow['subtotal']??0);
        $totalAmount+=(float)($summaryRow['total']??0);
    }
    $activeFilterCount=(int)($dateFrom!=='')+(int)($dateTo!=='')+(int)($sellerFilter>0)+(int)($statusFilter!=='');
    page_start('Delivery Challans');
    ?>
    <div class="panel">
      <form method="get" action="<?=e(url('delivery-challans'))?>" class="delivery-filter-form">
        <div class="delivery-filter-date-group">
          <label class="delivery-filter-label">DATE RANGE</label>
          <div class="delivery-filter-date-fields">
            <input class="input" type="date" name="date_from" aria-label="Date from" value="<?=e($dateFrom)?>">
            <span>to</span>
            <input class="input" type="date" name="date_to" aria-label="Date to" value="<?=e($dateTo)?>">
          </div>
        </div>
        <div class="delivery-filter-field">
          <label class="delivery-filter-label" for="deliveryStatusFilter">CHALLAN STATUS</label>
          <select class="input" name="status" id="deliveryStatusFilter">
            <option value="" <?=$statusFilter===''?'selected':''?>>All Challans</option>
            <option value="open" <?=$statusFilter==='open'?'selected':''?>>Open Challan</option>
            <option value="converted" <?=$statusFilter==='converted'?'selected':''?>>Converted</option>
            <option value="cancelled" <?=$statusFilter==='cancelled'?'selected':''?>>Cancelled</option>
          </select>
        </div>
        <div class="delivery-filter-field">
          <label class="delivery-filter-label" for="deliverySellerFilter">SELLER</label>
          <select class="input" name="seller_id" id="deliverySellerFilter">
            <option value="0">All Sellers</option>
            <?php foreach($sellerOptions as $sellerOption): ?>
              <option value="<?=(int)$sellerOption['id']?>" <?=(int)$sellerFilter===(int)$sellerOption['id']?'selected':''?>><?=e($sellerOption['name'])?><?=empty($sellerOption['is_active'])?' (Inactive)':''?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="delivery-filter-field delivery-filter-search-field">
          <label class="delivery-filter-label" for="deliveryChallanSearch">SEARCH</label>
          <input class="input" id="deliveryChallanSearch" name="q" value="<?=e($q)?>" placeholder="type here">
        </div>
        <div class="delivery-filter-actions">
          <button class="btn primary" type="submit">Apply Filter</button>
          <?php if($q!=='' || $activeFilterCount>0): ?><a class="btn" href="<?=e(url('delivery-challans'))?>">Reset</a><?php endif; ?>
          <a class="btn primary delivery-add-challan-btn" href="<?=e(url('delivery-challan-new'))?>">⊕ Add Challan</a>
        </div>
      </form>
      <div class="delivery-filter-result-count"><?=count($rows)?> challan<?=count($rows)===1?'':'s'?> found<?=($q!==''||$activeFilterCount>0)?' with selected filters':''?></div>
      <div class="delivery-filter-totals" aria-live="polite">
        <div class="delivery-filter-total-card"><span>Total COD</span><strong><?=e(money($totalCod))?></strong></div>
        <div class="delivery-filter-total-card"><span>Total Item Amount</span><strong><?=e(money($totalItemAmount))?></strong></div>
        <div class="delivery-filter-total-card delivery-filter-total-grand"><span>Total Amount</span><strong><?=e(money($totalAmount))?></strong></div>
      </div>
      <div class="table-wrap"><table class="delivery-challan-list-table"><thead><tr><th>DATE</th><th>PARTY</th><th>CHALLAN</th><th>AMOUNT</th><th>STATUS</th><th>ACTION</th></tr></thead><tbody>
      <?php foreach($rows as $r): $converted=!empty($r['sale_id']) || strtolower((string)($r['status']??''))==='converted'; $cancelled=strtolower((string)($r['status']??''))==='cancelled'; ?>
      <tr>
        <td class="delivery-challan-date-cell">
          <?php if(!empty($r['txn_date'])): $dcDateTimestamp=strtotime((string)$r['txn_date']); $dcTimeTimestamp=strtotime((string)($r['created_at']??$r['txn_date'])); ?>
            <span class="delivery-challan-time"><?=e(date('h:i A',$dcTimeTimestamp))?></span>
            <span class="delivery-challan-date"><?=e(date('d/m/Y',$dcDateTimestamp))?></span>
          <?php else: ?>—<?php endif; ?>
        </td>
        <td class="delivery-challan-party-cell">
          <strong><?=e($r['party_name']??'')?></strong>
          <?php if(trim((string)($r['party_phone']??''))!==''): ?><small><?=e((string)$r['party_phone'])?></small><?php endif; ?>
        </td>
        <td class="delivery-challan-number-cell">
          <strong><?=e($r['document_no'])?></strong>
          <small>COD: <?=e(money((float)($r['due']??0)))?></small>
        </td>
        <td class="delivery-challan-amount-cell">
          <div class="delivery-challan-amount-line delivery-challan-item-amount">
            <span>TIA =</span><strong><?=e(money((float)($r['subtotal']??0)))?></strong>
          </div>
          <div class="delivery-challan-amount-line delivery-challan-grand-amount">
            <span>TA =</span><strong><?=e(money((float)$r['total']))?></strong>
          </div>
        </td>
        <td class="delivery-challan-status-cell">
          <span class="status <?=$converted?'paid':($cancelled?'delivery-challan-status-cancelled':'open')?>"><?=e($converted?'Converted':($cancelled?'Cancelled':ucfirst((string)$r['status'])))?></span>
          <small><?=trim((string)($r['seller_name']??''))!==''?'Seller: '.e((string)$r['seller_name']):'Seller: —'?></small>
        </td>
        <td class="action"><div style="display:flex;align-items:center;gap:6px;justify-content:flex-end">
          <?php if(!$converted && !$cancelled):?><a class="btn small-btn" href="<?=e(url('delivery-challans?convert='.(int)$r['id']))?>" onclick="return confirm('Convert this Delivery Challan to Sale?')">CONVERT TO SALE</a><?php elseif(!empty($r['sale_id'])):?><a class="btn small-btn" href="<?=e(url('sales?view='.(int)$r['sale_id']))?>">VIEW SALE</a><?php endif; ?>
          <a class="btn small-btn" href="<?=e(url($cancelled?'delivery-challan-new?dc_print_view='.(int)$r['id']:'delivery-challan-new?edit='.(int)$r['id']))?>"><?=$cancelled?'View':'View/Edit'?></a>
          <button type="button" class="dots" aria-label="Actions">⋮</button>
          <div class="row-menu">
            <a href="<?=e(url($cancelled?'delivery-challan-new?dc_print_view='.(int)$r['id']:'delivery-challan-new?edit='.(int)$r['id']))?>"><?=$cancelled?'View':'View/Edit'?></a>
            <?php if(!$converted && !$cancelled):?><a href="<?=e(url('delivery-challan-new?duplicate='.(int)$r['id']))?>">Duplicate</a><?php endif;?>
            <?php if(!$converted):?>
              <form method="post" onsubmit="return confirm('Delete this Delivery Challan? It will move to Recycle Bin.')"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="delete_document"><input type="hidden" name="transaction_id" value="<?=$r['id']?>"><button type="submit">Delete</button></form>
              <?php if(!$cancelled):?><form method="post" onsubmit="return confirm('Cancel this Delivery Challan? It will remain in history. Any advance payment already received will not be refunded automatically.')"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="cancel_document"><input type="hidden" name="transaction_id" value="<?=$r['id']?>"><button type="submit">Cancel Challan</button></form><?php endif;?>
            <?php else:?><span style="display:block;padding:9px 12px;color:#9ca3af">Delete unavailable</span><?php endif;?>
            <a href="<?=e(url('delivery-challan-new?view='.(int)$r['id'].'&print=1'))?>">Open PDF</a><a href="<?=e(url('delivery-challan-new?dc_print_view='.(int)$r['id']))?>">Preview</a><a href="<?=e(url('delivery-challan-new?view='.(int)$r['id'].'&print=1'))?>">Print</a>
          </div>
        </div></td>
      </tr>
      <?php endforeach; if(!$rows):?><tr><td colspan="6" class="subtle">No Delivery Challans found.</td></tr><?php endif; ?></tbody></table></div>
    </div>
    <style>
.delivery-add-challan-btn{white-space:nowrap;flex:0 0 auto}
.delivery-filter-form{width:100%;box-sizing:border-box;display:grid;grid-template-columns:minmax(205px,1.25fr) minmax(130px,.8fr) minmax(130px,.8fr) minmax(150px,.95fr) max-content;gap:8px;align-items:end;padding:14px 0 10px;border-top:1px solid #edf1f5;border-bottom:1px solid #edf1f5}
.delivery-filter-field,.delivery-filter-date-group{min-width:0;max-width:100%;display:flex;flex-direction:column;gap:6px}
.delivery-filter-label{font-size:10px;font-weight:800;letter-spacing:.04em;color:#64748b}
.delivery-filter-date-fields{display:flex;align-items:center;gap:5px;min-width:0;max-width:100%}
.delivery-filter-date-fields .input{box-sizing:border-box;min-width:0;width:0;flex:1 1 0}
.delivery-filter-date-fields span{flex:0 0 auto;font-size:10px;color:#8491a1}
.delivery-filter-field .input{box-sizing:border-box;width:100%;min-width:0;max-width:100%}
.delivery-filter-actions{min-width:0;display:flex;align-items:center;justify-content:flex-end;gap:5px;flex-wrap:nowrap}
.delivery-filter-actions .btn{box-sizing:border-box;flex:0 0 auto;white-space:nowrap;padding-left:9px;padding-right:9px;font-size:12px}
.delivery-filter-result-count{font-size:11px;color:#8491a1;padding:9px 0 2px}
@media(max-width:1100px){.delivery-filter-form{grid-template-columns:repeat(2,minmax(0,1fr))}.delivery-filter-date-group{grid-column:1/2}.delivery-filter-actions{grid-column:1/-1;justify-content:flex-start}}
@media(max-width:700px){.delivery-filter-form{grid-template-columns:1fr}.delivery-filter-date-group,.delivery-filter-actions{grid-column:auto}.delivery-filter-actions{justify-content:flex-start;flex-wrap:wrap}.delivery-filter-date-fields{flex-wrap:nowrap}.delivery-filter-result-count{padding-top:10px}.delivery-challan-list-table{min-width:760px}}
.delivery-challan-list-table .delivery-challan-date-cell,
.delivery-challan-list-table .delivery-challan-number-cell,
.delivery-challan-list-table .delivery-challan-status-cell{vertical-align:middle}
.delivery-challan-date-cell .delivery-challan-time,
.delivery-challan-date-cell .delivery-challan-date,
.delivery-challan-number-cell small,
.delivery-challan-status-cell small{display:block}
.delivery-challan-date-cell .delivery-challan-time{font-size:12px;font-weight:600;color:#334155;line-height:1.35;white-space:nowrap}
.delivery-challan-date-cell .delivery-challan-date{font-size:12px;color:#64748b;line-height:1.35;white-space:nowrap;margin-top:2px}
.delivery-challan-party-cell strong{display:block}
.delivery-challan-party-cell small{display:block;color:#64748b;margin-top:4px;white-space:nowrap}
.delivery-challan-number-cell strong{display:block;font-size:13px;font-weight:600;color:#253247;white-space:nowrap}
.delivery-challan-number-cell small{font-size:12px;color:#64748b;margin-top:4px;white-space:nowrap}
.delivery-challan-status-cell .status{display:inline-flex}
.delivery-challan-status-cell small{font-size:12px;color:#64748b;margin-top:4px;white-space:nowrap}
.delivery-filter-totals{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin:10px 0 14px}
.delivery-filter-total-card{display:flex;flex-direction:column;gap:6px;min-width:0;padding:11px 13px;border:1px solid #e4eaf0;border-radius:8px;background:#fff}
.delivery-filter-total-card span{font-size:11px;font-weight:600;color:#718096}
.delivery-filter-total-card strong{font-size:17px;line-height:1.25;color:#169b70;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-variant-numeric:tabular-nums}
.delivery-filter-total-grand{background:#f8fafc;border-color:#d9e2ec}
.delivery-filter-total-grand strong{color:#1f2937}
.delivery-challan-amount-cell{min-width:150px;vertical-align:middle}
.delivery-challan-amount-line{display:flex;align-items:baseline;justify-content:flex-start;gap:5px;white-space:nowrap;line-height:1.35}
.delivery-challan-amount-line span,.delivery-challan-amount-line strong{display:inline!important;margin:0!important;white-space:nowrap}
.delivery-challan-item-amount{font-size:14px;color:#475569;font-weight:600}
.delivery-challan-item-amount span,.delivery-challan-item-amount strong{font-size:14px;color:#169b70}
.delivery-challan-grand-amount{margin-top:4px;font-size:12px;color:#64748b}

@media(max-width:700px){.delivery-filter-totals{grid-template-columns:1fr}.delivery-filter-total-card{padding:10px 12px}.delivery-filter-total-card strong{font-size:16px}} 
@media(max-width:700px){.delivery-list-search{flex-wrap:wrap}.delivery-list-search .input{flex:1 1 100%}.delivery-challan-list-table{min-width:760px}}
.action{position:relative}.delivery-challan-status-cancelled{background:#fee2e2;color:#b91c1c;border:1px solid #fecaca}.row-menu{position:absolute;right:0;top:38px;display:none;background:#fff;border:1px solid #d8dee8;box-shadow:0 8px 20px rgba(0,0,0,.12);z-index:20;min-width:150px}.row-menu.show{display:block}.row-menu a{display:block;padding:9px 12px;white-space:nowrap}.row-menu a:hover{background:#f3f6fa}.row-menu form{margin:0}.row-menu form button{display:block;width:100%;border:0;background:#fff;text-align:left;padding:9px 12px;font:inherit;color:#dc2626;cursor:pointer}.row-menu form button:hover{background:#fef2f2}</style>
    <?php page_end();exit;
}

if($route==='delivery-challan-new'){delivery_challan_new();exit;}
if($route==='product-requests'){product_requests_list();exit;}
if($route==='product-request-new'){product_request_new();exit;}

if($route==='quotations'){document_module('quotation','Estimate / Quotation','QT-','Customer',['sale_order']);exit;}
if($route==='sale-order'){document_module('sale_order','Sale Order','SO-','Customer',['delivery_challan']);exit;}
if($route==='purchase-order'){document_module('purchase_order','Purchase Order','PO-','Supplier',['purchase']);exit;}
if($route==='purchase_order'){redirect('purchase-order');}







