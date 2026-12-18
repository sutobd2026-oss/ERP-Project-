<?php
if($route==='items'){
    $u=require_login();
    $cid=(int)$u['company_id'];
    $pdo=db();
    try{
        $pdo->exec('CREATE TABLE IF NOT EXISTS item_categories (
          item_id INT UNSIGNED NOT NULL,
          category_id INT UNSIGNED NOT NULL,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (item_id,category_id),
          KEY idx_item_categories_category (category_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec("INSERT IGNORE INTO item_categories(item_id,category_id)
                    SELECT id,category_id FROM items
                    WHERE category_id IS NOT NULL AND category_id>0");
    }catch(Throwable $e){ error_log('multi-category schema: '.$e->getMessage()); }

    /* v235: ensure independent item metadata fields.
       Do not backfill description into item_note here: this route runs on each
       request, so a repeated migration would move newly saved descriptions into
       notes. Description and Item Note are now kept independent. */
    static $itemMetaReady = false;
    if(!$itemMetaReady){
        $itemMetaReady = true;
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM items")->fetchAll(PDO::FETCH_COLUMN,0);
            foreach ([
                'item_note' => 'TEXT NULL',
                'warranty'  => 'VARCHAR(255) NULL',
                'location'  => 'VARCHAR(255) NULL',
                'weight_value' => 'DECIMAL(12,4) NULL',
                'weight_unit'  => "VARCHAR(2) NOT NULL DEFAULT 'g'",
            ] as $col=>$def) {
                if(!in_array($col,$cols,true)) {
                    $pdo->exec("ALTER TABLE items ADD COLUMN `$col` $def");
                }
            }
        } catch(Throwable $e) {
            error_log('v235 item metadata schema: '.$e->getMessage());
        }
    }
    $tab=$_GET['tab']??'products';
    if(!in_array($tab,['products','services','categories','units'],true))$tab='products';

    if($_SERVER['REQUEST_METHOD']==='POST' && in_array($_POST['item_tx_action']??'', ['delete_stock','duplicate_stock'], true)){
        check_csrf();
        $stockId=(int)($_POST['stock_id']??0);
        $itemId=(int)($_POST['item_id']??0);
        try{
            $st=$pdo->prepare('SELECT sm.*,i.name item_name FROM stock_movements sm JOIN items i ON i.id=sm.item_id WHERE sm.id=? AND sm.item_id=? AND sm.company_id=? LIMIT 1');
            $st->execute([$stockId,$itemId,$cid]); $sm=$st->fetch();
            if(!$sm) throw new RuntimeException('Stock transaction not found.');
            $act=$_POST['item_tx_action'];
            if($act==='delete_stock'){
                // Reversal entries are system-generated balancing movements.
                // Deleting one directly corrupts stock; linked transaction movements
                // must be changed through their source transaction instead.
                if((string)$sm['movement_type']==='reversal') throw new RuntimeException('System-generated Stock Reversal cannot be deleted manually. It is required to keep deleted Sale/Purchase stock balanced.');
                if($sm['transaction_id']!==null) throw new RuntimeException('This stock movement belongs to a transaction. Manage it from the original transaction instead.');
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM stock_movements WHERE id=? AND item_id=? AND company_id=?')->execute([$stockId,$itemId,$cid]);
                $pdo->commit(); audit('delete','stock_movement',$stockId,['item_id'=>$itemId,'movement_type'=>$sm['movement_type'],'quantity'=>$sm['quantity']]); flash('success','Stock transaction deleted.');
            }else{
                if((string)$sm['movement_type']==='reversal') throw new RuntimeException('System-generated Stock Reversal cannot be duplicated manually.');
                if($sm['transaction_id']!==null) throw new RuntimeException('This stock movement belongs to a transaction. Duplicate it from the source document instead.');
                $qty=(float)$sm['quantity'];
                $pdo->beginTransaction();
                $copyQty=$qty;
                $note='Duplicate of STK-'.$stockId;
                $pdo->prepare('INSERT INTO stock_movements(company_id,item_id,transaction_id,movement_date,quantity,unit_price,movement_type,note) VALUES(?,?,?,?,?,?,?,?)')->execute([$cid,$itemId,$sm['transaction_id'],$sm['movement_date'],$copyQty,$sm['unit_price'],$sm['movement_type'],$note]);
                $newId=(int)$pdo->lastInsertId();
                $pdo->commit(); audit('duplicate','stock_movement',$newId,['source_stock_movement'=>$stockId,'item_id'=>$itemId]); flash('success','Stock transaction duplicated as STK-'.$newId.'.');
            }
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();flash('error',$e->getMessage());}
        redirect('items?tab='.$tab.'&view='.$itemId);
    }
page_start('Items');
    $cid=(int)$u['company_id'];
    $pdo=db();
    $tab=$_GET['tab']??'products';
    if(!in_array($tab,['products','services','categories','units'],true))$tab='products';
    $editId=(int)($_GET['edit']??0);
    $selected=null;
    if(isset($_GET['view']) && !isset($_GET['edit'])){
        $vid=(int)$_GET['view'];
        try{
            $st=$pdo->prepare('SELECT i.*,c.name category_name,u.name unit_name,u.symbol unit_symbol,
                         COALESCE((SELECT SUM(sm.quantity) FROM stock_movements sm WHERE sm.company_id=i.company_id AND sm.item_id=i.id),0) current_stock,
                         COALESCE((SELECT SUM(rti.qty)
                           FROM transaction_items rti
                           JOIN transactions rt ON rt.id=rti.transaction_id AND rt.company_id=i.company_id
                           WHERE rti.item_id=i.id AND rt.txn_type="delivery_challan"
                             AND rt.deleted_at IS NULL
                             AND LOWER(COALESCE(rt.status,"")) NOT IN ("cancelled","deleted","converted")
                                            AND NOT EXISTS (SELECT 1 FROM transaction_links rtl
                               WHERE rtl.company_id=rt.company_id
                                 AND rtl.from_transaction_id=rt.id AND rtl.relation_type="challan_to_sale")
                         ),0) reserve_qty
                         FROM items i LEFT JOIN categories c ON c.id=i.category_id LEFT JOIN units u ON u.id=i.unit_id WHERE i.id=? AND i.company_id=? LIMIT 1');
            $st->execute([$vid,$cid]);$selected=$st->fetch()?:null;
            if($selected && $selected['item_type']==='product') $selected['bundle_components']=bundle_components_for_parent($pdo,$cid,(int)$selected['id']);
        }catch(Throwable $e){ error_log('Items selected view failed: '.$e->getMessage()); $selected=null; }
    }
    if($_SERVER['REQUEST_METHOD']==='POST'){
        check_csrf();
        $action=$_POST['action']??'';
        try{
            if($action==='save_bundle'){
                // Run the migration at the point of use, then gracefully support
                // older installations whose item_bundles table still lacks sort_order.
                ensure_bundle_schema();
                $bundleColumns=$pdo->query('SHOW COLUMNS FROM item_bundles')->fetchAll(PDO::FETCH_COLUMN,0);
                if(!$bundleColumns) throw new RuntimeException('Bundle storage is not available. Please check the database permissions.');
                $bundleHasSort=in_array('sort_order',$bundleColumns,true);
                $bundleHasPrice=in_array('unit_price',$bundleColumns,true);
                if(!$bundleHasPrice) throw new RuntimeException('Bundle price storage is not ready. Please check the database schema permissions and reload Items.');
                $parentId=(int)($_POST['parent_item_id']??0);
                if($parentId<=0) throw new RuntimeException('Bundle product not found.');
                $st=$pdo->prepare('SELECT id,name,item_type,active FROM items WHERE id=? AND company_id=? LIMIT 1');
                $st->execute([$parentId,$cid]); $parent=$st->fetch();
                if(!$parent || (int)$parent['active']!==1) throw new RuntimeException('Bundle product not found.');
                if($parent['item_type']!=='product') throw new RuntimeException('Only products can have included items.');
                $ids=(array)($_POST['component_item_id']??[]); $qtys=(array)($_POST['component_qty']??[]); $prices=(array)($_POST['component_price']??[]); $clean=[]; $seen=[]; $sort=0;
                foreach($ids as $i=>$raw){
                    $componentId=(int)$raw; $qty=(float)($qtys[$i]??0); $price=max(0,(float)($prices[$i]??0)); if($componentId<=0||$qty<=0)continue;
                    if($componentId===$parentId)throw new RuntimeException('A product cannot include itself.');
                    if(isset($seen[$componentId]))throw new RuntimeException('The same included item cannot be added twice.');
                    $st=$pdo->prepare('SELECT id,item_type,active FROM items WHERE id=? AND company_id=? LIMIT 1');$st->execute([$componentId,$cid]);$component=$st->fetch();
                    if(!$component || (int)$component['active']!==1)throw new RuntimeException('Included item not found.');
                    if($component['item_type']!=='product')throw new RuntimeException('Only products can be included in a bundle.');
                    $seen[$componentId]=true;$clean[]=[$componentId,$qty,$price,$sort++];
                }
                $pdo->beginTransaction();
                try{
                    $pdo->prepare('DELETE FROM item_bundles WHERE company_id=? AND parent_item_id=?')->execute([$cid,$parentId]);
                    if($bundleHasSort && $bundleHasPrice){
                        $ins=$pdo->prepare('INSERT INTO item_bundles(company_id,parent_item_id,component_item_id,quantity,unit_price,sort_order) VALUES(?,?,?,?,?,?)');
                    }elseif($bundleHasPrice){
                        $ins=$pdo->prepare('INSERT INTO item_bundles(company_id,parent_item_id,component_item_id,quantity,unit_price) VALUES(?,?,?,?,?)');
                    }elseif($bundleHasSort){
                        $ins=$pdo->prepare('INSERT INTO item_bundles(company_id,parent_item_id,component_item_id,quantity,sort_order) VALUES(?,?,?,?,?)');
                    }else{
                        $ins=$pdo->prepare('INSERT INTO item_bundles(company_id,parent_item_id,component_item_id,quantity) VALUES(?,?,?,?)');
                    }
                    foreach($clean as $r){
                        if($bundleHasSort && $bundleHasPrice)$ins->execute([$cid,$parentId,$r[0],$r[1],$r[2],$r[3]]);
                        elseif($bundleHasPrice)$ins->execute([$cid,$parentId,$r[0],$r[1],$r[2]]);
                        elseif($bundleHasSort)$ins->execute([$cid,$parentId,$r[0],$r[1],$r[3]]);
                        else $ins->execute([$cid,$parentId,$r[0],$r[1]]);
                    }
                    $pdo->commit();
                }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
                audit('update','item_bundle',$parentId,['component_count'=>count($clean)]);flash('success',count($clean)?'Bundle items saved successfully.':'Bundle items cleared.');redirect('items?tab='.$tab.'&view='.$parentId);
            }
            if($action==='save_item'){
                // Edit forms submit back without the ?edit=ID query string.
                // Prefer the posted item_id so the current item is excluded from duplicate-name validation.
                $saveEditId=(int)($_POST['item_id']??$editId);
                $type=($_POST['item_type']??'product')==='service'?'service':'product';
                $name=trim($_POST['name']??'');
                $code=trim($_POST['code']??'');
                // Barcode is managed separately from Add/Edit Item. Preserve an existing barcode on edit.
                $barcode='';
                if($saveEditId){
                    $keep=$pdo->prepare('SELECT barcode FROM items WHERE id=? AND company_id=? LIMIT 1');
                    $keep->execute([$saveEditId,$cid]);
                    $keepRow=$keep->fetch();
                    $barcode=(string)($keepRow['barcode']??'');
                }
                if($name==='')throw new RuntimeException('Item name is required.');
                // Item names must be unique within the same company (case/space insensitive).
                $dupSql='SELECT id FROM items WHERE company_id=? AND active=1 AND LOWER(TRIM(name))=LOWER(TRIM(?))';
                $dupParams=[$cid,$name];
                if($saveEditId){ $dupSql.=' AND id<>?'; $dupParams[]=$saveEditId; }
                $dupSql.=' LIMIT 1';
                $dupSt=$pdo->prepare($dupSql); $dupSt->execute($dupParams);
                if($dupSt->fetch()) throw new RuntimeException('An item with this name already exists.');
                $categoryIds=array_values(array_unique(array_map('intval',(array)($_POST['category_ids']??[]))));
                if(!$categoryIds && !empty($_POST['category_id'])) $categoryIds=[(int)$_POST['category_id']];
                if($categoryIds){
                    $ph=implode(',',array_fill(0,count($categoryIds),'?'));
                    $cs=$pdo->prepare("SELECT id,type FROM categories WHERE company_id=? AND id IN ($ph)");
                    $cs->execute(array_merge([$cid],$categoryIds));
                    $validCats=$cs->fetchAll(PDO::FETCH_KEY_PAIR);
                    $categoryIds=array_values(array_filter($categoryIds,fn($v)=>isset($validCats[$v]) && $validCats[$v]===$type));
                }
                $categoryId=$categoryIds[0]??null;
                $unitId=(int)($_POST['unit_id']??0)?:null;
                $sale=(float)($_POST['sale_price']??0);$wh=(float)($_POST['wholesale_price']??0);$minWh=(float)($_POST['min_wholesale_qty']??0);$buy=(float)($_POST['purchase_price']??0);
                $opening=$type==='product'?(float)($_POST['opening_stock']??0):0;$low=$type==='product'?(float)($_POST['low_stock_limit']??0):0;
                $weightRaw=trim((string)($_POST['weight_value']??''));
                if($weightRaw!=='' && (!is_numeric($weightRaw) || (float)$weightRaw<0)) throw new RuntimeException('Product weight must be a number greater than or equal to zero.');
                $weightValue=$weightRaw===''?null:(float)$weightRaw;
                $weightUnit='kg'; // Product Weight is now always entered and stored in kilograms.
                if($saveEditId){
                    $st=$pdo->prepare('SELECT * FROM items WHERE id=? AND company_id=? LIMIT 1');$st->execute([$saveEditId,$cid]);$old=$st->fetch();if(!$old)throw new RuntimeException('Item not found.');
                    $pdo->prepare('UPDATE items SET item_type=?,name=?,code=?,barcode=?,serial_tracked=?,category_id=?,unit_id=?,sale_price=?,wholesale_price=?,min_wholesale_qty=?,purchase_price=?,low_stock_limit=?,description=?,item_note=?,warranty=?,location=?,weight_value=?,weight_unit=? WHERE id=? AND company_id=?')->execute([$type,$name,$code?:null,$barcode?:null,($type==='product' && !empty($_POST['serial_tracked']))?1:0,$categoryId,$unitId,$sale,$wh,$minWh,$buy,$low,trim($_POST['description']??'')?:null,trim($_POST['item_note']??'')?:null,trim($_POST['warranty']??'')?:null,trim($_POST['location']??'')?:null,$weightValue,$weightUnit,$saveEditId,$cid]);
                    $id=$saveEditId;
                    $pdo->prepare('DELETE FROM item_categories WHERE item_id=?')->execute([$id]);
                    if($categoryIds){
                        $insCat=$pdo->prepare('INSERT IGNORE INTO item_categories(item_id,category_id) VALUES(?,?)');
                        foreach($categoryIds as $catId)$insCat->execute([$id,$catId]);
                    }
                    if($type==='product' && abs($opening-(float)$old['opening_stock'])>0.0001){
                        $delta=$opening-(float)$old['opening_stock'];
                        $pdo->prepare('UPDATE items SET opening_stock=? WHERE id=? AND company_id=?')->execute([$opening,$id,$cid]);
                        if(abs($delta)>0.0001){
                            $pdo->prepare('INSERT INTO stock_movements(company_id,item_id,movement_date,quantity,unit_price,movement_type,note) VALUES(?,?,?,?,?,?,?)')
                               ->execute([$cid,$id,date('Y-m-d'),$delta,$buy>0?$buy:(float)$old['purchase_price'],'opening_adjustment','Opening stock edited']);
                        }
                    }
                    try{audit('update','item',$id,['name'=>$name,'type'=>$type]);}catch(Throwable $auditError){error_log('item update audit failed: '.$auditError->getMessage());}flash('success','Item updated successfully.');
                }else{
                    $pdo->beginTransaction();
                    try {
                        $pdo->prepare('INSERT INTO items(company_id,item_type,name,code,barcode,serial_tracked,category_id,unit_id,sale_price,wholesale_price,min_wholesale_qty,purchase_price,opening_stock,low_stock_limit,description,item_note,warranty,location,weight_value,weight_unit) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$cid,$type,$name,$code?:null,$barcode?:null,($type==='product' && !empty($_POST['serial_tracked']))?1:0,$categoryId,$unitId,$sale,$wh,$minWh,$buy,$opening,$low,trim($_POST['description']??'')?:null,trim($_POST['item_note']??'')?:null,trim($_POST['warranty']??'')?:null,trim($_POST['location']??'')?:null,$weightValue,$weightUnit]);
                        $id=(int)$pdo->lastInsertId();
                        if($categoryIds){
                            $insCat=$pdo->prepare('INSERT IGNORE INTO item_categories(item_id,category_id) VALUES(?,?)');
                            foreach($categoryIds as $catId)$insCat->execute([$id,$catId]);
                        }
                        if($type==='product' && abs($opening)>0.0001){
                            $pdo->prepare('INSERT INTO stock_movements(company_id,item_id,movement_date,quantity,unit_price,movement_type,note) VALUES(?,?,?,?,?,?,?)')
                                ->execute([$cid,$id,date('Y-m-d'),$opening,$buy,'opening_stock','Opening Stock']);
                        }
                        $pdo->commit();
                    } catch(Throwable $txe) {
                        if($pdo->inTransaction())$pdo->rollBack();
                        throw $txe;
                    }
                    try{audit('create','item',$id,['name'=>$name,'type'=>$type,'opening_stock'=>$opening]);}catch(Throwable $auditError){error_log('item create audit failed: '.$auditError->getMessage());}flash('success','Item added successfully.');
                }
                $targetTab=$type==='service'?'services':'products';
                $targetUrl=url('items').'?'.http_build_query(['tab'=>$targetTab,'view'=>(int)$id]);
                header('Location: '.$targetUrl, true, 302);
                exit;
            }
            if($action==='save_item_note'){
                $iid=(int)($_POST['item_id']??0);
                $note=trim((string)($_POST['item_note']??''));
                if($iid<=0) throw new RuntimeException('Item not found.');
                $st=$pdo->prepare('SELECT id,name FROM items WHERE id=? AND company_id=? AND active=1 LIMIT 1');
                $st->execute([$iid,$cid]); $it=$st->fetch();
                if(!$it) throw new RuntimeException('Item not found.');
                $pdo->prepare('UPDATE items SET item_note=? WHERE id=? AND company_id=?')->execute([$note!==''?$note:null,$iid,$cid]);
                audit('update','item_note',$iid,['item_id'=>$iid,'note'=>$note]);
                flash('success',$note!==''?'Item note saved successfully.':'Item note removed successfully.');
                redirect('items?tab='.$tab.'&view='.$iid);
            }
            if($action==='save_category'){
                $name=trim($_POST['name']??'');$type=$_POST['type']==='service'?'service':'product';if($name==='')throw new RuntimeException('Category name is required.');
                $pdo->prepare('INSERT INTO categories(company_id,name,type) VALUES(?,?,?)')->execute([$cid,$name,$type]);flash('success','Category added.');redirect('items?tab=categories');
            }
            if($action==='save_unit'){
                $name=trim($_POST['name']??'');$symbol=trim($_POST['symbol']??'');if($name==='')throw new RuntimeException('Unit name is required.');
                $pdo->prepare('INSERT INTO units(company_id,name,symbol) VALUES(?,?,?)')->execute([$cid,$name,$symbol?:null]);flash('success','Unit added.');redirect('items?tab=units');
            }
            if($action==='edit_category'){
                $id=(int)($_POST['id']??0);
                $name=trim($_POST['name']??'');
                $type=$_POST['type']==='service'?'service':'product';
                if($id<=0||$name==='') throw new RuntimeException('Category name is required.');
                $st=$pdo->prepare('SELECT id FROM categories WHERE id=? AND company_id=? LIMIT 1');
                $st->execute([$id,$cid]); if(!$st->fetch()) throw new RuntimeException('Category not found.');
                $pdo->prepare('UPDATE categories SET name=?, type=? WHERE id=? AND company_id=?')->execute([$name,$type,$id,$cid]);
                audit('update','category',$id,['name'=>$name,'type'=>$type]);
                flash('success','Category updated.');
                redirect('items?tab=categories');
            }
            if($action==='delete_category'){
                $id=(int)($_POST['id']??0);
                $st=$pdo->prepare('SELECT id,name FROM categories WHERE id=? AND company_id=? LIMIT 1');
                $st->execute([$id,$cid]); $cat=$st->fetch();
                if(!$cat) throw new RuntimeException('Category not found.');
                $st=$pdo->prepare('SELECT COUNT(DISTINCT item_id) FROM item_categories ic JOIN items ii ON ii.id=ic.item_id AND ii.company_id=? AND ii.active=1 WHERE ic.category_id=?');
                $st->execute([$cid,$id]); $count=(int)$st->fetchColumn();
                if($count>0) throw new RuntimeException('This category cannot be deleted because '.$count.' active item(s) use it. Reassign those items first.');
                $pdo->prepare('DELETE FROM categories WHERE id=? AND company_id=?')->execute([$id,$cid]);
                audit('delete','category',$id,['name'=>$cat['name']]);
                flash('success','Category deleted.');
                redirect('items?tab=categories');
            }
            if($action==='edit_unit'){
                $id=(int)($_POST['id']??0);
                $name=trim($_POST['name']??'');
                $symbol=trim($_POST['symbol']??'');
                if($id<=0||$name==='') throw new RuntimeException('Unit name is required.');
                $st=$pdo->prepare('SELECT id FROM units WHERE id=? AND company_id=? LIMIT 1');
                $st->execute([$id,$cid]); if(!$st->fetch()) throw new RuntimeException('Unit not found.');
                $pdo->prepare('UPDATE units SET name=?, symbol=? WHERE id=? AND company_id=?')->execute([$name,$symbol?:null,$id,$cid]);
                audit('update','unit',$id,['name'=>$name,'symbol'=>$symbol]);
                flash('success','Unit updated.');
                redirect('items?tab=units');
            }
            if($action==='delete_unit'){
                $id=(int)($_POST['id']??0);
                $st=$pdo->prepare('SELECT id,name FROM units WHERE id=? AND company_id=? LIMIT 1');
                $st->execute([$id,$cid]); $unit=$st->fetch();
                if(!$unit) throw new RuntimeException('Unit not found.');
                $st=$pdo->prepare('SELECT COUNT(*) FROM items WHERE unit_id=? AND company_id=? AND active=1');
                $st->execute([$id,$cid]); $count=(int)$st->fetchColumn();
                if($count>0) throw new RuntimeException('This unit cannot be deleted because '.$count.' active item(s) use it. Reassign those items first.');
                $pdo->prepare('DELETE FROM units WHERE id=? AND company_id=?')->execute([$id,$cid]);
                audit('delete','unit',$id,['name'=>$unit['name']]);
                flash('success','Unit deleted.');
                redirect('items?tab=units');
            }
            if($action==='adjust_stock'){
                $iid=(int)($_POST['item_id']??0);$qty=(float)($_POST['quantity']??0);$mode=$_POST['mode']==='reduce'?'reduce':'add';$note=trim($_POST['note']??'');$adjustmentDate=$_POST['adjustment_date']??date('Y-m-d');$atPrice=(float)($_POST['at_price']??0);
                if($iid<=0||$qty<=0)throw new RuntimeException('Enter a quantity greater than zero.');
                if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$adjustmentDate))$adjustmentDate=date('Y-m-d');
                $st=$pdo->prepare('SELECT id,item_type,name,purchase_price FROM items WHERE id=? AND company_id=? AND active=1');$st->execute([$iid,$cid]);$it=$st->fetch();if(!$it||$it['item_type']!=='product')throw new RuntimeException('Only product stock can be adjusted.');
                $movementQty=$mode==='reduce' ? -$qty : $qty;
                $movementType=$mode==='reduce' ? 'manual_reduce' : 'manual_add';
                $detail=$note?:($mode==='reduce'?'Manual stock reduction':'Manual stock addition');
                $pdo->prepare('INSERT INTO stock_movements(company_id,item_id,movement_date,quantity,unit_price,movement_type,note) VALUES(?,?,?,?,?,?,?)')->execute([$cid,$iid,$adjustmentDate,$movementQty,$atPrice>0?$atPrice:(float)$it['purchase_price'],$movementType,$detail]);
                audit('adjust','item',$iid,['mode'=>$mode,'quantity'=>$qty,'signed_quantity'=>$movementQty,'at_price'=>$atPrice,'adjustment_date'=>$adjustmentDate,'note'=>$note]);flash('success',$mode==='reduce'?'Stock reduced successfully.':'Stock added successfully.');redirect('items?tab='.$tab.'&view='.$iid);
            }
            if($action==='generate_barcode'){
                $iid=(int)($_POST['item_id']??0);
                if($iid<=0) throw new RuntimeException('Item not found.');
                $st=$pdo->prepare('SELECT id,name,barcode FROM items WHERE id=? AND company_id=? AND active=1 LIMIT 1');
                $st->execute([$iid,$cid]); $it=$st->fetch();
                if(!$it) throw new RuntimeException('Item not found.');
                if(trim((string)($it['barcode']??''))!==''){
                    flash('success','This item already has a barcode.');
                    redirect('items?tab='.($it['item_type']==='service'?'services':'products').'&view='.$iid);
                }
                do {
                    $barcode='20'.str_pad((string)$cid,4,'0',STR_PAD_LEFT).date('ymdHis').random_int(0,9);
                    $chk=$pdo->prepare('SELECT COUNT(*) FROM items WHERE barcode=? AND company_id=?');
                    $chk->execute([$barcode,$cid]);
                } while((int)$chk->fetchColumn()>0);
                $pdo->prepare('UPDATE items SET barcode=? WHERE id=? AND company_id=?')->execute([$barcode,$iid,$cid]);
                audit('generate_barcode','item',$iid,['barcode'=>$barcode]);
                flash('success','Barcode assigned: '.$barcode);
                redirect('items?tab='.($it['item_type']==='service'?'services':'products').'&view='.$iid);
            }
            if($action==='delete_item'){
                $iid=(int)($_POST['item_id']??0);
                $st=$pdo->prepare('SELECT id,name,item_type,active FROM items WHERE id=? AND company_id=? LIMIT 1');
                $st->execute([$iid,$cid]);$item=$st->fetch();
                if(!$item) throw new RuntimeException('Item not found.');
                $txc=$pdo->prepare('SELECT COUNT(*) FROM transaction_items ti JOIN transactions t ON t.id=ti.transaction_id WHERE ti.item_id=? AND t.company_id=?');
                $txc->execute([$iid,$cid]);$transactionCount=(int)$txc->fetchColumn();
                if($transactionCount>0) throw new RuntimeException('This item cannot be deleted because it has '.$transactionCount.' transaction(s). Delete all transactions linked to this item first.');
                $pdo->prepare('UPDATE items SET active=0 WHERE id=? AND company_id=?')->execute([$iid,$cid]);audit('delete','item',$iid);flash('success','Item moved to Recycle Bin.');redirect('items');
            }
        }catch(Throwable $e){
            flash('error',$e->getCode()==='23000'?'This name already exists.':$e->getMessage());
            if(($action??'')==='save_bundle' && (int)($_POST['parent_item_id']??0)>0){
                redirect('items?tab='.$tab.'&view='.(int)$_POST['parent_item_id']);
            }
            redirect('items'.($editId?'?edit='.$editId:''));
        }
    }
    $items=[];
    try{$items=get_items($cid);}catch(Throwable $e){error_log('Items list load failed: '.$e->getMessage());}
    // Do not auto-select the first item on a normal /items visit.
    // A saved/new item is selected explicitly through ?view=<id>.
    $catRows=[];
    try{$cats=$pdo->prepare('SELECT id,name,type FROM categories WHERE company_id=? ORDER BY type,name');$cats->execute([$cid]);$catRows=$cats->fetchAll();}catch(Throwable $e){error_log('Items category list load failed: '.$e->getMessage());}
    $unitRows=[];
    try{$units=$pdo->prepare('SELECT id,name,symbol FROM units WHERE company_id=? ORDER BY name');$units->execute([$cid]);$unitRows=$units->fetchAll();}catch(Throwable $e){error_log('Items unit list load failed: '.$e->getMessage());}
    $edit=null;
    $editCategoryIds=[];
    if($editId){
        try{
            $cs=$pdo->prepare('SELECT category_id FROM item_categories WHERE item_id=? ORDER BY category_id');$cs->execute([$editId]);
            $editCategoryIds=array_map('intval',$cs->fetchAll(PDO::FETCH_COLUMN));
        }catch(Throwable $e){}
    }
    if($editId){$st=$pdo->prepare('SELECT * FROM items WHERE id=? AND company_id=? AND active=1');$st->execute([$editId,$cid]);$edit=$st->fetch()?:null;
        if(!$editCategoryIds && $edit && !empty($edit['category_id'])) $editCategoryIds=[(int)$edit['category_id']];
    }
    /** v233: Items workspace UI restore. Keep all four tabs visible and use a wider left master column. */
    echo '<style id="sense-items-ui-v233">

      .items-shell .items-workspace{grid-template-columns:360px minmax(0,1fr)!important;}
      .items-shell .item-master{min-width:0!important;}
      .items-shell .item-master-toolbar{gap:10px;}
      /* Products toolbar: keep Add Item and search on one clean row. */
      .items-shell .item-products-toolbar{height:auto!important;display:flex!important;align-items:center!important;gap:10px!important;padding:12px 10px!important;}
      .items-shell .item-products-toolbar .item-add-btn{margin:0!important;flex:0 0 auto!important;border-radius:6px!important;white-space:nowrap;}
      .items-shell .item-products-toolbar .item-search-wrap{flex:1 1 auto!important;min-width:0!important;padding:0!important;border:0!important;background:transparent!important;}
      .items-shell .item-products-toolbar .item-search-wrap input{display:block;width:100%!important;min-width:0!important;height:38px;box-sizing:border-box;}
      .items-shell .item-master-head{grid-template-columns:minmax(0,1fr) 174px!important;height:39px!important;}
      .items-shell .item-master-sort-head-v1{display:flex;flex-direction:row;align-items:center;justify-content:flex-end;gap:6px;min-width:0;width:100%;color:#6b7581;font-size:11px;font-weight:700;line-height:1.1;white-space:nowrap;}
      .items-shell .item-quantity-sort-v1{width:96px;flex:0 0 96px;min-width:0;height:27px;box-sizing:border-box;padding:2px 4px;border:1px solid #d8dee7;border-radius:5px;background:#fff;color:#475569;font:500 10px/1.2 Roboto,Arial,sans-serif;}
      .items-shell .item-master-row{grid-template-columns:minmax(0,1fr) 70px 34px!important;}
      .items-shell .item-master-name{font-size:13px;}
      .items-shell .item-master-meta{font-size:10.5px;}
      .items-shell .item-detail-area{min-width:0;}
      .items-shell .master-search-v233{width:100%;box-sizing:border-box;border:1px solid #d8dee7;border-radius:7px;padding:9px 10px;background:#fff;outline:0;}
      .items-shell .master-search-v233:focus{border-color:#1987f0;box-shadow:0 0 0 2px rgba(25,135,240,.08);}
      .items-shell .category-list-head-v233,.items-shell .unit-list-head-v233{display:grid;grid-template-columns:minmax(0,1fr) 72px;align-items:center;height:39px;padding:0 12px;border-top:1px solid #e4e8ed;border-bottom:1px solid #e4e8ed;background:#fff;color:#6b7581;font-size:12px;font-weight:600;}
      .items-shell .master-list-v233{max-height:calc(100vh - 235px);overflow-y:auto;background:#fff;}
      .items-shell .master-row-v233{display:grid;grid-template-columns:minmax(0,1fr) 78px;gap:8px;align-items:center;padding:11px 10px;border-bottom:1px solid #eef1f4;background:#fff;text-decoration:none;color:inherit;}
      .items-shell .master-row-v233:hover,.items-shell .master-row-v233.selected{background:#cfe7f5;}
      .items-shell .master-row-v233 strong{font-size:13px;color:#4e5966;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
      .items-shell .master-row-v233 small{font-size:10px;color:#9aa3ad;margin-top:2px;display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
      .items-shell .master-type-v233{text-align:right;font-size:11px;color:#738297;font-weight:600;}
      .items-shell .master-symbol-v233{text-align:right;font-size:11px;color:#738297;font-weight:600;}
      .items-shell .master-empty-v233{padding:24px 14px;color:#718096;font-size:13px;text-align:center;}
      .items-shell .selected-row-v233{background:#f4f8fc;}
      @media(max-width:900px){
        .items-shell .items-workspace{grid-template-columns:1fr!important;}
        .items-shell .item-master{min-width:0!important;}
        .items-shell .master-list-v233,.items-shell .item-master-list{max-height:350px;}
      }
    </style>';
    if($tab==='categories'){
        $selectedCatId=(int)($_GET['cat_view']??0);
        ?><div class="items-shell">
          <div class="items-tabsbar">
            <a href="<?=e(url('items?tab=products'))?>">PRODUCTS</a>
            <a href="<?=e(url('items?tab=services'))?>">SERVICES</a>
            <a class="active" href="<?=e(url('items?tab=categories'))?>">CATEGORY</a>
            <a href="<?=e(url('items?tab=units'))?>">UNITS</a>
          </div>
          <div class="items-workspace">
            <aside class="item-master panel">
              <div class="item-master-toolbar">
                <div class="item-search-wrap"><input id="categorySearchV233" class="master-search-v233" placeholder="Search categories" oninput="filterMasterV233('categorySearchV233','categoryListV233')"></div>
                <button type="button" class="btn item-add-btn" onclick="openModal('categoryModal')">＋ Add Category</button>
               
              </div>
              <div class="category-list-head-v233"><span>CATEGORY</span><span>TYPE</span></div>
              
              <div id="categoryListV233" class="master-list-v233">
                <?php if($catRows): foreach($catRows as $c): ?>
                  <a class="master-row-v233 <?=($selectedCatId===(int)$c['id'])?'selected':''?>" data-master-search="<?=e(strtolower($c['name'].' '.$c['type']))?>" href="<?=e(url('items?tab=categories&cat_view='.(int)$c['id']))?>">
                    <span><strong><?=e($c['name'])?></strong><small><?=e(ucfirst($c['type']))?> category</small></span>
                    <span class="master-type-v233"><?=e(ucfirst($c['type']))?></span>
                  </a>
                <?php endforeach; else: ?><div class="master-empty-v233">No categories yet.</div><?php endif; ?>
              </div>
            </aside>
            <section class="item-detail-area">
              <?php
                $selectedCategory=null; $categoryItems=[];
                if($selectedCatId>0){
                    $cs=$pdo->prepare('SELECT id,name,type FROM categories WHERE id=? AND company_id=? LIMIT 1');
                    $cs->execute([$selectedCatId,$cid]); $selectedCategory=$cs->fetch()?:null;
                    if($selectedCategory){
                        $isql='SELECT i.id,i.name,i.code,i.item_type,i.sale_price,i.purchase_price,u.symbol unit_symbol,
                               COALESCE((SELECT SUM(sm.quantity) FROM stock_movements sm
                                         WHERE sm.company_id=i.company_id AND sm.item_id=i.id
                                           ),0) current_stock
                               FROM item_categories ic
                               JOIN items i ON i.id=ic.item_id AND i.company_id=? AND i.active=1
                               LEFT JOIN units u ON u.id=i.unit_id
                               WHERE ic.category_id=?
                               ORDER BY i.name ASC';
                        $ist=$pdo->prepare($isql); $ist->execute([$cid,$selectedCatId]); $categoryItems=$ist->fetchAll();
                    }
                }
              ?>
              <div class="item-detail-card panel">
                <div class="item-detail-top">
                  <div>
                    <h2><?= $selectedCategory ? e($selectedCategory['name']) : 'CATEGORIES' ?></h2>
                    <div class="item-subline">
                      <?= $selectedCategory ? 'Items in this category' : 'Manage product and service categories' ?>
                    </div>
                  </div>
                  <?php if(has_permission('items.add')): ?><button class="btn primary" onclick="openModal('categoryModal')">⊕ Add Category</button><?php endif; ?>
                </div>
              </div>

              <?php if($selectedCategory): ?>
                <div class="panel category-items-panel-v204" style="margin-top:8px">
                  <div class="panel-head">
                    <h2>Items in <?=e($selectedCategory['name'])?></h2>
                    <span class="subtle"><?=count($categoryItems)?> item<?=count($categoryItems)===1?'':'s'?></span>
                  </div>
                  <div class="table-wrap">
                    <table>
                      <thead>
                        <tr><th>ITEM</th><th>TYPE</th><th>STOCK</th><th>SALE PRICE</th><th>UNIT</th></tr>
                      </thead>
                      <tbody>
                        <?php if($categoryItems): foreach($categoryItems as $ci): ?>
                          <tr>
                            <td>
                              <a class="category-item-link-v204" href="<?=e(url('items?tab='.($ci['item_type']==='service'?'services':'products').'&view='.(int)$ci['id']))?>">
                                <strong><?=e($ci['name'])?></strong>
                                <?php if(!empty($ci['code'])): ?><small><?=e($ci['code'])?></small><?php endif; ?>
                              </a>
                            </td>
                            <td><?=e(ucfirst($ci['item_type']))?></td>
                            <td class="<?=((float)$ci['current_stock']<0)?'category-stock-negative-v204':''?>"><?= $ci['item_type']==='service'?'—':e(qty((float)$ci['current_stock'])) ?></td>
                            <td><?=e(money((float)$ci['sale_price']))?></td>
                            <td><?=e($ci['unit_symbol']??'—')?></td>
                          </tr>
                        <?php endforeach; else: ?>
                          <tr><td colspan="5" class="subtle" style="padding:24px">No items are assigned to this category yet.</td></tr>
                        <?php endif; ?>
                      </tbody>
                    </table>
                  </div>
                </div>
              <?php else: ?>
                <div class="panel" style="margin-top:8px">
                  <div class="panel-head"><h2>Category List</h2><span class="subtle"><?=count($catRows)?> total</span></div>
                  <div class="table-wrap"><table><thead><tr><th>NAME</th><th>TYPE</th><th>ACTION</th></tr></thead><tbody>
                    <?php foreach($catRows as $c): ?>
                      <tr><td><strong><?=e($c['name'])?></strong></td><td><?=e(ucfirst($c['type']))?></td><td><?php if(has_permission('items.edit')): ?><button type="button" class="btn small" onclick="openCategoryEdit(<?= (int)$c['id']?>,<?=json_encode($c['name'])?>,<?=json_encode($c['type'])?>)">Edit</button><?php endif; ?> <?php if(has_permission('items.delete')): ?><form method="post" style="display:inline" onsubmit="return confirm('Delete this category?')"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="delete_category"><input type="hidden" name="id" value="<?=$c['id']?>"><button class="btn small danger" type="submit">Delete</button></form><?php endif; ?></td></tr>
                    <?php endforeach; if(!$catRows): ?><tr><td colspan="3" class="subtle">No categories yet.</td></tr><?php endif; ?>
                  </tbody></table></div>
                </div>
              <?php endif; ?>
            </section>          </div>
        </div>
        <div class="modal-backdrop" id="categoryModal" onclick="if(event.target===this)closeModal('categoryModal')"><div class="modal"><div class="modal-head"><h2>Add Category</h2><button class="close" type="button" onclick="closeModal('categoryModal')">×</button></div><form method="post"><div class="form-body"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="save_category"><div class="grid2"><div class="form-group"><label>Category Name*</label><input name="name" required></div><div class="form-group"><label>Type</label><select name="type"><option value="product">Product</option><option value="service">Service</option></select></div></div></div><div class="form-footer"><button type="button" class="btn" onclick="closeModal('categoryModal')">Cancel</button><button class="btn primary">Save</button></div></form></div></div>
        <div class="modal-backdrop" id="categoryEditModal" onclick="if(event.target===this)closeModal('categoryEditModal')"><div class="modal"><div class="modal-head"><h2>Edit Category</h2><button class="close" type="button" onclick="closeModal('categoryEditModal')">×</button></div><form method="post"><div class="form-body"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="edit_category"><input type="hidden" name="id" id="categoryEditId"><div class="grid2"><div class="form-group"><label>Category Name*</label><input name="name" id="categoryEditName" required></div><div class="form-group"><label>Type</label><select name="type" id="categoryEditType"><option value="product">Product</option><option value="service">Service</option></select></div></div></div><div class="form-footer"><button type="button" class="btn" onclick="closeModal('categoryEditModal')">Cancel</button><button class="btn primary">Update</button></div></form></div></div>
        <script>function openCategoryEdit(id,name,type){document.getElementById('categoryEditId').value=id;document.getElementById('categoryEditName').value=name;document.getElementById('categoryEditType').value=type;openModal('categoryEditModal')}function filterMasterV233(inputId,listId){var q=(document.getElementById(inputId)?.value||'').toLowerCase().trim();document.querySelectorAll('#'+listId+' [data-master-search]').forEach(function(r){r.style.display=(!q||r.dataset.masterSearch.indexOf(q)!==-1)?'':'none';});}</script></div><?php page_end();exit;
    }
    if($tab==='units'){
        $selectedUnitId=(int)($_GET['unit_view']??0);
        ?><div class="items-shell">
          <div class="items-tabsbar">
            <a href="<?=e(url('items?tab=products'))?>">PRODUCTS</a>
            <a href="<?=e(url('items?tab=services'))?>">SERVICES</a>
            <a href="<?=e(url('items?tab=categories'))?>">CATEGORY</a>
            <a class="active" href="<?=e(url('items?tab=units'))?>">UNITS</a>
          </div>
          <div class="items-workspace">
            <aside class="item-master panel">
              <div class="item-master-toolbar">
                <div class="item-search-wrap"><input id="unitSearchV233" class="master-search-v233" placeholder="Search units" oninput="filterMasterV233('unitSearchV233','unitListV233')"></div>
                <?php if(has_permission('items.add')): ?><button type="button" class="btn item-add-btn" onclick="openModal('unitModal')">＋ Add Unit</button><?php endif; ?>
                
              </div>
              <div class="unit-list-head-v233"><span>UNIT</span><span>SYMBOL</span></div>
              
              <div id="unitListV233" class="master-list-v233">
                <?php if($unitRows): foreach($unitRows as $x): ?>
                  <a class="master-row-v233 <?=($selectedUnitId===(int)$x['id'])?'selected':''?>" data-master-search="<?=e(strtolower($x['name'].' '.($x['symbol']??'')))?>" href="<?=e(url('items?tab=units&unit_view='.(int)$x['id']))?>">
                    <span><strong><?=e($x['name'])?></strong><small><?=e($x['symbol']??'')?><?=($x['symbol']??'')!==''?' · Measurement unit':''?></small></span>
                    <span class="master-symbol-v233"><?=e($x['symbol']??'—')?></span>
                  </a>
                <?php endforeach; else: ?><div class="master-empty-v233">No units yet.</div><?php endif; ?>
              </div>
            </aside>
            <section class="item-detail-area">
              <div class="item-detail-card panel">
                <div class="item-detail-top"><div><h2>UNITS</h2><div class="item-subline">Measurement units for products and services</div></div><?php if(has_permission('items.add')): ?><button class="btn primary" onclick="openModal('unitModal')">⊕ Add Unit</button><?php endif; ?></div>
              </div>
              <div class="panel" style="margin-top:8px"><div class="panel-head"><h2>Unit List</h2><span class="subtle"><?=count($unitRows)?> total</span></div><div class="table-wrap"><table><thead><tr><th>NAME</th><th>SYMBOL</th><th>ACTION</th></tr></thead><tbody>
                <?php foreach($unitRows as $x): ?>
                  <tr class="<?=($selectedUnitId===(int)$x['id'])?'selected-row-v233':''?>"><td><strong><?=e($x['name'])?></strong></td><td><?=e($x['symbol']??'')?></td><td><?php if(has_permission('items.edit')): ?><button type="button" class="btn small" onclick="openUnitEdit(<?= (int)$x['id']?>,<?=json_encode($x['name'])?>,<?=json_encode($x['symbol']??'')?>)">Edit</button><?php endif; ?> <?php if(has_permission('items.delete')): ?><form method="post" style="display:inline" onsubmit="return confirm('Delete this unit?')"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="delete_unit"><input type="hidden" name="id" value="<?=$x['id']?>"><button class="btn small danger" type="submit">Delete</button></form><?php endif; ?></td></tr>
                <?php endforeach; if(!$unitRows): ?><tr><td colspan="3" class="subtle">No units yet.</td></tr><?php endif; ?>
              </tbody></table></div></div>
            </section>
          </div>
        </div>
        <div class="modal-backdrop" id="unitModal" onclick="if(event.target===this)closeModal('unitModal')"><div class="modal"><div class="modal-head"><h2>Add Unit</h2><button class="close" type="button" onclick="closeModal('unitModal')">×</button></div><form method="post"><div class="form-body"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="save_unit"><div class="grid2"><div class="form-group"><label>Unit Name*</label><input name="name" required></div><div class="form-group"><label>Symbol</label><input name="symbol" placeholder="pcs"></div></div></div><div class="form-footer"><button type="button" class="btn" onclick="closeModal('unitModal')">Cancel</button><button class="btn primary">Save</button></div></form></div></div>
        <div class="modal-backdrop" id="unitEditModal" onclick="if(event.target===this)closeModal('unitEditModal')"><div class="modal"><div class="modal-head"><h2>Edit Unit</h2><button class="close" type="button" onclick="closeModal('unitEditModal')">×</button></div><form method="post"><div class="form-body"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="edit_unit"><input type="hidden" name="id" id="unitEditId"><div class="grid2"><div class="form-group"><label>Unit Name*</label><input name="name" id="unitEditName" required></div><div class="form-group"><label>Symbol</label><input name="symbol" id="unitEditSymbol"></div></div></div><div class="form-footer"><button type="button" class="btn" onclick="closeModal('unitEditModal')">Cancel</button><button class="btn primary">Update</button></div></form></div></div>
        <script>function openUnitEdit(id,name,symbol){document.getElementById('unitEditId').value=id;document.getElementById('unitEditName').value=name;document.getElementById('unitEditSymbol').value=symbol;openModal('unitEditModal')}function filterMasterV233(inputId,listId){var q=(document.getElementById(inputId)?.value||'').toLowerCase().trim();document.querySelectorAll('#'+listId+' [data-master-search]').forEach(function(r){r.style.display=(!q||r.dataset.masterSearch.indexOf(q)!==-1)?'':'none';});}</script></div><?php page_end();exit;
    }
    ?><div class="items-shell">
      <div class="items-tabsbar">
        <a class="<?= $tab==='products'?'active':'' ?>" href="<?=e(url('items?tab=products'))?>">PRODUCTS</a>
        <a class="<?= $tab==='services'?'active':'' ?>" href="<?=e(url('items?tab=services'))?>">SERVICES</a>
        <a class="<?= $tab==='categories'?'active':'' ?>" href="<?=e(url('items?tab=categories'))?>">CATEGORY</a>
        <a class="<?= $tab==='units'?'active':'' ?>" href="<?=e(url('items?tab=units'))?>">UNITS</a>
      </div>
      <div class="items-workspace">
        <aside class="item-master panel">
          <?php if($tab==='products'): ?>
          <div class="item-master-toolbar item-products-toolbar">
            
            <div class="item-search-wrap"><input id="itemSearch" type="search" placeholder="Search items" autocomplete="off" oninput="senseItemsLiveSearch(this)" onkeydown="if(event.key==='Enter')event.preventDefault()" aria-label="Search products"></div><?php if(has_permission('items.add')): ?><button type="button" class="btn item-add-btn" onclick="openModal('itemModal')">＋ Add Item</button><?php endif; ?>
          </div>
          <?php else: ?>
          <div class="item-master-toolbar">
            <div class="item-search-wrap"><input id="itemSearch" placeholder="Search items" autocomplete="off" oninput="senseItemsLiveSearch(this)" onkeydown="if(event.key==='Enter')event.preventDefault()"></div>
            <div class="add-item-split"><button type="button" class="btn item-add-btn" onclick="openModal('itemModal')">＋ Add Service</button></div>
          </div>
          <?php endif; ?>
          <div class="item-master-head"><span>ITEM</span><span class="item-master-sort-head-v1"><span>QUANTITY</span><?php if($tab==='products'): ?><select id="itemQuantitySortV1" class="item-quantity-sort-v1" aria-label="Sort products by quantity"><option value="none">None</option><option value="asc">Low to High</option><option value="desc">High to Low</option></select><?php endif; ?></span></div>
          <?php if($tab!=='products'): ?>
        
          <?php endif; ?>
          <script>
          function senseCaptureItemTemplates(){
            const list=document.getElementById('itemListBody');
            if(!list||list._senseItemTemplates)return;
            list._senseItemTemplates=[...list.querySelectorAll('.item-master-row')].map(function(row){
              return {id:String(row.dataset.itemId||''),name:String(row.dataset.name||'').toLowerCase(),quantity:Number(row.dataset.quantity||0),order:row.dataset.sortOrder!==undefined?Number(row.dataset.sortOrder):0,html:row.outerHTML};
            });
          }
          document.addEventListener('DOMContentLoaded',function(){
            senseCaptureItemTemplates();
            const sort=document.getElementById('itemQuantitySortV1');
            const search=document.getElementById('itemSearch');
            sort?.addEventListener('change',function(){if(search)window.senseItemsLiveSearch(search);});
          });
          window.senseItemsLiveSearch=function(input){
            const list=document.getElementById('itemListBody');
            if(!list)return;
            if(!list._senseItemTemplates){
              list._senseItemTemplates=[...list.querySelectorAll('.item-master-row')].map(function(row){
                return {id:String(row.dataset.itemId||''),name:String(row.dataset.name||'').toLowerCase(),quantity:Number(row.dataset.quantity||0),order:row.dataset.sortOrder!==undefined?Number(row.dataset.sortOrder):0,html:row.outerHTML};
              });
            }
            const templates=list._senseItemTemplates;
            const q=String(input.value||'').toLowerCase().trim();
            list._senseSearchSeq=(list._senseSearchSeq||0)+1;
            const mySeq=list._senseSearchSeq;
            clearTimeout(window.__senseItemsSearchTimer);
            function paint(rows){
              const mode=document.getElementById('itemQuantitySortV1')?.value||'none';
              const ordered=rows.slice();
              if(mode!=='none') ordered.sort(function(a,b){
                const diff=(Number(a.quantity||0)-Number(b.quantity||0))*(mode==='desc'?-1:1);
                return diff || (Number(a.order||0)-Number(b.order||0));
              });
              list.innerHTML=ordered.length
                ? ordered.map(function(x){return x.html;}).join('')
                : (q?'<div class="item-empty sense-search-empty-row">No matching items found.</div>':'');
            }
            if(!q){
              paint(templates);
              return;
            }
            const local=templates.filter(function(x){return x.name.indexOf(q)!==-1;});
            paint(local);
            window.__senseItemsSearchTimer=setTimeout(async function(){
              try{
                const u=new URL('<?=e(url('item-search-api'))?>',location.origin);
                u.searchParams.set('q',q);
                const res=await fetch(u.toString(),{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
                const data=await res.json();
                if(mySeq!==list._senseSearchSeq)return;
                if(!data?.ok||!Array.isArray(data.items))return;
                const ids=new Set(data.items.map(function(x){return String(x.id);}));
                const exact=templates.filter(function(x){return ids.has(x.id);});
                paint(exact);
              }catch(_){}
            },80);
          };
          </script>

          <div id="itemListBody" class="item-master-list">
            <?php $visibleCount=0; foreach($items as $r): if(($tab==='products'&&$r['item_type']!=='product')||($tab==='services'&&$r['item_type']!=='service')||$r['active']!=1)continue; $visibleCount++; ?>
              <div class="item-master-row <?=($selected&&$selected['id']==$r['id'])?'selected':''?>" data-item-id="<?=e((string)$r['id'])?>" data-name="<?=e(strtolower($r['name'].' '.$r['code'].' '.$r['barcode']))?>" data-quantity="<?=e((string)($r['current_stock']??0))?>" data-sort-order="<?=$visibleCount-1?>">
                <?php $itemTxCountSt=$pdo->prepare('SELECT COUNT(*) FROM transaction_items ti JOIN transactions t ON t.id=ti.transaction_id WHERE ti.item_id=? AND t.company_id=?');$itemTxCountSt->execute([(int)$r['id'],$cid]);$itemTxCount=(int)$itemTxCountSt->fetchColumn(); ?>
                <a class="item-master-main" href="<?=e(url('items?tab='.$tab.'&view='.(int)$r['id']))?>" data-item-select="<?= (int)$r['id'] ?>">
                  <span class="item-master-name"><?=e($r['name'])?></span>
                  <?php if($r['code']||$r['barcode']): ?><span class="item-master-meta"><?=e($r['code']?:$r['barcode'])?></span><?php endif; ?>
                  <?php if(trim((string)($r['item_note']??''))!==''): ?><span class="item-note-list-v241"><b>NOTE:</b> <?=e((string)$r['item_note'])?></span><?php endif; ?>
                </a>
                <span class="item-master-qty <?=((float)$r['current_stock']<0)?'neg':'positive'?> <?=((float)$r['current_stock']>0)?'pos':''?>"><?= $r['item_type']==='service' ? '—' : qty((float)$r['current_stock']) ?></span>
                <div class="item-master-actions">
                  <button type="button" class="item-menu-trigger-v52" aria-label="Item actions" aria-expanded="false" onclick="SutoItemMenu.open(this,event)">⋮</button>
                  <div class="item-menu-panel-v52" hidden>
                    <?php if(has_permission('items.edit')): ?><a href="<?=e(url('items?tab='.$tab.'&edit='.$r['id']))?>">View/Edit</a><?php endif; ?>
                    <?php if(has_permission('items.delete')): ?>
                      <?php if($itemTxCount>0): ?>
                        <div class="item-delete-blocked" title="Delete all linked transactions first">Delete unavailable · <?=$itemTxCount?> transaction<?=($itemTxCount===1?'':'s')?> </div>
                      <?php else: ?>
                        <form method="post" onsubmit="return confirm('Move this item to Recycle Bin?')">
                          <input type="hidden" name="_csrf" value="<?=csrf_token()?>">
                          <input type="hidden" name="action" value="delete_item">
                          <input type="hidden" name="item_id" value="<?=$r['id']?>">
                          <button type="submit">Delete</button>
                        </form>
                      <?php endif; ?>
                    <?php endif; ?>
                  </div>
                </div>
              </div>
            <?php endforeach; if(!$visibleCount):?><div class="item-empty">No <?= $tab==='services'?'services':'products' ?> yet.</div><?php endif; ?>
          </div>
        </aside>
        <section class="item-detail-area">
        <?php if($selected):
          $txRows=[];
          try{
            if(($selected['item_type']??'product')==='service'){
              $tx=$pdo->prepare('SELECT
                   CASE WHEN t.txn_type IN ("sale","purchase") THEN t.id ELSE NULL END source_transaction_id,
                   NULL stock_movement_id,
                   CASE WHEN t.txn_type NOT IN ("sale","purchase") THEN t.id ELSE NULL END raw_transaction_id,
                   CASE WHEN t.txn_date IS NULL OR t.txn_date="0000-00-00 00:00:00" THEN t.created_at
                        WHEN TIME(t.txn_date)="00:00:00" AND t.created_at IS NOT NULL THEN t.created_at
                        ELSE t.txn_date END txn_date,
                   t.txn_type,t.document_no,t.deleted_at,ti.qty,ti.unit_price,
                   CASE WHEN t.deleted_at IS NOT NULL THEN "deleted" ELSE COALESCE(t.status,"Final") END status,
                   p.name party_name
                 FROM transaction_items ti
                 JOIN transactions t ON t.id=ti.transaction_id
                 LEFT JOIN parties p ON p.id=t.party_id
                 WHERE ti.item_id=? AND t.company_id=?
                 ORDER BY txn_date DESC,t.id DESC LIMIT 200');
              $tx->execute([$selected['id'],$cid]);
            }else{
              $tx=$pdo->prepare('SELECT
                   CASE WHEN t.txn_type IN ("sale","purchase") THEN t.id ELSE NULL END source_transaction_id,
                   CASE WHEN sm.transaction_id IS NULL THEN sm.id ELSE NULL END stock_movement_id,
                   sm.transaction_id raw_transaction_id,
                   CASE WHEN t.txn_date IS NULL OR t.txn_date="0000-00-00 00:00:00" THEN COALESCE(t.created_at,sm.movement_date)
                        WHEN TIME(t.txn_date)="00:00:00" AND t.created_at IS NOT NULL THEN t.created_at
                        ELSE t.txn_date END txn_date,
                   COALESCE(t.txn_type,sm.movement_type) txn_type,
                   COALESCE(NULLIF(t.document_no,""),CONCAT("STK-",sm.id)) document_no,
                   t.deleted_at,
                   sm.quantity qty,
                   COALESCE((SELECT ti.unit_price FROM transaction_items ti
                     WHERE ti.transaction_id=sm.transaction_id AND ti.item_id=sm.item_id
                     ORDER BY ti.id LIMIT 1),sm.unit_price,i.purchase_price) unit_price,
                   CASE
                     WHEN t.id IS NULL AND sm.transaction_id IS NOT NULL THEN "unlinked"
                     WHEN t.deleted_at IS NOT NULL THEN "deleted"
                     ELSE COALESCE(t.status,"Final")
                   END status,
                   COALESCE(p.name,NULLIF(sm.note,""),CASE sm.movement_type
                     WHEN "manual_add" THEN "Stock Adjustment (Add)"
                     WHEN "manual_reduce" THEN "Stock Adjustment (Reduce)"
                     WHEN "opening_adjustment" THEN "Opening Stock Adjustment"
                     WHEN "opening_stock" THEN "Opening Stock"
                     WHEN "reversal" THEN "Stock Reversal"
                     ELSE REPLACE(sm.movement_type,"_"," ")
                   END) party_name
                 FROM stock_movements sm
                 JOIN items i ON i.id=sm.item_id
                 LEFT JOIN transactions t ON t.id=sm.transaction_id AND t.company_id=sm.company_id
                 LEFT JOIN parties p ON p.id=t.party_id
                 WHERE sm.item_id=? AND sm.company_id=?
                 UNION ALL
                 SELECT
                   NULL source_transaction_id,
                   NULL stock_movement_id,
                   t.id raw_transaction_id,
                   CASE WHEN t.txn_date IS NULL OR t.txn_date="0000-00-00 00:00:00" THEN t.created_at
                        WHEN TIME(t.txn_date)="00:00:00" AND t.created_at IS NOT NULL THEN t.created_at
                        ELSE t.txn_date END txn_date,
                   t.txn_type,t.document_no,t.deleted_at,
                   ti.qty qty,ti.unit_price unit_price,
                   CASE WHEN t.deleted_at IS NOT NULL THEN "deleted" ELSE COALESCE(t.status,"Final") END status,
                   COALESCE(p.name,"Delivery Challan") party_name
                 FROM transactions t
                 JOIN transaction_items ti ON ti.transaction_id=t.id
                 LEFT JOIN parties p ON p.id=t.party_id
                 WHERE ti.item_id=? AND t.company_id=? AND t.txn_type="delivery_challan"
                 ORDER BY txn_date DESC,raw_transaction_id DESC LIMIT 200');
              $tx->execute([$selected['id'],$cid,$selected['id'],$cid]);
            }
            $txRows=$tx->fetchAll();
          }catch(Throwable $e){ error_log('Items transaction panel failed: '.$e->getMessage()); $txRows=[]; }
        ?><div class="item-detail-card panel">
            <div class="item-detail-top">
              <div><h2><?=e($selected['name'])?> <span class="item-share">↗</span></h2><div class="item-subline"><?=e($selected['code']?:($selected['barcode']?:''))?></div></div>
              <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
              <?php if(!empty($selected['barcode'])): ?><span class="subtle">Barcode: <b><?=e($selected['barcode'])?></b></span><?php endif; ?>
              <a class="btn" href="<?=e(url('item-ledger?item='.(int)$selected['id']))?>">Item Stock Ledger</a>
              <?php if($selected['item_type']==='product' && has_permission('items.bundle')): ?><button type="button" class="btn primary" onclick="openModal('itemBundleModal')">Manage Bundle</button><?php endif; ?>
              <?php if(has_permission('items.note')): ?><button type="button" class="btn" onclick="openModal('itemNoteModal')"><?=trim((string)($selected['item_note']??''))!==''?'Edit Note':'+ Add Note'?></button><?php endif; ?>
              <?php if(has_permission('items.adjust')): ?><button type="button" class="btn primary adjust-btn" onclick="senseLoadItemDialog('view',<?=$selected['id']?>,'adjustModal')">± Adjust Item</button><?php endif; ?>
            </div>
            </div>
            <div class="item-price-grid item-info-grid-v237">
              <div class="item-inline-meta-row-v237">
                <span><strong>Description:</strong> <?=trim((string)($selected['description']??''))!==''?nl2br(e((string)$selected['description'])):'—'?></span>
                <span><strong>Warranty:</strong> <?=e(trim((string)($selected['warranty']??''))!==''?(string)$selected['warranty']:'—')?></span>
                <span><strong>Location:</strong> <?=e(trim((string)($selected['location']??''))!==''?(string)$selected['location']:'—')?></span>
                <?php if(trim((string)($selected['item_note']??''))!==''): ?><span class="item-note-inline-v238"><strong>Note:</strong> <?=nl2br(e((string)$selected['item_note']))?></span><?php endif; ?>
              </div>
              <div class="item-info-value-v237"><span>Sale Price:</span> <b><?=money((float)$selected['sale_price'])?></b></div>
              <div class="item-info-value-v237 stock-right"><span>Stock Quantity:</span> <b class="<?=((float)$selected['current_stock']<0)?'negative-value':'positive-value'?>"><?= $selected['item_type']==='service' ? '—' : qty((float)$selected['current_stock']) ?></b></div>
              <div class="item-info-value-v237"><span>Reserve Quantity:</span> <b><?= $selected['item_type']==='service' ? '—' : qty((float)($selected['reserve_qty']??0)) ?></b></div>
              <div class="item-info-value-v237 stock-right"><span>Available For Sale:</span> <b class="<?=(((float)$selected['current_stock']-(float)($selected['reserve_qty']??0))<0)?'negative-value':'positive-value'?>"><?= $selected['item_type']==='service' ? '—' : qty((float)$selected['current_stock']-(float)($selected['reserve_qty']??0)) ?></b></div>
              <div class="item-info-value-v237"><span>Purchase Price:</span> <b><?=money((float)$selected['purchase_price'])?></b></div>
              <div class="item-info-value-v237 stock-right"><span>Stock Value:</span> <b><?=money($selected['item_type']==='service'?0:(float)$selected['purchase_price']*(float)$selected['current_stock'])?></b></div>
            </div>
          </div>
          <?php if($selected && $selected['item_type']==='product' && !empty($selected['bundle_components'])): ?>
          <div class="panel item-bundle-card" style="margin-top:10px"><div class="panel-head"><div><h2>Bundle / Included Items</h2><span class="subtle">Included items are added with the configured unit price and quantity.</span></div></div>
            <div class="table-wrap"><table><thead><tr><th>Item</th><th style="width:140px">Price/Unit</th><th style="width:120px">QTY</th></tr></thead><tbody><?php foreach($selected['bundle_components'] as $bc): ?><tr><td>└─ <?=e($bc['name'])?></td><td><?=money((float)($bc['unit_price']??0))?></td><td><?=e(qty((float)$bc['quantity']).' '.($bc['unit_symbol']??''))?></td></tr><?php endforeach; ?></tbody></table></div>
          </div>
          <?php endif; ?>
          <div class="item-transactions panel">
            <div class="panel-head"><h2>Transactions</h2><div class="tx-tools"><input class="input" id="itemTxSearch" placeholder="⌕ Search"><span class="export-icon">▣</span></div></div>
            <div class="table-wrap"><table><thead><tr><th>Date &amp; Time</th><th>Type / NO</th><th>Name</th><th>Quantity</th><th>Price/Unit</th><th>STATUS</th><th></th></tr></thead><tbody><?php foreach($txRows as $r): $tt=$r['txn_type']; $typeLabel=['sale'=>'Sale','purchase'=>'Purchase','sale_return'=>'Sale Return','purchase_return'=>'Purchase Return','delivery_challan'=>'Delivery Challan','reversal'=>'Stock Reversal','manual_add'=>'Stock Adjustment','manual_reduce'=>'Stock Adjustment','opening_adjustment'=>'Opening Stock Adjustment','opening_stock'=>'Opening Stock'][$tt]??ucwords(str_replace('_',' ',$tt)); $doc=(string)($r['document_no']??''); $docLink=''; if($tt==='sale' && !empty($r['source_transaction_id'])) $docLink=url('sales?view='.(int)$r['source_transaction_id']); elseif($tt==='purchase' && !empty($r['source_transaction_id'])) $docLink=url('purchase?view='.(int)$r['source_transaction_id']); $displayNo=$doc!==''?$doc:'—'; $displayName=(string)($r['party_name']??''); if($displayName==='') $displayName=$typeLabel; ?><tr><td><?=e(!empty($r['txn_date'])?date('d/m/Y h:i A',strtotime($r['txn_date'])):'—')?></td><td><?=e($typeLabel)?> <?php if($docLink):?><a class="tx-doc-link" href="<?=e($docLink)?>"><?=e($displayNo)?></a><?php else:?><?=e($displayNo)?><?php endif;?></td><td><?=e($displayName)?></td><td><?=qty((float)$r['qty'])?> <?=e($selected['unit_symbol']??'')?></td><td><?=money((float)$r['unit_price'])?></td><td><span class="tx-status"><?=e(ucfirst($r['status']))?></span></td><td class="tx-more" style="width:52px;min-width:52px;text-align:center;position:relative;overflow:visible!important;">
<?php $isDocTx=in_array($tt,['sale','purchase'],true)&&!empty($r['source_transaction_id']); $isDeletedDocTx=$isDocTx&&!empty($r['deleted_at']); $isLinkedOtherDoc=!empty($r['raw_transaction_id'])&&!$isDocTx; $isSystemStockMove=$tt==='reversal'; $sourceRoute=$tt==='sale'?'sales':'purchase'; ?>
<?php if($isDeletedDocTx): ?>
<span class="subtle" title="This document is in Recycle Bin">Deleted</span>
<?php elseif($isSystemStockMove): ?>
<span class="subtle" title="System-generated stock reversal; manual deletion is disabled">System</span>
<?php elseif($isLinkedOtherDoc): ?>
<span class="subtle" title="Linked to a transaction">Linked</span>
<?php else: ?>
<button type="button" aria-label="Transaction actions" aria-expanded="false" onclick="return SutoTxV72.toggle(this,event)"
style="width:32px;height:32px;padding:0;border:1px solid #cfd8e3;background:#fff!important;color:#334155;border-radius:7px;cursor:pointer;font-size:18px;line-height:30px;display:inline-flex;align-items:center;justify-content:center;box-shadow:0 1px 3px rgba(0,0,0,.08);">⋮</button>
<div class="tx-action-menu-v72" hidden style="position:fixed;display:none;min-width:165px;padding:6px;background:#fff!important;color:#1f2937!important;border:1px solid #dbe3ee;border-radius:9px;box-shadow:0 14px 36px rgba(15,23,42,.18);z-index:2147483647;">
<?php if($isDocTx): ?>
<a href="<?=e(url($sourceRoute.'?view='.(int)$r['source_transaction_id']))?>" style="display:block;width:100%;box-sizing:border-box;padding:9px 11px;border-radius:6px;background:#fff!important;color:#1f2937!important;text-decoration:none;">View/Edit</a>
<form method="post" action="<?=e(url($sourceRoute))?>" style="margin:0" onsubmit="return confirm('Delete this transaction? It will move to Recycle Bin.');"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="transaction_id" value="<?=$r['source_transaction_id']?>"><button type="submit" style="display:block;width:100%;box-sizing:border-box;padding:9px 11px;border:0;border-radius:6px;background:#fff!important;color:#1f2937!important;text-align:left;cursor:pointer;">Delete</button></form>
<form method="post" action="<?=e(url($sourceRoute))?>" style="margin:0"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="duplicate"><input type="hidden" name="transaction_id" value="<?=$r['source_transaction_id']?>"><button type="submit" style="display:block;width:100%;box-sizing:border-box;padding:9px 11px;border:0;border-radius:6px;background:#fff!important;color:#1f2937!important;text-align:left;cursor:pointer;">Duplicate</button></form>
<?php else: ?>
<a href="<?=e(url('items?tab='.$tab.'&view='.$selected['id'].'&stock_view='.(int)($r['stock_movement_id']??0)))?>" style="display:block;width:100%;box-sizing:border-box;padding:9px 11px;border-radius:6px;background:#fff!important;color:#1f2937!important;text-decoration:none;">View/Edit</a>
<form method="post" action="<?=e(url('items?tab='.$tab.'&view='.$selected['id']))?>" style="margin:0" onsubmit="return confirm('Delete this stock transaction?');"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="item_tx_action" value="delete_stock"><input type="hidden" name="item_id" value="<?=$selected['id']?>"><input type="hidden" name="stock_id" value="<?=$r['stock_movement_id']?>"><button type="submit" style="display:block;width:100%;box-sizing:border-box;padding:9px 11px;border:0;border-radius:6px;background:#fff!important;color:#1f2937!important;text-align:left;cursor:pointer;">Delete</button></form>
<form method="post" action="<?=e(url('items?tab='.$tab.'&view='.$selected['id']))?>" style="margin:0"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="item_tx_action" value="duplicate_stock"><input type="hidden" name="item_id" value="<?=$selected['id']?>"><input type="hidden" name="stock_id" value="<?=$r['stock_movement_id']?>"><button type="submit" style="display:block;width:100%;box-sizing:border-box;padding:9px 11px;border:0;border-radius:6px;background:#fff!important;color:#1f2937!important;text-align:left;cursor:pointer;">Duplicate</button></form>
<?php endif; ?>
</div>
<?php endif; ?>
</td></tr><?php endforeach;if(!$txRows):?><tr><td colspan="7" class="subtle">No transactions for this item yet.</td></tr><?php endif;?></tbody></table></div>
          </div>
          <div class="modal-backdrop" id="adjustModal" onclick="if(event.target===this)closeModal('adjustModal')"><div class="stock-adjust-dialog"><div class="stock-adjust-head"><h2>Stock Adjustment</h2><button class="close" type="button" onclick="closeModal('adjustModal')">×</button></div><form method="post" id="stockAdjustForm"><div class="stock-adjust-body"><div class="stock-adjust-top"><div><div class="subtle stock-item-label">Item Name</div><strong><?=e($selected['name'])?></strong></div><div class="form-group adjustment-date-wrap"><label>Adjustment Date</label><input type="date" name="adjustment_date" value="<?=date('Y-m-d')?>"></div></div><div class="stock-mode-switch" role="group" aria-label="Stock adjustment mode"><button type="button" class="stock-mode active" data-mode="add" onclick="setStockMode('add')">Add Stock</button><span class="switch-knob" aria-hidden="true"></span><button type="button" class="stock-mode" data-mode="reduce" onclick="setStockMode('reduce')">Reduce Stock</button></div><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="adjust_stock"><input type="hidden" name="item_id" value="<?=$selected['id']?>"><input type="hidden" name="mode" id="stockMode" value="add"><div class="stock-adjust-grid"><div class="form-group"><label>Total Qty</label><input class="stock-qty-input" type="number" step="0.01" min="0.01" name="quantity" required placeholder="Enter quantity"></div><div class="form-group"><label>Unit</label><input value="<?=e($selected['unit_symbol']??'')?>" disabled></div><div class="form-group"><label>At Price</label><input type="number" step="0.01" min="0" name="at_price" value="<?=e($selected['purchase_price'])?>" placeholder="0.00"></div><div class="form-group details-field"><label>Details</label><input name="note" placeholder="Details"></div></div><div class="current-stock-strip"><span>Current Stock</span><strong><?=qty((float)$selected['current_stock'])?> <?=e($selected['unit_symbol']??'')?></strong></div></div><div class="stock-adjust-footer"><button type="button" class="btn" onclick="closeModal('adjustModal')">Cancel</button><button type="submit" class="btn primary">Save</button></div></form></div></div><?php
        else:
        ?><div class="panel empty-detail"><div class="empty-icon">▣</div><h2>Select an item</h2><p class="subtle">Choose a product or service from the list to see pricing, stock and transaction history.</p></div><?php endif; ?></section>
      </div>
    </div>
    <div class="modal-backdrop" id="itemNoteModal" onclick="if(event.target===this)closeModal('itemNoteModal')"><div class="modal"><div class="modal-head"><h2><?=trim((string)($selected['item_note']??''))!==''?'Edit Item Note':'Add Item Note'?></h2><button class="close" type="button" onclick="closeModal('itemNoteModal')">×</button></div><form method="post"><div class="form-body"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="save_item_note"><input type="hidden" name="item_id" value="<?= (int)$selected['id']?>"><div class="form-group"><label>Note</label><textarea name="item_note" rows="6" placeholder="Write a note about this item..."><?=e((string)($selected['item_note']??''))?></textarea></div></div><div class="form-footer"><button type="button" class="btn" onclick="closeModal('itemNoteModal')">Cancel</button><button class="btn primary">Save Note</button></div></form></div></div>
    <?php if($selected && $selected['item_type']==='product'): ?>
    <div class="modal-backdrop" id="itemBundleModal" onclick="if(event.target===this)closeModal('itemBundleModal')"><div class="modal" style="width:min(820px,calc(100vw - 28px));max-height:calc(100vh - 28px);overflow:auto"><div class="modal-head"><h2>Bundle / Included Items</h2><button class="close" type="button" onclick="closeModal('itemBundleModal')">×</button></div><form method="post"><div class="form-body"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="save_bundle"><input type="hidden" name="parent_item_id" value="<?=((int)$selected['id'])?>"><div class="subtle" style="margin-bottom:10px"><strong><?=e($selected['name'])?></strong> remains the main product. Set the included item unit price and quantity below.</div><div class="entry-table"><table><thead><tr><th>ITEM</th><th style="width:150px">PRICE/UNIT</th><th style="width:130px">QTY</th><th style="width:70px"></th></tr></thead><tbody id="itemBundleRows">
<?php if(!empty($selected['bundle_components'])): foreach($selected['bundle_components'] as $bc): ?><tr class="bundle-config-row"><td><select name="component_item_id[]" required><option value="">Select product</option><?php foreach($items as $opt): if($opt['item_type']!=='product'||(int)$opt['id']===(int)$selected['id']||!(int)$opt['active'])continue; ?><option value="<?=$opt['id']?>" <?=((int)$opt['id']===(int)$bc['item_id'])?'selected':''?>><?=e($opt['name'])?></option><?php endforeach; ?></select></td><td><input type="number" name="component_price[]" min="0" step="0.0001" value="<?=e((string)($bc['unit_price']??0))?>" required></td><td><input type="number" name="component_qty[]" min="0.001" step="0.001" value="<?=e((string)$bc['quantity'])?>" required></td><td><button type="button" class="btn small-btn" onclick="removeBundleConfigRow(this)">×</button></td></tr><?php endforeach; else: ?><tr class="bundle-config-row"><td><select name="component_item_id[]"><option value="">Select product</option><?php foreach($items as $opt): if($opt['item_type']!=='product'||(int)$opt['id']===(int)$selected['id']||!(int)$opt['active'])continue; ?><option value="<?=$opt['id']?>"><?=e($opt['name'])?></option><?php endforeach; ?></select></td><td><input type="number" name="component_price[]" min="0" step="0.0001" value="0"></td><td><input type="number" name="component_qty[]" min="0.001" step="0.001" value="1"></td><td><button type="button" class="btn small-btn" onclick="removeBundleConfigRow(this)">×</button></td></tr><?php endif; ?>
</tbody></table></div><div style="margin-top:10px"><button type="button" class="btn" onclick="addBundleConfigRow()">+ Add Included Item</button></div></div><div class="form-footer"><button type="button" class="btn" onclick="closeModal('itemBundleModal')">Cancel</button><button class="btn primary">Save Bundle</button></div></form></div></div>
    <?php endif; ?>
    <div class="modal-backdrop" id="itemModal"><div class="modal"><div class="modal-head"><h2><?= $edit?'Edit Item':'Add Item' ?></h2><button class="close" onclick="closeModal('itemModal')">×</button></div><form method="post"><div class="form-body"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="save_item"><?php if($edit): ?><input type="hidden" name="item_id" value="<?= (int)$edit['id'] ?>"><?php endif; ?><div class="item-form-top"><div class="form-group"><label>Item Name*</label><input name="name" required value="<?=e($edit['name']??'')?>"></div><div class="form-group">
<label>Category</label>
<details class="item-category-dropdown" id="itemCategoryDropdown">
  <summary class="item-category-trigger">
    <span class="item-category-trigger-text" id="itemCategoryTriggerText">Select Category</span><span class="item-category-chevron">⌄</span>
  </summary>
  <div class="item-category-menu">
    <div class="item-category-options">
      <?php foreach($catRows as $c): if($edit && ($edit['item_type']??'product')!==$c['type']) continue; $checked=in_array((int)$c['id'],$editCategoryIds,true); ?>
        <label class="item-category-option" data-category-type="<?=e($c['type'])?>">
          <input type="checkbox" name="category_ids[]" value="<?=$c['id']?>" <?=$checked?'checked':''?> onchange="updateItemCategoryTrigger()">
          <span><?=e($c['name'])?></span>
        </label>
      <?php endforeach; ?>
    </div>
  </div>
</details>
</div><div class="form-group"><label>Select Unit</label><select name="unit_id"><option value="">Select Unit</option><?php foreach($unitRows as $x):?><option value="<?=$x['id']?>" <?=($edit&&$edit['unit_id']==$x['id'])?'selected':''?>><?=e($x['name'].' '.($x['symbol']?'('.$x['symbol'].')':''))?></option><?php endforeach;?></select></div></div><div class="item-type-toggle"><label><input type="radio" name="item_type" value="product" <?=(!$edit||$edit['item_type']==='product')?'checked':''?> onchange="toggleStock();filterItemCategoryChoices()"> Product</label><label><input type="radio" name="item_type" value="service" <?=($edit&&$edit['item_type']==='service')?'checked':''?> onchange="toggleStock();filterItemCategoryChoices()"> Service</label></div><div class="serial-tracking-toggle"><label><input type="checkbox" name="serial_tracked" value="1" <?=($edit&&((int)($edit['serial_tracked']??0)===1))?'checked':''?>> Enable Serial Number Tracking</label><span class="subtle"> Purchase each unit with a unique serial; sale can auto-pick or use specific serials.</span></div><div class="grid2"><div class="form-group span2"><label>Item Code</label><input name="code" value="<?=e($edit['code']??'')?>"></div></div><div class="tabs"><button type="button" class="active">PRICING</button><button type="button">STOCK</button></div><div class="pricing-section"><div class="grid3"><div class="form-group"><label>Sale Price</label><input type="number" step="1" name="sale_price" value="<?=e($edit['sale_price']??'0')?>"></div><div class="form-group"><label>Wholesale Price</label><input type="number" step="1" name="wholesale_price" value="<?=e($edit['wholesale_price']??'0')?>"></div><div class="form-group"><label>Minimum Wholesale Qty</label><input type="number" step="1" name="min_wholesale_qty" value="<?=e($edit['min_wholesale_qty']??'0')?>"></div><div class="form-group"><label>Purchase Price</label><input type="number" step="1" name="purchase_price" value="<?=e($edit['purchase_price']??'0')?>"></div></div></div><div class="stock-section"><div class="grid2"><div class="form-group stock-field"><label>Opening Stock</label><input type="number" step="1" name="opening_stock" value="<?=e($edit['opening_stock']??'0')?>"></div><div class="form-group stock-field"><label>Low Stock Limit</label><input type="number" step="1" name="low_stock_limit" value="<?=e($edit['low_stock_limit']??'0')?>"></div><div class="form-group"><label>Location</label><input name="location" value="<?=e($edit['location']??'')?>" placeholder="e.g. Main Warehouse / Rack A-03"></div><div class="form-group"><label>Warranty</label><input name="warranty" value="<?=e($edit['warranty']??'')?>" placeholder="e.g. 12 Months"></div></div><div class="grid2" style="margin-top:10px"><div class="form-group stock-field"><label>Product Weight (kg)</label><input type="number" min="0" step="0.0001" name="weight_value" value="<?=e((string)($edit ? ((string)($edit['weight_unit']??'g')==='kg'?(float)($edit['weight_value']??0):(float)($edit['weight_value']??0)/1000) : ''))?>" placeholder="e.g. 0.25"></div></div><div class="grid2" style="margin-top:14px"><div class="form-group"><label>Description</label><textarea name="description" rows="4" placeholder="General product/service description"><?=e($edit['description']??'')?></textarea></div><div class="form-group"><label>Item Note</label><textarea name="item_note" rows="4" placeholder="Internal note for this item"><?=e($edit['item_note']??'')?></textarea></div></div></div></div><div class="form-footer"><button type="button" class="btn" onclick="closeModal('itemModal')">Cancel</button><button class="btn primary"><?= $edit?'Update':'Save' ?></button></div></form></div></div>
    <style>
      .item-note-card{margin-top:10px;}
      .item-note-body-v234{padding:12px 14px;border:1px solid #e3e9f0;border-radius:8px;background:#fbfdff;color:#334155;line-height:1.55;font-size:13px;white-space:normal;}
      .item-note-empty-v234{padding:12px 14px;border:1px dashed #d9e2ec;border-radius:8px;background:#fafcff;}
      .item-meta-card{margin-top:10px;}
      .item-meta-grid-v235{display:grid;grid-template-columns:2fr 1fr 1fr;gap:12px;padding:12px 14px;}
      .item-meta-grid-v235>div{border:1px solid #e3e9f0;border-radius:8px;background:#fbfdff;padding:11px 12px;min-height:62px;}
      .item-meta-grid-v235 span{display:block;font-size:10px;font-weight:700;color:#718096;letter-spacing:.04em;margin-bottom:6px;}
      .item-meta-grid-v235 p{margin:0;color:#334155;font-size:13px;line-height:1.5;}
      @media(max-width:900px){.item-meta-grid-v235{grid-template-columns:1fr;}}
    </style>
    <script>
    function removeBundleConfigRow(btn){
      var row=btn&&btn.closest('tr');if(row)row.remove();
    }
    function addBundleConfigRow(){
      var b=document.getElementById('itemBundleRows');if(!b)return;
      var tpl=document.getElementById('itemBundleRowTemplate');
      var first=b.querySelector('.bundle-config-row');
      var row=tpl&&tpl.content?tpl.content.firstElementChild:(first?first.cloneNode(true):null);
      if(!row)return;
      var c=row.cloneNode(true);c.classList.add('bundle-config-row');
      c.querySelectorAll('select').forEach(function(x){x.selectedIndex=0});
      c.querySelectorAll('input[name="component_price[]"]').forEach(function(x){x.value='0'});
      c.querySelectorAll('input[name="component_qty[]"]').forEach(function(x){x.value='1'});
      b.appendChild(c);
    }
    </script>
    <script>
    function setStockMode(mode){
      var hidden=document.getElementById('stockMode');
      if(hidden) hidden.value=(mode==='reduce'?'reduce':'add');
      document.querySelectorAll('.stock-mode').forEach(function(btn){btn.classList.toggle('active',btn.getAttribute('data-mode')===(mode==='reduce'?'reduce':'add'));});
      var dlg=document.querySelector('#adjustModal .stock-adjust-dialog'); if(dlg) dlg.classList.toggle('reduce-mode',mode==='reduce');
    }
        
window.SutoTxMenu=(function(){
  var active=null;
  function restore(){
    if(!active)return;
    var p=active.p, parent=active.parent, next=active.next, b=active.b;
    p.hidden=true; p.removeAttribute('style');
    if(parent){
      if(next && next.parentNode===parent) parent.insertBefore(p,next); else parent.appendChild(p);
    }
    b.setAttribute('aria-expanded','false');
    active=null;
  }
  function place(b,p){
    var r=b.getBoundingClientRect();
    var w=Math.max(154, Math.min(220, p.scrollWidth||180));
    var h=p.offsetHeight||90;
    var left=r.right+8, top=r.top;
    if(left+w>window.innerWidth-8) left=Math.max(8,r.left-w-8);
    if(top+h>window.innerHeight-8) top=Math.max(8,window.innerHeight-h-8);
    p.style.position='fixed';
    p.style.left=Math.round(left)+'px';
    p.style.top=Math.round(top)+'px';
    p.style.width=w+'px';
    p.style.zIndex='2147483647';
    p.style.display='block';
  }
  function open(b,e){
    if(e){e.preventDefault();e.stopPropagation();e.stopImmediatePropagation();}
    var wrap=b.closest('.tx-more');
    var p=wrap&&wrap.querySelector('.tx-action-menu-v66');
    if(!p)return false;
    if(active && active.b===b){restore();return false;}
    restore();
    var parent=p.parentNode, next=p.nextSibling;
    document.body.appendChild(p);
    p.hidden=false;
    b.setAttribute('aria-expanded','true');
    active={b:b,p:p,parent:parent,next:next};
    place(b,p);
    requestAnimationFrame(function(){if(active&&active.p===p)place(b,p);});
    return false;
  }
  document.addEventListener('click',function(e){
    var b=e.target.closest('.tx-action-trigger-v66');
    if(b){open(b,e);return;}
    if(e.target.closest('.tx-action-menu-v66')) return;
    restore();
  },true);
  document.addEventListener('keydown',function(e){if(e.key==='Escape')restore();});
  window.addEventListener('resize',restore);
  window.addEventListener('scroll',function(){if(active)place(active.b,active.p);},true);
  return {open:open,close:restore};
})();

window.SutoItemMenu=(function(){
      var active=null, originalParent=new WeakMap(), originalNext=new WeakMap();
      function close(){
        if(!active)return; var b=active.b,p=active.p,parent=originalParent.get(p),next=originalNext.get(p);
        if(p){p.hidden=true;p.removeAttribute('style'); if(parent){ if(next&&next.parentNode===parent) parent.insertBefore(p,next); else parent.appendChild(p); }}
        if(b)b.setAttribute('aria-expanded','false'); active=null;
      }
      function place(b,p){
        var r=b.getBoundingClientRect(), w=150, h=p.offsetHeight||82, gap=8;
        var left=r.right+gap;
        var top=r.top;
        if(left+w>window.innerWidth-8) left=Math.max(8,r.left-w-gap);
        if(top+h>window.innerHeight-8) top=Math.max(8,window.innerHeight-h-8);
        p.style.position='fixed';p.style.left=Math.round(left)+'px';p.style.top=Math.round(top)+'px';p.style.width=w+'px';p.style.zIndex='2147483647';p.style.display='block';
      }
      function open(b,e){
        if(e){e.preventDefault();e.stopPropagation();e.stopImmediatePropagation();}
        if(active&&active.b===b){close();return false;}
        close(); var wrap=b.closest('.item-master-actions'); var p=wrap&&wrap.querySelector('.item-menu-panel-v52'); if(!p)return false;
        originalParent.set(p,p.parentNode); originalNext.set(p,p.nextSibling); document.body.appendChild(p); p.hidden=false; b.setAttribute('aria-expanded','true'); active={b:b,p:p};
        place(b,p); requestAnimationFrame(function(){if(active&&active.p===p)place(b,p);}); return false;
      }
      document.addEventListener('click',function(e){
        if(e.target.closest('.item-menu-panel-v52')) return;
        if(!e.target.closest('.item-menu-trigger-v52')) close();
      },true);
      window.addEventListener('resize',function(){if(active)place(active.b,active.p);});
      window.addEventListener('scroll',function(){if(active)place(active.b,active.p);},true);
      return {open:open,close:close};
    })();
    </script>
    <script>
window.SutoTxV72=(function(){
  let active=null;
  function close(){
    if(!active)return;
    active.panel.hidden=true;
    active.panel.style.display='none';
    active.button.setAttribute('aria-expanded','false');
    active=null;
  }
  function position(){
    if(!active)return;
    const r=active.button.getBoundingClientRect(), p=active.panel, w=165, gap=8;
    let left=r.right+gap, top=r.top;
    if(left+w>window.innerWidth-8) left=Math.max(8,r.left-w-gap);
    const h=p.offsetHeight||110;
    if(top+h>window.innerHeight-8) top=Math.max(8,window.innerHeight-h-8);
    p.style.left=Math.round(left)+'px';
    p.style.top=Math.round(top)+'px';
    p.style.width=w+'px';
    p.style.display='block';
  }
  function toggle(button,e){
    if(e){e.preventDefault();e.stopPropagation();}
    if(active&&active.button===button){close();return false;}
    close();
    const panel=button.parentElement.querySelector('.tx-action-menu-v72');
    if(!panel)return false;
    panel.hidden=false;
    document.body.appendChild(panel);
    active={button:button,panel:panel};
    button.setAttribute('aria-expanded','true');
    position();
    requestAnimationFrame(position);
    return false;
  }
  document.addEventListener('click',function(e){
    if(e.target.closest('.tx-action-menu-v72')||e.target.closest('[aria-label="Transaction actions"]')) return;
    close();
  },true);
  document.addEventListener('keydown',function(e){if(e.key==='Escape')close();});
  window.addEventListener('resize',position);
  window.addEventListener('scroll',position,true);
  return {toggle:toggle,close:close};
})();
</script>
<script>
(function(){
  const api='<?=e(url('item-detail-api'))?>', base='<?=e(url('items'))?>', detail=document.querySelector('.item-detail-area');
  if(!detail)return;
  const esc=v=>String(v??'').replace(/[&<>"']/g,m=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[m]));
  const money=v=>'৳'+Number(v||0).toLocaleString('en-BD',{minimumFractionDigits:2,maximumFractionDigits:2});
  const qty=v=>Number(v||0).toLocaleString('en-BD',{minimumFractionDigits:0,maximumFractionDigits:3});
  const dt=v=>{const raw=String(v||'');if(!raw)return'—';const d=new Date(raw.includes('T')?raw:raw.replace(' ','T'));if(Number.isNaN(d.getTime()))return raw;const date=String(d.getDate()).padStart(2,'0')+'/'+String(d.getMonth()+1).padStart(2,'0')+'/'+d.getFullYear();const h=d.getHours(),time=String(h%12||12).padStart(2,'0')+':'+String(d.getMinutes()).padStart(2,'0')+' '+(h>=12?'PM':'AM');return date+' '+time;};
  const tab=()=>new URLSearchParams(location.search).get('tab')||'products';

  function activeRow(id){
    document.querySelectorAll('.item-master-row').forEach(r=>r.classList.toggle('selected',String(r.dataset.itemId)===String(id)));
  }

  function render(d){
    const i=d.item||{}, b=d.bundle_components||[], tx=d.transactions||[];
    activeRow(i.id);
    const stock=Number(i.current_stock||0), reserved=Number(i.reserve_qty||0), available=stock-reserved, sv=i.item_type==='service'?0:Number(i.purchase_price||0)*stock;
    let h='<div class="item-detail-card panel"><div class="item-detail-top"><div><h2>'+esc(i.name)+' <span class="item-share">↗</span></h2><div class="item-subline">'+esc(i.code||i.barcode||'')+'</div></div><div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">'+(i.barcode?'<span class="subtle">Barcode: <b>'+esc(i.barcode)+'</b></span>':'')+'<a class="btn" href="<?=e(url('item-ledger'))?>?item='+i.id+'">ITEM STOCK LEDGER</a>'+(i.item_type==='product' && <?=has_permission('items.bundle')?'true':'false'?>?'<button type="button" class="btn primary" onclick="senseLoadItemDialog(\'view\','+i.id+',\'itemBundleModal\')">Manage Bundle</button>':'')+(<?=has_permission('items.note')?'true':'false'?>?'<button type="button" class="btn" onclick="senseLoadItemDialog(\'view\','+i.id+',\'itemNoteModal\')">'+(String(i.item_note||'').trim()?'Edit Note':'+ Add Note')+'</button>':'')+(<?=has_permission('items.adjust')?'true':'false'?>?'<button type="button" class="btn primary adjust-btn" onclick="senseLoadItemDialog(\'view\','+i.id+',\'adjustModal\')">☷ ADJUST ITEM</button>':'')+'</div></div><div class="item-price-grid item-info-grid-v237"><div class="item-inline-meta-row-v237"><span><strong>DESCRIPTION:</strong> '+(i.description?esc(i.description):'—')+'</span><span><strong>WARRANTY:</strong> '+esc(i.warranty||'—')+'</span><span><strong>LOCATION:</strong> '+esc(i.location||'—')+'</span>'+(i.item_note?'<span class="item-note-inline-v238"><strong>NOTE:</strong> '+esc(i.item_note)+'</span>':'')+'</div><div class="item-info-value-v237"><span>SALE PRICE:</span> <b>'+money(i.sale_price)+'</b></div><div class="item-info-value-v237 stock-right"><span>STOCK QUANTITY:</span> <b class="'+(stock<0?'negative-value':'positive-value')+'">'+(i.item_type==='service'?'—':qty(stock))+'</b></div><div class="item-info-value-v237"><span>RESERVE QUANTITY:</span> <b>'+(i.item_type==='service'?'—':qty(reserved))+'</b></div><div class="item-info-value-v237 stock-right"><span>AVAILABLE FOR SALE:</span> <b class="'+(available<0?'negative-value':'positive-value')+'">'+(i.item_type==='service'?'—':qty(available))+'</b></div><div class="item-info-value-v237"><span>PURCHASE PRICE:</span> <b>'+money(i.purchase_price)+'</b></div><div class="item-info-value-v237 stock-right"><span>STOCK VALUE:</span> <b>'+money(sv)+'</b></div></div></div>';
    if(i.item_type==='product'&&b.length){h+='<div class="panel item-bundle-card" style="margin-top:10px"><div class="panel-head"><div><h2>BUNDLE / INCLUDED ITEMS</h2><span class="subtle">Included items are added with the configured unit price and quantity.</span></div></div><div class="table-wrap"><table><thead><tr><th>ITEM</th><th>PRICE/UNIT</th><th>QTY</th></tr></thead><tbody>'+b.map(x=>'<tr><td>└─ '+esc(x.name)+'</td><td>'+money(x.unit_price)+'</td><td>'+qty(x.quantity)+' '+esc(x.unit_symbol||'')+'</td></tr>').join('')+'</tbody></table></div></div>';}
    h+='<div class="item-transactions panel"><div class="panel-head"><h2>TRANSACTIONS</h2><div class="tx-tools"><input class="input" id="itemTxSearchAjax" placeholder="⌕ Search"><span class="export-icon">▣</span></div></div><div class="table-wrap"><table><thead><tr><th>DATE &amp; TIME</th><th>TYPE / NO</th><th>NAME</th><th>QUANTITY</th><th>PRICE/UNIT</th><th>STATUS</th><th></th></tr></thead><tbody>';
     if(tx.length) tx.forEach(x=>{const t=String(x.txn_type||''),label=({sale:'Sale',purchase:'Purchase',sale_return:'Sale Return',purchase_return:'Purchase Return',reversal:'Stock Reversal',payment_in:'Payment In',payment_out:'Payment Out',manual_add:'Stock Adjustment',manual_reduce:'Stock Adjustment',opening_stock:'Opening Stock',opening_adjustment:'Opening Stock Adjustment',delivery_challan:'Delivery Challan'})[t]||t.replace(/_/g,' '),sid=Number(x.source_transaction_id||0),stockId=Number(x.stock_movement_id||0),doc=x.document_no||'—',docUrl=t==='sale'&&sid?'<?=e(url('sales'))?>?view='+sid:t==='purchase'&&sid?'<?=e(url('purchase'))?>?view='+sid:'',sourceRoute=t==='sale'?'sales':'purchase',editRoute=t==='sale'?'sale-new':'purchase-new',isDocTx=(t==='sale'||t==='purchase')&&sid>0,isDeletedDocTx=isDocTx&&!!x.deleted_at,isSystemMove=t==='reversal',isLinkedMove=!!x.raw_transaction_id&&!isDocTx,txViewUrl=isDocTx?(editRoute+'?edit='+sid):(base+'?tab='+encodeURIComponent(tab())+'&view='+encodeURIComponent(i.id)+(stockId?'&stock_view='+encodeURIComponent(stockId):'')),txDeleteAction=isDocTx?sourceRoute:(base+'?tab='+encodeURIComponent(tab())+'&view='+encodeURIComponent(i.id)),txDeleteFields=isDocTx?'<input type="hidden" name="action" value="delete"><input type="hidden" name="transaction_id" value="'+sid+'">':'<input type="hidden" name="item_tx_action" value="delete_stock"><input type="hidden" name="item_id" value="'+i.id+'"><input type="hidden" name="stock_id" value="'+stockId+'">',menu=(isDeletedDocTx?'<span class="subtle" title="This document is in Recycle Bin">Deleted</span>':isSystemMove?'<span class="subtle" title="System-generated stock reversal">System</span>':isLinkedMove?'<span class="subtle" title="Linked to a transaction">Linked</span>':'<button type="button" aria-label="Transaction actions" aria-expanded="false" onclick="return SutoTxV72.toggle(this,event)" style="width:32px;height:32px;padding:0;border:1px solid #cfd8e3;background:#fff!important;color:#334155;border-radius:7px;cursor:pointer;font-size:18px;line-height:30px;display:inline-flex;align-items:center;justify-content:center;box-shadow:0 1px 3px rgba(0,0,0,.08);">⋮</button><div class="tx-action-menu-v72" hidden style="position:fixed;display:none;min-width:165px;padding:6px;background:#fff!important;color:#1f2937!important;border:1px solid #dbe3ee;border-radius:9px;box-shadow:0 14px 36px rgba(15,23,42,.18);z-index:2147483647;"><a href="'+esc(txViewUrl)+'" style="display:block;width:100%;box-sizing:border-box;padding:9px 11px;border-radius:6px;background:#fff!important;color:#1f2937!important;text-decoration:none;">View/Edit</a><form method="post" action="'+esc(txDeleteAction)+'" style="margin:0" onsubmit="return confirm(\'Delete this transaction? It will move to Recycle Bin.\');"><input type="hidden" name="_csrf" value="<?=e(csrf_token())?>">'+txDeleteFields+'<button type="submit" style="display:block;width:100%;box-sizing:border-box;padding:9px 11px;border:0;border-radius:6px;background:#fff!important;color:#1f2937!important;text-align:left;cursor:pointer;">Delete</button></form></div>'); h+='<tr><td>'+dt(x.txn_date)+'</td><td>'+esc(label)+' '+(docUrl?'<a class="tx-doc-link" href="'+esc(docUrl)+'">'+esc(doc)+'</a>':esc(doc))+'</td><td>'+esc(x.party_name||label)+'</td><td>'+qty(x.qty)+' '+esc(i.unit_symbol||'')+'</td><td>'+money(x.unit_price)+'</td><td><span class="tx-status">'+esc(x.status||'')+'</span></td><td class="tx-more" style="width:52px;text-align:center">'+menu+'</td></tr>';});
    else h+='<tr><td colspan="7" class="subtle">No transactions for this item yet.</td></tr>';
    h+='</tbody></table></div></div>';
    detail.innerHTML=h;
    // localStorage is optional; a browser privacy setting must never break item selection.
    try{localStorage.setItem('sense.selectedItem',JSON.stringify({id:Number(i.id),tab:tab()}));}catch(_){}
    try{const u=new URL(location.href);u.searchParams.delete('view');u.searchParams.delete('edit');u.searchParams.delete('stock_view');history.replaceState({},'',u.pathname+(u.search?'?'+u.searchParams.toString():''));}catch(_){}
  }

  let senseItemSelectionRequest=0;
  async function selectItem(id,fallbackHref){
    const itemId=String(id||'').trim();
    if(!itemId)return;
    const requestId=++senseItemSelectionRequest;
    detail.innerHTML='<div class="panel empty-detail"><div class="empty-icon">▣</div><h2>Loading Item…</h2><p class="subtle">Please wait.</p></div>';
    try{
      const res=await fetch(api+'?id='+encodeURIComponent(itemId),{
        credentials:'same-origin',
        cache:'no-store',
        headers:{Accept:'application/json'}
      });
      const raw=await res.text();
      let d;
      try{d=JSON.parse(raw);}catch(_){throw new Error('Item details API returned an invalid response.');}
      if(!res.ok||!d?.ok)throw new Error(d?.error||('Item could not be loaded (HTTP '+res.status+').'));
      if(requestId!==senseItemSelectionRequest)return;
      render(d);
    }catch(e){
      if(requestId!==senseItemSelectionRequest)return;
      // Progressive fallback: load the server-rendered item detail view.
      // This also covers blocked/failed AJAX requests and JavaScript edge cases.
      const target=fallbackHref||(
        base+'?tab='+encodeURIComponent(tab())+'&view='+encodeURIComponent(itemId)
      );
      try{
        const fallback=new URL(target,location.href);
        if(fallback.href!==location.href){
          location.assign(fallback.href);
          return;
        }
      }catch(_){}
      detail.innerHTML='<div class="panel empty-detail"><div class="empty-icon">!</div><h2>Unable to load item</h2><p class="subtle">'+esc(e.message||'Please reload the Items page.')+'</p></div>';
    }
  }

  function senseBundleEsc(value){
    return String(value??'').replace(/[&<>"']/g,function(m){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[m];});
  }
  function senseRenderBundleModal(data){
    const products=Array.isArray(data.products)?data.products:[];
    const components=Array.isArray(data.components)?data.components:[];
    const esc=senseBundleEsc;
    const options='<option value="">Select product</option>'+products.map(function(p){return '<option value="'+Number(p.id)+'">'+esc(p.name)+'</option>';}).join('');
    const row=function(component){
      const selectedId=Number(component?.item_id||component?.component_item_id||0);
      const qty=Number(component?.quantity||1);
      const price=Math.max(0,Number(component?.unit_price||0));
      const select=selectedId?options.replace('<option value="'+selectedId+'">','<option value="'+selectedId+'" selected>'):options;
      return '<tr class="bundle-config-row"><td><select name="component_item_id[]" aria-label="Included item">'+select+'</select></td><td><input type="number" name="component_price[]" min="0" step="0.0001" value="'+price+'" aria-label="Unit price"></td><td><input type="number" name="component_qty[]" min="0.001" step="0.001" value="'+(qty>0?qty:1)+'" aria-label="Quantity"></td><td><button type="button" class="btn small-btn" onclick="removeBundleConfigRow(this)" aria-label="Remove included item">×</button></td></tr>';
    };
    const existing=document.getElementById('itemBundleModal');
    if(existing)existing.remove();
    const backdrop=document.createElement('div');
    backdrop.className='modal-backdrop show';
    backdrop.id='itemBundleModal';
    backdrop.innerHTML='<div class="modal" role="dialog" aria-modal="true" aria-labelledby="itemBundleModalTitle" style="width:min(820px,calc(100vw - 28px));max-height:calc(100vh - 28px);overflow:auto">'+
      '<div class="modal-head"><h2 id="itemBundleModalTitle">Bundle / Included Items</h2><button class="close" type="button" onclick="closeModal(\'itemBundleModal\')">×</button></div>'+
      '<form method="post" action="'+esc(base)+'"><div class="form-body">'+
      '<input type="hidden" name="_csrf" value="'+esc(data.csrf||'')+'"><input type="hidden" name="action" value="save_bundle"><input type="hidden" name="parent_item_id" value="'+Number(data.parent?.id||0)+'">'+
      '<div class="subtle" style="margin-bottom:10px"><strong>'+esc(data.parent?.name||'')+'</strong> remains the main product. Set the included item unit price and quantity below.</div>'+
      '<div class="entry-table"><table><thead><tr><th>ITEM</th><th style="width:150px">PRICE/UNIT</th><th style="width:130px">QTY</th><th style="width:70px"></th></tr></thead><tbody id="itemBundleRows">'+(components.length?components.map(row).join(''):row(null))+'</tbody></table></div>'+
      '<template id="itemBundleRowTemplate">'+row(null)+'</template>'+
      '<div style="margin-top:10px"><button type="button" class="btn" onclick="addBundleConfigRow()">+ Add Included Item</button></div>'+
      '</div><div class="form-footer"><button type="button" class="btn" onclick="closeModal(\'itemBundleModal\')">Cancel</button><button type="submit" class="btn primary">Save Bundle</button></div></form></div>';
    backdrop.addEventListener('click',function(e){if(e.target===backdrop)closeModal('itemBundleModal');});
    document.body.appendChild(backdrop);
  }
  window.senseLoadItemDialog=async function(mode,id,modalId){
    try{
      if(modalId==='adjustModal'){
        const res=await fetch(api+'?id='+encodeURIComponent(id),{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
        const data=await res.json();
        if(!res.ok||!data?.ok)throw new Error(data?.error||'Item details could not be loaded.');
        const item=data.item||{};
        if(item.item_type!=='product')throw new Error('Only product stock can be adjusted.');
        const csrf=document.querySelector('#itemModal input[name="_csrf"]')?.value||'';
        if(!csrf)throw new Error('Security token is missing. Reload the Items page and try again.');
        const itemId=Number(item.id||id);
        const action=base+'?tab='+encodeURIComponent(tab())+'&view='+encodeURIComponent(itemId);
        const purchasePrice=Math.max(0,Number(item.purchase_price||0)).toFixed(2);
        const now=new Date();
        const today=now.getFullYear()+'-'+String(now.getMonth()+1).padStart(2,'0')+'-'+String(now.getDate()).padStart(2,'0');
        const existing=document.getElementById('adjustModal');
        if(existing)existing.remove();
        const backdrop=document.createElement('div');
        backdrop.className='modal-backdrop';
        backdrop.id='adjustModal';
        backdrop.innerHTML=
          '<div class="stock-adjust-dialog" role="dialog" aria-modal="true" aria-labelledby="stockAdjustTitle">'+
            '<div class="stock-adjust-head"><h2 id="stockAdjustTitle">Stock Adjustment</h2><button class="close" type="button" data-adjust-close aria-label="Close">×</button></div>'+
            '<form method="post" id="stockAdjustForm" action="'+esc(action)+'">'+
              '<div class="stock-adjust-body">'+
                '<div class="stock-adjust-top"><div><div class="subtle stock-item-label">Item Name</div><strong>'+esc(item.name||'')+'</strong></div>'+
                  '<div class="form-group adjustment-date-wrap"><label>Adjustment Date</label><input type="date" name="adjustment_date" value="'+today+'"></div>'+
                '</div>'+
                '<div class="stock-mode-switch" role="group" aria-label="Stock adjustment mode">'+
                  '<button type="button" class="stock-mode active" data-mode="add">Add Stock</button><span class="switch-knob" aria-hidden="true"></span>'+
                  '<button type="button" class="stock-mode" data-mode="reduce">Reduce Stock</button>'+
                '</div>'+
                '<input type="hidden" name="_csrf" value="'+esc(csrf)+'">'+
                '<input type="hidden" name="action" value="adjust_stock">'+
                '<input type="hidden" name="item_id" value="'+itemId+'">'+
                '<input type="hidden" name="mode" id="stockMode" value="add">'+
                '<div class="stock-adjust-grid">'+
                  '<div class="form-group"><label>Total Qty</label><input class="stock-qty-input" type="number" step="0.01" min="0.01" name="quantity" required placeholder="Enter quantity"></div>'+
                  '<div class="form-group"><label>Unit</label><input value="'+esc(item.unit_symbol||'')+'" disabled></div>'+
                  '<div class="form-group"><label>At Price</label><input type="number" step="0.01" min="0" name="at_price" value="'+purchasePrice+'" placeholder="0.00"></div>'+
                  '<div class="form-group details-field"><label>Details</label><input name="note" placeholder="Details"></div>'+
                '</div>'+
                '<div class="current-stock-strip"><span>Current Stock</span><strong>'+esc(qty(item.current_stock||0))+' '+esc(item.unit_symbol||'')+'</strong></div>'+
              '</div>'+
              '<div class="stock-adjust-footer"><button type="button" class="btn" data-adjust-cancel>Cancel</button><button type="submit" class="btn primary">Save</button></div>'+
            '</form>'+
          '</div>';
        document.body.appendChild(backdrop);
        backdrop.querySelector('[data-adjust-close]')?.addEventListener('click',()=>closeModal('adjustModal'));
        backdrop.querySelector('[data-adjust-cancel]')?.addEventListener('click',()=>closeModal('adjustModal'));
        backdrop.querySelectorAll('.stock-mode').forEach(button=>button.addEventListener('click',()=>setStockMode(button.dataset.mode||'add')));
        backdrop.addEventListener('click',event=>{if(event.target===backdrop)closeModal('adjustModal');});
        openModal('adjustModal');
        return;
      }
      if(modalId==='itemBundleModal'){
        const endpoint='<?=e(url('item-bundle-manage-api'))?>';
        const res=await fetch(endpoint+'?id='+encodeURIComponent(id),{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
        const data=await res.json();
        if(!res.ok||!data?.ok)throw new Error(data?.error||'Bundle details could not be loaded.');
        senseRenderBundleModal(data);
        return;
      }
      const q='?tab='+encodeURIComponent(tab())+(mode==='edit'?'&edit=':'&view=')+encodeURIComponent(id);
      const res=await fetch(base+q,{credentials:'same-origin',cache:'no-store'}),html=await res.text(),doc=new DOMParser().parseFromString(html,'text/html'),fresh=doc.getElementById(modalId);
      if(!fresh)throw new Error('Item dialog could not be loaded.');
      document.getElementById(modalId)?.replaceWith(fresh);
      openModal(modalId);
    }catch(e){alert(e.message||'Could not load item dialog.');}
  };

  document.addEventListener('click',function(e){
    const target=e.target;
    const link=(target instanceof Element)?target.closest('.item-master-main'):null;
    if(!link)return;
    // Preserve open-in-new-tab and other native link gestures.
    if(e.button!==0||e.metaKey||e.ctrlKey||e.shiftKey||e.altKey)return;
    const row=link.closest('.item-master-row');
    const id=row?.dataset.itemId||link.dataset.itemSelect||'';
    if(!id)return;
    e.preventDefault();
    selectItem(id,link.href);
  });

  document.addEventListener('DOMContentLoaded',function(){
    const params=new URLSearchParams(location.search);
    const initialView=params.get('view');
    if(initialView){
      // PHP has already rendered this item on the server. Do not issue a
      // second AJAX request on first paint; keep that server-rendered detail.
      try{localStorage.setItem('sense.selectedItem',JSON.stringify({id:Number(initialView),tab:tab()}));}catch(_){}
      try{
        params.delete('view');
        params.delete('edit');
        params.delete('stock_view');
        history.replaceState({},'',location.pathname+(params.toString()?'?'+params.toString():''));
      }catch(_){}
      return;
    }

    try{
      const keepTab=tab();
      history.replaceState({},'',location.pathname+(keepTab?'?tab='+encodeURIComponent(keepTab):''));
    }catch(_){}

    let savedObj=null;
    try{
      const saved=localStorage.getItem('sense.selectedItem');
      savedObj=saved?JSON.parse(saved):null;
    }catch(_){savedObj=null;}

    let row=null;
    try{
      row=savedObj&&savedObj.tab===tab()
        ?document.querySelector('.item-master-row[data-item-id="'+CSS.escape(String(savedObj.id))+'"]')
        :document.querySelector('.item-master-row.selected');
    }catch(_){}
    if(row)selectItem(row.dataset.itemId,row.querySelector('.item-master-main')?.href);
  });

})();
</script>
<?php if($edit):?><script>document.addEventListener('DOMContentLoaded',()=>openModal('itemModal'))</script><?php endif; page_end();exit;
}

if(in_array($route,['sale-new','purchase-new'],true)){
    $u=require_login();
    page_start($route==='sale-new'?'Sale':'Purchase');
    $isSale=$route==='sale-new'; $cid=(int)$u['company_id']; $pdo=db();
    $type=$isSale?'sale':'purchase'; $prefix=$isSale?'SI-':'PB-';
    $editId=(int)($_GET['edit']??0);
    $editTx=null; $editLines=[]; $editPayments=[]; $serialMap=[];
    if($editId>0){
        $st=db()->prepare('SELECT t.*,p.name party_name,p.phone party_phone FROM transactions t LEFT JOIN parties p ON p.id=t.party_id WHERE t.id=? AND t.company_id=? AND t.txn_type=? AND t.deleted_at IS NULL LIMIT 1');
        $st->execute([$editId,$cid,$type]); $editTx=$st->fetch();
        if(!$editTx){http_response_code(404);echo '<div class="panel"><h1>'.e($isSale?'Sale transaction not found':'Purchase transaction not found').'</h1></div>';page_end();exit;}
        $st=db()->prepare('SELECT ti.*,i.item_type,i.serial_tracked,u.symbol unit_symbol FROM transaction_items ti JOIN items i ON i.id=ti.item_id LEFT JOIN units u ON u.id=i.unit_id WHERE ti.transaction_id=? ORDER BY ti.id');
        $st->execute([$editId]); $editLines=$st->fetchAll();
        $serialMap=[]; $ss=$pdo->prepare('SELECT tis.transaction_item_id,isx.serial_number FROM transaction_item_serials tis JOIN item_serials isx ON isx.id=tis.serial_id WHERE tis.transaction_id=? AND tis.company_id=? ORDER BY tis.id');$ss->execute([$editId,$cid]);foreach($ss->fetchAll() as $sr){$serialMap[(int)$sr['transaction_item_id']][]=(string)$sr['serial_number'];}
        $st=db()->prepare('SELECT * FROM payment_lines WHERE transaction_id=? ORDER BY id');
        $st->execute([$editId]); $editPayments=$st->fetchAll();
    }
    $parties=db()->prepare('SELECT id,name,phone,party_type FROM parties WHERE company_id=? AND EXISTS(SELECT 1 FROM party_roles pr WHERE pr.party_id=parties.id AND pr.role IN (?,?,?)) ORDER BY name');
    $parties->execute([$cid,'customer','both','supplier']); $partyRows=$parties->fetchAll();
    $items=get_items($cid);
    $banks=db()->prepare('SELECT id,name,bank_name,account_number FROM bank_accounts WHERE company_id=? AND active=1 ORDER BY name'); $banks->execute([$cid]); $bankRows=$banks->fetchAll();
    $pageHeading=$editTx?($isSale?'Edit Sale Invoice':'Edit Purchase Bill'):($isSale?'Sale':'Purchase');
    $pageSub=$editTx?('Edit '.($isSale?'Sales Invoice':'Purchase Bill').' '.$editTx['document_no']):($isSale?'Create Sales Invoice':'Create Purchase Bill');
    $rows=$editLines ?: [null];
    $payRows=$editPayments ?: [null];
?>
<div class="page-title"><div><h1><?=e($pageHeading)?></h1><p><?=e($pageSub)?></p></div><a class="btn" href="<?=e(url($isSale?'sales':'purchase'))?>">Back to List</a></div>
<form id="txnForm" class="transaction-form txn-compact <?= $isSale ? '' : 'purchase-entry-form' ?>" method="post" action="<?=e(url('transaction-save'))?>" onsubmit="return validateTransactionForm()">
<input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="txn_type" value="<?=$type?>"><?php if($editTx):?><input type="hidden" name="transaction_id" value="<?=$editTx['id']?>"><?php endif; ?>
<div class="panel">
  <div class="entry-top <?= $isSale?'sale-entry-top':'purchase-entry-top' ?>">
    <div>
      <?php party_search_field($isSale?'Customer':'Supplier',$isSale?'customer':'supplier',(int)($editTx['party_id']??0),$editTx['party_name']??'',(($editTx['party_phone']??'')),$isSale?false:true); ?>
      <div class="subtle" style="margin-top:6px;display:flex;gap:8px;align-items:center"><button type="button" class="btn small-btn" onclick="senseOpenInlinePartyModal('<?=$isSale?'customer':'supplier'?>')">+ Add Party</button><?= $isSale?' <span>(Customer optional for Cash Sale)</span>':'' ?></div>
    </div>
    <div class="entry-right <?= $isSale?'sale-invoice-meta':'' ?>">
      <div class="form-group"><label><?=$isSale?'Invoice':'Bill'?> Number</label><input name="document_no" value="<?=e($editTx['document_no']??'')?>" placeholder="Auto: <?=$prefix?>01"></div>
      <div class="form-group"><label><?=$isSale?'Invoice':'Bill'?> Date*</label><?php $editDateTime=(!empty($editTx['txn_date']))?date('Y-m-d\TH:i',strtotime((string)$editTx['txn_date'])):date('Y-m-d\TH:i'); ?><input type="<?= $isSale?'datetime-local':'date' ?>" name="txn_date" value="<?=e($isSale?$editDateTime:($editTx['txn_date']??date('Y-m-d')))?>" required></div>
      <?php if(!$isSale): ?><div class="subtle sale-purchase-note" style="margin-top:8px">BDT · Negative stock allowed</div><?php endif; ?>
    </div>
  </div>
  <div class="entry-table">
    <table><thead><tr><th>#</th><th>ITEM</th><th>QTY</th><th>UNIT</th><th>PRICE/UNIT</th><th>AMOUNT</th><th></th></tr></thead>
    <tbody id="entryRows">
<?php foreach($rows as $ri=>$r): $rid=(int)($r['item_id']??0); $rv=(float)($r['qty']??1); $rp=(float)($r['unit_price']??0); $rd=(float)($r['discount']??0); ?>
      <tr class="sale-row"><td><?=($ri+1)?></td><td><div class="item-picker-cell"><?php item_search_field($rid,'','',$isSale?'sale':'purchase'); ?><button type="button" class="serial-trigger-btn" hidden title="Enter serial numbers">Serial</button><select class="item-select item-source-select" name="item_id[]" onchange="updatePrice(this)"><option value="">Select item</option><?php foreach($items as $it):?><option value="<?=$it['id']?>" data-sale="<?=$it['sale_price']?>" data-buy="<?=$it['purchase_price']?>" data-unit="<?=e($unitSymbols[(int)($it['unit_id']??0)]??'')?>" data-type="<?=$it['item_type']?>" data-serial-tracked="<?=((int)($it['serial_tracked']??0))?>" <?=($rid===(int)$it['id'])?'selected':''?>><?=e($it['name'])?></option><?php endforeach;?></select><div class="serial-entry-box" hidden data-mode="<?=$type?>"><textarea name="serial_numbers[]" class="serial-number-input" tabindex="-1" aria-hidden="true"><?=e(implode("\n",$serialMap[$r['id']]??[]))?></textarea></div></div></td><td><input class="qty" type="number" min="0.01" step="0.01" name="qty[]" value="<?=e((string)$rv)?>"></td><td><span class="unit-label subtle"><?=e($r['unit_symbol']??'—')?></span></td><td><input class="price" type="number" step="0.01" min="0" name="price[]" value="<?=e((string)$rp)?>"></td><td><input class="line-disc" type="number" step="0.01" min="0" name="discount[]" value="<?=e((string)$rd)?>"></td><td class="amount"><?=money(max(0,$rv*$rp-$rd))?></td><td><button type="button" class="row-remove-btn" onclick="removeRow(this)" aria-label="Remove item row" title="Remove row">×</button></td></tr>
<?php endforeach; ?>
    </tbody></table>
  </div>
  <div class="entry-actions"><div style="display:flex;gap:8px"><button type="button" class="btn" onclick="addRow('<?=$type?>')">+ Add Row</button><button type="button" class="btn" onclick="senseOpenInlineProductModal('#entryRows','<?=$type?>')">+ Add Product</button></div><span><b>Items Total</b <strong id="subTotal"><?=money((float)($editTx['subtotal']??0))?></strong></span></div>
  <?php if($isSale): ?>
  <div class="sale-adjustments">
    <div class="form-group"><label>Tax / VAT <span class="subtle">(optional)</span></label><input id="tax" type="number" step="0.01" min="0" name="tax" value="<?=e((string)($editTx['tax']??0))?>"></div>
    <div class="form-group"><label>Direct Expense</label><input id="directExpense" type="number" step="0.01" min="0" name="direct_expense" value="<?=e((string)($editTx['direct_expense']??0))?>"></div>
    <div class="form-group"><label>Invoice Discount</label><input id="invoiceDiscount" type="number" step="0.01" min="0" name="invoice_discount" value="<?=e((string)($editTx['invoice_discount']??0))?>"></div>
  </div>
  <?php else: ?>
  <div class="grid3">
    <div class="form-group"><label>Invoice Discount</label><input id="invoiceDiscount" type="number" step="0.01" min="0" name="invoice_discount" value="<?=e((string)($editTx['invoice_discount']??0))?>"></div>
    <div class="form-group"><label>Tax / VAT <span class="subtle">(optional)</span></label><input id="tax" type="number" step="0.01" min="0" name="tax" value="<?=e((string)($editTx['tax']??0))?>"></div>
    <div class="form-group"><label>Direct Expense</label><input id="directExpense" type="number" step="0.01" min="0" name="direct_expense" value="<?=e((string)($editTx['direct_expense']??0))?>"></div>
  </div>
  <?php endif; ?>
  <div class="grid2" style="margin-top:12px">
    <div class="form-group"><label>Description / Note</label><textarea name="notes" rows="3" placeholder="Add description"><?=e($editTx['notes']??'')?></textarea></div>
    <div class="payment-box"><div class="panel-head payment-panel-head"><div class="payment-title-wrap"><h2>Payment</h2><?php if($isSale): ?><label class="received-toggle"><input type="checkbox" id="receivedToggle" name="received" value="1" <?=($editTx && (float)$editTx['due']<=0.009 && (float)$editTx['total']>0)?'checked':''?>> <span>Received</span></label><?php endif; ?></div><span class="subtle">Multiple methods allowed</span></div>
      <div id="paymentRows">
<?php foreach($payRows as $pi=>$pr): $pm=(string)($pr['method']??'cash'); $pa=(float)($pr['amount']??0); ?>
        <div class="payment-line" data-payment-row><select name="pay_method[]" onchange="togglePaymentFields(this)"><?=payment_select_options($bankRows,$pm,(string)($pr['account_name']??''))?></select><input type="date" name="pay_cheque_date[]" class="pay-cheque-date" style="display:none" value="<?=e($pr['cheque_date']??'')?>"><input type="number" min="0" step="0.01" name="pay_amount[]" value="<?=e((string)$pa)?>" placeholder="Amount"><input name="pay_ref[]" value="<?=e($pr['reference_no']??'')?>" placeholder="Reference / Cheque No."><button type="button" class="payment-remove" onclick="removePayment(this)" aria-label="Remove payment">×</button></div>
<?php endforeach; ?>
      </div>
      <button type="button" class="btn" onclick="addPayment()">+ Add Payment</button>
    </div>
  </div>
  <div class="grand"><span>Total</span><b id="grandTotal"><?=money((float)($editTx['total']??0))?></b></div>
  <div class="payment-summary"><span>Paid <b id="paidPreview"><?=money((float)($editTx['paid']??0))?></b></span><span>Due <b id="duePreview"><?=money((float)($editTx['due']??0))?></b></span></div>
  <div class="form-footer" style="margin:0 -16px -16px"><?php if($isSale): ?><button type="submit" name="save_and_print" value="1" class="btn">Save and Print</button><?php endif; ?><a class="btn" href="<?=e(url($isSale?'sales':'purchase'))?>">Cancel</a><button type="submit" class="btn primary"><?= $editTx?'Update':'Save' ?></button></div>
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
function renumberTxnRows(){document.querySelectorAll('#entryRows .sale-row').forEach(function(r,i){if(r.children[0])r.children[0].textContent=i+1;});}
function rowHasItem(row){return !!row?.querySelector('.item-select')?.value;}
function removeRow(btn){
  const row=btn?.closest('.sale-row'); const body=document.getElementById('entryRows'); if(!row||!body)return;
  row.remove(); renumberTxnRows();
  if(typeof recalc==='function') recalc();
}
function addRow(type){
  const body=document.getElementById('entryRows'); const first=body?.querySelector('.sale-row'); if(!body||!first)return;
  const clone=first.cloneNode(true);
  clone.querySelectorAll('input').forEach(function(i){
    if(i.classList.contains('qty')) i.value='1';
    else if(i.classList.contains('price')||i.classList.contains('line-disc')) i.value='0';
    else if(i.name==='serial_numbers[]') i.value='';
  });
  clone.querySelectorAll('select').forEach(function(s){s.selectedIndex=0;});
  const itemSearch=clone.querySelector('.item-search-input'); if(itemSearch)itemSearch.value='';
  const clear=clone.querySelector('.item-search-clear'); if(clear)clear.style.display='none';
  const results=clone.querySelector('.item-search-results'); if(results){results.hidden=true;results.innerHTML='';}
  const unit=clone.querySelector('.unit-label'); if(unit)unit.textContent='—';
  const amt=clone.querySelector('.amount'); if(amt)amt.textContent='৳0.00';
  body.appendChild(clone); renumberTxnRows();
  if(typeof bindEntryRow==='function') bindEntryRow(clone);
  if(typeof window.SutoInitItemSearch==='function') window.SutoInitItemSearch(clone);
  if(typeof recalc==='function') recalc();
}
function validateTransactionForm(){
  const rows=[...document.querySelectorAll('#entryRows .sale-row')];
  let validCount=0;
  for(const row of rows){
    const item=row.querySelector('.item-select')?.value||'';
    const qty=parseFloat(row.querySelector('.qty')?.value||0)||0;
    const price=parseFloat(row.querySelector('.price')?.value||0)||0;
    if(!item){ row.remove(); continue; }
    if(qty<=0){ row.querySelector('.qty')?.focus(); alert('Please enter a valid quantity.'); return false; }
    if(price<0){ row.querySelector('.price')?.focus(); alert('Please enter a valid price.'); return false; }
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
<script>
window.updateItemCategoryTrigger=function(){
  const root=document.getElementById('itemCategoryDropdown');
  const out=document.getElementById('itemCategoryTriggerText');
  if(!root||!out)return;
  const names=[...root.querySelectorAll('input[name="category_ids[]"]:checked')].map(x=>x.nextElementSibling?.textContent.trim()||'').filter(Boolean);
  out.textContent=names.length?names.join(', '):'Select Category';
};
window.filterItemCategoryChoices=function(){
  const type=document.querySelector('#itemModal input[name="item_type"]:checked')?.value||'product';
  document.querySelectorAll('#itemModal .item-category-option').forEach(function(el){
    const show=el.dataset.categoryType===type;
    el.style.display=show?'flex':'none';
    if(!show){const cb=el.querySelector('input');if(cb)cb.checked=false;}
  });
  window.updateItemCategoryTrigger();
};
document.addEventListener('click',function(e){
  const dd=document.getElementById('itemCategoryDropdown');
  if(dd && dd.hasAttribute('open') && !dd.contains(e.target)) dd.removeAttribute('open');
});
document.addEventListener('DOMContentLoaded',function(){
  window.filterItemCategoryChoices();
  window.updateItemCategoryTrigger();
});
</script>
<?php render_inline_creation_modals(); page_end(); exit; }

