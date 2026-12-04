<?php
/* sense modular v1 route module extracted from the current public/index.php master. */
if(in_array($route,['sale-new','purchase-new'],true)){
    $u=require_login();
    page_start($route==='sale-new'?'Sale':'Purchase');
    $isSale=$route==='sale-new'; $cid=(int)$u['company_id']; $pdo=db(); ensure_bundle_schema(); $showProductWeight=$isSale && setting('enable_product_weight','1',$cid)==='1';
    try { $cols=$pdo->query('SHOW COLUMNS FROM transaction_items')->fetchAll(PDO::FETCH_COLUMN,0); foreach(['item_description'=>'TEXT NULL','item_warranty'=>'VARCHAR(255) NULL','item_weight_grams'=>'DECIMAL(14,4) NOT NULL DEFAULT 0'] as $c=>$def){if(!in_array($c,$cols,true))$pdo->exec('ALTER TABLE transaction_items ADD COLUMN `'.$c.'` '.$def);} } catch(Throwable $e) { error_log('transaction item metadata schema: '.$e->getMessage()); }
    try{$itemCols=$pdo->query('SHOW COLUMNS FROM items')->fetchAll(PDO::FETCH_COLUMN,0);foreach(['weight_value'=>'DECIMAL(12,4) NULL','weight_unit'=>"VARCHAR(2) NOT NULL DEFAULT 'g'"] as $c=>$def){if(!in_array($c,$itemCols,true))$pdo->exec('ALTER TABLE items ADD COLUMN `'.$c.'` '.$def);}}catch(Throwable $e){error_log('transaction item weight schema: '.$e->getMessage());}
    $type=$isSale?'sale':'purchase'; $prefix=$isSale?'SI-':'PB-';
    $editId=(int)($_GET['edit']??0);
    $editTx=null; $editLines=[]; $editPayments=[]; $serialMap=[];
    if($editId>0){
        $st=db()->prepare('SELECT t.*,p.name party_name,p.phone party_phone,cu.name created_by_name FROM transactions t LEFT JOIN parties p ON p.id=t.party_id LEFT JOIN users cu ON cu.id=t.created_by AND cu.company_id=t.company_id WHERE t.id=? AND t.company_id=? AND t.txn_type=? AND t.deleted_at IS NULL LIMIT 1');
        $st->execute([$editId,$cid,$type]); $editTx=$st->fetch();
        if(!$editTx){http_response_code(404);echo '<div class="panel"><h1>'.e($isSale?'Sale transaction not found':'Purchase transaction not found').'</h1></div>';page_end();exit;}
        $st=db()->prepare('SELECT ti.*,i.item_type,i.serial_tracked,i.description item_master_description,i.warranty item_master_warranty,i.location item_master_location,i.item_note item_master_note,u.symbol unit_symbol FROM transaction_items ti JOIN items i ON i.id=ti.item_id LEFT JOIN units u ON u.id=i.unit_id WHERE ti.transaction_id=? ORDER BY ti.id');
        $st->execute([$editId]); $editLines=$st->fetchAll();
        $serialMap=[]; $ss=$pdo->prepare('SELECT tis.transaction_item_id,isx.serial_number FROM transaction_item_serials tis JOIN item_serials isx ON isx.id=tis.serial_id WHERE tis.transaction_id=? AND tis.company_id=? ORDER BY tis.id');$ss->execute([$editId,$cid]);foreach($ss->fetchAll() as $sr){$serialMap[(int)$sr['transaction_item_id']][]=(string)$sr['serial_number'];}
        $st=db()->prepare('SELECT * FROM payment_lines WHERE transaction_id=? ORDER BY id');
        $st->execute([$editId]); $editPayments=$st->fetchAll();
    }
    $parties=db()->prepare('SELECT id,name,phone,party_type FROM parties WHERE company_id=? AND EXISTS(SELECT 1 FROM party_roles pr WHERE pr.party_id=parties.id AND pr.role IN (?,?,?)) ORDER BY name');
    $parties->execute([$cid,'customer','both','supplier']); $partyRows=$parties->fetchAll();
    $items=get_items($cid);
    $sellerData=$isSale?company_seller_options_v250($pdo,$cid,$u,(int)($editTx['seller_id']??0)):['rows'=>[],'default_id'=>0];
    $sellerRows=$sellerData['rows'];
    $defaultSellerId=(int)$sellerData['default_id'];
    $selectedSellerId=(int)($editTx['seller_id']??$defaultSellerId);
    if($selectedSellerId<=0)$selectedSellerId=$defaultSellerId;
    $itemMetaById=[]; foreach($items as $it0){$itemMetaById[(int)$it0['id']]=$it0;}
    $banks=db()->prepare('SELECT id,name,bank_name,account_number FROM bank_accounts WHERE company_id=? AND active=1 ORDER BY name'); $banks->execute([$cid]); $bankRows=$banks->fetchAll();
    $formRestore=[];
    if(!$isSale && !$editTx && (string)($_GET['restore']??'')==='1'){
        $saved=$_SESSION['transaction_form_restore']??null;
        if(is_array($saved) && (int)($saved['company_id']??0)===$cid && ($saved['type']??'')==='purchase' && is_array($saved['payload']??null)){
            $formRestore=$saved['payload'];
        }
        unset($_SESSION['transaction_form_restore']);
    }
    $restorePartyId=(int)($formRestore['party_id']??($editTx['party_id']??0));
    $restorePartyName=(string)($editTx['party_name']??'');
    $restorePartyPhone=(string)($editTx['party_phone']??'');
    if($restorePartyId>0 && !$editTx){
        try{$rps=$pdo->prepare('SELECT name,phone FROM parties WHERE id=? AND company_id=? AND deleted_at IS NULL LIMIT 1');$rps->execute([$restorePartyId,$cid]);$rpr=$rps->fetch();if($rpr){$restorePartyName=(string)$rpr['name'];$restorePartyPhone=(string)($rpr['phone']??'');}}catch(Throwable $e){}
    }
    $pageHeading=$editTx?($isSale?'Edit Sale Invoice':'Edit Purchase Bill'):($isSale?'Sale':'Purchase');
    $pageSub=$editTx?('Edit '.($isSale?'Sales Invoice':'Purchase Bill').' '.$editTx['document_no']):($isSale?'Create Sales Invoice':'Create Purchase Bill');
    $rows=$editLines ?: [null];
    if($formRestore){
        $restoreItems=(array)($formRestore['item_id']??[]);
        $restoreQtys=(array)($formRestore['qty']??[]);
        $restorePrices=(array)($formRestore['price']??[]);
        $restoreDiscounts=(array)($formRestore['discount']??[]);
        $restoreDescriptions=(array)($formRestore['item_description']??[]);
        $restoreWarranties=(array)($formRestore['item_warranty']??[]);
        $restoreSerials=(array)($formRestore['serial_numbers']??[]);
        $restoreRowKeys=(array)($formRestore['bundle_row_key']??[]);
        $restoreParentKeys=(array)($formRestore['bundle_parent_key']??[]);
        $restoreChildFlags=(array)($formRestore['bundle_child']??[]);
        $restoreCount=max(count($restoreItems),count($restoreQtys),count($restorePrices),1);
        $rows=[];
        for($ri=0;$ri<$restoreCount;$ri++){
            $rows[]=[
                'id'=>0,
                'item_id'=>(int)($restoreItems[$ri]??0),
                'qty'=>(float)($restoreQtys[$ri]??1),
                'unit_price'=>(float)($restorePrices[$ri]??0),
                'discount'=>(float)($restoreDiscounts[$ri]??0),
                'item_description'=>(string)($restoreDescriptions[$ri]??''),
                'item_warranty'=>(string)($restoreWarranties[$ri]??''),
                'serial_numbers'=>preg_split('/\r?\n/',(string)($restoreSerials[$ri]??''))?:[],
                'bundle_row_key'=>(string)($restoreRowKeys[$ri]??('restore-row-'.$ri.'-'.bin2hex(random_bytes(3)))),
                'bundle_parent_key'=>(string)($restoreParentKeys[$ri]??''),
                'bundle_child'=>(int)($restoreChildFlags[$ri]??0)
            ];
        }
    }
    $bundleMapTxn=bundle_map_for_company($pdo,$cid);
    $payRows=$editPayments ?: [null];
    if($formRestore){
        $payRows=[];
        $restoreMethods=(array)($formRestore['pay_method']??[]);
        $restoreAmounts=(array)($formRestore['pay_amount']??[]);
        $restoreRefs=(array)($formRestore['pay_ref']??[]);
        $restoreChequeDates=(array)($formRestore['pay_cheque_date']??[]);
        $n=max(count($restoreMethods),count($restoreAmounts),count($restoreRefs),1);
        for($pi=0;$pi<$n;$pi++)$payRows[]=['method'=>(string)($restoreMethods[$pi]??'cash'),'amount'=>(float)($restoreAmounts[$pi]??0),'reference_no'=>(string)($restoreRefs[$pi]??''),'cheque_date'=>(string)($restoreChequeDates[$pi]??''),'account_name'=>''];
    }
?>
<script>
document.body.dataset.txntype=<?=json_encode($type)?>;
window.SutoProductWeightEnabled=<?= $showProductWeight?'true':'false' ?>;
window.SutoTxnBundleMap=<?=json_encode($bundleMapTxn,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?>;
</script>
<form id="txnForm" class="transaction-form sense-transaction-entry txn-compact <?= $isSale ? 'sale-invoice-ui' : 'purchase-entry-form' ?>" method="post" action="<?=e(url('transaction-save'))?>" onsubmit="return validateTransactionForm()">
<input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="txn_type" value="<?=$type?>"><?php if($editTx):?><input type="hidden" name="transaction_id" value="<?=$editTx['id']?>"><?php endif; ?>
<div class="panel">
  <div class="entry-top <?= $isSale?'sale-entry-top':'purchase-entry-top' ?>">
    <div class="<?= $isSale?'sale-customer-column':'purchase-supplier-column' ?>">
      <?php party_search_field($isSale?'Customer':'Supplier',$isSale?'customer':'supplier',$restorePartyId,$restorePartyName,$restorePartyPhone,$isSale?false:true); ?>
      <?php if($isSale): ?>
        <div class="subtle sale-customer-hint">Customer optional for Cash Sale</div>
      <?php else: ?>
        <div class="subtle purchase-supplier-hint">BDT · Negative stock allowed</div>
      <?php endif; ?>
    </div>
    <?php if($isSale): ?>
      <div class="sale-add-party-slot"><button type="button" class="btn small-btn" onclick="senseOpenInlinePartyModal('customer')">+ Add Party</button></div>
    <?php else: ?>
      <div class="purchase-add-party-slot"><button type="button" class="btn small-btn" onclick="senseOpenInlinePartyModal('supplier')">+ Add Party</button></div>
    <?php endif; ?>
    <div class="entry-right <?= $isSale?'sale-invoice-meta':'purchase-invoice-meta' ?>">
      <div class="form-group"><label><?=$isSale?'Invoice':'Bill'?> Number</label><input name="document_no" value="<?=e((string)($formRestore['document_no']??($editTx['document_no']??'')))?>" placeholder="Auto: <?=$prefix?>01"></div>
      <div class="form-group"><label><?=$isSale?'Invoice':'Bill'?> Date*</label><?php $editDateTime=(!empty($editTx['txn_date']))?date('Y-m-d\TH:i',strtotime((string)$editTx['txn_date'])):date('Y-m-d\TH:i'); ?><input type="<?= $isSale?'datetime-local':'date' ?>" name="txn_date" value="<?=e((string)($formRestore['txn_date']??($isSale?$editDateTime:($editTx['txn_date']??date('Y-m-d')))))?>" required></div>

    </div>
  </div>
  <div class="entry-table">
    <table><thead><tr><th class="txn-head-index">#</th><th>ITEM</th><th>QTY</th><th>UNIT</th><th>PRICE/UNIT</th><th>DISCOUNT</th><th>AMOUNT</th></tr></thead>
    <tbody id="entryRows">
<?php foreach($rows as $ri=>$r): $rid=(int)($r['item_id']??0); $rv=(float)($r['qty']??1); $rp=(float)($r['unit_price']??0); $rd=(float)($r['discount']??0); $meta=$rid&&isset($itemMetaById[$rid])?$itemMetaById[$rid]:[]; $bundleChildId=(int)($r['bundle_parent_transaction_item_id']??0); $bundleRowKey=isset($r['bundle_row_key'])?(string)$r['bundle_row_key']:($r?'tx-ti-'.(int)$r['id']:'new-row-'.bin2hex(random_bytes(4))); $bundleParentKey=isset($r['bundle_parent_key'])?(string)$r['bundle_parent_key']:($bundleChildId>0?'tx-ti-'.$bundleChildId:''); $isBundleChild=isset($r['bundle_child'])?(int)$r['bundle_child']===1:$bundleChildId>0; $lineDesc=trim((string)($r['item_description']??'')); if($lineDesc==='')$lineDesc=trim((string)($r['item_master_description']??($meta['description']??''))); $lineWarranty=trim((string)($r['item_warranty']??'')); if($lineWarranty==='')$lineWarranty=trim((string)($r['item_master_warranty']??($meta['warranty']??''))); $unitWeightGrams=(float)($r['item_weight_grams']??0); if(($r['item_type']??($meta['item_type']??'product'))==='service')$unitWeightGrams=0; ?>
      <tr class="sale-row <?= $isBundleChild?'bundle-child-row':'' ?>" data-bundle-child="<?= $isBundleChild?'1':'0' ?>" data-bundle-parent-key="<?=e($bundleParentKey)?>" data-bundle-row-key="<?=e($bundleRowKey)?>" data-weight-grams="<?=e((string)$unitWeightGrams)?>"><td class="txn-row-index-cell"><span class="txn-row-number"><?=($ri+1)?></span><?php if($isSale):?><button type="button" class="txn-row-remove-btn" onclick="removeRow(this)" aria-label="Remove row" title="Remove row">×</button><?php else:?><button type="button" class="txn-action-btn txn-copy-btn txn-row-copy-btn" onclick="duplicateTxnRow(this)" aria-label="Duplicate item" title="Duplicate item">⧉</button><button type="button" class="txn-action-btn txn-delete-btn txn-row-remove-btn" onclick="removeRow(this)" aria-label="Remove row" title="Remove row">×</button><?php endif;?></td><td><input type="hidden" name="bundle_row_key[]" value="<?=e($bundleRowKey)?>"><input type="hidden" name="bundle_parent_key[]" value="<?=e($bundleParentKey)?>"><input type="hidden" name="bundle_child[]" value="<?= $isBundleChild?'1':'0' ?>"><div class="item-picker-cell"><?php if($isBundleChild): ?><div class="bundle-child-label"><span>└─ <strong><?=e($r['item_name']??($meta['name']??''))?></strong></span></div><input type="hidden" name="item_id[]" value="<?=((int)$rid)?>"><input type="hidden" name="item_description[]" value="<?=e($lineDesc)?>"><input type="hidden" name="item_warranty[]" value="<?=e($lineWarranty)?>"><?php else: ?><?php item_search_field($rid,'','',$isSale?'sale':'purchase'); ?><div class="item-line-meta" style="<?= $rid?'':'display:none' ?>"><div class="item-line-meta-grid"><div><input type="text" class="item-line-description" name="item_description[]" value="<?=e($lineDesc)?>" placeholder="Optional description"></div><div><input type="text" class="item-line-warranty" name="item_warranty[]" value="<?=e($lineWarranty)?>" placeholder="Warranty"></div></div></div><?php endif; ?><button type="button" class="serial-trigger-btn" hidden title="Enter serial numbers">Serial</button><?php if(!$isBundleChild): ?><select class="item-select item-source-select" name="item_id[]" onchange="updatePrice(this)"><option value="">Select item</option><?php foreach($items as $it):?><option value="<?=$it['id']?>" data-sale="<?=$it['sale_price']?>" data-buy="<?=$it['purchase_price']?>" data-unit="<?=e($unitSymbols[(int)($it['unit_id']??0)]??'')?>" data-type="<?=$it['item_type']?>" data-serial-tracked="<?=((int)($it['serial_tracked']??0))?>" data-description="<?=e($it['description']??'')?>" data-warranty="<?=e($it['warranty']??'')?>" data-weight-grams="<?=e((string)(((float)($it['weight_value']??0))*((string)($it['weight_unit']??'g')==='kg'?1000:1)))?>" data-bundle="<?=e(bundle_option_json($bundleMapTxn[(int)$it['id']]??[]))?>" <?=($rid===(int)$it['id'])?'selected':''?>><?=e($it['name'])?></option><?php endforeach;?></select><?php endif; ?><div class="serial-entry-box" hidden data-mode="<?=$type?>"><textarea name="serial_numbers[]" class="serial-number-input" tabindex="-1" aria-hidden="true"><?=e(implode("\n",$serialMap[$r['id']]??($r['serial_numbers']??[])))?></textarea></div></div></td><td class="qty-weight-cell"><div class="qty-weight-stack"><input class="qty" type="number" min="<?= $isBundleChild?'0.001':'1' ?>" step="<?= $isBundleChild?'0.001':'1' ?>" name="qty[]" value="<?=e((string)$rv)?>" <?= $isBundleChild?'readonly':'' ?>><?php if($showProductWeight): ?><input class="item-weight-kg" type="number" min="0" step="0.0001" name="item_weight_kg[]" value="<?=e(number_format(max(0,$unitWeightGrams/1000),4,'.',''))?>" <?=(!$rid || (($r['item_type']??($meta['item_type']??'product'))==='service'))?'readonly':'' ?>><?php endif; ?></div></td><td><span class="unit-label subtle"><?=e($r['unit_symbol']??'—')?></span></td><td><input class="price" type="number" step="<?= $isSale ? '0.0001' : (in_array($type,['delivery_challan','purchase'],true) ? '0.01' : '1') ?>" min="0" name="price[]" value="<?=e((string)$rp)?>"></td><td><input class="line-disc" type="number" step="1" min="0" name="discount[]" value="<?=e((string)$rd)?>"></td><td><input class="amount amount-input" type="number" step="0.01" min="0" name="amount[]" value="<?=e(number_format(max(0,(float)($r['amount']??($rv*$rp-$rd))),2,'.',''))?>" aria-label="Amount"><?php if($showProductWeight): ?><div class="line-weight-total">0 kg</div><?php endif; ?></td></tr>
<?php endforeach; ?>
    </tbody></table>
  </div>
  <div class="entry-actions"><div style="display:flex;gap:8px"><button type="button" class="btn" onclick="addRow('<?=$type?>')">+ Add Row</button><button type="button" class="btn" onclick="senseOpenInlineProductModal('#entryRows','<?=$type?>')">+ Add Product</button></div><div class="sale-entry-totals"><span>Total QTY <strong id="qtyTotal">0</strong></span><?php if($showProductWeight): ?><span><b>Product Weight (kg)</b> <strong id="productWeightTotal">0 kg</strong></span><?php endif; ?><span><b>Items Total</b> <strong id="subTotal"><?=money((float)($editTx['subtotal']??0))?></strong></span></div></div>
  <?php if($isSale): ?>
  <div class="sale-adjustments">
    <div class="form-group"><label>Tax / VAT <span class="subtle">(optional)</span></label><input id="tax" type="number" step="0.01" min="0" name="tax" value="<?=e((string)($formRestore['tax']??($editTx['tax']??0)))?>"></div>
    <div class="form-group"><label>Direct Expense</label><input id="directExpense" type="number" step="0.01" min="0" name="direct_expense" value="<?=e((string)($formRestore['direct_expense']??($editTx['direct_expense']??0)))?>"></div>
    <div class="form-group"><label>Invoice Discount</label><input id="invoiceDiscount" type="number" step="0.01" min="0" name="invoice_discount" value="<?=e((string)($formRestore['invoice_discount']??($editTx['invoice_discount']??0)))?>"></div>
  </div>
  <?php else: ?>
  <div class="grid3">
    <div class="form-group"><label>Invoice Discount</label><input id="invoiceDiscount" type="number" step="0.01" min="0" name="invoice_discount" value="<?=e((string)($editTx['invoice_discount']??0))?>"></div>
    <div class="form-group"><label>Tax / VAT <span class="subtle">(optional)</span></label><input id="tax" type="number" step="0.01" min="0" name="tax" value="<?=e((string)($editTx['tax']??0))?>"></div>
    <div class="form-group"><label>Direct Expense</label><input id="directExpense" type="number" step="0.01" min="0" name="direct_expense" value="<?=e((string)($editTx['direct_expense']??0))?>"></div>
  </div>
  <?php endif; ?>
  <div class="grid2" style="margin-top:12px">
    <div class="seller-description-stack">
      <div class="form-group"><label>Description / Note</label><textarea name="notes" rows="3" placeholder="Add description (5421)"><?=e((string)($formRestore['notes']??($editTx['notes']??'')))?></textarea></div>
      <?php if($isSale)render_company_seller_select_v250($sellerRows,$selectedSellerId,(string)($editTx['created_by_name']??$u['name']??'')); ?>
    </div>
    <div class="payment-box"><div class="panel-head payment-panel-head"><div class="payment-title-wrap"><h2>Payment</h2><?php if($isSale): ?><label class="received-toggle"><input type="checkbox" id="receivedToggle" name="received" value="1" <?=((!empty($formRestore['received'])) || ($editTx && (float)$editTx['due']<=0.009 && (float)$editTx['total']>0))?'checked':''?>> <span>Received</span></label><?php endif; ?></div><span class="subtle">Multiple methods allowed</span></div>
      <div id="paymentRows">
<?php foreach($payRows as $pi=>$pr): $pm=(string)($pr['method']??'cash'); $pa=(float)($pr['amount']??0); ?>
        <div class="payment-line" data-payment-row><select name="pay_method[]" onchange="togglePaymentFields(this)"><?=payment_select_options($bankRows,$pm,(string)($pr['account_name']??''))?></select><input type="date" name="pay_cheque_date[]" class="pay-cheque-date" style="display:none" value="<?=e($pr['cheque_date']??'')?>"><input type="number" min="0" step="0.01" name="pay_amount[]" value="<?=e((string)$pa)?>" placeholder="Amount"><input name="pay_ref[]" value="<?=e($pr['reference_no']??'')?>" placeholder="Reference / Cheque No."><button type="button" class="payment-remove" onclick="removePayment(this)" aria-label="Remove payment">×</button></div>
<?php endforeach; ?>
      </div>
      <button type="button" class="btn" onclick="addPayment()">+ Add Payment</button>
    </div>
  </div>
  <div class="form-footer txn-form-footer">
    <div class="txn-footer-summary">
      <span class="txn-footer-total">Total <b id="grandTotal"><?=money((float)($editTx['total']??0))?></b></span>
      <span>Paid <b id="paidPreview"><?=money((float)($editTx['paid']??0))?></b></span>
      <span>Due <b id="duePreview"><?=money((float)($editTx['due']??0))?></b></span>
    </div>
    <div class="txn-footer-actions">
      <a class="btn" href="<?=e(url($isSale?'sales':'purchase'))?>">Cancel</a>
      <?php if($isSale): ?><button type="submit" name="save_and_print" value="1" class="btn">Save and Print</button><?php endif; ?>
      <button type="submit" class="btn primary"><?= $editTx?'Update':'Save' ?></button>
    </div>
  </div>
</div>
<div id="serialEntryModal" class="serial-entry-modal" data-mode="<?=$type?>" hidden aria-hidden="true">
  <div class="serial-entry-backdrop"></div>
  <div class="serial-entry-dialog" role="dialog" aria-modal="true" aria-labelledby="serialEntryTitle">
    <button type="button" class="serial-entry-x" id="serialModalClose" aria-label="Close">×</button>
    <div class="serial-entry-title" id="serialEntryTitle">Sale Item - Serial No.</div>
    <div class="serial-entry-item" id="serialEntryItemName"></div>
    <div class="serial-entry-sep"></div>
    <div class="serial-entry-label-row"><span>Enter Serial No.:</span><strong id="serialEntryCount">0/0 Entered</strong></div>
    <div class="serial-input-line" id="serialManualInputLine">
      <input type="text" id="serialEntryInput" class="serial-modal-input" placeholder="Enter/Scan" autocomplete="off">
      <button type="button" class="serial-add-btn" id="serialEntryAdd" aria-label="Add serial">✓</button>
    </div>
    <div class="serial-available-wrap" id="serialAvailableWrap">
      <input type="text" id="serialAvailableSearch" class="serial-available-search" placeholder="Search available serial..." autocomplete="off">
      <div class="serial-available-list" id="serialAvailableList"></div>
    </div>
    <div class="serial-entered-list" id="serialEnteredList"></div>
    <div class="serial-entry-help" id="serialEntryHelp"></div>
    <div class="serial-modal-footer"><button type="button" class="btn" id="serialModalCancel">Close</button><button type="button" class="btn primary" id="serialModalSave">Save</button></div>
  </div>
</div>
</form>
<script>
function renumberTxnRows(){document.querySelectorAll('#entryRows .sale-row').forEach(function(r,i){const n=r.querySelector('.txn-row-number');if(n)n.textContent=i+1;});}
function rowHasItem(row){return !!row?.querySelector('.item-select')?.value;}
function removeRow(btn){
  const row=btn?.closest('.sale-row'); const body=document.getElementById('entryRows'); if(!row||!body)return;
  if(row.dataset.bundleChild==='1'){ row.remove(); renumberTxnRows(); if(typeof recalc==='function') recalc(); return; }
  const key=row.querySelector('input[name=\"bundle_row_key[]\"]')?.value||row.dataset.bundleRowKey||'';
  if(key&&typeof removeBundleChildren==='function') removeBundleChildren(key);
  const remaining=[...body.querySelectorAll('.sale-row')].filter(r=>r.dataset.bundleChild!=='1');
  if(remaining.length<=1){
    const r=remaining[0];
    r.querySelectorAll('select').forEach(x=>x.selectedIndex=0);
    r.querySelectorAll('input').forEach(x=>{if(x.classList.contains('qty'))x.value='1';else if(x.classList.contains('item-weight-kg')){x.value='0';x.readOnly=true;}else if(x.classList.contains('price')||x.classList.contains('line-disc'))x.value='0';else if(x.classList.contains('item-search-input'))x.value=''});
    const k=r.querySelector('input[name=\"bundle_row_key[]\"]'); if(k){k.value=makeBundleRowKey();r.dataset.bundleRowKey=k.value;}
    r.querySelector('.item-search-clear')?.style && (r.querySelector('.item-search-clear').style.display='none');
    r.querySelector('.item-selected-summary')?.remove();
    const u=r.querySelector('.unit-label');if(u)u.textContent='—';const a=r.querySelector('.amount');if(a)a.textContent='৳0.00';const lw=r.querySelector('.line-weight-total');if(lw)lw.textContent='0 kg';r.dataset.weightGrams='0';
  }else{row.remove();}
  renumberTxnRows(); if(typeof recalc==='function') recalc();
}
function addRow(type){
  const body=document.getElementById('entryRows'); const first=body?.querySelector('.sale-row:not(.bundle-child-row)'); if(!body||!first)return;
  const clone=first.cloneNode(true);
  clone.querySelectorAll('input').forEach(function(i){
    if(i.classList.contains('qty')) i.value='1';
    else if(i.classList.contains('item-weight-kg')){i.value='0';i.readOnly=true;}
    else if(i.classList.contains('price')||i.classList.contains('line-disc')) i.value='0';
    else if(i.name==='serial_numbers[]') i.value='';
  });
  clone.querySelectorAll('select').forEach(function(s){s.selectedIndex=0;});
  const bundleRowKey=clone.querySelector('input[name=\"bundle_row_key[]\"]'); if(bundleRowKey){bundleRowKey.value=makeBundleRowKey();clone.dataset.bundleRowKey=bundleRowKey.value;}
  const bundleParentKey=clone.querySelector('input[name=\"bundle_parent_key[]\"]'); if(bundleParentKey)bundleParentKey.value='';
  const bundleChild=clone.querySelector('input[name=\"bundle_child[]\"]'); if(bundleChild)bundleChild.value='0'; clone.dataset.bundleChild='0'; clone.dataset.bundleParentKey='';
  const itemSearch=clone.querySelector('.item-search-input'); if(itemSearch)itemSearch.value='';
  const meta=clone.querySelector('.item-line-meta'); if(meta)meta.style.display='none';
  const desc=clone.querySelector('.item-line-description'); if(desc)desc.value='';
  const warranty=clone.querySelector('.item-line-warranty'); if(warranty)warranty.value='';
  const clear=clone.querySelector('.item-search-clear'); if(clear)clear.style.display='none';
  const results=clone.querySelector('.item-search-results'); if(results){results.hidden=true;results.innerHTML='';}
  const unit=clone.querySelector('.unit-label'); if(unit)unit.textContent='—';
  clone.dataset.weightGrams='0';
  const amt=clone.querySelector('.amount'); if(amt)amt.textContent='৳0.00';
  const lineWeight=clone.querySelector('.line-weight-total');if(lineWeight)lineWeight.textContent='0 kg';
  clone.dataset.weightGrams='0';
  body.appendChild(clone); renumberTxnRows();
  if(typeof bindEntryRow==='function') bindEntryRow(clone);
  if(typeof window.SutoInitItemSearch==='function') window.SutoInitItemSearch(clone);
  if(typeof recalc==='function') recalc();
}
function duplicateTxnRow(btn){
  const row=btn?.closest('.sale-row');
  const body=document.getElementById('entryRows');
  if(!row||!body||row.dataset.bundleChild==='1')return;
  const clone=row.cloneNode(true);
  const key=clone.querySelector('input[name="bundle_row_key[]"]');
  if(key){key.value=makeBundleRowKey();clone.dataset.bundleRowKey=key.value;}
  const parent=clone.querySelector('input[name="bundle_parent_key[]"]');
  if(parent)parent.value='';
  const child=clone.querySelector('input[name="bundle_child[]"]');
  if(child)child.value='0';
  clone.dataset.bundleChild='0';clone.dataset.bundleParentKey='';
  clone.querySelectorAll('.item-search-results').forEach(function(x){x.hidden=true;x.innerHTML='';});
  clone.querySelectorAll('.item-live-search').forEach(function(x){x.dataset.itemSearchBound='';x.removeAttribute('data-item-search-bound');});
  body.insertBefore(clone,row.nextSibling);
  renumberTxnRows();
  if(typeof bindEntryRow==='function')bindEntryRow(clone);
  if(typeof window.SutoInitItemSearch==='function')window.SutoInitItemSearch(clone);
  const sel=clone.querySelector('.item-select');
  if(sel&&sel.value&&typeof updatePrice==='function'){try{updatePrice(sel);}catch(_){}}
  if(typeof recalc==='function')recalc();
}
</script><style id="sale-invoice-ui-v2">
.sale-invoice-page-title{margin:10px 0 8px!important;padding:10px 12px!important;border:1px solid #e2e8f0!important;border-radius:12px!important;background:#fff!important;box-shadow:0 2px 8px rgba(15,23,42,.06)!important;min-height:58px}
.sale-invoice-page-title .sale-invoice-title-main{display:flex;align-items:center;gap:11px;min-width:0}
.sale-invoice-title-icon{display:none;width:40px;height:40px;border-radius:8px;display:flex;align-items:center;justify-content:center;background:#1686ea;color:#fff;box-shadow:inset 0 -1px 0 rgba(0,0,0,.08);flex:0 0 40px}
.sale-invoice-page-title .sale-invoice-title-icon{display:flex}.sale-invoice-page-title h1{font-size:18px;line-height:1.15;margin:0;color:#142033;font-weight:700}
.sale-invoice-page-title p{margin:2px 0 0;color:#7a8798;font-size:10.5px}
.sale-invoice-page-title .sale-back-btn{height:34px!important;padding:0 13px!important;display:inline-flex;align-items:center;gap:7px;border:1px solid #d8e1ec!important;background:#fff!important;border-radius:9px!important;color:#243247!important;box-shadow:none!important;font-size:12px!important;font-weight:600!important}
.sale-invoice-page-title .sale-back-btn:hover{background:#f7fbff!important;border-color:#c8d7e8!important}

.sale-invoice-ui{max-width:none!important}
.sale-invoice-ui>.panel{border:1px solid #e0e7f0!important;border-radius:12px!important;box-shadow:0 2px 10px rgba(15,23,42,.05)!important;background:#fff!important;padding:10px 10px 0!important}
.sale-invoice-ui .entry-top{display:grid!important;grid-template-columns:minmax(0,1fr) 170px 190px!important;gap:10px!important;align-items:start!important;padding:0 1px 8px!important}
.sale-invoice-ui .entry-top>div:first-child{min-width:0}
.sale-invoice-ui .entry-top .form-group{margin:0!important}
.sale-invoice-ui .entry-top label{font-size:9.5px!important;font-weight:600!important;color:#627189!important;margin-bottom:4px!important}
.sale-invoice-ui .entry-top input,.sale-invoice-ui .entry-top select{height:34px!important;border:1px solid #cfd9e5!important;border-radius:7px!important;background:#fff!important;color:#253347!important;font-size:12px!important;box-shadow:none!important}
.sale-invoice-ui .party-search-wrap .party-search-input{height:34px!important}
.sale-invoice-ui .subtle[style*="margin-top:6px"]{margin-top:4px!important;font-size:9.5px!important}
.sale-invoice-ui .subtle[style*="margin-top:6px"] .btn{height:25px!important;padding:0 9px!important;font-size:10px!important;border-radius:7px!important}

.sale-invoice-ui .entry-table,
.sale-invoice-ui .entry-table table,
.sale-invoice-ui .entry-table th,
.sale-invoice-ui .entry-table td{box-sizing:border-box!important}
.sale-invoice-ui .entry-table{width:100%!important;overflow:hidden!important}
.sale-invoice-ui .entry-table table{width:100%!important;max-width:100%!important;table-layout:fixed!important}
.sale-invoice-ui .entry-table th:nth-child(1),.sale-invoice-ui .entry-table td:nth-child(1){width:4%!important}
.sale-invoice-ui .entry-table th:nth-child(2),.sale-invoice-ui .entry-table td:nth-child(2){width:38%!important}
.sale-invoice-ui .entry-table th:nth-child(3),.sale-invoice-ui .entry-table td:nth-child(3){width:8%!important}
.sale-invoice-ui .entry-table th:nth-child(4),.sale-invoice-ui .entry-table td:nth-child(4){width:8%!important}
.sale-invoice-ui .entry-table th:nth-child(5),.sale-invoice-ui .entry-table td:nth-child(5){width:13%!important}
.sale-invoice-ui .entry-table th:nth-child(6),.sale-invoice-ui .entry-table td:nth-child(6){width:12%!important}
.sale-invoice-ui .entry-table th:nth-child(7),.sale-invoice-ui .entry-table td:nth-child(7){width:10%!important}
.sale-invoice-ui .entry-table th:nth-child(8),.sale-invoice-ui .entry-table td:nth-child(8){width:7%!important}
.sale-invoice-ui .entry-table tbody td{overflow:hidden!important}
.sale-invoice-ui .item-picker-cell{width:100%!important;max-width:100%!important;overflow:hidden!important}
.sale-invoice-ui .item-live-search,.sale-invoice-ui .item-search-wrap{width:100%!important;max-width:100%!important}
.sale-invoice-ui .item-search-input{box-sizing:border-box!important;min-width:0!important;width:100%!important;padding-left:28px!important;padding-right:26px!important;overflow:hidden!important;text-overflow:ellipsis!important;white-space:nowrap!important}
.sale-invoice-ui .item-search-wrap:before{left:9px!important}
.sale-invoice-ui .item-search-wrap:after{right:9px!important}
.sale-invoice-ui .item-line-meta-grid{width:100%!important;min-width:0!important}
.sale-invoice-ui .item-line-meta-grid>div{min-width:0!important}
.sale-invoice-ui .item-line-meta input,.sale-invoice-ui .item-line-meta textarea{box-sizing:border-box!important;min-width:0!important}
.sale-invoice-ui .qty,.sale-invoice-ui .price,.sale-invoice-ui .line-disc{box-sizing:border-box!important;min-width:0!important;max-width:100%!important}
.sale-invoice-ui .amount{box-sizing:border-box!important;width:100%!important;min-width:0!important;max-width:100%!important;padding:0 3px 0 2px!important;overflow:hidden!important;text-overflow:ellipsis!important;white-space:nowrap!important}
.sale-invoice-ui .txn-row-actions-cell{padding-left:4px!important;padding-right:4px!important}
.sale-invoice-ui .txn-action-btn{width:28px!important;height:28px!important;margin:0 1px!important}
.sale-invoice-ui .txn-copy-btn,.sale-invoice-ui .txn-delete-btn{flex:0 0 28px!important}
.sale-invoice-ui .txn-footer-summary{white-space:nowrap!important}
@media(max-width:1000px){
  .sale-invoice-ui .entry-table{overflow-x:auto!important}
  .sale-invoice-ui .entry-table table{min-width:900px!important}
}
.sale-invoice-ui .entry-table{margin-top:2px!important;border:1px solid #dfe6ef!important;border-radius:8px!important;overflow:hidden!important}
.sale-invoice-ui .entry-table table{width:100%!important;table-layout:fixed!important;border-collapse:separate!important;border-spacing:0!important}
.sale-invoice-ui .entry-table thead th{height:31px!important;padding:5px 8px!important;background:#f4f7fb!important;color:#66758a!important;border-bottom:1px solid #dce4ee!important;font-size:9px!important;letter-spacing:.02em!important;font-weight:700!important;text-transform:uppercase!important}
.sale-invoice-ui .entry-table tbody td{padding:5px 7px!important;border-bottom:1px solid #e5ebf2!important;background:#fff!important;vertical-align:top!important}
.sale-invoice-ui .entry-table tbody tr:last-child td{border-bottom:0!important}
.sale-invoice-ui .entry-table th:nth-child(1),.sale-invoice-ui .entry-table td:nth-child(1){width:42px!important}
.sale-invoice-ui .entry-table th:nth-child(2),.sale-invoice-ui .entry-table td:nth-child(2){width:39%!important}
.sale-invoice-ui .entry-table th:nth-child(3),.sale-invoice-ui .entry-table td:nth-child(3){width:9%!important}
.sale-invoice-ui .entry-table th:nth-child(4),.sale-invoice-ui .entry-table td:nth-child(4){width:9%!important}
.sale-invoice-ui .entry-table th:nth-child(5),.sale-invoice-ui .entry-table td:nth-child(5){width:13%!important}
.sale-invoice-ui .entry-table th:nth-child(6),.sale-invoice-ui .entry-table td:nth-child(6){width:13%!important}
.sale-invoice-ui .entry-table th:nth-child(7),.sale-invoice-ui .entry-table td:nth-child(7){width:12%!important}
.sale-invoice-ui .entry-table th:nth-child(8),.sale-invoice-ui .entry-table td:nth-child(8){width:78px!important}
.sale-invoice-ui .txn-row-index-cell{text-align:center!important;vertical-align:middle!important;white-space:nowrap!important;color:#5f6d82!important}
.sale-invoice-ui .txn-drag-handle{display:inline-block;color:#99a6b7;font-size:15px;line-height:1;margin-right:3px;vertical-align:middle}
.sale-invoice-ui .txn-row-number{font-size:11px;font-weight:600;color:#445269;vertical-align:middle}
.sale-invoice-ui .item-picker-cell{min-width:0!important}
.sale-invoice-ui .item-live-search{position:relative!important}
.sale-invoice-ui .item-search-wrap{position:relative!important}
.sale-invoice-ui .item-search-wrap:before{content:none!important;display:none!important}
.sale-invoice-ui .item-search-wrap:after{content:"";position:absolute;right:10px;top:50%;margin-top:-2px;width:6px;height:6px;border-right:1.5px solid #7b899a;border-bottom:1.5px solid #7b899a;transform:translateY(-50%) rotate(45deg);z-index:2;pointer-events:none}
.sale-invoice-ui .item-search-input{height:34px!important;width:100%!important;padding:0 28px!important;border:1px solid #cfd9e5!important;border-radius:7px!important;background:#fff!important;font-size:12px!important;color:#263548!important}
.sale-invoice-ui .item-search-input:focus{border-color:#7db7ea!important;box-shadow:0 0 0 2px rgba(22,134,234,.08)!important;outline:none!important}
.sale-invoice-ui .item-selected-summary{display:none!important}
.sale-invoice-ui .item-search-clear{right:28px!important;font-size:16px!important}
.sale-invoice-ui .item-line-meta{margin-top:4px!important;padding:0!important;border:0!important;background:transparent!important}
.sale-invoice-ui .item-line-meta-grid{gap:5px!important;align-items:center!important}
.sale-invoice-ui .item-line-meta-grid>div:first-child{flex:1 1 auto!important}
.sale-invoice-ui .item-line-meta-grid>div:last-child{flex:0 0 34%!important;width:auto!important}
.sale-invoice-ui .item-line-meta input,.sale-invoice-ui .item-line-meta textarea{height:27px!important;min-height:27px!important;padding:4px 8px!important;border:1px solid #dbe3ed!important;border-radius:6px!important;background:#fff!important;font-size:9.5px!important;color:#536278!important}
.sale-invoice-ui .qty,.sale-invoice-ui .price,.sale-invoice-ui .line-disc,.sale-invoice-ui .item-weight-kg{width:100%!important;min-width:0!important;height:34px!important;padding:0 8px!important;border:1px solid #cfd9e5!important;border-radius:7px!important;background:#fff!important;font-size:11.5px!important;color:#253347!important;box-shadow:none!important}
.sale-invoice-ui .qty-weight-stack{display:flex!important;flex-direction:column!important;gap:3px!important;min-width:0!important}
.sale-invoice-ui .qty-weight-stack .qty{height:32px!important;padding:0 6px!important}
.sale-invoice-ui .qty-weight-stack .item-weight-kg{height:27px!important;padding:0 5px!important;font-size:10.5px!important}
.sale-invoice-ui .qty-weight-stack .item-weight-kg[readonly]{background:#f7f9fc!important;color:#8491a2!important}
.sale-invoice-ui .unit-label{display:flex!important;align-items:center!important;height:34px!important;color:#64748b!important;font-size:11px!important}
.sale-invoice-ui .amount{height:34px!important;display:flex!important;align-items:center!important;justify-content:flex-end!important;font-size:12px!important;font-weight:700!important;color:#26354a!important;white-space:nowrap!important}
.sale-invoice-ui .line-weight-total{margin-top:3px!important;text-align:right!important;font-size:10px!important;line-height:1.2!important;font-weight:600!important;color:#738198!important;white-space:nowrap!important}
.sale-invoice-ui .txn-row-actions-cell{text-align:center!important;vertical-align:middle!important;white-space:nowrap!important}
.sale-invoice-ui .txn-action-btn{width:30px!important;height:30px!important;display:inline-flex!important;align-items:center!important;justify-content:center!important;padding:0!important;margin:0 2px!important;border:1px solid #d6dfeb!important;border-radius:7px!important;background:#fff!important;color:#718096!important;cursor:pointer!important;font-size:15px!important;line-height:1!important}
.sale-invoice-ui .txn-copy-btn:hover{background:#f5f9ff!important;color:#2d6fa8!important;border-color:#bcd7ee!important}
.sale-invoice-ui .txn-delete-btn{font-size:13px!important}
.sale-invoice-ui .txn-delete-btn:hover{background:#fff5f5!important;color:#dc4a4a!important;border-color:#f1c1c1!important}
.sale-invoice-ui .bundle-child-row td{background:#fbfdff!important}
.sale-invoice-ui .bundle-child-label{margin:0!important;height:27px!important;display:flex!important;align-items:center!important;justify-content:space-between!important;gap:8px!important;padding:3px 8px!important;border:1px solid #e5ebf2!important;border-radius:6px!important;background:#fff!important;font-size:9.5px!important}
.sale-invoice-ui .bundle-child-label span:last-child{font-size:8.5px!important;font-weight:800!important;color:#0f8a5a!important}
.sale-invoice-ui .entry-actions{padding:6px 0 4px!important;margin:0!important;display:flex!important;justify-content:space-between!important;align-items:center!important}
.sale-invoice-ui .entry-actions .btn{height:29px!important;padding:0 12px!important;border-radius:7px!important;font-size:10.5px!important}
.sale-invoice-ui .entry-actions>span{font-size:11px!important;color:#738198!important}
.sale-invoice-ui .entry-actions>span strong{font-size:13px!important;color:#29384d!important;margin-left:4px}
.sale-invoice-ui .sale-adjustments{display:grid!important;grid-template-columns:repeat(3,minmax(0,1fr))!important;gap:8px!important;padding:4px 0 4px!important;border-top:1px dashed #dfe6ef!important}
.sale-invoice-ui .sale-adjustments .form-group{margin:0!important}
.sale-invoice-ui .sale-adjustments label{font-size:9px!important;color:#7a8798!important}
.sale-invoice-ui .sale-adjustments input{height:31px!important;border:1px solid #d4deea!important;border-radius:6px!important;font-size:11px!important}
.sale-invoice-ui>.panel>.grid2{gap:10px!important;margin-top:7px!important}
.sale-invoice-ui>.panel>.grid2>div{min-width:0}
.sale-invoice-ui>.panel>.grid2 .form-group label{font-size:9.5px!important;color:#738197!important}
.sale-invoice-ui>.panel>.grid2 textarea{min-height:82px!important;height:82px!important;border:1px solid #d4deea!important;border-radius:8px!important;padding:8px 10px!important;font-size:11px!important;resize:vertical!important}
.sale-invoice-ui .payment-box{border:1px solid #dce5ef!important;border-radius:9px!important;background:#fbfdff!important;padding:9px 10px!important}
.sale-invoice-ui .payment-panel-head{margin-bottom:7px!important}
.sale-invoice-ui .payment-panel-head h2{font-size:12px!important;color:#2a394d!important}
.sale-invoice-ui .payment-panel-head>.subtle{font-size:9px!important}
.sale-invoice-ui .payment-line{grid-template-columns:1.05fr .9fr 1.1fr 32px!important;gap:6px!important;margin-bottom:6px!important}
.sale-invoice-ui .payment-line select,.sale-invoice-ui .payment-line input{height:31px!important;border:1px solid #d4deea!important;border-radius:6px!important;font-size:10.5px!important;padding:0 8px!important}
.sale-invoice-ui .payment-remove{width:29px!important;height:31px!important;border-radius:6px!important}
.sale-invoice-ui .payment-box>.btn{height:28px!important;padding:0 10px!important;font-size:10px!important;border-radius:6px!important}
.sale-invoice-ui .received-toggle{font-size:9px!important;color:#6d7c91!important}
.sale-invoice-ui .received-toggle input{width:auto!important;height:auto!important}
.sale-invoice-ui .txn-form-footer{min-height:58px!important;padding:8px 12px!important;border-top:1px solid #dbe4ee!important;background:rgba(255,255,255,.98)!important;box-shadow:0 -4px 14px rgba(20,33,48,.08)!important}
.sale-invoice-ui .txn-footer-summary{gap:14px!important;font-size:10.5px!important}
.sale-invoice-ui .txn-footer-summary b{font-size:12px!important}
.sale-invoice-ui .txn-footer-summary .txn-footer-total b{font-size:16px!important}
.sale-invoice-ui .txn-footer-actions{gap:6px!important}
.sale-invoice-ui .txn-footer-actions .btn{height:34px!important;padding:0 14px!important;border-radius:8px!important;font-size:10.5px!important}
.sale-invoice-ui .txn-footer-actions .btn.primary{background:#1686ea!important;border-color:#1686ea!important}
.sale-invoice-ui .txn-footer-actions .btn[name="save_and_print"]{background:#f4f8ff!important;border-color:#b9d6f2!important;color:#2470b1!important}
.sale-invoice-ui .txn-form-footer{left:235px!important}
@media(max-width:1180px){.sale-invoice-ui .entry-top{grid-template-columns:minmax(0,1fr) 155px 175px!important}.sale-invoice-ui .txn-form-footer{left:215px!important}}
@media(max-width:850px){.sale-invoice-page-title{margin:6px 0!important}.sale-invoice-ui .entry-top{grid-template-columns:1fr!important}.sale-invoice-ui .sale-adjustments{grid-template-columns:1fr!important}.sale-invoice-ui .txn-form-footer{left:0!important;min-height:86px!important}.sale-invoice-ui .txn-footer-actions{flex-wrap:wrap}.sale-invoice-ui .entry-table{overflow:auto!important}.sale-invoice-ui .entry-table table{min-width:900px!important}}
</style><style>
/* Final sale invoice table alignment override */
.sale-invoice-ui .entry-table table{width:100%!important;table-layout:fixed!important}
.sale-invoice-ui .entry-table th:nth-child(1),.sale-invoice-ui .entry-table td:nth-child(1){width:4%!important}
.sale-invoice-ui .entry-table th:nth-child(2),.sale-invoice-ui .entry-table td:nth-child(2){width:37%!important}
.sale-invoice-ui .entry-table th:nth-child(3),.sale-invoice-ui .entry-table td:nth-child(3){width:8%!important}
.sale-invoice-ui .entry-table th:nth-child(4),.sale-invoice-ui .entry-table td:nth-child(4){width:8%!important}
.sale-invoice-ui .entry-table th:nth-child(5),.sale-invoice-ui .entry-table td:nth-child(5){width:13%!important}
.sale-invoice-ui .entry-table th:nth-child(6),.sale-invoice-ui .entry-table td:nth-child(6){width:12%!important}
.sale-invoice-ui .entry-table th:nth-child(7),.sale-invoice-ui .entry-table td:nth-child(7){width:11%!important;overflow:visible!important}
.sale-invoice-ui .entry-table th:nth-child(8),.sale-invoice-ui .entry-table td:nth-child(8){width:7%!important}
.sale-invoice-ui .entry-table td:nth-child(7) .amount,
.sale-invoice-ui .amount{
  display:block!important;
  width:auto!important;
  min-width:72px!important;
  max-width:none!important;
  height:34px!important;
  line-height:34px!important;
  padding:0 4px!important;
  margin:0!important;
  overflow:visible!important;
  text-overflow:clip!important;
  white-space:nowrap!important;
  text-align:right!important;
  flex:none!important;
  box-sizing:border-box!important;
}
.sale-invoice-ui .txn-row-actions-cell{white-space:nowrap!important;text-align:center!important}
.sale-invoice-ui .txn-action-btn{width:28px!important;height:28px!important;padding:0!important;margin:0 1px!important}

.bundle-child-row{background:#fbfdff}.bundle-child-row td{border-top:0}.bundle-child-label{display:flex;justify-content:flex-start;gap:8px;padding:7px 9px;border:1px solid #e3e9f0;border-radius:6px;background:#f8fbff}.bundle-child-row .row-remove-btn{color:#c0392b}
.item-line-meta{margin-top:6px;padding:6px 7px;border:1px solid #e5ebf2;border-radius:7px;background:#fbfdff}.item-line-meta-grid{display:flex;flex-direction:row;gap:6px;align-items:end;width:100%;flex-wrap:nowrap}.item-line-meta-grid>div{min-width:0}.item-line-meta-grid>div:first-child{flex:1 1 auto;min-width:0}.item-line-meta-grid>div:last-child{flex:0 0 110px;width:110px}.item-line-meta label{display:none}.item-line-meta input,.item-line-meta textarea{width:100%;box-sizing:border-box;border:1px solid #dce4ed;border-radius:5px;background:#fff;color:#334155;padding:5px 6px;font-size:10px;line-height:1.25;min-height:28px}.item-line-meta textarea{resize:vertical;min-height:30px}.item-line-meta input[readonly],.item-line-meta textarea[readonly]{background:#f7f9fc;color:#64748b}.item-line-description{background:#fffef8!important}.item-line-meta input:focus,.item-line-meta textarea:focus{outline:none;border-color:#7aaee8;box-shadow:0 0 0 2px rgba(122,174,232,.12)}
.transaction-form.txn-compact{padding-bottom:78px}
.txn-form-footer{position:fixed!important;left:235px;right:0;bottom:0;z-index:55;margin:0!important;min-height:64px;padding:10px 18px!important;box-shadow:0 -4px 14px rgba(20,33,48,.10);align-items:center;justify-content:flex-end!important;gap:18px}
.txn-footer-summary{display:flex;align-items:center;gap:18px;min-width:0;color:#667385;font-size:12px}
.txn-footer-summary>span{display:inline-flex;align-items:center;gap:5px;white-space:nowrap}
.txn-footer-summary b{color:#27313f;font-size:13px;font-weight:700}
.txn-footer-summary .txn-footer-total{color:#526276}
.txn-footer-summary .txn-footer-total b{font-size:18px}
.txn-footer-actions{display:flex;align-items:center;justify-content:flex-end;gap:8px;margin-left:0;flex:none}
@media(max-width:1180px){
  .txn-form-footer{left:215px}
}
@media(max-width:850px){
  .transaction-form.txn-compact{padding-bottom:118px}
  .txn-form-footer{left:0;right:0;min-height:104px;padding:10px 12px!important;flex-direction:column;align-items:stretch;gap:10px}
  .txn-footer-summary{justify-content:flex-start;gap:14px}
  .txn-footer-actions{width:100%;justify-content:flex-end}
  .txn-footer-actions .btn{flex:0 0 auto}
}
</style><style id="sale-invoice-layout-requested-v1">
/* Sale-only invoice layout requested for row controls, editable amount and totals. */
.sale-invoice-ui .entry-table{overflow-x:auto!important}
.sale-invoice-ui .entry-table table{width:100%!important;min-width:900px!important;table-layout:fixed!important}
.sale-invoice-ui .entry-table th:nth-child(1),.sale-invoice-ui .entry-table td:nth-child(1){width:5%!important;min-width:56px!important}
.sale-invoice-ui .entry-table th:nth-child(2),.sale-invoice-ui .entry-table td:nth-child(2){width:39%!important}
.sale-invoice-ui .entry-table th:nth-child(3),.sale-invoice-ui .entry-table td:nth-child(3){width:8%!important}
.sale-invoice-ui .entry-table th:nth-child(4),.sale-invoice-ui .entry-table td:nth-child(4){width:7%!important}
.sale-invoice-ui .entry-table th:nth-child(5),.sale-invoice-ui .entry-table td:nth-child(5){width:14%!important}
.sale-invoice-ui .entry-table th:nth-child(6),.sale-invoice-ui .entry-table td:nth-child(6){width:12%!important}
.sale-invoice-ui .entry-table th:nth-child(7),.sale-invoice-ui .entry-table td:nth-child(7){width:15%!important}
.sale-invoice-ui .txn-row-index-cell{white-space:nowrap!important;vertical-align:middle!important;text-align:center!important;padding-left:3px!important;padding-right:3px!important}
.sale-invoice-ui .txn-row-remove-btn{display:inline-flex!important;align-items:center!important;justify-content:center!important;vertical-align:middle!important;width:20px!important;height:22px!important;min-width:20px!important;margin-left:4px!important;padding:0!important;border:1px solid #efcaca!important;border-radius:5px!important;background:#fff!important;color:#c33!important;font-size:16px!important;line-height:1!important;cursor:pointer!important}
.sale-invoice-ui .txn-row-remove-btn:hover{background:#fff2f2!important;border-color:#e8aaaa!important}
.sale-invoice-ui .entry-table tbody td,.sale-invoice-ui .entry-table tbody td .unit-label,.sale-invoice-ui .entry-table tbody td .txn-row-number,.sale-invoice-ui .entry-table tbody td .bundle-child-label{font-size:14px!important}
.sale-invoice-ui .entry-table .item-search-input,.sale-invoice-ui .entry-table .qty,.sale-invoice-ui .entry-table .price,.sale-invoice-ui .entry-table .line-disc,.sale-invoice-ui .entry-table .amount-input{font-size:14px!important}
.sale-invoice-ui .entry-table .item-line-meta input,.sale-invoice-ui .entry-table .item-line-meta textarea{font-size:12px!important}
.sale-invoice-ui .entry-table .amount-input{display:block!important;width:100%!important;min-width:0!important;max-width:100%!important;height:34px!important;box-sizing:border-box!important;padding:0 5px!important;text-align:right!important;border:1px solid #cfd9e5!important;border-radius:7px!important;background:#fff!important;color:#26354a!important;font-weight:700!important}
.sale-invoice-ui .sale-entry-totals{display:flex;align-items:center;justify-content:flex-end;gap:20px;white-space:nowrap;color:#738198;font-size:12px!important}
.sale-invoice-ui .sale-entry-totals strong{margin-left:4px;color:#29384d!important;font-size:14px!important}
.sale-invoice-ui .txn-footer-summary{gap:14px!important;font-size:18px!important}
.sale-invoice-ui .txn-footer-summary>span{font-size:18px!important;gap:5px!important}
.sale-invoice-ui .txn-footer-summary b,.sale-invoice-ui .txn-footer-summary .txn-footer-total b{font-size:18px!important}
/* Final visual alignment polish: keep all line-entry controls at the top of each row. */
.sale-invoice-ui .entry-table tbody td{vertical-align:top!important}
.sale-invoice-ui .entry-table tbody td:nth-child(3),
.sale-invoice-ui .entry-table tbody td:nth-child(4),
.sale-invoice-ui .entry-table tbody td:nth-child(5),
.sale-invoice-ui .entry-table tbody td:nth-child(6),
.sale-invoice-ui .entry-table tbody td:nth-child(7){padding-top:7px!important}
.sale-invoice-ui .entry-table .amount-input{margin:0!important;vertical-align:top!important;line-height:normal!important}
.sale-invoice-ui .entry-table .item-line-meta input,
.sale-invoice-ui .entry-table .item-line-meta textarea{font-size:14px!important;line-height:1.2!important;height:30px!important;min-height:30px!important;padding:4px 7px!important}
.sale-invoice-ui .entry-table .item-line-meta-grid{gap:5px!important}
.sale-invoice-ui .entry-table .qty,
.sale-invoice-ui .entry-table .price,
.sale-invoice-ui .entry-table .line-disc,
.sale-invoice-ui .entry-table .amount-input{margin-top:0!important}
.sale-invoice-ui .sale-entry-totals{gap:16px!important;padding:3px 1px 2px}

@media(max-width:850px){
 .sale-invoice-ui .entry-table{overflow:auto!important}
 .sale-invoice-ui .entry-table table{min-width:900px!important}
 .sale-invoice-ui .sale-entry-totals{gap:12px!important;font-size:12px!important}
 .sale-invoice-ui .txn-footer-summary,.sale-invoice-ui .txn-footer-summary>span,.sale-invoice-ui .txn-footer-summary b{font-size:16px!important}
}
/* Match the reference Sale form proportions and status styling. */
@media(min-width:851px){
  body:has(.transaction-form.txn-compact) .sale-invoice-ui .sale-entry-top{
    grid-template-columns:minmax(190px,2fr) minmax(96px,.55fr) minmax(160px,1.3fr) minmax(160px,1fr)!important;
    gap:10px!important;
    align-items:start!important;
  }
  body:has(.transaction-form.txn-compact) .sale-invoice-ui .sale-entry-top>.sale-customer-column{min-width:0!important}
  body:has(.transaction-form.txn-compact) .sale-invoice-ui .sale-entry-top>.entry-right.sale-invoice-meta{display:contents!important}
  body:has(.transaction-form.txn-compact) .sale-invoice-ui .sale-add-party-slot{
    display:flex!important;align-items:flex-start!important;min-width:0!important;padding-top:22px!important;
  }
  body:has(.transaction-form.txn-compact) .sale-invoice-ui .sale-add-party-slot .btn{
    width:100%!important;height:34px!important;min-height:34px!important;padding:0 8px!important;white-space:nowrap!important;
    display:inline-flex!important;align-items:center!important;justify-content:center!important;font-size:12px!important;
  }
}
.sale-invoice-ui .sale-customer-hint{margin-top:3px!important;font-size:10px!important;line-height:1.2!important;color:#8491a2!important}
.sale-invoice-ui .sale-customer-column,.sale-invoice-ui .sale-customer-column .party-live-search{min-width:0!important;width:100%!important}
.sale-invoice-ui .sale-customer-column .party-search-input{width:100%!important;min-width:0!important}
body:has(.transaction-form.txn-compact) .sale-invoice-ui .entry-table table td{
  vertical-align:top!important;
  padding-top:7px!important;
}
body:has(.transaction-form.txn-compact) .sale-invoice-ui .entry-table table td:nth-child(7) .amount-input{
  display:block!important;position:static!important;top:auto!important;transform:none!important;margin:0!important;
  width:100%!important;height:34px!important;vertical-align:top!important;
}
body:has(.transaction-form.txn-compact) .sale-invoice-ui .entry-table table td.txn-row-index-cell{
  display:flex!important;align-items:flex-start!important;justify-content:center!important;gap:4px!important;padding-top:7px!important;
}
.sale-invoice-ui .sale-entry-totals,
.sale-invoice-ui .sale-entry-totals span,
.sale-invoice-ui .sale-entry-totals strong{font-size:15px!important}
.sale-invoice-ui .sale-entry-totals strong{font-weight:700!important}
.sale-invoice-ui .txn-footer-summary>span:nth-child(2),
.sale-invoice-ui .txn-footer-summary>span:nth-child(2) b{color:#159447!important}
.sale-invoice-ui .txn-footer-summary>span:nth-child(3),
.sale-invoice-ui .txn-footer-summary>span:nth-child(3) b{color:#dc2626!important}
.sale-invoice-ui .txn-footer-summary>span,
.sale-invoice-ui .txn-footer-summary>span b{font-size:18px!important}
.sale-invoice-ui .txn-footer-actions .btn{
  font-size:18px!important;height:42px!important;min-height:42px!important;padding:0 16px!important;line-height:1.1!important;
}
.sale-invoice-ui .txn-form-footer{min-height:68px!important;padding:10px 14px!important}
@media(max-width:850px){
  body:has(.transaction-form.txn-compact) .sale-invoice-ui .sale-entry-top{grid-template-columns:minmax(0,1fr) 112px!important;gap:8px!important}
  body:has(.transaction-form.txn-compact) .sale-invoice-ui .sale-customer-column{grid-column:1!important}
  body:has(.transaction-form.txn-compact) .sale-invoice-ui .sale-add-party-slot{grid-column:2!important;grid-row:1!important;padding-top:23px!important}
  body:has(.transaction-form.txn-compact) .sale-invoice-ui .sale-add-party-slot .btn{width:100%!important;padding:0 5px!important;font-size:11px!important}
  body:has(.transaction-form.txn-compact) .sale-invoice-ui .sale-entry-top>.entry-right.sale-invoice-meta{
    display:grid!important;grid-column:1/-1!important;grid-template-columns:minmax(0,1fr) minmax(0,1fr)!important;gap:8px!important;
  }
  .sale-invoice-ui .txn-footer-summary>span,.sale-invoice-ui .txn-footer-summary>span b{font-size:15px!important}
  .sale-invoice-ui .txn-footer-actions .btn{font-size:14px!important;height:36px!important;min-height:36px!important}
}

/* Sale-new typography and item-search spacing updates. */
body:has(.transaction-form.txn-compact) .sale-invoice-ui .entry-table table th{
  font-size:14px!important;
}
body:has(.transaction-form.txn-compact) .sale-invoice-ui .entry-table .item-live-search .item-search-input{
  font-size:14px!important;
}
body:has(.transaction-form.txn-compact) .sale-invoice-ui .entry-table .item-line-meta input,
body:has(.transaction-form.txn-compact) .sale-invoice-ui .entry-table .item-line-meta textarea{
  font-size:12px!important;
}
body:has(.transaction-form.txn-compact) .sale-invoice-ui .item-search-wrap{
  padding:0!important;
}
body:has(.transaction-form.txn-compact) .sale-invoice-ui .entry-table .unit-label{
  font-size:14px!important;
}

/* Purchase New uses the same visual language as Sale New, preserving purchase actions and accounting behavior. */
@media(min-width:851px){
  body:has(.transaction-form.txn-compact) .purchase-entry-form .purchase-entry-top{
    grid-template-columns:minmax(190px,2fr) minmax(96px,.55fr) minmax(160px,1.3fr) minmax(160px,1fr)!important;
    gap:10px!important;
    align-items:start!important;
  }
  body:has(.transaction-form.txn-compact) .purchase-entry-form .purchase-supplier-column{min-width:0!important}
  body:has(.transaction-form.txn-compact) .purchase-entry-form .purchase-entry-top>.entry-right.purchase-invoice-meta{display:contents!important}
  body:has(.transaction-form.txn-compact) .purchase-entry-form .purchase-add-party-slot{
    display:flex!important;align-items:flex-start!important;min-width:0!important;padding-top:22px!important;
  }
  body:has(.transaction-form.txn-compact) .purchase-entry-form .purchase-add-party-slot .btn{
    width:100%!important;height:34px!important;min-height:34px!important;padding:0 8px!important;white-space:nowrap!important;
    display:inline-flex!important;align-items:center!important;justify-content:center!important;font-size:12px!important;
  }
}
.purchase-entry-form .purchase-supplier-hint{margin-top:3px!important;font-size:10px!important;line-height:1.2!important;color:#8491a2!important}
.purchase-entry-form .purchase-supplier-column,
.purchase-entry-form .purchase-supplier-column .party-live-search{min-width:0!important;width:100%!important}
.purchase-entry-form .purchase-supplier-column .party-search-input{width:100%!important;min-width:0!important}
.purchase-entry-form>.panel{border:1px solid #dfe6ef!important;border-radius:12px!important;box-shadow:0 2px 10px rgba(15,23,42,.05)!important;background:#fff!important;padding:10px 10px 0!important}
.purchase-entry-form .purchase-entry-top .form-group{margin:0!important}
.purchase-entry-form .purchase-entry-top label{font-size:9.5px!important;font-weight:600!important;color:#627189!important;margin-bottom:4px!important}
.purchase-entry-form .purchase-entry-top input,
.purchase-entry-form .purchase-entry-top select{height:34px!important;border:1px solid #cfd9e5!important;border-radius:7px!important;background:#fff!important;color:#253347!important;font-size:12px!important;box-shadow:none!important}
.purchase-entry-form .entry-table{width:100%!important;overflow-x:auto!important;border:1px solid #dfe6ef!important;border-radius:8px!important}
.purchase-entry-form .entry-table table{width:100%!important;max-width:100%!important;min-width:900px!important;table-layout:fixed!important;border-collapse:separate!important;border-spacing:0!important}
.purchase-entry-form .entry-table table th{height:31px!important;padding:6px 8px!important;background:#f4f7fb!important;color:#526276!important;border-bottom:1px solid #dce4ee!important;font-size:14px!important;letter-spacing:.02em!important;font-weight:700!important;text-transform:uppercase!important;white-space:nowrap!important}
.purchase-entry-form .entry-table table td{box-sizing:border-box!important;padding:7px!important;border-bottom:1px solid #e5ebf2!important;background:#fff!important;vertical-align:top!important}
.purchase-entry-form .entry-table tbody tr:last-child td{border-bottom:0!important}
.purchase-entry-form .entry-table th:nth-child(1),.purchase-entry-form .entry-table td:nth-child(1){width:5%!important;min-width:56px!important}
.purchase-entry-form .entry-table th:nth-child(2),.purchase-entry-form .entry-table td:nth-child(2){width:39%!important}
.purchase-entry-form .entry-table th:nth-child(3),.purchase-entry-form .entry-table td:nth-child(3){width:8%!important}
.purchase-entry-form .entry-table th:nth-child(4),.purchase-entry-form .entry-table td:nth-child(4){width:7%!important}
.purchase-entry-form .entry-table th:nth-child(5),.purchase-entry-form .entry-table td:nth-child(5){width:14%!important}
.purchase-entry-form .entry-table th:nth-child(6),.purchase-entry-form .entry-table td:nth-child(6){width:12%!important}
.purchase-entry-form .entry-table th:nth-child(7),.purchase-entry-form .entry-table td:nth-child(7){width:15%!important}
.purchase-entry-form .entry-table .txn-row-index-cell{
  display:flex!important;align-items:flex-start!important;justify-content:center!important;gap:4px!important;white-space:nowrap!important;
  vertical-align:top!important;text-align:center!important;padding:7px 3px!important;
}
.purchase-entry-form .entry-table .txn-row-number{font-size:14px!important;line-height:22px!important;color:#445269!important}
.purchase-entry-form .entry-table .txn-row-copy-btn,
.purchase-entry-form .entry-table .txn-row-remove-btn{
  display:inline-flex!important;align-items:center!important;justify-content:center!important;vertical-align:top!important;
  width:20px!important;height:22px!important;min-width:20px!important;margin:0!important;padding:0!important;
  border:1px solid #d7e0ea!important;border-radius:5px!important;background:#fff!important;color:#718096!important;font-size:14px!important;line-height:1!important;cursor:pointer!important;flex:0 0 20px!important;
}
.purchase-entry-form .entry-table .txn-row-remove-btn{border-color:#efcaca!important;color:#c33!important}
.purchase-entry-form .entry-table .txn-row-remove-btn:hover{background:#fff2f2!important;border-color:#e8aaaa!important}
.purchase-entry-form .entry-table .item-picker-cell{width:100%!important;min-width:0!important;max-width:100%!important}
.purchase-entry-form .entry-table .item-live-search,
.purchase-entry-form .entry-table .item-search-wrap{width:100%!important;max-width:100%!important;min-width:0!important;padding:0!important;box-sizing:border-box!important}
.purchase-entry-form .entry-table .item-search-input{width:100%!important;min-width:0!important;height:34px!important;box-sizing:border-box!important;padding:0 28px!important;border:1px solid #cfd9e5!important;border-radius:7px!important;background:#fff!important;font-size:14px!important;color:#263548!important}
.purchase-entry-form .entry-table .item-search-input:focus{border-color:#7db7ea!important;box-shadow:0 0 0 2px rgba(22,134,234,.08)!important;outline:none!important}
.purchase-entry-form .entry-table .item-line-meta{margin-top:5px!important;padding:0!important;border:0!important;background:transparent!important}
.purchase-entry-form .entry-table .item-line-meta-grid{display:flex!important;flex-direction:row!important;flex-wrap:nowrap!important;gap:5px!important;align-items:center!important;width:100%!important;min-width:0!important}
.purchase-entry-form .entry-table .item-line-meta-grid>div{min-width:0!important}
.purchase-entry-form .entry-table .item-line-meta-grid>div:first-child{flex:1 1 auto!important;min-width:0!important}
.purchase-entry-form .entry-table .item-line-meta-grid>div:last-child{flex:0 0 34%!important;width:auto!important}
.purchase-entry-form .entry-table .item-line-meta input,
.purchase-entry-form .entry-table .item-line-meta textarea{width:100%!important;box-sizing:border-box!important;height:30px!important;min-height:30px!important;padding:4px 7px!important;border:1px solid #dbe3ed!important;border-radius:6px!important;background:#fff!important;font-size:12px!important;line-height:1.2!important;color:#536278!important}
.purchase-entry-form .entry-table .qty,
.purchase-entry-form .entry-table .price,
.purchase-entry-form .entry-table .line-disc{width:100%!important;min-width:0!important;max-width:100%!important;height:34px!important;box-sizing:border-box!important;padding:0 8px!important;border:1px solid #cfd9e5!important;border-radius:7px!important;background:#fff!important;font-size:14px!important;color:#253347!important;box-shadow:none!important}
.purchase-entry-form .entry-table .unit-label{display:flex!important;align-items:center!important;height:34px!important;color:#64748b!important;font-size:14px!important}
.purchase-entry-form .entry-table .amount{display:block!important;width:100%!important;min-width:0!important;box-sizing:border-box!important;height:34px!important;line-height:34px!important;padding:0 4px!important;margin:0!important;overflow:visible!important;text-overflow:clip!important;white-space:nowrap!important;text-align:right!important;font-size:14px!important;font-weight:700!important;color:#26354a!important}
.purchase-entry-form .entry-actions{padding:6px 0 4px!important;margin:0!important;display:flex!important;justify-content:space-between!important;align-items:center!important;gap:10px!important}
.purchase-entry-form .entry-actions .btn{height:29px!important;padding:0 12px!important;border-radius:7px!important;font-size:12px!important}
.purchase-entry-form .sale-entry-totals{display:flex!important;align-items:center!important;justify-content:flex-end!important;gap:16px!important;white-space:nowrap!important;color:#738198!important;font-size:15px!important;padding:3px 1px 2px!important}
.purchase-entry-form .sale-entry-totals strong{margin-left:4px!important;color:#29384d!important;font-size:15px!important;font-weight:700!important}
.purchase-entry-form>.panel>.grid3{display:grid!important;grid-template-columns:repeat(3,minmax(0,1fr))!important;gap:8px!important;margin-top:2px!important}
.purchase-entry-form>.panel>.grid3 .form-group{width:auto!important;margin:0!important}
.purchase-entry-form>.panel>.grid3 .form-group:nth-child(1){order:3}
.purchase-entry-form>.panel>.grid3 .form-group:nth-child(2){order:1}
.purchase-entry-form>.panel>.grid3 .form-group:nth-child(3){order:2}
.purchase-entry-form>.panel>.grid3 .form-group label{font-size:12px!important;color:#6d7c91!important}
.purchase-entry-form>.panel>.grid3 .form-group input{height:34px!important;font-size:14px!important;border:1px solid #cfd9e5!important;border-radius:7px!important;background:#fff!important}
.purchase-entry-form>.panel>.grid2{margin-top:6px!important;gap:8px 12px!important}
.purchase-entry-form .form-group textarea[name="notes"]{font-size:14px!important;min-height:76px!important}
.purchase-entry-form .payment-box{padding:9px 10px!important;border:1px solid #dfe6ef!important;border-radius:8px!important;background:#fbfdff!important}
.purchase-entry-form .payment-panel-head{display:flex!important;align-items:center!important;justify-content:space-between!important;gap:12px!important;margin-bottom:7px!important}
.purchase-entry-form .payment-panel-head h2{font-size:14px!important;color:#2a394d!important}
.purchase-entry-form .payment-panel-head>.subtle{font-size:10px!important}
.purchase-entry-form .payment-line{grid-template-columns:1.05fr .9fr 1.1fr 32px!important;gap:6px!important;margin-bottom:6px!important}
.purchase-entry-form .payment-line select,.purchase-entry-form .payment-line input{height:34px!important;border:1px solid #d4deea!important;border-radius:6px!important;font-size:14px!important;padding:0 8px!important}
.purchase-entry-form .payment-box>.btn{height:30px!important;padding:0 10px!important;font-size:12px!important;border-radius:7px!important}
.purchase-entry-form .txn-form-footer{min-height:68px!important;padding:10px 14px!important}
.purchase-entry-form .txn-footer-summary{gap:14px!important;font-size:18px!important}
.purchase-entry-form .txn-footer-summary>span,.purchase-entry-form .txn-footer-summary>span b{font-size:18px!important;gap:5px!important}
.purchase-entry-form .txn-footer-summary>span:nth-child(2),.purchase-entry-form .txn-footer-summary>span:nth-child(2) b{color:#159447!important}
.purchase-entry-form .txn-footer-summary>span:nth-child(3),.purchase-entry-form .txn-footer-summary>span:nth-child(3) b{color:#dc2626!important}
.purchase-entry-form .txn-footer-actions .btn{font-size:18px!important;height:42px!important;min-height:42px!important;padding:0 16px!important;line-height:1.1!important}
@media(max-width:850px){
  body:has(.transaction-form.txn-compact) .purchase-entry-form .purchase-entry-top{grid-template-columns:minmax(0,1fr) 112px!important;gap:8px!important}
  body:has(.transaction-form.txn-compact) .purchase-entry-form .purchase-supplier-column{grid-column:1!important}
  body:has(.transaction-form.txn-compact) .purchase-entry-form .purchase-add-party-slot{grid-column:2!important;grid-row:1!important;padding-top:23px!important}
  body:has(.transaction-form.txn-compact) .purchase-entry-form .purchase-add-party-slot .btn{width:100%!important;padding:0 5px!important;font-size:11px!important}
  body:has(.transaction-form.txn-compact) .purchase-entry-form .purchase-entry-top>.entry-right.purchase-invoice-meta{display:grid!important;grid-column:1/-1!important;grid-template-columns:minmax(0,1fr) minmax(0,1fr)!important;gap:8px!important}
  .purchase-entry-form .sale-entry-totals{gap:12px!important;font-size:12px!important}
  .purchase-entry-form .txn-footer-summary>span,.purchase-entry-form .txn-footer-summary>span b{font-size:15px!important}
  .purchase-entry-form .txn-footer-actions .btn{font-size:14px!important;height:36px!important;min-height:36px!important}
}

/* Purchase amount input: align with unit price and quantity and allow direct amount edits. */
.purchase-entry-form .entry-table .amount-input{
  display:block!important;position:static!important;top:auto!important;transform:none!important;
  width:100%!important;min-width:0!important;max-width:100%!important;height:34px!important;
  box-sizing:border-box!important;line-height:normal!important;padding:0 5px!important;margin:0!important;
  text-align:right!important;border:1px solid #cfd9e5!important;border-radius:7px!important;
  background:#fff!important;color:#26354a!important;font-size:14px!important;font-weight:700!important;vertical-align:top!important;
}
.purchase-entry-form .entry-table tbody td{vertical-align:top!important}
.purchase-entry-form .entry-table tbody td:nth-child(7) .amount-input{margin-top:0!important}
</style><script>
function makeBundleRowKey(){return 'bundle-row-'+Date.now().toString(36)+'-'+Math.random().toString(36).slice(2,8);}
function getRowBundle(row){
  const sel=row?.querySelector('.item-select');
  if(!sel||!sel.value)return [];
  const itemId=String(sel.value);
  try{
    let raw=[];
    const optBundleText=sel.selectedOptions?.[0]?.dataset?.bundle;
    if(optBundleText){
      raw=JSON.parse(optBundleText)||[];
      if(Array.isArray(raw)&&raw.length)return normalizeRowBundle(raw);
    }
    // A row-level bundle cache is valid only for the exact currently-selected
    // parent item. Never reuse a previous product's bundle after the row changes.
    if(row.dataset.bundleJsonItem===itemId && row.dataset.bundleJson){
      raw=JSON.parse(row.dataset.bundleJson)||[];
      if(Array.isArray(raw)&&raw.length)return normalizeRowBundle(raw);
    }
    const map=window.SutoTxnBundleMap||{};
    raw=Array.isArray(map[itemId])?map[itemId]:[];
    return normalizeRowBundle(raw);
  }catch(e){
    console.error('Sale bundle data could not be parsed:',e);
    return [];
  }
}
function normalizeRowBundle(raw){
  return (Array.isArray(raw)?raw:[]).map(function(c){return {
    item_id:Number(c.item_id||c.component_item_id||0),
    name:String(c.name||''),
    quantity:Number(c.quantity||1),
    unit_symbol:String(c.unit_symbol||''),
    serial_tracked:Number(c.serial_tracked||0),
    unit_price:Math.max(0,Number(c.unit_price||0)),
    weight_grams:Number(c.weight_grams||0),
    description:String(c.description||''),
    warranty:String(c.warranty||'')
  };}).filter(function(c){return c.item_id>0;});
}
function removeBundleChildren(parentKey){
  if(!parentKey)return;
  document.querySelectorAll('#entryRows .bundle-child-row').forEach(function(r){if((r.dataset.bundleParentKey||'')===String(parentKey))r.remove();});
}
function insertAfter(row,newRow){if(row?.after)row.after(newRow);else row.parentNode.insertBefore(newRow,row.nextSibling);}
function createBundleChildRow(parentRow,component,parentKey,index){
  const tr=document.createElement('tr');tr.className='sale-row bundle-child-row';tr.dataset.bundleChild='1';tr.dataset.bundleParentKey=String(parentKey);tr.dataset.bundleRowKey=makeBundleRowKey();
  const qty=parseFloat(parentRow.querySelector('.qty')?.value||0)||0, factor=parseFloat(component.quantity||1)||1, totalQty=qty*factor;
  const esc=function(v){return String(v||'').replace(/[&<>]/g,function(m){return {'&':'&amp;','<':'&lt;','>':'&gt;'}[m];});};
  const name=esc(component.name), unit=esc(component.unit_symbol), itemId=Number(component.item_id||0), weightGrams=Number(component.weight_grams||0), unitPrice=Math.max(0,Number(component.unit_price||0));
  const productWeightMarkup=window.SutoProductWeightEnabled?'<input class="item-weight-kg" type="number" min="0" step="0.0001" name="item_weight_kg[]" value="'+(Math.max(0,weightGrams)/1000).toFixed(4)+'">':'';
  const lineWeightMarkup=window.SutoProductWeightEnabled?'<div class="line-weight-total">0 kg</div>':'';
  const initialAmount=(totalQty*unitPrice).toFixed(2);
  tr.setAttribute('data-weight-grams',String(weightGrams));
  tr.innerHTML='<td class="txn-row-index-cell"><span class="txn-row-number"></span><button type="button" class="txn-row-remove-btn" onclick="removeRow(this)" aria-label="Remove row" title="Remove row">×</button></td>'+
    '<td><input type="hidden" name="bundle_row_key[]" value="'+tr.dataset.bundleRowKey+'">'+
    '<input type="hidden" name="bundle_parent_key[]" value="'+String(parentKey).replace(/"/g,'&quot;')+'">'+
    '<input type="hidden" name="bundle_child[]" value="1">'+
    '<input type="hidden" name="item_id[]" value="'+itemId+'">'+
    '<input type="hidden" name="item_description[]" value="">'+
    '<input type="hidden" name="item_warranty[]" value="">'+
    '<div class="item-picker-cell"><div class="bundle-child-label"><span>└─ <strong>'+name+'</strong></span></div><button type="button" class="serial-trigger-btn" hidden title="Enter serial numbers">Serial</button><div class="serial-entry-box" hidden data-mode="sale"><textarea name="serial_numbers[]" class="serial-number-input" tabindex="-1" aria-hidden="true"></textarea><div class="serial-entry-meta"></div></div></div></td>'+
    '<td class="qty-weight-cell"><div class="qty-weight-stack"><input class="qty" type="number" min="0.001" step="0.001" name="qty[]" value="'+totalQty+'" readonly>'+productWeightMarkup+'</div></td>'+ 
    '<td><span class="unit-label subtle">'+unit+'</span></td>'+ 
    '<td><input class="price" type="number" min="0" step="0.0001" name="price[]" value="'+unitPrice+'"></td>'+ 
    '<td><input class="line-disc" type="number" min="0" step="0.01" name="discount[]" value="0"></td>'+ 
    '<td><input class="amount amount-input" type="number" min="0" step="0.01" name="amount[]" value="'+initialAmount+'" aria-label="Amount">'+lineWeightMarkup+'</td>';
  return tr;
}
function renderBundleChildrenForRow(row,components){
  const body=document.getElementById('entryRows');if(!body)return;
  const parentKey=row.querySelector('input[name="bundle_row_key[]"]')?.value||row.dataset.bundleRowKey||'';if(!parentKey)return;
  removeBundleChildren(parentKey);
  const currentItemId=String(row.querySelector('.item-select')?.value||'');
  row.dataset.bundleJson=JSON.stringify(components||[]);
  row.dataset.bundleJsonItem=currentItemId;
  let anchor=row;
  (components||[]).forEach(function(component,index){const child=createBundleChildRow(row,component,parentKey,index);insertAfter(anchor,child);if(typeof bindEntryRow==='function')bindEntryRow(child);anchor=child;});
  renumberTxnRows();if(typeof recalc==='function')recalc();
}
function syncBundleForRow(row){
  if(!row || row.dataset.bundleChild==='1')return;
  const body=document.getElementById('entryRows');if(!body)return;
  const parentKey=row.querySelector('input[name="bundle_row_key[]"]')?.value||row.dataset.bundleRowKey||'';if(!parentKey)return;row.dataset.bundleRowKey=parentKey;
  removeBundleChildren(parentKey);
  if(document.body.dataset.txntype!=='sale')return;
  const sel=row.querySelector('.item-select'), itemId=Number(sel?.value||0);if(!itemId){row.dataset.bundleJson='[]';return;}
  // Clear cached bundle metadata whenever the selected parent changes.
  if(row.dataset.bundleJsonItem && row.dataset.bundleJsonItem!==String(itemId)){
    row.dataset.bundleJson='[]';
    row.dataset.bundleJsonItem='';
    row.dataset.bundleFetchedItem='';
  }
  let components=getRowBundle(row);
  if(components.length){
    row.dataset.bundleFetchedItem=String(itemId);
    row.dataset.bundleJsonItem=String(itemId);
    renderBundleChildrenForRow(row,components);
    return;
  }
  if(row.dataset.bundleFetchedItem===String(itemId))return;
  const api=(window.SutoBundleComponentsConfig||{}).url;
  if(!api)return;
  if(row.dataset.bundleFetchPending===String(itemId))return;
  row.dataset.bundleFetchPending=String(itemId);
  const u=new URL(api,location.origin);u.searchParams.set('item_id',String(itemId));
  fetch(u.toString(),{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}})
    .then(function(res){return res.json().then(function(data){if(!res.ok||!data.ok)throw new Error(data.error||('HTTP '+res.status));return data;});})
    .then(function(data){
      row.dataset.bundleFetchPending='';
      const latestSel=row.querySelector('.item-select');if(!latestSel||Number(latestSel.value||0)!==itemId)return;
      const list=normalizeRowBundle(Array.isArray(data.items)?data.items:[]);
      row.dataset.bundleFetchedItem=String(itemId);
      row.dataset.bundleJsonItem=String(itemId);
      row.dataset.bundleJson=JSON.stringify(list);
      if(list.length)renderBundleChildrenForRow(row,list);
      else {removeBundleChildren(parentKey);if(typeof recalc==='function')recalc();}
    })
    .catch(function(err){row.dataset.bundleFetchPending='';console.error('Bundle API sync failed:',err);});
}
// Explicit exports keep the Sale Invoice item-search and change handlers connected
// to the same bundle renderer regardless of script load order.
window.getRowBundle=getRowBundle;
window.removeBundleChildren=removeBundleChildren;
window.renderBundleChildrenForRow=renderBundleChildrenForRow;
window.syncBundleForRow=syncBundleForRow;
function updatePrice(sel){
  const row=sel?.closest('.sale-row'), opt=sel?.selectedOptions?.[0];
  if(row&&opt){
    const price=qs('.price',row),unit=qs('.unit-label',row),weightInput=qs('.item-weight-kg',row);
    const txType=document.body.dataset.txntype||'sale';
    if(price)price.value=(txType==='purchase'?opt.dataset.buy:opt.dataset.sale)||0;
    if(row && txType==='sale')row.dataset.recalcAmountFromPrice='1';
    if(unit)unit.textContent=opt.dataset.unit||'—';
    const selectedType=opt.dataset.type||'product';
    const selectedWeightGrams=selectedType==='service'?0:Math.max(0,Number(opt.dataset.weightGrams||0));
    if(weightInput){weightInput.value=(selectedWeightGrams/1000).toFixed(4);weightInput.readOnly=selectedType==='service';}
    row.dataset.weightGrams=String(selectedWeightGrams);
    const desc=qs('.item-line-description',row),war=qs('.item-line-warranty',row);
    if(desc&&!desc.value)desc.value=opt.dataset.description||'';
    if(war&&!war.value)war.value=opt.dataset.warranty||'';
    renderSerialMeta(row);

    // Automatically keep one blank item row ready after the last selected
    // item, for both Sale and Purchase. Bundle child rows (Sale only) are
    // inserted before this blank row when applicable.
    if(row.dataset.bundleChild!=='1' && txType!==''){
      const mainRows=[...document.querySelectorAll('#entryRows .sale-row:not(.bundle-child-row)')];
      if(mainRows[mainRows.length-1]===row && typeof addRow==='function') addRow(txType);
    }

    if(txType==='sale')syncBundleForRow(row);
    recalc();
  }
}
document.addEventListener('change',function(e){
  const sel=e.target;
  if(!sel || !sel.matches || !sel.matches('#entryRows .item-source-select')) return;
  if(document.body.dataset.txntype!=='sale') return;
  const row=sel.closest('.sale-row');
  if(!row || row.dataset.bundleChild==='1') return;

  // Run after the normal item-search/updatePrice handlers complete.
  setTimeout(function(){
    const itemId=Number(sel.value||0);
    if(!itemId || !row.isConnected) return;

    let components=[];
    try{ components=JSON.parse(sel.selectedOptions?.[0]?.dataset?.bundle||'[]')||[]; }catch(_){ components=[]; }

    if((!Array.isArray(components)||!components.length) && window.SutoTxnBundleMap){
      const mapped=window.SutoTxnBundleMap[String(itemId)];
      if(Array.isArray(mapped)) components=mapped;
    }

    const parentKey=row.querySelector('input[name="bundle_row_key[]"]')?.value||row.dataset.bundleRowKey||'';
    if(!parentKey) return;

    // Always invoke the same bundle sync used by Delivery Challan after the
    // native select change cycle; it also falls back to the authenticated API.
    if(typeof window.syncBundleForRow==='function')window.syncBundleForRow(row);

    const hasChildren=[...document.querySelectorAll('#entryRows .bundle-child-row')].some(function(child){
      return String(child.dataset.bundleParentKey||'')===String(parentKey);
    });

    if(Array.isArray(components) && components.length && typeof window.renderBundleChildrenForRow==='function'){
      try{
        if(!hasChildren) window.renderBundleChildrenForRow(row,components);
      }catch(err){ console.error('Guaranteed sale bundle render failed:',err); }
    }
  },0);
});

// v232: capture submit before the inline handler so a missing supplier never
// posts the form or clears the products currently entered by the user.
document.addEventListener('submit',function(ev){
  const form=ev.target;
  if(!form || form.id!=='txnForm')return;
  const txnType=form.querySelector('input[name="txn_type"]')?.value||'';
  if(txnType!=='purchase')return;
  const supplierId=form.querySelector('.party-live-search[data-party-role="supplier"] .party-search-id');
  if(!supplierId || !String(supplierId.value||'').trim()){
    ev.preventDefault();
    ev.stopImmediatePropagation();
    const supplierInput=form.querySelector('.party-live-search[data-party-role="supplier"] .party-search-input');
    alert('Please select a Supplier before saving. Your products and amounts are still here.');
    supplierInput?.focus();
  }
},true);

function validateTransactionForm(){
  // Validate the required supplier before any empty item rows are cleaned up.
  // If the supplier is missing, keep the purchase form untouched so products,
  // quantities, prices and notes are not lost on a redirect.
  const txnType=document.querySelector('#txnForm input[name="txn_type"]')?.value||'';
  if(txnType==='purchase'){
    const supplierId=document.querySelector('.party-live-search[data-party-role="supplier"] .party-search-id');
    const supplierInput=document.querySelector('.party-live-search[data-party-role="supplier"] .party-search-input');
    if(!supplierId || !supplierId.value){
      alert('Please select a Supplier before saving. Your entered items have been kept.');
      supplierInput?.focus();
      return false;
    }
  }
  const rows=[...document.querySelectorAll('#entryRows .sale-row')];
  let validCount=0;
  for(const row of rows){
    const isChild=row.dataset.bundleChild==='1';
    const item=isChild ? (row.querySelector('input[type="hidden"][name="item_id[]"]')?.value||'') : (row.querySelector('.item-select')?.value||'');
    const qty=parseFloat(row.querySelector('.qty')?.value||0)||0;
    const price=parseFloat(row.querySelector('.price')?.value||0)||0;
    if(!item){ row.remove(); continue; }
    if(qty<=0){ row.querySelector('.qty')?.focus(); alert('Please enter a valid quantity.'); return false; }
    if(!isChild && price<0){ row.querySelector('.price')?.focus(); alert('Please enter a valid price.'); return false; }
    validCount++;
  }
  renumberTxnRows();
  if(validCount<1){ alert('Add at least one item.'); return false; }
  try{
    if(typeof window._validateTransactionFormOriginal==='function') return window._validateTransactionFormOriginal();
  }catch(e){ alert(e.message||String(e)); return false; }
  return true;
}
document.addEventListener('DOMContentLoaded',function(){
  document.querySelectorAll('.sale-row').forEach(function(r){bindEntryRow(r)});
  document.querySelectorAll('.payment-line').forEach(function(r){bindPaymentLine(r);var m=r.querySelector('[name="pay_method[]"]');if(m)togglePaymentFields(m);});
  recalc();
});
</script>
<?php render_inline_creation_modals(); page_end(); exit; }

if($route==='transaction-save'&&$_SERVER['REQUEST_METHOD']==='POST'){
    check_csrf(); $type=$_POST['txn_type']??''; $txId=(int)($_POST['transaction_id']??0);
    if(!in_array($type,['sale','purchase'],true)){http_response_code(422);exit('Unsupported transaction type.');}
    $cid=(int)$u['company_id']; $pdo=db();
    try{$tiCols=$pdo->query('SHOW COLUMNS FROM transaction_items')->fetchAll(PDO::FETCH_COLUMN,0);if(!in_array('item_weight_grams',$tiCols,true))$pdo->exec('ALTER TABLE transaction_items ADD COLUMN item_weight_grams DECIMAL(14,4) NOT NULL DEFAULT 0');}catch(Throwable $schemaError){error_log('transaction save item weight schema: '.$schemaError->getMessage());}
    try{$itemCols=$pdo->query('SHOW COLUMNS FROM items')->fetchAll(PDO::FETCH_COLUMN,0);foreach(['weight_value'=>'DECIMAL(12,4) NULL','weight_unit'=>"VARCHAR(2) NOT NULL DEFAULT 'g'"] as $col=>$def){if(!in_array($col,$itemCols,true))$pdo->exec('ALTER TABLE items ADD COLUMN `'.$col.'` '.$def);}}catch(Throwable $schemaError){error_log('transaction save product weight schema: '.$schemaError->getMessage());}
    $saveAndPrint=!empty($_POST['save_and_print']) && $type==='sale';
    $sellerData=$type==='sale'?company_seller_options_v250($pdo,$cid,$u):['rows'=>[],'default_id'=>0];
    $defaultSellerId=(int)$sellerData['default_id'];
    $party=(int)($_POST['party_id']??0); $items=$_POST['item_id']??[]; $qtys=$_POST['qty']??[]; $prices=$_POST['price']??[]; $discs=$_POST['discount']??[]; $amounts=$_POST['amount']??[]; $serialRows=$_POST['serial_numbers']??[]; $itemDescriptions=$_POST['item_description']??[]; $itemWarranties=$_POST['item_warranty']??[]; $itemWeightInputs=$_POST['item_weight_kg']??[];
    if($type==='purchase' && $party<=0){
        $_SESSION['transaction_form_restore']=['company_id'=>$cid,'type'=>'purchase','payload'=>$_POST];
        flash('error','Supplier is required. Your entered items and amounts have been restored below; select a Supplier and save again.');
        redirect('purchase-new?restore=1');
    }
    $txnDate=transaction_datetime($_POST['txn_date']??null);
    $dueDate=$type==='sale'?null:(($_POST['due_date']??'')?:null);
    $partyParam=$party>0?$party:null;
    $sub=0;$itemDisc=0;
    try{
        $pdo->beginTransaction();
        // Preserve the saved per-line weight snapshot when an existing invoice is edited.
        $existingLineWeightMap=[];
        if($txId>0){
            $oldWeightSt=$pdo->prepare('SELECT ti.id,ti.item_id,ti.item_weight_grams FROM transaction_items ti JOIN transactions t ON t.id=ti.transaction_id WHERE ti.transaction_id=? AND t.company_id=? AND t.txn_type=? AND t.deleted_at IS NULL');
            $oldWeightSt->execute([$txId,$cid,$type]);
            foreach($oldWeightSt->fetchAll(PDO::FETCH_ASSOC) as $oldWeightRow){
                $existingLineWeightMap[(int)$oldWeightRow['id']]=['item_id'=>(int)$oldWeightRow['item_id'],'weight_grams'=>(float)$oldWeightRow['item_weight_grams']];
            }
        }
        $roleNeeded=$type==='sale'?'customer':'supplier';
        if($party>0){
            $stParty=$pdo->prepare('SELECT p.id FROM parties p WHERE p.id=? AND p.company_id=? AND EXISTS(SELECT 1 FROM party_roles pr WHERE pr.party_id=p.id AND pr.role=?) LIMIT 1');$stParty->execute([$party,$cid,$roleNeeded]);$partyRow=$stParty->fetch();if(!$partyRow)throw new RuntimeException($type==='sale'?'Invalid customer.':'Invalid supplier.');
        } elseif($type==='purchase'){
            throw new RuntimeException('Supplier is required.');
        }
        $rowKeys=(array)($_POST['bundle_row_key']??[]); $parentKeys=(array)($_POST['bundle_parent_key']??[]); $childFlags=(array)($_POST['bundle_child']??[]);
        $rawRows=[]; $rowKeySeen=[];
        foreach($items as $i=>$iid){
            $iid=(int)$iid; $q=(float)($qtys[$i]??0); $p=(float)($prices[$i]??0); $d=max(0,(float)($discs[$i]??0)); if($iid<=0||$q<=0)continue;
            $rowKey=trim((string)($rowKeys[$i]??'')); if($rowKey==='')$rowKey='row-'.$i.'-'.bin2hex(random_bytes(4)); if(isset($rowKeySeen[$rowKey]))throw new RuntimeException('Duplicate bundle row key.'); $rowKeySeen[$rowKey]=true;
            $parentKey=trim((string)($parentKeys[$i]??'')); $isBundleChild=((int)($childFlags[$i]??0)===1);
            if($isBundleChild && $type!=='sale')throw new RuntimeException('Included bundle items are available only on sales.');
            $st=$pdo->prepare('SELECT * FROM items WHERE id=? AND company_id=? AND active=1 LIMIT 1');$st->execute([$iid,$cid]);$it=$st->fetch();if(!$it)throw new RuntimeException('Invalid item selected.');
            $requestedAmount=null;
            if(in_array($type,['sale','purchase'],true) && array_key_exists($i,$amounts) && trim((string)$amounts[$i])!=='')$requestedAmount=max(0,(float)$amounts[$i]);
            $postedWeightKg=array_key_exists($i,$itemWeightInputs) ? max(0,(float)$itemWeightInputs[$i]) : null;
            $rawRows[]=['index'=>$i,'iid'=>$iid,'q'=>$q,'p'=>$p,'d'=>$d,'requestedAmount'=>$requestedAmount,'weightKg'=>$postedWeightKg,'rowKey'=>$rowKey,'parentKey'=>$parentKey,'isChild'=>$isBundleChild,'it'=>$it,'serials'=>normalize_serials((string)($serialRows[$i]??''))];
        }
        if(!$rawRows)throw new RuntimeException('Add at least one item.');
        $parentByKey=[]; foreach($rawRows as $rr){if(!$rr['isChild'])$parentByKey[$rr['rowKey']]=$rr['iid'];}
        $validItems=[]; $sub=0; $itemDisc=0;
        foreach($rawRows as $rr){
            $iid=$rr['iid'];$q=$rr['q'];$p=$rr['p'];$d=$rr['d'];$it=$rr['it'];$serials=$rr['serials'];$isBundleChild=$rr['isChild'];$parentItemId=0;$requestedAmount=$rr['requestedAmount']??null;
            if($isBundleChild){
                $parentKey=$rr['parentKey']; if($parentKey===''||!isset($parentByKey[$parentKey]))throw new RuntimeException('A bundle child item is missing its parent product.');
                $parentItemId=(int)$parentByKey[$parentKey]; $component=bundle_component_lookup($pdo,$cid,$parentItemId,$iid); if(!$component)throw new RuntimeException('Invalid included item for the selected bundle product.');
                $parentQty=0; foreach($rawRows as $pr){if(!$pr['isChild']&&$pr['rowKey']===$parentKey){$parentQty=(float)$pr['q'];break;}}
                $expectedQty=round($parentQty*(float)$component['quantity'],6); if(abs($q-$expectedQty)>0.000001)throw new RuntimeException('Included item quantity does not match the bundle quantity.');
            }
            if($it['item_type']==='service'&&$q<=0)throw new RuntimeException('Invalid quantity.');
            if(in_array($type,['sale','purchase'],true) && $requestedAmount!==null){
                // Sale/Purchase line Amount is editable; derive Price/Unit from the entered net amount plus line discount.
                $lineGross=max(0,(float)$requestedAmount)+$d;
                $p=$q>0?$lineGross/$q:0;
            }else{
                $lineGross=$q*$p;
                if($d>$lineGross)$d=$lineGross;
            }
            $sub+=$lineGross;$itemDisc+=$d;
            if((int)($it['serial_tracked']??0)===1&&$type==='purchase'){if(abs($q-round($q))>0.000001)throw new RuntimeException('Serial-tracked purchase quantity must be a whole number.');if(count($serials)!==(int)round($q))throw new RuntimeException('Serial numbers must match the purchase quantity for '.$it['name'].'.');}
            if((int)($it['serial_tracked']??0)===1&&$type==='sale'&&abs($q-round($q))>0.000001)throw new RuntimeException('Serial-tracked sale quantity must be a whole number for '.$it['name'].'.');
            if((int)($it['serial_tracked']??0)===1&&$type==='sale'&&$serials&&count($serials)!==(int)round($q))throw new RuntimeException('Selected serial numbers must match the sale quantity for '.$it['name'].'.');
            $lineDescription=trim((string)($itemDescriptions[$rr['index']]??''));if($lineDescription==='')$lineDescription=trim((string)($it['description']??''));
            $lineWarranty=trim((string)($itemWarranties[$rr['index']]??''));if($lineWarranty==='')$lineWarranty=trim((string)($it['warranty']??''));
            $unitWeightGrams=$it['item_type']==='product'?(float)($it['weight_value']??0)*((string)($it['weight_unit']??'g')==='kg'?1000:1):0;
            if($rr['weightKg']!==null){
                $unitWeightGrams=$it['item_type']==='product'?$rr['weightKg']*1000:0;
            }
            if($txId>0 && preg_match('/^tx-ti-(\\d+)$/',$rr['rowKey'],$weightMatch)){
                $oldLineId=(int)$weightMatch[1];
                if(isset($existingLineWeightMap[$oldLineId]) && $existingLineWeightMap[$oldLineId]['item_id']===$iid){
                    $unitWeightGrams=$existingLineWeightMap[$oldLineId]['weight_grams'];
                }
            }
            $validItems[]=[$iid,$q,$p,$d,$it,$serials,$lineDescription,$lineWarranty,$rr['rowKey'],$rr['parentKey'],$isBundleChild,$parentItemId,$requestedAmount,$unitWeightGrams];
        }
        if(!$validItems)throw new RuntimeException('Add at least one item.');

        // Serial-tracked products cannot be sold beyond physical stock even when
        // the company allows negative stock for ordinary products.
        if($type==='sale'){
            $serialStockNeed=[];
            foreach($validItems as $line){
                $lineItem=$line[4];
                if($lineItem['item_type']==='product' && (int)($lineItem['serial_tracked']??0)===1){
                    $serialStockNeed[(int)$line[0]]=($serialStockNeed[(int)$line[0]]??0)+(float)$line[1];
                }
            }
            if($serialStockNeed){
                $stockBalanceSt=$pdo->prepare('SELECT COALESCE(SUM(sm.quantity),0)
                    FROM stock_movements sm
                    WHERE sm.company_id=? AND sm.item_id=?
                      ');
                $oldSaleMovementSt=$pdo->prepare('SELECT COALESCE(SUM(quantity),0)
                    FROM stock_movements WHERE company_id=? AND item_id=? AND transaction_id=?');
                foreach($serialStockNeed as $stockItemId=>$requiredQty){
                    $stockBalanceSt->execute([$cid,$stockItemId]);
                    $availableStock=(float)$stockBalanceSt->fetchColumn();
                    // When editing a Sale, add back its old negative movements
                    // before validating the replacement quantities.
                    if($txId>0){
                        $oldSaleMovementSt->execute([$cid,$stockItemId,$txId]);
                        $availableStock-=(float)$oldSaleMovementSt->fetchColumn();
                    }
                    if($requiredQty>$availableStock+0.000001){
                        $nameSt=$pdo->prepare('SELECT i.name,COALESCE(u.symbol,"PCS") unit_symbol FROM items i LEFT JOIN units u ON u.id=i.unit_id WHERE i.id=? AND i.company_id=? LIMIT 1');
                        $nameSt->execute([$stockItemId,$cid]);
                        $stockItem=$nameSt->fetch(PDO::FETCH_ASSOC)?:[];
                        $stockItemName=(string)($stockItem['name']??'Selected item');
                        $stockUnit=(string)($stockItem['unit_symbol']??'PCS');
                        throw new RuntimeException($stockItemName.' has only '.qty(max(0,$availableStock)).' '.$stockUnit.' in stock. Sale quantity cannot exceed available stock for serial-tracked products.');
                    }
                }
            }
        }

        $invDisc=max(0,(float)($_POST['invoice_discount']??0));$tax=max(0,(float)($_POST['tax']??0));$direct=max(0,(float)($_POST['direct_expense']??0));
        $afterItem=max(0,$sub-$itemDisc);if($invDisc>$afterItem)$invDisc=$afterItem;$total=round(max(0,$afterItem-$invDisc+$tax+$direct),2);
        $paid=0;$paymentRows=[];$methods=$_POST['pay_method']??[];$amounts=$_POST['pay_amount']??[];$accounts=$_POST['pay_account']??[];$refs=$_POST['pay_ref']??($_POST['pay_reference']??[]);$cheqDates=$_POST['pay_cheque_date']??[];
        if($type==='sale' && !empty($_POST['received'])){
            if(!$methods)$methods=['cash'];
            if(!$amounts)$amounts=[0];
            $amounts[0]=$total;
            for($mi=1;$mi<count($methods);$mi++)$amounts[$mi]=0;
        }
        foreach($methods as $i=>$rawMethod){$a=max(0,(float)($amounts[$i]??0));if($a<=0)continue;[$m,$acct]=normalize_payment_method($pdo,$cid,(string)$rawMethod,trim($accounts[$i]??''));$ref=trim($refs[$i]??'');if($m==='cheque'&&$ref==='')throw new RuntimeException('Cheque number is required.');$paymentRows[]=[$m,$acct,$ref,$a];$paid+=$a;}
        if($paid>$total+0.01)throw new RuntimeException('Payment cannot be greater than invoice total.');
        $due=round(max(0,$total-$paid),2);
        if($type==='sale' && $party<=0 && $due>0.01)throw new RuntimeException('Cash Sale without Customer must be fully received. Tick Received to adjust the full payment.');
        $doc=trim($_POST['document_no']??'');
        if($txId>0){
            $st=$pdo->prepare('SELECT * FROM transactions WHERE id=? AND company_id=? AND txn_type=? AND deleted_at IS NULL LIMIT 1');$st->execute([$txId,$cid,$type]);$existingTx=$st->fetch();
            if(!$existingTx)throw new RuntimeException($type==='sale'?'Sales invoice not found.':'Purchase bill not found.');
            if($doc==='')$doc=$existingTx['document_no'];
            $sellerId=$type==='sale'?resolve_company_seller_v250($pdo,$cid,$_POST['seller_id']??0,$defaultSellerId,(int)($existingTx['seller_id']??0)):null;
            $pdo->prepare('UPDATE transactions SET party_id=?,document_no=?,txn_date=?,due_date=?,subtotal=?,item_discount=?,invoice_discount=?,tax=?,direct_expense=?,total=?,paid=?,due=?,status=?,notes=?,seller_id=? WHERE id=? AND company_id=?')->execute([$partyParam,$doc,$txnDate,$dueDate,$sub,$itemDisc,$invDisc,$tax,$direct,$total,$paid,$due,$due>0?'open':'final',trim($_POST['notes']??''),$sellerId,$txId,$cid]);
            // Rebuild all child accounting/stock/payment rows from the edited form.
            $pdo->prepare('DELETE FROM payment_lines WHERE transaction_id=?')->execute([$txId]);
            $oldSerials=$pdo->prepare('SELECT tis.serial_id,isx.sale_transaction_id,isx.purchase_transaction_id FROM transaction_item_serials tis JOIN item_serials isx ON isx.id=tis.serial_id WHERE tis.transaction_id=? AND tis.company_id=?');$oldSerials->execute([$txId,$cid]);$oldSerialRows=$oldSerials->fetchAll();
            foreach($oldSerialRows as $os){if($type==='purchase' && !empty($os['sale_transaction_id']))throw new RuntimeException('This purchase cannot be edited because a serial number from it has already been sold.');}
            if($oldSerialRows){
                if($type==='purchase'){
                    // A Purchase edit rebuilds its serial links from the submitted form.
                    // Void the old serial rows first so serials kept in the edited bill
                    // can be safely reactivated below, while removed serials do not
                    // remain falsely available in the Sale serial picker.
                    $pdo->prepare('UPDATE item_serials
                        SET status="void",purchase_transaction_id=NULL
                        WHERE company_id=? AND purchase_transaction_id=?
                          AND sale_transaction_id IS NULL
                          AND id IN (
                            SELECT serial_id FROM transaction_item_serials
                            WHERE transaction_id=? AND company_id=?
                          )')->execute([$cid,$txId,$txId,$cid]);
                }else{
                    $pdo->prepare('UPDATE item_serials SET status=CASE WHEN purchase_transaction_id=? OR sale_transaction_id=? THEN "available" ELSE status END,sale_transaction_id=CASE WHEN sale_transaction_id=? THEN NULL ELSE sale_transaction_id END WHERE id IN (SELECT serial_id FROM transaction_item_serials WHERE transaction_id=? AND company_id=?)')->execute([$txId,$txId,$txId,$txId,$cid]);
                }
            }
            $pdo->prepare('DELETE FROM transaction_item_serials WHERE transaction_id=? AND company_id=?')->execute([$txId,$cid]);
            $pdo->prepare('DELETE FROM transaction_items WHERE transaction_id=?')->execute([$txId]);
            $pdo->prepare('DELETE FROM stock_movements WHERE company_id=? AND transaction_id=?')->execute([$cid,$txId]);
            $pdo->prepare('DELETE FROM ledger_entries WHERE company_id=? AND transaction_id=?')->execute([$cid,$txId]);
            $tid=$txId; $auditAction='update';
        }else{
            if($doc==='')$doc=next_document_in_transaction($pdo,$cid,$type,$type==='sale'?'SI-':'PB-');
            $sellerId=$type==='sale'?resolve_company_seller_v250($pdo,$cid,$_POST['seller_id']??0,$defaultSellerId):null;
            $pdo->prepare('INSERT INTO transactions(company_id,party_id,txn_type,document_no,txn_date,due_date,subtotal,item_discount,invoice_discount,tax,direct_expense,total,paid,due,currency_code,status,notes,created_by,seller_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$cid,$partyParam,$type,$doc,$txnDate,$dueDate,$sub,$itemDisc,$invDisc,$tax,$direct,$total,$paid,$due,$u['currency_code'],'final',trim($_POST['notes']??''),$u['id'],$sellerId]);
            $tid=(int)$pdo->lastInsertId(); $auditAction='create';
        }
        $ins=$pdo->prepare('INSERT INTO transaction_items(transaction_id,item_id,bundle_parent_transaction_item_id,qty,unit_price,discount,tax,amount,item_description,item_warranty,item_weight_grams) VALUES(?,?,?,?,?,?,?,?,?,?,?)');$stock=$pdo->prepare('INSERT INTO stock_movements(company_id,item_id,transaction_id,movement_date,quantity,movement_type,note) VALUES(?,?,?,?,?,?,?)');$serialLink=$pdo->prepare('INSERT INTO transaction_item_serials(company_id,transaction_id,transaction_item_id,serial_id,movement_type) VALUES(?,?,?,?,?)');
        $cogs=0;
        $savedParentByRowKey=[]; foreach($validItems as [$iid,$q,$p,$d,$it,$serials,$lineDescription,$lineWarranty,$rowKey,$parentKey,$isBundleChild,$parentItemId,$requestedAmount,$unitWeightGrams]){$lineTax=0;$amount=(in_array($type,['sale','purchase'],true)&&$requestedAmount!==null)?max(0,(float)$requestedAmount):max(0,$q*$p-$d);$parentTxnItemId=($isBundleChild&&isset($savedParentByRowKey[$parentKey]))?(int)$savedParentByRowKey[$parentKey]:null;if($isBundleChild&&$parentTxnItemId===null)throw new RuntimeException('Bundle parent must appear before its included item.');$ins->execute([$tid,$iid,$parentTxnItemId,$q,$p,$d,$lineTax,$amount,$lineDescription?:null,$lineWarranty?:null,$unitWeightGrams]);$tiId=(int)$pdo->lastInsertId();if(!$isBundleChild)$savedParentByRowKey[$rowKey]=$tiId;if($it['item_type']==='product'){
                $movementQty = $type==='sale' ? -1*$q : $q;
                $movementType = $type==='sale' ? 'sale' : 'purchase';
                $stock->execute([$cid,$iid,$tid,$txnDate,$movementQty,$movementType,$doc]);
                if($type==='sale') $cogs+=max(0,$q*(float)$it['purchase_price']);
                if((int)($it['serial_tracked']??0)===1){
                    if($type==='purchase'){
                        foreach($serials as $sn){$qsn=$pdo->prepare('SELECT id,status FROM item_serials WHERE company_id=? AND item_id=? AND serial_number=? FOR UPDATE');$qsn->execute([$cid,$iid,$sn]);$ex=$qsn->fetch();if($ex && $ex['status']!=='void')throw new RuntimeException('Serial number already exists for '.$it['name'].': '.$sn);if($ex){$pdo->prepare('UPDATE item_serials SET status="available",purchase_transaction_id=?,sale_transaction_id=NULL WHERE id=?')->execute([$tid,$ex['id']]);$sid=(int)$ex['id'];}else{$pdo->prepare('INSERT INTO item_serials(company_id,item_id,serial_number,status,purchase_transaction_id) VALUES(?,?,?,?,?)')->execute([$cid,$iid,$sn,'available',$tid]);$sid=(int)$pdo->lastInsertId();}$serialLink->execute([$cid,$tid,$tiId,$sid,'purchase']);}
                    }else{$needed=(int)round($q);$chosen=[];if($serials){foreach($serials as $sn){$qsn=$pdo->prepare('SELECT id,status FROM item_serials WHERE company_id=? AND item_id=? AND serial_number=? FOR UPDATE');$qsn->execute([$cid,$iid,$sn]);$sr=$qsn->fetch();if(!$sr||$sr['status']!=='available')throw new RuntimeException('Serial not available: '.$sn);$chosen[]=(int)$sr['id'];}}else{$qsn=$pdo->prepare('SELECT id FROM item_serials WHERE company_id=? AND item_id=? AND status="available" ORDER BY id LIMIT '.$needed.' FOR UPDATE');$qsn->execute([$cid,$iid]);$chosen=array_map('intval',$qsn->fetchAll(PDO::FETCH_COLUMN));if(count($chosen)<$needed)throw new RuntimeException('Not enough available serial numbers for '.$it['name'].'; available serial stock: '.count($chosen));}foreach($chosen as $sid){$pdo->prepare('UPDATE item_serials SET status="sold",sale_transaction_id=? WHERE id=? AND company_id=?')->execute([$tid,$sid,$cid]);$serialLink->execute([$cid,$tid,$tiId,$sid,'sale']);}}
                }
            }}
        $pl=$pdo->prepare('INSERT INTO payment_lines(transaction_id,method,account_name,reference_no,amount,status) VALUES(?,?,?,?,?,?)');foreach($paymentRows as [$m,$acct,$ref,$a]){$pl->execute([$tid,$m,$acct?:null,$ref?:null,$a,'completed']);}
        $lines=[];
        foreach($paymentRows as [$m,$acct,$ref,$a]){
            [$payCode,$payName]=payment_account_code($m,$acct);
            if($type==='sale'){
                $lines[]=[$payCode,$payName,$a,0,$doc];
            }else{
                $lines[]=[$payCode,$payName,0,$a,$doc];
            }
        }
        if($type==='sale'){
            if($due>0)$lines[]=['1200','Accounts Receivable',$due,0,$doc];
            $netSales=max(0,$afterItem-$invDisc);$lines[]=['4000','Sales Revenue',0,$netSales,$doc];
            if($tax>0)$lines[]=['2100','Tax Payable',0,$tax,$doc];
            if($direct>0)$lines[]=['4200','Direct Expense Recovery',0,$direct,$doc];
            if($cogs>0){$lines[]=['5100','Cost of Goods Sold',$cogs,0,$doc];$lines[]=['1300','Inventory',0,$cogs,$doc];}
        }else{
            if($due>0)$lines[]=['2100','Accounts Payable',0,$due,$doc];
            $netPurchase=max(0,$afterItem-$invDisc);
            $serviceCost=0;$productCost=0;
            foreach($validItems as [$iid,$q,$p,$d,$it,$serials,$lineDescription,$lineWarranty]){ $amt=max(0,$q*$p-$d); if($it['item_type']==='product')$productCost+=$amt; else $serviceCost+=$amt; }
            if($productCost+$direct>0)$lines[]=['1300','Inventory',$productCost+$direct,0,$doc];
            if($serviceCost>0)$lines[]=['5200','Purchase / Service Cost',$serviceCost,0,$doc];
            if($tax>0)$lines[]=['1400','Input VAT / Tax',$tax,0,$doc];
            if($invDisc>0)$lines[]=['4300','Purchase Discount',0,$invDisc,$doc];
        }
        $debit=0;$credit=0;foreach($lines as $l){$debit+=round((float)$l[2],2);$credit+=round((float)$l[3],2);} $diff=round($debit-$credit,2);if(abs($diff)>0.01)throw new RuntimeException('Accounting entry is not balanced.');
        post_ledger($pdo,$cid,$tid,$txnDate,$lines);audit($auditAction,'transaction',$tid,['type'=>$type,'document'=>$doc,'total'=>$total,'paid'=>$paid,'due'=>$due]);
        $pdo->commit();flash('success',($type==='sale'?'Sale ':'Purchase Bill ').$doc.($auditAction==='update'?' updated successfully.':' saved successfully.'));if($saveAndPrint){redirect('sales?view='.$tid.'&autoprint=1');}redirect($type==='sale'?'sales?view='.$tid:'purchase?view='.$tid);
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        flash('error',$e->getMessage());
        $back=($type==='sale'?'sale-new':'purchase-new');
        redirect($txId>0 ? $back.'?edit='.$txId : $back);
    }
}


