<?php
/* sense modular v1 route module extracted from the current public/index.php master. */
if($route==='parties'){
    page_start('Parties');
    $cid=(int)$u['company_id'];
    $customerLabels=[];
    try{
        $pdoSchema=db();
        $pdoSchema->exec('CREATE TABLE IF NOT EXISTS customer_labels (
          id INT UNSIGNED NOT NULL AUTO_INCREMENT,
          company_id INT UNSIGNED NOT NULL,
          name VARCHAR(100) NOT NULL,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          updated_at DATETIME NULL,
          PRIMARY KEY (id),
          UNIQUE KEY uq_customer_label_company_name (company_id,name),
          KEY idx_customer_label_company (company_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdoSchema->exec('CREATE TABLE IF NOT EXISTS party_customer_labels (
          party_id INT UNSIGNED NOT NULL,
          label_id INT UNSIGNED NOT NULL,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (party_id,label_id),
          KEY idx_pcl_label (label_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $partyCols=$pdoSchema->query('SHOW COLUMNS FROM parties')->fetchAll(PDO::FETCH_COLUMN,0);
        if(in_array('customer_label',$partyCols,true)){
          $pdoSchema->exec("INSERT IGNORE INTO customer_labels(company_id,name)
            SELECT company_id,TRIM(customer_label) FROM parties
            WHERE customer_label IS NOT NULL AND TRIM(customer_label)<>'' GROUP BY company_id,TRIM(customer_label)");
          $pdoSchema->exec("INSERT IGNORE INTO party_customer_labels(party_id,label_id)
            SELECT p.id,cl.id FROM parties p
            JOIN customer_labels cl ON cl.company_id=p.company_id AND cl.name=TRIM(p.customer_label)
            WHERE p.customer_label IS NOT NULL AND TRIM(p.customer_label)<>''");
        }
        $clst=$pdoSchema->prepare('SELECT id,name FROM customer_labels WHERE company_id=? ORDER BY name');
        $clst->execute([$cid]); $customerLabels=$clst->fetchAll(PDO::FETCH_ASSOC);
    }catch(Throwable $e){ error_log('customer labels schema: '.$e->getMessage()); }
    $roleLabels=[
        'customer'=>'Customer','supplier'=>'Supplier','investor'=>'Investor','lender'=>'Lender',
        'borrower'=>'Borrower','employee'=>'Employee','other'=>'Other'
    ];
    $validRoles=array_keys($roleLabels);
    $derivePartyType=function(array $roles){
        $hasCustomer=in_array('customer',$roles,true);
        $hasSupplier=in_array('supplier',$roles,true);
        return $hasCustomer&&$hasSupplier?'both':($hasSupplier?'supplier':'customer');
    };
    $roleText=function(array $roles)use($roleLabels){
        $out=[]; foreach($roles as $r){if(isset($roleLabels[$r]))$out[]=$roleLabels[$r];}
        return implode(', ',$out);
    };
    if($_SERVER['REQUEST_METHOD']==='POST'){
        check_csrf();
        $action=$_POST['party_action']??'create';
        if(in_array($action,['add_customer_label','rename_customer_label','delete_customer_label'],true)){
            $labelName=trim((string)($_POST['label_name']??''));
            $labelId=(int)($_POST['label_id']??0);
            try{
                if($action==='add_customer_label'){
                    if($labelName==='') throw new RuntimeException('Label name is required.');
                    if(mb_strlen($labelName)>100) throw new RuntimeException('Label name is too long.');
                    db()->prepare('INSERT INTO customer_labels(company_id,name) VALUES(?,?)')->execute([$cid,$labelName]);
                    flash('success','Customer label added.');
                }elseif($action==='rename_customer_label'){
                    if($labelId<=0||$labelName==='') throw new RuntimeException('Label name is required.');
                    if(mb_strlen($labelName)>100) throw new RuntimeException('Label name is too long.');
                    db()->prepare('UPDATE customer_labels SET name=?,updated_at=NOW() WHERE id=? AND company_id=?')->execute([$labelName,$labelId,$cid]);
                    flash('success','Customer label updated.');
                }else{
                    if($labelId<=0) throw new RuntimeException('Invalid customer label.');
                    db()->prepare('DELETE FROM party_customer_labels WHERE label_id=?')->execute([$labelId]);
                    db()->prepare('DELETE FROM customer_labels WHERE id=? AND company_id=?')->execute([$labelId,$cid]);
                    flash('success','Customer label deleted.');
                }
            }catch(Throwable $e){ flash('error',$e->getMessage()); }
            redirect('parties');
        }
        if($action==='add_note'){
            $partyId=(int)($_POST['id']??0); $note=trim((string)($_POST['note']??''));
            if($partyId<=0 || $note===''){ flash('error','Party and note are required.'); redirect('parties'); }
            $chk=db()->prepare('SELECT id FROM parties WHERE id=? AND company_id=? AND deleted_at IS NULL LIMIT 1'); $chk->execute([$partyId,$cid]);
            if(!$chk->fetchColumn()){ flash('error','Party not found.'); redirect('parties'); }

            $ns=db()->prepare('SELECT id FROM party_notes WHERE company_id=? AND party_id=? LIMIT 1');
            $ns->execute([$cid,$partyId]);
            $noteId=(int)($ns->fetchColumn()?:0);

            if($noteId>0){
                db()->prepare('UPDATE party_notes SET user_id=?,note=?,updated_at=NOW() WHERE id=? AND company_id=? AND party_id=?')
                  ->execute([$u['id'],$note,$noteId,$cid,$partyId]);
                audit('update','party_note',$partyId,['note'=>$note,'note_id'=>$noteId]);
                flash('success','Private note updated.');
            }else{
                // UNIQUE(company_id,party_id) + upsert guarantees one note per party,
                // including concurrent Add Note requests.
                db()->prepare('INSERT INTO party_notes(company_id,party_id,user_id,note) VALUES(?,?,?,?)
                  ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),note=VALUES(note),updated_at=NOW()')
                  ->execute([$cid,$partyId,$u['id'],$note]);
                audit('create','party_note',$partyId,['note'=>$note]);
                flash('success','Private note added.');
            }
            redirect('parties');
        }
        if($action==='delete'){
            $id=(int)($_POST['id']??0);
            try{
                if($id<=0) throw new RuntimeException('Invalid party.');
                $st=$pdo??db();
                $chk=$st->prepare('SELECT id FROM parties WHERE id=? AND company_id=? AND deleted_at IS NULL LIMIT 1');
                $chk->execute([$id,$cid]);
                if(!$chk->fetchColumn()) throw new RuntimeException('Party not found.');
                $st->prepare('UPDATE parties SET deleted_at=NOW() WHERE id=? AND company_id=? AND deleted_at IS NULL')->execute([$id,$cid]);
                try{audit('delete','party',$id);}catch(Throwable $auditError){error_log('party delete audit failed: '.$auditError->getMessage());}
                flash('success','Party moved to Recycle Bin.');
            }catch(Throwable $e){
                flash('error',$e->getMessage());
            }
            redirect('parties');
        }
        if($action==='review_customer'){
            $partyId=(int)($_POST['party_id']??0); $rating=(int)($_POST['rating']??0); $comment=trim((string)($_POST['comment']??''));
            if($partyId<=0 || $rating<1 || $rating>5 || $comment===''){ flash('error','Customer review details are incomplete.'); redirect('parties'); }
            $chk=db();
            $st=$chk->prepare('SELECT id,phone FROM parties WHERE id=? AND company_id=? AND deleted_at IS NULL LIMIT 1'); $st->execute([$partyId,$cid]); $partyForReview=$st->fetch();
            if(!$partyForReview){ flash('error','Customer not found.'); redirect('parties'); }
            $st=$chk->prepare('SELECT 1 FROM party_roles pr WHERE pr.party_id=? AND pr.role="customer" LIMIT 1'); $st->execute([$partyId]);
            if(!$st->fetchColumn()){ flash('error','Reviews can only be given to Customers.'); redirect('parties'); }
            $verified=verified_customer_transaction($chk,$cid,$partyId);
            if(!$verified){ flash('error','A verified transaction is required before giving a public review.'); redirect('parties'); }
            $phone=(string)preg_replace('/\D+/','',(string)($partyForReview['phone']??''));
            if($phone===''){ flash('error','Customer phone number is required for public reviews.'); redirect('parties'); }
            $st=$chk->prepare('SELECT id FROM company_reviews WHERE reviewer_company_id=? AND customer_phone=? AND status<>"deleted" LIMIT 1'); $st->execute([$cid,$phone]);
            if($st->fetchColumn()){ flash('error','Your company has already reviewed this customer.'); redirect('parties'); }
            $chk->prepare('INSERT INTO company_reviews(reviewer_company_id,subject_company_id,party_id,customer_phone,rating,comment,status,created_by,verified_transaction_type,verified_transaction_id) VALUES(?,NULL,?,?,?,? ,"published",?,?,?)')->execute([$cid,$partyId,$phone,$rating,$comment,$u['id'],$verified['type'],$verified['id']]);
            audit('create','company_review',$partyId,['customer_phone'=>$phone,'rating'=>$rating,'verified_transaction_type'=>$verified['type'],'verified_transaction_id'=>$verified['id']]);
            flash('success','Customer public review submitted.'); redirect('parties');
        }
        $name=trim($_POST['name']??'');
        $phone=preg_replace('/\D+/','',$_POST['phone']??'');
        $email=trim($_POST['email']??'');
        $roles=array_values(array_unique(array_intersect($validRoles,(array)($_POST['party_roles']??[]))));
        $customerLabelIds=array_values(array_unique(array_map('intval',(array)($_POST['customer_label_ids']??[]))));
        if(!in_array('customer',$roles,true)) $customerLabelIds=[];
        $address=trim($_POST['address']??'');
        $opening=(float)($_POST['opening_balance']??0);
        $openingType=$_POST['opening_balance_type']??'receivable';
        $limit=(float)($_POST['credit_limit']??0);
        if(!$name){flash('error','Party name is required.');redirect('parties');}
        if(!preg_match('/^(013|014|015|016|017|018|019)\d{8}$/',$phone)){flash('error','Phone must be 11 digits and start with 013–019.');redirect('parties');}
        if(!$roles){flash('error','Select at least one party role.');redirect('parties');}
        if(!in_array($openingType,['receivable','payable','capital','loan_given','loan_taken'],true))$openingType='receivable';
        $ptype=$derivePartyType($roles);
        $pdo=db();
        try{
            if($action==='update'){
                $id=(int)($_POST['id']??0);
                $check=$pdo->prepare('SELECT id FROM parties WHERE company_id=? AND phone=? AND id<>? LIMIT 1');$check->execute([$cid,$phone,$id]);
                if($check->fetchColumn()){flash('error','This phone number already belongs to another party.');redirect('parties');}
                $pdo->beginTransaction();
                $pdo->prepare('UPDATE parties SET name=?,phone=?,email=?,party_type=?,address=?,opening_balance=?,opening_balance_type=?,credit_limit=? WHERE id=? AND company_id=?')->execute([$name,$phone,$email,$ptype,$address,$opening,$openingType,$limit,$id,$cid]);
                $pdo->prepare('DELETE FROM party_roles WHERE party_id=?')->execute([$id]);
                $ins=$pdo->prepare('INSERT INTO party_roles(party_id,role) VALUES(?,?)'); foreach($roles as $r)$ins->execute([$id,$r]);
                $pdo->prepare('DELETE FROM party_customer_labels WHERE party_id=?')->execute([$id]);
                if($customerLabelIds){
                    $ph=implode(',',array_fill(0,count($customerLabelIds),'?'));
                    $chk=db()->prepare("SELECT id FROM customer_labels WHERE company_id=? AND id IN ($ph)");
                    $chk->execute(array_merge([$cid],$customerLabelIds));
                    $li=db()->prepare('INSERT IGNORE INTO party_customer_labels(party_id,label_id) VALUES(?,?)');
                    foreach(array_map('intval',$chk->fetchAll(PDO::FETCH_COLUMN)) as $lid)$li->execute([$id,$lid]);
                }
                $pdo->commit();
                audit('update','party',$id,['name'=>$name,'phone'=>$phone,'roles'=>$roles]);flash('success','Party updated successfully.');redirect('parties');
            }
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO parties(company_id,name,phone,email,party_type,address,opening_balance,opening_balance_type,credit_limit) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$cid,$name,$phone,$email,$ptype,$address,$opening,$openingType,$limit]);
            $id=(int)$pdo->lastInsertId();
            $ins=$pdo->prepare('INSERT INTO party_roles(party_id,role) VALUES(?,?)'); foreach($roles as $r)$ins->execute([$id,$r]);
            if($customerLabelIds){
                $ph=implode(',',array_fill(0,count($customerLabelIds),'?'));
                $chk=db()->prepare("SELECT id FROM customer_labels WHERE company_id=? AND id IN ($ph)");
                $chk->execute(array_merge([$cid],$customerLabelIds));
                $li=db()->prepare('INSERT IGNORE INTO party_customer_labels(party_id,label_id) VALUES(?,?)');
                foreach(array_map('intval',$chk->fetchAll(PDO::FETCH_COLUMN)) as $lid)$li->execute([$id,$lid]);
            }
            $pdo->commit();
            audit('create','party',$id,['name'=>$name,'phone'=>$phone,'roles'=>$roles]); flash('success','Party added successfully.');
        }catch(PDOException $e){if($pdo->inTransaction())$pdo->rollBack();flash('error',$e->getCode()==='23000'?'This phone number already belongs to another party.':'Could not save party.');}
        redirect('parties');
    }
    $q=trim($_GET['q']??'');
    $type=$_GET['type']??'all';
    $labelId=(int)($_GET['label_id']??0);
    $selectedId=0; // Party selection is handled client-side; /parties stays the canonical URL.
    $editRequested=(int)($_GET['edit']??0);
    if($editRequested>0)$selectedId=$editRequested;
    $txq=trim($_GET['txq']??'');
    /* v204: keep the core Parties query independent from optional Notes/Review tables.
       Older installations may have older SaaS schemas; a missing optional table/column
       must never blank the entire Parties page. Counts are hydrated separately below. */
    $clst=db()->prepare('SELECT id,name FROM customer_labels WHERE company_id=? ORDER BY name');$clst->execute([$cid]);$customerLabels=$clst->fetchAll(PDO::FETCH_ASSOC);
    $sql='SELECT p.*, COALESCE((SELECT GROUP_CONCAT(pr.role ORDER BY pr.role SEPARATOR ", ") FROM party_roles pr WHERE pr.party_id=p.id),"") role_list,
      (SELECT COALESCE(SUM(CASE WHEN t.txn_type="sale" THEN t.due WHEN t.txn_type="payment_in" THEN -t.total WHEN t.txn_type="purchase" THEN -t.due WHEN t.txn_type="payment_out" THEN t.total ELSE 0 END),0)
       FROM transactions t WHERE t.company_id=p.company_id AND t.party_id=p.id AND t.deleted_at IS NULL) AS calculated_balance
      FROM parties p WHERE p.company_id=? AND p.deleted_at IS NULL';
    $params=[$cid];
    if($q!==''){$sql.=' AND (p.name LIKE ? OR p.phone LIKE ? OR p.email LIKE ?)';$like='%'.$q.'%';array_push($params,$like,$like,$like);}
    if($type==='labels' && $labelId>0){
        $sql.=' AND EXISTS(SELECT 1 FROM party_customer_labels fcl WHERE fcl.party_id=p.id AND fcl.label_id=? AND EXISTS(SELECT 1 FROM customer_labels fcn WHERE fcn.id=fcl.label_id AND fcn.company_id=p.company_id))';
        $params[]=$labelId;
    }elseif(in_array($type,$validRoles,true)){$sql.=' AND EXISTS(SELECT 1 FROM party_roles fr WHERE fr.party_id=p.id AND fr.role=?)';$params[]=$type;}
    if($type==='both'){$sql.=' AND EXISTS(SELECT 1 FROM party_roles fc WHERE fc.party_id=p.id AND fc.role="customer") AND EXISTS(SELECT 1 FROM party_roles fs WHERE fs.party_id=p.id AND fs.role="supplier")';}
    $sql.=' ORDER BY p.name ASC';
    $st=db()->prepare($sql);$st->execute($params);$rows=$st->fetchAll();
    foreach($rows as &$r){
        $r['roles']=$r['role_list']!==''?array_map('trim',explode(',',$r['role_list'])):[];
        $r['customer_label_ids']=[];
        $r['customer_label_names']=[];
        $r['note_count']=0;
        $r['public_review_count']=0;
    }unset($r);

    /* Hydrate reusable customer labels. */
    if($rows){
        try{
            $ids=array_map(fn($x)=>(int)$x['id'],$rows);
            $ph=implode(',',array_fill(0,count($ids),'?'));
            $lst=db()->prepare("SELECT pcl.party_id,cl.id label_id,cl.name label_name FROM party_customer_labels pcl JOIN customer_labels cl ON cl.id=pcl.label_id WHERE pcl.party_id IN ($ph) AND cl.company_id=? ORDER BY cl.name");
            $lst->execute(array_merge($ids,[$cid]));
            $lm=[];
            while($lr=$lst->fetch(PDO::FETCH_ASSOC)){
                $pid=(int)$lr['party_id']; $lm[$pid]??=['ids'=>[],'names'=>[]];
                $lm[$pid]['ids'][]=(int)$lr['label_id']; $lm[$pid]['names'][]=(string)$lr['label_name'];
            }
            foreach($rows as &$rr){$x=$lm[(int)$rr['id']]??['ids'=>[],'names'=>[]];$rr['customer_label_ids']=$x['ids'];$rr['customer_label_names']=$x['names'];} unset($rr);
        }catch(Throwable $e){error_log('customer label hydration: '.$e->getMessage());}
    }

    /* Hydrate optional status counts independently. Any failure is contained. */
    if($rows){
        try{
            $nsql='SELECT party_id,COUNT(*) cnt FROM party_notes WHERE company_id=? AND party_id IN ('.implode(',',array_fill(0,count($rows),'?')).') GROUP BY party_id';
            $np=[$cid]; foreach($rows as $rr)$np[]=(int)$rr['id'];
            $nst=db()->prepare($nsql); $nst->execute($np);
            $noteMap=[]; while($nr=$nst->fetch())$noteMap[(int)$nr['party_id']]=(int)$nr['cnt'];
            foreach($rows as &$rr)$rr['note_count']=$noteMap[(int)$rr['id']]??0; unset($rr);
        }catch(Throwable $e){ error_log('v204 party note counts: '.$e->getMessage()); }

        try{
            $phoneMap=[]; $phones=[];
            foreach($rows as $rr){$ph=(string)preg_replace('/\D+/','',(string)($rr['phone']??'')); if($ph!=='')$phones[$ph]=true;}
            if($phones){
                $phList=array_keys($phones);
                $rSql='SELECT customer_phone,COUNT(*) cnt FROM company_reviews WHERE status="published" AND customer_phone IS NOT NULL AND customer_phone<>"" AND customer_phone IN ('.implode(',',array_fill(0,count($phList),'?')).') GROUP BY customer_phone';
                $rst=db()->prepare($rSql); $rst->execute($phList);
                while($rv=$rst->fetch()){$phoneMap[(string)$rv['customer_phone']]=(int)$rv['cnt'];}
                foreach($rows as &$rr){$ph=(string)preg_replace('/\D+/','',(string)($rr['phone']??'')); $rr['public_review_count']=$ph!==''?($phoneMap[$ph]??0):0;} unset($rr);
            }
        }catch(Throwable $e){ error_log('v204 party review counts: '.$e->getMessage()); }
    }
    $selected=null;
    foreach($rows as $r){if((int)$r['id']===$selectedId){$selected=$r;break;}}
    if(!$selected && $rows){$selected=$rows[0];$selectedId=(int)$selected['id'];}
    if($selectedId && !$selected){
        $pst=db()->prepare('SELECT p.*,COALESCE((SELECT GROUP_CONCAT(pr.role ORDER BY pr.role SEPARATOR ", ") FROM party_roles pr WHERE pr.party_id=p.id),"") role_list FROM parties p WHERE p.id=? AND p.company_id=? AND p.deleted_at IS NULL LIMIT 1');
        $pst->execute([$selectedId,$cid]); $selected=$pst->fetch() ?: null;
        if($selected){
            $selected['roles']=$selected['role_list']!==''?array_map('trim',explode(',',$selected['role_list'])):[];
            $selected['customer_label_ids']=[];$selected['customer_label_names']=[];
            try{$ls=db()->prepare('SELECT cl.id,cl.name FROM party_customer_labels pcl JOIN customer_labels cl ON cl.id=pcl.label_id WHERE pcl.party_id=? AND cl.company_id=? ORDER BY cl.name');$ls->execute([$selectedId,$cid]);while($lr=$ls->fetch(PDO::FETCH_ASSOC)){$selected['customer_label_ids'][]=(int)$lr['id'];$selected['customer_label_names'][]=(string)$lr['name'];}}catch(Throwable $e){}
        }
    }
    $transactions=[];
    if($selected){
        $txSql='SELECT t.id,t.txn_type,t.document_no,t.txn_date,t.total,t.paid,t.due,t.status FROM transactions t WHERE t.company_id=? AND t.party_id=? AND t.deleted_at IS NULL';
        $txParams=[$cid,$selectedId];
        if($txq!==''){$txSql.=' AND (t.document_no LIKE ? OR t.txn_type LIKE ? OR t.status LIKE ?)';$tl='%'.$txq.'%';array_push($txParams,$tl,$tl,$tl);}
        $txSql.=' ORDER BY t.txn_date DESC,t.id DESC LIMIT 200';
        $txs=db()->prepare($txSql);$txs->execute($txParams);$transactions=$txs->fetchAll();
    }
    $partyUrl=function($extra=[])use($type,$q,$labelId){$base=['type'=>$type];if($q!=='')$base['q']=$q;if($type==='labels'&&$labelId>0)$base['label_id']=$labelId;return url('parties?'.http_build_query(array_merge($base,$extra)));};
    $partyNotes=[]; $partyReviews=[]; $partyReviewLoadError=''; $selectedReviewPhone=''; $selectedVerifiedTransaction=null; $selectedHasPublicReview=false;
    if($selected){
        try{
            $ns=db()->prepare('SELECT pn.*,u.name user_name FROM party_notes pn LEFT JOIN users u ON u.id=pn.user_id WHERE pn.company_id=? AND pn.party_id=? ORDER BY pn.id DESC LIMIT 50');
            $ns->execute([$cid,$selectedId]); $partyNotes=$ns->fetchAll();
        }catch(Throwable $e){}
        if(in_array('customer',$selected['roles']??[],true)){
            try{
                $selectedReviewPhone=(string)preg_replace('/\D+/','',(string)($selected['phone']??''));
                if($selectedReviewPhone!==''){
                    $rs=db()->prepare('SELECT cr.*,c.name reviewer_name FROM company_reviews cr JOIN companies c ON c.id=cr.reviewer_company_id WHERE cr.customer_phone=? AND cr.status="published" ORDER BY cr.id DESC LIMIT 50');
                    $rs->execute([$selectedReviewPhone]); $partyReviews=$rs->fetchAll();
                    foreach($partyReviews as $rv){ if((int)$rv['reviewer_company_id']===$cid){$selectedHasPublicReview=true;break;} }
                }
                $selectedVerifiedTransaction=verified_customer_transaction(db(),$cid,$selectedId);
            }catch(Throwable $e){ $partyReviewLoadError='Public review data could not be loaded.'; }
        }
    }
    $selectedRoles=$selected['roles']??[];
    $balance=(float)($selected['opening_balance']??0)+(float)($selected['calculated_balance']??0);
    $roleNames=[];foreach($selectedRoles as $rr){$roleNames[]=$roleLabels[$rr]??ucfirst($rr);}
    $roleNamesText=implode(' · ',$roleNames);
    ?>
    <div class="parties-tabs-v110">
      <?php $tabs=[
        'all'=>'All Party','customer'=>'Customer','supplier'=>'Supplier','investor'=>'Investor','lender'=>'Lender','borrower'=>'Borrower','employee'=>'Employee','other'=>'Other','labels'=>'Labels'
      ]; foreach($tabs as $tv=>$tl): ?>
        <a class="parties-tab-v110 <?=$type===$tv?'active':''?>" href="<?=e($partyUrl(['type'=>$tv,'id'=>0,'label_id'=>($tv==='labels'?$labelId:0)]))?>"><?=e($tl)?></a>
      <?php endforeach; ?>
    </div>
    <?php if($type==='labels'): ?>
      <div class="party-label-browser-v204">
        <div class="party-label-browser-title">Customer Labels</div>
        <div class="party-label-browser-list">
          <?php if($customerLabels): foreach($customerLabels as $cl): ?>
            <a class="party-label-browser-chip <?=$labelId===(int)$cl['id']?'active':''?>" href="<?=e($partyUrl(['label_id'=>(int)$cl['id'],'id'=>0]))?>">
              <span><?=e($cl['name'])?></span>
              <?php
                $lc=0;
                try{$lsq=db()->prepare('SELECT COUNT(*) FROM party_customer_labels pcl JOIN parties pp ON pp.id=pcl.party_id AND pp.company_id=? AND pp.deleted_at IS NULL WHERE pcl.label_id=?');$lsq->execute([$cid,(int)$cl['id']]);$lc=(int)$lsq->fetchColumn();}catch(Throwable $e){}
              ?>
              <b><?=$lc?></b>
            </a>
          <?php endforeach; else: ?>
            <span class="subtle">No customer labels created yet.</span>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>
    <div class="parties-layout-v110">
      <aside class="parties-sidebar-v110">
        <div class="party-list-tools-v110 party-tools-v111-search">
          <form class="party-list-search-v110 party-search-always-v111" method="get" id="partyListSearchForm" onsubmit="return false;">
            <input type="hidden" name="type" value="<?=e($type)?>"><?php if($selectedId):?><input type="hidden" name="id" value="<?=$selectedId?>"><?php endif;?>
            <input class="input party-search-input-v111" name="q" value="<?=e($q)?>" placeholder="Search Party" autocomplete="off" oninput="sensePartySearchNow(this)" onkeydown="if(event.key==='Enter')event.preventDefault()">
          </form>
          <?php if(has_permission('parties.add')): ?><a class="btn party-add-v110" href="javascript:void(0)" onclick="resetPartyForm('<?=e(in_array($type,$validRoles,true)?$type:'')?>');openModal('partyModal')">⊕ Add Party <span>＋</span></a><?php endif; ?>
        </div>
        <script>
        window.sensePartySearchNow=function(input){
          const list=document.querySelector('.party-list-v110');
          if(!list)return;
          const q=String(input.value||'').toLowerCase().trim();
          list._senseAllRows=list._senseAllRows||[...list.querySelectorAll('.party-list-row-v110')];
          const all=list._senseAllRows;
          function render(ids){
            const allowed=ids?new Set(ids.map(String)):null;
            all.forEach(function(row){
              const hay=String(row.dataset.partySearch||row.textContent||'').toLowerCase();
              const show=!q || (allowed ? allowed.has(String(row.dataset.partyId||'')) : hay.indexOf(q)!==-1);
              row._senseShow=show;
            });
            while(list.firstChild)list.removeChild(list.firstChild);
            all.forEach(function(row){if(row._senseShow)list.appendChild(row);});
            window.senseApplyPartyAmountSortV1?.();
          }
          clearTimeout(window.__sensePartySearchTimer);
          render(null);
          if(!q)return;
          window.__sensePartySearchTimer=setTimeout(async function(){
            try{
              const u=new URL('<?=e(url('party-search-api'))?>',location.origin);
              u.searchParams.set('q',q);
              u.searchParams.set('role','<?=e($type==='all'?'all':($type==='labels'?'customer':$type))?>');
              const res=await fetch(u.toString(),{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
              const data=await res.json();
              if(!data?.ok||!Array.isArray(data.items))return;
              render(data.items.map(function(x){return x.id;}));
            }catch(_){}
          },80);
        };        </script>

        <script>
        window.partyLiveFilter=window.partyLiveFilter||function(input){
          clearTimeout(input._partyTimer);
          input._partyTimer=setTimeout(async function(){
            const list=document.querySelector('.party-list-v110');
            if(!list)return;
            const q=(input.value||'').toLowerCase().trim();
            const rows=[...list.querySelectorAll('.party-list-row-v110')];
            if(!q){rows.forEach(r=>r.style.display='');return;}
            rows.forEach(function(row){
              const txt=(row.dataset.partySearch||row.textContent||'').toLowerCase();
              row.style.display=txt.indexOf(q)!==-1?'':'none';
            });
            try{
              const u=new URL('<?=e(url('party-search-api'))?>',location.origin);
              u.searchParams.set('q',q);
              u.searchParams.set('role','<?=e($type==='all'?'all':($type==='labels'?'customer':$type))?>');
              const res=await fetch(u.toString(),{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
              const data=await res.json();
              if(!data?.ok||!Array.isArray(data.items))return;
              const ids=new Set(data.items.map(function(x){return String(x.id);}));
              [...list.querySelectorAll('.party-list-row-v110')].forEach(function(row){
                row.style.display=ids.has(String(row.dataset.partyId||''))?'':'none';
              });
            }catch(e){}
          },60);
        };
        document.addEventListener('DOMContentLoaded',function(){
          const input=document.getElementById('partyListSearchForm')?.querySelector('.party-search-input-v111');
          const list=document.querySelector('.party-list-v110');
          if(!input||!list)return;
          let timer=0,seq=0;
          function rows(){return Array.from(list.querySelectorAll('.party-list-row-v110'));}
          function localFilter(q,ids){
            const qq=(q||'').toLowerCase().trim();
            rows().forEach(function(row){
              const link=row.querySelector('.party-row-link-v111');
              const id=String(row.dataset.partyId||'');
              const text=(row.dataset.partySearch||link?.textContent||'').toLowerCase();
              const match=!qq || (ids ? ids.has(id) : text.indexOf(qq)!==-1);
              row.style.display=match?'':'none';
            });
          }
          async function search(){
            const q=input.value.trim();
            if(!q){localFilter('');return;}
            const my=++seq;
            localFilter(q,null);
            try{
              const u=new URL('<?=e(url('party-search-api'))?>',location.origin);
              u.searchParams.set('q',q);
              u.searchParams.set('role','<?=e($type==='all'?'all':($type==='labels'?'customer':$type))?>');
              const res=await fetch(u.toString(),{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
              const data=await res.json();
              if(my!==seq)return;
              const ids=new Set(Array.isArray(data?.items)?data.items.map(x=>String(x.id)):[]);
              localFilter(q,ids);
            }catch(_){}
          }
          input.addEventListener('input',function(){clearTimeout(timer);timer=setTimeout(search,80);});
          input.addEventListener('keydown',function(e){if(e.key==='Enter')e.preventDefault();});
        });
        </script>
        <style>
.party-list-head-sort-v1{grid-template-columns:minmax(0,1fr) 142px!important}
.party-amount-sort-head-v1{display:flex;align-items:center;justify-content:flex-end;gap:5px;min-width:0}
.party-amount-sort-v1{width:96px;min-width:0;height:27px;padding:2px 4px;border:1px solid #d8dee7;border-radius:5px;background:#fff;color:#475569;font:500 10px/1.2 Roboto,Arial,sans-serif}
</style>
<div class="party-list-head-v110 party-list-head-sort-v1"><span>PARTY</span><span class="party-amount-sort-head-v1"><span>AMOUNT</span><select id="partyAmountSortV1" class="party-amount-sort-v1" aria-label="Sort parties by amount"><option value="none">None</option><option value="asc">Small to Large</option><option value="desc">Large to Small</option></select></span></div>
        <div class="party-list-v110">
          <?php foreach($rows as $partySortIndex=>$r): $rb=(float)$r['opening_balance']+(float)$r['calculated_balance']; $href=$partyUrl(['id'=>(int)$r['id']]); ?>
            <div class="party-list-row-v110 <?=((int)$r['id']===$selectedId?'active':'')?>" data-party-id="<?=e((string)$r['id'])?>" data-party-search="<?=e(strtolower($r['name'].' '.$r['phone'].' '.$r['email']))?>" data-party-amount="<?=e(number_format(abs($rb),6,'.',''))?>" data-party-order="<?=$partySortIndex?>">
              <a class="party-row-link-v111" href="<?=e($href)?>">
                <span class="party-avatar-v110">@</span>
                <span class="party-main-v110"><span class="party-name-row-v203"><b><?=e($r['name'])?></b><span class="party-status-pills-v203"><?php if((int)($r['note_count']??0)>0): ?><span class="party-status-pill-v203 note"><?=((int)$r['note_count'])?> Note<?=((int)$r['note_count'])===1?'':'s'?></span><?php endif; ?><?php if(in_array('customer',$r['roles']??[],true)): ?><?php $rc=(int)($r['public_review_count']??0); if($rc>0): ?><span class="party-status-pill-v203 review">★ <?=$rc?> Review<?=($rc===1?'':'s')?></span><?php endif; ?><?php endif; ?></span></span><small><?=e($r['phone'])?></small><?php if(in_array('customer',$r['roles']??[],true) && !empty($r['customer_label_names'])): ?><span class="party-customer-labels-v203"><?php foreach($r['customer_label_names'] as $cln): ?><span class="party-customer-label-v203"><?=e($cln)?></span><?php endforeach; ?></span><?php endif; ?></span>
                <span class="party-amount-v110 <?=$rb<0?'negative':''?>"><?=money(abs($rb))?></span>
              </a>
              <button type="button" class="party-dots-v110" aria-label="Party actions" onclick="event.preventDefault();event.stopPropagation();const m=this.nextElementSibling;document.querySelectorAll('.party-row-menu-v110.show').forEach(x=>{if(x!==m)x.classList.remove('show')});m.classList.toggle('show')">⋮</button>
              <div class="party-row-menu-v110" onclick="event.stopPropagation();">
                <?php if(has_permission('parties.edit')): ?><button type="button" class="party-edit-link-v110" onclick='event.preventDefault();event.stopPropagation();editParty(<?=json_encode($r,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>);this.parentElement.classList.remove("show")'>View / Edit</button><?php endif; ?>
                <a href="<?=e(url('party-ledger?id='.(int)$r['id']))?>">Ledger</a>
                <?php if(has_permission('parties.delete')): ?><form method="post" onsubmit="return confirm('Move this party to Recycle Bin?')"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="party_action" value="delete"><input type="hidden" name="id" value="<?=$r['id']?>"><button type="submit">Delete</button></form><?php endif; ?>
              </div>
            </div>
          <?php endforeach; if(!$rows): ?><div class="party-empty-v110">No parties found.</div><?php endif; ?>
        </div>
      </aside>
      <script>
        window.senseApplyPartyAmountSortV1=function(){
          const list=document.querySelector('.party-list-v110');
          const select=document.getElementById('partyAmountSortV1');
          if(!list||!select)return;
          const mode=select.value||'none';
          const rows=Array.from(list.querySelectorAll('.party-list-row-v110'));
          rows.sort(function(a,b){
            const originalA=Number(a.dataset.partyOrder||0),originalB=Number(b.dataset.partyOrder||0);
            if(mode==='none')return originalA-originalB;
            const amountA=Number(a.dataset.partyAmount||0),amountB=Number(b.dataset.partyAmount||0);
            const diff=(amountA-amountB)*(mode==='desc'?-1:1);
            return diff||(originalA-originalB);
          });
          rows.forEach(function(row){list.appendChild(row);});
        };
        document.getElementById('partyAmountSortV1')?.addEventListener('change',window.senseApplyPartyAmountSortV1);
        document.addEventListener('DOMContentLoaded',window.senseApplyPartyAmountSortV1);
        </script>
      <section class="party-detail-v110">
        <?php if($selected): ?>
          <div class="party-detail-card-v110 party-detail-card-v202">
            <div class="party-detail-top-v110 party-detail-top-v202">
              <div>
                <div class="party-heading-v204">
                  <h2>@ <?=e($selected['name'])?></h2>
                  <?php $partyPhoneRaw=(string)($selected['phone']??''); $partyWaPhone=preg_replace('/\D+/','',$partyPhoneRaw); if($partyWaPhone!=='' && strpos($partyWaPhone,'88')!==0)$partyWaPhone='88'.$partyWaPhone; ?>
                  <div class="party-contact-actions-v204">
                    <?php if($partyPhoneRaw!==''): ?><a class="call" href="tel:<?=e($partyPhoneRaw)?>" title="Call">☎ Call</a><?php endif; ?>
                    <?php if($partyWaPhone!==''): ?><a class="whatsapp" href="https://wa.me/<?=e($partyWaPhone)?>" target="_blank" rel="noopener" title="WhatsApp">◔ WhatsApp</a><?php endif; ?>
                    <?php if(trim((string)($selected['email']??''))!==''): ?><a class="email" href="mailto:<?=e($selected['email'])?>" title="Email">✉ Email</a><?php endif; ?>
                  </div>
                </div>
                <div class="party-role-line-v110"><?=e($roleNamesText)?></div>
              </div>
              <div class="party-address-v110">Address: <?=e($selected['address']??'')?></div>
            </div>
            <div class="party-action-row-v202">
              <?php if(has_permission('parties.note')): ?><button type="button" class="btn small-btn party-compact-btn-v202" onclick="openModal('partyNoteModal')"><?=!empty($partyNotes)?'Edit Note':'+ Add Note'?></button><?php endif; ?>
              <?php if(in_array('customer',$selectedRoles,true) && has_permission('parties.review')): ?>
                <button type="button" class="btn small-btn party-compact-btn-v202" onclick="openModal('partyReviewModal')">★ Add Review</button>
              <?php endif; ?>
            </div>

            <?php if($partyNotes): ?>
            <div class="party-private-notes-v202">
              <div class="party-compact-head-v202">
                <div><b>PRIVATE NOTES</b><span>Only your company can see these.</span></div>
                <button type="button" class="party-link-btn-v202" onclick="openModal('partyNoteModal')"><?=!empty($partyNotes)?'Edit Note':'+ Note'?></button>
              </div>
              <div class="party-notes-list-v202">
                <?php foreach(array_slice($partyNotes,0,2) as $pn): ?>
                  <div class="party-note-row-v202"><div class="party-note-text-v202"><?=e($pn['note'])?></div><small><?=e($pn['user_name']??'User')?> · <?=e(date('d/m/Y h:i A',strtotime($pn['created_at'])))?></small></div>
                <?php endforeach; if(count($partyNotes)>2): ?><div class="party-more-v202">+ <?=count($partyNotes)-2?> more note<?=count($partyNotes)-2===1?'':'s'?></div><?php endif; ?>
              </div>
            </div>
            <?php endif; ?>

            <div class="party-detail-grid-v110 party-detail-grid-v202">
              <div><span>Phone:</span> <?=e($selected['phone'])?></div>
              <div><span>Email:</span> <?=e($selected['email']??'')?></div>
              <div><span>Credit Limit:</span> <?=money((float)$selected['credit_limit'])?></div>
              <div><span>Current Balance:</span> <strong class="<?=$balance<0?'balance-negative':'balance-positive'?>"><?=money(abs($balance))?></strong></div>
            </div>
          </div>

          <?php if(in_array('customer',$selectedRoles,true)): ?>
            <div class="party-reviews-compact-v202">
              <div class="party-compact-head-v202">
                <div><b>CUSTOMER PUBLIC REVIEWS</b><span><?=count($partyReviews)?> Review<?=count($partyReviews)===1?'':'s'?> · Public</span></div>
                <button type="button" class="party-link-btn-v202" onclick="openModal('partyReviewModal')">★ Review</button>
              </div>
              <div class="party-reviews-list-v202">
                <?php if($partyReviewLoadError): ?><div class="party-review-empty-v202" style="color:#b45309"><?=e($partyReviewLoadError)?></div>
                <?php elseif($partyReviews): foreach($partyReviews as $rv): ?>
                  <div class="party-review-row-v202">
                    <div class="party-review-top-v202"><strong><?=str_repeat('★',(int)$rv['rating']).str_repeat('☆',5-(int)$rv['rating'])?></strong><span><?=e($rv['reviewer_name'])?></span><small><?=e(date('d/m/Y',strtotime($rv['created_at'])))?></small></div>
                    <div class="party-review-comment-v202"><?=e($rv['comment'])?></div>
                    <small class="party-review-meta-v202">Verified <?=e(ucwords(str_replace('_',' ',(string)($rv['verified_transaction_type']??''))))?></small>
                  </div>
                <?php endforeach; else: ?><div class="party-review-empty-v202">No public reviews yet.</div><?php endif; ?>
              </div>
            </div>
          <?php endif; ?>
          <div class="party-transactions-v110">
            <div class="party-trans-head-v110"><h2>TRANSACTIONS</h2><form method="get"><input type="hidden" name="type" value="<?=e($type)?>"><input type="hidden" name="id" value="<?=$selectedId?>"><?php if($q!==''):?><input type="hidden" name="q" value="<?=e($q)?>"><?php endif;?><input class="input" name="txq" value="<?=e($txq)?>" placeholder="Search"></form></div>
            <div class="party-tx-wrap-v110"><table><thead><tr><th></th><th>TYPE</th><th>NUMBER</th><th>DATE</th><th>TOTAL</th><th>BALANCE / UNUSED</th><th>STATUS</th><th></th></tr></thead><tbody>
              <?php foreach($transactions as $tr): $isIn=in_array($tr['txn_type'],['payment_in','sale_return'],true); $bal=(float)$tr['due']; ?>
                <tr><td><span class="party-tx-dot-v110 <?=$isIn?'in':'out'?>"></span></td><td><?=e(ucwords(str_replace('_',' ',$tr['txn_type'])))?></td><td><?=e($tr['document_no'])?></td><td><?=e(!empty($tr['txn_date'])?date('d/m/Y',strtotime($tr['txn_date'])):'—')?></td><td class="<?=$isIn?'tx-in':'tx-out'?>"><?=money((float)$tr['total'])?></td><td><?=money(abs($bal))?></td><td><span class="status <?=$tr['status']==='paid'?'paid':'open'?>"><?=e(ucfirst($tr['status']))?></span></td><td class="party-tx-action-v110"><button type="button" class="dots" aria-label="Actions">⋮</button><div class="row-menu"><a href="<?=e(url('party-ledger?id='.$selectedId))?>">View Ledger</a></div></td></tr>
              <?php endforeach; if(!$transactions): ?><tr><td colspan="8" class="subtle">No transactions for this party yet.</td></tr><?php endif; ?>
            </tbody></table></div>
          </div>
        <?php else: ?>
          <div class="party-no-selection-v110"><h2>No Party Selected</h2><p>Add a party or select one from the list.</p><?php if(has_permission('parties.add')): ?><button class="btn primary" onclick="resetPartyForm();openModal('partyModal')">⊕ Add Party</button><?php endif; ?></div>
        <?php endif; ?>
      </section>
    </div>
    <div class="modal-backdrop" id="partyNoteModal" onclick="if(event.target===this)closeModal('partyNoteModal')"><div class="modal"><div class="modal-head"><h2><?=!empty($partyNotes)?'Edit Private Note':'Add Private Note'?></h2><button class="close" type="button" onclick="closeModal('partyNoteModal')">×</button></div><form method="post"><div class="form-body"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="party_action" value="add_note"><input type="hidden" name="id" value="<?=$selectedId?>"><div class="form-group"><label>Private Note*</label><textarea name="note" rows="6" required placeholder="Write a private note about this party..."><?=e((string)($partyNotes[0]['note']??''))?></textarea></div><div class="subtle">Only one private note can exist for each party. You can edit it anytime.</div></div><div class="form-footer"><button type="button" class="btn" onclick="closeModal('partyNoteModal')">Cancel</button><button class="btn primary"><?=!empty($partyNotes)?'Update Note':'Save Note'?></button></div></form></div></div>
    <div class="modal-backdrop" id="partyReviewModal" onclick="if(event.target===this)closeModal('partyReviewModal')"><div class="modal"><div class="modal-head"><h2>Add Customer Public Review</h2><button class="close" type="button" onclick="closeModal('partyReviewModal')">×</button></div><?php if(!$selectedVerifiedTransaction): ?><div class="form-body"><div class="subtle" style="font-size:14px;line-height:1.55"><b>A verified transaction is required before you can publish a review for this Customer.</b><br><br>Eligible transactions:<br>• Sale Invoice<br>• Confirmed Sale Order / Delivery Challan<br>• Cancelled Delivery Challan<br>• Purchase Bill<br>• Payment In / Payment Out</div><?php if($partyReviewLoadError): ?><div class="subtle" style="margin-top:8px;color:#b45309"><?=e($partyReviewLoadError)?></div><?php endif; ?></div><div class="form-footer"><button type="button" class="btn" onclick="closeModal('partyReviewModal')">Close</button></div><?php else: ?><form method="post"><div class="form-body"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="party_action" value="review_customer"><input type="hidden" name="party_id" value="<?=$selectedId?>"><div class="form-group"><label>Customer</label><input value="<?=e($selected['name']??'')?> · <?=e($selected['phone']??'')?>" disabled></div><div class="form-group"><label>Verified Transaction</label><input value="<?=e(ucwords(str_replace('_',' ',(string)$selectedVerifiedTransaction['type'])))?> · <?=e($selectedVerifiedTransaction['document_no']??'')?>" disabled></div><div class="form-group"><label>Rating*</label><select name="rating" required><option value="5">★★★★★</option><option value="4">★★★★☆</option><option value="3">★★★☆☆</option><option value="2">★★☆☆☆</option><option value="1">★☆☆☆☆</option></select></div><div class="form-group"><label>Review*</label><textarea name="comment" rows="5" required placeholder="Write your review..."></textarea></div><div class="subtle">This review is public to other sense companies that use the same customer phone number. Customer approval or company linking is not required.</div><?php if($selectedHasPublicReview): ?><div class="subtle" style="margin-top:8px;color:#b45309">Your company has already reviewed this customer. You cannot submit another review.</div><?php endif; ?></div><div class="form-footer"><button type="button" class="btn" onclick="closeModal('partyReviewModal')">Cancel</button><button class="btn primary" <?= $selectedHasPublicReview?'disabled':'' ?>>Submit Review</button></div></form><?php endif; ?></div></div>
    <div class="modal-backdrop" id="partyModal" onclick="if(event.target===this)closeModal('partyModal')"><div class="modal"><div class="modal-head"><h2 id="partyModalTitle">Add Party</h2><button class="close" type="button" onclick="closeModal('partyModal')">×</button></div><form method="post"><div class="form-body"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="party_action" id="party_action" value="create"><input type="hidden" name="party_tab" value="<?=e($type)?>"><input type="hidden" name="party_label_id" value="<?=e((string)$labelId)?>"><input type="hidden" name="id" id="party_id"><div class="grid2"><div class="form-group"><label>Party Name*</label><input name="name" id="party_name" required></div><div class="form-group"><label>Phone Number*</label><input name="phone" id="party_phone" required maxlength="11" inputmode="numeric" pattern="(013|014|015|016|017|018|019)[0-9]{8}" placeholder="01712345678"></div><div class="form-group"><label>Email ID</label><input type="email" name="email" id="party_email"></div><div class="form-group span2"><label>Party Role(s)*</label><div class="party-role-grid"><?php foreach($roleLabels as $rv=>$rl):?><label class="check-role"><input type="checkbox" name="party_roles[]" value="<?=e($rv)?>" id="party_role_<?=$rv?>"><span><?=e($rl)?></span></label><?php endforeach;?></div><div class="subtle">A party can have multiple roles.</div></div><div class="form-group span2" id="customerLabelGroup"><label>Customer Labels</label><div class="customer-label-picker"><div id="customerLabelChoices" class="customer-label-choices"><?php foreach($customerLabels as $cl): ?><label class="customer-label-choice"><input type="checkbox" name="customer_label_ids[]" value="<?=e((string)$cl['id'])?>" data-label-name="<?=e($cl['name'])?>"><span><?=e($cl['name'])?></span></label><?php endforeach; ?></div><?php if(has_permission('parties.labels')): ?><button type="button" class="btn small-btn" onclick="openModal('customerLabelManager')">Manage Labels</button><?php endif; ?></div><div class="subtle">Select one or multiple labels for this customer.</div></div><div class="form-group span2"><label>Billing / Contact Address</label><textarea name="address" id="party_address"></textarea></div><div class="form-group"><label>Opening Balance</label><input type="number" step="0.01" name="opening_balance" id="party_opening" value="0"></div><div class="form-group"><label>Opening Balance Type</label><select name="opening_balance_type" id="party_opening_type"><option value="receivable">Receivable</option><option value="payable">Payable</option><option value="capital">Investment / Capital</option><option value="loan_given">Loan Given</option><option value="loan_taken">Loan Taken</option></select></div><div class="form-group"><label>Credit Limit</label><input type="number" step="0.01" name="credit_limit" id="party_limit" value="0"></div></div></div><div class="form-footer"><button type="button" class="btn" onclick="closeModal('partyModal')">Cancel</button><button class="btn" type="submit" name="save_new" onclick="document.getElementById('party_action').value='create'">Save & New</button><button class="btn primary" type="submit">Save</button></div></form></div></div>
    <div class="modal-backdrop" id="customerLabelManager" onclick="if(event.target===this)closeModal('customerLabelManager')"><div class="modal"><div class="modal-head"><h2>Manage Customer Labels</h2><button class="close" type="button" onclick="closeModal('customerLabelManager')">×</button></div><div class="form-body"><form method="post" class="customer-label-add-form"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="party_action" value="add_customer_label"><div class="form-group"><label>New Label</label><input name="label_name" maxlength="100" placeholder="e.g. VIP Customer"></div><button class="btn primary" type="submit">Add Label</button></form><div class="customer-label-manager-list" style="margin-top:14px"><?php if($customerLabels): foreach($customerLabels as $cl): ?><div class="customer-label-manager-row"><form method="post"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="party_action" value="rename_customer_label"><input type="hidden" name="label_id" value="<?=e((string)$cl['id'])?>"><input name="label_name" value="<?=e($cl['name'])?>" maxlength="100"><button class="btn small-btn" type="submit">Edit</button></form><form method="post" onsubmit="return confirm('Delete this customer label? Existing customer assignments will be removed.');"><input type="hidden" name="_csrf" value="<?=csrf_token()?>"><input type="hidden" name="party_action" value="delete_customer_label"><input type="hidden" name="label_id" value="<?=e((string)$cl['id'])?>"><button class="btn small-btn" type="submit">Delete</button></form></div><?php endforeach; else: ?><div class="subtle">No customer labels created yet.</div><?php endif; ?></div></div></div></div>
    <script>
    (function(){
      const api='<?=e(url('party-detail-api'))?>';
      const root=document.querySelector('.parties-layout-v110');
      const detail=root?.querySelector('.party-detail-v110');
      if(!root||!detail)return;

      const roleNames={customer:'Customer',supplier:'Supplier',investor:'Investor',lender:'Lender',borrower:'Borrower',employee:'Employee',other:'Other'};
      const esc=v=>String(v??'').replace(/[&<>"']/g,m=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[m]||m));
      const moneyN=v=>'৳'+Number(v||0).toLocaleString('en-BD',{minimumFractionDigits:2,maximumFractionDigits:2});
      const dateN=v=>{if(!v)return '—';const d=new Date(String(v).replace(' ','T'));return Number.isNaN(d.getTime())?String(v).slice(0,10):String(d.getDate()).padStart(2,'0')+'/'+String(d.getMonth()+1).padStart(2,'0')+'/'+d.getFullYear();};

      function updateRowState(id){
        document.querySelectorAll('.party-list-row-v110').forEach(r=>r.classList.toggle('active',String(r.dataset.partyId)===String(id)));
      }
      function updateNoteModal(id){
        document.querySelectorAll('#partyNoteModal input[name="id"]').forEach(x=>x.value=String(id||''));
      }
      function updateNoteModalState(hasNote){
        const modal=document.getElementById('partyNoteModal');
        if(!modal)return;
        const title=modal.querySelector('.modal-head h2');
        const submit=modal.querySelector('.form-footer .btn.primary');
        if(title)title.textContent=hasNote?'Edit Private Note':'Add Private Note';
        if(submit)submit.textContent=hasNote?'Update Note':'Save Note';
      }
      function updateReviewModal(d){
        const modal=document.getElementById('partyReviewModal');
        if(!modal)return;
        const p=d.party||{}, customer=(p.roles||[]).includes('customer'), verified=d.verified_transaction, csrf=modal.querySelector('input[name="_csrf"]')?.value||document.querySelector('#partyModal input[name="_csrf"]')?.value||'';
        const inner=modal.querySelector('.modal');
        if(!inner)return;
        let html='<div class="modal-head"><h2>Add Customer Public Review</h2><button class="close" type="button" onclick="closeModal(\'partyReviewModal\')">×</button></div>';
        if(!customer){
          html+='<div class="form-body"><div class="subtle">Public reviews are available for Customers only.</div></div><div class="form-footer"><button type="button" class="btn" onclick="closeModal(\'partyReviewModal\')">Close</button></div>';
        }else if(!verified){
          html+='<div class="form-body"><div class="subtle" style="font-size:14px;line-height:1.55"><b>A verified transaction is required before you can publish a review for this Customer.</b><br><br>Eligible transactions:<br>• Sale Invoice<br>• Confirmed Sale Order / Delivery Challan<br>• Cancelled Delivery Challan<br>• Purchase Bill<br>• Payment In / Payment Out</div></div><div class="form-footer"><button type="button" class="btn" onclick="closeModal(\'partyReviewModal\')">Close</button></div>';
        }else{
          const already=!!d.has_public_review;
          html+='<form method="post"><div class="form-body"><input type="hidden" name="_csrf" value="'+esc(csrf)+'"><input type="hidden" name="party_action" value="review_customer"><input type="hidden" name="party_id" value="'+esc(p.id)+'"><div class="form-group"><label>Customer</label><input value="'+esc(p.name||'')+' · '+esc(p.phone||'')+'" disabled></div><div class="form-group"><label>Verified Transaction</label><input value="'+esc(String(verified.type||'').replace(/_/g,' '))+' · '+esc(verified.document_no||'')+'" disabled></div><div class="form-group"><label>Rating*</label><select name="rating" required><option value="5">★★★★★</option><option value="4">★★★★☆</option><option value="3">★★★☆☆</option><option value="2">★★☆☆☆</option><option value="1">★☆☆☆☆</option></select></div><div class="form-group"><label>Review*</label><textarea name="comment" rows="5" required placeholder="Write your review..."></textarea></div><div class="subtle">This review is public to other sense companies that use the same customer phone number.</div>'+(already?'<div class="subtle" style="margin-top:8px;color:#b45309">Your company has already reviewed this customer. You cannot submit another review.</div>':'')+'</div><div class="form-footer"><button type="button" class="btn" onclick="closeModal(\'partyReviewModal\')">Cancel</button><button class="btn primary" '+(already?'disabled':'')+'>Submit Review</button></div></form>';
        }
        inner.innerHTML=html;
      }
      function render(d){
        const p=d.party||{}, roles=Array.isArray(p.roles)?p.roles:[], roleText=roles.map(x=>roleNames[x]||x).join(' · ');
        const phone=String(p.phone||''), waRaw=phone.replace(/\D+/g,''), wa=waRaw && !waRaw.startsWith('88') ? '88'+waRaw : waRaw;
        const balance=Number(d.balance||0);
        const hasNote=Array.isArray(d.notes)&&d.notes.length>0;
        let html='<div class="party-detail-card-v110 party-detail-card-v202"><div class="party-detail-top-v110 party-detail-top-v202"><div><div class="party-heading-v204"><h2>@ '+esc(p.name||'')+'</h2><div class="party-contact-actions-v204">'+(phone?'<a class="call" href="tel:'+esc(phone)+'" title="Call">☎ Call</a>':'')+(wa?'<a class="whatsapp" href="https://wa.me/'+esc(wa)+'" target="_blank" rel="noopener" title="WhatsApp">◔ WhatsApp</a>':'')+(String(p.email||'').trim()?'<a class="email" href="mailto:'+esc(p.email||'')+'" title="Email">✉ Email</a>':'')+'</div></div><div class="party-role-line-v110">'+esc(roleText)+'</div></div><div class="party-address-v110">Address: '+esc(p.address||'')+'</div></div><div class="party-action-row-v202">'+(<?=has_permission('parties.note')?'true':'false'?>?'<button type="button" class="btn small-btn party-compact-btn-v202" onclick="openModal(\'partyNoteModal\')">'+(hasNote?'Edit Note':'+ Add Note')+'</button>':'')+(roles.includes('customer') && <?=has_permission('parties.review')?'true':'false'?>?'<button type="button" class="btn small-btn party-compact-btn-v202" onclick="openModal(\'partyReviewModal\')">★ Add Review</button>':'')+'</div>';
        if(Array.isArray(d.notes)&&d.notes.length){
          html+='<div class="party-private-notes-v202"><div class="party-compact-head-v202"><div><b>PRIVATE NOTES</b><span>Only your company can see these.</span></div>'+ (<?=has_permission('parties.note')?'true':'false'?>?'<button type="button" class="party-link-btn-v202" onclick="openModal(\'partyNoteModal\')">Edit Note</button>':'')+'</div><div class="party-notes-list-v202">';
          d.notes.slice(0,2).forEach(n=>{html+='<div class="party-note-row-v202"><div class="party-note-text-v202">'+esc(n.note||'')+'</div><small>'+esc(n.user_name||'User')+' · '+esc(dateN(n.created_at))+'</small></div>';});
          if(d.notes.length>2)html+='<div class="party-more-v202">+ '+(d.notes.length-2)+' more notes</div>';
          html+='</div></div>';
        }
        html+='<div class="party-detail-grid-v110 party-detail-grid-v202"><div><span>Phone:</span> '+esc(phone)+'</div><div><span>Email:</span> '+esc(p.email||'')+'</div><div><span>Credit Limit:</span> '+moneyN(p.credit_limit)+'</div><div><span>Current Balance:</span> <strong class="'+(balance<0?'balance-negative':'balance-positive')+'">'+moneyN(Math.abs(balance))+'</strong></div></div></div>';
        if(roles.includes('customer')){
          html+='<div class="party-reviews-compact-v202"><div class="party-compact-head-v202"><div><b>CUSTOMER PUBLIC REVIEWS</b><span>'+Number(d.reviews?.length||0)+' Review'+(Number(d.reviews?.length||0)===1?'':'s')+' · Public</span></div>'+ (<?=has_permission('parties.review')?'true':'false'?>?'<button type="button" class="party-link-btn-v202" onclick="openModal(\'partyReviewModal\')">★ Review</button>':'')+'</div><div class="party-reviews-list-v202">';
          if(d.reviews?.length){d.reviews.forEach(rv=>{html+='<div class="party-review-row-v202"><div class="party-review-top-v202"><strong>'+esc('★'.repeat(Number(rv.rating||0))+'☆'.repeat(Math.max(0,5-Number(rv.rating||0))))+'</strong><span>'+esc(rv.reviewer_name||'')+'</span><small>'+esc(dateN(rv.created_at))+'</small></div><div class="party-review-comment-v202">'+esc(rv.comment||'')+'</div><small class="party-review-meta-v202">Verified '+esc(String(rv.verified_transaction_type||'').replace(/_/g,' '))+'</small></div>';});}
          else html+='<div class="party-review-empty-v202">No public reviews yet.</div>';
          html+='</div></div>';
        }
        html+='<div class="party-transactions-v110"><div class="party-trans-head-v110"><h2>TRANSACTIONS</h2><div></div></div><div class="party-tx-wrap-v110"><table><thead><tr><th></th><th>TYPE</th><th>NUMBER</th><th>DATE</th><th>TOTAL</th><th>BALANCE / UNUSED</th><th>STATUS</th><th></th></tr></thead><tbody>';
        if(Array.isArray(d.transactions)&&d.transactions.length){
          d.transactions.forEach(tr=>{const inTypes=['payment_in','sale_return'];const isIn=inTypes.includes(tr.txn_type);const bal=Number(tr.due||0);html+='<tr><td><span class="party-tx-dot-v110 '+(isIn?'in':'out')+'"></span></td><td>'+esc(String(tr.txn_type||'').replace(/_/g,' '))+'</td><td>'+esc(tr.document_no||'')+'</td><td>'+esc(dateN(tr.txn_date))+'</td><td class="'+(isIn?'tx-in':'tx-out')+'">'+moneyN(tr.total)+'</td><td>'+moneyN(Math.abs(bal))+'</td><td><span class="status '+(tr.status==='paid'?'paid':'open')+'">'+esc(String(tr.status||''))+'</span></td><td class="party-tx-action-v110"><button type="button" class="dots" aria-label="Actions">⋮</button><div class="row-menu"><a href="<?=e(url('party-ledger'))?>?id='+encodeURIComponent(p.id)+'">View Ledger</a></div></td></tr>';});
        }else html+='<tr><td colspan="8" class="subtle">No transactions for this party yet.</td></tr>';
        html+='</tbody></table></div></div>';
        detail.innerHTML=html;
        updateRowState(p.id);
        updateNoteModal(p.id);
        updateNoteModalState(hasNote);
        updateReviewModal(d);
        localStorage.setItem('sense.selectedParty',String(p.id));
      }
      async function selectParty(id, push){
        if(!id)return;
        detail.innerHTML='<div class="party-no-selection-v110"><h2>Loading Party…</h2><p>Please wait.</p></div>';
        try{
          const res=await fetch(api+'?id='+encodeURIComponent(id),{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
          const d=await res.json();
          if(!res.ok||!d?.ok)throw new Error(d?.error||'Party could not be loaded.');
          render(d);
          const clean=location.pathname||'/parties';
          if(location.search)history.replaceState({party:id},'',clean);
        }catch(err){
          detail.innerHTML='<div class="party-no-selection-v110"><h2>Unable to load party</h2><p>'+esc(err.message||'Please reload the Parties page.')+'</p></div>';
        }
      }
      document.addEventListener('click',function(e){
        const link=e.target.closest('.party-row-link-v111');
        if(!link)return;
        e.preventDefault();
        const row=link.closest('.party-list-row-v110');
        selectParty(row?.dataset.partyId, false);
      });
      document.addEventListener('DOMContentLoaded',function(){
        try{history.replaceState({},'',location.pathname||'/parties');}catch(_){}
        const saved=localStorage.getItem('sense.selectedParty');
        const row=saved?document.querySelector('.party-list-row-v110[data-party-id="'+CSS.escape(saved)+'"]'):document.querySelector('.party-list-row-v110.active');
        if(row)selectParty(row.dataset.partyId,false);
      });
    })();
    </script>
    <script>
    document.getElementById('partyListSearchBtn')?.addEventListener('click',()=>{const f=document.getElementById('partyListSearchForm');f?.classList.toggle('show');f?.querySelector('input[name="q"]')?.focus();});
    document.addEventListener('click',e=>{const menu=e.target.closest('.party-row-menu-v110,.party-dots-v110');if(menu)return;document.querySelectorAll('.party-row-menu-v110.show').forEach(x=>x.classList.remove('show'));});
    function updateCustomerLabelVisibility(){const isCustomer=document.getElementById('party_role_customer')?.checked;const g=document.getElementById('customerLabelGroup');if(g)g.style.display=isCustomer?'block':'none';}
    document.querySelectorAll('#partyModal input[name="party_roles[]"]').forEach(x=>x.addEventListener('change',updateCustomerLabelVisibility));
    function setCustomerLabelSelection(ids){const wanted=new Set((ids||[]).map(String));document.querySelectorAll('#partyModal input[name="customer_label_ids[]"]').forEach(x=>x.checked=wanted.has(String(x.value)));}
    function resetPartyForm(defaultRole){document.getElementById('partyModalTitle').textContent='Add Party';document.getElementById('party_action').value='create';document.getElementById('party_id').value='';document.getElementById('party_name').value='';document.getElementById('party_phone').value='';document.getElementById('party_email').value='';document.getElementById('party_address').value='';document.getElementById('party_opening').value='0';document.getElementById('party_opening_type').value='receivable';document.getElementById('party_limit').value='0';document.querySelectorAll('#partyModal input[name="party_roles[]"]').forEach(function(x){x.checked=!!defaultRole&&x.value===defaultRole;});setCustomerLabelSelection([]);updateCustomerLabelVisibility();}function editParty(p){document.getElementById('partyModalTitle').textContent='Edit Party';document.getElementById('party_action').value='update';document.getElementById('party_id').value=p.id;document.getElementById('party_name').value=p.name||'';document.getElementById('party_phone').value=p.phone||'';document.getElementById('party_email').value=p.email||'';document.getElementById('party_address').value=p.address||'';document.getElementById('party_opening').value=p.opening_balance||0;document.getElementById('party_opening_type').value=p.opening_balance_type||'receivable';document.getElementById('party_limit').value=p.credit_limit||0;setCustomerLabelSelection(p.customer_label_ids||[]);document.querySelectorAll('#partyModal input[name="party_roles[]"]').forEach(x=>x.checked=Array.isArray(p.roles)&&p.roles.includes(x.value));updateCustomerLabelVisibility();openModal('partyModal');}
        const partyEditRequested=<?=json_encode($editRequested)?>; if(partyEditRequested>0 && partyEditRequested===<?=json_encode($selectedId)?>){setTimeout(()=>editParty(<?=json_encode($selected??null,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>),0);}
    </script><?php page_end();exit;}
if($route==='party-ledger'){
    $cid=(int)$u['company_id'];$pid=(int)($_GET['id']??0);$st=db()->prepare('SELECT p.*,COALESCE((SELECT GROUP_CONCAT(pr.role ORDER BY pr.role SEPARATOR ", ") FROM party_roles pr WHERE pr.party_id=p.id),"") role_list FROM parties p WHERE p.id=? AND p.company_id=? AND p.deleted_at IS NULL');$st->execute([$pid,$cid]);$party=$st->fetch();if(!$party){http_response_code(404);exit('Party not found.');}
    $roles=$party['role_list']!==''?array_map('trim',explode(',',$party['role_list'])):[];$roleLabels=['customer'=>'Customer','supplier'=>'Supplier','investor'=>'Investor','lender'=>'Lender','borrower'=>'Borrower','employee'=>'Employee','other'=>'Other'];$roleText=function(array $rs)use($roleLabels){$out=[];foreach($rs as $rr){if(isset($roleLabels[$rr]))$out[]=$roleLabels[$rr];}return implode(', ',$out);};
    page_start('Party Ledger');$tx=db()->prepare('SELECT t.txn_date,t.document_no,t.txn_type,t.total,t.paid,t.due FROM transactions t WHERE t.company_id=? AND t.party_id=? AND t.deleted_at IS NULL ORDER BY t.txn_date DESC,t.id DESC');$tx->execute([$cid,$pid]);$rows=$tx->fetchAll();
    ?><div class="page-title"><div><h1><?=e($party['name'])?></h1><p><?=e($party['phone'])?> · <?=e($roleText($roles))?></p></div><a class="btn" href="<?=e(url('parties'))?>">← Back to Parties</a></div><div class="cards-top"><div class="metric-card"><div class="label">Opening Balance</div><div class="value"><?=money((float)$party['opening_balance'])?></div><div class="subtle"><?=e(ucwords(str_replace('_',' ',$party['opening_balance_type']??'receivable')))?></div></div><div class="metric-card"><div class="label">Credit Limit</div><div class="value"><?=money((float)$party['credit_limit'])?></div></div><div class="metric-card"><div class="label">Transactions</div><div class="value"><?=count($rows)?></div></div></div><div class="panel" style="margin-top:14px"><div class="panel-head"><h2>Party Roles</h2></div><div class="panel-body"><div class="party-role-list"><?php foreach($roles as $rr):?><span class="status open"><?=e($roleLabels[$rr]??ucfirst($rr))?></span><?php endforeach;?></div></div></div><div class="panel" style="margin-top:14px"><div class="panel-head"><h2>Ledger</h2></div><div class="table-wrap"><table><thead><tr><th>DATE</th><th>DOCUMENT</th><th>TYPE</th><th>TOTAL</th><th>PAID</th><th>DUE</th></tr></thead><tbody><?php foreach($rows as $r):?><tr><td><?=e(!empty($r['txn_date'])?date('d/m/Y',strtotime($r['txn_date'])):'—')?></td><td><?=e($r['document_no'])?></td><td><?=e(ucwords(str_replace('_',' ',$r['txn_type'])))?></td><td><?=money((float)$r['total'])?></td><td><?=money((float)$r['paid'])?></td><td><?=money((float)$r['due'])?></td></tr><?php endforeach;if(!$rows):?><tr><td colspan="6" class="subtle">No transactions for this party yet.</td></tr><?php endif;?></tbody></table></div></div><?php page_end();exit;}
if($route==='item-ledger'){
    $u=require_login(); $cid=(int)$u['company_id']; $pdo=db();
    $itemId=(int)($_GET['item']??0);
    $st=$pdo->prepare('SELECT i.*,c.name category_name,u.name unit_name FROM items i LEFT JOIN categories c ON c.id=i.category_id LEFT JOIN units u ON u.id=i.unit_id WHERE i.id=? AND i.company_id=? AND i.active=1 LIMIT 1');
    $st->execute([$itemId,$cid]); $item=$st->fetch();
    if(!$item) throw new RuntimeException('Item not found.');
    $st=$pdo->prepare('SELECT sm.id,sm.movement_date,sm.quantity,sm.unit_price,sm.movement_type,sm.note
            FROM stock_movements sm
            WHERE sm.company_id=? AND sm.item_id=?
              
            ORDER BY sm.movement_date,sm.id');
    $st->execute([$cid,$itemId]); $moves=$st->fetchAll();
    $running=0.0; foreach($moves as &$mv){$running+=(float)$mv['quantity'];$mv['running_stock']=$running;} unset($mv);
    page_start('Item Stock Ledger'); ?>
    <div class="page-title"><div><h1>Item Stock Ledger</h1><p><?=e($item['name'])?></p></div><a class="btn" href="<?=e(url('items?tab='.($item['item_type']==='service'?'services':'products').'&view='.$itemId))?>">Back to Item</a></div>
    <div class="panel item-ledger-head">
      <div><b><?=e($item['name'])?></b><span class="subtle"><?=e($item['code']??'')?></span></div>
      <div class="ledger-summary">Current Stock <b><?=qty($running)?></b> <?=e($item['unit_name']??'')?></div>
    </div>
    <div class="panel item-ledger-panel">
      <div class="panel-head"><h2>STOCK LEDGER</h2><div style="display:flex;gap:8px;align-items:center"><input class="input" id="ledgerSearch" placeholder="Search ledger" oninput="filterLedger(this.value)"><button class="btn" type="button" onclick="window.print()">Print</button></div></div>
      <div class="table-wrap"><table id="itemLedgerTable"><thead><tr><th>DATE</th><th>TYPE</th><th>NOTE</th><th>QUANTITY</th><th>PRICE/UNIT</th><th>RUNNING STOCK</th></tr></thead><tbody>
      <?php foreach($moves as $mv): ?>
        <tr data-ledger-search="<?=e(strtolower($mv['movement_date'].' '.$mv['movement_type'].' '.$mv['note'].' '.$mv['quantity']))?>">
          <td><?=e(!empty($mv['movement_date'])?date('d/m/Y',strtotime($mv['movement_date'])):'—')?></td>
          <td><?=e(ucwords(str_replace('_',' ',$mv['movement_type'])))?></td>
          <td><?=e($mv['note']??'')?></td>
          <td class="<?=((float)$mv['quantity']>=0?'ledger-plus':'ledger-minus')?>"><?=((float)$mv['quantity']>=0?'+':'')?><?=qty((float)$mv['quantity'])?> <?=e($item['unit_name']??'')?></td>
          <td><?=money((float)$mv['unit_price'])?></td>
          <td><b><?=qty((float)$mv['running_stock'])?> <?=e($item['unit_name']??'')?></b></td>
        </tr>
      <?php endforeach; if(!$moves): ?><tr><td colspan="6" class="subtle">No stock movements yet.</td></tr><?php endif; ?>
      </tbody></table></div>
    </div>
    <script>
    function filterLedger(q){q=(q||'').toLowerCase().trim();document.querySelectorAll('[data-ledger-search]').forEach(function(r){r.style.display=(!q||r.dataset.ledgerSearch.indexOf(q)!==-1)?'':'none';});}
    </script>
    <?php page_end(); exit;
}

