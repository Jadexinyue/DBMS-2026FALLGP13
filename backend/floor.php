<?php
declare(strict_types=1);

function publicQueue(): array {
    $pdo=db('sd_guest');
    $owner=$_SESSION['waitOwner']??=bin2hex(random_bytes(24));
    $where="(w.customer_id=? OR k.owner_hash=?)";
    $entries=query($pdo,"SELECT w.waitlist_id,w.contact_name,w.party_size,w.joined_at,w.status,s.session_id,t.table_number
        FROM WAITLIST_ENTRY w LEFT JOIN SmartDineWeb.wait_ticket k ON k.waitlist_id=w.waitlist_id
        LEFT JOIN DINING_SESSION s ON s.waitlist_id=w.waitlist_id LEFT JOIN RESTAURANT_TABLE t ON t.table_id=s.table_id
        WHERE $where ORDER BY w.waitlist_id DESC",[guestId(),hash('sha256',$owner)])->fetchAll();
    $waiting=(int)query($pdo,"SELECT COUNT(*) FROM WAITLIST_ENTRY WHERE status IN ('Waiting','Called')")->fetchColumn();
    $available=(int)query($pdo,"SELECT COUNT(*) FROM RESTAURANT_TABLE t WHERE table_status='Available' AND maintenance_status='Good'
        AND NOT EXISTS(SELECT 1 FROM DINING_SESSION WHERE active_table_guard=t.table_id)")->fetchColumn();
    return compact('entries','waiting','available');
}

function changeWait(array $input,bool $join): array {
    $pdo=db('sd_guest');
    $owner=hash('sha256',$_SESSION['waitOwner']??=bin2hex(random_bytes(24)));
    $customer=guestId();
    if (!$join) {
        $id=positiveId($input['id']??null);
        return transaction($pdo,function() use($pdo,$id,$customer,$owner){
            $status=query($pdo,'SELECT w.status FROM WAITLIST_ENTRY w LEFT JOIN SmartDineWeb.wait_ticket k ON k.waitlist_id=w.waitlist_id
                WHERE w.waitlist_id=? AND (w.customer_id=? OR k.owner_hash=?) FOR UPDATE',[$id,$customer,$owner])->fetchColumn();
            if (!in_array($status,['Waiting','Called','Cancelled'],true)) reject(409,'This ticket is unavailable.');
            if ($status!=='Cancelled') query($pdo,"UPDATE WAITLIST_ENTRY SET status='Cancelled' WHERE waitlist_id=?",[$id]);
            return ['id'=>$id];
        });
    }
    $key=requestKey($input);
    $name=requiredText($input,'name'); $party=positiveId($input['party']??null);
    if ($party>8) reject(422,'A party can have up to eight guests.');
    return transaction($pdo,function() use($pdo,$customer,$owner,$key,$name,$party){
        $prior=query($pdo,'SELECT w.waitlist_id,w.contact_name,w.party_size FROM SmartDineWeb.wait_ticket k JOIN WAITLIST_ENTRY w ON w.waitlist_id=k.waitlist_id
            WHERE k.request_id=? AND k.owner_hash=?',[$key,$owner])->fetch();
        if ($prior) {
            if ($prior['contact_name']!==$name || (int)$prior['party_size']!==$party) reject(409,'The submission was already used for another party.');
            return ['id'=>(int)$prior['waitlist_id']];
        }
        query($pdo,"INSERT INTO WAITLIST_ENTRY(customer_id,contact_name,party_size,joined_at,status) VALUES(?,?,?,NOW(),'Waiting')",[$customer,$name,$party]);
        $id=(int)$pdo->lastInsertId();
        query($pdo,'INSERT INTO SmartDineWeb.wait_ticket VALUES(?,?,?)',[$id,$key,$owner]);
        return ['id'=>$id];
    });
}

function seatOther(array $input): array {
    identity('host'); $pdo=db('sd_host'); $table=positiveId($input['table']??null);
    $wait=isset($input['wait'])?positiveId($input['wait']):null;
    $key=$wait?null:requestKey($input);
    return transaction($pdo,function() use($pdo,$table,$wait,$input,$key){
        $t=query($pdo,'SELECT * FROM RESTAURANT_TABLE WHERE table_id=? FOR UPDATE',[$table])->fetch();
        $existing=$wait ? query($pdo,'SELECT session_id,table_id FROM DINING_SESSION WHERE waitlist_id=?',[$wait])->fetch() :
            query($pdo,'SELECT s.session_id,s.table_id,s.guest_count FROM SmartDineWeb.walkin w JOIN DINING_SESSION s ON s.session_id=w.session_id WHERE w.request_id=?',[$key])->fetch();
        if ($existing && (int)$existing['table_id']===$table && ($wait || (int)$existing['guest_count']===positiveId($input['party']??null))) {
            return ['session'=>(int)$existing['session_id'],'table'=>$t['table_number']];
        }
        if ($existing || !$t || !in_array($t['table_status'],['Available','Reserved'],true) || $t['maintenance_status']!=='Good') reject(409,'This table is unavailable.');
        $customer=null;
        if ($wait) {
            $w=query($pdo,'SELECT * FROM WAITLIST_ENTRY WHERE waitlist_id=? FOR UPDATE',[$wait])->fetch();
            if (!$w || !in_array($w['status'],['Waiting','Called'],true)) reject(409,'This ticket has already been handled.');
            $customer=$w['customer_id']; $party=(int)$w['party_size'];
        } else $party=positiveId($input['party']??null);
        if ($party>8 || $party>$t['capacity']) reject(409,'This table is too small for the party.');
        query($pdo,"INSERT INTO DINING_SESSION(customer_id,table_id,waitlist_id,seated_at,guest_count,session_status)
            VALUES(?,?,?,NOW(),?,'Active')",[$customer,$table,$wait,$party]);
        $id=(int)$pdo->lastInsertId();
        if ($wait) query($pdo,"UPDATE WAITLIST_ENTRY SET status='Seated' WHERE waitlist_id=?",[$wait]);
        else query($pdo,'INSERT INTO SmartDineWeb.walkin VALUES(?,?)',[$key,$id]);
        query($pdo,"UPDATE RESTAURANT_TABLE SET table_status='Seated' WHERE table_id=?",[$table]);
        return ['session'=>$id,'table'=>$t['table_number']];
    });
}

function arrivalStatus(array $input): array {
    identity('host'); $pdo=db('sd_host'); $id=positiveId($input['id']??null);
    if (($input['source']??'')==='reservation') {
        $status=choice($input['status']??null,['Cancelled','No-show']);
        $sql="UPDATE RESERVATION SET status=? WHERE reservation_id=? AND status IN ('Confirmed','Pending')";
    } else {
        $status=choice($input['status']??null,['Called','Cancelled','No-show']);
        $sql="UPDATE WAITLIST_ENTRY SET status=? WHERE waitlist_id=? AND status IN ('Waiting','Called')";
    }
    if (!query($pdo,$sql,[$status,$id])->rowCount()) reject(409,'This arrival has already been handled.');
    return ['status'=>$status];
}

function tableAction(array $input): array {
    identity('host'); $table=positiveId($input['table']??null); $pdo=db('sd_host');
    $action=choice($input['action']??null,['depart','clean']);
    return transaction($pdo,function() use($pdo,$table,$input,$action){
        $t=query($pdo,'SELECT table_status FROM RESTAURANT_TABLE WHERE table_id=? FOR UPDATE',[$table])->fetchColumn();
        $s=query($pdo,'SELECT session_id FROM DINING_SESSION WHERE active_table_guard=? FOR UPDATE',[$table])->fetchColumn();
        if ($action==='clean') {
            if ($s || !in_array($t,['Dirty','Cleaning'],true)) reject(409,'Only an empty table awaiting cleaning may be released.');
            $last=query($pdo,"SELECT session_id FROM DINING_SESSION WHERE table_id=? AND session_status='Completed'
                ORDER BY left_at DESC,session_id DESC LIMIT 1",[$table])->fetchColumn();
            if (!isset($input['visit']) || filter_var($input['visit'],FILTER_VALIDATE_INT)!==(int)$last) reject(409,'This cleaning task belongs to a different visit. Refresh the floor plan.');
            query($pdo,"UPDATE RESTAURANT_TABLE SET table_status='Available' WHERE table_id=?",[$table]);
            return ['status'=>'Available'];
        }
        $visit=positiveId($input['visit']??null);
        if (!$s || (int)$s!==$visit) reject(409,'The table visit has changed.');
        $bill=query($pdo,'SELECT order_id,order_status FROM `ORDER` WHERE session_id=? FOR UPDATE',[$visit])->fetch();
        if ($bill && $bill['order_status']==='Open') {
            if (query($pdo,"SELECT 1 FROM SUB_ORDER r JOIN ORDER_ITEM i ON i.sub_order_id=r.sub_order_id
                WHERE r.order_id=? AND i.item_status<>'CANCELLED' LIMIT 1",[$bill['order_id']])->fetchColumn()) reject(409,'Settle the bill before departure.');
            query($pdo,"UPDATE `ORDER` SET order_status='Cancelled' WHERE order_id=?",[$bill['order_id']]);
        }
        query($pdo,"UPDATE DINING_SESSION SET left_at=NOW(),session_status='Completed' WHERE session_id=?",[$visit]);
        query($pdo,"UPDATE RESTAURANT_TABLE SET table_status='Dirty' WHERE table_id=?",[$table]);
        return ['status'=>'Dirty'];
    });
}
