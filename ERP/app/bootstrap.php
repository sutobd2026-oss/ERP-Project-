<?php
declare(strict_types=1);
$configFile = __DIR__ . '/../config.php';
if (!file_exists($configFile)) { http_response_code(500); exit('Application is not configured.'); }
$config = require $configFile;
// sense rebrand: keep one codebase working on both the legacy /ERP path and the new subdomain.
$config['app']['name'] = 'sense';
// Buffer the full response so routes can safely redirect after page_start() output.
// This is required for POST/redirect flows on pages such as Items and Parties.
if (ob_get_level() === 0) { ob_start(); }
date_default_timezone_set($config['app']['timezone'] ?? 'Asia/Dhaka');
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params(['httponly'=>true,'secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off','samesite'=>'Lax']);
    session_start();
}
function db(): PDO {
    static $pdo=null;
    static $schemaReady=false;
    global $config;
    if($pdo)return $pdo;
    $dsn=sprintf('mysql:host=%s;dbname=%s;charset=%s',$config['db']['host'],$config['db']['name'],$config['db']['charset']);
    $pdo=new PDO($dsn,$config['db']['user'],$config['db']['pass'],[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false
    ]);
    // Keep database-generated timestamps aligned with the ERP timezone.
    try{$pdo->exec("SET time_zone = '+06:00'");}catch(Throwable $e){}

    // Make transaction timestamps work even when the migration was not run manually.
    if(!$schemaReady){
        $schemaReady=true;
        try{
            $exists=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='transactions' AND COLUMN_NAME='created_at'")->fetchColumn();
            if(!$exists){
                $pdo->exec("ALTER TABLE transactions ADD COLUMN created_at DATETIME NULL DEFAULT NULL AFTER txn_date");
            }
            // Recover real creation times from the audit trail where available.
            $pdo->exec("UPDATE transactions t
                JOIN (
                    SELECT company_id, entity_id, MIN(created_at) created_at
                    FROM audit_logs
                    WHERE entity_type='transaction' AND action='create'
                    GROUP BY company_id, entity_id
                ) a ON a.company_id=t.company_id AND a.entity_id=t.id
                SET t.created_at=a.created_at
                WHERE t.created_at IS NULL OR TIME(t.created_at)='00:00:00'");

            // Always give newly-created transactions an actual creation timestamp.
            // The trigger is the final safety net for legacy INSERT statements that
            // omit the created_at column.
            try{$pdo->exec("ALTER TABLE transactions MODIFY COLUMN created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP");}catch(Throwable $e){}
            try{$pdo->exec("CREATE INDEX idx_transactions_created_at ON transactions(company_id,created_at)");}catch(Throwable $e){}
            try{
                $tr=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_transactions_created_at'")->fetchColumn();
                if(!$tr){
                    $pdo->exec("CREATE TRIGGER trg_transactions_created_at BEFORE INSERT ON transactions FOR EACH ROW SET NEW.created_at = COALESCE(NEW.created_at, NOW())");
                }
            }catch(Throwable $e){}
        }catch(Throwable $e){}
    }
    return $pdo;
}
function e(?string $v): string { return htmlspecialchars($v??'',ENT_QUOTES,'UTF-8'); }
function base_url(): string {
    global $config;
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\d+$/', '', $host);
    return $host === 'sense.suto.bd' ? '' : rtrim((string)($config['app']['base_url']??'/ERP'),'/');
}
function url(string $path=''): string { $b=base_url(); $p=ltrim($path,'/'); return $b . ($p?'/'.$p:''); }
function redirect(string $path): never {
    // Discard any already-rendered route shell before sending the redirect header.
    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Location: '.url($path), true, 302);
    exit;
}
function csrf_token(): string { if(empty($_SESSION['_csrf']))$_SESSION['_csrf']=bin2hex(random_bytes(32)); return $_SESSION['_csrf']; }
function check_csrf(): void { if(!hash_equals($_SESSION['_csrf']??'',$_POST['_csrf']??'')){http_response_code(419);exit('Invalid CSRF token.');} }
function flash(string $type,string $message): void { $_SESSION['_flash'][]=[$type,$message]; }
function flashes(): array { $x=$_SESSION['_flash']??[]; unset($_SESSION['_flash']); return $x; }
function user(): ?array { static $u=false; if($u!==false)return $u; if(empty($_SESSION['uid']))return $u=null; $st=db()->prepare('SELECT u.*,c.name company_name,c.currency_code,c.financial_year_mode,c.logo_path FROM users u JOIN companies c ON c.id=u.company_id WHERE u.id=? AND u.status="active" LIMIT 1'); $st->execute([$_SESSION['uid']]); return $u=$st->fetch()?:null; }
function require_login(): array { $u=user(); if(!$u)redirect('login'); return $u; }
function require_super_admin(): array { $u=require_login(); if($u['role']!=='super_admin'){http_response_code(403);exit('Forbidden');} return $u; }
function has_permission(string $code): bool { return sense_has_permission_v203($code); }
function require_permission(string $code): void { require_login(); if(!has_permission($code)){http_response_code(403);exit('You do not have permission to perform this action.');} }
function unread_messages_count(int $uid): int { $st=db()->prepare('SELECT COUNT(*) FROM messages WHERE receiver_id=? AND read_at IS NULL'); $st->execute([$uid]); return (int)$st->fetchColumn(); }
function unread_notifications_count(int $uid): int { try{$st=db()->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=? AND read_at IS NULL AND (deleted_at IS NULL OR deleted_at='0000-00-00 00:00:00')"); $st->execute([$uid]); return (int)$st->fetchColumn();}catch(Throwable $e){$st=db()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND read_at IS NULL'); $st->execute([$uid]); return (int)$st->fetchColumn();} }
function money(float $n,string $currency='৳'): string { return $currency.number_format($n,2); }
function transaction_datetime(?string $raw=null): string {
    global $config;
    $tz=new DateTimeZone($config['app']['timezone'] ?? 'Asia/Dhaka');
    $now=new DateTimeImmutable('now',$tz);
    $raw=trim((string)$raw);
    if($raw==='') return $now->format('Y-m-d H:i:s');
    if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$raw)){
        return $raw.' '.$now->format('H:i:s');
    }
    foreach(['Y-m-d\TH:i','Y-m-d\TH:i:s','Y-m-d H:i','Y-m-d H:i:s'] as $fmt){
        $dt=DateTimeImmutable::createFromFormat($fmt,$raw,$tz);
        if($dt instanceof DateTimeImmutable) return $dt->format('Y-m-d H:i:s');
    }
    $ts=strtotime($raw);
    return $ts!==false ? (new DateTimeImmutable('@'.$ts))->setTimezone($tz)->format('Y-m-d H:i:s') : $now->format('Y-m-d H:i:s');
}
function qty(float $n): string {
    if (abs($n) < 0.0000001) return '0';
    $s = number_format($n, 2, '.', '');
    return rtrim(rtrim($s, '0'), '.');
}
function audit(string $action,string $entity,int $id,?array $details=null): void {
    $u=user();
    if(!$u)return;
    try {
        db()->prepare('INSERT INTO audit_logs(company_id,user_id,action,entity_type,entity_id,details,ip_address) VALUES(?,?,?,?,?,?,?)')->execute([
            $u['company_id'],$u['id'],$action,$entity,$id,
            $details?json_encode($details,JSON_UNESCAPED_UNICODE):null,
            $_SERVER['REMOTE_ADDR']??null
        ]);
    } catch (Throwable $e) {
        // Audit logging must never break a successful ERP operation or its redirect.
        error_log('audit log failed: '.$e->getMessage());
    }
}
function company_id(): int { $u=require_login(); return (int)$u['company_id']; }
function setting(string $key, ?string $default=null, ?int $cid=null): ?string { $u=user(); $cid=$cid??($u['company_id']??null); if(!$cid)return $default; try{$st=db()->prepare('SELECT setting_value FROM company_settings WHERE company_id=? AND setting_key=? LIMIT 1');$st->execute([(int)$cid,$key]);$v=$st->fetchColumn();return $v===false?$default:(string)$v;}catch(Throwable $e){return $default;} }
function save_setting(int $cid,string $key,string $value): void { db()->prepare('INSERT INTO company_settings(company_id,setting_key,setting_value) VALUES(?,?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')->execute([$cid,$key,$value]); }


function platform_admin(): ?array {
    static $a=false;
    if($a!==false)return $a;
    if(empty($_SESSION['platform_admin_id']))return $a=null;
    try{
        $st=db()->prepare('SELECT * FROM platform_admins WHERE id=? AND status="active" LIMIT 1');
        $st->execute([(int)$_SESSION['platform_admin_id']]);
        return $a=$st->fetch()?:null;
    }catch(Throwable $e){return $a=null;}
}
function is_platform_admin(): bool { return platform_admin()!==null; }
function require_platform_admin(): array { $a=platform_admin(); if(!$a){redirect('platform-login');} return $a; }
function format_bytes(float $bytes): string { $units=['B','KB','MB','GB','TB']; $i=0; while($bytes>=1024 && $i<count($units)-1){$bytes/=1024;$i++;} return number_format($bytes,$i?1:0).' '.$units[$i]; }
function platform_active_announcements(int $companyId, int $limit=6): array {
    try{
        $st=db()->prepare("SELECT a.id,a.title,a.body,a.type,a.priority,a.starts_at,a.ends_at FROM platform_announcements a WHERE a.is_active=1 AND a.starts_at<=NOW() AND (a.ends_at IS NULL OR a.ends_at>=NOW()) AND (a.target_type='all' OR a.target_company_id=?) ORDER BY a.priority DESC,a.id DESC LIMIT ".max(1,(int)$limit));
        $st->execute([$companyId]); return $st->fetchAll();
    }catch(Throwable $e){return [];}
}
function platform_record_login(int $userId): void {
    try{
        $st=db()->prepare('SELECT company_id FROM users WHERE id=? LIMIT 1');$st->execute([$userId]);$cid=(int)$st->fetchColumn();
        if($cid<=0)return;
        db()->prepare('INSERT INTO platform_login_events(user_id,company_id,ip_address,user_agent,created_at) VALUES(?,?,?,?,NOW())')->execute([$userId,$cid,$_SERVER['REMOTE_ADDR']??null,substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,500)]);
        $sid=session_id(); if($sid!=='') db()->prepare('INSERT INTO platform_sessions(session_id,user_id,company_id,last_seen_at,created_at,ip_address,user_agent) VALUES(?,?,?,?,NOW(),?,?) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),company_id=VALUES(company_id),last_seen_at=VALUES(last_seen_at),ip_address=VALUES(ip_address),user_agent=VALUES(user_agent)')->execute([$sid,$userId,$cid,date('Y-m-d H:i:s'),$_SERVER['REMOTE_ADDR']??null,substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,500)]);
    }catch(Throwable $e){}
}
function platform_touch_current_session(): void {
    static $done=false; if($done)return; $done=true; if(empty($_SESSION['uid']))return;
    try{
        $sid=session_id(); if($sid==='')return;
        $st=db()->prepare('SELECT company_id FROM users WHERE id=? LIMIT 1');$st->execute([(int)$_SESSION['uid']]);$cid=(int)$st->fetchColumn(); if($cid<=0)return;
        $now=date('Y-m-d H:i:s');
        $q=db()->prepare('SELECT last_seen_at FROM platform_sessions WHERE session_id=? LIMIT 1');$q->execute([$sid]);$last=$q->fetchColumn();
        if($last===false){db()->prepare('INSERT INTO platform_sessions(session_id,user_id,company_id,last_seen_at,created_at,ip_address,user_agent) VALUES(?,?,?,?,NOW(),?,?)')->execute([$sid,(int)$_SESSION['uid'],$cid,$now,$_SERVER['REMOTE_ADDR']??null,substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,500)]);}
        elseif(strtotime((string)$last)<time()-60){db()->prepare('UPDATE platform_sessions SET last_seen_at=?,user_id=?,company_id=? WHERE session_id=?')->execute([$now,(int)$_SESSION['uid'],$cid,$sid]);}
    }catch(Throwable $e){}
}

function next_document(string $type,string $prefix): string { $u=user(); $pdo=db(); $pdo->beginTransaction(); try { $st=$pdo->prepare('SELECT next_number FROM document_sequences WHERE company_id=? AND document_type=? FOR UPDATE'); $st->execute([$u['company_id'],$type]); $n=$st->fetchColumn(); if($n===false){$n=1;$pdo->prepare('INSERT INTO document_sequences(company_id,document_type,next_number) VALUES(?,?,2)')->execute([$u['company_id'],$type]);} else {$pdo->prepare('UPDATE document_sequences SET next_number=next_number+1 WHERE company_id=? AND document_type=?')->execute([$u['company_id'],$type]);} $pdo->commit(); return $prefix.str_pad((string)$n,6,'0',STR_PAD_LEFT);} catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;} }

/**
 * v203: enforce role permissions at the request/backend layer.
 * The earlier Team & Permissions UI only stored role_permissions, while many
 * application routes did not consult them. This guard makes View/Add/Edit/Delete/
 * Print/Export/Approve effective even when a user bypasses the UI and calls a URL
 * or POST endpoint directly.
 */
function sense_has_permission_v203(string $code): bool {
    $u = user();
    if (!$u) return false;
    if (($u['role'] ?? '') === 'super_admin') return true;

    $pdo = db();
    $cid = (int)($u['company_id'] ?? 0);
    $roleId = (int)($u['role_id'] ?? 0);
    if ($cid <= 0) return false;

    try {
        if ($roleId > 0) {
            $st = $pdo->prepare('SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id JOIN roles r ON r.id=rp.role_id WHERE r.company_id=? AND r.id=? AND p.code=? LIMIT 1');
            $st->execute([$cid, $roleId, $code]);
        } else {
            $roleNameMap = [
                'admin'=>'Admin', 'manager'=>'Manager', 'accountant'=>'Accountant',
                'sales'=>'Sales', 'purchase'=>'Purchase', 'viewer'=>'Viewer', 'custom'=>'Custom'
            ];
            $roleName = $roleNameMap[(string)($u['role'] ?? '')] ?? trim((string)($u['role'] ?? ''));
            $st = $pdo->prepare('SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id JOIN roles r ON r.id=rp.role_id WHERE r.company_id=? AND r.name=? AND p.code=? LIMIT 1');
            $st->execute([$cid, $roleName, $code]);
        }
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        error_log('v203 permission check: '.$e->getMessage());
        return false;
    }
}

function sense_v203_route_path(): string {
    $path = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
    $path = rawurldecode($path);
    $path = preg_replace('#^/ERP(?:/public)?/?#', '/', $path);
    $path = preg_replace('#/index\.php$#', '', $path);
    return trim($path, '/');
}

function sense_v203_deny(string $permission, string $message = ''): never {
    http_response_code(403);
    header('Content-Type: text/html; charset=UTF-8');
    $label = $message !== '' ? $message : ('You do not have permission to '.$permission.' this action.');
    echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>403 · Forbidden</title>';
    echo '<style>body{font-family:Arial,sans-serif;background:#f5f7fa;margin:0;padding:50px;color:#1f2937}.box{max-width:620px;margin:0 auto;background:#fff;border:1px solid #dfe5ec;border-radius:12px;padding:28px;box-shadow:0 8px 24px rgba(0,0,0,.06)}h1{margin:0 0 8px;font-size:24px}.muted{color:#64748b}.btn{display:inline-block;margin-top:18px;background:#1688f6;color:#fff;text-decoration:none;padding:10px 16px;border-radius:8px}</style></head><body><div class="box"><h1>Permission denied</h1><div class="muted">'.htmlspecialchars($label,ENT_QUOTES,'UTF-8').'</div><a class="btn" href="'.htmlspecialchars(url('dashboard'),ENT_QUOTES,'UTF-8').'">Back to Dashboard</a></div></body></html>';
    exit;
}

function sense_permission_catalog_v261(): array {
    return [
        ['code'=>'dashboard','label'=>'Dashboard','actions'=>[
            'view','sales_chart','expense_chart','receivable','payable','purchase_metric',
            'company_updates','recent_transactions','current_net_worth','stock_value',
            'cash_in_hand','cash_bank','loan_accounts','sale_summary','sale_orders',
            'delivery_challan','purchase_summary','low_stocks','widgets_configured'
        ]],
        ['code'=>'parties','label'=>'Parties & Ledgers','actions'=>['view','add','edit','delete','note','review','labels','import','export']],
        ['code'=>'items','label'=>'Items & Stock','actions'=>['view','add','edit','delete','note','adjust','bundle','barcode','import','export','print']],
        ['code'=>'sales','label'=>'Sales Invoices','actions'=>['view','add','edit','delete','print','export']],
        ['code'=>'purchase','label'=>'Purchase Bills','actions'=>['view','add','edit','delete','print','export']],
        ['code'=>'payment_in','label'=>'Payment In','actions'=>['view','add','edit','delete','print','export']],
        ['code'=>'payment_out','label'=>'Payment Out','actions'=>['view','add','edit','delete','print','export']],
        ['code'=>'delivery_challans','label'=>'Delivery Challans','actions'=>['view','add','edit','delete','print','approve']],
        ['code'=>'quotations','label'=>'Quotations','actions'=>['view','add','edit','delete','print','approve']],
        ['code'=>'sale_orders','label'=>'Sale Orders','actions'=>['view','add','edit','delete','print','approve']],
        ['code'=>'purchase_orders','label'=>'Purchase Orders','actions'=>['view','add','edit','delete','print','approve']],
        ['code'=>'product_requests','label'=>'Product Requests','actions'=>['view','add','edit','delete','approve']],
        ['code'=>'returns','label'=>'Sales & Purchase Returns','actions'=>['view','add','edit','delete','print','approve']],
        ['code'=>'expense','label'=>'Expenses','actions'=>['view','add','edit','delete','export']],
        ['code'=>'cash','label'=>'Cash','actions'=>['view','add','edit','delete','export']],
        ['code'=>'banking','label'=>'Bank Accounts, Cheques & Loans','actions'=>['view','add','edit','delete','approve','export']],
        ['code'=>'reports','label'=>'Reports & Transactions','actions'=>['view','print','export']],
        ['code'=>'messages','label'=>'Messages','actions'=>['view','add']],
        ['code'=>'notifications','label'=>'Notifications','actions'=>['view']],
        ['code'=>'company_network','label'=>'Company Network','actions'=>['view','add','edit','delete','approve']],
        ['code'=>'backup_restore','label'=>'Backup & Restore','actions'=>['view','backup','restore']],
        ['code'=>'recycle_bin','label'=>'Recycle Bin','actions'=>['view','restore','delete']],
        ['code'=>'audit_log','label'=>'Audit Log','actions'=>['view','export']],
        ['code'=>'financial_year','label'=>'Financial Year','actions'=>['view','approve']],
        ['code'=>'settings','label'=>'Settings','actions'=>['view','edit']],
        ['code'=>'support','label'=>'Support','actions'=>['view','add']],
    ];
}

function sense_permission_action_labels_v261(): array {
    return [
        'view'=>'View','add'=>'Add','edit'=>'Edit','delete'=>'Delete',
        'print'=>'Print','export'=>'Export','approve'=>'Approve / Convert',
        'note'=>'Manage Notes','review'=>'Publish Review','labels'=>'Manage Labels','adjust'=>'Adjust Stock','bundle'=>'Manage Bundle','barcode'=>'Generate Barcode','import'=>'Import',
        'backup'=>'Create Backup','restore'=>'Restore',
        'sales_chart'=>'Sale (Chart)','expense_chart'=>'Expense (Chart)',
        'receivable'=>'You’ll Receive','payable'=>'You’ll Pay',
        'purchase_metric'=>'Purchase (This Month)','company_updates'=>'Company Updates',
        'recent_transactions'=>'Recent Transactions','current_net_worth'=>'Current Net Worth',
        'stock_value'=>'Stock Value','cash_in_hand'=>'Cash In Hand',
        'cash_bank'=>'Cash & Bank','loan_accounts'=>'Loan Accounts',
        'sale_summary'=>'Sale (Summary Card)','sale_orders'=>'Sale Orders',
        'delivery_challan'=>'Delivery Challan','purchase_summary'=>'Purchase (Summary Card)',
        'low_stocks'=>'Low Stocks',
    ];
}

/** Seed module permissions and migrate any old global permissions without reducing existing access. */
function sense_ensure_module_permissions_v261(): void {
    static $done=false;
    if($done)return;
    $done=true;
    $u=user();
    if(!$u)return;
    $cid=(int)($u['company_id']??0);
    if($cid<=0)return;
    $pdo=db();
    try{
        $pdo->exec("CREATE TABLE IF NOT EXISTS permissions (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            code VARCHAR(80) NOT NULL,
            label VARCHAR(120) NOT NULL,
            PRIMARY KEY(id),
            UNIQUE KEY uq_permissions_code(code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS role_permissions (
            role_id INT UNSIGNED NOT NULL,
            permission_id INT UNSIGNED NOT NULL,
            PRIMARY KEY(role_id,permission_id),
            KEY idx_rp_permission(permission_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $catalog=sense_permission_catalog_v261();
        $labels=sense_permission_action_labels_v261();
        foreach($catalog as $module){
            foreach($module['actions'] as $action){
                $code=$module['code'].'.'.$action;
                $label=$module['label'].' · '.($labels[$action]??ucfirst($action));
                $pdo->prepare('INSERT INTO permissions(code,label) VALUES(?,?) ON DUPLICATE KEY UPDATE label=VALUES(label)')->execute([$code,$label]);
            }
        }

        // Legacy global grants (e.g. Delete) used to apply to every module.
        // Copy each existing grant to every supported module/action, then remove
        // the global link. Re-running is safe: once migrated, there are no legacy
        // role_permissions links left to expand again.
        $generic=['view','add','edit','delete','print','export','approve'];
        $placeholders=implode(',',array_fill(0,count($generic),'?'));
        $roles=$pdo->prepare('SELECT id,name FROM roles WHERE company_id=? AND name<>"Super Admin"');
        $roles->execute([$cid]);
        foreach($roles->fetchAll(PDO::FETCH_ASSOC) as $role){
            $legacy=$pdo->prepare("SELECT p.id,p.code FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id WHERE rp.role_id=? AND p.code IN ($placeholders)");
            $legacy->execute(array_merge([(int)$role['id']],$generic));
            $oldRows=$legacy->fetchAll(PDO::FETCH_ASSOC);
            if(!$oldRows)continue;
            $oldCodes=array_fill_keys(array_column($oldRows,'code'),true);
            $insert=$pdo->prepare('INSERT IGNORE INTO role_permissions(role_id,permission_id) SELECT ?,id FROM permissions WHERE code=?');
            foreach($catalog as $module){
                foreach($module['actions'] as $action){
                    $legacyGranted=isset($oldCodes[$action]);
                    if($action==='note')$legacyGranted=isset($oldCodes['add'])||isset($oldCodes['edit']);
                    if($action==='review')$legacyGranted=isset($oldCodes['add']);
                    if($action==='labels')$legacyGranted=isset($oldCodes['add'])||isset($oldCodes['edit'])||isset($oldCodes['delete']);
                    if($legacyGranted)$insert->execute([(int)$role['id'],$module['code'].'.'.$action]);
                }
            }
            $delete=$pdo->prepare("DELETE rp FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id WHERE rp.role_id=? AND p.code IN ($placeholders)");
            $delete->execute(array_merge([(int)$role['id']],$generic));
        }

        // Expand previously saved module-specific grants when the catalogue
        // introduces finer actions in a later release. This is additive and
        // idempotent, so existing roles keep their already-granted abilities.
        $moduleGrantMoves=[
            'items.manage'=>['items.bundle','items.barcode'],
            'items.edit'=>['items.note'],
            'items.add'=>['items.note'],
            'parties.edit'=>['parties.note','parties.labels'],
            'parties.add'=>['parties.note','parties.review','parties.labels'],
            'parties.delete'=>['parties.labels'],
            'company_network.edit'=>['company_network.delete'],
            'financial_year.edit'=>['financial_year.approve'],
        ];
        $hasOldGrant=$pdo->prepare('SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id WHERE rp.role_id=? AND p.code=? LIMIT 1');
        $copyGrant=$pdo->prepare('INSERT IGNORE INTO role_permissions(role_id,permission_id) SELECT ?,target.id FROM permissions target WHERE target.code=?');
        $roles->execute([$cid]);
        foreach($roles->fetchAll(PDO::FETCH_ASSOC) as $role){
            $roleId=(int)$role['id'];
            foreach($moduleGrantMoves as $sourceCode=>$targetCodes){
                $hasOldGrant->execute([$roleId,$sourceCode]);
                if(!$hasOldGrant->fetchColumn())continue;
                foreach($targetCodes as $targetCode)$copyGrant->execute([$roleId,$targetCode]);
            }
        }

        // v262: existing roles with Dashboard access initially keep every dashboard
        // widget. A hidden marker records that the role has entered granular setup,
        // so later unchecking a widget is respected and never re-granted on refresh.
        $dashboardWidgets=[];
        foreach($catalog as $module){
            if($module['code']!=='dashboard')continue;
            foreach($module['actions'] as $action){
                if(!in_array($action,['view','widgets_configured'],true))$dashboardWidgets[]='dashboard.'.$action;
            }
            break;
        }
        $hasDashboardView=$pdo->prepare('SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id WHERE rp.role_id=? AND p.code="dashboard.view" LIMIT 1');
        $hasWidgetMarker=$pdo->prepare('SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id WHERE rp.role_id=? AND p.code="dashboard.widgets_configured" LIMIT 1');
        $grantDashboardPermission=$pdo->prepare('INSERT IGNORE INTO role_permissions(role_id,permission_id) SELECT ?,id FROM permissions WHERE code=?');
        $roles->execute([$cid]);
        foreach($roles->fetchAll(PDO::FETCH_ASSOC) as $role){
            $roleId=(int)$role['id'];
            $hasWidgetMarker->execute([$roleId]);
            if($hasWidgetMarker->fetchColumn())continue;
            $hasDashboardView->execute([$roleId]);
            if(!$hasDashboardView->fetchColumn())continue;
            foreach($dashboardWidgets as $widgetCode)$grantDashboardPermission->execute([$roleId,$widgetCode]);
            $grantDashboardPermission->execute([$roleId,'dashboard.widgets_configured']);
        }
    }catch(Throwable $e){
        error_log('v261 module permissions seed/migration: '.$e->getMessage());
    }
}

function sense_v261_module_for_route(string $route,array $post=[]): string {
    if($route==='transaction-save'){
        $type=(string)($post['txn_type']??$_GET['txn_type']??'');
        if($type==='sale')return 'sales';
        if($type==='purchase')return 'purchase';
        if($type==='delivery_challan')return 'delivery_challans';
    }
    $map=[
        'dashboard'=>'dashboard',
        'parties'=>'parties','party-ledger'=>'parties','party-search-api'=>'parties','party-detail-api'=>'parties','import-parties'=>'parties','inline-party-create'=>'parties',
        'items'=>'items','item-ledger'=>'items','item-search-api'=>'items','item-detail-api'=>'items','serial-search-api'=>'items','bundle-components-api'=>'items','item-bundle-manage-api'=>'items','inline-product-create'=>'items','barcode'=>'items','bulk-update'=>'items','import-items'=>'items','export-items'=>'items',
        'sale-new'=>'sales','sales'=>'sales',
        'purchase-new'=>'purchase','purchase'=>'purchase',
        'payment-in'=>'payment_in','payment-out'=>'payment_out',
        'delivery-challans'=>'delivery_challans','delivery-challan-new'=>'delivery_challans','delivery-challan-items'=>'delivery_challans',
        'quotations'=>'quotations','quotations-new'=>'quotations',
        'sale-order'=>'sale_orders','sale-order-new'=>'sale_orders',
        'purchase-order'=>'purchase_orders','purchase_order'=>'purchase_orders','purchase-order-new'=>'purchase_orders',
        'product-requests'=>'product_requests','product-request-new'=>'product_requests','product-request-stock'=>'product_requests',
        'sale-return'=>'returns','purchase-return'=>'returns','return-items'=>'returns',
        'expense'=>'expense','expense-new'=>'expense',
        'cash'=>'cash',
        'cheques'=>'banking','loans'=>'banking','bank-accounts'=>'banking',
        'reports'=>'reports','transactions'=>'reports',
        'messages'=>'messages','notifications'=>'notifications','company-network'=>'company_network',
        'backup'=>'backup_restore','recycle-bin'=>'recycle_bin','audit-log'=>'audit_log','financial-year'=>'financial_year','settings'=>'settings','support'=>'support',
    ];
    return $map[$route]??'';
}

function sense_v261_get_permission_action(string $route,array $query=[]): string {
    if($route==='item-bundle-manage-api')return 'bundle';
    if($route==='company-network' && isset($query['edit_update']))return 'edit';
    if(isset($query['print']))return 'print';
    if(isset($query['export']))return 'export';
    if($route==='import-items'||$route==='import-parties')return 'import';
    if($route==='export-items')return 'export';
    if($route==='barcode')return 'barcode';
    if($route==='bulk-update')return 'edit';
    if(isset($query['convert']))return 'approve';
    if(isset($query['edit']))return 'edit';
    if(isset($query['duplicate'])||isset($query['new']))return 'add';
    if(in_array($route,['sale-new','purchase-new','delivery-challan-new','product-request-new','quotations-new','sale-order-new','purchase-order-new','expense-new'],true))return 'add';
    return 'view';
}

function sense_v261_post_permission_action(string $route,array $post=[]): string {
    if($route==='backup'){
        $backup=(string)($post['backup_action']??'');
        return $backup==='restore'?'restore':($backup==='create'?'backup':'view');
    }
    if($route==='recycle-bin'){
        return (string)($post['recycle_action']??'')==='restore'?'restore':'delete';
    }
    if($route==='import-items'||$route==='import-parties')return 'import';
    if($route==='settings')return 'edit';
    if($route==='financial-year')return 'approve';
    if($route==='item-bundle-manage-api')return 'bundle';

    // Routes with a dedicated action field must be classified using that field,
    // not the shared item_id[] / party_id values posted by their forms.
    if($route==='items' && isset($post['item_tx_action'])){
        $itemTxAction=strtolower((string)$post['item_tx_action']);
        if($itemTxAction==='delete_stock')return 'delete';
        if($itemTxAction==='duplicate_stock')return 'add';
    }
    if($route==='parties' && isset($post['party_action'])){
        $partyAction=strtolower((string)$post['party_action']);
        if($partyAction==='delete')return 'delete';
        if($partyAction==='add_note')return 'note';
        if($partyAction==='review_customer')return 'review';
        if(in_array($partyAction,['add_customer_label','rename_customer_label','delete_customer_label'],true))return 'labels';
        if($partyAction==='update')return 'edit';
        if($partyAction==='create')return 'add';
    }
    if(in_array($route,['payment-in','payment-out'],true) && isset($post['payment_action'])){
        $paymentAction=strtolower((string)$post['payment_action']);
        if($paymentAction==='delete')return 'delete';
        if($paymentAction==='duplicate')return 'add';
        if($paymentAction!=='')return 'add';
    }
    if($route==='company-network' && isset($post['network_action'])){
        $networkAction=strtolower((string)$post['network_action']);
        if($networkAction==='subscription_decision')return 'approve';
        if(in_array($networkAction,['update_delete','subscription_remove'],true))return 'delete';
        if(in_array($networkAction,['update_edit','subscription_cancel','link_party_company'],true))return 'edit';
        if(in_array($networkAction,['subscribe','publish_update','review_customer'],true))return 'add';
    }

    $action=strtolower((string)($post['action']??''));
    if($route==='items' && $action==='save_item_note')return 'note';
    if($route==='items' && $action==='adjust_stock')return 'adjust';
    if($route==='items' && $action==='save_bundle')return 'bundle';
    if($route==='items' && $action==='generate_barcode')return 'barcode';
    if($route==='delivery-challans' && $action==='cancel_document')return 'approve';
    if(str_contains($action,'restore'))return 'restore';
    if(str_contains($action,'delete')||str_starts_with($action,'remove_'))return 'delete';
    if(str_contains($action,'approve')||str_contains($action,'convert')||$action==='cancel')return 'approve';
    if(str_starts_with($action,'update_')||str_starts_with($action,'edit_'))return 'edit';
    if(in_array($action,['duplicate','duplicate_cash','duplicate_document','duplicate_item','duplicate_party'],true)||str_starts_with($action,'duplicate_'))return 'add';

    // Only scalar record identifiers indicate that an existing record is being edited.
    // item_id[] and party_id are line/relationship data, never edit identifiers.
    $existing=false;
    $recordKeys=['id','transaction_id','entry_id','product_request_id','request_id','document_id','edit_id','update_id','seller_id'];
    foreach($recordKeys as $key){
        $value=$post[$key]??null;
        if(is_scalar($value) && (int)$value>0){$existing=true;break;}
    }
    if($route==='items' && in_array($action,['save_item'],true)){
        $value=$post['item_id']??null;
        if(is_scalar($value) && (int)$value>0)$existing=true;
    }
    if(in_array($action,['save','save_item','save_category','save_unit','save_party','save_payment','save_expense','save_bank_account','save_loan','save_document','save_product_request'],true)||str_starts_with($action,'save_')||str_starts_with($action,'create_')){
        return $existing?'edit':'add';
    }
    if($route==='transaction-save'||in_array($route,['sale-new','purchase-new','delivery-challan-new','product-request-new','quotations-new','sale-order-new','purchase-order-new','expense-new'],true)){
        return $existing?'edit':'add';
    }
    if($route==='backup'||$route==='recycle-bin')return 'view';
    return $existing?'edit':'add';
}

function sense_v203_enforce_permissions(): void {
    $u=user();
    if(!$u)return;
    if(($u['role']??'')==='super_admin')return;
    $route=sense_v203_route_path();
    if($route===''||in_array($route,['login','register','logout','platform-login','platform-logout','platform-control','platform-audit','accept-invite','team'],true))return;

    $module=sense_v261_module_for_route($route,$_POST);
    if($module===''){
        // Retain the old global guard for any legacy route not yet assigned a module.
        $fallback='view';
        if(isset($_GET['print']))$fallback='print';
        elseif(isset($_GET['export']))$fallback='export';
        elseif($_SERVER['REQUEST_METHOD']==='POST')$fallback='add';
        if(!sense_has_permission_v203($fallback))sense_v203_deny($fallback);
        return;
    }

    if($_SERVER['REQUEST_METHOD']==='POST'){
        $action=sense_v261_post_permission_action($route,$_POST);
    }else{
        $action=sense_v261_get_permission_action($route,$_GET);
    }
    $required=$module.'.'.$action;
    if(!sense_has_permission_v203($required)){
        $label=$action==='view'?'view this module':($action==='add'?'add records in this module':($action==='edit'?'edit records in this module':($action==='delete'?'delete records in this module':($action==='approve'?'approve or convert records in this module':$action.' in this module'))));
        sense_v203_deny($action,'You do not have permission to '.$label.'.');
    }
}
sense_ensure_module_permissions_v261();
sense_v203_enforce_permissions();
