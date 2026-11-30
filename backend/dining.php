<?php
declare(strict_types=1);

function diningHistory(): array {
    $owner=guestId(); $pdo=db('sd_guest');
    $seen=array_unique(array_merge(array_keys($_SESSION['seenVisits']??[]),array_values($_SESSION['tableVisits']??[])));
    $args=[$owner]; $scope='d.customer_id=?';
    if ($seen) {
        $scope.=' OR d.session_id IN ('.implode(',',array_fill(0,count($seen),'?')).')';
        $args=array_merge($args,$seen);
    }
    $visits=query($pdo,'SELECT d.session_id,d.seated_at,d.left_at,d.session_status,t.table_number,t.table_id,
        o.order_id,o.total_amount,o.order_status,r.review_id,r.rating,r.comment,r.created_at,a.reply
        FROM DINING_SESSION d JOIN RESTAURANT_TABLE t ON t.table_id=d.table_id LEFT JOIN `ORDER` o ON o.session_id=d.session_id
        LEFT JOIN REVIEW r ON r.session_id=d.session_id LEFT JOIN SmartDineWeb.review_reply a ON a.review_id=r.review_id
        WHERE '.$scope.' ORDER BY d.seated_at DESC,d.session_id DESC', $args)->fetchAll();
    $member=$owner?query($pdo,'SELECT membership_id,member_status,points_balance FROM MEMBERSHIP WHERE customer_id=?',[$owner])->fetch():null;
    $points=$member?query($pdo,'SELECT point_txn_id,order_id,earned_points,redeemed_points,created_at FROM POINT_TRANSACTION
        WHERE membership_id=? ORDER BY created_at DESC,point_txn_id DESC',[$member['membership_id']])->fetchAll():[];
    $activeItems=[];
    foreach ($visits as $visit) if ($visit['session_status']==='Active' && $visit['order_id']) {
        $activeItems=array_merge($activeItems,orderLines($pdo,(int)$visit['order_id']));
    }
    return ['visits'=>$visits,'member'=>$member?:null,'points'=>$points,'activeItems'=>$activeItems];
}
function reviewVisit(array $input): array {
    $pdo=db('sd_guest'); $id=positiveId($input['visit']??null); $rating=positiveId($input['rating']??null);
    if ($rating>5) reject(422,'Please choose one to five stars.');
    $comment=requiredText($input,'comment',2000);
    return transaction($pdo,function() use($id,$pdo,$rating,$comment){
        $row=query($pdo,'SELECT d.customer_id,d.session_status,o.order_status FROM DINING_SESSION d LEFT JOIN `ORDER` o
            ON o.session_id=d.session_id WHERE d.session_id=? FOR UPDATE',[$id])->fetch();
        if (!$row || !visitAccess($row['customer_id']===null?null:(int)$row['customer_id'],$id)) reject(403,'Open your own visit first.');
        if ($row['session_status']!=='Completed' || $row['order_status']!=='Paid') reject(409,'Reviews open after payment and departure.');
        if (query($pdo,'SELECT review_id FROM REVIEW WHERE session_id=?',[$id])->fetchColumn()) reject(409,'This visit already has a review.');
        query($pdo,'INSERT INTO REVIEW(session_id,rating,comment) VALUES(?,?,?)',[$id,$rating,$comment]);
        return ['review'=>(int)$pdo->lastInsertId()];
    });
}
function joinRewards(): array {
    $id=identity('guest')['id']; $pdo=db('sd_auth');
    return withLock($pdo,'SmartDine:rewards:'.$id,function() use($pdo,$id){
        $member=query($pdo,'SELECT membership_id FROM MEMBERSHIP WHERE customer_id=?',[$id])->fetchColumn();
        if (!$member) {query($pdo,'INSERT INTO MEMBERSHIP(customer_id) VALUES(?)',[$id]); $member=$pdo->lastInsertId();}
        return ['member'=>(int)$member];
    });
}
