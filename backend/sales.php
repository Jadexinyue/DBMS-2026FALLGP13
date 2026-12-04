<?php
declare(strict_types=1);

function orderLines(PDO $pdo,int $order): array {
    return query($pdo,'SELECT r.sub_order_id,r.channel,r.employee_id,r.submitted_at,r.status AS round_status,
        i.order_item_id,i.menu_item_id,i.item_status,i.unit_price,i.notes,m.item_name FROM SUB_ORDER r JOIN ORDER_ITEM i
        ON i.sub_order_id=r.sub_order_id JOIN MENU_ITEM m ON m.menu_item_id=i.menu_item_id
        WHERE r.order_id=? ORDER BY r.sub_order_id,i.order_item_id',[$order])->fetchAll();
}

function serverDesk(): array {
    identity('server'); $pdo=db('sd_service');
    $tables=query($pdo,'SELECT t.table_id,t.table_number,d.session_id,d.guest_count,o.order_id,o.order_status
        FROM RESTAURANT_TABLE t JOIN DINING_SESSION d ON d.active_table_guard=t.table_id
        LEFT JOIN `ORDER` o ON o.session_id=d.session_id ORDER BY t.table_number')->fetchAll();
    $ready=query($pdo,"SELECT i.order_item_id,i.menu_item_id,m.item_name,t.table_number,o.order_id FROM DINING_SESSION d
        JOIN RESTAURANT_TABLE t ON t.table_id=d.active_table_guard JOIN `ORDER` o ON o.session_id=d.session_id
        JOIN SUB_ORDER r ON r.order_id=o.order_id JOIN ORDER_ITEM i ON i.sub_order_id=r.sub_order_id
        JOIN MENU_ITEM m ON m.menu_item_id=i.menu_item_id WHERE i.item_status='READY' ORDER BY i.order_item_id")->fetchAll();
    $selected=isset($_GET['table'])?positiveId($_GET['table']):(int)($tables[0]['table_id']??0);
    $lines=[];
    foreach ($tables as $t) if ((int)$t['table_id']===$selected && $t['order_id']) $lines=orderLines($pdo,(int)$t['order_id']);
    return compact('tables','ready','lines','selected');
}

function serviceItem(array $input): array {
    identity('server'); $pdo=db('sd_service'); $id=positiveId($input['id']??null);
    $target=choice($input['target']??null,['SERVED','CANCELLED']);
    return transaction($pdo,function() use($pdo,$id,$target){
        $x=query($pdo,'SELECT i.item_status,r.sub_order_id,o.order_id,o.order_status FROM ORDER_ITEM i
            JOIN SUB_ORDER r ON r.sub_order_id=i.sub_order_id JOIN `ORDER` o ON o.order_id=r.order_id
            JOIN DINING_SESSION d ON d.session_id=o.session_id WHERE i.order_item_id=? AND d.session_status=\'Active\' FOR UPDATE',[$id])->fetch();
        if (!$x) reject(404,'There is no active ticket for this item.');
        if ($x['item_status']===$target) return ['status'=>$target];
        if (($target==='SERVED' && $x['item_status']!=='READY') ||
            ($target==='CANCELLED' && ($x['item_status']!=='QUEUED' || $x['order_status']!=='Open'))) reject(409,'The item cannot be changed at this stage.');
        query($pdo,'UPDATE ORDER_ITEM SET item_status=? WHERE order_item_id=?',[$target,$id]);
        roundStatus($pdo,(int)$x['sub_order_id']);
        if ($target==='CANCELLED') recalculateOrder($pdo,(int)$x['order_id']);
        return ['status'=>$target];
    });
}

function billAccess(array $row,string $mode,bool $write=false): ?int {
    if ($mode==='staff') return identity('checkout')['id'];
    if ($mode==='receipt') {
        if ($write) reject(403,'This receipt is read only.');
        $u=identity('staff');
        if (!array_intersect(['host','manager','checkout'],staffWorkspaces($u['id']))) reject(403,'Receipt access is unavailable.');
        return null;
    }
    if ($mode==='history' && $write) reject(403,'This receipt is read only.');
    if (!in_array($mode,['self','history'],true) ||
        !visitAccess($row['customer_id']===null?null:(int)$row['customer_id'],(int)$row['session_id'])) reject(403,'Open your own table or receipt first.');
    if ($write && $row['session_status']!=='Active' && $row['order_status']!=='Paid') reject(409,'This visit has ended.');
    return null;
}
function billRow(PDO $pdo,int $id,bool $lock=false): array {
    $row=query($pdo,'SELECT o.*,d.customer_id,d.seated_at,d.session_status,d.table_id,t.table_number
        FROM `ORDER` o JOIN DINING_SESSION d ON d.session_id=o.session_id JOIN RESTAURANT_TABLE t ON t.table_id=d.table_id
        WHERE o.order_id=?'.($lock?' FOR UPDATE':''),[$id])->fetch();
    if (!$row) reject(404,'Bill not found.');
    return $row;
}
function billView(): array {
    $mode=$_GET['mode']??'staff'; $id=$_GET['order']??''; $pdo=db('sd_checkout'); $choices=[];
    if ($mode==='staff') {
        identity('checkout');
        $choices=query($pdo,"SELECT o.order_id,t.table_number,o.order_status FROM DINING_SESSION d JOIN `ORDER` o ON o.session_id=d.session_id
            JOIN RESTAURANT_TABLE t ON t.table_id=d.active_table_guard ORDER BY o.order_id DESC")->fetchAll();
        if ($id==='') $id=$choices[0]['order_id']??'';
    } elseif ($mode==='self' && $id==='') {
        $visits=array_values($_SESSION['tableVisits']??[]);
        $owner=guestId();
        $id=query($pdo,"SELECT o.order_id FROM `ORDER` o JOIN DINING_SESSION d ON d.session_id=o.session_id
            WHERE d.session_status='Active' AND (d.session_id=? OR d.customer_id=?) ORDER BY (d.session_id=?) DESC,o.order_id DESC LIMIT 1",
            [end($visits)?:0,$owner,end($visits)?:0])->fetchColumn()?:'';
    }
    if ($id==='') return ['choices'=>$choices,'bill'=>null];
    $id=positiveId($id); $row=billRow($pdo,$id); billAccess($row,$mode);
    $payment=query($pdo,"SELECT payment_id,employee_id,amount,tip_amount,method,paid_at,pool_id FROM PAYMENT WHERE order_id=? AND payment_status='SUCCESS'",[$id])->fetch()?:null;
    $points=query($pdo,'SELECT p.point_txn_id,p.membership_id,p.earned_points,p.redeemed_points,m.customer_id FROM POINT_TRANSACTION p
        JOIN MEMBERSHIP m ON m.membership_id=p.membership_id WHERE p.order_id=?',[$id])->fetch()?:null;
    $member=null;
    $owner=guestId();
    $memberCustomer=$mode==='staff'?$row['customer_id']:
        (($row['customer_id']===null || $owner===(int)$row['customer_id'])?$owner:null);
    if ($memberCustomer) {
        $member=query($pdo,"SELECT membership_id,points_balance FROM MEMBERSHIP WHERE customer_id=? AND member_status='Active'",[$memberCustomer])->fetch()?:null;
    }
    $rewardsStaff=$mode==='staff' || ($mode==='receipt' && array_intersect(['manager','checkout'],staffWorkspaces(identity('staff')['id'])));
    if ($points && !$rewardsStaff && $owner!==(int)$points['customer_id']) $points=null;
    unset($points['customer_id']);
    unset($row['customer_id']);
    return ['choices'=>$choices,'bill'=>$row,'lines'=>orderLines($pdo,$id),'payment'=>$payment,'points'=>$points,'member'=>$member];
}

function servicePool(PDO $pdo,string $stamp): int {
    $old=query($pdo,'SELECT pool_id FROM TIP_POOL WHERE period_start<=? AND period_end>=? ORDER BY period_start DESC LIMIT 1 FOR UPDATE',[$stamp,$stamp])->fetchColumn();
    if ($old) return (int)$old;
    $day=substr($stamp,0,10);
    $window=query($pdo,'SELECT MAX(CASE WHEN period_end<? THEN DATE_ADD(period_end,INTERVAL 1 SECOND) END) AS earlier,
        MIN(CASE WHEN period_start>? THEN DATE_SUB(period_start,INTERVAL 1 SECOND) END) AS later
        FROM TIP_POOL WHERE period_end>=? AND period_start<=?',[$stamp,$stamp,$day.' 00:00:00',$day.' 23:59:59'])->fetch();
    query($pdo,'INSERT INTO TIP_POOL(period_start,period_end) VALUES(?,?)',[$window['earlier']??$day.' 00:00:00',$window['later']??$day.' 23:59:59']);
    return (int)$pdo->lastInsertId();
}
function takePayment(array $input): array {
    $id=positiveId($input['order']??null); $mode=$input['mode']??'staff'; $pdo=db('sd_checkout');
    $method=choice($input['method']??null,['Cash','Credit Card','Debit Card','Apple Pay']);
    $tip=cents($input['tip']??0); $quoted=cents($input['quoted']??null);
    $settle=function() use($pdo,$input,$id,$mode,$method,$tip,$quoted){
        $row=billRow($pdo,$id,true); $employee=billAccess($row,$mode,true);
        $prior=query($pdo,"SELECT payment_id FROM PAYMENT WHERE order_id=? AND payment_status='SUCCESS'",[$id])->fetchColumn();
        if ($prior) return ['payment'=>(int)$prior,'alreadyPaid'=>true];
        if ($row['order_status']!=='Open' || $row['session_status']!=='Active') reject(409,'This bill is closed.');
        $items=query($pdo,"SELECT COUNT(*) n,COALESCE(SUM(i.unit_price),0) subtotal FROM SUB_ORDER r JOIN ORDER_ITEM i ON i.sub_order_id=r.sub_order_id
            WHERE r.order_id=? AND i.item_status<>'CANCELLED'",[$id])->fetch();
        if (!$items['n']) reject(409,'There are no chargeable items.');
        $member=empty($input['member'])?null:positiveId($input['member']); $redeem=($input['redeem']??false)===true;
        if ($redeem && !$member) reject(422,'Select a rewards account to redeem points.');
        if ($member) {
            $m=query($pdo,'SELECT * FROM MEMBERSHIP WHERE membership_id=? FOR UPDATE',[$member])->fetch();
            if (!$m || $m['member_status']!=='Active' || ($row['customer_id']!==null && (int)$m['customer_id']!==(int)$row['customer_id'])) reject(422,'This rewards account is unavailable for this visit.');
            if ($redeem && ((int)$m['points_balance']<100 || (!$employee && guestId()!==(int)$m['customer_id']))) reject(403,'Redemption requires an authorized account with at least 100 points.');
        }
        $discount=$redeem?1000:0; $base=cents($items['subtotal'])-$discount;
        if ($base<0) reject(422,'A $10 reward requires at least $10 in food and drinks.');
        $tax=intdiv($base*8+50,100); $total=$base+$tax;
        if ($total!==$quoted) reject(409,'The bill has changed. Review the new total before paying.');
        query($pdo,'UPDATE `ORDER` SET discount_amount=?,tax_amount=?,total_amount=? WHERE order_id=?',[cash($discount),cash($tax),cash($total),$id]);
        $pool=$tip?servicePool($pdo,$row['seated_at']):null;
        query($pdo,"INSERT INTO PAYMENT(order_id,employee_id,pool_id,amount,tip_amount,method,paid_at,payment_status) VALUES(?,?,?,?,?,?,NOW(),'SUCCESS')",
            [$id,$employee,$pool,cash($total),cash($tip),$method]);
        $payment=(int)$pdo->lastInsertId();
        if ($member) query($pdo,'INSERT INTO POINT_TRANSACTION(membership_id,order_id,earned_points,redeemed_points,created_at) VALUES(?,?,?,?,NOW())',
            [$member,$id,intdiv($total+50,100),$redeem?100:0]);
        return ['payment'=>$payment,'alreadyPaid'=>false];
    };
    if (!$tip) return transaction($pdo,$settle);
    $bill=billRow($pdo,$id);
    billAccess($bill,$mode,true);
    // Separate orders can be the first tipped payment of the same service day.
    // Release the day lock only after the payment and its pool have committed.
    return withLock($pdo,'SmartDine:tip-day:'.substr($bill['seated_at'],0,10),function() use($pdo,$settle){
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        return transaction($pdo,$settle);
    });
}
