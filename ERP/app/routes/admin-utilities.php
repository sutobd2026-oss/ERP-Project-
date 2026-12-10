<?php
/* sense modular v1 route module extracted from the current public/index.php master. */
if($route==='accept-invite'){
    if(user())redirect('dashboard'); $token=trim($_GET['token']??'');
    $st=db()->prepare('SELECT i.*,c.name company_name FROM user_invites i JOIN companies c ON c.id=i.company_id WHERE i.token=? AND i.accepted_at IS NULL AND i.expires_at>NOW() LIMIT 1');$st->execute([$token]);$inv=$st->fetch();
    if(!$inv){http_response_code(404);exit('Invitation is invalid or expired.');}
    if($_SERVER['REQUEST_METHOD']==='POST'){
        check_csrf(); $name=trim($_POST['name']??$inv['name']??'');$pass=$_POST['password']??'';$pass2=$_POST['password_confirmation']??'';
        if(!$name || strlen($pass)<8 || $pass!==$pass2){flash('error','Enter your name and matching password (8+ characters).');redirect('accept-invite?token='.urlencode($token));}
        $pdo=db(); try{$pdo->beginTransaction();$role=$inv['role'];$valid=['admin','manager','accountant','sales','purchase','viewer','custom']; if(!in_array($role,$valid,true))$role='viewer'; $pdo->prepare('INSERT INTO users(company_id,name,email,password_hash,role,status) VALUES(?,?,?, ?,?,"active")')->execute([$inv['company_id'],$name,$inv['email'],password_hash($pass,PASSWORD_DEFAULT),$role]);$uid=(int)$pdo->lastInsertId(); $roleNameMap=['admin'=>'Admin','manager'=>'Manager','accountant'=>'Accountant','sales'=>'Sales','purchase'=>'Purchase','viewer'=>'Viewer','custom'=>'Custom','super_admin'=>'Super Admin']; $roleName=$roleNameMap[$role]??'Viewer'; $r=$pdo->prepare('SELECT id FROM roles WHERE company_id=? AND name=? LIMIT 1');$r->execute([$inv['company_id'],$roleName]); if($rid=$r->fetchColumn())$pdo->prepare('UPDATE users SET role_id=? WHERE id=?')->execute([$rid,$uid]); $pdo->prepare('UPDATE user_invites SET accepted_at=NOW() WHERE id=?')->execute([$inv['id']]); audit('accept','user_invite',(int)$inv['id'],['user_id'=>$uid]); $pdo->commit(); session_regenerate_id(true); $_SESSION['uid']=$uid; redirect('dashboard');}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();flash('error','Could not create the invited user account.');redirect('accept-invite?token='.urlencode($token));}
    }
    ?><!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Accept Invitation · sense</title><link rel="stylesheet" href="<?=e(url('assets/app.css'))?>"></head><body class="auth"><div class="auth-card"><div class="auth-brand"><span class="brandmark">SA</span><span>sense</span></div><h1>Join <?=e($inv['company_name'])?></h1><p>Complete your account setup.</p><?php foreach(flashes() as $f):?><div class="alert <?=$f[0]?>"><?=e($f[1])?></div><?php endforeach;?><form method="post"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><div class="form-group"><label>Name</label><input name="name" value="<?=e($inv['name']??'')?>" required></div><div class="form-group"><label>Email</label><input value="<?=e($inv['email'])?>" disabled></div><div class="form-group"><label>Password</label><input type="password" name="password" minlength="8" required></div><div class="form-group"><label>Confirm Password</label><input type="password" name="password_confirmation" minlength="8" required></div><button class="btn primary" style="width:100%;justify-content:center">Accept Invitation</button></form></div></body></html><?php exit;
}


if($route==='backup'){
    $u=require_login(); require_permission('backup_restore.view'); $cid=(int)$u['company_id'];
    $backupDir=__DIR__.'/../../storage/backups'; if(!is_dir($backupDir))@mkdir($backupDir,0750,true);
    if($_SERVER['REQUEST_METHOD']==='POST'){
        check_csrf(); $action=$_POST['backup_action']??'';
        if($action==='create'){
            try{
                $pdo=db(); $tables=$pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
                $sql="-- sense backup\n-- Company: ".(int)$cid."\n-- Created: ".date('Y-m-d H:i:s')."\nSET FOREIGN_KEY_CHECKS=0;\nSTART TRANSACTION;\n";
                foreach($tables as $table){
                    $t=str_replace('`','``',$table); $sql.="DROP TABLE IF EXISTS `{$t}`;\n";
                    $create=$pdo->query("SHOW CREATE TABLE `{$t}`")->fetch(); $sql.=$create['Create Table'].";\n";
                    $rows=$pdo->query("SELECT * FROM `{$t}`")->fetchAll();
                    if($rows){ $cols=array_map(fn($c)=>'`'.str_replace('`','``',$c).'`',array_keys($rows[0]));
                        foreach($rows as $row){ $vals=[]; foreach($row as $v){ if($v===null)$vals[]='NULL'; elseif(is_bool($v))$vals[]=$v?'1':'0'; else $vals[]=$pdo->quote((string)$v); } $sql.='INSERT INTO `'.$t.'` ('.implode(',',$cols).') VALUES ('.implode(',',$vals).');\n'; }
                    }
                }
                $sql.="COMMIT;\nSET FOREIGN_KEY_CHECKS=1;\n";
                $file='suto-accounting-backup-'.date('Ymd-His').'-company-'.$cid.'.sql'; file_put_contents($backupDir.'/'.$file,$sql,LOCK_EX); audit('backup','company',$cid,['file'=>$file]); flash('success','Backup created successfully.');
            }catch(Throwable $e){ flash('error','Backup failed: '.$e->getMessage()); }
            redirect('backup');
        }
        if($action==='restore'){
            if(empty($_FILES['backup_file']['tmp_name']) || ($_FILES['backup_file']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK){flash('error','Please choose a valid SQL backup file.');redirect('backup');}
            $name=$_FILES['backup_file']['name']??'backup.sql'; $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
            if($ext!=='sql'){flash('error','Only .sql backup files are supported.');redirect('backup');}
            $sql=file_get_contents($_FILES['backup_file']['tmp_name']); if($sql===false || strlen($sql)>50*1024*1024){flash('error','Backup file is invalid or too large (50 MB max).');redirect('backup');}
            try{ $pdo=db(); $pdo->exec("SET FOREIGN_KEY_CHECKS=0");
                foreach(preg_split('/;\s*(?:\r?\n|$)/',$sql) as $stmt){$stmt=trim($stmt); if($stmt==='' || str_starts_with($stmt,'--'))continue; $pdo->exec($stmt.';');}
                $pdo->exec("SET FOREIGN_KEY_CHECKS=1"); audit('restore','company',$cid,['file'=>$name]); flash('success','Backup restored successfully.');
            }catch(Throwable $e){$pdo->exec("SET FOREIGN_KEY_CHECKS=1"); flash('error','Restore failed: '.$e->getMessage());}
            redirect('backup');
        }
    }
    $files=[]; if(is_dir($backupDir)){ foreach(glob($backupDir.'/*.sql')?:[] as $f){$files[]= ['name'=>basename($f),'size'=>filesize($f),'time'=>filemtime($f)];} usort($files,fn($a,$b)=>$b['time']<=>$a['time']); }
    page_start('Backup / Restore');
    ?><div class="page-title"><div><h1>Backup / Restore</h1><p>Create a manual SQL backup or restore a previous backup.</p></div></div>
    <div class="grid2">
    <?php if(sense_has_permission_v203('backup_restore.backup')): ?><div class="panel"><div class="panel-head"><h2>Create Backup</h2></div><p class="subtle">Manual backup of the current application database.</p><form method="post"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="backup_action" value="create"><button class="btn primary">Create Backup</button></form></div><?php endif; ?>
    <?php if(sense_has_permission_v203('backup_restore.restore')): ?><div class="panel"><div class="panel-head"><h2>Restore Backup</h2></div><form method="post" enctype="multipart/form-data"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="backup_action" value="restore"><div class="form-group"><label>SQL Backup File</label><input type="file" name="backup_file" accept=".sql" required></div><button class="btn danger" onclick="return confirm('Restore this backup? Current database data may be overwritten.')">Restore Backup</button></form><p class="subtle" style="margin-top:8px">Restore replaces database objects contained in the backup file.</p></div><?php endif; ?>
    </div>
    <div class="panel" style="margin-top:14px"><div class="panel-head"><h2>Available Backups</h2></div><div class="table-wrap"><table><thead><tr><th>FILE</th><th>SIZE</th><th>CREATED</th></tr></thead><tbody><?php foreach($files as $f):?><tr><td><?=e($f['name'])?></td><td><?=e(number_format($f['size']/1024,1))?> KB</td><td><?=e(date('d/m/Y H:i',$f['time']))?></td></tr><?php endforeach;if(!$files):?><tr><td colspan="3" class="subtle">No backups created yet.</td></tr><?php endif;?></tbody></table></div></div><?php page_end();exit;
}

if($route==='recycle-bin'){
    $u=require_login(); require_permission('recycle_bin.view'); $cid=(int)$u['company_id']; $pdo=db();
    if($_SERVER['REQUEST_METHOD']==='POST'){check_csrf();$action=$_POST['recycle_action']??'';$type=$_POST['entity_type']??'';$id=(int)($_POST['id']??0);
        try{
            if($action==='restore'){
                if($type==='transaction'){
                    $pdo->beginTransaction();
                    try{
                        $txCheck=$pdo->prepare('SELECT * FROM transactions WHERE id=? AND company_id=? AND deleted_at IS NOT NULL LIMIT 1 FOR UPDATE');
                        $txCheck->execute([$id,$cid]);
                        $restoreTx=$txCheck->fetch();
                        if(!$restoreTx) throw new RuntimeException('Deleted transaction not found.');

                        $restoreType=(string)$restoreTx['txn_type'];
                        if($restoreType==='sale'){
                            // A deleted Sale may have had its serials sold again.
                            // Restore only when every linked serial is still available
                            // (or is already assigned to this same Sale).
                            $serialCheck=$pdo->prepare('SELECT isx.id,isx.serial_number,isx.status,isx.sale_transaction_id
                                FROM transaction_item_serials tis
                                JOIN item_serials isx ON isx.id=tis.serial_id AND isx.company_id=tis.company_id
                                WHERE tis.company_id=? AND tis.transaction_id=? AND tis.movement_type="sale"
                                FOR UPDATE');
                            $serialCheck->execute([$cid,$id]);
                            $saleSerials=$serialCheck->fetchAll(PDO::FETCH_ASSOC);
                            foreach($saleSerials as $serialRow){
                                $owner=(int)($serialRow['sale_transaction_id']??0);
                                if($serialRow['status']==='sold' && $owner===$id) continue;
                                if($serialRow['status']!=='available' || $owner>0){
                                    throw new RuntimeException('Cannot restore this Sale because serial '.$serialRow['serial_number'].' is no longer available.');
                                }
                            }
                            // Remove the stock reversal created when this Sale was deleted.
                            $pdo->prepare('DELETE FROM stock_movements WHERE company_id=? AND transaction_id IS NULL AND movement_type="reversal" AND note=?')
                                ->execute([$cid,'Reversal of deleted sale SI#'.$id]);
                            foreach($saleSerials as $serialRow){
                                $pdo->prepare('UPDATE item_serials SET status="sold",sale_transaction_id=? WHERE id=? AND company_id=?')
                                    ->execute([$id,(int)$serialRow['id'],$cid]);
                            }
                        }elseif($restoreType==='purchase'){
                            // Purchase deletion voids its serials; verify that none has
                            // since been assigned to a different purchase or sold.
                            $serialCheck=$pdo->prepare('SELECT isx.id,isx.serial_number,isx.status,isx.purchase_transaction_id,isx.sale_transaction_id
                                FROM transaction_item_serials tis
                                JOIN item_serials isx ON isx.id=tis.serial_id AND isx.company_id=tis.company_id
                                WHERE tis.company_id=? AND tis.transaction_id=? AND tis.movement_type="purchase"
                                FOR UPDATE');
                            $serialCheck->execute([$cid,$id]);
                            $purchaseSerials=$serialCheck->fetchAll(PDO::FETCH_ASSOC);
                            foreach($purchaseSerials as $serialRow){
                                if((int)$serialRow['purchase_transaction_id']!==$id || !in_array($serialRow['status'],['void','available'],true) || !empty($serialRow['sale_transaction_id'])){
                                    throw new RuntimeException('Cannot restore this Purchase because serial '.$serialRow['serial_number'].' has been used by another transaction.');
                                }
                            }
                            $pdo->prepare('UPDATE item_serials SET status="available" WHERE company_id=? AND purchase_transaction_id=? AND status="void" AND sale_transaction_id IS NULL')
                                ->execute([$cid,$id]);
                            // Remove the stock reversal created when this Purchase was deleted.
                            $pdo->prepare('DELETE FROM stock_movements WHERE company_id=? AND transaction_id IS NULL AND movement_type="reversal" AND note=?')
                                ->execute([$cid,'Reversal of deleted purchase '.$restoreTx['document_no']]);
                        }

                        $pdo->prepare('UPDATE transactions SET deleted_at=NULL WHERE id=? AND company_id=?')->execute([$id,$cid]);
                        // Transaction lines are soft-deleted together with the parent.
                        // Older schemas may not have transaction_items.deleted_at.
                        try{$pdo->prepare('UPDATE transaction_items SET deleted_at=NULL WHERE transaction_id=?')->execute([$id]);}catch(Throwable $ignored){}
                        $pdo->commit();
                    }catch(Throwable $restoreError){
                        if($pdo->inTransaction())$pdo->rollBack();
                        throw $restoreError;
                    }
                }
                elseif($type==='item'){$pdo->prepare('UPDATE items SET active=1 WHERE id=? AND company_id=?')->execute([$id,$cid]);}
                elseif($type==='party'){$pdo->prepare('UPDATE parties SET deleted_at=NULL WHERE id=? AND company_id=?')->execute([$id,$cid]);}
                audit('restore',$type,$id); flash('success','Restored successfully.');
            } elseif($action==='purge'){
                if($type==='transaction'){$pdo->prepare('DELETE FROM transactions WHERE id=? AND company_id=? AND deleted_at IS NOT NULL')->execute([$id,$cid]);}
                elseif($type==='item'){
                    $st=$pdo->prepare('SELECT COUNT(*) FROM transaction_items ti JOIN transactions t ON t.id=ti.transaction_id WHERE ti.item_id=? AND t.company_id=?');$st->execute([$id,$cid]);$transactionCount=(int)$st->fetchColumn();
                    if($transactionCount>0) throw new RuntimeException('This item cannot be permanently deleted because it still has '.$transactionCount.' transaction(s). Delete all linked transactions first.');
                    $pdo->prepare('DELETE FROM items WHERE id=? AND company_id=? AND active=0')->execute([$id,$cid]);
                }
                elseif($type==='party'){$pdo->prepare('DELETE FROM parties WHERE id=? AND company_id=? AND deleted_at IS NOT NULL')->execute([$id,$cid]);}
                audit('permanent_delete',$type,$id); flash('success','Deleted permanently.');
            }
        }catch(Throwable $e){flash('error','Action failed: '.$e->getMessage());}
        redirect('recycle-bin');
    }
    $tx=$pdo->prepare('SELECT id,document_no,txn_type,txn_date,total,deleted_at FROM transactions WHERE company_id=? AND deleted_at IS NOT NULL ORDER BY deleted_at DESC');$tx->execute([$cid]);$tx=$tx->fetchAll();
    $items=$pdo->prepare('SELECT id,name,item_type,updated_at FROM items WHERE company_id=? AND active=0 ORDER BY updated_at DESC');$items->execute([$cid]);$items=$items->fetchAll();
    $partyRows=[]; try{$st=$pdo->prepare('SELECT id,name,phone,party_type FROM parties WHERE company_id=? AND deleted_at IS NOT NULL ORDER BY id DESC');$st->execute([$cid]);$partyRows=$st->fetchAll();}catch(Throwable $e){}
    page_start('Recycle Bin'); ?><div class="page-title"><div><h1>Recycle Bin</h1><p>Restore deleted records or permanently remove them.</p></div></div>
    <div class="panel"><div class="panel-head"><h2>Deleted Transactions</h2></div><div class="table-wrap"><table><thead><tr><th>DOCUMENT</th><th>TYPE</th><th>DATE</th><th>TOTAL</th><th>ACTIONS</th></tr></thead><tbody><?php foreach($tx as $r):?><tr><td><?=e($r['document_no'])?></td><td><?=e(ucwords(str_replace('_',' ',$r['txn_type'])))?></td><td><?=e($r['txn_date'])?></td><td><?=money((float)$r['total'])?></td><td><?php if(sense_has_permission_v203('recycle_bin.restore')): ?><form method="post" style="display:inline"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="recycle_action" value="restore"><input type="hidden" name="entity_type" value="transaction"><input type="hidden" name="id" value="<?=$r['id']?>"><button class="btn small-btn">Restore</button></form><?php endif; ?> <?php if(sense_has_permission_v203('recycle_bin.delete')): ?><form method="post" style="display:inline" onsubmit="return confirm('Delete permanently?')"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="recycle_action" value="purge"><input type="hidden" name="entity_type" value="transaction"><input type="hidden" name="id" value="<?=$r['id']?>"><button class="btn small-btn danger">Delete</button></form><?php endif; ?></td></tr><?php endforeach;if(!$tx):?><tr><td colspan="5" class="subtle">No deleted transactions.</td></tr><?php endif;?></tbody></table></div></div>
    <div class="panel" style="margin-top:14px"><div class="panel-head"><h2>Deleted Items</h2></div><div class="table-wrap"><table><thead><tr><th>NAME</th><th>TYPE</th><th>UPDATED</th><th>ACTIONS</th></tr></thead><tbody><?php foreach($items as $r):?><tr><td><?=e($r['name'])?></td><td><?=e(ucfirst($r['item_type']))?></td><td><?=e($r['updated_at'])?></td><td><?php if(sense_has_permission_v203('recycle_bin.restore')): ?><form method="post" style="display:inline"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="recycle_action" value="restore"><input type="hidden" name="entity_type" value="item"><input type="hidden" name="id" value="<?=$r['id']?>"><button class="btn small-btn">Restore</button></form><?php endif; ?> <?php if(sense_has_permission_v203('recycle_bin.delete')): ?><form method="post" style="display:inline" onsubmit="return confirm('Delete permanently?')"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="recycle_action" value="purge"><input type="hidden" name="entity_type" value="item"><input type="hidden" name="id" value="<?=$r['id']?>"><button class="btn small-btn danger">Delete</button></form><?php endif; ?></td></tr><?php endforeach;if(!$items):?><tr><td colspan="4" class="subtle">No deleted items.</td></tr><?php endif;?></tbody></table></div></div>
    <div class="panel" style="margin-top:14px"><div class="panel-head"><h2>Deleted Parties</h2></div><div class="table-wrap"><table><thead><tr><th>NAME</th><th>PHONE</th><th>TYPE</th><th>ACTIONS</th></tr></thead><tbody><?php foreach($partyRows as $r):?><tr><td><?=e($r['name'])?></td><td><?=e($r['phone'])?></td><td><?=e(ucfirst($r['party_type']))?></td><td><?php if(sense_has_permission_v203('recycle_bin.restore')): ?><form method="post" style="display:inline"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="recycle_action" value="restore"><input type="hidden" name="entity_type" value="party"><input type="hidden" name="id" value="<?=$r['id']?>"><button class="btn small-btn">Restore</button></form><?php endif; ?> <?php if(sense_has_permission_v203('recycle_bin.delete')): ?><form method="post" style="display:inline" onsubmit="return confirm('Delete permanently?')"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="recycle_action" value="purge"><input type="hidden" name="entity_type" value="party"><input type="hidden" name="id" value="<?=$r['id']?>"><button class="btn small-btn danger">Delete</button></form><?php endif; ?></td></tr><?php endforeach;if(!$partyRows):?><tr><td colspan="4" class="subtle">No deleted parties.</td></tr><?php endif;?></tbody></table></div></div><?php page_end();exit;
}

if($route==='audit-log'){
    $u=require_login();require_permission('audit_log.view');$cid=(int)$u['company_id'];$from=$_GET['from']??date('Y-m-01');$to=$_GET['to']??date('Y-m-d');$q=trim($_GET['q']??'');
    $sql='SELECT a.*,u.name user_name FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id WHERE a.company_id=? AND DATE(a.created_at) BETWEEN ? AND ?';$params=[$cid,$from,$to];if($q!==''){$sql.=' AND (a.action LIKE ? OR a.entity_type LIKE ? OR u.name LIKE ?)';$like='%'.$q.'%';array_push($params,$like,$like,$like);} $sql.=' ORDER BY a.id DESC LIMIT 500';$st=db()->prepare($sql);$st->execute($params);$rows=$st->fetchAll();
    page_start('Audit Log'); ?><div class="page-title"><div><h1>Audit Log</h1><p>Track important changes made by company users.</p></div></div><div class="panel"><form class="filters" method="get"><div><label>From</label><input type="date" name="from" value="<?=e($from)?>"></div><div><label>To</label><input type="date" name="to" value="<?=e($to)?>"></div><div><label>Search</label><input name="q" value="<?=e($q)?>" placeholder="Action, entity, user"></div><button class="btn primary" style="align-self:end">Filter</button></form></div><div class="panel" style="margin-top:14px"><div class="table-wrap"><table><thead><tr><th>DATE</th><th>USER</th><th>ACTION</th><th>ENTITY</th><th>ID</th><th>DETAILS</th><th>IP</th></tr></thead><tbody><?php foreach($rows as $r):?><tr><td><?=e($r['created_at'])?></td><td><?=e($r['user_name']??'System')?></td><td><?=e($r['action'])?></td><td><?=e($r['entity_type']??'-')?></td><td><?=e((string)($r['entity_id']??'-'))?></td><td style="max-width:420px;white-space:normal"><?=e((string)($r['details']??''))?></td><td><?=e($r['ip_address']??'-')?></td></tr><?php endforeach;if(!$rows):?><tr><td colspan="7" class="subtle">No audit entries found.</td></tr><?php endif;?></tbody></table></div></div><?php page_end();exit;
}

if($route==='financial-year'){
    $u=require_login();require_permission('financial_year.view');$cid=(int)$u['company_id'];$pdo=db();
    if($_SERVER['REQUEST_METHOD']==='POST'){check_csrf();$fyStart=(int)($_POST['start_year']??date('Y'));$mode=$_POST['mode']??$u['financial_year_mode'];$start=$mode==='jan_dec'?sprintf('%04d-01-01',$fyStart):sprintf('%04d-07-01',$fyStart);$end=$mode==='jan_dec'?sprintf('%04d-12-31',$fyStart):sprintf('%04d-06-30',$fyStart+1); try{$pdo->prepare('INSERT INTO financial_year_closures(company_id,financial_year_mode,start_date,end_date,closed_by,notes) VALUES(?,?,?,?,?,?)')->execute([$cid,$mode,$start,$end,$u['id'],trim($_POST['notes']??'')]);audit('close','financial_year',(int)$pdo->lastInsertId(),['start'=>$start,'end'=>$end]);flash('success','Financial year closed and archived. Existing transaction data remains available for reporting.');}catch(Throwable $e){flash('error','Could not close financial year: '.$e->getMessage());} redirect('financial-year');}
    $rows=$pdo->prepare('SELECT f.*,u.name closed_by_name FROM financial_year_closures f LEFT JOIN users u ON u.id=f.closed_by WHERE f.company_id=? ORDER BY f.id DESC');$rows->execute([$cid]);$rows=$rows->fetchAll();
    page_start('Close Financial Year'); ?><div class="page-title"><div><h1>Close Financial Year</h1><p>Archive a financial year while keeping historical transactions available.</p></div></div><div class="panel"><form method="post" class="grid2"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><div class="form-group"><label>Financial Year Mode</label><select name="mode"><option value="july_june" <?=$u['financial_year_mode']==='july_june'?'selected':''?>>1 July – 30 June</option><option value="jan_dec" <?=$u['financial_year_mode']==='jan_dec'?'selected':''?>>1 January – 31 December</option></select></div><div class="form-group"><label>Start Year</label><input type="number" name="start_year" value="<?=e(date('Y'))?>" min="2000" max="2100" required></div><div class="form-group span2"><label>Notes</label><textarea name="notes" placeholder="Optional closing note"></textarea></div><div class="span2"><button class="btn danger" onclick="return confirm('Close and archive this financial year?')">Close Financial Year</button></div></form></div><div class="panel" style="margin-top:14px"><div class="panel-head"><h2>Closed Years</h2></div><div class="table-wrap"><table><thead><tr><th>START</th><th>END</th><th>MODE</th><th>CLOSED BY</th><th>DATE</th><th>NOTES</th></tr></thead><tbody><?php foreach($rows as $r):?><tr><td><?=e($r['start_date'])?></td><td><?=e($r['end_date'])?></td><td><?=e($r['financial_year_mode'])?></td><td><?=e($r['closed_by_name']??'-')?></td><td><?=e($r['closed_at'])?></td><td><?=e($r['notes']??'')?></td></tr><?php endforeach;if(!$rows):?><tr><td colspan="6" class="subtle">No financial years closed yet.</td></tr><?php endif;?></tbody></table></div></div><?php page_end();exit;
}

if($route==='export-items'){
    $u=require_login();$cid=(int)$u['company_id'];if(isset($_GET['template'])){ $fp=fopen('php://temp','w+'); fputcsv($fp,['Item Name','Type','Code','Barcode','Category','Unit','Sale Price','Wholesale Price','Minimum Wholesale Qty','Purchase Price','Opening Stock','Low Stock Limit']); rewind($fp); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="suto-item-template.csv"'); fpassthru($fp); exit; } $rows=db()->prepare('SELECT i.name item_name,i.item_type,i.code,i.barcode,c.name category,u.name unit,i.sale_price,i.wholesale_price,i.min_wholesale_qty,i.purchase_price,i.opening_stock,i.low_stock_limit,COALESCE((SELECT SUM(sm.quantity) FROM stock_movements sm WHERE sm.company_id=i.company_id AND sm.item_id=i.id
                     AND (sm.transaction_id IS NULL OR EXISTS (
                         SELECT 1 FROM transactions st
                         WHERE st.id=sm.transaction_id
                           AND st.company_id=sm.company_id
                           AND st.deleted_at IS NULL
                     ))),0) current_stock FROM items i LEFT JOIN categories c ON c.id=i.category_id LEFT JOIN units u ON u.id=i.unit_id WHERE i.company_id=? AND i.active=1 ORDER BY i.name');$rows->execute([$cid]);$rows=$rows->fetchAll();$fp=fopen('php://temp','w+');fputcsv($fp,['Item Name','Type','Code','Barcode','Category','Unit','Sale Price','Wholesale Price','Minimum Wholesale Qty','Purchase Price','Opening Stock','Low Stock Limit','Current Stock']);foreach($rows as $r)fputcsv($fp,$r);rewind($fp);header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="suto-items-'.date('Ymd-His').'.csv"');fpassthru($fp);exit;
}

if($route==='__xlsx_helpers_never_route__'){ exit; }
function sense_zip_u16(string $s,int $o): int { $a=unpack('v',substr($s,$o,2)); return (int)$a[1]; }
function sense_zip_u32(string $s,int $o): int { $a=unpack('V',substr($s,$o,4)); return (int)$a[1]; }
function sense_xlsx_zip_entry(string $path,string $wanted) {
    $fh=@fopen($path,'rb'); if(!$fh) return false;
    $size=filesize($path); $tailLen=min($size,65557); fseek($fh,$size-$tailLen); $tail=fread($fh,$tailLen); $pos=strrpos($tail,"\x50\x4b\x05\x06");
    if($pos===false){fclose($fh);return false;}
    $eocd=substr($tail,$pos,22);
    if(strlen($eocd)<22){fclose($fh);return false;}
    $cdSize=sense_zip_u32($eocd,12); $cdOffset=sense_zip_u32($eocd,16);
    fseek($fh,$cdOffset); $cd=fread($fh,$cdSize); $p=0; $found=null;
    while($p+46<=strlen($cd)){
        if(substr($cd,$p,4)!=="\x50\x4b\x01\x02") break;
        $nameLen=sense_zip_u16($cd,$p+28); $extraLen=sense_zip_u16($cd,$p+30); $commentLen=sense_zip_u16($cd,$p+32);
        $method=sense_zip_u16($cd,$p+10); $compSize=sense_zip_u32($cd,$p+20); $uncompSize=sense_zip_u32($cd,$p+24); $localOffset=sense_zip_u32($cd,$p+42);
        $name=substr($cd,$p+46,$nameLen);
        if($name===$wanted){$found=[$method,$compSize,$uncompSize,$localOffset];break;}
        $p+=46+$nameLen+$extraLen+$commentLen;
    }
    if(!$found){fclose($fh);return false;}
    [$method,$compSize,$uncompSize,$localOffset]=$found;
    fseek($fh,$localOffset); $lh=fread($fh,30);
    if(strlen($lh)<30||substr($lh,0,4)!=="\x50\x4b\x03\x04"){fclose($fh);return false;}
    $nameLen=sense_zip_u16($lh,26); $extraLen=sense_zip_u16($lh,28); fseek($fh,$localOffset+30+$nameLen+$extraLen); $data=$compSize?fread($fh,$compSize):'';
    fclose($fh);
    if($method===0) return $data;
    if($method===8){$out=@gzinflate($data); if($out===false)throw new RuntimeException('Unable to decompress XLSX data.'); return $out;}
    throw new RuntimeException('This XLSX uses an unsupported compression method.');
}
function sense_read_xlsx_rows(string $path): array {
    if(!class_exists('SimpleXMLElement') || !function_exists('gzinflate')) throw new RuntimeException('XLSX import needs PHP SimpleXML and zlib support.');
    $shared=[]; $ss=sense_xlsx_zip_entry($path,'xl/sharedStrings.xml');
    if($ss!==false){
        $xml=new SimpleXMLElement($ss); $mainNs='http://schemas.openxmlformats.org/spreadsheetml/2006/main'; $main=$xml->children($mainNs);
        foreach($main->si as $si){
            $parts=[]; foreach($si->children($mainNs)->t as $t)$parts[]=(string)$t;
            foreach($si->children($mainNs)->r as $run)foreach($run->children($mainNs)->t as $t)$parts[]=(string)$t;
            $shared[]=implode('',$parts);
        }
    }
    $workbook=sense_xlsx_zip_entry($path,'xl/workbook.xml'); $rels=sense_xlsx_zip_entry($path,'xl/_rels/workbook.xml.rels');
    if($workbook===false||$rels===false)throw new RuntimeException('Invalid XLSX workbook.');
    $wb=new SimpleXMLElement($workbook); $sheet=$wb->sheets->sheet[0]??null;
    if(!$sheet)throw new RuntimeException('XLSX workbook has no worksheets.');
    $rid=(string)$sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')->id;
    $relxml=new SimpleXMLElement($rels); $target='';
    foreach($relxml->Relationship as $rel){if((string)$rel['Id']===$rid){$target=(string)$rel['Target'];break;}}
    if($target==='')throw new RuntimeException('Could not resolve the first worksheet.');
    $target=ltrim(str_replace('..','',str_replace('\\','/',$target)),'/'); if(!str_starts_with($target,'xl/'))$target='xl/'.$target;
    $sheetXml=sense_xlsx_zip_entry($path,$target); if($sheetXml===false)$sheetXml=sense_xlsx_zip_entry($path,'xl/worksheets/sheet1.xml');
    if($sheetXml===false)throw new RuntimeException('Worksheet data is missing from XLSX.');
    $sx=new SimpleXMLElement($sheetXml); $rows=[];
    $colIndex=function(string $ref): int {if(!preg_match('/^([A-Z]+)/i',$ref,$m))return 0;$n=0;foreach(str_split(strtoupper($m[1])) as $ch)$n=$n*26+(ord($ch)-64);return $n-1;};
    foreach($sx->sheetData->row as $row){
        $vals=[];
        foreach($row->c as $cell){
            $idx=$colIndex((string)$cell['r']); $type=(string)$cell['t']; $value='';
            if($type==='s'){$si=(int)($cell->v??0);$value=$shared[$si]??'';}
            elseif($type==='inlineStr'){ $parts=[]; foreach($cell->is->xpath('.//t')?:[] as $t)$parts[]=(string)$t; $value=implode('',$parts); }
            else $value=(string)($cell->v??'');
            $vals[$idx]=$value;
        }
        if($vals){$max=max(array_keys($vals));$out=array_fill(0,$max+1,'');foreach($vals as $k=>$v)$out[$k]=$v;$rows[]=$out;}
    }
    return $rows;
}
function sense_item_import_field_defs(): array {
    return [
        'name'=>'Item Name','type'=>'Type','code'=>'Code','barcode'=>'Barcode','category'=>'Category','unit'=>'Unit',
        'sale'=>'Sale Price','wholesale'=>'Wholesale Price','min_wholesale_qty'=>'Minimum Wholesale Qty',
        'purchase'=>'Purchase Price','opening'=>'Opening Stock','low_stock'=>'Low Stock Limit'
    ];
}
function sense_item_import_norm(string $s): string {
    $s=strtolower(trim($s));
    $s=preg_replace('/[^a-z0-9]+/',' ',$s);
    return trim(preg_replace('/\s+/',' ',$s));
}
function sense_item_import_col_letter(int $n): string {
    $n++; $out='';
    while($n>0){$n--; $out=chr(65+($n%26)).$out; $n=intdiv($n,26);}
    return $out;
}
function sense_item_import_default_mapping(array $header): array {
    $defs=sense_item_import_field_defs(); $map=[];
    $aliases=[
      'name'=>['item name','item','name','product name','service name'],
      'type'=>['type','item type','product type'],
      'code'=>['code','item code','sku'],
      'barcode'=>['barcode','bar code','ean','upc'],
      'category'=>['category','categories','item category'],
      'unit'=>['unit','units'],
      'sale'=>['sale price','selling price','selling price per unit','price','sales price'],
      'wholesale'=>['wholesale price','wholesale'],
      'min_wholesale_qty'=>['minimum wholesale qty','minimum wholesale quantity','min wholesale qty','min wholesale quantity'],
      'purchase'=>['purchase price','buy price','cost price'],
      'opening'=>['opening stock','opening qty','opening quantity','initial stock'],
      'low_stock'=>['low stock limit','low stock','reorder level','minimum stock']
    ];
    $norm=array_map(fn($v)=>sense_item_import_norm((string)$v),$header);
    foreach($defs as $key=>$label){
        $map[$key]=-1;
        foreach($aliases[$key]??[sense_item_import_norm($label)] as $a){
            $a=sense_item_import_norm($a);
            $idx=array_search($a,$norm,true);
            if($idx!==false){$map[$key]=(int)$idx;break;}
        }
    }
    return $map;
}
function sense_item_import_review(PDO $pdo,int $cid,array $rowsData,?array $mapping=null): array {
    $rows=[]; $errors=[]; $seenCodes=[]; $seenBarcodes=[]; $line=1;
    $header=$rowsData[0]??[];
    $data=array_slice($rowsData,1);
    $mapping=$mapping??sense_item_import_default_mapping($header);
    $get=function(array $r,string $key)use($mapping){
        $idx=(int)($mapping[$key]??-1);
        return $idx>=0?trim((string)($r[$idx]??'')):'';
    };
    foreach($data as $r){
        $line++;
        $name=$get($r,'name');
        if($name==='')continue;
        $type=strtolower($get($r,'type'));
        if(!in_array($type,['product','service'],true))$type='product';
        $code=$get($r,'code'); $barcode=$get($r,'barcode'); $category=$get($r,'category'); $unit=$get($r,'unit');
        $sale=(float)($get($r,'sale')!==''?$get($r,'sale'):0);
        $wh=(float)($get($r,'wholesale')!==''?$get($r,'wholesale'):0);
        $minWh=(float)($get($r,'min_wholesale_qty')!==''?$get($r,'min_wholesale_qty'):0);
        $buy=(float)($get($r,'purchase')!==''?$get($r,'purchase'):0);
        $opening=$type==='product'?(float)($get($r,'opening')!==''?$get($r,'opening'):0):0;
        $low=$type==='product'?(float)($get($r,'low_stock')!==''?$get($r,'low_stock'):0):0;
        $issues=[];
        if($code!==''){
            $k=strtolower($code);
            if(isset($seenCodes[$k]))$issues[]='Duplicate code in file';
            $seenCodes[$k]=true;
            $st=$pdo->prepare('SELECT 1 FROM items WHERE company_id=? AND code=? AND active=1 LIMIT 1');
            $st->execute([$cid,$code]);
            if($st->fetchColumn())$issues[]='Code already exists';
        }
        if($barcode!==''){
            $k=strtolower($barcode);
            if(isset($seenBarcodes[$k]))$issues[]='Duplicate barcode in file';
            $seenBarcodes[$k]=true;
            $st=$pdo->prepare('SELECT 1 FROM items WHERE company_id=? AND barcode=? AND active=1 LIMIT 1');
            $st->execute([$cid,$barcode]);
            if($st->fetchColumn())$issues[]='Barcode already exists';
        }
        if($category!==''){
            $st=$pdo->prepare('SELECT type FROM categories WHERE company_id=? AND name=? LIMIT 1');
            $st->execute([$cid,$category]);
            if(($ct=$st->fetchColumn())!==false&&$ct!==$type)$issues[]='Category type mismatch';
        }
        $rows[]=['line'=>$line,'name'=>$name,'type'=>$type,'code'=>$code,'barcode'=>$barcode,'category'=>$category,'unit'=>$unit,'sale'=>$sale,'wholesale'=>$wh,'min_wholesale_qty'=>$minWh,'purchase'=>$buy,'opening'=>$opening,'low_stock'=>$low,'issues'=>$issues];
        if($issues)$errors[]='Line '.$line.': '.implode(', ',$issues);
    }
    return [$rows,$errors,$mapping,$header];
}
if($route==='import-items'){
    $u=require_login(); $cid=(int)$u['company_id']; $pdo=db();
    $renderReview=function(array $rowsData,array $mapping,array $reviewRows,array $errors,string $token) {
        $header=$rowsData[0]??[]; $defs=sense_item_import_field_defs();
        page_start('Review Item Import'); ?>
        <div class="page-title">
          <div><h1>Review Item Import</h1><p>Review the rows below. Nothing has been added yet.</p></div>
          <a class="btn" href="<?=e(url('import-items'))?>">Cancel</a>
        </div>

        <form method="post" class="panel" style="margin-bottom:12px">
          <input type="hidden" name="_csrf" value="<?=csrf_token()?>">
          <input type="hidden" name="import_action" value="remap">
          <input type="hidden" name="token" value="<?=e($token)?>">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
            <strong>Column Mapping</strong>
            <span class="subtle">Select which file column should fill each Sense field. Extra columns can be ignored.</span>
          </div>
          <div class="grid3" style="margin-top:12px">
            <?php foreach($defs as $key=>$label): ?>
              <div class="form-group">
                <label><?=e($label)?></label>
                <select name="map[<?=e($key)?>]">
                  <option value="-1">— Ignore / Empty —</option>
                  <?php foreach($header as $ci=>$h): ?>
                    <option value="<?=$ci?>" <?=((int)($mapping[$key]??-1)===(int)$ci)?'selected':''?>>
                      <?=e((string)$h)?> (Column <?=e(sense_item_import_col_letter((int)$ci))?>)
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            <?php endforeach; ?>
          </div>
          <div class="form-footer"><button class="btn primary" type="submit">Apply Column Mapping</button></div>
        </form>

        <div class="panel">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
            <strong><?=count($reviewRows)?> item(s) found</strong>
            <span class="subtle"><?=count($errors)?count($errors).' issue(s) found':'Ready to import'?></span>
          </div>
          <div class="table-wrap" style="margin-top:12px;max-height:62vh;overflow:auto">
            <table>
              <thead><tr><th>LINE</th><th>ITEM</th><th>TYPE</th><th>CODE</th><th>BARCODE</th><th>CATEGORY</th><th>UNIT</th><th>SALE PRICE</th><th>PURCHASE PRICE</th><th>OPENING STOCK</th><th>STATUS</th></tr></thead>
              <tbody>
                <?php foreach($reviewRows as $r): ?>
                  <tr>
                    <td><?=e((string)$r['line'])?></td>
                    <td><?=e($r['name'])?></td>
                    <td><?=e(ucfirst($r['type']))?></td>
                    <td><?=e($r['code'])?></td>
                    <td><?=e($r['barcode'])?></td>
                    <td><?=e($r['category'])?></td>
                    <td><?=e($r['unit'])?></td>
                    <td><?=money($r['sale'])?></td>
                    <td><?=money($r['purchase'])?></td>
                    <td><?=qty($r['opening'])?></td>
                    <td><?php if($r['issues']): ?><span style="color:#dc2626;font-weight:700"><?=e(implode('; ',$r['issues']))?></span><?php else: ?><span style="color:#059669;font-weight:700">Ready</span><?php endif; ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php if($errors): ?>
            <div class="panel" style="margin-top:12px;border-color:#fecaca;background:#fff7f7">
              <strong style="color:#b91c1c">Import cannot be confirmed until the issues are fixed.</strong>
              <div style="margin-top:8px;color:#7f1d1d"><?php foreach($errors as $er): ?><div><?=e($er)?></div><?php endforeach; ?></div>
            </div>
          <?php endif; ?>
          <div class="form-footer" style="margin-top:12px">
            <a class="btn" href="<?=e(url('import-items'))?>">Cancel</a>
            <?php if(!$errors): ?>
              <form method="post">
                <input type="hidden" name="_csrf" value="<?=csrf_token()?>">
                <input type="hidden" name="import_action" value="confirm">
                <input type="hidden" name="token" value="<?=e($token)?>">
                <button class="btn primary" type="submit">Confirm &amp; Add <?=count($reviewRows)?> Items</button>
              </form>
            <?php endif; ?>
          </div>
        </div>
        <?php page_end(); exit;
    };

    if($_SERVER['REQUEST_METHOD']==='POST'){
        check_csrf();
        $action=(string)($_POST['import_action']??'preview');

        if(in_array($action,['confirm','remap'],true)){
            $token=(string)($_POST['token']??'');
            $payload=$_SESSION['item_import_preview'][$token]??null;
            if(!is_array($payload)||!isset($payload['rows'])){
                flash('error','Import review expired. Please upload the file again.');
                redirect('import-items');
            }
            $rowsData=$payload['rows'];
            $mapping=$payload['mapping']??sense_item_import_default_mapping($rowsData[0]??[]);

            if($action==='remap'){
                $header=$rowsData[0]??[]; $cols=count($header);
                $defs=sense_item_import_field_defs();
                foreach($defs as $key=>$label){
                    $v=isset($_POST['map'][$key])?(int)$_POST['map'][$key]:-1;
                    $mapping[$key]=($v>=0&&$v<$cols)?$v:-1;
                }
                $_SESSION['item_import_preview'][$token]=['rows'=>$rowsData,'mapping'=>$mapping];
                [$reviewRows,$errors,$mapping,$header]=sense_item_import_review($pdo,$cid,$rowsData,$mapping);
                $renderReview($rowsData,$mapping,$reviewRows,$errors,$token);
            }

            unset($_SESSION['item_import_preview'][$token]);
            try{
                [$reviewRows,$errors,$mapping,$header]=sense_item_import_review($pdo,$cid,$rowsData,$mapping);
                if($errors)throw new RuntimeException('Please fix the highlighted rows before confirming the import.');
                $pdo->beginTransaction(); $count=0;
                foreach($reviewRows as $r){
                    $catId=null; $unitId=null;
                    if($r['category']!==''){
                        $st=$pdo->prepare('SELECT id,type FROM categories WHERE company_id=? AND name=? LIMIT 1');
                        $st->execute([$cid,$r['category']]); $cat=$st->fetch();
                        if($cat&&$cat['type']!==$r['type'])throw new RuntimeException('Category type mismatch on line '.$r['line']);
                        if($cat)$catId=(int)$cat['id']; else{$pdo->prepare('INSERT INTO categories(company_id,name,type) VALUES(?,?,?)')->execute([$cid,$r['category'],$r['type']]);$catId=(int)$pdo->lastInsertId();}
                    }
                    if($r['unit']!==''){
                        $st=$pdo->prepare('SELECT id FROM units WHERE company_id=? AND name=? LIMIT 1');
                        $st->execute([$cid,$r['unit']]); $un=$st->fetch();
                        if($un)$unitId=(int)$un['id']; else{$pdo->prepare('INSERT INTO units(company_id,name,symbol) VALUES(?,?,?)')->execute([$cid,$r['unit'],$r['unit']]);$unitId=(int)$pdo->lastInsertId();}
                    }
                    $pdo->prepare('INSERT INTO items(company_id,item_type,name,code,barcode,category_id,unit_id,sale_price,wholesale_price,min_wholesale_qty,purchase_price,opening_stock,low_stock_limit) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$cid,$r['type'],$r['name'],$r['code']?:null,$r['barcode']?:null,$catId,$unitId,$r['sale'],$r['wholesale'],$r['min_wholesale_qty'],$r['purchase'],$r['opening'],$r['low_stock']]);
                    $id=(int)$pdo->lastInsertId();
                    if($r['type']==='product'&&abs($r['opening'])>0.0001)$pdo->prepare('INSERT INTO stock_movements(company_id,item_id,movement_date,quantity,unit_price,movement_type,note) VALUES(?,?,?,?,?,?,?)')->execute([$cid,$id,date('Y-m-d'),$r['opening'],$r['purchase'],'opening_stock','Opening Stock']);
                    $count++; audit('import','item',$id,['name'=>$r['name'],'line'=>$r['line']]);
                }
                $pdo->commit(); flash('success',$count.' items imported successfully.');
            }catch(Throwable $e){
                if($pdo->inTransaction())$pdo->rollBack();
                flash('error','Import failed: '.$e->getMessage());
            }
            redirect('import-items');
        }

        $upload=$_FILES['csv']??[];
        if(empty($upload['tmp_name'])||($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK){flash('error','Choose a valid CSV or XLSX file.');redirect('import-items');}
        $ext=strtolower(pathinfo((string)($upload['name']??''),PATHINFO_EXTENSION));
        if(!in_array($ext,['csv','xlsx'],true)){flash('error','Only .CSV and .XLSX files are supported.');redirect('import-items');}
        try{
            $rowsData=[];
            if($ext==='xlsx')$rowsData=sense_read_xlsx_rows((string)$upload['tmp_name']);
            else{
                $fh=fopen($upload['tmp_name'],'r'); if(!$fh)throw new RuntimeException('Unable to read CSV file.');
                while(($row=fgetcsv($fh))!==false)$rowsData[]=$row;
                fclose($fh);
            }
            if(count($rowsData)<1)throw new RuntimeException('The file is empty.');
            [$reviewRows,$errors,$mapping,$header]=sense_item_import_review($pdo,$cid,$rowsData);
            $token=bin2hex(random_bytes(16));
            $_SESSION['item_import_preview'][$token]=['rows'=>$rowsData,'mapping'=>$mapping];
            $renderReview($rowsData,$mapping,$reviewRows,$errors,$token);
        }catch(Throwable $e){
            flash('error','Could not read the file: '.$e->getMessage());
            redirect('import-items');
        }
    }

    page_start('Import Items'); ?>
    <div class="page-title">
      <div><h1>Import Items</h1><p>Import products/services from CSV or XLSX.</p></div>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn" href="<?=e(url('export-items'))?>">Download current items CSV</a>
        <a class="btn" href="<?=e(url('export-items').'?template=1')?>">CSV Template</a>
      </div>
    </div>
    <div class="panel">
      <p class="subtle">Supported files: <strong>.CSV</strong> and <strong>.XLSX</strong>. Upload your file, then match its columns to Sense fields before importing.</p>
      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="_csrf" value="<?=csrf_token()?>">
        <input type="hidden" name="import_action" value="preview">
        <div class="form-group"><label>CSV / XLSX file</label><input type="file" name="csv" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required></div>
        <button class="btn primary">Upload &amp; Review</button>
      </form>
    </div>
    <?php page_end(); exit;
}
if($route==='export-parties'){
    $u=require_login(); $cid=(int)$u['company_id'];
    if(isset($_GET['template'])){
        $fp=fopen('php://temp','w+');
        fputcsv($fp,['Party Name','Phone','Email','Party Type','Address','Opening Balance','Credit Limit']);
        rewind($fp);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="suto-party-template.csv"');
        fpassthru($fp); exit;
    }
    $st=db()->prepare('SELECT p.name,p.phone,p.email,COALESCE((SELECT GROUP_CONCAT(pr.role ORDER BY pr.role SEPARATOR ", ") FROM party_roles pr WHERE pr.party_id=p.id),"customer") roles,p.address,p.opening_balance,p.credit_limit FROM parties p WHERE p.company_id=? AND p.deleted_at IS NULL ORDER BY p.name');
    $st->execute([$cid]); $rows=$st->fetchAll(PDO::FETCH_NUM);
    $fp=fopen('php://temp','w+');
    fputcsv($fp,['Party Name','Phone','Email','Party Type','Address','Opening Balance','Credit Limit']);
    foreach($rows as $row)fputcsv($fp,$row);
    rewind($fp);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="suto-parties-'.date('Ymd-His').'.csv"');
    fpassthru($fp); exit;
}

if($route==='import-parties'){
    $u=require_login(); $cid=(int)$u['company_id']; $pdo=db();

    $partyFields=[
        'name'=>'Party Name',
        'phone'=>'Phone',
        'email'=>'Email',
        'roles'=>'Party Type / Roles',
        'address'=>'Address',
        'opening'=>'Opening Balance',
        'credit'=>'Credit Limit'
    ];
    $partyDefaultMapping=function(array $header)use($partyFields):array{
        $aliases=[
            'name'=>['party name','name','party','contact name','customer name','supplier name','business name'],
            'phone'=>['phone','mobile','phone number','mobile number','contact number','telephone'],
            'email'=>['email','email address','e mail'],
            'roles'=>['party type','type','role','roles','party role','party roles','category'],
            'address'=>['address','location','billing address'],
            'opening'=>['opening balance','opening due','opening amount','balance','opening'],
            'credit'=>['credit limit','credit amount','limit']
        ];
        $norm=array_map(fn($v)=>sense_item_import_norm((string)$v),$header);
        $map=[];
        foreach($partyFields as $key=>$label){
            $map[$key]=-1;
            foreach($aliases[$key]??[sense_item_import_norm($label)] as $alias){
                $idx=array_search(sense_item_import_norm($alias),$norm,true);
                if($idx!==false){$map[$key]=(int)$idx;break;}
            }
        }
        return $map;
    };

    $reviewParties=function(array $rowsData,?array $mapping=null)use($cid,$pdo,$partyFields,$partyDefaultMapping):array{
        $header=$rowsData[0]??[];
        $mapping=$mapping??$partyDefaultMapping($header);
        $get=function(array $row,string $key)use($mapping):string{
            $idx=(int)($mapping[$key]??-1);
            return $idx>=0?trim((string)($row[$idx]??'')):'';
        };
        $allowedRoles=['customer','supplier','investor','lender','borrower','employee','other'];
        $rows=[];$errors=[];$line=1;
        foreach(array_slice($rowsData,1) as $raw){
            $line++;
            $name=$get($raw,'name');
            if($name==='')continue;
            $phone=preg_replace('/\D+/','',$get($raw,'phone'));
            $email=$get($raw,'email');
            $rolesRaw=strtolower($get($raw,'roles'));
            $roles=array_values(array_unique(array_intersect($allowedRoles,array_filter(array_map('trim',preg_split('/[,|]+/',$rolesRaw)?:[])))));
            if(!$roles)$roles=['customer'];
            $partyType=in_array('customer',$roles,true)&&in_array('supplier',$roles,true)?'both':(in_array('supplier',$roles,true)?'supplier':'customer');
            $address=$get($raw,'address');
            $openingRaw=$get($raw,'opening');
            $creditRaw=$get($raw,'credit');
            $issues=[];
            if(!preg_match('/^(013|014|015|016|017|018|019)\d{8}$/',$phone))$issues[]='Phone must be a valid 11-digit Bangladesh mobile number.';
            if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))$issues[]='Invalid email address.';
            if($openingRaw!==''&&!is_numeric(str_replace([',','৳',' '],'',$openingRaw)))$issues[]='Opening Balance must be numeric.';
            if($creditRaw!==''&&!is_numeric(str_replace([',','৳',' '],'',$creditRaw)))$issues[]='Credit Limit must be numeric.';
            $opening=(float)str_replace([',','৳',' '],'',$openingRaw);
            $credit=(float)str_replace([',','৳',' '],'',$creditRaw);
            if($credit<0)$issues[]='Credit Limit cannot be negative.';
            $rows[]=[
                'line'=>$line,'name'=>$name,'phone'=>$phone,'email'=>$email,'roles'=>$roles,
                'roles_text'=>implode(', ',array_map('ucfirst',$roles)),'party_type'=>$partyType,
                'address'=>$address,'opening'=>$opening,'credit'=>$credit,'issues'=>$issues
            ];
            if($issues)$errors[]='Line '.$line.': '.implode(' ',$issues);
        }
        if(!$rows)$errors[]='No party records were found. Make sure the first row contains column headings and data starts on the second row.';
        return [$rows,$errors,$mapping,$header];
    };

    $renderPartyReview=function(array $rowsData,array $mapping,array $reviewRows,array $errors,string $token)use($partyFields):void{
        $header=$rowsData[0]??[];
        page_start('Review Party Import'); ?>
        <div class="page-title">
          <div><h1>Review Party Import</h1><p>Check the party data and column mapping before importing. Nothing has been added yet.</p></div>
          <a class="btn" href="<?=e(url('import-parties'))?>">Cancel</a>
        </div>
        <form method="post" class="panel" style="margin-bottom:12px">
          <input type="hidden" name="_csrf" value="<?=csrf_token()?>">
          <input type="hidden" name="import_action" value="remap">
          <input type="hidden" name="token" value="<?=e($token)?>">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
            <strong>Column Mapping</strong>
            <span class="subtle">Choose the file column for each Sense field. Unneeded columns can be ignored.</span>
          </div>
          <div class="grid3" style="margin-top:12px">
            <?php foreach($partyFields as $key=>$label): ?>
              <div class="form-group">
                <label><?=e($label)?></label>
                <select name="map[<?=e($key)?>]">
                  <option value="-1">— Ignore / Empty —</option>
                  <?php foreach($header as $ci=>$h): ?>
                    <option value="<?=$ci?>" <?=((int)($mapping[$key]??-1)===(int)$ci)?'selected':''?>><?=e((string)$h)?> (Column <?=e(sense_item_import_col_letter((int)$ci))?>)</option>
                  <?php endforeach; ?>
                </select>
              </div>
            <?php endforeach; ?>
          </div>
          <div class="form-footer"><button class="btn primary" type="submit">Apply Column Mapping</button></div>
        </form>
        <div class="panel">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
            <strong><?=count($reviewRows)?> party record(s) found</strong>
            <span class="subtle"><?=count($errors)?count($errors).' issue(s) found':'Ready to import'?></span>
          </div>
          <div class="table-wrap" style="margin-top:12px;max-height:62vh;overflow:auto">
            <table>
              <thead><tr><th>LINE</th><th>PARTY NAME</th><th>PHONE</th><th>EMAIL</th><th>TYPE / ROLES</th><th>ADDRESS</th><th>OPENING BALANCE</th><th>CREDIT LIMIT</th><th>STATUS</th></tr></thead>
              <tbody>
                <?php foreach($reviewRows as $r): ?>
                  <tr>
                    <td><?=e((string)$r['line'])?></td><td><?=e($r['name'])?></td><td><?=e($r['phone'])?></td><td><?=e($r['email'])?></td>
                    <td><?=e($r['roles_text'])?></td><td><?=e($r['address'])?></td><td><?=money((float)$r['opening'])?></td><td><?=money((float)$r['credit'])?></td>
                    <td><?php if($r['issues']): ?><span style="color:#dc2626;font-weight:700"><?=e(implode('; ',$r['issues']))?></span><?php else: ?><span style="color:#059669;font-weight:700">Ready</span><?php endif; ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php if($errors): ?>
            <div class="panel" style="margin-top:12px;border-color:#fecaca;background:#fff7f7">
              <strong style="color:#b91c1c">Import cannot be confirmed until the issues are fixed.</strong>
              <div style="margin-top:8px;color:#7f1d1d"><?php foreach($errors as $er): ?><div><?=e($er)?></div><?php endforeach; ?></div>
            </div>
          <?php endif; ?>
          <div class="form-footer" style="margin-top:12px">
            <a class="btn" href="<?=e(url('import-parties'))?>">Cancel</a>
            <?php if(!$errors): ?>
              <form method="post">
                <input type="hidden" name="_csrf" value="<?=csrf_token()?>">
                <input type="hidden" name="import_action" value="confirm">
                <input type="hidden" name="token" value="<?=e($token)?>">
                <button class="btn primary" type="submit">Confirm &amp; Add <?=count($reviewRows)?> Parties</button>
              </form>
            <?php endif; ?>
          </div>
        </div>
        <?php page_end(); exit;
    };

    if($_SERVER['REQUEST_METHOD']==='POST'){
        check_csrf();
        $action=(string)($_POST['import_action']??'preview');

        if(in_array($action,['confirm','remap'],true)){
            $token=(string)($_POST['token']??'');
            $payload=$_SESSION['party_import_preview'][$token]??null;
            if(!is_array($payload)||!isset($payload['rows'])){
                flash('error','Import review expired. Please upload the file again.');
                redirect('import-parties');
            }
            $rowsData=$payload['rows'];
            $mapping=$payload['mapping']??$partyDefaultMapping($rowsData[0]??[]);
            if($action==='remap'){
                $cols=count($rowsData[0]??[]);
                foreach($partyFields as $key=>$label){
                    $v=isset($_POST['map'][$key])?(int)$_POST['map'][$key]:-1;
                    $mapping[$key]=($v>=0&&$v<$cols)?$v:-1;
                }
                $_SESSION['party_import_preview'][$token]=['rows'=>$rowsData,'mapping'=>$mapping];
                [$reviewRows,$errors,$mapping,$header]=$reviewParties($rowsData,$mapping);
                $renderPartyReview($rowsData,$mapping,$reviewRows,$errors,$token);
            }

            unset($_SESSION['party_import_preview'][$token]);
            try{
                [$reviewRows,$errors,$mapping,$header]=$reviewParties($rowsData,$mapping);
                if($errors)throw new RuntimeException('Please correct the highlighted party rows before confirming the import.');
                $pdo->beginTransaction(); $count=0;
                foreach($reviewRows as $r){
                    $pdo->prepare('INSERT INTO parties(company_id,name,phone,email,party_type,address,opening_balance,opening_balance_type,credit_limit) VALUES(?,?,?,?,?,?,?,?,?)')
                        ->execute([$cid,$r['name'],$r['phone'],$r['email']!==''?$r['email']:null,$r['party_type'],$r['address']!==''?$r['address']:null,(float)$r['opening'],'receivable',(float)$r['credit']]);
                    $pid=(int)$pdo->lastInsertId();
                    $pri=$pdo->prepare('INSERT INTO party_roles(party_id,role) VALUES(?,?)');
                    foreach($r['roles'] as $role)$pri->execute([$pid,$role]);
                    $count++;
                    audit('import','party',$pid,['name'=>$r['name'],'phone'=>$r['phone'],'roles'=>$r['roles'],'line'=>$r['line']]);
                }
                $pdo->commit();
                flash('success',$count.' parties imported successfully.');
            }catch(Throwable $e){
                if($pdo->inTransaction())$pdo->rollBack();
                flash('error','Import failed: '.$e->getMessage());
            }
            redirect('import-parties');
        }

        $upload=$_FILES['csv']??[];
        if(empty($upload['tmp_name'])||($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK){
            flash('error','Choose a valid CSV or XLSX file.');
            redirect('import-parties');
        }
        $ext=strtolower(pathinfo((string)($upload['name']??''),PATHINFO_EXTENSION));
        if(!in_array($ext,['csv','xlsx'],true)){
            flash('error','Only .CSV and .XLSX files are supported.');
            redirect('import-parties');
        }
        try{
            $rowsData=[];
            if($ext==='xlsx'){
                $rowsData=sense_read_xlsx_rows((string)$upload['tmp_name']);
            }else{
                $fh=fopen((string)$upload['tmp_name'],'r');
                if(!$fh)throw new RuntimeException('Unable to read CSV file.');
                while(($row=fgetcsv($fh))!==false)$rowsData[]=$row;
                fclose($fh);
                if(isset($rowsData[0][0]))$rowsData[0][0]=preg_replace('/^\xEF\xBB\xBF/','',(string)$rowsData[0][0]);
            }
            if(count($rowsData)<2)throw new RuntimeException('The file must contain a header row and at least one party row.');
            [$reviewRows,$errors,$mapping,$header]=$reviewParties($rowsData);
            $token=bin2hex(random_bytes(16));
            $_SESSION['party_import_preview'][$token]=['rows'=>$rowsData,'mapping'=>$mapping];
            $renderPartyReview($rowsData,$mapping,$reviewRows,$errors,$token);
        }catch(Throwable $e){
            flash('error','Could not read the file: '.$e->getMessage());
            redirect('import-parties');
        }
    }

    page_start('Import Parties'); ?>
    <div class="page-title">
      <div><h1>Import Parties</h1><p>Import customers, suppliers and other parties from CSV or XLSX.</p></div>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn" href="<?=e(url('export-parties'))?>">Download current parties CSV</a>
        <a class="btn" href="<?=e(url('export-parties').'?template=1')?>">CSV Template</a>
      </div>
    </div>
    <div class="panel">
      <p class="subtle">Supported files: <strong>.CSV</strong> and <strong>.XLSX</strong>. Upload your file, match the columns, review the rows and then confirm the import.</p>
      <p class="subtle">Recommended columns: Party Name, Phone, Email, Party Type, Address, Opening Balance, Credit Limit.</p>
      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="_csrf" value="<?=csrf_token()?>">
        <input type="hidden" name="import_action" value="preview">
        <div class="form-group"><label>CSV / XLSX file</label><input type="file" name="csv" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required></div>
        <button class="btn primary">Upload &amp; Review</button>
      </form>
    </div>
    <?php page_end(); exit;
}
if($route==='barcode'){
    $u=require_login();$cid=(int)$u['company_id'];$q=trim($_GET['q']??'');$rows=[];if($q!==''){$st=db()->prepare('SELECT id,name,code,barcode,sale_price FROM items WHERE company_id=? AND active=1 AND (name LIKE ? OR code LIKE ? OR barcode LIKE ?) ORDER BY name LIMIT 100');$like='%'.$q.'%';$st->execute([$cid,$like,$like,$like]);$rows=$st->fetchAll();}
    page_start('Generate Barcode'); ?><div class="page-title"><div><h1>Generate Barcode</h1><p>Find an item and generate a printable barcode label.</p></div></div><div class="panel"><form class="search-inline" method="get"><input name="q" value="<?=e($q)?>" placeholder="Search item name, code or barcode"><button class="btn primary">Search</button></form></div><div class="grid3" style="margin-top:14px"><?php foreach($rows as $r):?><div class="panel barcode-card"><h2><?=e($r['name'])?></h2><div class="barcode-lines"><?=e($r['barcode']?:($r['code']?:'NO-CODE'))?></div><p class="subtle"><?=e($r['barcode']?:($r['code']?:'Generate code in item settings'))?></p><button class="btn" onclick="window.print()">Print Label</button></div><?php endforeach;if($q!==''&&!$rows):?><div class="panel"><p class="subtle">No matching items.</p></div><?php endif;?></div><?php page_end();exit;
}

if($route==='bulk-update'){
    $u=require_login();$cid=(int)$u['company_id'];$pdo=db();
    if($_SERVER['REQUEST_METHOD']==='POST'){
        check_csrf();
        $id=(int)($_POST['id']??0);
        $name=trim((string)($_POST['name']??''));
        $sale=(float)($_POST['sale_price']??0);
        $purchase=(float)($_POST['purchase_price']??0);
        $low=(float)($_POST['low_stock_limit']??0);
        if(!$name){ flash('error','Item name is required.'); redirect('bulk-update'); }
        if($id){
            $chk=$pdo->prepare('SELECT name FROM items WHERE id=? AND company_id=?');
            $chk->execute([$id,$cid]);
            $before=$chk->fetch();
            if(!$before){ flash('error','Item not found.'); redirect('bulk-update'); }
            $pdo->prepare('UPDATE items SET name=?,sale_price=?,purchase_price=?,low_stock_limit=? WHERE id=? AND company_id=?')->execute([$name,$sale,$purchase,$low,$id,$cid]);
            audit('bulk_update','item',$id,['name_from'=>(string)$before['name'],'name_to'=>$name,'sale_price'=>$sale,'purchase_price'=>$purchase,'low_stock_limit'=>$low]);
            flash('success','Item updated.');
        }
        redirect('bulk-update');
    }
    $st=$pdo->prepare('SELECT id,name,item_type,sale_price,purchase_price,low_stock_limit FROM items WHERE company_id=? AND active=1 ORDER BY name');$st->execute([$cid]);$rows=$st->fetchAll();
    page_start('Bulk Update Item'); ?><div class="page-title"><div><h1>Bulk Update Item</h1><p>Quickly update item name, prices and stock alerts.</p></div></div><div class="panel table-wrap"><table><thead><tr><th>ITEM</th><th>TYPE</th><th>SALE PRICE</th><th>PURCHASE PRICE</th><th>LOW STOCK LIMIT</th><th></th></tr></thead><tbody><?php foreach($rows as $r):$fid='bulk-item-'.$r['id'];?><tr><td><form id="<?=$fid?>" method="post" class="inline-form"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="id" value="<?=$r['id']?>"></form><input form="<?=$fid?>" name="name" type="text" value="<?=e($r['name'])?>" required style="min-width:210px;width:100%;"></td><td><?=e($r['item_type'])?></td><td><input form="<?=$fid?>" name="sale_price" type="number" step="0.01" value="<?=e($r['sale_price'])?>"></td><td><input form="<?=$fid?>" name="purchase_price" type="number" step="0.01" value="<?=e($r['purchase_price'])?>"></td><td><input form="<?=$fid?>" name="low_stock_limit" type="number" step="0.01" value="<?=e($r['low_stock_limit'])?>"></td><td><button form="<?=$fid?>" type="submit" class="btn small-btn primary">Save</button></td></tr><?php endforeach;if(!$rows):?><tr><td colspan="6" class="subtle">No items.</td></tr><?php endif;?></tbody></table></div><?php page_end();exit;
}

if($route==='settings'){
$u=require_login();require_permission('settings.view');$cid=(int)$u['company_id'];$pdo=db();
$tab=$_GET['tab']??'company'; if(!in_array($tab,['company','features','numbering','tax','currency','branches','warehouses','seller','print'],true))$tab='company';
try{
    $pdo->exec("CREATE TABLE IF NOT EXISTS company_sellers (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        company_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NULL,
        name VARCHAR(150) NOT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY(id),
        UNIQUE KEY uq_company_seller_name(company_id,name),
        UNIQUE KEY uq_company_seller_user(company_id,user_id),
        KEY idx_company_sellers_active(company_id,is_active,name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}catch(Throwable $e){error_log('Settings seller table: '.$e->getMessage());}
if($_SERVER['REQUEST_METHOD']==='POST'){
    check_csrf(); $action=$_POST['action']??'';
    try{
        if($action==='company'){
            $name=trim($_POST['name']??'');$email=trim($_POST['email']??'');$phone=trim($_POST['phone']??'');$address=trim($_POST['address']??'');$biz=trim($_POST['business_type']??'');$currency=$_POST['currency_code']??'BDT';$fy=$_POST['financial_year_mode']??'july_june';
            if($name==='') throw new RuntimeException('Company name is required.');
            if(!in_array($fy,['july_june','jan_dec'],true))$fy='july_june';
            if(!preg_match('/^[A-Z]{3}$/',$currency))$currency='BDT';
            $pdo->prepare('UPDATE companies SET name=?,email=?,phone=?,address=?,business_type=?,currency_code=?,financial_year_mode=? WHERE id=?')->execute([$name,$email,$phone,$address,$biz,$currency,$fy,$cid]);
            flash('success','Company profile updated.');
        } elseif($action==='features'){
            $keys=['enable_branches','enable_warehouses','enable_multicurrency','enable_tax_vat','enable_product_weight','negative_stock','sale_discount_mode','purchase_discount_mode'];
            foreach($keys as $k){save_setting($cid,$k,(string)($_POST[$k]??''));}
            flash('success','System preferences updated.');
        } elseif($action==='numbering'){
            foreach(['sale_prefix','purchase_prefix','payment_in_prefix','payment_out_prefix','quotation_prefix','sale_order_prefix','delivery_challan_prefix','sale_return_prefix','purchase_return_prefix','expense_prefix'] as $k){$v=trim($_POST[$k]??'');if($v!==''&&!preg_match('/^[A-Za-z0-9_-]{1,12}$/',$v))throw new RuntimeException('Invalid prefix for '.$k.'.');save_setting($cid,$k,$v);}
            flash('success','Document numbering settings updated.');
        } elseif($action==='print'){
            $paper=$_POST['print_paper_size']??'A4';
            $companySize=$_POST['print_company_name_size']??'medium';
            $invoiceSize=$_POST['print_invoice_text_size']??'medium';
            if(!in_array($paper,['A4','A5'],true))$paper='A4';
            if(!in_array($companySize,['small','medium','large'],true))$companySize='medium';
            if(!in_array($invoiceSize,['small','medium','large'],true))$invoiceSize='medium';
            save_setting($cid,'print_paper_size',$paper);
            save_setting($cid,'print_company_name_size',$companySize);
            save_setting($cid,'print_invoice_text_size',$invoiceSize);
            flash('success','Print settings updated.');
        } elseif($action==='currency'){
            $code=strtoupper(trim($_POST['code']??''));$name=trim($_POST['name']??'');$symbol=trim($_POST['symbol']??'');$rate=(float)($_POST['exchange_rate']??1);if(!preg_match('/^[A-Z]{3}$/',$code)||$name==='')throw new RuntimeException('Valid currency code and name are required.');$pdo->prepare('INSERT INTO currencies(company_id,code,name,symbol,exchange_rate) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name),symbol=VALUES(symbol),exchange_rate=VALUES(exchange_rate),active=1')->execute([$cid,$code,$name,$symbol,$rate>0?$rate:1]);flash('success','Currency saved.');
        } elseif($action==='tax'){
            $name=trim($_POST['name']??'');$rate=(float)($_POST['rate']??0);$type=$_POST['tax_type']??'vat';if($name==='')throw new RuntimeException('Tax/VAT name is required.');if(!in_array($type,['tax','vat'],true))$type='vat';$pdo->prepare('INSERT INTO tax_rates(company_id,name,rate,tax_type) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE rate=VALUES(rate),tax_type=VALUES(tax_type),active=1')->execute([$cid,$name,$rate,$type]);flash('success','Tax/VAT rate saved.');
        } elseif($action==='branch'){
            $name=trim($_POST['name']??'');$code=trim($_POST['code']??'');if($name==='')throw new RuntimeException('Branch name is required.');$pdo->prepare('INSERT INTO branches(company_id,name,code,is_default) VALUES(?,?,?,0)')->execute([$cid,$name,$code]);flash('success','Branch added.');
        } elseif($action==='warehouse'){
            $name=trim($_POST['name']??'');$code=trim($_POST['code']??'');$branch=(int)($_POST['branch_id']??0);$address=trim($_POST['address']??'');if($name==='')throw new RuntimeException('Warehouse name is required.');$pdo->prepare('INSERT INTO warehouses(company_id,branch_id,name,code,address) VALUES(?,?,?,?,?)')->execute([$cid,$branch?:null,$name,$code,$address]);flash('success','Warehouse added.');
        } elseif($action==='seller_save'){
            $sellerId=(int)($_POST['seller_id']??0);
            $name=trim((string)($_POST['name']??''));
            $userId=(int)($_POST['user_id']??0);
            $userId=$userId>0?$userId:null;
            if($userId!==null){
                $linked=$pdo->prepare("SELECT id,name FROM users WHERE id=? AND company_id=? AND status='active' LIMIT 1");
                $linked->execute([$userId,$cid]);
                $linkedUser=$linked->fetch(PDO::FETCH_ASSOC);
                if(!$linkedUser)throw new RuntimeException('Select an active user from this company.');
                if($name==='')$name=trim((string)$linkedUser['name']);
            }
            if($name==='')throw new RuntimeException('Seller name is required.');
            if($sellerId>0){
                $check=$pdo->prepare('SELECT id FROM company_sellers WHERE id=? AND company_id=? LIMIT 1');
                $check->execute([$sellerId,$cid]);
                if(!$check->fetchColumn())throw new RuntimeException('Seller not found.');
                $pdo->prepare('UPDATE company_sellers SET name=?,user_id=? WHERE id=? AND company_id=?')->execute([$name,$userId,$sellerId,$cid]);
                flash('success','Seller updated.');
            }else{
                $pdo->prepare('INSERT INTO company_sellers(company_id,user_id,name,created_by) VALUES(?,?,?,?)')->execute([$cid,$userId,$name,(int)$u['id']]);
                flash('success','Seller added.');
            }
        } elseif($action==='seller_toggle'){
            $sellerId=(int)($_POST['seller_id']??0);
            $active=(int)($_POST['is_active']??0)===1?1:0;
            $st=$pdo->prepare('UPDATE company_sellers SET is_active=? WHERE id=? AND company_id=?');
            $st->execute([$active,$sellerId,$cid]);
            if($st->rowCount()<1){
                $check=$pdo->prepare('SELECT id FROM company_sellers WHERE id=? AND company_id=? LIMIT 1');
                $check->execute([$sellerId,$cid]);
                if(!$check->fetchColumn())throw new RuntimeException('Seller not found.');
            }
            flash('success',$active?'Seller activated.':'Seller deactivated.');
        }
    }catch(Throwable $e){flash('error',$e->getMessage());}
    redirect('settings?tab='.rawurlencode($tab));
}
$st=$pdo->prepare('SELECT * FROM companies WHERE id=?');$st->execute([$cid]);$c=$st->fetch();
$defaults=['sale_prefix'=>'SI','purchase_prefix'=>'PB','payment_in_prefix'=>'PI','payment_out_prefix'=>'PO','quotation_prefix'=>'QT','sale_order_prefix'=>'SO','delivery_challan_prefix'=>'DC','sale_return_prefix'=>'SR','purchase_return_prefix'=>'PR','expense_prefix'=>'EX','enable_branches'=>'0','enable_warehouses'=>'0','enable_multicurrency'=>'0','enable_tax_vat'=>'0','enable_product_weight'=>'1','negative_stock'=>'1','sale_discount_mode'=>'both','purchase_discount_mode'=>'both','print_paper_size'=>'A4','print_company_name_size'=>'medium','print_invoice_text_size'=>'medium'];
foreach($defaults as $k=>$v){$defaults[$k]=setting($k,$v,$cid);}
page_start('Settings'); ?>
<div class="settings-shell">
<div class="settings-tabs">
<a class="<?= $tab==='company'?'active':'' ?>" href="<?=e(url('settings?tab=company'))?>">Company</a><a class="<?= $tab==='features'?'active':'' ?>" href="<?=e(url('settings?tab=features'))?>">Features</a><a class="<?= $tab==='numbering'?'active':'' ?>" href="<?=e(url('settings?tab=numbering'))?>">Invoice Numbering</a><a class="<?= $tab==='tax'?'active':'' ?>" href="<?=e(url('settings?tab=tax'))?>">Tax / VAT</a><a class="<?= $tab==='currency'?'active':'' ?>" href="<?=e(url('settings?tab=currency'))?>">Currencies</a><a class="<?= $tab==='branches'?'active':'' ?>" href="<?=e(url('settings?tab=branches'))?>">Branches</a><a class="<?= $tab==='warehouses'?'active':'' ?>" href="<?=e(url('settings?tab=warehouses'))?>">Warehouses</a><a class="<?= $tab==='seller'?'active':'' ?>" href="<?=e(url('settings?tab=seller'))?>">Seller</a><a class="<?= $tab==='print'?'active':'' ?>" href="<?=e(url('settings?tab=print'))?>">Print</a><a href="<?=e(url('team'))?>">Users & Roles</a></div>
<?php if($tab==='company'): ?>
<form method="post" class="panel settings-card"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="company"><div class="settings-card-head"><div><h2>Company Profile</h2><p class="subtle">Default information used across invoices and reports.</p></div><button class="btn primary">Save Changes</button></div><div class="settings-form-grid"><div class="form-group"><label>Company Name*</label><input name="name" value="<?=e($c['name']??'')?>" required></div><div class="form-group"><label>Company Email</label><input type="email" name="email" value="<?=e($c['email']??'')?>"></div><div class="form-group"><label>Phone</label><input name="phone" value="<?=e($c['phone']??'')?>"></div><div class="form-group"><label>Business Type</label><input name="business_type" value="<?=e($c['business_type']??'')?>"></div><div class="form-group"><label>Default Currency</label><select name="currency_code"><option value="BDT" <?=($c['currency_code']==='BDT'?'selected':'')?>>BDT — ৳</option><option value="USD" <?=($c['currency_code']==='USD'?'selected':'')?>>USD — $</option><option value="EUR" <?=($c['currency_code']==='EUR'?'selected':'')?>>EUR — €</option><option value="GBP" <?=($c['currency_code']==='GBP'?'selected':'')?>>GBP — £</option></select></div><div class="form-group"><label>Financial Year</label><select name="financial_year_mode"><option value="july_june" <?=($c['financial_year_mode']==='july_june'?'selected':'')?>>1 July – 30 June</option><option value="jan_dec" <?=($c['financial_year_mode']==='jan_dec'?'selected':'')?>>1 January – 31 December</option></select></div><div class="form-group full"><label>Address</label><textarea name="address" rows="3"><?=e($c['address']??'')?></textarea></div></div></form>
<div class="grid3 settings-info"><div class="panel"><h3>Admin Account</h3><p><b><?=e($u['name'])?></b></p><p><?=e($u['email'])?></p><span class="status paid">Super Admin</span></div><div class="panel"><h3>Security</h3><p>CSRF protection enabled</p><p>Password hashing enabled</p><p>Company data isolation enabled</p></div><div class="panel"><h3>Team</h3><p>Manage invited users and their access.</p><a class="btn" href="<?=e(url('team'))?>">Manage Users & Roles</a></div></div>
<?php elseif($tab==='features'): ?>
<form method="post" class="panel settings-card"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="features"><div class="settings-card-head"><div><h2>Business Features</h2><p class="subtle">Optional modules can be enabled when your business needs them.</p></div><button class="btn primary">Save Preferences</button></div><div class="feature-grid"><?php foreach([['enable_branches','Multiple Branches','Enable branch-wise transactions and stock.'],['enable_warehouses','Multiple Warehouses','Enable warehouse-wise stock tracking.'],['enable_multicurrency','Multi Currency','Allow currencies other than the default company currency.'],['enable_tax_vat','Tax / VAT','Show optional tax and VAT controls on invoices.'],['enable_product_weight','Product Weight','Show or hide editable product weight fields and weight totals on Sale Invoices.'],['negative_stock','Negative Stock','Allow sales to continue when stock goes below zero.'] ] as $f):?><label class="feature-toggle"><input type="checkbox" name="<?=$f[0]?>" value="1" <?= $defaults[$f[0]]==='1'?'checked':'' ?>><span><b><?=e($f[1])?></b><small><?=e($f[2])?></small></span></label><?php endforeach;?><div class="form-group"><label>Sale Discount</label><select name="sale_discount_mode"><option value="both" <?=($defaults['sale_discount_mode']==='both'?'selected':'')?>>Item + Invoice level</option><option value="item" <?=($defaults['sale_discount_mode']==='item'?'selected':'')?>>Item level only</option><option value="invoice" <?=($defaults['sale_discount_mode']==='invoice'?'selected':'')?>>Invoice level only</option></select></div><div class="form-group"><label>Purchase Discount</label><select name="purchase_discount_mode"><option value="both" <?=($defaults['purchase_discount_mode']==='both'?'selected':'')?>>Item + Invoice level</option><option value="item" <?=($defaults['purchase_discount_mode']==='item'?'selected':'')?>>Item level only</option><option value="invoice" <?=($defaults['purchase_discount_mode']==='invoice'?'selected':'')?>>Invoice level only</option></select></div></div></form>
<?php elseif($tab==='numbering'): ?>
<form method="post" class="panel settings-card"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="numbering"><div class="settings-card-head"><div><h2>Document Numbering</h2><p class="subtle">Prefixes are used with a minimum two-digit sequence.</p></div><button class="btn primary">Save Numbering</button></div><div class="settings-form-grid numbering-grid"><?php foreach([['sale_prefix','Sales Invoice'],['purchase_prefix','Purchase Bill'],['payment_in_prefix','Payment In'],['payment_out_prefix','Payment Out'],['quotation_prefix','Quotation'],['sale_order_prefix','Sale Order'],['delivery_challan_prefix','Delivery Challan'],['sale_return_prefix','Sale Return / Credit Note'],['purchase_return_prefix','Purchase Return / Debit Note'],['expense_prefix','Expense']] as $f):?><div class="form-group"><label><?=e($f[1])?></label><div class="prefix-input"><input name="<?=$f[0]?>" value="<?=e($defaults[$f[0]])?>"><span>-01</span></div></div><?php endforeach;?></div></form>
<?php elseif($tab==='seller'):
    $sellerEditId=(int)($_GET['edit_seller']??0);
    $sellerEdit=null;
    if($sellerEditId>0){$st=$pdo->prepare('SELECT * FROM company_sellers WHERE id=? AND company_id=? LIMIT 1');$st->execute([$sellerEditId,$cid]);$sellerEdit=$st->fetch(PDO::FETCH_ASSOC)?:null;}
    $sellerUserOptions=$pdo->prepare("SELECT id,name,email,role FROM users WHERE company_id=? AND status='active' ORDER BY name,id");
    $sellerUserOptions->execute([$cid]);$sellerUserRows=$sellerUserOptions->fetchAll(PDO::FETCH_ASSOC);
    $sellerList=$pdo->prepare('SELECT s.*,u.name linked_user_name,u.email linked_user_email FROM company_sellers s LEFT JOIN users u ON u.id=s.user_id AND u.company_id=s.company_id WHERE s.company_id=? ORDER BY s.is_active DESC,s.name');
    $sellerList->execute([$cid]);$sellerRows=$sellerList->fetchAll(PDO::FETCH_ASSOC);
?>
<div class="grid2">
  <form method="post" class="panel settings-card">
    <input type="hidden" name="_csrf" value="<?=csrf_token()?>">
    <input type="hidden" name="action" value="seller_save">
    <input type="hidden" name="seller_id" value="<?= (int)($sellerEdit['id']??0) ?>">
    <div class="settings-card-head">
      <div><h2><?= $sellerEdit?'Edit Seller':'Add Seller' ?></h2><p class="subtle">Create a salesperson record for this company.</p></div>
    </div>
    <div class="form-group">
      <label>Seller Name*</label>
      <input id="sellerNameField" name="name" required maxlength="150" value="<?=e((string)($sellerEdit['name']??''))?>" placeholder="Enter seller name">
    </div>
    <div class="form-group">
      <label>Linked Login Account <span class="subtle">(Optional)</span></label>
      <select id="sellerUserField" name="user_id">
        <option value="0">No linked account</option>
        <?php foreach($sellerUserRows as $su): ?>
          <option value="<?=$su['id']?>" data-user-name="<?=e($su['name'])?>" <?=((int)($sellerEdit['user_id']??0)===(int)$su['id'])?'selected':''?>><?=e($su['name'])?> · <?=e($su['email'])?> (<?=e(ucwords(str_replace('_',' ',$su['role'])))?>)</option>
        <?php endforeach; ?>
      </select>
      <p class="subtle" style="margin-top:5px">Link this Seller to an active team account, or keep the Seller independent of login access.</p>
    </div>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
      <button class="btn primary"><?= $sellerEdit?'Update Seller':'Add Seller' ?></button>
      <?php if($sellerEdit): ?><a class="btn" href="<?=e(url('settings?tab=seller'))?>">Cancel</a><?php endif; ?>
    </div>
    <script>
    (function(){
      const select=document.getElementById('sellerUserField'),name=document.getElementById('sellerNameField');
      if(!select||!name)return;
      select.addEventListener('change',function(){
        const opt=this.selectedOptions&&this.selectedOptions[0];
        const linkedName=opt&&opt.dataset.userName||'';
        if(linkedName&&!name.value.trim())name.value=linkedName;
      });
    })();
    </script>
  </form>
  <div class="panel settings-card">
    <div class="settings-card-head"><div><h2>Seller List</h2><p class="subtle"><?=count($sellerRows)?> sellers configured</p></div></div>
    <div class="table-wrap">
      <table>
        <thead><tr><th>SELLER</th><th>LOGIN ACCOUNT</th><th>STATUS</th><th>ACTION</th></tr></thead>
        <tbody>
        <?php foreach($sellerRows as $sr): ?>
          <tr>
            <td><b><?=e($sr['name'])?></b></td>
            <td><?=e($sr['linked_user_name']??'—')?></td>
            <td><span class="status <?=((int)$sr['is_active']===1)?'paid':''?>" <?=((int)$sr['is_active']===1)?'':'style="background:#f1f5f9;color:#64748b"'?>><?=((int)$sr['is_active']===1)?'Active':'Inactive'?></span></td>
            <td>
              <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
                <a class="btn small-btn" href="<?=e(url('settings?tab=seller&edit_seller='.(int)$sr['id']))?>">Edit</a>
                <form method="post" style="margin:0">
                  <input type="hidden" name="_csrf" value="<?=csrf_token()?>">
                  <input type="hidden" name="action" value="seller_toggle">
                  <input type="hidden" name="seller_id" value="<?=(int)$sr['id']?>">
                  <input type="hidden" name="is_active" value="<?=((int)$sr['is_active']===1)?'0':'1'?>">
                  <button class="btn small-btn" type="submit"><?=((int)$sr['is_active']===1)?'Deactivate':'Activate'?></button>
                </form>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if(!$sellerRows): ?><tr><td colspan="4" class="subtle">No sellers added yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php elseif($tab==='print'): ?>
<form method="post" class="panel settings-card">
<input type="hidden" name="_csrf" value="<?=csrf_token()?>">
<input type="hidden" name="action" value="print">
<div class="settings-card-head"><div><h2>Print</h2><p class="subtle">Choose the paper size and text sizes used when printing invoices.</p></div><button class="btn primary">Save Print Settings</button></div>
<div class="settings-form-grid">
  <div class="form-group"><label>Default Paper Size</label><select name="print_paper_size"><option value="A4" <?=($defaults['print_paper_size']==='A4'?'selected':'')?>>A4</option><option value="A5" <?=($defaults['print_paper_size']==='A5'?'selected':'')?>>A5</option></select></div>
  <div class="form-group"><label>Company Name Text Size</label><select name="print_company_name_size"><option value="small" <?=($defaults['print_company_name_size']==='small'?'selected':'')?>>Small</option><option value="medium" <?=($defaults['print_company_name_size']==='medium'?'selected':'')?>>Medium</option><option value="large" <?=($defaults['print_company_name_size']==='large'?'selected':'')?>>Large</option></select></div>
  <div class="form-group"><label>Invoice Text Size</label><select name="print_invoice_text_size"><option value="small" <?=($defaults['print_invoice_text_size']==='small'?'selected':'')?>>Small</option><option value="medium" <?=($defaults['print_invoice_text_size']==='medium'?'selected':'')?>>Medium</option><option value="large" <?=($defaults['print_invoice_text_size']==='large'?'selected':'')?>>Large</option></select></div>
</div>
</form>
<?php elseif($tab==='currency'): $cur=$pdo->prepare('SELECT * FROM currencies WHERE company_id=? ORDER BY code');$cur->execute([$cid]);$currencyRows=$cur->fetchAll(); ?>
<div class="grid2"><form method="post" class="panel settings-card"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="currency"><h2>Add Currency</h2><div class="form-group"><label>Code*</label><input name="code" maxlength="3" required placeholder="USD"></div><div class="form-group"><label>Name*</label><input name="name" required placeholder="US Dollar"></div><div class="form-group"><label>Symbol</label><input name="symbol" placeholder="$"></div><div class="form-group"><label>Exchange Rate</label><input name="exchange_rate" type="number" step="0.000001" value="1"></div><button class="btn primary">Save Currency</button></form><div class="panel settings-card"><h2>Configured Currencies</h2><div class="settings-list"><?php foreach($currencyRows as $cr):?><div class="settings-list-row"><div><b><?=e($cr['code'])?> — <?=e($cr['name'])?></b><small><?=e($cr['symbol'])?> · Rate <?=e((string)$cr['exchange_rate'])?></small></div></div><?php endforeach;?></div></div></div>
<?php elseif($tab==='tax'): $tr=$pdo->prepare('SELECT * FROM tax_rates WHERE company_id=? ORDER BY name');$tr->execute([$cid]);$taxRows=$tr->fetchAll(); ?>
<div class="grid2"><form method="post" class="panel settings-card"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="tax"><h2>Add Tax / VAT</h2><div class="form-group"><label>Name*</label><input name="name" required placeholder="VAT 15%"></div><div class="form-group"><label>Rate %</label><input name="rate" type="number" min="0" step="0.01" value="15"></div><div class="form-group"><label>Type</label><select name="tax_type"><option value="vat">VAT</option><option value="tax">Tax</option></select></div><button class="btn primary">Save Rate</button></form><div class="panel settings-card"><h2>Configured Rates</h2><div class="settings-list"><?php foreach($taxRows as $tx):?><div class="settings-list-row"><div><b><?=e($tx['name'])?></b><small><?=e((string)$tx['rate'])?>% · <?=e(strtoupper($tx['tax_type']))?></small></div></div><?php endforeach;?></div></div></div>
<?php elseif($tab==='branches'): $br=$pdo->prepare('SELECT * FROM branches WHERE company_id=? ORDER BY name');$br->execute([$cid]);$branchRows=$br->fetchAll(); ?>
<div class="grid2"><form method="post" class="panel settings-card"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="branch"><h2>Add Branch</h2><div class="form-group"><label>Branch Name*</label><input name="name" required></div><div class="form-group"><label>Code</label><input name="code"></div><button class="btn primary">Add Branch</button></form><div class="panel settings-card"><h2>Branches</h2><div class="settings-list"><?php foreach($branchRows as $brx):?><div class="settings-list-row"><div><b><?=e($brx['name'])?></b><small><?=e($brx['code']??'')?> <?=e($brx['phone']??'')?></small></div></div><?php endforeach;if(!$branchRows):?><p class="subtle">No branches added.</p><?php endif;?></div></div></div>
<?php elseif($tab==='warehouses'): $wr=$pdo->prepare('SELECT w.*,b.name branch_name FROM warehouses w LEFT JOIN branches b ON b.id=w.branch_id WHERE w.company_id=? ORDER BY w.name');$wr->execute([$cid]);$warehouseRows=$wr->fetchAll();$branchOptions=$pdo->prepare('SELECT id,name FROM branches WHERE company_id=? AND active=1 ORDER BY name');$branchOptions->execute([$cid]);$bo=$branchOptions->fetchAll(); ?>
<div class="grid2"><form method="post" class="panel settings-card"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="warehouse"><h2>Add Warehouse</h2><div class="form-group"><label>Warehouse Name*</label><input name="name" required></div><div class="form-group"><label>Code</label><input name="code"></div><div class="form-group"><label>Branch</label><select name="branch_id"><option value="0">No branch / Main</option><?php foreach($bo as $b):?><option value="<?=$b['id']?>"><?=e($b['name'])?></option><?php endforeach;?></select></div><div class="form-group"><label>Address</label><textarea name="address" rows="3"></textarea></div><button class="btn primary">Add Warehouse</button></form><div class="panel settings-card"><h2>Warehouses</h2><div class="settings-list"><?php foreach($warehouseRows as $wx):?><div class="settings-list-row"><div><b><?=e($wx['name'])?></b><small><?=e($wx['branch_name']??'Main')?></small></div></div><?php endforeach;if(!$warehouseRows):?><p class="subtle">No warehouses added.</p><?php endif;?></div></div></div>
<?php endif; ?></div><?php page_end();exit;
}
http_response_code(404);page_start('Not Found');echo '<div class="panel"><h1>Page not found</h1></div>';page_end();